<?php
namespace App\Controllers;

use App\Config\Database;
use PDO;
use Exception;

class CitaColaCheckInService {

    /**
     * Asegura que existan las columnas y tablas necesarias para cola, check-in QR
     * y control de tiempos de atención.
     */
    public static function asegurarEsquemaCola(PDO $pdo): void {
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM gm_citas")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('tipo_cita', $cols, true)) {
                $pdo->exec("ALTER TABLE gm_citas ADD COLUMN tipo_cita VARCHAR(50) DEFAULT 'Hora Programada'");
            }
            if (!in_array('numero_llegada', $cols, true)) {
                $pdo->exec("ALTER TABLE gm_citas ADD COLUMN numero_llegada INT DEFAULT 0");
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
    }

    /**
     * Obtiene la paleta de colores dinámica configurada en gm_configuracion.
     */
    public static function obtenerPaletaTema(PDO $pdo): array {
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

    /**
     * Calcula el tiempo promedio de atención (en minutos) de un médico
     * a partir de los registros completados en gm_tiempo_atencion.
     */
    public static function obtenerPromedioAtencionMinutos(PDO $pdo, int $medicoId): float {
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

    /**
     * Calcula cuántos minutos le restan a la consulta que está actualmente 'en_consulta'.
     */
    public static function calcularTiempoRestanteConsultaActualMin(PDO $pdo, int $medicoId, string $fechaCita, float $promedioMin): float {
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

    /**
     * Determina la modalidad ('Orden de Llegada' o 'Hora Programada') de un calendario
     * para una fecha específica leyendo dias_config.
     */
    public static function detectarModalidadDia(?string $diasConfigJson, string $fechaCita): string {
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

    /**
     * Formatea una cantidad de segundos en HH:MM:SS.
     */
    public static function formatearDuracionSegundos(int $segundos): string {
        $seg = max(0, $segundos);
        $horas = str_pad((string)intdiv($seg, 3600), 2, '0', STR_PAD_LEFT);
        $minutos = str_pad((string)intdiv($seg % 3600, 60), 2, '0', STR_PAD_LEFT);
        $restante = str_pad((string)($seg % 60), 2, '0', STR_PAD_LEFT);
        return "{$horas}:{$minutos}:{$restante}";
    }

    /**
     * Inicia el registro de tiempo en gm_tiempo_atencion (evitando duplicados si ya está en_proceso).
     */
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

    /**
     * Detiene el cronómetro en gm_tiempo_atencion y guarda la duración en segundos.
     */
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

    /**
     * Lógica compartida de check-in en sala de espera por paciente_id o cédula.
     */
    public static function ejecutarCheckIn(PDO $pdo, int $medicoId, int $pacienteId = 0, string $cedula = ''): array {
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

    /**
     * POST /api/citas/check-in-qr
     */
    public static function checkInQr($input): void {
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

    /**
     * GET /marcar-llegada?medico_id=X o ?wpgm_marcar_llegada=1&medico_id=X
     */
    public static function renderizarCheckInWeb(): void {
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

    /**
     * POST /api/citas/iniciar-atencion
     */
    public static function iniciarAtencion($input): void {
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
}