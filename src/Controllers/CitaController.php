<?php
namespace App\Controllers;

use App\Config\Database;
use PDO;
use Exception;
use Throwable;

class CitaController {

    /**
     * Asegura que existan las columnas y tablas necesarias para cola, check-in QR,
     * control de tiempos, financiamiento, cuentas por cobrar y finanzas.
     */
    private static function asegurarEsquemaCola(PDO $pdo): void {
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM gm_citas")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('tipo_cita', $cols, true)) {
                $pdo->exec("ALTER TABLE gm_citas ADD COLUMN tipo_cita VARCHAR(50) DEFAULT 'Hora Programada'");
            }
            if (!in_array('numero_llegada', $cols, true)) {
                $pdo->exec("ALTER TABLE gm_citas ADD COLUMN numero_llegada INT DEFAULT 0");
            }
            if (!in_array('es_financiado', $cols, true)) {
                $pdo->exec("ALTER TABLE gm_citas ADD COLUMN es_financiado TINYINT(1) NOT NULL DEFAULT 0");
            }
            if (!in_array('monto_contado_usd', $cols, true)) {
                $pdo->exec("ALTER TABLE gm_citas ADD COLUMN monto_contado_usd DECIMAL(12,2) NOT NULL DEFAULT 0.00");
            }
            if (!in_array('monto_financiado_usd', $cols, true)) {
                $pdo->exec("ALTER TABLE gm_citas ADD COLUMN monto_financiado_usd DECIMAL(12,2) NOT NULL DEFAULT 0.00");
            }
            if (!in_array('cuotas_semanales', $cols, true)) {
                $pdo->exec("ALTER TABLE gm_citas ADD COLUMN cuotas_semanales INT NOT NULL DEFAULT 0");
            }
        } catch (Exception $e) {}

        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS gm_tiempo_atencion (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    cita_id INT NOT NULL,
                    medico_id INT NOT NULL,
                    paciente_id INT NOT NULL DEFAULT 0,
                    dia DATE NOT NULL,
                    tiempo INT NOT NULL DEFAULT 0,
                    estado VARCHAR(30) NOT NULL DEFAULT 'en_proceso',
                    inicio DATETIME NOT NULL,
                    fin DATETIME NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        } catch (Exception $e) {}

        if (class_exists(FinanzaServicioController::class)) {
            FinanzaServicioController::asegurarEsquemaFinanciamientoYCobros($pdo);
        }

        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS gm_finanzas (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    medico_id INT NOT NULL,
                    paciente_id INT NOT NULL DEFAULT 0,
                    cita_id INT NULL,
                    historia_id INT NULL,
                    fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    concepto VARCHAR(500) NOT NULL DEFAULT '',
                    debe DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    haber DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    saldo DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    debe_bs DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                    haber_bs DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                    saldo_bs DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                    tasa_bcv DECIMAL(12,4) NOT NULL DEFAULT 1.0000,
                    facturado TINYINT(1) NOT NULL DEFAULT 0,
                    INDEX idx_fin_medico_pac (medico_id, paciente_id),
                    INDEX idx_fin_fecha (fecha)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        } catch (Exception $e) {}
    }

    private static function obtenerTasaBcvActual(PDO $pdo): float {
        try {
            $stmt = $pdo->query("SELECT tasa_usd FROM gm_tasa_bcv ORDER BY id DESC LIMIT 1");
            $val = $stmt ? $stmt->fetchColumn() : null;
            $tasa = (float)$val;
            return $tasa > 0 ? $tasa : 1.0000;
        } catch (Exception $e) {
            return 1.0000;
        }
    }

    private static function obtenerPaletaTema(PDO $pdo): array {
        $paleta = [
            'theme_primary'        => '#C2186B',
            'theme_primary_dark'   => '#4A0E2E',
            'theme_secondary'      => '#F45D5D',
            'theme_background'     => '#FDF6F8',
            'theme_surface'        => '#FFFFFF',
            'theme_text_primary'   => '#2D1422',
            'theme_text_secondary' => '#7A5C6B',
        ];

        try {
            $stmt = $pdo->query("SELECT `clave`, `valor` FROM `gm_configuracion` WHERE `clave` LIKE 'theme_%'");
            if ($stmt) {
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $clave = trim((string)($row['clave'] ?? ''));
                    $valor = trim((string)($row['valor'] ?? ''));
                    if ($clave !== '' && preg_match('/^#[0-9A-Fa-f]{6}$/', $valor)) {
                        $paleta[$clave] = $valor;
                    }
                }
            }
        } catch (Exception $e) {}

        return $paleta;
    }

    private static function obtenerPromedioAtencionMinutos(PDO $pdo, int $medicoId): float {
        $promedioMin = 15.0;
        if ($medicoId <= 0) {
            return $promedioMin;
        }

        try {
            $promStmt = $pdo->prepare("
                SELECT AVG(tiempo) / 60 
                FROM gm_tiempo_atencion 
                WHERE medico_id = :med 
                  AND estado = 'completado' 
                  AND tiempo > 0
            ");
            $promStmt->execute([':med' => $medicoId]);
            $valProm = (float)$promStmt->fetchColumn();
            if ($valProm > 0) {
                $promedioMin = $valProm;
            }
        } catch (Exception $e) {}

        return $promedioMin;
    }

    private static function calcularTiempoRestanteConsultaActualMin(PDO $pdo, int $medicoId, string $fechaCita, float $promedioMin): float {
        if ($medicoId <= 0) {
            return $promedioMin;
        }

        try {
            $stmt = $pdo->prepare("
                SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, t.inicio, NOW())) AS transcurrido_seg
                FROM gm_citas c
                LEFT JOIN gm_tiempo_atencion t 
                       ON t.cita_id = c.id 
                      AND t.estado = 'en_proceso'
                WHERE c.medico_id = :med
                  AND c.fecha_cita = :fecha
                  AND c.estado_cita COLLATE utf8mb4_unicode_ci = 'en_consulta'
                ORDER BY t.id DESC, c.id ASC
                LIMIT 1
            ");
            $stmt->execute([
                ':med'   => $medicoId,
                ':fecha' => $fechaCita
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row && $row['transcurrido_seg'] !== null) {
                $transcurridoMin = ((float)$row['transcurrido_seg']) / 60.0;
                return max(1.0, $promedioMin - $transcurridoMin);
            }
        } catch (Exception $e) {}

        return $promedioMin;
    }

    private static function detectarModalidadDia(?string $diasConfigJson, string $fechaCita): string {
        if (!$diasConfigJson) {
            return 'Hora Programada';
        }
        $cfg = json_decode($diasConfigJson, true);
        if (!is_array($cfg)) {
            return 'Hora Programada';
        }

        $ts = strtotime($fechaCita);
        if ($ts === false) {
            return 'Hora Programada';
        }

        $diasEn = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
        $diasEs = ['domingo', 'lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado'];
        $idx = (int)date('w', $ts);

        $diaData = $cfg[$diasEn[$idx]] ?? $cfg[$diasEs[$idx]] ?? null;
        if (is_array($diaData)) {
            $mod = strtolower(trim((string)($diaData['modalidad'] ?? $diaData['tipo'] ?? $diaData['tipo_atencion'] ?? '')));
            if (strpos($mod, 'orden') !== false || strpos($mod, 'llegada') !== false) {
                return 'Orden de Llegada';
            }
        }

        return 'Hora Programada';
    }

    private static function resolverServiciosCita(PDO $pdo, int $medicoId, string $procedimiento, $serviciosInput = null, $serviciosIdsInput = null): array {
        $itemsNombres = [];

        if (is_string($serviciosInput) && trim($serviciosInput) !== '') {
            $decoded = json_decode($serviciosInput, true);
            if (is_array($decoded)) {
                $serviciosInput = $decoded;
            }
        }

        if (is_array($serviciosInput) && !empty($serviciosInput)) {
            foreach ($serviciosInput as $srv) {
                if (is_string($srv) && trim($srv) !== '') {
                    $itemsNombres[] = trim($srv);
                } elseif (is_array($srv)) {
                    $nom = trim((string)($srv['nombre_servicio'] ?? $srv['nombre'] ?? $srv['titulo'] ?? ''));
                    if ($nom !== '') {
                        $itemsNombres[] = $nom;
                    }
                }
            }
        }

        if (empty($itemsNombres) && is_array($serviciosIdsInput) && !empty($serviciosIdsInput) && $medicoId > 0) {
            $idsLimpios = [];
            foreach ($serviciosIdsInput as $sid) {
                $idInt = (int)$sid;
                if ($idInt > 0) {
                    $idsLimpios[] = $idInt;
                }
            }
            if (!empty($idsLimpios)) {
                $placeholders = implode(',', array_fill(0, count($idsLimpios), '?'));
                $stmtIds = $pdo->prepare("SELECT nombre_servicio FROM gm_servicios WHERE medico_id = ? AND id IN ($placeholders)");
                $stmtIds->execute(array_merge([$medicoId], $idsLimpios));
                foreach ($stmtIds->fetchAll(PDO::FETCH_COLUMN) as $nomSrv) {
                    if (trim((string)$nomSrv) !== '') {
                        $itemsNombres[] = trim((string)$nomSrv);
                    }
                }
            }
        }

        if (empty($itemsNombres) && trim($procedimiento) !== '') {
            $partes = preg_split('/\s*(?:,|\+|\||;)\s*/', trim($procedimiento)) ?: [];
            foreach ($partes as $p) {
                $p = trim($p);
                if ($p !== '') {
                    $itemsNombres[] = $p;
                }
            }
        }

        if (empty($itemsNombres) || $medicoId <= 0) {
            return ['servicios' => [], 'total' => 0.00];
        }

        $stmt = $pdo->prepare("
            SELECT id, nombre_servicio, precio 
            FROM gm_servicios 
            WHERE medico_id = :med 
              AND TRIM(LOWER(nombre_servicio)) = TRIM(LOWER(:nombre)) 
            LIMIT 1
        ");

        $detalle = [];
        $total   = 0.00;

        foreach ($itemsNombres as $rawItem) {
            $precioInline = null;
            if (preg_match('/\(\$\s*([0-9]+(?:[.,][0-9]+)?)\)\s*$/', $rawItem, $m)) {
                $precioInline = (float)str_replace(',', '.', $m[1]);
            }
            $nombreLimpio = trim((string)preg_replace('/\s*\(\$\s*[0-9.,]+\)\s*$/', '', $rawItem));
            if ($nombreLimpio === '') {
                continue;
            }

            $stmt->execute([
                ':med'    => $medicoId,
                ':nombre' => $nombreLimpio
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row) {
                $precio = (float)$row['precio'];
                $total += $precio;
                $detalle[] = [
                    'id'              => (int)$row['id'],
                    'nombre_servicio' => $row['nombre_servicio'],
                    'nombre'          => $row['nombre_servicio'],
                    'precio'          => number_format($precio, 2, '.', ''),
                    'precio_usd'      => number_format($precio, 2, '.', ''),
                ];
            } elseif ($precioInline !== null && $precioInline > 0) {
                $total += $precioInline;
                $detalle[] = [
                    'id'              => 0,
                    'nombre_servicio' => $nombreLimpio,
                    'nombre'          => $nombreLimpio,
                    'precio'          => number_format($precioInline, 2, '.', ''),
                    'precio_usd'      => number_format($precioInline, 2, '.', ''),
                ];
            }
        }

        return [
            'servicios' => $detalle,
            'total'     => round($total, 2),
        ];
    }

    private static function calcularMontoServicios(PDO $pdo, int $medicoId, string $procedimiento, $serviciosInput = null): float {
        $res = self::resolverServiciosCita($pdo, $medicoId, $procedimiento, $serviciosInput);
        return (float)$res['total'];
    }

    private static function formatearDuracionSegundos(int $segundos): string {
        $seg = max(0, $segundos);
        $horas = str_pad((string)intdiv($seg, 3600), 2, '0', STR_PAD_LEFT);
        $minutos = str_pad((string)intdiv($seg % 3600, 60), 2, '0', STR_PAD_LEFT);
        $restante = str_pad((string)($seg % 60), 2, '0', STR_PAD_LEFT);
        return "{$horas}:{$minutos}:{$restante}";
    }

    /**
     * Normaliza y valida los ítems de financiamiento enviados al agendar una cita.
     */
    private static function resolverFinanciamientoCita(PDO $pdo, int $medicoId, array $input, array $serviciosResueltos, float $totalCitaUsd): array {
        $itemsFinanciados = [];
        $montoFinanciado  = 0.00;
        $montoContado     = 0.00;
        $maxCuotas        = 0;

        $detalleFinInput = $input['detalle_financiamiento'] ?? $input['items_financiamiento'] ?? null;
        if (is_string($detalleFinInput) && trim($detalleFinInput) !== '') {
            $decoded = json_decode($detalleFinInput, true);
            if (is_array($decoded)) {
                $detalleFinInput = $decoded;
            }
        }

        if (is_array($detalleFinInput) && !empty($detalleFinInput)) {
            foreach ($detalleFinInput as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $nombre = trim((string)($item['nombre_servicio'] ?? $item['nombre'] ?? 'Servicio'));
                $precio = round((float)($item['total_usd'] ?? $item['precio'] ?? $item['precio_usd'] ?? 0.0), 2);
                $esFin  = !empty($item['financiado']) || strtolower((string)($item['modalidad_pago'] ?? '')) === 'financiado';
                $cuotas = max(0, (int)($item['cuotas'] ?? $item['cuotas_semanales'] ?? $item['cantidad_cuotas'] ?? 0));

                if ($esFin && $precio > 0) {
                    $cuotasEfectivas = $cuotas > 0 ? $cuotas : 1;
                    if ($cuotasEfectivas > $maxCuotas) {
                        $maxCuotas = $cuotasEfectivas;
                    }
                    $montoCuota = round($precio / $cuotasEfectivas, 2);
                    $montoFinanciado = round($montoFinanciado + $precio, 2);
                    $itemsFinanciados[] = [
                        'servicio_id'      => !empty($item['servicio_id']) ? (int)$item['servicio_id'] : (!empty($item['id']) ? (int)$item['id'] : null),
                        'nombre_servicio'  => $nombre,
                        'precio_usd'       => $precio,
                        'cuotas_semanales' => $cuotasEfectivas,
                        'monto_cuota_usd'  => $montoCuota,
                    ];
                } elseif ($precio > 0) {
                    $montoContado = round($montoContado + $precio, 2);
                }
            }
        } elseif (!empty($input['es_financiado']) || (isset($input['monto_financiado_usd']) && (float)$input['monto_financiado_usd'] > 0)) {
            $cuotasInput = max(1, (int)($input['cuotas_semanales'] ?? $input['cantidad_cuotas'] ?? 1));
            $maxCuotas = $cuotasInput;
            $montoFinInput = isset($input['monto_financiado_usd']) ? (float)$input['monto_financiado_usd'] : 0.0;
            $montoFinanciado = round($montoFinInput > 0 ? $montoFinInput : ($totalCitaUsd > 0 ? $totalCitaUsd : 0.00), 2);
            $montoContado = round(max(0.0, $totalCitaUsd - $montoFinanciado), 2);
            if ($montoFinanciado > 0) {
                $itemsFinanciados[] = [
                    'servicio_id'      => !empty($serviciosResueltos['servicios'][0]['id']) ? (int)$serviciosResueltos['servicios'][0]['id'] : null,
                    'nombre_servicio'  => trim((string)($input['procedimiento'] ?? 'Servicio Financiado')),
                    'precio_usd'       => $montoFinanciado,
                    'cuotas_semanales' => $cuotasInput,
                    'monto_cuota_usd'  => round($montoFinanciado / $cuotasInput, 2),
                ];
            }
        } else {
            $montoContado = round($totalCitaUsd, 2);
        }

        if ($montoContado === 0.00 && $montoFinanciado === 0.00 && $totalCitaUsd > 0) {
            $montoContado = round($totalCitaUsd, 2);
        }

        return [
            'monto_contado_usd'    => round($montoContado, 2),
            'monto_financiado_usd' => round($montoFinanciado, 2),
            'cuotas_semanales'     => $maxCuotas,
            'items_financiados'    => $itemsFinanciados,
        ];
    }

    private static function citaTieneFinanciamiento(PDO $pdo, array $citaRow): bool {
        if ((int)($citaRow['es_financiado'] ?? 0) === 1) {
            return true;
        }
        if ((float)($citaRow['monto_financiado_usd'] ?? 0) > 0.009) {
            return true;
        }
        if ((int)($citaRow['cuotas_semanales'] ?? 0) > 0) {
            return true;
        }
        $cid = (int)($citaRow['id'] ?? 0);
        if ($cid > 0) {
            try {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM gm_cuentas_por_cobrar WHERE cita_id = :cid");
                $stmt->execute([':cid' => $cid]);
                if ((int)$stmt->fetchColumn() > 0) {
                    return true;
                }
            } catch (Exception $_) {}
        }
        return false;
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

                $resServicios = self::resolverServiciosCita(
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
                    $cachePromedios[$medId] = self::obtenerPromedioAtencionMinutos($pdo, $medId);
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
                            $cacheRestanteConsulta[$cacheKey] = self::calcularTiempoRestanteConsultaActualMin(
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
                $cita['duracion_formateada']   = self::formatearDuracionSegundos($duracionSegundos);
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
     * Reglas de financiamiento unificadas con BioLink:
     *  - Cuota #1: se paga el mismo día que se agenda la cita.
     *  - Cuotas intermedias: cada semana desde la creación.
     *  - Última cuota: se paga el día de asistencia a la consulta ($fechaCitaNorm).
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

            // Detectar modalidad (Orden de Llegada vs Hora Programada) desde tipo_cita, modalidad o configuración del calendario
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
                $tipoCitaDetectado = self::detectarModalidadDia($cal['dias_config'] ?? null, $fechaCitaNorm);
            }

            $esOrdenLlegada  = (stripos($tipoCitaDetectado, 'orden') !== false);
            $horaNormalizada = strlen($input['hora_cita']) === 5 ? $input['hora_cita'] . ':00' : $input['hora_cita'];

            $estadoInicial = $input['estado_cita'] ?? ($cal['default_status'] ?: 'reservada');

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

            $serviciosResueltos = self::resolverServiciosCita(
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

            $finData = self::resolverFinanciamientoCita($pdo, $medicoId, $input, $serviciosResueltos, $totalUsd);
            $cuotasSemanales = (int)$finData['cuotas_semanales'];
            $montoFinanciado = (float)$finData['monto_financiado_usd'];
            $montoContado    = (float)$finData['monto_contado_usd'];
            $esFinanciadoFlag = ($montoFinanciado > 0) ? 1 : 0;

            // Cuota 1 = hoy (día 0), intermedias cada semana, y la última (N) el día de la consulta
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
            $cxcIds = [];
            $finanzaId = null;
            $primeraCuotaUsd = 0.00;

            if ($montoFinanciado > 0 && $cuotasSemanales > 0) {
                $fechaCredito = !empty($input['fecha_credito'])
                    ? date('Y-m-d', strtotime((string)$input['fecha_credito']))
                    : date('Y-m-d');
                $tasaBcv = self::obtenerTasaBcvActual($pdo);

                $planes = !empty($finData['items_financiados'])
                    ? $finData['items_financiados']
                    : [[
                        'servicio_id'      => null,
                        'nombre_servicio'  => $procedimiento,
                        'precio_usd'       => $montoFinanciado,
                        'cuotas_semanales' => $cuotasSemanales,
                    ]];

                foreach ($planes as $plan) {
                    $numCuotasPlan  = max(1, (int)$plan['cuotas_semanales']);
                    $montoPlanUsd   = (float)$plan['precio_usd'];
                    $nomSrvPlan     = (string)$plan['nombre_servicio'];
                    $cuota1PlanUsd  = round($montoPlanUsd / $numCuotasPlan, 2);
                    $primeraCuotaUsd = round($primeraCuotaUsd + $cuota1PlanUsd, 2);

                    $descCxc = "{$nomSrvPlan} ({$numCuotasPlan} cuotas) — Cita #{$citaId}";

                    if (class_exists(CuentasPorCobrarController::class)) {
                        $cxcIdItem = CuentasPorCobrarController::crearCuentaPorCobrarConCuotas($pdo, [
                            'titular_id'        => $medicoId,
                            'deudor_id'         => $pacienteId,
                            'cita_id'           => $citaId,
                            'servicio_id'       => $plan['servicio_id'] ?? null,
                            'origen'            => 'portal',
                            'descripcion'       => $descCxc,
                            'fecha_credito'     => $fechaCredito,
                            'fecha_cita'        => $fechaCitaNorm,
                            'cantidad_cuotas'   => $numCuotasPlan,
                            'frecuencia_cuotas' => 'semanal',
                            'debe_usd'          => $montoPlanUsd,
                            'haber_usd'         => 0.00,
                        ]);
                        if ($cxcIdItem > 0) {
                            $cxcIds[] = $cxcIdItem;
                        }
                    }

                    // Asentar 1ra cuota en el 'debe' de gm_finanzas
                    $debeBs = round($cuota1PlanUsd * $tasaBcv, 2);
                    $saldoPrevStmt = $pdo->prepare("
                        SELECT COALESCE(saldo, 0) AS saldo_usd, COALESCE(saldo_bs, 0) AS saldo_bs
                        FROM gm_finanzas
                        WHERE medico_id = :med
                        ORDER BY id DESC
                        LIMIT 1
                    ");
                    $saldoPrevStmt->execute([':med' => $medicoId]);
                    $prevRow = $saldoPrevStmt->fetch(PDO::FETCH_ASSOC);
                    $saldoPrevUsd = (float)($prevRow['saldo_usd'] ?? 0);
                    $saldoPrevBs  = (float)($prevRow['saldo_bs'] ?? 0);

                    $nuevoSaldoUsd = round($saldoPrevUsd + $cuota1PlanUsd, 2);
                    $nuevoSaldoBs  = round($saldoPrevBs + $debeBs, 2);

                    $conceptoCuota = "1ra cuota semanal (1/{$numCuotasPlan}) financiamiento Portal - {$nomSrvPlan} (Cita #{$citaId})";

                    $insFin = $pdo->prepare("
                        INSERT INTO gm_finanzas
                            (medico_id, paciente_id, cita_id, fecha, concepto, debe, haber, saldo, debe_bs, haber_bs, saldo_bs, tasa_bcv, facturado)
                        VALUES
                            (:med, :pac, :cid, NOW(), :concepto, :debe, 0.00, :saldo, :debe_bs, 0.00, :saldo_bs, :tasa, 0)
                    ");
                    $insFin->execute([
                        ':med'      => $medicoId,
                        ':pac'      => $pacienteId,
                        ':cid'      => $citaId,
                        ':concepto' => $conceptoCuota,
                        ':debe'     => $cuota1PlanUsd,
                        ':saldo'    => $nuevoSaldoUsd,
                        ':debe_bs'  => $debeBs,
                        ':saldo_bs' => $nuevoSaldoBs,
                        ':tasa'     => $tasaBcv,
                    ]);
                    $finanzaId = (int)$pdo->lastInsertId();
                }
            }

            if ($pdo->inTransaction()) {
                $pdo->commit();
            }

            $cuotasGeneradas = [];
            if (!empty($cxcIds)) {
                try {
                    $phCxc = implode(',', array_fill(0, count($cxcIds), '?'));
                    $stmtCuotas = $pdo->prepare("
                        SELECT numero_cuota, total_cuotas, fecha_vencimiento, monto_usd, estado
                        FROM gm_cuentas_por_cobrar_cuotas
                        WHERE cuenta_id IN ($phCxc)
                        ORDER BY numero_cuota ASC
                    ");
                    $stmtCuotas->execute($cxcIds);
                    $cuotasGeneradas = $stmtCuotas->fetchAll(PDO::FETCH_ASSOC) ?: [];
                } catch (Throwable $_) {}
            }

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
     * Las citas con financiamiento NO pueden ser canceladas por el paciente (no admite reembolso);
     * solo puede reprogramar la fecha de la cita, lo cual actualiza el vencimiento de la última cuota.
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

            $esFinanciada = self::citaTieneFinanciamiento($pdo, $citaActual);

            $campos = [];
            $params = [':id' => $citaId];
            $nuevoEstado = '';

            if (!empty($input['estado_cita'])) {
                $nuevoEstado = trim((string)$input['estado_cita']);
                $estadoLowerCheck = strtolower($nuevoEstado);

                // Bloquear cancelación en citas financiadas (no admite reembolso)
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

                // Si es financiada, validar que la nueva fecha no sea anterior al vencimiento de las cuotas previas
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
                        : self::calcularMontoServicios($pdo, $medId, $procNuevo, $input['servicios'] ?? null);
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

            // Si se modificó la fecha de una cita financiada, actualizar la fecha de la última cuota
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
        self::asegurarEsquemaCola($pdo);
        if ($citaId <= 0) {
            return;
        }

        if ($medicoId <= 0 || $pacienteId <= 0) {
            $stmtC = $pdo->prepare("SELECT medico_id, paciente_id FROM gm_citas WHERE id = :cid LIMIT 1");
            $stmtC->execute([':cid' => $citaId]);
            $rowC = $stmtC->fetch(PDO::FETCH_ASSOC);
            if ($rowC) {
                if ($medicoId <= 0) $medicoId = (int)$rowC['medico_id'];
                if ($pacienteId <= 0) $pacienteId = (int)$rowC['paciente_id'];
            }
        }

        $check = $pdo->prepare("SELECT id FROM gm_tiempo_atencion WHERE cita_id = :cid AND estado = 'en_proceso' LIMIT 1");
        $check->execute([':cid' => $citaId]);
        if (!$check->fetchColumn()) {
            $ins = $pdo->prepare("
                INSERT INTO gm_tiempo_atencion (cita_id, medico_id, paciente_id, dia, tiempo, estado, inicio)
                VALUES (:cid, :med, :pac, CURDATE(), 0, 'en_proceso', NOW())
            ");
            $ins->execute([
                ':cid' => $citaId,
                ':med' => $medicoId,
                ':pac' => $pacienteId
            ]);
        }
    }

    public static function finalizarTiempoAtencion(PDO $pdo, int $citaId): void {
        self::asegurarEsquemaCola($pdo);
        if ($citaId <= 0) {
            return;
        }

        $stmt = $pdo->prepare("
            SELECT id FROM gm_tiempo_atencion 
            WHERE cita_id = :cid AND estado = 'en_proceso' 
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([':cid' => $citaId]);
        $tiempoId = (int)$stmt->fetchColumn();

        if ($tiempoId > 0) {
            $upd = $pdo->prepare("
                UPDATE gm_tiempo_atencion 
                SET fin = NOW(),
                    tiempo = GREATEST(1, TIMESTAMPDIFF(SECOND, inicio, NOW())),
                    estado = 'completado'
                WHERE id = :id
            ");
            $upd->execute([':id' => $tiempoId]);
        }
    }

    private static function ejecutarCheckIn(PDO $pdo, int $medicoId, int $pacienteId = 0, string $cedula = ''): array {
        self::asegurarEsquemaCola($pdo);
        $hoy = date('Y-m-d');

        if ($pacienteId <= 0 && trim($cedula) !== '') {
            $cedLimpia = preg_replace('/[^0-9]/', '', $cedula);
            $pacStmt = $pdo->prepare("
                SELECT user_id 
                FROM gm_usuarios_extendidos 
                WHERE REPLACE(REPLACE(REPLACE(cedula, '.', ''), '-', ''), ' ', '') LIKE :ced 
                LIMIT 1
            ");
            $pacStmt->execute([':ced' => '%' . $cedLimpia]);
            $pacienteId = (int)$pacStmt->fetchColumn();
        }

        if ($pacienteId <= 0) {
            return [
                'http'    => 404,
                'status'  => 'error',
                'mensaje' => 'No se encontró ningún paciente registrado con esos datos.'
            ];
        }

        $stmt = $pdo->prepare("
            SELECT c.*, CONCAT(p.nombre, ' ', p.apellido) AS paciente_nombre
            FROM gm_citas c
            LEFT JOIN gm_usuarios_extendidos p ON c.paciente_id = p.user_id
            WHERE c.medico_id = :med 
              AND c.paciente_id = :pac 
              AND c.fecha_cita = :hoy 
              AND c.estado_cita COLLATE utf8mb4_unicode_ci IN ('reservada', 'confirmada', 'en_espera', 'en_consulta')
            ORDER BY c.hora_cita ASC 
            LIMIT 1
        ");
        $stmt->execute([':med' => $medicoId, ':pac' => $pacienteId, ':hoy' => $hoy]);
        $cita = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$cita) {
            return [
                'http'    => 404,
                'status'  => 'error',
                'mensaje' => 'No tiene ninguna cita programada para el día de hoy con este médico.'
            ];
        }

        if ($cita['estado_cita'] === 'en_espera' && (int)$cita['numero_llegada'] > 0) {
            $turnoAsignado = (int)$cita['numero_llegada'];
        } else {
            $maxStmt = $pdo->prepare("SELECT COALESCE(MAX(numero_llegada), 0) FROM gm_citas WHERE medico_id = :med AND fecha_cita = :hoy");
            $maxStmt->execute([':med' => $medicoId, ':hoy' => $hoy]);
            $turnoAsignado = (int)$maxStmt->fetchColumn() + 1;

            $upd = $pdo->prepare("UPDATE gm_citas SET estado_cita = 'en_espera', numero_llegada = :turno WHERE id = :id");
            $upd->execute([':turno' => $turnoAsignado, ':id' => $cita['id']]);
        }

        $delanteStmt = $pdo->prepare("
            SELECT COUNT(*) 
            FROM gm_citas 
            WHERE medico_id = :med 
              AND fecha_cita = :hoy 
              AND estado_cita COLLATE utf8mb4_unicode_ci = 'en_espera' 
              AND numero_llegada > 0
              AND numero_llegada < :turno
        ");
        $delanteStmt->execute([':med' => $medicoId, ':hoy' => $hoy, ':turno' => $turnoAsignado]);
        $enEsperaDelante = (int)$delanteStmt->fetchColumn();

        $enConsultaStmt = $pdo->prepare("
            SELECT COUNT(*) 
            FROM gm_citas 
            WHERE medico_id = :med 
              AND fecha_cita = :hoy 
              AND estado_cita COLLATE utf8mb4_unicode_ci = 'en_consulta'
        ");
        $enConsultaStmt->execute([':med' => $medicoId, ':hoy' => $hoy]);
        $enConsulta = (int)$enConsultaStmt->fetchColumn();

        $pacientesDelante = $enEsperaDelante + $enConsulta;
        $promedioMin      = self::obtenerPromedioAtencionMinutos($pdo, $medicoId);

        $tiempoConsultaActualMin = ($enConsulta > 0)
            ? self::calcularTiempoRestanteConsultaActualMin($pdo, $medicoId, $hoy, $promedioMin)
            : 0.0;

        $tiempoEstimadoMin = (int)round($tiempoConsultaActualMin + ($enEsperaDelante * $promedioMin));

        return [
            'http'                => 200,
            'status'              => 'success',
            'mensaje'             => '¡Llegada registrada! Ha ingresado a la sala de espera.',
            'cita_id'             => (int)$cita['id'],
            'paciente_nombre'     => trim((string)($cita['paciente_nombre'] ?? 'Paciente')),
            'tipo_cita'           => trim((string)($cita['tipo_cita'] ?? 'Orden de Llegada')),
            'numero_turno'        => $turnoAsignado,
            'pacientes_delante'   => $pacientesDelante,
            'promedio_min'        => (int)round($promedioMin),
            'tiempo_estimado_min' => $tiempoEstimadoMin,
        ];
    }

    public static function checkInQr($input) {
        try {
            $medicoId   = (int)($input['medico_id'] ?? 0);
            $pacienteId = (int)($input['paciente_id'] ?? 0);
            $cedula     = trim((string)($input['cedula'] ?? ''));

            if ($medicoId <= 0 || ($pacienteId <= 0 && $cedula === '')) {
                http_response_code(400);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "Debe indicar medico_id y el paciente_id o cédula."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            $res = self::ejecutarCheckIn($pdo, $medicoId, $pacienteId, $cedula);
            http_response_code($res['http']);
            unset($res['http']);
            echo json_encode($res, JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function renderizarCheckInWeb() {
        header("Content-Type: text/html; charset=utf-8");
        $medicoId   = (int)($_GET['medico_id'] ?? $_GET['med'] ?? 0);
        $pacienteId = (int)($_GET['paciente_id'] ?? $_GET['pac'] ?? 0);
        $cedulaPost = trim((string)($_POST['cedula'] ?? ''));

        $pdo    = Database::conectar();
        $paleta = self::obtenerPaletaTema($pdo);

        $cPrimary     = htmlspecialchars($paleta['theme_primary'], ENT_QUOTES, 'UTF-8');
        $cPrimaryDark = htmlspecialchars($paleta['theme_primary_dark'], ENT_QUOTES, 'UTF-8');
        $cSecondary   = htmlspecialchars($paleta['theme_secondary'], ENT_QUOTES, 'UTF-8');
        $cBackground  = htmlspecialchars($paleta['theme_background'], ENT_QUOTES, 'UTF-8');
        $cSurface     = htmlspecialchars($paleta['theme_surface'], ENT_QUOTES, 'UTF-8');
        $cTextPrimary = htmlspecialchars($paleta['theme_text_primary'], ENT_QUOTES, 'UTF-8');
        $cTextSec     = htmlspecialchars($paleta['theme_text_secondary'], ENT_QUOTES, 'UTF-8');

        $nombreMedico = 'Consultorio Médico';
        $especialidad = '';

        if ($medicoId > 0) {
            $stmtMed = $pdo->prepare("SELECT nombre, apellido, especialidad FROM gm_usuarios_extendidos WHERE user_id = :id LIMIT 1");
            $stmtMed->execute([':id' => $medicoId]);
            $med = $stmtMed->fetch(PDO::FETCH_ASSOC);
            if ($med) {
                $nombreMedico = 'Dr(a). ' . trim(($med['nombre'] ?? '') . ' ' . ($med['apellido'] ?? ''));
                $especialidad = trim((string)($med['especialidad'] ?? ''));
            }
        }

        $resultado = null;
        if ($medicoId > 0 && ($pacienteId > 0 || ($_SERVER['REQUEST_METHOD'] === 'POST' && $cedulaPost !== ''))) {
            $resultado = self::ejecutarCheckIn($pdo, $medicoId, $pacienteId, $cedulaPost);
        }

        echo '<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Sala de Espera - Check-in QR</title>
<style>
  :root {
    --theme-primary: ' . $cPrimary . ';
    --theme-primary-dark: ' . $cPrimaryDark . ';
    --theme-secondary: ' . $cSecondary . ';
    --theme-background: ' . $cBackground . ';
    --theme-surface: ' . $cSurface . ';
    --theme-text-primary: ' . $cTextPrimary . ';
    --theme-text-secondary: ' . $cTextSec . ';
  }
  * { box-sizing: border-box; }
  body {
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    background-color: var(--theme-background);
    color: var(--theme-text-primary);
    margin: 0;
    padding: 20px;
    display: flex;
    justify-content: center;
    align-items: center;
    min-height: 100vh;
  }
  .card {
    background-color: var(--theme-surface);
    border-radius: 18px;
    border-top: 6px solid var(--theme-primary);
    box-shadow: 0 10px 30px rgba(0, 0, 0, 0.08);
    max-width: 420px;
    width: 100%;
    padding: 30px 26px;
    text-align: center;
  }
  .badge-brand {
    display: inline-block;
    background-color: color-mix(in srgb, var(--theme-primary) 12%, transparent);
    color: var(--theme-primary);
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.5px;
    text-transform: uppercase;
    padding: 5px 12px;
    border-radius: 20px;
    margin-bottom: 12px;
  }
  h1 {
    font-size: 22px;
    color: var(--theme-text-primary);
    margin: 0 0 6px;
    font-weight: 800;
  }
  .sub {
    font-size: 14px;
    color: var(--theme-text-secondary);
    margin-bottom: 22px;
  }
  .desc {
    font-size: 14px;
    color: var(--theme-text-primary);
    margin-bottom: 14px;
    line-height: 1.45;
  }
  input {
    width: 100%;
    padding: 14px;
    font-size: 16px;
    background-color: var(--theme-background);
    color: var(--theme-text-primary);
    border: 1.8px solid color-mix(in srgb, var(--theme-primary) 30%, #cbd5e1);
    border-radius: 12px;
    margin-bottom: 14px;
    text-align: center;
    transition: border-color 0.2s ease, box-shadow 0.2s ease;
  }
  input:focus {
    outline: none;
    border-color: var(--theme-primary);
    background-color: var(--theme-surface);
    box-shadow: 0 0 0 3px color-mix(in srgb, var(--theme-primary) 18%, transparent);
  }
  button {
    width: 100%;
    padding: 14px;
    font-size: 16px;
    font-weight: 700;
    background-color: var(--theme-primary);
    color: #ffffff;
    border: none;
    border-radius: 12px;
    cursor: pointer;
    box-shadow: 0 4px 14px color-mix(in srgb, var(--theme-primary) 32%, transparent);
    transition: background-color 0.2s ease, transform 0.1s ease;
  }
  button:hover {
    background-color: var(--theme-primary-dark);
  }
  button:active {
    transform: scale(0.99);
  }
  .turno-box {
    background-color: var(--theme-background);
    border: 2px solid var(--theme-primary);
    border-radius: 16px;
    padding: 20px;
    margin-top: 10px;
  }
  .turno-num {
    font-size: 48px;
    font-weight: 900;
    color: var(--theme-primary);
    line-height: 1.1;
    margin: 8px 0;
  }
  .err {
    background-color: color-mix(in srgb, var(--theme-secondary) 12%, #ffffff);
    border: 1.5px solid var(--theme-secondary);
    color: var(--theme-primary-dark);
    padding: 14px;
    border-radius: 12px;
    margin-bottom: 16px;
    font-size: 14px;
    font-weight: 500;
    line-height: 1.4;
  }
</style>
</head>
<body>
<div class="card">
  <div class="badge-brand">GinevApp • Sala de Espera</div>
  <h1>' . htmlspecialchars($nombreMedico) . '</h1>
  <div class="sub">' . htmlspecialchars($especialidad ?: 'Registro de Llegada a Consulta') . '</div>';

        if ($medicoId <= 0) {
            echo '<div class="err">Código QR inválido: falta el identificador del médico.</div>';
        } elseif ($resultado !== null && $resultado['status'] === 'success') {
            echo '<div class="turno-box">
                    <div style="font-size:13px;color:var(--theme-primary-dark);font-weight:700;letter-spacing:0.4px;">¡LLEGADA CONFIRMADA!</div>
                    <div style="font-size:16px;color:var(--theme-text-primary);font-weight:600;margin-top:4px;">' . htmlspecialchars($resultado['paciente_nombre']) . '</div>
                    <div style="font-size:11px;color:var(--theme-text-secondary);margin-top:12px;font-weight:600;">SU TURNO EN SALA DE ESPERA ES</div>
                    <div class="turno-num">#' . (int)$resultado['numero_turno'] . '</div>
                    <div style="font-size:14px;color:var(--theme-text-primary);">Pacientes delante: <strong>' . (int)$resultado['pacientes_delante'] . '</strong></div>
                    <div style="font-size:14px;color:var(--theme-text-primary);margin-top:4px;">Tiempo aproximado de espera: <strong>~' . (int)$resultado['tiempo_estimado_min'] . ' min</strong></div>
                  </div>';
        } else {
            if ($resultado !== null && $resultado['status'] === 'error') {
                echo '<div class="err">' . htmlspecialchars($resultado['mensaje']) . '</div>';
            }
            echo '<form method="POST">
                    <p class="desc">Ingresa tu número de cédula para anunciar tu llegada y asignar tu turno:</p>
                    <input type="text" name="cedula" placeholder="Ej. 18456789" required autofocus>
                    <button type="submit">Anunciar mi Llegada</button>
                  </form>';
        }

        echo '</div></body></html>';
        exit;
    }

    public static function iniciarAtencion($input) {
        try {
            $citaId     = (int)($input['cita_id'] ?? 0);
            $medicoId   = (int)($input['medico_id'] ?? 0);
            $pacienteId = (int)($input['paciente_id'] ?? 0);

            if ($citaId <= 0 || $medicoId <= 0) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "Los campos cita_id y medico_id son obligatorios."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            self::asegurarEsquemaCola($pdo);

            $pdo->prepare("UPDATE gm_citas SET estado_cita = 'en_consulta' WHERE id = :cid")
                ->execute([':cid' => $citaId]);

            self::registrarInicioTiempoAtencion($pdo, $citaId, $medicoId, $pacienteId);

            echo json_encode([
                "status"  => "success",
                "mensaje" => "Consulta iniciada y cronómetro de atención activado."
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function listarMarketplace() {
        try {
            $pdo = Database::conectar();

            $sql = "SELECT *
                    FROM gm_usuarios_extendidos
                    WHERE LOWER(TRIM(rol_medico)) IN ('medico', 'gm_medico')
                    ORDER BY nombre ASC, apellido ASC";
            $medicos = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

            $resultado = [];
            foreach ($medicos as $med) {
                $uid = (int)($med['user_id'] ?? 0);
                if ($uid <= 0) {
                    $uid = (int)($med['id'] ?? 0);
                }
                if ($uid <= 0) {
                    continue;
                }

                $sedes = [];
                $paisBase   = trim((string)($med['pais'] ?? ''));
                $estadoBase = trim((string)($med['estado'] ?? ''));
                $dirBase    = trim((string)($med['direccion_detalle'] ?? ''));

                try {
                    $stmtSedes = $pdo->prepare("SELECT * FROM gm_sedes WHERE medico_id = :mid");
                    $stmtSedes->execute([':mid' => $uid]);
                    $rowsSedes = $stmtSedes->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($rowsSedes as $rs) {
                        $sedes[] = [
                            'id'        => (int)($rs['id'] ?? 0),
                            'nombre'    => trim((string)($rs['nombre'] ?? $rs['nombre_sede'] ?? 'Sede')),
                            'pais'      => trim((string)($rs['pais'] ?? $paisBase)),
                            'estado'    => trim((string)($rs['estado'] ?? $rs['ciudad'] ?? $estadoBase)),
                            'direccion' => trim((string)($rs['direccion'] ?? $rs['direccion_detalle'] ?? $dirBase)),
                        ];
                    }
                } catch (Exception $e) {}

                if (empty($sedes)) {
                    try {
                        $stmtCfg = $pdo->prepare("SELECT valor FROM gm_configuracion WHERE clave = :k LIMIT 1");
                        $stmtCfg->execute([':k' => 'sedes_medico_' . $uid]);
                        $jsonSedes = $stmtCfg->fetchColumn();
                        if ($jsonSedes) {
                            $parsed = json_decode((string)$jsonSedes, true);
                            if (is_array($parsed)) {
                                foreach ($parsed as $idx => $sItem) {
                                    if (is_array($sItem)) {
                                        $sedes[] = [
                                            'id'        => $idx + 1,
                                            'nombre'    => trim((string)($sItem['nombre'] ?? 'Sede ' . ($idx + 1))),
                                            'pais'      => trim((string)($sItem['pais'] ?? $paisBase)),
                                            'estado'    => trim((string)($sItem['estado'] ?? $estadoBase)),
                                            'direccion' => trim((string)($sItem['direccion'] ?? $dirBase)),
                                        ];
                                    } elseif (is_string($sItem) && trim($sItem) !== '') {
                                        $sedes[] = [
                                            'id'        => $idx + 1,
                                            'nombre'    => trim($sItem),
                                            'pais'      => $paisBase,
                                            'estado'    => $estadoBase,
                                            'direccion' => $dirBase,
                                        ];
                                    }
                                }
                            }
                        }
                    } catch (Exception $e) {}
                }

                $calendarioId = 0;
                try {
                    $stmtCal = $pdo->prepare("SELECT id, nombre_calendario, dias_config FROM gm_calendarios WHERE medico_id = :mid ORDER BY id ASC");
                    $stmtCal->execute([':mid' => $uid]);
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
                                                    'direccion' => $dirBase,
                                                ];
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                } catch (Exception $e) {}

                if (empty($sedes) && ($paisBase !== '' || $estadoBase !== '' || $dirBase !== '')) {
                    $sedes[] = [
                        'id'        => 0,
                        'nombre'    => 'Consultorio Principal',
                        'pais'      => $paisBase,
                        'estado'    => $estadoBase,
                        'direccion' => $dirBase,
                    ];
                }

                $stmtServ = $pdo->prepare("
                    SELECT *
                    FROM gm_servicios
                    WHERE medico_id = :mid
                      AND (estado IS NULL OR TRIM(LOWER(estado)) != 'inactivo')
                    ORDER BY CASE WHEN LOWER(TRIM(tipo)) = 'combo' THEN 0 ELSE 1 END, nombre_servicio ASC
                ");
                $stmtServ->execute([':mid' => $uid]);
                $servicios = $stmtServ->fetchAll(PDO::FETCH_ASSOC);

                $avatar = trim((string)($med['avatar_url'] ?? $med['avatar'] ?? ''));
                if ($avatar === '') {
                    try {
                        $stmtMeta = $pdo->prepare("SELECT valor FROM gm_configuracion WHERE clave = :k LIMIT 1");
                        $stmtMeta->execute([':k' => 'avatar_medico_' . $uid]);
                        $avatar = trim((string)($stmtMeta->fetchColumn() ?: ''));
                    } catch (Exception $e) {}
                }

                $redesRaw = $med['redes_sociales'] ?? '';
                $redesDecoded = is_string($redesRaw) ? json_decode($redesRaw, true) : $redesRaw;

                $resultado[] = [
                    'id'                => (int)($med['id'] ?? $uid),
                    'user_id'           => $uid,
                    'calendario_id'     => $calendarioId,
                    'nombre'            => trim((string)($med['nombre'] ?? '')),
                    'segundo_nombre'    => trim((string)($med['segundo_nombre'] ?? '')),
                    'apellido'          => trim((string)($med['apellido'] ?? '')),
                    'segundo_apellido'  => trim((string)($med['segundo_apellido'] ?? '')),
                    'sexo'              => trim((string)($med['sexo'] ?? '')),
                    'especialidad'      => trim((string)($med['especialidad'] ?? 'Especialista Médico')),
                    'universidad'       => trim((string)($med['universidad'] ?? '')),
                    'tagline'           => trim((string)($med['tagline'] ?? '')),
                    'mpps'              => trim((string)($med['mpps'] ?? '')),
                    'cmm'               => trim((string)($med['cmm'] ?? '')),
                    'redes_sociales'    => is_array($redesDecoded) ? $redesDecoded : [],
                    'whatsapp'          => trim((string)($med['whatsapp'] ?? '')),
                    'email'             => trim((string)($med['email'] ?? '')),
                    'pais'              => $paisBase,
                    'estado'            => $estadoBase,
                    'direccion_detalle' => $dirBase,
                    'avatar_url'        => $avatar,
                    'sedes'             => $sedes,
                    'servicios'         => $servicios,
                ];
            }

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