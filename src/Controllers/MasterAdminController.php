<?php
namespace App\Controllers;

use App\Config\Database;
use App\Services\MailerService;
use PDO;

class MasterAdminController
{
    /**
     * Valida que la petición provenga de un usuario con rol gm_masteradmin.
     */
    private static function validarMasterAdmin(PDO $pdo, array $input = []): int
    {
        $masterId = (int)($_GET['master_id'] ?? $_GET['user_id'] ?? $_POST['master_id'] ?? $_POST['user_id'] ?? $input['master_id'] ?? $input['user_id'] ?? 0);

        if ($masterId <= 0) {
            http_response_code(401);
            echo json_encode(['status' => 'error', 'mensaje' => 'Se requiere autenticación de Master Admin (master_id).'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $stmt = $pdo->prepare("SELECT id, user_id, rol_medico, estatus FROM gm_usuarios_extendidos WHERE user_id = ? OR id = ? LIMIT 1");
        $stmt->execute([$masterId, $masterId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || $row['rol_medico'] !== 'gm_masteradmin') {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'mensaje' => 'Acceso denegado: permisos exclusivos de gm_masteradmin.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (($row['estatus'] ?? 'activo') === 'suspendido') {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'mensaje' => 'Esta cuenta Master Admin está suspendida.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        return $masterId;
    }

    /**
     * Enmascara una clave secreta para mostrarla de forma segura en el panel.
     */
    private static function enmascararClave(string $clave): string
    {
        $limpia = trim($clave);
        if ($limpia === '') {
            return '';
        }
        $len = strlen($limpia);
        if ($len <= 8) {
            return str_repeat('•', $len);
        }
        return substr($limpia, 0, 4) . '••••••••' . substr($limpia, -4);
    }

    /**
     * Asegura que existan las columnas/tablas necesarias incluso si no se ha corrido migrate.php.
     */
    private static function asegurarEstructura(PDO $pdo): void
    {
        $cols = [
            'medico_id'  => "ALTER TABLE `gm_usuarios_extendidos` ADD COLUMN `medico_id` bigint(20) DEFAULT NULL AFTER `rol_medico`",
            'estatus'    => "ALTER TABLE `gm_usuarios_extendidos` ADD COLUMN `estatus` varchar(30) NOT NULL DEFAULT 'activo' AFTER `medico_id`",
            'created_at' => "ALTER TABLE `gm_usuarios_extendidos` ADD COLUMN `created_at` datetime DEFAULT CURRENT_TIMESTAMP AFTER `estatus`",
        ];
        foreach ($cols as $col => $sql) {
            $chk = $pdo->query("SHOW COLUMNS FROM `gm_usuarios_extendidos` LIKE '$col'");
            if ($chk && !$chk->fetch()) {
                $pdo->exec($sql);
            }
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS `gm_planes` (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS `gm_suscripciones` (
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
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS `gm_ubicaciones_permitidas` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `pais` varchar(100) NOT NULL,
            `codigo_pais` varchar(10) DEFAULT '+58',
            `bandera` varchar(16) DEFAULT '🇻🇪',
            `estado` varchar(120) NOT NULL,
            `ciudad` varchar(120) NOT NULL,
            `activo` tinyint(1) NOT NULL DEFAULT 1,
            `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
            `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uk_pais_estado_ciudad` (`pais`, `estado`, `ciudad`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    }

    // =========================================================================
    // 1. RESUMEN EJECUTIVO / KPIs DEL SISTEMA
    // =========================================================================
    public static function obtenerResumen(): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo);
        self::asegurarEstructura($pdo);

        $conteos = [
            'pacientes'    => 0,
            'medicos'      => 0,
            'asistentes'   => 0,
            'laboratorios' => 0,
            'pendientes'   => 0,
        ];

        $stmtRoles = $pdo->query("SELECT rol_medico, estatus, COUNT(*) as total FROM gm_usuarios_extendidos GROUP BY rol_medico, estatus");
        while ($r = $stmtRoles->fetch(PDO::FETCH_ASSOC)) {
            $rol = $r['rol_medico'];
            $tot = (int)$r['total'];
            if (in_array($rol, ['gm_paciente', 'paciente'], true)) {
                $conteos['pacientes'] += $tot;
            } elseif (in_array($rol, ['gm_medico', 'medico'], true)) {
                $conteos['medicos'] += $tot;
            } elseif (in_array($rol, ['gm_asistente', 'asistente'], true)) {
                $conteos['asistentes'] += $tot;
            } elseif (in_array($rol, ['gm_laboratorio', 'laboratorio'], true)) {
                $conteos['laboratorios'] += $tot;
            }
            if (($r['estatus'] ?? 'activo') === 'pendiente') {
                $conteos['pendientes'] += $tot;
            }
        }

        $totalCitas = (int)$pdo->query("SELECT COUNT(*) FROM gm_citas")->fetchColumn();
        $suscripcionesActivas = (int)$pdo->query("SELECT COUNT(*) FROM gm_suscripciones WHERE estatus = 'activa' AND fecha_fin >= CURDATE()")->fetchColumn();
        $ingresosSuscripciones = (float)$pdo->query("SELECT COALESCE(SUM(monto_usd), 0) FROM gm_suscripciones WHERE estatus IN ('activa', 'vencida')")->fetchColumn();

        echo json_encode([
            'status' => 'success',
            'kpis'   => [
                'pacientes'              => $conteos['pacientes'],
                'medicos'                => $conteos['medicos'],
                'asistentes'             => $conteos['asistentes'],
                'laboratorios'           => $conteos['laboratorios'],
                'pendientes_aprobacion'  => $conteos['pendientes'],
                'total_citas'            => $totalCitas,
                'suscripciones_activas'  => $suscripcionesActivas,
                'ingresos_planes_usd'    => round($ingresosSuscripciones, 2),
            ]
        ], JSON_UNESCAPED_UNICODE);
    }

    // =========================================================================
    // 2. GESTIÓN DE PACIENTES, MÉDICOS, ASISTENTES Y LABORATORIOS
    // =========================================================================
    public static function consultarCedulaCne(array $input = []): void
    {
        $pdo = Database::conectar();
        if (empty($input)) {
            $raw = json_decode(file_get_contents('php://input'), true);
            $input = is_array($raw) ? $raw : $_POST;
        }
        self::validarMasterAdmin($pdo, $input);

        $nacionalidad = strtoupper(trim((string)($input['nacionalidad'] ?? $input['tipo'] ?? $_GET['nacionalidad'] ?? $_GET['tipo'] ?? 'V')));
        $cedula = preg_replace('/\D+/', '', (string)($input['cedula'] ?? $_GET['cedula'] ?? ''));

        if (!in_array($nacionalidad, ['V', 'E'], true) || strlen($cedula) < 5 || strlen($cedula) > 10) {
            http_response_code(422);
            echo json_encode([
                'status'  => 'error',
                'mensaje' => 'Cédula inválida. Debe contener entre 5 y 10 dígitos.',
            ], JSON_UNESCAPED_UNICODE);
            return;
        }

        // 1. Verificar primero si ya existe localmente en gm_usuarios_extendidos
        $stmtLocal = $pdo->prepare("
            SELECT nombre, apellido, edad, sexo, pais, estado, direccion_detalle, whatsapp, email
            FROM gm_usuarios_extendidos
            WHERE tipo_identificacion = :tipo AND cedula = :ced
            LIMIT 1
        ");
        $stmtLocal->execute([':tipo' => $nacionalidad, ':ced' => $cedula]);
        if ($local = $stmtLocal->fetch(PDO::FETCH_ASSOC)) {
            echo json_encode([
                'status'  => 'success',
                'fuente'  => 'local',
                'existe'  => true,
                'data'    => [
                    'nacionalidad' => $nacionalidad,
                    'cedula'       => $cedula,
                    'nombre'       => trim((string)($local['nombre'] ?? '')),
                    'apellido'     => trim((string)($local['apellido'] ?? '')),
                    'edad'         => (int)($local['edad'] ?? 0),
                    'sexo'         => (string)($local['sexo'] ?? ''),
                    'pais'         => (string)($local['pais'] ?? 'Venezuela'),
                    'estado'       => (string)($local['estado'] ?? ''),
                    'direccion'    => (string)($local['direccion_detalle'] ?? ''),
                    'whatsapp'     => (string)($local['whatsapp'] ?? ''),
                    'email'        => (string)($local['email'] ?? ''),
                ],
            ], JSON_UNESCAPED_UNICODE);
            return;
        }

        // 2. Consultar proxy hacia cedula.com.ve/web/test.php
        $url = 'https://cedula.com.ve/web/test.php';
        $postFields = http_build_query([
            'nacionalidad' => $nacionalidad,
            'cedula'       => $cedula,
        ]);

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $postFields,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/x-www-form-urlencoded',
                'Origin: https://cedula.com.ve',
                'Referer: https://cedula.com.ve/web/test.php',
                'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36',
            ],
        ]);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false || $httpCode >= 400) {
            http_response_code(502);
            echo json_encode([
                'status'  => 'error',
                'mensaje' => 'No se pudo conectar con cedula.com.ve.',
                'detalle' => $curlError,
            ], JSON_UNESCAPED_UNICODE);
            return;
        }

        $json = json_decode((string)$response, true);
        if (is_array($json)) {
            $data = $json['data'] ?? $json;
            $primerNombre    = trim((string)($data['primer_nombre'] ?? $data['nombre1'] ?? ''));
            $segundoNombre   = trim((string)($data['segundo_nombre'] ?? $data['nombre2'] ?? ''));
            $primerApellido  = trim((string)($data['primer_apellido'] ?? $data['apellido1'] ?? ''));
            $segundoApellido = trim((string)($data['segundo_apellido'] ?? $data['apellido2'] ?? ''));

            $nombres   = trim("$primerNombre $segundoNombre") ?: trim((string)($data['nombres'] ?? $data['nombre'] ?? ''));
            $apellidos = trim("$primerApellido $segundoApellido") ?: trim((string)($data['apellidos'] ?? $data['apellido'] ?? ''));

            if ($nombres !== '' || $apellidos !== '') {
                echo json_encode([
                    'status' => 'success',
                    'fuente' => 'cne',
                    'existe' => false,
                    'data'   => [
                        'nacionalidad' => $nacionalidad,
                        'cedula'       => $cedula,
                        'nombre'       => mb_convert_case($nombres, MB_CASE_TITLE, 'UTF-8'),
                        'apellido'     => mb_convert_case($apellidos, MB_CASE_TITLE, 'UTF-8'),
                        'raw'          => $data,
                    ],
                ], JSON_UNESCAPED_UNICODE);
                return;
            }
        }

        $textoLimpio = html_entity_decode(
            strip_tags(str_replace(['<br>', '<br/>', '<br />', '</td>', '</tr>'], "\n", (string)$response)),
            ENT_QUOTES,
            'UTF-8'
        );

        if (preg_match('/Nombre(?:s)?\s*:\s*([^\n\r]+)/i', $textoLimpio, $mNom) &&
            preg_match('/Apellido(?:s)?\s*:\s*([^\n\r]+)/i', $textoLimpio, $mApe)) {
            echo json_encode([
                'status' => 'success',
                'fuente' => 'cne',
                'existe' => false,
                'data'   => [
                    'nacionalidad' => $nacionalidad,
                    'cedula'       => $cedula,
                    'nombre'       => mb_convert_case(trim($mNom[1]), MB_CASE_TITLE, 'UTF-8'),
                    'apellido'     => mb_convert_case(trim($mApe[1]), MB_CASE_TITLE, 'UTF-8'),
                ],
            ], JSON_UNESCAPED_UNICODE);
            return;
        }

        http_response_code(404);
        echo json_encode([
            'status'  => 'not_found',
            'mensaje' => 'No se encontraron datos para la cédula consultada.',
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function listarUsuarios(): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo);
        self::asegurarEstructura($pdo);

        $rolFiltro = trim($_GET['rol'] ?? '');
        $busqueda  = trim($_GET['q'] ?? '');
        $estatus   = trim($_GET['estatus'] ?? '');

        $where = ["1=1"];
        $params = [];

        if ($rolFiltro !== '') {
            if ($rolFiltro === 'gm_paciente') {
                $where[] = "u.rol_medico IN ('gm_paciente', 'paciente')";
            } elseif ($rolFiltro === 'gm_medico') {
                $where[] = "u.rol_medico IN ('gm_medico', 'medico')";
            } elseif ($rolFiltro === 'gm_asistente') {
                $where[] = "u.rol_medico IN ('gm_asistente', 'asistente')";
            } elseif ($rolFiltro === 'gm_laboratorio') {
                $where[] = "u.rol_medico IN ('gm_laboratorio', 'laboratorio')";
            } else {
                $where[] = "u.rol_medico = :rol";
                $params[':rol'] = $rolFiltro;
            }
        }

        if ($estatus !== '') {
            $where[] = "COALESCE(u.estatus, 'activo') = :estatus";
            $params[':estatus'] = $estatus;
        }

        if ($busqueda !== '') {
            $where[] = "(u.nombre LIKE :q OR u.apellido LIKE :q OR u.cedula LIKE :q OR u.whatsapp LIKE :q OR u.email LIKE :q OR u.especialidad LIKE :q OR u.estado LIKE :q OR u.pais LIKE :q)";
            $params[':q'] = '%' . $busqueda . '%';
        }

        $sql = "
            SELECT 
                u.*,
                CONCAT(COALESCE(med.nombre, ''), ' ', COALESCE(med.apellido, '')) AS medico_asignado_nombre,
                (SELECT MAX(c.fecha_cita) FROM gm_citas c WHERE c.paciente_id IN (u.user_id, u.id) AND COALESCE(c.estado_cita, '') NOT IN ('cancelada', 'Cancelada')) AS ultima_cita,
                (SELECT COUNT(*) FROM gm_citas c WHERE c.paciente_id IN (u.user_id, u.id)) AS total_citas,
                (SELECT p.nombre FROM gm_suscripciones s INNER JOIN gm_planes p ON s.plan_id = p.id WHERE s.usuario_id = u.user_id AND s.estatus = 'activa' ORDER BY s.fecha_fin DESC LIMIT 1) AS plan_activo,
                (SELECT s.fecha_fin FROM gm_suscripciones s WHERE s.usuario_id = u.user_id AND s.estatus = 'activa' ORDER BY s.fecha_fin DESC LIMIT 1) AS plan_vence
            FROM gm_usuarios_extendidos u
            LEFT JOIN gm_usuarios_extendidos med ON u.medico_id = med.user_id AND u.medico_id IS NOT NULL
            WHERE " . implode(' AND ', $where) . "
            ORDER BY u.id DESC
            LIMIT 1500
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $usuarios = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'status'   => 'success',
            'usuarios' => $usuarios,
            'total'    => count($usuarios),
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function guardarUsuario(array $input): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo, $input);
        self::asegurarEstructura($pdo);

        $id          = (int)($input['id'] ?? 0);
        $rol         = trim($input['rol_medico'] ?? 'gm_paciente');
        $tipoId      = trim($input['tipo_identificacion'] ?? ($rol === 'gm_laboratorio' ? 'J' : 'V'));
        $cedula      = trim($input['cedula'] ?? '');
        $whatsapp    = preg_replace('/[^0-9]/', '', (string)($input['whatsapp'] ?? ''));
        $nombre      = trim($input['nombre'] ?? '');
        $apellido    = trim($input['apellido'] ?? '');
        $email       = trim($input['email'] ?? '');
        $especialidad = trim($input['especialidad'] ?? '');
        $mpps        = trim($input['mpps'] ?? '');
        $cmm         = trim($input['cmm'] ?? '');
        $universidad = trim($input['universidad'] ?? '');
        $pais        = trim($input['pais'] ?? 'Venezuela');
        $estado      = trim($input['estado'] ?? '');
        $direccion   = trim($input['direccion_detalle'] ?? '');
        $sexo        = trim($input['sexo'] ?? 'Femenino');
        $edad        = (int)($input['edad'] ?? 0);
        $medicoId    = !empty($input['medico_id']) ? (int)$input['medico_id'] : null;
        $estatus     = trim($input['estatus'] ?? 'activo');

        if ($nombre === '' || $cedula === '' || $whatsapp === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'Nombre, documento de identidad y WhatsApp son obligatorios.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        if ($id > 0) {
            $stmt = $pdo->prepare("
                UPDATE gm_usuarios_extendidos SET
                    tipo_identificacion = :tipo_id,
                    cedula = :cedula,
                    whatsapp = :whatsapp,
                    nombre = :nombre,
                    apellido = :apellido,
                    email = :email,
                    especialidad = :especialidad,
                    mpps = :mpps,
                    cmm = :cmm,
                    universidad = :universidad,
                    pais = :pais,
                    estado = :estado,
                    direccion_detalle = :direccion,
                    sexo = :sexo,
                    edad = :edad,
                    rol_medico = :rol,
                    medico_id = :medico_id,
                    estatus = :estatus
                WHERE id = :id
            ");
            $stmt->execute([
                ':tipo_id'      => $tipoId,
                ':cedula'       => $cedula,
                ':whatsapp'     => $whatsapp,
                ':nombre'       => $nombre,
                ':apellido'     => $apellido,
                ':email'        => $email,
                ':especialidad' => $especialidad !== '' ? $especialidad : null,
                ':mpps'         => $mpps !== '' ? $mpps : null,
                ':cmm'          => $cmm !== '' ? $cmm : null,
                ':universidad'  => $universidad !== '' ? $universidad : null,
                ':pais'         => $pais,
                ':estado'       => $estado !== '' ? $estado : null,
                ':direccion'    => $direccion !== '' ? $direccion : null,
                ':sexo'         => $sexo,
                ':edad'         => $edad,
                ':rol'          => $rol,
                ':medico_id'    => $medicoId,
                ':estatus'      => $estatus,
                ':id'           => $id,
            ]);

            echo json_encode(['status' => 'success', 'mensaje' => 'Usuario actualizado correctamente.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $chkDup = $pdo->prepare("SELECT id FROM gm_usuarios_extendidos WHERE cedula = :ced OR whatsapp = :wa LIMIT 1");
        $chkDup->execute([':ced' => $cedula, ':wa' => $whatsapp]);
        if ($chkDup->fetch()) {
            http_response_code(409);
            echo json_encode(['status' => 'error', 'mensaje' => 'Ya existe un usuario registrado con esa cédula/RIF o número de WhatsApp.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $maxUid = (int)$pdo->query("SELECT COALESCE(MAX(user_id), 1000) FROM gm_usuarios_extendidos")->fetchColumn();
        $nuevoUserId = $maxUid + 1;

        $stmtIns = $pdo->prepare("
            INSERT INTO gm_usuarios_extendidos (
                user_id, tipo_identificacion, cedula, whatsapp, nombre, apellido,
                edad, sexo, pais, estado, direccion_detalle, especialidad,
                universidad, mpps, cmm, email, rol_medico, medico_id, estatus
            ) VALUES (
                :uid, :tipo_id, :cedula, :whatsapp, :nombre, :apellido,
                :edad, :sexo, :pais, :estado, :direccion, :especialidad,
                :universidad, :mpps, :cmm, :email, :rol, :medico_id, :estatus
            )
        ");
        $stmtIns->execute([
            ':uid'          => $nuevoUserId,
            ':tipo_id'      => $tipoId,
            ':cedula'       => $cedula,
            ':whatsapp'     => $whatsapp,
            ':nombre'       => $nombre,
            ':apellido'     => $apellido,
            ':edad'         => $edad,
            ':sexo'         => $sexo,
            ':pais'         => $pais,
            ':estado'       => $estado !== '' ? $estado : null,
            ':direccion'    => $direccion !== '' ? $direccion : null,
            ':especialidad' => $especialidad !== '' ? $especialidad : null,
            ':universidad'  => $universidad !== '' ? $universidad : null,
            ':mpps'         => $mpps !== '' ? $mpps : null,
            ':cmm'          => $cmm !== '' ? $cmm : null,
            ':email'        => $email,
            ':rol'          => $rol,
            ':medico_id'    => $medicoId,
            ':estatus'      => $estatus,
        ]);

        echo json_encode([
            'status'  => 'success',
            'mensaje' => 'Registro creado exitosamente.',
            'user_id' => $nuevoUserId
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function cambiarEstadoUsuario(array $input): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo, $input);
        self::asegurarEstructura($pdo);

        $id      = (int)($input['id'] ?? 0);
        $estatus = trim($input['estatus'] ?? 'activo');

        if ($id <= 0 || !in_array($estatus, ['activo', 'pendiente', 'suspendido', 'inactivo'], true)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'Parámetros inválidos para cambio de estado.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $stmt = $pdo->prepare("UPDATE gm_usuarios_extendidos SET estatus = :est WHERE id = :id");
        $stmt->execute([':est' => $estatus, ':id' => $id]);

        echo json_encode(['status' => 'success', 'mensaje' => "Estado actualizado a '$estatus'."], JSON_UNESCAPED_UNICODE);
    }

    public static function eliminarUsuario(): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo);

        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'ID de usuario inválido.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $stmt = $pdo->prepare("DELETE FROM gm_usuarios_extendidos WHERE id = :id AND rol_medico <> 'gm_masteradmin'");
        $stmt->execute([':id' => $id]);

        echo json_encode(['status' => 'success', 'mensaje' => 'Usuario eliminado del sistema.'], JSON_UNESCAPED_UNICODE);
    }

    // =========================================================================
    // 3. CONFIGURACIÓN GLOBAL (NOTIFICACIONES, TEMA, CLAVES DE IA)
    // =========================================================================
    public static function obtenerConfiguracion(): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo);

        $stmt = $pdo->query("SELECT clave, valor, descripcion FROM gm_configuracion ORDER BY id ASC");
        $items = [];
        $mapa = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $clave = $row['clave'];
            $valor = (string)($row['valor'] ?? '');

            if (in_array($clave, ['gemini_api_key', 'groq_api_key'], true)) {
                $mapa[$clave . '_configurada'] = trim($valor) !== '';
                $mapa[$clave . '_masked']      = self::enmascararClave($valor);
                $mapa[$clave]                  = self::enmascararClave($valor);
                $row['valor']                  = self::enmascararClave($valor);
            } else {
                $mapa[$clave] = $valor;
            }

            $items[] = $row;
        }

        if (!isset($mapa['gemini_api_key_configurada'])) {
            $envGem = trim((string)(getenv('GEMINI_API_KEY') ?: ''));
            $mapa['gemini_api_key_configurada'] = $envGem !== '';
            $mapa['gemini_api_key_masked']      = self::enmascararClave($envGem);
            $mapa['gemini_api_key']             = self::enmascararClave($envGem);
        }
        if (!isset($mapa['groq_api_key_configurada'])) {
            $envGroq = trim((string)(getenv('GROQ_API_KEY') ?: ''));
            $mapa['groq_api_key_configurada'] = $envGroq !== '';
            $mapa['groq_api_key_masked']      = self::enmascararClave($envGroq);
            $mapa['groq_api_key']             = self::enmascararClave($envGroq);
        }
        if (empty($mapa['gemini_modelo'])) {
            $mapa['gemini_modelo'] = 'gemini-2.5-flash';
        }
        if (empty($mapa['groq_modelo'])) {
            $mapa['groq_modelo'] = 'whisper-large-v3-turbo';
        }
        if (!isset($mapa['ia_refinamiento_activo']) || $mapa['ia_refinamiento_activo'] === '') {
            $mapa['ia_refinamiento_activo'] = '1';
        }

        $plantillasDefecto = MailerService::plantillasHtmlDefecto();
        foreach ($plantillasDefecto as $clave => $meta) {
            if (empty($mapa[$clave])) {
                $mapa[$clave] = $meta['html'];
            }
            if (empty($mapa[$clave . '_asunto'])) {
                $mapa[$clave . '_asunto'] = $meta['asunto'];
            }
        }

        echo json_encode([
            'status'          => 'success',
            'configuracion'   => $mapa,
            'plantillas_meta' => $plantillasDefecto,
            'detalle'         => $items,
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function guardarNotificaciones(array $input): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo, $input);

        $clavesPermitidas = [
            'whatsapp_otp_activo',
            'evolution_url',
            'evolution_instance',
            'evolution_apikey',
            'whatsapp_plantilla_otp',
            'smtp_activo',
            'smtp_host',
            'smtp_port',
            'smtp_encryption',
            'smtp_user',
            'smtp_pass',
            'smtp_from_email',
            'smtp_from_name',
            'email_plantilla_otp',
            'email_plantilla_otp_asunto',
            'email_plantilla_bienvenida_medico',
            'email_plantilla_bienvenida_medico_asunto',
            'email_plantilla_cita_confirmada',
            'email_plantilla_cita_confirmada_asunto',
            'email_plantilla_documento_medico',
            'email_plantilla_documento_medico_asunto',
        ];

        $stmt = $pdo->prepare("
            INSERT INTO gm_configuracion (clave, valor)
            VALUES (:clave, :valor)
            ON DUPLICATE KEY UPDATE valor = VALUES(valor)
        ");

        $actualizados = 0;
        foreach ($clavesPermitidas as $clave) {
            if (array_key_exists($clave, $input)) {
                $stmt->execute([
                    ':clave' => $clave,
                    ':valor' => (string)$input[$clave],
                ]);
                $actualizados++;
            }
        }

        echo json_encode([
            'status'       => 'success',
            'mensaje'      => "Configuración de correo y plantillas guardada ($actualizados parámetros).",
            'actualizados' => $actualizados,
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function guardarClavesIa(array $input): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo, $input);

        $stmt = $pdo->prepare("
            INSERT INTO gm_configuracion (clave, valor, descripcion)
            VALUES (:clave, :valor, :descripcion)
            ON DUPLICATE KEY UPDATE valor = VALUES(valor)
        ");

        $actualizados = 0;

        $secretas = [
            'gemini_api_key' => 'API Key de Google Gemini para refinamiento y redacción clínica',
            'groq_api_key'   => 'API Key de Groq para transcripción de voz médica (Whisper)',
        ];

        foreach ($secretas as $clave => $desc) {
            if (array_key_exists($clave, $input)) {
                $val = trim((string)$input[$clave]);
                if ($val !== '' && strpos($val, '••••') === false && strpos($val, '***') === false) {
                    $stmt->execute([
                        ':clave'       => $clave,
                        ':valor'       => $val,
                        ':descripcion' => $desc,
                    ]);
                    $actualizados++;
                } elseif (!empty($input['limpiar_' . $clave])) {
                    $stmt->execute([
                        ':clave'       => $clave,
                        ':valor'       => '',
                        ':descripcion' => $desc,
                    ]);
                    $actualizados++;
                }
            }
        }

        $parametros = [
            'gemini_modelo'          => 'Modelo activo de Google Gemini (ej. gemini-2.5-flash)',
            'groq_modelo'            => 'Modelo activo de transcripción Groq (ej. whisper-large-v3-turbo)',
            'ia_refinamiento_activo' => 'Activa o desactiva el refinamiento clínico automático con Gemini (1/0)',
        ];

        foreach ($parametros as $clave => $desc) {
            if (array_key_exists($clave, $input)) {
                $stmt->execute([
                    ':clave'       => $clave,
                    ':valor'       => trim((string)$input[$clave]),
                    ':descripcion' => $desc,
                ]);
                $actualizados++;
            }
        }

        $stmtGet = $pdo->query("SELECT clave, valor FROM gm_configuracion WHERE clave IN ('gemini_api_key', 'groq_api_key')");
        $keysBd = ['gemini_api_key' => '', 'groq_api_key' => ''];
        while ($r = $stmtGet->fetch(PDO::FETCH_ASSOC)) {
            $keysBd[$r['clave']] = (string)($r['valor'] ?? '');
        }

        echo json_encode([
            'status'                     => 'success',
            'mensaje'                    => "Credenciales y parámetros de IA guardados correctamente ($actualizados cambios).",
            'actualizados'               => $actualizados,
            'gemini_api_key_configurada' => trim($keysBd['gemini_api_key']) !== '',
            'gemini_api_key_masked'      => self::enmascararClave($keysBd['gemini_api_key']),
            'groq_api_key_configurada'   => trim($keysBd['groq_api_key']) !== '',
            'groq_api_key_masked'        => self::enmascararClave($keysBd['groq_api_key']),
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function probarClavesIa(array $input): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo, $input);

        $stmt = $pdo->query("SELECT clave, valor FROM gm_configuracion WHERE clave IN ('gemini_api_key', 'groq_api_key', 'gemini_modelo')");
        $cfg = [];
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $cfg[$r['clave']] = trim((string)($r['valor'] ?? ''));
        }

        $geminiInput = trim((string)($input['gemini_api_key'] ?? ''));
        $geminiKey = ($geminiInput !== '' && strpos($geminiInput, '••••') === false)
            ? $geminiInput
            : ($cfg['gemini_api_key'] ?: trim((string)(getenv('GEMINI_API_KEY') ?: '')));

        $groqInput = trim((string)($input['groq_api_key'] ?? ''));
        $groqKey = ($groqInput !== '' && strpos($groqInput, '••••') === false)
            ? $groqInput
            : ($cfg['groq_api_key'] ?: trim((string)(getenv('GROQ_API_KEY') ?: '')));

        $geminiModelo = trim((string)($input['gemini_modelo'] ?? $cfg['gemini_modelo'] ?? 'gemini-2.5-flash'));
        if ($geminiModelo === '') {
            $geminiModelo = 'gemini-2.5-flash';
        }

        $resultados = [];

        if ($geminiKey === '') {
            $resultados['gemini'] = ['ok' => false, 'detalle' => 'Clave no configurada'];
        } else {
            $urlGem = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($geminiModelo) . ':generateContent?key=' . rawurlencode($geminiKey);
            $ch = curl_init($urlGem);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS     => json_encode([
                    'contents' => [
                        ['parts' => [['text' => 'Responde únicamente: OK']]]
                    ],
                    'generationConfig' => ['maxOutputTokens' => 10],
                ]),
            ]);
            $resp = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            curl_close($ch);

            if ($err === '' && $code >= 200 && $code < 300) {
                $resultados['gemini'] = ['ok' => true, 'detalle' => "Conectado ($geminiModelo)"];
            } else {
                $jsonErr = json_decode((string)$resp, true);
                $msgErr = $jsonErr['error']['message'] ?? ($err ?: "HTTP $code");
                $resultados['gemini'] = ['ok' => false, 'detalle' => $msgErr];
            }
        }

        if ($groqKey === '') {
            $resultados['groq'] = ['ok' => false, 'detalle' => 'Clave no configurada'];
        } else {
            $ch = curl_init('https://api.groq.com/openai/v1/models');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_HTTPHEADER     => [
                    'Authorization: Bearer ' . $groqKey,
                    'Content-Type: application/json',
                ],
            ]);
            $resp = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            curl_close($ch);

            if ($err === '' && $code >= 200 && $code < 300) {
                $resultados['groq'] = ['ok' => true, 'detalle' => 'Conectado (API Groq activa)'];
            } else {
                $jsonErr = json_decode((string)$resp, true);
                $msgErr = $jsonErr['error']['message'] ?? ($err ?: "HTTP $code");
                $resultados['groq'] = ['ok' => false, 'detalle' => $msgErr];
            }
        }

        $algunaOk = (!empty($resultados['gemini']['ok']) || !empty($resultados['groq']['ok']));
        echo json_encode([
            'status'     => $algunaOk ? 'success' : 'error',
            'mensaje'    => 'Gemini: ' . $resultados['gemini']['detalle'] . ' | Groq: ' . $resultados['groq']['detalle'],
            'resultados' => $resultados,
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function probarWhatsapp(array $input): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo, $input);

        $telefono = preg_replace('/[^0-9]/', '', (string)($input['whatsapp'] ?? ''));
        if ($telefono === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'Ingresa un número de WhatsApp destino para la prueba.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $stmt = $pdo->query("SELECT clave, valor FROM gm_configuracion WHERE clave LIKE 'evolution_%' OR clave = 'whatsapp_plantilla_otp'");
        $cfg = [];
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $cfg[$r['clave']] = $r['valor'];
        }

        $baseUrl  = rtrim($input['evolution_url'] ?? $cfg['evolution_url'] ?? '', '/');
        $instance = rawurlencode(trim($input['evolution_instance'] ?? $cfg['evolution_instance'] ?? ''));
        $apiKey   = trim($input['evolution_apikey'] ?? $cfg['evolution_apikey'] ?? '');
        $plantilla = $input['whatsapp_plantilla_otp'] ?? $cfg['whatsapp_plantilla_otp'] ?? 'Su código de acceso es: {codigo}';

        if ($baseUrl === '' || $instance === '' || $apiKey === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'Faltan credenciales de Evolution API (URL, Instancia o API Key).'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $mensaje = str_replace('{codigo}', '948210 (PRUEBA MASTER ADMIN)', $plantilla);

        $ch = curl_init("$baseUrl/message/sendText/$instance");
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'apikey: ' . $apiKey,
            ],
            CURLOPT_POSTFIELDS     => json_encode([
                'number' => $telefono,
                'text'   => $mensaje,
            ]),
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($curlErr !== '' || $httpCode >= 400 || $httpCode === 0) {
            http_response_code(502);
            echo json_encode([
                'status'  => 'error',
                'mensaje' => 'Error al conectar con Evolution API (HTTP ' . $httpCode . '): ' . ($curlErr ?: $resp),
            ], JSON_UNESCAPED_UNICODE);
            return;
        }

        echo json_encode([
            'status'  => 'success',
            'mensaje' => "Mensaje de prueba enviado por WhatsApp al $telefono.",
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function probarEmail(array $input): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo, $input);

        $destino = trim($input['email_destino'] ?? '');
        if ($destino === '' || !filter_var($destino, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'Ingresa un correo electrónico válido para la prueba.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $override = null;
        if (!empty($input['smtp_host'])) {
            $override = [
                'smtp_host'       => $input['smtp_host'] ?? '',
                'smtp_port'       => $input['smtp_port'] ?? '465',
                'smtp_encryption' => $input['smtp_encryption'] ?? 'ssl',
                'smtp_user'       => $input['smtp_user'] ?? '',
                'smtp_pass'       => $input['smtp_pass'] ?? '',
                'smtp_from_email' => $input['smtp_from_email'] ?? '',
                'smtp_from_name'  => $input['smtp_from_name'] ?? 'GinevApp Sistema Médico',
            ];
        }

        $variablesPrueba = [
            '{nombre}'       => 'María Rodríguez (Prueba)',
            '{codigo}'       => '948210',
            '{medico}'       => 'Dr. Carlos Méndez',
            '{especialidad}' => 'Ginecología y Obstetricia',
            '{fecha}'        => date('d/m/Y'),
            '{hora}'         => '10:30 AM',
            '{sede}'         => 'Consultorio Principal - Torre Médica',
            '{whatsapp}'     => '584121234567',
            '{enlace_pdf}'   => 'https://api.ginevapp.com',
        ];

        $asunto = trim($input['asunto_prueba'] ?? '');
        $html   = trim($input['html_prueba'] ?? '');

        if ($html !== '') {
            if ($asunto === '') {
                $asunto = 'Prueba de Plantilla HTML - GinevApp';
            }
            foreach ($variablesPrueba as $tag => $val) {
                $asunto = str_replace($tag, $val, $asunto);
                $html   = str_replace($tag, $val, $html);
            }
            $resultado = MailerService::enviarCorreo($destino, $asunto, $html, $override);
        } else {
            $resultado = MailerService::enviarConPlantilla($destino, 'email_plantilla_otp', $variablesPrueba, $override);
        }

        if (!$resultado['ok']) {
            http_response_code(502);
            echo json_encode(['status' => 'error', 'mensaje' => $resultado['error']], JSON_UNESCAPED_UNICODE);
            return;
        }

        echo json_encode([
            'status'  => 'success',
            'mensaje' => "Correo de prueba enviado correctamente a $destino.",
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function guardarTema(array $input): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo, $input);

        $tokens = [
            'theme_primary',
            'theme_primary_dark',
            'theme_secondary',
            'theme_background',
            'theme_surface',
            'theme_text_primary',
            'theme_text_secondary',
        ];

        $stmt = $pdo->prepare("
            INSERT INTO gm_configuracion (clave, valor)
            VALUES (:clave, :valor)
            ON DUPLICATE KEY UPDATE valor = VALUES(valor)
        ");

        foreach ($tokens as $token) {
            if (!empty($input[$token])) {
                $hex = strtoupper(trim((string)$input[$token]));
                if (preg_match('/^#[0-9A-F]{6}$/', $hex)) {
                    $stmt->execute([':clave' => $token, ':valor' => $hex]);
                }
            }
        }

        echo json_encode([
            'status'  => 'success',
            'mensaje' => 'Paleta de colores del sistema actualizada correctamente.',
        ], JSON_UNESCAPED_UNICODE);
    }

    // =========================================================================
    // 4. PLANES Y SUSCRIPCIONES
    // =========================================================================
    public static function listarPlanes(): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo);
        self::asegurarEstructura($pdo);

        $stmt = $pdo->query("
            SELECT p.*,
                (SELECT COUNT(*) FROM gm_suscripciones s WHERE s.plan_id = p.id AND s.estatus = 'activa') AS suscriptores_activos
            FROM gm_planes p
            ORDER BY p.precio_usd ASC, p.id ASC
        ");
        $planes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($planes as &$p) {
            $p['caracteristicas'] = json_decode($p['caracteristicas_json'] ?? '[]', true) ?: [];
        }

        echo json_encode(['status' => 'success', 'planes' => $planes], JSON_UNESCAPED_UNICODE);
    }

    public static function guardarPlan(array $input): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo, $input);
        self::asegurarEstructura($pdo);

        $id          = (int)($input['id'] ?? 0);
        $nombre      = trim($input['nombre'] ?? '');
        $descripcion = trim($input['descripcion'] ?? '');
        $rolObjetivo = trim($input['rol_objetivo'] ?? 'gm_medico');
        $precioUsd   = (float)($input['precio_usd'] ?? 0);
        $duracion    = max(1, (int)($input['duracion_dias'] ?? 30));
        $limPac      = max(0, (int)($input['limite_pacientes'] ?? 0));
        $limCitas    = max(0, (int)($input['limite_citas_mes'] ?? 0));
        $limAsis     = max(0, (int)($input['limite_asistentes'] ?? 1));
        $destacado   = !empty($input['destacado']) ? 1 : 0;
        $estado      = trim($input['estado'] ?? 'activo');

        $caractRaw = $input['caracteristicas'] ?? [];
        if (is_string($caractRaw)) {
            $caractArr = array_values(array_filter(array_map('trim', explode("\n", $caractRaw))));
        } elseif (is_array($caractRaw)) {
            $caractArr = array_values(array_filter(array_map('trim', $caractRaw)));
        } else {
            $caractArr = [];
        }
        $caractJson = json_encode($caractArr, JSON_UNESCAPED_UNICODE);

        if ($nombre === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'El nombre del plan es obligatorio.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        if ($id > 0) {
            $stmt = $pdo->prepare("
                UPDATE gm_planes SET
                    nombre = :nom,
                    descripcion = :desc,
                    rol_objetivo = :rol,
                    precio_usd = :precio,
                    duracion_dias = :dias,
                    limite_pacientes = :lpac,
                    limite_citas_mes = :lcitas,
                    limite_asistentes = :lasis,
                    caracteristicas_json = :caract,
                    destacado = :dest,
                    estado = :est
                WHERE id = :id
            ");
            $stmt->execute([
                ':nom'    => $nombre,
                ':desc'   => $descripcion,
                ':rol'    => $rolObjetivo,
                ':precio' => $precioUsd,
                ':dias'   => $duracion,
                ':lpac'   => $limPac,
                ':lcitas' => $limCitas,
                ':lasis'  => $limAsis,
                ':caract' => $caractJson,
                ':dest'   => $destacado,
                ':est'    => $estado,
                ':id'     => $id,
            ]);
            echo json_encode(['status' => 'success', 'mensaje' => 'Plan actualizado correctamente.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $stmt = $pdo->prepare("
            INSERT INTO gm_planes (
                nombre, descripcion, rol_objetivo, precio_usd, duracion_dias,
                limite_pacientes, limite_citas_mes, limite_asistentes,
                caracteristicas_json, destacado, estado
            ) VALUES (
                :nom, :desc, :rol, :precio, :dias,
                :lpac, :lcitas, :lasis,
                :caract, :dest, :est
            )
        ");
        $stmt->execute([
            ':nom'    => $nombre,
            ':desc'   => $descripcion,
            ':rol'    => $rolObjetivo,
            ':precio' => $precioUsd,
            ':dias'   => $duracion,
            ':lpac'   => $limPac,
            ':lcitas' => $limCitas,
            ':lasis'  => $limAsis,
            ':caract' => $caractJson,
            ':dest'   => $destacado,
            ':est'    => $estado,
        ]);

        echo json_encode(['status' => 'success', 'mensaje' => 'Plan creado exitosamente.'], JSON_UNESCAPED_UNICODE);
    }

    public static function eliminarPlan(): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo);

        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'ID de plan inválido.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $chk = $pdo->prepare("SELECT COUNT(*) FROM gm_suscripciones WHERE plan_id = :id AND estatus = 'activa'");
        $chk->execute([':id' => $id]);
        if ((int)$chk->fetchColumn() > 0) {
            http_response_code(409);
            echo json_encode(['status' => 'error', 'mensaje' => 'No se puede eliminar un plan con suscripciones activas. Desactívalo en su lugar.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $stmt = $pdo->prepare("DELETE FROM gm_planes WHERE id = :id");
        $stmt->execute([':id' => $id]);

        echo json_encode(['status' => 'success', 'mensaje' => 'Plan eliminado.'], JSON_UNESCAPED_UNICODE);
    }

    public static function listarSuscripciones(): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo);
        self::asegurarEstructura($pdo);

        $pdo->exec("UPDATE gm_suscripciones SET estatus = 'vencida' WHERE estatus = 'activa' AND fecha_fin < CURDATE()");

        $stmt = $pdo->query("
            SELECT 
                s.*,
                p.nombre AS plan_nombre,
                p.duracion_dias,
                u.nombre AS usuario_nombre,
                u.apellido AS usuario_apellido,
                u.cedula AS usuario_cedula,
                u.whatsapp AS usuario_whatsapp,
                u.rol_medico AS usuario_rol
            FROM gm_suscripciones s
            INNER JOIN gm_planes p ON s.plan_id = p.id
            LEFT JOIN gm_usuarios_extendidos u ON s.usuario_id = u.user_id
            ORDER BY s.id DESC
            LIMIT 250
        ");

        echo json_encode([
            'status'        => 'success',
            'suscripciones' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function asignarSuscripcion(array $input): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo, $input);
        self::asegurarEstructura($pdo);

        $usuarioId  = (int)($input['usuario_id'] ?? 0);
        $planId     = (int)($input['plan_id'] ?? 0);
        $fechaIni   = trim($input['fecha_inicio'] ?? date('Y-m-d'));
        $metodoPago = trim($input['metodo_pago'] ?? 'Transferencia / Zelle');
        $referencia = trim($input['referencia_pago'] ?? '');
        $notas      = trim($input['notas'] ?? '');

        if ($usuarioId <= 0 || $planId <= 0) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'Debes seleccionar un usuario y un plan.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $stmtPlan = $pdo->prepare("SELECT * FROM gm_planes WHERE id = :id LIMIT 1");
        $stmtPlan->execute([':id' => $planId]);
        $plan = $stmtPlan->fetch(PDO::FETCH_ASSOC);

        if (!$plan) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'mensaje' => 'Plan no encontrado.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $dias = max(1, (int)$plan['duracion_dias']);
        $montoUsd = isset($input['monto_usd']) && $input['monto_usd'] !== ''
            ? (float)$input['monto_usd']
            : (float)$plan['precio_usd'];
        $fechaFin = !empty($input['fecha_fin'])
            ? trim($input['fecha_fin'])
            : date('Y-m-d', strtotime($fechaIni . " +{$dias} days"));

        $pdo->prepare("UPDATE gm_suscripciones SET estatus = 'reemplazada' WHERE usuario_id = :uid AND estatus = 'activa'")
            ->execute([':uid' => $usuarioId]);

        $stmtIns = $pdo->prepare("
            INSERT INTO gm_suscripciones (
                usuario_id, plan_id, fecha_inicio, fecha_fin, monto_usd,
                metodo_pago, referencia_pago, notas, estatus
            ) VALUES (
                :uid, :pid, :fini, :ffin, :monto,
                :metodo, :ref, :notas, 'activa'
            )
        ");
        $stmtIns->execute([
            ':uid'    => $usuarioId,
            ':pid'    => $planId,
            ':fini'   => $fechaIni,
            ':ffin'   => $fechaFin,
            ':monto'  => $montoUsd,
            ':metodo' => $metodoPago,
            ':ref'    => $referencia,
            ':notas'  => $notas,
        ]);

        $pdo->prepare("UPDATE gm_usuarios_extendidos SET estatus = 'activo' WHERE user_id = :uid AND estatus = 'pendiente'")
            ->execute([':uid' => $usuarioId]);

        echo json_encode([
            'status'    => 'success',
            'mensaje'   => 'Suscripción activada hasta el ' . $fechaFin . '.',
            'fecha_fin' => $fechaFin,
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function cambiarEstadoSuscripcion(array $input): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo, $input);

        $id      = (int)($input['id'] ?? 0);
        $estatus = trim($input['estatus'] ?? 'activa');

        if ($id <= 0 || !in_array($estatus, ['activa', 'suspendida', 'cancelada', 'vencida'], true)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'Parámetros inválidos.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $pdo->prepare("UPDATE gm_suscripciones SET estatus = :est WHERE id = :id")
            ->execute([':est' => $estatus, ':id' => $id]);

        echo json_encode(['status' => 'success', 'mensaje' => "Suscripción marcada como '$estatus'."], JSON_UNESCAPED_UNICODE);
    }

    // =========================================================================
    // 5. COBERTURA GEOGRÁFICA PERMITIDA (PAÍS / ESTADO / CIUDAD) Y AJUSTES
    // =========================================================================
    public static function listarUbicacionesPublicas(): void
    {
        $pdo = Database::conectar();
        self::asegurarEstructura($pdo);

        $stmt = $pdo->query("
            SELECT id, pais, codigo_pais, bandera, estado, ciudad
            FROM gm_ubicaciones_permitidas
            WHERE activo = 1
            ORDER BY pais ASC, estado ASC, ciudad ASC
        ");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $arbol = [];
        foreach ($rows as $r) {
            $p = $r['pais'];
            $e = $r['estado'];
            if (!isset($arbol[$p])) {
                $arbol[$p] = [
                    'pais'        => $p,
                    'codigo_pais' => $r['codigo_pais'] ?? '',
                    'bandera'     => $r['bandera'] ?? '🌐',
                    'estados'     => [],
                ];
            }
            if (!isset($arbol[$p]['estados'][$e])) {
                $arbol[$p]['estados'][$e] = [];
            }
            $arbol[$p]['estados'][$e][] = [
                'id'     => (int)$r['id'],
                'ciudad' => $r['ciudad'],
            ];
        }

        $paisesLista = [];
        foreach ($arbol as $pData) {
            $estadosLista = [];
            foreach ($pData['estados'] as $estNombre => $ciudades) {
                $estadosLista[] = [
                    'estado'   => $estNombre,
                    'ciudades' => $ciudades,
                ];
            }
            $pData['estados'] = $estadosLista;
            $paisesLista[] = $pData;
        }

        echo json_encode([
            'status'      => 'success',
            'ubicaciones' => $rows,
            'jerarquia'   => $paisesLista,
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function listarUbicacionesMaster(): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo);
        self::asegurarEstructura($pdo);

        $ubicaciones = $pdo->query("
            SELECT * FROM gm_ubicaciones_permitidas
            ORDER BY pais ASC, estado ASC, ciudad ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $medicos = $pdo->query("
            SELECT u.user_id, u.pais, u.estado, u.direccion_detalle, u.estatus,
                   (SELECT m.meta_value FROM gm_medico_meta m WHERE m.medico_id = u.user_id AND m.meta_key = 'sedes_multiples' LIMIT 1) AS sedes_json
            FROM gm_usuarios_extendidos u
            WHERE u.rol_medico IN ('gm_medico', 'medico')
        ")->fetchAll(PDO::FETCH_ASSOC);

        $conteoPais   = [];
        $conteoEstado = [];
        $conteoCiudad = [];

        $normalizar = static function (?string $v): string {
            return mb_strtolower(trim((string)$v), 'UTF-8');
        };

        foreach ($medicos as $med) {
            $pBase = $normalizar($med['pais'] ?? 'Venezuela');
            $eBase = $normalizar($med['estado'] ?? '');
            $sedes = json_decode($med['sedes_json'] ?? '[]', true);

            $paisesMed   = [];
            $estadosMed  = [];
            $ciudadesMed = [];

            if (is_array($sedes) && count($sedes) > 0) {
                foreach ($sedes as $sede) {
                    $sp = $normalizar($sede['pais'] ?? $med['pais'] ?? 'Venezuela');
                    $se = $normalizar($sede['estado'] ?? $med['estado'] ?? '');
                    $sc = $normalizar($sede['ciudad'] ?? '');

                    if ($sp !== '') {
                        $paisesMed[$sp] = true;
                    }
                    if ($sp !== '' && $se !== '') {
                        $estadosMed["$sp|$se"] = true;
                    }
                    if ($sp !== '' && $se !== '' && $sc !== '') {
                        $ciudadesMed["$sp|$se|$sc"] = true;
                    }
                }
            } else {
                if ($pBase !== '') {
                    $paisesMed[$pBase] = true;
                }
                if ($pBase !== '' && $eBase !== '') {
                    $estadosMed["$pBase|$eBase"] = true;
                }
            }

            foreach (array_keys($paisesMed) as $k) {
                $conteoPais[$k] = ($conteoPais[$k] ?? 0) + 1;
            }
            foreach (array_keys($estadosMed) as $k) {
                $conteoEstado[$k] = ($conteoEstado[$k] ?? 0) + 1;
            }
            foreach (array_keys($ciudadesMed) as $k) {
                $conteoCiudad[$k] = ($conteoCiudad[$k] ?? 0) + 1;
            }
        }

        foreach ($ubicaciones as &$u) {
            $pk = $normalizar($u['pais']);
            $ek = $pk . '|' . $normalizar($u['estado']);
            $ck = $ek . '|' . $normalizar($u['ciudad']);

            $u['medicos_pais']   = $conteoPais[$pk] ?? 0;
            $u['medicos_estado'] = $conteoEstado[$ek] ?? 0;
            $u['medicos_ciudad'] = $conteoCiudad[$ck] ?? 0;
        }

        echo json_encode([
            'status'        => 'success',
            'ubicaciones'   => $ubicaciones,
            'total_medicos' => count($medicos),
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function guardarUbicacion(array $input): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo, $input);
        self::asegurarEstructura($pdo);

        $id         = (int)($input['id'] ?? 0);
        $pais       = trim($input['pais'] ?? '');
        $codigoPais = trim($input['codigo_pais'] ?? '+58');
        $bandera    = trim($input['bandera'] ?? '🌐');
        $estado     = trim($input['estado'] ?? '');
        $ciudad     = trim($input['ciudad'] ?? '');
        $activo     = isset($input['activo']) ? ((int)$input['activo'] ? 1 : 0) : 1;

        if ($pais === '' || $estado === '' || $ciudad === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'País, Estado y Ciudad son obligatorios.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        if ($id > 0) {
            $stmt = $pdo->prepare("
                UPDATE gm_ubicaciones_permitidas
                SET pais = :p, codigo_pais = :cp, bandera = :b, estado = :e, ciudad = :c, activo = :a
                WHERE id = :id
            ");
            $stmt->execute([
                ':p'  => $pais,
                ':cp' => $codigoPais,
                ':b'  => $bandera !== '' ? $bandera : '🌐',
                ':e'  => $estado,
                ':c'  => $ciudad,
                ':a'  => $activo,
                ':id' => $id,
            ]);
            echo json_encode(['status' => 'success', 'mensaje' => 'Ubicación actualizada correctamente.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $stmt = $pdo->prepare("
            INSERT INTO gm_ubicaciones_permitidas (pais, codigo_pais, bandera, estado, ciudad, activo)
            VALUES (:p, :cp, :b, :e, :c, :a)
            ON DUPLICATE KEY UPDATE
                codigo_pais = VALUES(codigo_pais),
                bandera = VALUES(bandera),
                activo = VALUES(activo)
        ");
        $stmt->execute([
            ':p'  => $pais,
            ':cp' => $codigoPais,
            ':b'  => $bandera !== '' ? $bandera : '🌐',
            ':e'  => $estado,
            ':c'  => $ciudad,
            ':a'  => $activo,
        ]);

        echo json_encode(['status' => 'success', 'mensaje' => "Ubicación '$ciudad, $estado ($pais)' agregada."], JSON_UNESCAPED_UNICODE);
    }

    public static function cambiarEstadoUbicacion(array $input): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo, $input);
        self::asegurarEstructura($pdo);

        $id     = (int)($input['id'] ?? 0);
        $activo = !empty($input['activo']) ? 1 : 0;

        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'ID de ubicación inválido.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $pdo->prepare("UPDATE gm_ubicaciones_permitidas SET activo = :a WHERE id = :id")
            ->execute([':a' => $activo, ':id' => $id]);

        echo json_encode([
            'status'  => 'success',
            'mensaje' => $activo ? 'Ubicación habilitada para sedes.' : 'Ubicación deshabilitada.',
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function eliminarUbicacion(): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo);
        self::asegurarEstructura($pdo);

        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'ID de ubicación inválido.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $pdo->prepare("DELETE FROM gm_ubicaciones_permitidas WHERE id = :id")->execute([':id' => $id]);
        echo json_encode(['status' => 'success', 'mensaje' => 'Ubicación eliminada del catálogo.'], JSON_UNESCAPED_UNICODE);
    }

    public static function precargarVenezuela(array $input): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo, $input);
        self::asegurarEstructura($pdo);

        $catalogoVe = [
            'Distrito Capital' => ['Caracas'],
            'Miranda'          => ['Chacao', 'Baruta', 'El Hatillo', 'Sucre (Petare)', 'Los Teques', 'Guarenas', 'Guatire'],
            'Zulia'            => ['Maracaibo', 'San Francisco', 'Cabimas', 'Ciudad Ojeda'],
            'Carabobo'         => ['Valencia', 'Naguanagua', 'San Diego', 'Puerto Cabello', 'Guacara'],
            'Aragua'           => ['Maracay', 'Turmero', 'Cagua', 'La Victoria'],
            'Lara'             => ['Barquisimeto', 'Cabudare', 'Carora'],
            'Anzoátegui'       => ['Barcelona', 'Lechería', 'Puerto La Cruz', 'El Tigre'],
            'Bolívar'          => ['Puerto Ordaz', 'San Félix', 'Ciudad Bolívar'],
            'Táchira'          => ['San Cristóbal', 'Táriba', 'San Antonio del Táchira'],
            'Mérida'           => ['Mérida', 'El Vigía', 'Ejido'],
            'Nueva Esparta'    => ['Porlamar', 'Pampatar', 'La Asunción'],
            'Falcón'           => ['Coro', 'Punto Fijo'],
            'Monagas'          => ['Maturín'],
            'Sucre'            => ['Cumaná', 'Carúpano'],
            'Portuguesa'       => ['Acarigua', 'Araure', 'Guanare'],
            'Barinas'          => ['Barinas'],
            'Trujillo'         => ['Valera', 'Trujillo'],
            'Yaracuy'          => ['San Felipe'],
            'La Guaira'        => ['La Guaira', 'Catia La Mar', 'Macuto'],
            'Guárico'          => ['San Juan de los Morros', 'Calabozo', 'Valle de la Pascua'],
            'Apure'            => ['San Fernando de Apure'],
            'Cojedes'          => ['San Carlos'],
            'Delta Amacuro'    => ['Tucupita'],
            'Amazonas'         => ['Puerto Ayacucho'],
        ];

        $stmt = $pdo->prepare("
            INSERT IGNORE INTO gm_ubicaciones_permitidas (pais, codigo_pais, bandera, estado, ciudad, activo)
            VALUES ('Venezuela', '+58', '🇻🇪', :e, :c, 1)
        ");

        $insertados = 0;
        foreach ($catalogoVe as $estado => $ciudades) {
            foreach ($ciudades as $ciudad) {
                $stmt->execute([':e' => $estado, ':c' => $ciudad]);
                if ($stmt->rowCount() > 0) {
                    $insertados++;
                }
            }
        }

        echo json_encode([
            'status'     => 'success',
            'mensaje'    => "Catálogo base de Venezuela procesado ($insertados nuevas ciudades agregadas).",
            'insertados' => $insertados,
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function guardarAjustesOperativos(array $input): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo, $input);

        $clavesPermitidas = [
            'plataforma_nombre',
            'plataforma_tagline',
            'soporte_whatsapp',
            'soporte_email',
            'registro_medicos_activo',
            'registro_pacientes_activo',
            'aprobacion_manual_medicos',
            'otp_expiracion_minutos',
            'modo_mantenimiento',
            'mensaje_mantenimiento',
            'url_terminos',
            'url_privacidad',
        ];

        $stmt = $pdo->prepare("
            INSERT INTO gm_configuracion (clave, valor)
            VALUES (:clave, :valor)
            ON DUPLICATE KEY UPDATE valor = VALUES(valor)
        ");

        $actualizados = 0;
        foreach ($clavesPermitidas as $clave) {
            if (array_key_exists($clave, $input)) {
                $stmt->execute([
                    ':clave' => $clave,
                    ':valor' => trim((string)$input[$clave]),
                ]);
                $actualizados++;
            }
        }

        echo json_encode([
            'status'       => 'success',
            'mensaje'      => "Ajustes operativos guardados ($actualizados parámetros).",
            'actualizados' => $actualizados,
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function subirIconoPlataforma(): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo);

        if (empty($_FILES['icono']) || !is_uploaded_file($_FILES['icono']['tmp_name'])) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'No se recibió ningún archivo de ícono.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $archivo = $_FILES['icono'];
        if ((int)$archivo['error'] !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'Error al cargar el archivo en el servidor.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        if ((int)$archivo['size'] > 4 * 1024 * 1024) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'El ícono no debe superar los 4 MB.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? finfo_file($finfo, $archivo['tmp_name']) : '';
        if ($finfo) {
            finfo_close($finfo);
        }

        $extensionesPermitidas = [
            'image/png'  => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
        ];

        if (!isset($extensionesPermitidas[$mime])) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'Formato no permitido. Usa PNG, JPG o WEBP.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $ext = $extensionesPermitidas[$mime];
        $baseDir = dirname(__DIR__, 2) . '/public/uploads/identidad';
        if (!is_dir($baseDir) && !mkdir($baseDir, 0775, true) && !is_dir($baseDir)) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => 'No se pudo crear el directorio de identidad.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        foreach (glob($baseDir . '/plataforma_icono.*') ?: [] as $viejo) {
            @unlink($viejo);
        }

        $nombreArchivo = 'plataforma_icono.' . $ext;
        $destinoRuta = $baseDir . '/' . $nombreArchivo;
        if (!move_uploaded_file($archivo['tmp_name'], $destinoRuta)) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => 'No se pudo guardar el ícono en el servidor.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $esHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
        $esquema = $esHttps ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'api.ginevapp.com';
        $iconoUrl = $esquema . '://' . $host . '/uploads/identidad/' . $nombreArchivo;

        $stmt = $pdo->prepare("
            INSERT INTO gm_configuracion (clave, valor)
            VALUES ('plataforma_icono_url', :valor)
            ON DUPLICATE KEY UPDATE valor = VALUES(valor)
        ");
        $stmt->execute([':valor' => $iconoUrl]);

        echo json_encode([
            'status'               => 'success',
            'mensaje'              => 'Ícono de la plataforma actualizado correctamente.',
            'icono_url'            => $iconoUrl,
            'plataforma_icono_url' => $iconoUrl,
        ], JSON_UNESCAPED_UNICODE);
    }

    // =========================================================================
    // 6. CAJA CENTRAL Y COBRANZA DE PACIENTES (ACREDITADO AL MÉDICO TRATANTE)
    // =========================================================================
    public static function listarCobranzaPacientes(): void
    {
        $pdo = Database::conectar();
        self::validarMasterAdmin($pdo);
        self::asegurarEstructura($pdo);

        $medicoFiltro = (int)($_GET['medico_id'] ?? 0);
        $busqueda     = trim((string)($_GET['q'] ?? ''));

        $tasaBcv = 1.0;
        $chkTasa = $pdo->query("SHOW TABLES LIKE 'gm_tasa_bcv'");
        if ($chkTasa && $chkTasa->fetch()) {
            $valTasa = (float)$pdo->query("SELECT tasa_usd FROM gm_tasa_bcv ORDER BY id DESC LIMIT 1")->fetchColumn();
            if ($valTasa > 0) {
                $tasaBcv = $valTasa;
            }
        }

        $cuentas = [];
        $pagosPorVerificar = [];

        $chkCxc = $pdo->query("SHOW TABLES LIKE 'gm_cuentas_por_cobrar'");
        if ($chkCxc && $chkCxc->fetch()) {
            $whereCxc = ["c.saldo_usd > 0.009"];
            $paramsCxc = [];

            if ($medicoFiltro > 0) {
                $whereCxc[] = "c.medico_id = :mid";
                $paramsCxc[':mid'] = $medicoFiltro;
            }
            if ($busqueda !== '') {
                $whereCxc[] = "(pac.nombre LIKE :q OR pac.apellido LIKE :q OR pac.cedula LIKE :q OR med.nombre LIKE :q OR med.apellido LIKE :q OR c.descripcion LIKE :q)";
                $paramsCxc[':q'] = '%' . $busqueda . '%';
            }

            $sqlCxc = "
                SELECT
                    c.*,
                    CONCAT(COALESCE(pac.nombre, ''), ' ', COALESCE(pac.apellido, '')) AS paciente_nombre,
                    COALESCE(pac.cedula, '') AS paciente_cedula,
                    CONCAT('Dr(a). ', COALESCE(med.nombre, ''), ' ', COALESCE(med.apellido, '')) AS medico_nombre
                FROM gm_cuentas_por_cobrar c
                LEFT JOIN gm_usuarios_extendidos pac ON pac.user_id = c.paciente_id OR pac.id = c.paciente_id
                LEFT JOIN gm_usuarios_extendidos med ON med.user_id = c.medico_id OR med.id = c.medico_id
                WHERE " . implode(' AND ', $whereCxc) . "
                ORDER BY c.id DESC
                LIMIT 300
            ";
            $stmtCxc = $pdo->prepare($sqlCxc);
            $stmtCxc->execute($paramsCxc);
            $cuentas = $stmtCxc->fetchAll(PDO::FETCH_ASSOC);

            $chkCuotas = $pdo->query("SHOW TABLES LIKE 'gm_cuentas_por_cobrar_cuotas'");
            if ($chkCuotas && $chkCuotas->fetch()) {
                $stmtProx = $pdo->prepare("
                    SELECT id, numero_cuota, monto_cuota_usd, saldo_cuota_usd, fecha_vencimiento, estatus
                    FROM gm_cuentas_por_cobrar_cuotas
                    WHERE cuenta_id = :cid AND saldo_cuota_usd > 0.009
                    ORDER BY numero_cuota ASC
                    LIMIT 1
                ");
                foreach ($cuentas as &$cta) {
                    $stmtProx->execute([':cid' => (int)$cta['id']]);
                    $prox = $stmtProx->fetch(PDO::FETCH_ASSOC);
                    if ($prox) {
                        $cta['proxima_cuota_pendiente'] = $prox;
                    }
                }
                unset($cta);
            }
        }

        $chkPagos = $pdo->query("SHOW TABLES LIKE 'gm_pagos_cuotas'");
        if ($chkPagos && $chkPagos->fetch()) {
            $wherePagos = ["p.estatus = 'por_verificar'"];
            $paramsPagos = [];
            if ($medicoFiltro > 0) {
                $wherePagos[] = "p.medico_id = :mid";
                $paramsPagos[':mid'] = $medicoFiltro;
            }
            $sqlPagos = "
                SELECT
                    p.*,
                    CONCAT(COALESCE(pac.nombre, ''), ' ', COALESCE(pac.apellido, '')) AS paciente_nombre,
                    CONCAT('Dr(a). ', COALESCE(med.nombre, ''), ' ', COALESCE(med.apellido, '')) AS medico_nombre
                FROM gm_pagos_cuotas p
                LEFT JOIN gm_usuarios_extendidos pac ON pac.user_id = p.paciente_id OR pac.id = p.paciente_id
                LEFT JOIN gm_usuarios_extendidos med ON med.user_id = p.medico_id OR med.id = p.medico_id
                WHERE " . implode(' AND ', $wherePagos) . "
                ORDER BY p.id DESC
                LIMIT 200
            ";
            $stmtPagos = $pdo->prepare($sqlPagos);
            $stmtPagos->execute($paramsPagos);
            $pagosPorVerificar = $stmtPagos->fetchAll(PDO::FETCH_ASSOC);
        }

        $consultasPendientes = [];
        $chkCitas = $pdo->query("SHOW TABLES LIKE 'gm_citas'");
        if ($chkCitas && $chkCitas->fetch()) {
            $colsCitas = [];
            $qCols = $pdo->query("SHOW COLUMNS FROM `gm_citas`");
            while ($col = $qCols->fetch(PDO::FETCH_ASSOC)) {
                $colsCitas[$col['Field']] = true;
            }

            $whereCitas = [
                "LOWER(COALESCE(ct.estado_cita, '')) NOT IN ('cancelada', 'cancelled')",
                "COALESCE(ct.total_usd, 0) > 0",
            ];
            if (isset($colsCitas['es_financiado'])) {
                $whereCitas[] = "COALESCE(ct.es_financiado, 0) = 0";
            }
            if (isset($colsCitas['estatus_pago'])) {
                $whereCitas[] = "LOWER(COALESCE(ct.estatus_pago, 'pendiente')) NOT IN ('pagado', 'pagada')";
            }

            $paramsCitas = [];
            if ($medicoFiltro > 0) {
                $whereCitas[] = "ct.medico_id = :mid";
                $paramsCitas[':mid'] = $medicoFiltro;
            }
            if ($busqueda !== '') {
                $whereCitas[] = "(pac.nombre LIKE :q OR pac.apellido LIKE :q OR pac.cedula LIKE :q OR med.nombre LIKE :q OR med.apellido LIKE :q OR ct.procedimiento LIKE :q)";
                $paramsCitas[':q'] = '%' . $busqueda . '%';
            }

            $sqlCitas = "
                SELECT
                    ct.*,
                    CONCAT(COALESCE(pac.nombre, ''), ' ', COALESCE(pac.apellido, '')) AS paciente_nombre,
                    COALESCE(pac.cedula, '') AS paciente_cedula,
                    CONCAT('Dr(a). ', COALESCE(med.nombre, ''), ' ', COALESCE(med.apellido, '')) AS medico_nombre
                FROM gm_citas ct
                LEFT JOIN gm_usuarios_extendidos pac ON pac.user_id = ct.paciente_id OR pac.id = ct.paciente_id
                LEFT JOIN gm_usuarios_extendidos med ON med.user_id = ct.medico_id OR med.id = ct.medico_id
                WHERE " . implode(' AND ', $whereCitas) . "
                ORDER BY ct.fecha_cita DESC, ct.id DESC
                LIMIT 300
            ";
            $stmtCitas = $pdo->prepare($sqlCitas);
            $stmtCitas->execute($paramsCitas);
            $consultasPendientes = $stmtCitas->fetchAll(PDO::FETCH_ASSOC);
        }

        echo json_encode([
            'status'               => 'success',
            'tasa_bcv'             => $tasaBcv,
            'cuentas_por_cobrar'   => $cuentas,
            'consultas_pendientes' => $consultasPendientes,
            'pagos_por_verificar'  => $pagosPorVerificar,
        ], JSON_UNESCAPED_UNICODE);
    }

    public static function registrarPagoPaciente(array $input): void
    {
        $pdo = Database::conectar();
        if (empty($input)) {
            $raw = json_decode(file_get_contents('php://input'), true);
            $input = is_array($raw) ? $raw : $_POST;
        }
        self::validarMasterAdmin($pdo, $input);

        $tipoOp     = trim((string)($input['tipo_operacion'] ?? 'pago_consulta'));
        $medicoId   = (int)($input['medico_id'] ?? 0);
        $pacienteId = (int)($input['paciente_id'] ?? 0);
        $cuentaId   = (int)($input['cuenta_id'] ?? $input['id'] ?? 0);
        $citaId     = (int)($input['cita_id'] ?? 0);
        $montoUsd   = round((float)($input['monto_usd'] ?? 0), 2);
        $tasaBcv    = (float)($input['tasa_bcv'] ?? 0);
        $metodoPago = trim((string)($input['metodo_pago'] ?? 'Efectivo USD'));
        $referencia = trim((string)($input['referencia'] ?? ''));
        $concepto   = trim((string)($input['concepto'] ?? 'Pago registrado desde Caja Master'));

        if ($tasaBcv <= 0) {
            $chkTasa = $pdo->query("SHOW TABLES LIKE 'gm_tasa_bcv'");
            if ($chkTasa && $chkTasa->fetch()) {
                $tasaBcv = (float)$pdo->query("SELECT tasa_usd FROM gm_tasa_bcv ORDER BY id DESC LIMIT 1")->fetchColumn();
            }
            if ($tasaBcv <= 0) {
                $tasaBcv = 1.0;
            }
        }
        $montoBs = isset($input['monto_bs']) && (float)$input['monto_bs'] > 0
            ? round((float)$input['monto_bs'], 2)
            : round($montoUsd * $tasaBcv, 2);

        if ($medicoId <= 0 || $montoUsd <= 0) {
            http_response_code(400);
            echo json_encode([
                'status'  => 'error',
                'mensaje' => 'Se requiere medico_id y un monto mayor a cero.',
            ], JSON_UNESCAPED_UNICODE);
            return;
        }

        // Caso A: Abono a Cuenta por Cobrar de paciente (delega al controlador de CxC si existe o actualiza directo)
        if ($tipoOp === 'abono_cxc' && $cuentaId > 0) {
            if (class_exists(__NAMESPACE__ . '\\CuentasPorCobrarController') && method_exists(CuentasPorCobrarController::class, 'registrarAbono')) {
                $payloadCxc = array_merge($input, [
                    'cuenta_id'   => $cuentaId,
                    'id'          => $cuentaId,
                    'medico_id'   => $medicoId,
                    'paciente_id' => $pacienteId,
                    'monto_usd'   => $montoUsd,
                    'monto_bs'    => $montoBs,
                    'tasa_bcv'    => $tasaBcv,
                    'metodo_pago' => $metodoPago,
                    'referencia'  => $referencia,
                    'concepto'    => $concepto,
                ]);
                CuentasPorCobrarController::registrarAbono($payloadCxc);
                return;
            }

            $pdo->beginTransaction();
            try {
                $stmtC = $pdo->prepare("SELECT * FROM gm_cuentas_por_cobrar WHERE id = :id FOR UPDATE");
                $stmtC->execute([':id' => $cuentaId]);
                $cta = $stmtC->fetch(PDO::FETCH_ASSOC);
                if (!$cta) {
                    $pdo->rollBack();
                    http_response_code(404);
                    echo json_encode(['status' => 'error', 'mensaje' => 'Cuenta por cobrar no encontrada.'], JSON_UNESCAPED_UNICODE);
                    return;
                }

                $nuevoHaber = round((float)$cta['haber_usd'] + $montoUsd, 2);
                $nuevoSaldo = max(0.0, round((float)$cta['debe_usd'] - $nuevoHaber, 2));
                $nuevoEst   = $nuevoSaldo <= 0.009 ? 'pagada' : 'parcial';

                $pdo->prepare("
                    UPDATE gm_cuentas_por_cobrar
                    SET haber_usd = :haber, saldo_usd = :saldo, estatus = :est
                    WHERE id = :id
                ")->execute([
                    ':haber' => $nuevoHaber,
                    ':saldo' => $nuevoSaldo,
                    ':est'   => $nuevoEst,
                    ':id'    => $cuentaId,
                ]);

                $chkCuotas = $pdo->query("SHOW TABLES LIKE 'gm_cuentas_por_cobrar_cuotas'");
                if ($chkCuotas && $chkCuotas->fetch()) {
                    $rem = $montoUsd;
                    $stmtListQ = $pdo->prepare("
                        SELECT * FROM gm_cuentas_por_cobrar_cuotas
                        WHERE cuenta_id = :cid AND saldo_cuota_usd > 0.009
                        ORDER BY numero_cuota ASC
                    ");
                    $stmtListQ->execute([':cid' => $cuentaId]);
                    while ($rem > 0.009 && ($qRow = $stmtListQ->fetch(PDO::FETCH_ASSOC))) {
                        $sCuota = (float)$qRow['saldo_cuota_usd'];
                        $abonoQ = min($rem, $sCuota);
                        $rem    = round($rem - $abonoQ, 2);
                        $sFinal = max(0.0, round($sCuota - $abonoQ, 2));
                        $pFinal = round((float)$qRow['pagado_cuota_usd'] + $abonoQ, 2);
                        $estQ   = $sFinal <= 0.009 ? 'pagada' : 'parcial';

                        $pdo->prepare("
                            UPDATE gm_cuentas_por_cobrar_cuotas
                            SET pagado_cuota_usd = :pag, saldo_cuota_usd = :sal, estatus = :est
                            WHERE id = :qid
                        ")->execute([
                            ':pag' => $pFinal,
                            ':sal' => $sFinal,
                            ':est' => $estQ,
                            ':qid' => (int)$qRow['id'],
                        ]);
                    }
                }

                self::insertarIngresoLibroDiarioMedico($pdo, [
                    'medico_id'   => $medicoId,
                    'paciente_id' => $pacienteId > 0 ? $pacienteId : (int)($cta['paciente_id'] ?? 0),
                    'cita_id'     => (int)($cta['cita_id'] ?? $citaId),
                    'concepto'    => $concepto,
                    'metodo_pago' => $metodoPago,
                    'referencia'  => $referencia,
                    'monto_usd'   => $montoUsd,
                    'monto_bs'    => $montoBs,
                    'tasa_bcv'    => $tasaBcv,
                ]);

                $pdo->commit();
                echo json_encode([
                    'status'  => 'success',
                    'mensaje' => 'Abono registrado y reflejado en el Libro Diario del médico.',
                ], JSON_UNESCAPED_UNICODE);
                return;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                http_response_code(500);
                echo json_encode(['status' => 'error', 'mensaje' => 'Error al procesar abono: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
                return;
            }
        }

        // Caso B: Pago de Consulta de Contado -> asienta en Libro Diario (gm_finanzas) del médico y marca cita pagada
        $pdo->beginTransaction();
        try {
            self::insertarIngresoLibroDiarioMedico($pdo, [
                'medico_id'   => $medicoId,
                'paciente_id' => $pacienteId,
                'cita_id'     => $citaId,
                'concepto'    => $concepto,
                'metodo_pago' => $metodoPago,
                'referencia'  => $referencia,
                'monto_usd'   => $montoUsd,
                'monto_bs'    => $montoBs,
                'tasa_bcv'    => $tasaBcv,
            ]);

            if ($citaId > 0) {
                $chkCols = $pdo->query("SHOW COLUMNS FROM `gm_citas` LIKE 'estatus_pago'");
                if ($chkCols && $chkCols->fetch()) {
                    $pdo->prepare("UPDATE gm_citas SET estatus_pago = 'pagado' WHERE id = :cid")
                        ->execute([':cid' => $citaId]);
                }
            }

            $pdo->commit();
            echo json_encode([
                'status'  => 'success',
                'mensaje' => 'Pago de consulta registrado y acreditado directamente al médico.',
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(500);
            echo json_encode(['status' => 'error', 'mensaje' => 'Error al registrar pago: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function validarPagoPaciente(array $input): void
    {
        $pdo = Database::conectar();
        if (empty($input)) {
            $raw = json_decode(file_get_contents('php://input'), true);
            $input = is_array($raw) ? $raw : $_POST;
        }
        self::validarMasterAdmin($pdo, $input);

        if (class_exists(__NAMESPACE__ . '\\CuentasPorCobrarController') && method_exists(CuentasPorCobrarController::class, 'validarPago')) {
            CuentasPorCobrarController::validarPago($input);
            return;
        }

        $pagoId = (int)($input['pago_id'] ?? $input['id'] ?? 0);
        $accion = trim((string)($input['accion'] ?? 'aprobar'));
        if ($pagoId <= 0) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'mensaje' => 'ID de pago inválido.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $nuevoEstatus = $accion === 'rechazar' ? 'rechazado' : 'aprobado';
        $pdo->prepare("UPDATE gm_pagos_cuotas SET estatus = :est WHERE id = :id")
            ->execute([':est' => $nuevoEstatus, ':id' => $pagoId]);

        echo json_encode([
            'status'  => 'success',
            'mensaje' => "Reporte de pago marcado como '$nuevoEstatus'.",
        ], JSON_UNESCAPED_UNICODE);
    }

    private static function insertarIngresoLibroDiarioMedico(PDO $pdo, array $mov): void
    {
        $chkFin = $pdo->query("SHOW TABLES LIKE 'gm_finanzas'");
        if (!$chkFin || !$chkFin->fetch()) {
            return;
        }

        $cols = [];
        $qCols = $pdo->query("SHOW COLUMNS FROM `gm_finanzas`");
        while ($c = $qCols->fetch(PDO::FETCH_ASSOC)) {
            $cols[$c['Field']] = true;
        }

        $campos = ['medico_id', 'concepto', 'debe', 'haber'];
        $vals   = [':medico_id', ':concepto', ':debe', '0'];
        $params = [
            ':medico_id' => (int)$mov['medico_id'],
            ':concepto'  => (string)$mov['concepto'],
            ':debe'      => (float)$mov['monto_usd'],
        ];

        if (isset($cols['paciente_id']) && (int)$mov['paciente_id'] > 0) {
            $campos[] = 'paciente_id';
            $vals[]   = ':paciente_id';
            $params[':paciente_id'] = (int)$mov['paciente_id'];
        }
        if (isset($cols['cita_id']) && (int)$mov['cita_id'] > 0) {
            $campos[] = 'cita_id';
            $vals[]   = ':cita_id';
            $params[':cita_id'] = (int)$mov['cita_id'];
        }
        if (isset($cols['tipo'])) {
            $campos[] = 'tipo';
            $vals[]   = "'ingreso'";
        }
        if (isset($cols['metodo_pago'])) {
            $campos[] = 'metodo_pago';
            $vals[]   = ':metodo_pago';
            $params[':metodo_pago'] = (string)$mov['metodo_pago'];
        }
        if (isset($cols['referencia'])) {
            $campos[] = 'referencia';
            $vals[]   = ':referencia';
            $params[':referencia'] = (string)$mov['referencia'];
        }
        if (isset($cols['debe_bs'])) {
            $campos[] = 'debe_bs';
            $vals[]   = ':debe_bs';
            $params[':debe_bs'] = (float)$mov['monto_bs'];
        }
        if (isset($cols['haber_bs'])) {
            $campos[] = 'haber_bs';
            $vals[]   = '0';
        }
        if (isset($cols['tasa_bcv'])) {
            $campos[] = 'tasa_bcv';
            $vals[]   = ':tasa_bcv';
            $params[':tasa_bcv'] = (float)$mov['tasa_bcv'];
        }
        if (isset($cols['fecha'])) {
            $campos[] = 'fecha';
            $vals[]   = 'CURDATE()';
        }

        $sql = "INSERT INTO gm_finanzas (" . implode(', ', $campos) . ") VALUES (" . implode(', ', $vals) . ")";
        $pdo->prepare($sql)->execute($params);
    }
}