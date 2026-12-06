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

    private static function formatearNombrePropio($texto) {
        $limpio = trim((string)$texto);
        if ($limpio === '') {
            return '';
        }
        $limpio = preg_replace('/\s+/', ' ', $limpio);
        return mb_convert_case(mb_strtolower($limpio, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    }

    private static function normalizarFechaVenezuela($fechaRaw) {
        $f = trim((string)$fechaRaw);
        if ($f === '') {
            return '';
        }
        // Formato YYYY-MM-DD o YYYY/MM/DD
        if (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})/', $f, $m)) {
            $y = (int)$m[1];
            $mo = (int)$m[2];
            $d = (int)$m[3];
            if (checkdate($mo, $d, $y)) {
                return sprintf('%04d-%02d-%02d', $y, $mo, $d);
            }
        }
        // Formato DD/MM/YYYY o DD-MM-YYYY
        if (preg_match('/^(\d{1,2})[-\/](\d{1,2})[-\/](\d{4})/', $f, $m)) {
            $d = (int)$m[1];
            $mo = (int)$m[2];
            $y = (int)$m[3];
            if (checkdate($mo, $d, $y)) {
                return sprintf('%04d-%02d-%02d', $y, $mo, $d);
            }
        }
        return '';
    }

    private static function separarNombresApellidos($nombresCompletos, $apellidosCompletos = '') {
        $nomStr = trim(preg_replace('/\s+/', ' ', (string)$nombresCompletos));
        $apeStr = trim(preg_replace('/\s+/', ' ', (string)$apellidosCompletos));

        $pNom = '';
        $sNom = '';
        $pApe = '';
        $sApe = '';

        if ($nomStr !== '' && $apeStr !== '') {
            $partesN = explode(' ', $nomStr, 2);
            $pNom = $partesN[0] ?? '';
            $sNom = $partesN[1] ?? '';

            $partesA = explode(' ', $apeStr, 2);
            $pApe = $partesA[0] ?? '';
            $sApe = $partesA[1] ?? '';
        } elseif ($nomStr !== '') {
            $tokens = explode(' ', $nomStr);
            $total = count($tokens);
            if ($total === 1) {
                $pNom = $tokens[0];
            } elseif ($total === 2) {
                $pNom = $tokens[0];
                $pApe = $tokens[1];
            } elseif ($total === 3) {
                $pNom = $tokens[0];
                $sNom = $tokens[1];
                $pApe = $tokens[2];
            } else {
                $pNom = $tokens[0];
                $sNom = $tokens[1];
                $pApe = $tokens[2];
                $sApe = implode(' ', array_slice($tokens, 3));
            }
        }

        return [
            'nombre'           => self::formatearNombrePropio($pNom),
            'segundo_nombre'   => self::formatearNombrePropio($sNom),
            'apellido'         => self::formatearNombrePropio($pApe),
            'segundo_apellido' => self::formatearNombrePropio($sApe),
        ];
    }

    private static function ejecutarPeticionCedulaVe($url, $postFields = null) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 12);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36');
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Accept: application/json, text/html, */*',
            'Accept-Language: es-VE,es;q=0.9',
            'Referer: https://cedula.com.ve/'
        ]);

        if ($postFields !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
        }

        $body = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        return [
            'ok'        => ($err === '' && $httpCode >= 200 && $httpCode < 400 && is_string($body) && trim($body) !== ''),
            'http_code' => $httpCode,
            'body'      => is_string($body) ? $body : '',
            'error'     => $err
        ];
    }

    private static function parsearRespuestaCedulaVe($rawBody) {
        $texto = trim((string)$rawBody);
        if ($texto === '') {
            return null;
        }

        // 1. Intentar decodificar como JSON directo o embebido
        $json = json_decode($texto, true);
        if (!is_array($json) && preg_match('/\{[\s\S]*\}/', $texto, $mJson)) {
            $json = json_decode($mJson[0], true);
        }

        if (is_array($json)) {
            $raiz = isset($json['data']) && is_array($json['data']) ? $json['data'] : (isset($json['resultado']) && is_array($json['resultado']) ? $json['resultado'] : $json);
            if (isset($raiz[0]) && is_array($raiz[0])) {
                $raiz = $raiz[0];
            }

            $mapLower = [];
            foreach ($raiz as $k => $v) {
                if (is_scalar($v)) {
                    $mapLower[strtolower(trim((string)$k))] = trim((string)$v);
                }
            }

            $pNom = $mapLower['primer_nombre'] ?? $mapLower['primernombre'] ?? $mapLower['nombre1'] ?? $mapLower['first_name'] ?? '';
            $sNom = $mapLower['segundo_nombre'] ?? $mapLower['segundonombre'] ?? $mapLower['nombre2'] ?? $mapLower['middle_name'] ?? '';
            $pApe = $mapLower['primer_apellido'] ?? $mapLower['primerapellido'] ?? $mapLower['apellido1'] ?? $mapLower['last_name'] ?? '';
            $sApe = $mapLower['segundo_apellido'] ?? $mapLower['segundoapellido'] ?? $mapLower['apellido2'] ?? $mapLower['second_last_name'] ?? '';

            $fNacRaw = $mapLower['fecha_nacimiento']
                ?? $mapLower['fechanacimiento']
                ?? $mapLower['fecha_nac']
                ?? $mapLower['fnac']
                ?? $mapLower['nacimiento']
                ?? $mapLower['birth_date']
                ?? '';

            $fNac = self::normalizarFechaVenezuela($fNacRaw);

            if ($pNom !== '' || $pApe !== '') {
                return [
                    'nombre'           => self::formatearNombrePropio($pNom),
                    'segundo_nombre'   => self::formatearNombrePropio($sNom),
                    'apellido'         => self::formatearNombrePropio($pApe),
                    'segundo_apellido' => self::formatearNombrePropio($sApe),
                    'fecha_nacimiento' => $fNac,
                ];
            }

            $nombresGen   = $mapLower['nombres'] ?? $mapLower['nombre'] ?? $mapLower['name'] ?? $mapLower['nombre_completo'] ?? '';
            $apellidosGen = $mapLower['apellidos'] ?? $mapLower['apellido'] ?? $mapLower['surname'] ?? '';

            if ($nombresGen !== '' || $apellidosGen !== '') {
                $sep = self::separarNombresApellidos($nombresGen, $apellidosGen);
                if ($sep['nombre'] !== '' || $sep['apellido'] !== '') {
                    $sep['fecha_nacimiento'] = $fNac;
                    return $sep;
                }
            }
        }

        // 2. Parsear HTML usando DOMDocument (celdas de tabla de web/test.php)
        if (class_exists('\DOMDocument')) {
            libxml_use_internal_errors(true);
            $dom = new \DOMDocument();
            $dom->loadHTML('<?xml encoding="UTF-8">' . $texto);
            libxml_clear_errors();

            $rows = $dom->getElementsByTagName('tr');
            $nombreTabla = '';
            $fechaTabla = '';
            foreach ($rows as $tr) {
                $cells = [];
                foreach ($tr->childNodes as $child) {
                    if ($child->nodeName === 'td' || $child->nodeName === 'th') {
                        $val = trim(preg_replace('/\s+/', ' ', html_entity_decode($child->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                        if ($val !== '') {
                            $cells[] = $val;
                        }
                    }
                }
                if (count($cells) >= 2) {
                    $label = mb_strtolower(rtrim($cells[0], ': '), 'UTF-8');
                    $valor = $cells[1];
                    if (in_array($label, ['nombre', 'nombres', 'nombre completo', 'ciudadano'], true)) {
                        $nombreTabla = $valor;
                    } elseif (strpos($label, 'nacimiento') !== false) {
                        $fechaTabla = self::normalizarFechaVenezuela($valor);
                    }
                }
            }

            if ($nombreTabla !== '') {
                $sep = self::separarNombresApellidos($nombreTabla, '');
                if ($sep['nombre'] !== '' || $sep['apellido'] !== '') {
                    $sep['fecha_nacimiento'] = $fechaTabla;
                    return $sep;
                }
            }
        }

        // 3. Fallback texto plano (tablas o etiquetas clave: valor de web/test.php)
        $htmlDecodificado = html_entity_decode($texto, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $sinTags = strip_tags(str_replace(['<br>', '<br/>', '<br />', '</tr>', '</td>', '</th>', '</p>', '</div>', '</li>'], "\n", $htmlDecodificado));
        $lineas = array_values(array_filter(array_map('trim', explode("\n", $sinTags)), function ($l) {
            return $l !== '';
        }));

        $pNom = '';
        $sNom = '';
        $pApe = '';
        $sApe = '';
        $nombres = '';
        $apellidos = '';
        $nombreCompleto = '';
        $fNac = '';

        $totalLineas = count($lineas);
        for ($i = 0; $i < $totalLineas; $i++) {
            $linea = $lineas[$i];
            $siguiente = $lineas[$i + 1] ?? '';

            // Caso "Etiqueta: Valor" en la misma línea
            if (preg_match('/^(primer\s*nombre|1er\s*nombre)\s*[:\-]\s*(.+)$/iu', $linea, $m)) {
                $pNom = trim($m[2]);
            } elseif (preg_match('/^(segundo\s*nombre|2do\s*nombre)\s*[:\-]\s*(.+)$/iu', $linea, $m)) {
                $sNom = trim($m[2]);
            } elseif (preg_match('/^(primer\s*apellido|1er\s*apellido)\s*[:\-]\s*(.+)$/iu', $linea, $m)) {
                $pApe = trim($m[2]);
            } elseif (preg_match('/^(segundo\s*apellido|2do\s*apellido)\s*[:\-]\s*(.+)$/iu', $linea, $m)) {
                $sApe = trim($m[2]);
            } elseif (preg_match('/^(nombres?)\s*[:\-]\s*(.+)$/iu', $linea, $m)) {
                $nombres = trim($m[2]);
            } elseif (preg_match('/^(apellidos?)\s*[:\-]\s*(.+)$/iu', $linea, $m)) {
                $apellidos = trim($m[2]);
            } elseif (preg_match('/^(nombre\s*completo|ciudadano)\s*[:\-]\s*(.+)$/iu', $linea, $m)) {
                $nombreCompleto = trim($m[2]);
            } elseif (preg_match('/^(fecha\s*(de)?\s*nacimiento|f\.?\s*nac\.?)\s*[:\-]\s*(.+)$/iu', $linea, $m)) {
                $fNac = self::normalizarFechaVenezuela($m[3]);
            }

            // Caso celda <th>Etiqueta</th><td>Valor</td> (en líneas consecutivas)
            if ($siguiente !== '') {
                if (preg_match('/^(primer\s*nombre|1er\s*nombre)\s*[:\-]?$/iu', $linea)) {
                    $pNom = $siguiente;
                } elseif (preg_match('/^(segundo\s*nombre|2do\s*nombre)\s*[:\-]?$/iu', $linea)) {
                    $sNom = $siguiente;
                } elseif (preg_match('/^(primer\s*apellido|1er\s*apellido)\s*[:\-]?$/iu', $linea)) {
                    $pApe = $siguiente;
                } elseif (preg_match('/^(segundo\s*apellido|2do\s*apellido)\s*[:\-]?$/iu', $linea)) {
                    $sApe = $siguiente;
                } elseif (preg_match('/^(nombres?)\s*[:\-]?$/iu', $linea)) {
                    $nombres = $siguiente;
                } elseif (preg_match('/^(apellidos?)\s*[:\-]?$/iu', $linea)) {
                    $apellidos = $siguiente;
                } elseif (preg_match('/^(nombre\s*completo|ciudadano)\s*[:\-]?$/iu', $linea)) {
                    $nombreCompleto = $siguiente;
                } elseif (preg_match('/^(fecha\s*(de)?\s*nacimiento|f\.?\s*nac\.?)\s*[:\-]?$/iu', $linea)) {
                    $fNac = self::normalizarFechaVenezuela($siguiente);
                }
            }
        }

        if ($fNac === '' && preg_match('/\b(\d{4}[-\/]\d{2}[-\/]\d{2}|\d{2}[-\/]\d{2}[-\/]\d{4})\b/', $sinTags, $mFecha)) {
            $fNac = self::normalizarFechaVenezuela($mFecha[1]);
        }

        if ($pNom !== '' || $pApe !== '') {
            return [
                'nombre'           => self::formatearNombrePropio($pNom),
                'segundo_nombre'   => self::formatearNombrePropio($sNom),
                'apellido'         => self::formatearNombrePropio($pApe),
                'segundo_apellido' => self::formatearNombrePropio($sApe),
                'fecha_nacimiento' => $fNac,
            ];
        }

        if ($nombres !== '' || $apellidos !== '') {
            $sep = self::separarNombresApellidos($nombres, $apellidos);
            if ($sep['nombre'] !== '' || $sep['apellido'] !== '') {
                $sep['fecha_nacimiento'] = $fNac;
                return $sep;
            }
        }

        if ($nombreCompleto !== '') {
            $sep = self::separarNombresApellidos($nombreCompleto, '');
            if ($sep['nombre'] !== '' || $sep['apellido'] !== '') {
                $sep['fecha_nacimiento'] = $fNac;
                return $sep;
            }
        }

        return null;
    }

    /**
     * POST /api/publico/consultar-cedula
     * Consulta datos de ciudadano venezolano en https://cedula.com.ve/web/test.php
     */
    public static function consultarCedulaVenezuela($input) {
        try {
            $tipo = strtoupper(trim((string)($input['tipo_identificacion'] ?? 'V')));
            $cedulaRaw = trim((string)($input['cedula'] ?? ''));
            $cedula = preg_replace('/[^0-9]/', '', $cedulaRaw);

            if ($cedula === '' || strlen($cedula) < 5) {
                http_response_code(400);
                echo json_encode([
                    "status"     => "error",
                    "encontrado" => false,
                    "mensaje"    => "Ingrese un número de cédula válido."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            // Verificar primero si la cédula ya tiene cuenta registrada en el sistema
            $pdo = Database::conectar();
            $check = $pdo->prepare("SELECT id FROM gm_usuarios_extendidos WHERE cedula = ? LIMIT 1");
            $check->execute([$cedula]);
            if ($check->fetch()) {
                http_response_code(409);
                echo json_encode([
                    "status"     => "error",
                    "encontrado" => false,
                    "ya_existe"  => true,
                    "mensaje"    => "Este número de cédula ya se encuentra registrado en el sistema."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            if ($tipo !== 'V' && $tipo !== 'E') {
                echo json_encode([
                    "status"     => "success",
                    "encontrado" => false,
                    "mensaje"    => "Complete los datos manualmente."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $baseEndpoint = 'https://cedula.com.ve/web/test.php';
            $datosEncontrados = null;

            // Intento 1: GET con parámetros estándar (nacionalidad/letra + cedula)
            $queryVariants = [
                ['nacionalidad' => $tipo, 'cedula' => $cedula],
                ['letra' => $tipo, 'cedula' => $cedula],
                ['cedula' => $tipo . $cedula],
                ['cedula' => $cedula],
            ];

            foreach ($queryVariants as $params) {
                $urlGet = $baseEndpoint . '?' . http_build_query($params);
                $resp = self::ejecutarPeticionCedulaVe($urlGet, null);
                if ($resp['ok']) {
                    $parsed = self::parsearRespuestaCedulaVe($resp['body']);
                    if ($parsed !== null && ($parsed['nombre'] !== '' || $parsed['apellido'] !== '')) {
                        $datosEncontrados = $parsed;
                        break;
                    }
                }
            }

            // Intento 2: POST si el formulario de test.php procesa por POST
            if ($datosEncontrados === null) {
                $postVariants = [
                    ['nacionalidad' => $tipo, 'cedula' => $cedula],
                    ['letra' => $tipo, 'cedula' => $cedula],
                    ['cedula' => $cedula],
                ];
                foreach ($postVariants as $postData) {
                    $resp = self::ejecutarPeticionCedulaVe($baseEndpoint, $postData);
                    if ($resp['ok']) {
                        $parsed = self::parsearRespuestaCedulaVe($resp['body']);
                        if ($parsed !== null && ($parsed['nombre'] !== '' || $parsed['apellido'] !== '')) {
                            $datosEncontrados = $parsed;
                            break;
                        }
                    }
                }
            }

            if ($datosEncontrados !== null) {
                echo json_encode([
                    "status"     => "success",
                    "encontrado" => true,
                    "mensaje"    => "Datos encontrados automáticamente.",
                    "data"       => $datosEncontrados,
                    "datos"      => $datosEncontrados
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            // Si no existe o el portal no devolvió datos, se permite llenar manualmente sin bloquear al paciente
            echo json_encode([
                "status"     => "success",
                "encontrado" => false,
                "mensaje"    => "No se encontraron datos automáticos para esta cédula. Por favor complételos manualmente."
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            // Ante cualquier error externo, permitimos continuar manualmente
            echo json_encode([
                "status"     => "success",
                "encontrado" => false,
                "mensaje"    => "Complete sus datos personales manualmente."
            ], JSON_UNESCAPED_UNICODE);
        }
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