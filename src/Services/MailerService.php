<?php
namespace App\Services;

use App\Config\Database;
use PDO;

class MailerService
{
    /**
     * Devuelve el catálogo de plantillas HTML predeterminadas por evento.
     */
    public static function plantillasHtmlDefecto(): array
    {
        return [
            'email_plantilla_otp' => [
                'titulo'    => 'Código de Verificación (OTP)',
                'asunto'    => 'Tu código de acceso a GinevApp: {codigo}',
                'variables' => ['{nombre}', '{codigo}'],
                'html'      => <<<HTML
<div style="font-family:'Segoe UI',Arial,sans-serif;max-width:560px;margin:auto;background:#ffffff;border:1px solid #f3d8e3;border-radius:14px;overflow:hidden;">
  <div style="background:#4A0E2E;padding:22px 28px;text-align:center;">
    <h1 style="color:#ffffff;margin:0;font-size:20px;letter-spacing:0.5px;">GinevApp Sistema Médico</h1>
  </div>
  <div style="padding:28px;color:#2D1422;">
    <p style="margin-top:0;font-size:15px;">Hola <strong>{nombre}</strong>,</p>
    <p style="font-size:14px;line-height:1.6;color:#523645;">Usa el siguiente código de un solo uso para verificar tu identidad e ingresar a la plataforma:</p>
    <div style="background:#FDF6F8;border:1px dashed #C2186B;border-radius:10px;padding:18px;text-align:center;margin:22px 0;">
      <span style="font-size:28px;font-weight:bold;letter-spacing:6px;color:#C2186B;">{codigo}</span>
    </div>
    <p style="font-size:12px;color:#7A5C6B;margin-bottom:0;">Este código expira en 10 minutos. Si no solicitaste este acceso, ignora este mensaje.</p>
  </div>
</div>
HTML
            ],
            'email_plantilla_bienvenida_medico' => [
                'titulo'    => 'Bienvenida / Aprobación de Médico',
                'asunto'    => '¡Bienvenido(a) a GinevApp, Dr(a). {nombre}!',
                'variables' => ['{nombre}', '{especialidad}', '{whatsapp}'],
                'html'      => <<<HTML
<div style="font-family:'Segoe UI',Arial,sans-serif;max-width:560px;margin:auto;background:#ffffff;border:1px solid #f3d8e3;border-radius:14px;overflow:hidden;">
  <div style="background:#4A0E2E;padding:22px 28px;text-align:center;">
    <h1 style="color:#ffffff;margin:0;font-size:20px;">GinevApp • Red Médica</h1>
  </div>
  <div style="padding:28px;color:#2D1422;">
    <h2 style="color:#C2186B;margin-top:0;font-size:18px;">¡Tu perfil profesional ha sido activado!</h2>
    <p style="font-size:14px;line-height:1.6;color:#523645;">Estimado(a) <strong>Dr(a). {nombre}</strong> ({especialidad}), nos complace darte la bienvenida a nuestra plataforma de gestión médica.</p>
    <div style="background:#FDF6F8;border-left:4px solid #C2186B;padding:14px 16px;border-radius:8px;margin:18px 0;font-size:13px;">
      <strong>Acceso rápido sin contraseña:</strong><br>
      Ingresa con tu número de WhatsApp registrado: <strong>{whatsapp}</strong>
    </div>
    <p style="font-size:13px;color:#7A5C6B;margin-bottom:0;">Ya puedes configurar tus sedes, horarios de consulta y servicios desde tu panel.</p>
  </div>
</div>
HTML
            ],
            'email_plantilla_cita_confirmada' => [
                'titulo'    => 'Confirmación de Cita Médica',
                'asunto'    => 'Cita Confirmada • {fecha} a las {hora}',
                'variables' => ['{nombre}', '{medico}', '{especialidad}', '{fecha}', '{hora}', '{sede}'],
                'html'      => <<<HTML
<div style="font-family:'Segoe UI',Arial,sans-serif;max-width:560px;margin:auto;background:#ffffff;border:1px solid #f3d8e3;border-radius:14px;overflow:hidden;">
  <div style="background:#4A0E2E;padding:22px 28px;text-align:center;">
    <h1 style="color:#ffffff;margin:0;font-size:20px;">Confirmación de Cita Médica</h1>
  </div>
  <div style="padding:28px;color:#2D1422;">
    <p style="margin-top:0;font-size:15px;">Hola <strong>{nombre}</strong>,</p>
    <p style="font-size:14px;color:#523645;">Tu consulta médica ha quedado agendada con los siguientes detalles:</p>
    <table style="width:100%;border-collapse:collapse;margin:18px 0;font-size:13px;background:#FDF6F8;border-radius:10px;">
      <tr><td style="padding:10px 14px;color:#7A5C6B;">Especialista:</td><td style="padding:10px 14px;font-weight:bold;">{medico} ({especialidad})</td></tr>
      <tr><td style="padding:10px 14px;color:#7A5C6B;">Fecha y Hora:</td><td style="padding:10px 14px;font-weight:bold;color:#C2186B;">{fecha} • {hora}</td></tr>
      <tr><td style="padding:10px 14px;color:#7A5C6B;">Sede:</td><td style="padding:10px 14px;font-weight:bold;">{sede}</td></tr>
    </table>
    <p style="font-size:12px;color:#7A5C6B;margin-bottom:0;">Te recomendamos llegar 15 minutos antes de tu hora programada.</p>
  </div>
</div>
HTML
            ],
            'email_plantilla_documento_medico' => [
                'titulo'    => 'Envío de Informe / Récipe Médico',
                'asunto'    => 'Tu documento médico de consulta • {fecha}',
                'variables' => ['{nombre}', '{medico}', '{fecha}', '{enlace_pdf}'],
                'html'      => <<<HTML
<div style="font-family:'Segoe UI',Arial,sans-serif;max-width:560px;margin:auto;background:#ffffff;border:1px solid #f3d8e3;border-radius:14px;overflow:hidden;">
  <div style="background:#4A0E2E;padding:22px 28px;text-align:center;">
    <h1 style="color:#ffffff;margin:0;font-size:20px;">Documento Clínico Disponible</h1>
  </div>
  <div style="padding:28px;color:#2D1422;">
    <p style="margin-top:0;font-size:15px;">Hola <strong>{nombre}</strong>,</p>
    <p style="font-size:14px;line-height:1.6;color:#523645;">El <strong>{medico}</strong> ha emitido tu informe y/o indicaciones médicas correspondientes a tu consulta del <strong>{fecha}</strong>.</p>
    <div style="text-align:center;margin:24px 0;">
      <a href="{enlace_pdf}" style="background:#C2186B;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:8px;font-weight:bold;font-size:14px;display:inline-block;">Descargar Documento PDF</a>
    </div>
    <p style="font-size:12px;color:#7A5C6B;margin-bottom:0;">También puedes consultar todo tu historial en cualquier momento desde tu Portal de Paciente en GinevApp.</p>
  </div>
</div>
HTML
            ],
        ];
    }

