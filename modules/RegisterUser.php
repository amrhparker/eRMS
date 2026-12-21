<?php
require_once __DIR__ . "/../includes/action_session.php";
require_action_session();

require_once __DIR__ . "/../includes/auth.php";
require_once __DIR__ . "/../includes/risk_owner_helpers.php";

// Replacement remains disabled until confirmation and access safeguards are integrated.
const RISK_OWNER_REPLACEMENT_ENABLED = true;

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
$name = $email = $role = $ptj = "";
$error = "";
$popup = null;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$success = $_SESSION["register_user_success"] ?? "";
unset($_SESSION["register_user_success"]);

// Process registration form
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (!hash_equals(csrf_token(), reg_post("csrf_token"))) {
        http_response_code(403);
        exit("Permintaan tidak sah.");
    }
    $decision = reg_post('replacement_decision');
    $pending = $_SESSION['risk_owner_replacement'] ?? null;
    unset($_SESSION['risk_owner_replacement']);
    $confirmed = $decision === 'confirm';
    if ($decision === 'cancel') {
        header('Location: /modules/RegisterUser.php');
        exit;
    }
    if ($confirmed) {
        if (!$pending || !hash_equals($pending['token'], reg_post('replacement_token')) ||
            $pending['expires'] < time() || $pending['actor'] !== (int)$_SESSION['user_id']) {
            http_response_code(409);
            exit('Pengesahan telah tamat atau tidak sah. Sila daftar semula.');
        }
        if (!RISK_OWNER_REPLACEMENT_ENABLED) {
            http_response_code(403);
            exit('Penggantian belum diaktifkan.');
        }
        foreach ($pending['form'] as $key => $value) $_POST[$key] = $value;
    }
    $name = trim(reg_post("name"));
    $email = trim(reg_post("email"));
    $role = reg_post("role");
    $ptj = reg_post("ptj_id");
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
    $ownerId = null;
    if (
        $name === "" ||
        mb_strlen($name) > 150 ||
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        strlen($email) > 150 ||
        !isset($roles[$role])
    ) {
        $error = "Sila masukkan nama, emel dan peranan yang sah.";
    } elseif (
        !$confirmed && (strlen($password) < 8 ||
        strlen($password) > 72 ||
        strpos($password, "\0") !== false)
    ) {
        $error = "Kata laluan mesti antara 8 hingga 72 bait.";
    } elseif (!$confirmed && $password !== reg_post("confirm_password")) {
        $error = "Pengesahan kata laluan tidak sepadan.";
    } elseif ($ptjId === false) {
        $error = "Sila pilih PTJ yang sah.";
    } else {
        try {
            $conn->begin_transaction();
            $admins = $conn->query("SELECT user_id, status FROM user WHERE role='admin' AND deleted_at IS NULL ORDER BY user_id FOR UPDATE");
            $allowed = false;
            while ($admin = $admins->fetch_assoc()) {
                if ((int)$admin['user_id'] === (int)$_SESSION['user_id'] && $admin['status'] === 'active') {
                    $allowed = true;
                }
            }
            $admins->free();
            if (!$allowed) {
                throw new DomainException("Akses tidak dibenarkan.");
            }
            if ($needsPtj) {
                if ($role === 'risk_owner') {
                    // Lock all PTJs in order because the outgoing account may span multiple PTJs.
                    $locked = $conn->query("SELECT ptj_id FROM ptj ORDER BY ptj_id FOR UPDATE");
                    $ids = array_map('intval', array_column($locked->fetch_all(MYSQLI_ASSOC), 'ptj_id'));
                    $locked->free();
                    if (!in_array($ptjId, $ids, true)) {
                        throw new DomainException('PTJ tidak sah.');
                    }
                } else {
                    lock_risk_owner_ptjs($conn, [$ptjId]);
                }
            }
            if ($role === 'risk_owner') {
                $plan = replacement_plan($conn, $ptjId);
                if ($confirmed && (!$plan || $plan !== $pending['plan'])) {
                    throw new DomainException('Penugasan telah berubah. Sila daftar semula.');
                }
                if ($plan && !$confirmed) {
                    $s = $conn->prepare('SELECT user_id FROM user WHERE email=? LIMIT 1');
                    $s->bind_param('s', $email);
                    $s->execute();
                    $duplicate = $s->get_result()->num_rows > 0;
                    $s->close();
                    if ($duplicate) throw new DomainException('Emel ini telah didaftarkan.');
                    $popup = ['token'=>bin2hex(random_bytes(32)), 'expires'=>time()+300,
                        'actor'=>(int)$_SESSION['user_id'], 'plan'=>$plan,
                        'form'=>['name'=>$name,'email'=>$email,'role'=>$role,'ptj_id'=>$ptj],
                        'hash'=>password_hash($password, PASSWORD_BCRYPT, ['cost'=>12])];
                    $conn->rollback();
                    $_SESSION['risk_owner_replacement'] = $popup;
                    throw new DomainException('');
                }
                if ($plan && $confirmed) {
                    apply_replacement_plan($conn, $plan);
                }
            }
            if ($role === "risk_owner") {
                $s = $conn->prepare(
                    "SELECT owner_id FROM risk_owner WHERE ptj_id=? AND (owner_name=? OR email=?) LIMIT 1 FOR UPDATE"
                );
                $s->bind_param("iss", $ptjId, $name, $email);
                $s->execute();
                $exists = $s->get_result()->fetch_assoc();
                $s->close();
                if ($exists) {
                    throw new DomainException(
                        "Rekod Pemilik Risiko sudah wujud. Sila hubungi pentadbir untuk menyemak rekod sedia ada."
                    );
                }
                $primary = 0;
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
            }
            if ($role === 'risk_owner') {
                $s = $conn->prepare("UPDATE risk_owner SET is_primary=0 WHERE ptj_id=? AND is_primary=1 AND owner_id<>?");
                $s->bind_param('ii', $ptjId, $ownerId);
                $s->execute();
                $s->close();
                $s = $conn->prepare("UPDATE risk_owner SET is_primary=1 WHERE ptj_id=? AND owner_id=?");
                $s->bind_param('ii', $ptjId, $ownerId);
                $s->execute();
                $s->close();
            }
            $hash = $confirmed ? $pending['hash'] : password_hash($password, PASSWORD_BCRYPT, ["cost" => 12]);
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
            $newUserId = (int)$conn->insert_id;
            $s->close();
            if ($role === 'risk_owner') {
                $current = current_risk_owner($conn, $ptjId);
                if (!$current || (int)$current['user_id'] !== $newUserId || (int)$current['owner_id'] !== $ownerId) {
                    throw new RuntimeException('Risk Owner assignment verification failed');
                }
            }
            if (!$conn->commit()) {
                throw new RuntimeException("Commit failed");
            }
            $_SESSION["register_user_success"] =
                $confirmed ? "Pemilik Risiko berjaya digantikan." : "Pengguna berjaya didaftarkan.";
            header("Location: /modules/ManageUsers.php");
            exit();
        } catch (Throwable $e) {
            if (!$popup) $conn->rollback();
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
// Load PTJ records
$ptjs = $conn
    ->query("SELECT ptj_id,ptj_name FROM ptj ORDER BY ptj_name")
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

<?php if ($popup): ?>
<dialog id="replacementDialog" class="border rounded shadow p-4" style="max-width: min(540px, 94vw)">
    <h5>Pengesahan Penggantian Pemilik Risiko</h5>
    <p>PTJ yang dipilih sudah mempunyai Pemilik Risiko aktif.</p>
    <p><strong>Pemilik Risiko Sedia Ada:</strong> <?= reg_escape($popup['plan']['name']) ?><br>
    <strong>PTJ:</strong> <?= reg_escape(array_column($ptjs, 'ptj_name', 'ptj_id')[$popup['plan']['target']] ?? '') ?></p>
    <?php if (!$popup['plan']['remaining']): ?>
        <p>Akaun Pemilik Risiko sedia ada akan dinyahaktifkan.</p>
    <?php else: ?>
        <p>Hanya penugasan PTJ ini akan dibuang. Akaun sedia ada kekal aktif bagi PTJ lain.</p>
        <?php if ($popup['plan']['direct'] === $popup['plan']['target']): ?>
            <p>PTJ utama baharu: <?= reg_escape(array_column($ptjs, 'ptj_name', 'ptj_id')[$popup['plan']['next']] ?? '') ?></p>
        <?php endif; ?>
    <?php endif; ?>
    <p>Rekod risiko dan sejarah pemilikan risiko sedia ada akan dikekalkan.</p>
    <?php if (!RISK_OWNER_REPLACEMENT_ENABLED): ?>
        <p class="text-muted">Mod ujian paparan: penggantian belum diaktifkan.</p>
    <?php endif; ?>
    <form method="post" class="d-flex justify-content-end gap-2">
        <input type="hidden" name="csrf_token" value="<?= reg_escape(csrf_token()) ?>">
        <input type="hidden" name="replacement_token" value="<?= reg_escape($popup['token']) ?>">
        <button class="btn btn-outline-secondary" name="replacement_decision" value="cancel">Batal</button>
        <button class="btn btn-primary" name="replacement_decision" value="confirm" <?= RISK_OWNER_REPLACEMENT_ENABLED ? '' : 'disabled' ?>><?= $popup['plan']['remaining'] ? 'Buang Penugasan dan Teruskan' : 'Nyahaktifkan dan Teruskan' ?></button>
    </form>
</dialog>
<?php endif; ?>
<script>
    const replacementDialog = document.getElementById('replacementDialog');
    if (replacementDialog) {
        replacementDialog.addEventListener('cancel', event => {
            event.preventDefault();
            replacementDialog.querySelector('[value="cancel"]').click();
        });
        replacementDialog.showModal();
    }

    const role = document.getElementById('role'),
        ptj = document.getElementById('ptj_id');

    function syncRegistration() {
        const needsPtj = [
            'risk_owner',
            'ptj_coordinator',
            'program_director'
        ].includes(role.value);

        document.getElementById('ptjGroup').hidden = !needsPtj;
        ptj.disabled = !needsPtj;
        ptj.required = needsPtj;
    }

    role.addEventListener('change', syncRegistration);
    syncRegistration();
</script>

<?php require __DIR__ . "/../includes/footer.php"; ?>
