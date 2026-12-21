<?php

ob_start();

require_once '../config/database.php';
require_once __DIR__ . '/../includes/audit_helpers.php';
include '../includes/header.php';

if (($_SESSION['role'] ?? '') !== 'admin') {
    ob_end_clean();
    header('Location: /dashboard.php');
    exit();
}

function displayOrDash($value) {
    return ($value === null || $value === '') ? '-' : htmlspecialchars($value);
}

$tab = $_GET['tab'] ?? 'transitions';
if (!in_array($tab, ['transitions', 'deletions'], true)) $tab = 'transitions';

$transitions = $conn->query("
    SELECT u.update_id, u.risk_id, u.old_status, u.new_status, u.remarks,
           u.update_date, u.updated_by, usr.display_name AS updated_by_name,
           r.risk_number
    FROM risk_update u
    LEFT JOIN `user` usr ON usr.user_id = u.updated_by
    LEFT JOIN risk_register r ON r.risk_id = u.risk_id
    ORDER BY u.update_date DESC, u.update_id DESC
    LIMIT 500
")->fetch_all(MYSQLI_ASSOC);

$deletions = $conn->query("
    SELECT l.log_id, l.risk_id, l.risk_number, l.risk_description, l.risk_data,
           l.deleted_by, l.deleted_at, u.display_name AS deleted_by_name
    FROM risk_deletion_log l
    LEFT JOIN `user` u ON u.user_id = l.deleted_by
    ORDER BY l.deleted_at DESC
    LIMIT 500
")->fetch_all(MYSQLI_ASSOC);
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h4 class="mb-0">Audit Log</h4>
    <a href="/dashboard.php" class="btn btn-outline-secondary btn-sm">&larr; Kembali ke Dashboard</a>
</div>

<ul class="nav nav-tabs mb-3">
    <li class="nav-item">
        <a class="nav-link <?php echo $tab === 'transitions' ? 'active' : ''; ?>" href="?tab=transitions">
            Transisi Status (<?php echo count($transitions); ?>)
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?php echo $tab === 'deletions' ? 'active' : ''; ?>" href="?tab=deletions">
            Pemadaman Risiko (<?php echo count($deletions); ?>)
        </a>
    </li>
</ul>

<?php if ($tab === 'transitions'): ?>
    <?php if (empty($transitions)): ?>
        <div class="card p-4 text-center text-muted">Tiada rekod transisi setakat ini.</div>
    <?php else: ?>
        <div class="card p-3">
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Risiko</th>
                            <th>Status Lama</th>
                            <th>Status Baharu</th>
                            <th>Catatan</th>
                            <th>Oleh</th>
                            <th>Tarikh</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($transitions as $t): ?>
                        <tr>
                            <td><?php echo (int)$t['update_id']; ?></td>
                            <td>
                                <?php if ($t['risk_number']): ?>
                                    <a href="/modules/ProjectDetails.php?id=<?php echo (int)$t['risk_id']; ?>" class="text-decoration-none">
                                        #<?php echo htmlspecialchars($t['risk_number']); ?>
                                    </a>
                                <?php else: ?>
                                    #<?php echo (int)$t['risk_id']; ?> <span class="text-muted small">(dipadam)</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo displayOrDash($t['old_status']); ?></td>
                            <td><?php echo displayOrDash($t['new_status']); ?></td>
                            <td style="max-width: 320px;"><?php echo displayOrDash($t['remarks']); ?></td>
                            <td><?php echo displayOrDash($t['updated_by_name'] ?? ('#' . $t['updated_by'])); ?></td>
                            <td><?php echo format_audit_timestamp($t['update_date'], $t['update_id']); ?></td>                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
<?php else: ?>
    <?php if (empty($deletions)): ?>
        <div class="card p-4 text-center text-muted">Tiada rekod pemadaman risiko setakat ini.</div>
    <?php else: ?>
        <div class="card p-3">
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead>
                        <tr>
                            <th>No. Risiko</th>
                            <th>Keterangan</th>
                            <th>Dipadam Oleh</th>
                            <th>Tarikh</th>
                            <th>Tindakan</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($deletions as $row): ?>
                        <?php
                        $decoded = json_decode($row['risk_data'], true);
                        $prettyJson = $decoded !== null
                            ? json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                            : $row['risk_data'];
                        ?>
                        <tr>
                            <td><?php echo displayOrDash($row['risk_number']); ?></td>
                            <td>
                                <?php if (is_array($decoded) && array_key_exists('peristiwa', $decoded)): ?>
                                    <div class="mb-2"><strong>Peristiwa</strong><div><?php echo nl2br(displayOrDash($decoded['peristiwa'])); ?></div></div>
                                    <div class="mb-2"><strong>Punca Utama</strong><div><?php echo nl2br(displayOrDash($decoded['root_cause'] ?? null)); ?></div></div>
                                    <div><strong>Keterangan Impak</strong><div><?php echo nl2br(displayOrDash($decoded['impact_description'] ?? null)); ?></div></div>
                                <?php else: ?>
                                    <?php echo nl2br(displayOrDash($row['risk_description'])); ?>
                                <?php endif; ?>
                            </td>
                            <td><?php echo displayOrDash($row['deleted_by_name'] ?? ('Pengguna #' . $row['deleted_by'])); ?></td>
                            <td><?php echo $row['deleted_at'] ? date('d/m/Y H:i', strtotime($row['deleted_at'])) : '-'; ?></td>
                            <td>
                                <button type="button" class="btn btn-outline-primary btn-sm"
                                        data-bs-toggle="modal" data-bs-target="#snapshotModal"
                                        data-risk-number="<?php echo htmlspecialchars($row['risk_number'] ?? ''); ?>"
                                        data-json="<?php echo htmlspecialchars($prettyJson, ENT_QUOTES, 'UTF-8'); ?>">
                                    Lihat
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="modal fade" id="snapshotModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="snapshotModalLabel">Snapshot Risiko</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <pre id="snapshotJson" style="white-space: pre-wrap; word-break: break-word; margin: 0;"></pre>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>
                    </div>
                </div>
            </div>
        </div>

        <script>
        document.getElementById('snapshotModal').addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            document.getElementById('snapshotModalLabel').textContent = 'Snapshot Risiko #' + (btn.getAttribute('data-risk-number') || '?');
            document.getElementById('snapshotJson').textContent = btn.getAttribute('data-json') || '';
        });
        </script>
    <?php endif; ?>
<?php endif; ?>

<?php include '../includes/footer.php'; ?>