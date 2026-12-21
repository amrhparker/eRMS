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
    $oldStage = $risk['workflow_stage'] ?? null;
    $newStage = next_workflow_stage(
        $risk,
        $newStatus
    );
    // 1) Update risk_register
    $upd = $conn->prepare("
    UPDATE risk_register
    SET risk_status = ?,
        workflow_stage = ?,
        update_date = CURDATE()
    WHERE risk_id = ?
    AND risk_status = ?
    AND workflow_stage <=> ?
    ");

    $upd->bind_param(
    'ssiss',
    $newStatus,
    $newStage,
    $riskId,
    $risk['risk_status'],
    $oldStage
    );

    if (!$upd->execute()) {
    throw new Exception($upd->error);
    }

    if ($upd->affected_rows !== 1) {
    throw new Exception(
        'Status atau peringkat aliran kerja risiko telah berubah. Sila muat semula halaman.'
    );
    }

    $upd->close();

    // Record coordinator forwarding clearly,
    // even when the risk status remains unchanged.
    $auditRemarks = $remarks;
    
    if ($oldStage === 'ptj_coordinator' && $newStage === 'risk_owner') {
        $auditRemarks =
            'Risiko dihantar oleh Penyelaras PTJ kepada Pemilik Risiko.';
    
        if ($remarks !== '') {
            $auditRemarks .= "\n\nCatatan: " . $remarks;
        }
    }
    
    // 2) Audit row
    $log = $conn->prepare("
        INSERT INTO risk_update
            (risk_id, update_date, remarks, updated_by, old_status, new_status)
        VALUES (?, CURRENT_TIMESTAMP, ?, ?, ?, ?)
    ");
    $log->bind_param(
        'isiss',
        $riskId,
        $auditRemarks,
        $_SESSION['user_id'],
        $risk['risk_status'],
        $newStatus
    );
    if (!$log->execute()) {
        throw new Exception($log->error);
    }
    
    $updateId = (int)$conn->insert_id;
    $log->close();

    $notificationEvent = null;

    if ($oldStage === 'ptj_coordinator' && $newStage === 'risk_owner') {
        $notificationEvent = 'ptj_forwarded';

    } elseif ($newStatus === 'Baiki Semula') {
        $notificationEvent = 'correction';

    } elseif ($newStatus === 'Diterima') {
        $notificationEvent = 'accepted';

    } elseif ($newStatus === 'Ditolak') {
        $notificationEvent = 'rejected';

    } elseif ($newStatus === 'Menunggu Pengesahan Pengarah') {
        $notificationEvent = 'forwarded';

    } elseif ($newStatus === 'Disahkan') {
        $notificationEvent = 'verified';
    }

    if ($notificationEvent !== null) {
        create_risk_notifications(
            $conn,
            (int)$riskId,
            $notificationEvent,
            $updateId,
            $remarks
        );
    }

    if (!$conn->commit()) {
        throw new Exception($conn->error);
    }
    
    if ($notificationEvent !== null) {
        send_risk_email_notifications(
            $conn,
            (int)$riskId,
            $notificationEvent,
            $remarks
        );
    }


    if ($oldStage === 'ptj_coordinator' && $newStage === 'risk_owner') {
        flash(
            'success',
            "Risiko #$riskId berjaya dihantar kepada Pemilik Risiko."
        );
    
    } elseif ($newStatus === 'Baiki Semula') {
    
        flash(
            'success',
            "Risiko #$riskId berjaya dikembalikan kepada Pengarah Program untuk pembetulan."
        );
    
    } else {
    
        flash(
            'success',
            "Status risiko #$riskId telah dikemas kini ke '$newStatus'."
        );
    }
} catch (Throwable $e) {
    $conn->rollback();
    error_log('Risk transition failed: ' . $e->getMessage());
    flash('danger', 'Ralat semasa mengemas kini status. Sila cuba lagi.');
}

redirect('/modules/RiskReview.php');