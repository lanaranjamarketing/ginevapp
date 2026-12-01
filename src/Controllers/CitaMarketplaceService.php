<?php
namespace App\Controllers;

use App\Config\Database;
use PDO;
use Exception;

class CitaMarketplaceService {

    /**
     * Obtiene el listado público de médicos activos para el Marketplace de Servicios,
     * incluyendo sus sedes (desde gm_sedes, gm_configuracion, dias_config o perfil),
     * su calendario principal, avatar y catálogo de servicios/combos activos.
     */
    public static function listarMarketplace(): void {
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