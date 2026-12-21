<?php

require_once __DIR__ . '/../includes/action_session.php';
require_action_session();

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/risk_owner_helpers.php';

if (!is_admin()) {
    http_response_code(403);
    exit('Akses tidak dibenarkan.');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

if (
    !is_string($_POST['csrf_token'] ?? null) ||
    !hash_equals(csrf_token(), $_POST['csrf_token'])
) {
    http_response_code(403);
    exit('Permintaan tidak sah.');
}

$id = filter_var(
    $_POST['user_id'] ?? null,
    FILTER_VALIDATE_INT,
    [
        'options' => ['min_range' => 1],
    ]
);

$status = $_POST['status'] ?? null;

if (!$id || !in_array($status, ['active', 'inactive'], true)) {
    http_response_code(400);
    exit('Permintaan tidak sah.');
}

$actor = (int) $_SESSION['user_id'];

try {
    $conn->begin_transaction();

    // Serialize admin status changes, then recheck the acting account.
    $admins = $conn->query(
        "SELECT user_id, status
         FROM `user`
         WHERE role = 'admin'
           AND deleted_at IS NULL
         ORDER BY user_id
         FOR UPDATE"
    )->fetch_all(MYSQLI_ASSOC);

    $activeAdmins = array_map(
        'intval',
        array_column(
            array_filter(
                $admins,
                fn($a) => $a['status'] === 'active'
            ),
            'user_id'
        )
    );

    if (!in_array($actor, $activeAdmins, true)) {
        throw new DomainException('Akses tidak dibenarkan.');
    }

    $locked = $conn->query('SELECT ptj_id FROM ptj ORDER BY ptj_id FOR UPDATE');
    $locked->free();

    $stmt = $conn->prepare(
        'SELECT role, status, ptj_id, owner_id
         FROM `user`
         WHERE user_id = ?
           AND deleted_at IS NULL
         FOR UPDATE'
    );

    $stmt->bind_param('i', $id);
    $stmt->execute();

    $target = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    if (!$target) {
        throw new DomainException('Pengguna tidak dijumpai.');
    }

    if ($status === 'inactive' && $id === $actor) {
        throw new DomainException(
            'Anda tidak boleh menyahaktifkan akaun sendiri.'
        );
    }

    if (
        $status === 'inactive' &&
        $target['role'] === 'admin' &&
        $target['status'] === 'active' &&
        count($activeAdmins) <= 1
    ) {
        throw new DomainException(
            'Sekurang-kurangnya seorang Admin mesti aktif.'
        );
    }

    if ($status === 'active' && $target['role'] === 'risk_owner') {
        $directPtj = (int)$target['ptj_id'];
        $ownerId = (int)$target['owner_id'];
        if ($directPtj <= 0 || $ownerId <= 0) {
            throw new DomainException('Akaun Pemilik Risiko tidak mempunyai penugasan PTJ yang sah.');
        }

        $stmt = $conn->prepare('SELECT ptj_id, is_primary FROM user_ptj WHERE user_id = ? ORDER BY ptj_id FOR UPDATE');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $assignments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $ptjIds = [$directPtj];
        foreach ($assignments as $assignment) {
            $assignedPtj = (int)$assignment['ptj_id'];
            if ((int)$assignment['is_primary'] !== (int)($assignedPtj === $directPtj)) {
                throw new DomainException('Penugasan PTJ akaun ini tidak konsisten.');
            }
            $ptjIds[] = $assignedPtj;
        }

        foreach (array_unique($ptjIds) as $ptjId) {
            foreach (active_risk_owner_accounts($conn, $ptjId) as $account) {
                if ((int)$account['user_id'] !== $id) {
                    throw new DomainException('Akaun tidak boleh diaktifkan kerana PTJ ini sudah mempunyai Pemilik Risiko aktif.');
                }
            }
            $primary = primary_risk_owner_record($conn, $ptjId);
            if (!$primary || ($ptjId === $directPtj && (int)$primary['owner_id'] !== $ownerId)) {
                throw new DomainException('Akaun tidak boleh diaktifkan kerana rekod Pemilik Risiko utama tidak sepadan.');
            }
        }
    }

    $stmt = $conn->prepare(
        'UPDATE `user`
         SET status = ?
         WHERE user_id = ?
           AND deleted_at IS NULL'
    );

    $stmt->bind_param('si', $status, $id);

    if (!$stmt->execute()) {
        throw new RuntimeException('Update failed');
    }

    $stmt->close();

    if ($status === 'active' && $target['role'] === 'risk_owner') {
        foreach (array_unique($ptjIds) as $ptjId) {
            $current = current_risk_owner($conn, $ptjId);
            if (!$current || (int)$current['user_id'] !== $id) {
                throw new DomainException('Penugasan Pemilik Risiko tidak dapat disahkan.');
            }
        }
    }

    if (!$conn->commit()) {
        throw new RuntimeException('Commit failed');
    }

    $_SESSION['manage_users_flash'] = [
        'ok' => true,
        'message' => $status === 'active'
            ? 'Akaun pengguna berjaya diaktifkan.'
            : 'Akaun pengguna berjaya dinyahaktifkan.',
    ];

} catch (Throwable $e) {
    $conn->rollback();

    if (!$e instanceof DomainException) {
        error_log('User status update failed');
    }

    $_SESSION['manage_users_flash'] = [
        'ok' => false,
        'message' => $e instanceof DomainException
            ? $e->getMessage()
            : 'Status pengguna gagal dikemas kini.',
    ];
}

$params = [];

foreach (['q', 'role', 'status', 'page'] as $key) {
    if (is_string($_POST['return_' . $key] ?? null)) {
        $params[$key] = substr($_POST['return_' . $key], 0, 600);
    }
}

header(
    'Location: /modules/ManageUsers.php?' . http_build_query($params)
);

exit;