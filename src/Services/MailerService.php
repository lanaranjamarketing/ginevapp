<?php
namespace App\Services;

use App\Config\Database;
use PDO;

class MailerService
{
    /**
     * Lee toda la configuración SMTP desde gm_configuracion.
     */
    public static function obtenerConfigSmtp(PDO $pdo): array
    {
        $stmt = $pdo->query("SELECT clave, valor FROM gm_configuracion WHERE clave LIKE 'smtp_%' OR clave = 'email_plantilla_otp'");
        $cfg = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $cfg[$row['clave']] = $row['valor'];
        }
        return $cfg;
    }

    /**
     * Envía un correo electrónico usando sockets SMTP nativos (SSL/TLS/Plain).
     */
    public static function enviarCorreo(string $destinatario, string $asunto, string $cuerpoHtml, ?array $overrideConfig = null): array
    {
        $pdo = Database::conectar();
        $cfg = $overrideConfig ?? self::obtenerConfigSmtp($pdo);

        $host       = trim($cfg['smtp_host'] ?? '');
        $port       = (int)($cfg['smtp_port'] ?? 465);
        $encryption = strtolower(trim($cfg['smtp_encryption'] ?? 'ssl'));
        $user       = trim($cfg['smtp_user'] ?? '');
        $pass       = (string)($cfg['smtp_pass'] ?? '');
        $fromEmail  = trim($cfg['smtp_from_email'] ?? $user);
        $fromName   = trim($cfg['smtp_from_name'] ?? 'GinevApp Sistema Médico');

        if ($host === '' || $port <= 0) {
            return ['ok' => false, 'error' => 'El servidor SMTP (smtp_host) no está configurado.'];
        }
        if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'El correo remitente (smtp_from_email) no es válido.'];
        }
        if (!filter_var($destinatario, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'El correo destinatario no es válido.'];
        }

        $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $context = stream_context_create([
            'ssl' => [
                'verify_peer'       => false,
                'verify_peer_name'  => false,
                'allow_self_signed' => true,
            ]
        ]);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
        if (!$socket) {
            return ['ok' => false, 'error' => "No se pudo conectar a $host:$port ($errstr)"];
        }

        stream_set_timeout($socket, 15);

        $readResponse = function () use ($socket): string {
            $data = '';
            while ($line = fgets($socket, 515)) {
                $data .= $line;
                if (isset($line[3]) && $line[3] === ' ') {
                    break;
                }
            }
            return $data;
        };

        $sendCommand = function (string $cmd) use ($socket, $readResponse): string {
            fwrite($socket, $cmd . "\r\n");
            return $readResponse();
        };

        $banner = $readResponse();
        if (strpos($banner, '220') !== 0) {
            fclose($socket);
            return ['ok' => false, 'error' => 'Respuesta inicial SMTP inválida: ' . trim($banner)];
        }

        $serverName = $_SERVER['SERVER_NAME'] ?? 'ginevapp.com';
        $ehlo = $sendCommand("EHLO " . $serverName);
        if (strpos($ehlo, '250') !== 0) {
            $sendCommand("HELO " . $serverName);
        }

        if ($encryption === 'tls') {
            $startTls = $sendCommand("STARTTLS");
            if (strpos($startTls, '220') !== 0) {
                fclose($socket);
                return ['ok' => false, 'error' => 'El servidor no aceptó STARTTLS: ' . trim($startTls)];
            }
            $cryptoOk = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if (!$cryptoOk) {
                fclose($socket);
                return ['ok' => false, 'error' => 'Fallo negociando cifrado TLS con el servidor SMTP.'];
            }
            $sendCommand("EHLO " . $serverName);
        }

        if ($user !== '' && $pass !== '') {
            $authRes = $sendCommand("AUTH LOGIN");
            if (strpos($authRes, '334') !== 0) {
                fclose($socket);
                return ['ok' => false, 'error' => 'AUTH LOGIN rechazado: ' . trim($authRes)];
            }
            $userRes = $sendCommand(base64_encode($user));
            if (strpos($userRes, '334') !== 0) {
                fclose($socket);
                return ['ok' => false, 'error' => 'Usuario SMTP rechazado: ' . trim($userRes)];
            }
            $passRes = $sendCommand(base64_encode($pass));
            if (strpos($passRes, '235') !== 0) {
                fclose($socket);
                return ['ok' => false, 'error' => 'Credenciales SMTP incorrectas: ' . trim($passRes)];
            }
        }

        $mailFrom = $sendCommand("MAIL FROM:<$fromEmail>");
        if (strpos($mailFrom, '250') !== 0) {
            fclose($socket);
            return ['ok' => false, 'error' => 'MAIL FROM rechazado: ' . trim($mailFrom)];
        }

        $rcptTo = $sendCommand("RCPT TO:<$destinatario>");
        if (strpos($rcptTo, '250') !== 0 && strpos($rcptTo, '251') !== 0) {
            fclose($socket);
            return ['ok' => false, 'error' => 'Destinatario rechazado: ' . trim($rcptTo)];
        }

        $dataCmd = $sendCommand("DATA");
        if (strpos($dataCmd, '354') !== 0) {
            fclose($socket);
            return ['ok' => false, 'error' => 'DATA rechazado: ' . trim($dataCmd)];
        }

        $encodedSubject = '=?UTF-8?B?' . base64_encode($asunto) . '?=';
        $encodedFromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';

        $headers = [
            "Date: " . date('r'),
            "From: $encodedFromName <$fromEmail>",
            "To: <$destinatario>",
            "Subject: $encodedSubject",
            "MIME-Version: 1.0",
            "Content-Type: text/html; charset=UTF-8",
            "Content-Transfer-Encoding: base64",
        ];

        $bodyEncoded = chunk_split(base64_encode($cuerpoHtml));
        $message = implode("\r\n", $headers) . "\r\n\r\n" . $bodyEncoded . "\r\n.";

        $sendRes = $sendCommand($message);
        $sendCommand("QUIT");
        fclose($socket);

        if (strpos($sendRes, '250') !== 0) {
            return ['ok' => false, 'error' => 'Error al confirmar envío del mensaje: ' . trim($sendRes)];
        }

        return ['ok' => true, 'mensaje' => 'Correo enviado correctamente.'];
    }
}