<?php
require_once __DIR__ . '/../includes/action_session.php';
require_action_session();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

if (empty($_SESSION['user_id']) || !can_access_notifications() || !empty($_SESSION['must_change_password']) ||
    time() - (int) ($_SESSION['last_activity'] ?? 0) > 7200 || !is_string($_POST['csrf_token'] ?? null) || !hash_equals(csrf_token(), $_POST['csrf_token'])) {
    http_response_code(403);
    exit('Permintaan tidak dibenarkan.');
}

$uid = (int) $_SESSION['user_id'];
$action = $_POST['action'] ?? '';
$id = (int) ($_POST['notification_id'] ?? 0);
$page = max(1, min(1000000, (int) ($_POST['page'] ?? 1)));

$destination = '/modules/Notifications.php?page=' . $page;

try {
    if ($action === 'all') {
        $stmt = $conn->prepare(
            'UPDATE notifications
             SET is_read = 1, read_at = NOW()
             WHERE user_id = ? AND is_read = 0'
        );

        $stmt->bind_param('i', $uid);

    } elseif (in_array($action, ['read', 'unread', 'open'], true) && $id > 0) {
        if ($action === 'open') {
            $stmt = $conn->prepare(
                'SELECT r.*
                 FROM notifications n
                 JOIN risk_register r ON r.risk_id = n.risk_id
                 WHERE n.notification_id = ? AND n.user_id = ?'
            );

            $stmt->bind_param('ii', $id, $uid);
            $stmt->execute();

            $risk = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$risk || !can_view_risk($risk)) {
                http_response_code(403);
                exit('Risiko tidak boleh diakses.');
            }

            if (
                is_program_director()
                && is_pending_program_correction($risk)
                && can_edit_risk($risk)
            ) {
                $destination =
                    '/modules/EditRisk.php?id='
                    . (int) $risk['risk_id'];
            } else {
                $destination =
                    '/modules/ProjectDetails.php?id='
                    . (int) $risk['risk_id'];
            }
        }

        $sql = $action === 'unread'
            ? 'UPDATE notifications
               SET is_read = 0, read_at = NULL
               WHERE notification_id = ? AND user_id = ?'
            : 'UPDATE notifications
               SET read_at = IF(is_read = 0, NOW(), read_at), is_read = 1
               WHERE notification_id = ? AND user_id = ?';

        $stmt = $conn->prepare($sql);
        $stmt->bind_param('ii', $id, $uid);

    } else {
        http_response_code(400);
        exit('Permintaan tidak sah.');
    }

    if (!$stmt->execute()) {
        throw new RuntimeException($stmt->error);
    }

    $stmt->close();

} catch (Throwable $e) {
    error_log('Notification action: ' . $e->getMessage());

    http_response_code(500);
    exit('Ralat semasa mengemas kini notifikasi.');
}

header('Location: ' . $destination);
exit;