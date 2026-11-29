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

            if (!function_exists('curl_init')) {
                return ['ok' => false, 'error' => 'La extensión cURL no está habilitada en PHP.'];
            }

            $scheme = ($enc === 'ssl' || $port === 465) ? 'smtps' : 'smtp';
            $url = "{$scheme}://{$host}:{$port}";

            $encodedSubject  = '=?UTF-8?B?' . base64_encode($asunto) . '?=';
            $encodedFromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
            $fromHeader      = $fromEmail ?: $user;

            $rawMessage = implode("\r\n", [
                "Date: " . date('r'),
                "From: {$encodedFromName} <{$fromHeader}>",
                "To: <{$destinatario}>",
                "Subject: {$encodedSubject}",
                "MIME-Version: 1.0",
                "Content-Type: text/html; charset=UTF-8",
                "Content-Transfer-Encoding: base64",
                "",
                chunk_split(base64_encode($htmlBody)),
            ]);

            $stream = fopen('php://temp', 'r+');
            fwrite($stream, $rawMessage);
            rewind($stream);

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_MAIL_FROM, "<{$fromHeader}>");
            curl_setopt($ch, CURLOPT_MAIL_RCPT, ["<{$destinatario}>"]);
            curl_setopt($ch, CURLOPT_USERNAME, $user);
            curl_setopt($ch, CURLOPT_PASSWORD, $pass);
            curl_setopt($ch, CURLOPT_READDATA, $stream);
            curl_setopt($ch, CURLOPT_UPLOAD, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);

            if ($enc === 'tls' && $scheme === 'smtp') {
                curl_setopt($ch, CURLOPT_USE_SSL, CURLUSESSL_ALL);
            }

            $ok = curl_exec($ch);
            $curlErr = curl_error($ch);
            $curlErrno = curl_errno($ch);
            curl_close($ch);
            fclose($stream);

            if ($ok === false) {
                return [
                    'ok' => false,
                    'error' => "Error SMTP ({$host}:{$port} / {$enc}): [{$curlErrno}] {$curlErr}"
                ];
            }

            return ['ok' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'Excepción SMTP: ' . $e->getMessage()];
        }
    }
}