<?php
namespace App\Controllers;

use App\Config\Database;
use PDO;
use Exception;

class AjustesMedicoController {

    private static function asegurarTablasAuxiliares(PDO $pdo) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS gm_medico_meta (
            id INT AUTO_INCREMENT PRIMARY KEY,
            medico_id INT NOT NULL,
            meta_key VARCHAR(100) NOT NULL,
            meta_value LONGTEXT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY idx_medico_key (medico_id, meta_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    }

    private static function resolverIdsMedico(PDO $pdo, int $idRecibido): array {
        if ($idRecibido <= 0) {
            return ['principal' => 0, 'todos' => []];
        }
        $stmt = $pdo->prepare("SELECT id, user_id FROM gm_usuarios_extendidos WHERE user_id = ? OR id = ? LIMIT 1");
        $stmt->execute([$idRecibido, $idRecibido]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $ids = [$idRecibido];
        $principal = $idRecibido;

        if ($row) {
            if (!empty($row['user_id'])) {
                $principal = intval($row['user_id']);
                $ids[] = $principal;
            }
            if (!empty($row['id'])) {
                $ids[] = intval($row['id']);
            }
        }

        $ids = array_values(array_unique(array_filter($ids, fn($v) => $v > 0)));
        return ['principal' => $principal, 'todos' => $ids];
    }

    private static function obtenerMeta(PDO $pdo, array $idsMedico): array {
        if (empty($idsMedico)) return [];
        $placeholders = implode(',', array_fill(0, count($idsMedico), '?'));
        // Ordenar del más reciente al más antiguo y conservar el primero encontrado por clave
        $stmt = $pdo->prepare("SELECT medico_id, meta_key, meta_value FROM gm_medico_meta WHERE medico_id IN ($placeholders) ORDER BY updated_at DESC, id DESC");
        $stmt->execute($idsMedico);
        $metas = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $k = $row['meta_key'];
            if (!array_key_exists($k, $metas)) {
                $metas[$k] = $row['meta_value'];
            }
        }
        return $metas;
    }

    private static function guardarMeta(PDO $pdo, int $medicoId, string $key, $value) {
        $stmt = $pdo->prepare("INSERT INTO gm_medico_meta (medico_id, meta_key, meta_value, updated_at)
                               VALUES (?, ?, ?, NOW())
                               ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value), updated_at = NOW()");
        $stmt->execute([$medicoId, $key, $value]);
    }

    private static function primerEnteroPositivo(array $fuente, array $claves, int $default = 1): int {
        foreach ($claves as $k) {
            if (isset($fuente[$k]) && $fuente[$k] !== '' && $fuente[$k] !== null) {
                $val = intval($fuente[$k]);
                if ($val >= 1) {
                    return $val;
                }
            }
        }
        return $default;
    }

    private static function soloDigitos($valor): string {
        return preg_replace('/\D/', '', (string)$valor);
    }

    private static function decodificarExcepciones($raw): array {
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }

        $normalizado = [];
        foreach ($raw as $fecha => $cfg) {
            $fKey = substr(trim((string)$fecha), 0, 10);
            if ($fKey === '' || !is_array($cfg)) continue;

            $labora = true;
            if (array_key_exists('labora', $cfg)) {
                $labora = ($cfg['labora'] === true || $cfg['labora'] === 1 || $cfg['labora'] === '1');
            } elseif (array_key_exists('activo', $cfg)) {
                $labora = ($cfg['activo'] === true || $cfg['activo'] === 1 || $cfg['activo'] === '1');
            } elseif (!empty($cfg['bloqueado'])) {
                $labora = false;
            }

            $horasRaw = $cfg['bloques_bloqueados'] ?? $cfg['horas_bloqueadas'] ?? [];
            $horasNorm = [];
            if (is_array($horasRaw)) {
                foreach ($horasRaw as $h) {
                    $hStr = substr(trim((string)$h), 0, 5);
                    if ($hStr !== '') $horasNorm[] = $hStr;
                }
            }
            $horasNorm = array_values(array_unique($horasNorm));

            $entry = [
                'labora'             => $labora,
                'activo'             => $labora,
                'bloqueado'          => !$labora,
                'bloques_bloqueados' => $horasNorm,
                'horas_bloqueadas'   => $horasNorm,
            ];

            if (isset($cfg['cupos_max'])) {
                $entry['cupos_max'] = (int)$cfg['cupos_max'];
            }
            if (isset($cfg['modalidad'])) {
                $entry['modalidad'] = $cfg['modalidad'];
            }

            $normalizado[$fKey] = $entry;
        }

        return $normalizado;
    }

