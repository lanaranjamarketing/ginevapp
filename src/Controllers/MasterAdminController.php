<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Services\MailerService;
use PDO;

class MasterAdminController
{
    private static function asegurarTablas(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS gm_planes (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                nombre VARCHAR(120) NOT NULL,
                descripcion TEXT NULL,
                rol_objetivo VARCHAR(50) NOT NULL DEFAULT 'gm_medico',
                precio_usd DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                duracion_dias INT NOT NULL DEFAULT 30,
                dias_prueba INT NOT NULL DEFAULT 0,
                max_pacientes INT NOT NULL DEFAULT 0,
                max_citas_mes INT NOT NULL DEFAULT 0,
                max_asistentes INT NOT NULL DEFAULT 1,
                caracteristicas_json LONGTEXT NULL,
                destacado TINYINT(1) NOT NULL DEFAULT 0,
                activo TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_plan_rol_activo (rol_objetivo, activo)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS gm_suscripciones (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                usuario_id INT UNSIGNED NOT NULL,
                plan_id INT UNSIGNED NOT NULL,
                estado VARCHAR(30) NOT NULL DEFAULT 'activa',
                fecha_inicio DATE NOT NULL,
                fecha_vencimiento DATE NOT NULL,
                monto_pagado_usd DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                metodo_pago VARCHAR(80) NULL,
                referencia_pago VARCHAR(120) NULL,
                notas TEXT NULL,
                renovacion_automatica TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_susc_usuario (usuario_id),
                KEY idx_susc_plan (plan_id),
                KEY idx_susc_estado_venc (estado, fecha_vencimiento)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS gm_configuracion (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                clave VARCHAR(120) NOT NULL,
                valor LONGTEXT NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_gm_config_clave (clave)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Asegurar columnas de trazabilidad Master en gm_pagos_cuotas
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM gm_pagos_cuotas")->fetchAll(PDO::FETCH_COLUMN);
            if (is_array($cols)) {
                if (!in_array('origen_registro', $cols, true)) {
                    $pdo->exec("ALTER TABLE gm_pagos_cuotas ADD COLUMN origen_registro VARCHAR(30) NOT NULL DEFAULT 'paciente' AFTER estatus");
                }
                if (!in_array('registrado_por_id', $cols, true)) {
                    $pdo->exec("ALTER TABLE gm_pagos_cuotas ADD COLUMN registrado_por_id INT UNSIGNED NULL DEFAULT NULL AFTER origen_registro");
                }
                if (!in_array('cita_id', $cols, true)) {
                    $pdo->exec("ALTER TABLE gm_pagos_cuotas ADD COLUMN cita_id INT UNSIGNED NULL DEFAULT NULL AFTER cuenta_id");
                }
            }
        } catch (\Throwable $e) {
            // Si aún no existe gm_pagos_cuotas, CuentasPorCobrarController la creará al operar
        }
    }

    private static function validarMasterAdmin(PDO $pdo, array $input = []): int
    {
        $masterId = (int)($_GET['master_id'] ?? $_POST['master_id'] ?? $input['master_id'] ?? 0);
        if ($masterId <= 0) {
            $headers = function_exists('getallheaders') ? getallheaders() : [];
            $masterId = (int)($headers['X-Master-Id'] ?? $headers['x-master-id'] ?? $_SERVER['HTTP_X_MASTER_ID'] ?? 0);
        }

        if ($masterId <= 0) {
            http_response_code(401);
            echo json_encode([
                'status'  => 'error',
                'mensaje' => 'Se requiere autenticación de Master Admin (master_id).',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $stmt = $pdo->prepare("
            SELECT u.id, COALESCE(e.rol_medico, '') AS rol_medico, COALESCE(e.estado_cuenta, 'activo') AS estado_cuenta
            FROM gm_usuarios u
            LEFT JOIN gm_usuarios_extendidos e ON e.user_id = u.id
            WHERE u.id = :id
            LIMIT 1
        ");
        $stmt->execute([':id' => $masterId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || $row['rol_medico'] !== 'gm_masteradmin') {
            http_response_code(403);
            echo json_encode([
                'status'  => 'error',
                'mensaje' => 'Acceso denegado: el usuario no posee privilegios gm_masteradmin.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($row['estado_cuenta'] === 'suspendido' || $row['estado_cuenta'] === 'inactivo') {
            http_response_code(403);
            echo json_encode([
                'status'  => 'error',
                'mensaje' => 'La cuenta Master Admin se encuentra suspendida.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        return $masterId;
    }

    private static function obtenerTasaBcvVigente(PDO $pdo): float
    {
        try {
            $stmt = $pdo->query("SELECT tasa_usd FROM gm_tasa_bcv ORDER BY id DESC LIMIT 1");
            $val = $stmt ? (float)$stmt->fetchColumn() : 0.0;
            if ($val > 0) {
                return $val;
            }
        } catch (\Throwable $e) {
        }

        try {
            $stmtCfg = $pdo->prepare("SELECT valor FROM gm_configuracion WHERE clave IN ('tasa_bcv', 'tasa_usd') LIMIT 1");
            $stmtCfg->execute();
            $valCfg = (float)$stmtCfg->fetchColumn();
            if ($valCfg > 0) {
                return $valCfg;
            }
        } catch (\Throwable $e) {
        }

        return 1.0;
    }

    // =========================================================================
    // 1. RESUMEN / KPIs GLOBALES
    // =========================================================================
    public static function obtenerResumen(): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo);

            $conteos = [
                'pacientes'     => 0,
                'medicos'       => 0,
                'asistentes'    => 0,
                'laboratorios'  => 0,
                'masteradmins'  => 0,
                'pendientes'    => 0,
            ];

            $sqlRoles = "
                SELECT
                    COALESCE(NULLIF(e.rol_medico, ''), 'gm_paciente') AS rol,
                    COALESCE(NULLIF(e.estado_cuenta, ''), 'activo') AS estado,
                    COUNT(*) AS total
                FROM gm_usuarios u
                LEFT JOIN gm_usuarios_extendidos e ON e.user_id = u.id
                GROUP BY rol, estado
            ";
            foreach ($pdo->query($sqlRoles)->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rol = $r['rol'];
                $est = $r['estado'];
                $tot = (int)$r['total'];

                if ($rol === 'gm_paciente') {
                    $conteos['pacientes'] += $tot;
                } elseif ($rol === 'gm_medico') {
                    $conteos['medicos'] += $tot;
                } elseif ($rol === 'gm_asistente') {
                    $conteos['asistentes'] += $tot;
                } elseif ($rol === 'gm_laboratorio') {
                    $conteos['laboratorios'] += $tot;
                } elseif ($rol === 'gm_masteradmin') {
                    $conteos['masteradmins'] += $tot;
                }

                if ($est === 'pendiente') {
                    $conteos['pendientes'] += $tot;
                }
            }

            $totalCitas = 0;
            try {
                $totalCitas = (int)$pdo->query("SELECT COUNT(*) FROM gm_citas")->fetchColumn();
            } catch (\Throwable $e) {
            }

            $suscActivas = 0;
            $ingresosSuscripciones = 0.0;
            try {
                $suscActivas = (int)$pdo->query("
                    SELECT COUNT(*) FROM gm_suscripciones
                    WHERE estado = 'activa' AND fecha_vencimiento >= CURDATE()
                ")->fetchColumn();

                $ingresosSuscripciones = (float)$pdo->query("
                    SELECT COALESCE(SUM(monto_pagado_usd), 0) FROM gm_suscripciones
                    WHERE MONTH(fecha_inicio) = MONTH(CURDATE()) AND YEAR(fecha_inicio) = YEAR(CURDATE())
                ")->fetchColumn();
            } catch (\Throwable $e) {
            }

            $pagosMasterUsd = 0.0;
            try {
                $pagosMasterUsd = (float)$pdo->query("
                    SELECT COALESCE(SUM(monto_usd), 0) FROM gm_pagos_cuotas
                    WHERE estatus = 'aprobado' AND origen_registro = 'master'
                ")->fetchColumn();
            } catch (\Throwable $e) {
            }

            echo json_encode([
                'status' => 'success',
                'data'   => [
                    'usuarios'                     => $conteos,
                    'total_citas'                  => $totalCitas,
                    'suscripciones_activas'        => $suscActivas,
                    'ingresos_mes_usd'             => round($ingresosSuscripciones, 2),
                    'pagos_citas_master_usd'       => round($pagosMasterUsd, 2),
                ],
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    // =========================================================================
    // 2. GESTIÓN DE USUARIOS (PACIENTES, MÉDICOS, ASISTENTES, LABORATORIOS)
    // =========================================================================
    public static function listarUsuarios(): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo);

            $rol      = trim((string)($_GET['rol'] ?? ''));
            $estado   = trim((string)($_GET['estado'] ?? ''));
            $busqueda = trim((string)($_GET['busqueda'] ?? ''));

            $where  = ["1=1"];
            $params = [];

            if ($rol !== '') {
                $where[] = "COALESCE(NULLIF(e.rol_medico, ''), 'gm_paciente') = :rol";
                $params[':rol'] = $rol;
            }
            if ($estado !== '') {
                $where[] = "COALESCE(NULLIF(e.estado_cuenta, ''), 'activo') = :estado";
                $params[':estado'] = $estado;
            }
            if ($busqueda !== '') {
                $where[] = "(
                    u.nombre LIKE :q OR u.apellido LIKE :q OR u.email LIKE :q
                    OR e.cedula LIKE :q OR e.telefono LIKE :q OR e.especialidad LIKE :q
                    OR e.mpps LIKE :q OR e.rif LIKE :q OR e.nombre_comercial LIKE :q
                )";
                $params[':q'] = '%' . $busqueda . '%';
            }

            $sql = "
                SELECT
                    u.id,
                    u.nombre,
                    u.apellido,
                    u.email,
                    u.fecha_registro,
                    COALESCE(NULLIF(e.rol_medico, ''), 'gm_paciente') AS rol,
                    COALESCE(NULLIF(e.estado_cuenta, ''), 'activo') AS estado_cuenta,
                    e.nacionalidad,
                    e.cedula,
                    e.telefono,
                    e.especialidad,
                    e.mpps,
                    e.cmm,
                    e.rif,
                    e.nombre_comercial,
                    e.direccion,
                    e.ciudad,
                    e.medico_jefe_id,
                    CONCAT(COALESCE(mj.nombre, ''), ' ', COALESCE(mj.apellido, '')) AS medico_jefe_nombre,
                    (
                        SELECT s.estado
                        FROM gm_suscripciones s
                        WHERE s.usuario_id = u.id
                        ORDER BY s.fecha_vencimiento DESC
                        LIMIT 1
                    ) AS suscripcion_estado,
                    (
                        SELECT s.fecha_vencimiento
                        FROM gm_suscripciones s
                        WHERE s.usuario_id = u.id
                        ORDER BY s.fecha_vencimiento DESC
                        LIMIT 1
                    ) AS suscripcion_vencimiento
                FROM gm_usuarios u
                LEFT JOIN gm_usuarios_extendidos e ON e.user_id = u.id
                LEFT JOIN gm_usuarios mj ON mj.id = e.medico_jefe_id
                WHERE " . implode(' AND ', $where) . "
                ORDER BY u.id DESC
                LIMIT 500
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $lista = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'status' => 'success',
                'total'  => count($lista),
                'data'   => $lista,
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function guardarUsuario(array $input): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo, $input);

            $id             = (int)($input['id'] ?? 0);
            $nombre         = trim((string)($input['nombre'] ?? ''));
            $apellido       = trim((string)($input['apellido'] ?? ''));
            $email          = trim((string)($input['email'] ?? ''));
            $password       = (string)($input['password'] ?? '');
            $rol            = trim((string)($input['rol'] ?? 'gm_paciente'));
            $estadoCuenta   = trim((string)($input['estado_cuenta'] ?? 'activo'));
            $nacionalidad   = trim((string)($input['nacionalidad'] ?? 'V'));
            $cedula         = trim((string)($input['cedula'] ?? ''));
            $telefono       = trim((string)($input['telefono'] ?? ''));
            $especialidad   = trim((string)($input['especialidad'] ?? ''));
            $mpps           = trim((string)($input['mpps'] ?? ''));
            $cmm            = trim((string)($input['cmm'] ?? ''));
            $rif            = trim((string)($input['rif'] ?? ''));
            $nombreComercial= trim((string)($input['nombre_comercial'] ?? ''));
            $direccion      = trim((string)($input['direccion'] ?? ''));
            $ciudad         = trim((string)($input['ciudad'] ?? ''));
            $medicoJefeId   = !empty($input['medico_jefe_id']) ? (int)$input['medico_jefe_id'] : null;

            $rolesPermitidos = ['gm_paciente', 'gm_medico', 'gm_asistente', 'gm_laboratorio', 'gm_masteradmin'];
            if (!in_array($rol, $rolesPermitidos, true)) {
                $rol = 'gm_paciente';
            }

            if ($nombre === '' || $email === '') {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'Nombre y correo electrónico son obligatorios.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            // Verificar correo duplicado
            $stmtDup = $pdo->prepare("SELECT id FROM gm_usuarios WHERE email = :email AND id <> :id LIMIT 1");
            $stmtDup->execute([':email' => $email, ':id' => $id]);
            if ($stmtDup->fetch()) {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'El correo electrónico ya está registrado por otro usuario.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo->beginTransaction();

            if ($id > 0) {
                if ($password !== '') {
                    $hash = password_hash($password, PASSWORD_BCRYPT);
                    $stmtUpd = $pdo->prepare("
                        UPDATE gm_usuarios
                        SET nombre = :nombre, apellido = :apellido, email = :email, password = :pass
                        WHERE id = :id
                    ");
                    $stmtUpd->execute([
                        ':nombre'   => $nombre,
                        ':apellido' => $apellido,
                        ':email'    => $email,
                        ':pass'     => $hash,
                        ':id'       => $id,
                    ]);
                } else {
                    $stmtUpd = $pdo->prepare("
                        UPDATE gm_usuarios
                        SET nombre = :nombre, apellido = :apellido, email = :email
                        WHERE id = :id
                    ");
                    $stmtUpd->execute([
                        ':nombre'   => $nombre,
                        ':apellido' => $apellido,
                        ':email'    => $email,
                        ':id'       => $id,
                    ]);
                }
            } else {
                if ($password === '') {
                    $password = 'Ginevapp' . date('Y') . '*';
                }
                $hash = password_hash($password, PASSWORD_BCRYPT);
                $stmtIns = $pdo->prepare("
                    INSERT INTO gm_usuarios (nombre, apellido, email, password, fecha_registro)
                    VALUES (:nombre, :apellido, :email, :pass, NOW())
                ");
                $stmtIns->execute([
                    ':nombre'   => $nombre,
                    ':apellido' => $apellido,
                    ':email'    => $email,
                    ':pass'     => $hash,
                ]);
                $id = (int)$pdo->lastInsertId();
            }

            // Upsert en gm_usuarios_extendidos
            $stmtExtCheck = $pdo->prepare("SELECT id FROM gm_usuarios_extendidos WHERE user_id = :uid LIMIT 1");
            $stmtExtCheck->execute([':uid' => $id]);
            $existeExt = (bool)$stmtExtCheck->fetch();

            if ($existeExt) {
                $stmtExt = $pdo->prepare("
                    UPDATE gm_usuarios_extendidos
                    SET rol_medico = :rol,
                        estado_cuenta = :estado,
                        nacionalidad = :nac,
                        cedula = :cedula,
                        telefono = :tel,
                        especialidad = :esp,
                        mpps = :mpps,
                        cmm = :cmm,
                        rif = :rif,
                        nombre_comercial = :ncom,
                        direccion = :dir,
                        ciudad = :ciudad,
                        medico_jefe_id = :mjefe
                    WHERE user_id = :uid
                ");
            } else {
                $stmtExt = $pdo->prepare("
                    INSERT INTO gm_usuarios_extendidos
                        (user_id, rol_medico, estado_cuenta, nacionalidad, cedula, telefono,
                         especialidad, mpps, cmm, rif, nombre_comercial, direccion, ciudad, medico_jefe_id)
                    VALUES
                        (:uid, :rol, :estado, :nac, :cedula, :tel,
                         :esp, :mpps, :cmm, :rif, :ncom, :dir, :ciudad, :mjefe)
                ");
            }

            $stmtExt->execute([
                ':uid'    => $id,
                ':rol'    => $rol,
                ':estado' => $estadoCuenta,
                ':nac'    => $nacionalidad !== '' ? $nacionalidad : 'V',
                ':cedula' => $cedula,
                ':tel'    => $telefono,
                ':esp'    => $especialidad,
                ':mpps'   => $mpps,
                ':cmm'    => $cmm,
                ':rif'    => $rif,
                ':ncom'   => $nombreComercial,
                ':dir'    => $direccion,
                ':ciudad' => $ciudad,
                ':mjefe'  => $medicoJefeId,
            ]);

            $pdo->commit();

            echo json_encode([
                'status'  => 'success',
                'mensaje' => 'Usuario guardado correctamente.',
                'id'      => $id,
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function cambiarEstadoUsuario(array $input): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo, $input);

            $userId = (int)($input['user_id'] ?? $input['id'] ?? 0);
            $estado = trim((string)($input['estado_cuenta'] ?? $input['estado'] ?? 'activo'));
            $permitidos = ['activo', 'pendiente', 'suspendido', 'inactivo'];

            if ($userId <= 0 || !in_array($estado, $permitidos, true)) {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'Parámetros inválidos.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            $stmtCheck = $pdo->prepare("SELECT id FROM gm_usuarios_extendidos WHERE user_id = :uid LIMIT 1");
            $stmtCheck->execute([':uid' => $userId]);
            if ($stmtCheck->fetch()) {
                $stmt = $pdo->prepare("UPDATE gm_usuarios_extendidos SET estado_cuenta = :est WHERE user_id = :uid");
                $stmt->execute([':est' => $estado, ':uid' => $userId]);
            } else {
                $stmt = $pdo->prepare("INSERT INTO gm_usuarios_extendidos (user_id, rol_medico, estado_cuenta) VALUES (:uid, 'gm_paciente', :est)");
                $stmt->execute([':uid' => $userId, ':est' => $estado]);
            }

            echo json_encode([
                'status'  => 'success',
                'mensaje' => 'Estado actualizado a ' . $estado . '.',
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function eliminarUsuario(array $input): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            $masterId = self::validarMasterAdmin($pdo, $input);

            $userId = (int)($input['user_id'] ?? $input['id'] ?? $_GET['id'] ?? 0);
            if ($userId <= 0) {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'ID de usuario inválido.'], JSON_UNESCAPED_UNICODE);
                return;
            }
            if ($userId === $masterId) {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'No puedes eliminar tu propia cuenta Master Admin.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM gm_suscripciones WHERE usuario_id = :uid")->execute([':uid' => $userId]);
            $pdo->prepare("DELETE FROM gm_usuarios_extendidos WHERE user_id = :uid")->execute([':uid' => $userId]);
            $pdo->prepare("DELETE FROM gm_usuarios WHERE id = :uid")->execute([':uid' => $userId]);
            $pdo->commit();

            echo json_encode([
                'status'  => 'success',
                'mensaje' => 'Usuario eliminado del sistema.',
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    // =========================================================================
    // 3. CONSULTA DE CÉDULA CNE
    // =========================================================================
    public static function consultarCedulaCne(array $input = []): void
    {
        try {
            $pdo = Database::conectar();
            self::validarMasterAdmin($pdo, $input);

            $nac    = strtoupper(trim((string)($_GET['nacionalidad'] ?? $input['nacionalidad'] ?? 'V')));
            $cedula = preg_replace('/\D+/', '', (string)($_GET['cedula'] ?? $input['cedula'] ?? ''));

            if (!in_array($nac, ['V', 'E'], true) || $cedula === '') {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'Nacionalidad y cédula requeridas.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            // Buscar primero en base de datos local
            $stmtLocal = $pdo->prepare("
                SELECT u.nombre, u.apellido, u.email, e.telefono
                FROM gm_usuarios_extendidos e
                INNER JOIN gm_usuarios u ON u.id = e.user_id
                WHERE e.cedula = :ced
                LIMIT 1
            ");
            $stmtLocal->execute([':ced' => $cedula]);
            $local = $stmtLocal->fetch(PDO::FETCH_ASSOC);
            if ($local && trim($local['nombre']) !== '') {
                echo json_encode([
                    'status' => 'success',
                    'fuente' => 'local',
                    'data'   => [
                        'nombre'   => $local['nombre'],
                        'apellido' => $local['apellido'],
                        'email'    => $local['email'],
                        'telefono' => $local['telefono'] ?? '',
                    ],
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            // Consulta pública CNE
            $url = "http://www.cne.gob.ve/web/registro_electoral/ce.php?nacionalidad={$nac}&cedula={$cedula}";
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; GinevApp/1.0)',
            ]);
            $html = curl_exec($ch);
            curl_close($ch);

            if ($html && preg_match('/Nombre:\s*<\/td>\s*<td[^>]*>\s*<b>([^<]+)<\/b>/i', $html, $m)) {
                $completo = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8')));
                $partes = explode(' ', $completo);
                $mitad = (int)ceil(count($partes) / 2);
                $nombre = implode(' ', array_slice($partes, 0, $mitad));
                $apellido = implode(' ', array_slice($partes, $mitad));

                echo json_encode([
                    'status' => 'success',
                    'fuente' => 'cne',
                    'data'   => [
                        'nombre_completo' => $completo,
                        'nombre'          => $nombre,
                        'apellido'        => $apellido,
                    ],
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            echo json_encode([
                'status'  => 'not_found',
                'mensaje' => 'No se encontraron datos públicos para la cédula consultada.',
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    // =========================================================================
    // 4. CONFIGURACIÓN GLOBAL (NOTIFICACIONES, TEMA, IDENTIDAD)
    // =========================================================================
    public static function obtenerConfiguracionGlobal(): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo);

            $stmt = $pdo->query("SELECT clave, valor FROM gm_configuracion");
            $cfg = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $cfg[$r['clave']] = $r['valor'];
            }

            echo json_encode([
                'status' => 'success',
                'data'   => $cfg,
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    private static function guardarClavesConfiguracion(PDO $pdo, array $pares): void
    {
        $stmt = $pdo->prepare("
            INSERT INTO gm_configuracion (clave, valor)
            VALUES (:k, :v)
            ON DUPLICATE KEY UPDATE valor = VALUES(valor)
        ");
        foreach ($pares as $k => $v) {
            if ($k === 'master_id') {
                continue;
            }
            $stmt->execute([
                ':k' => (string)$k,
                ':v' => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string)$v,
            ]);
        }
    }

    public static function guardarNotificaciones(array $input): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo, $input);

            $claves = [
                'evolution_url', 'evolution_instance', 'evolution_apikey',
                'whatsapp_otp_activo', 'whatsapp_plantilla_otp',
                'smtp_activo', 'smtp_host', 'smtp_port', 'smtp_encryption',
                'smtp_user', 'smtp_pass', 'smtp_from_email', 'smtp_from_name',
                'email_plantilla_otp', 'email_plantilla_html',
                'gemini_api_key', 'groq_api_key',
            ];

            $datos = [];
            foreach ($claves as $c) {
                if (array_key_exists($c, $input)) {
                    $datos[$c] = $input[$c];
                }
            }

            self::guardarClavesConfiguracion($pdo, $datos);

            echo json_encode([
                'status'  => 'success',
                'mensaje' => 'Configuración de notificaciones guardada.',
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function probarWhatsapp(array $input): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo, $input);

            $telefono = preg_replace('/\D+/', '', (string)($input['telefono'] ?? ''));
            if ($telefono === '') {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'Indique un número de teléfono destino.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            $stmt = $pdo->query("SELECT clave, valor FROM gm_configuracion WHERE clave LIKE 'evolution_%' OR clave LIKE 'whatsapp_%'");
            $cfg = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $cfg[$r['clave']] = $r['valor'];
            }

            $baseUrl  = rtrim((string)($input['evolution_url'] ?? $cfg['evolution_url'] ?? ''), '/');
            $instance = trim((string)($input['evolution_instance'] ?? $cfg['evolution_instance'] ?? ''));
            $apiKey   = trim((string)($input['evolution_apikey'] ?? $cfg['evolution_apikey'] ?? ''));

            if ($baseUrl === '' || $instance === '' || $apiKey === '') {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'Complete URL, Instancia y API Key de Evolution API.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            $codigoPrueba = (string)random_int(100000, 999999);
            $plantilla = (string)($input['whatsapp_plantilla_otp'] ?? $cfg['whatsapp_plantilla_otp'] ?? 'Tu código de verificación GinevApp es: {codigo}');
            $mensaje = str_replace('{codigo}', $codigoPrueba, $plantilla);

            $ch = curl_init("{$baseUrl}/message/sendText/{$instance}");
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'apikey: ' . $apiKey,
                ],
                CURLOPT_POSTFIELDS     => json_encode([
                    'number' => $telefono,
                    'text'   => $mensaje,
                ], JSON_UNESCAPED_UNICODE),
            ]);
            $resp = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            if ($err || $httpCode >= 400) {
                http_response_code(502);
                echo json_encode([
                    'status'  => 'error',
                    'mensaje' => 'Error al enviar WhatsApp (' . $httpCode . '): ' . ($err ?: $resp),
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            echo json_encode([
                'status'  => 'success',
                'mensaje' => 'Mensaje de prueba enviado por WhatsApp.',
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function probarEmail(array $input): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo, $input);

            $destino = trim((string)($input['email_destino'] ?? $input['email'] ?? ''));
            if ($destino === '' || !filter_var($destino, FILTER_VALIDATE_EMAIL)) {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'Ingrese un correo destino válido.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            if (class_exists(MailerService::class)) {
                $res = MailerService::enviarCorreo(
                    $destino,
                    'Prueba de Notificación SMTP - GinevApp',
                    '<p>Hola,</p><p>Esta es una prueba exitosa de configuración <strong>SMTP</strong> desde el panel Master Admin de <strong>GinevApp</strong>.</p>'
                );
                if (($res['status'] ?? '') === 'success') {
                    echo json_encode(['status' => 'success', 'mensaje' => 'Correo de prueba enviado correctamente.'], JSON_UNESCAPED_UNICODE);
                    return;
                }
                http_response_code(502);
                echo json_encode(['status' => 'error', 'mensaje' => $res['mensaje'] ?? 'No se pudo enviar el correo.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => 'MailerService no está disponible.'], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function guardarTema(array $input): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo, $input);

            $datos = [];
            foreach ($input as $k => $v) {
                if (strpos((string)$k, 'theme_') === 0) {
                    $datos[$k] = trim((string)$v);
                }
            }
            if (isset($input['colores']) && is_array($input['colores'])) {
                foreach ($input['colores'] as $k => $v) {
                    $datos[$k] = trim((string)$v);
                }
            }

            self::guardarClavesConfiguracion($pdo, $datos);

            echo json_encode([
                'status'  => 'success',
                'mensaje' => 'Paleta de colores del sistema actualizada.',
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function guardarIdentidad(array $input): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo, $input);

            $claves = [
                'plataforma_nombre', 'plataforma_subtitulo', 'plataforma_icono_url',
                'plataforma_color_primario', 'plataforma_soporte_whatsapp', 'plataforma_soporte_email',
            ];
            $datos = [];
            foreach ($claves as $c) {
                if (array_key_exists($c, $input)) {
                    $datos[$c] = $input[$c];
                }
            }
            self::guardarClavesConfiguracion($pdo, $datos);

            echo json_encode([
                'status'  => 'success',
                'mensaje' => 'Identidad de la plataforma guardada.',
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function subirIconoPlataforma(): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo, $_POST);

            if (!isset($_FILES['icono']) || $_FILES['icono']['error'] !== UPLOAD_ERR_OK) {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'Debe adjuntar un archivo de imagen válido.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            $ext = strtolower(pathinfo($_FILES['icono']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'svg'], true)) {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'Formato no permitido. Use PNG, JPG, WEBP o SVG.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            $dir = __DIR__ . '/../../public/uploads/identidad';
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            $nombreArchivo = 'icono_plataforma_' . time() . '.' . $ext;
            $destino = $dir . '/' . $nombreArchivo;

            if (!move_uploaded_file($_FILES['icono']['tmp_name'], $destino)) {
                http_response_code(500);
                echo json_encode(['status' => 'error', 'mensaje' => 'No se pudo guardar el archivo en el servidor.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? 'api.ginevapp.com';
            $urlPublica = "{$scheme}://{$host}/uploads/identidad/{$nombreArchivo}";

            self::guardarClavesConfiguracion($pdo, ['plataforma_icono_url' => $urlPublica]);

            echo json_encode([
                'status'  => 'success',
                'mensaje' => 'Ícono actualizado correctamente.',
                'url'     => $urlPublica,
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    // =========================================================================
    // 5. PLANES Y SUSCRIPCIONES
    // =========================================================================
    public static function listarPlanes(): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo);

            $stmt = $pdo->query("SELECT * FROM gm_planes ORDER BY destacado DESC, precio_usd ASC, id DESC");
            $planes = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($planes as &$p) {
                $p['caracteristicas'] = !empty($p['caracteristicas_json'])
                    ? (json_decode((string)$p['caracteristicas_json'], true) ?: [])
                    : [];
            }

            echo json_encode([
                'status' => 'success',
                'data'   => $planes,
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function guardarPlan(array $input): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo, $input);

            $id             = (int)($input['id'] ?? 0);
            $nombre         = trim((string)($input['nombre'] ?? ''));
            $descripcion    = trim((string)($input['descripcion'] ?? ''));
            $rolObjetivo    = trim((string)($input['rol_objetivo'] ?? 'gm_medico'));
            $precioUsd      = (float)($input['precio_usd'] ?? 0);
            $duracionDias   = max(1, (int)($input['duracion_dias'] ?? 30));
            $diasPrueba     = max(0, (int)($input['dias_prueba'] ?? 0));
            $maxPacientes   = max(0, (int)($input['max_pacientes'] ?? 0));
            $maxCitasMes    = max(0, (int)($input['max_citas_mes'] ?? 0));
            $maxAsistentes  = max(0, (int)($input['max_asistentes'] ?? 1));
            $destacado      = !empty($input['destacado']) ? 1 : 0;
            $activo         = isset($input['activo']) ? (!empty($input['activo']) ? 1 : 0) : 1;
            $caracteristicas= $input['caracteristicas'] ?? [];
            $caracJson      = is_array($caracteristicas)
                ? json_encode(array_values($caracteristicas), JSON_UNESCAPED_UNICODE)
                : (string)$caracteristicas;

            if ($nombre === '') {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'El nombre del plan es obligatorio.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            if ($id > 0) {
                $stmt = $pdo->prepare("
                    UPDATE gm_planes
                    SET nombre = :nombre, descripcion = :desc, rol_objetivo = :rol,
                        precio_usd = :precio, duracion_dias = :dur, dias_prueba = :prueba,
                        max_pacientes = :mpac, max_citas_mes = :mcit, max_asistentes = :masi,
                        caracteristicas_json = :carac, destacado = :dest, activo = :act
                    WHERE id = :id
                ");
                $stmt->execute([
                    ':nombre' => $nombre,
                    ':desc'   => $descripcion,
                    ':rol'    => $rolObjetivo,
                    ':precio' => $precioUsd,
                    ':dur'    => $duracionDias,
                    ':prueba' => $diasPrueba,
                    ':mpac'   => $maxPacientes,
                    ':mcit'   => $maxCitasMes,
                    ':masi'   => $maxAsistentes,
                    ':carac'  => $caracJson,
                    ':dest'   => $destacado,
                    ':act'    => $activo,
                    ':id'     => $id,
                ]);
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO gm_planes
                        (nombre, descripcion, rol_objetivo, precio_usd, duracion_dias, dias_prueba,
                         max_pacientes, max_citas_mes, max_asistentes, caracteristicas_json, destacado, activo)
                    VALUES
                        (:nombre, :desc, :rol, :precio, :dur, :prueba,
                         :mpac, :mcit, :masi, :carac, :dest, :act)
                ");
                $stmt->execute([
                    ':nombre' => $nombre,
                    ':desc'   => $descripcion,
                    ':rol'    => $rolObjetivo,
                    ':precio' => $precioUsd,
                    ':dur'    => $duracionDias,
                    ':prueba' => $diasPrueba,
                    ':mpac'   => $maxPacientes,
                    ':mcit'   => $maxCitasMes,
                    ':masi'   => $maxAsistentes,
                    ':carac'  => $caracJson,
                    ':dest'   => $destacado,
                    ':act'    => $activo,
                ]);
                $id = (int)$pdo->lastInsertId();
            }

            echo json_encode([
                'status'  => 'success',
                'mensaje' => 'Plan guardado correctamente.',
                'id'      => $id,
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function eliminarPlan(array $input): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo, $input);

            $id = (int)($input['id'] ?? $_GET['id'] ?? 0);
            if ($id <= 0) {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'ID de plan inválido.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo->prepare("DELETE FROM gm_planes WHERE id = :id")->execute([':id' => $id]);

            echo json_encode([
                'status'  => 'success',
                'mensaje' => 'Plan eliminado.',
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function listarSuscripciones(): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo);

            $sql = "
                SELECT
                    s.*,
                    u.nombre AS usuario_nombre,
                    u.apellido AS usuario_apellido,
                    u.email AS usuario_email,
                    COALESCE(e.rol_medico, 'gm_medico') AS usuario_rol,
                    e.especialidad,
                    p.nombre AS plan_nombre,
                    p.precio_usd AS plan_precio_usd,
                    p.duracion_dias AS plan_duracion_dias,
                    DATEDIFF(s.fecha_vencimiento, CURDATE()) AS dias_restantes
                FROM gm_suscripciones s
                INNER JOIN gm_usuarios u ON u.id = s.usuario_id
                LEFT JOIN gm_usuarios_extendidos e ON e.user_id = u.id
                LEFT JOIN gm_planes p ON p.id = s.plan_id
                ORDER BY s.id DESC
            ";
            $lista = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'status' => 'success',
                'data'   => $lista,
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function guardarSuscripcion(array $input): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo, $input);

            $id             = (int)($input['id'] ?? 0);
            $usuarioId      = (int)($input['usuario_id'] ?? 0);
            $planId         = (int)($input['plan_id'] ?? 0);
            $estado         = trim((string)($input['estado'] ?? 'activa'));
            $fechaInicio    = trim((string)($input['fecha_inicio'] ?? date('Y-m-d')));
            $fechaVenc      = trim((string)($input['fecha_vencimiento'] ?? ''));
            $montoPagado    = (float)($input['monto_pagado_usd'] ?? 0);
            $metodoPago     = trim((string)($input['metodo_pago'] ?? 'Transferencia'));
            $referenciaPago = trim((string)($input['referencia_pago'] ?? ''));
            $notas          = trim((string)($input['notas'] ?? ''));

            if ($usuarioId <= 0 || $planId <= 0) {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'Seleccione el usuario y el plan.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            if ($fechaVenc === '') {
                $stmtPlan = $pdo->prepare("SELECT duracion_dias, dias_prueba, precio_usd FROM gm_planes WHERE id = :id LIMIT 1");
                $stmtPlan->execute([':id' => $planId]);
                $planRow = $stmtPlan->fetch(PDO::FETCH_ASSOC);
                $dias = (int)($planRow['duracion_dias'] ?? 30);
                if ($estado === 'trial' && !empty($planRow['dias_prueba'])) {
                    $dias = (int)$planRow['dias_prueba'];
                }
                if ($montoPagado <= 0 && isset($planRow['precio_usd'])) {
                    $montoPagado = (float)$planRow['precio_usd'];
                }
                $fechaVenc = date('Y-m-d', strtotime($fechaInicio . " +{$dias} days"));
            }

            if ($id > 0) {
                $stmt = $pdo->prepare("
                    UPDATE gm_suscripciones
                    SET usuario_id = :uid, plan_id = :pid, estado = :est,
                        fecha_inicio = :fini, fecha_vencimiento = :fvenc,
                        monto_pagado_usd = :monto, metodo_pago = :met,
                        referencia_pago = :ref, notas = :notas
                    WHERE id = :id
                ");
                $stmt->execute([
                    ':uid'   => $usuarioId,
                    ':pid'   => $planId,
                    ':est'   => $estado,
                    ':fini'  => $fechaInicio,
                    ':fvenc' => $fechaVenc,
                    ':monto' => $montoPagado,
                    ':met'   => $metodoPago,
                    ':ref'   => $referenciaPago,
                    ':notas' => $notas,
                    ':id'    => $id,
                ]);
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO gm_suscripciones
                        (usuario_id, plan_id, estado, fecha_inicio, fecha_vencimiento,
                         monto_pagado_usd, metodo_pago, referencia_pago, notas)
                    VALUES
                        (:uid, :pid, :est, :fini, :fvenc, :monto, :met, :ref, :notas)
                ");
                $stmt->execute([
                    ':uid'   => $usuarioId,
                    ':pid'   => $planId,
                    ':est'   => $estado,
                    ':fini'  => $fechaInicio,
                    ':fvenc' => $fechaVenc,
                    ':monto' => $montoPagado,
                    ':met'   => $metodoPago,
                    ':ref'   => $referenciaPago,
                    ':notas' => $notas,
                ]);
                $id = (int)$pdo->lastInsertId();
            }

            echo json_encode([
                'status'  => 'success',
                'mensaje' => 'Suscripción guardada correctamente.',
                'id'      => $id,
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function actualizarEstadoSuscripcion(array $input): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo, $input);

            $id     = (int)($input['id'] ?? 0);
            $accion = trim((string)($input['accion'] ?? $input['estado'] ?? ''));

            if ($id <= 0) {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'ID de suscripción inválido.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            if ($accion === 'renovar') {
                $dias = max(1, (int)($input['dias'] ?? 30));
                $stmt = $pdo->prepare("
                    UPDATE gm_suscripciones
                    SET estado = 'activa',
                        fecha_vencimiento = DATE_ADD(GREATEST(fecha_vencimiento, CURDATE()), INTERVAL :dias DAY)
                    WHERE id = :id
                ");
                $stmt->execute([':dias' => $dias, ':id' => $id]);
            } else {
                $estado = $accion !== '' ? $accion : 'suspendida';
                $stmt = $pdo->prepare("UPDATE gm_suscripciones SET estado = :est WHERE id = :id");
                $stmt->execute([':est' => $estado, ':id' => $id]);
            }

            echo json_encode([
                'status'  => 'success',
                'mensaje' => 'Suscripción actualizada.',
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    // =========================================================================
    // 6. FINANZAS MASTER: LISTADO DE CITAS Y REGISTRO DIRECTO DE PAGOS
    // =========================================================================

    /**
     * GET /api/master/finanzas/citas
     * Devuelve las citas médicas con su estado financiero (monto total, abonado, saldo,
     * cuenta_cobrar_id, cuotas pendientes, estatus_pago y metodos_cobro_medico).
     */
    public static function listarCitasFinanzas(array $input = []): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo, $input);

            if (class_exists(CuentasPorCobrarController::class)) {
                CuentasPorCobrarController::asegurarEsquema($pdo);
            }

            $medicoId    = (int)($_GET['medico_id'] ?? $input['medico_id'] ?? 0);
            $pacienteId  = (int)($_GET['paciente_id'] ?? $input['paciente_id'] ?? 0);
            $estatusPago = trim((string)($_GET['estatus_pago'] ?? $input['estatus_pago'] ?? ''));
            $busqueda    = trim((string)($_GET['busqueda'] ?? $input['busqueda'] ?? ''));
            $fechaDesde  = trim((string)($_GET['fecha_desde'] ?? $input['fecha_desde'] ?? ''));
            $fechaHasta  = trim((string)($_GET['fecha_hasta'] ?? $input['fecha_hasta'] ?? ''));

            $where  = ["COALESCE(c.estado_cita, 'reservada') <> 'cancelada'"];
            $params = [];

            if ($medicoId > 0) {
                $where[] = "c.medico_id = :med";
                $params[':med'] = $medicoId;
            }
            if ($pacienteId > 0) {
                $where[] = "c.paciente_id = :pac";
                $params[':pac'] = $pacienteId;
            }
            if ($fechaDesde !== '') {
                $where[] = "c.fecha_cita >= :fdesde";
                $params[':fdesde'] = $fechaDesde;
            }
            if ($fechaHasta !== '') {
                $where[] = "c.fecha_cita <= :fhasta";
                $params[':fhasta'] = $fechaHasta;
            }
            if ($busqueda !== '') {
                $where[] = "(
                    p.nombre LIKE :q OR p.apellido LIKE :q OR ep.cedula LIKE :q
                    OR m.nombre LIKE :q OR m.apellido LIKE :q OR c.procedimiento LIKE :q
                    OR CAST(c.id AS CHAR) = :qExact
                )";
                $params[':q'] = '%' . $busqueda . '%';
                $params[':qExact'] = $busqueda;
            }

            $sql = "
                SELECT
                    c.id AS cita_id,
                    c.medico_id,
                    c.paciente_id,
                    c.fecha_cita,
                    c.hora_cita,
                    c.procedimiento,
                    COALESCE(c.estado_cita, 'reservada') AS estado_cita,
                    COALESCE(c.es_financiado, 0) AS es_financiado,
                    COALESCE(c.total_usd, 0) AS total_usd,
                    CONCAT(COALESCE(p.nombre, ''), ' ', COALESCE(p.apellido, '')) AS paciente_nombre,
                    COALESCE(ep.cedula, '') AS paciente_cedula,
                    COALESCE(ep.telefono, '') AS paciente_telefono,
                    CONCAT(COALESCE(m.nombre, ''), ' ', COALESCE(m.apellido, '')) AS medico_nombre,
                    COALESCE(em.especialidad, '') AS medico_especialidad,
                    cxc.id AS cuenta_cobrar_id,
                    COALESCE(cxc.debe_usd, c.total_usd, 0) AS cxc_debe_usd,
                    COALESCE(cxc.haber_usd, 0) AS cxc_haber_usd,
                    COALESCE(cxc.saldo_usd, c.total_usd, 0) AS cxc_saldo_usd,
                    COALESCE(cxc.cantidad_cuotas, 1) AS cantidad_cuotas,
                    COALESCE(cxc.cuotas_pagadas, 0) AS cuotas_pagadas,
                    COALESCE(cxc.estado, 'pendiente') AS cxc_estado
                FROM gm_citas c
                LEFT JOIN gm_usuarios p ON p.id = c.paciente_id
                LEFT JOIN gm_usuarios_extendidos ep ON ep.user_id = c.paciente_id
                LEFT JOIN gm_usuarios m ON m.id = c.medico_id
                LEFT JOIN gm_usuarios_extendidos em ON em.user_id = c.medico_id
                LEFT JOIN gm_cuentas_por_cobrar cxc ON cxc.cita_id = c.id
                WHERE " . implode(' AND ', $where) . "
                ORDER BY c.fecha_cita DESC, c.id DESC
                LIMIT 300
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $tasaBcv = self::obtenerTasaBcvVigente($pdo);
            $cacheMetodosMedico = [];
            $resultado = [];

            foreach ($rows as $r) {
                $citaId = (int)$r['cita_id'];
                $cxcId  = (int)($r['cuenta_cobrar_id'] ?? 0);
                $medId  = (int)$r['medico_id'];

                $totalUsd = (float)$r['total_usd'];
                if ($totalUsd <= 0 && (float)$r['cxc_debe_usd'] > 0) {
                    $totalUsd = (float)$r['cxc_debe_usd'];
                }
                $abonadoUsd = (float)$r['cxc_haber_usd'];
                $saldoUsd   = $cxcId > 0 ? max(0.0, (float)$r['cxc_saldo_usd']) : $totalUsd;

                // Verificar si hay pagos en revisión o aprobados en gm_pagos_cuotas
                $pagosPorVerificar = 0;
                $ultimoPagoEstado  = '';
                try {
                    if ($cxcId > 0) {
                        $stP = $pdo->prepare("
                            SELECT estatus, COUNT(*) AS cnt
                            FROM gm_pagos_cuotas
                            WHERE cuenta_id = :cid OR cita_id = :cita
                            GROUP BY estatus
                        ");
                        $stP->execute([':cid' => $cxcId, ':cita' => $citaId]);
                    } else {
                        $stP = $pdo->prepare("
                            SELECT estatus, COUNT(*) AS cnt
                            FROM gm_pagos_cuotas
                            WHERE cita_id = :cita
                            GROUP BY estatus
                        ");
                        $stP->execute([':cita' => $citaId]);
                    }
                    foreach ($stP->fetchAll(PDO::FETCH_ASSOC) as $pr) {
                        if ($pr['estatus'] === 'por_verificar') {
                            $pagosPorVerificar += (int)$pr['cnt'];
                        }
                        $ultimoPagoEstado = (string)$pr['estatus'];
                    }
                } catch (\Throwable $e) {
                }

                if ($totalUsd > 0 && $saldoUsd <= 0.009) {
                    $estPago = 'pagado';
                } elseif ($pagosPorVerificar > 0) {
                    $estPago = 'por_verificar';
                } elseif ($abonadoUsd > 0 && $saldoUsd > 0.009) {
                    $estPago = 'parcial';
                } else {
                    $estPago = 'pendiente';
                }

                if ($estatusPago !== '' && $estPago !== $estatusPago) {
                    continue;
                }

                // Cargar cuotas detalle si existe cuenta_cobrar_id
                $cuotasDetalle = [];
                if ($cxcId > 0) {
                    try {
                        $stCuotas = $pdo->prepare("
                            SELECT id, numero_cuota, total_cuotas, fecha_vencimiento,
                                   monto_cuota_usd, monto_pagado_usd, saldo_cuota_usd, estado
                            FROM gm_cuentas_por_cobrar_cuotas
                            WHERE cuenta_id = :cid
                            ORDER BY numero_cuota ASC
                        ");
                        $stCuotas->execute([':cid' => $cxcId]);
                        $cuotasDetalle = $stCuotas->fetchAll(PDO::FETCH_ASSOC);
                    } catch (\Throwable $e) {
                    }
                }

                if (!isset($cacheMetodosMedico[$medId])) {
                    $cacheMetodosMedico[$medId] = class_exists(CuentasPorCobrarController::class)
                        ? CuentasPorCobrarController::obtenerMetodosCobroMedico($pdo, $medId)
                        : [];
                }

                $resultado[] = [
                    'cita_id'              => $citaId,
                    'medico_id'            => $medId,
                    'medico_nombre'        => trim((string)$r['medico_nombre']),
                    'medico_especialidad'  => (string)$r['medico_especialidad'],
                    'paciente_id'          => (int)$r['paciente_id'],
                    'paciente_nombre'      => trim((string)$r['paciente_nombre']),
                    'paciente_cedula'      => (string)$r['paciente_cedula'],
                    'paciente_telefono'    => (string)$r['paciente_telefono'],
                    'fecha_cita'           => (string)$r['fecha_cita'],
                    'hora_cita'            => (string)$r['hora_cita'],
                    'procedimiento'        => (string)$r['procedimiento'],
                    'estado_cita'          => (string)$r['estado_cita'],
                    'es_financiado'        => (int)$r['es_financiado'],
                    'cuenta_cobrar_id'     => $cxcId,
                    'total_usd'            => round($totalUsd, 2),
                    'abonado_usd'          => round($abonadoUsd, 2),
                    'saldo_usd'            => round($saldoUsd, 2),
                    'saldo_bs'             => round($saldoUsd * $tasaBcv, 2),
                    'cantidad_cuotas'      => (int)$r['cantidad_cuotas'],
                    'cuotas_pagadas'       => (int)$r['cuotas_pagadas'],
                    'estatus_pago'         => $estPago,
                    'pagos_por_verificar'  => $pagosPorVerificar,
                    'ultimo_pago_estado'   => $ultimoPagoEstado,
                    'cuotas_detalle'       => $cuotasDetalle,
                    'metodos_cobro_medico' => $cacheMetodosMedico[$medId],
                ];
            }

            echo json_encode([
                'status'   => 'success',
                'tasa_bcv' => $tasaBcv,
                'total'    => count($resultado),
                'data'     => $resultado,
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/master/finanzas/pagos
     * Registra un pago de cita/cuota directamente desde el Master Admin en estado 'aprobado'.
     * Actualiza gm_cuentas_por_cobrar (haber/saldo), gm_cuentas_por_cobrar_cuotas (FIFO),
     * inserta en gm_pagos_cuotas (estatus='aprobado', origen_registro='master')
     * y asienta el ingreso en el DEBE de gm_finanzas del médico.
     */
    public static function registrarPagoCitaMaster(array $input): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            $masterId = self::validarMasterAdmin($pdo, $input);

            if (class_exists(CuentasPorCobrarController::class)) {
                CuentasPorCobrarController::asegurarEsquema($pdo);
            }

            $citaId        = (int)($input['cita_id'] ?? 0);
            $cuentaId      = (int)($input['cuenta_id'] ?? $input['cuenta_cobrar_id'] ?? 0);
            $cuotaNumero   = max(1, (int)($input['cuota_numero'] ?? 1));
            $monedaPagada  = strtoupper(trim((string)($input['moneda_pagada'] ?? $input['moneda'] ?? 'USD')));
            $montoIngresado= (float)($input['monto_pagado'] ?? $input['monto'] ?? 0);
            $metodoPago    = trim((string)($input['metodo_pago'] ?? 'Transferencia'));
            $bancoDestino  = trim((string)($input['banco_destino'] ?? $input['banco'] ?? ''));
            $referencia    = trim((string)($input['referencia'] ?? ''));
            $fechaPago     = trim((string)($input['fecha_pago'] ?? date('Y-m-d')));
            $observaciones = trim((string)($input['observaciones'] ?? 'Pago registrado y aprobado por Master Admin'));

            if ($citaId <= 0 && $cuentaId <= 0) {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'Debe seleccionar una cita o cuenta por cobrar válida.'], JSON_UNESCAPED_UNICODE);
                return;
            }
            if ($montoIngresado <= 0) {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'mensaje' => 'El monto del pago debe ser mayor a 0.'], JSON_UNESCAPED_UNICODE);
                return;
            }

            $tasaBcv = (float)($input['tasa_bcv'] ?? 0);
            if ($tasaBcv <= 0) {
                $tasaBcv = self::obtenerTasaBcvVigente($pdo);
            }

            if ($monedaPagada === 'BS' || $monedaPagada === 'VES') {
                $montoBs  = round($montoIngresado, 2);
                $montoUsd = round($montoIngresado / max(0.0001, $tasaBcv), 2);
            } else {
                $montoUsd = round($montoIngresado, 2);
                $montoBs  = round($montoUsd * $tasaBcv, 2);
            }

            $pdo->beginTransaction();

            // 1. Resolver o crear la cabecera de gm_cuentas_por_cobrar
            $cxc = null;
            if ($cuentaId > 0) {
                $stCxc = $pdo->prepare("SELECT * FROM gm_cuentas_por_cobrar WHERE id = :id LIMIT 1");
                $stCxc->execute([':id' => $cuentaId]);
                $cxc = $stCxc->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            if (!$cxc && $citaId > 0) {
                $stCxc = $pdo->prepare("SELECT * FROM gm_cuentas_por_cobrar WHERE cita_id = :cid LIMIT 1");
                $stCxc->execute([':cid' => $citaId]);
                $cxc = $stCxc->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($cxc) {
                    $cuentaId = (int)$cxc['id'];
                }
            }

            if (!$cxc) {
                // Buscar datos de la cita para crear la cuenta por cobrar 1/1 de contado
                $stCita = $pdo->prepare("
                    SELECT id, medico_id, paciente_id, fecha_cita, procedimiento,
                           COALESCE(total_usd, 0) AS total_usd,
                           COALESCE(es_financiado, 0) AS es_financiado
                    FROM gm_citas
                    WHERE id = :cid
                    LIMIT 1
                ");
                $stCita->execute([':cid' => $citaId]);
                $cita = $stCita->fetch(PDO::FETCH_ASSOC);

                if (!$cita) {
                    $pdo->rollBack();
                    http_response_code(404);
                    echo json_encode(['status' => 'error', 'mensaje' => 'La cita especificada no existe.'], JSON_UNESCAPED_UNICODE);
                    return;
                }

                $medicoId   = (int)$cita['medico_id'];
                $pacienteId = (int)$cita['paciente_id'];
                $totalCita  = (float)$cita['total_usd'] > 0 ? (float)$cita['total_usd'] : $montoUsd;
                $descCxc    = 'Pago Cita #' . $citaId . ' - ' . ($cita['procedimiento'] ?: 'Consulta médica');

                if (class_exists(CuentasPorCobrarController::class) && method_exists(CuentasPorCobrarController::class, 'crearCuentaPorCobrarConCuotas')) {
                    $cuentaId = CuentasPorCobrarController::crearCuentaPorCobrarConCuotas($pdo, [
                        'titular_id'        => $medicoId,
                        'deudor_id'         => $pacienteId,
                        'cita_id'           => $citaId,
                        'origen'            => 'master_pago_cita',
                        'descripcion'       => $descCxc,
                        'fecha_credito'     => date('Y-m-d'),
                        'fecha_vencimiento' => $cita['fecha_cita'] ?: date('Y-m-d'),
                        'cantidad_cuotas'   => 1,
                        'frecuencia_cuotas' => 'contado',
                        'monto_total_usd'   => $totalCita,
                    ]);
                } else {
                    $insCxc = $pdo->prepare("
                        INSERT INTO gm_cuentas_por_cobrar
                            (titular_id, deudor_id, cita_id, origen, descripcion,
                             fecha_credito, fecha_vencimiento, cantidad_cuotas, cuotas_pagadas,
                             frecuencia_cuotas, debe_usd, haber_usd, saldo_usd, estado)
                        VALUES
                            (:tit, :deu, :cid, 'master_pago_cita', :desc,
                             CURDATE(), :fvenc, 1, 0,
                             'contado', :debe, 0.00, :saldo, 'pendiente')
                    ");
                    $insCxc->execute([
                        ':tit'   => $medicoId,
                        ':deu'   => $pacienteId,
                        ':cid'   => $citaId,
                        ':desc'  => $descCxc,
                        ':fvenc' => $cita['fecha_cita'] ?: date('Y-m-d'),
                        ':debe'  => $totalCita,
                        ':saldo' => $totalCita,
                    ]);
                    $cuentaId = (int)$pdo->lastInsertId();
                }

                $stCxc = $pdo->prepare("SELECT * FROM gm_cuentas_por_cobrar WHERE id = :id LIMIT 1");
                $stCxc->execute([':id' => $cuentaId]);
                $cxc = $stCxc->fetch(PDO::FETCH_ASSOC);
            }

            $medicoId   = (int)($cxc['titular_id'] ?? $cxc['medico_id'] ?? 0);
            $pacienteId = (int)($cxc['deudor_id'] ?? $cxc['paciente_id'] ?? 0);
            if ($citaId <= 0 && !empty($cxc['cita_id'])) {
                $citaId = (int)$cxc['cita_id'];
            }

            $debeActual  = (float)($cxc['debe_usd'] ?? $cxc['debe'] ?? $montoUsd);
            $haberActual = (float)($cxc['haber_usd'] ?? $cxc['haber'] ?? 0.0);
            $saldoActual = max(0.0, round($debeActual - $haberActual, 2));

            if ($saldoActual > 0 && $montoUsd > ($saldoActual + 0.05)) {
                $pdo->rollBack();
                http_response_code(422);
                echo json_encode([
                    'status'  => 'error',
                    'mensaje' => 'El monto ($' . number_format($montoUsd, 2) . ') excede el saldo pendiente ($' . number_format($saldoActual, 2) . ').',
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            // 2. Insertar el pago en gm_pagos_cuotas ya APROBADO por Master Admin
            $insPago = $pdo->prepare("
                INSERT INTO gm_pagos_cuotas
                    (cuenta_id, cita_id, medico_id, paciente_id, cuota_numero,
                     monto_usd, monto_bs, tasa_bcv, moneda_pagada, metodo_pago,
                     banco_destino, referencia, fecha_pago, observaciones_paciente,
                     estatus, origen_registro, registrado_por_id, validado_por_id, fecha_validacion)
                VALUES
                    (:cid, :cita, :med, :pac, :cuota,
                     :usd, :bs, :tasa, :moneda, :metodo,
                     :banco, :ref, :fpago, :obs,
                     'aprobado', 'master', :master1, :master2, NOW())
            ");
            $insPago->execute([
                ':cid'     => $cuentaId,
                ':cita'    => $citaId > 0 ? $citaId : null,
                ':med'     => $medicoId,
                ':pac'     => $pacienteId,
                ':cuota'   => $cuotaNumero,
                ':usd'     => $montoUsd,
                ':bs'      => $montoBs,
                ':tasa'    => $tasaBcv,
                ':moneda'  => $monedaPagada,
                ':metodo'  => $metodoPago,
                ':banco'   => $bancoDestino,
                ':ref'     => $referencia,
                ':fpago'   => $fechaPago !== '' ? $fechaPago : date('Y-m-d'),
                ':obs'     => $observaciones,
                ':master1' => $masterId,
                ':master2' => $masterId,
            ]);
            $pagoId = (int)$pdo->lastInsertId();

            // 3. Actualizar saldos en gm_cuentas_por_cobrar
            $nuevoHaber = round($haberActual + $montoUsd, 2);
            $nuevoSaldo = max(0.0, round($debeActual - $nuevoHaber, 2));
            $totalCuotas = max(1, (int)($cxc['cantidad_cuotas'] ?? 1));

            // Aplicar FIFO en gm_cuentas_por_cobrar_cuotas si existen filas
            $cuotasPagadas = (int)($cxc['cuotas_pagadas'] ?? 0);
            $proximaFechaVenc = $cxc['fecha_vencimiento'] ?? date('Y-m-d');

            try {
                $stCuotas = $pdo->prepare("
                    SELECT * FROM gm_cuentas_por_cobrar_cuotas
                    WHERE cuenta_id = :cid AND saldo_cuota_usd > 0
                    ORDER BY numero_cuota ASC
                ");
                $stCuotas->execute([':cid' => $cuentaId]);
                $pendientes = $stCuotas->fetchAll(PDO::FETCH_ASSOC);

                $remanente = $montoUsd;
                foreach ($pendientes as $cu) {
                    if ($remanente <= 0.004) {
                        break;
                    }
                    $saldoCu = (float)$cu['saldo_cuota_usd'];
                    $aplicar = min($remanente, $saldoCu);
                    $nuevoPagadoCu = round((float)$cu['monto_pagado_usd'] + $aplicar, 2);
                    $nuevoSaldoCu  = max(0.0, round((float)$cu['monto_cuota_usd'] - $nuevoPagadoCu, 2));
                    $estadoCu      = $nuevoSaldoCu <= 0.009 ? 'pagada' : 'parcial';

                    $updCu = $pdo->prepare("
                        UPDATE gm_cuentas_por_cobrar_cuotas
                        SET monto_pagado_usd = :pag,
                            saldo_cuota_usd  = :sal,
                            estado           = :est,
                            fecha_pago       = CASE WHEN :est2 = 'pagada' THEN CURDATE() ELSE fecha_pago END,
                            pago_cuota_id    = :pid
                        WHERE id = :id
                    ");
                    $updCu->execute([
                        ':pag'  => $nuevoPagadoCu,
                        ':sal'  => $nuevoSaldoCu,
                        ':est'  => $estadoCu,
                        ':est2' => $estadoCu,
                        ':pid'  => $pagoId,
                        ':id'   => (int)$cu['id'],
                    ]);
                    $remanente = round($remanente - $aplicar, 2);
                }

                $stCnt = $pdo->prepare("SELECT COUNT(*) FROM gm_cuentas_por_cobrar_cuotas WHERE cuenta_id = :cid AND estado = 'pagada'");
                $stCnt->execute([':cid' => $cuentaId]);
                $cuotasPagadas = (int)$stCnt->fetchColumn();

                $stProx = $pdo->prepare("
                    SELECT fecha_vencimiento FROM gm_cuentas_por_cobrar_cuotas
                    WHERE cuenta_id = :cid AND estado <> 'pagada'
                    ORDER BY numero_cuota ASC LIMIT 1
                ");
                $stProx->execute([':cid' => $cuentaId]);
                $prox = $stProx->fetchColumn();
                if ($prox) {
                    $proximaFechaVenc = (string)$prox;
                }
            } catch (\Throwable $e) {
                if ($nuevoSaldo <= 0.009) {
                    $cuotasPagadas = $totalCuotas;
                }
            }

            if ($nuevoSaldo <= 0.009) {
                $cuotasPagadas = max($cuotasPagadas, $totalCuotas);
            }
            $nuevoEstadoCxc = $nuevoSaldo <= 0.009 ? 'saldada' : 'pendiente';

            $updCxc = $pdo->prepare("
                UPDATE gm_cuentas_por_cobrar
                SET haber_usd         = :hab,
                    saldo_usd         = :sal,
                    cuotas_pagadas    = :cpag,
                    fecha_vencimiento = :fvenc,
                    estado            = :est
                WHERE id = :id
            ");
            $updCxc->execute([
                ':hab'   => $nuevoHaber,
                ':sal'   => $nuevoSaldo,
                ':cpag'  => $cuotasPagadas,
                ':fvenc' => $proximaFechaVenc,
                ':est'   => $nuevoEstadoCxc,
                ':id'    => $cuentaId,
            ]);

            // 4. Insertar el ingreso en el DEBE del Libro Diario del médico (gm_finanzas)
            $stPac = $pdo->prepare("
                SELECT CONCAT(COALESCE(u.nombre, ''), ' ', COALESCE(u.apellido, '')) AS nombre,
                       COALESCE(e.cedula, '') AS cedula
                FROM gm_usuarios u
                LEFT JOIN gm_usuarios_extendidos e ON e.user_id = u.id
                WHERE u.id = :pid LIMIT 1
            ");
            $stPac->execute([':pid' => $pacienteId]);
            $pacInfo = $stPac->fetch(PDO::FETCH_ASSOC) ?: ['nombre' => 'Paciente', 'cedula' => ''];

            $conceptoFin = trim(
                ($citaId > 0 ? "Pago Cita #{$citaId} " : "Cobro Cuenta #{$cuentaId} ") .
                "(Cuota {$cuotaNumero}/{$totalCuotas}) · {$metodoPago}" .
                ($referencia !== '' ? " Ref: {$referencia}" : '') .
                " [Master Admin]"
            );

            $insFin = $pdo->prepare("
                INSERT INTO gm_finanzas
                    (medico_id, paciente_id, cuenta_cobrar_id, fecha, concepto,
                     debe, haber, saldo, debe_bs, haber_bs, saldo_bs, tasa_bcv,
                     paciente_nombre, paciente_cedula, facturado)
                VALUES
                    (:med, :pac, :cxc, NOW(), :conc,
                     :debe, 0.00, :saldo, :debe_bs, 0.00, :saldo_bs, :tasa,
                     :pnom, :pced, 0)
            ");
            $insFin->execute([
                ':med'      => $medicoId,
                ':pac'      => $pacienteId,
                ':cxc'      => $cuentaId,
                ':conc'     => $conceptoFin,
                ':debe'     => $montoUsd,
                ':saldo'    => $montoUsd,
                ':debe_bs'  => $montoBs,
                ':saldo_bs' => $montoBs,
                ':tasa'     => $tasaBcv,
                ':pnom'     => trim((string)$pacInfo['nombre']),
                ':pced'     => (string)$pacInfo['cedula'],
            ]);

            // Si la cita ya quedó completamente saldada, confirmar cita si estaba reservada
            if ($citaId > 0 && $nuevoSaldo <= 0.009) {
                try {
                    $pdo->prepare("
                        UPDATE gm_citas
                        SET estado_cita = CASE WHEN estado_cita = 'reservada' THEN 'confirmada' ELSE estado_cita END
                        WHERE id = :cid
                    ")->execute([':cid' => $citaId]);
                } catch (\Throwable $e) {
                }
            }

            $pdo->commit();

            echo json_encode([
                'status'           => 'success',
                'mensaje'          => 'Pago registrado y aprobado correctamente. Saldo y Libro Diario actualizados.',
                'pago_id'          => $pagoId,
                'cuenta_cobrar_id' => $cuentaId,
                'monto_usd'        => $montoUsd,
                'monto_bs'         => $montoBs,
                'nuevo_saldo_usd'  => $nuevoSaldo,
                'estatus_cuenta'   => $nuevoEstadoCxc,
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * GET /api/master/finanzas/pagos
     * Devuelve el historial de pagos gestionados por Master Admin (o todos) y los KPIs financieros.
     */
    public static function listarPagosMaster(array $input = []): void
    {
        try {
            $pdo = Database::conectar();
            self::asegurarTablas($pdo);
            self::validarMasterAdmin($pdo, $input);

            if (class_exists(CuentasPorCobrarController::class)) {
                CuentasPorCobrarController::asegurarEsquema($pdo);
            }

            $soloMaster = trim((string)($_GET['solo_master'] ?? $input['solo_master'] ?? '0'));
            $medicoId   = (int)($_GET['medico_id'] ?? $input['medico_id'] ?? 0);
            $pacienteId = (int)($_GET['paciente_id'] ?? $input['paciente_id'] ?? 0);
            $fechaDesde = trim((string)($_GET['fecha_desde'] ?? $input['fecha_desde'] ?? ''));
            $fechaHasta = trim((string)($_GET['fecha_hasta'] ?? $input['fecha_hasta'] ?? ''));

            $where  = ["1=1"];
            $params = [];

            if ($soloMaster === '1' || $soloMaster === 'true') {
                $where[] = "pc.origen_registro = 'master'";
            }
            if ($medicoId > 0) {
                $where[] = "pc.medico_id = :med";
                $params[':med'] = $medicoId;
            }
            if ($pacienteId > 0) {
                $where[] = "pc.paciente_id = :pac";
                $params[':pac'] = $pacienteId;
            }
            if ($fechaDesde !== '') {
                $where[] = "pc.fecha_pago >= :fdesde";
                $params[':fdesde'] = $fechaDesde;
            }
            if ($fechaHasta !== '') {
                $where[] = "pc.fecha_pago <= :fhasta";
                $params[':fhasta'] = $fechaHasta;
            }

            $sql = "
                SELECT
                    pc.*,
                    COALESCE(pc.cita_id, cxc.cita_id) AS cita_id_resuelta,
                    c.procedimiento AS cita_procedimiento,
                    c.fecha_cita,
                    CONCAT(COALESCE(p.nombre, ''), ' ', COALESCE(p.apellido, '')) AS paciente_nombre,
                    COALESCE(ep.cedula, '') AS paciente_cedula,
                    CONCAT(COALESCE(m.nombre, ''), ' ', COALESCE(m.apellido, '')) AS medico_nombre,
                    COALESCE(em.especialidad, '') AS medico_especialidad,
                    CONCAT(COALESCE(ma.nombre, ''), ' ', COALESCE(ma.apellido, '')) AS registrado_por_nombre
                FROM gm_pagos_cuotas pc
                LEFT JOIN gm_cuentas_por_cobrar cxc ON cxc.id = pc.cuenta_id
                LEFT JOIN gm_citas c ON c.id = COALESCE(pc.cita_id, cxc.cita_id)
                LEFT JOIN gm_usuarios p ON p.id = pc.paciente_id
                LEFT JOIN gm_usuarios_extendidos ep ON ep.user_id = pc.paciente_id
                LEFT JOIN gm_usuarios m ON m.id = pc.medico_id
                LEFT JOIN gm_usuarios_extendidos em ON em.user_id = pc.medico_id
                LEFT JOIN gm_usuarios ma ON ma.id = pc.registrado_por_id
                WHERE " . implode(' AND ', $where) . "
                ORDER BY pc.id DESC
                LIMIT 400
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $pagos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $totalAprobadoUsd = 0.0;
            $totalAprobadoBs  = 0.0;
            $totalMasterUsd   = 0.0;
            $conteoMaster     = 0;

            foreach ($pagos as &$pg) {
                $usd = (float)($pg['monto_usd'] ?? 0);
                $bs  = (float)($pg['monto_bs'] ?? 0);
                $est = (string)($pg['estatus'] ?? 'aprobado');
                $ori = (string)($pg['origen_registro'] ?? 'paciente');

                if ($est === 'aprobado') {
                    $totalAprobadoUsd += $usd;
                    $totalAprobadoBs  += $bs;
                    if ($ori === 'master') {
                        $totalMasterUsd += $usd;
                        $conteoMaster++;
                    }
                }
            }
            unset($pg);

            $saldoPendienteGlobalUsd = 0.0;
            try {
                $saldoPendienteGlobalUsd = (float)$pdo->query("
                    SELECT COALESCE(SUM(saldo_usd), 0) FROM gm_cuentas_por_cobrar WHERE saldo_usd > 0
                ")->fetchColumn();
            } catch (\Throwable $e) {
            }

            echo json_encode([
                'status'   => 'success',
                'tasa_bcv' => self::obtenerTasaBcvVigente($pdo),
                'kpis'     => [
                    'total_aprobado_usd'          => round($totalAprobadoUsd, 2),
                    'total_aprobado_bs'           => round($totalAprobadoBs, 2),
                    'total_master_usd'            => round($totalMasterUsd, 2),
                    'conteo_master'               => $conteoMaster,
                    'saldo_pendiente_global_usd'  => round($saldoPendienteGlobalUsd, 2),
                ],
                'data'     => $pagos,
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }
}