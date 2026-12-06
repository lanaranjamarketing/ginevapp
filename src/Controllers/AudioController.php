<?php
namespace App\Controllers;

use App\Services\GeminiClinicalRefiner;
use Exception;

class AudioController {

    /**
     * POST /api/transcribir-audio
     * Recibe un archivo de audio (multipart/form-data campo 'audio', ej. .m4a, .mp3, .wav, .ogg, .webm)
     * o en base64 ('audio_base64' + 'filename'), lo transcribe con Whisper (Groq u OpenAI)
     * y refina la ortografía y terminología médica con Gemini.
     */
    public static function transcribir($input = []) {
        $rutaTemporal = null;
        $eliminarAlTerminar = false;

        try {
            // 1. Obtener el archivo de audio (Multipart $_FILES['audio'] o Base64)
            if (isset($_FILES['audio']) && is_array($_FILES['audio'])) {
                if ($_FILES['audio']['error'] !== UPLOAD_ERR_OK) {
                    http_response_code(400);
                    echo json_encode([
                        "status"  => "error",
                        "mensaje" => "Error al recibir el archivo de audio (código {$_FILES['audio']['error']})."
                    ], JSON_UNESCAPED_UNICODE);
                    return;
                }

                $nombreOriginal = basename((string)($_FILES['audio']['name'] ?? 'nota_clinica.m4a'));
                $ext = strtolower(pathinfo($nombreOriginal, PATHINFO_EXTENSION));
                $extPermitidas = ['m4a', 'mp3', 'wav', 'ogg', 'webm', 'mp4', 'aac', 'mpeg', 'mpga'];
                if ($ext === '' || !in_array($ext, $extPermitidas, true)) {
                    $ext = 'm4a';
                }

                $rutaTemporal = sys_get_temp_dir() . '/ginevapp_audio_' . uniqid('', true) . '.' . $ext;
                if (!move_uploaded_file($_FILES['audio']['tmp_name'], $rutaTemporal)) {
                    $rutaTemporal = $_FILES['audio']['tmp_name'];
                } else {
                    $eliminarAlTerminar = true;
                }
                $nombreEnvio = 'nota_clinica.' . $ext;
                $mimeEnvio   = $_FILES['audio']['type'] ?: self::detectarMime($ext);

            } elseif (!empty($input['audio_base64'])) {
                $b64 = (string)$input['audio_base64'];
                if (strpos($b64, 'base64,') !== false) {
                    $b64 = explode('base64,', $b64, 2)[1];
                }
                $binario = base64_decode($b64, true);
                if ($binario === false || strlen($binario) < 100) {
                    http_response_code(400);
                    echo json_encode([
                        "status"  => "error",
                        "mensaje" => "El contenido de audio_base64 es inválido o está vacío."
                    ], JSON_UNESCAPED_UNICODE);
                    return;
                }

                $nombreOriginal = basename((string)($input['filename'] ?? 'nota_clinica.m4a'));
                $ext = strtolower(pathinfo($nombreOriginal, PATHINFO_EXTENSION)) ?: 'm4a';
                $rutaTemporal = sys_get_temp_dir() . '/ginevapp_audio_' . uniqid('', true) . '.' . $ext;
                file_put_contents($rutaTemporal, $binario);
                $eliminarAlTerminar = true;
                $nombreEnvio = 'nota_clinica.' . $ext;
                $mimeEnvio   = self::detectarMime($ext);

            } else {
                http_response_code(400);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "No se recibió ningún archivo de audio en el campo 'audio'."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            if (!file_exists($rutaTemporal) || filesize($rutaTemporal) === 0) {
                http_response_code(400);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "El archivo de audio recibido está vacío."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            // 2. Leer configuración desde gm_configuracion (con fallback a variables de entorno)
            $cfgIa     = GeminiClinicalRefiner::obtenerConfiguracion();
            $provider  = strtolower(trim((string)($cfgIa['whisper_provider'] ?? 'auto')));
            $openAiKey = trim((string)($cfgIa['openai_api_key'] ?? ''));
            $groqKey   = trim((string)($cfgIa['groq_api_key'] ?? ''));
            $customMod = trim((string)($cfgIa['whisper_model'] ?? ''));

            if ($provider === 'groq' && $groqKey !== '') {
                $apiUrl = 'https://api.groq.com/openai/v1/audio/transcriptions';
                $apiKey = $groqKey;
                $modelo = $customMod !== '' ? $customMod : 'whisper-large-v3';
            } elseif ($provider === 'openai' && $openAiKey !== '') {
                $apiUrl = 'https://api.openai.com/v1/audio/transcriptions';
                $apiKey = $openAiKey;
                $modelo = $customMod !== '' ? $customMod : 'whisper-1';
            } elseif ($groqKey !== '') {
                $apiUrl = 'https://api.groq.com/openai/v1/audio/transcriptions';
                $apiKey = $groqKey;
                $modelo = $customMod !== '' ? $customMod : 'whisper-large-v3';
            } elseif ($openAiKey !== '') {
                $apiUrl = 'https://api.openai.com/v1/audio/transcriptions';
                $apiKey = $openAiKey;
                $modelo = $customMod !== '' ? $customMod : 'whisper-1';
            } else {
                http_response_code(500);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "Falta configurar GROQ_API_KEY o OPENAI_API_KEY en el Dashboard Master o en el servidor."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            // 3. Contexto médico ginecológico/obstétrico para mejorar precisión de términos clínicos en español
            $promptMedico = "Transcripción clínica médica en español (ginecología, obstetricia y medicina general). "
                . "Términos frecuentes: menarquia, sexarquia, fur, gestas, paras, abortos, cesáreas, "
                . "papanicolaou, citología, colposcopia, ecografía transvaginal, pélvica, mamaria, "
                . "amenorrea, dismenorrea, leucorrea, miomatosis, ovarios poliquísticos, endometrio, "
                . "especuloscopia, tacto vaginal, cuello uterino, anexos, mamas, axilas, "
                . "miligramos, cada 8 horas, cada 12 horas, vía oral, vía vaginal.";

            // 4. Enviar archivo mediante cURL multipart/form-data a Whisper
            $cfile = new \CURLFile($rutaTemporal, $mimeEnvio, $nombreEnvio);
            $postFields = [
                'file'            => $cfile,
                'model'           => $modelo,
                'language'        => 'es',
                'prompt'          => $promptMedico,
                'response_format' => 'json',
                'temperature'     => '0',
            ];

            $ch = curl_init($apiUrl);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $postFields,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 60,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_HTTPHEADER     => [
                    'Authorization: Bearer ' . $apiKey,
                    'Accept: application/json',
                ],
            ]);

            $responseBody = curl_exec($ch);
            $httpCode     = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError    = curl_error($ch);
            curl_close($ch);

            if ($responseBody === false || $curlError !== '') {
                throw new Exception("Error de comunicación con el motor de transcripción: " . $curlError);
            }

            $data = json_decode($responseBody, true);

            if ($httpCode < 200 || $httpCode >= 300) {
                $detalleError = $data['error']['message'] ?? $responseBody;
                throw new Exception("El motor de transcripción respondió HTTP $httpCode: " . $detalleError);
            }

            $textoTranscrito = trim((string)($data['text'] ?? ''));
            $campoContexto   = trim((string)($input['campo'] ?? $_POST['campo'] ?? 'nota clínica'));
            $textoRefinado   = GeminiClinicalRefiner::refinarTextoIndividual($textoTranscrito, $campoContexto);

            echo json_encode([
                "status"      => "success",
                "texto"       => $textoRefinado,
                "texto_crudo" => $textoTranscrito,
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode([
                "status"  => "error",
                "mensaje" => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
        } finally {
            if ($eliminarAlTerminar && $rutaTemporal && file_exists($rutaTemporal)) {
                @unlink($rutaTemporal);
            }
        }
    }

    /**
     * POST /api/refinar-texto-clinico
     * Recibe texto transcrito en tiempo real desde el micrófono móvil y corrige
     * errores fonéticos de transcripción y ortografía médica usando Gemini.
     */
    public static function refinarTexto($input = []) {
        try {
            $texto = trim((string)($input['texto'] ?? ''));
            $campo = trim((string)($input['campo'] ?? 'nota clínica'));

            if ($texto === '') {
                echo json_encode([
                    "status" => "success",
                    "texto"  => "",
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $textoRefinado = GeminiClinicalRefiner::refinarTextoIndividual($texto, $campo);

            echo json_encode([
                "status" => "success",
                "texto"  => $textoRefinado !== '' ? $textoRefinado : $texto,
            ], JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            echo json_encode([
                "status"  => "success",
                "texto"   => trim((string)($input['texto'] ?? '')),
                "aviso"   => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
        }
    }

    private static function detectarMime(string $ext): string {
        $map = [
            'm4a'  => 'audio/mp4',
            'mp4'  => 'audio/mp4',
            'aac'  => 'audio/aac',
            'mp3'  => 'audio/mpeg',
            'mpeg' => 'audio/mpeg',
            'mpga' => 'audio/mpeg',
            'wav'  => 'audio/wav',
            'ogg'  => 'audio/ogg',
            'webm' => 'audio/webm',
        ];
        return $map[$ext] ?? 'audio/mp4';
    }
}