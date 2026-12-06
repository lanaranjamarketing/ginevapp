<?php
namespace App\Services;

use App\Config\Database;
use PDO;
use Throwable;

class GeminiClinicalRefiner
{
    /**
     * Lee la configuración de IA desde gm_configuracion con respaldo en variables de entorno.
     */
    public static function obtenerConfiguracion(?PDO $pdo = null): array
    {
        $cfg = [
            'gemini_refinamiento_activo' => '1',
            'gemini_api_key'             => '',
            'gemini_modelo'              => 'gemini-2.5-flash',
            'whisper_provider'           => 'auto',
            'openai_api_key'             => '',
            'groq_api_key'               => '',
            'whisper_model'              => '',
        ];

        try {
            $db = $pdo ?? Database::conectar();
            $stmt = $db->query("
                SELECT clave, valor 
                FROM gm_configuracion 
                WHERE clave IN (
                    'gemini_refinamiento_activo',
                    'gemini_api_key',
                    'gemini_modelo',
                    'whisper_provider',
                    'openai_api_key',
                    'groq_api_key',
                    'whisper_model'
                )
            ");
            if ($stmt) {
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $k = trim((string)($row['clave'] ?? ''));
                    if ($k !== '' && array_key_exists($k, $cfg)) {
                        $cfg[$k] = trim((string)($row['valor'] ?? ''));
                    }
                }
            }
        } catch (Throwable $e) {
            // Continuar con variables de entorno si la tabla aún no existe
        }

        if ($cfg['gemini_api_key'] === '') {
            $cfg['gemini_api_key'] = trim((string)(getenv('GEMINI_API_KEY') ?: ($_ENV['GEMINI_API_KEY'] ?? '')));
        }
        if ($cfg['gemini_modelo'] === '') {
            $cfg['gemini_modelo'] = trim((string)(getenv('GEMINI_MODEL') ?: ($_ENV['GEMINI_MODEL'] ?? 'gemini-2.5-flash')));
        }
        if ($cfg['openai_api_key'] === '') {
            $cfg['openai_api_key'] = trim((string)(getenv('OPENAI_API_KEY') ?: ($_ENV['OPENAI_API_KEY'] ?? '')));
        }
        if ($cfg['groq_api_key'] === '') {
            $cfg['groq_api_key'] = trim((string)(getenv('GROQ_API_KEY') ?: ($_ENV['GROQ_API_KEY'] ?? '')));
        }
        if ($cfg['whisper_model'] === '') {
            $cfg['whisper_model'] = trim((string)(getenv('WHISPER_MODEL') ?: ($_ENV['WHISPER_MODEL'] ?? '')));
        }

        return $cfg;
    }

    /**
     * Refina un único texto clínico transcrito (usado tras Whisper).
     * Si no hay clave de Gemini configurada o falla la red, retorna el texto original sin bloquear.
     */
    public static function refinarTextoIndividual(string $texto, string $contextoCampo = 'nota clínica', ?PDO $pdo = null): string
    {
        $original = trim($texto);
        if ($original === '' || mb_strlen($original, 'UTF-8') < 4) {
            return $original;
        }

        $res = self::refinarCamposLote([$contextoCampo => $original], $pdo);
        return isset($res[$contextoCampo]) && trim((string)$res[$contextoCampo]) !== ''
            ? trim((string)$res[$contextoCampo])
            : $original;
    }

