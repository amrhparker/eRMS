<?php
require_once '../config/database.php';
require_once __DIR__ . '/../includes/email_notifications.php';
require_once __DIR__ . '/../includes/audit_helpers.php';
require_once __DIR__ . '/../includes/notifications.php';
ob_start();
include '../includes/header.php';

function displayOrDash($value) {
    return ($value === null || $value === '') ? '-' : htmlspecialchars($value);
}





// ── Load the risk ─────────────────────────────────────────────
$risk_id = isset($_GET['id']) ? (int)$_GET['id'] : (isset($_POST['risk_id']) ? (int)$_POST['risk_id'] : 0);

if ($risk_id <= 0) {
    echo '<div class="alert alert-danger">ID risiko tidak sah.</div>';
    include '../includes/footer.php';
    exit();
}

$lookupStmt = $conn->prepare("
    SELECT r.*, o.owner_name
    FROM risk_register r
    LEFT JOIN risk_owner o ON r.risk_owner_id = o.owner_id
    WHERE r.risk_id = ?
");
$lookupStmt->bind_param('i', $risk_id);
$lookupStmt->execute();
$existingResult = $lookupStmt->get_result();

if ($existingResult->num_rows === 0) {
    echo '<div class="alert alert-danger">Rekod risiko tidak ditemui.</div>';
    include '../includes/footer.php';
    exit();
}

$existing = $existingResult->fetch_assoc();
$lookupStmt->close();

// ── Permission gate ───────────────────────────────────────────
if (!can_view_risk($existing)) {
    http_response_code(403);
    echo '<div class="alert alert-danger">Anda tiada akses untuk melihat risiko ini.</div>';
    include '../includes/footer.php';
    exit();
}

if (!can_edit_risk($existing)) {
    http_response_code(403);
    echo '<div class="alert alert-warning">Anda tidak boleh mengemas kini risiko ini pada peringkat ini.</div>';
    include '../includes/footer.php';
    exit();
}

$fixedPtj = (int)$existing['ptj_id'];
$errors = [];
$success = false;
$wasResubmit = false;

function latestRiskUpdateId(mysqli $conn, int $riskId): int
{
    $stmt = $conn->prepare("
        SELECT COALESCE(MAX(update_id), 0) AS latest_id
        FROM risk_update
        WHERE risk_id = ?
    ");

    $stmt->bind_param('i', $riskId);
    $stmt->execute();

    $latestId = (int)$stmt->get_result()->fetch_assoc()['latest_id'];

    $stmt->close();

    return $latestId;
}

$workflowVersion = latestRiskUpdateId(
    $conn,
    (int)$risk_id
);

// Retrieve existing additional controls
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

// Keep original controls for validation
$originalControls = array_column(
    $additionalControls,
    null,
    'control_id'
);

// ── Form state ────────────────────────────────────────────────
$form = [
    'peristiwa' => $existing['peristiwa'] ?? '',
    'root_cause' => $existing['root_cause'] ?? '',
    'impact_description' => $existing['impact_description'] ?? '',


    'likelihood' => $existing['likelihood'],
    'human_impact' => $existing['human_impact'],
    'reputation_impact' => $existing['reputation_impact'],
    'financial_impact' => $existing['financial_impact'],
    'operational_impact' => $existing['operational_impact'],
    'objective_impact' => $existing['objective_impact'],
    'existing_controls' => $existing['existing_controls'] ?? '',
    'registration_date' => $existing['registration_date'],
];

// ── Handle POST ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // CSRF check
    if (!hash_equals(csrf_token(), $_POST['csrf_token'] ?? '')) {
        $errors[] = 'Token keselamatan tidak sah. Sila muat semula halaman.';
    }

    $submittedWorkflowVersion = filter_var(
        $_POST['workflow_version'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 0]]
    );

    if (
        $submittedWorkflowVersion === false
        || $submittedWorkflowVersion !== $workflowVersion
    ) {
        $errors[] =
            'Aliran kerja risiko telah berubah. Sila muat semula halaman sebelum membuat perubahan.';
    }
    
    if (empty($errors)) {
        foreach ($form as $key => $default) {
            $form[$key] = trim($_POST[$key] ?? $default);
        }

        // Retrieve submitted additional controls
        $controlIds = $_POST['control_id'] ?? [];
        $controlDescriptions = $_POST['control_description'] ?? [];
        $controlPics = $_POST['pic'] ?? [];

        $submittedControls = [];
        $seenControlIds = [];

        // Validate submitted arrays
        if (
            !is_array($controlIds) ||
            !is_array($controlDescriptions) ||
            !is_array($controlPics) ||
            array_keys($controlIds) !== array_keys($controlDescriptions) ||
            array_keys($controlIds) !== array_keys($controlPics)
        ) {
            $errors[] = 'Maklumat kawalan tambahan tidak sah.';
        } else {

            foreach ($controlIds as $index => $id) {

                if (
                    !is_string($id) ||
                    !ctype_digit($id) ||
                    !is_string($controlDescriptions[$index]) ||
                    !is_string($controlPics[$index])
                ) {
                    $errors[] = 'Maklumat kawalan tambahan tidak sah.';
                    continue;
                }

                $controlId = (int)$id;
                $description = trim($controlDescriptions[$index]);
                $pic = trim($controlPics[$index]);

                // Ignore completely empty new controls
                if (
                    $controlId === 0 &&
                    $description === '' &&
                    $pic === ''
                ) {
                    continue;
                }

                // Validate existing control ownership
                if ($controlId > 0) {

                    if (!isset($originalControls[$controlId])) {
                        $errors[] = 'ID kawalan tambahan tidak sah.';
                        continue;
                    }

                    if (isset($seenControlIds[$controlId])) {
                        $errors[] = 'ID kawalan tambahan berulang.';
                        continue;
                    }

                    $seenControlIds[$controlId] = true;
                }

                // Preserve unchanged legacy descriptions exactly
                if (
                    $controlId > 0 &&
                    $description === trim(
                        $originalControls[$controlId]['control_description']
                    )
                ) {
                    $description =
                        $originalControls[$controlId]['control_description'];
                }

                $submittedControls[] = [
                    'control_id' => $controlId,
                    'control_description' => $description,
                    'pic' => $pic
                ];

                $controlNumber = count($submittedControls);

                // Check whether this is an unchanged legacy control
                $isUnchangedLegacy =
                    $controlId > 0 &&
                    $originalControls[$controlId]['pic'] === null &&
                    $description ===
                        $originalControls[$controlId]['control_description'] &&
                    $pic === '';

                // Validate description
                if (trim($description) === '') {
                    $errors[] =
                        "Cadangan Kawalan Tambahan $controlNumber wajib diisi.";
                }

                // Validate PIC
                if ($pic === '' && !$isUnchangedLegacy) {
                    $errors[] =
                        "PIC bagi Kawalan Tambahan $controlNumber wajib diisi.";
                }

                if (mb_strlen($pic, 'UTF-8') > 255) {
                    $errors[] =
                        "PIC bagi Kawalan Tambahan $controlNumber melebihi 255 aksara.";
                }
            }

            // Preserve submitted values when validation fails
            $additionalControls = $submittedControls;
        }

        // Validation (same rules as RiskRegister)
        if ($form['peristiwa'] === '') {
            $errors[] = 'Peristiwa wajib diisi.';
        } 
        if (
            trim($existing['root_cause'] ?? '') !== '' &&
            $form['root_cause'] === ''
        ) {
            $errors[] = 'Punca Utama wajib diisi.';
        } 
        if (
            trim($existing['impact_description'] ?? '') !== '' &&
            $form['impact_description'] === ''
        ) {
            $errors[] = 'Keterangan Impak wajib diisi.';
        }

        $scoreFields = ['likelihood', 'human_impact', 'reputation_impact', 'financial_impact', 'operational_impact', 'objective_impact'];
        $scoreLabels = [
            'likelihood' => 'Kebarangkalian (P6)',
            'human_impact' => 'Impak: Manusia (P1)',
            'reputation_impact' => 'Impak: Reputasi (P2)',
            'financial_impact' => 'Impak: Kewangan (P3)',
            'operational_impact' => 'Impak: Operasi (P4)',
            'objective_impact' => 'Impak: Objektif (P5)',
        ];
        foreach ($scoreFields as $field) {
            $val = (string)$form[$field];
            if ($val === '' || !ctype_digit($val) || (int)$val < 1 || (int)$val > 5) {
                $errors[] = $scoreLabels[$field] . ' mesti antara 1 hingga 5.';
            }
        }

        $registrationDate = DateTime::createFromFormat('Y-m-d', $form['registration_date']);
        if (!$registrationDate) {
            $errors[] = 'Tarikh Daftar tidak sah.';
        }
    }

    // ── Calculation ───────────────────────────────────────────
    $maxImpact = null;
    $riskIndex = null;
    $riskLevel = null;

    if (empty($errors)) {
        $likelihood = (int)$form['likelihood'];
        $impacts = [
            (int)$form['human_impact'],
            (int)$form['reputation_impact'],
            (int)$form['financial_impact'],
            (int)$form['operational_impact'],
            (int)$form['objective_impact'],
        ];

        $maxImpact = max($impacts);
        $riskIndex = $likelihood * $maxImpact;

        if ($riskIndex >= 13) {
            $riskLevel = 'EKSTREM';
        } elseif ($riskIndex >= 8) {
            $riskLevel = 'TINGGI';
        } elseif ($riskIndex >= 4) {
            $riskLevel = 'SEDERHANA';
        } else {
            $riskLevel = 'RENDAH';
        }
    }

    // ── Persist ───────────────────────────────────────────────
    if (empty($errors)) {
        $today = date('Y-m-d');

        // Auto-resubmit rule: if this risk is in 'Baiki Semula' AND the
        // current user is the original Program Director, saving counts as a resubmit.
        $newStatus = $existing['risk_status'];
        $newStage = $existing['workflow_stage'] ?? null;
        $wasResubmit = false;

        // Only the original Program Director can resubmit
        // a returned risk after completing the corrections.
        if (
            is_program_director()
            && is_pending_program_correction($existing)
            && can_transition_to($existing, 'Perancangan Tindakan')
        ) {
            $newStatus = 'Perancangan Tindakan';

            $newStage = next_workflow_stage(
                $existing,
                $newStatus
            );

            $wasResubmit = true;
        }

        $conn->begin_transaction();
        try {
            lock_risk_owner_ptjs($conn, [$fixedPtj]);
            // Recheck permission and workflow state under a row lock.
            $lock = $conn->prepare("SELECT * FROM risk_register WHERE risk_id = ? FOR UPDATE");
            $lock->bind_param('i', $risk_id);
            $lock->execute();
            $current = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (
                !$current || !can_edit_risk($current)
                || $current['risk_status'] !== $existing['risk_status']
                || ($current['workflow_stage'] ?? null) !== ($existing['workflow_stage'] ?? null)
                || (int)$current['risk_owner_id'] !== (int)$existing['risk_owner_id']
                || (int)$current['created_by'] !== (int)$existing['created_by']
                || (int)$current['ptj_id'] !== $fixedPtj
            ) {
                throw new Exception(
                    'Rekod atau peringkat aliran kerja telah berubah. Sila refresh halaman.'
                );
            }

            if (
                latestRiskUpdateId($conn, (int)$risk_id)
                !== $submittedWorkflowVersion
            ) {
                throw new Exception(
                    'Aliran kerja risiko telah berubah. Sila muat semula halaman.'
                );
            }

            // Recalculate the transition using the locked record.
            if ($wasResubmit) {
                if (
                    !is_program_director()
                    || !is_pending_program_correction($current)
                    || !can_transition_to(
                        $current,
                        'Perancangan Tindakan'
                    )
                ) {
                    throw new Exception(
                        'Anda tidak dibenarkan menghantar semula risiko ini.'
                    );
                }
            
                $newStage = next_workflow_stage(
                    $current,
                    $newStatus
                );
            }

            $stmt = $conn->prepare("
            UPDATE risk_register SET
                peristiwa = ?, root_cause = ?, impact_description = ?,
                likelihood = ?, human_impact = ?, reputation_impact = ?,
                financial_impact = ?, operational_impact = ?, objective_impact = ?,
                max_impact = ?, risk_index = ?,
                risk_level = ?, existing_controls = ?, risk_status = ?,
                workflow_stage = ?,
                registration_date = ?, update_date = ?
            WHERE risk_id = ?
        ");
            
            $likelihood = (int)$form['likelihood'];
            $human = (int)$form['human_impact'];
            $reputation = (int)$form['reputation_impact'];
            $financial = (int)$form['financial_impact'];
            $operational = (int)$form['operational_impact'];
            $objective = (int)$form['objective_impact'];


            $existingControls = $form['existing_controls'] !== '' ? $form['existing_controls'] : null;
            $regDate = $form['registration_date'];
            // Preserve unchanged legacy description exactly
            $peristiwa = $form['peristiwa'];

            if ($peristiwa === trim($existing['peristiwa'] ?? '')) {
                $peristiwa = $existing['peristiwa'];
            }

            $rootCause = $form['root_cause'] !== ''? $form['root_cause']
                : null;

            $impactDescription = $form['impact_description'] !== ''? $form['impact_description']
                : null;

            $stmt->bind_param(
                'sssiiiiiiiissssssi',
                $peristiwa,
                $rootCause,
                $impactDescription,
                $likelihood,
                $human,
                $reputation,
                $financial,
                $operational,
                $objective,
                $maxImpact,
                $riskIndex,
                $riskLevel,
                $existingControls,
                $newStatus,
                $newStage,
                $regDate,
                $today,
                $risk_id
            );

            if (!$stmt->execute()) {
                throw new Exception($stmt->error);
            }
            $stmt->close();

            // Track existing controls that are retained
            $retainedControlIds = [];

            // Prepare UPDATE statement
            $updateControlStmt = $conn->prepare("
                UPDATE additional_controls
                SET control_description = ?, pic = ?
                WHERE control_id = ?
                AND risk_id = ?
            ");

            // Prepare INSERT statement
            $insertControlStmt = $conn->prepare("
                INSERT INTO additional_controls
                    (risk_id, control_description, pic)
                VALUES (?, ?, ?)
            ");

            // Prepare DELETE statement
            $deleteControlStmt = $conn->prepare("
                DELETE FROM additional_controls
                WHERE control_id = ?
                AND risk_id = ?
            ");

            if (
                !$updateControlStmt ||
                !$insertControlStmt ||
                !$deleteControlStmt
            ) {
                throw new Exception($conn->error);
            }

            // Update existing controls and insert new controls
            foreach ($additionalControls as $control) {

                $controlId = (int)$control['control_id'];
                $description = $control['control_description'];

                $pic = $control['pic'] !== ''
                    ? $control['pic']
                    : null;

                if ($controlId > 0) {

                    // UPDATE existing control
                    $updateControlStmt->bind_param(
                        'ssii',
                        $description,
                        $pic,
                        $controlId,
                        $risk_id
                    );

                    if (!$updateControlStmt->execute()) {
                        throw new Exception(
                            $updateControlStmt->error
                        );
                    }

                    $retainedControlIds[] = $controlId;

                } else {

                    // INSERT new control
                    $insertControlStmt->bind_param(
                        'iss',
                        $risk_id,
                        $description,
                        $pic
                    );

                    if (!$insertControlStmt->execute()) {
                        throw new Exception(
                            $insertControlStmt->error
                        );
                    }
                }
            }

            // DELETE removed controls
            foreach ($originalControls as $originalId => $originalControl) {

                if (!in_array(
                    (int)$originalId,
                    $retainedControlIds,
                    true
                )) {

                    $deleteId = (int)$originalId;

                    $deleteControlStmt->bind_param(
                        'ii',
                        $deleteId,
                        $risk_id
                    );

                    if (!$deleteControlStmt->execute()) {
                        throw new Exception(
                            $deleteControlStmt->error
                        );
                    }
                }
            }

            $updateControlStmt->close();
            $insertControlStmt->close();
            $deleteControlStmt->close();

            // If this was an auto-resubmit, log it
            if ($wasResubmit) {
                $log = $conn->prepare("
                    INSERT INTO risk_update
                        (risk_id, update_date, remarks, updated_by, old_status, new_status)
                    VALUES (?, CURRENT_TIMESTAMP, ?, ?, ?, ?)
                ");
                $remark = 'Pengarah Program telah mengemas kini dan menghantar semula risiko kepada Penyelaras PTJ untuk semakan.';                $log->bind_param(
                    'isiss',
                    $risk_id,
                    $remark,
                    $_SESSION['user_id'],
                    $existing['risk_status'],
                    $newStatus
                );
                if (!$log->execute()) {
                    throw new Exception($log->error);
                }
                
                $updateId = (int)$conn->insert_id;
                
                $log->close();
                
                create_risk_notifications(
                    $conn,
                    (int)$risk_id,
                    'resubmitted',
                    $updateId
                );
            }

            if (!$conn->commit()) {
                throw new Exception($conn->error);
            }
            
            $success = true;
            
            if ($wasResubmit) {
                send_risk_email_notifications(
                    $conn,
                    (int)$risk_id,
                    'resubmitted'
                );
            }

            // Refresh $existing so the page shows current data
            $lookupStmt = $conn->prepare("SELECT r.*, o.owner_name FROM risk_register r LEFT JOIN risk_owner o ON r.risk_owner_id = o.owner_id WHERE r.risk_id = ?");
            $lookupStmt->bind_param('i', $risk_id);
            $lookupStmt->execute();
            $existing = $lookupStmt->get_result()->fetch_assoc();
            $lookupStmt->close();

            // Refresh additional controls after saving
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

            $originalControls = array_column(
            $additionalControls,
            null,
            'control_id'
            );

        } catch (Throwable $e) {

            if (!$success) {
                $conn->rollback();

                $errors[] =
                    'Ralat pangkalan data: ' . $e->getMessage();
            } else {
                $errors[] =
                    'Perubahan disimpan. Sila muat semula halaman.';
            }
        }
    }
}
$correctionHistory = [];
$latestCorrection = null;
$previousCorrections = [];
$hasPendingCorrection = false;

if (can_view_risk($existing)) {
    $correctionStmt = $conn->prepare("
        SELECT
            ru.update_id,
            ru.update_date,
            ru.remarks,
            ru.updated_by,
            u.name AS reviewer_name,
            u.role AS reviewer_role
        FROM risk_update ru
        LEFT JOIN user u
            ON u.user_id = ru.updated_by
        WHERE ru.risk_id = ?
          AND ru.new_status = 'Baiki Semula'
        ORDER BY ru.update_id DESC
    ");

    $correctionStmt->bind_param('i', $risk_id);
    $correctionStmt->execute();

    $correctionHistory = $correctionStmt
        ->get_result()
        ->fetch_all(MYSQLI_ASSOC);

    $correctionStmt->close();

    $hasPendingCorrection =
        is_pending_program_correction($existing);

    $previousCorrections = $correctionHistory;

    if ($hasPendingCorrection && !empty($correctionHistory)) {
        $latestCorrection = $correctionHistory[0];

        $previousCorrections = array_slice(
            $correctionHistory,
            1
        );
    }
}

$correctionRoleLabels = [
    'ptj_coordinator' => 'Penyelaras PTJ',
    'risk_owner' => 'Pemilik Risiko',
    'project_coordinator' => 'Penyelaras Projek',
    'pengarah_pusat_risiko' => 'Pengarah Pusat Pengurusan Risiko',
    'program_director' => 'Pengarah Program',
    'admin' => 'Administrator'
];
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h4 class="mb-0">Kemaskini Risiko #<?php echo displayOrDash($existing['risk_number']); ?></h4>    <a href="ProjectDetails.php?id=<?php echo (int)$risk_id; ?>" class="btn btn-outline-secondary btn-sm">&larr; Kembali</a>
</div>

<?php if ($success): ?>
    <div class="alert alert-success d-flex justify-content-between align-items-center">
        <span>
            <?php if ($wasResubmit): ?>
                Perubahan disimpan dan risiko telah dihantar semula kepada Penyelaras PTJ untuk semakan.
            <?php else: ?>
                Perubahan berjaya disimpan.
            <?php endif; ?>
        </span>

        <a href="<?= $wasResubmit
            ? 'Project.php'
            : 'ProjectDetails.php?id=' . (int)$risk_id ?>"
           class="btn btn-sm btn-success">

            <?= $wasResubmit
                ? 'Kembali'
                : 'Lihat Rekod' ?>
        </a>
    </div>
<?php endif; ?>

<?php if (!empty($errors)): ?>
    <div class="alert alert-danger">
        <strong>Sila betulkan ralat berikut:</strong>
        <ul class="mb-0">
            <?php foreach ($errors as $err): ?>
                <li><?php echo htmlspecialchars($err); ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if ($latestCorrection !== null): ?>
    <div class="card border-warning mb-3">
        <div class="card-header bg-warning bg-opacity-10">
            <h6 class="fw-bold mb-0">
                Maklumat Baiki Semula
            </h6>
        </div>

        <div class="card-body p-4">
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <div class="text-muted small">
                        Dikembalikan oleh
                    </div>

                    <div class="fw-semibold">
                        <?php echo displayOrDash(
                            $latestCorrection['reviewer_name']
                        ); ?>
                    </div>

                    <div class="text-muted small">
                        <?php echo displayOrDash(
                            $correctionRoleLabels[
                                $latestCorrection['reviewer_role']
                            ] ?? $latestCorrection['reviewer_role']
                        ); ?>
                    </div>
                </div>

                <div class="col-md-6">
                    <div class="text-muted small">
                        Tarikh dan Masa Semakan
                    </div>

                    <div class="fw-semibold">
                        <?php echo format_audit_timestamp(
                            $latestCorrection['update_date'],
                            $latestCorrection['update_id']
                        ); ?>
                    </div>
                </div>
            </div>

            <div class="fw-semibold mb-2">
                Catatan Semakan
            </div>

            <div class="border rounded bg-light p-3 mb-3"
                 style="white-space: pre-wrap; overflow-wrap: anywhere;"><?php echo displayOrDash($latestCorrection['remarks']); ?></div>

            <?php if (is_program_director()): ?>
                <div class="small text-muted">
                    Sila buat pembetulan berdasarkan catatan
                    semakan sebelum menghantar semula risiko
                    kepada Penyelaras PTJ.
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php elseif ($hasPendingCorrection): ?>
    <div class="alert alert-warning">
        Catatan semakan tidak ditemui bagi risiko ini.
        Sila hubungi penyemak untuk mendapatkan maklumat
        pembetulan.
    </div>
<?php endif; ?>

<?php if (!empty($previousCorrections)): ?>
    <details class="card mb-3">
        <summary class="card-header fw-semibold"
                 style="cursor: pointer;">
            Sejarah Baiki Semula
            (<?php echo count($previousCorrections); ?>)
        </summary>

        <div class="card-body p-4">
            <?php foreach ($previousCorrections as $index => $correction): ?>
                <div class="border rounded p-3
                    <?php echo $index < count($previousCorrections) - 1
                        ? 'mb-3'
                        : ''; ?>">

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <div class="text-muted small">
                                Dikembalikan oleh
                            </div>

                            <div class="fw-semibold">
                                <?php echo displayOrDash(
                                    $correction['reviewer_name']
                                ); ?>
                            </div>

                            <div class="text-muted small">
                                <?php echo displayOrDash(
                                    $correctionRoleLabels[
                                        $correction['reviewer_role']
                                    ] ?? $correction['reviewer_role']
                                ); ?>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="text-muted small">
                                Tarikh dan Masa Semakan
                            </div>

                            <div class="fw-semibold">
                                <?php echo format_audit_timestamp(
                                    $correction['update_date'],
                                    $correction['update_id']
                                ); ?>
                            </div>
                        </div>
                    </div>

                    <div class="fw-semibold mb-2">
                        Catatan Semakan
                    </div>

                    <div class="bg-light border rounded p-3"
                         style="white-space: pre-wrap; overflow-wrap: anywhere;"><?php echo displayOrDash($correction['remarks']); ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    </details>
<?php endif; ?>

<?php if (
    (!$success || !$wasResubmit) && ( $_SERVER['REQUEST_METHOD'] !== 'POST'
        || ( isset($submittedWorkflowVersion) && $submittedWorkflowVersion === $workflowVersion)
    )
): ?>
    <form method="POST" action="EditRisk.php?id=<?php echo (int)$risk_id; ?>" id="riskForm">
        <input type="hidden" name="risk_id" value="<?php echo (int)$risk_id; ?>">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
        <input type="hidden" name="workflow_version" value="<?php echo (int)$workflowVersion; ?>">
        <div class="card p-4 mb-3">
            <h6 class="text-muted mb-3">Maklumat Am</h6>
            <div class="row g-3">
        <div class="col-md-6">
                    <label class="form-label">Tarikh Daftar</label>
                    <input type="date" name="registration_date" class="form-control" value="<?php echo htmlspecialchars((string)$form['registration_date']); ?>" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Status</label>
                    <input type="text" class="form-control" value="<?php echo htmlspecialchars($existing['risk_status']); ?>" disabled>
                    <div class="form-text">
                        Status dikawal oleh aliran kerja. Kemas kini di sini akan menghantar semula untuk semakan jika dalam status <em>Baiki Semula</em>.
                    </div>
                </div>

            </div>
        </div>

        <div class="card p-4 mb-3">
            <h6 class="text-muted mb-3">Keterangan Risiko</h6>

            <div class="mb-3">
                <label class="form-label">Peristiwa</label>
                <textarea name="peristiwa"
                        class="form-control"
                        rows="3"
                        placeholder="Masukkan peristiwa risiko"
                        required><?php echo htmlspecialchars((string)$form['peristiwa']); ?></textarea>
            </div>

            <div class="mb-3">
                <label class="form-label">Punca Utama</label>
                <textarea name="root_cause"
                        class="form-control"
                        rows="3"
                        placeholder="Masukkan punca utama risiko"
                        <?php echo trim($existing['root_cause'] ?? '') !== '' ? 'required' : ''; ?>><?php echo htmlspecialchars((string)$form['root_cause']); ?></textarea>
            </div>

            <div>
                <label class="form-label">Keterangan Impak</label>
                <textarea name="impact_description"
                        class="form-control"
                        rows="3"
                        placeholder="Masukkan keterangan impak risiko"
                        <?php echo trim($existing['impact_description'] ?? '') !== '' ? 'required' : ''; ?>><?php echo htmlspecialchars((string)$form['impact_description']); ?></textarea>
            </div>
        </div>

        <div class="card p-4 mb-3">
            <h6 class="text-muted mb-3">Penilaian Risiko</h6>
            <p class="text-muted small">Skala 1 (terendah) hingga 5 (tertinggi) bagi setiap kriteria, merujuk Jadual Kebarangkalian dan Jadual Impak Risiko.</p>
            <div class="row g-3">
                <?php
                $scoreInputs = [
                    'likelihood' => 'Kebarangkalian (P6)',
                    'human_impact' => 'Impak: Manusia (P1)',
                    'reputation_impact' => 'Impak: Reputasi (P2)',
                    'financial_impact' => 'Impak: Kewangan (P3)',
                    'operational_impact' => 'Impak: Operasi (P4)',
                    'objective_impact' => 'Impak: Objektif (P5)',
                ];
                foreach ($scoreInputs as $name => $label): ?>
                    <div class="col-md-2 col-6">
                        <label class="form-label small"><?php echo $label; ?></label>
                        <select name="<?php echo $name; ?>" class="form-select score-input" data-role="<?php echo $name; ?>" required>
                            <option value="">-</option>
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                <option value="<?php echo $i; ?>" <?php echo (string)$form[$name] === (string)$i ? 'selected' : ''; ?>><?php echo $i; ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="row g-3 mt-3">
                <div class="col-md-4">
                    <div class="card bg-light p-3 text-center">
                        <div class="text-muted small">Impak Maksimum</div>
                        <div class="fs-5 fw-bold" id="previewMaxImpact">-</div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card bg-light p-3 text-center">
                        <div class="text-muted small">Indeks Risiko</div>
                        <div class="fs-5 fw-bold" id="previewIndex">-</div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card bg-light p-3 text-center">
                        <div class="text-muted small">Tahap Risiko</div>
                        <div class="fs-5 fw-bold" id="previewLevel">-</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-3 mb-3">
            <div class="col-lg-6">
        <div class="card p-4 h-100">
            <h6 class="text-muted mb-3">Kawalan Sedia Ada</h6>
            <textarea name="existing_controls" class="form-control" rows="3"><?php echo htmlspecialchars((string)$form['existing_controls']); ?></textarea>
        </div>
            </div>
            <div class="col-lg-6">
        <div class="card p-4 h-100">
            <h6 class="text-muted mb-3">
                Cadangan Kawalan Tambahan
            </h6>
            <div id="additionalControlsContainer">
                <?php foreach ($additionalControls as $index => $control): ?>
                    <div class="additional-control-item border rounded p-3 mb-3">
                        <input type="hidden"
                            name="control_id[]"
                            value="<?php echo (int)$control['control_id']; ?>">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h6 class="control-title mb-0">
                                Kawalan Tambahan <?php echo $index + 1; ?>
                            </h6>
                            <button type="button"
                                    class="btn btn-outline-danger btn-sm remove-control">
                                Padam
                            </button>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Cadangan Kawalan</label>
                            <textarea name="control_description[]"
                                    class="form-control"
                                    rows="3"><?php echo htmlspecialchars($control['control_description']); ?></textarea>
                        </div>

                        <div>
                            <label class="form-label">
                                PIC (Person in Charge)
                            </label>
                            <input type="text"
                                name="pic[]"
                                class="form-control"
                                maxlength="255"
                                value="<?php echo htmlspecialchars($control['pic'] ?? ''); ?>"
                                placeholder="Nama pegawai / unit bertanggungjawab">
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div>
                <button type="button"
                        id="addControlBtn"
                        class="btn btn-outline-primary btn-sm">
                    + Tambah Kawalan
                </button>
            </div>
        </div>
            </div>
        </div>

        <div class="d-flex justify-content-end gap-2 mb-4">
            <a href="ProjectDetails.php?id=<?php echo (int)$risk_id; ?>" class="btn btn-outline-secondary">Kembali</a>
            <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
        </div>
    </form>
<?php endif; ?>

<script>
if (document.getElementById('riskForm')) {
    function updatePreview() {
        const likelihood = parseInt(document.querySelector('[data-role="likelihood"]').value) || 0;
        const impactFields = ['human_impact', 'reputation_impact', 'financial_impact', 'operational_impact', 'objective_impact'];
        const impacts = impactFields.map(name => parseInt(document.querySelector(`[data-role="${name}"]`).value) || 0);

        const hasAllImpacts = impacts.every(v => v >= 1 && v <= 5);
        const hasLikelihood = likelihood >= 1 && likelihood <= 5;

        if (!hasAllImpacts || !hasLikelihood) {
            document.getElementById('previewMaxImpact').textContent = '-';
            document.getElementById('previewIndex').textContent = '-';
            document.getElementById('previewLevel').textContent = '-';
            document.getElementById('previewLevel').className = 'fs-5 fw-bold';
            return;
        }

        const maxImpact = Math.max(...impacts);
        const index = likelihood * maxImpact;

        let level;
        if (index >= 13) level = 'EKSTREM';
        else if (index >= 8) level = 'TINGGI';
        else if (index >= 4) level = 'SEDERHANA';
        else level = 'RENDAH';

        document.getElementById('previewMaxImpact').textContent = maxImpact;
        document.getElementById('previewIndex').textContent = index;
        document.getElementById('previewLevel').textContent = level;
        document.getElementById('previewLevel').className = 'fs-5 fw-bold badge level-badge level-' + level.toLowerCase();
    }

    document.querySelectorAll('.score-input').forEach(el => el.addEventListener('change', updatePreview));
    updatePreview();
    // Additional Controls
    const controlsContainer = document.getElementById(
        'additionalControlsContainer'
    );

    const addControlBtn = document.getElementById(
        'addControlBtn'
    );

    // Update control numbering
    function updateControlNumbers() {

        const items = controlsContainer.querySelectorAll(
            '.additional-control-item'
        );

        items.forEach((item, index) => {

            item.querySelector('.control-title').textContent =
                'Kawalan Tambahan ' + (index + 1);

        });
    }

    // Add new control
    addControlBtn.addEventListener('click', function () {

        const newControl = document.createElement('div');

        newControl.className =
            'additional-control-item border rounded p-3 mb-3';

        newControl.innerHTML = `
            <input type="hidden"
                name="control_id[]"
                value="0">

            <div class="d-flex justify-content-between align-items-center mb-3">

                <h6 class="control-title mb-0"></h6>

                <button type="button"
                        class="btn btn-outline-danger btn-sm remove-control">
                    Padam
                </button>

            </div>

            <div class="mb-3">

                <label class="form-label">
                    Cadangan Kawalan
                </label>

                <textarea name="control_description[]"
                        class="form-control"
                        rows="3"></textarea>

            </div>

            <div>

                <label class="form-label">
                    PIC (Person in Charge)
                </label>

                <input type="text"
                    name="pic[]"
                    class="form-control"
                    maxlength="255"
                    placeholder="Nama pegawai / unit bertanggungjawab">

            </div>
        `;

        controlsContainer.appendChild(newControl);

        updateControlNumbers();
    });

    // Remove control
    controlsContainer.addEventListener('click', function (event) {

        if (event.target.classList.contains('remove-control')) {

            event.target.closest('.additional-control-item').remove();

            updateControlNumbers();
        }
    });
}
</script>

<?php include '../includes/footer.php'; ?>