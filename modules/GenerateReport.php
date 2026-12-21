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
               WHEN r.update_date IS NULL THEN NULL
               WHEN MONTH(r.update_date) BETWEEN 1 AND 4 THEN 1
               WHEN MONTH(r.update_date) BETWEEN 5 AND 8 THEN 2
               ELSE 3
           END AS quarter
    FROM risk_register r
    LEFT JOIN risk_owner o ON r.risk_owner_id = o.owner_id
    LEFT JOIN ptj p ON r.ptj_id = p.ptj_id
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
$stmt->close();

// Check permission to view this risk
if (!can_view_risk($row)) {
    http_response_code(403);
    echo '<div class="alert alert-danger">
        Anda tiada akses untuk melihat laporan risiko ini.
    </div>';

    include '../includes/footer.php';
    exit();
}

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

$histStmt = $conn->prepare("SELECT ru.update_id, ru.update_date, ru.old_status, ru.new_status, ru.remarks, u.display_name AS actor FROM risk_update ru LEFT JOIN `user` u ON u.user_id = ru.updated_by WHERE ru.risk_id = ? ORDER BY ru.update_id ASC");$histStmt->bind_param('i', $risk_id);
$histStmt->execute();
$history = $histStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$histStmt->close();

$quarterLabels = [1 => 'Q1', 2 => 'Q2', 3 => 'Q3'];
$quarter = $row['quarter'];
$suku = ($quarter !== null && isset($quarterLabels[$quarter]))
    ? $quarterLabels[$quarter] . ' (' . $row['year'] . ')'
    : '-';$tarikhDaftar = $row['registration_date'] ? date('d/m/Y', strtotime($row['registration_date'])) : '-';
$tarikhKemaskini = $row['update_date'] ? date('d/m/Y', strtotime($row['update_date'])) : '-';
$tarikhCetak = date('d/m/Y H:i');
?>

<div class="d-flex justify-content-between align-items-center mb-3 no-print">
    <h4 class="mb-0">Jana Laporan</h4>
    <div class="d-flex gap-2">
        <a href="ProjectDetails.php?id=<?php echo $row['risk_id']; ?>" class="btn btn-outline-secondary btn-sm">&larr; Kembali</a>
        <button onclick="window.print()" class="btn btn-primary btn-sm">🖨️ Cetak Laporan</button>
    </div>
</div>

<div class="report-sheet">
    <div class="report-header text-center mb-4">
        <h4 class="mb-0">Sistem Pengurusan Risiko (e-RMS)</h4>
        <p class="text-muted mb-0">Laporan Penilaian Risiko</p>
        <p class="text-muted small">Dijana pada: <?php echo $tarikhCetak; ?></p>
    </div>

    <table class="table table-bordered">
        <tr>
            <th class="report-label">No. Risiko</th>
            <td><?php echo displayOrDash($row['risk_number']); ?></td>
        </tr>
        <tr>
            <th class="report-label">Tahun</th>
            <td><?php echo displayOrDash($row['year']); ?></td>
            <th class="report-label">Suku</th>
            <td><?php echo $suku; ?></td>
        </tr>
        <tr>
            <th class="report-label">Pemilik Risiko</th>
            <td><?php echo displayOrDash($row['owner_name']); ?></td>
            <th class="report-label">PTJ</th>
            <td><?php echo displayOrDash($row['ptj_name']); ?></td>
        </tr>
    </table>

    <h6 class="report-section-title">Keterangan Risiko</h6>

    <div class="mb-3">
        <strong>Peristiwa</strong>
        <p class="mb-0" style="white-space: pre-line;"><?php echo displayOrDash($row['peristiwa']); ?></p>
    </div>

    <div class="mb-3">
        <strong>Punca Utama</strong>
        <p class="mb-0" style="white-space: pre-line;"><?php echo displayOrDash($row['root_cause']); ?></p>
    </div>

    <div class="mb-3">
        <strong>Keterangan Impak</strong>
        <p class="mb-0" style="white-space: pre-line;"><?php echo displayOrDash($row['impact_description']); ?></p>
    </div>
    
    <h6 class="report-section-title">Penilaian Risiko</h6>
    <table class="table table-bordered text-center">
        <thead>
            <tr>
                <th>Kebarangkalian (P6)</th>
                <th>Manusia (P1)</th>
                <th>Reputasi (P2)</th>
                <th>Kewangan (P3)</th>
                <th>Operasi (P4)</th>
                <th>Objektif (P5)</th>
                <th>Impak Maksimum</th>
                <th>Indeks Risiko</th>
                <th>Tahap Risiko</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td><?php echo displayOrDash($row['likelihood']); ?></td>
                <td><?php echo displayOrDash($row['human_impact']); ?></td>
                <td><?php echo displayOrDash($row['reputation_impact']); ?></td>
                <td><?php echo displayOrDash($row['financial_impact']); ?></td>
                <td><?php echo displayOrDash($row['operational_impact']); ?></td>
                <td><?php echo displayOrDash($row['objective_impact']); ?></td>
                <td><?php echo displayOrDash($row['max_impact']); ?></td>
                <td><?php echo displayOrDash($row['risk_index']); ?></td>
                <td><strong class="badge level-badge level-<?php echo risk_level_badge($row['risk_level']); ?>"><?php echo displayOrDash($row['risk_level']); ?></strong></td>
            </tr>
        </tbody>
    </table>

