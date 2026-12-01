<?php
namespace App\Controllers;

use App\Config\Database;
use PDO;
use Exception;
use Throwable;

class CitaController {

    /**
     * Asegura que existan las columnas y tablas necesarias delegando en los servicios especializados.
     */
    private static function asegurarEsquemaCola(PDO $pdo): void {
        CitaColaCheckInService::asegurarEsquemaCola($pdo);
        CitaFinanciamientoService::asegurarEsquemaFinanciamiento($pdo);
    }

    /**
     * GET /api/citas?medico_id=X&paciente_id=Y&fecha=YYYY-MM-DD
     */
    public static function listar() {
        try {
            $pdo = Database::conectar();
            self::asegurarEsquemaCola($pdo);

            $condiciones = ["c.estado_cita COLLATE utf8mb4_unicode_ci != 'cancelada' COLLATE utf8mb4_unicode_ci"];
            $params = [];

            if (!empty($_GET['incluir_canceladas']) && $_GET['incluir_canceladas'] === '1') {
                $condiciones = ["1=1"];
            }

            if (!empty($_GET['medico_id'])) {
                $condiciones[] = "c.medico_id = :med";
                $params[':med'] = (int)$_GET['medico_id'];
            }

            if (!empty($_GET['paciente_id'])) {
                $condiciones[] = "c.paciente_id = :pac";
                $params[':pac'] = (int)$_GET['paciente_id'];
            }

            if (!empty($_GET['fecha'])) {
                $condiciones[] = "c.fecha_cita = :fecha";
                $params[':fecha'] = trim($_GET['fecha']);
            }

            $whereSql = implode(" AND ", $condiciones);

            $sql = "SELECT 
                        c.*,
                        CONCAT(p.nombre, ' ', p.apellido) AS paciente_nombre,
                        p.cedula AS paciente_cedula,
                        p.whatsapp AS paciente_whatsapp,
                        CONCAT(m.nombre, ' ', m.apellido) AS medico_nombre,
                        m.especialidad AS medico_especialidad,
                        ec.nombre AS estado_nombre,
                        ec.color_hex AS estado_color,
                        COALESCE(ta.duracion_segundos, 0) AS duracion_segundos
                    FROM gm_citas c
                    LEFT JOIN gm_usuarios_extendidos p ON c.paciente_id = p.user_id
                    LEFT JOIN gm_usuarios_extendidos m ON c.medico_id = m.user_id
                    LEFT JOIN gm_estatus_cita ec ON c.estado_cita COLLATE utf8mb4_unicode_ci = ec.slug COLLATE utf8mb4_unicode_ci
                    LEFT JOIN (
                        SELECT cita_id, MAX(tiempo) AS duracion_segundos
                        FROM gm_tiempo_atencion
                        WHERE estado = 'completado' AND tiempo > 0
                        GROUP BY cita_id
                    ) ta ON ta.cita_id = c.id
                    WHERE $whereSql
                    ORDER BY 
                        c.fecha_cita ASC,
                        CASE 
                            WHEN c.estado_cita COLLATE utf8mb4_unicode_ci = 'en_consulta' THEN 1
                            WHEN c.estado_cita COLLATE utf8mb4_unicode_ci = 'en_espera' THEN 2
                            ELSE 3
                        END ASC,
                        CASE WHEN c.numero_llegada > 0 THEN c.numero_llegada ELSE 999999 END ASC,
                        c.hora_cita ASC,
                        c.id ASC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $citas = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $updMonto = $pdo->prepare("UPDATE gm_citas SET total_usd = :total WHERE id = :id");
            $cachePromedios = [];
            $cacheRestanteConsulta = [];

            $stmtColaEnConsulta = $pdo->prepare("
                SELECT COUNT(*) FROM gm_citas 
                WHERE medico_id = :med AND fecha_cita = :fecha 
                  AND estado_cita COLLATE utf8mb4_unicode_ci = 'en_consulta'
            ");
            $stmtColaEsperaDelante = $pdo->prepare("
                SELECT COUNT(*) FROM gm_citas 
                WHERE medico_id = :med AND fecha_cita = :fecha 
                  AND estado_cita COLLATE utf8mb4_unicode_ci = 'en_espera'
                  AND id != :id
                  AND (
                      (:turno1 > 0 AND numero_llegada > 0 AND numero_llegada < :turno2)
                      OR (:turno3 <= 0)
                  )
            ");

            $stmtCuotasCita = null;
            try {
                $stmtCuotasCita = $pdo->prepare("
                    SELECT q.id, q.numero_cuota, q.total_cuotas, q.fecha_vencimiento, q.monto_usd, q.monto_pagado_usd, q.estado
                    FROM gm_cuentas_por_cobrar_cuotas q
                    INNER JOIN gm_cuentas_por_cobrar cxc ON q.cuenta_id = cxc.id
                    WHERE cxc.cita_id = :cid
                    ORDER BY q.numero_cuota ASC
                ");
            } catch (Throwable $_) {}

            foreach ($citas as &$cita) {
                $medId = (int)$cita['medico_id'];
                $fechaCita = (string)$cita['fecha_cita'];

                $resServicios = CitaFinanciamientoService::resolverServiciosCita(
                    $pdo,
                    $medId,
                    (string)($cita['procedimiento'] ?? '')
                );

                $montoGuardado = isset($cita['total_usd']) ? (float)$cita['total_usd'] : 0.00;
                if ($montoGuardado <= 0 && $resServicios['total'] > 0) {
                    $montoGuardado = $resServicios['total'];
                    $updMonto->execute([
                        ':total' => $montoGuardado,
                        ':id'    => (int)$cita['id']
                    ]);
                }

                if (!isset($cachePromedios[$medId])) {
                    $cachePromedios[$medId] = CitaColaCheckInService::obtenerPromedioAtencionMinutos($pdo, $medId);
                }
                $promMin = $cachePromedios[$medId];

                $pacientesDelante = 0;
                $tiempoEstimadoMin = 0;
                $estadoLower = strtolower(trim((string)($cita['estado_cita'] ?? '')));

                if (in_array($estadoLower, ['reservada', 'confirmada', 'en_espera'], true)) {
                    $stmtColaEnConsulta->execute([':med' => $medId, ':fecha' => $fechaCita]);
                    $enConsulta = (int)$stmtColaEnConsulta->fetchColumn();

                    $turnoActual = (int)($cita['numero_llegada'] ?? 0);
                    $stmtColaEsperaDelante->execute([
                        ':med'    => $medId,
                        ':fecha'  => $fechaCita,
                        ':id'     => (int)$cita['id'],
                        ':turno1' => $turnoActual,
                        ':turno2' => $turnoActual,
                        ':turno3' => $turnoActual,
                    ]);
                    $enEsperaDelante = (int)$stmtColaEsperaDelante->fetchColumn();

                    $pacientesDelante = $enConsulta + $enEsperaDelante;

                    $tiempoConsultaActualMin = 0.0;
                    if ($enConsulta > 0) {
                        $cacheKey = $medId . '_' . $fechaCita;
                        if (!isset($cacheRestanteConsulta[$cacheKey])) {
                            $cacheRestanteConsulta[$cacheKey] = CitaColaCheckInService::calcularTiempoRestanteConsultaActualMin(
                                $pdo,
                                $medId,
                                $fechaCita,
                                $promMin
                            );
                        }
                        $tiempoConsultaActualMin = $cacheRestanteConsulta[$cacheKey];
                    }

                    $tiempoEstimadoMin = (int)round($tiempoConsultaActualMin + ($enEsperaDelante * $promMin));
                }

                $esFinanciada = ((int)($cita['es_financiado'] ?? 0) === 1)
                    || ((float)($cita['monto_financiado_usd'] ?? 0) > 0.009)
                    || ((int)($cita['cuotas_semanales'] ?? 0) > 0);

                $cuotasDetalle = [];
                if ($esFinanciada && $stmtCuotasCita !== null) {
                    try {
                        $stmtCuotasCita->execute([':cid' => (int)$cita['id']]);
                        $cuotasDetalle = $stmtCuotasCita->fetchAll(PDO::FETCH_ASSOC) ?: [];
                    } catch (Throwable $_) {}
                }

                $duracionSegundos              = (int)($cita['duracion_segundos'] ?? 0);
                $montoFormateado               = number_format($montoGuardado, 2, '.', '');
                $cita['servicios']             = $resServicios['servicios'];
                $cita['total_usd']             = $montoFormateado;
                $cita['monto_usd']             = $montoFormateado;
                $cita['monto_total']           = $montoFormateado;
                $cita['monto_contado_usd']     = number_format((float)($cita['monto_contado_usd'] ?? $montoGuardado), 2, '.', '');
                $cita['monto_financiado_usd']  = number_format((float)($cita['monto_financiado_usd'] ?? 0), 2, '.', '');
                $cita['cuotas_semanales']      = (int)($cita['cuotas_semanales'] ?? 0);
                $cita['es_financiado']         = $esFinanciada ? 1 : 0;
                $cita['es_financiada']         = $esFinanciada ? 1 : 0;
                $cita['tiene_financiamiento']  = $esFinanciada;
                $cita['cuotas']                = $cuotasDetalle;
                $cita['permite_cancelar']      = !$esFinanciada;
                $cita['permite_reprogramar']   = true;
                $cita['numero_llegada']        = (int)($cita['numero_llegada'] ?? 0);
                $cita['tipo_cita']             = trim((string)($cita['tipo_cita'] ?? 'Hora Programada'));
                $cita['promedio_atencion_min'] = (int)round($promMin);
                $cita['pacientes_delante']     = $pacientesDelante;
                $cita['tiempo_estimado_min']   = $tiempoEstimadoMin;
                $cita['duracion_segundos']     = $duracionSegundos;
                $cita['duracion_formateada']   = CitaColaCheckInService::formatearDuracionSegundos($duracionSegundos);
            }
            unset($cita);

            echo json_encode([
                "status" => "success",
                "total"  => count($citas),
                "data"   => $citas
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/citas
     */
    public static function crear($input) {
        $pdo = null;
        try {
            $requeridos = ['calendario_id', 'paciente_id', 'medico_id', 'fecha_cita', 'hora_cita'];
            foreach ($requeridos as $campo) {
                if (empty($input[$campo])) {
                    http_response_code(400);
                    echo json_encode(["status" => "error", "mensaje" => "El campo '$campo' es obligatorio."], JSON_UNESCAPED_UNICODE);
                    return;
                }
            }

            $pdo = Database::conectar();
            // Ejecutar DDL ANTES de beginTransaction() para evitar commit implícito de MySQL
            self::asegurarEsquemaCola($pdo);

            $medicoId   = (int)$input['medico_id'];
            $pacienteId = (int)$input['paciente_id'];
            $fechaCita  = trim((string)$input['fecha_cita']);

            $tsFechaCita = strtotime($fechaCita);
            if ($tsFechaCita === false) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "La fecha de la cita no es válida."], JSON_UNESCAPED_UNICODE);
                return;
            }
            $fechaCitaNorm = date('Y-m-d', $tsFechaCita);

            $calStmt = $pdo->prepare("SELECT * FROM gm_calendarios WHERE id = :id LIMIT 1");
            $calStmt->execute([':id' => (int)$input['calendario_id']]);
            $cal = $calStmt->fetch(PDO::FETCH_ASSOC);

            if (!$cal) {
                http_response_code(404);
                echo json_encode(["status" => "error", "mensaje" => "Calendario no encontrado."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $modInput = strtolower(trim((string)($input['tipo_cita'] ?? $input['modalidad'] ?? '')));
            $modCal   = strtolower(trim((string)($cal['modalidad'] ?? $cal['tipo_atencion'] ?? $cal['tipo_cita'] ?? '')));

            if (
                strpos($modInput, 'orden') !== false ||
                strpos($modInput, 'llegada') !== false ||
                strpos($modCal, 'orden') !== false ||
                strpos($modCal, 'llegada') !== false
            ) {
                $tipoCitaDetectado = 'Orden de Llegada';
            } else {
                $tipoCitaDetectado = CitaColaCheckInService::detectarModalidadDia($cal['dias_config'] ?? null, $fechaCitaNorm);
            }

            $esOrdenLlegada  = (stripos($tipoCitaDetectado, 'orden') !== false);
            $horaNormalizada = strlen($input['hora_cita']) === 5 ? $input['hora_cita'] . ':00' : $input['hora_cita'];
            $estadoInicial   = $input['estado_cita'] ?? ($cal['default_status'] ?: 'reservada');

            $procedimiento = trim((string)($input['procedimiento'] ?? ''));
            if ($procedimiento === '' && !empty($input['servicios']) && is_array($input['servicios'])) {
                $nombres = [];
                foreach ($input['servicios'] as $srv) {
                    if (is_string($srv) && trim($srv) !== '') {
                        $nombres[] = trim($srv);
                    } elseif (is_array($srv)) {
                        $n = trim((string)($srv['nombre_servicio'] ?? $srv['nombre'] ?? ''));
                        if ($n !== '') {
                            $nombres[] = $n;
                        }
                    }
                }
                $procedimiento = implode(', ', $nombres);
            }
            if ($procedimiento === '') {
                $procedimiento = 'Consulta General';
            }

            $serviciosResueltos = CitaFinanciamientoService::resolverServiciosCita(
                $pdo,
                $medicoId,
                $procedimiento,
                $input['servicios'] ?? null,
                $input['servicios_ids'] ?? null
            );

            $totalUsd = isset($input['total_usd']) && (float)$input['total_usd'] > 0
                ? (float)$input['total_usd']
                : (isset($input['monto_usd']) && (float)$input['monto_usd'] > 0
                    ? (float)$input['monto_usd']
                    : (isset($input['monto_total']) && (float)$input['monto_total'] > 0
                        ? (float)$input['monto_total']
                        : (float)$serviciosResueltos['total']));

            if ($totalUsd <= 0 && $serviciosResueltos['total'] > 0) {
                $totalUsd = (float)$serviciosResueltos['total'];
            }
            $totalUsd = round($totalUsd, 2);

            $finData = CitaFinanciamientoService::resolverFinanciamientoCita($pdo, $medicoId, $input, $serviciosResueltos, $totalUsd);
            $cuotasSemanales  = (int)$finData['cuotas_semanales'];
            $montoFinanciado  = (float)$finData['monto_financiado_usd'];
            $montoContado     = (float)$finData['monto_contado_usd'];
            $esFinanciadoFlag = ($montoFinanciado > 0) ? 1 : 0;

            $hoyStr = date('Y-m-d');
            $fechaMinimaStr = $hoyStr;
            if ($montoFinanciado > 0 && $cuotasSemanales > 1) {
                $diasMinimos = ($cuotasSemanales - 1) * 7;
                $fechaMinimaStr = date('Y-m-d', strtotime("+{$diasMinimos} days"));
                if ($fechaCitaNorm < $fechaMinimaStr) {
                    http_response_code(422);
                    echo json_encode([
                        "status"           => "error",
                        "mensaje"          => "Con {$cuotasSemanales} cuotas (1ra hoy y las siguientes cada semana), la fecha mínima de la consulta es {$fechaMinimaStr} para pagar la última cuota el día de la cita.",
                        "fecha_minima"     => $fechaMinimaStr,
                        "cuotas_semanales" => $cuotasSemanales
                    ], JSON_UNESCAPED_UNICODE);
                    return;
                }
            }

            if ($esOrdenLlegada) {
                $ocupStmt = $pdo->prepare("
                    SELECT COUNT(*) 
                    FROM gm_citas 
                    WHERE medico_id = :med 
                      AND calendario_id = :cal 
                      AND fecha_cita = :fecha 
                      AND estado_cita COLLATE utf8mb4_unicode_ci != 'cancelada' COLLATE utf8mb4_unicode_ci
                ");
                $ocupStmt->execute([
                    ':med'   => $medicoId,
                    ':cal'   => (int)$input['calendario_id'],
                    ':fecha' => $fechaCitaNorm
                ]);
                $ocupados    = (int)$ocupStmt->fetchColumn();
                $limiteCupos = max(
                    1,
                    (int)($cal['cupos_por_dia'] ?? $cal['cupos_dia'] ?? $cal['cupos_por_bloque'] ?? 1)
                );

                if ($ocupados >= $limiteCupos) {
                    http_response_code(409);
                    echo json_encode(["status" => "error", "mensaje" => "Ya se alcanzó el límite máximo de cupos para este día."], JSON_UNESCAPED_UNICODE);
                    return;
                }
            } else {
                $ocupStmt = $pdo->prepare("
                    SELECT COUNT(*) 
                    FROM gm_citas 
                    WHERE medico_id = :med 
                      AND fecha_cita = :fecha 
                      AND hora_cita = :hora 
                      AND estado_cita COLLATE utf8mb4_unicode_ci != 'cancelada' COLLATE utf8mb4_unicode_ci
                ");
                $ocupStmt->execute([
                    ':med'   => $medicoId,
                    ':fecha' => $fechaCitaNorm,
                    ':hora'  => $horaNormalizada
                ]);
                $ocupados = (int)$ocupStmt->fetchColumn();

                if ($ocupados >= max(1, (int)($cal['cupos_por_bloque'] ?? 1))) {
                    http_response_code(409);
                    echo json_encode(["status" => "error", "mensaje" => "Este bloque horario ya alcanzó el límite máximo de cupos disponibles."], JSON_UNESCAPED_UNICODE);
                    return;
                }
            }

            $numeroLlegada = 0;
            if ($estadoInicial === 'en_espera') {
                $maxStmt = $pdo->prepare("SELECT COALESCE(MAX(numero_llegada), 0) FROM gm_citas WHERE medico_id = :med AND fecha_cita = :fecha");
                $maxStmt->execute([':med' => $medicoId, ':fecha' => $fechaCitaNorm]);
                $numeroLlegada = (int)$maxStmt->fetchColumn() + 1;
            }

            $pdo->beginTransaction();

            $sql = "INSERT INTO gm_citas 
                    (calendario_id, paciente_id, medico_id, fecha_cita, hora_cita, procedimiento, total_usd, es_financiado, monto_contado_usd, monto_financiado_usd, cuotas_semanales, estado_cita, tipo_cita, numero_llegada)
                    VALUES 
                    (:cal, :pac, :med, :fecha, :hora, :proc, :total, :es_fin, :contado, :financiado, :cuotas, :estado, :tipo, :turno)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':cal'        => (int)$input['calendario_id'],
                ':pac'        => $pacienteId,
                ':med'        => $medicoId,
                ':fecha'      => $fechaCitaNorm,
                ':hora'       => $horaNormalizada,
                ':proc'       => $procedimiento,
                ':total'      => $totalUsd,
                ':es_fin'     => $esFinanciadoFlag,
                ':contado'    => $montoContado,
                ':financiado' => $montoFinanciado,
                ':cuotas'     => $cuotasSemanales,
                ':estado'     => $estadoInicial,
                ':tipo'       => $tipoCitaDetectado,
                ':turno'      => $numeroLlegada
            ]);

            $citaId = (int)$pdo->lastInsertId();

            $registroFin = CitaFinanciamientoService::registrarPlanesFinanciamientoCita(
                $pdo,
                $citaId,
                $medicoId,
                $pacienteId,
                $fechaCitaNorm,
                $procedimiento,
                $input,
                $finData
            );

            if ($pdo->inTransaction()) {
                $pdo->commit();
            }

            $cxcIds          = $registroFin['cxc_ids'];
            $finanzaId       = $registroFin['finanza_id'];
            $primeraCuotaUsd = $registroFin['primera_cuota_usd'];
            $cuotasGeneradas = CitaFinanciamientoService::obtenerCuotasPorCuentasIds($pdo, $cxcIds);

            http_response_code(201);
            echo json_encode([
                "status"               => "success",
                "mensaje"              => "Cita médica agendada correctamente.",
                "cita_id"              => $citaId,
                "cxc_id"               => !empty($cxcIds) ? $cxcIds[0] : null,
                "cxc_ids"              => $cxcIds,
                "finanza_id"           => $finanzaId,
                "tipo_cita"            => $tipoCitaDetectado,
                "numero_llegada"       => $numeroLlegada,
                "total_usd"            => number_format($totalUsd, 2, '.', ''),
                "monto_contado_usd"    => number_format($montoContado, 2, '.', ''),
                "monto_financiado_usd" => number_format($montoFinanciado, 2, '.', ''),
                "cuotas_semanales"     => $cuotasSemanales,
                "primera_cuota_usd"    => number_format($primeraCuotaUsd, 2, '.', ''),
                "fecha_minima_cita"    => $fechaMinimaStr,
                "es_financiado"        => $esFinanciadoFlag,
                "tiene_financiamiento" => $esFinanciadoFlag === 1,
                "cuotas"               => $cuotasGeneradas,
                "permite_cancelar"     => !($montoFinanciado > 0)
            ], JSON_UNESCAPED_UNICODE);

        } catch (Throwable $e) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * PUT /api/citas
     */
    public static function actualizar($input) {
        try {
            $citaId = (int)($input['id'] ?? $input['cita_id'] ?? 0);
            if ($citaId <= 0) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "Debe indicar el 'id' de la cita a actualizar."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            self::asegurarEsquemaCola($pdo);

            $stmtActual = $pdo->prepare("SELECT * FROM gm_citas WHERE id = :id LIMIT 1");
            $stmtActual->execute([':id' => $citaId]);
            $citaActual = $stmtActual->fetch(PDO::FETCH_ASSOC);

            if (!$citaActual) {
                http_response_code(404);
                echo json_encode(["status" => "error", "mensaje" => "Cita no encontrada."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $esFinanciada = CitaFinanciamientoService::citaTieneFinanciamiento($pdo, $citaActual);

            $campos = [];
            $params = [':id' => $citaId];
            $nuevoEstado = '';

            if (!empty($input['estado_cita'])) {
                $nuevoEstado = trim((string)$input['estado_cita']);
                $estadoLowerCheck = strtolower($nuevoEstado);

                if ($estadoLowerCheck === 'cancelada' && $esFinanciada) {
                    http_response_code(403);
                    echo json_encode([
                        "status"  => "error",
                        "codigo"  => "CITA_FINANCIADA_NO_CANCELABLE",
                        "mensaje" => "Las citas con servicios financiados no se pueden cancelar ya que no admiten reembolso de dinero. Puede modificar la fecha de su cita."
                    ], JSON_UNESCAPED_UNICODE);
                    return;
                }

                $campos[] = "estado_cita = :estado";
                $params[':estado'] = $nuevoEstado;

                if ($nuevoEstado === 'en_espera' && (int)($citaActual['numero_llegada'] ?? 0) <= 0) {
                    $maxStmt = $pdo->prepare("SELECT COALESCE(MAX(numero_llegada), 0) FROM gm_citas WHERE medico_id = :med AND fecha_cita = :fecha");
                    $maxStmt->execute([
                        ':med'   => (int)$citaActual['medico_id'],
                        ':fecha' => $citaActual['fecha_cita']
                    ]);
                    $siguienteTurno = (int)$maxStmt->fetchColumn() + 1;
                    $campos[] = "numero_llegada = :turno";
                    $params[':turno'] = $siguienteTurno;
                }
            }

            $nuevaFechaNorm = null;
            if (!empty($input['fecha_cita'])) {
                $tsNueva = strtotime(trim((string)$input['fecha_cita']));
                if ($tsNueva === false) {
                    http_response_code(400);
                    echo json_encode(["status" => "error", "mensaje" => "La nueva fecha de la cita no es válida."], JSON_UNESCAPED_UNICODE);
                    return;
                }
                $nuevaFechaNorm = date('Y-m-d', $tsNueva);

                if ($esFinanciada) {
                    $cuotasFin = max(1, (int)($citaActual['cuotas_semanales'] ?? 1));
                    $fechaCreacionCita = !empty($citaActual['fecha_creacion'])
                        ? date('Y-m-d', strtotime((string)$citaActual['fecha_creacion']))
                        : (!empty($citaActual['created_at'])
                            ? date('Y-m-d', strtotime((string)$citaActual['created_at']))
                            : date('Y-m-d'));
                    if ($cuotasFin > 1) {
                        $diasMin = ($cuotasFin - 1) * 7;
                        $minReprog = date('Y-m-d', strtotime($fechaCreacionCita . " +{$diasMin} days"));
                        if ($nuevaFechaNorm < $minReprog) {
                            http_response_code(422);
                            echo json_encode([
                                "status"       => "error",
                                "mensaje"      => "La nueva fecha de consulta debe ser igual o posterior al {$minReprog} para cubrir las {$cuotasFin} cuotas semanales.",
                                "fecha_minima" => $minReprog
                            ], JSON_UNESCAPED_UNICODE);
                            return;
                        }
                    }
                }

                $campos[] = "fecha_cita = :fecha";
                $params[':fecha'] = $nuevaFechaNorm;
            }

            if (!empty($input['hora_cita'])) {
                $horaNorm = strlen($input['hora_cita']) === 5 ? $input['hora_cita'] . ':00' : $input['hora_cita'];
                $campos[] = "hora_cita = :hora";
                $params[':hora'] = $horaNorm;
            }
            if (!empty($input['procedimiento'])) {
                $procNuevo = trim($input['procedimiento']);
                $campos[] = "procedimiento = :proc";
                $params[':proc'] = $procNuevo;

                $medId = (int)$citaActual['medico_id'];
                if ($medId > 0) {
                    $nuevoTotal = isset($input['total_usd'])
                        ? (float)$input['total_usd']
                        : CitaFinanciamientoService::calcularMontoServicios($pdo, $medId, $procNuevo, $input['servicios'] ?? null);
                    $campos[] = "total_usd = :total";
                    $params[':total'] = round($nuevoTotal, 2);
                }
            } elseif (isset($input['total_usd'])) {
                $campos[] = "total_usd = :total";
                $params[':total'] = round((float)$input['total_usd'], 2);
            }

            if (empty($campos)) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "No se enviaron campos para actualizar."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $sql = "UPDATE gm_citas SET " . implode(", ", $campos) . " WHERE id = :id";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            if ($nuevaFechaNorm !== null && $esFinanciada && class_exists(CuentasPorCobrarController::class)) {
                CuentasPorCobrarController::actualizarFechaConsultaCita($pdo, $citaId, $nuevaFechaNorm);
            }

            $estadoLower = strtolower($nuevoEstado);
            if ($estadoLower === 'en_consulta') {
                self::registrarInicioTiempoAtencion(
                    $pdo,
                    $citaId,
                    (int)$citaActual['medico_id'],
                    (int)$citaActual['paciente_id']
                );
            } elseif ($estadoLower === 'completada') {
                self::finalizarTiempoAtencion($pdo, $citaId);
            }

            echo json_encode([
                "status"  => "success",
                "mensaje" => $nuevaFechaNorm !== null && $esFinanciada
                    ? "Fecha de cita reprogramada correctamente y actualizada en su plan de cuotas."
                    : "Cita actualizada correctamente."
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function registrarInicioTiempoAtencion(PDO $pdo, int $citaId, int $medicoId, int $pacienteId = 0): void {
        CitaColaCheckInService::registrarInicioTiempoAtencion($pdo, $citaId, $medicoId, $pacienteId);
    }

    public static function finalizarTiempoAtencion(PDO $pdo, int $citaId): void {
        CitaColaCheckInService::finalizarTiempoAtencion($pdo, $citaId);
    }

    public static function checkInQr($input): void {
        CitaColaCheckInService::checkInQr($input);
    }

    public static function renderizarCheckInWeb(): void {
        CitaColaCheckInService::renderizarCheckInWeb();
    }

    public static function iniciarAtencion($input): void {
        CitaColaCheckInService::iniciarAtencion($input);
    }

    public static function listarMarketplace(): void {
        CitaMarketplaceService::listarMarketplace();
    }
}