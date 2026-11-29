<?php
namespace App\Controllers;

use App\Config\Database;
use PDO;
use Exception;

class RegistroMedicoPublicoController {

    public static function asegurarEsquemaSuscripciones(PDO $pdo): void {
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `gm_suscripciones_medicos` (
                    `id` mediumint(9) NOT NULL AUTO_INCREMENT,
                    `medico_id` bigint(20) NOT NULL,
                    `plan_nombre` varchar(100) NOT NULL DEFAULT 'Plan Básico',
                    `precio_usd` decimal(10,2) NOT NULL DEFAULT 25.00,
                    `duracion_dias` int(4) NOT NULL DEFAULT 30,
                    `es_trial` tinyint(1) NOT NULL DEFAULT 1,
                    `dias_trial` int(4) NOT NULL DEFAULT 30,
                    `fecha_inicio` date NOT NULL,
                    `fecha_vencimiento` date NOT NULL,
                    `estado` varchar(30) NOT NULL DEFAULT 'trial_activo',
                    `metodo_pago` varchar(80) DEFAULT 'prueba_gratuita',
                    `referencia_pago` varchar(100) DEFAULT '',
                    `fecha_creacion` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    INDEX `idx_susc_medico` (`medico_id`, `estado`),
                    INDEX `idx_susc_venc` (`fecha_vencimiento`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `gm_otp_codigos` (
                    `id` mediumint(9) NOT NULL AUTO_INCREMENT,
                    `identificador` varchar(120) NOT NULL,
                    `codigo` varchar(10) NOT NULL,
                    `expira_en` datetime NOT NULL,
                    `usado` tinyint(1) NOT NULL DEFAULT 0,
                    `fecha_creacion` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    INDEX `idx_otp_ident` (`identificador`, `usado`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");

            $cols = $pdo->query("SHOW COLUMNS FROM gm_usuarios_extendidos")->fetchAll(PDO::FETCH_COLUMN);
            $columnasNuevas = [
                'segundo_nombre'   => "VARCHAR(100) DEFAULT NULL",
                'segundo_apellido' => "VARCHAR(100) DEFAULT NULL",
                'ocupacion'        => "VARCHAR(150) DEFAULT NULL",
                'sacs_verificado'  => "TINYINT(1) NOT NULL DEFAULT 0",
                'rif'              => "VARCHAR(30) DEFAULT NULL",
            ];
            foreach ($columnasNuevas as $col => $def) {
                if (!in_array($col, $cols, true)) {
                    $pdo->exec("ALTER TABLE gm_usuarios_extendidos ADD COLUMN `{$col}` {$def}");
                }
            }
        } catch (Exception $e) {}
    }

    /**
     * Divide una cadena de nombres o apellidos en [primero, segundo] respetando espacios y partículas (De, Del, La, Los, San).
     */
    private static function separarPrimeroYSegundo(string $texto): array {
        $limpio = trim(preg_replace('/\s+/', ' ', $texto));
        if ($limpio === '') {
            return ['', ''];
        }
        $tokens = explode(' ', $limpio);
        if (count($tokens) === 1) {
            return [$tokens[0], ''];
        }

        $particulas = ['DE', 'DEL', 'LA', 'LAS', 'LOS', 'SAN', 'SANTA', 'MC', 'MAC', 'VAN', 'VON'];
        $primerGrupo = [$tokens[0]];
        $idx = 1;

        // Si el primer token es una partícula (ej. "DE LA CRUZ"), agrupar hasta el primer sustantivo
        if (in_array(mb_strtoupper($tokens[0], 'UTF-8'), $particulas, true)) {
            while ($idx < count($tokens)) {
                $primerGrupo[] = $tokens[$idx];
                $esPart = in_array(mb_strtoupper($tokens[$idx], 'UTF-8'), $particulas, true);
                $idx++;
                if (!$esPart) {
                    break;
                }
            }
        }

        $primero = implode(' ', $primerGrupo);
        $segundo = implode(' ', array_slice($tokens, $idx));

        return [$primero, $segundo];
    }

    private static function normalizarWhatsapp(string $codigoPais, string $telefono): string {
        $cod = preg_replace('/\D+/', '', $codigoPais);
        if ($cod === '') {
            $cod = '58';
        }
        $num = preg_replace('/\D+/', '', trim($telefono));
        if (strpos($num, $cod) === 0 && strlen($num) > strlen($cod) + 5) {
            $num = substr($num, strlen($cod));
        }
        $num = ltrim($num, '0');
        return $cod . $num;
    }

    private static function curlXajaxSacs(string $url, string $cookieFile, string $method = 'GET', string $rawPostBody = ''): array {
        $headers = [
            'Accept: */*',
            'Accept-Language: es-VE,es;q=0.9',
            'Origin: https://sistemas.sacs.gob.ve',
            'Referer: https://sistemas.sacs.gob.ve/consultas/prfsnal_salud',
        ];
        if (strtoupper($method) === 'POST') {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }

        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_COOKIEJAR      => $cookieFile,
            CURLOPT_COOKIEFILE     => $cookieFile,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/127.0.0.0 Safari/537.36',
            CURLOPT_HTTPHEADER     => $headers,
        ];

        if (strtoupper($method) === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $rawPostBody;
        }

        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        return [
            'body' => $body === false ? '' : (string)$body,
            'code' => $code,
            'err'  => $err,
        ];
    }

    private static function parsearXmlXajaxSacs(string $xmlRespuesta, string $cedulaNumerica): ?array {
        if ($xmlRespuesta === '') {
            return null;
        }

        $decodificado = html_entity_decode($xmlRespuesta, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $decodificado = str_replace(['<![CDATA[', ']]>'], '', $decodificado);

        $userData = null;
        $profData = null;

        if (preg_match('/userTable\s*\(\s*(\{.*?\})\s*\)/is', $decodificado, $mUser)) {
            $jsonUser = json_decode($mUser[1], true);
            if (is_array($jsonUser)) {
                $userData = $jsonUser;
            }
        }

        if (preg_match('/tableProfesion\s*\(\s*(\[\s*\{.*?\}\s*\])\s*\)/is', $decodificado, $mProf)) {
            $jsonProf = json_decode($mProf[1], true);
            if (is_array($jsonProf) && !empty($jsonProf[0]) && is_array($jsonProf[0])) {
                $profData = $jsonProf[0];
            }
        }

        if ($userData === null && $profData === null) {
            if (preg_match_all('/(\{[^{}]*"cedula"\s*:\s*"' . preg_quote($cedulaNumerica, '/') . '"[^{}]*\})/is', $decodificado, $mObjs)) {
                foreach ($mObjs[1] as $rawObj) {
                    $obj = json_decode($rawObj, true);
                    if (!is_array($obj)) continue;
                    if (isset($obj['licencia']) || isset($obj['profesion'])) {
                        $profData = $obj;
                    }
                    if (isset($obj['nombre1']) || isset($obj['nombre']) || isset($obj['apellido1'])) {
                        $userData = $obj;
                    }
                }
            }
        }

        if ($userData === null && $profData === null) {
            return null;
        }

        $rawNom1 = trim((string)($userData['nombre1'] ?? $userData['primer_nombre'] ?? $userData['nombre'] ?? ''));
        $rawNom2 = trim((string)($userData['nombre2'] ?? $userData['segundo_nombre'] ?? ''));
        $rawApe1 = trim((string)($userData['apellido1'] ?? $userData['primer_apellido'] ?? $userData['apellido'] ?? ''));
        $rawApe2 = trim((string)($userData['apellido2'] ?? $userData['segundo_apellido'] ?? ''));

        // Si el SACS envía ambos nombres juntos en nombre1 (ej. "HERIBERT MANUEL") y nombre2 vacío, dividirlos
        if ($rawNom2 === '' && strpos($rawNom1, ' ') !== false) {
            [$nombre1, $nombre2] = self::separarPrimeroYSegundo($rawNom1);
        } else {
            $nombre1 = $rawNom1;
            $nombre2 = $rawNom2;
        }

        // Si el SACS envía ambos apellidos juntos en apellido1 (ej. "SAEZ RODRIGUEZ") y apellido2 vacío, dividirlos
        if ($rawApe2 === '' && strpos($rawApe1, ' ') !== false) {
            [$apellido1, $apellido2] = self::separarPrimeroYSegundo($rawApe1);
        } else {
            $apellido1 = $rawApe1;
            $apellido2 = $rawApe2;
        }

        $licenciaRaw = trim((string)($profData['licencia'] ?? $profData['matricula'] ?? $profData['mpps'] ?? ''));
        $mppsLimpio  = preg_replace('/^MPPS\-?/i', '', $licenciaRaw);
        $ocupacion   = html_entity_decode(trim((string)($profData['profesion'] ?? 'Médico(a) Cirujano(a)')), ENT_QUOTES, 'UTF-8');

        if ($nombre1 === '' && $mppsLimpio === '') {
            return null;
        }

        return [
            'nombre'           => ucwords(mb_strtolower($nombre1, 'UTF-8')),
            'segundo_nombre'   => $nombre2 !== '' ? ucwords(mb_strtolower($nombre2, 'UTF-8')) : '',
            'apellido'         => ucwords(mb_strtolower($apellido1, 'UTF-8')),
            'segundo_apellido' => $apellido2 !== '' ? ucwords(mb_strtolower($apellido2, 'UTF-8')) : '',
            'ocupacion'        => ucwords(mb_strtolower($ocupacion, 'UTF-8')),
            'mpps'             => $mppsLimpio,
            'licencia_sacs'    => $licenciaRaw,
        ];
    }

    private static function consultarPortalSacs(string $tipoCedula, string $cedulaNumerica): array {
        $urlBase = 'https://sistemas.sacs.gob.ve/consultas/prfsnal_salud';
        $cookieFile = sys_get_temp_dir() . '/sacs_xajax_' . md5($cedulaNumerica . microtime(true)) . '.txt';
        $tipoUpper = strtoupper($tipoCedula) === 'E' ? 'E' : 'V';
        $cedulaConGuion = $tipoUpper . '-' . $cedulaNumerica;

        $init = self::curlXajaxSacs($urlBase, $cookieFile, 'GET');
        if ($init['body'] === '' || $init['code'] >= 500 || $init['code'] === 0) {
            @unlink($cookieFile);
            return [
                'conectado'  => false,
                'encontrado' => false,
                'mensaje'    => 'El servidor oficial del SACS no responde en este momento. Intente nuevamente en unos minutos.'
            ];
        }

        $htmlInicial = $init['body'];
        $funcionesXajax = [];
        if (preg_match_all('/xajax_([a-zA-Z0-9_]+)/', $htmlInicial, $mFuncs)) {
            $funcionesXajax = array_values(array_unique($mFuncs[1]));
        }

        $candidatas = array_values(array_filter($funcionesXajax, static function ($fn) {
            return !in_array($fn, ['userTable', 'tableProfesion'], true);
        }));

        foreach (['buscarProfesional', 'consultarProfesional', 'buscar', 'consultar', 'getProfesional', 'searchProfesional', 'tipoBusqueda'] as $fnStd) {
            if (!in_array($fnStd, $candidatas, true)) {
                $candidatas[] = $fnStd;
            }
        }

        $xajaxr = (string)round(microtime(true) * 1000);

        foreach ($candidatas as $fnInit) {
            if (preg_match('/(tipo|select|opcion|busq)/i', $fnInit)) {
                $bodyTipo = 'xajax=' . rawurlencode($fnInit)
                    . '&xajaxr=' . $xajaxr
                    . '&xajaxargs[]=' . rawurlencode('1');
                self::curlXajaxSacs($urlBase, $cookieFile, 'POST', $bodyTipo);
                break;
            }
        }

        foreach ($candidatas as $fnConsulta) {
            if (in_array($fnConsulta, ['userTable', 'tableProfesion'], true)) {
                continue;
            }

            $payloadsArgs = [
                'xajax=' . rawurlencode($fnConsulta)
                    . '&xajaxr=' . $xajaxr
                    . '&xajaxargs[]=' . rawurlencode('1')
                    . '&xajaxargs[]=' . rawurlencode($cedulaConGuion),
                'xajax=' . rawurlencode($fnConsulta)
                    . '&xajaxr=' . $xajaxr
                    . '&xajaxargs[]=' . rawurlencode($cedulaConGuion),
                'xajax=' . rawurlencode($fnConsulta)
                    . '&xajaxr=' . $xajaxr
                    . '&xajaxargs[]=' . rawurlencode($tipoUpper)
                    . '&xajaxargs[]=' . rawurlencode($cedulaNumerica),
                'xajax=' . rawurlencode($fnConsulta)
                    . '&xajaxr=' . $xajaxr
                    . '&xajaxargs[]=' . rawurlencode(json_encode([
                        'tipo'         => '1',
                        'nacionalidad' => $tipoUpper,
                        'numero'       => $cedulaConGuion,
                        'cedula'       => $cedulaConGuion,
                    ])),
            ];

            foreach ($payloadsArgs as $rawBody) {
                $resp = self::curlXajaxSacs($urlBase, $cookieFile, 'POST', $rawBody);
                if ($resp['code'] === 200 && $resp['body'] !== '') {
                    $parsed = self::parsearXmlXajaxSacs($resp['body'], $cedulaNumerica);
                    if ($parsed !== null) {
                        @unlink($cookieFile);
                        return array_merge([
                            'conectado'  => true,
                            'encontrado' => true,
                        ], $parsed);
                    }
                }
            }
        }

        @unlink($cookieFile);

        return [
            'conectado'  => true,
            'encontrado' => false,
            'mensaje'    => 'Tu documento de identidad no pertenece a un médico acreditado en Venezuela.'
        ];
    }

    /**
     * POST /api/publico/registro-medico/validar-sacs
     */
    public static function validarMedicoSacs($input = null) {
        try {
            if ($input === null) {
                $input = json_decode(file_get_contents('php://input'), true) ?: [];
            }

            $pais = trim((string)($input['pais'] ?? 'Venezuela'));
            $tipoId = strtoupper(trim((string)($input['tipo_identificacion'] ?? 'V')));
            $cedulaRaw = trim((string)($input['cedula'] ?? ''));
            $cedulaLimpia = preg_replace('/[^0-9A-Za-z]/', '', $cedulaRaw);

            if ($cedulaLimpia === '') {
                http_response_code(400);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "Debe ingresar un número de documento de identidad válido."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            self::asegurarEsquemaSuscripciones($pdo);

            $stmtDup = $pdo->prepare("SELECT id, rol_medico FROM gm_usuarios_extendidos WHERE cedula = :ced LIMIT 1");
            $stmtDup->execute([':ced' => $cedulaLimpia]);
            $existente = $stmtDup->fetch(PDO::FETCH_ASSOC);

            if ($existente && in_array(strtolower((string)$existente['rol_medico']), ['medico', 'gm_medico'], true)) {
                http_response_code(409);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "Ya existe una cuenta médica registrada con este documento de identidad."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            if (mb_strtolower($pais, 'UTF-8') === 'venezuela') {
                $cedulaNumerica = preg_replace('/\D+/', '', $cedulaLimpia);
                if (strlen($cedulaNumerica) < 5 || strlen($cedulaNumerica) > 10) {
                    http_response_code(400);
                    echo json_encode([
                        "status"  => "error",
                        "mensaje" => "La cédula venezolana debe contener entre 5 y 10 dígitos numéricos."
                    ], JSON_UNESCAPED_UNICODE);
                    return;
                }

                $resSacs = self::consultarPortalSacs($tipoId, $cedulaNumerica);

                if (!$resSacs['conectado']) {
                    http_response_code(503);
                    echo json_encode([
                        "status"          => "error",
                        "sacs_verificado" => false,
                        "mensaje"         => $resSacs['mensaje'] ?? 'No se pudo conectar con el portal oficial del SACS.'
                    ], JSON_UNESCAPED_UNICODE);
                    return;
                }

                if (!$resSacs['encontrado']) {
                    http_response_code(422);
                    echo json_encode([
                        "status"          => "error",
                        "sacs_verificado" => false,
                        "mensaje"         => "Tu documento de identidad no pertenece a un médico acreditado en Venezuela."
                    ], JSON_UNESCAPED_UNICODE);
                    return;
                }

                echo json_encode([
                    "status"          => "success",
                    "sacs_verificado" => true,
                    "mensaje"         => "Profesional Verificado y Acreditado",
                    "data"            => [
                        "pais"                => "Venezuela",
                        "tipo_identificacion" => $tipoId,
                        "cedula"              => $cedulaNumerica,
                        "nombre"              => $resSacs['nombre'] ?? '',
                        "segundo_nombre"      => $resSacs['segundo_nombre'] ?? '',
                        "apellido"            => $resSacs['apellido'] ?? '',
                        "segundo_apellido"    => $resSacs['segundo_apellido'] ?? '',
                        "ocupacion"           => $resSacs['ocupacion'] ?? 'Médico(a) Cirujano(a)',
                        "mpps"                => $resSacs['mpps'] ?? ''
                    ]
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            echo json_encode([
                "status"          => "success",
                "sacs_verificado" => false,
                "mensaje"         => "Profesional Verificado y Acreditado",
                "data"            => [
                    "pais"                => $pais,
                    "tipo_identificacion" => $tipoId,
                    "cedula"              => $cedulaLimpia,
                    "nombre"              => "",
                    "segundo_nombre"      => "",
                    "apellido"            => "",
                    "segundo_apellido"    => "",
                    "ocupacion"           => "",
                    "mpps"                => ""
                ]
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    private static function obtenerConfigEvolution(PDO $pdo): array {
        $url = trim((string)(getenv('EVOLUTION_API_URL') ?: getenv('EVO_URL') ?: ''));
        $key = trim((string)(getenv('EVOLUTION_API_KEY') ?: getenv('EVO_APIKEY') ?: ''));
        $inst = trim((string)(getenv('EVOLUTION_INSTANCE') ?: getenv('EVO_INSTANCE') ?: ''));

        $tablasCandidatas = ['gm_configuracion', 'gm_whatsapp_config', 'gm_ajustes', 'gm_opciones'];
        foreach ($tablasCandidatas as $tabla) {
            if ($url !== '' && $key !== '' && $inst !== '') {
                break;
            }
            try {
                $existe = $pdo->query("SHOW TABLES LIKE '{$tabla}'")->fetchColumn();
                if (!$existe) continue;

                $row = $pdo->query("SELECT * FROM `{$tabla}` LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    foreach ($row as $k => $v) {
                        $kl = strtolower((string)$k);
                        $vs = trim((string)$v);
                        if ($vs === '') continue;
                        if ($url === '' && (strpos($kl, 'evolution_url') !== false || strpos($kl, 'evo_url') !== false || strpos($kl, 'evolution_api_url') !== false || (strpos($kl, 'url') !== false && strpos($vs, 'http') === 0))) {
                            $url = $vs;
                        }
                        if ($key === '' && (strpos($kl, 'apikey') !== false || strpos($kl, 'api_key') !== false || strpos($kl, 'token') !== false)) {
                            $key = $vs;
                        }
                        if ($inst === '' && (strpos($kl, 'instance') !== false || strpos($kl, 'instancia') !== false)) {
                            $inst = $vs;
                        }
                    }
                }

                $cols = $pdo->query("SHOW COLUMNS FROM `{$tabla}`")->fetchAll(PDO::FETCH_COLUMN);
                if (in_array('clave', $cols, true) && in_array('valor', $cols, true)) {
                    $kv = $pdo->query("SELECT clave, valor FROM `{$tabla}`")->fetchAll(PDO::FETCH_KEY_PAIR);
                    foreach ($kv as $k => $v) {
                        $kl = strtolower((string)$k);
                        $vs = trim((string)$v);
                        if ($vs === '') continue;
                        if ($url === '' && (strpos($kl, 'evolution') !== false || strpos($kl, 'evo') !== false) && strpos($kl, 'url') !== false) {
                            $url = $vs;
                        }
                        if ($key === '' && (strpos($kl, 'evolution') !== false || strpos($kl, 'evo') !== false) && (strpos($kl, 'key') !== false || strpos($kl, 'token') !== false)) {
                            $key = $vs;
                        }
                        if ($inst === '' && (strpos($kl, 'evolution') !== false || strpos($kl, 'evo') !== false) && (strpos($kl, 'inst') !== false)) {
                            $inst = $vs;
                        }
                    }
                }
            } catch (Exception $e) {}
        }

        return [
            'url'      => rtrim($url, '/'),
            'apikey'   => $key,
            'instance' => $inst,
        ];
    }

    /**
     * POST /api/publico/registro-medico/enviar-otp
     */
    public static function enviarOtpMedico($input = null) {
        try {
            date_default_timezone_set('America/Caracas');
            if ($input === null) {
                $input = json_decode(file_get_contents('php://input'), true) ?: [];
            }

            $codigoPais = trim((string)($input['codigo_pais'] ?? '58'));
            $telefono   = trim((string)($input['whatsapp'] ?? ''));
            $email      = trim((string)($input['email'] ?? ''));
            $cedula     = preg_replace('/[^0-9A-Za-z]/', '', (string)($input['cedula'] ?? ''));

            $whatsappNorm = self::normalizarWhatsapp($codigoPais, $telefono);
            if (strlen($whatsappNorm) < 9) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "Ingrese un número de WhatsApp válido."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            self::asegurarEsquemaSuscripciones($pdo);

            $stmtCheck = $pdo->prepare("SELECT id, cedula FROM gm_usuarios_extendidos WHERE whatsapp = :wa OR (email = :em AND email != '') LIMIT 1");
            $stmtCheck->execute([':wa' => $whatsappNorm, ':em' => $email]);
            $dup = $stmtCheck->fetch(PDO::FETCH_ASSOC);
            if ($dup && $dup['cedula'] !== $cedula) {
                http_response_code(409);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "El número de WhatsApp o correo electrónico ya se encuentra asociado a otra cuenta."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $codigo = (string)random_int(100000, 999999);
            $expira = date('Y-m-d H:i:s', strtotime('+15 minutes'));

            $pdo->prepare("UPDATE gm_otp_codigos SET usado = 1 WHERE identificador = :id")->execute([':id' => $whatsappNorm]);
            $pdo->prepare("INSERT INTO gm_otp_codigos (identificador, codigo, expira_en, usado) VALUES (:id, :cod, :exp, 0)")
                ->execute([':id' => $whatsappNorm, ':cod' => $codigo, ':exp' => $expira]);

            $enviado = false;
            $detalleError = '';

            if (class_exists('\App\Controllers\AuthController') && method_exists('\App\Controllers\AuthController', 'enviarMensajeWhatsapp')) {
                try {
                    $mensajeWa = "🩺 *GinevApp - Registro de Médicos*\n\nTu código de verificación es: *{$codigo}*\n\nExpira en 15 minutos. Incluye *30 días de prueba gratuita* en tu Plan Básico.";
                    $enviado = (bool)\App\Controllers\AuthController::enviarMensajeWhatsapp($whatsappNorm, $mensajeWa);
                } catch (Exception $e) {
                    $detalleError = $e->getMessage();
                }
            }

            if (!$enviado) {
                $evo = self::obtenerConfigEvolution($pdo);
                if ($evo['url'] !== '' && $evo['apikey'] !== '' && $evo['instance'] !== '') {
                    $mensajeWa = "🩺 *GinevApp - Registro de Médicos*\n\nTu código de verificación es: *{$codigo}*\n\nExpira en 15 minutos. Incluye *30 días de prueba gratuita* en tu Plan Básico.";
                    $endpoint = $evo['url'] . '/message/sendText/' . rawurlencode($evo['instance']);

                    $ch = curl_init($endpoint);
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_POST           => true,
                        CURLOPT_TIMEOUT        => 18,
                        CURLOPT_SSL_VERIFYPEER => false,
                        CURLOPT_SSL_VERIFYHOST => false,
                        CURLOPT_HTTPHEADER     => [
                            'Content-Type: application/json',
                            'apikey: ' . $evo['apikey']
                        ],
                        CURLOPT_POSTFIELDS     => json_encode([
                            'number'  => $whatsappNorm,
                            'text'    => $mensajeWa,
                            'options' => ['delay' => 1000, 'presence' => 'composing']
                        ], JSON_UNESCAPED_UNICODE)
                    ]);
                    $resWa  = curl_exec($ch);
                    $codeWa = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $errWa  = curl_error($ch);
                    curl_close($ch);

                    $enviado = ($resWa !== false && $codeWa >= 200 && $codeWa < 300);
                    if (!$enviado) {
                        $detalleError = $errWa ?: "Evolution API HTTP {$codeWa}";
                    }
                } else {
                    $detalleError = 'Instancia de WhatsApp (Evolution API) no configurada en el servidor.';
                }
            }

            if (!$enviado) {
                http_response_code(502);
                echo json_encode([
                    "status"   => "error",
                    "whatsapp" => $whatsappNorm,
                    "mensaje"  => "No se pudo enviar el código OTP al +" . $whatsappNorm . ". Verifique que el número tenga WhatsApp activo. (" . $detalleError . ")"
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            echo json_encode([
                "status"     => "success",
                "whatsapp"   => $whatsappNorm,
                "enviado_wa" => true,
                "mensaje"    => "Código de verificación enviado a tu WhatsApp (+" . $whatsappNorm . ")."
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    private static function generarSlugBiolink(PDO $pdo, string $sexo, string $nombre, string $apellido, int $medicoId): string {
        $prefijo = (strtolower(trim($sexo)) === 'femenino' || strtolower(trim($sexo)) === 'f') ? 'dra' : 'dr';
        $base = $prefijo . '-' . $nombre . '-' . $apellido;
        $base = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $base) ?: $base;
        $base = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $base));
        $base = trim($base, '-');
        if ($base === '') {
            $base = 'especialista-' . $medicoId;
        }

        $slugFinal = $base;
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM gm_medico_meta WHERE meta_key IN ('biolink_slug', 'slug') AND meta_value = :sl");
            $stmt->execute([':sl' => $slugFinal]);
            if ((int)$stmt->fetchColumn() > 0) {
                $slugFinal = $base . '-' . $medicoId;
            }
        } catch (Exception $e) {
            $slugFinal = $base . '-' . $medicoId;
        }
        return $slugFinal;
    }

    private static function guardarMetaMedico(PDO $pdo, int $medicoId, string $key, string $value): void {
        if ($value === '') return;
        $stmtDel = $pdo->prepare("DELETE FROM gm_medico_meta WHERE medico_id = :mid AND meta_key = :k");
        $stmtDel->execute([':mid' => $medicoId, ':k' => $key]);
        $stmtIns = $pdo->prepare("INSERT INTO gm_medico_meta (medico_id, meta_key, meta_value) VALUES (:mid, :k, :v)");
        $stmtIns->execute([':mid' => $medicoId, ':k' => $key, ':v' => $value]);
    }

    /**
     * POST /api/publico/registro-medico/completar
     */
    public static function completarRegistroMedico($input = null) {
        $pdo = null;
        try {
            date_default_timezone_set('America/Caracas');
            if ($input === null) {
                $input = json_decode(file_get_contents('php://input'), true) ?: [];
            }

            $pais            = trim((string)($input['pais'] ?? 'Venezuela'));
            $tipoId          = strtoupper(trim((string)($input['tipo_identificacion'] ?? 'V')));
            $cedula          = preg_replace('/[^0-9A-Za-z]/', '', (string)($input['cedula'] ?? ''));
            $nombre          = trim((string)($input['nombre'] ?? ''));
            $segundoNombre   = trim((string)($input['segundo_nombre'] ?? ''));
            $apellido        = trim((string)($input['apellido'] ?? ''));
            $segundoApellido = trim((string)($input['segundo_apellido'] ?? ''));
            $sexo            = trim((string)($input['sexo'] ?? 'Femenino'));
            $fechaNac        = trim((string)($input['fecha_nacimiento'] ?? ''));
            $ocupacion       = trim((string)($input['ocupacion'] ?? ''));
            $especialidad    = trim((string)($input['especialidad'] ?? ''));
            $universidad     = trim((string)($input['universidad'] ?? ''));
            $mpps            = trim((string)($input['mpps'] ?? ''));
            $cmm             = trim((string)($input['cmm'] ?? ''));
            $rifTipo         = strtoupper(trim((string)($input['rif_tipo'] ?? '')));
            $rifNumero       = preg_replace('/\D+/', '', (string)($input['rif_numero'] ?? ''));
            $rifRaw          = strtoupper(trim((string)($input['rif'] ?? '')));
            $rif             = $rifNumero !== '' ? (($rifTipo !== '' ? $rifTipo : 'V') . '-' . $rifNumero) : $rifRaw;
            $email           = trim((string)($input['email'] ?? ''));
            $codigoPais      = trim((string)($input['codigo_pais'] ?? '58'));
            $whatsapp        = self::normalizarWhatsapp($codigoPais, (string)($input['whatsapp'] ?? ''));
            $codigoOtp       = trim((string)($input['codigo_otp'] ?? ''));
            $sacsVerif       = !empty($input['sacs_verificado']) ? 1 : 0;

            if ($cedula === '' || $nombre === '' || $apellido === '' || $ocupacion === '' || $especialidad === '' || $mpps === '' || $whatsapp === '' || $codigoOtp === '') {
                http_response_code(400);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "Complete todos los campos obligatorios (Nombre, Apellido, Profesión/Ocupación, Especialidad, MPPS, WhatsApp y Código OTP)."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            if (mb_strtolower($pais, 'UTF-8') === 'venezuela' && $sacsVerif !== 1) {
                http_response_code(403);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "Tu documento de identidad no pertenece a un médico acreditado en Venezuela."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            self::asegurarEsquemaSuscripciones($pdo);

            $stmtOtp = $pdo->prepare("
                SELECT id FROM gm_otp_codigos
                WHERE identificador = :wa AND codigo = :cod AND usado = 0 AND expira_en >= :ahora
                ORDER BY id DESC LIMIT 1
            ");
            $stmtOtp->execute([
                ':wa'    => $whatsapp,
                ':cod'   => $codigoOtp,
                ':ahora' => date('Y-m-d H:i:s')
            ]);
            $otpId = (int)$stmtOtp->fetchColumn();
            if ($otpId <= 0) {
                http_response_code(401);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "El código OTP es inválido o ha expirado. Solicite uno nuevo."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $stmtDup = $pdo->prepare("SELECT id, user_id, rol_medico FROM gm_usuarios_extendidos WHERE cedula = :ced OR whatsapp = :wa LIMIT 1");
            $stmtDup->execute([':ced' => $cedula, ':wa' => $whatsapp]);
            $regPrevio = $stmtDup->fetch(PDO::FETCH_ASSOC);
            if ($regPrevio && in_array(strtolower((string)$regPrevio['rol_medico']), ['medico', 'gm_medico'], true)) {
                http_response_code(409);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "Este médico ya se encuentra registrado en el sistema."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo->beginTransaction();

            $pdo->prepare("UPDATE gm_otp_codigos SET usado = 1 WHERE id = :id")->execute([':id' => $otpId]);

            $edad = 30;
            if ($fechaNac !== '' && strtotime($fechaNac) !== false) {
                $dtNac = new \DateTime($fechaNac);
                $dtHoy = new \DateTime(date('Y-m-d'));
                $edad = max(18, $dtHoy->diff($dtNac)->y);
            } else {
                $fechaNac = null;
            }

            $maxUserId = (int)$pdo->query("SELECT COALESCE(MAX(user_id), 100) FROM gm_usuarios_extendidos")->fetchColumn();
            $nuevoUserId = $maxUserId + 1;

            $sqlIns = "INSERT INTO gm_usuarios_extendidos (
                user_id, tipo_identificacion, cedula, whatsapp,
                nombre, segundo_nombre, apellido, segundo_apellido,
                edad, sexo, fecha_nacimiento,
                pais, ocupacion, especialidad, universidad, mpps, cmm, rif,
                email, rol_medico, sacs_verificado
            ) VALUES (
                :uid, :tipo_id, :ced, :wa,
                :nom, :snom, :ape, :sape,
                :edad, :sexo, :fnac,
                :pais, :ocup, :esp, :univ, :mpps, :cmm, :rif,
                :email, 'medico', :sacs
            )";
            $pdo->prepare($sqlIns)->execute([
                ':uid'     => $nuevoUserId,
                ':tipo_id' => $tipoId,
                ':ced'     => $cedula,
                ':wa'      => $whatsapp,
                ':nom'     => $nombre,
                ':snom'    => $segundoNombre,
                ':ape'     => $apellido,
                ':sape'    => $segundoApellido,
                ':edad'    => $edad,
                ':sexo'    => $sexo,
                ':fnac'    => $fechaNac,
                ':pais'    => $pais,
                ':ocup'    => $ocupacion,
                ':esp'     => $especialidad,
                ':univ'    => $universidad,
                ':mpps'    => $mpps,
                ':cmm'     => $cmm,
                ':rif'     => $rif,
                ':email'   => $email,
                ':sacs'    => $sacsVerif
            ]);

            $fechaInicio = date('Y-m-d');
            $fechaVenc   = date('Y-m-d', strtotime('+30 days'));

            $sqlSusc = "INSERT INTO gm_suscripciones_medicos (
                medico_id, plan_nombre, precio_usd, duracion_dias,
                es_trial, dias_trial, fecha_inicio, fecha_vencimiento,
                estado, metodo_pago
            ) VALUES (
                :mid, 'Plan Básico', 25.00, 30,
                1, 30, :fini, :fvenc,
                'trial_activo', 'prueba_gratuita'
            )";
            $pdo->prepare($sqlSusc)->execute([
                ':mid'   => $nuevoUserId,
                ':fini'  => $fechaInicio,
                ':fvenc' => $fechaVenc
            ]);

            $slugBiolink = self::generarSlugBiolink($pdo, $sexo, $nombre, $apellido, $nuevoUserId);
            try {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS `gm_medico_meta` (
                        `id` mediumint(9) NOT NULL AUTO_INCREMENT,
                        `medico_id` bigint(20) NOT NULL,
                        `meta_key` varchar(120) NOT NULL,
                        `meta_value` longtext DEFAULT NULL,
                        PRIMARY KEY (`id`),
                        INDEX `idx_mm_med_key` (`medico_id`, `meta_key`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
                ");
                self::guardarMetaMedico($pdo, $nuevoUserId, 'biolink_slug', $slugBiolink);
                self::guardarMetaMedico($pdo, $nuevoUserId, 'slug', $slugBiolink);
                self::guardarMetaMedico($pdo, $nuevoUserId, 'ocupacion', $ocupacion);
                self::guardarMetaMedico($pdo, $nuevoUserId, 'especialidad', $especialidad);
                self::guardarMetaMedico($pdo, $nuevoUserId, 'universidad', $universidad);
                self::guardarMetaMedico($pdo, $nuevoUserId, 'mpps', $mpps);
                self::guardarMetaMedico($pdo, $nuevoUserId, 'cmm', $cmm);
                self::guardarMetaMedico($pdo, $nuevoUserId, 'rif', $rif);
            } catch (Exception $e) {}

            $pdo->commit();

            $usuarioData = [
                'id'               => $nuevoUserId,
                'user_id'          => $nuevoUserId,
                'nombre'           => $nombre,
                'segundo_nombre'   => $segundoNombre,
                'apellido'         => $apellido,
                'segundo_apellido' => $segundoApellido,
                'cedula'           => $cedula,
                'whatsapp'         => $whatsapp,
                'email'            => $email,
                'sexo'             => $sexo,
                'ocupacion'        => $ocupacion,
                'especialidad'     => $especialidad,
                'universidad'      => $universidad,
                'mpps'             => $mpps,
                'cmm'              => $cmm,
                'rif'              => $rif,
                'rol_medico'       => 'medico',
                'rol'              => 'medico',
                'biolink_slug'     => $slugBiolink,
                'suscripcion'      => [
                    'plan_nombre'       => 'Plan Básico',
                    'precio_usd'        => 25.00,
                    'duracion_dias'     => 30,
                    'es_trial'          => true,
                    'dias_trial'        => 30,
                    'fecha_inicio'      => $fechaInicio,
                    'fecha_vencimiento' => $fechaVenc,
                    'estado'            => 'trial_activo'
                ]
            ];

            http_response_code(201);
            echo json_encode([
                "status"      => "success",
                "mensaje"     => "¡Registro de Médicos completado! Tu prueba gratuita de 30 días del Plan Básico ($25/mes) ya está activa.",
                "token"       => base64_encode('ginevapp_med_' . $nuevoUserId . '_' . time()),
                "usuario"     => $usuarioData,
                "suscripcion" => $usuarioData['suscripcion']
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            if ($pdo && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }
}