<h6 class="report-section-title">Kawalan Sedia Ada</h6>

<p style="white-space: pre-line;"><?php echo displayOrDash($row['existing_controls']); ?></p>

    <h6 class="report-section-title">Cadangan Kawalan Tambahan</h6>
    <table class="table table-bordered align-middle">
        <thead>
            <tr>
                <th style="width: 5%;">No.</th>
                <th style="width: 65%;">Cadangan Kawalan Tambahan</th>
                <th style="width: 30%;">PIC</th>
            </tr>
        </thead>

        <tbody>
            <?php if (empty($additionalControls)): ?>
                <tr>
                    <td colspan="3" class="text-center text-muted">
                        Tiada cadangan kawalan tambahan.
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($additionalControls as $index => $control): ?>
                    <tr>
                        <td class="text-center">
                            <?php echo $index + 1; ?>
                        </td>

                        <td style="white-space: pre-line;"><?php echo displayOrDash($control['control_description']); ?></td>

                        <td>
                            <?php echo displayOrDash($control['pic']); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>

    <table class="table table-bordered mt-4">
        <tr>
            <th class="report-label">Status</th>
            <td colspan="3"><?php echo displayOrDash($row['risk_status']); ?></td>
        </tr>
        <tr>
            <th class="report-label">Tarikh Daftar</th>
            <td><?php echo $tarikhDaftar; ?></td>
            <th class="report-label">Tarikh Kemaskini</th>
            <td><?php echo $tarikhKemaskini; ?></td>
        </tr>
    </table>

    <h6 class="report-section-title">Sejarah Status dan Kelulusan</h6>
    <table class="table table-bordered">
        <thead><tr><th>Tarikh</th><th>Status Lama</th><th>Status Baharu</th><th>Catatan / Maklum Balas</th><th>Oleh</th></tr></thead>
        <tbody>
        <?php if (!$history): ?><tr><td colspan="5">Tiada transisi direkodkan.</td></tr><?php endif; ?>
        <?php foreach ($history as $h): ?>
            <tr>
                <?php foreach (['update_date', 'old_status', 'new_status', 'remarks', 'actor'] as $field): ?>
                    <td>
                        <?php
                        echo $field === 'update_date'
                            ? format_audit_timestamp($h['update_date'], $h['update_id'])
                            : nl2br(displayOrDash($h[$field]));
                        ?>
                    </td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="report-footer text-center text-muted small mt-5">
        Laporan ini dijana secara automatik melalui Sistem Pengurusan Risiko (e-RMS), Unit Pengurusan Risiko UiTM.
    </div>
</div>

<?php include '../includes/footer.php'; ?>
