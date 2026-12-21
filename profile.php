<?php
require_once 'config/database.php';
include 'includes/header.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit();
}

$userId = (int)$_SESSION['user_id'];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function displayOrDash($value) {
    return ($value === null || $value === '') ? '-' : htmlspecialchars($value);
}

$profileErrors  = [];
$profileSuccess = false;
$passwordErrors  = [];
$passwordSuccess = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($csrfToken, $_POST['csrf_token'] ?? '')) {
        $profileErrors[] = 'Token keselamatan tidak sah. Sila cuba semula.';
    } else {
        $action = $_POST['action'] ?? '';

        // --- Update profile (name) ---
        if ($action === 'update_profile') {
            $newName = trim($_POST['name'] ?? '');
            if ($newName === '') {
                $profileErrors[] = 'Nama tidak boleh dibiarkan kosong.';
            } elseif (mb_strlen($newName) > 150) {
                $profileErrors[] = 'Nama tidak boleh melebihi 150 aksara.';
            }
            if (empty($profileErrors)) {
                $stmt = $conn->prepare("UPDATE user SET name = ? WHERE user_id = ?");
                $stmt->bind_param('si', $newName, $userId);
                if ($stmt->execute()) {
                    $_SESSION['user_name'] = $newName;
                    $profileSuccess = true;
                } else {
                    $profileErrors[] = 'Ralat pangkalan data: ' . htmlspecialchars($stmt->error);
                }
                $stmt->close();
            }
            // Force password change before using the system
            if (!empty($_SESSION['must_change_password'])
            && !in_array($current_page, ['change_password.php', 'logout.php'], true)) {
            header('Location: /change_password.php');
            exit();
            }
        }

        // --- Change password ---
        if ($action === 'change_password') {
            $current = $_POST['current_password'] ?? '';
            $new     = $_POST['new_password'] ?? '';
            $confirm = $_POST['confirm_password'] ?? '';

            if ($current === '' || $new === '' || $confirm === '') {
                $passwordErrors[] = 'Semua ruangan kata laluan wajib diisi.';
            } elseif (strlen($new) < 8 || strlen($new) > 72) {
                $passwordErrors[] = 'Kata laluan baharu mesti mengandungi antara 8 hingga 72 bait.';
            } elseif (strpos($new, "\0") !== false) {
                $passwordErrors[] = 'Kata laluan baharu mengandungi aksara yang tidak sah.';
            } elseif ($new !== $confirm) {
                $passwordErrors[] = 'Pengesahan kata laluan tidak sepadan.';
            } elseif ($new === $current) {
                $passwordErrors[] = 'Kata laluan baharu mesti berbeza daripada kata laluan semasa.';
            }

            if (empty($passwordErrors)) {
                $stmt = $conn->prepare("SELECT password FROM user WHERE user_id = ?");
                $stmt->bind_param('i', $userId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$row || !password_verify($current, $row['password'])) {
                    $passwordErrors[] = 'Kata laluan semasa tidak tepat.';
                } else {
                    $newHash = password_hash(
                        $new,
                        PASSWORD_BCRYPT,
                        ['cost' => 12]
                    );
                    $stmt = $conn->prepare("UPDATE user SET password = ? WHERE user_id = ?");
                    $stmt->bind_param('si', $newHash, $userId);
                    if ($stmt->execute()) {
                        $passwordSuccess = true;
                    } else {
                        $passwordErrors[] = 'Ralat pangkalan data: ' . htmlspecialchars($stmt->error);
                    }
                    $stmt->close();
                }
            }
        }
    }
}

