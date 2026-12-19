<?php

require_once __DIR__ . '/../includes/action_session.php';
require_action_session();
require_once __DIR__ . '/../includes/auth.php';

if (!is_admin()) {
    http_response_code(403);
    exit('Akses tidak dibenarkan.');
}

function mu_e($v): string
{
    return htmlspecialchars(
        (string) $v,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function mu_get($key): string
{
    return is_string($_GET[$key] ?? null) ? $_GET[$key] : '';
}

$roles = [
    'admin' => 'Admin',
    'risk_owner' => 'Pemilik Risiko',
    'ptj_coordinator' => 'Penyelaras PTJ',
    'project_coordinator' => 'Penyelaras Projek',
    'pengarah_pusat_risiko' => 'Pengarah Pusat Risiko',
    'program_director' => 'Pengarah Program'
];

$q = mb_substr(trim(mu_get('q')), 0, 150);
$role = mu_get('role');
$status = mu_get('status');

if (!isset($roles[$role])) {
    $role = '';
}

if (!in_array($status, ['active', 'inactive'], true)) {
    $status = '';
}

$page = max(1, (int) mu_get('page'));
$limit = 20;

$counts = $conn->query(
    "SELECT COUNT(*) total, COALESCE(SUM(status='active'),0) active_count
     FROM `user`
     WHERE deleted_at IS NULL"
)->fetch_assoc();

$where = "deleted_at IS NULL
    AND (?='' OR name LIKE ? OR email LIKE ?)
    AND (?='' OR role=?)
    AND (
        ?=''
        OR (?='active' AND status='active')
        OR (?='inactive' AND (status IS NULL OR status<>'active'))
    )";

$like = '%' . $q . '%';

$stmt = $conn->prepare(
    "SELECT COUNT(*) n FROM `user` WHERE $where"
);

$stmt->bind_param(
    'ssssssss',
    $q,
    $like,
    $like,
    $role,
    $role,
    $status,
    $status,
    $status
);

$stmt->execute();

$total = (int) $stmt->get_result()->fetch_assoc()['n'];

$stmt->close();

$pages = max(1, (int) ceil($total / $limit));
$page = min($page, $pages);
$offset = ($page - 1) * $limit;

$stmt = $conn->prepare(
    "SELECT user_id, name, email, role, status
     FROM `user`
     WHERE $where
     ORDER BY name, user_id
     LIMIT ? OFFSET ?"
);

$stmt->bind_param(
    'ssssssssii',
    $q,
    $like,
    $like,
    $role,
    $role,
    $status,
    $status,
    $status,
    $limit,
    $offset
);

$stmt->execute();

$users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$stmt->close();

$params = [
    'q'      => $q,
    'role'   => $role,
    'status' => $status,
];

$flash = $_SESSION['manage_users_flash'] ?? null;
unset($_SESSION['manage_users_flash']);

$registered = $_SESSION['register_user_success'] ?? '';
unset($_SESSION['register_user_success']);

require __DIR__ . '/../includes/header.php';

?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <h4 class="mb-0">Pengurusan Pengguna</h4>

    <a class="btn btn-primary" href="/modules/RegisterUser.php">
        <i class="bi bi-person-plus"></i> Daftar Pengguna Baharu
    </a>
</div>

<p class="text-muted">
    Urus maklumat dan status akaun pengguna sistem e-RMS.
</p>

<?php if ($registered): ?>
    <div class="alert alert-success">
        <?= mu_e($registered) ?>
    </div>
<?php endif; ?>

<?php if ($flash): ?>
    <div
        class="alert alert-<?= $flash['ok'] ? 'success' : 'danger' ?>"
        role="alert"
    >
        <?= mu_e($flash['message']) ?>
    </div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <?php foreach ([
        'Jumlah Pengguna' => (int) $counts['total'],
        'Aktif'           => (int) $counts['active_count'],
        'Pasif'           => (int) $counts['total'] - (int) $counts['active_count'],
    ] as $label => $number): ?>

        <div class="col-12 col-sm-4">
            <div class="card shadow-sm">
                <div class="card-body">
                    <div class="text-muted">
                        <?= mu_e($label) ?>
                    </div>

                    <div class="fs-3 fw-bold <?= $label === 'Aktif' ? 'text-success' : '' ?>">
                        <?= $number ?>
                    </div>
                </div>
            </div>
        </div>

    <?php endforeach; ?>
</div>

<div class="card shadow-sm">
    <div class="card-body">

        <form method="get" class="row g-2 mb-3" id="userFilters">

            <div class="col-12 col-lg-6">
                <input
                    class="form-control"
                    name="q"
                    value="<?= mu_e($q) ?>"
                    placeholder="Cari nama atau email..."
                    aria-label="Cari nama atau email"
                >
            </div>

            <div class="col-6 col-lg-3">
                <select
                    class="form-select"
                    name="role"
                    aria-label="Peranan"
                >
                    <option value="">Semua Peranan</option>

                    <?php foreach ($roles as $key => $label): ?>
                        <option
                            value="<?= mu_e($key) ?>"
                            <?= $role === $key ? 'selected' : '' ?>
                        >
                            <?= mu_e($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-6 col-lg-3">
                <select
                    class="form-select"
                    name="status"
                    aria-label="Status"
                >
                    <option value="">Semua Status</option>

                    <option
                        value="active"
                        <?= $status === 'active' ? 'selected' : '' ?>
                    >
                        Aktif
                    </option>

                    <option
                        value="inactive"
                        <?= $status === 'inactive' ? 'selected' : '' ?>
                    >
                        Pasif
                    </option>
                </select>
            </div>

            <button type="submit" class="visually-hidden">
                Cari
            </button>

        </form>

        <div class="table-responsive">
            <table class="table table-hover align-middle">

                <thead>
                    <tr>
                        <th>Nama</th>
                        <th>Email</th>
                        <th>Peranan</th>
                        <th>Status</th>
                    </tr>
                </thead>

                <tbody>
                    <?php foreach ($users as $u): ?>

                        <?php
                        $active = $u['status'] === 'active';

                        $self = (int) $u['user_id']
                            === (int) $_SESSION['user_id'];
                        ?>

                        <tr>
                            <td>
                                <?= mu_e($u['name']) ?>
                            </td>

                            <td>
                                <?= mu_e($u['email']) ?>
                            </td>

                            <td>
                                <?= mu_e($roles[$u['role']] ?? $u['role']) ?>
                            </td>

                            <td>
                                <form method="post" action="/modules/UserStatusAction.php" class="status-form"
                                    data-warning="<?= mu_e(
                                        $active && in_array($u['role'],[
                                            'risk_owner',
                                            'ptj_coordinator',
                                            'project_coordinator',
                                            'pengarah_pusat_risiko',
                                            'program_director'
                                        ],true)
                                            ? ' Tindakan ini mungkin menjejaskan pendaftaran atau kelulusan risiko.'
                                            : ''
                                    ) ?>"
                                >
                                    <input type="hidden" name="csrf_token" value="<?= mu_e(csrf_token()) ?>">
                                    <input type="hidden" name="user_id" value="<?= (int) $u['user_id'] ?>">
                                    <input type="hidden" name="status" value="<?= $active ? 'inactive' : 'active' ?>" >

                                    <?php foreach ($params + ['page' => $page] as $k => $v): ?>
                                        <input type="hidden" name="return_<?= mu_e($k) ?>" value="<?= mu_e($v) ?>">
                                    <?php endforeach; ?>

                                    <div class="form-check form-switch d-flex align-items-center gap-2 m-0">
                                        <input 
                                            class="form-check-input mt-0"
                                            style="<?= $active ? 'background-color:#198754;border-color:#198754;' : '' ?>"
                                            type="checkbox"
                                            role="switch"
                                            id="status-<?= (int) $u['user_id'] ?>"
                                            <?= $active ? 'checked' : '' ?>
                                            <?= $self ? 'disabled' : '' ?>
                                            aria-label="Status <?= mu_e($u['name']) ?>"
                                        >

                                        <label class="form-check-label" for="status-<?= (int) $u['user_id'] ?>" >
                                            <?= $active ? 'Aktif' : 'Pasif' ?>
                                        </label>
                                    </div>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$users): ?>
                        <tr>
                            <td colspan="4" class="text-center text-muted">
                                Tiada pengguna dijumpai.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
            <small class="text-muted">
                Menunjukkan
                <?= $total ? $offset + 1 : 0 ?>–<?= min($offset + $limit, $total) ?>
                daripada <?= $total ?> pengguna
            </small>
            <nav aria-label="Halaman pengguna">
                <ul class="pagination pagination-sm mb-0">
                    <?php
                    $pageNumbers = $pages <= 7
                        ? range(1, $pages)
                        : array_unique(
                            array_merge(
                                [1],
                                range(
                                    max(1, $page - 2),
                                    min($pages, $page + 2)
                                ),
                                [$pages]
                            )
                        );
                    $previous = 0;
                    foreach ($pageNumbers as $n):
                        if ($previous && $n > $previous + 1):
                    ?>

                            <li class="page-item disabled">
                                <span class="page-link" aria-label="Halaman lain">
                                    &hellip;
                                </span>
                            </li>
                        <?php endif; ?>
                        <li class="page-item <?= $n === $page ? 'active' : '' ?>">
                            <a
                                class="page-link"
                                <?= $n === $page ? 'aria-current="page"' : '' ?>
                                href="?<?= mu_e(http_build_query($params + ['page' => $n])) ?>"
                            >
                                <?= $n ?>
                            </a>
                        </li>
                        <?php
                        $previous = $n;
                    endforeach;
                    ?>
                </ul>
            </nav>
        </div>
    </div>
</div>

<script>
    const filters = document.getElementById('userFilters');

    filters.querySelectorAll('select').forEach(el => {
        el.addEventListener('change', () => {
            filters.requestSubmit();
        });
    });

    let timer;

    filters.elements.q.addEventListener('input', () => {
        clearTimeout(timer);

        timer = setTimeout(() => {
            filters.requestSubmit();
        }, 600);
    });

    document.querySelectorAll('.status-form').forEach(form => {
        const toggle = form.querySelector('[role=switch]');

        toggle.addEventListener('change', () => {
            const activating = toggle.checked;
            const message = activating
                ? 'Adakah anda pasti ingin mengaktifkan akaun pengguna ini?'
                : 'Adakah anda pasti ingin menyahaktifkan akaun pengguna ini? Pengguna tidak dapat log masuk.'
                    + form.dataset.warning;

            if (!confirm(message)) {
                toggle.checked = !activating;
                return;
            }

            toggle.disabled = true;
            form.submit();
        });
    });
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>