<?php
use PHPMailer\PHPMailer\PHPMailer;
require_once __DIR__ . '/notifications.php';

/** Call only after the risk transaction has committed. Never throws to caller. */
function send_risk_email_notifications(mysqli $conn, int $riskId, string $event, string $remarks = '', ?int $onlyUserId = null): void {    
    try {
        $events = [
            'registered' => 'Risiko Baharu Memerlukan Semakan Penyelaras PTJ',        
            'ptj_forwarded' => 'Risiko Memerlukan Penilaian Pemilik Risiko',        
            'correction' => 'Risiko Memerlukan Pembetulan',        
            'resubmitted' => 'Risiko Dihantar Semula',        
            'accepted' => 'Risiko Diterima untuk Semakan',        
            'rejected' => 'Risiko Ditolak',        
            'forwarded' => 'Risiko Menunggu Pengesahan Pengarah',
            'verified' => 'Risiko Disahkan'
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
        $stmt = $conn->prepare("
            SELECT
                r.risk_id,
                r.risk_number,
                r.peristiwa,
                r.risk_level,
                r.risk_status,
                r.workflow_stage,
                r.ptj_id,
                r.risk_owner_id,
                r.created_by,
                p.ptj_name
            FROM risk_register r
            LEFT JOIN ptj p
                ON p.ptj_id = r.ptj_id
            WHERE r.risk_id = ?
        ");
        $stmt->bind_param('i', $riskId);
        $stmt->execute();
        $risk = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$risk) { throw new RuntimeException('Risk not found'); }
        $subject = $events[$event];
        $recipients = [];
        $eligibleUsers = risk_notification_recipients(
            $conn,
            $risk,
            $event
        );

        foreach ($eligibleUsers as $recipient) {
            if ( $onlyUserId !== null && (int)$recipient['user_id'] !== $onlyUserId) {
                continue;
            }
        
            $email = trim((string)$recipient['email']);
        
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $recipients[strtolower($email)] = $email;
            }
        }
        if (!$recipients) { error_log("e-RMS email: no eligible recipient; risk=$riskId event=$event"); return; }
        $escape = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $targetPage = $event === 'correction' ? 'EditRisk.php': 'ProjectDetails.php';
        $linkLabel = $event === 'correction' ? 'Baiki Risiko': 'Lihat Risiko';        
        $url = rtrim($config['base_url'], '/')
            . '/modules/'
            . $targetPage
            . '?id='
            . $riskId;
        $body = '<h2>'.$escape($subject).'</h2><p>Assalamualaikum dan Salam Sejahtera,</p><p>Notifikasi ujian e-RMS.</p><table>';
        $fields = ['No. Risiko'=>'risk_number','Peristiwa'=>'peristiwa','PTJ'=>'ptj_name','Tahap Risiko'=>'risk_level','Status'=>'risk_status'];
        $plain = $subject."\n";
        foreach ($fields as $label=>$key) {
            $body .= '<tr><th align="left">'.$escape($label).'</th><td>'.$escape($risk[$key] ?? '-').'</td></tr>';
            $plain .= $label.': '.($risk[$key] ?? '-')."\n";
        }
        $body .= '</table>';

        if (in_array($event, ['correction', 'rejected'], true) && trim($remarks) !== '') {
            $remarksLabel = $event === 'rejected' ? 'Sebab Penolakan': 'Catatan Semakan';
            $body .=
                '<h3>' . $escape($remarksLabel) . '</h3>'
                . '<div style="white-space:pre-wrap;'
                . 'overflow-wrap:anywhere;'
                . 'border:1px solid #ddd;'
                . 'padding:12px;">'
                . $escape($remarks)
                . '</div>';
            $plain .= "\n" . $remarksLabel . ":\n". $remarks . "\n\n";
        }

        $body .=
            '<p><a href="' . $escape($url) . '">'
            . $escape($linkLabel)
            . '</a></p>'
            . '<hr><small>'
            . 'Emel ini dijana secara automatik. '
            . 'Sila jangan balas emel ini.'
            . '</small>';

            $altBody = $plain . "\n" . $linkLabel . ': ' . $url;
            $recipientCount = count($recipients);
            $smtpTimeout = max(1, min(15, (int)($config['timeout'] ?? 10)));
            $sendInterval = 10;
            $executionAllowance = max(30, min(180, 15 + ($recipientCount * ($smtpTimeout + 10))
                                                                        + (max(0, $recipientCount - 1) * $sendInterval)));
            
            set_time_limit($executionAllowance);
            
            $attempt = 0;
            
            foreach ($recipients as $email) {
                if ($attempt > 0) {
                    sleep($sendInterval);
                }
            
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
                $mail->Timeout = $smtpTimeout;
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
        $safeMessages = [
            'Unknown email event',
            'Only Mailtrap Sandbox test mode is permitted',
            'SMTP credentials missing',
            'Risk not found'
        ];
    
        $reason = in_array($e->getMessage(), $safeMessages, true)
            ? $e->getMessage()
            : 'Unexpected exception';
    
        error_log(
            'e-RMS email delivery failed; risk=' . $riskId
            . ' event=' . $event
            . ' type=' . get_class($e)
            . ' reason=' . $reason
            . ' file=' . basename($e->getFile())
            . ' line=' . $e->getLine()
        );
    }
}
