<?php
require_once __DIR__ . '/../config/database.php';
include __DIR__ . '/../includes/header.php';

// Restrict the queue to the current workflow role.
if (!can_review_risks()) {
    http_response_code(403);
    echo '<div class="alert alert-danger">Anda tiada akses ke halaman ini.</div>';
    include __DIR__ . '/../includes/footer.php';
    exit;
}
$ptjId = (int)($_SESSION['ptj_id'] ?? 0);
$ownerId = (int)($_SESSION['owner_id'] ?? 0);
$base = "SELECT r.*, o.owner_name FROM risk_register r LEFT JOIN risk_owner o ON o.owner_id = r.risk_owner_id WHERE ";
$order = " ORDER BY r.registration_date DESC, r.risk_id DESC";
if (is_risk_owner()) {
    $heading = 'Semakan Pemilik Risiko';
    $actions = ['Diterima', 'Baiki Semula', 'Ditolak'];
    $visibility = risk_visibility_sql('r');
    $stmt = $conn->prepare(
        $base
        . $visibility
        . " AND r.risk_status = 'Perancangan Tindakan'"
        . $order
    );
} elseif (is_ptj_coordinator()) {
    $heading = 'Risiko Untuk Dibaiki Semula';
    $actions = [];
    $stmt = $conn->prepare($base . "r.ptj_id = ? AND r.risk_status = 'Baiki Semula'" . $order);
    $stmt->bind_param('i', $ptjId);
} elseif (is_project_coordinator()) {
    $heading = 'Semakan Koordinator Projek';
    $actions = ['Menunggu Pengesahan Pengarah'];
    $stmt = $conn->prepare($base . "r.risk_status = 'Diterima'" . $order);
} else {
    $heading = 'Pengesahan Pengarah Pusat Risiko';
    $actions = ['Disahkan'];
    $stmt = $conn->prepare($base . "r.risk_status = 'Menunggu Pengesahan Pengarah'" . $order);
}
$stmt->execute();
$risks = array_values(
    array_filter(
        $stmt->get_result()->fetch_all(MYSQLI_ASSOC),
        'can_view_risk'
    )
);
$stmt->close();
if (is_risk_owner()) {
    $risks = array_values(
        array_filter(
            $risks,
            'is_assigned_risk_owner'
        )
    );
}
// Retrieve the latest forwarding feedback for each director queue row.
if (is_pengarah_pusat_risiko()) {
    $feedbackStmt = $conn->prepare("SELECT remarks FROM risk_update WHERE risk_id = ? AND new_status = 'Menunggu Pengesahan Pengarah' ORDER BY update_id DESC LIMIT 1");
    foreach ($risks as &$r) {
        $feedbackStmt->bind_param('i', $r['risk_id']);
        $feedbackStmt->execute();
        $r['review_feedback'] = $feedbackStmt->get_result()->fetch_assoc()['remarks'] ?? '';
    }
    unset($r);
    $feedbackStmt->close();
}

// Flash messages (set by RiskTransition.php)
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>

<h4 class="mb-4">
    <?= htmlspecialchars($heading) ?>
</h4>

<?php if ($flash): ?>
    <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>">
        <?= htmlspecialchars($flash['message']) ?>
    </div>
<?php endif; ?>

<?php if (empty($risks)): ?>
    <div class="alert alert-info">
        Tiada risiko untuk disemak pada masa ini.
    </div>
