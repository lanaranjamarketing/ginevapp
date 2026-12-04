<?php
namespace App\Config;

use PDO;
use PDOException;
use Exception;

class Database {
    private static ?PDO $pdo = null;
    private static bool $collationsNormalizadas = false;
    private static bool $esquemaCitasVerificado = false;
    private static bool $esquemaFinanciamientoVerificado = false;
    private static bool $esquemaIdempotenciaVerificado = false;

    public static function conectar(): PDO {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $host = getenv('DB_HOST') ?: 'localhost';
        $db   = getenv('DB_NAME') ?: 'tu_base_de_datos';
        $user = getenv('DB_USER') ?: 'tu_usuario';
        $pass = getenv('DB_PASS') ?: 'tu_contrasena';

        try {
            $pdo = new PDO(
                "mysql:host=$host;dbname=$db;charset=utf8mb4",
                $user,
                $pass,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
            $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");

            if (!self::$collationsNormalizadas) {
                self::$collationsNormalizadas = true;
                self::normalizarCollationsGm($pdo);
            }

            if (!self::$esquemaCitasVerificado) {
                self::$esquemaCitasVerificado = true;
                self::verificarColumnaMontoCitas($pdo);
            }

            if (!self::$esquemaFinanciamientoVerificado) {
                self::$esquemaFinanciamientoVerificado = true;
                self::verificarEsquemaFinanciamientoYCobros($pdo);
            }

            if (!self::$esquemaIdempotenciaVerificado) {
                self::$esquemaIdempotenciaVerificado = true;
                self::verificarEsquemaIdempotencia($pdo);
            }

            self::$pdo = $pdo;
            return self::$pdo;
        } catch (PDOException $e) {
            echo json_encode(["error" => "Error de conexión: " . $e->getMessage()]);
            exit();
        }
    }

    private static function normalizarCollationsGm(PDO $pdo): void {
        try {
            $stmt = $pdo->query("
                SELECT TABLE_NAME
                FROM INFORMATION_SCHEMA.TABLES
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME LIKE 'gm\_%'
                  AND TABLE_COLLATION IS NOT NULL
                  AND TABLE_COLLATION <> 'utf8mb4_unicode_ci'
            ");
            $tablas = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($tablas as $fila) {
                $tabla = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$fila['TABLE_NAME']);
                if ($tabla !== '') {
                    $pdo->exec("ALTER TABLE `{$tabla}` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                }
            }
        } catch (Exception $e) {
            error_log("Aviso al normalizar collations en tablas gm_: " . $e->getMessage());
        }
    }

    private static function verificarColumnaMontoCitas(PDO $pdo): void {
        try {
            $stmtTabla = $pdo->query("SHOW TABLES LIKE 'gm_citas'");
            if ($stmtTabla && $stmtTabla->fetch()) {
                $columnasCitas = [
                    'total_usd'            => "ALTER TABLE `gm_citas` ADD COLUMN `total_usd` decimal(10,2) NOT NULL DEFAULT 0.00 AFTER `procedimiento`",
                    'es_financiado'        => "ALTER TABLE `gm_citas` ADD COLUMN `es_financiado` tinyint(1) NOT NULL DEFAULT 0 AFTER `total_usd`",
                    'monto_financiado_usd' => "ALTER TABLE `gm_citas` ADD COLUMN `monto_financiado_usd` decimal(10,2) NOT NULL DEFAULT 0.00 AFTER `es_financiado`",
                ];
                foreach ($columnasCitas as $columna => $sqlAlter) {
                    $stmtCol = $pdo->query("SHOW COLUMNS FROM `gm_citas` LIKE '{$columna}'");
                    if ($stmtCol && !$stmtCol->fetch()) {
                        $pdo->exec($sqlAlter);
                    }
                }
            }
        } catch (Exception $e) {
            error_log("Aviso al verificar columnas de monto en gm_citas: " . $e->getMessage());
        }
    }

    private static function obtenerColumnasTabla(PDO $pdo, string $tabla): array {
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$tabla}`");
        $cols = [];
        if ($stmt) {
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $cols[] = $row['Field'];
            }
        }
        return $cols;
    }

    private static function intervaloDiasFrecuencia(string $frecuencia): int {
        $f = mb_strtolower(trim($frecuencia), 'UTF-8');
        if (strpos($f, 'quincen') !== false || strpos($f, 'biweek') !== false) return 15;
        if (strpos($f, 'mensual') !== false || strpos($f, 'mes') !== false || strpos($f, 'month') !== false) return 30;
        if (strpos($f, 'diari') !== false || strpos($f, 'day') !== false) return 1;
        return 7;
    }

    private static function verificarEsquemaFinanciamientoYCobros(PDO $pdo): void {
        try {
            // 1. Verificar columnas de financiamiento en gm_servicios
            $stmtTablaServ = $pdo->query("SHOW TABLES LIKE 'gm_servicios'");
            if ($stmtTablaServ && $stmtTablaServ->fetch()) {
                $columnasServicios = [
                    'permite_financiamiento' => "ALTER TABLE `gm_servicios` ADD COLUMN `permite_financiamiento` tinyint(1) NOT NULL DEFAULT 0 AFTER `precio`",
                    'cantidad_cuotas'        => "ALTER TABLE `gm_servicios` ADD COLUMN `cantidad_cuotas` int(3) NOT NULL DEFAULT 1 AFTER `permite_financiamiento`",
                    'frecuencia_cuotas'      => "ALTER TABLE `gm_servicios` ADD COLUMN `frecuencia_cuotas` varchar(20) NOT NULL DEFAULT 'semanal' AFTER `cantidad_cuotas`",
                ];

                foreach ($columnasServicios as $columna => $sqlAlter) {
                    $stmtCol = $pdo->query("SHOW COLUMNS FROM `gm_servicios` LIKE '{$columna}'");
                    if ($stmtCol && !$stmtCol->fetch()) {
                        $pdo->exec($sqlAlter);
                    }
                }
            }

            // 2. Crear tabla cabecera limpia gm_cuentas_por_cobrar si no existe
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `gm_cuentas_por_cobrar` (
                    `id` mediumint(9) NOT NULL AUTO_INCREMENT,
                    `titular_id` bigint(20) NOT NULL DEFAULT 0,
                    `deudor_id` bigint(20) NOT NULL DEFAULT 0,
                    `cita_id` mediumint(9) DEFAULT NULL,
                    `servicio_id` mediumint(9) DEFAULT NULL,
                    `origen` varchar(20) NOT NULL DEFAULT 'portal',
                    `descripcion` varchar(255) NOT NULL DEFAULT '',
                    `fecha_credito` date NOT NULL,
                    `fecha_vencimiento` date NOT NULL,
                    `cantidad_cuotas` int(3) NOT NULL DEFAULT 1,
                    `cuotas_pagadas` int(3) NOT NULL DEFAULT 0,
                    `frecuencia_cuotas` varchar(20) NOT NULL DEFAULT 'semanal',
                    `debe_usd` decimal(12,2) NOT NULL DEFAULT 0.00,
                    `haber_usd` decimal(12,2) NOT NULL DEFAULT 0.00,
                    `saldo_usd` decimal(12,2) NOT NULL DEFAULT 0.00,
                    `estado` varchar(20) NOT NULL DEFAULT 'pendiente',
                    `fecha_creacion` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    INDEX `idx_cxc_titular_estado` (`titular_id`, `estado`),
                    INDEX `idx_cxc_deudor` (`deudor_id`),
                    INDEX `idx_cxc_cita` (`cita_id`),
                    INDEX `idx_cxc_vencimiento` (`fecha_vencimiento`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");

            // 3. Crear tabla detalle gm_cuentas_por_cobrar_cuotas
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `gm_cuentas_por_cobrar_cuotas` (
                    `id` mediumint(9) NOT NULL AUTO_INCREMENT,
                    `cuenta_id` mediumint(9) NOT NULL,
                    `titular_id` bigint(20) NOT NULL DEFAULT 0,
                    `deudor_id` bigint(20) NOT NULL DEFAULT 0,
                    `numero_cuota` int(3) NOT NULL DEFAULT 1,
                    `total_cuotas` int(3) NOT NULL DEFAULT 1,
                    `fecha_vencimiento` date NOT NULL,
                    `monto_cuota_usd` decimal(12,2) NOT NULL DEFAULT 0.00,
                    `monto_pagado_usd` decimal(12,2) NOT NULL DEFAULT 0.00,
                    `saldo_cuota_usd` decimal(12,2) NOT NULL DEFAULT 0.00,
                    `estado` varchar(20) NOT NULL DEFAULT 'pendiente',
                    `fecha_pago` date DEFAULT NULL,
                    `pago_cuota_id` mediumint(9) DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_cuenta_num_cuota` (`cuenta_id`, `numero_cuota`),
                    INDEX `idx_cuotas_titular_venc` (`titular_id`, `estado`, `fecha_vencimiento`),
                    INDEX `idx_cuotas_deudor` (`deudor_id`, `estado`),
                    CONSTRAINT `fk_cxc_cuotas_cabecera`
                        FOREIGN KEY (`cuenta_id`) REFERENCES `gm_cuentas_por_cobrar` (`id`)
                        ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");

            // 4. Migrar esquema antiguo de gm_cuentas_por_cobrar si aún conserva columnas viejas
            $colsActuales = self::obtenerColumnasTabla($pdo, 'gm_cuentas_por_cobrar');

            // 4.1 Renombrar medico_id -> titular_id y paciente_id -> deudor_id
            if (in_array('medico_id', $colsActuales, true) && !in_array('titular_id', $colsActuales, true)) {
                try { $pdo->exec("ALTER TABLE `gm_cuentas_por_cobrar` DROP INDEX `idx_cxc_medico_fecha`"); } catch (Exception $_) {}
                $pdo->exec("ALTER TABLE `gm_cuentas_por_cobrar` CHANGE COLUMN `medico_id` `titular_id` bigint(20) NOT NULL DEFAULT 0");
            }
            if (in_array('paciente_id', $colsActuales, true) && !in_array('deudor_id', $colsActuales, true)) {
                try { $pdo->exec("ALTER TABLE `gm_cuentas_por_cobrar` DROP INDEX `idx_cxc_paciente`"); } catch (Exception $_) {}
                $pdo->exec("ALTER TABLE `gm_cuentas_por_cobrar` CHANGE COLUMN `paciente_id` `deudor_id` bigint(20) NOT NULL DEFAULT 0");
            }

            $colsActuales = self::obtenerColumnasTabla($pdo, 'gm_cuentas_por_cobrar');

            // 4.2 Asegurar columnas requeridas antes de migrar datos
            $columnasRequeridas = [
                'origen'            => "ALTER TABLE `gm_cuentas_por_cobrar` ADD COLUMN `origen` varchar(20) NOT NULL DEFAULT 'portal' AFTER `servicio_id`",
                'fecha_credito'     => "ALTER TABLE `gm_cuentas_por_cobrar` ADD COLUMN `fecha_credito` date DEFAULT NULL AFTER `descripcion`",
                'cantidad_cuotas'   => "ALTER TABLE `gm_cuentas_por_cobrar` ADD COLUMN `cantidad_cuotas` int(3) NOT NULL DEFAULT 1 AFTER `fecha_vencimiento`",
                'cuotas_pagadas'    => "ALTER TABLE `gm_cuentas_por_cobrar` ADD COLUMN `cuotas_pagadas` int(3) NOT NULL DEFAULT 0 AFTER `cantidad_cuotas`",
                'frecuencia_cuotas' => "ALTER TABLE `gm_cuentas_por_cobrar` ADD COLUMN `frecuencia_cuotas` varchar(20) NOT NULL DEFAULT 'semanal' AFTER `cuotas_pagadas`",
                'debe_usd'          => "ALTER TABLE `gm_cuentas_por_cobrar` ADD COLUMN `debe_usd` decimal(12,2) NOT NULL DEFAULT 0.00 AFTER `frecuencia_cuotas`",
                'haber_usd'         => "ALTER TABLE `gm_cuentas_por_cobrar` ADD COLUMN `haber_usd` decimal(12,2) NOT NULL DEFAULT 0.00 AFTER `debe_usd`",
                'saldo_usd'         => "ALTER TABLE `gm_cuentas_por_cobrar` ADD COLUMN `saldo_usd` decimal(12,2) NOT NULL DEFAULT 0.00 AFTER `haber_usd`",
                'estado'            => "ALTER TABLE `gm_cuentas_por_cobrar` ADD COLUMN `estado` varchar(20) NOT NULL DEFAULT 'pendiente' AFTER `saldo_usd`",
                'fecha_creacion'    => "ALTER TABLE `gm_cuentas_por_cobrar` ADD COLUMN `fecha_creacion` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `estado`",
            ];
            foreach ($columnasRequeridas as $col => $sqlAlter) {
                if (!in_array($col, $colsActuales, true)) {
                    $pdo->exec($sqlAlter);
                }
            }

            $colsActuales = self::obtenerColumnasTabla($pdo, 'gm_cuentas_por_cobrar');

            // 4.3 Consolidar datos desde columnas heredadas hacia las columnas definitivas
            if (in_array('fecha', $colsActuales, true)) {
                $pdo->exec("UPDATE `gm_cuentas_por_cobrar` SET `fecha_credito` = COALESCE(`fecha_credito`, `fecha`, CURDATE()) WHERE `fecha_credito` IS NULL");
            } else {
                $pdo->exec("UPDATE `gm_cuentas_por_cobrar` SET `fecha_credito` = CURDATE() WHERE `fecha_credito` IS NULL");
            }
            $pdo->exec("UPDATE `gm_cuentas_por_cobrar` SET `fecha_vencimiento` = COALESCE(`fecha_vencimiento`, `fecha_credito`, CURDATE()) WHERE `fecha_vencimiento` IS NULL");

            if (in_array('concepto', $colsActuales, true)) {
                $pdo->exec("UPDATE `gm_cuentas_por_cobrar` SET `descripcion` = COALESCE(NULLIF(`descripcion`, ''), `concepto`, 'Servicio financiado') WHERE `descripcion` = '' OR `descripcion` IS NULL");
            }
            if (in_array('cuotas_semanales', $colsActuales, true)) {
                $pdo->exec("UPDATE `gm_cuentas_por_cobrar` SET `cantidad_cuotas` = GREATEST(`cantidad_cuotas`, `cuotas_semanales`, 1)");
            }
            if (in_array('debe', $colsActuales, true)) {
                $pdo->exec("UPDATE `gm_cuentas_por_cobrar` SET `debe_usd` = `debe` WHERE `debe_usd` = 0 AND `debe` > 0");
            }
            if (in_array('monto_total_usd', $colsActuales, true)) {
                $pdo->exec("UPDATE `gm_cuentas_por_cobrar` SET `debe_usd` = `monto_total_usd` WHERE `debe_usd` = 0 AND `monto_total_usd` > 0");
            }
            if (in_array('haber', $colsActuales, true)) {
                $pdo->exec("UPDATE `gm_cuentas_por_cobrar` SET `haber_usd` = `haber` WHERE `haber_usd` = 0 AND `haber` > 0");
            }
            if (in_array('saldo', $colsActuales, true)) {
                $pdo->exec("UPDATE `gm_cuentas_por_cobrar` SET `saldo_usd` = `saldo` WHERE `saldo_usd` = 0 AND `saldo` > 0");
            }
            if (in_array('saldo_pendiente_usd', $colsActuales, true)) {
                $pdo->exec("UPDATE `gm_cuentas_por_cobrar` SET `saldo_usd` = `saldo_pendiente_usd` WHERE `saldo_usd` = 0 AND `saldo_pendiente_usd` > 0");
            }
            $pdo->exec("UPDATE `gm_cuentas_por_cobrar` SET `saldo_usd` = GREATEST(0, ROUND(`debe_usd` - `haber_usd`, 2)) WHERE `debe_usd` > 0");

            if (in_array('estatus', $colsActuales, true)) {
                $pdo->exec("UPDATE `gm_cuentas_por_cobrar` SET `estado` = COALESCE(NULLIF(`estado`, ''), `estatus`, 'pendiente')");
            }
            $pdo->exec("UPDATE `gm_cuentas_por_cobrar` SET `estado` = 'saldada' WHERE `debe_usd` > 0 AND `saldo_usd` <= 0.009 AND `estado` <> 'anulada'");

            // 4.4 Poblar cuotas detalle en gm_cuentas_por_cobrar_cuotas para registros existentes que aún no tengan cuotas
            $stmtSinCuotas = $pdo->query("
                SELECT c.*
                FROM `gm_cuentas_por_cobrar` c
                LEFT JOIN `gm_cuentas_por_cobrar_cuotas` q ON q.`cuenta_id` = c.`id`
                WHERE q.`id` IS NULL AND c.`debe_usd` > 0
            ");
            if ($stmtSinCuotas) {
                $pendientesMigrar = $stmtSinCuotas->fetchAll(PDO::FETCH_ASSOC);
                $stmtInsCuota = $pdo->prepare("
                    INSERT IGNORE INTO `gm_cuentas_por_cobrar_cuotas`
                    (`cuenta_id`, `titular_id`, `deudor_id`, `numero_cuota`, `total_cuotas`, `fecha_vencimiento`, `monto_cuota_usd`, `monto_pagado_usd`, `saldo_cuota_usd`, `estado`, `fecha_pago`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmtUpdCab = $pdo->prepare("
                    UPDATE `gm_cuentas_por_cobrar`
                    SET `cuotas_pagadas` = ?, `fecha_vencimiento` = ?
                    WHERE `id` = ?
                ");

                foreach ($pendientesMigrar as $cab) {
                    $cuentaId    = intval($cab['id']);
                    $titularId   = intval($cab['titular_id']);
                    $deudorId    = intval($cab['deudor_id']);
                    $numCuotas   = max(1, intval($cab['cantidad_cuotas'] ?? 1));
                    $debeUsd     = round(floatval($cab['debe_usd']), 2);
                    $abonadoRest = round(floatval($cab['haber_usd']), 2);
                    $fechaBase   = !empty($cab['fecha_credito']) ? $cab['fecha_credito'] : date('Y-m-d');
                    $diasPaso    = self::intervaloDiasFrecuencia((string)($cab['frecuencia_cuotas'] ?? 'semanal'));
                    $cuotaBase   = round($debeUsd / $numCuotas, 2);

                    $pagadasCount = 0;
                    $proximaFechaVenc = $fechaBase;
                    $encontroProxima = false;

                    for ($i = 1; $i <= $numCuotas; $i++) {
                        $montoCuota = ($i === $numCuotas)
                            ? round($debeUsd - ($cuotaBase * ($numCuotas - 1)), 2)
                            : $cuotaBase;
                        $offsetDias = ($i - 1) * $diasPaso;
                        $fechaVenc  = date('Y-m-d', strtotime($fechaBase . " +{$offsetDias} days"));

                        $pagadoEsta = 0.00;
                        if ($abonadoRest > 0) {
                            $pagadoEsta = min($montoCuota, $abonadoRest);
                            $abonadoRest = round($abonadoRest - $pagadoEsta, 2);
                        }
                        $saldoEsta = max(0.00, round($montoCuota - $pagadoEsta, 2));

                        if ($saldoEsta <= 0.009) {
                            $estadoCuota = 'pagada';
                            $fechaPago = $fechaBase;
                            $pagadasCount++;
                        } else {
                            $estadoCuota = $pagadoEsta > 0 ? 'parcial' : 'pendiente';
                            $fechaPago = null;
                            if (!$encontroProxima) {
                                $proximaFechaVenc = $fechaVenc;
                                $encontroProxima = true;
                            }
                        }

                        if ($i === $numCuotas && !$encontroProxima) {
                            $proximaFechaVenc = $fechaVenc;
                        }

                        $stmtInsCuota->execute([
                            $cuentaId,
                            $titularId,
                            $deudorId,
                            $i,
                            $numCuotas,
                            $fechaVenc,
                            $montoCuota,
                            $pagadoEsta,
                            $saldoEsta,
                            $estadoCuota,
                            $fechaPago,
                        ]);
                    }

                    $stmtUpdCab->execute([$pagadasCount, $proximaFechaVenc, $cuentaId]);
                }
            }

            // 4.5 Eliminar columnas innecesarias o duplicadas de gm_cuentas_por_cobrar
            $columnasEliminar = [
                'finanza_id',
                'fecha',
                'concepto',
                'observaciones',
                'cuotas_semanales',
                'monto_cuota',
                'monto_cuota_usd',
                'monto_cuota_bs',
                'monto_total_usd',
                'monto_total_bs',
                'saldo_pendiente_usd',
                'saldo_pendiente_bs',
                'debe',
                'haber',
                'saldo',
                'debe_bs',
                'haber_bs',
                'saldo_bs',
                'tasa_bcv',
                'estatus',
                'url_pdf',
                'updated_at',
            ];

            $colsActuales = self::obtenerColumnasTabla($pdo, 'gm_cuentas_por_cobrar');
            foreach ($columnasEliminar as $colDrop) {
                if (in_array($colDrop, $colsActuales, true)) {
                    try {
                        $pdo->exec("ALTER TABLE `gm_cuentas_por_cobrar` DROP COLUMN `{$colDrop}`");
                    } catch (Exception $eDrop) {
                        error_log("Aviso al eliminar columna {$colDrop}: " . $eDrop->getMessage());
                    }
                }
            }

            // 4.6 Normalizar tipos NOT NULL y asegurar índices limpios en gm_cuentas_por_cobrar
            $pdo->exec("ALTER TABLE `gm_cuentas_por_cobrar` MODIFY COLUMN `fecha_credito` date NOT NULL");
            $pdo->exec("ALTER TABLE `gm_cuentas_por_cobrar` MODIFY COLUMN `fecha_vencimiento` date NOT NULL");
            $pdo->exec("ALTER TABLE `gm_cuentas_por_cobrar` MODIFY COLUMN `debe_usd` decimal(12,2) NOT NULL DEFAULT 0.00");
            $pdo->exec("ALTER TABLE `gm_cuentas_por_cobrar` MODIFY COLUMN `haber_usd` decimal(12,2) NOT NULL DEFAULT 0.00");
            $pdo->exec("ALTER TABLE `gm_cuentas_por_cobrar` MODIFY COLUMN `saldo_usd` decimal(12,2) NOT NULL DEFAULT 0.00");

            $stmtIdx = $pdo->query("SHOW INDEX FROM `gm_cuentas_por_cobrar`");
            $indicesExistentes = [];
            if ($stmtIdx) {
                while ($idxRow = $stmtIdx->fetch(PDO::FETCH_ASSOC)) {
                    $indicesExistentes[] = $idxRow['Key_name'];
                }
            }
            if (!in_array('idx_cxc_titular_estado', $indicesExistentes, true)) {
                $pdo->exec("ALTER TABLE `gm_cuentas_por_cobrar` ADD INDEX `idx_cxc_titular_estado` (`titular_id`, `estado`)");
            }
            if (!in_array('idx_cxc_deudor', $indicesExistentes, true)) {
                $pdo->exec("ALTER TABLE `gm_cuentas_por_cobrar` ADD INDEX `idx_cxc_deudor` (`deudor_id`)");
            }

            // 5. Asegurar también cita_id y servicio_id en gm_finanzas
            $stmtTablaFin = $pdo->query("SHOW TABLES LIKE 'gm_finanzas'");
            if ($stmtTablaFin && $stmtTablaFin->fetch()) {
                $columnasFinanzas = [
                    'cita_id'         => "ALTER TABLE `gm_finanzas` ADD COLUMN `cita_id` mediumint(9) DEFAULT NULL AFTER `historia_id`",
                    'servicio_id'     => "ALTER TABLE `gm_finanzas` ADD COLUMN `servicio_id` mediumint(9) DEFAULT NULL AFTER `cita_id`",
                    'facturado'       => "ALTER TABLE `gm_finanzas` ADD COLUMN `facturado` tinyint(1) NOT NULL DEFAULT 0",
                    'numero_factura'  => "ALTER TABLE `gm_finanzas` ADD COLUMN `numero_factura` varchar(50) DEFAULT NULL",
                    'url_factura_pdf' => "ALTER TABLE `gm_finanzas` ADD COLUMN `url_factura_pdf` varchar(500) DEFAULT NULL",
                ];
                foreach ($columnasFinanzas as $columna => $sqlAlter) {
                    $stmtCol = $pdo->query("SHOW COLUMNS FROM `gm_finanzas` LIKE '{$columna}'");
                    if ($stmtCol && !$stmtCol->fetch()) {
                        $pdo->exec($sqlAlter);
                    }
                }
            }
        } catch (Exception $e) {
            error_log("Aviso al verificar esquema de financiamiento y cuentas por cobrar: " . $e->getMessage());
        }
    }

    private static function verificarEsquemaIdempotencia(PDO $pdo): void {
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `gm_idempotency_keys` (
                    `id` bigint(20) NOT NULL AUTO_INCREMENT,
                    `client_uuid` varchar(100) NOT NULL,
                    `metodo` varchar(10) NOT NULL,
                    `endpoint` varchar(255) NOT NULL,
                    `estado` varchar(20) NOT NULL DEFAULT 'en_proceso',
                    `http_code` int(4) NOT NULL DEFAULT 200,
                    `response_body` longtext DEFAULT NULL,
                    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_idempotency_req` (`client_uuid`, `metodo`, `endpoint`),
                    INDEX `idx_idempotency_created` (`created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
        } catch (Exception $e) {
            error_log("Aviso al verificar tabla gm_idempotency_keys: " . $e->getMessage());
        }
    }
}