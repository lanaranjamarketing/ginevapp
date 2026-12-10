<?php
namespace App\Controllers;

use App\Config\Database;
use PDO;
use Exception;
use DateTime;
use DateInterval;

class CalendarioController {

    private static function resolverIdsMedico(PDO $pdo, int $idRecibido): array {
        if ($idRecibido <= 0) {
            return [];
        }
        $ids = [$idRecibido];
        try {
            $stmt = $pdo->prepare("SELECT id, user_id FROM gm_usuarios_extendidos WHERE user_id = ? OR id = ? LIMIT 1");
            $stmt->execute([$idRecibido, $idRecibido]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                if (!empty($row['user_id'])) $ids[] = (int)$row['user_id'];
                if (!empty($row['id'])) $ids[] = (int)$row['id'];
            }
        } catch (Exception $e) {
            // Ignorar si no existe la tabla o falla el lookup
        }
        return array_values(array_unique(array_filter($ids, fn($v) => $v > 0)));
    }

    private static function obtenerExcepcionesMedico(PDO $pdo, array $idsMedico): array {
        if (empty($idsMedico)) {
            return [];
        }
        try {
            $placeholders = implode(',', array_fill(0, count($idsMedico), '?'));
            $stmt = $pdo->prepare("SELECT meta_value FROM gm_medico_meta WHERE medico_id IN ($placeholders) AND meta_key = 'excepciones_fechas' ORDER BY updated_at DESC, id DESC LIMIT 1");
            $stmt->execute($idsMedico);
            $raw = $stmt->fetchColumn();
            if (is_string($raw) && trim($raw) !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        } catch (Exception $e) {
            // Si aún no existe gm_medico_meta, devolver vacío sin romper
        }
        return [];
    }

    private static function evaluarExcepcionFecha(array $excepciones, string $fechaStr): ?array {
        if (isset($excepciones[$fechaStr]) && is_array($excepciones[$fechaStr])) {
            return $excepciones[$fechaStr];
        }
        return null;
    }

    private static function esFechaBloqueada(?array $exc): bool {
        if (!$exc) return false;
        if (array_key_exists('labora', $exc) && ($exc['labora'] === false || (string)$exc['labora'] === '0')) return true;
        if (array_key_exists('activo', $exc) && ($exc['activo'] === false || (string)$exc['activo'] === '0')) return true;
        if (!empty($exc['bloqueado'])) return true;
        if (isset($exc['estado']) && strtolower((string)$exc['estado']) === 'bloqueado') return true;
        return false;
    }

    private static function obtenerHorasBloqueadas(?array $exc): array {
        if (!$exc) return [];
        $lista = $exc['horas_bloqueadas'] ?? $exc['bloques_bloqueados'] ?? [];
        if (!is_array($lista)) return [];
        $normalizadas = [];
        foreach ($lista as $h) {
            $hStr = substr(trim((string)$h), 0, 5);
            if ($hStr !== '') {
                $normalizadas[] = $hStr;
            }
        }
        return array_values(array_unique($normalizadas));
    }

    private static function buscarConfigDiaSemana(array $diasConfig, DateTime $dt): ?array {
        $diaEn = $dt->format('l');
        $mapaEs = [
            'Monday'    => 'Lunes',
            'Tuesday'   => 'Martes',
            'Wednesday' => 'Miercoles',
            'Thursday'  => 'Jueves',
            'Friday'    => 'Viernes',
            'Saturday'  => 'Sabado',
            'Sunday'    => 'Domingo',
        ];
        $diaEs = $mapaEs[$diaEn] ?? '';

        foreach ($diasConfig as $k => $v) {
            if (!is_array($v)) continue;
            $kNorm = strtr(trim((string)$k), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);
            if (strcasecmp($kNorm, $diaEn) === 0 || ($diaEs !== '' && strcasecmp($kNorm, $diaEs) === 0)) {
                if (array_key_exists('activo', $v) && ($v['activo'] === false || (string)$v['activo'] === '0')) {
                    return null;
                }
                return $v;
            }
        }
        return null;
    }

    /**
     * GET /api/calendarios?medico_id=X
     */
    public static function listar() {
        try {
            $pdo = Database::conectar();
            $medicoId = isset($_GET['medico_id']) ? (int)$_GET['medico_id'] : 0;
            $excepciones = [];

            if ($medicoId > 0) {
                $ids = self::resolverIdsMedico($pdo, $medicoId);
                $excepciones = self::obtenerExcepcionesMedico($pdo, $ids);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $pdo->prepare("SELECT * FROM gm_calendarios WHERE medico_id IN ($placeholders) ORDER BY id DESC");
                $stmt->execute($ids);
            } else {
                $stmt = $pdo->query("SELECT * FROM gm_calendarios WHERE estado = 'activo' ORDER BY id DESC");
            }

            $calendarios = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($calendarios as &$cal) {
                $cal['dias_config'] = json_decode($cal['dias_config'], true) ?? [];
                $cal['excepciones_fechas'] = empty($excepciones) ? (object)[] : $excepciones;
            }

            echo json_encode([
                "status"             => "success",
                "total"              => count($calendarios),
                "excepciones_fechas" => empty($excepciones) ? (object)[] : $excepciones,
                "data"               => $calendarios
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/calendarios
     */
    public static function guardar($input) {
        try {
            $medicoId = (int)($input['medico_id'] ?? 0);
            $nombre   = trim($input['nombre_calendario'] ?? 'Consulta Médica');
            $diasConf = $input['dias_config'] ?? [];

            if ($medicoId <= 0 || empty($diasConf)) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "El medico_id y la configuración de días (dias_config) son obligatorios."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            $diasJson = is_string($diasConf) ? $diasConf : json_encode($diasConf, JSON_UNESCAPED_UNICODE);

            $check = $pdo->prepare("SELECT id FROM gm_calendarios WHERE medico_id = :med LIMIT 1");
            $check->execute([':med' => $medicoId]);
            $existente = $check->fetch(PDO::FETCH_ASSOC);

            if ($existente) {
                $sql = "UPDATE gm_calendarios SET 
                        nombre_calendario = :nombre,
                        dias_config = :dias,
                        duracion_bloque = :duracion,
                        cupos_por_bloque = :cupos,
                        appointment_buffer = :app_buf,
                        cancellation_buffer = :can_buf,
                        prevent_after_date = :prev_date,
                        default_status = :def_status,
                        estado = :estado
                        WHERE id = :id";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    ':nombre'     => $nombre,
                    ':dias'       => $diasJson,
                    ':duracion'   => (int)($input['duracion_bloque'] ?? 30),
                    ':cupos'      => (int)($input['cupos_por_bloque'] ?? 1),
                    ':app_buf'    => $input['appointment_buffer'] ?? 'none',
                    ':can_buf'    => $input['cancellation_buffer'] ?? '24 hours',
                    ':prev_date'  => !empty($input['prevent_after_date']) ? $input['prevent_after_date'] : null,
                    ':def_status' => $input['default_status'] ?? 'reservada',
                    ':estado'     => $input['estado'] ?? 'activo',
                    ':id'         => $existente['id']
                ]);

                echo json_encode([
                    "status"  => "success",
                    "mensaje" => "Calendario actualizado correctamente.",
                    "id"      => $existente['id']
                ], JSON_UNESCAPED_UNICODE);
            } else {
                $sql = "INSERT INTO gm_calendarios 
                        (medico_id, nombre_calendario, dias_config, duracion_bloque, cupos_por_bloque, appointment_buffer, cancellation_buffer, prevent_after_date, default_status, estado)
                        VALUES 
                        (:med, :nombre, :dias, :duracion, :cupos, :app_buf, :can_buf, :prev_date, :def_status, 'activo')";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    ':med'        => $medicoId,
                    ':nombre'     => $nombre,
                    ':dias'       => $diasJson,
                    ':duracion'   => (int)($input['duracion_bloque'] ?? 30),
                    ':cupos'      => (int)($input['cupos_por_bloque'] ?? 1),
                    ':app_buf'    => $input['appointment_buffer'] ?? 'none',
                    ':can_buf'    => $input['cancellation_buffer'] ?? '24 hours',
                    ':prev_date'  => !empty($input['prevent_after_date']) ? $input['prevent_after_date'] : null,
                    ':def_status' => $input['default_status'] ?? 'reservada'
                ]);

                http_response_code(201);
                echo json_encode([
                    "status"  => "success",
                    "mensaje" => "Calendario creado exitosamente.",
                    "id"      => $pdo->lastInsertId()
                ], JSON_UNESCAPED_UNICODE);
            }

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * GET /api/calendarios/disponibilidad-mes?medico_id=X&anio=YYYY&mes=MM
     */
    public static function disponibilidadMes() {
        try {
            $medicoId = isset($_GET['medico_id']) ? (int)$_GET['medico_id'] : 0;
            $anio     = isset($_GET['anio']) ? (int)$_GET['anio'] : (int)date('Y');
            $mes      = isset($_GET['mes']) ? (int)$_GET['mes'] : (int)date('m');

            if ($medicoId <= 0 || $mes < 1 || $mes > 12) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "Parámetros medico_id, anio y mes inválidos."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            $idsMedico = self::resolverIdsMedico($pdo, $medicoId);
            $placeholders = implode(',', array_fill(0, count($idsMedico), '?'));

            $stmt = $pdo->prepare("SELECT * FROM gm_calendarios WHERE medico_id IN ($placeholders) AND estado = 'activo' ORDER BY id DESC LIMIT 1");
            $stmt->execute($idsMedico);
            $cal = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$cal) {
                echo json_encode([
                    "status" => "success",
                    "dias"   => (object)[]
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $excepciones    = self::obtenerExcepcionesMedico($pdo, $idsMedico);
            $diasConfig     = json_decode($cal['dias_config'], true) ?? [];
            $duracionMin    = max(5, (int)($cal['duracion_bloque'] ?? 30));
            $cuposPorBloque = max(1, (int)($cal['cupos_por_bloque'] ?? 1));
            $preventAfter   = $cal['prevent_after_date'] ?? null;
            $hoyStr         = date('Y-m-d');

            $primerDia = sprintf('%04d-%02d-01', $anio, $mes);
            $ultimoDia = date('Y-m-t', strtotime($primerDia));

            $paramsCitas = array_merge($idsMedico, [$primerDia, $ultimoDia]);
            $citasStmt = $pdo->prepare("SELECT fecha_cita, hora_cita, COUNT(*) as total FROM gm_citas WHERE medico_id IN ($placeholders) AND fecha_cita BETWEEN ? AND ? AND estado_cita != 'cancelada' GROUP BY fecha_cita, hora_cita");
            $citasStmt->execute($paramsCitas);

            $citasPorFecha = [];
            $citasPorFechaHora = [];
            while ($row = $citasStmt->fetch(PDO::FETCH_ASSOC)) {
                $f = $row['fecha_cita'];
                $h = substr((string)$row['hora_cita'], 0, 5);
                $cnt = (int)$row['total'];
                $citasPorFecha[$f] = ($citasPorFecha[$f] ?? 0) + $cnt;
                $citasPorFechaHora[$f][$h] = ($citasPorFechaHora[$f][$h] ?? 0) + $cnt;
            }

            $totalDiasMes = (int)date('t', strtotime($primerDia));
            $resultadoDias = [];

            for ($d = 1; $d <= $totalDiasMes; $d++) {
                $fechaStr = sprintf('%04d-%02d-%02d', $anio, $mes, $d);
                if ($fechaStr < $hoyStr || (!empty($preventAfter) && $fechaStr > $preventAfter)) {
                    $resultadoDias[$fechaStr] = [
                        "estado"            => "no_laboral",
                        "disponible"        => false,
                        "cupos_disponibles" => 0
                    ];
                    continue;
                }

                $excDia = self::evaluarExcepcionFecha($excepciones, $fechaStr);
                if (self::esFechaBloqueada($excDia)) {
                    $resultadoDias[$fechaStr] = [
                        "estado"            => "bloqueado",
                        "bloqueado"         => true,
                        "disponible"        => false,
                        "cupos_disponibles" => 0
                    ];
                    continue;
                }

                $dt = new DateTime($fechaStr);
                $configDia = self::buscarConfigDiaSemana($diasConfig, $dt);

                if (!$configDia) {
                    $resultadoDias[$fechaStr] = [
                        "estado"            => "no_laboral",
                        "disponible"        => false,
                        "cupos_disponibles" => 0
                    ];
                    continue;
                }

                $modalidadRaw   = strtolower(trim((string)($configDia['modalidad'] ?? $configDia['tipo_atencion'] ?? 'bloques')));
                $esOrdenLlegada = ($modalidadRaw === 'orden_llegada' || $modalidadRaw === 'orden de llegada');

                if ($esOrdenLlegada) {
                    $cuposTotales = (int)($configDia['cupos_dia'] ?? $configDia['cupos'] ?? $cuposPorBloque);
                    if ($cuposTotales <= 0) $cuposTotales = 15;

                    if ($excDia && (isset($excDia['cupos_max']) || isset($excDia['cupos_dia']))) {
                        $cuposOverride = (int)($excDia['cupos_max'] ?? $excDia['cupos_dia']);
                        if ($cuposOverride >= 0) {
                            $cuposTotales = $cuposOverride;
                        }
                    }

                    $ocupados = $citasPorFecha[$fechaStr] ?? 0;
                    $libres   = max(0, $cuposTotales - $ocupados);
                } else {
                    $horasBloqueadas = self::obtenerHorasBloqueadas($excDia);
                    $hIni = new DateTime($fechaStr . ' ' . ($configDia['hora_inicio'] ?? '08:00'));
                    $hFin = new DateTime($fechaStr . ' ' . ($configDia['hora_fin'] ?? '16:00'));
                    $actual = clone $hIni;
                    $intervalo = new DateInterval('PT' . $duracionMin . 'M');

                    $libres = 0;
                    while ($actual < $hFin) {
                        $hStr = $actual->format('H:i');
                        if (!in_array($hStr, $horasBloqueadas, true)) {
                            $ocupadosBloque = $citasPorFechaHora[$fechaStr][$hStr] ?? 0;
                            $libres += max(0, $cuposPorBloque - $ocupadosBloque);
                        }
                        $actual->add($intervalo);
                    }
                }

                $resultadoDias[$fechaStr] = [
                    "estado"            => $libres > 0 ? "disponible" : "agotado",
                    "disponible"        => $libres > 0,
                    "modalidad"         => $esOrdenLlegada ? "orden_llegada" : "bloques",
                    "cupos_disponibles" => $libres
                ];
            }

            echo json_encode([
                "status" => "success",
                "anio"   => $anio,
                "mes"    => $mes,
                "dias"   => $resultadoDias
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * GET /api/calendarios/disponibilidad?medico_id=X&fecha=YYYY-MM-DD
     */
    public static function disponibilidad() {
        try {
            $medicoId = isset($_GET['medico_id']) ? (int)$_GET['medico_id'] : 0;
            $fecha    = trim($_GET['fecha'] ?? '');

            if ($medicoId <= 0 || empty($fecha)) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "Los parámetros medico_id y fecha (YYYY-MM-DD) son obligatorios."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            $idsMedico = self::resolverIdsMedico($pdo, $medicoId);
            $placeholders = implode(',', array_fill(0, count($idsMedico), '?'));

            $stmt = $pdo->prepare("SELECT * FROM gm_calendarios WHERE medico_id IN ($placeholders) AND estado = 'activo' ORDER BY id DESC LIMIT 1");
            $stmt->execute($idsMedico);
            $cal = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$cal) {
                http_response_code(404);
                echo json_encode(["status" => "error", "mensaje" => "El médico no tiene un calendario activo configurado."], JSON_UNESCAPED_UNICODE);
                return;
            }

            if (!empty($cal['prevent_after_date']) && $fecha > $cal['prevent_after_date']) {
                echo json_encode([
                    "status"     => "success",
                    "disponible" => false,
                    "mensaje"    => "No se permiten reservas después del " . $cal['prevent_after_date'],
                    "bloques"    => []
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $excepciones = self::obtenerExcepcionesMedico($pdo, $idsMedico);
            $excDia      = self::evaluarExcepcionFecha($excepciones, $fecha);

            if (self::esFechaBloqueada($excDia)) {
                echo json_encode([
                    "status"     => "success",
                    "disponible" => false,
                    "bloqueado"  => true,
                    "mensaje"    => "El médico ha bloqueado la atención para esta fecha.",
                    "bloques"    => []
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $dt = new DateTime($fecha);
            $diaSemanaEn = $dt->format('l');
            $diasConfig  = json_decode($cal['dias_config'], true) ?? [];
            $configDia   = self::buscarConfigDiaSemana($diasConfig, $dt);

            if (!$configDia) {
                echo json_encode([
                    "status"     => "success",
                    "disponible" => false,
                    "mensaje"    => "El médico no atiende este día de la semana.",
                    "bloques"    => []
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $sede           = $configDia['sede'] ?? 'Consultorio Principal';
            $modalidadRaw   = strtolower(trim((string)($configDia['modalidad'] ?? $configDia['tipo_atencion'] ?? 'bloques')));
            $esOrdenLlegada = ($modalidadRaw === 'orden_llegada' || $modalidadRaw === 'orden de llegada');

            $horaInicioStr  = $configDia['hora_inicio'] ?? '08:00';
            $horaFinStr     = $configDia['hora_fin'] ?? '16:00';
            $horaInicio     = new DateTime($fecha . ' ' . $horaInicioStr);
            $horaFin        = new DateTime($fecha . ' ' . $horaFinStr);
            $duracionMin    = max(5, (int)($cal['duracion_bloque'] ?? 30));
            $cuposPorBloque = max(1, (int)($cal['cupos_por_bloque'] ?? 1));

            if ($esOrdenLlegada) {
                $cuposDia = (int)($configDia['cupos_dia'] ?? $configDia['cupos'] ?? $cuposPorBloque);
                if ($cuposDia <= 0) {
                    $cuposDia = 15;
                }

                if ($excDia && (isset($excDia['cupos_max']) || isset($excDia['cupos_dia']))) {
                    $cuposOverride = (int)($excDia['cupos_max'] ?? $excDia['cupos_dia']);
                    if ($cuposOverride >= 0) {
                        $cuposDia = $cuposOverride;
                    }
                }

                $citasDiaStmt = $pdo->prepare("SELECT COUNT(*) FROM gm_citas WHERE medico_id IN ($placeholders) AND fecha_cita = ? AND estado_cita != 'cancelada'");
                $citasDiaStmt->execute(array_merge($idsMedico, [$fecha]));
                $ocupadosDia = (int)$citasDiaStmt->fetchColumn();
                $libresDia   = max(0, $cuposDia - $ocupadosDia);

                $bloques = [[
                    "modalidad"         => "orden_llegada",
                    "hora"              => $horaInicio->format('H:i'),
                    "hora_fin"          => $horaFin->format('H:i'),
                    "hora_formato_12"   => $horaInicio->format('h:i A'),
                    "sede"              => $sede,
                    "cupos_totales"     => $cuposDia,
                    "cupos_ocupados"    => $ocupadosDia,
                    "cupos_disponibles" => $libresDia,
                    "disponible"        => $libresDia > 0
                ]];

                echo json_encode([
                    "status"            => "success",
                    "calendario_id"     => (int)$cal['id'],
                    "fecha"             => $fecha,
                    "dia_semana"        => $diaSemanaEn,
                    "modalidad"         => "orden_llegada",
                    "sede"              => $sede,
                    "hora_inicio"       => $horaInicio->format('H:i'),
                    "hora_fin"          => $horaFin->format('H:i'),
                    "cupos_totales"     => $cuposDia,
                    "cupos_disponibles" => $libresDia,
                    "disponible"        => $libresDia > 0,
                    "bloques"           => $bloques
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $horasBloqueadas = self::obtenerHorasBloqueadas($excDia);

            $citasStmt = $pdo->prepare("SELECT hora_cita, COUNT(*) as ocupados FROM gm_citas WHERE medico_id IN ($placeholders) AND fecha_cita = ? AND estado_cita != 'cancelada' GROUP BY hora_cita");
            $citasStmt->execute(array_merge($idsMedico, [$fecha]));
            $ocupacionMap = [];
            while ($row = $citasStmt->fetch(PDO::FETCH_ASSOC)) {
                $horaKey = substr($row['hora_cita'], 0, 5);
                $ocupacionMap[$horaKey] = (int)$row['ocupados'];
            }

            $bloques = [];
            $actual  = clone $horaInicio;
            $intervalo = new DateInterval('PT' . $duracionMin . 'M');
            $algunLibre = false;

            while ($actual < $horaFin) {
                $horaStr   = $actual->format('H:i');
                $bloqueado = in_array($horaStr, $horasBloqueadas, true);
                $ocupados  = $ocupacionMap[$horaStr] ?? 0;
                $libres    = $bloqueado ? 0 : max(0, $cuposPorBloque - $ocupados);

                if ($libres > 0) {
                    $algunLibre = true;
                }

                $bloques[] = [
                    "modalidad"         => "horario_especifico",
                    "hora"              => $horaStr,
                    "hora_formato_12"   => $actual->format('h:i A'),
                    "sede"              => $sede,
                    "cupos_totales"     => $cuposPorBloque,
                    "cupos_ocupados"    => $ocupados,
                    "cupos_disponibles" => $libres,
                    "bloqueado"         => $bloqueado,
                    "disponible"        => $libres > 0
                ];

                $actual->add($intervalo);
            }

            echo json_encode([
                "status"        => "success",
                "calendario_id" => (int)$cal['id'],
                "fecha"         => $fecha,
                "dia_semana"    => $diaSemanaEn,
                "modalidad"     => "horario_especifico",
                "sede"          => $sede,
                "duracion_min"  => $duracionMin,
                "disponible"    => $algunLibre,
                "bloques"       => $bloques
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }
}