<?php
require_once __DIR__.'/action_session.php';
require_action_session();
$current_page = basename($_SERVER['PHP_SELF']);
require_once __DIR__ . '/auth.php';
$restrictedPages = [
    'dashboard.php',
    'Project.php',
    'ProjectDetails.php',
    'GenerateReport.php',
    'EditRisk.php',
    'RiskRegister.php',
    'RiskReview.php'
];

if (in_array($current_page, $restrictedPages, true)
    && !can_access_risk_pages()) {
    header('Location: /profile.php');
    exit();
}

if (($current_page === 'RiskRegister.php' && !can_create_risk())
    || ($current_page === 'RiskReview.php' && !can_review_risks())) {
    header('Location: /profile.php');
    exit();
}

// Notification count is scoped to the authenticated recipient.
$notificationCount = null;
if (can_access_notifications() && !empty($_SESSION['user_id'])) {
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/notifications.php';
    try { $notificationCount = notification_unread_count($conn, (int)$_SESSION['user_id']); }
    catch (Throwable $e) { error_log('Notification count: ' . $e->getMessage()); }
}

// ── Active-link helper for the sidebar ────────────
$activePage = $current_page;
$projekPages = ['Project.php', 'ProjectDetails.php', 'EditRisk.php', 'RiskRegister.php', 'GenerateReport.php'];
$semakanPages = ['RiskReview.php'];
$auditPages   = ['AuditLog.php'];

function nav_active(string $page, array $group = []): string
{
    global $activePage;
    if ($activePage === $page || in_array($activePage, $group, true)) {
        return ' active';
    }
    return '';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>e-RMS | Project Risk Management</title>
    <link rel="icon" type="image/png" href="/uitmlogoonly.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="/css/style.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chartjs-chart-matrix@2"></script>
    <script>
    // Apply the saved sidebar state before first paint to avoid a flash.
    (function () {
        try {
            if (localStorage.getItem('erms.sidebarCollapsed') === '1') {
                document.documentElement.classList.add('sidebar-collapsed');
            }
        } catch (e) { /* localStorage may be blocked; ignore */ }
    })();
    </script>
</head>
<body>

<!-- Mobile off-canvas backdrop -->
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>

<div class="app-shell">

    <!-- ── Sidebar (full height, spans to the top) ────────── -->
    <aside class="sidebar" id="appSidebar">
        <div class="sidebar-brand">
            <a href="/dashboard.php" class="text-decoration-none">
                <span class="sidebar-brand-full"> <img src="/uitmlogoonly.png" width="32" height="40"> e-RMS</span>
                <span class="sidebar-brand-mini">
                    <img src="/uitmlogoonly.png" width="32" height="40">
                </span>
            </a>
        </div>

        <nav class="sidebar-nav">
            <ul class="nav flex-column">
                <?php if (can_access_risk_pages()): ?>
                <li class="nav-item">
                    <a class="nav-link<?php echo nav_active('dashboard.php'); ?>"
                       href="/dashboard.php" title="Dashboard">
                        <i class="bi bi-speedometer2"></i>
                        <span class="nav-label">Dashboard</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link<?php echo nav_active('Project.php', $projekPages); ?>"
                       href="/modules/Project.php" title="Projek">
                        <i class="bi bi-folder2-open"></i>
                        <span class="nav-label">Projek</span>
                    </a>
                </li>
                <?php endif; ?>
                <?php if (can_create_risk()): ?>
                <li class="nav-item">
                    <a class="nav-link<?php echo nav_active('RiskRegister.php'); ?>"
                       href="/modules/RiskRegister.php" title="Daftar Risiko">
                        <i class="bi bi-plus-square"></i>
                        <span class="nav-label">Daftar Risiko</span>
                    </a>
                </li>
                <?php endif; ?>
                <?php if (can_review_risks()): ?>
                <li class="nav-item">
                    <a class="nav-link<?php echo nav_active('RiskReview.php', $semakanPages); ?>"
                       href="/modules/RiskReview.php" title="Semakan">
                        <i class="bi bi-check2-square"></i>
                        <span class="nav-label">Semakan</span>
                    </a>
                </li>
                <?php endif; ?>
                <?php if (($_SESSION['role'] ?? '') === 'admin'): ?>
                <li class="nav-item">
                    <a class="nav-link<?php echo nav_active('ManageUsers.php', ['RegisterUser.php']); ?>" href="/modules/ManageUsers.php" title="Pengurusan Pengguna">
                        <i class="bi bi-people"></i><span class="nav-label">Pengurusan Pengguna</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link<?php echo nav_active('AuditLog.php', $auditPages); ?>"
                       href="/modules/AuditLog.php" title="Audit Log">
                        <i class="bi bi-journal-text"></i>
                        <span class="nav-label">Audit Log</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link<?php echo nav_active('AdminPasswordRequests.php'); ?>"
                       href="/modules/AdminPasswordRequests.php" title="Permintaan Kata Laluan">
                        <i class="bi bi-key"></i>
                        <span class="nav-label">Permintaan Kata Laluan</span>
                    </a>
                </li>
                <?php endif; ?>
            </ul>

            <hr class="sidebar-divider">

            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link<?php echo nav_active('profile.php'); ?>"
                       href="/profile.php" title="Profil">
                        <i class="bi bi-person-circle"></i>
                        <span class="nav-label">Profil</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="/logout.php" title="Log Keluar">
                        <i class="bi bi-box-arrow-right"></i>
                        <span class="nav-label">Log Keluar</span>
                    </a>
                </li>
            </ul>
        </nav>

        <button type="button" class="sidebar-toggle" id="sidebarToggle"
                aria-label="Togol menu sisi" title="Togol menu sisi">
            <i class="bi bi-chevron-double-left toggle-icon"></i>
        </button>
    </aside>

    <!-- ── Main column ─────────────────────────────────────── -->
    <div class="app-main">

        <!-- Mobile-only bar: just the hamburger + wordmark.
             Hidden entirely on desktop (d-lg-none). -->
        <div class="mobile-topbar d-lg-none">
            <button class="btn btn-link text-white p-0 me-2" type="button"
                    id="mobileSidebarBtn" aria-label="Buka menu">
                <i class="bi bi-list fs-3"></i>
            </button>
            <a class="navbar-brand mb-0 text-white text-decoration-none" href="/dashboard.php">e-RMS</a>
        </div>
        
        <?php if (can_access_notifications() && $current_page !== 'GenerateReport.php'): ?>
        <div class="d-flex justify-content-end px-4 pt-3 no-print">
            <a href="/modules/Notifications.php" class="btn btn-outline-secondary" aria-label="Notifikasi">
                <i class="bi bi-bell"></i> Notifikasi
                <?php if ($notificationCount > 0): ?>
                    <span class="badge bg-danger"><?php echo $notificationCount; ?></span>
                <?php endif; ?>
            </a>
        </div>
        <?php endif; ?>
        <main class="app-content">
            <div class="container-fluid mt-4">