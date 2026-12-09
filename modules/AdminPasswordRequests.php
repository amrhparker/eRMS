<?php
// Buffer all output so the POST handlers below can still redirect (header.php prints
// the page layout, which would otherwise send the headers before header('Location: ...')).
ob_start();

require_once __DIR__ . '/../config/database.php';
include __DIR__ . '/../includes/header.php';

function redirect_back(): void
{
    ob_end_clean();
    header('Location: AdminPasswordRequests.php');
    exit;
}

// Admin-only
if (!is_admin()) {
    http_response_code(403);
    echo '<div class="alert alert-danger">Anda tiada akses ke halaman ini.</div>';
    include __DIR__ . '/../includes/footer.php';
    exit;
}

function random_temp_password(int $len = 12): string
{
    // Readable-ish but strong: upper + lower + digits, mixed.
    $upper  = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower  = 'abcdefghijkmnopqrstuvwxyz';
    $digits = '23456789';
    $all    = $upper . $lower . $digits;

    $pick = fn(string $s) => $s[random_int(0, strlen($s) - 1)];
    $pw   = $pick($upper) . $pick($lower) . $pick($digits);
    for ($i = 3; $i < $len; $i++) {
        $pw .= $pick($all);
    }
    return str_shuffle($pw);
}

$flash = $_SESSION['pw_req_flash'] ?? null;
unset($_SESSION['pw_req_flash']);

$generatedPlain = $_SESSION['pw_req_generated'] ?? null;
unset($_SESSION['pw_req_generated']);

