<?php
namespace App\Controllers;

use App\Config\Database;
use PDO;
use Exception;

class CitaMarketplaceService {

    /**
     * Normaliza una ruta o nombre de archivo de avatar hacia una URL pública HTTPS válida.
     */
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

    /**
     * Lee todos los pares clave => valor de gm_medico_meta buscando por cualquier ID asociado
     * al médico (tanto user_id ej. 1001/1004 como el id de gm_usuarios_extendidos ej. 1/12).
     */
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
     * Obtiene el listado público de médicos activos para el Marketplace de Servicios,
     * consolidando datos reales de gm_usuarios_extendidos, wp_users, gm_medico_meta,
     * gm_sedes, gm_calendarios y gm_servicios.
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

                // Candidatos de ID (user_id como 1001/1004 y id de tabla como 1/12)
                $idsCandidatos = array_values(array_unique(array_filter([$uid, $rowId], static fn($v) => $v > 0)));
                $placeholdersIds = implode(',', array_fill(0, count($idsCandidatos), '?'));

                // Leer metadatos enriquecidos desde gm_medico_meta usando ambos IDs
                $meta = self::obtenerMetaMedico($pdo, $idsCandidatos);

                // Nombre y apellido reales (gm_usuarios_extendidos -> gm_medico_meta -> wp_users)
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

                // Evitar confundir la columna 'estado' de estatus ('activo'/'inactivo') con el estado geográfico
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

                // Fuente A: gm_medico_meta -> sedes_multiples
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

                // Fuente B: Tabla dedicada gm_sedes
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

                // Fuente C: gm_configuracion -> sedes_medico_{id}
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

                // Calendario principal y respaldo de sedes desde dias_config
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

                // Servicios y combos activos (buscando por user_id e id de tabla)
                $stmtServ = $pdo->prepare("
                    SELECT *
                    FROM gm_servicios
                    WHERE medico_id IN ($placeholdersIds)
                      AND (estado IS NULL OR TRIM(LOWER(estado)) != 'inactivo')
                    ORDER BY CASE WHEN LOWER(TRIM(tipo)) = 'combo' THEN 0 ELSE 1 END, nombre_servicio ASC
                ");
                $stmtServ->execute($idsCandidatos);
                $servicios = $stmtServ->fetchAll(PDO::FETCH_ASSOC);

                // Avatar real (gm_medico_meta -> gm_usuarios_extendidos -> gm_configuracion)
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

                // Especialidad con respaldo en 'ocupacion' de gm_usuarios_extendidos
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