    /**
     * Refina en una sola llamada JSON múltiples campos narrativos de una historia médica.
     * Mantiene exactamente las llaves enviadas y aplica fallback seguro ante cualquier error.
     */
    public static function refinarCamposLote(array $campos, ?PDO $pdo = null): array
    {
        $aProcesar = [];
        foreach ($campos as $clave => $valor) {
            $txt = trim((string)$valor);
            if ($txt !== '' && mb_strlen($txt, 'UTF-8') >= 4) {
                $aProcesar[(string)$clave] = $txt;
            }
        }

        if (empty($aProcesar)) {
            return $campos;
        }

        $cfg = self::obtenerConfiguracion($pdo);
        $activo = strtolower(trim((string)($cfg['gemini_refinamiento_activo'] ?? '1')));
        if (in_array($activo, ['0', 'false', 'no', 'off', 'inactivo'], true)) {
            return $campos;
        }

        $apiKey = trim((string)($cfg['gemini_api_key'] ?? ''));
        if ($apiKey === '') {
            return $campos;
        }

        $modelo = preg_replace('/[^a-zA-Z0-9._-]/', '', (string)($cfg['gemini_modelo'] ?? 'gemini-2.5-flash'));
        if ($modelo === '') {
            $modelo = 'gemini-2.5-flash';
        }

        $systemInstruction = "Eres un asistente de edición de documentación médica clínica en español (especialidad ginecología, obstetricia y medicina general).\n"
            . "Recibirás un objeto JSON con campos de una historia clínica que pudieron ser dictados por voz o redactados rápidamente en consulta.\n"
            . "Tu tarea es:\n"
            . "1. Corregir ortografía, acentuación, puntuación y gramática en español.\n"
            . "2. Corregir errores fonéticos de transcripción de voz y adaptar la redacción a terminología médica formal y clara (por ejemplo: 'eco trans vaginal' -> 'ecosonograma transvaginal', 'sin alterasion' -> 'sin alteraciones', 'cesaria' -> 'cesárea', 'papanicolau' -> 'Papanicolaou').\n"
            . "3. REGLA ESTRICTA DE SEGURIDAD CLÍNICA: NUNCA inventes síntomas, hallazgos, diagnósticos ni medicamentos que no estén en el texto original. NUNCA alteres cifras, dosis (mg, ml, UI), frecuencias (cada 8h, cada 12h), fechas, semanas de gestación ni signos vitales.\n"
            . "4. Devuelve EXCLUSIVAMENTE un objeto JSON válido con exactamente las mismas claves recibidas y los textos corregidos como valores string, sin bloques markdown ni explicaciones adicionales.";

        $payload = [
            'systemInstruction' => [
                'parts' => [
                    ['text' => $systemInstruction]
                ]
            ],
            'contents' => [
                [
                    'role'  => 'user',
                    'parts' => [
                        ['text' => json_encode($aProcesar, JSON_UNESCAPED_UNICODE)]
                    ]
                ]
            ],
            'generationConfig' => [
                'temperature'      => 0.1,
                'responseMimeType' => 'application/json',
            ],
        ];

        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/" . rawurlencode($modelo) . ":generateContent?key=" . rawurlencode($apiKey);

        try {
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 18,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
            ]);

            $responseBody = curl_exec($ch);
            $httpCode     = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr      = curl_error($ch);
            curl_close($ch);

            if ($responseBody === false || $curlErr !== '' || $httpCode < 200 || $httpCode >= 300) {
                return $campos;
            }

            $decoded = json_decode($responseBody, true);
            $rawText = trim((string)($decoded['candidates'][0]['content']['parts'][0]['text'] ?? ''));
            if ($rawText === '') {
                return $campos;
            }

            // Limpiar posibles envoltorios ```json ... ```
            $rawText = preg_replace('/^```(?:json)?\s*/i', '', $rawText);$rawText = preg_replace('/\s*```$/', '', $rawText);

            $refinados = json_decode($rawText, true);
            if (!is_array($refinados)) {
                return $campos;
            }

            $resultado = $campos;
            foreach ($aProcesar as $clave => $valorOriginal) {
                if (isset($refinados[$clave]) && is_string($refinados[$clave])) {
                    $nuevo = trim($refinados[$clave]);
                    if ($nuevo !== '') {
                        $resultado[$clave] = $nuevo;
                    }
                }
            }

            return $resultado;
        } catch (Throwable $e) {
            return $campos;
        }
    }
}