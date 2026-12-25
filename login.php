<?php
session_start();
require_once 'config/database.php';

$error = "";
if (isset($_GET['timeout'])) {
    $error = 'Sesi anda telah tamat kerana tidak aktif selama 2 jam. Sila log masuk semula.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    // Include ptj_id, must_change_password, and exclude soft-deleted users
    $stmt = $conn->prepare("
        SELECT user_id, name, password, role, ptj_id, owner_id,
               must_change_password, last_login
        FROM user
        WHERE email = ?
          AND status = 'active'
          AND deleted_at IS NULL
    ");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows === 1) {
        $user = $result->fetch_assoc();

        if (password_verify($password, $user['password'])) {
            // Resolve active PTJ — prefer user_ptj primary, fall back to user.ptj_id
            $activePtjId = $user['ptj_id'];
            $ptjStmt = $conn->prepare("
                SELECT ptj_id
                FROM user_ptj
                WHERE user_id = ?
                ORDER BY is_primary DESC, ptj_id ASC
                LIMIT 1
            ");
            $ptjStmt->bind_param('i', $user['user_id']);
            $ptjStmt->execute();
            $ptjRow = $ptjStmt->get_result()->fetch_assoc();
            $ptjStmt->close();

            if ($ptjRow) {
                $activePtjId = $ptjRow['ptj_id'];
            }

            // Prevent session fixation
            session_regenerate_id(true);

            $_SESSION['user_id'] = $user['user_id'];
            $_SESSION['user_name'] = $user['name'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['ptj_id'] = $activePtjId;
            $_SESSION['owner_id'] = $user['owner_id'];
            $_SESSION['previous_login'] = $user['last_login'];
            $_SESSION['last_activity'] = time();

            // Force password change if flagged
            $_SESSION['must_change_password'] = (bool)$user['must_change_password'];

            // Stamp login time
            $stamp = $conn->prepare("UPDATE user SET last_login = NOW() WHERE user_id = ?");
            $stamp->bind_param('i', $user['user_id']);
            $stamp->execute();
            $stamp->close();

            // Redirect
            if ($_SESSION['must_change_password']) {
                header("Location: change_password.php");

            } elseif (in_array($user['role'], [
                'project_coordinator',
                'pengarah_pusat_risiko'
            ], true)) {
                header("Location: profile.php");

            } else {
                header("Location: dashboard.php");
            }
            exit();
        }
    }

    // Same message whether email wasn't found or password was wrong
    $error = "ID Pengguna atau Kata Laluan tidak sah.";
    $stmt->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Login to e-RMS</title>
    <link rel="icon" type="image/png" href="/uitmlogoonly.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="css/style.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
</head>
<body class="login-body">
<div class="login-card">
    <img src="uitmlogo.png" width="150" class="center-img login-logo">
    <h5 class="text-center"><strong>Sistem Pengurusan Risiko</strong></h5>
    <p class="text-center text-muted">(e-RMS)</p>

    <?php if ($error): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="POST" action="login.php">
        <div class="mb-3">
            <label class="form-label">ID Pengguna</label>
            <input type="email" name="email" class="form-control" required autofocus>
        </div>
        <div class="mb-3">
            <label class="form-label">Kata Laluan</label>
            <input type="password" name="password" class="form-control" required>
        </div>
        <div class="d-grid">
            <button type="submit" class="btn btn-primary">Log Masuk</button>
        </div>
    </form>
    <div class="text-center mt-3" style="font-size: .85rem;">
        <a href="forgot_password.php" style="color: #5b2482; text-decoration: none;">Lupa kata laluan?</a>
    </div>
    <p class="login-foot">Developed by Amirah Izzati</p>
</div>
</body>
</html>