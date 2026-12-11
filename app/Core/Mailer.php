<?php
declare(strict_types=1);

namespace App\Core;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * SMTP mail via PHPMailer. Messages are queued in email_queue and delivered by cron
 * (or immediately with sendNow) so page requests never block on SMTP.
 */
final class Mailer
{
    public static function config(): array
    {
        $env = Config::get('mail');
        $pw = Settings::get('mail.password_enc');
        return [
            'host' => Settings::get('mail.host', $env['host']),
            'port' => (int) Settings::get('mail.port', $env['port']),
            'username' => Settings::get('mail.username', $env['username']),
            'password' => $pw ? (Crypto::decrypt($pw) ?? '') : $env['password'],
            'encryption' => Settings::get('mail.encryption', $env['encryption']),
            'from_address' => Settings::get('mail.from_address', $env['from_address']),
            'from_name' => Settings::get('mail.from_name', $env['from_name']),
        ];
    }

    public static function configured(): bool
    {
        $c = self::config();
        return $c['host'] !== '' && $c['host'] !== null && $c['from_address'] !== '' && $c['from_address'] !== null;
    }

    public static function queue(string $to, string $subject, string $html): void
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !self::configured()) return;
        DB::insert('email_queue', ['to_email' => $to, 'subject' => mb_substr($subject, 0, 250), 'body_html' => $html, 'status' => 'pending', 'attempts' => 0, 'created_at' => date('Y-m-d H:i:s')]);
    }

    /** Sends immediately; throws on failure. */
    public static function sendNow(string $to, string $subject, string $html): void
    {
        $c = self::config();
        if (!self::configured()) throw new \RuntimeException('SMTP is not configured.');
        $m = new PHPMailer(true);
        $m->isSMTP();
        $m->Host = (string) $c['host'];
        $m->Port = $c['port'];
        $m->SMTPAuth = $c['username'] !== '';
        $m->Username = (string) $c['username'];
        $m->Password = (string) $c['password'];
        $m->SMTPSecure = $c['encryption'] === 'tls' ? PHPMailer::ENCRYPTION_STARTTLS : ($c['encryption'] === 'ssl' ? PHPMailer::ENCRYPTION_SMTPS : '');
        $m->Timeout = 15;
        $m->CharSet = 'UTF-8';
        $m->setFrom((string) $c['from_address'], (string) $c['from_name']);
        $m->addAddress($to);
        $m->isHTML(true);
        $m->Subject = $subject;
        $m->Body = self::wrap($subject, $html);
        $m->AltBody = trim(html_entity_decode(strip_tags(str_replace(['<br>', '</p>'], "\n", $html))));
        $m->send();
    }

    public static function processQueue(int $limit = 25): array
    {
        $sent = $failed = 0;
        foreach (DB::all("SELECT * FROM email_queue WHERE status = 'pending' AND attempts < 5 ORDER BY id LIMIT " . (int) $limit) as $row) {
            try {
                self::sendNow($row['to_email'], $row['subject'], $row['body_html']);
                DB::update('email_queue', ['status' => 'sent', 'sent_at' => date('Y-m-d H:i:s'), 'attempts' => $row['attempts'] + 1], 'id = ?', [$row['id']]);
                $sent++;
            } catch (\Throwable $e) {
                $att = (int) $row['attempts'] + 1;
                DB::update('email_queue', ['attempts' => $att, 'status' => $att >= 5 ? 'failed' : 'pending', 'last_error' => mb_substr($e->getMessage(), 0, 500)], 'id = ?', [$row['id']]);
                $failed++;
            }
        }
        return ['sent' => $sent, 'failed' => $failed];
    }

    private static function wrap(string $title, string $html): string
    {
        $name = e(app_name());
        return '<!doctype html><html><body style="margin:0;background:#f4f6fb;font-family:Arial,Helvetica,sans-serif;color:#0f172a">'
            . '<table width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px">'
            . '<table width="560" cellpadding="0" cellspacing="0" style="background:#fff;border-radius:12px;border:1px solid #e5e7eb">'
            . '<tr><td style="padding:20px 28px;border-bottom:3px solid #1248FF;font-weight:700;font-size:16px">' . $name . '</td></tr>'
            . '<tr><td style="padding:24px 28px;font-size:14px;line-height:1.6">' . $html . '</td></tr>'
            . '<tr><td style="padding:14px 28px;font-size:11px;color:#64748b;border-top:1px solid #eef0f4">This is an automated message from ' . $name . '. Please do not reply.</td></tr>'
            . '</table></td></tr></table></body></html>';
    }
}
