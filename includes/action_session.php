<?php
// Session guard for standalone authenticated endpoints (no HTML output).
function require_action_session(bool $allowPasswordChange = false): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $authenticated = !empty($_SESSION['user_id']) && !empty($_SESSION['user_name']);
    $expired = $authenticated && (time() - (int)($_SESSION['last_activity'] ?? 0) > 7200);
    if (!$authenticated || $expired) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'],
                $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        header('Location: /login.php' . ($expired ? '?timeout=1' : ''));
        exit;
    }
    // Revalidate account availability before any authenticated operation.
    global $conn;
    require_once __DIR__ . '/../config/database.php';
    try {
        $uid = (int)$_SESSION['user_id'];
        $stmt = $conn->prepare("SELECT u.role, u.must_change_password, u.owner_id,
            CASE WHEN u.role IN ('risk_owner', 'program_director') THEN u.ptj_id
                 ELSE COALESCE((SELECT up.ptj_id FROM user_ptj up
                     WHERE up.user_id = u.user_id
                     ORDER BY up.is_primary DESC, up.ptj_id ASC LIMIT 1), u.ptj_id)
            END AS active_ptj_id
            FROM `user` u WHERE u.user_id=? AND u.status='active' AND u.deleted_at IS NULL");
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $account = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('Account session validation failed');
        http_response_code(503); exit('Sistem tidak dapat mengesahkan sesi.');
    }
    if (!$account || $account['role'] !== ($_SESSION['role'] ?? '')) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time()-42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        header('Location: /login.php'); exit;
    }
    $_SESSION['ptj_id'] = $account['active_ptj_id'] === null ? null : (int)$account['active_ptj_id'];
    $_SESSION['owner_id'] = $account['owner_id'] === null ? null : (int)$account['owner_id'];
    $_SESSION['must_change_password'] = (bool)$account['must_change_password'];
    if (!$allowPasswordChange && !empty($_SESSION['must_change_password'])) {
        header('Location: /change_password.php');
        exit;
    }
    $_SESSION['last_activity'] = time();
}