// Handle "Generate temporary password" action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'generate') {
    if (!hash_equals(csrf_token(), $_POST['csrf_token'] ?? '')) {
        $_SESSION['pw_req_flash'] = ['type' => 'danger', 'msg' => 'Token keselamatan tidak sah.'];
        redirect_back();
    }

    $requestId = (int)($_POST['request_id'] ?? 0);

    if ($requestId <= 0) {
        $_SESSION['pw_req_flash'] = ['type' => 'danger', 'msg' => 'Permintaan tidak sah.'];
        redirect_back();
    }

    // Load the request + the user it belongs to
    $stmt = $conn->prepare("
        SELECT pr.request_id, pr.user_id, pr.email, pr.status,
               u.name, u.email AS user_email, u.status AS user_status, u.deleted_at
        FROM password_request pr
        JOIN user u ON u.user_id = pr.user_id
        WHERE pr.request_id = ?
        LIMIT 1
    ");
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $req = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$req || $req['status'] !== 'pending') {
        $_SESSION['pw_req_flash'] = ['type' => 'warning', 'msg' => 'Permintaan ini tidak lagi menunggu tindakan.'];
        redirect_back();
    }
    if ($req['user_status'] !== 'active' || $req['deleted_at'] !== null) {
        $_SESSION['pw_req_flash'] = ['type' => 'warning', 'msg' => 'Akaun pengguna ini tidak aktif.'];
        redirect_back();
    }

    $plain = random_temp_password(12);
    $hash  = password_hash($plain, PASSWORD_BCRYPT, ['cost' => 12]);

    $conn->begin_transaction();
    try {
        $upd = $conn->prepare("
            UPDATE user
            SET password = ?, must_change_password = 1
            WHERE user_id = ?
        ");
        $upd->bind_param('si', $hash, $req['user_id']);
        $upd->execute();
        $upd->close();

        $done = $conn->prepare("
            UPDATE password_request
            SET status = 'done', actioned_by = ?, actioned_at = NOW()
            WHERE request_id = ?
        ");
        $done->bind_param('ii', $_SESSION['user_id'], $requestId);
        $done->execute();
        $done->close();

        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('Generate temp password failed: ' . $e->getMessage());
        $_SESSION['pw_req_flash'] = ['type' => 'danger', 'msg' => 'Ralat semasa menjana kata laluan sementara.'];
        redirect_back();
    }

    // Show the plaintext password ONCE (via flash, since we redirect)
    $_SESSION['pw_req_generated'] = [
        'user' => $req['name'],
        'email' => $req['user_email'],
        'password' => $plain,
    ];
    $_SESSION['pw_req_flash'] = ['type' => 'success', 'msg' => 'Kata laluan sementara telah dijana.'];
    redirect_back();
}

// Handle "Reject" action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'reject') {
    if (!hash_equals(csrf_token(), $_POST['csrf_token'] ?? '')) {
        $_SESSION['pw_req_flash'] = ['type' => 'danger', 'msg' => 'Token keselamatan tidak sah.'];
        redirect_back();
    }
    $requestId = (int)($_POST['request_id'] ?? 0);
    if ($requestId > 0) {
        $stmt = $conn->prepare("
            UPDATE password_request
            SET status = 'rejected', actioned_by = ?, actioned_at = NOW()
            WHERE request_id = ? AND status = 'pending'
        ");
        $stmt->bind_param('ii', $_SESSION['user_id'], $requestId);
        $stmt->execute();
        $stmt->close();
        $_SESSION['pw_req_flash'] = ['type' => 'info', 'msg' => 'Permintaan telah ditolak.'];
    }
    redirect_back();
}

// Load pending + recent requests
$pending = $conn->query("
    SELECT pr.request_id, pr.email, pr.requested_at,
           u.name, u.user_id, p.ptj_name
    FROM password_request pr
    JOIN user u ON u.user_id = pr.user_id
    LEFT JOIN ptj p ON p.ptj_id = u.ptj_id
    WHERE pr.status = 'pending'
    ORDER BY pr.requested_at ASC
")->fetch_all(MYSQLI_ASSOC);

$recent = $conn->query("
    SELECT pr.request_id, pr.email, pr.requested_at, pr.status,
           pr.actioned_at, u.name, p.ptj_name, COALESCE(a.display_name, a.name) AS actioned_by_name
    FROM password_request pr
    JOIN user u ON u.user_id = pr.user_id
    LEFT JOIN ptj p ON p.ptj_id = u.ptj_id
    LEFT JOIN user a ON a.user_id = pr.actioned_by
    WHERE pr.status IN ('done','rejected')
    ORDER BY pr.actioned_at DESC
    LIMIT 20
")->fetch_all(MYSQLI_ASSOC);
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h4 class="mb-0">Permintaan Kata Laluan</h4>
    <a href="/dashboard.php" class="btn btn-outline-secondary btn-sm">&larr; Kembali ke Dashboard</a>
</div>

<?php if ($flash): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>"><?= htmlspecialchars($flash['msg']) ?></div>
<?php endif; ?>

<?php if ($generatedPlain): ?>
    <div class="alert alert-success">
        <h6 class="mb-2"><i class="bi bi-key-fill"></i> Kata laluan sementara untuk <?= htmlspecialchars($generatedPlain['user']) ?> (<?= htmlspecialchars($generatedPlain['email']) ?>)</h6>
        <p class="mb-2 small">Berikan kata laluan ini kepada pengguna melalui saluran yang selamat. Paparan ini <strong>tidak akan muncul lagi</strong>.</p>
        <div class="d-flex align-items-center gap-2">
            <code id="tempPw" class="fs-5 bg-light px-3 py-2 rounded"><?= htmlspecialchars($generatedPlain['password']) ?></code>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="copyPw">Salin</button>
        </div>
        <p class="text-muted small mt-2 mb-0">Pengguna akan diminta menukar kata laluan ini selepas log masuk.</p>
    </div>
    <script>
    document.getElementById('copyPw')?.addEventListener('click', function () {
        const txt = document.getElementById('tempPw').textContent;
        navigator.clipboard?.writeText(txt).then(() => {
            this.textContent = 'Disalin!';
            setTimeout(() => this.textContent = 'Salin', 1500);
        });
    });
    </script>
<?php endif; ?>

<h5 class="mt-4 mb-3">Menunggu Tindakan (<?= count($pending) ?>)</h5>
<?php if (empty($pending)): ?>
    <div class="card p-4 text-center text-muted">Tiada permintaan menunggu tindakan.</div>
<?php else: ?>
    <div class="card p-3">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Nama</th>
                        <th>Emel</th>
                        <th>PTJ</th>
                        <th>Diminta Pada</th>
                        <th class="text-end">Tindakan</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($pending as $r): ?>
                    <tr>
                        <td><?= htmlspecialchars($r['name']) ?></td>
                        <td><?= htmlspecialchars($r['email']) ?></td>
                        <td><?= htmlspecialchars($r['ptj_name'] ?? '-') ?></td>
                        <td><?= date('d/m/Y H:i', strtotime($r['requested_at'])) ?></td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-2">
                                <form method="POST" action="AdminPasswordRequests.php"
                                      onsubmit="return confirm('Jana kata laluan sementara untuk <?= htmlspecialchars($r['name'], ENT_QUOTES) ?>?');">
                                    <input type="hidden" name="action" value="generate">
                                    <input type="hidden" name="request_id" value="<?= (int)$r['request_id'] ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                    <button type="submit" class="btn btn-sm btn-primary">Jana Kata Laluan</button>
                                </form>
                                <form method="POST" action="AdminPasswordRequests.php"
                                      onsubmit="return confirm('Tolak permintaan ini?');">
                                    <input type="hidden" name="action" value="reject">
                                    <input type="hidden" name="request_id" value="<?= (int)$r['request_id'] ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">Tolak</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<h5 class="mt-4 mb-3">Terkini (20 terakhir)</h5>
<?php if (empty($recent)): ?>
    <div class="card p-4 text-center text-muted">Tiada sejarah permintaan.</div>
<?php else: ?>
    <div class="card p-3">
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Nama</th>
                        <th>Emel</th>
                        <th>PTJ</th>
                        <th>Status</th>
                        <th>Diminta</th>
                        <th>Diambil Tindakan</th>
                        <th>Oleh</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($recent as $r): ?>
                    <tr>
                        <td><?= htmlspecialchars($r['name']) ?></td>
                        <td><?= htmlspecialchars($r['email']) ?></td>
                        <td><?= htmlspecialchars($r['ptj_name'] ?? '-') ?></td>
                        <td>
                            <span class="badge bg-<?= $r['status'] === 'done' ? 'success' : 'secondary' ?>">
                                <?= $r['status'] === 'done' ? 'Selesai' : 'Ditolak' ?>
                            </span>
                        </td>
                        <td><?= date('d/m/Y H:i', strtotime($r['requested_at'])) ?></td>
                        <td><?= $r['actioned_at'] ? date('d/m/Y H:i', strtotime($r['actioned_at'])) : '-' ?></td>
                        <td><?= htmlspecialchars($r['actioned_by_name'] ?? '-') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>