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
            if (!in_array('sacs_verificado', $cols, true)) {
                $pdo->exec("ALTER TABLE gm_usuarios_extendidos ADD COLUMN sacs_verificado tinyint(1) NOT NULL DEFAULT 0");
            }
            if (!in_array('rif', $cols, true)) {
                $pdo->exec("ALTER TABLE gm_usuarios_extendidos ADD COLUMN rif varchar(30) DEFAULT NULL");
            }
        } catch (Exception $e) {}
    }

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

    private static function curlPeticion(string $url, string $cookieFile, string $method = 'GET', array $postFields = [], array $extraHeaders = []): array {
        $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/127.0.0.0 Safari/537.36';
        $headers = array_merge([
            'Accept: text/html,application/xhtml+xml,application/xml,application/json;q=0.9,*/*;q=0.8',
            'Accept-Language: es-VE,es;q=0.9',
        ], $extraHeaders);

        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_TIMEOUT        => 22,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_COOKIEJAR      => $cookieFile,
            CURLOPT_COOKIEFILE     => $cookieFile,
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_HTTPHEADER     => $headers,
        ];

        if (strtoupper($method) === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($postFields);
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

    /**
     * Extrae los datos del profesional desde cualquier formato (HTML tabla, div/card o JSON)
     * devuelto por sistemas.sacs.gob.ve/consultas/prfsnal_salud
     */
    private static function parsearRespuestaSacs(string $respuesta, string $tipoUpper, string $cedulaNumerica): ?array {
        $trimResp = trim($respuesta);
        if ($trimResp === '') {
            return null;
        }

        // 1. Si es JSON directo
        $jsonResp = json_decode($trimResp, true);
        if (is_array($jsonResp)) {
            $lista = [];
            if (isset($jsonResp['data']) && is_array($jsonResp['data'])) {
                $lista = isset($jsonResp['data'][0]) ? $jsonResp['data'] : [$jsonResp['data']];
            } elseif (isset($jsonResp[0]) && is_array($jsonResp[0])) {
                $lista = $jsonResp;
            } else {
                $lista = [$jsonResp];
            }

            foreach ($lista as $reg) {
                if (!is_array($reg)) continue;
                $flat = json_encode($reg, JSON_UNESCAPED_UNICODE);
                if (strpos($flat, $cedulaNumerica) !== false || isset($reg['matricula']) || isset($reg['mpps']) || isset($reg['nombre']) || isset($reg['nombres'])) {
                    $nombreComp   = trim((string)($reg['nombre_completo'] ?? $reg['nombres'] ?? $reg['nombre'] ?? $reg['primer_nombre'] ?? ''));
                    $apellidoComp = trim((string)($reg['apellidos'] ?? $reg['apellido'] ?? $reg['primer_apellido'] ?? ''));
                    $mpps         = trim((string)($reg['matricula'] ?? $reg['mpps'] ?? $reg['registro'] ?? $reg['numero_registro'] ?? $reg['nro_registro'] ?? ''));
                    $profesion    = trim((string)($reg['profesion'] ?? $reg['especialidad'] ?? $reg['titulo'] ?? $reg['carrera'] ?? 'Médico Cirujano'));

                    if ($nombreComp !== '' || $mpps !== '') {
                        if ($apellidoComp === '' && strpos($nombreComp, ' ') !== false) {
                            $partes = preg_split('/\s+/', $nombreComp);
                            $nombreComp   = $partes[0] ?? '';
                            $apellidoComp = implode(' ', array_slice($partes, 1));
                        }
                        return [
                            'nombre_completo' => trim($nombreComp . ' ' . $apellidoComp),
                            'nombre'          => ucwords(mb_strtolower($nombreComp, 'UTF-8')),
                            'apellido'        => ucwords(mb_strtolower($apellidoComp, 'UTF-8')),
                            'profesion'       => ucwords(mb_strtolower($profesion, 'UTF-8')),
                            'mpps'            => preg_replace('/[^0-9A-Za-z\-]/', '', $mpps),
                        ];
                    }
                }
            }
        }

        // 2. Si es HTML con tabla <tr>...</tr> que contiene la cédula consultada
        if (preg_match_all('/<tr[^>]*>(.*?)<\/tr>/is', $respuesta, $filas)) {
            foreach ($filas[1] as $filaHtml) {
                if (stripos($filaHtml, $cedulaNumerica) !== false && stripos($filaHtml, '<td') !== false) {
                    preg_match_all('/<td[^>]*>(.*?)<\/td>/is', $filaHtml, $celdas);
                    $cols = array_values(array_filter(array_map(static function ($c) {
                        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($c), ENT_QUOTES, 'UTF-8')));
                    }, $celdas[1] ?? []), static fn($v) => $v !== ''));

                    $nombreCompleto = '';
                    $profesion = 'Médico Cirujano';
                    $mpps = '';

                    foreach ($cols as $colVal) {
                        $soloDig = preg_replace('/\D+/', '', $colVal);
                        if ($soloDig === $cedulaNumerica) {
                            continue;
                        }
                        // Matrícula MPPS (suele ser número de 4 a 8 dígitos o código con dígitos)
                        if ($mpps === '' && preg_match('/^\d{4,8}$/', $soloDig) && strlen($colVal) <= 12) {
                            $mpps = $soloDig;
                        } elseif (preg_match('/(MEDIC|CIRUJAN|GINEC|PEDIATR|ODONT|ENFERM|BIOANAL|FARMAC|PSICOLOG|FISIOTER|NUTRIC)/i', $colVal)) {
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

        // 3. Si es HTML con etiquetas tipo "Nombre:", "Profesión:", "Matrícula / Registro:"
        $textoPlano = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($respuesta), ENT_QUOTES, 'UTF-8'));
        if (strpos($textoPlano, $cedulaNumerica) !== false) {
            $nombreMatch = '';
            $profMatch   = '';
            $mppsMatch   = '';

            if (preg_match('/(?:Nombre(?:s)?(?:\s+y\s+Apellido(?:s)?)?|Profesional)\s*[:\-]\s*([A-ZÁÉÍÓÚÑa-záéíóúñ\s]{5,70})/u', $textoPlano, $mNom)) {
                $nombreMatch = trim($mNom[1]);
            }
            if (preg_match('/(?:Profesi[oó]n|T[ií]tulo|Especialidad)\s*[:\-]\s*([A-ZÁÉÍÓÚÑa-záéíóúñ\s]{4,70})/u', $textoPlano, $mProf)) {
                $profMatch = trim($mProf[1]);
            }
            if (preg_match('/(?:Matr[ií]cula|MPPS|Registro|Nro\.?\s*Registro)\s*[:\-]\s*([0-9]{3,10})/iu', $textoPlano, $mMpps)) {
                $mppsMatch = trim($mMpps[1]);
            }

            if ($nombreMatch !== '' || $mppsMatch !== '') {
                $partes = preg_split('/\s+/', $nombreMatch);
                return [
                    'nombre_completo' => $nombreMatch,
                    'nombre'          => ucwords(mb_strtolower($partes[0] ?? '', 'UTF-8')),
                    'apellido'        => ucwords(mb_strtolower(implode(' ', array_slice($partes, 1)), 'UTF-8')),
                    'profesion'       => $profMatch !== '' ? ucwords(mb_strtolower($profMatch, 'UTF-8')) : 'Médico Cirujano',
                    'mpps'            => $mppsMatch,
                ];
            }
        }

        return null;
    }

    /**
     * Consulta dinámica al portal oficial del SACS (Venezuela)
     * Inspecciona el formulario real, extrae action, tokens CSRF e inputs reales antes de enviar.
     */
    private static function consultarPortalSacs(string $tipoCedula, string $cedulaNumerica): array {
        $urlBase = 'https://sistemas.sacs.gob.ve/consultas/prfsnal_salud';
        $cookieFile = sys_get_temp_dir() . '/sacs_cookie_' . md5($cedulaNumerica . microtime(true)) . '.txt';
        $tipoUpper = strtoupper($tipoCedula) === 'E' ? 'E' : 'V';

        // 1. GET inicial para obtener cookies, CSRF y estructura exacta del <form>
        $init = self::curlPeticion($urlBase, $cookieFile, 'GET');
        if ($init['body'] === '' || $init['code'] >= 500 || $init['code'] === 0) {
            @unlink($cookieFile);
            return [
                'conectado'  => false,
                'encontrado' => false,
                'mensaje'    => 'El portal oficial del SACS no responde en este momento (' . ($init['err'] ?: "HTTP {$init['code']}") . ').'
            ];
        }

        $htmlInicial = $init['body'];

        // Extraer action y method del formulario principal
        $actionUrl = $urlBase;
        $formMethod = 'POST';
        if (preg_match('/<form[^>]*>/i', $htmlInicial, $formTag)) {
            if (preg_match('/action=["\']([^"\']+)["\']/i', $formTag[0], $actM)) {
                $actRaw = html_entity_decode($actM[1], ENT_QUOTES, 'UTF-8');
                if (strpos($actRaw, 'http') === 0) {
                    $actionUrl = $actRaw;
                } elseif (strpos($actRaw, '/') === 0) {
                    $actionUrl = 'https://sistemas.sacs.gob.ve' . $actRaw;
                } elseif ($actRaw !== '' && $actRaw !== '#') {
                    $actionUrl = rtrim($urlBase, '/') . '/' . ltrim($actRaw, '/');
                }
            }
            if (preg_match('/method=["\']([^"\']+)["\']/i', $formTag[0], $metM)) {
                $formMethod = strtoupper(trim($metM[1])) === 'GET' ? 'GET' : 'POST';
            }
        }

        // Extraer todos los inputs hidden y meta csrf-token
        $baseFields = [];
        if (preg_match_all('/<input[^>]+>/i', $htmlInicial, $allInputs)) {
            foreach ($allInputs[0] as $inp) {
                $type = 'text';
                if (preg_match('/type=["\']([^"\']+)["\']/i', $inp, $tpM)) {
                    $type = strtolower($tpM[1]);
                }
                if (preg_match('/name=["\']([^"\']+)["\']/i', $inp, $nmM)) {
                    $name = $nmM[1];
                    $val = '';
                    if (preg_match('/value=["\']([^"\']*)["\']/i', $inp, $vlM)) {
                        $val = html_entity_decode($vlM[1], ENT_QUOTES, 'UTF-8');
                    }
                    if ($type === 'hidden') {
                        $baseFields[$name] = $val;
                    } elseif (preg_match('/(ced|doc|ci|ident|num)/i', $name)) {
                        $baseFields[$name] = $cedulaNumerica;
                    }
                }
            }
        }

        if (preg_match_all('/<select[^>]+name=["\']([^"\']+)["\'][^>]*>/i', $htmlInicial, $allSelects)) {
            foreach ($allSelects[1] as $selName) {
                if (preg_match('/(nac|tipo|letra|pref)/i', $selName)) {
                    $baseFields[$selName] = $tipoUpper;
                }
            }
        }

        if (preg_match('/<meta[^>]+name=["\']csrf-token["\'][^>]+content=["\']([^"\']+)["\']/i', $htmlInicial, $csrfMeta)) {
            $baseFields['_token'] = $csrfMeta[1];
        }

        // Construir variantes de envío que soporta el SACS (cédula separada vs cédula con letra V12345678)
        $variantes = [];

        // Variante A: campos detectados del formulario + aliases estándar
        $varA = array_merge($baseFields, [
            'nacionalidad' => $tipoUpper,
            'tipo'         => $tipoUpper,
            'cedula'       => $cedulaNumerica,
            'ci'           => $cedulaNumerica,
            'documento'    => $cedulaNumerica,
        ]);
        $variantes[] = ['url' => $actionUrl, 'method' => $formMethod, 'fields' => $varA];

        // Variante B: SACS suele aceptar la cédula concatenada (ej. "V12345678") en un único input
        $varB = array_merge($baseFields, [
            'cedula'       => $tipoUpper . $cedulaNumerica,
            'ci'           => $tipoUpper . $cedulaNumerica,
            'documento'    => $tipoUpper . $cedulaNumerica,
            'nacionalidad' => $tipoUpper,
        ]);
        $variantes[] = ['url' => $actionUrl, 'method' => 'POST', 'fields' => $varB];

        // Variante C: Endpoint AJAX común en sistemas.sacs.gob.ve
        $variantes[] = [
            'url'    => 'https://sistemas.sacs.gob.ve/consultas/prfsnal_salud/consultar',
            'method' => 'POST',
            'fields' => $varA,
        ];
        $variantes[] = [
            'url'    => 'https://sistemas.sacs.gob.ve/consultas/prfsnal_salud/buscar',
            'method' => 'POST',
            'fields' => $varB,
        ];

        $headersAjax = [
            'Origin: https://sistemas.sacs.gob.ve',
            'Referer: ' . $urlBase,
            'X-Requested-With: XMLHttpRequest',
        ];
        if (!empty($baseFields['_token'])) {
            $headersAjax[] = 'X-CSRF-TOKEN: ' . $baseFields['_token'];
        }

        $ultimoHtml = '';
        foreach ($variantes as $v) {
            $targetUrl = $v['url'];
            if ($v['method'] === 'GET') {
                $sep = strpos($targetUrl, '?') === false ? '?' : '&';
                $targetUrl .= $sep . http_build_query($v['fields']);
            }
            $resp = self::curlPeticion($targetUrl, $cookieFile, $v['method'], $v['fields'], $headersAjax);
            $ultimoHtml = $resp['body'];

            if ($resp['code'] >= 200 && $resp['code'] < 400 && $resp['body'] !== '') {
                $parsed = self::parsearRespuestaSacs($resp['body'], $tipoUpper, $cedulaNumerica);
                if ($parsed !== null) {
                    @unlink($cookieFile);
                    return array_merge([
                        'conectado'  => true,
                        'encontrado' => true,
                    ], $parsed);
                }
            }
        }

        @unlink($cookieFile);

        return [
            'conectado'    => true,
            'encontrado'   => false,
            'action_sacs'  => $actionUrl,
            'inputs_sacs'  => array_keys($baseFields),
            'preview_html' => mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($ultimoHtml))), 0, 280),
            'mensaje'      => 'No se encontraron registros activos en el SACS para la cédula ' . $tipoUpper . '-' . $cedulaNumerica . '.'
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
            $debugSacs = !empty($input['debug_sacs']);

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
                    echo json_encode([
                        "status"          => "warning",
                        "sacs_verificado" => false,
                        "contingencia"    => true,
                        "mensaje"         => ($resSacs['mensaje'] ?? 'Portal SACS temporalmente inaccesible.') . ' Puede continuar completando sus datos y matrícula MPPS.',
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
                    $respErr = [
                        "status"          => "error",
                        "sacs_verificado" => false,
                        "mensaje"         => $resSacs['mensaje'] ?? "Cédula no registrada en el SACS."
                    ];
                    if ($debugSacs) {
                        $respErr['debug_sacs'] = [
                            'action'  => $resSacs['action_sacs'] ?? '',
                            'inputs'  => $resSacs['inputs_sacs'] ?? [],
                            'preview' => $resSacs['preview_html'] ?? '',
                        ];
                    }
                    echo json_encode($respErr, JSON_UNESCAPED_UNICODE);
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
            try {
                $cfg = $pdo->query("SELECT * FROM gm_configuracion LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                if (!$cfg) {
                    $kvRows = $pdo->query("SELECT clave, valor FROM gm_configuracion")->fetchAll(PDO::FETCH_KEY_PAIR);
                    $cfg = $kvRows ?: [];
                }

                $evoUrl  = rtrim((string)($cfg['evolution_api_url'] ?? $cfg['evo_url'] ?? getenv('EVOLUTION_API_URL') ?: ''), '/');
                $evoKey  = trim((string)($cfg['evolution_api_key'] ?? $cfg['evo_apikey'] ?? getenv('EVOLUTION_API_KEY') ?: ''));
                $evoInst = trim((string)($cfg['evolution_instance'] ?? $cfg['evo_instance'] ?? getenv('EVOLUTION_INSTANCE') ?: ''));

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
                "status"     => "success",
                "whatsapp"   => $whatsappNorm,
                "enviado_wa" => $enviado,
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

            $pais         = trim((string)($input['pais'] ?? 'Venezuela'));
            $tipoId       = strtoupper(trim((string)($input['tipo_identificacion'] ?? 'V')));
            $cedula       = preg_replace('/[^0-9A-Za-z]/', '', (string)($input['cedula'] ?? ''));
            $nombre       = trim((string)($input['nombre'] ?? ''));
            $apellido     = trim((string)($input['apellido'] ?? ''));
            $sexo         = trim((string)($input['sexo'] ?? 'Femenino'));
            $fechaNac     = trim((string)($input['fecha_nacimiento'] ?? ''));
            $especialidad = trim((string)($input['especialidad'] ?? ''));
            $universidad  = trim((string)($input['universidad'] ?? ''));
            $mpps         = trim((string)($input['mpps'] ?? ''));
            $cmm          = trim((string)($input['cmm'] ?? ''));
            $rif          = strtoupper(trim((string)($input['rif'] ?? '')));
            $email        = trim((string)($input['email'] ?? ''));
            $codigoPais   = trim((string)($input['codigo_pais'] ?? '58'));
            $whatsapp     = self::normalizarWhatsapp($codigoPais, (string)($input['whatsapp'] ?? ''));
            $codigoOtp    = trim((string)($input['codigo_otp'] ?? ''));
            $sacsVerif    = !empty($input['sacs_verificado']) ? 1 : 0;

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