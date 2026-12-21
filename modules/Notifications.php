<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/notifications.php';

if (!can_access_notifications()) {
    echo '<div class="alert alert-danger">Anda tidak dibenarkan mengakses halaman ini.</div>';

    require __DIR__ . '/../includes/footer.php';
    exit;
}

$uid = (int) $_SESSION['user_id'];
$page = max(1, min(1000000, (int) ($_GET['page'] ?? 1)));
$offset = ($page - 1) * 20;

$stmt = $conn->prepare("
    SELECT
        n.*,
        r.risk_id AS linked_risk_id,
        r.ptj_id,
        r.risk_owner_id,
        r.created_by,
        r.risk_status,
        r.workflow_stage
    FROM notifications n
    LEFT JOIN risk_register r
        ON r.risk_id = n.risk_id
    WHERE n.user_id = ?
    ORDER BY n.notification_id DESC
    LIMIT 21 OFFSET ?
");

$stmt->bind_param('ii', $uid, $offset);
$stmt->execute();

$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$more = count($rows) > 20;
$rows = array_slice($rows, 0, 20);

$token = notification_escape(csrf_token());

?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <h2>Notifikasi</h2>

    <form method="post" action="/modules/NotificationAction.php">
        <input type="hidden" name="csrf_token" value="<?= $token ?>">

        <button class="btn btn-outline-secondary" name="action" value="all">
            Tandakan semua sebagai dibaca
        </button>
    </form>
</div>

<?php if (!$rows): ?>
    <div class="alert alert-info">
        Tiada notifikasi pada halaman ini.
    </div>
<?php endif; ?>

<?php foreach ($rows as $n): ?>
    <div class="card mb-3 <?= $n['is_read'] ? '' : 'border-primary' ?>">
        <div class="card-body">
            <h5>
                <?= notification_escape($n['title']) ?>

                <?php if (!$n['is_read']): ?>
                    <span class="badge bg-primary">Baharu</span>
                <?php endif; ?>
            </h5>

            <p style="white-space:pre-wrap;overflow-wrap:anywhere"><?= notification_escape($n['message']) ?></p>

            <p class="text-muted small">
                <?= notification_escape($n['created_at']) ?>
            </p>

            <form method="post" action="/modules/NotificationAction.php" class="d-flex flex-wrap gap-2">
                <input type="hidden" name="csrf_token" value="<?= $token ?>">
                <input type="hidden" name="notification_id" value="<?= (int) $n['notification_id'] ?>">
                <input type="hidden" name="page" value="<?= $page ?>">

                <?php if (
                    !empty($n['linked_risk_id'])
                    && can_view_risk($n)
                ): ?>
                    <?php
                    $canCorrect =
                        is_program_director()
                        && is_pending_program_correction($n)
                        && can_edit_risk($n);
                    ?>
                
                    <button class="btn btn-primary btn-sm"
                            name="action"
                            value="open">
                        <?= $canCorrect ? 'Baiki Risiko' : 'Lihat Risiko' ?>
                    </button>
                <?php endif; ?>

                <button class="btn btn-outline-secondary btn-sm" name="action" value="<?= $n['is_read'] ? 'unread' : 'read' ?>">
                    <?= $n['is_read'] ? 'Tandakan belum dibaca' : 'Tandakan dibaca' ?>
                </button>
            </form>
        </div>
    </div>
<?php endforeach; ?>

<div class="d-flex gap-2">
    <?php if ($page > 1): ?>
        <a class="btn btn-outline-secondary" href="?page=<?= $page - 1 ?>">Sebelumnya</a>
    <?php endif; ?>

    <?php if ($more): ?>
        <a class="btn btn-outline-secondary" href="?page=<?= $page + 1 ?>">Seterusnya</a>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
