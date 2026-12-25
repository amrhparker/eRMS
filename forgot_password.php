<?php
// This is a public (not-logged-in) form, so its CSRF token does not rely on the PHP session.
// It uses a "double-submit cookie": a random token is kept in a cookie AND in a hidden form
// field, and both must match when the form is posted. This keeps working even if the server
// loses the anonymous PHP session between loading the form and submitting it.
require_once __DIR__ . '/config/database.php';

const FP_COOKIE = 'fp_csrf';
const FP_DIAG   = true;   // TEMPORARY diagnostic line: set to false when the form works

$cookieToken = $_COOKIE[FP_COOKIE] ?? '';
$cookieSent  = is_string($cookieToken) && preg_match('/^[a-f0-9]{64}$/', $cookieToken) === 1;
$csrf        = $cookieSent ? $cookieToken : bin2hex(random_bytes(32));

if (!$cookieSent) {
    setcookie(FP_COOKIE, $csrf, [
        'expires'  => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function fp_diag(bool $cookieSent): string
{
    return implode(' | ', [
        'kuki_token_diterima=' . ($cookieSent ? 'ya' : 'tidak'),
        'jumlah_kuki=' . count($_COOKIE),
        'hos=' . ($_SERVER['HTTP_HOST'] ?? '?'),
        'PHP=' . PHP_VERSION,
    ]);
}

$errors  = [];
$success = false;
$email   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $posted = isset($_POST['csrf_token']) ? (string)$_POST['csrf_token'] : '';
    // Short code so we can tell WHY the token failed:
    //  F1 = browser sent no token cookie, F3 = the form did not post a token, F4 = cookie and form differ
    $code = null;
    if ($posted === '')                            { $code = 'F3'; }
    elseif (!$cookieSent)                          { $code = 'F1'; }
    elseif (!hash_equals($cookieToken, $posted))   { $code = 'F4'; }
    if ($code !== null) {
        $errors[] = 'Token keselamatan tidak sah. Sila muat semula halaman. (Kod: ' . $code . ')'
                  . (FP_DIAG ? ' [' . fp_diag($cookieSent) . ']' : '');
    }

    $email = trim($_POST['email'] ?? '');

    if ($email === '') {
        $errors[] = 'Sila masukkan alamat emel.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)
              || !preg_match('/@uitm\.edu\.my$/i', $email)) {
        $errors[] = 'Emel mesti berformat nama@uitm.edu.my.';
    }

    if (empty($errors)) {
      try {
        $stmt = $conn->prepare("
            SELECT user_id
            FROM user
            WHERE email = ?
              AND status = 'active'
              AND deleted_at IS NULL
            LIMIT 1
        ");
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($user) {
            $throttle = $conn->prepare("
                SELECT
                    SUM(requested_at > NOW() - INTERVAL 15 MINUTE) AS last15,
                    SUM(requested_at > NOW() - INTERVAL 1 DAY)     AS last24
                FROM password_request
                WHERE user_id = ?
            ");
            $throttle->bind_param('i', $user['user_id']);
            $throttle->execute();
            $counts = $throttle->get_result()->fetch_assoc();
            $throttle->close();

            if ((int)$counts['last15'] < 1 && (int)$counts['last24'] < 3) {
                $supersede = $conn->prepare("
                    UPDATE password_request
                    SET status = 'rejected', actioned_at = NOW()
                    WHERE user_id = ? AND status = 'pending'
                ");
                $supersede->bind_param('i', $user['user_id']);
                $supersede->execute();
                $supersede->close();

                $ins = $conn->prepare("
                    INSERT INTO password_request (user_id, email)
                    VALUES (?, ?)
                ");
                $ins->bind_param('is', $user['user_id'], $email);
                $ins->execute();
                $ins->close();
            }
        }

        $success = true;
      } catch (Throwable $e) {
        error_log('Forgot password failed: ' . $e->getMessage());
        $errors[] = 'Ralat sistem. Sila cuba sebentar lagi atau hubungi pentadbir.';
      }
    }
}
?>
<!DOCTYPE html>
<html lang="ms">
<head>
    <meta charset="UTF-8">
    <title>Lupa Kata Laluan | e-RMS</title>
    <link rel="icon" type="image/png" href="/uitmlogoonly.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="css/style.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
    <style>
        .login-body { height: auto; min-height: 100vh; padding: 24px 16px; }
        .fp-card { min-height: 0; max-width: 420px; padding: 32px 32px 24px; }
        .fp-card .fp-logo { width: 110px; margin: 0 auto 18px; }
        .fp-card h5 { font-weight: 700; color: #3b1556; }
        .fp-intro { font-size: .875rem; color: #6c6c7e; margin-bottom: 20px; }
        .fp-card .form-label { font-size: .8rem; font-weight: 600; color: #4a4a5c; margin-bottom: 4px; }
        .fp-card .form-control { padding: .6rem .75rem; border-radius: 8px; }
        .fp-card .form-control:focus { border-color: #5b2482; box-shadow: 0 0 0 .2rem rgba(91,36,130,.15); }
        .fp-card .btn-primary { background: #5b2482; border-color: #5b2482; padding: .65rem; font-weight: 600; border-radius: 8px; }
        .fp-card .btn-primary:hover { background: #4a1c68; border-color: #4a1c68; }
        .fp-links { text-align: center; font-size: .82rem; margin-top: 16px; }
        .fp-links a { color: #5b2482; text-decoration: none; }
        .fp-links a:hover { text-decoration: underline; }
    </style>
</head>
<body class="login-body">
<div class="login-card fp-card">
    <img src="uitmlogo.png" class="fp-logo d-block" alt="UiTM">
    <h5 class="text-center mb-1">Lupa Kata Laluan</h5>
    <p class="text-center fp-intro">
        Masukkan emel UiTM anda. Pentadbir akan menjana kata laluan sementara untuk anda.
    </p>

    <?php if ($success): ?>
        <div class="alert alert-success small">
            Permintaan anda telah dihantar. Sila hubungi pentadbir sistem untuk mendapatkan
            kata laluan sementara. Anda perlu menukar kata laluan selepas log masuk.
        </div>
        <div class="d-grid">
            <a href="login.php" class="btn btn-primary">Kembali</a>
        </div>
    <?php else: ?>
        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger py-2 small" role="alert">
                <ul class="mb-0 ps-3">
                    <?php foreach ($errors as $err): ?>
                        <li><?= htmlspecialchars($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="POST" action="forgot_password.php" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <div class="mb-3">
                <label class="form-label" for="email">Emel UiTM</label>
                <input type="email" id="email" name="email" class="form-control"
                       placeholder="nama@uitm.edu.my"
                       value="<?= htmlspecialchars($email) ?>"
                       pattern="^[^@\s]+@uitm\.edu\.my$"
                       title="Mesti berformat nama@uitm.edu.my"
                       required autofocus>
            </div>
            <div class="d-grid">
                <button class="btn btn-primary" type="submit">Hantar Permintaan</button>
            </div>
        </form>
    <?php endif; ?>

    <div class="fp-links">
        <a href="login.php">&larr; Kembali</a>
    </div>
</div>
</body>
</html>