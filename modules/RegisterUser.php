<?php
require_once __DIR__ . "/../includes/action_session.php";
require_action_session();

require_once __DIR__ . "/../includes/auth.php";

// Restrict registration to administrators
if (!is_admin()) {
    http_response_code(403);
    exit("Akses tidak dibenarkan.");
}

// Available user roles
$roles = [
    'admin' => 'Admin',
    'risk_owner' => 'Pemilik Risiko',
    'ptj_coordinator' => 'Penyelaras PTJ',
    'project_coordinator' => 'Penyelaras Projek',
    'pengarah_pusat_risiko' => 'Pengarah Pusat Risiko',
    'program_director' => 'Pengarah Program'
];

// Input and output helpers
function reg_escape($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}
function reg_post($key): string
{
    return is_string($_POST[$key] ?? null) ? $_POST[$key] : "";
}
$name = $email = $role = $ptj = $owner = "";
$ownerMode = "new";
$error = "";
$success = $_SESSION["register_user_success"] ?? "";
unset($_SESSION["register_user_success"]);

// Process registration form
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (!hash_equals(csrf_token(), reg_post("csrf_token"))) {
        http_response_code(403);
        exit("Permintaan tidak sah.");
    }
    $name = trim(reg_post("name"));
    $email = trim(reg_post("email"));
    $role = reg_post("role");
    $ownerMode = reg_post("owner_mode");
    $ptj = reg_post("ptj_id");
    $owner = reg_post("owner_id");
    $password = reg_post("password");
    $needsPtj = in_array(
        $role,
        ['risk_owner', 'ptj_coordinator', 'program_director'],
        true
    );
    $ptjId = $needsPtj
        ? filter_var($ptj, FILTER_VALIDATE_INT, [
            "options" => ["min_range" => 1],
        ])
        : null;
    $ownerId =
        $role === "risk_owner" && $ownerMode === "existing"
            ? filter_var($owner, FILTER_VALIDATE_INT, [
                "options" => ["min_range" => 1],
            ])
            : null;
    if (
        $name === "" ||
        mb_strlen($name) > 150 ||
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        strlen($email) > 150 ||
        !isset($roles[$role])
    ) {
        $error = "Sila masukkan nama, emel dan peranan yang sah.";
    } elseif (
        strlen($password) < 8 ||
        strlen($password) > 72 ||
        strpos($password, "\0") !== false
    ) {
        $error = "Kata laluan mesti antara 8 hingga 72 bait.";
    } elseif ($password !== reg_post("confirm_password")) {
        $error = "Pengesahan kata laluan tidak sepadan.";
    } elseif (
        $role === "risk_owner" &&
        !in_array($ownerMode, ["new", "existing"], true)
    ) {
        $error = "Sila pilih jenis pendaftaran yang sah.";
    } elseif ($ptjId === false || $ownerId === false) {
        $error = "Sila pilih PTJ dan Pemilik Risiko yang sah.";
    } else {
        try {
            $conn->begin_transaction();
            $s = $conn->prepare(
                "SELECT user_id FROM user WHERE user_id=? AND role='admin' AND status='active' AND deleted_at IS NULL FOR UPDATE"
            );
            $s->bind_param("i", $_SESSION["user_id"]);
            $s->execute();
            $allowed = $s->get_result()->fetch_assoc();
            $s->close();
            if (!$allowed) {
                throw new DomainException("Akses tidak dibenarkan.");
            }
            if ($needsPtj) {
                $s = $conn->prepare(
                    "SELECT ptj_id FROM ptj WHERE ptj_id=? FOR UPDATE"
                );
                $s->bind_param("i", $ptjId);
                $s->execute();
                $valid = $s->get_result()->fetch_assoc();
                $s->close();
                if (!$valid) {
                    throw new DomainException("PTJ tidak sah.");
                }
            }
            if ($role === "risk_owner" && $ownerMode === "new") {
                $s = $conn->prepare(
                    "SELECT owner_id FROM risk_owner WHERE ptj_id=? AND (owner_name=? OR email=?) LIMIT 1 FOR UPDATE"
                );
                $s->bind_param("iss", $ptjId, $name, $email);
                $s->execute();
                $exists = $s->get_result()->fetch_assoc();
                $s->close();
                if ($exists) {
                    throw new DomainException(
                        "Rekod Pemilik Risiko sudah wujud. Sila pautkan rekod sedia ada atau semak akaun aktif."
                    );
                }
                $s = $conn->prepare(
                    "SELECT owner_id FROM risk_owner WHERE ptj_id=? LIMIT 1 FOR UPDATE"
                );
                $s->bind_param("i", $ptjId);
                $s->execute();
                $hasOwner = $s->get_result()->fetch_assoc();
                $s->close();
                $primary = $hasOwner ? 0 : 1;
                $s = $conn->prepare(
                    "INSERT INTO risk_owner (owner_name,email,ptj_id,is_primary) VALUES (?,?,?,?)"
                );
                $s->bind_param("ssii", $name, $email, $ptjId, $primary);
                if (!$s->execute()) {
                    throw new RuntimeException(
                        "Owner insert failed",
                        $s->errno
                    );
                }
                $ownerId = (int) $conn->insert_id;
                $s->close();
            } elseif ($role === "risk_owner") {
                $s = $conn->prepare(
                    "SELECT owner_id FROM risk_owner WHERE owner_id=? AND ptj_id=? FOR UPDATE"
                );
                $s->bind_param("ii", $ownerId, $ptjId);
                $s->execute();
                $valid = $s->get_result()->fetch_assoc();
                $s->close();
                if (!$valid) {
                    throw new DomainException(
                        "Pemilik Risiko tidak sepadan dengan PTJ."
                    );
                }
                $s = $conn->prepare(
                    "SELECT user_id FROM user WHERE owner_id=? AND role='risk_owner' AND deleted_at IS NULL LIMIT 1"
                );
                $s->bind_param("i", $ownerId);
                $s->execute();
                $exists = $s->get_result()->fetch_assoc();
                $s->close();
                if ($exists) {
                    throw new DomainException(
                        "Pemilik Risiko ini sudah mempunyai akaun."
                    );
                }
            }
            $hash = password_hash($password, PASSWORD_BCRYPT, ["cost" => 12]);
            $s = $conn->prepare(
                "INSERT INTO user (name,display_name,email,password,role,ptj_id,owner_id,status,must_change_password) VALUES (?,?,?,?,?,?,?,'active',1)"
            );
            $s->bind_param(
                "sssssii",
                $name,
                $name,
                $email,
                $hash,
                $role,
                $ptjId,
                $ownerId
            );
            if (!$s->execute()) {
                throw new RuntimeException("Insert failed", $s->errno);
            }
            $s->close();
            if (!$conn->commit()) {
                throw new RuntimeException("Commit failed");
            }
            $_SESSION["register_user_success"] =
                "Pengguna berjaya didaftarkan.";
            header("Location: /modules/ManageUsers.php");
            exit();
        } catch (Throwable $e) {
            $conn->rollback();
            $error =
                $e instanceof DomainException
                    ? $e->getMessage()
                    : ((int) $e->getCode() === 1062
                        ? "Emel ini telah didaftarkan."
                        : "Pendaftaran gagal. Sila cuba lagi.");
            if (!($e instanceof DomainException)) {
                error_log("RegisterUser: " . $e->getMessage());
            }
        }
    }
}
// Load PTJ and eligible risk owner records
$ptjs = $conn
    ->query("SELECT ptj_id,ptj_name FROM ptj ORDER BY ptj_name")
    ->fetch_all(MYSQLI_ASSOC);
