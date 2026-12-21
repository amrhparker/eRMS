<?php
require_once '../config/database.php';
require_once __DIR__ . '/../includes/audit_helpers.php';
include '../includes/header.php';

function displayOrDash($value) {
    return ($value === null || $value === '') ? '-' : htmlspecialchars($value);
}

// Validate and sanitize the incoming id
$risk_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($risk_id <= 0) {
    echo '<div class="alert alert-danger">ID risiko tidak sah.</div>';
    include '../includes/footer.php';
    exit();
}

$stmt = $conn->prepare("
    SELECT r.*, o.owner_name, p.ptj_name,
    CASE
        WHEN r.registration_date IS NULL THEN NULL
        WHEN MONTH(r.registration_date) BETWEEN 1 AND 4 THEN 1
        WHEN MONTH(r.registration_date) BETWEEN 5 AND 8 THEN 2
        ELSE 3
    END AS quarter,
    cu.display_name AS created_by_name
    FROM risk_register r
    LEFT JOIN risk_owner o ON r.risk_owner_id = o.owner_id
    LEFT JOIN ptj p ON r.ptj_id = p.ptj_id
    LEFT JOIN `user` cu ON cu.user_id = r.created_by
    WHERE r.risk_id = ?
");
$stmt->bind_param("i", $risk_id);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    echo '<div class="alert alert-danger">Rekod risiko tidak ditemui.</div>';
    include '../includes/footer.php';
    exit();
}

$row = $result->fetch_assoc();
if (!can_view_risk($row)) {
    http_response_code(403);

    echo '<div class="alert alert-danger">
        Anda tidak dibenarkan melihat risiko ini.
    </div>';

    include '../includes/footer.php';
    exit();
}
$stmt->close();

