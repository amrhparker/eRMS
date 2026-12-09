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
        $stmt = $conn->prepare("SELECT role, must_change_password FROM `user` WHERE user_id=? AND status='active' AND deleted_at IS NULL");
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
    $_SESSION['must_change_password'] = (bool)$account['must_change_password'];
    if (!$allowPasswordChange && !empty($_SESSION['must_change_password'])) {
        header('Location: /change_password.php');
        exit;
    }
    $_SESSION['last_activity'] = time();
}
