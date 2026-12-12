<?php
namespace App\Controllers;

use App\Config\Database;
use PDO;
use Exception;

class PacienteController {

    /**
     * Verifica si una columna existe en una tabla
     */
    private static function columnaExiste(PDO $pdo, string $tabla, string $columna): bool {
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM `$tabla`");
            if (!$stmt) return false;
            $cols = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
            return in_array($columna, $cols, true);
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Asegura que la tabla gm_medico_meta exista para vincular pacientes creados manualmente por el médico
     */
    private static function asegurarTablaMeta(PDO $pdo): void {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS gm_medico_meta (
                id MEDIUMINT(9) NOT NULL AUTO_INCREMENT,
                medico_id BIGINT(20) NOT NULL,
                meta_key VARCHAR(150) NOT NULL,
                meta_value LONGTEXT DEFAULT NULL,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_medico_meta (medico_id, meta_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
        } catch (Exception $e) {
            // Silencioso si ya existe
        }
    }

    /**
     * Vincula un paciente con un médico en gm_medico_meta
     */
    private static function vincularPacienteConMedico(PDO $pdo, int $medicoId, int $pacienteUserId): void {
        if ($medicoId <= 0 || $pacienteUserId <= 0) return;
        self::asegurarTablaMeta($pdo);
        try {
            $metaKey = 'paciente_vinculado_' . $pacienteUserId;
            $stmt = $pdo->prepare("INSERT INTO gm_medico_meta (medico_id, meta_key, meta_value)
                VALUES (:med, :mkey, '1')
                ON DUPLICATE KEY UPDATE meta_value = '1'");
            $stmt->execute([
                ':med'  => $medicoId,
                ':mkey' => $metaKey,
            ]);
        } catch (Exception $e) {
            // No interrumpir el flujo principal si falla el meta
        }
    }

    /**
     * Obtiene todos los IDs posibles de un médico (user_id e id interno en gm_usuarios_extendidos)
     */
    private static function resolverIdsMedico(PDO $pdo, int $medicoId): array {
        $ids = [$medicoId];
        try {
            $stmt = $pdo->prepare("SELECT id, user_id FROM gm_usuarios_extendidos WHERE user_id = :m1 OR id = :m2 LIMIT 2");
            $stmt->execute([':m1' => $medicoId, ':m2' => $medicoId]);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if (!empty($row['id'])) $ids[] = (int)$row['id'];
                if (!empty($row['user_id'])) $ids[] = (int)$row['user_id'];
            }
        } catch (Exception $e) {
        }
        return array_values(array_unique(array_filter($ids, fn($v) => $v > 0)));
    }

    /**
     * GET /api/pacientes?medico_id=X&search=&orden=apellido_asc&limit=todos&page=1
     * Devuelve pacientes vinculados al médico (por citas, historias médicas o registrados directamente por el médico)
     */
    public static function listarPacientes() {
        try {
            $pdo = Database::conectar();
            $medicoId = isset($_GET['medico_id']) ? (int)$_GET['medico_id'] : 0;
            $search   = trim($_GET['search'] ?? '');
            $orden    = trim($_GET['orden'] ?? 'apellido_asc');
            $limitRaw = $_GET['limit'] ?? 'todos';
            $page     = max(1, (int)($_GET['page'] ?? 1));

            if ($medicoId <= 0) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "El parámetro medico_id es obligatorio."], JSON_UNESCAPED_UNICODE);
                return;
            }

            self::asegurarTablaMeta($pdo);

            $idsMedico = self::resolverIdsMedico($pdo, $medicoId);
            $inCitas = [];
            $inHist  = [];
            $inMeta  = [];
            $inUlt   = [];
            $inProx  = [];
            $params  = [];

            foreach ($idsMedico as $idx => $mid) {
                $inCitas[] = ":mc_$idx";
                $params[":mc_$idx"] = $mid;

                $inHist[] = ":mh_$idx";
                $params[":mh_$idx"] = $mid;

                $inMeta[] = ":mm_$idx";
                $params[":mm_$idx"] = $mid;

                $inUlt[] = ":mu_$idx";
                $params[":mu_$idx"] = $mid;

                $inProx[] = ":mp_$idx";
                $params[":mp_$idx"] = $mid;
            }

            $sqlInCitas = implode(',', $inCitas);
            $sqlInHist  = implode(',', $inHist);
            $sqlInMeta  = implode(',', $inMeta);
            $sqlInUlt   = implode(',', $inUlt);
            $sqlInProx  = implode(',', $inProx);

            $tieneSegNombre   = self::columnaExiste($pdo, 'gm_usuarios_extendidos', 'segundo_nombre');
            $tieneSegApellido = self::columnaExiste($pdo, 'gm_usuarios_extendidos', 'segundo_apellido');
            $tieneCreadoPor   = self::columnaExiste($pdo, 'gm_usuarios_extendidos', 'creado_por');

            $condicionesVinculo = [
                "EXISTS (SELECT 1 FROM gm_citas ci WHERE ci.paciente_id IN (u.user_id, u.id) AND ci.medico_id IN ($sqlInCitas))",
                "EXISTS (SELECT 1 FROM gm_historias_medicas hm WHERE hm.paciente_id IN (u.user_id, u.id) AND hm.medico_id IN ($sqlInHist))",
                "EXISTS (SELECT 1 FROM gm_medico_meta mm WHERE mm.medico_id IN ($sqlInMeta) AND mm.meta_key IN (CONCAT('paciente_vinculado_', u.user_id), CONCAT('paciente_vinculado_', u.id)))"
            ];

            if ($tieneCreadoPor) {
                $inCre = [];
                foreach ($idsMedico as $idx => $mid) {
                    $inCre[] = ":mcr_$idx";
                    $params[":mcr_$idx"] = $mid;
                }
                $condicionesVinculo[] = "u.creado_por IN (" . implode(',', $inCre) . ")";
            }

            $whereParts = ["(" . implode(" OR ", $condicionesVinculo) . ")"];

            if ($search !== '') {
                $digitos = preg_replace('/[^0-9]/', '', $search);
                $like = '%' . $search . '%';
                $condBusqueda = [
                    "u.nombre LIKE :q1",
                    "u.apellido LIKE :q2",
                    "CONCAT_WS(' ', u.nombre, u.apellido) LIKE :q3",
                    "u.cedula LIKE :q4",
                    "CONCAT(COALESCE(u.tipo_identificacion, 'V'), '-', u.cedula) LIKE :q5",
                    "u.whatsapp LIKE :q6",
                    "u.email LIKE :q7"
                ];
                $params[':q1'] = $like;
                $params[':q2'] = $like;
                $params[':q3'] = $like;
                $params[':q4'] = $like;
                $params[':q5'] = $like;
                $params[':q6'] = $like;
                $params[':q7'] = $like;

                if ($digitos !== '') {
                    $condBusqueda[] = "u.cedula LIKE :q_dig";
                    $params[':q_dig'] = '%' . $digitos . '%';
                }

                $whereParts[] = "(" . implode(" OR ", $condBusqueda) . ")";
            }

            $whereSql = implode(" AND ", $whereParts);

            switch ($orden) {
                case 'nombre_asc':
                    $orderSql = "ORDER BY u.nombre ASC, u.apellido ASC";
                    break;
                case 'nombre_desc':
                    $orderSql = "ORDER BY u.nombre DESC, u.apellido DESC";
                    break;
                case 'apellido_desc':
                    $orderSql = "ORDER BY u.apellido DESC, u.nombre DESC";
                    break;
                case 'apellido_asc':
                default:
                    $orderSql = "ORDER BY u.apellido ASC, u.nombre ASC";
                    break;
            }

            $selSegNom = $tieneSegNombre ? "u.segundo_nombre," : "'' AS segundo_nombre,";
            $selSegApe = $tieneSegApellido ? "u.segundo_apellido," : "'' AS segundo_apellido,";

            $sqlBase = "SELECT DISTINCT
                            u.id,
                            COALESCE(NULLIF(u.user_id, 0), u.id) AS user_id,
                            u.tipo_identificacion,
                            u.cedula,
                            u.nombre,
                            $selSegNom
                            u.apellido,
                            $selSegApe
                            u.whatsapp,
                            u.email,
                            u.edad,
                            u.fecha_nacimiento,
                            u.sexo,
                            (SELECT MAX(c.fecha_cita)
                             FROM gm_citas c
                             WHERE c.paciente_id IN (u.user_id, u.id)
                               AND c.medico_id IN ($sqlInUlt)
                               AND (c.fecha_cita < CURDATE() OR LOWER(COALESCE(c.estado_cita, '')) IN ('completada', 'completado'))) AS ultima_cita,
                            (SELECT MIN(c.fecha_cita)
                             FROM gm_citas c
                             WHERE c.paciente_id IN (u.user_id, u.id)
                               AND c.medico_id IN ($sqlInProx)
                               AND c.fecha_cita >= CURDATE()
                               AND LOWER(COALESCE(c.estado_cita, '')) NOT IN ('cancelada', 'cancelled', 'completada', 'completado')) AS proxima_cita
                        FROM gm_usuarios_extendidos u
                        WHERE $whereSql
                        $orderSql";

            $stmtTotal = $pdo->prepare("SELECT COUNT(*) FROM ($sqlBase) AS sub");
            $stmtTotal->execute($params);
            $totalPacientes = (int)$stmtTotal->fetchColumn();

            if ($limitRaw !== 'todos' && is_numeric($limitRaw) && (int)$limitRaw > 0) {
                $limit  = (int)$limitRaw;
                $offset = ($page - 1) * $limit;
                $sqlPaginado = "$sqlBase LIMIT :limit OFFSET :offset";
                $stmt = $pdo->prepare($sqlPaginado);
                foreach ($params as $k => $v) {
                    $stmt->bindValue($k, $v);
                }
                $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
                $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
                $stmt->execute();
            } else {
                $stmt = $pdo->prepare($sqlBase);
                $stmt->execute($params);
            }

            $pacientes = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                "status" => "success",
                "total"  => $totalPacientes,
                "page"   => $page,
                "data"   => $pacientes
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/pacientes
     * Registra un paciente nuevo con rol_medico = 'gm_paciente' y lo vincula al médico
     */
    public static function crearPaciente($input = null) {
        try {
            if ($input === null) {
                $input = json_decode(file_get_contents('php://input'), true) ?: [];
            }

            $medicoId        = (int)($input['medico_id'] ?? 0);
            $nombre          = trim($input['nombre'] ?? '');
            $segundoNombre   = trim($input['segundo_nombre'] ?? '');
            $apellido        = trim($input['apellido'] ?? '');
            $segundoApellido = trim($input['segundo_apellido'] ?? '');
            $cedula          = trim($input['cedula'] ?? '');
            $whatsapp        = trim($input['whatsapp'] ?? '');

            if ($medicoId <= 0 || empty($nombre) || empty($apellido) || empty($cedula)) {
                http_response_code(400);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "Los campos medico_id, cédula, nombre y apellido son obligatorios."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();

            $tieneCreadoPor   = self::columnaExiste($pdo, 'gm_usuarios_extendidos', 'creado_por');
            $tieneSegNombre   = self::columnaExiste($pdo, 'gm_usuarios_extendidos', 'segundo_nombre');
            $tieneSegApellido = self::columnaExiste($pdo, 'gm_usuarios_extendidos', 'segundo_apellido');
            $tieneRolMedico   = self::columnaExiste($pdo, 'gm_usuarios_extendidos', 'rol_medico');
            $tieneRol         = self::columnaExiste($pdo, 'gm_usuarios_extendidos', 'rol');

            $tipoId   = trim($input['tipo_identificacion'] ?? 'V');
            $email    = trim($input['email'] ?? '');
            $edad     = isset($input['edad']) && $input['edad'] !== '' && $input['edad'] !== null ? (int)$input['edad'] : 0;
            $fechaNac = !empty($input['fecha_nacimiento']) ? trim($input['fecha_nacimiento']) : null;
            $sexo     = trim($input['sexo'] ?? 'Femenino');

            // Verificar si ya existe por cédula
            $stmtCheck = $pdo->prepare("SELECT id, user_id FROM gm_usuarios_extendidos WHERE cedula = :cedula LIMIT 1");
            $stmtCheck->execute([':cedula' => $cedula]);
            $existente = $stmtCheck->fetch(PDO::FETCH_ASSOC);

            if ($existente) {
                $userId = (int)($existente['user_id'] ?: $existente['id']);
                $rowId  = (int)$existente['id'];
                $sets = [
                    "tipo_identificacion = :tipo_id",
                    "nombre = :nombre",
                    "apellido = :apellido",
                    "whatsapp = COALESCE(NULLIF(:whatsapp, ''), whatsapp)",
                    "email = COALESCE(NULLIF(:email, ''), email)",
                    "edad = CASE WHEN :edad > 0 THEN :edad2 ELSE edad END",
                    "fecha_nacimiento = COALESCE(:fecha_nac, fecha_nacimiento)",
                    "sexo = COALESCE(NULLIF(:sexo, ''), sexo)",
                ];
                $paramsUpd = [
                    ':tipo_id'   => $tipoId,
                    ':nombre'    => $nombre,
                    ':apellido'  => $apellido,
                    ':whatsapp'  => $whatsapp,
                    ':email'     => $email,
                    ':edad'      => $edad,
                    ':edad2'     => $edad,
                    ':fecha_nac' => $fechaNac,
                    ':sexo'      => $sexo,
                    ':rid'       => $rowId,
                ];

                if ($tieneSegNombre) {
                    $sets[] = "segundo_nombre = COALESCE(NULLIF(:seg_nom, ''), segundo_nombre)";
                    $paramsUpd[':seg_nom'] = $segundoNombre;
                }
                if ($tieneSegApellido) {
                    $sets[] = "segundo_apellido = COALESCE(NULLIF(:seg_ape, ''), segundo_apellido)";
                    $paramsUpd[':seg_ape'] = $segundoApellido;
                }
                if ($tieneCreadoPor) {
                    $sets[] = "creado_por = COALESCE(creado_por, :med_id)";
                    $paramsUpd[':med_id'] = $medicoId;
                }

                $sqlUpd = "UPDATE gm_usuarios_extendidos SET " . implode(', ', $sets) . " WHERE id = :rid";
                $pdo->prepare($sqlUpd)->execute($paramsUpd);

                self::vincularPacienteConMedico($pdo, $medicoId, $userId);

                echo json_encode([
                    "status"  => "success",
                    "mensaje" => "Paciente vinculado y actualizado correctamente.",
                    "user_id" => $userId
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $maxUser = (int)$pdo->query("SELECT COALESCE(MAX(user_id), 0) + 1 FROM gm_usuarios_extendidos")->fetchColumn();

            $cols = [
                'user_id',
                'tipo_identificacion',
                'cedula',
                'nombre',
                'apellido',
                'whatsapp',
                'email',
                'edad',
                'fecha_nacimiento',
                'sexo',
            ];
            $vals = [
                ':user_id',
                ':tipo_id',
                ':cedula',
                ':nombre',
                ':apellido',
                ':whatsapp',
                ':email',
                ':edad',
                ':fecha_nac',
                ':sexo',
            ];
            $paramsIns = [
                ':user_id'   => $maxUser,
                ':tipo_id'   => $tipoId,
                ':cedula'    => $cedula,
                ':nombre'    => $nombre,
                ':apellido'  => $apellido,
                ':whatsapp'  => $whatsapp,
                ':email'     => $email,
                ':edad'      => $edad,
                ':fecha_nac' => $fechaNac,
                ':sexo'      => $sexo,
            ];

            if ($tieneSegNombre) {
                $cols[] = 'segundo_nombre';
                $vals[] = ':seg_nom';
                $paramsIns[':seg_nom'] = $segundoNombre !== '' ? $segundoNombre : null;
            }
            if ($tieneSegApellido) {
                $cols[] = 'segundo_apellido';
                $vals[] = ':seg_ape';
                $paramsIns[':seg_ape'] = $segundoApellido !== '' ? $segundoApellido : null;
            }
            if ($tieneRolMedico) {
                $cols[] = 'rol_medico';
                $vals[] = ':rol_medico';
                $paramsIns[':rol_medico'] = 'gm_paciente';
            } elseif ($tieneRol) {
                $cols[] = 'rol';
                $vals[] = ':rol';
                $paramsIns[':rol'] = 'gm_paciente';
            }
            if ($tieneCreadoPor) {
                $cols[] = 'creado_por';
                $vals[] = ':creado_por';
                $paramsIns[':creado_por'] = $medicoId;
            }

            $sql = "INSERT INTO gm_usuarios_extendidos (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ")";
            $pdo->prepare($sql)->execute($paramsIns);

            self::vincularPacienteConMedico($pdo, $medicoId, $maxUser);

            http_response_code(201);
            echo json_encode([
                "status"  => "success",
                "mensaje" => "Paciente registrado correctamente.",
                "user_id" => $maxUser
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }
}