// Retrieve additional controls
$controlStmt = $conn->prepare("
    SELECT control_id, control_description, pic
    FROM additional_controls
    WHERE risk_id = ?
    ORDER BY control_id ASC
");

$controlStmt->bind_param('i', $risk_id);
$controlStmt->execute();

$additionalControls = $controlStmt
    ->get_result()
    ->fetch_all(MYSQLI_ASSOC);

$controlStmt->close();

// Status history from risk_update
$histStmt = $conn->prepare("
    SELECT u.update_id, u.update_date, u.old_status, u.new_status, u.remarks,
           usr.display_name AS updated_by_name
    FROM risk_update u
    LEFT JOIN `user` usr ON usr.user_id = u.updated_by
    WHERE u.risk_id = ?
    ORDER BY u.update_date DESC, u.update_id DESC
    LIMIT 20
");
$histStmt->bind_param('i', $risk_id);
$histStmt->execute();
$history = $histStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$histStmt->close();

// Colour mapping for risk level, matching the dashboard's exact hex values
$levelColorMap = [
    'RENDAH'    => 'text-rendah',
    'SEDERHANA' => 'text-sederhana',
    'TINGGI'    => 'text-tinggi',
    'EKSTREM'   => 'text-ekstrem',
];
$levelColorClass = $levelColorMap[strtoupper(trim($row['risk_level'] ?? ''))] ?? '';

$suku = $row['quarter'] ? $row['quarter'] . ' (' . $row['year'] . ')' : displayOrDash(null);
$tarikhKemaskini = $row['update_date'] ? date('d/m/Y', strtotime($row['update_date'])) : '-';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h4 class="mb-0">Butiran Risiko</h4>
    <a href="Project.php" class="btn btn-outline-secondary btn-sm">&larr; Kembali ke Senarai</a>
</div>

<div class="card p-4 mb-4">
    <h5 class="mb-3">Info Projek</h5>
    <div class="row mb-2">
        <div class="col-sm-2 fw-bold">Pemilik</div>
        <div class="col-sm-10"><?php echo displayOrDash($row['owner_name']); ?></div>
    </div>
    <div class="row mb-2">
        <div class="col-sm-2 fw-bold">Suku</div>
        <div class="col-sm-10"><?php echo $suku; ?></div>
    </div>
    <div class="row mb-2">
        <div class="col-sm-2 fw-bold">PTJ</div>
        <div class="col-sm-10"><?php echo displayOrDash($row['ptj_name']); ?></div>
    </div>
    <div class="row">
        <div class="col-sm-2 fw-bold">Status</div>
        <div class="col-sm-10">
            <?php if ($row['risk_status']): ?>
                <span class="badge bg-<?php echo status_badge($row['risk_status']); ?>">
                    <?php echo htmlspecialchars($row['risk_status']); ?>
                </span>
            <?php else: ?>
                -
            <?php endif; ?>
        </div>
    </div>
</div>

<h5 class="mb-3">Info Risiko</h5>

<div class="card p-3">
    <div class="table-responsive">
        <table class="table table-bordered align-middle mb-0">
            <thead>
                <tr>
                    <th style="width:5%;">No.</th>
                    <th>Keterangan Risiko</th>
                    <th style="width:10%;">Tahap Risiko</th>
                    <th style="width:8%;">Indeks Risiko</th>
                    <th style="width:10%;">Status</th>
                    <th style="width:12%;">Tarikh Kemaskini</th>
                    <th style="width:10%;">Tindakan</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td><?php echo displayOrDash($row['risk_number']); ?></td>
                    <td class="align-top">
                        <div class="mb-3">
                            <div class="fw-bold">Peristiwa</div>
                            <div><?php echo nl2br(displayOrDash($row['peristiwa'])); ?></div>
                        </div>

                        <div class="mb-3">
                            <div class="fw-bold">Punca Utama</div>
                            <div><?php echo nl2br(displayOrDash($row['root_cause'])); ?></div>
                        </div>

                        <div>
                            <div class="fw-bold">Keterangan Impak</div>
                            <div><?php echo nl2br(displayOrDash($row['impact_description'])); ?></div>
                        </div>
                    </td>
                    <td >
                        <span class="badge level-badge level-<?php echo risk_level_badge($row['risk_level']); ?>"><?php echo displayOrDash($row['risk_level']); ?></span>
                    </td>
                    <td><?php echo displayOrDash($row['risk_index']); ?></td>
                    <td>
                        <?php if ($row['risk_status']): ?>
                            <span class="badge bg-<?php echo status_badge($row['risk_status']); ?>">
                                <?php echo htmlspecialchars($row['risk_status']); ?>
                            </span>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                    <td><?php echo $tarikhKemaskini; ?></td>
                    <td>
                        <div class="d-flex flex-column gap-1">
                            <a href="GenerateReport.php?id=<?php echo $row['risk_id']; ?>" class="btn btn-outline-primary btn-sm">Jana Laporan</a>

                            <?php if (can_edit_risk($row)): ?>
                                <a href="EditRisk.php?id=<?php echo $row['risk_id']; ?>" class="btn btn-outline-secondary btn-sm">Edit</a>
                            <?php else: ?>
                                <button class="btn btn-outline-secondary btn-sm" disabled title="Anda tidak boleh edit risiko ini">Edit</button>
                            <?php endif; ?>

                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<div class="row g-3 mt-3">
    <div class="col-lg-6 d-flex flex-column">
<h5 class="mb-3">Kawalan Sedia Ada</h5>

<div class="card p-3 flex-grow-1" style="height: auto;">
    <?php echo nl2br(
        displayOrDash($row['existing_controls'])
    ); ?>
</div>
    </div>
    <div class="col-lg-6 d-flex flex-column">
<h5 class="mb-3">Cadangan Kawalan Tambahan</h5>

<div class="card p-3 flex-grow-1" style="height: auto;">
    <div class="table-responsive">

        <table class="table table-bordered align-middle mb-0">

            <thead>
                <tr>
                    <th style="width: 5%;">No.</th>
                    <th>Cadangan Kawalan Tambahan</th>
                    <th style="width: 30%;">PIC</th>
                </tr>
            </thead>

            <tbody>

                <?php if (empty($additionalControls)): ?>

                    <tr>
                        <td colspan="3"
                            class="text-center text-muted">
                            Tiada cadangan kawalan tambahan.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($additionalControls as $index => $control): ?>

                        <tr>
                            <td>
                                <?php echo $index + 1; ?>
                            </td>

                            <td>
                                <?php echo nl2br(
                                    displayOrDash($control['control_description'])
                                ); ?>
                            </td>

                            <td>
                                <?php echo displayOrDash($control['pic']); ?>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

            </tbody>

        </table>

    </div>
</div>
    </div>
</div>

<h5 class="mb-3 mt-4">Sejarah Status dan Kelulusan</h5>

<div class="card p-3">
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th style="width: 12%;">Tarikh</th>
                    <th style="width: 20%;">Status Lama</th>
                    <th style="width: 20%;">Status Baharu</th>
                    <th>Catatan / Maklum Balas</th>
                    <th style="width: 18%;">Oleh</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($history as $h): ?>
                <tr>
                    <td><?php echo format_audit_timestamp($h['update_date'], $h['update_id']); ?></td>                    <td>
                        <span class="text-muted small">
                            <?php echo displayOrDash($h['old_status']); ?>
                        </span>
                    </td>
                    <td>
                        <?php if ($h['new_status']): ?>
                            <span class="badge bg-<?php echo status_badge($h['new_status']); ?>">
                                <?php echo htmlspecialchars($h['new_status']); ?>
                            </span>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                    <td><?php echo nl2br(displayOrDash($h['remarks'])); ?></td>
                    <td><?php echo displayOrDash($h['updated_by_name'] ?? '-'); ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="text-muted">
                <td>
                    <?php echo $row['registration_date']
                        ? date('d/m/Y', strtotime($row['registration_date']))
                        : '-'; ?>
                </td>
                <td>—</td>
                <td>
                    <span class="badge bg-secondary">Didaftarkan</span>
                </td>
                <td>Risiko ini didaftarkan.</td>
                <td><?php echo displayOrDash($row['created_by_name'] ?? '-'); ?></td>
            </tr>
            </tbody>
        </table>
    </div>
    <?php if (count($history) === 20): ?>
        <div class="text-muted small text-center mt-2">
            Memaparkan 20 transisi terkini.
        </div>
    <?php endif; ?>
</div>

<?php include '../includes/footer.php'; ?>