    /**
     * GET /api/medico/ajustes?medico_id=X
     */
    public static function obtenerTodo() {
        try {
            $idParam = isset($_GET['medico_id']) ? intval($_GET['medico_id']) : 0;
            if ($idParam <= 0) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "ID de médico inválido"], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            self::asegurarTablasAuxiliares($pdo);

            $stmtPerf = $pdo->prepare("SELECT * FROM gm_usuarios_extendidos WHERE user_id = ? OR id = ? LIMIT 1");
            $stmtPerf->execute([$idParam, $idParam]);
            $perfilBase = $stmtPerf->fetch(PDO::FETCH_ASSOC);
            if (!$perfilBase) {
                $perfilBase = [];
            }

            $idsInfo = self::resolverIdsMedico($pdo, $idParam);
            $realMedicoId = $idsInfo['principal'];
            $todosIds = $idsInfo['todos'];

            $stmtEsp = $pdo->query("SELECT id, nombre, slug FROM gm_especialidades ORDER BY nombre ASC");
            $especialidades = $stmtEsp ? $stmtEsp->fetchAll(PDO::FETCH_ASSOC) : [];

            $ubicacionesPermitidas = [];
            try {
                $stmtUbi = $pdo->query("SELECT id, pais, codigo_pais, bandera, estado, ciudad, activo FROM gm_ubicaciones_permitidas WHERE activo = 1 ORDER BY pais ASC, estado ASC, ciudad ASC");
                if ($stmtUbi) {
                    $ubicacionesPermitidas = $stmtUbi->fetchAll(PDO::FETCH_ASSOC);
                }
            } catch (Exception $e) {
                $ubicacionesPermitidas = [];
            }

            $metas = self::obtenerMeta($pdo, $todosIds);
            $excepcionesFechas = self::decodificarExcepciones($metas['excepciones_fechas'] ?? '{}');

            $redesFuente = $perfilBase['redes_sociales'] ?? ($metas['redes_sociales_lista'] ?? '[]');
            $redesRaw = json_decode($redesFuente, true);
            $redesLista = [];
            if (is_array($redesRaw)) {
                foreach ($redesRaw as $r) {
                    if (is_array($r) && !empty($r['red'])) {
                        $redesLista[] = [
                            'red'     => $r['red'],
                            'usuario' => $r['usuario'] ?? ''
                        ];
                    }
                }
            }

            $sedesRaw = json_decode($metas['sedes_multiples'] ?? '[]', true);
            $sedes = [];
            if (is_array($sedesRaw)) {
                foreach ($sedesRaw as $s) {
                    if (is_string($s) && trim($s) !== '') {
                        $sedes[] = [
                            'pais'      => 'Venezuela',
                            'estado'    => '',
                            'ciudad'    => '',
                            'direccion' => $s,
                            'lat'       => '',
                            'lng'       => '',
                        ];
                    } elseif (is_array($s) && !empty($s['direccion'])) {
                        $sedes[] = [
                            'pais'      => $s['pais'] ?? 'Venezuela',
                            'estado'    => $s['estado'] ?? '',
                            'ciudad'    => $s['ciudad'] ?? '',
                            'direccion' => $s['direccion'] ?? '',
                            'lat'       => $s['lat'] ?? '',
                            'lng'       => $s['lng'] ?? '',
                        ];
                    }
                }
            }

            $metodosRaw = json_decode($metas['metodos_cobro'] ?? '[]', true);
            $metodosCobro = [];
            if (is_array($metodosRaw)) {
                foreach ($metodosRaw as $m) {
                    if (is_array($m) && !empty($m['banco'])) {
                        $metodosCobro[] = [
                            'tipo'          => $m['tipo'] ?? 'pago_movil',
                            'banco'         => $m['banco'] ?? '',
                            'cedula_tipo'   => $m['cedula_tipo'] ?? 'V',
                            'cedula'        => $m['cedula'] ?? '',
                            'telefono'      => $m['telefono'] ?? '',
                            'numero_cuenta' => $m['numero_cuenta'] ?? '',
                        ];
                    }
                }
            }

            $avatarUrl = $metas['avatar_url'] ?? '';
            if (!empty($avatarUrl) && strpos($avatarUrl, '/uploads/avatars/') !== false) {
                $archivoAvatar = basename(parse_url($avatarUrl, PHP_URL_PATH));
                $host = $_SERVER['HTTP_HOST'] ?? 'api.ginevapp.com';
                if (!empty($archivoAvatar)) {
                    $avatarUrl = "https://$host/api/medico/avatar/ver?file=$archivoAvatar";
                }
            }

            $inicioFactura = self::primerEnteroPositivo($metas, ['inicio_factura', 'numero_control', 'numero_inicio_factura'], 1);
            $inicioPresupuesto = self::primerEnteroPositivo($metas, ['inicio_presupuesto', 'numero_inicio_presupuesto'], 1);

            $perfilCompleto = array_merge($perfilBase, [
                'user_id'                   => $realMedicoId,
                'avatar_url'                => $avatarUrl,
                'tagline'                   => !empty($perfilBase['tagline']) ? $perfilBase['tagline'] : ($metas['tagline'] ?? ''),
                'bio'                       => $metas['bio'] ?? '',
                'redes_sociales'            => $redesLista,
                'segundo_nombre'            => !empty($perfilBase['segundo_nombre']) ? $perfilBase['segundo_nombre'] : ($metas['segundo_nombre'] ?? ''),
                'segundo_apellido'          => !empty($perfilBase['segundo_apellido']) ? $perfilBase['segundo_apellido'] : ($metas['segundo_apellido'] ?? ''),
                'ocupacion'                 => !empty($perfilBase['ocupacion']) ? $perfilBase['ocupacion'] : ($metas['ocupacion'] ?? 'Médico Cirujano'),
                'universidad'               => !empty($perfilBase['universidad']) ? $perfilBase['universidad'] : ($metas['universidad'] ?? ''),
                'especialidad'              => !empty($perfilBase['especialidad']) ? $perfilBase['especialidad'] : ($metas['especialidad'] ?? ''),
                'mpps'                      => !empty($perfilBase['mpps']) ? $perfilBase['mpps'] : ($metas['mpps'] ?? ''),
                'cmm'                       => !empty($perfilBase['cmm']) ? $perfilBase['cmm'] : ($metas['cmm'] ?? ''),
                'rif_tipo'                  => $metas['rif_tipo'] ?? 'V',
                'rif_num'                   => $metas['rif_num'] ?? '',
                'pais_fiscal'               => !empty($perfilBase['pais']) ? $perfilBase['pais'] : ($metas['pais_fiscal'] ?? 'Venezuela'),
                'estado_fiscal'             => !empty($perfilBase['estado']) ? $perfilBase['estado'] : ($metas['estado_fiscal'] ?? ''),
                'direccion_fiscal'          => !empty($perfilBase['direccion_detalle']) ? $perfilBase['direccion_detalle'] : ($metas['direccion_fiscal'] ?? ''),
                'inicio_factura'            => $inicioFactura,
                'numero_control'            => $inicioFactura,
                'numero_inicio_factura'     => $inicioFactura,
                'inicio_presupuesto'        => $inicioPresupuesto,
                'numero_inicio_presupuesto' => $inicioPresupuesto,
                'sedes'                     => $sedes,
                'metodos_cobro'             => $metodosCobro,
                'excepciones_fechas'        => empty($excepcionesFechas) ? (object)[] : $excepcionesFechas,
            ]);

            $placeholdersCal = implode(',', array_fill(0, count($todosIds), '?'));
            $stmtCal = $pdo->prepare("SELECT * FROM gm_calendarios WHERE medico_id IN ($placeholdersCal) ORDER BY id DESC");
            $stmtCal->execute($todosIds);
            $calendariosRaw = $stmtCal->fetchAll(PDO::FETCH_ASSOC);
            $calendarios = [];
            foreach ($calendariosRaw as $cal) {
                $cal['dias_config'] = !empty($cal['dias_config']) ? json_decode($cal['dias_config'], true) : [];
                $calendarios[] = $cal;
            }

            $placeholdersAsis = implode(',', array_fill(0, count($todosIds), '?'));
            $stmtAsis = $pdo->prepare("
                SELECT DISTINCT u.* FROM gm_usuarios_extendidos u
                INNER JOIN gm_medico_meta m ON m.meta_key = CONCAT('asistente_', u.user_id) AND m.medico_id IN ($placeholdersAsis)
                WHERE u.rol_medico = 'gm_asistente'
                ORDER BY u.id DESC
            ");
            $stmtAsis->execute($todosIds);
            $asistentes = $stmtAsis->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                "status" => "success",
                "data"   => [
                    "perfil"                 => $perfilCompleto,
                    "especialidades"         => $especialidades,
                    "ubicaciones_permitidas" => $ubicacionesPermitidas,
                    "calendarios"            => $calendarios,
                    "asistentes"             => $asistentes,
                    "metodos_cobro"          => $metodosCobro,
                    "excepciones_fechas"     => empty($excepcionesFechas) ? (object)[] : $excepcionesFechas,
                ]
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * PUT /api/medico/ajustes
     * Guarda las excepciones de fechas (bloqueos de día completo, bloqueos de bloques horarios y cupos_max)
     */
    public static function actualizarAjustes(array $input = []) {
        try {
            if (empty($input)) {
                $rawBody = file_get_contents('php://input');
                $decoded = json_decode($rawBody, true);
                $input = is_array($decoded) ? $decoded : $_POST;
            }

            $fuente = (isset($input['data']) && is_array($input['data']))
                ? array_merge($input['data'], $input)
                : $input;

            $idParam = intval(
                $fuente['medico_id']
                ?? $fuente['user_id']
                ?? ($_GET['medico_id'] ?? 0)
                ?? ($fuente['perfil']['user_id'] ?? 0)
                ?? ($fuente['perfil']['id'] ?? 0)
            );

            if ($idParam <= 0) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "ID de médico requerido"], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            self::asegurarTablasAuxiliares($pdo);
            $idsInfo = self::resolverIdsMedico($pdo, $idParam);
            $medicoId = $idsInfo['principal'];
            $todosIds = $idsInfo['todos'];

            // Priorizar excepciones_fechas de la raíz si tiene datos o viene explícito; si viene vacío en raíz, revisar perfil
            $rawExc = [];
            if (array_key_exists('excepciones_fechas', $fuente) && !empty($fuente['excepciones_fechas'])) {
                $rawExc = $fuente['excepciones_fechas'];
            } elseif (isset($fuente['perfil']['excepciones_fechas']) && !empty($fuente['perfil']['excepciones_fechas'])) {
                $rawExc = $fuente['perfil']['excepciones_fechas'];
            } elseif (array_key_exists('excepciones_fechas', $fuente)) {
                $rawExc = $fuente['excepciones_fechas'];
            } elseif (isset($fuente['perfil']) && is_array($fuente['perfil']) && array_key_exists('excepciones_fechas', $fuente['perfil'])) {
                $rawExc = $fuente['perfil']['excepciones_fechas'];
            } elseif (array_key_exists('dias_especiales', $fuente)) {
                $rawExc = $fuente['dias_especiales'];
            } elseif (array_key_exists('fechas_bloqueadas', $fuente)) {
                $rawExc = $fuente['fechas_bloqueadas'];
            }

            $excArr = self::decodificarExcepciones($rawExc);
            $excJson = json_encode(empty($excArr) ? (object)[] : $excArr, JSON_UNESCAPED_UNICODE);

            foreach ($todosIds as $idTarget) {
                self::guardarMeta($pdo, $idTarget, 'excepciones_fechas', $excJson);
            }

            echo json_encode([
                "status"  => "success",
                "mensaje" => "Ajustes y bloqueos de calendario guardados correctamente.",
                "data"    => [
                    "medico_id"          => $medicoId,
                    "excepciones_fechas" => empty($excArr) ? (object)[] : $excArr,
                ]
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * GET /api/medico/avatar/ver?file=medico_X.jpg
     */
    public static function verAvatar() {
        @ini_set('display_errors', '0');
        if (ob_get_length()) ob_end_clean();

        $archivo = basename($_GET['file'] ?? '');
        $ruta = __DIR__ . '/../../public/uploads/avatars/' . $archivo;

        if ($archivo !== '' && file_exists($ruta)) {
            $info = @getimagesize($ruta);
            header('Content-Type: ' . ($info['mime'] ?? 'image/jpeg'));
            header('Content-Length: ' . filesize($ruta));
            header('Cache-Control: public, max-age=86400');
            readfile($ruta);
            exit;
        }

        http_response_code(404);
        echo json_encode(["status" => "error", "mensaje" => "Imagen no encontrada"], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * POST /api/medico/avatar
     */
    public static function subirAvatar() {
        @ini_set('display_errors', '0');
        ob_start();

        try {
            $idParam = intval($_POST['medico_id'] ?? 0);
            if ($idParam <= 0) {
                ob_end_clean();
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "ID de médico requerido"], JSON_UNESCAPED_UNICODE);
                return;
            }

            if (!isset($_FILES['avatar']) || $_FILES['avatar']['error'] !== UPLOAD_ERR_OK) {
                $errCode = $_FILES['avatar']['error'] ?? -1;
                ob_end_clean();
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "Error al recibir archivo (código $errCode)."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $archivo = $_FILES['avatar'];

            $infoImagen = @getimagesize($archivo['tmp_name']);
            if ($infoImagen === false) {
                ob_end_clean();
                http_response_code(415);
                echo json_encode(["status" => "error", "mensaje" => "El archivo seleccionado no es una imagen válida."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $mime = $infoImagen['mime'] ?? '';
            $permitidos = [
                'image/jpeg' => 'jpg',
                'image/png'  => 'png',
                'image/webp' => 'webp',
            ];

            if (!isset($permitidos[$mime])) {
                ob_end_clean();
                http_response_code(415);
                echo json_encode(["status" => "error", "mensaje" => "Formato no permitido ($mime). Use JPG, PNG o WEBP."], JSON_UNESCAPED_UNICODE);
                return;
            }

            if ($archivo['size'] > 5 * 1024 * 1024) {
                ob_end_clean();
                http_response_code(413);
                echo json_encode(["status" => "error", "mensaje" => "La imagen supera el límite de 5 MB."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            self::asegurarTablasAuxiliares($pdo);
            $idsInfo = self::resolverIdsMedico($pdo, $idParam);
            $medicoId = $idsInfo['principal'];

            $dirDestino = __DIR__ . '/../../public/uploads/avatars';
            if (!is_dir($dirDestino)) {
                @mkdir($dirDestino, 0777, true);
            }
            if (!is_writable($dirDestino)) {
                @chmod($dirDestino, 0777);
            }

            $metas = self::obtenerMeta($pdo, $idsInfo['todos']);
            if (!empty($metas['avatar_url'])) {
                $archivoViejo = '';
                $queryStr = parse_url($metas['avatar_url'], PHP_URL_QUERY);
                if ($queryStr) {
                    parse_str($queryStr, $qParams);
                    $archivoViejo = basename($qParams['file'] ?? '');
                }
                if (empty($archivoViejo)) {
                    $pathPrevio = parse_url($metas['avatar_url'], PHP_URL_PATH);
                    $archivoViejo = $pathPrevio ? basename($pathPrevio) : '';
                }
                $rutaVieja = $dirDestino . '/' . $archivoViejo;
                if ($archivoViejo && file_exists($rutaVieja)) {
                    @unlink($rutaVieja);
                }
            }

            $ext = $permitidos[$mime];
            $nombreArchivo = 'medico_' . $medicoId . '_' . time() . '.' . $ext;
            $rutaFinal = $dirDestino . '/' . $nombreArchivo;

            if (!@move_uploaded_file($archivo['tmp_name'], $rutaFinal)) {
                ob_end_clean();
                http_response_code(500);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "No se pudo escribir el archivo en $dirDestino."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $host = $_SERVER['HTTP_HOST'] ?? 'api.ginevapp.com';
            $urlPublica = "https://$host/api/medico/avatar/ver?file=$nombreArchivo";

            self::guardarMeta($pdo, $medicoId, 'avatar_url', $urlPublica);

            ob_end_clean();
            echo json_encode([
                "status"     => "success",
                "mensaje"    => "Foto de perfil actualizada correctamente.",
                "avatar_url" => $urlPublica
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            if (ob_get_length()) ob_end_clean();
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/medico/perfil
     */
    public static function guardarPerfil() {
        try {
            $rawBody = file_get_contents('php://input');
            $input = json_decode($rawBody, true);
            if (!is_array($input) || empty($input)) {
                $input = $_POST;
            }

            // Soportar payload plano o envuelto en 'data'
            $fuente = (isset($input['data']) && is_array($input['data']))
                ? array_merge($input['data'], $input)
                : $input;

            $idParam = intval(
                $fuente['medico_id']
                ?? $fuente['user_id']
                ?? ($fuente['perfil']['user_id'] ?? 0)
                ?? ($fuente['perfil']['id'] ?? 0)
            );
            $seccion = trim((string)($fuente['seccion'] ?? ''));

            if ($idParam <= 0) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "ID de médico requerido"], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            self::asegurarTablasAuxiliares($pdo);
            $idsInfo = self::resolverIdsMedico($pdo, $idParam);
            $medicoId = $idsInfo['principal'];
            $todosIds = $idsInfo['todos'];

            // Buscar excepciones_fechas en raíz, dentro de data o dentro de perfil
            $tieneExcepciones = array_key_exists('excepciones_fechas', $fuente)
                || array_key_exists('dias_especiales', $fuente)
                || array_key_exists('fechas_bloqueadas', $fuente)
                || (isset($fuente['perfil']) && is_array($fuente['perfil']) && array_key_exists('excepciones_fechas', $fuente['perfil']));

            if ($tieneExcepciones) {
                $rawExc = $fuente['excepciones_fechas']
                    ?? $fuente['dias_especiales']
                    ?? $fuente['fechas_bloqueadas']
                    ?? ($fuente['perfil']['excepciones_fechas'] ?? []);

                $excArr = self::decodificarExcepciones($rawExc);
                $excJson = json_encode(empty($excArr) ? (object)[] : $excArr, JSON_UNESCAPED_UNICODE);

                foreach ($todosIds as $idTarget) {
                    self::guardarMeta($pdo, $idTarget, 'excepciones_fechas', $excJson);
                }

                if ($seccion === '' || $seccion === 'todo' || $seccion === 'excepciones_fechas' || $seccion === 'disponibilidad') {
                    echo json_encode([
                        "status"  => "success",
                        "mensaje" => "Disponibilidad y bloqueos guardados permanentemente.",
                        "data"    => [
                            "medico_id"          => $medicoId,
                            "excepciones_fechas" => empty($excArr) ? (object)[] : $excArr,
                        ]
                    ], JSON_UNESCAPED_UNICODE);
                    return;
                }
            }

            switch ($seccion) {
                case 'publico':
                    $avatar  = trim($fuente['avatar_url'] ?? '');
                    $tagline = trim($fuente['tagline'] ?? '');
                    $bio     = trim($fuente['bio'] ?? '');

                    $redesLimpias = [];
                    if (isset($fuente['redes_sociales']) && is_array($fuente['redes_sociales'])) {
                        foreach ($fuente['redes_sociales'] as $r) {
                            if (is_array($r) && trim($r['usuario'] ?? '') !== '') {
                                $redesLimpias[] = [
                                    'red'     => trim($r['red'] ?? 'Instagram'),
                                    'usuario' => trim($r['usuario'] ?? ''),
                                ];
                            }
                        }
                    }
                    $redesJson = json_encode($redesLimpias, JSON_UNESCAPED_UNICODE);

                    $stmt = $pdo->prepare("
                        UPDATE gm_usuarios_extendidos
                        SET tagline = ?, redes_sociales = ?
                        WHERE user_id = ? OR id = ?
                    ");
                    $stmt->execute([$tagline, $redesJson, $medicoId, $idParam]);

                    self::guardarMeta($pdo, $medicoId, 'avatar_url', $avatar);
                    self::guardarMeta($pdo, $medicoId, 'tagline', $tagline);
                    self::guardarMeta($pdo, $medicoId, 'bio', $bio);
                    self::guardarMeta($pdo, $medicoId, 'redes_sociales_lista', $redesJson);
                    $msg = "Perfil público y presencia digital actualizados.";
                    break;

                case 'biolink':
                    $slug = trim($fuente['biolink_slug'] ?? $fuente['slug'] ?? '');
                    self::guardarMeta($pdo, $medicoId, 'biolink_slug', $slug);
                    $msg = "BioLink actualizado correctamente.";
                    break;

                case 'personales':
                    $nombre    = trim($fuente['nombre'] ?? '');
                    $segNombre = trim($fuente['segundo_nombre'] ?? '');
                    $apellido  = trim($fuente['apellido'] ?? '');
                    $segApell  = trim($fuente['segundo_apellido'] ?? '');
                    $sexo      = trim($fuente['sexo'] ?? 'Femenino');
                    $fnac      = trim($fuente['fecha_nacimiento'] ?? '');

                    $stmt = $pdo->prepare("
                        UPDATE gm_usuarios_extendidos
                        SET nombre = ?, segundo_nombre = ?, apellido = ?, segundo_apellido = ?, sexo = ?, fecha_nacimiento = ?
                        WHERE user_id = ? OR id = ?
                    ");
                    $stmt->execute([$nombre, $segNombre, $apellido, $segApell, $sexo, !empty($fnac) ? $fnac : null, $medicoId, $idParam]);

                    self::guardarMeta($pdo, $medicoId, 'segundo_nombre', $segNombre);
                    self::guardarMeta($pdo, $medicoId, 'segundo_apellido', $segApell);
                    $msg = "Datos personales actualizados.";
                    break;

                case 'profesionales':
                    $ocupacion    = trim($fuente['ocupacion'] ?? '');
                    $universidad  = trim($fuente['universidad'] ?? '');
                    $especialidad = trim($fuente['especialidad'] ?? '');
                    $mpps         = trim($fuente['mpps'] ?? '');
                    $cmm          = trim($fuente['cmm'] ?? '');

                    $stmt = $pdo->prepare("
                        UPDATE gm_usuarios_extendidos
                        SET ocupacion = ?, universidad = ?, especialidad = ?, mpps = ?, cmm = ?
                        WHERE user_id = ? OR id = ?
                    ");
                    $stmt->execute([$ocupacion, $universidad, $especialidad, $mpps, $cmm, $medicoId, $idParam]);

                    self::guardarMeta($pdo, $medicoId, 'ocupacion', $ocupacion);
                    self::guardarMeta($pdo, $medicoId, 'universidad', $universidad);
                    self::guardarMeta($pdo, $medicoId, 'especialidad', $especialidad);
                    self::guardarMeta($pdo, $medicoId, 'mpps', $mpps);
                    self::guardarMeta($pdo, $medicoId, 'cmm', $cmm);
                    $msg = "Datos profesionales actualizados.";
                    break;

                case 'fiscales':
                    $rifTipo = trim($fuente['rif_tipo'] ?? 'V');
                    $rifNum  = self::soloDigitos($fuente['rif_num'] ?? '');
                    $pais    = trim($fuente['pais_fiscal'] ?? 'Venezuela');
                    $estado  = trim($fuente['estado_fiscal'] ?? '');
                    $dir     = trim($fuente['direccion_fiscal'] ?? '');

                    $inicioFactura = self::primerEnteroPositivo($fuente, [
                        'inicio_factura',
                        'numero_control',
                        'numero_inicio_factura',
                        'inicioFactura',
                        'numeroControl',
                        'correlativo_factura'
                    ], 1);

                    $inicioPresupuesto = self::primerEnteroPositivo($fuente, [
                        'inicio_presupuesto',
                        'numero_inicio_presupuesto',
                        'inicioPresupuesto',
                        'correlativo_presupuesto'
                    ], 1);

                    $stmt = $pdo->prepare("
                        UPDATE gm_usuarios_extendidos
                        SET pais = ?, estado = ?, direccion_detalle = ?
                        WHERE user_id = ? OR id = ?
                    ");
                    $stmt->execute([$pais, $estado, $dir, $medicoId, $idParam]);

                    self::guardarMeta($pdo, $medicoId, 'rif_tipo', $rifTipo);
                    self::guardarMeta($pdo, $medicoId, 'rif_num', $rifNum);
                    self::guardarMeta($pdo, $medicoId, 'pais_fiscal', $pais);
                    self::guardarMeta($pdo, $medicoId, 'estado_fiscal', $estado);
                    self::guardarMeta($pdo, $medicoId, 'direccion_fiscal', $dir);
                    self::guardarMeta($pdo, $medicoId, 'inicio_factura', (string)$inicioFactura);
                    self::guardarMeta($pdo, $medicoId, 'numero_control', (string)$inicioFactura);
                    self::guardarMeta($pdo, $medicoId, 'inicio_presupuesto', (string)$inicioPresupuesto);
                    $msg = "Datos fiscales y correlativos actualizados.";
                    break;

                case 'bancarios':
                case 'metodos_cobro':
                    $metodosLimpios = [];
                    if (isset($fuente['metodos_cobro']) && is_array($fuente['metodos_cobro'])) {
                        foreach ($fuente['metodos_cobro'] as $m) {
                            if (!is_array($m)) continue;
                            $tipo         = trim($m['tipo'] ?? 'pago_movil');
                            $banco        = trim($m['banco'] ?? '');
                            $cedTipo      = trim($m['cedula_tipo'] ?? 'V');
                            $cedula       = self::soloDigitos($m['cedula'] ?? '');
                            $telefono     = self::soloDigitos($m['telefono'] ?? '');
                            $numeroCuenta = self::soloDigitos($m['numero_cuenta'] ?? '');

                            if ($banco !== '' && $cedula !== '') {
                                $metodosLimpios[] = [
                                    'tipo'          => ($tipo === 'transferencia') ? 'transferencia' : 'pago_movil',
                                    'banco'         => $banco,
                                    'cedula_tipo'   => in_array($cedTipo, ['V', 'E', 'J']) ? $cedTipo : 'V',
                                    'cedula'        => $cedula,
                                    'telefono'      => ($tipo === 'pago_movil') ? $telefono : '',
                                    'numero_cuenta' => ($tipo === 'transferencia') ? $numeroCuenta : '',
                                ];
                            }
                        }
                    }
                    self::guardarMeta($pdo, $medicoId, 'metodos_cobro', json_encode($metodosLimpios, JSON_UNESCAPED_UNICODE));
                    $msg = "Métodos de cobro y datos bancarios actualizados.";
                    break;

                case 'sedes':
                    $sedesLimpias = [];
                    if (isset($fuente['sedes']) && is_array($fuente['sedes'])) {
                        foreach ($fuente['sedes'] as $s) {
                            if (is_array($s) && trim($s['direccion'] ?? '') !== '') {
                                $sedesLimpias[] = [
                                    'pais'      => trim($s['pais'] ?? 'Venezuela'),
                                    'estado'    => trim($s['estado'] ?? ''),
                                    'ciudad'    => trim($s['ciudad'] ?? ''),
                                    'direccion' => trim($s['direccion'] ?? ''),
                                    'lat'       => trim($s['lat'] ?? ''),
                                    'lng'       => trim($s['lng'] ?? ''),
                                ];
                            }
                        }
                    }
                    self::guardarMeta($pdo, $medicoId, 'sedes_multiples', json_encode($sedesLimpias, JSON_UNESCAPED_UNICODE));
                    $msg = "Sedes de atención actualizadas.";
                    break;

                default:
                    $msg = "Cambios guardados.";
                    break;
            }

            echo json_encode([
                "status"  => "success",
                "mensaje" => $msg,
                "data"    => [
                    "medico_id"          => $medicoId,
                    "inicio_factura"     => $inicioFactura ?? null,
                    "numero_control"     => $inicioFactura ?? null,
                    "inicio_presupuesto" => $inicioPresupuesto ?? null,
                ]
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/medico/calendarios
     */
    public static function guardarCalendario() {
        try {
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) {
                $input = [];
            }
            $idParam = intval($input['medico_id'] ?? 0);
            $calId   = intval($input['id'] ?? 0);

            if ($idParam <= 0) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "ID de médico requerido"], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            self::asegurarTablasAuxiliares($pdo);
            $idsInfo = self::resolverIdsMedico($pdo, $idParam);
            $medicoId = $idsInfo['principal'];
            $todosIds = $idsInfo['todos'];

            $nombreCal = trim($input['nombre_calendario'] ?? '');
            if ($nombreCal === '') {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "El nombre del calendario es obligatorio."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $diasConfigJson     = json_encode($input['dias_config'] ?? [], JSON_UNESCAPED_UNICODE);
            $duracionBloque     = intval($input['duracion_bloque'] ?? 30);
            $cuposPorBloque     = intval($input['cupos_por_bloque'] ?? 1);
            $appointmentBuffer  = trim($input['appointment_buffer'] ?? '24 hours');
            $cancellationBuffer = trim($input['cancellation_buffer'] ?? '24 hours');
            $preventAfterDate   = !empty($input['prevent_after_date']) ? trim($input['prevent_after_date']) : null;
            $defaultStatus      = trim($input['default_status'] ?? 'reservada');

            if ($calId > 0) {
                $placeholders = implode(',', array_fill(0, count($todosIds), '?'));
                $stmt = $pdo->prepare("
                    UPDATE gm_calendarios
                    SET nombre_calendario = ?, dias_config = ?, duracion_bloque = ?, cupos_por_bloque = ?,
                        appointment_buffer = ?, cancellation_buffer = ?, prevent_after_date = ?, default_status = ?
                    WHERE id = ? AND medico_id IN ($placeholders)
                ");
                $params = array_merge([
                    $nombreCal, $diasConfigJson, $duracionBloque, $cuposPorBloque,
                    $appointmentBuffer, $cancellationBuffer, $preventAfterDate, $defaultStatus,
                    $calId
                ], $todosIds);
                $stmt->execute($params);
                $msg = "Calendario actualizado correctamente.";
            } else {
                $metas = self::obtenerMeta($pdo, $todosIds);
                $rifNum = trim($metas['rif_num'] ?? '');
                $sedes  = json_decode($metas['sedes_multiples'] ?? '[]', true);

                if ($rifNum === '' || empty($sedes)) {
                    http_response_code(422);
                    echo json_encode([
                        "status"  => "error",
                        "mensaje" => "Debe registrar su RIF en Datos Fiscales y al menos una Sede de Atención antes de crear un nuevo calendario."
                    ], JSON_UNESCAPED_UNICODE);
                    return;
                }

                $stmt = $pdo->prepare("
                    INSERT INTO gm_calendarios
                    (medico_id, nombre_calendario, dias_config, duracion_bloque, cupos_por_bloque, appointment_buffer, cancellation_buffer, prevent_after_date, default_status, estado)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'activo')
                ");
                $stmt->execute([
                    $medicoId, $nombreCal, $diasConfigJson, $duracionBloque, $cuposPorBloque,
                    $appointmentBuffer, $cancellationBuffer, $preventAfterDate, $defaultStatus
                ]);
                $msg = "Calendario creado con éxito.";
            }

            echo json_encode(["status" => "success", "mensaje" => $msg], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * DELETE /api/medico/calendarios?id=X&medico_id=Y
     */
    public static function eliminarCalendario() {
        try {
            $id      = intval($_GET['id'] ?? 0);
            $idParam = intval($_GET['medico_id'] ?? 0);

            if ($id <= 0 || $idParam <= 0) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "Parámetros inválidos"], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            $idsInfo = self::resolverIdsMedico($pdo, $idParam);
            $todosIds = $idsInfo['todos'];
            $placeholders = implode(',', array_fill(0, count($todosIds), '?'));

            $stmt = $pdo->prepare("DELETE FROM gm_calendarios WHERE id = ? AND medico_id IN ($placeholders)");
            $stmt->execute(array_merge([$id], $todosIds));

            echo json_encode(["status" => "success", "mensaje" => "Calendario eliminado."], JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/medico/asistentes
     */
    public static function crearAsistente() {
        try {
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) {
                $input = [];
            }
            $idParam  = intval($input['medico_id'] ?? 0);
            $nombre   = trim($input['nombre'] ?? '');
            $apellido = trim($input['apellido'] ?? '');
            $cedula   = trim($input['cedula'] ?? '');
            $whatsapp = trim($input['whatsapp'] ?? '');
            $email    = trim($input['email'] ?? '');

            if ($idParam <= 0 || $nombre === '' || $cedula === '' || $whatsapp === '') {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "Complete todos los campos obligatorios del asistente."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            self::asegurarTablasAuxiliares($pdo);
            $idsInfo = self::resolverIdsMedico($pdo, $idParam);
            $medicoId = $idsInfo['principal'];

            $stmtCheck = $pdo->prepare("SELECT id, user_id FROM gm_usuarios_extendidos WHERE cedula = ? OR whatsapp = ? LIMIT 1");
            $stmtCheck->execute([$cedula, $whatsapp]);
            if ($stmtCheck->fetch(PDO::FETCH_ASSOC)) {
                http_response_code(409);
                echo json_encode(["status" => "error", "mensaje" => "Ya existe un usuario registrado con esa cédula o WhatsApp."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $stmtMax = $pdo->query("SELECT COALESCE(MAX(user_id), 1000) + 1 AS siguiente FROM gm_usuarios_extendidos");
            $nuevoUserId = intval($stmtMax->fetch(PDO::FETCH_ASSOC)['siguiente']);

            $stmtIns = $pdo->prepare("
                INSERT INTO gm_usuarios_extendidos
                (user_id, tipo_identificacion, cedula, whatsapp, nombre, apellido, edad, sexo, email, rol_medico)
                VALUES (?, 'V', ?, ?, ?, ?, 0, 'Femenino', ?, 'gm_asistente')
            ");
            $stmtIns->execute([$nuevoUserId, $cedula, $whatsapp, $nombre, $apellido, $email]);

            self::guardarMeta($pdo, $medicoId, 'asistente_' . $nuevoUserId, (string)$nuevoUserId);

            echo json_encode([
                "status"  => "success",
                "mensaje" => "Asistente registrado y vinculado exitosamente."
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * DELETE /api/medico/asistentes?user_id=X&medico_id=Y
     */
    public static function eliminarAsistente() {
        try {
            $asisUserId = intval($_GET['user_id'] ?? 0);
            $idParam    = intval($_GET['medico_id'] ?? 0);

            if ($asisUserId <= 0 || $idParam <= 0) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "Parámetros inválidos"], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            $idsInfo = self::resolverIdsMedico($pdo, $idParam);
            $todosIds = $idsInfo['todos'];
            $placeholders = implode(',', array_fill(0, count($todosIds), '?'));

            $stmtMeta = $pdo->prepare("DELETE FROM gm_medico_meta WHERE medico_id IN ($placeholders) AND meta_key = ?");
            $stmtMeta->execute(array_merge($todosIds, ['asistente_' . $asisUserId]));

            $stmtUser = $pdo->prepare("DELETE FROM gm_usuarios_extendidos WHERE user_id = ? AND rol_medico = 'gm_asistente'");
            $stmtUser->execute([$asisUserId]);

            echo json_encode(["status" => "success", "mensaje" => "Asistente eliminado correctamente."], JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }
}