<?php
require_once __DIR__ . '/../includes/action_session.php';
require_action_session();

//Bootstrap 
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/email_notifications.php';

//Small helpers 
function flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function redirect(string $path): void
{
    header("Location: $path");
    exit;
}

//Basic request validation 
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}

if (empty($_SESSION['user_id']) || !can_review_risks() || !is_string($_POST['csrf_token'] ?? null) || !hash_equals(csrf_token(), $_POST['csrf_token'])) {
    http_response_code(403);
    exit('Invalid CSRF token');
}

if (!is_string($_POST['new_status'] ?? null) || !is_string($_POST['remarks'] ?? '') || !is_scalar($_POST['risk_id'] ?? null)) {
    http_response_code(400);
    exit('Permintaan tidak sah.');
}

$riskId    = (int)($_POST['risk_id'] ?? 0);
$newStatus = trim($_POST['new_status'] ?? '');
$remarks   = trim($_POST['remarks'] ?? '');

if ($riskId <= 0 || $newStatus === '') {
    flash('danger', 'Permintaan tidak sah.');
    redirect('/modules/RiskReview.php');
}

// Lock the current row before checking permissions and applying changes.
$conn->begin_transaction();
try {
    $stmt = $conn->prepare("SELECT * FROM risk_register WHERE risk_id = ? FOR UPDATE");
    $stmt->bind_param('i', $riskId);
    $stmt->execute();
    $risk = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $denial = null;
    if (!$risk) {
        $denial = 'Risiko tidak dijumpai.';
    } elseif (!can_view_risk($risk) || !can_transition_to($risk, $newStatus)) {
        $denial = 'Anda tidak dibenarkan melakukan tindakan ini.';
    } elseif (transition_requires_remark($newStatus) && $remarks === '') {
        $denial = 'Catatan atau maklum balas diperlukan untuk tindakan ini.';
    }
    if ($denial !== null) {
        $conn->rollback();
        flash('danger', $denial);
        redirect('/modules/RiskReview.php');
    }
    // 1) Update risk_register
    $upd = $conn->prepare("
        UPDATE risk_register
        SET risk_status = ?, update_date = CURDATE()
        WHERE risk_id = ?
          AND risk_status = ?
    ");
    $upd->bind_param('sis', $newStatus, $riskId, $risk['risk_status']);
    if (!$upd->execute()) {
        throw new Exception($upd->error);
    }
    
    if ($upd->affected_rows !== 1) {
        throw new Exception(
            'Status risiko telah berubah. Sila muat semula halaman.'
        );
    }
    
    $upd->close();

    // 2) Audit row
    $log = $conn->prepare("
        INSERT INTO risk_update
            (risk_id, update_date, remarks, updated_by, old_status, new_status)
        VALUES (?, CURDATE(), ?, ?, ?, ?)
    ");
    $log->bind_param(
        'isiss',
        $riskId,
        $remarks,
        $_SESSION['user_id'],
        $risk['risk_status'],
        $newStatus
    );
    if (!$log->execute()) {
        throw new Exception($log->error);
    }
    
    $updateId = (int)$conn->insert_id;
    $log->close();
    if ($newStatus === 'Ditolak') {
        create_rejection_notifications($conn, $risk, $updateId, $remarks);
    }

    if (!$conn->commit()) {
        throw new Exception($conn->error);
    }
    $emailEvent = match ($newStatus) {
        'Diterima' => 'accepted',
        'Baiki Semula' => 'correction',
        'Ditolak' => 'rejected',
        'Menunggu Pengesahan Pengarah' => 'forwarded',
        'Disahkan' => 'verified',
        'Perancangan Tindakan' => 'resubmitted',
        default => null,
    };
    if ($emailEvent !== null) {
        send_risk_email_notifications($conn, $riskId, $emailEvent);
    }
    flash('success', "Status risiko #$riskId telah dikemas kini ke '$newStatus'.");
} catch (Throwable $e) {
    $conn->rollback();
    error_log('Risk transition failed: ' . $e->getMessage());
    flash('danger', 'Ralat semasa mengemas kini status. Sila cuba lagi.');
}

redirect('/modules/RiskReview.php');