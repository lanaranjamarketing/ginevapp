<?php
namespace App\Controllers;

use App\Config\Database;
use PDO;
use Exception;

class AuthController {

    private static function asegurarTablas($pdo) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `gm_otp_codes` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `whatsapp` varchar(30) NOT NULL,
            `codigo` varchar(10) NOT NULL,
            `expira_en` datetime NOT NULL,
            PRIMARY KEY (`id`),
            KEY `whatsapp_idx` (`whatsapp`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS `gm_configuracion` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `clave` varchar(100) NOT NULL UNIQUE,
            `valor` text NOT NULL,
            `descripcion` varchar(255) DEFAULT NULL,
            `actualizado_en` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `clave_idx` (`clave`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

        $stmtCheck = $pdo->query("SELECT COUNT(*) FROM `gm_configuracion` WHERE `clave` = 'evolution_url'");
        if ((int)$stmtCheck->fetchColumn() === 0) {
            $ins = $pdo->prepare("INSERT IGNORE INTO `gm_configuracion` (`clave`, `valor`, `descripcion`) VALUES (?, ?, ?)");
            $defaults = [
                ['evolution_url', 'https://auto-evolution-api.tidwyf.easypanel.host', 'Server URL (Evolution API)'],
                ['evolution_instance', 'la naranja', 'Instancia de Evolution API'],
                ['evolution_apikey', '429683C4C977415CAAFCCE10F7D57E11', 'API Key de Evolution API'],
                ['whatsapp_plantilla_otp', 'Su código de acceso es: {codigo}', 'Plantilla del Mensaje OTP'],
                ['theme_primary', '#C2186B', 'Color Primario'],
                ['theme_primary_dark', '#4A0E2E', 'Color Oscuro'],
                ['theme_secondary', '#F45D5D', 'Color Secundario'],
                ['theme_background', '#FDF6F8', 'Color de Fondo'],
                ['theme_surface', '#FFFFFF', 'Color de Tarjetas'],
                ['theme_text_primary', '#2D1422', 'Color de Texto Principal'],
                ['theme_text_secondary', '#7A5C6B', 'Color de Texto Secundario']
            ];
            foreach ($defaults as $row) {
                $ins->execute([$row[0], $row[1], $row[2]]);
            }
        }
    }

    private static function obtenerConfigEvolution($pdo) {
        self::asegurarTablas($pdo);
        $stmt = $pdo->query("SELECT `clave`, `valor` FROM `gm_configuracion` WHERE `clave` IN ('evolution_url', 'evolution_instance', 'evolution_apikey', 'whatsapp_plantilla_otp', 'whatsapp_otp_activo', 'otp_expiracion_minutos')");
        $config = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $config[$row['clave']] = $row['valor'];
        }
        return $config;
    }

