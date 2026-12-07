<?php
namespace App\Controllers;

use App\Config\Database;
use PDO;
use Exception;
use Throwable;

if (file_exists(__DIR__ . '/CuentasPorCobrarController.php')) {
    require_once __DIR__ . '/CuentasPorCobrarController.php';
}
if (file_exists(__DIR__ . '/FinanzaServicioController.php')) {
    require_once __DIR__ . '/FinanzaServicioController.php';
}

class CitaController {

    /**
     * Normaliza archivo_adjunto_url cuando viene como cadena simple o como JSON array.
     */
    private static function extraerListaArchivosExamen(?string $raw): array {
        $val = trim((string)$raw);
        if ($val === '' || strtolower($val) === 'null') {
            return [];
        }

        if ($val[0] === '[') {
            $decoded = json_decode($val, true);
            if (is_array($decoded)) {
                $rutas = [];
                foreach ($decoded as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $rutas[] = trim($item);
                    } elseif (is_array($item)) {
                        $u = trim((string)($item['url'] ?? $item['ruta'] ?? $item['path'] ?? ''));
                        if ($u !== '') {
                            $rutas[] = $u;
                        }
                    }
                }
                return array_values(array_unique($rutas));
            }
        }

        return [$val];
    }

    /**
     * GET /api/citas
     * Lista las citas médicas con datos del paciente, médico, servicios,
     * estado de financiamiento, estado de prepago/cobro, tiempos de atención,
     * historia clínica (diagnóstico e informe PDF) y exámenes asociados.
     */
    public static function listar(): void {
        try {
            $pdo = Database::conectar();
            CitaColaCheckInService::asegurarEsquemaCola($pdo);
            CitaFinanciamientoService::asegurarEsquemaFinanciamiento($pdo);
            if (class_exists(FinanzaServicioController::class)) {
                FinanzaServicioController::asegurarEsquemaFinanciamientoYCobros($pdo);
            }

            $medicoId   = isset($_GET['medico_id']) ? (int)$_GET['medico_id'] : 0;
            $pacienteId = isset($_GET['paciente_id']) ? (int)$_GET['paciente_id'] : 0;
            $fecha      = trim((string)($_GET['fecha'] ?? ''));

            $where  = [];
            $params = [];

            if ($medicoId > 0) {
                $where[] = "c.medico_id = :mid";
                $params[':mid'] = $medicoId;
            }
            if ($pacienteId > 0) {
                $where[] = "c.paciente_id = :pid";
                $params[':pid'] = $pacienteId;
            }
            if ($fecha !== '') {
                $where[] = "c.fecha_cita = :fecha";
                $params[':fecha'] = $fecha;
            }

            $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

            // Detectar columnas reales de gm_estatus_cita
            $joinEstatus   = "";
            $selectEstatus = ", c.estado_cita AS estado_nombre, '#C2186B' AS estado_color";
            try {
                $colsEstatus = $pdo->query("SHOW COLUMNS FROM gm_estatus_cita")->fetchAll(PDO::FETCH_COLUMN);
                if (!empty($colsEstatus) && in_array('slug', $colsEstatus, true)) {
                    $colNombre = in_array('nombre', $colsEstatus, true) ? 'e.nombre' : 'c.estado_cita';
                    if (in_array('color', $colsEstatus, true)) {
                        $colColor = 'e.color';
                    } elseif (in_array('color_hex', $colsEstatus, true)) {
                        $colColor = 'e.color_hex';
                    } else {
                        $colColor = "'#C2186B'";
                    }
                    $selectEstatus = ", COALESCE($colNombre, c.estado_cita) AS estado_nombre, COALESCE($colColor, '#C2186B') AS estado_color";
                    $joinEstatus   = "LEFT JOIN gm_estatus_cita e ON e.slug COLLATE utf8mb4_unicode_ci = c.estado_cita COLLATE utf8mb4_unicode_ci";
                }
            } catch (Exception $e) {}

            $sql = "SELECT c.*,
                           p.nombre AS paciente_nombre,
                           p.segundo_nombre AS paciente_segundo_nombre,
                           p.apellido AS paciente_apellido,
                           p.segundo_apellido AS paciente_segundo_apellido,
                           p.cedula AS paciente_cedula,
                           p.tipo_identificacion AS paciente_tipo_id,
                           p.whatsapp AS paciente_whatsapp,
                           p.email AS paciente_email,
                           p.sexo AS paciente_sexo,
                           p.fecha_nacimiento AS paciente_fecha_nacimiento,
                           m.nombre AS medico_nombre,
                           m.segundo_nombre AS medico_segundo_nombre,
                           m.apellido AS medico_apellido,
                           m.segundo_apellido AS medico_segundo_apellido,
                           TRIM(CONCAT_WS(' ', NULLIF(m.nombre, ''), NULLIF(m.apellido, ''))) AS medico_nombre_completo,
                           m.sexo AS medico_sexo,
                           COALESCE(NULLIF(m.especialidad, ''), m.ocupacion, 'Especialista Médico') AS medico_especialidad,
                           COALESCE(ta.tiempo, 0) AS duracion_segundos,
                           ta.inicio AS inicio_atencion,
                           ta.fin AS fin_atencion,
                           h.id AS historia_id,
                           h.diagnostico AS diagnostico,
                           h.tratamiento AS tratamiento,
                           h.notas AS historia_notas,
                           COALESCE(NULLIF(h.url_informe_pdf, ''), NULLIF(h.pdf_path, '')) AS url_informe_pdf
                           $selectEstatus
                    FROM gm_citas c
                    LEFT JOIN gm_usuarios_extendidos p ON p.user_id = c.paciente_id
                    LEFT JOIN gm_usuarios_extendidos m ON m.user_id = c.medico_id
                    LEFT JOIN (
                        SELECT t1.cita_id, t1.tiempo, t1.inicio, t1.fin
                        FROM gm_tiempo_atencion t1
                        INNER JOIN (
                            SELECT cita_id, MAX(id) AS max_id
                            FROM gm_tiempo_atencion
                            GROUP BY cita_id
                        ) t2 ON t1.id = t2.max_id
                    ) ta ON ta.cita_id = c.id
                    LEFT JOIN (
                        SELECT h1.*
                        FROM gm_historias_medicas h1
                        INNER JOIN (
                            SELECT cita_id, MAX(id) AS max_id
                            FROM gm_historias_medicas
                            WHERE cita_id IS NOT NULL AND cita_id > 0
                            GROUP BY cita_id
                        ) h2 ON h1.id = h2.max_id
                    ) h ON h.cita_id = c.id
                    $joinEstatus
                    $whereSql
                    ORDER BY
                        CASE c.estado_cita COLLATE utf8mb4_unicode_ci
                            WHEN 'en_consulta' THEN 1
                            WHEN 'en_espera'   THEN 2
                            WHEN 'confirmada'  THEN 3
                            WHEN 'reservada'   THEN 4
                            ELSE 5
                        END ASC,
                        CASE WHEN c.numero_llegada > 0 THEN c.numero_llegada ELSE 999999 END ASC,
                        c.fecha_cita DESC,
                        c.hora_cita ASC,
                        c.id DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $citas = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Tasa BCV vigente para el modal de prepago
            $tasaActual = 1.0000;
            try {
                $tasaVal = $pdo->query("SELECT tasa_usd FROM gm_tasa_bcv ORDER BY fecha DESC LIMIT 1")->fetchColumn();
                if ($tasaVal && (float)$tasaVal > 0) {
                    $tasaActual = (float)$tasaVal;
                }
            } catch (Exception $e) {}

            // Recolectar IDs de citas, historias y médicos para consultas en bloque
            $citasIds     = [];
            $historiasIds = [];
            $medicosIds   = [];

            foreach ($citas as $rowCita) {
                $cid = (int)($rowCita['id'] ?? 0);
                if ($cid > 0) {
                    $citasIds[$cid] = $cid;
                }
                $hid = (int)($rowCita['historia_id'] ?? 0);
                if ($hid > 0) {
                    $historiasIds[$hid] = $hid;
                }
                $mid = (int)($rowCita['medico_id'] ?? 0);
                if ($mid > 0) {
                    $medicosIds[$mid] = $mid;
                }
            }

            // 1. Exámenes asociados a historias clínicas
            $examenesPorHistoria = [];
            if (!empty($historiasIds)) {
                $placeholders = implode(',', array_fill(0, count($historiasIds), '?'));
                $stmtEx = $pdo->prepare("
                    SELECT id,
                           historia_id,
                           tipo_examen AS nombre,
                           tipo_examen,
                           descripcion_solicitud,
                           resultado,
                           COALESCE(NULLIF(estado_examen, ''), 'Pendiente') AS estatus,
                           estado_examen,
                           archivo_adjunto_url
                    FROM gm_historias_examenes
                    WHERE historia_id IN ($placeholders)
                    ORDER BY id ASC
                ");
                $stmtEx->execute(array_values($historiasIds));
                while ($exRow = $stmtEx->fetch(PDO::FETCH_ASSOC)) {
                    $archivosLista = self::extraerListaArchivosExamen($exRow['archivo_adjunto_url'] ?? null);
                    $primeraUrl = !empty($archivosLista) ? $archivosLista[0] : '';

                    $exRow['archivo_url']       = $primeraUrl;
                    $exRow['archivos']          = $archivosLista;
                    $exRow['archivos_adjuntos'] = $archivosLista;

                    $hKey = (int)$exRow['historia_id'];
                    $examenesPorHistoria[$hKey][] = $exRow;
                }
            }

            // 2. Estado de cuentas por cobrar y reportes de pago por cita_id
            $cuentasPorCita  = [];
            $reportesPorCita = [];
            $pagosDirectosFin = [];

            if (!empty($citasIds)) {
                $phCitas = implode(',', array_fill(0, count($citasIds), '?'));
                $valsCitas = array_values($citasIds);

                try {
                    $stmtCxc = $pdo->prepare("
                        SELECT *
                        FROM gm_cuentas_por_cobrar
                        WHERE cita_id IN ($phCitas)
                        ORDER BY id DESC
                    ");
                    $stmtCxc->execute($valsCitas);
                    $cxcRows = $stmtCxc->fetchAll(PDO::FETCH_ASSOC);

                    $cxcIdsMap = [];
                    foreach ($cxcRows as $cxcR) {
                        $citaKey = (int)($cxcR['cita_id'] ?? 0);
                        if ($citaKey > 0 && !isset($cuentasPorCita[$citaKey])) {
                            $cuentasPorCita[$citaKey] = $cxcR;
                        }
                        $cxcIdVal = (int)($cxcR['id'] ?? 0);
                        if ($cxcIdVal > 0 && $citaKey > 0) {
                            $cxcIdsMap[$cxcIdVal] = $citaKey;
                        }
                    }

                    if (!empty($cxcIdsMap)) {
                        $phCxc = implode(',', array_fill(0, count($cxcIdsMap), '?'));
                        $stmtRep = $pdo->prepare("
                            SELECT *
                            FROM gm_pagos_cuotas
                            WHERE cuenta_id IN ($phCxc)
                            ORDER BY id DESC
                        ");
                        $stmtRep->execute(array_keys($cxcIdsMap));
                        while ($repR = $stmtRep->fetch(PDO::FETCH_ASSOC)) {
                            $cxcK = (int)($repR['cuenta_id'] ?? 0);
                            $citaK = $cxcIdsMap[$cxcK] ?? 0;
                            if ($citaK > 0) {
                                $reportesPorCita[$citaK][] = $repR;
                            }
                        }
                    }
                } catch (Exception $e) {}

                // Verificar si ya existe un ingreso directo aprobado en gm_finanzas para la cita
                try {
                    $stmtFin = $pdo->prepare("
                        SELECT cita_id, SUM(debe) AS total_pagado
                        FROM gm_finanzas
                        WHERE cita_id IN ($phCitas)
                          AND debe > 0
                          AND COALESCE(concepto, '') NOT LIKE '%[EGRESO]%'
                        GROUP BY cita_id
                    ");
                    $stmtFin->execute($valsCitas);
                    while ($fRow = $stmtFin->fetch(PDO::FETCH_ASSOC)) {
                        $pagosDirectosFin[(int)$fRow['cita_id']] = round((float)$fRow['total_pagado'], 2);
                    }
                } catch (Exception $e) {}
            }

            // 3. Métodos de cobro por médico (para abrir el modal de prepago sin llamadas extra)
            $metodosPorMedico = [];
            if (!empty($medicosIds) && class_exists(CuentasPorCobrarController::class)) {
                foreach ($medicosIds as $mId) {
                    $metodosPorMedico[$mId] = CuentasPorCobrarController::obtenerMetodosCobroMedico($pdo, $mId);
                }
            }

            foreach ($citas as &$cita) {
                $cid   = (int)($cita['id'] ?? 0);
                $medId = (int)($cita['medico_id'] ?? 0);

                $tieneFin = CitaFinanciamientoService::citaTieneFinanciamiento($pdo, $cita);
                $cita['tiene_financiamiento'] = $tieneFin;

                $montoTotalUsd = round((float)($cita['total_usd'] ?? $cita['monto_usd'] ?? 0), 2);
                if ($montoTotalUsd <= 0 && !empty($cita['procedimiento']) && $medId > 0) {
                    $resSrv = CitaFinanciamientoService::resolverServiciosCita($pdo, $medId, (string)$cita['procedimiento']);
                    if (($resSrv['total'] ?? 0) > 0) {
                        $montoTotalUsd = round((float)$resSrv['total'], 2);
                        $cita['total_usd'] = number_format($montoTotalUsd, 2, '.', '');
                        $cita['monto_usd'] = $cita['total_usd'];
                    }
                }

                // Calcular estatus de pago / prepago de la cita
                $cxcCita     = $cuentasPorCita[$cid] ?? null;
                $repsCita    = $reportesPorCita[$cid] ?? [];
                $ultimoRep   = !empty($repsCita) ? $repsCita[0] : null;
                $pagadoFin   = $pagosDirectosFin[$cid] ?? 0.00;
                $estatusPago = 'pendiente';
                $motivoRech  = '';

                if ($cxcCita) {
                    $saldoCxc  = round((float)($cxcCita['saldo_usd'] ?? 0), 2);
                    $estadoCxc = strtolower(trim((string)($cxcCita['estado'] ?? '')));
                    if ($saldoCxc <= 0.009 || $estadoCxc === 'saldada') {
                        $estatusPago = 'pagado';
                    } elseif ($ultimoRep && ($ultimoRep['estatus'] ?? '') === 'por_verificar') {
                        $estatusPago = 'por_verificar';
                    } elseif ($ultimoRep && ($ultimoRep['estatus'] ?? '') === 'rechazado') {
                        $estatusPago = 'rechazado';
                        $motivoRech  = (string)($ultimoRep['motivo_rechazo'] ?? '');
                    } elseif ((float)($cxcCita['haber_usd'] ?? 0) > 0.009) {
                        $estatusPago = 'parcial';
                    }
                } elseif ($montoTotalUsd > 0 && $pagadoFin >= ($montoTotalUsd - 0.01)) {
                    $estatusPago = 'pagado';
                }

                $estadoCitaLower = strtolower(trim((string)($cita['estado_cita'] ?? '')));
                $esActiva = in_array($estadoCitaLower, ['reservada', 'confirmada', 'en_espera'], true);
                $puedePrepagar = !$tieneFin
                    && $esActiva
                    && $montoTotalUsd > 0.009
                    && in_array($estatusPago, ['pendiente', 'rechazado'], true);

                $cita['cuenta_cobrar_id']     = $cxcCita ? (int)$cxcCita['id'] : null;
                $cita['estatus_pago']         = $estatusPago;
                $cita['motivo_rechazo_pago']  = $motivoRech;
                $cita['puede_prepagar']       = $puedePrepagar;
                $cita['tasa_bcv']             = $tasaActual;
                $cita['monto_total_bs']       = round($montoTotalUsd * $tasaActual, 2);
                $cita['metodos_cobro_medico'] = $metodosPorMedico[$medId] ?? [];

                $durSeg = (int)($cita['duracion_segundos'] ?? 0);
                if ($durSeg <= 0 && !empty($cita['inicio_atencion']) && !empty($cita['fin_atencion'])) {
                    $tsIni = strtotime((string)$cita['inicio_atencion']);
                    $tsFin = strtotime((string)$cita['fin_atencion']);
                    if ($tsIni !== false && $tsFin !== false && $tsFin > $tsIni) {
                        $durSeg = $tsFin - $tsIni;
                    }
                }
                $cita['duracion_segundos']   = $durSeg;
                $cita['duracion_formateada'] = CitaColaCheckInService::formatearDuracionSegundos($durSeg);

                $historiaId = (int)($cita['historia_id'] ?? 0);
                if ($historiaId > 0) {
                    $urlPdf = trim((string)($cita['url_informe_pdf'] ?? ''));
                    if ($urlPdf === '') {
                        $urlPdf = '/api/historias/pdf?id=' . $historiaId;
                    }
                    $cita['url_informe_pdf'] = $urlPdf;
                    $cita['pdf_url']         = $urlPdf;
                    $cita['examenes']        = $examenesPorHistoria[$historiaId] ?? [];
                } else {
                    $cita['url_informe_pdf'] = null;
                    $cita['pdf_url']         = null;
                    $cita['examenes']        = [];
                }
            }
            unset($cita);

            echo json_encode([
                "status"   => "success",
                "tasa_bcv" => $tasaActual,
                "total"    => count($citas),
                "citas"    => $citas,
                "data"     => $citas
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/citas
     */
    public static function crear($input = null): void {
        try {
            if (!is_array($input)) {
                $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            }

            $medicoId      = (int)($input['medico_id'] ?? 0);
            $pacienteId    = (int)($input['paciente_id'] ?? 0);
            $calendarioId  = (int)($input['calendario_id'] ?? 0);
            $fechaCita     = trim((string)($input['fecha_cita'] ?? $input['fecha'] ?? ''));
            $horaCita      = trim((string)($input['hora_cita'] ?? $input['hora'] ?? '08:00:00'));
            $sede          = trim((string)($input['sede'] ?? 'Consultorio Principal'));
            $procedimiento = trim((string)($input['procedimiento'] ?? $input['motivo'] ?? 'Consulta Médica'));
            $notas         = trim((string)($input['notas'] ?? ''));
            $estadoCita    = trim((string)($input['estado_cita'] ?? $input['estado'] ?? 'reservada'));

            if ($medicoId <= 0 || $pacienteId <= 0 || $fechaCita === '') {
                http_response_code(400);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "Los campos medico_id, paciente_id y fecha_cita son obligatorios."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $fechaCitaNorm = date('Y-m-d', strtotime($fechaCita));
            if (strlen($horaCita) === 5) {
                $horaCita .= ':00';
            }

            $pdo = Database::conectar();
            CitaColaCheckInService::asegurarEsquemaCola($pdo);
            CitaFinanciamientoService::asegurarEsquemaFinanciamiento($pdo);

            $tipoCita = trim((string)($input['tipo_cita'] ?? ''));
            if ($calendarioId <= 0) {
                $stmtCalMed = $pdo->prepare("SELECT id, dias_config FROM gm_calendarios WHERE medico_id = :mid ORDER BY id ASC LIMIT 1");
                $stmtCalMed->execute([':mid' => $medicoId]);
                $calRow = $stmtCalMed->fetch(PDO::FETCH_ASSOC);
                if ($calRow) {
                    $calendarioId = (int)$calRow['id'];
                    if ($tipoCita === '') {
                        $tipoCita = CitaColaCheckInService::detectarModalidadDia($calRow['dias_config'] ?? null, $fechaCitaNorm);
                    }
                }
            } elseif ($tipoCita === '') {
                $stmtCal = $pdo->prepare("SELECT dias_config FROM gm_calendarios WHERE id = :cid LIMIT 1");
                $stmtCal->execute([':cid' => $calendarioId]);
                $diasJson = $stmtCal->fetchColumn();
                $tipoCita = CitaColaCheckInService::detectarModalidadDia($diasJson ?: null, $fechaCitaNorm);
            }
            if ($tipoCita === '') {
                $tipoCita = 'Hora Programada';
            }

            $serviciosResueltos = CitaFinanciamientoService::resolverServiciosCita(
                $pdo,
                $medicoId,
                $procedimiento,
                $input['servicios'] ?? null,
                $input['servicios_ids'] ?? null
            );

            $totalCitaUsd = (float)($input['total_usd'] ?? $input['monto_usd'] ?? $input['monto'] ?? 0);
            if ($totalCitaUsd <= 0 && $serviciosResueltos['total'] > 0) {
                $totalCitaUsd = (float)$serviciosResueltos['total'];
            }

            $finData = CitaFinanciamientoService::resolverFinanciamientoCita(
                $pdo,
                $medicoId,
                $input,
                $serviciosResueltos,
                $totalCitaUsd
            );
            $esFinanciado = ($finData['monto_financiado_usd'] > 0 && $finData['cuotas_semanales'] > 0) ? 1 : 0;

            $pdo->beginTransaction();

            $numLlegada = 0;
            if (stripos($tipoCita, 'orden') !== false || stripos($tipoCita, 'llegada') !== false) {
                $stmtNum = $pdo->prepare("SELECT COALESCE(MAX(numero_llegada), 0) + 1 FROM gm_citas WHERE medico_id = :mid AND fecha_cita = :fecha");
                $stmtNum->execute([':mid' => $medicoId, ':fecha' => $fechaCitaNorm]);
                $numLlegada = (int)$stmtNum->fetchColumn();
            }

            $colsDb = $pdo->query("SHOW COLUMNS FROM gm_citas")->fetchAll(PDO::FETCH_COLUMN);

            $campos = ['medico_id', 'paciente_id', 'fecha_cita', 'hora_cita', 'estado_cita'];
            $valores = [
                ':medico_id'   => $medicoId,
                ':paciente_id' => $pacienteId,
                ':fecha_cita'  => $fechaCitaNorm,
                ':hora_cita'   => $horaCita,
                ':estado_cita' => $estadoCita,
            ];

            $opcionales = [
                'calendario_id'        => $calendarioId,
                'tipo_cita'            => $tipoCita,
                'sede'                 => $sede,
                'procedimiento'        => $procedimiento,
                'motivo'               => $procedimiento,
                'notas'                => $notas,
                'numero_llegada'       => $numLlegada,
                'total_usd'            => $totalCitaUsd,
                'monto_usd'            => $totalCitaUsd,
                'es_financiado'        => $esFinanciado,
                'monto_contado_usd'    => $finData['monto_contado_usd'],
                'monto_financiado_usd' => $finData['monto_financiado_usd'],
                'cuotas_semanales'     => $finData['cuotas_semanales'],
            ];

            foreach ($opcionales as $colName => $val) {
                if (in_array($colName, $colsDb, true)) {
                    $campos[] = $colName;
                    $valores[':' . $colName] = $val;
                }
            }

            $sqlIns = "INSERT INTO gm_citas (" . implode(', ', $campos) . ")
                       VALUES (" . implode(', ', array_keys($valores)) . ")";
            $stmtIns = $pdo->prepare($sqlIns);
            $stmtIns->execute($valores);
            $citaId = (int)$pdo->lastInsertId();

            $resFin = [
                'cxc_ids'           => [],
                'finanza_id'        => null,
                'primera_cuota_usd' => 0.00,
            ];
            if ($esFinanciado === 1) {
                $resFin = CitaFinanciamientoService::registrarPlanesFinanciamientoCita(
                    $pdo,
                    $citaId,
                    $medicoId,
                    $pacienteId,
                    $fechaCitaNorm,
                    $procedimiento,
                    $input,
                    $finData
                );
            }

            $pdo->commit();

            $cuotasGeneradas = CitaFinanciamientoService::obtenerCuotasPorCuentasIds($pdo, $resFin['cxc_ids']);

            echo json_encode([
                "status"               => "success",
                "mensaje"              => "Cita médica agendada correctamente.",
                "cita_id"              => $citaId,
                "tipo_cita"            => $tipoCita,
                "numero_llegada"       => $numLlegada,
                "total_usd"            => $totalCitaUsd,
                "es_financiado"        => $esFinanciado,
                "monto_contado_usd"    => $finData['monto_contado_usd'],
                "monto_financiado_usd" => $finData['monto_financiado_usd'],
                "cuotas_semanales"     => $finData['cuotas_semanales'],
                "primera_cuota_usd"    => $resFin['primera_cuota_usd'],
                "cuotas"               => $cuotasGeneradas,
            ], JSON_UNESCAPED_UNICODE);

        } catch (Throwable $e) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * PUT /api/citas
     */
    public static function actualizar($input = null): void {
        try {
            if (!is_array($input)) {
                $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            }
            $citaId = (int)($input['id'] ?? $input['cita_id'] ?? $_GET['id'] ?? 0);

            if ($citaId <= 0) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "ID de cita requerido."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            CitaColaCheckInService::asegurarEsquemaCola($pdo);

            $colsDb = $pdo->query("SHOW COLUMNS FROM gm_citas")->fetchAll(PDO::FETCH_COLUMN);
            $sets   = [];
            $params = [':id' => $citaId];

            $nuevoEstado = trim((string)($input['estado_cita'] ?? $input['estado'] ?? $input['estatus'] ?? ''));
            if ($nuevoEstado !== '') {
                if (in_array('estado_cita', $colsDb, true)) {
                    $sets[] = "estado_cita = :estado_cita";
                    $params[':estado_cita'] = $nuevoEstado;
                }
                if (in_array('estado', $colsDb, true)) {
                    $sets[] = "estado = :estado";
                    $params[':estado'] = $nuevoEstado;
                }
            }

            if (!empty($input['fecha_cita'])) {
                $sets[] = "fecha_cita = :fecha_cita";
                $params[':fecha_cita'] = date('Y-m-d', strtotime((string)$input['fecha_cita']));
            }
            if (!empty($input['hora_cita'])) {
                $h = trim((string)$input['hora_cita']);
                if (strlen($h) === 5) $h .= ':00';
                $sets[] = "hora_cita = :hora_cita";
                $params[':hora_cita'] = $h;
            }
            if (isset($input['sede']) && in_array('sede', $colsDb, true)) {
                $sets[] = "sede = :sede";
                $params[':sede'] = trim((string)$input['sede']);
            }
            if (isset($input['notas']) && in_array('notas', $colsDb, true)) {
                $sets[] = "notas = :notas";
                $params[':notas'] = trim((string)$input['notas']);
            }

            if (!empty($sets)) {
                $stmt = $pdo->prepare("UPDATE gm_citas SET " . implode(', ', $sets) . " WHERE id = :id");
                $stmt->execute($params);
            }

            if ($nuevoEstado === 'en_consulta') {
                CitaColaCheckInService::registrarInicioTiempoAtencion($pdo, $citaId, 0, 0);
            } elseif ($nuevoEstado === 'completada') {
                CitaColaCheckInService::finalizarTiempoAtencion($pdo, $citaId);
            }

            echo json_encode([
                "status"  => "success",
                "mensaje" => "Cita actualizada correctamente."
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/citas/check-in-qr
     */
    public static function checkInQr($input = null): void {
        if (!is_array($input)) {
            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        }
        CitaColaCheckInService::checkInQr($input);
    }

    /**
     * GET /marcar-llegada
     */
    public static function renderizarCheckInWeb(): void {
        CitaColaCheckInService::renderizarCheckInWeb();
    }

    /**
     * POST /api/citas/iniciar-atencion
     */
    public static function iniciarAtencion($input = null): void {
        if (!is_array($input)) {
            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        }
        CitaColaCheckInService::iniciarAtencion($input);
    }

    private static function normalizarUrlAvatar(?string $raw): string {
        $val = trim((string)$raw);
        if ($val === '' || strtolower($val) === 'null') {
            return '';
        }

        if (preg_match('#^https?://#i', $val)) {
            return preg_replace('#^http://#i', 'https://', $val);
        }

        $host = $_SERVER['HTTP_HOST'] ?? 'api.ginevapp.com';
        $base = 'https://' . $host;

        if (strpos($val, '/api/medico/avatar/ver') !== false) {
            return $base . '/' . ltrim($val, '/');
        }

        $basename = basename($val);
        if ($basename !== '' && $basename !== '.' && $basename !== '..') {
            return $base . '/api/medico/avatar/ver?file=' . rawurlencode($basename);
        }

        return '';
    }

    private static function obtenerMetaMedico(PDO $pdo, array $idsCandidatos): array {
        $meta = [];
        $idsLimpios = array_values(array_unique(array_filter(array_map('intval', $idsCandidatos), static fn($v) => $v > 0)));
        if (empty($idsLimpios)) {
            return $meta;
        }

        try {
            $placeholders = implode(',', array_fill(0, count($idsLimpios), '?'));
            $stmt = $pdo->prepare("SELECT medico_id, meta_key, meta_value FROM gm_medico_meta WHERE medico_id IN ($placeholders)");
            $stmt->execute($idsLimpios);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $k = trim((string)($row['meta_key'] ?? ''));
                $v = $row['meta_value'];
                if ($k !== '' && $v !== null && trim((string)$v) !== '') {
                    $meta[$k] = $v;
                }
            }
        } catch (Exception $e) {}

        return $meta;
    }

    /**
     * GET /api/marketplace/medicos
     */
    public static function listarMarketplace(): void {
        try {
            $pdo = Database::conectar();

            $sql = "SELECT *
                    FROM gm_usuarios_extendidos
                    WHERE LOWER(TRIM(rol_medico)) IN ('medico', 'gm_medico')
                    ORDER BY id ASC";
            $medicos = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

            $stmtWpUser = null;
            try {
                $stmtWpUser = $pdo->prepare("SELECT ID, user_email, display_name FROM wp_users WHERE ID = :uid LIMIT 1");
            } catch (Exception $e) {}

            $resultado = [];
            $idsProcesados = [];

            foreach ($medicos as $med) {
                $rowId = (int)($med['id'] ?? 0);
                $uid   = (int)($med['user_id'] ?? 0);
                if ($uid <= 0) {
                    $uid = $rowId;
                }
                if ($uid <= 0 || isset($idsProcesados[$uid])) {
                    continue;
                }
                $idsProcesados[$uid] = true;

                $idsCandidatos = array_values(array_unique(array_filter([$uid, $rowId], static fn($v) => $v > 0)));
                $placeholdersIds = implode(',', array_fill(0, count($idsCandidatos), '?'));

                $meta = self::obtenerMetaMedico($pdo, $idsCandidatos);

                $nombre    = trim((string)($med['nombre'] ?? $meta['nombre'] ?? $meta['first_name'] ?? ''));
                $segNombre = trim((string)($med['segundo_nombre'] ?? $meta['segundo_nombre'] ?? ''));
                $apellido  = trim((string)($med['apellido'] ?? $meta['apellido'] ?? $meta['last_name'] ?? ''));
                $segApell  = trim((string)($med['segundo_apellido'] ?? $meta['segundo_apellido'] ?? ''));
                $email     = trim((string)($med['email'] ?? $meta['email'] ?? ''));

                if (($nombre === '' && $apellido === '') || $email === '') {
                    if ($stmtWpUser !== null) {
                        try {
                            $stmtWpUser->execute([':uid' => $uid]);
                            $wpRow = $stmtWpUser->fetch(PDO::FETCH_ASSOC);
                            if ($wpRow) {
                                if ($email === '') {
                                    $email = trim((string)($wpRow['user_email'] ?? ''));
                                }
                                if ($nombre === '' && $apellido === '') {
                                    $disp = trim((string)($wpRow['display_name'] ?? ''));
                                    if ($disp !== '') {
                                        $partesNom = preg_split('/\s+/', $disp, 2);
                                        $nombre   = $partesNom[0] ?? '';
                                        $apellido = $partesNom[1] ?? '';
                                    }
                                }
                            }
                        } catch (Exception $e) {}
                    }
                }

                $estadoColRaw = trim((string)($med['estado'] ?? ''));
                $esEstatusCuenta = in_array(strtolower($estadoColRaw), ['activo', 'inactivo', 'pendiente', 'suspendido', '1', '0'], true);

                $paisBase = trim((string)($meta['pais'] ?? $meta['pais_fiscal'] ?? $med['pais'] ?? 'Venezuela'));
                if ($paisBase === '' || strtolower($paisBase) === 'null') {
                    $paisBase = 'Venezuela';
                }

                $estadoBase = trim((string)($meta['estado'] ?? $meta['estado_ubicacion'] ?? $meta['estado_fiscal'] ?? (!$esEstatusCuenta ? $estadoColRaw : '')));
                if (strtolower($estadoBase) === 'null') {
                    $estadoBase = '';
                }

                $ciudadBase = trim((string)($meta['ciudad'] ?? $meta['ciudad_ubicacion'] ?? $med['ciudad'] ?? ''));
                if (strtolower($ciudadBase) === 'null') {
                    $ciudadBase = '';
                }
                if ($ciudadBase === '' && in_array(strtoupper($estadoBase), ['CARCAS', 'CARACAS', 'DISTRITO CAPITAL', 'DTO CAPITAL'], true)) {
                    $ciudadBase = 'Caracas';
                }

                $dirBase = trim((string)($meta['direccion_detalle'] ?? $meta['direccion'] ?? $meta['direccion_fiscal'] ?? $med['direccion_detalle'] ?? ''));
                if (strtolower($dirBase) === 'null') {
                    $dirBase = '';
                }

                $sedes = [];

                if (!empty($meta['sedes_multiples'])) {
                    $parsedMetaSedes = is_string($meta['sedes_multiples'])
                        ? json_decode($meta['sedes_multiples'], true)
                        : $meta['sedes_multiples'];

                    if (is_array($parsedMetaSedes)) {
                        foreach ($parsedMetaSedes as $idx => $sItem) {
                            if (is_array($sItem)) {
                                $sedes[] = [
                                    'id'        => (int)($sItem['id'] ?? ($idx + 1)),
                                    'nombre'    => trim((string)($sItem['nombre'] ?? $sItem['nombre_sede'] ?? ('Sede ' . ($idx + 1)))),
                                    'pais'      => trim((string)($sItem['pais'] ?? $paisBase)) ?: 'Venezuela',
                                    'estado'    => trim((string)($sItem['estado'] ?? $estadoBase)),
                                    'ciudad'    => trim((string)($sItem['ciudad'] ?? $sItem['ubicacion'] ?? $ciudadBase)),
                                    'direccion' => trim((string)($sItem['direccion'] ?? $sItem['direccion_detalle'] ?? $dirBase)),
                                    'lat'       => $sItem['lat'] ?? $sItem['latitud'] ?? null,
                                    'lng'       => $sItem['lng'] ?? $sItem['longitud'] ?? null,
                                ];
                            } elseif (is_string($sItem) && trim($sItem) !== '') {
                                $sedes[] = [
                                    'id'        => $idx + 1,
                                    'nombre'    => trim($sItem),
                                    'pais'      => $paisBase,
                                    'estado'    => $estadoBase,
                                    'ciudad'    => $ciudadBase,
                                    'direccion' => $dirBase,
                                    'lat'       => null,
                                    'lng'       => null,
                                ];
                            }
                        }
                    }
                }

                if (empty($sedes)) {
                    try {
                        $stmtSedes = $pdo->prepare("SELECT * FROM gm_sedes WHERE medico_id IN ($placeholdersIds)");
                        $stmtSedes->execute($idsCandidatos);
                        $rowsSedes = $stmtSedes->fetchAll(PDO::FETCH_ASSOC);
                        foreach ($rowsSedes as $rs) {
                            $sedes[] = [
                                'id'        => (int)($rs['id'] ?? 0),
                                'nombre'    => trim((string)($rs['nombre'] ?? $rs['nombre_sede'] ?? 'Sede')),
                                'pais'      => trim((string)($rs['pais'] ?? $paisBase)) ?: 'Venezuela',
                                'estado'    => trim((string)($rs['estado'] ?? $estadoBase)),
                                'ciudad'    => trim((string)($rs['ciudad'] ?? $ciudadBase)),
                                'direccion' => trim((string)($rs['direccion'] ?? $rs['direccion_detalle'] ?? $dirBase)),
                                'lat'       => $rs['lat'] ?? $rs['latitud'] ?? null,
                                'lng'       => $rs['lng'] ?? $rs['longitud'] ?? null,
                            ];
                        }
                    } catch (Exception $e) {}
                }

                if (empty($sedes)) {
                    foreach ($idsCandidatos as $cid) {
                        try {
                            $stmtCfg = $pdo->prepare("SELECT valor FROM gm_configuracion WHERE clave = :k LIMIT 1");
                            $stmtCfg->execute([':k' => 'sedes_medico_' . $cid]);
                            $jsonSedes = $stmtCfg->fetchColumn();
                            if ($jsonSedes) {
                                $parsed = json_decode((string)$jsonSedes, true);
                                if (is_array($parsed)) {
                                    foreach ($parsed as $idx => $sItem) {
                                        if (is_array($sItem)) {
                                            $sedes[] = [
                                                'id'        => $idx + 1,
                                                'nombre'    => trim((string)($sItem['nombre'] ?? 'Sede ' . ($idx + 1))),
                                                'pais'      => trim((string)($sItem['pais'] ?? $paisBase)) ?: 'Venezuela',
                                                'estado'    => trim((string)($sItem['estado'] ?? $estadoBase)),
                                                'ciudad'    => trim((string)($sItem['ciudad'] ?? $ciudadBase)),
                                                'direccion' => trim((string)($sItem['direccion'] ?? $dirBase)),
                                                'lat'       => $sItem['lat'] ?? $sItem['latitud'] ?? null,
                                                'lng'       => $sItem['lng'] ?? $sItem['longitud'] ?? null,
                                            ];
                                        }
                                    }
                                    if (!empty($sedes)) break;
                                }
                            }
                        } catch (Exception $e) {}
                    }
                }

                $calendarioId = 0;
                try {
                    $stmtCal = $pdo->prepare("SELECT id, nombre_calendario, dias_config FROM gm_calendarios WHERE medico_id IN ($placeholdersIds) ORDER BY id ASC");
                    $stmtCal->execute($idsCandidatos);
                    $cals = $stmtCal->fetchAll(PDO::FETCH_ASSOC);
                    if (!empty($cals)) {
                        $calendarioId = (int)$cals[0]['id'];
                        if (empty($sedes)) {
                            $nombresVistos = [];
                            foreach ($cals as $calRow) {
                                $diasCfg = json_decode((string)($calRow['dias_config'] ?? ''), true);
                                if (is_array($diasCfg)) {
                                    foreach ($diasCfg as $dInfo) {
                                        if (is_array($dInfo) && !empty($dInfo['sede'])) {
                                            $nomSede = trim((string)$dInfo['sede']);
                                            if ($nomSede !== '' && !in_array($nomSede, $nombresVistos, true)) {
                                                $nombresVistos[] = $nomSede;
                                                $sedes[] = [
                                                    'id'        => count($sedes) + 1,
                                                    'nombre'    => $nomSede,
                                                    'pais'      => $paisBase,
                                                    'estado'    => $estadoBase,
                                                    'ciudad'    => $ciudadBase,
                                                    'direccion' => $dirBase,
                                                    'lat'       => null,
                                                    'lng'       => null,
                                                ];
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                } catch (Exception $e) {}

                if (empty($sedes)) {
                    $sedes[] = [
                        'id'        => 0,
                        'nombre'    => 'Consultorio Principal',
                        'pais'      => $paisBase,
                        'estado'    => $estadoBase,
                        'ciudad'    => $ciudadBase,
                        'direccion' => $dirBase,
                        'lat'       => $meta['lat'] ?? $meta['latitud'] ?? $med['lat'] ?? null,
                        'lng'       => $meta['lng'] ?? $meta['longitud'] ?? $med['lng'] ?? null,
                    ];
                }

                $stmtServ = $pdo->prepare("
                    SELECT *
                    FROM gm_servicios
                    WHERE medico_id IN ($placeholdersIds)
                      AND (estado IS NULL OR TRIM(LOWER(estado)) != 'inactivo')
                    ORDER BY CASE WHEN LOWER(TRIM(tipo)) = 'combo' THEN 0 ELSE 1 END, nombre_servicio ASC
                ");
                $stmtServ->execute($idsCandidatos);
                $servicios = $stmtServ->fetchAll(PDO::FETCH_ASSOC);

                $avatarRaw = trim((string)(
                    $meta['avatar_url']
                    ?? $meta['avatar']
                    ?? $med['avatar_url']
                    ?? $med['avatar']
                    ?? ''
                ));
                if ($avatarRaw === '') {
                    foreach ($idsCandidatos as $cid) {
                        try {
                            $stmtMeta = $pdo->prepare("SELECT valor FROM gm_configuracion WHERE clave = :k LIMIT 1");
                            $stmtMeta->execute([':k' => 'avatar_medico_' . $cid]);
                            $avatarRaw = trim((string)($stmtMeta->fetchColumn() ?: ''));
                            if ($avatarRaw !== '') break;
                        } catch (Exception $e) {}
                    }
                }
                $avatarUrl = self::normalizarUrlAvatar($avatarRaw);

                $redesRaw = $meta['redes_sociales'] ?? $med['redes_sociales'] ?? '';
                $redesDecoded = is_string($redesRaw) ? json_decode($redesRaw, true) : $redesRaw;

                $especialidad = trim((string)($meta['especialidad'] ?? $med['especialidad'] ?? $med['ocupacion'] ?? ''));
                if ($especialidad === '' || strtolower($especialidad) === 'null') {
                    $especialidad = 'Especialista Médico';
                }

                $resultado[] = [
                    'id'                => $rowId,
                    'user_id'           => $uid,
                    'medico_id'         => $uid,
                    'calendario_id'     => $calendarioId,
                    'nombre'            => $nombre,
                    'segundo_nombre'    => $segNombre,
                    'apellido'          => $apellido,
                    'segundo_apellido'  => $segApell,
                    'sexo'              => trim((string)($meta['sexo'] ?? $med['sexo'] ?? '')),
                    'especialidad'      => $especialidad,
                    'universidad'       => trim((string)($meta['universidad'] ?? $med['universidad'] ?? '')),
                    'tagline'           => trim((string)($meta['tagline'] ?? $meta['bio'] ?? $med['tagline'] ?? '')),
                    'bio'               => trim((string)($meta['bio'] ?? $meta['tagline'] ?? $med['tagline'] ?? '')),
                    'mpps'              => trim((string)($meta['mpps'] ?? $med['mpps'] ?? '')),
                    'cmm'               => trim((string)($meta['cmm'] ?? $med['cmm'] ?? '')),
                    'redes_sociales'    => is_array($redesDecoded) ? $redesDecoded : [],
                    'whatsapp'          => trim((string)($meta['whatsapp'] ?? $med['whatsapp'] ?? '')),
                    'email'             => $email,
                    'pais'              => $paisBase,
                    'estado'            => $estadoBase,
                    'ciudad'            => $ciudadBase,
                    'direccion_detalle' => $dirBase,
                    'avatar_url'        => $avatarUrl,
                    'sedes'             => $sedes,
                    'servicios'         => $servicios,
                ];
            }

            usort($resultado, static function (array $a, array $b): int {
                $na = trim(($a['nombre'] ?? '') . ' ' . ($a['apellido'] ?? ''));
                $nb = trim(($b['nombre'] ?? '') . ' ' . ($b['apellido'] ?? ''));
                return strcasecmp($na, $nb);
            });

            echo json_encode([
                "status"  => "success",
                "total"   => count($resultado),
                "medicos" => $resultado
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }
}