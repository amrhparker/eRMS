<?php
require_once __DIR__ . '/../includes/action_session.php';
require_action_session();


require_once '../config/database.php';
require_once '../includes/auth.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: /login.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /modules/Project.php');
    exit();
}

if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals(csrf_token(), $_POST['csrf_token'])) {
    header('Location: /modules/Project.php?denied=csrf');
    exit();
}

$risk_id = isset($_POST['risk_id']) ? (int)$_POST['risk_id'] : 0;
if ($risk_id <= 0) {
    header('Location: /modules/Project.php?deleted=0');
    exit();
}

$fetchStmt = $conn->prepare("SELECT * FROM risk_register WHERE risk_id = ?");
$fetchStmt->bind_param('i', $risk_id);
$fetchStmt->execute();
$rowToDelete = $fetchStmt->get_result()->fetch_assoc();
$fetchStmt->close();

if (!$rowToDelete) {
    header('Location: /modules/Project.php?deleted=0');
    exit();
}

// Server-side permission check
if (!can_delete_risk($rowToDelete)) {
    header('Location: /modules/Project.php?denied=not_allowed');
    exit();
}

$deletedBy = $_SESSION['user_id'] ?? null;
$deletedAt = date('Y-m-d H:i:s');

$ok = false;

$conn->begin_transaction();

try {

    // Lock the risk record during deletion
    $lockStmt = $conn->prepare("
        SELECT *
        FROM risk_register
        WHERE risk_id = ?
        FOR UPDATE
    ");

    $lockStmt->bind_param('i', $risk_id);
    $lockStmt->execute();

    $rowToDelete = $lockStmt
        ->get_result()
        ->fetch_assoc();

    $lockStmt->close();

    // Recheck permission
    if (!$rowToDelete || !can_delete_risk($rowToDelete)) {
        throw new Exception('Risiko tidak boleh dipadam.');
    }

    // Retrieve additional controls
    $controlStmt = $conn->prepare("
        SELECT control_id, control_description, pic
        FROM additional_controls
        WHERE risk_id = ?
        ORDER BY control_id ASC
        FOR UPDATE
    ");

    $controlStmt->bind_param('i', $risk_id);
    $controlStmt->execute();

    $additionalControls = $controlStmt
        ->get_result()
        ->fetch_all(MYSQLI_ASSOC);

    $controlStmt->close();

    // Include additional controls in deletion history
    $rowToDelete['additional_controls'] = $additionalControls;

    // Keep a readable audit summary without depending on the legacy column.
    $peristiwa = $rowToDelete['peristiwa'] ?? '';
    $rootCause = $rowToDelete['root_cause'] ?? '';
    $impactDescription = $rowToDelete['impact_description'] ?? '';
    $auditDescription = ($rootCause === '' && $impactDescription === '')
        ? $peristiwa
        : "Peristiwa: " . $peristiwa . "\n"
            . "Punca Utama: " . $rootCause . "\n"
            . "Keterangan Impak: " . $impactDescription;

    // The audit summary is TEXT; the full descriptions remain in JSON.
    if (strlen($auditDescription) > 65535) {
        $auditDescription = $peristiwa;
    }
    unset($rowToDelete['risk_description']);

    $riskData = json_encode(
        $rowToDelete,
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );

    // Save deletion history
    $logStmt = $conn->prepare("
        INSERT INTO risk_deletion_log
            (
                risk_id,
                risk_number,
                risk_description,
                risk_data,
                deleted_by,
                deleted_at
            )
        VALUES (?, ?, ?, ?, ?, ?)
    ");

    $logStmt->bind_param(
        'isssis',
        $risk_id,
        $rowToDelete['risk_number'],
        $auditDescription,
        $riskData,
        $deletedBy,
        $deletedAt
    );

    if (!$logStmt->execute()) {
        throw new Exception($logStmt->error);
    }

    $logStmt->close();

    // Delete additional controls first
    $deleteControlsStmt = $conn->prepare("
        DELETE FROM additional_controls
        WHERE risk_id = ?
    ");

    $deleteControlsStmt->bind_param('i', $risk_id);

    if (!$deleteControlsStmt->execute()) {
        throw new Exception($deleteControlsStmt->error);
    }

    $deleteControlsStmt->close();

    // Delete the risk
    $delStmt = $conn->prepare("
        DELETE FROM risk_register
        WHERE risk_id = ?
    ");

    $delStmt->bind_param('i', $risk_id);

    if (!$delStmt->execute()) {
        throw new Exception($delStmt->error);
    }

    $delStmt->close();

    // Commit all changes
    if (!$conn->commit()) {
        throw new Exception($conn->error);
    }

    $ok = true;

} catch (Throwable $e) {

    $conn->rollback();

    error_log(
        'Risk deletion failed: ' . $e->getMessage()
    );
}

header(
    'Location: /modules/Project.php?deleted=' .
    ($ok ? '1' : '0')
);

exit();