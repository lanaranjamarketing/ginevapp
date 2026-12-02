<?php
namespace App\Controllers;

use PDO;
use Exception;
use Throwable;

class CitaFinanciamientoService {

    /**
     * Asegura que existan las columnas de financiamiento en gm_citas y la tabla gm_finanzas,
     * delegando también el esquema de financiamiento y cobros a FinanzaServicioController.
     */
    public static function asegurarEsquemaFinanciamiento(PDO $pdo): void {
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM gm_citas")->fetchAll(PDO::FETCH_COLUMN);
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
                    cuenta_cobrar_id MEDIUMINT(9) NULL,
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
                    INDEX idx_fin_fecha (fecha),
                    INDEX idx_fin_cuenta_cobrar (cuenta_cobrar_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        } catch (Exception $e) {}
    }

    /**
     * Obtiene la última tasa BCV registrada en gm_tasa_bcv.
     */
    public static function obtenerTasaBcvActual(PDO $pdo): float {
        try {
            $stmt = $pdo->query("SELECT tasa_usd FROM gm_tasa_bcv ORDER BY id DESC LIMIT 1");
            $val = $stmt ? $stmt->fetchColumn() : null;
            $tasa = (float)$val;
            return $tasa > 0 ? $tasa : 1.0000;
        } catch (Exception $e) {
            return 1.0000;
        }
    }

    /**
     * Resuelve los servicios/combos asociados a una cita y calcula su total en USD.
     */
    public static function resolverServiciosCita(PDO $pdo, int $medicoId, string $procedimiento, $serviciosInput = null, $serviciosIdsInput = null): array {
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

    /**
     * Calcula únicamente el monto total en USD de los servicios seleccionados.
     */
    public static function calcularMontoServicios(PDO $pdo, int $medicoId, string $procedimiento, $serviciosInput = null): float {
        $res = self::resolverServiciosCita($pdo, $medicoId, $procedimiento, $serviciosInput);
        return (float)$res['total'];
    }

    /**
     * Normaliza y valida los ítems de financiamiento enviados al agendar una cita.
     */
    public static function resolverFinanciamientoCita(PDO $pdo, int $medicoId, array $input, array $serviciosResueltos, float $totalCitaUsd): array {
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

    /**
     * Verifica si una cita tiene financiamiento activo (en la fila o en gm_cuentas_por_cobrar).
     */
    public static function citaTieneFinanciamiento(PDO $pdo, array $citaRow): bool {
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
     * Registra las cuentas por cobrar con cuotas semanales y asienta la 1ra cuota
     * en el debe de gm_finanzas vinculada a su cuenta_cobrar_id.
     */
    public static function registrarPlanesFinanciamientoCita(
        PDO $pdo,
        int $citaId,
        int $medicoId,
        int $pacienteId,
        string $fechaCitaNorm,
        string $procedimiento,
        array $input,
        array $finData
    ): array {
        $cxcIds = [];
        $finanzaId = null;
        $primeraCuotaUsd = 0.00;

        $montoFinanciado = (float)$finData['monto_financiado_usd'];
        $cuotasSemanales = (int)$finData['cuotas_semanales'];

        if ($montoFinanciado <= 0 || $cuotasSemanales <= 0) {
            return [
                'cxc_ids'           => [],
                'finanza_id'        => null,
                'primera_cuota_usd' => 0.00,
            ];
        }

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
            $numCuotasPlan   = max(1, (int)$plan['cuotas_semanales']);
            $montoPlanUsd    = (float)$plan['precio_usd'];
            $nomSrvPlan      = (string)$plan['nombre_servicio'];
            $cuota1PlanUsd   = round($montoPlanUsd / $numCuotasPlan, 2);
            $primeraCuotaUsd = round($primeraCuotaUsd + $cuota1PlanUsd, 2);

            $descCxc = "{$nomSrvPlan} ({$numCuotasPlan} cuotas) — Cita #{$citaId}";
            $cxcIdItem = 0;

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

            // Asentar 1ra cuota en el 'debe' de gm_finanzas vinculada a cuenta_cobrar_id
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
                    (medico_id, paciente_id, cita_id, cuenta_cobrar_id, fecha, concepto, debe, haber, saldo, debe_bs, haber_bs, saldo_bs, tasa_bcv, facturado)
                VALUES
                    (:med, :pac, :cid, :cxcid, NOW(), :concepto, :debe, 0.00, :saldo, :debe_bs, 0.00, :saldo_bs, :tasa, 0)
            ");
            $insFin->execute([
                ':med'      => $medicoId,
                ':pac'      => $pacienteId,
                ':cid'      => $citaId,
                ':cxcid'    => $cxcIdItem > 0 ? $cxcIdItem : null,
                ':concepto' => $conceptoCuota,
                ':debe'     => $cuota1PlanUsd,
                ':saldo'    => $nuevoSaldoUsd,
                ':debe_bs'  => $debeBs,
                ':saldo_bs' => $nuevoSaldoBs,
                ':tasa'     => $tasaBcv,
            ]);
            $finanzaId = (int)$pdo->lastInsertId();
        }

        return [
            'cxc_ids'           => $cxcIds,
            'finanza_id'        => $finanzaId,
            'primera_cuota_usd' => $primeraCuotaUsd,
        ];
    }

    /**
     * Obtiene el cronograma de cuotas generado para una lista de IDs de cuentas por cobrar.
     */
    public static function obtenerCuotasPorCuentasIds(PDO $pdo, array $cxcIds): array {
        if (empty($cxcIds)) {
            return [];
        }
        try {
            $phCxc = implode(',', array_fill(0, count($cxcIds), '?'));
            $stmtCuotas = $pdo->prepare("
                SELECT numero_cuota, total_cuotas, fecha_vencimiento, monto_usd, estado
                FROM gm_cuentas_por_cobrar_cuotas
                WHERE cuenta_id IN ($phCxc)
                ORDER BY numero_cuota ASC
            ");
            $stmtCuotas->execute($cxcIds);
            return $stmtCuotas->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $_) {
            return [];
        }
    }
}