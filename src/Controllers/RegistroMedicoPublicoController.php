<?php
namespace App\Controllers;

use App\Config\Database;
use PDO;
use Exception;

class RegistroMedicoPublicoController {

    public static function asegurarEsquemaSuscripciones(PDO $pdo): void {
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `gm_planes` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `nombre` varchar(120) NOT NULL,
                    `descripcion` text DEFAULT NULL,
                    `rol_objetivo` varchar(30) NOT NULL DEFAULT 'gm_medico',
                    `precio_usd` decimal(10,2) NOT NULL DEFAULT 0.00,
                    `duracion_dias` int(5) NOT NULL DEFAULT 30,
                    `limite_pacientes` int(11) NOT NULL DEFAULT 0,
                    `limite_citas_mes` int(11) NOT NULL DEFAULT 0,
                    `limite_asistentes` int(5) NOT NULL DEFAULT 1,
                    `caracteristicas_json` longtext DEFAULT NULL,
                    `destacado` tinyint(1) NOT NULL DEFAULT 0,
                    `estado` varchar(20) NOT NULL DEFAULT 'activo',
                    `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `gm_suscripciones` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `usuario_id` bigint(20) NOT NULL,
                    `plan_id` int(11) NOT NULL,
                    `fecha_inicio` date NOT NULL,
                    `fecha_fin` date NOT NULL,
                    `monto_usd` decimal(10,2) NOT NULL DEFAULT 0.00,
                    `metodo_pago` varchar(60) DEFAULT 'Transferencia / Zelle',
                    `referencia_pago` varchar(120) DEFAULT NULL,
                    `notas` text DEFAULT NULL,
                    `estatus` varchar(30) NOT NULL DEFAULT 'activa',
                    `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    INDEX `idx_suscripcion_usuario` (`usuario_id`),
                    INDEX `idx_suscripcion_plan` (`plan_id`),
                    INDEX `idx_suscripcion_estatus` (`estatus`, `fecha_fin`)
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

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `gm_medico_meta` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `medico_id` INT NOT NULL,
                    `meta_key` VARCHAR(100) NOT NULL,
                    `meta_value` LONGTEXT NULL,
                    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY `idx_medico_key` (`medico_id`, `meta_key`)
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
     * GET /api/publico/registro-medico/planes
     * Devuelve los planes activos creados en el Dashboard Master (gm_planes) para médicos.
     */
    public static function listarPlanesPublicos(): void {
        try {
            $pdo = Database::conectar();
            self::asegurarEsquemaSuscripciones($pdo);

            $stmt = $pdo->query("
                SELECT id, nombre, descripcion, rol_objetivo, precio_usd, duracion_dias,
                       limite_pacientes, limite_citas_mes, limite_asistentes,
                       caracteristicas_json, destacado
                FROM gm_planes
                WHERE estado = 'activo' AND rol_objetivo IN ('gm_medico', 'medico', 'todos')
                ORDER BY destacado DESC, precio_usd ASC, id ASC
            ");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $planes = [];
            foreach ($rows as $r) {
                $caract = [];
                if (!empty($r['caracteristicas_json'])) {
                    $dec = json_decode((string)$r['caracteristicas_json'], true);
                    if (is_array($dec)) {
                        $caract = array_values(array_map('strval', $dec));
                    }
                }
                $planes[] = [
                    'id'                => (int)$r['id'],
                    'nombre'            => (string)$r['nombre'],
                    'descripcion'       => (string)($r['descripcion'] ?? ''),
                    'precio_usd'        => (float)$r['precio_usd'],
                    'duracion_dias'     => (int)$r['duracion_dias'],
                    'limite_pacientes'  => (int)$r['limite_pacientes'],
                    'limite_citas_mes'  => (int)$r['limite_citas_mes'],
                    'limite_asistentes' => (int)$r['limite_asistentes'],
                    'caracteristicas'   => $caract,
                    'destacado'         => ((int)$r['destacado']) === 1,
                    'dias_trial'        => 30,
                ];
            }

            echo json_encode([
                "status" => "success",
                "planes" => $planes
            ], JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * Divide una cadena de nombres o apellidos en [primero, segundo] respetando espacios y partículas.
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

        if ($rawNom2 === '' && strpos($rawNom1, ' ') !== false) {
            [$nombre1, $nombre2] = self::separarPrimeroYSegundo($rawNom1);
        } else {
            $nombre1 = $rawNom1;
            $nombre2 = $rawNom2;
        }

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
        $url  = '';
        $inst = '';
        $key  = '';

        try {
            $cols = $pdo->query("SHOW COLUMNS FROM `gm_configuracion`")->fetchAll(PDO::FETCH_COLUMN);

            if (in_array('clave', $cols, true) && in_array('valor', $cols, true)) {
                $stmt = $pdo->query("
                    SELECT `clave`, `valor`
                    FROM `gm_configuracion`
                    WHERE `clave` IN ('evolution_url', 'evolution_instance', 'evolution_apikey')
                ");
                $kv = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
                $url  = trim((string)($kv['evolution_url'] ?? ''));
                $inst = trim((string)($kv['evolution_instance'] ?? ''));
                $key  = trim((string)($kv['evolution_apikey'] ?? ''));
            }
        } catch (Exception $e) {}

        if ($url === '') {
            $url = trim((string)(getenv('EVOLUTION_URL') ?: getenv('EVOLUTION_API_URL') ?: ''));
        }
        if ($inst === '') {
            $inst = trim((string)(getenv('EVOLUTION_INSTANCE') ?: ''));
        }
        if ($key === '') {
            $key = trim((string)(getenv('EVOLUTION_APIKEY') ?: getenv('EVOLUTION_API_KEY') ?: ''));
        }

        return [
            'url'      => rtrim($url, '/'),
            'instance' => $inst,
            'apikey'   => $key,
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
            $planNombre = trim((string)($input['plan_nombre'] ?? 'Plan Seleccionado'));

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

            $evo = self::obtenerConfigEvolution($pdo);
            if ($evo['url'] !== '' && $evo['apikey'] !== '' && $evo['instance'] !== '') {
                $mensajeWa = "🩺 *GinevApp - Registro de Médicos*\n\nTu código de verificación es: *{$codigo}*\n\nExpira en 15 minutos. Incluye *30 días de prueba gratuita* en tu *{$planNombre}*.";
                $endpoint = $evo['url'] . '/message/sendText/' . rawurlencode($evo['instance']);

                $ch = curl_init($endpoint);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST           => true,
                    CURLOPT_CONNECTTIMEOUT => 8,
                    CURLOPT_TIMEOUT        => 20,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => false,
                    CURLOPT_HTTPHEADER     => [
                        'Content-Type: application/json',
                        'apikey: ' . $evo['apikey']
                    ],
                    CURLOPT_POSTFIELDS     => json_encode([
                        'number'  => $whatsappNorm,
                        'text'    => $mensajeWa,
                        'options' => [
                            'delay'       => 1000,
                            'presence'    => 'composing',
                            'linkPreview' => false
                        ]
                    ], JSON_UNESCAPED_UNICODE)
                ]);
                $resWa  = curl_exec($ch);
                $codeWa = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $errWa  = curl_error($ch);
                curl_close($ch);

                $enviado = ($resWa !== false && $codeWa >= 200 && $codeWa < 300);
                if (!$enviado) {
                    $detalleError = $errWa ?: "Evolution API HTTP {$codeWa}: " . substr((string)$resWa, 0, 150);
                }
            } else {
                $detalleError = 'Faltan evolution_url, evolution_instance o evolution_apikey en gm_configuracion.';
            }

            if (!$enviado) {
                http_response_code(400);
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
        $stmt = $pdo->prepare("
            INSERT INTO `gm_medico_meta` (`medico_id`, `meta_key`, `meta_value`)
            VALUES (:mid, :k, :v)
            ON DUPLICATE KEY UPDATE `meta_value` = VALUES(`meta_value`)
        ");
        $stmt->execute([
            ':mid' => $medicoId,
            ':k'   => $key,
            ':v'   => $value
        ]);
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
            $rifTipo         = strtoupper(trim((string)($input['rif_tipo'] ?? 'V')));
            if (!in_array($rifTipo, ['V', 'E', 'J', 'G'], true)) {
                $rifTipo = 'V';
            }
            $rifNumero       = preg_replace('/\D+/', '', (string)($input['rif_numero'] ?? ''));
            $rifRaw          = strtoupper(trim((string)($input['rif'] ?? '')));
            if ($rifNumero === '' && preg_match('/^([VEJG])\-?(\d+)$/', $rifRaw, $mRif)) {
                $rifTipo   = $mRif[1];
                $rifNumero = $mRif[2];
            }
            $rif             = $rifNumero !== '' ? ($rifTipo . '-' . $rifNumero) : $rifRaw;
            $email           = trim((string)($input['email'] ?? ''));
            $codigoPais      = trim((string)($input['codigo_pais'] ?? '58'));
            $whatsapp        = self::normalizarWhatsapp($codigoPais, (string)($input['whatsapp'] ?? ''));
            $codigoOtp       = trim((string)($input['codigo_otp'] ?? ''));
            $sacsVerif       = !empty($input['sacs_verificado']) ? 1 : 0;
            $planIdReq       = (int)($input['plan_id'] ?? 0);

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

            // Resolver el plan seleccionado desde gm_planes (creados en el Dashboard Master)
            $planRow = null;
            if ($planIdReq > 0) {
                $stmtPlan = $pdo->prepare("SELECT * FROM gm_planes WHERE id = :pid AND estado = 'activo' LIMIT 1");
                $stmtPlan->execute([':pid' => $planIdReq]);
                $planRow = $stmtPlan->fetch(PDO::FETCH_ASSOC);
            }
            if (!$planRow) {
                $planRow = $pdo->query("
                    SELECT * FROM gm_planes
                    WHERE estado = 'activo' AND rol_objetivo IN ('gm_medico', 'medico', 'todos')
                    ORDER BY destacado DESC, precio_usd ASC, id ASC
                    LIMIT 1
                ")->fetch(PDO::FETCH_ASSOC);
            }

            $planIdFinal     = $planRow ? (int)$planRow['id'] : 1;
            $planNombreFinal = $planRow ? (string)$planRow['nombre'] : 'Plan Básico';
            $precioUsdFinal  = $planRow ? (float)$planRow['precio_usd'] : 25.00;
            $duracionFinal   = $planRow ? (int)$planRow['duracion_dias'] : 30;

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

            $maxUserId = (int)$pdo->query("SELECT COALESCE(MAX(user_id), 1000) FROM gm_usuarios_extendidos")->fetchColumn();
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
                :email, 'gm_medico', :sacs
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
            $fechaFin    = date('Y-m-d', strtotime('+30 days'));

            // Registrar la suscripción unificada directamente en gm_suscripciones (visible en Dashboard Master)
            $sqlSusc = "INSERT INTO gm_suscripciones (
                usuario_id, plan_id, fecha_inicio, fecha_fin,
                monto_usd, metodo_pago, referencia_pago, notas, estatus
            ) VALUES (
                :uid, :pid, :fini, :ffin,
                0.00, 'Prueba Gratuita (30 días)', 'TRIAL-REGISTRO-PUBLICO', :notas, 'activa'
            )";
            $pdo->prepare($sqlSusc)->execute([
                ':uid'   => $nuevoUserId,
                ':pid'   => $planIdFinal,
                ':fini'  => $fechaInicio,
                ':ffin'  => $fechaFin,
                ':notas' => "Activación automática desde Registro Público con 30 días gratis ({$planNombreFinal} - \${$precioUsdFinal}/{$duracionFinal}d)"
            ]);

            $slugBiolink = self::generarSlugBiolink($pdo, $sexo, $nombre, $apellido, $nuevoUserId);

            self::guardarMetaMedico($pdo, $nuevoUserId, 'mpps', $mpps);
            self::guardarMetaMedico($pdo, $nuevoUserId, 'cmm', $cmm);
            self::guardarMetaMedico($pdo, $nuevoUserId, 'ocupacion', $ocupacion);
            self::guardarMetaMedico($pdo, $nuevoUserId, 'especialidad', $especialidad);
            self::guardarMetaMedico($pdo, $nuevoUserId, 'universidad', $universidad);
            self::guardarMetaMedico($pdo, $nuevoUserId, 'segundo_nombre', $segundoNombre);
            self::guardarMetaMedico($pdo, $nuevoUserId, 'segundo_apellido', $segundoApellido);
            self::guardarMetaMedico($pdo, $nuevoUserId, 'rif_tipo', $rifTipo);
            self::guardarMetaMedico($pdo, $nuevoUserId, 'rif_num', $rifNumero);
            self::guardarMetaMedico($pdo, $nuevoUserId, 'pais_fiscal', $pais);
            self::guardarMetaMedico($pdo, $nuevoUserId, 'inicio_factura', '1');
            self::guardarMetaMedico($pdo, $nuevoUserId, 'numero_control', '1');
            self::guardarMetaMedico($pdo, $nuevoUserId, 'inicio_presupuesto', '1');
            self::guardarMetaMedico($pdo, $nuevoUserId, 'biolink_slug', $slugBiolink);
            self::guardarMetaMedico($pdo, $nuevoUserId, 'slug', $slugBiolink);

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
                'rif_tipo'         => $rifTipo,
                'rif_num'          => $rifNumero,
                'rol_medico'       => 'gm_medico',
                'rol'              => 'gm_medico',
                'biolink_slug'     => $slugBiolink,
                'suscripcion'      => [
                    'plan_id'           => $planIdFinal,
                    'plan_nombre'       => $planNombreFinal,
                    'precio_usd'        => $precioUsdFinal,
                    'duracion_dias'     => $duracionFinal,
                    'es_trial'          => true,
                    'dias_trial'        => 30,
                    'fecha_inicio'      => $fechaInicio,
                    'fecha_vencimiento' => $fechaFin,
                    'estado'            => 'activa'
                ]
            ];

            http_response_code(201);
            echo json_encode([
                "status"      => "success",
                "mensaje"     => "¡Registro de Médicos completado! Tu prueba gratuita de 30 días en {$planNombreFinal} (\${$precioUsdFinal}/{$duracionFinal} días) ya está activa.",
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