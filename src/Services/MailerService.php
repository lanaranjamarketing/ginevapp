<?php
namespace App\Services;

use App\Config\Database;
use PDO;
use Throwable;

class MailerService
{
    public static function plantillasHtmlDefecto(): array
    {
        return [
            'email_plantilla_otp' => [
                'titulo'    => 'Código de Verificación (OTP)',
                'variables' => ['{nombre}', '{codigo}'],
                'asunto'    => 'Tu código de acceso a GinevApp: {codigo}',
                'html'      => '<div style="font-family: \'Segoe UI\', Arial, sans-serif; max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #f2d5e3; border-radius: 14px; overflow: hidden;">
  <div style="background: #9e1b5c; padding: 24px; text-align: center; color: #ffffff;">
    <h2 style="margin: 0; font-size: 20px;">GinevApp Sistema Médico</h2>
    <p style="margin: 4px 0 0; font-size: 13px; opacity: 0.9;">Verificación de Seguridad</p>
  </div>
  <div style="padding: 28px 24px; color: #333333; line-height: 1.6;">
    <p style="margin-top: 0;">Hola, <strong>{nombre}</strong>:</p>
    <p>Usa el siguiente código temporal para validar tu acceso:</p>
    <div style="background: #fdf2f7; border: 1px dashed #c81d72; border-radius: 10px; padding: 16px; text-align: center; margin: 20px 0;">
      <span style="font-size: 30px; font-weight: bold; letter-spacing: 6px; color: #9e1b5c;">{codigo}</span>
    </div>
    <p style="font-size: 12px; color: #777777;">Este código expira en 5 minutos. Si no solicitaste este acceso, ignora este mensaje.</p>
  </div>
</div>',
            ],
            'email_plantilla_bienvenida_medico' => [
                'titulo'    => 'Bienvenida / Aprobación de Médico',
                'variables' => ['{nombre}', '{especialidad}', '{whatsapp}'],
                'asunto'    => '¡Bienvenido a GinevApp, Dr(a). {nombre}!',
                'html'      => '<div style="font-family: \'Segoe UI\', Arial, sans-serif; max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #f2d5e3; border-radius: 14px; overflow: hidden;">
  <div style="background: #9e1b5c; padding: 24px; text-align: center; color: #ffffff;">
    <h2 style="margin: 0; font-size: 20px;">¡Cuenta Médica Activada!</h2>
  </div>
  <div style="padding: 28px 24px; color: #333333; line-height: 1.6;">
    <p>Estimado(a) <strong>Dr(a). {nombre}</strong> ({especialidad}):</p>
    <p>Tu perfil profesional ha sido verificado en <strong>GinevApp</strong>. Ya puedes ingresar con tu WhatsApp registrado (<strong>{whatsapp}</strong>) para configurar tu agenda y atender pacientes.</p>
  </div>
</div>',
            ],
            'email_plantilla_cita_confirmada' => [
                'titulo'    => 'Confirmación de Cita Médica',
                'variables' => ['{nombre}', '{medico}', '{especialidad}', '{fecha}', '{hora}', '{sede}'],
                'asunto'    => 'Confirmación de Cita Médica - {fecha} a las {hora}',
                'html'      => '<div style="font-family: \'Segoe UI\', Arial, sans-serif; max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #f2d5e3; border-radius: 14px; overflow: hidden;">
  <div style="background: #9e1b5c; padding: 24px; text-align: center; color: #ffffff;">
    <h2 style="margin: 0; font-size: 20px;">Cita Médica Confirmada</h2>
  </div>
  <div style="padding: 28px 24px; color: #333333; line-height: 1.6;">
    <p>Hola, <strong>{nombre}</strong>:</p>
    <p>Tu cita ha sido agendada con éxito:</p>
    <ul>
      <li><strong>Especialista:</strong> {medico} ({especialidad})</li>
      <li><strong>Fecha y Hora:</strong> {fecha} — {hora}</li>
      <li><strong>Ubicación:</strong> {sede}</li>
    </ul>
  </div>
</div>',
            ],
            'email_plantilla_documento_medico' => [
                'titulo'    => 'Envío de Informe / Récipe Médico',
                'variables' => ['{nombre}', '{medico}', '{fecha}', '{enlace_pdf}'],
                'asunto'    => 'Informe y Récipe Médico - {medico}',
                'html'      => '<div style="font-family: \'Segoe UI\', Arial, sans-serif; max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #f2d5e3; border-radius: 14px; overflow: hidden;">
  <div style="background: #9e1b5c; padding: 24px; text-align: center; color: #ffffff;">
    <h2 style="margin: 0; font-size: 20px;">Documentos de Consulta Médica</h2>
  </div>
  <div style="padding: 28px 24px; color: #333333; line-height: 1.6;">
    <p>Hola, <strong>{nombre}</strong>:</p>
    <p>El/La <strong>{medico}</strong> ha emitido los documentos correspondientes a tu consulta del <strong>{fecha}</strong>.</p>
    <p style="text-align: center; margin: 24px 0;">
      <a href="{enlace_pdf}" style="background: #c81d72; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 8px; font-weight: bold;">Descargar Documento PDF</a>
    </p>
  </div>
</div>',
            ],
        ];
    }

