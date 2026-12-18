<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';

function mail_from_address(): string
{
    $configured = (string)(setting_get('mail_from') ?? '');
    if (valid_email($configured)) return $configured;
    $host = parse_url((string)(site_url() ?? current_request_base_url()), PHP_URL_HOST) ?: 'localhost';
    $host = preg_replace('/^www\./', '', $host);
    return 'no-reply@' . $host;
}

function encode_mail_header(string $text): string
{
    return preg_match('/[^\x20-\x7E]/', $text) ? '=?UTF-8?B?' . base64_encode($text) . '?=' : $text;
}

/** Envia um e-mail de texto simples pelo servidor da hospedagem. Nunca interrompe a página se falhar. */
function send_mail(string $to, string $subject, string $body): bool
{
    $to = strtolower(trim($to));
    if (!valid_email($to) || preg_match('/[\r\n]/', $to)) return false;
    $from = mail_from_address();
    $subject = str_replace(["\r", "\n"], ' ', $subject);
    $footer = "\n\n—\nAtende · Central de TI\nEsta é uma mensagem automática. Não responda a este e-mail.";
    $headers = implode("\r\n", [
        'From: ' . encode_mail_header('Atende — Central de TI') . ' <' . $from . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
        'X-Mailer: Atende',
    ]);
    try {
        return @mail($to, encode_mail_header($subject), $body . $footer, $headers, '-f' . $from);
    } catch (Throwable $e) {
        return false;
    }
}

function admin_emails(): array
{
    $rows = db()->query("SELECT email FROM app_users WHERE active=1 AND email IS NOT NULL AND (role='Administrador' OR can_admin=1)")->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_unique(array_filter(array_map('strval', $rows), 'valid_email')));
}

function link_to(string $path): string
{
    $base = site_url() ?? current_request_base_url();
    return $base . '/' . ltrim($path, '/');
}
