<?php

use PHPMailer\PHPMailer\PHPMailer;

/** Call only after the risk transaction has committed. Never throws to caller. */
function send_risk_email_notifications(mysqli $conn, int $riskId, string $event): void
{
    try {
        $events = [
            'registered' => ['Risiko Baharu Memerlukan Tindakan Anda', ['risk_owner']],
            'accepted' => ['Risiko Diterima untuk Semakan', ['project_coordinator']],
            'correction' => ['Risiko Memerlukan Pembetulan', ['ptj_coordinator']],
            'resubmitted' => ['Risiko Dihantar Semula', ['risk_owner']],
            'rejected' => ['Risiko Ditolak', ['ptj_coordinator']],
            'forwarded' => ['Risiko Menunggu Pengesahan Pengarah', ['pengarah_pusat_risiko']],
            'verified' => ['Risiko Disahkan', ['ptj_coordinator', 'risk_owner']],
        ];
        if (!isset($events[$event])) { throw new RuntimeException('Unknown email event'); }
        $config = require __DIR__ . '/../config/mail.php';
        if (empty($config['enabled'])) { return; }
        // Development-only safety gate. Production delivery requires deliberate revision.
        if (($config['test_mode'] ?? false) !== true || ($config['host'] ?? '') !== 'sandbox.smtp.mailtrap.io') {
            throw new RuntimeException('Only Mailtrap Sandbox test mode is permitted');
        }
        if (empty($config['username']) || empty($config['password'])) { throw new RuntimeException('SMTP credentials missing'); }
        require_once __DIR__ . '/../vendor/autoload.php';
        $stmt = $conn->prepare('SELECT r.risk_id,r.risk_number,r.peristiwa,r.risk_level,r.risk_status,r.ptj_id,r.risk_owner_id,p.ptj_name FROM risk_register r LEFT JOIN ptj p ON p.ptj_id=r.ptj_id WHERE r.risk_id=?');
        $stmt->bind_param('i', $riskId);
        $stmt->execute();
        $risk = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$risk) { throw new RuntimeException('Risk not found'); }
        [$subject, $roles] = $events[$event];
        $recipients = [];
        foreach ($roles as $role) {
            $sql = "SELECT u.user_id,u.email FROM `user` u WHERE u.role=? AND u.status='active' AND u.deleted_at IS NULL";
            // Match the effective PTJ used at login, not unrelated secondary memberships.
            $ptj = (int)$risk['ptj_id'];
            $owner = (int)$risk['risk_owner_id'];
            if ($role === 'risk_owner' || $role === 'ptj_coordinator') {
                $sql .= ' AND COALESCE((SELECT up.ptj_id FROM user_ptj up WHERE up.user_id=u.user_id AND up.is_primary=1 ORDER BY up.ptj_id LIMIT 1),u.ptj_id)=?';
                if ($role === 'risk_owner') { $sql .= ' AND u.owner_id=?'; }
            }
            $stmt = $conn->prepare($sql);
            if ($role === 'risk_owner') { $stmt->bind_param('sii', $role, $ptj, $owner); }
            elseif ($role === 'ptj_coordinator') { $stmt->bind_param('si', $role, $ptj); }
            else { $stmt->bind_param('s', $role); }
            $stmt->execute();
            $rows = $stmt->get_result();
            while ($row = $rows->fetch_assoc()) {
                $email = trim((string)$row['email']);
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $recipients[strtolower($email)] = $email;
                }
            }
            $stmt->close();
        }
        if (!$recipients) { error_log("e-RMS email: no eligible recipient; risk=$riskId event=$event"); return; }
        $escape = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $url = rtrim($config['base_url'], '/') . '/modules/ProjectDetails.php?id=' . $riskId;
        $body = '<h2>'.$escape($subject).'</h2><p>Assalamualaikum dan Salam Sejahtera,</p><p>Notifikasi ujian e-RMS.</p><table>';
        $fields = ['No. Risiko'=>'risk_number','Peristiwa'=>'peristiwa','PTJ'=>'ptj_name','Tahap Risiko'=>'risk_level','Status'=>'risk_status'];
        $plain = $subject."\n";
        foreach ($fields as $label=>$key) {
            $body .= '<tr><th align="left">'.$escape($label).'</th><td>'.$escape($risk[$key] ?? '-').'</td></tr>';
            $plain .= $label.': '.($risk[$key] ?? '-')."\n";
        }
        $body .= '</table><p><a href="'.$escape($url).'">Lihat Risiko</a></p><p>Bilangan penerima yang layak: '.count($recipients).'</p><hr><small>Emel ini dijana secara automatik. Sila jangan balas emel ini.</small>';
        $altBody = $plain.$url."\nBilangan penerima yang layak: ".count($recipients);
        $attempt = 0;
        foreach ($recipients as $email) {
            if ($attempt > 0) { sleep(10); }
            ++$attempt;
            $mail = null;
            try {
                $mail = new PHPMailer(true);
                $mail->isSMTP();
                $mail->Host = $config['host'];
                $mail->Port = (int)$config['port'];
                $mail->SMTPAuth = true;
                $mail->Username = $config['username'];
                $mail->Password = $config['password'];
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
                $mail->Timeout = (int)($config['timeout'] ?? 10);
                $mail->CharSet = 'UTF-8';
                $mail->setFrom($config['from_email'], $config['from_name']);
                $mail->isHTML(true);
                $mail->Subject = '[e-RMS] [UJIAN] ' . $subject;
                $mail->Body = $body;
                $mail->AltBody = $altBody;
                $mail->addAddress($email);
                $mail->send();
                error_log("e-RMS email sent; risk=$riskId event=$event recipient=$attempt/".count($recipients));
            } catch (Throwable $e) {
                // Log only allowlisted diagnostic categories and numeric SMTP codes.
                $detail = $mail instanceof PHPMailer ? $mail->getSMTPInstance()->getError() : [];
                $code = (string)($detail['smtp_code'] ?? '');
                $code = preg_match('/^[0-9]{3}$/D', $code) ? $code : 'unknown';
                $message = strtolower($e->getMessage().' '.($detail['detail'] ?? ''));
                $reason = match (true) {
                    str_contains($message, 'rate limit'), str_contains($message, 'too many'), str_contains($message, 'throttl') => 'possible_rate_limit',
                    str_contains($message, 'authenticat') => 'authentication',
                    str_contains($message, 'connect') => 'connection',
                    str_contains($message, 'recipient') => 'recipient_rejected',
                    str_contains($message, 'data not accepted') => 'message_rejected',
                    default => 'other',
                };
                error_log("e-RMS email recipient delivery failed; risk=$riskId event=$event recipient=$attempt/".count($recipients)." smtp_code=$code reason=$reason type=".get_class($e));
            } finally {
                if ($mail instanceof PHPMailer) { $mail->smtpClose(); }
            }
        }
    } catch (Throwable $e) {
        // Avoid logging SMTP credentials, recipient addresses or message contents.
        error_log('e-RMS email delivery failed; risk='.$riskId.' event='.$event.' type='.get_class($e));
    }
}