<?php else: ?>
    <div class="table-responsive">
        <table class="table table-hover align-middle">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Tahun</th>
                    <th>Peristiwa</th>
                    <th>Level</th>
                    <th>Impak Maksimum</th>
                    <th>Tarikh Daftar</th>
                    <th class="text-end">Tindakan</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($risks as $r): ?>
                <tr>
                    <td><?= (int)$r['risk_id'] ?></td>
                    <td><?= htmlspecialchars((string)($r['year'] ?? '-')) ?></td>
                    <td style="max-width: 400px;">
                        <?= htmlspecialchars(mb_strimwidth((string)($r['peristiwa'] ?? '-'), 0, 180, '...')) ?>
                    </td>
                    <td>
                        <span class="badge level-badge level-<?= risk_level_badge($r['risk_level']) ?>">
                            <?= htmlspecialchars((string)($r['risk_level'] ?? '-')) ?>
                        </span>
                    </td>
                    <td><?= htmlspecialchars((string)($r['max_impact'] ?? '-')) ?></td>
                    <td><?= htmlspecialchars((string)($r['registration_date'] ?? '-')) ?></td>
                    <td class="text-end">
                        <a class="btn btn-sm btn-outline-secondary" href="ProjectDetails.php?id=<?= (int)$r['risk_id'] ?>">Lihat</a>
                        <?php if (is_ptj_coordinator()): ?>
                            <a href="EditRisk.php?id=<?= (int)$r['risk_id'] ?>" class="btn btn-sm btn-outline-primary">
                                Baiki
                            </a>
                        <?php else: ?>
                            <button class="btn btn-sm btn-outline-primary"
                                    data-bs-toggle="modal"
                                    data-bs-target="#reviewModal"
                                    data-feedback="<?= htmlspecialchars($r['review_feedback'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                    data-risk-id="<?= (int)$r['risk_id'] ?>"
                                    data-risk-number="<?= htmlspecialchars((string)($r['risk_number'] ?? '-')) ?>"
                                    data-peristiwa="<?= htmlspecialchars(($r['peristiwa'] ?? '') !== '' ? $r['peristiwa'] : '-') ?>"
                                    data-root-cause="<?= htmlspecialchars(($r['root_cause'] ?? '') !== '' ? $r['root_cause'] : '-') ?>"
                                    data-impact-description="<?= htmlspecialchars(($r['impact_description'] ?? '') !== '' ? $r['impact_description'] : '-') ?>">
                                Semak
                            </button>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<!-- Single modal, populated by JS on button click -->
<div class="modal fade" id="reviewModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form method="POST" action="/modules/RiskTransition.php">
                <input type="hidden" name="risk_id" id="modal-risk-id">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                <div class="modal-header">
                    <h5 class="modal-title">
                        Semak Risiko #<span id="modal-risk-number"></span>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <strong>Peristiwa</strong>
                     <p class="mb-3" id="modal-peristiwa" style="white-space: pre-wrap;"></p>
                     <strong>Punca Utama</strong>
                     <p class="mb-3" id="modal-root-cause" style="white-space: pre-wrap;"></p>
                     <strong>Keterangan Impak</strong>
                     <p class="mb-3" id="modal-impact-description" style="white-space: pre-wrap;"></p>

                    <?php if (is_pengarah_pusat_risiko()): ?>
                        <strong>Maklum Balas Koordinator Projek</strong>
                        <p id="modal-feedback" style="white-space: pre-wrap;"></p>
                    <?php endif; ?>
                    <div class="mb-3">
                        <label class="form-label">Tindakan</label>
                        <select name="new_status" id="modal-action" class="form-select" required>
                            <option value="">— Pilih —</option>
                            <?php foreach ($actions as $action): ?>
                                <option value="<?= htmlspecialchars($action) ?>"><?= htmlspecialchars(transition_label($action)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">
                            <?= is_project_coordinator() ? 'Maklum Balas' : 'Catatan' ?>
                            <span id="remark-required" class="text-danger d-none">*</span>
                        </label>
                        <textarea name="remarks" id="modal-remarks" class="form-control" rows="3"></textarea>
                        <div class="form-text">
                            Catatan diperlukan untuk pembetulan, penolakan dan penghantaran kepada Pengarah.
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>
                    <button type="submit" class="btn btn-primary">Hantar</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
// Populate modal fields when a row's "Semak" button is clicked
const reviewModal = document.getElementById('reviewModal');
reviewModal.addEventListener('show.bs.modal', (event) => {
    const btn = event.relatedTarget;
    document.getElementById('modal-risk-id').value     = btn.dataset.riskId;
    document.getElementById('modal-risk-number').textContent = btn.dataset.riskNumber;
    document.getElementById('modal-peristiwa').textContent = btn.dataset.peristiwa;
    document.getElementById('modal-root-cause').textContent = btn.dataset.rootCause;
    document.getElementById('modal-impact-description').textContent = btn.dataset.impactDescription;
    document.getElementById('modal-remarks').value = '';
    const feedback = document.getElementById('modal-feedback');
    if (feedback) feedback.textContent = btn.dataset.feedback || '-';
    const action = document.getElementById('modal-action');
    action.value = '';
    action.dispatchEvent(new Event('change'));
});

// Show/hide the "required" asterisk when the action changes
const actionSelect = document.getElementById('modal-action');
if (actionSelect) {
    actionSelect.addEventListener('change', () => {
        const requires = ['Baiki Semula', 'Ditolak', 'Menunggu Pengesahan Pengarah'].includes(actionSelect.value);
        const mark = document.getElementById('remark-required');
        mark.classList.toggle('d-none', !requires);
        document.getElementById('modal-remarks').required = requires;
    });
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>