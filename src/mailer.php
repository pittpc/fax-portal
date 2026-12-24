<?php
/*
 * Outgoing email through PHPMailer (SMTP, or PHP mail() when no SMTP host is set).
 */

require_once APP_ROOT . '/lib/phpmailer/Exception.php';
require_once APP_ROOT . '/lib/phpmailer/PHPMailer.php';
require_once APP_ROOT . '/lib/phpmailer/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;

/**
 * @param array $attachments list of ['path' => ..., 'name' => ...]
 */
function sendMail(string $to, string $subject, string $html, array $attachments = []): bool
{
    $m = config('mail');
    $mail = new PHPMailer(true);

    try {
        if (!empty($m['smtp_host'])) {
            $mail->isSMTP();
            $mail->Host = $m['smtp_host'];
            $mail->Port = (int) ($m['smtp_port'] ?? 587);
            if (!empty($m['smtp_secure'])) {
                $mail->SMTPSecure = $m['smtp_secure'];
            } else {
                $mail->SMTPAutoTLS = false;
            }
            if (!empty($m['smtp_user'])) {
                $mail->SMTPAuth = true;
                $mail->Username = $m['smtp_user'];
                $mail->Password = $m['smtp_pass'];
            }
        } else {
            $mail->isMail();
        }

        $mail->CharSet = 'UTF-8';
        $mail->setFrom($m['from_email'], $m['from_name'] ?? config('app_name'));
        $mail->addAddress($to);
        $mail->Subject = $subject;
        $mail->isHTML(true);
        $mail->Body = $html;
        $mail->AltBody = trim(html_entity_decode(strip_tags(str_replace(['<br>', '</p>', '</tr>'], "\n", $html)), ENT_QUOTES, 'UTF-8'));

        foreach ($attachments as $a) {
            $mail->addAttachment($a['path'], $a['name'], PHPMailer::ENCODING_BASE64, 'application/pdf');
        }

        $mail->send();
        return true;
    } catch (Throwable $e) {
        $msg = 'Email to ' . $to . ' failed: ' . $mail->ErrorInfo;
        error_log($msg);
        try {
            setSetting('mail_last_error', date('Y-m-d H:i:s') . ' ' . $msg);
        } catch (Throwable) {
        }
        return false;
    }
}

/** $footer replaces the support details at the bottom, for emails to people who aren't clients */
function emailLayout(string $title, string $bodyHtml, ?string $footer = null): string
{
    $app = e(config('app_name'));
    $company = e(config('company_name'));
    $support = [];
    if (config('support_email')) {
        $support[] = e(config('support_email'));
    }
    if (config('support_phone')) {
        $support[] = e(config('support_phone'));
    }
    $supportLine = $support ? 'Questions? ' . implode(' &middot; ', $support) : '';

    return '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f3f4f6;font-family:Segoe UI,Helvetica,Arial,sans-serif;color:#1f2937">'
        . '<table width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f6;padding:24px 0"><tr><td align="center">'
        . '<table width="560" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:8px;overflow:hidden">'
        . '<tr><td style="background:' . brandColor() . ';color:' . onBrand() . ';padding:16px 24px;font-size:18px;font-weight:600">' . $app . '</td></tr>'
        . '<tr><td style="padding:24px;font-size:15px;line-height:1.5">' . $bodyHtml . '</td></tr>'
        . '<tr><td style="padding:16px 24px;border-top:1px solid #e5e7eb;color:#6b7280;font-size:12px">' . ($footer !== null ? e($footer) : $company . ($supportLine ? ' &middot; ' . $supportLine : '')) . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

function emailButton(string $href, string $label): string
{
    return '<p style="margin:24px 0"><a href="' . e($href) . '" style="background:' . brandColor() . ';color:' . onBrand() . ';text-decoration:none;padding:10px 20px;border-radius:6px;display:inline-block;font-weight:600">' . e($label) . '</a></p>';
}

/** Two-column details table for emails */
function emailDetails(array $rows): string
{
    $html = '<table cellpadding="0" cellspacing="0" style="margin:16px 0;font-size:14px">';
    foreach ($rows as $label => $value) {
        $html .= '<tr><td style="padding:4px 16px 4px 0;color:#6b7280;white-space:nowrap">' . e($label) . '</td><td style="padding:4px 0">' . e($value) . '</td></tr>';
    }
    return $html . '</table>';
}