    public static function obtenerTema() {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            $stmt = $pdo->query("SELECT `clave`, `valor` FROM `gm_configuracion` WHERE `clave` LIKE 'theme_%'");
            $tema = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $tema[$row['clave']] = $row['valor'];
            }
            echo json_encode([
                "status" => "success",
                "data"   => $tema
            ], JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    private static function enviarWhatsApp($pdo, $whatsapp, $mensaje) {
        $config = self::obtenerConfigEvolution($pdo);

        if (isset($config['whatsapp_otp_activo']) && trim((string)$config['whatsapp_otp_activo']) === '0') {
            throw new Exception("El envío de códigos OTP por WhatsApp está desactivado en la configuración del sistema.");
        }

        $envUrl      = trim((string)(getenv('EVOLUTION_URL') ?: ''));
        $envInstance = trim((string)(getenv('EVOLUTION_INSTANCE') ?: ''));
        $envApiKey   = trim((string)(getenv('EVOLUTION_APIKEY') ?: ''));

        $cfgUrl      = trim((string)($config['evolution_url'] ?? ''));
        $cfgInstance = trim((string)($config['evolution_instance'] ?? ''));
        $cfgApiKey   = trim((string)($config['evolution_apikey'] ?? ''));

        $serverUrl = $cfgUrl !== '' ? $cfgUrl : $envUrl;
        $instance  = $cfgInstance !== '' ? $cfgInstance : $envInstance;
        $apiKey    = $cfgApiKey !== '' ? $cfgApiKey : $envApiKey;

        if ($serverUrl === '' || $instance === '' || $apiKey === '') {
            throw new Exception("Los parámetros de Evolution API no están configurados en la base de datos.");
        }

        $endpoint = rtrim($serverUrl, '/') . '/message/sendText/' . rawurlencode($instance);

        $payload = json_encode([
            'number'  => $whatsapp,
            'text'    => $mensaje,
            'options' => [
                'delay'       => 1200,
                'presence'    => 'composing',
                'linkPreview' => false
            ]
        ]);

        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'apikey: ' . $apiKey
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($curlErr) {
            throw new Exception("Error de conexión con Evolution API: " . $curlErr);
        }

        if ($httpCode !== 200 && $httpCode !== 201) {
            throw new Exception("Evolution API respondió con error (HTTP $httpCode): " . $response);
        }

        return json_decode($response, true);
    }

    /**
     * POST /api/auth/enviar-otp
     */
    public static function enviarOtp($input) {
        try {
            $identificador = trim((string)($input['identificador'] ?? $input['whatsapp'] ?? ''));

            if ($identificador === '') {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "Debe ingresar su número de WhatsApp o cédula."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $soloDigitos = preg_replace('/[^0-9]/', '', $identificador);
            $busquedaWa  = $soloDigitos !== '' ? $soloDigitos : $identificador;

            $pdo = Database::conectar();
            $config = self::obtenerConfigEvolution($pdo);

            $stmt = $pdo->prepare("
                SELECT id, user_id, nombre, apellido, whatsapp, rol_medico 
                FROM gm_usuarios_extendidos 
                WHERE REPLACE(REPLACE(whatsapp, '+', ''), ' ', '') = ? 
                   OR whatsapp = ? 
                   OR cedula = ? 
                LIMIT 1
            ");
            $stmt->execute([
                $busquedaWa,
                $identificador,
                $identificador
            ]);
            $usuario = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$usuario) {
                http_response_code(404);
                echo json_encode(["status" => "error", "mensaje" => "El número de WhatsApp o cédula no se encuentra registrado en el sistema."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $whatsappDestino = preg_replace('/[^0-9]/', '', (string)$usuario['whatsapp']);
            if ($whatsappDestino === '') {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "El usuario registrado no tiene un número de WhatsApp válido asociado."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $minutosExp = max(1, (int)($config['otp_expiracion_minutos'] ?? 10));
            $codigoOtp  = str_pad((string)random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
            $expiraEn   = date('Y-m-d H:i:s', strtotime("+{$minutosExp} minutes"));

            $pdo->prepare("DELETE FROM gm_otp_codes WHERE whatsapp = ?")->execute([$whatsappDestino]);
            $ins = $pdo->prepare("INSERT INTO gm_otp_codes (whatsapp, codigo, expira_en) VALUES (?, ?, ?)");
            $ins->execute([$whatsappDestino, $codigoOtp, $expiraEn]);

            $plantilla = ($config['whatsapp_plantilla_otp'] ?? '') !== ''
                ? $config['whatsapp_plantilla_otp']
                : 'Su código de acceso es: {codigo}';
            $mensaje   = str_replace('{codigo}', $codigoOtp, $plantilla);

            self::enviarWhatsApp($pdo, $whatsappDestino, $mensaje);

            $waOculto = substr($whatsappDestino, 0, 4) . '****' . substr($whatsappDestino, -3);

            echo json_encode([
                "status"          => "success",
                "mensaje"         => "Código OTP enviado con éxito a su WhatsApp.",
                "whatsapp"        => $whatsappDestino,
                "whatsapp_oculto" => $waOculto,
                "expira_segundos" => $minutosExp * 60
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/auth/verificar-otp
     */
    public static function verificarOtp($input) {
        try {
            $whatsapp = preg_replace('/[^0-9]/', '', trim((string)($input['whatsapp'] ?? '')));
            $codigo   = trim((string)($input['codigo'] ?? ''));

            if ($whatsapp === '' || $codigo === '') {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "El número de WhatsApp y el código OTP son obligatorios."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            self::asegurarTablas($pdo);

            $stmt = $pdo->prepare("SELECT id, expira_en FROM gm_otp_codes WHERE whatsapp = ? AND codigo = ? ORDER BY id DESC LIMIT 1");
            $stmt->execute([$whatsapp, $codigo]);
            $registroOtp = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$registroOtp) {
                http_response_code(401);
                echo json_encode(["status" => "error", "mensaje" => "El código de acceso es incorrecto."], JSON_UNESCAPED_UNICODE);
                return;
            }

            if (strtotime($registroOtp['expira_en']) < time()) {
                $pdo->prepare("DELETE FROM gm_otp_codes WHERE id = ?")->execute([(int)$registroOtp['id']]);
                http_response_code(401);
                echo json_encode(["status" => "error", "mensaje" => "El código ha expirado. Solicite uno nuevo."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo->prepare("DELETE FROM gm_otp_codes WHERE whatsapp = ?")->execute([$whatsapp]);

            $userStmt = $pdo->prepare("SELECT * FROM gm_usuarios_extendidos WHERE REPLACE(REPLACE(whatsapp, '+', ''), ' ', '') = ? LIMIT 1");
            $userStmt->execute([$whatsapp]);
            $usuario = $userStmt->fetch(PDO::FETCH_ASSOC);

            if (!$usuario) {
                http_response_code(404);
                echo json_encode(["status" => "error", "mensaje" => "No se encontraron datos de perfil asociados a este número."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $token = bin2hex(random_bytes(32));

            echo json_encode([
                "status"  => "success",
                "mensaje" => "Autenticación exitosa.",
                "token"   => $token,
                "usuario" => $usuario
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/auth/registro-enviar-otp
     */
    public static function registroEnviarOtp($input) {
        try {
            $cedula   = trim((string)($input['cedula'] ?? ''));
            $whatsapp = preg_replace('/[^0-9]/', '', trim((string)($input['whatsapp'] ?? '')));

            if ($cedula === '' || $whatsapp === '') {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "El número de identificación y el WhatsApp son obligatorios."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            $config = self::obtenerConfigEvolution($pdo);

            $check = $pdo->prepare("SELECT id FROM gm_usuarios_extendidos WHERE cedula = ? OR REPLACE(REPLACE(whatsapp, '+', ''), ' ', '') = ? LIMIT 1");
            $check->execute([$cedula, $whatsapp]);
            if ($check->fetch()) {
                http_response_code(409);
                echo json_encode(["status" => "error", "mensaje" => "El número de identificación o el WhatsApp ya se encuentran registrados en el sistema."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $minutosExp = max(1, (int)($config['otp_expiracion_minutos'] ?? 10));
            $codigoOtp  = str_pad((string)random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
            $expiraEn   = date('Y-m-d H:i:s', strtotime("+{$minutosExp} minutes"));

            $pdo->prepare("DELETE FROM gm_otp_codes WHERE whatsapp = ?")->execute([$whatsapp]);
            $ins = $pdo->prepare("INSERT INTO gm_otp_codes (whatsapp, codigo, expira_en) VALUES (?, ?, ?)");
            $ins->execute([$whatsapp, $codigoOtp, $expiraEn]);

            $plantilla = ($config['whatsapp_plantilla_otp'] ?? '') !== ''
                ? $config['whatsapp_plantilla_otp']
                : 'Su código de acceso es: {codigo}';
            $mensaje   = str_replace('{codigo}', $codigoOtp, $plantilla);

            self::enviarWhatsApp($pdo, $whatsapp, $mensaje);

            echo json_encode([
                "status"   => "success",
                "mensaje"  => "Por favor, revise su WhatsApp. Le hemos enviado un código de confirmación.",
                "whatsapp" => $whatsapp
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/auth/registro-completar
     */
    public static function registroCompletar($input) {
        try {
            $whatsapp = preg_replace('/[^0-9]/', '', trim((string)($input['whatsapp'] ?? '')));
            $codigo   = trim((string)($input['codigo'] ?? ''));

            if ($whatsapp === '' || $codigo === '') {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "El WhatsApp y el código OTP son obligatorios."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            self::asegurarTablas($pdo);

            $stmt = $pdo->prepare("SELECT id, expira_en FROM gm_otp_codes WHERE whatsapp = ? AND codigo = ? ORDER BY id DESC LIMIT 1");
            $stmt->execute([$whatsapp, $codigo]);
            $regOtp = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$regOtp || strtotime($regOtp['expira_en']) < time()) {
                http_response_code(401);
                echo json_encode(["status" => "error", "mensaje" => "El código de confirmación es incorrecto o ha expirado."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo->prepare("DELETE FROM gm_otp_codes WHERE whatsapp = ?")->execute([$whatsapp]);

            $fNac = trim((string)($input['fecha_nacimiento'] ?? ''));
            $edad = (int)($input['edad'] ?? 0);
            if ($fNac !== '') {
                $nac = new \DateTime($fNac);
                $edad = (new \DateTime())->diff($nac)->y;
            }

            $maxUid = (int)$pdo->query("SELECT COALESCE(MAX(user_id), 1000) FROM gm_usuarios_extendidos")->fetchColumn();
            $nuevoUserId = $maxUid + 1;

            $sql = "INSERT INTO gm_usuarios_extendidos 
                    (user_id, tipo_identificacion, cedula, whatsapp, nombre, segundo_nombre, apellido, segundo_apellido, edad, sexo, fecha_nacimiento, email, rol_medico) 
                    VALUES 
                    (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'gm_paciente')";

            $pdo->prepare($sql)->execute([
                $nuevoUserId,
                trim((string)($input['tipo_identificacion'] ?? 'V')),
                trim((string)($input['cedula'] ?? '')),
                $whatsapp,
                trim((string)($input['nombre'] ?? '')),
                !empty($input['segundo_nombre']) ? trim((string)$input['segundo_nombre']) : null,
                trim((string)($input['apellido'] ?? '')),
                !empty($input['segundo_apellido']) ? trim((string)$input['segundo_apellido']) : null,
                $edad,
                trim((string)($input['sexo'] ?? 'Femenino')),
                $fNac !== '' ? $fNac : null,
                trim((string)($input['email'] ?? ''))
            ]);

            $nuevoId = $pdo->lastInsertId();
            $userStmt = $pdo->prepare("SELECT * FROM gm_usuarios_extendidos WHERE id = ? LIMIT 1");
            $userStmt->execute([(int)$nuevoId]);
            $usuario = $userStmt->fetch(PDO::FETCH_ASSOC);

            http_response_code(201);
            echo json_encode([
                "status"  => "success",
                "mensaje" => "¡Registro completado exitosamente!",
                "token"   => bin2hex(random_bytes(32)),
                "usuario" => $usuario
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }
}