// Load user data
$stmt = $conn->prepare("
    SELECT u.user_id, u.name, u.email, u.role, u.status, u.created_at, u.ptj_id, p.ptj_name
    FROM user u
    LEFT JOIN ptj p ON u.ptj_id = p.ptj_id
    WHERE u.user_id = ?
");
$stmt->bind_param('i', $userId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    session_unset();
    session_destroy();
    header('Location: login.php');
    exit();
}

$previousLogin = $_SESSION['previous_login'] ?? null;

// Role-specific activity data
$role = $user['role'];
$ptjId = (int)($user['ptj_id'] ?? 0);
// Load the names of all authorized PTJ assignments.
$assignedPtjNames = [];

if (!empty($user['ptj_name'])) {
    $assignedPtjNames[$ptjId] = $user['ptj_name'];
}

if (is_risk_owner() || is_ptj_coordinator()) {
    $assignedIds = assigned_ptj_ids();
    if (!empty($assignedIds)) {
        $ptjList = implode(
            ',',
            array_map('intval', $assignedIds)
        );
        $result = $conn->query("
            SELECT ptj_id, ptj_name
            FROM ptj
            WHERE ptj_id IN ({$ptjList})
            ORDER BY ptj_name ASC
        ");
        while ($row = $result->fetch_assoc()) {
            $assignedPtjNames[(int)$row['ptj_id']] =
                $row['ptj_name'];
        }
        $result->free();
    }
}

// PROGRAM DIRECTOR:
// Personally registered risks within authorized visibility.
$myRiskCount = 0;
$correctionCount = 0;
$recentRisks = [];

if (is_program_director()) {
    $visibility = risk_visibility_sql('r');

    $stmt = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM risk_register r
        WHERE r.created_by = ?
          AND {$visibility}
    ");

    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $myRiskCount = (int)$stmt->get_result()->fetch_assoc()['total'];
    $stmt->close();
    $stmt = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM risk_register r
        WHERE r.created_by = ?
        AND {$visibility}
        AND r.risk_status = 'Baiki Semula'
        AND r.workflow_stage = 'program_director'
    ");

    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $correctionCount = (int)$stmt->get_result()->fetch_assoc()['total'];
    $stmt->close();
    $stmt = $conn->prepare("
        SELECT
            r.risk_id,
            r.risk_number,
            r.peristiwa,
            r.risk_level,
            r.risk_status
        FROM risk_register r
        WHERE r.created_by = ?
          AND {$visibility}
        ORDER BY r.risk_id DESC
        LIMIT 5
    ");

    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $recentRisks = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}

// PTJ COORDINATOR: review activity
$coordinatorPending = 0;
$coordinatorForwarded = 0;
$coordinatorReturned = 0;
$recentCoordinatorReviews = [];

if (is_ptj_coordinator()) {
    $visibility = risk_visibility_sql('r');

    $result = $conn->query("
        SELECT COUNT(*) AS total
        FROM risk_register r
        WHERE {$visibility}
          AND r.risk_status = 'Perancangan Tindakan'
          AND r.workflow_stage = 'ptj_coordinator'
    ");

    $coordinatorPending =
        (int)$result->fetch_assoc()['total'];

    $result->free();

    $stmt = $conn->prepare("
        SELECT
            SUM(
                u.old_status = 'Perancangan Tindakan'
                AND u.new_status = 'Perancangan Tindakan'
            ) AS forwarded,
            SUM(
                u.new_status = 'Baiki Semula'
            ) AS returned
        FROM risk_update u
        JOIN risk_register r
            ON r.risk_id = u.risk_id
        WHERE u.updated_by = ?
          AND {$visibility}
    ");

    $stmt->bind_param('i', $userId);
    $stmt->execute();

    $counts = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $coordinatorForwarded =
        (int)($counts['forwarded'] ?? 0);

    $coordinatorReturned =
        (int)($counts['returned'] ?? 0);

    $stmt = $conn->prepare("
        SELECT
            u.update_date,
            u.old_status,
            u.new_status,
            u.remarks,
            r.risk_id,
            r.risk_number,
            r.peristiwa
        FROM risk_update u
        JOIN risk_register r
            ON r.risk_id = u.risk_id
        WHERE u.updated_by = ?
          AND {$visibility}
          AND (
              (
                  u.old_status = 'Perancangan Tindakan'
                  AND u.new_status = 'Perancangan Tindakan'
              )
              OR u.new_status = 'Baiki Semula'
          )
        ORDER BY u.update_date DESC, u.update_id DESC
        LIMIT 5
    ");

    $stmt->bind_param('i', $userId);
    $stmt->execute();

    $recentCoordinatorReviews =
        $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $stmt->close();
}

// RISK OWNER: review activity
$pendingCount    = 0;
$approvedCount   = 0;
$rejectedCount   = 0;
$sentBackCount   = 0;
$recentReviews   = [];
if ($role === 'risk_owner') {
    // Count pending risks across authorized Risk Owner assignments.
    $visibility = risk_visibility_sql('r');
    $result = $conn->query("
        SELECT
            r.risk_id,
            r.ptj_id,
            r.risk_owner_id
        FROM risk_register r
        WHERE {$visibility}
        AND r.risk_status = 'Perancangan Tindakan'
        AND r.workflow_stage = 'risk_owner'
    ");
    $pendingCount = 0;
    while ($risk = $result->fetch_assoc()) {
        if (is_assigned_risk_owner($risk)) {
            $pendingCount++;
        }
    }
    $result->free();

    /// Their review actions within currently authorized PTJs.
    $stmt = $conn->prepare("
    SELECT
        SUM(u.new_status = 'Diterima')     AS diterima,
        SUM(u.new_status = 'Ditolak')      AS ditolak,
        SUM(u.new_status = 'Baiki Semula') AS baiki_semula
    FROM risk_update u
    JOIN risk_register r
        ON r.risk_id = u.risk_id
    WHERE u.updated_by = ?
    AND {$visibility}
    AND u.new_status IN (
        'Diterima',
        'Ditolak',
        'Baiki Semula'
    )
    ");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $counts = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $approvedCount = (int)($counts['diterima'] ?? 0);
    $rejectedCount = (int)($counts['ditolak'] ?? 0);
    $sentBackCount = (int)($counts['baiki_semula'] ?? 0);

    // Recent reviews within currently authorized PTJs.
    $stmt = $conn->prepare("
    SELECT u.update_date, u.new_status, u.remarks,
        r.risk_id, r.risk_number, r.peristiwa
    FROM risk_update u
    JOIN risk_register r
        ON r.risk_id = u.risk_id
    WHERE u.updated_by = ?
    AND {$visibility}
    AND u.new_status IN (
        'Diterima',
        'Ditolak',
        'Baiki Semula'
    )
    ORDER BY u.update_date DESC, u.update_id DESC
    LIMIT 5
    ");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $recentReviews = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}

// ADMIN: system-wide overview
$sysTotalActive = 0;
$sysPending     = 0;
$sysApproved    = 0;
$sysActiveUsers = 0;
$recentSystemTransitions = [];
if ($role === 'admin') {
    $sysTotalActive = (int)$conn->query("SELECT COUNT(*) AS c FROM active_risks")->fetch_assoc()['c'];
    $sysPending     = (int)$conn->query("SELECT COUNT(*) AS c FROM active_risks WHERE risk_status = 'Perancangan Tindakan'")->fetch_assoc()['c'];
    $sysApproved    = (int)$conn->query("SELECT COUNT(*) AS c FROM risk_register WHERE risk_status = 'Disahkan'")->fetch_assoc()['c'];
    $sysActiveUsers = (int)$conn->query("SELECT COUNT(*) AS c FROM `user` WHERE deleted_at IS NULL AND status = 'active'")->fetch_assoc()['c'];

    $recentSystemTransitions = $conn->query("
        SELECT u.update_date, u.new_status,
               r.risk_id, r.risk_number,
               usr.display_name
        FROM risk_update u
        JOIN risk_register r ON r.risk_id = u.risk_id
        LEFT JOIN `user` usr ON usr.user_id = u.updated_by
        ORDER BY u.update_date DESC, u.update_id DESC
        LIMIT 5
    ")->fetch_all(MYSQLI_ASSOC);
}

// System-wide queue and personal actions for the two final reviewers.
$reviewPending = $reviewCompleted = $reviewReturned = 0;
if (is_project_coordinator() || is_pengarah_pusat_risiko()) {
    $queueStatus = is_project_coordinator()
        ? 'Diterima'
        : 'Menunggu Pengesahan Pengarah';

    $queueStage = is_project_coordinator()
        ? 'project_coordinator'
        : 'pengarah_pusat_risiko';

    $doneStatus = is_project_coordinator()
        ? 'Menunggu Pengesahan Pengarah'
        : 'Disahkan';

    $stmt = $conn->prepare("
        SELECT COUNT(*) AS c
        FROM risk_register
        WHERE risk_status = ?
        AND workflow_stage = ?
    ");

    $stmt->bind_param(
        'ss',
        $queueStatus,
        $queueStage
    );
    $stmt->execute();
    $reviewPending = (int)$stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();
    $stmt = $conn->prepare("SELECT COUNT(*) AS c FROM risk_update WHERE updated_by = ? AND new_status = ?");
    $stmt->bind_param('is', $userId, $doneStatus);
    $stmt->execute();
    $reviewCompleted = (int)$stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();
    if (is_project_coordinator()) {
        $stmt = $conn->prepare("
            SELECT COUNT(DISTINCT risk_id) AS c
            FROM risk_update
            WHERE updated_by = ?
              AND new_status = 'Baiki Semula'
        ");
    
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $reviewReturned = (int)$stmt->get_result()->fetch_assoc()['c'];
        $stmt->close();
    }
}

function statusBadgeClass($status) {
    return status_badge((string)$status);
}

function roleLabel($role) {
    return [
        'admin'                 => 'Administrator',
        'ptj_coordinator'       => 'PTJ Coordinator',
        'risk_owner'            => 'Pemilik Risiko',
        'project_coordinator'   => 'Project Coordinator',
        'pengarah_pusat_risiko'  => 'Pengarah Pusat Risiko',
        'program_director'      => 'Pengarah Program',
    ][$role] ?? ucfirst((string)$role);
}

function userInitials($name) {
    $parts = preg_split('/\s+/', trim((string)$name), -1, PREG_SPLIT_NO_EMPTY);
    if (!$parts) return '?';
    $first = mb_substr($parts[0], 0, 1);
    $last  = count($parts) > 1 ? mb_substr(end($parts), 0, 1) : '';
    return mb_strtoupper($first . $last);
}

function statusBadge($status) {
    $cls = statusBadgeClass($status);
    $text = $cls === 'warning' ? ' text-dark' : '';
    return '<span class="badge rounded-pill bg-' . $cls . $text . '">' . htmlspecialchars((string)$status) . '</span>';
}

function levelBadge($level) {
    $key = risk_level_badge($level);
    return '<span class="badge rounded-pill level-badge level-' . htmlspecialchars($key) . '">' . htmlspecialchars((string)$level) . '</span>';
}

function statTile($value, $label, $color = 'primary', $extraClass = '') {
    return '<div class="stat-tile stat-' . $color . ' ' . $extraClass . '">'
         . '<div class="stat-value">' . (int)$value . '</div>'
         . '<div class="stat-label">' . htmlspecialchars($label) . '</div></div>';
}
?>

<div class="profile-page">

    <!-- Header card -->
    <div class="card profile-hero p-3 mb-3">
        <div class="d-flex align-items-center gap-3 flex-wrap">
            <div class="profile-avatar"><?php echo htmlspecialchars(userInitials($user['name'])); ?></div>
            <div class="flex-grow-1">
                <h5 class="fw-bold mb-0"><?php echo htmlspecialchars($user['name']); ?></h5>
                <div class="text-muted mb-1"><?php echo displayOrDash($user['email']); ?></div>
                <div class="d-flex gap-2 align-items-center">
                    <span class="badge rounded-pill bg-primary"><?php echo htmlspecialchars(roleLabel($user['role'])); ?></span>
                    <?php if (strtolower((string)$user['status']) === 'active'): ?>
                        <span class="badge rounded-pill bg-success">Aktif</span>
                    <?php else: ?>
                        <span class="badge rounded-pill bg-secondary"><?php echo displayOrDash($user['status']); ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <a href="dashboard.php" class="btn btn-outline-secondary btn-sm align-self-start">&larr; Dashboard</a>
        </div>
    </div>

    <div class="row g-3">
        <!-- Left column -->
        <div class="col-md-5">
            <div class="card p-3 mb-3 profile-card">
                <h6 class="fw-bold mb-3">Maklumat Akaun</h6>
                <div class="info-grid">
                <div class="info-item info-wide">
                <div class="info-label">PTJ</div>
                <div class="info-value">
                    <?php if (empty($assignedPtjNames)): ?>
                        Belum ditetapkan
                    <?php else: ?>
                        <?php foreach ($assignedPtjNames as $id => $name): ?>
                            <div class="mb-1">
                                <?php echo displayOrDash($name); ?>
                                <?php if (count($assignedPtjNames) > 1): ?>
                                    <?php if ((int)$id === $ptjId): ?>
                                        <span class="badge bg-primary">
                                            Utama
                                        </span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">
                                            Tambahan
                                        </span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
                    <div class="info-item">
                        <div class="info-label">Akaun Dicipta</div>
                        <div class="info-value"><?php echo $user['created_at'] ? date('d/m/Y H:i', strtotime($user['created_at'])) : '-'; ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label">Log Masuk Terakhir</div>
                        <div class="info-value"><?php echo $previousLogin ? date('d/m/Y H:i', strtotime($previousLogin)) : 'Pertama kali log masuk'; ?></div>
                    </div>
                </div>
            </div>

            <?php if (is_program_director()): ?>
                <!-- REGISTRATION ACTIVITY CARD -->
                <div class="card p-3 profile-card">
                    <h6 class="fw-bold mb-3">Aktiviti</h6>
                    <div class="stat-grid mb-3">
                        <?php echo statTile(
                            $myRiskCount,
                            'Risiko Yang Saya Daftarkan',
                            'primary'
                        ); ?>

                        <?php echo statTile(
                            $correctionCount,
                            'Risiko Perlu Dibaiki',
                            'warning'
                        ); ?>
                    </div>

                    <?php if ($correctionCount > 0): ?>
                        <a href="modules/Project.php?status=Baiki%20Semula"
                        class="btn btn-sm btn-outline-primary w-100 mb-3">
                            Lihat Risiko Perlu Dibaiki
                        </a>
                    <?php endif; ?>

                    <?php if (empty($recentRisks)): ?>
                        <div class="text-muted">Belum ada risiko didaftarkan.</div>
                    <?php else: ?>
                        <div class="recent-heading">5 Pendaftaran Terakhir</div>
                        <ul class="list-unstyled mb-0 profile-recent">
                            <?php foreach ($recentRisks as $r): ?>
                                <li class="recent-item">
                                    <span class="risk-no">#<?php echo htmlspecialchars($r['risk_number']); ?></span>
                                    <a href="modules/ProjectDetails.php?id=<?php echo (int)$r['risk_id']; ?>"
                                       class="profile-recent-desc" title="<?php echo displayOrDash($r['peristiwa']); ?>">
                                        <?php echo displayOrDash($r['peristiwa']); ?>
                                    </a>
                                    <?php echo levelBadge($r['risk_level']); ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>

                <?php elseif (is_ptj_coordinator()): ?>
                    <!-- PTJ COORDINATOR CARD -->
                    <div class="card p-3 profile-card">
                        <h6 class="fw-bold mb-3">Aktiviti Semakan</h6>

                        <div class="stat-grid mb-3">
                            <?php echo statTile(
                                $coordinatorPending,
                                'Menunggu Semakan',
                                'warning'
                            ); ?>

                            <?php echo statTile(
                                $coordinatorForwarded,
                                'Dihantar kepada Pemilik Risiko',
                                'success'
                            ); ?>

                            <?php echo statTile(
                                $coordinatorReturned,
                                'Dikembalikan',
                                'info'
                            ); ?>
                        </div>

                        <a href="modules/RiskReview.php"
                        class="btn btn-sm btn-outline-primary w-100 mb-3">
                            Lihat Senarai Semakan
                        </a>

                        <?php if (empty($recentCoordinatorReviews)): ?>
                            <div class="text-muted small">
                                Belum ada semakan dibuat.
                            </div>
                        <?php else: ?>
                            <div class="recent-heading">
                                5 Semakan Terakhir
                            </div>

                            <ul class="list-unstyled mb-0 profile-recent">
                                <?php foreach ($recentCoordinatorReviews as $r): ?>
                                    <li class="recent-item">
                                        <span class="risk-no">
                                            #<?php echo htmlspecialchars($r['risk_number']); ?>
                                        </span>

                                        <a href="modules/ProjectDetails.php?id=<?php echo (int)$r['risk_id']; ?>"
                                        class="profile-recent-desc"
                                        title="<?php echo displayOrDash($r['peristiwa']); ?>">

                                            <?php echo displayOrDash($r['peristiwa']); ?>

                                        </a>

                                        <?php if (
                                            $r['old_status'] === 'Perancangan Tindakan'
                                            && $r['new_status'] === 'Perancangan Tindakan'
                                        ): ?>
                                            <span class="badge rounded-pill bg-success">
                                                Dihantar
                                            </span>
                                        <?php else: ?>
                                            <?php echo statusBadge($r['new_status']); ?>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>

            <?php elseif ($role === 'risk_owner'): ?>
                <!-- RISK OWNER CARD -->
                <div class="card p-3 profile-card">
                    <h6 class="fw-bold mb-3">Aktiviti Semakan</h6>

                    <div class="stat-grid mb-3">
                        <?php echo statTile($pendingCount, 'Menunggu Penilaian', 'warning'); ?>
                        <?php echo statTile($approvedCount, 'Diterima', 'success'); ?>
                        <?php echo statTile($rejectedCount, 'Ditolak', 'danger'); ?>
                        <?php echo statTile($sentBackCount, 'Dikembalikan', 'info'); ?>
                    </div>

                    <?php if ($pendingCount > 0): ?>
                        <a href="modules/RiskReview.php" class="btn btn-sm btn-outline-primary w-100 mb-3">
                            Lihat Senarai Semakan
                        </a>
                    <?php endif; ?>

                    <?php if (empty($recentReviews)): ?>
                        <div class="text-muted small">Belum ada semakan dibuat.</div>
                    <?php else: ?>
                        <div class="recent-heading">5 Semakan Terakhir</div>
                        <ul class="list-unstyled mb-0 profile-recent">
                            <?php foreach ($recentReviews as $r): ?>
                                <li class="recent-item">
                                    <span class="risk-no">#<?php echo htmlspecialchars($r['risk_number']); ?></span>
                                    <a href="modules/ProjectDetails.php?id=<?php echo (int)$r['risk_id']; ?>"
                                       class="profile-recent-desc" title="<?php echo displayOrDash($r['peristiwa']); ?>">
                                        <?php echo displayOrDash($r['peristiwa']); ?>
                                    </a>
                                    <?php echo statusBadge($r['new_status']); ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>

            <?php elseif (is_project_coordinator() || is_pengarah_pusat_risiko()): ?>
                <div class="card p-3 profile-card">
                    <h6 class="fw-bold mb-3">Aktiviti Semakan</h6>

                    <div class="stat-grid mb-3">
                        <?php echo statTile(
                            $reviewPending,
                            is_project_coordinator()
                                ? 'Menunggu Semakan'
                                : 'Menunggu Pengesahan',
                            'warning'
                        ); ?>

                        <?php echo statTile(
                            $reviewCompleted,
                            is_project_coordinator()
                                ? 'Jumlah Telah Dihantar kepada Pengarah'
                                : 'Telah Disahkan',
                            'success'
                        ); ?>

                        <?php if (is_project_coordinator()): ?>
                            <?php echo statTile(
                                $reviewReturned,
                                'Jumlah Risiko Dikembalikan',
                                'info'
                            ); ?>
                        <?php endif; ?>
                    </div>

                    <a href="modules/RiskReview.php"
                    class="btn btn-sm btn-outline-primary w-100">
                        Lihat Senarai Semakan
                    </a>
                </div>
            <?php elseif (is_admin()): ?>
                <!-- ADMIN CARD -->
                <div class="card p-3 profile-card">
                    <h6 class="fw-bold mb-3">Ringkasan Sistem</h6>

                    <div class="stat-grid mb-3">
                        <?php echo statTile($sysTotalActive, 'Jumlah Risiko Aktif', 'primary'); ?>
                        <?php echo statTile($sysPending, 'Menunggu Semakan', 'warning'); ?>
                        <?php echo statTile($sysApproved, 'Disahkan', 'success'); ?>
                        <?php echo statTile($sysActiveUsers, 'Pengguna Aktif', 'dark'); ?>
                    </div>

                    <div class="d-flex gap-2 mb-3">
                        <a href="dashboard.php" class="btn btn-sm btn-outline-primary flex-fill">Dashboard</a>
                        <a href="modules/Project.php" class="btn btn-sm btn-outline-secondary flex-fill">Semua Risiko</a>
                    </div>

                    <?php if (empty($recentSystemTransitions)): ?>
                        <div class="text-muted small">Belum ada transisi direkodkan.</div>
                    <?php else: ?>
                        <div class="recent-heading">5 Transisi Terakhir (Sistem)</div>
                        <ul class="list-unstyled mb-0 profile-recent">
                            <?php foreach ($recentSystemTransitions as $t): ?>
                                <li class="recent-item">
                                    <span class="risk-no">#<?php echo htmlspecialchars($t['risk_number']); ?></span>
                                    <a href="modules/ProjectDetails.php?id=<?php echo (int)$t['risk_id']; ?>"
                                       class="profile-recent-desc">
                                        <?php echo htmlspecialchars($t['display_name'] ?? '-'); ?>
                                    </a>
                                    <?php echo statusBadge($t['new_status']); ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Right column: editable forms -->
        <div class="col-md-7">
            <!-- Update profile -->
            <div class="card p-3 mb-3">
                <h6 class="fw-bold mb-3">Kemaskini Profil</h6>

                <?php if ($profileSuccess): ?>
                    <div class="alert alert-success">Profil berjaya dikemaskini.</div>
                <?php endif; ?>
                <?php if (!empty($profileErrors)): ?>
                    <div class="alert alert-danger">
                        <ul class="mb-0">
                            <?php foreach ($profileErrors as $err): ?>
                                <li><?php echo htmlspecialchars($err); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <form method="POST" action="profile.php">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                    <input type="hidden" name="action" value="update_profile">

                    <div class="mb-3">
                        <label class="form-label">Nama</label>
                        <input type="text" name="name" class="form-control" maxlength="150"
                               value="<?php echo htmlspecialchars($user['name']); ?>" required>
                    </div>

                    <div class="d-grid d-sm-flex justify-content-sm-end">
                        <button type="submit" class="btn btn-primary">Simpan Nama</button>
                    </div>
                </form>
            </div>

            <!-- Change password -->
            <div class="card p-3">
                <h6 class="fw-bold mb-3">Tukar Kata Laluan</h6>

                <?php if ($passwordSuccess): ?>
                    <div class="alert alert-success">Kata laluan berjaya ditukar.</div>
                <?php endif; ?>
                <?php if (!empty($passwordErrors)): ?>
                    <div class="alert alert-danger">
                        <ul class="mb-0">
                            <?php foreach ($passwordErrors as $err): ?>
                                <li><?php echo htmlspecialchars($err); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <form method="POST" action="profile.php">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                    <input type="hidden" name="action" value="change_password">

                    <div class="mb-3">
                        <label class="form-label">Kata Laluan Semasa</label>
                        <input type="password" name="current_password" class="form-control" required autocomplete="current-password">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Kata Laluan Baharu</label>
                        <input type="password" name="new_password" class="form-control" minlength="8" required autocomplete="new-password">
                        <div class="form-text">
                            Sekurang-kurangnya 8 aksara dan maksimum 72 aksara.
                            Kata laluan baharu mestilah berbeza daripada kata laluan semasa.
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Sahkan Kata Laluan Baharu</label>
                        <input type="password" name="confirm_password" class="form-control" minlength="8" required autocomplete="new-password">
                    </div>

                    <div class="d-grid d-sm-flex justify-content-sm-end">
                        <button type="submit" class="btn btn-primary">Tukar Kata Laluan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>