$owners = $conn
    ->query(
        "SELECT owner_id,owner_name,ptj_id FROM risk_owner r WHERE NOT EXISTS (SELECT 1 FROM user u WHERE u.owner_id=r.owner_id AND u.role='risk_owner' AND u.deleted_at IS NULL) ORDER BY owner_name"
    )
    ->fetch_all(MYSQLI_ASSOC);

require __DIR__ . "/../includes/header.php";
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h4 class="mb-0">Daftar Pengguna</h4>
    <a class="btn btn-outline-secondary" href="/modules/ManageUsers.php">Kembali</a>
</div>
<div class="card shadow-sm">
    <div class="card-body">
        <p class="text-muted">Daftar pengguna baharu ke dalam sistem e-RMS.</p>
        <?php if ($error): ?>
            <div class="alert alert-danger">
                <?= reg_escape($error) ?>
            </div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="alert alert-success">
                <?= reg_escape($success) ?>
            </div>
        <?php endif; ?>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= reg_escape(csrf_token()) ?>">
            <div class="mb-3">
                <label for="name" class="form-label">Nama Penuh *</label>
                <input class="form-control" id="name" name="name" required maxlength="150" value="<?= reg_escape($name) ?>">
            </div>
            <div class="mb-3">
                <label for="email" class="form-label">Emel *</label>
                <input class="form-control" type="email" id="email" name="email" required maxlength="150" value="<?= reg_escape($email) ?>">
            </div>
            <div class="mb-3">
                <label for="role" class="form-label">Peranan *</label>
                <select class="form-select" id="role" name="role" required>
                    <option value="">Pilih Peranan</option>
                    <?php foreach ($roles as $k => $v): ?>
                        <option value="<?= reg_escape($k) ?>" <?= $role === $k ? "selected" : "" ?>>
                            <?= reg_escape($v) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mb-3" id="ptjGroup">
                <label for="ptj_id" class="form-label">PTJ *</label>
                <select class="form-select" id="ptj_id" name="ptj_id">
                    <option value="">Pilih PTJ</option>
                    <?php foreach ($ptjs as $p): ?>
                        <option value="<?= reg_escape($p["ptj_id"]) ?>" <?= $ptj === (string) $p["ptj_id"] ? "selected" : "" ?>>
                            <?= reg_escape($p["ptj_name"]) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mb-3" id="ownerModeGroup">
                <label for="owner_mode" class="form-label">Jenis Pendaftaran Pemilik Risiko *</label>
                <select class="form-select" id="owner_mode" name="owner_mode">
                    <option value="new" <?= $ownerMode === "new" ? "selected" : "" ?>>Daftar Pemilik Risiko Baharu</option>
                    <option value="existing" <?= $ownerMode === "existing" ? "selected" : "" ?>>Pautkan Pemilik Risiko Sedia Ada</option>
                </select>
                <div class="form-text" id="newOwnerHint">Rekod baharu akan diwujudkan secara automatik berdasarkan nama, emel dan PTJ.</div>
            </div>
            <div class="mb-3" id="ownerGroup">
                <label for="owner_id" class="form-label">Pemilik Risiko Sedia Ada *</label>
                <select class="form-select" id="owner_id" name="owner_id">
                    <option value="">Pilih Pemilik Risiko</option>
                    <?php foreach ($owners as $o): ?>
                        <option data-ptj="<?= reg_escape($o["ptj_id"]) ?>" value="<?= reg_escape($o["owner_id"]) ?>" <?= $owner === (string) $o["owner_id"] ? "selected" : "" ?>>
                            <?= reg_escape($o["owner_name"]) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text">Hanya rekod Pemilik Risiko sedia ada tanpa akaun aktif dipaparkan.</div>
            </div>
            <div class="mb-3">
                <label for="password" class="form-label">Kata Laluan Sementara *</label>
                <input class="form-control" type="password" id="password" name="password" required minlength="8" maxlength="72" autocomplete="new-password">
                <div class="form-text">Sekurang-kurangnya 8 aksara. Pengguna perlu menukar kata laluan semasa log masuk pertama.</div>
            </div>
            <div class="mb-3">
                <label for="confirm_password" class="form-label">Sahkan Kata Laluan *</label>
                <input class="form-control" type="password" id="confirm_password" name="confirm_password" required minlength="8" maxlength="72" autocomplete="new-password">
            </div>
            <div class="d-flex justify-content-end gap-2">
                <a class="btn btn-outline-secondary" href="/dashboard.php">Batal</a>
                <button class="btn btn-primary" type="submit">
                    <i class="bi bi-person-plus">
                    </i>
                    Daftar Pengguna
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    const role = document.getElementById('role'),
        ptj = document.getElementById('ptj_id'),
        owner = document.getElementById('owner_id');
    const mode = document.getElementById('owner_mode');

    function syncRegistration() {
        const needsPtj = [
            'risk_owner',
            'ptj_coordinator',
            'program_director'
        ].includes(role.value);

        const isOwner = role.value === 'risk_owner';
        const needsOwner = isOwner && mode.value === 'existing';

        document.getElementById('ownerModeGroup').hidden = !isOwner;
        mode.disabled = !isOwner;
        mode.required = isOwner;

        document.getElementById('newOwnerHint').hidden =
            mode.value !== 'new';

        document.getElementById('ptjGroup').hidden = !needsPtj;
        ptj.disabled = !needsPtj;
        ptj.required = needsPtj;

        document.getElementById('ownerGroup').hidden = !needsOwner;
        owner.disabled = !needsOwner;
        owner.required = needsOwner;

        for (const option of owner.options) {
            if (!option.value) continue;

            option.hidden = option.disabled =
                option.dataset.ptj !== ptj.value;
        }

        if (owner.selectedOptions[0]?.disabled) {
            owner.value = '';
        }
    }

    role.addEventListener('change', syncRegistration);
    ptj.addEventListener('change', syncRegistration);
    mode.addEventListener('change', syncRegistration);
    syncRegistration();
</script>

<?php require __DIR__ . "/../includes/footer.php"; ?>
