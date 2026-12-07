<?php
namespace App\Controllers;

use App\Config\Database;
use PDO;
use Exception;

class CuentasPorCobrarController {

    private static function obtenerBaseUrlPublica(): string {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host   = $_SERVER['HTTP_HOST'] ?? 'api.ginevapp.com';
        return $scheme . '://' . $host;
    }

    public static function intervaloDiasFrecuencia(string $frecuencia): int {
        $f = mb_strtolower(trim($frecuencia), 'UTF-8');
        if (strpos($f, 'quincen') !== false || strpos($f, 'biweek') !== false) return 15;
        if (strpos($f, 'mensual') !== false || strpos($f, 'mes') !== false || strpos($f, 'month') !== false) return 30;
        if (strpos($f, 'diari') !== false || strpos($f, 'day') !== false) return 1;
        return 7;
    }

    public static function obtenerMetodosCobroMedico(PDO $pdo, int $titularId): array {
        if ($titularId <= 0) {
            return [];
        }

        try {
            $stmtMeta = $pdo->prepare("
                SELECT meta_value
                FROM gm_medico_meta
                WHERE medico_id = :med AND meta_key = 'metodos_cobro'
                ORDER BY id DESC
                LIMIT 1
            ");
            $stmtMeta->execute([':med' => $titularId]);
            $rawMeta = $stmtMeta->fetchColumn();
            if (!empty($rawMeta)) {
                $decoded = json_decode((string)$rawMeta, true);
                if (is_array($decoded) && !empty($decoded)) {
                    return $decoded;
                }
            }
        } catch (Exception $e) {}

        try {
            $stmtExt = $pdo->prepare("
                SELECT metodos_cobro
                FROM gm_usuarios_extendidos
                WHERE user_id = :med
                LIMIT 1
            ");
            $stmtExt->execute([':med' => $titularId]);
            $rawExt = $stmtExt->fetchColumn();
            if (!empty($rawExt)) {
                $decoded = json_decode((string)$rawExt, true);
                if (is_array($decoded) && !empty($decoded)) {
                    return $decoded;
                }
            }
        } catch (Exception $e) {}

        return [];
    }

    public static function crearCuentaPorCobrarConCuotas(PDO $pdo, array $datos): int {
        $titularId    = (int)($datos['titular_id'] ?? $datos['medico_id'] ?? 0);
        $deudorId     = (int)($datos['deudor_id'] ?? $datos['paciente_id'] ?? 0);
        $citaId       = !empty($datos['cita_id']) ? (int)$datos['cita_id'] : null;
        $servicioId   = !empty($datos['servicio_id']) ? (int)$datos['servicio_id'] : null;
        $origen       = trim((string)($datos['origen'] ?? 'portal')) ?: 'portal';
        $descripcion  = trim((string)($datos['descripcion'] ?? 'Servicio financiado'));
        $fechaCredito = !empty($datos['fecha_credito']) ? substr(trim((string)$datos['fecha_credito']), 0, 10) : date('Y-m-d');
        $fechaCita    = !empty($datos['fecha_cita']) ? substr(trim((string)$datos['fecha_cita']), 0, 10) : '';
        $numCuotas    = max(1, (int)($datos['cantidad_cuotas'] ?? 1));
        $frecuencia   = trim((string)($datos['frecuencia_cuotas'] ?? 'semanal')) ?: 'semanal';
        $debeUsd      = round((float)($datos['debe_usd'] ?? 0), 2);

        $haberInicial = 0.00;
        $saldoUsd     = $debeUsd;

        if ($titularId <= 0 || $deudorId <= 0 || $debeUsd <= 0) {
            return 0;
        }

        $diasPaso  = self::intervaloDiasFrecuencia($frecuencia);
        $cuotaBase = round($debeUsd / $numCuotas, 2);

        $cuotasGeneradas = [];
        $proximaFechaVenc = $fechaCredito;

        for ($i = 1; $i <= $numCuotas; $i++) {
            $montoCuota = ($i === $numCuotas)
                ? round(max(0.0, $debeUsd - ($cuotaBase * ($numCuotas - 1))), 2)
                : $cuotaBase;

            if ($i === 1) {
                $fechaVenc = $fechaCredito;
                $proximaFechaVenc = $fechaVenc;
            } elseif ($i === $numCuotas && $fechaCita !== '' && strtotime($fechaCita) !== false) {
                $fechaVenc = date('Y-m-d', strtotime($fechaCita));
            } else {
                $offsetDias = ($i - 1) * $diasPaso;
                $fechaVenc  = date('Y-m-d', strtotime($fechaCredito . " +{$offsetDias} days"));
            }

            $cuotasGeneradas[] = [
                'numero_cuota'      => $i,
                'total_cuotas'      => $numCuotas,
                'fecha_vencimiento' => $fechaVenc,
                'monto_cuota_usd'   => $montoCuota,
                'monto_pagado_usd'  => 0.00,
                'saldo_cuota_usd'   => $montoCuota,
                'estado'            => 'pendiente',
                'fecha_pago'        => null,
            ];
        }

        $insCab = $pdo->prepare("
            INSERT INTO gm_cuentas_por_cobrar
            (titular_id, deudor_id, cita_id, servicio_id, origen, descripcion,
             fecha_credito, fecha_vencimiento, cantidad_cuotas, cuotas_pagadas,
             frecuencia_cuotas, debe_usd, haber_usd, saldo_usd, estado)
            VALUES
            (:titular, :deudor, :cita, :serv, :origen, :desc,
             :fcred, :fvenc, :ccuotas, 0,
             :frec, :debe, :haber, :saldo, 'pendiente')
        ");
        $insCab->execute([
            ':titular' => $titularId,
            ':deudor'  => $deudorId,
            ':cita'    => $citaId,
            ':serv'    => $servicioId,
            ':origen'  => $origen,
            ':desc'    => mb_substr($descripcion, 0, 255),
            ':fcred'   => $fechaCredito,
            ':fvenc'   => $proximaFechaVenc,
            ':ccuotas' => $numCuotas,
            ':frec'    => $frecuencia,
            ':debe'    => $debeUsd,
            ':haber'   => $haberInicial,
            ':saldo'   => $saldoUsd,
        ]);

        $cuentaId = (int)$pdo->lastInsertId();

        $insCuota = $pdo->prepare("
            INSERT INTO gm_cuentas_por_cobrar_cuotas
            (cuenta_id, titular_id, deudor_id, numero_cuota, total_cuotas,
             fecha_vencimiento, monto_cuota_usd, monto_pagado_usd, saldo_cuota_usd, estado, fecha_pago)
            VALUES
            (:cid, :titular, :deudor, :num, :tot,
             :fvenc, :mcuota, :mpag, :msaldo, :estado, :fpago)
        ");

        foreach ($cuotasGeneradas as $q) {
            $insCuota->execute([
                ':cid'     => $cuentaId,
                ':titular' => $titularId,
                ':deudor'  => $deudorId,
                ':num'     => $q['numero_cuota'],
                ':tot'     => $q['total_cuotas'],
                ':fvenc'   => $q['fecha_vencimiento'],
                ':mcuota'  => $q['monto_cuota_usd'],
                ':mpag'    => $q['monto_pagado_usd'],
                ':msaldo'  => $q['saldo_cuota_usd'],
                ':estado'  => $q['estado'],
                ':fpago'   => $q['fecha_pago'],
            ]);
        }

        return $cuentaId;
    }

    public static function actualizarFechaConsultaCita(PDO $pdo, int $citaId, string $nuevaFechaCita): void {
        if ($citaId <= 0 || trim($nuevaFechaCita) === '') {
            return;
        }
        $fechaNorm = date('Y-m-d', strtotime($nuevaFechaCita));

        $stmtCxc = $pdo->prepare("SELECT id, cantidad_cuotas FROM gm_cuentas_por_cobrar WHERE cita_id = :cid");
        $stmtCxc->execute([':cid' => $citaId]);
        $cuentas = $stmtCxc->fetchAll(PDO::FETCH_ASSOC);

        foreach ($cuentas as $cxc) {
            $cuentaId  = (int)$cxc['id'];
            $numUltima = max(1, (int)$cxc['cantidad_cuotas']);

            $updUlt = $pdo->prepare("
                UPDATE gm_cuentas_por_cobrar_cuotas
                SET fecha_vencimiento = :fvenc
                WHERE cuenta_id = :cid
                  AND numero_cuota = :num
                  AND estado != 'pagada'
            ");
            $updUlt->execute([
                ':fvenc' => $fechaNorm,
                ':cid'   => $cuentaId,
                ':num'   => $numUltima,
            ]);

            $stmtProx = $pdo->prepare("
                SELECT fecha_vencimiento
                FROM gm_cuentas_por_cobrar_cuotas
                WHERE cuenta_id = :cid AND estado != 'pagada'
                ORDER BY numero_cuota ASC
                LIMIT 1
            ");
            $stmtProx->execute([':cid' => $cuentaId]);
            $proxVenc = $stmtProx->fetchColumn();

            if ($proxVenc) {
                $pdo->prepare("UPDATE gm_cuentas_por_cobrar SET fecha_vencimiento = :fv WHERE id = :id")
                    ->execute([':fv' => $proxVenc, ':id' => $cuentaId]);
            }
        }
    }

    public static function obtenerDetalleFacturacionConsolidada(PDO $pdo, int $finanzaId): array {
        $stmtFin = $pdo->prepare("SELECT * FROM gm_finanzas WHERE id = :id LIMIT 1");
        $stmtFin->execute([':id' => $finanzaId]);
        $mov = $stmtFin->fetch(PDO::FETCH_ASSOC);

        if (!$mov) {
            return [
                'es_financiado' => false,
                'habilitado'    => false,
                'mensaje'       => 'Registro financiero no encontrado.',
            ];
        }

        $cuentaId = !empty($mov['cuenta_cobrar_id']) ? (int)$mov['cuenta_cobrar_id'] : 0;
        if ($cuentaId <= 0) {
            return [
                'es_financiado'    => false,
                'habilitado'       => true,
                'cuenta_cobrar_id' => null,
                'finanza_ids'      => [$finanzaId],
                'items'            => [$mov],
                'total_usd'        => round((float)$mov['debe'], 2),
                'total_bs'         => round((float)($mov['debe_bs'] ?? 0), 2),
            ];
        }

        $stmtCxc = $pdo->prepare("SELECT * FROM gm_cuentas_por_cobrar WHERE id = :cid LIMIT 1");
        $stmtCxc->execute([':cid' => $cuentaId]);
        $cuenta = $stmtCxc->fetch(PDO::FETCH_ASSOC);

        if ($cuenta && round((float)$cuenta['saldo_usd'], 2) > 0.009) {
            return [
                'es_financiado'    => true,
                'habilitado'       => false,
                'cuenta_cobrar_id' => $cuentaId,
                'mensaje'          => 'No se puede facturar aún: el servicio financiado tiene cuotas pendientes por cobrar ($' . number_format((float)$cuenta['saldo_usd'], 2) . ').',
            ];
        }

        $stmtItems = $pdo->prepare("
            SELECT f.*,
                   pc.cuota_numero,
                   pc.total_cuotas,
                   pc.metodo_pago,
                   pc.referencia,
                   pc.fecha_pago AS fecha_pago_cuota
            FROM gm_finanzas f
            LEFT JOIN gm_pagos_cuotas pc ON pc.finanza_id = f.id
            WHERE f.cuenta_cobrar_id = :cid
              AND f.debe > 0
            ORDER BY COALESCE(pc.cuota_numero, 999) ASC, f.fecha ASC, f.id ASC
        ");
        $stmtItems->execute([':cid' => $cuentaId]);
        $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

        if (empty($items)) {
            $items = [$mov];
        }

        $finanzaIds = [];
        $totalUsd   = 0.00;
        $totalBs    = 0.00;

        foreach ($items as $it) {
            $finanzaIds[] = (int)$it['id'];
            $totalUsd += round((float)$it['debe'], 2);
            $totalBs  += round((float)($it['debe_bs'] ?? 0), 2);
        }

        return [
            'es_financiado'    => true,
            'habilitado'       => true,
            'cuenta_cobrar_id' => $cuentaId,
            'cuenta'           => $cuenta,
            'finanza_ids'      => $finanzaIds,
            'items'            => $items,
            'total_usd'        => round($totalUsd, 2),
            'total_bs'         => round($totalBs, 2),
        ];
    }

    private static function aplicarPagoACuotasDetalle(
        PDO $pdo,
        int $cuentaId,
        float $montoAbonoUsd,
        string $fechaPago,
        ?int $pagoCuotaId = null,
        ?int $cuotaPreferida = null
    ): array {
        $stmtCuotas = $pdo->prepare("
            SELECT *
            FROM gm_cuentas_por_cobrar_cuotas
            WHERE cuenta_id = :cid
            ORDER BY numero_cuota ASC
            FOR UPDATE
        ");
        $stmtCuotas->execute([':cid' => $cuentaId]);
        $cuotas = $stmtCuotas->fetchAll(PDO::FETCH_ASSOC);

        if (empty($cuotas)) {
            return ['cuotas_pagadas' => 0, 'proxima_vencimiento' => $fechaPago];
        }

        $ordenIds = [];
        if ($cuotaPreferida !== null && $cuotaPreferida > 0) {
            foreach ($cuotas as $q) {
                if ((int)$q['numero_cuota'] === $cuotaPreferida && (float)$q['saldo_cuota_usd'] > 0.009) {
                    $ordenIds[] = (int)$q['id'];
                }
            }
        }
        foreach ($cuotas as $q) {
            $qid = (int)$q['id'];
            if (!in_array($qid, $ordenIds, true) && (float)$q['saldo_cuota_usd'] > 0.009) {
                $ordenIds[] = $qid;
            }
        }

        $porId = [];
        foreach ($cuotas as $q) {
            $porId[(int)$q['id']] = $q;
        }

        $restante = round($montoAbonoUsd, 2);
        $updCuota = $pdo->prepare("
            UPDATE gm_cuentas_por_cobrar_cuotas
            SET monto_pagado_usd = :mpag,
                saldo_cuota_usd = :msaldo,
                estado = :estado,
                fecha_pago = :fpago,
                pago_cuota_id = COALESCE(:pcid, pago_cuota_id)
            WHERE id = :id
        ");

        foreach ($ordenIds as $qid) {
            if ($restante <= 0.009) {
                break;
            }
            $q = $porId[$qid];
            $saldoCuota = round((float)$q['saldo_cuota_usd'], 2);
            $aplicado   = min($saldoCuota, $restante);
            $restante   = round($restante - $aplicado, 2);

            $nuevoPagado = round((float)$q['monto_pagado_usd'] + $aplicado, 2);
            $nuevoSaldo  = round(max(0.0, (float)$q['monto_cuota_usd'] - $nuevoPagado), 2);
            $saldada     = ($nuevoSaldo <= 0.009);
            $nuevoEstado = $saldada ? 'pagada' : 'parcial';
            $nuevaFechaP = $saldada ? $fechaPago : ($q['fecha_pago'] ?? null);

            $updCuota->execute([
                ':mpag'   => $nuevoPagado,
                ':msaldo' => $nuevoSaldo,
                ':estado' => $nuevoEstado,
                ':fpago'  => $nuevaFechaP,
                ':pcid'   => $pagoCuotaId,
                ':id'     => $qid,
            ]);

            $porId[$qid]['monto_pagado_usd'] = $nuevoPagado;
            $porId[$qid]['saldo_cuota_usd']  = $nuevoSaldo;
            $porId[$qid]['estado']           = $nuevoEstado;
        }

        $pagadasCount = 0;
        $proximaVenc  = null;
        $ultimaVenc   = null;

        foreach ($porId as $q) {
            $ultimaVenc = $q['fecha_vencimiento'];
            if (($q['estado'] ?? '') === 'pagada' || (float)$q['saldo_cuota_usd'] <= 0.009) {
                $pagadasCount++;
            } elseif ($proximaVenc === null) {
                $proximaVenc = $q['fecha_vencimiento'];
            }
        }

        return [
            'cuotas_pagadas'      => $pagadasCount,
            'proxima_vencimiento' => $proximaVenc ?? ($ultimaVenc ?? $fechaPago),
        ];
    }

    public static function construirCronogramaDesdeCuotas(
        array $cuenta,
        array $cuotasDetalle,
        array $reportesCuenta,
        float $tasaActual
    ): array {
        $totalCuotas = max(1, (int)($cuenta['cantidad_cuotas'] ?? 1));
        $debeUsd     = round((float)($cuenta['debe_usd'] ?? 0), 2);
        $haberUsd    = round((float)($cuenta['haber_usd'] ?? 0), 2);
        $tasaBcv     = $tasaActual > 0 ? $tasaActual : 1.0;

        $reportesPorCuota = [];
        foreach ($reportesCuenta as $rep) {
            $num = (int)($rep['cuota_numero'] ?? 0);
            if ($num > 0) {
                $reportesPorCuota[$num][] = $rep;
            }
        }

        if (empty($cuotasDetalle)) {
            $montoCuotaBase = round($debeUsd / $totalCuotas, 2);
            $fechaBaseStr   = !empty($cuenta['fecha_credito']) ? $cuenta['fecha_credito'] : date('Y-m-d');
            $diasPaso       = self::intervaloDiasFrecuencia((string)($cuenta['frecuencia_cuotas'] ?? 'semanal'));
            $abonadoRest    = $haberUsd;

            for ($i = 1; $i <= $totalCuotas; $i++) {
                $montoEsta = ($i === $totalCuotas)
                    ? round(max(0.0, $debeUsd - ($montoCuotaBase * ($totalCuotas - 1))), 2)
                    : $montoCuotaBase;
                $offset    = ($i - 1) * $diasPaso;
                $fechaVenc = date('Y-m-d', strtotime($fechaBaseStr . " +{$offset} days"));
                $pagado    = min($montoEsta, max(0.0, $abonadoRest));
                $abonadoRest = round($abonadoRest - $pagado, 2);
                $saldoEsta = round(max(0.0, $montoEsta - $pagado), 2);

                $cuotasDetalle[] = [
                    'numero_cuota'      => $i,
                    'total_cuotas'      => $totalCuotas,
                    'fecha_vencimiento' => $fechaVenc,
                    'monto_cuota_usd'   => $montoEsta,
                    'monto_pagado_usd'  => $pagado,
                    'saldo_cuota_usd'   => $saldoEsta,
                    'estado'            => ($saldoEsta <= 0.009) ? 'pagada' : ($pagado > 0 ? 'parcial' : 'pendiente'),
                ];
            }
        }

        $cronograma = [];
        $proximaCuotaPendiente = null;
        $pagadasCount = 0;
        $hoy = date('Y-m-d');

        foreach ($cuotasDetalle as $q) {
            $num       = (int)$q['numero_cuota'];
            $tot       = max($totalCuotas, (int)($q['total_cuotas'] ?? $totalCuotas));
            $fechaVenc = (string)$q['fecha_vencimiento'];
            $montoUsd  = round((float)$q['monto_cuota_usd'], 2);
            $pagadoUsd = round((float)$q['monto_pagado_usd'], 2);
            $saldoUsd  = round((float)$q['saldo_cuota_usd'], 2);

            $repsEsta  = $reportesPorCuota[$num] ?? [];
            $ultimoRep = !empty($repsEsta) ? $repsEsta[0] : null;

            $estatusCuota = (string)($q['estado'] ?? 'pendiente');
            if ($saldoUsd <= 0.009 || $estatusCuota === 'pagada') {
                $estatusCuota = 'pagada';
                $pagadasCount++;
            } elseif ($ultimoRep && ($ultimoRep['estatus'] ?? '') === 'por_verificar') {
                $estatusCuota = 'por_verificar';
            } elseif ($ultimoRep && ($ultimoRep['estatus'] ?? '') === 'rechazado') {
                $estatusCuota = 'rechazada';
            } elseif ($fechaVenc < $hoy && $saldoUsd > 0.009) {
                $estatusCuota = 'vencida';
            }

            $montoCobrarUsd = $saldoUsd > 0.009 ? $saldoUsd : $montoUsd;

            if ($estatusCuota !== 'pagada' && $estatusCuota !== 'por_verificar' && $proximaCuotaPendiente === null) {
                $proximaCuotaPendiente = [
                    'cuota_numero'      => $num,
                    'total_cuotas'      => $tot,
                    'fecha_vencimiento' => $fechaVenc,
                    'monto_usd'         => $montoCobrarUsd,
                    'monto_bs'          => round($montoCobrarUsd * $tasaBcv, 2),
                    'estatus'           => $estatusCuota,
                ];
            }

            $etiqueta = ($tot === 1)
                ? "Pago completo del servicio"
                : (($num === 1)
                    ? "Cuota 1 de {$tot} (Hoy antes de finalizar el día)"
                    : (($num === $tot && $tot > 1) ? "Cuota {$num} de {$tot} (Día de consulta)" : "Cuota {$num} de {$tot}"));

            $cronograma[] = [
                'cuota_numero'      => $num,
                'total_cuotas'      => $tot,
                'semana_label'      => $etiqueta,
                'fecha_vencimiento' => $fechaVenc,
                'monto_usd'         => $montoCobrarUsd,
                'monto_nominal_usd' => $montoUsd,
                'monto_pagado_usd'  => $pagadoUsd,
                'saldo_cuota_usd'   => $saldoUsd,
                'monto_bs'          => round($montoCobrarUsd * $tasaBcv, 2),
                'estatus'           => $estatusCuota,
                'ultimo_reporte'    => $ultimoRep,
            ];
        }

        return [
            'cronograma_cuotas'       => $cronograma,
            'cuotas_pagadas_calc'     => min($totalCuotas, $pagadasCount),
            'proxima_cuota_pendiente' => $proximaCuotaPendiente,
        ];
    }

    /**
     * GET /api/finanzas/cuentas-por-cobrar
     */
    public static function listarCuentasPorCobrar() {
        try {
            $pdo = Database::conectar();
            FinanzaServicioController::asegurarEsquemaFinanciamientoYCobros($pdo);

            $condiciones = ["1=1"];
            $params = [];

            $titularFiltro = (int)($_GET['titular_id'] ?? $_GET['medico_id'] ?? 0);
            $deudorFiltro  = (int)($_GET['deudor_id'] ?? $_GET['paciente_id'] ?? 0);

            if ($titularFiltro > 0) {
                $condiciones[] = "c.titular_id = :titular";
                $params[':titular'] = $titularFiltro;
            }
            if ($deudorFiltro > 0) {
                $condiciones[] = "c.deudor_id = :deudor";
                $params[':deudor'] = $deudorFiltro;
            }

            $whereSql = implode(" AND ", $condiciones);

            $sql = "SELECT
                        c.*,
                        c.titular_id AS medico_id,
                        c.deudor_id AS paciente_id,
                        c.fecha_credito AS fecha,
                        c.cantidad_cuotas AS cuotas_semanales,
                        c.debe_usd AS debe,
                        c.debe_usd AS monto_total_usd,
                        c.haber_usd AS haber,
                        c.haber_usd AS total_abonos_usd,
                        c.saldo_usd AS saldo,
                        c.saldo_usd AS saldo_pendiente_usd,
                        CONCAT(p.nombre, ' ', p.apellido) AS cliente,
                        CONCAT(p.nombre, ' ', p.apellido) AS deudor_nombre,
                        p.cedula AS paciente_cedula,
                        p.cedula AS deudor_cedula,
                        CONCAT('Dr(a). ', m.nombre, ' ', m.apellido) AS medico_nombre,
                        CONCAT(m.nombre, ' ', m.apellido) AS titular_nombre
                    FROM gm_cuentas_por_cobrar c
                    LEFT JOIN gm_usuarios_extendidos p ON c.deudor_id = p.user_id
                    LEFT JOIN gm_usuarios_extendidos m ON c.titular_id = m.user_id
                    WHERE $whereSql
                    ORDER BY c.fecha_credito DESC, c.id DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $cuentas = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $tasaVal = $pdo->query("SELECT tasa_usd FROM gm_tasa_bcv ORDER BY fecha DESC LIMIT 1")->fetchColumn();
            $tasaActual = ($tasaVal && (float)$tasaVal > 0) ? (float)$tasaVal : 1.0000;

            $metodosCache = [];
            $cuentasIds = array_map(fn($row) => (int)$row['id'], $cuentas);
            $reportesPorCuenta = [];
            $cuotasPorCuenta   = [];

            if (!empty($cuentasIds)) {
                $inSql = implode(',', array_fill(0, count($cuentasIds), '?'));

                $stmtCuotas = $pdo->prepare("
                    SELECT *
                    FROM gm_cuentas_por_cobrar_cuotas
                    WHERE cuenta_id IN ($inSql)
                    ORDER BY numero_cuota ASC
                ");
                $stmtCuotas->execute($cuentasIds);
                foreach ($stmtCuotas->fetchAll(PDO::FETCH_ASSOC) as $qRow) {
                    $cid = (int)$qRow['cuenta_id'];
                    $cuotasPorCuenta[$cid][] = $qRow;
                }

                $stmtRep = $pdo->prepare("
                    SELECT *
                    FROM gm_pagos_cuotas
                    WHERE cuenta_id IN ($inSql)
                    ORDER BY cuota_numero ASC, id DESC
                ");
                $stmtRep->execute($cuentasIds);
                foreach ($stmtRep->fetchAll(PDO::FETCH_ASSOC) as $rep) {
                    $cid = (int)$rep['cuenta_id'];
                    $reportesPorCuenta[$cid][] = $rep;
                }
            }

            foreach ($cuentas as &$c) {
                $cid       = (int)$c['id'];
                $titularId = (int)$c['titular_id'];
                if (!isset($metodosCache[$titularId])) {
                    $metodosCache[$titularId] = self::obtenerMetodosCobroMedico($pdo, $titularId);
                }
                $c['tasa_bcv'] = $tasaActual;
                $c['debe_bs']  = round((float)$c['debe_usd'] * $tasaActual, 2);
                $c['haber_bs'] = round((float)$c['haber_usd'] * $tasaActual, 2);
                $c['saldo_bs'] = round((float)$c['saldo_usd'] * $tasaActual, 2);

                $cuotasDet = $cuotasPorCuenta[$cid] ?? [];
                $reps      = $reportesPorCuenta[$cid] ?? [];
                $infoCrono = self::construirCronogramaDesdeCuotas($c, $cuotasDet, $reps, $tasaActual);

                $c['cuotas_detalle']          = $cuotasDet;
                $c['cuotas_pagadas']          = max((int)($c['cuotas_pagadas'] ?? 0), $infoCrono['cuotas_pagadas_calc']);
                $c['cronograma_cuotas']       = $infoCrono['cronograma_cuotas'];
                $c['proxima_cuota_pendiente'] = $infoCrono['proxima_cuota_pendiente'];
                $c['reportes_pagos']          = $reps;
                $c['pagos_por_verificar']     = count(array_filter($reps, fn($r) => ($r['estatus'] ?? '') === 'por_verificar'));
                $c['metodos_cobro_medico']    = $metodosCache[$titularId];
                $c['metodos_cobro']           = $metodosCache[$titularId];
            }

            echo json_encode([
                "status"   => "success",
                "tasa_bcv" => $tasaActual,
                "total"    => count($cuentas),
                "data"     => $cuentas
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/finanzas/cuentas-por-cobrar/reportar-pago
     * Soporta:
     *  - Abono de cuota financiada (enviando cuenta_id > 0)
     *  - Prepago completo de cita de contado (enviando cita_id > 0 aunque cuenta_id sea 0)
     */
    public static function reportarPagoCuotaPaciente($input = null) {
        try {
            if ($input === null || !is_array($input) || empty($input)) {
                $raw = file_get_contents('php://input');
                $decoded = json_decode($raw, true);
                $input = (is_array($decoded) && !empty($decoded)) ? $decoded : $_POST;
            }

            $cuentaId   = (int)($input['cuenta_id'] ?? 0);
            $citaId     = (int)($input['cita_id'] ?? 0);
            $deudorId   = (int)($input['deudor_id'] ?? $input['paciente_id'] ?? 0);
            $cuotaNum   = max(1, (int)($input['cuota_numero'] ?? 1));
            $metodoPago = trim((string)($input['metodo_pago'] ?? 'Pago Móvil'));
            $bancoDest  = trim((string)($input['banco_destino'] ?? ''));
            $referencia = trim((string)($input['referencia'] ?? ''));
            $moneda     = strtoupper(trim((string)($input['moneda_pagada'] ?? 'USD')));
            $obsPac     = trim((string)($input['observaciones'] ?? ''));
            $fechaPago  = !empty($input['fecha_pago']) ? substr(trim((string)$input['fecha_pago']), 0, 10) : date('Y-m-d');

            if (($cuentaId <= 0 && $citaId <= 0) || $referencia === '') {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "La cuenta o cita y el número de referencia son obligatorios."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            FinanzaServicioController::asegurarEsquemaFinanciamientoYCobros($pdo);

            // Si viene desde una cita de contado sin cuenta_id previo, buscar o crear la cuenta 1/1
            if ($cuentaId <= 0 && $citaId > 0) {
                $stmtCita = $pdo->prepare("SELECT * FROM gm_citas WHERE id = :cid LIMIT 1");
                $stmtCita->execute([':cid' => $citaId]);
                $citaRow = $stmtCita->fetch(PDO::FETCH_ASSOC);

                if (!$citaRow) {
                    http_response_code(404);
                    echo json_encode(["status" => "error", "mensaje" => "Cita médica no encontrada."], JSON_UNESCAPED_UNICODE);
                    return;
                }

                $stmtExistCxc = $pdo->prepare("SELECT id FROM gm_cuentas_por_cobrar WHERE cita_id = :cid ORDER BY id DESC LIMIT 1");
                $stmtExistCxc->execute([':cid' => $citaId]);
                $cuentaId = (int)$stmtExistCxc->fetchColumn();

                if ($cuentaId <= 0) {
                    $montoCitaUsd = round((float)($citaRow['total_usd'] ?? $citaRow['monto_usd'] ?? $input['monto_usd'] ?? 0), 2);
                    if ($montoCitaUsd <= 0) {
                        http_response_code(400);
                        echo json_encode(["status" => "error", "mensaje" => "La cita no tiene un monto válido para prepagar."], JSON_UNESCAPED_UNICODE);
                        return;
                    }

                    $procDesc = trim((string)($citaRow['procedimiento'] ?? $citaRow['motivo'] ?? 'Consulta Médica'));
                    $cuentaId = self::crearCuentaPorCobrarConCuotas($pdo, [
                        'titular_id'        => (int)$citaRow['medico_id'],
                        'deudor_id'         => (int)$citaRow['paciente_id'],
                        'cita_id'           => $citaId,
                        'origen'            => 'prepago_cita',
                        'descripcion'       => 'Prepago Cita: ' . $procDesc,
                        'fecha_credito'     => date('Y-m-d'),
                        'fecha_cita'        => (string)($citaRow['fecha_cita'] ?? date('Y-m-d')),
                        'cantidad_cuotas'   => 1,
                        'frecuencia_cuotas' => 'contado',
                        'debe_usd'          => $montoCitaUsd,
                    ]);
                }
            }

            $stmtCxc = $pdo->prepare("SELECT * FROM gm_cuentas_por_cobrar WHERE id = :id LIMIT 1");
            $stmtCxc->execute([':id' => $cuentaId]);
            $cuenta = $stmtCxc->fetch(PDO::FETCH_ASSOC);

            if (!$cuenta) {
                http_response_code(404);
                echo json_encode(["status" => "error", "mensaje" => "Cuenta por pagar no encontrada."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $titularId   = (int)$cuenta['titular_id'];
            $deudorId    = $deudorId > 0 ? $deudorId : (int)$cuenta['deudor_id'];
            $totalCuotas = max(1, (int)($cuenta['cantidad_cuotas'] ?? 1));

            $chkDup = $pdo->prepare("
                SELECT id, estatus
                FROM gm_pagos_cuotas
                WHERE cuenta_id = :cid AND cuota_numero = :cnum AND estatus IN ('por_verificar', 'aprobado')
                LIMIT 1
            ");
            $chkDup->execute([':cid' => $cuentaId, ':cnum' => $cuotaNum]);
            $existente = $chkDup->fetch(PDO::FETCH_ASSOC);
            if ($existente) {
                $estadoTxt = ($existente['estatus'] === 'aprobado') ? 'ya fue aprobado' : 'ya está en revisión por el consultorio';
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "Este pago {$estadoTxt}."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $tasaVal = $pdo->query("SELECT tasa_usd FROM gm_tasa_bcv ORDER BY fecha DESC LIMIT 1")->fetchColumn();
            $tasaBcv = !empty($input['tasa_bcv']) && (float)$input['tasa_bcv'] > 0
                ? (float)$input['tasa_bcv']
                : (($tasaVal && (float)$tasaVal > 0) ? (float)$tasaVal : 1.0000);

            $montoUsd = (float)($input['monto_usd'] ?? 0);
            $montoBs  = (float)($input['monto_bs'] ?? 0);

            if ($montoUsd <= 0 && $montoBs > 0) {
                $montoUsd = round($montoBs / $tasaBcv, 2);
            } elseif ($montoBs <= 0 && $montoUsd > 0) {
                $montoBs = round($montoUsd * $tasaBcv, 2);
            } else {
                $montoUsd = round($montoUsd, 2);
                $montoBs  = round($montoBs, 2);
            }

            if ($montoUsd <= 0) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "Debe indicar un monto válido para el pago."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $comprobanteUrl = trim((string)($input['comprobante_url'] ?? ''));
            $dirUploads = __DIR__ . '/../../public/uploads/comprobantes';
            if (!is_dir($dirUploads)) {
                @mkdir($dirUploads, 0775, true);
            }

            if (!empty($_FILES['comprobante']['tmp_name']) && is_uploaded_file($_FILES['comprobante']['tmp_name'])) {
                $ext = strtolower(pathinfo($_FILES['comprobante']['name'], PATHINFO_EXTENSION)) ?: 'jpg';
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
                    $ext = 'jpg';
                }
                $nombreArchivo = 'comp_' . $cuentaId . '_c' . $cuotaNum . '_' . time() . '.' . $ext;
                if (move_uploaded_file($_FILES['comprobante']['tmp_name'], $dirUploads . '/' . $nombreArchivo)) {
                    $comprobanteUrl = self::obtenerBaseUrlPublica() . '/uploads/comprobantes/' . $nombreArchivo;
                }
            } elseif (!empty($input['comprobante_base64'])) {
                $b64 = (string)$input['comprobante_base64'];
                $ext = 'jpg';
                if (preg_match('/^data:image\/(\w+);base64,/', $b64, $m)) {
                    $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
                    $b64 = substr($b64, strpos($b64, ',') + 1);
                } elseif (preg_match('/^data:application\/pdf;base64,/', $b64)) {
                    $ext = 'pdf';
                    $b64 = substr($b64, strpos($b64, ',') + 1);
                }
                $bin = base64_decode($b64, true);
                if ($bin !== false && strlen($bin) > 50) {
                    $nombreArchivo = 'comp_' . $cuentaId . '_c' . $cuotaNum . '_' . time() . '.' . $ext;
                    if (@file_put_contents($dirUploads . '/' . $nombreArchivo, $bin)) {
                        $comprobanteUrl = self::obtenerBaseUrlPublica() . '/uploads/comprobantes/' . $nombreArchivo;
                    }
                }
            }

            $ins = $pdo->prepare("
                INSERT INTO gm_pagos_cuotas
                (cuenta_id, medico_id, paciente_id, cuota_numero, total_cuotas, fecha_pago, metodo_pago, banco_destino,
                 referencia, moneda_pagada, monto_usd, monto_bs, tasa_bcv, comprobante_url, observaciones_paciente, estatus)
                VALUES
                (:cid, :med, :pac, :cnum, :tc, :fpago, :met, :banco, :ref, :mon, :musd, :mbs, :tasa, :comp, :obs, 'por_verificar')
            ");
            $ins->execute([
                ':cid'   => $cuentaId,
                ':med'   => $titularId,
                ':pac'   => $deudorId,
                ':cnum'  => $cuotaNum,
                ':tc'    => $totalCuotas,
                ':fpago' => $fechaPago,
                ':met'   => $metodoPago,
                ':banco' => $bancoDest,
                ':ref'   => $referencia,
                ':mon'   => ($moneda === 'BS' || $moneda === 'VES') ? 'BS' : 'USD',
                ':musd'  => $montoUsd,
                ':mbs'   => $montoBs,
                ':tasa'  => $tasaBcv,
                ':comp'  => $comprobanteUrl,
                ':obs'   => $obsPac,
            ]);

            http_response_code(201);
            echo json_encode([
                "status"          => "success",
                "mensaje"         => $totalCuotas === 1
                    ? "Prepago de cita enviado. Queda en revisión por el consultorio."
                    : "Reporte de pago enviado (Cuota #{$cuotaNum}). Queda en revisión por el consultorio.",
                "reporte_id"      => (int)$pdo->lastInsertId(),
                "cuenta_id"       => $cuentaId,
                "comprobante_url" => $comprobanteUrl,
                "estatus"         => "por_verificar"
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * GET /api/finanzas/pagos-reportados
     */
    public static function listarPagosReportados() {
        try {
            $pdo = Database::conectar();
            FinanzaServicioController::asegurarEsquemaFinanciamientoYCobros($pdo);

            $condiciones = ["1=1"];
            $params = [];

            $titularFiltro = (int)($_GET['titular_id'] ?? $_GET['medico_id'] ?? 0);
            $deudorFiltro  = (int)($_GET['deudor_id'] ?? $_GET['paciente_id'] ?? 0);

            if ($titularFiltro > 0) {
                $condiciones[] = "r.medico_id = :med";
                $params[':med'] = $titularFiltro;
            }
            if ($deudorFiltro > 0) {
                $condiciones[] = "r.paciente_id = :pac";
                $params[':pac'] = $deudorFiltro;
            }
            if (!empty($_GET['cuenta_id'])) {
                $condiciones[] = "r.cuenta_id = :cid";
                $params[':cid'] = (int)$_GET['cuenta_id'];
            }
            if (!empty($_GET['estatus'])) {
                $condiciones[] = "r.estatus = :est";
                $params[':est'] = trim((string)$_GET['estatus']);
            }

            $whereSql = implode(" AND ", $condiciones);
            $stmt = $pdo->prepare("
                SELECT
                    r.*,
                    r.medico_id AS titular_id,
                    r.paciente_id AS deudor_id,
                    c.descripcion AS cuenta_descripcion,
                    CONCAT(p.nombre, ' ', p.apellido) AS paciente_nombre,
                    CONCAT(p.nombre, ' ', p.apellido) AS deudor_nombre,
                    p.cedula AS paciente_cedula
                FROM gm_pagos_cuotas r
                LEFT JOIN gm_cuentas_por_cobrar c ON r.cuenta_id = c.id
                LEFT JOIN gm_usuarios_extendidos p ON r.paciente_id = p.user_id
                WHERE $whereSql
                ORDER BY FIELD(r.estatus, 'por_verificar', 'aprobado', 'rechazado'), r.id DESC
            ");
            $stmt->execute($params);
            $lista = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                "status" => "success",
                "total"  => count($lista),
                "data"   => $lista
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/finanzas/cuentas-por-cobrar/validar-pago
     */
    public static function validarPagoCuota($input = null) {
        try {
            if ($input === null || !is_array($input) || empty($input)) {
                $raw = file_get_contents('php://input');
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && !empty($decoded)) {
                    $input = $decoded;
                } elseif (!empty($_POST)) {
                    $input = $_POST;
                } else {
                    $input = $_GET;
                }
            }

            $reporteId = (int)(
                $input['reporte_id']
                ?? $input['pago_id']
                ?? $input['cuota_pago_id']
                ?? $input['id']
                ?? 0
            );

            $accionRaw = strtolower(trim((string)(
                $input['accion']
                ?? $input['estatus']
                ?? $input['estado']
                ?? 'aprobar'
            )));

            if (in_array($accionRaw, ['aprobar', 'aprobado', 'approve', 'validar', 'validado', '1', 'true'], true)) {
                $accion = 'aprobar';
            } elseif (in_array($accionRaw, ['rechazar', 'rechazado', 'reject', 'denegar', '0', 'false'], true)) {
                $accion = 'rechazar';
            } else {
                $accion = '';
            }

            $motivo = trim((string)(
                $input['motivo_rechazo']
                ?? $input['motivo']
                ?? $input['observaciones']
                ?? ''
            ));

            if ($reporteId <= 0 || $accion === '') {
                http_response_code(400);
                echo json_encode([
                    "status"  => "error",
                    "mensaje" => "Parámetros inválidos para validar el pago."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $pdo = Database::conectar();
            FinanzaServicioController::asegurarEsquemaFinanciamientoYCobros($pdo);
            $pdo->beginTransaction();

            $stmtRep = $pdo->prepare("SELECT * FROM gm_pagos_cuotas WHERE id = :id LIMIT 1 FOR UPDATE");
            $stmtRep->execute([':id' => $reporteId]);
            $rep = $stmtRep->fetch(PDO::FETCH_ASSOC);

            if (!$rep) {
                $pdo->rollBack();
                http_response_code(404);
                echo json_encode(["status" => "error", "mensaje" => "Reporte de pago no encontrado."], JSON_UNESCAPED_UNICODE);
                return;
            }

            if (($rep['estatus'] ?? '') !== 'por_verificar') {
                $pdo->rollBack();
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "Este pago ya fue procesado anteriormente ({$rep['estatus']})."], JSON_UNESCAPED_UNICODE);
                return;
            }

            if ($accion === 'rechazar') {
                $updRech = $pdo->prepare("
                    UPDATE gm_pagos_cuotas
                    SET estatus = 'rechazado',
                        motivo_rechazo = :motivo,
                        fecha_validacion = NOW()
                    WHERE id = :id
                ");
                $updRech->execute([
                    ':motivo' => $motivo !== '' ? $motivo : 'Comprobante no verificado',
                    ':id'     => $reporteId
                ]);
                $pdo->commit();

                echo json_encode([
                    "status"  => "success",
                    "mensaje" => "Pago rechazado. El paciente podrá reportar nuevamente el comprobante."
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $cuentaId = (int)$rep['cuenta_id'];
            $stmtCxc = $pdo->prepare("SELECT * FROM gm_cuentas_por_cobrar WHERE id = :id LIMIT 1 FOR UPDATE");
            $stmtCxc->execute([':id' => $cuentaId]);
            $cuenta = $stmtCxc->fetch(PDO::FETCH_ASSOC);

            if (!$cuenta) {
                $pdo->rollBack();
                http_response_code(404);
                echo json_encode(["status" => "error", "mensaje" => "Cuenta por cobrar asociada no encontrada."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $montoUsd = round((float)$rep['monto_usd'], 2);
            $montoBs  = round((float)$rep['monto_bs'], 2);
            $tasaBcv  = (float)$rep['tasa_bcv'] > 0 ? (float)$rep['tasa_bcv'] : 1.0000;

            $debeActualUsd  = round((float)$cuenta['debe_usd'], 2);
            $haberActualUsd = round((float)$cuenta['haber_usd'], 2);
            $nuevoHaberUsd  = round(min($debeActualUsd, $haberActualUsd + $montoUsd), 2);
            $nuevoSaldoUsd  = round(max(0.0, $debeActualUsd - $nuevoHaberUsd), 2);
            $nuevoEstado    = ($nuevoSaldoUsd <= 0.009) ? 'saldada' : 'parcial';

            $syncCuotas = self::aplicarPagoACuotasDetalle(
                $pdo,
                $cuentaId,
                $montoUsd,
                (string)$rep['fecha_pago'],
                $reporteId,
                (int)$rep['cuota_numero']
            );

            $totalCuotas   = max(1, (int)($cuenta['cantidad_cuotas'] ?? $rep['total_cuotas'] ?? 1));
            $cuotasPagadas = max($syncCuotas['cuotas_pagadas'], (int)($cuenta['cuotas_pagadas'] ?? 0));
            if ($nuevoSaldoUsd <= 0.009) {
                $cuotasPagadas = $totalCuotas;
            }

            $updCxc = $pdo->prepare("
                UPDATE gm_cuentas_por_cobrar
                SET haber_usd = :haber,
                    saldo_usd = :saldo,
                    cuotas_pagadas = :cpag,
                    fecha_vencimiento = :fvenc,
                    estado = :estado
                WHERE id = :id
            ");
            $updCxc->execute([
                ':haber'  => $nuevoHaberUsd,
                ':saldo'  => $nuevoSaldoUsd,
                ':cpag'   => $cuotasPagadas,
                ':fvenc'  => $syncCuotas['proxima_vencimiento'],
                ':estado' => $nuevoEstado,
                ':id'     => $cuentaId,
            ]);

            $descBase    = trim((string)($cuenta['descripcion'] ?? 'Servicio médico'));
            $prefijoCuota = $totalCuotas === 1
                ? "Pago Completo"
                : "Cuota ({$rep['cuota_numero']}/{$totalCuotas})";
            $conceptoFin = "{$prefijoCuota} - {$descBase} - {$rep['metodo_pago']} Ref: {$rep['referencia']}";
            $citaId      = !empty($cuenta['cita_id']) ? (int)$cuenta['cita_id'] : null;

            $insFin = $pdo->prepare("
                INSERT INTO gm_finanzas
                (medico_id, paciente_id, cita_id, cuenta_cobrar_id, historia_id, fecha, concepto, debe, haber, saldo, debe_bs, haber_bs, saldo_bs, tasa_bcv)
                VALUES
                (:med, :pac, :cid, :cxcid, NULL, :fecha, :concepto, :debe, 0.00, :saldo, :debe_bs, 0.00, :saldo_bs, :tasa)
            ");
            $insFin->execute([
                ':med'      => (int)$cuenta['titular_id'],
                ':pac'      => (int)$cuenta['deudor_id'],
                ':cid'      => $citaId,
                ':cxcid'    => $totalCuotas === 1 ? null : $cuentaId,
                ':fecha'    => $rep['fecha_pago'],
                ':concepto' => mb_substr($conceptoFin, 0, 250),
                ':debe'     => $montoUsd,
                ':saldo'    => $montoUsd,
                ':debe_bs'  => $montoBs,
                ':saldo_bs' => $montoBs,
                ':tasa'     => $tasaBcv,
            ]);
            $finanzaId = (int)$pdo->lastInsertId();

            $updRep = $pdo->prepare("
                UPDATE gm_pagos_cuotas
                SET estatus = 'aprobado',
                    finanza_id = :fid,
                    fecha_validacion = NOW()
                WHERE id = :id
            ");
            $updRep->execute([
                ':fid' => $finanzaId,
                ':id'  => $reporteId,
            ]);

            $pdo->commit();

            echo json_encode([
                "status"          => "success",
                "mensaje"         => "Pago aprobado y acreditado en Finanzas.",
                "finanza_id"      => $finanzaId,
                "nuevo_saldo_usd" => $nuevoSaldoUsd,
                "nuevo_saldo_bs"  => round($nuevoSaldoUsd * $tasaBcv, 2)
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * POST /api/finanzas/cuentas-por-cobrar/abono
     */
    public static function registrarAbonoCuentaPorCobrar($input = null) {
        try {
            if ($input === null || !is_array($input) || empty($input)) {
                $input = json_decode(file_get_contents('php://input'), true) ?: [];
            }

            $cuentaId  = (int)($input['cuenta_id'] ?? $input['id'] ?? 0);
            $titularId = (int)($input['titular_id'] ?? $input['medico_id'] ?? 0);
            $deudorId  = (int)($input['deudor_id'] ?? $input['paciente_id'] ?? 0);
            $concepto  = trim((string)($input['concepto'] ?? 'Abono a cuenta por cobrar'));

            $pdo = Database::conectar();
            FinanzaServicioController::asegurarEsquemaFinanciamientoYCobros($pdo);

            $tasaVal = $pdo->query("SELECT tasa_usd FROM gm_tasa_bcv ORDER BY fecha DESC LIMIT 1")->fetchColumn();
            $tasaBcv = !empty($input['tasa_bcv']) && (float)$input['tasa_bcv'] > 0
                ? (float)$input['tasa_bcv']
                : (($tasaVal && (float)$tasaVal > 0) ? (float)$tasaVal : 1.0000);

            $montoUsd = (float)($input['monto_usd'] ?? $input['haber_usd'] ?? 0);
            $montoBs  = (float)($input['monto_bs'] ?? $input['haber_bs'] ?? 0);

            if ($montoUsd <= 0 && $montoBs > 0) {
                $montoUsd = round($montoBs / $tasaBcv, 2);
            } elseif ($montoBs <= 0 && $montoUsd > 0) {
                $montoBs = round($montoUsd * $tasaBcv, 2);
            } else {
                $montoUsd = round($montoUsd, 2);
                $montoBs  = round($montoBs, 2);
            }

            if ($montoUsd <= 0 || $montoBs <= 0) {
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "Debe indicar un monto válido para el abono."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $fechaMov = !empty($input['fecha']) ? substr(trim((string)$input['fecha']), 0, 10) : date('Y-m-d');

            $pdo->beginTransaction();

            $nuevoSaldoUsd = null;
            $nuevoSaldoBs  = null;
            $citaId        = null;

            if ($cuentaId > 0) {
                $stmtCxc = $pdo->prepare("SELECT * FROM gm_cuentas_por_cobrar WHERE id = :id LIMIT 1 FOR UPDATE");
                $stmtCxc->execute([':id' => $cuentaId]);
                $cuenta = $stmtCxc->fetch(PDO::FETCH_ASSOC);

                if (!$cuenta) {
                    $pdo->rollBack();
                    http_response_code(404);
                    echo json_encode(["status" => "error", "mensaje" => "Cuenta por cobrar no encontrada."], JSON_UNESCAPED_UNICODE);
                    return;
                }

                $titularId = $titularId > 0 ? $titularId : (int)$cuenta['titular_id'];
                $deudorId  = $deudorId > 0 ? $deudorId : (int)$cuenta['deudor_id'];
                $citaId    = !empty($cuenta['cita_id']) ? (int)$cuenta['cita_id'] : null;

                $debeActualUsd  = round((float)$cuenta['debe_usd'], 2);
                $haberActualUsd = round((float)$cuenta['haber_usd'], 2);
                $saldoActualUsd = round(max(0.0, $debeActualUsd - $haberActualUsd), 2);

                if ($montoUsd > ($saldoActualUsd + 0.01)) {
                    $pdo->rollBack();
                    http_response_code(400);
                    echo json_encode(["status" => "error", "mensaje" => "El abono excede el saldo pendiente de la cuenta por cobrar."], JSON_UNESCAPED_UNICODE);
                    return;
                }

                $nuevoHaberUsd = round($haberActualUsd + $montoUsd, 2);
                $nuevoSaldoUsd = round(max(0.0, $debeActualUsd - $nuevoHaberUsd), 2);
                $nuevoSaldoBs  = round($nuevoSaldoUsd * $tasaBcv, 2);
                $nuevoEstado   = ($nuevoSaldoUsd <= 0.009) ? 'saldada' : 'parcial';

                $syncCuotas = self::aplicarPagoACuotasDetalle($pdo, $cuentaId, $montoUsd, $fechaMov);

                $totalCuotas   = max(1, (int)($cuenta['cantidad_cuotas'] ?? 1));
                $cuotasPagadas = $syncCuotas['cuotas_pagadas'];
                if ($nuevoSaldoUsd <= 0.009) {
                    $cuotasPagadas = $totalCuotas;
                }

                $updCxc = $pdo->prepare("
                    UPDATE gm_cuentas_por_cobrar
                    SET haber_usd = :haber,
                        saldo_usd = :saldo,
                        cuotas_pagadas = :cpag,
                        fecha_vencimiento = :fvenc,
                        estado = :estado
                    WHERE id = :id
                ");
                $updCxc->execute([
                    ':haber'  => $nuevoHaberUsd,
                    ':saldo'  => $nuevoSaldoUsd,
                    ':cpag'   => $cuotasPagadas,
                    ':fvenc'  => $syncCuotas['proxima_vencimiento'],
                    ':estado' => $nuevoEstado,
                    ':id'     => $cuentaId,
                ]);
            }

            if ($titularId <= 0) {
                $pdo->rollBack();
                http_response_code(400);
                echo json_encode(["status" => "error", "mensaje" => "El campo titular_id es obligatorio."], JSON_UNESCAPED_UNICODE);
                return;
            }

            $conceptoFinal = (stripos($concepto, 'abono') === false)
                ? "Abono CxC: {$concepto}"
                : $concepto;

            $insFin = $pdo->prepare("
                INSERT INTO gm_finanzas
                (medico_id, paciente_id, cita_id, cuenta_cobrar_id, historia_id, fecha, concepto, debe, haber, saldo, debe_bs, haber_bs, saldo_bs, tasa_bcv)
                VALUES
                (:med, :pac, :cid, :cxcid, NULL, :fecha, :concepto, :debe, 0.00, :saldo, :debe_bs, 0.00, :saldo_bs, :tasa)
            ");
            $insFin->execute([
                ':med'      => $titularId,
                ':pac'      => $deudorId,
                ':cid'      => $citaId,
                ':cxcid'    => $cuentaId > 0 ? $cuentaId : null,
                ':fecha'    => $fechaMov,
                ':concepto' => $conceptoFinal,
                ':debe'     => $montoUsd,
                ':saldo'    => $montoUsd,
                ':debe_bs'  => $montoBs,
                ':saldo_bs' => $montoBs,
                ':tasa'     => $tasaBcv,
            ]);

            $finanzaId = (int)$pdo->lastInsertId();
            $pdo->commit();

            http_response_code(201);
            echo json_encode([
                "status"            => "success",
                "mensaje"           => "Abono registrado: sumado al Haber de Cuentas por Cobrar y al Debe de Finanzas.",
                "finanza_id"        => $finanzaId,
                "cuenta_id"         => $cuentaId,
                "monto_abonado_usd" => $montoUsd,
                "monto_abonado_bs"  => $montoBs,
                "nuevo_saldo_usd"   => $nuevoSaldoUsd,
                "nuevo_saldo_bs"    => $nuevoSaldoBs
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }
}