    private static function obtenerConfigSmtp(?array $override = null): array
    {
        $cfg = [];
        try {
            $pdo = Database::conectar();
            $stmt = $pdo->query("SELECT clave, valor FROM gm_configuracion WHERE clave LIKE 'smtp_%' OR clave LIKE 'email_plantilla_%'");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $cfg[$row['clave']] = $row['valor'];
            }
        } catch (Throwable $e) {
            // Si falla BD, usar override si existe
        }

        if (is_array($override)) {
            foreach ($override as $k => $v) {
                if ($v !== null && $v !== '') {
                    $cfg[$k] = (string)$v;
                }
            }
        }

        return $cfg;
    }

    public static function enviarConPlantilla(string $destinatario, string $clavePlantilla, array $variables = [], ?array $override = null): array
    {
        $cfg = self::obtenerConfigSmtp($override);
        $defectos = self::plantillasHtmlDefecto();

        $asunto = $cfg[$clavePlantilla . '_asunto'] ?? ($defectos[$clavePlantilla]['asunto'] ?? 'Notificación GinevApp');
        $html   = $cfg[$clavePlantilla] ?? ($defectos[$clavePlantilla]['html'] ?? '<p>Notificación de GinevApp</p>');

        foreach ($variables as $tag => $valor) {
            $asunto = str_replace($tag, (string)$valor, $asunto);
            $html   = str_replace($tag, (string)$valor, $html);
        }

        return self::enviarCorreo($destinatario, $asunto, $html, $override);
    }

    public static function enviarCorreo(string $destinatario, string $asunto, string $htmlBody, ?array $override = null): array
    {
        try {
            $cfg = self::obtenerConfigSmtp($override);

            $host      = trim($cfg['smtp_host'] ?? '');
            $port      = (int)($cfg['smtp_port'] ?? 465);
            $enc       = strtolower(trim($cfg['smtp_encryption'] ?? 'ssl'));
            $user      = trim($cfg['smtp_user'] ?? '');
            $pass      = (string)($cfg['smtp_pass'] ?? '');
            $fromEmail = trim($cfg['smtp_from_email'] ?? $user);
            $fromName  = trim($cfg['smtp_from_name'] ?? 'GinevApp Sistema Médico');

            if ($host === '' || $user === '' || $pass === '') {
                return ['ok' => false, 'error' => 'Faltan credenciales SMTP (Host, Usuario o Contraseña).'];
            }

            if (!filter_var($destinatario, FILTER_VALIDATE_EMAIL)) {
                return ['ok' => false, 'error' => 'Correo destino inválido.'];
            }

            // Si PHPMailer está instalado vía Composer
            if (class_exists('\PHPMailer\PHPMailer\PHPMailer')) {
                $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
                $mail->isSMTP();
                $mail->Host       = $host;
                $mail->SMTPAuth   = true;
                $mail->Username   = $user;
                $mail->Password   = $pass;
                $mail->Port       = $port;
                $mail->Timeout    = 12;
                $mail->CharSet    = 'UTF-8';
                $mail->SMTPOptions = [
                    'ssl' => [
                        'verify_peer'       => false,
                        'verify_peer_name'  => false,
                        'allow_self_signed' => true,
                    ],
                ];

                if ($enc === 'ssl') {
                    $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
                } elseif ($enc === 'tls') {
                    $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                } else {
                    $mail->SMTPSecure = '';
                    $mail->SMTPAutoTLS = false;
                }

                $mail->setFrom($fromEmail ?: $user, $fromName);
                $mail->addAddress($destinatario);
                $mail->isHTML(true);
                $mail->Subject = $asunto;
                $mail->Body    = $htmlBody;
                $mail->AltBody = strip_tags($htmlBody);

                $mail->send();
                return ['ok' => true];
            }

            // Fallback nativo SMTP por sockets (sin dependencias externas)
            return self::enviarSmtpNativo($host, $port, $enc, $user, $pass, $fromEmail ?: $user, $fromName, $destinatario, $asunto, $htmlBody);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'Error SMTP: ' . $e->getMessage()];
        }
    }

    private static function enviarSmtpNativo(
        string $host,
        int $port,
        string $enc,
        string $user,
        string $pass,
        string $fromEmail,
        string $fromName,
        string $toEmail,
        string $subject,
        string $html
    ): array {
        $protocolo = ($enc === 'ssl') ? 'ssl://' : 'tcp://';
        $contexto = stream_context_create([
            'ssl' => [
                'verify_peer'       => false,
                'verify_peer_name'  => false,
                'allow_self_signed' => true,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($protocolo . $host . ':' . $port, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $contexto);
        if (!$socket) {
            return ['ok' => false, 'error' => "No se pudo conectar a $host:$port ($errno: $errstr)"];
        }

        stream_set_timeout($socket, 12);

        $leer = function () use ($socket): string {
            $resp = '';
            while ($linea = fgets($socket, 515)) {
                $resp .= $linea;
                if (isset($linea[3]) && $linea[3] === ' ') {
                    break;
                }
            }
            return $resp;
        };

        $enviar = function (string $cmd) use ($socket, $leer): string {
            fwrite($socket, $cmd . "\r\n");
            return $leer();
        };

        $banner = $leer();
        if (strpos($banner, '220') !== 0) {
            fclose($socket);
            return ['ok' => false, 'error' => "Respuesta inicial SMTP inesperada: $banner"];
        }

        $ehlo = $enviar('EHLO ginevapp.com');
        if ($enc === 'tls') {
            $tlsResp = $enviar('STARTTLS');
            if (strpos($tlsResp, '220') !== 0) {
                fclose($socket);
                return ['ok' => false, 'error' => "Error STARTTLS: $tlsResp"];
            }
            if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                fclose($socket);
                return ['ok' => false, 'error' => 'No se pudo negociar cifrado TLS con el servidor SMTP.'];
            }
            $enviar('EHLO ginevapp.com');
        }

        $authResp = $enviar('AUTH LOGIN');
        if (strpos($authResp, '334') !== 0) {
            fclose($socket);
            return ['ok' => false, 'error' => "El servidor SMTP rechazó AUTH LOGIN: $authResp"];
        }

        $uResp = $enviar(base64_encode($user));
        if (strpos($uResp, '334') !== 0) {
            fclose($socket);
            return ['ok' => false, 'error' => "Usuario SMTP no aceptado: $uResp"];
        }

        $pResp = $enviar(base64_encode($pass));
        if (strpos($pResp, '235') !== 0) {
            fclose($socket);
            return ['ok' => false, 'error' => "Autenticación SMTP fallida (verifica usuario/contraseña): $pResp"];
        }

        $fromResp = $enviar("MAIL FROM:<$fromEmail>");
        if (strpos($fromResp, '250') !== 0) {
            fclose($socket);
            return ['ok' => false, 'error' => "Remitente rechazado: $fromResp"];
        }

        $toResp = $enviar("RCPT TO:<$toEmail>");
        if (strpos($toResp, '250') !== 0 && strpos($toResp, '251') !== 0) {
            fclose($socket);
            return ['ok' => false, 'error' => "Destinatario rechazado: $toResp"];
        }

        $dataResp = $enviar('DATA');
        if (strpos($dataResp, '354') !== 0) {
            fclose($socket);
            return ['ok' => false, 'error' => "Error en comando DATA: $dataResp"];
        }

        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $encodedFromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $headers = [
            "Date: " . date('r'),
            "From: $encodedFromName <$fromEmail>",
            "To: <$toEmail>",
            "Subject: $encodedSubject",
            "MIME-Version: 1.0",
            "Content-Type: text/html; charset=UTF-8",
            "Content-Transfer-Encoding: base64",
        ];

        $cuerpo = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($html)) . "\r\n.";
        $finResp = $enviar($cuerpo);
        $enviar('QUIT');
        fclose($socket);

        if (strpos($finResp, '250') !== 0) {
            return ['ok' => false, 'error' => "El servidor SMTP no confirmó la entrega: $finResp"];
        }

        return ['ok' => true];
    }
}