    /**
     * Lee toda la configuración SMTP y plantillas de correo desde gm_configuracion.
     */
    public static function obtenerConfigSmtp(PDO $pdo): array
    {
        $stmt = $pdo->query("SELECT clave, valor FROM gm_configuracion WHERE clave LIKE 'smtp_%' OR clave LIKE 'email_%'");
        $cfg = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $cfg[$row['clave']] = $row['valor'];
        }
        return $cfg;
    }

    /**
     * Envía un correo renderizando una plantilla HTML almacenada en gm_configuracion.
     */
    public static function enviarConPlantilla(string $destinatario, string $clavePlantilla, array $variables = [], ?array $overrideConfig = null): array
    {
        $pdo = Database::conectar();
        $cfg = $overrideConfig ?? self::obtenerConfigSmtp($pdo);
        $defectos = self::plantillasHtmlDefecto();

        $asunto = trim($cfg[$clavePlantilla . '_asunto'] ?? ($defectos[$clavePlantilla]['asunto'] ?? 'Notificación GinevApp'));
        $html   = trim($cfg[$clavePlantilla] ?? ($defectos[$clavePlantilla]['html'] ?? ''));

        foreach ($variables as $tag => $valor) {
            $asunto = str_replace($tag, (string)$valor, $asunto);
            $html   = str_replace($tag, (string)$valor, $html);
        }

        return self::enviarCorreo($destinatario, $asunto, $html, $cfg);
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