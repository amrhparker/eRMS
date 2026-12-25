<?php
require_once __DIR__ . '/includes/action_session.php';
require_action_session(true);


require_once 'config/database.php';
require_once __DIR__.'/includes/auth.php';

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$error = '';
$forced = !empty($_SESSION['must_change_password']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals(csrf_token(), $_POST['csrf_token'])) { http_response_code(403); exit('Permintaan tidak sah.'); }
    foreach (['current_password','new_password','confirm_password'] as $field) { if (!is_string($_POST[$field] ?? null)) { http_response_code(400); exit('Permintaan tidak sah.'); } }
    $current = $_POST['current_password'] ?? '';
    $new     = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if (strlen($new) < 8 || strlen($new) > 72) {
        $error = 'Kata laluan baharu mesti mengandungi antara 8 hingga 72 aksara.';
    } elseif (strpos($new, "\0") !== false) {
        $error = 'Kata laluan baharu mengandungi aksara yang tidak sah.';
    } elseif ($new !== $confirm) {
        $error = 'Pengesahan kata laluan tidak sepadan.';
    } elseif ($new === $current) {
        $error = 'Kata laluan baharu mestilah berbeza daripada kata laluan semasa.';
    } else {
        $stmt = $conn->prepare("SELECT password FROM user WHERE user_id = ?");
        $stmt->bind_param('i', $_SESSION['user_id']);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row || !password_verify($current, $row['password'])) {
            $error = 'Kata laluan semasa tidak tepat.';
        } else {
            $hash = password_hash($new, PASSWORD_BCRYPT, ['cost' => 12]);
            $upd = $conn->prepare("
                UPDATE user
                SET password = ?, must_change_password = 0
                WHERE user_id = ?
            ");
            $upd->bind_param('si', $hash, $_SESSION['user_id']);
            $upd->execute();
            $upd->close();

            $_SESSION['must_change_password'] = false;

            if (in_array($_SESSION['role'] ?? '', [
                'project_coordinator',
                'pengarah_pusat_risiko'
            ], true)) {
                header('Location: profile.php');
            } else {
                header('Location: dashboard.php');
            }

            exit();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ms">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tukar Kata Laluan | e-RMS</title>
    <link rel="icon" type="image/png" href="/uitmlogoonly.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/style.css">
    <style>
        .login-body { height: auto; min-height: 100vh; padding: 24px 16px; }
        .pw-card { min-height: 0; max-width: 420px; padding: 32px 32px 24px; }
        .pw-card .pw-logo { width: 110px; margin: 0 auto 18px; }
        .pw-card h5 { font-weight: 700; color: #3b1556; }
        .pw-intro { font-size: .875rem; color: #6c6c7e; margin-bottom: 20px; }
        .pw-card .form-label { font-size: .8rem; font-weight: 600; color: #4a4a5c; margin-bottom: 4px; }
        .pw-card .form-control { padding: .6rem .75rem; border-radius: 8px; }
        .pw-card .form-control:focus { border-color: #5b2482; box-shadow: 0 0 0 .2rem rgba(91,36,130,.15); }
        .pw-card .btn-primary { background: #5b2482; border-color: #5b2482; padding: .65rem; font-weight: 600; border-radius: 8px; }
        .pw-card .btn-primary:hover { background: #4a1c68; border-color: #4a1c68; }
        .pw-hint { font-size: .75rem; color: #8a8a9c; margin-top: 4px; }
        .pw-toggle { font-size: .8rem; color: #6c6c7e; }
        .pw-links { text-align: center; font-size: .82rem; margin-top: 16px; }
        .pw-links a { color: #5b2482; text-decoration: none; }
        .pw-links a:hover { text-decoration: underline; }
    </style>
</head>
<body class="login-body">
<div class="login-card pw-card">
    <img src="uitmlogo.png" class="pw-logo d-block" alt="UiTM">
    <h5 class="text-center mb-1">Tukar Kata Laluan</h5>
    <p class="text-center pw-intro">
        <?php if ($forced): ?>
            Atas faktor keselamatan, sila tetapkan kata laluan baharu sebelum meneruskan.
        <?php else: ?>
            Masukkan kata laluan semasa dan pilih kata laluan baharu.
        <?php endif; ?>
    </p>

    <?php if ($error): ?>
        <div class="alert alert-danger py-2 small" role="alert"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="POST" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <div class="mb-3">
            <label class="form-label" for="current_password">Kata Laluan Semasa</label>
            <input type="password" id="current_password" name="current_password"
                   class="form-control" required autofocus autocomplete="current-password">
        </div>
        <div class="mb-3">
            <label class="form-label" for="new_password">Kata Laluan Baharu</label>
            <input type="password" id="new_password" name="new_password"
                   class="form-control" required minlength="8" autocomplete="new-password">
            <div class="form-text">
                Sekurang-kurangnya 8 aksara dan maksimum 72 aksara.
                Kata laluan baharu mestilah berbeza daripada kata laluan semasa.
            </div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="confirm_password">Sahkan Kata Laluan Baharu</label>
            <input type="password" id="confirm_password" name="confirm_password"
                   class="form-control" required minlength="8" autocomplete="new-password">
        </div>
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" id="showPw">
            <label class="form-check-label pw-toggle" for="showPw">Tunjukkan kata laluan</label>
        </div>
        <div class="d-grid">
            <button class="btn btn-primary" type="submit">Tukar Kata Laluan</button>
        </div>
    </form>

    <div class="pw-links">
        <?php if ($forced): ?>
            <a href="logout.php">Log keluar</a>
        <?php else: ?>
            <a href="dashboard.php">&larr; Kembali</a>
        <?php endif; ?>
    </div>
</div>

<script>
document.getElementById('showPw').addEventListener('change', function () {
    ['current_password', 'new_password', 'confirm_password'].forEach(function (id) {
        document.getElementById(id).type = document.getElementById('showPw').checked ? 'text' : 'password';
    });
});
</script>
</body>
</html>