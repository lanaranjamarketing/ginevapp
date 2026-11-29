<?php
namespace App\Controllers;

use App\Config\Database;
use PDO;
use Exception;

class RegistroMedicoPublicoController {

    /**
     * Asegura que existan las tablas y columnas necesarias para suscripciones de médicos
     * y verificación SACS sin alterar el esquema previo.
     */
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
            if (!in_array('sacs_verificado', $cols, true)) {
                $pdo->exec("ALTER TABLE gm_usuarios_extendidos ADD COLUMN sacs_verificado tinyint(1) NOT NULL DEFAULT 0");
            }
            if (!in_array('rif', $cols, true)) {
                $pdo->exec("ALTER TABLE gm_usuarios_extendidos ADD COLUMN rif varchar(30) DEFAULT NULL");
            }
        } catch (Exception $e) {
            // Ignorar si ya existen
        }
    }

    /**
     * Normaliza número de WhatsApp eliminando '+', espacios, guiones y el '0' inicial tras el código de país.
     */
    private static function normalizarWhatsapp(string $codigoPais, string $telefono): string {
        $cod = preg_replace('/\D+/', '', $codigoPais);
        if ($cod === '') {
            $cod = '58';
        }
        $num = preg_replace('/\D+/', '', $telefono);
        if (strpos($num, $cod) === 0 && strlen($num) > strlen($cod) + 6) {
            $num = substr($num, strlen($cod));
        }
        $num = ltrim($num, '0');
        return $cod . $num;
    }

    /**
     * Realiza consulta HTTP al portal oficial del SACS (Venezuela)
     * https://sistemas.sacs.gob.ve/consultas/prfsnal_salud
     */
    private static function consultarPortalSacs(string $tipoCedula, string $cedulaNumerica): array {
        $urlBase = 'https://sistemas.sacs.gob.ve/consultas/prfsnal_salud';
        $cookieFile = sys_get_temp_dir() . '/sacs_cookie_' . md5($cedulaNumerica . microtime(true)) . '.txt';

        $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';

        // 1. Obtener página inicial para capturar posibles tokens CSRF y cookies de sesión
        $ch = curl_init($urlBase);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_COOKIEJAR      => $cookieFile,
            CURLOPT_COOKIEFILE     => $cookieFile,
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_HTTPHEADER     => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language: es-VE,es;q=0.9',
            ],
        ]);
        $htmlInicial = curl_exec($ch);
        $httpCodeInit = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErrInit  = curl_error($ch);
        curl_close($ch);

        if ($htmlInicial === false || $httpCodeInit >= 500 || $httpCodeInit === 0) {
            @unlink($cookieFile);
            return [
                'conectado' => false,
                'encontrado' => false,
                'mensaje' => 'El portal oficial del SACS no responde en este momento (' . ($curlErrInit ?: "HTTP $httpCodeInit") . ').'
            ];
        }

        // Detectar campos del formulario (CSRF token y nombres de inputs)
        $postFields = [];
        if (preg_match_all('/<input[^>]+type=["\']hidden["\'][^>]*>/i', $htmlInicial, $hiddenMatches)) {
            foreach ($hiddenMatches[0] as $inp) {
                if (preg_match('/name=["\']([^"\']+)["\']/i', $inp, $nm) && preg_match('/value=["\']([^"\']*)["\']/i', $inp, $vl)) {
                    $postFields[$nm[1]] = html_entity_decode($vl[1], ENT_QUOTES, 'UTF-8');
                }
            }
        }
        if (preg_match('/<meta[^>]+name=["\']csrf-token["\'][^>]+content=["\']([^"\']+)["\']/i', $htmlInicial, $csrfMeta)) {
            $postFields['_token'] = $csrfMeta[1];
        }

        // Mapear variantes de campos que usa el formulario del SACS
        $tipoUpper = strtoupper($tipoCedula) === 'E' ? 'E' : 'V';
        $postFields['nacionalidad'] = $tipoUpper;
        $postFields['tipo']         = $tipoUpper;
        $postFields['cedula']       = $cedulaNumerica;
        $postFields['ci']           = $cedulaNumerica;
        $postFields['documento']    = $cedulaNumerica;

        // 2. Enviar consulta POST al formulario del SACS
        $chPost = curl_init($urlBase);
        curl_setopt_array($chPost, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($postFields),
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_TIMEOUT        => 22,
            CURLOPT_COOKIEJAR      => $cookieFile,
            CURLOPT_COOKIEFILE     => $cookieFile,
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
                'Origin: https://sistemas.sacs.gob.ve',
                'Referer: ' . $urlBase,
                'X-Requested-With: XMLHttpRequest',
            ],
        ]);
        $respuesta = curl_exec($chPost);
        $httpCodePost = (int)curl_getinfo($chPost, CURLINFO_HTTP_CODE);
        curl_close($chPost);
        @unlink($cookieFile);

        if ($respuesta === false || $httpCodePost >= 500) {
            return [
                'conectado' => false,
                'encontrado' => false,
                'mensaje' => 'No se pudo completar la consulta en el portal SACS.'
            ];
        }

        // Intentar interpretar si el SACS devolvió JSON
        $jsonResp = json_decode($respuesta, true);
        if (is_array($jsonResp)) {
            $reg = $jsonResp['data'][0] ?? $jsonResp['data'] ?? $jsonResp['profesional'] ?? $jsonResp;
            $nombreComp = trim((string)($reg['nombre_completo'] ?? $reg['nombres'] ?? $reg['nombre'] ?? ''));
            $apellidoComp = trim((string)($reg['apellidos'] ?? $reg['apellido'] ?? ''));
            $mpps = trim((string)($reg['matricula'] ?? $reg['mpps'] ?? $reg['registro'] ?? $reg['numero_registro'] ?? ''));
            $profesion = trim((string)($reg['profesion'] ?? $reg['especialidad'] ?? $reg['titulo'] ?? 'Médico Cirujano'));

            if ($nombreComp !== '' || $mpps !== '') {
                return [
                    'conectado'       => true,
                    'encontrado'      => true,
                    'nombre_completo' => trim($nombreComp . ' ' . $apellidoComp),
                    'nombre'          => $nombreComp,
                    'apellido'        => $apellidoComp,
                    'profesion'       => $profesion,
                    'mpps'            => preg_replace('/\D+/', '', $mpps) ?: $mpps,
                ];
            }
        }

        // Analizar tabla HTML devuelta por SACS
        $textoPlano = html_entity_decode(strip_tags($respuesta), ENT_QUOTES, 'UTF-8');
        if (stripos($textoPlano, 'no se encontraron') !== false || stripos($textoPlano, 'sin resultados') !== false || stripos($textoPlano, 'no existe') !== false) {
            return [
                'conectado'  => true,
                'encontrado' => false,
                'mensaje'    => 'La cédula ' . $tipoUpper . '-' . $cedulaNumerica . ' no figura como profesional de la salud registrado en el SACS.'
            ];
        }

        // Extraer celdas <td> de la tabla de resultados del SACS
        if (preg_match_all('/<tr[^>]*>(.*?)<\/tr>/is', $respuesta, $filas)) {
            foreach ($filas[1] as $filaHtml) {
                if (stripos($filaHtml, $cedulaNumerica) !== false) {
                    preg_match_all('/<td[^>]*>(.*?)<\/td>/is', $filaHtml, $celdas);
                    $cols = array_values(array_filter(array_map(static function ($c) {
                        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($c), ENT_QUOTES, 'UTF-8')));
                    }, $celdas[1] ?? []), static fn($v) => $v !== ''));

                    // Buscar columna de nombre, profesión y matrícula MPPS
                    $nombreCompleto = '';
                    $profesion = 'Médico Cirujano';
                    $mpps = '';

                    foreach ($cols as $colVal) {
                        if ($colVal === $cedulaNumerica || $colVal === $tipoUpper . '-' . $cedulaNumerica) {
                            continue;
                        }
                        if (preg_match('/^\d{4,8}$/', $colVal) && $mpps === '') {
                            $mpps = $colVal;
                        } elseif (preg_match('/(MEDIC|CIRUJAN|GINEC|PEDIATR|ODONT|ENFERM|BIOANAL|FARMAC|PSICOLOG)/i', $colVal)) {
                            $profesion = $colVal;
                        } elseif (mb_strlen($colVal) >= 5 && !preg_match('/\d/', $colVal) && $nombreCompleto === '') {
                            $nombreCompleto = $colVal;
                        }
                    }

                    if ($nombreCompleto !== '' || $mpps !== '') {
                        $partes = preg_split('/\s+/', trim($nombreCompleto));
                        $nombre = $partes[0] ?? '';
                        $apellido = count($partes) > 1 ? implode(' ', array_slice($partes, 1)) : '';

                        return [
                            'conectado'       => true,
                            'encontrado'      => true,
                            'nombre_completo' => $nombreCompleto,
                            'nombre'          => ucwords(mb_strtolower($nombre, 'UTF-8')),
                            'apellido'        => ucwords(mb_strtolower($apellido, 'UTF-8')),
                            'profesion'       => ucwords(mb_strtolower($profesion, 'UTF-8')),
                            'mpps'            => $mpps,
                        ];
                    }
                }
            }
        }

        return [
            'conectado'  => true,
            'encontrado' => false,
            'mensaje'    => 'No se encontraron registros activos en el SACS para la cédula ' . $tipoUpper . '-' . $cedulaNumerica . '.'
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

            // Verificar que no exista ya un usuario médico con esa cédula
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

            // Si el país es Venezuela, validar contra sistemas.sacs.gob.ve/consultas/prfsnal_salud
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
                    // Contingencia si el portal gubernamental SACS está caído temporalmente
                    echo json_encode([
                        "status"          => "warning",
                        "sacs_verificado" => false,
                        "contingencia"    => true,
                        "mensaje"         => ($resSacs['mensaje'] ?? 'Portal SACS temporalmente inaccesible.') . ' Puede continuar completando sus datos y matrícula MPPS para validación.',
                        "data"            => [
                            "pais"                => "Venezuela",
                            "tipo_identificacion" => $tipoId,
                            "cedula"              => $cedulaNumerica,
                            "nombre"              => "",
                            "apellido"            => "",
                            "profesion"           => "",
                            "mpps"                => ""
                        ]
                    ], JSON_UNESCAPED_UNICODE);
                    return;
                }

                if (!$resSacs['encontrado']) {
                    http_response_code(422);
                    echo json_encode([
                        "status"          => "error",
                        "sacs_verificado" => false,
                        "mensaje"         => $resSacs['mensaje'] ?? "Cédula no registrada en el SACS."
                    ], JSON_UNESCAPED_UNICODE);
                    return;
                }

                echo json_encode([
                    "status"          => "success",
                    "sacs_verificado" => true,
                    "mensaje"         => "Profesional de la salud verificado exitosamente en el SACS.",
                    "data"            => [
                        "pais"                => "Venezuela",
                        "tipo_identificacion" => $tipoId,
                        "cedula"              => $cedulaNumerica,
                        "nombre_completo"     => $resSacs['nombre_completo'] ?? '',
                        "nombre"              => $resSacs['nombre'] ?? '',
                        "apellido"            => $resSacs['apellido'] ?? '',
                        "profesion"           => $resSacs['profesion'] ?? 'Médico Cirujano',
                        "mpps"                => $resSacs['mpps'] ?? ''
                    ]
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            // Otros países: validación estándar de unicidad
            echo json_encode([
                "status"          => "success",
                "sacs_verificado" => false,
                "mensaje"         => "Documento verificado. Complete sus datos profesionales para continuar.",
                "data"            => [
                    "pais"                => $pais,
                    "tipo_identificacion" => $tipoId,
                    "cedula"              => $cedulaLimpia,
                    "nombre"              => "",
                    "apellido"            => "",
                    "profesion"           => "",
                    "mpps"                => ""
                ]
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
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
            if (strlen($whatsappNorm) < 10) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "Ingrese un número de WhatsApp válido."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            self::asegurarEsquemaSuscripciones($pdo);

            // Verificar duplicidad de WhatsApp o Email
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

            // Enviar código vía Evolution API configurada en gm_configuracion
            $enviado = false;
            try {
                $cfg = $pdo->query("SELECT * FROM gm_configuracion LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                if (!$cfg) {
                    $kvRows = $pdo->query("SELECT clave, valor FROM gm_configuracion")->fetchAll(PDO::FETCH_KEY_PAIR);
                    $cfg = $kvRows ?: [];
                }

                $evoUrl   = rtrim((string)($cfg['evolution_api_url'] ?? $cfg['evo_url'] ?? getenv('EVOLUTION_API_URL') ?: ''), '/');
                $evoKey   = trim((string)($cfg['evolution_api_key'] ?? $cfg['evo_apikey'] ?? getenv('EVOLUTION_API_KEY') ?: ''));
                $evoInst  = trim((string)($cfg['evolution_instance'] ?? $cfg['evo_instance'] ?? getenv('EVOLUTION_INSTANCE') ?: ''));

                if ($evoUrl !== '' && $evoKey !== '' && $evoInst !== '') {
                    $mensajeWa = "🩺 *GinevApp - Registro Médico*\n\nTu código de verificación es: *{$codigo}*\n\nEste código expira en 15 minutos. Incluye *30 días de prueba gratuita* en tu Plan Básico.";
                    $ch = curl_init($evoUrl . '/message/sendText/' . rawurlencode($evoInst));
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_POST           => true,
                        CURLOPT_TIMEOUT        => 15,
                        CURLOPT_SSL_VERIFYPEER => false,
                        CURLOPT_HTTPHEADER     => [
                            'Content-Type: application/json',
                            'apikey: ' . $evoKey
                        ],
                        CURLOPT_POSTFIELDS     => json_encode([
                            'number' => $whatsappNorm,
                            'text'   => $mensajeWa
                        ], JSON_UNESCAPED_UNICODE)
                    ]);
                    $resWa = curl_exec($ch);
                    $codeWa = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    $enviado = ($resWa !== false && $codeWa >= 200 && $codeWa < 300);
                }
            } catch (Exception $e) {}

            echo json_encode([
                "status"       => "success",
                "whatsapp"     => $whatsappNorm,
                "enviado_wa"   => $enviado,
                "mensaje"      => "Código de verificación enviado a tu WhatsApp (+" . $whatsappNorm . ")."
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * Genera un slug único limpio para el BioLink del médico
     */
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

    /**
     * POST /api/publico/registro-medico/completar
     * Verifica OTP, crea el usuario médico y activa Plan Básico ($25/30 días) con 30 días de prueba gratuita.
     */
    public static function completarRegistroMedico($input = null) {
        $pdo = null;
        try {
            date_default_timezone_set('America/Caracas');
            if ($input === null) {
                $input = json_decode(file_get_contents('php://input'), true) ?: [];
            }

            $pais          = trim((string)($input['pais'] ?? 'Venezuela'));
            $tipoId        = strtoupper(trim((string)($input['tipo_identificacion'] ?? 'V')));
            $cedula        = preg_replace('/[^0-9A-Za-z]/', '', (string)($input['cedula'] ?? ''));
            $nombre        = trim((string)($input['nombre'] ?? ''));
            $apellido      = trim((string)($input['apellido'] ?? ''));
            $sexo          = trim((string)($input['sexo'] ?? 'Femenino'));
            $fechaNac      = trim((string)($input['fecha_nacimiento'] ?? ''));
            $especialidad  = trim((string)($input['especialidad'] ?? ''));
            $universidad   = trim((string)($input['universidad'] ?? ''));
            $mpps          = trim((string)($input['mpps'] ?? ''));
            $cmm           = trim((string)($input['cmm'] ?? ''));
            $rif           = strtoupper(trim((string)($input['rif'] ?? '')));
            $email         = trim((string)($input['email'] ?? ''));
            $codigoPais    = trim((string)($input['codigo_pais'] ?? '58'));
            $whatsapp      = self::normalizarWhatsapp($codigoPais, (string)($input['whatsapp'] ?? ''));
            $codigoOtp     = trim((string)($input['codigo_otp'] ?? ''));
            $sacsVerif     = !empty($input['sacs_verificado']) ? 1 : 0;

            if ($cedula === '' || $nombre === '' || $apellido === '' || $especialidad === '' || $mpps === '' || $whatsapp === '' || $codigoOtp === '') {
                http_response_code(400);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "Complete todos los campos obligatorios (Cédula, Nombre, Apellido, Especialidad, MPPS, WhatsApp y Código OTP)."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            self::asegurarEsquemaSuscripciones($pdo);

            // 1. Validar código OTP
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

            // 2. Verificar que la cédula o WhatsApp no existan como médico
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

            // Marcar OTP como usado
            $pdo->prepare("UPDATE gm_otp_codigos SET usado = 1 WHERE id = :id")->execute([':id' => $otpId]);

            // Calcular edad aproximada si hay fecha_nacimiento
            $edad = 30;
            if ($fechaNac !== '' && strtotime($fechaNac) !== false) {
                $dtNac = new \DateTime($fechaNac);
                $dtHoy = new \DateTime(date('Y-m-d'));
                $edad = max(18, $dtHoy->diff($dtNac)->y);
            } else {
                $fechaNac = null;
            }

            // Obtener siguiente user_id disponible
            $maxUserId = (int)$pdo->query("SELECT COALESCE(MAX(user_id), 100) FROM gm_usuarios_extendidos")->fetchColumn();
            $nuevoUserId = $maxUserId + 1;

            // Insertar en gm_usuarios_extendidos con rol_medico = 'medico'
            $sqlIns = "INSERT INTO gm_usuarios_extendidos (
                user_id, tipo_identificacion, cedula, whatsapp,
                nombre, apellido, edad, sexo, fecha_nacimiento,
                pais, especialidad, universidad, mpps, cmm, rif,
                email, rol_medico, sacs_verificado
            ) VALUES (
                :uid, :tipo_id, :ced, :wa,
                :nom, :ape, :edad, :sexo, :fnac,
                :pais, :esp, :univ, :mpps, :cmm, :rif,
                :email, 'medico', :sacs
            )";
            $pdo->prepare($sqlIns)->execute([
                ':uid'     => $nuevoUserId,
                ':tipo_id' => $tipoId,
                ':ced'     => $cedula,
                ':wa'      => $whatsapp,
                ':nom'     => $nombre,
                ':ape'     => $apellido,
                ':edad'    => $edad,
                ':sexo'    => $sexo,
                ':fnac'    => $fechaNac,
                ':pais'    => $pais,
                ':esp'     => $especialidad,
                ':univ'    => $universidad,
                ':mpps'    => $mpps,
                ':cmm'     => $cmm,
                ':rif'     => $rif,
                ':email'   => $email,
                ':sacs'    => $sacsVerif
            ]);

            // 3. Crear Suscripción Plan Básico ($25 / 30 días) con Prueba Gratuita de 30 días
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

            // 4. Generar y guardar slug único de BioLink en gm_medico_meta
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
                $stmtMeta = $pdo->prepare("INSERT INTO gm_medico_meta (medico_id, meta_key, meta_value) VALUES (:mid, :k, :v)");
                $stmtMeta->execute([':mid' => $nuevoUserId, ':k' => 'biolink_slug', ':v' => $slugBiolink]);
                $stmtMeta->execute([':mid' => $nuevoUserId, ':k' => 'slug', ':v' => $slugBiolink]);
            } catch (Exception $e) {}

            $pdo->commit();

            $usuarioData = [
                'id'           => $nuevoUserId,
                'user_id'      => $nuevoUserId,
                'nombre'       => $nombre,
                'apellido'     => $apellido,
                'cedula'       => $cedula,
                'whatsapp'     => $whatsapp,
                'email'        => $email,
                'sexo'         => $sexo,
                'especialidad' => $especialidad,
                'mpps'         => $mpps,
                'cmm'          => $cmm,
                'rol_medico'   => 'medico',
                'rol'          => 'medico',
                'biolink_slug' => $slugBiolink,
                'suscripcion'  => [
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
                "mensaje"     => "¡Registro médico completado! Tu prueba gratuita de 30 días del Plan Básico ($25/mes) ya está activa.",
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