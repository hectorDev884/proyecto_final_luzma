<?php
declare(strict_types=1);

namespace Inventory;

use PHPMailer\PHPMailer\PHPMailer;

final class Mailer
{
    public function __construct(private readonly Config $config)
    {
    }

    public function configured(): bool
    {
        return $this->config->get('SMTP_HOST') !== '' && $this->config->get('SMTP_FROM') !== '';
    }

    public function passwordLink(string $recipient, string $token): void
    {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $this->config->get('SMTP_HOST');
        $mail->Port = (int) $this->config->get('SMTP_PORT', '587');
        $mail->Username = $this->config->get('SMTP_USER');
        $mail->Password = $this->config->get('SMTP_PASSWORD');
        $mail->SMTPAuth = $mail->Username !== '';
        $mail->SMTPSecure = match ($this->config->get('SMTP_SECURITY', 'tls')) {
            'tls' => PHPMailer::ENCRYPTION_STARTTLS,
            'ssl' => PHPMailer::ENCRYPTION_SMTPS,
            'none' => $this->config->production() ? throw new \RuntimeException('SMTP requiere TLS.') : '',
            default => throw new \RuntimeException('Revisa SMTP_SECURITY.'),
        };
        $mail->SMTPAutoTLS = $mail->SMTPSecure !== '';
        $mail->Timeout = 8;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($this->config->get('SMTP_FROM'), 'Inventario');
        $mail->addAddress($recipient);
        $mail->Subject = 'Cambia tu contraseña de Inventario';
        $link = $this->config->url() . '/password/reset?token=' . $token;
        $mail->Body = "Abre este enlace para cambiar tu contraseña:\n\n$link\n\nEl enlace caduca en 30 minutos. Si no lo solicitaste, ignora este mensaje.";
        $mail->send();
    }
}
