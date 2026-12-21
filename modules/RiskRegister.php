<?php
require_once '../config/database.php';
require_once __DIR__ . '/../includes/email_notifications.php';
require_once __DIR__ . '/../includes/notifications.php';
include '../includes/header.php';

// Only Program Directors can register risks.
if (!can_create_risk()) {
    http_response_code(403);
    echo '<div class="alert alert-danger">Anda tiada akses untuk mendaftar risiko.</div>';
    include '../includes/footer.php';
    exit();
}

function displayOrDash($value) {
    return ($value === null || $value === '') ? '-' : htmlspecialchars($value);
}


// Resolve the primary owner using the same PTJ precedence as login.
$activePtjId = (int)($_SESSION['ptj_id'] ?? 0);
$activePtjName = '';
if ($activePtjId > 0) {
    $ptjStmt = $conn->prepare("SELECT ptj_name FROM ptj WHERE ptj_id = ?");
    $ptjStmt->bind_param('i', $activePtjId);
    $ptjStmt->execute();
    $activePtjName = $ptjStmt->get_result()->fetch_assoc()['ptj_name'] ?? '';
    $ptjStmt->close();
}

function primaryOwner(mysqli $conn, int $ptjId): ?int {
    $stmt = $conn->prepare("
        SELECT r.owner_id FROM risk_owner r
        WHERE r.ptj_id = ? AND r.is_primary = 1 AND EXISTS (
              SELECT 1 FROM user u
              WHERE u.role = 'risk_owner' AND u.status = 'active'
                AND u.deleted_at IS NULL AND (
                    (
                        u.ptj_id = r.ptj_id
                        AND u.owner_id = r.owner_id
                    )
                    OR EXISTS (
                        SELECT 1 FROM user_ptj up
                        WHERE up.user_id = u.user_id
                          AND up.ptj_id = r.ptj_id
                    )
                )
          )
    ");

    $stmt->bind_param('i', $ptjId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return count($rows) === 1
        ? (int)$rows[0]['owner_id']
        : null;
}

function activePtjCoordinatorCount(mysqli $conn, int $ptjId): int
{
    $stmt = $conn->prepare("
        SELECT COUNT(DISTINCT u.user_id) AS total
        FROM user u
        WHERE u.role = 'ptj_coordinator'
          AND u.status = 'active'
          AND u.deleted_at IS NULL
          AND (
              u.ptj_id = ?
              OR EXISTS (
                  SELECT 1
                  FROM user_ptj up
                  WHERE up.user_id = u.user_id
                    AND up.ptj_id = ?
              )
          )
    ");

    $stmt->bind_param('ii', $ptjId, $ptjId);
    $stmt->execute();

    $count = (int)$stmt->get_result()->fetch_assoc()['total'];

    $stmt->close();

    return $count;
}

$assignedOwner = $activePtjId > 0 ? primaryOwner($conn, $activePtjId) : null;
$assignmentError = 'PTJ anda tidak mempunyai Pemilik Risiko utama dengan akaun aktif. Sila hubungi pentadbir.';
$coordinatorCount = $activePtjId > 0 ? activePtjCoordinatorCount($conn, $activePtjId)
    : 0;

$coordinatorAssignmentError = 'PTJ anda mesti mempunyai tepat seorang Penyelaras PTJ dengan akaun aktif. Sila hubungi pentadbir.';
$errors = [];
$success = false;
$newId = null;

$additionalControls = [
    [
        'control_description' => '',
        'pic' => ''
    ]
];

$form = [
    'peristiwa' => '',
    'root_cause' => '',
    'impact_description' => '',


    'likelihood' => '',
    'human_impact' => '',
    'reputation_impact' => '',
    'financial_impact' => '',
    'operational_impact' => '',
    'objective_impact' => '',
    'existing_controls' => '',
    'registration_date' => date('Y-m-d'),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals(csrf_token(), $_POST['csrf_token'] ?? '')) {
        $errors[] = 'Token keselamatan tidak sah. Sila muat semula halaman.';
    }

    if (empty($errors)) {
        foreach ($form as $key => $default) {
            $form[$key] = trim($_POST[$key] ?? $default);
        }

        // Retrieve additional controls
        $controlDescriptions = $_POST['control_description'] ?? [];
        $controlPics = $_POST['pic'] ?? [];

        $additionalControls = [];

        if (
            !is_array($controlDescriptions) ||
            !is_array($controlPics) ||
            array_keys($controlDescriptions) !== array_keys($controlPics)
        ) {
            $errors[] = 'Maklumat kawalan tambahan tidak sah.';
        } else {

            foreach ($controlDescriptions as $index => $description) {

                if (
                    !is_string($description) ||
                    !is_string($controlPics[$index])
                ) {
                    $errors[] = 'Maklumat kawalan tambahan tidak sah.';
                    continue;
                }

                $description = trim($description);
                $pic = trim($controlPics[$index]);

                // Ignore completely empty fields
                if ($description === '' && $pic === '') {
                    continue;
                }

                // Preserve submitted values
                $additionalControls[] = [
                    'control_description' => $description,
                    'pic' => $pic
                ];

                $controlNumber = count($additionalControls);

                // Validate control description
                if ($description === '') {
                    $errors[] = "Cadangan Kawalan Tambahan $controlNumber wajib diisi.";
                }

                // Validate PIC
                if ($pic === '') {
                    $errors[] = "PIC bagi Kawalan Tambahan $controlNumber wajib diisi.";
                }

                if (mb_strlen($pic, 'UTF-8') > 255) {
                    $errors[] = "PIC bagi Kawalan Tambahan $controlNumber melebihi 255 aksara.";
                }
            }
        }

        if ($assignedOwner === null) $errors[] = $assignmentError;
        if ($coordinatorCount !== 1) {
            $errors[] = $coordinatorAssignmentError;
        }
        if ($form['peristiwa'] === '') {
            $errors[] = 'Peristiwa wajib diisi.';
        }
        if ($form['root_cause'] === '') {
            $errors[] = 'Punca Utama wajib diisi.';
        }
        if ($form['impact_description'] === '') {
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

    // Calculation
    $maxImpact = $riskIndex = $riskLevel = null;
    if (empty($errors)) {
        $likelihood = (int)$form['likelihood'];
        $impacts = [
            (int)$form['human_impact'], (int)$form['reputation_impact'],
            (int)$form['financial_impact'], (int)$form['operational_impact'],
            (int)$form['objective_impact'],
        ];
        $maxImpact = max($impacts);
        $riskIndex = $likelihood * $maxImpact;
        if ($riskIndex >= 13) $riskLevel = 'EKSTREM';
        elseif ($riskIndex >= 8) $riskLevel = 'TINGGI';
        elseif ($riskIndex >= 4) $riskLevel = 'SEDERHANA';
        else $riskLevel = 'RENDAH';
    }

    // Insert
    if (empty($errors)) {
        $createdBy = $_SESSION['user_id'] ?? null;
        $today = date('Y-m-d');
        $newStatus = 'Perancangan Tindakan';
        $workflowStage = 'ptj_coordinator';

        $conn->begin_transaction();
        try {
            $conn->query("SELECT last_used FROM risk_number_sequence WHERE id = 1 FOR UPDATE");

            $nextNumber = 1;
            $checkStmt = $conn->prepare("SELECT 1 FROM risk_register WHERE risk_number = ? LIMIT 1");
            while (true) {
                $checkStr = (string)$nextNumber;
                $checkStmt->bind_param('s', $checkStr);
                $checkStmt->execute();
                $checkStmt->store_result();
                if ($checkStmt->num_rows === 0) break;
                $nextNumber++;
                $checkStmt->free_result();
            }
            $checkStmt->close();

            $riskNumberValue = (string)$nextNumber;

            $updateSeq = $conn->prepare("UPDATE risk_number_sequence SET last_used = GREATEST(last_used, ?) WHERE id = 1");
            $updateSeq->bind_param('i', $nextNumber);
            $updateSeq->execute();
            $updateSeq->close();

            $stmt = $conn->prepare("
                INSERT INTO risk_register
                    (risk_number, year,
                    peristiwa, root_cause, impact_description,
                    likelihood, human_impact, reputation_impact,
                    financial_impact, operational_impact, objective_impact,
                    max_impact, risk_index,
                    risk_level, existing_controls, risk_status,
                    workflow_stage,
                    registration_date, update_date,
                    risk_owner_id, created_by, ptj_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $year = (int)date('Y');
            $likelihood = (int)$form['likelihood'];
            $human = (int)$form['human_impact'];
            $reputation = (int)$form['reputation_impact'];
            $financial = (int)$form['financial_impact'];
            $operational = (int)$form['operational_impact'];
            $objective = (int)$form['objective_impact'];


            $existingControls = $form['existing_controls'] !== '' ? $form['existing_controls'] : null;
            $ptjId = $activePtjId;
            $ownerId = primaryOwner($conn, $activePtjId);
            if ($ownerId === null) throw new Exception($assignmentError);
            if (activePtjCoordinatorCount($conn, $ptjId) !== 1) {
                throw new Exception($coordinatorAssignmentError);
            }
            $regDate = $form['registration_date'];
            $stmt->bind_param(
                'sisssiiiiiiiissssssiii',
                $riskNumberValue,
                $year,
                $form['peristiwa'],
                $form['root_cause'],
                $form['impact_description'],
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
                $workflowStage,
                $regDate,
                $today,
                $ownerId,
                $createdBy,
                $ptjId
            );

            if (!$stmt->execute()) {
                throw new Exception($stmt->error);
            }
            
            // Retrieve newly registered risk ID
            $newId = $stmt->insert_id;
            
            $stmt->close();
            
            // Insert additional controls
            if (!empty($additionalControls)) {
            
                $controlStmt = $conn->prepare("
                    INSERT INTO additional_controls
                        (risk_id, control_description, pic)
                    VALUES (?, ?, ?)
                ");
            
                if (!$controlStmt) {
                    throw new Exception($conn->error);
                }
            
                foreach ($additionalControls as $control) {
            
                    $description = $control['control_description'];
                    $pic = $control['pic'];
            
                    $controlStmt->bind_param(
                        'iss',
                        $newId,
                        $description,
                        $pic
                    );
            
                    if (!$controlStmt->execute()) {
                        throw new Exception($controlStmt->error);
                    }
                }
            
                $controlStmt->close();
            }
            
            create_risk_notifications(
                $conn,
                (int)$newId,
                'registered'
            );
            
            // Commit all changes
            if (!$conn->commit()) {
                throw new Exception($conn->error);
            }
            
            $success = true;

            send_risk_email_notifications(
                $conn,
                (int)$newId,
                'registered'
            );

        } catch (Throwable $e) {
            $conn->rollback();
            $errors[] = 'Ralat pangkalan data: ' . htmlspecialchars($e->getMessage());
        }
    }
}
?>

<div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
    <h4 class="mb-0">Daftar Risiko Baharu<?php if ($activePtjName !== ''): ?> – <?php echo htmlspecialchars($activePtjName); ?><?php endif; ?></h4>
    <a href="Project.php" class="btn btn-outline-secondary btn-sm">&larr; Kembali ke Senarai</a>
</div>

<?php if ($success): ?>
    <div class="alert alert-success d-flex justify-content-between align-items-center">
        <span>Risiko berjaya didaftarkan.</span>
        <a href="ProjectDetails.php?id=<?php echo $newId; ?>" class="btn btn-sm btn-success">Lihat Rekod</a>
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

<?php if ($assignedOwner === null): ?>
    <div class="alert alert-warning"><?= htmlspecialchars($assignmentError) ?></div>
<?php endif; ?>

<form method="POST" action="RiskRegister.php" id="riskForm">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">

    <div class="card p-4 mb-3">
        <h6 class="text-muted mb-3">Maklumat Am</h6>
        <div class="row g-3">
<div class="col-md-6">
                <label class="form-label">Tarikh Daftar</label>
                <input type="date" name="registration_date" class="form-control" value="<?php echo htmlspecialchars((string)$form['registration_date']); ?>" required>
            </div>
            <div class="col-md-6">
                <label class="form-label">Status</label>
                <input type="text" class="form-control" value="Perancangan Tindakan" disabled>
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
                    required><?php echo htmlspecialchars($form['peristiwa']); ?></textarea>
        </div>

        <div class="mb-3">
            <label class="form-label">Punca Utama</label>
            <textarea name="root_cause"
                    class="form-control"
                    rows="3"
                    placeholder="Masukkan punca utama risiko"
                    required><?php echo htmlspecialchars($form['root_cause']); ?></textarea>
        </div>

        <div>
            <label class="form-label">Keterangan Impak</label>
            <textarea name="impact_description"
                    class="form-control"
                    rows="3"
                    placeholder="Masukkan keterangan impak risiko"
                    required><?php echo htmlspecialchars($form['impact_description']); ?></textarea>
        </div>
    </div>

    <div class="card p-4 mb-3">
        <h6 class="text-muted mb-3">Penilaian Risiko</h6>
        <p class="text-muted small">Skala 1 (terendah) hingga 5 (tertinggi) bagi setiap kriteria.</p>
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
        <textarea name="existing_controls" class="form-control" rows="3"><?php echo htmlspecialchars($form['existing_controls']); ?></textarea>
    </div>
        </div>
        <div class="col-lg-6">
    <div class="card p-4 h-100">
        <h6 class="text-muted mb-3">Cadangan Kawalan Tambahan</h6>

        <div id="additionalControlsContainer">
            <?php
            $displayControls = !empty($additionalControls)
                ? $additionalControls
                : [
                    [
                        'control_description' => '',
                        'pic' => ''
                    ]
                ];
            ?>

            <?php foreach ($displayControls as $index => $control): ?>
                <div class="additional-control-item border rounded p-3 mb-3">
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

                        <label class="form-label">
                            Cadangan Kawalan
                        </label>

                        <textarea name="control_description[]"
                                class="form-control"
                                rows="3"
                                placeholder="Masukkan cadangan kawalan tambahan"><?php echo htmlspecialchars($control['control_description']); ?></textarea>

                    </div>

                    <div>
                        <label class="form-label">
                            PIC (Person in Charge)
                        </label>

                        <input type="text"
                            name="pic[]"
                            class="form-control"
                            maxlength="255"
                            placeholder="Nama pegawai / unit bertanggungjawab"
                            value="<?php echo htmlspecialchars($control['pic']); ?>">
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
        <a href="Project.php" class="btn btn-outline-secondary">Batal</a>
        <button type="submit" class="btn btn-primary" <?php echo ($assignedOwner === null) ? 'disabled' : ''; ?>>Daftar Risiko</button>
    </div>
</form>

<script>
// Score preview (maximum impact)
function updatePreview() {
    const likelihood = parseInt(document.querySelector('[data-role="likelihood"]').value) || 0;
    const impactFields = ['human_impact', 'reputation_impact', 'financial_impact', 'operational_impact', 'objective_impact'];
    const impacts = impactFields.map(n => parseInt(document.querySelector(`[data-role="${n}"]`).value) || 0);
    const hasAll = impacts.every(v => v >= 1 && v <= 5) && likelihood >= 1 && likelihood <= 5;
    if (!hasAll) {
        ['previewMaxImpact','previewIndex','previewLevel'].forEach(id => document.getElementById(id).textContent = '-');
        document.getElementById('previewLevel').className = 'fs-5 fw-bold';
        return;
    }
    const maxImpact = Math.max(...impacts);
    const idx = likelihood * maxImpact;
    let level = idx >= 13 ? 'EKSTREM' : idx >= 8 ? 'TINGGI' : idx >= 4 ? 'SEDERHANA' : 'RENDAH';
    document.getElementById('previewMaxImpact').textContent = maxImpact;
    document.getElementById('previewIndex').textContent = idx;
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

// Keep a copy of the original control fields
const controlTemplate = controlsContainer
    .querySelector('.additional-control-item')
    .cloneNode(true);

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

    const newControl = controlTemplate.cloneNode(true);

    newControl.querySelector('textarea').value = '';
    newControl.querySelector('input').value = '';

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
</script>

<?php include '../includes/footer.php'; ?>