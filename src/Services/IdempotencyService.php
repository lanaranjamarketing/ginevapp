<?php
namespace App\Services;

use App\Config\Database;
use PDO;
use Throwable;

class IdempotencyService {
    private static bool $iniciado = false;
    private static ?string $uuidActual = null;
    private static ?string $endpointActual = null;
    private static ?string $metodoActual = null;
    private static bool $respuestaPersistida = false;

    /**
     * Extrae el client_uuid desde JSON, POST o cabecera HTTP X-Client-UUID.
     */
    public static function extraerClientUuid(array $input): ?string {
        $candidato = $input['client_uuid']
            ?? $_POST['client_uuid']
            ?? $_SERVER['HTTP_X_CLIENT_UUID']
            ?? $_SERVER['HTTP_X_IDEMPOTENCY_KEY']
            ?? null;

        if (!is_string($candidato)) {
            return null;
        }

        $uuid = trim($candidato);
        if ($uuid === '' || strlen($uuid) > 100) {
            return null;
        }

        return $uuid;
    }

    /**
     * Intercepta peticiones de escritura con client_uuid antes de ejecutar el controlador.
     */
    public static function interceptar(string $method, string $uri, array $input): void {
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return;
        }

        $uuid = self::extraerClientUuid($input);
        if ($uuid === null) {
            return;
        }

        try {
            $pdo = Database::conectar();

            // Limpieza probabilística (2% de las peticiones) de llaves mayores a 30 días
            if (mt_rand(1, 50) === 1) {
                $pdo->exec("DELETE FROM `gm_idempotency_keys` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL 30 DAY)");
            }

            // 1. Verificar si ya existe un registro para este client_uuid + método + endpoint
            $stmt = $pdo->prepare("
                SELECT `estado`, `http_code`, `response_body`, `updated_at`
                FROM `gm_idempotency_keys`
                WHERE `client_uuid` = :uuid AND `metodo` = :metodo AND `endpoint` = :endpoint
                LIMIT 1
            ");
            $stmt->execute([
                ':uuid'     => $uuid,
                ':metodo'   => $method,
                ':endpoint' => $uri,
            ]);
            $existente = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($existente) {
                if ($existente['estado'] === 'completado' && !empty($existente['response_body'])) {
                    if (ob_get_length()) {
                        ob_clean();
                    }
                    header('Content-Type: application/json; charset=utf-8');
                    header('X-Idempotent-Replay: true');
                    http_response_code((int)($existente['http_code'] ?: 200));
                    echo $existente['response_body'];
                    exit;
                }

                // Si lleva más de 45 segundos "en_proceso" (proceso caído), permitir reprocesar
                $edadSegundos = time() - strtotime((string)$existente['updated_at']);
                if ($existente['estado'] === 'en_proceso' && $edadSegundos < 45) {
                    if (ob_get_length()) {
                        ob_clean();
                    }
                    header('Content-Type: application/json; charset=utf-8');
                    http_response_code(409);
                    echo json_encode([
                        'status'  => 'processing',
                        'mensaje' => 'Esta operación ya se está procesando. Reintente en unos segundos.',
                    ], JSON_UNESCAPED_UNICODE);
                    exit;
                }

                // Actualizar bloqueo para reproceso limpio
                $upd = $pdo->prepare("
                    UPDATE `gm_idempotency_keys`
                    SET `estado` = 'en_proceso', `updated_at` = NOW()
                    WHERE `client_uuid` = :uuid AND `metodo` = :metodo AND `endpoint` = :endpoint
                ");
                $upd->execute([
                    ':uuid'     => $uuid,
                    ':metodo'   => $method,
                    ':endpoint' => $uri,
                ]);
            } else {
                // Insertar candado atómico
                $ins = $pdo->prepare("
                    INSERT INTO `gm_idempotency_keys` (`client_uuid`, `metodo`, `endpoint`, `estado`)
                    VALUES (:uuid, :metodo, :endpoint, 'en_proceso')
                ");
                $ins->execute([
                    ':uuid'     => $uuid,
                    ':metodo'   => $method,
                    ':endpoint' => $uri,
                ]);
            }

            self::$iniciado = true;
            self::$uuidActual = $uuid;
            self::$metodoActual = $method;
            self::$endpointActual = $uri;

            // Registrar callback al finalizar el script para capturar la respuesta del controlador
            register_shutdown_function([self::class, 'finalizarCaptura']);
        } catch (Throwable $e) {
            // Si falla el almacén de idempotencia, no bloquear la operación clínica
            error_log('Aviso IdempotencyService::interceptar: ' . $e->getMessage());
        }
    }

    /**
     * Captura la salida generada por el controlador y la persiste si fue exitosa (2xx).
     */
    public static function finalizarCaptura(): void {
        if (!self::$iniciado || self::$respuestaPersistida || self::$uuidActual === null) {
            return;
        }
        self::$respuestaPersistida = true;

        try {
            $pdo = Database::conectar();
            $statusCode = http_response_code();
            if ($statusCode === false || $statusCode === 0) {
                $statusCode = 200;
            }

            $body = ob_get_length() !== false ? (string)ob_get_contents() : '';
            $decoded = json_decode($body, true);

            // Determinar si la operación fue exitosa tanto por código HTTP como por payload JSON
            $esErrorLogico = is_array($decoded)
                && isset($decoded['status'])
                && in_array(strtolower((string)$decoded['status']), ['error', 'fail', 'failed'], true);

            if ($statusCode >= 200 && $statusCode < 300 && !$esErrorLogico && $body !== '') {
                $upd = $pdo->prepare("
                    UPDATE `gm_idempotency_keys`
                    SET `estado` = 'completado',
                        `http_code` = :code,
                        `response_body` = :body,
                        `updated_at` = NOW()
                    WHERE `client_uuid` = :uuid AND `metodo` = :metodo AND `endpoint` = :endpoint
                ");
                $upd->execute([
                    ':code'     => $statusCode,
                    ':body'     => $body,
                    ':uuid'     => self::$uuidActual,
                    ':metodo'   => self::$metodoActual,
                    ':endpoint' => self::$endpointActual,
                ]);
            } else {
                // Si hubo error de validación o error 500, liberar la llave para permitir reintentos
                self::liberarLlaveActual();
            }
        } catch (Throwable $e) {
            error_log('Aviso IdempotencyService::finalizarCaptura: ' . $e->getMessage());
        }
    }

    /**
     * Libera el bloqueo si ocurre una excepción no controlada antes de terminar.
     */
    public static function liberarLlaveActual(): void {
        if (!self::$iniciado || self::$uuidActual === null) {
            return;
        }
        try {
            $pdo = Database::conectar();
            $del = $pdo->prepare("
                DELETE FROM `gm_idempotency_keys`
                WHERE `client_uuid` = :uuid AND `metodo` = :metodo AND `endpoint` = :endpoint AND `estado` = 'en_proceso'
            ");
            $del->execute([
                ':uuid'     => self::$uuidActual,
                ':metodo'   => self::$metodoActual,
                ':endpoint' => self::$endpointActual,
            ]);
        } catch (Throwable $_) {
        }
    }
}