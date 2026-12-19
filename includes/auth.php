<?php
// Check if current user is an Admin.
function is_admin(): bool
{
    return (($_SESSION['role'] ?? '') === 'admin');
}

// Check if current user is a PTJ Coordinator.
function is_ptj_coordinator(): bool
{
    return (($_SESSION['role'] ?? '') === 'ptj_coordinator');
}

// Check if current user is a Risk Owner.
function is_risk_owner(): bool
{
    return (($_SESSION['role'] ?? '') === 'risk_owner');
}

// Check if current user is a Project Coordinator.
function is_project_coordinator(): bool
{
    return (($_SESSION['role'] ?? '') === 'project_coordinator');
}

// Check if current user is Pengarah Pusat Risiko.
function is_pengarah_pusat_risiko(): bool
{
    return (($_SESSION['role'] ?? '') === 'pengarah_pusat_risiko');
}

// Check if current user is a Program Director.
function is_program_director(): bool
{
    return (($_SESSION['role'] ?? '') === 'program_director');
}

// Check whether the current Program Director registered the risk.
function is_own_registered_risk(array $row): bool
{
    $userId = (int)($_SESSION['user_id'] ?? 0);

    return is_program_director()
        && $userId > 0
        && $userId === (int)($row['created_by'] ?? 0)
        && user_in_ptj((int)($row['ptj_id'] ?? 0));
}

// Risk page access is separate from permission to approve a risk.
function can_access_risk_pages(): bool
{
    return is_admin()  || is_ptj_coordinator() || is_risk_owner()
        || is_project_coordinator() || is_pengarah_pusat_risiko()
        || is_program_director();
}

function can_review_risks(): bool
{
    return is_ptj_coordinator() || is_risk_owner()
        || is_project_coordinator() || is_pengarah_pusat_risiko();
}

function assigned_ptj_ids(): array
{
    static $cache = [];

    $userId = (int)($_SESSION['user_id'] ?? 0);
    $primaryPtj = (int)($_SESSION['ptj_id'] ?? 0);

    if ($userId <= 0) {
        return [];
    }

    $ids = $primaryPtj > 0 ? [$primaryPtj] : [];

    // Program Directors are restricted to one PTJ.
    if (is_program_director()) {
        return $ids;
    }

    if (isset($cache[$userId])) {
        return $cache[$userId];
    }

    global $conn;

    $stmt = $conn->prepare("
        SELECT ptj_id
        FROM user_ptj
        WHERE user_id = ?
    ");

    $stmt->bind_param('i', $userId);
    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $id = (int)$row['ptj_id'];

        if ($id > 0) {
            $ids[] = $id;
        }
    }

    $stmt->close();

    $cache[$userId] = array_values(array_unique($ids));

    return $cache[$userId];
}

function user_in_ptj(int $ptjId): bool
{
    return is_admin()
        || (
            $ptjId > 0
            && in_array($ptjId, assigned_ptj_ids(), true)
        );
}

function is_assigned_risk_owner(array $row): bool
{
    if (!is_risk_owner()) {
        return false;
    }

    $ptjId = (int)($row['ptj_id'] ?? 0);
    $riskOwnerId = (int)($row['risk_owner_id'] ?? 0);
    $accountOwnerId = (int)($_SESSION['owner_id'] ?? 0);

    if ($riskOwnerId <= 0 || !user_in_ptj($ptjId)) {
        return false;
    }

    // Direct Risk Owner assignment.
    if (
        $accountOwnerId > 0
        && $accountOwnerId === $riskOwnerId
    ) {
        return true;
    }

    // Secondary PTJ assignment.
    $userId = (int)($_SESSION['user_id'] ?? 0);

    global $conn;

    $stmt = $conn->prepare("
        SELECT 1
        FROM user_ptj up
        JOIN risk_owner ro
            ON ro.ptj_id = up.ptj_id
        WHERE up.user_id = ?
          AND up.ptj_id = ?
          AND ro.owner_id = ?
          AND ro.is_primary = 1
        LIMIT 1
    ");

    $stmt->bind_param(
        'iii',
        $userId,
        $ptjId,
        $riskOwnerId
    );

    $stmt->execute();

    $allowed = $stmt->get_result()->num_rows === 1;

    $stmt->close();

    return $allowed;
}

function is_pending_owner_status(?string $status): bool
{
    return $status === 'Perancangan Tindakan';
}

function is_terminal_status(?string $status): bool
{
    return in_array($status, ['Disahkan', 'Ditolak'], true);
}

function can_view_risk(array $row): bool
{
    if (is_admin()
        || is_project_coordinator()
        || is_pengarah_pusat_risiko()) {
        return true;
    }

    if (is_program_director()) {
        return is_own_registered_risk($row);
    }

    return (is_ptj_coordinator() || is_risk_owner())
        && user_in_ptj((int)($row['ptj_id'] ?? 0));
}

function risk_visibility_sql(string $alias = ''): string
{
    if (
        $alias !== ''
        && !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $alias)
    ) {
        throw new InvalidArgumentException(
            'Invalid SQL table alias.'
        );
    }

    $prefix = $alias !== '' ? $alias . '.' : '';

    if (
        is_admin()
        || is_project_coordinator()
        || is_pengarah_pusat_risiko()
    ) {
        return '1 = 1';
    }

    if (is_program_director()) {
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $ptjId = (int)($_SESSION['ptj_id'] ?? 0);
        if ($userId <= 0 || $ptjId <= 0) {
            return '1 = 0';
        }
        return "(
            {$prefix}created_by = {$userId}
            AND {$prefix}ptj_id = {$ptjId}
        )";
    }

    if (is_ptj_coordinator() || is_risk_owner()) {
        $ids = assigned_ptj_ids();
        if (empty($ids)) {
            return '1 = 0';
        }
        $ptjList = implode(',', array_map('intval', $ids));
        return "{$prefix}ptj_id IN ({$ptjList})";
    }
    return '1 = 0';
}

function can_edit_risk(array $row): bool
{
    $status = $row['risk_status'] ?? '';
    if (!is_pending_owner_status($status) && $status !== 'Baiki Semula') {
        return false;
    }
    if (is_admin()) {
        return true;
    }
    if (is_ptj_coordinator()) {
        return user_in_ptj((int)($row['ptj_id'] ?? 0));
    }
    return is_pending_owner_status($status) && is_assigned_risk_owner($row);
}

function can_create_risk(): bool
{
    return is_program_director()
        && (int)($_SESSION['ptj_id'] ?? 0) > 0;
}

function can_transition_to(array $row, string $newStatus): bool
{
    $current = $row['risk_status'] ?? '';
    if (is_terminal_status($current)) {
        return false;
    }
    if (is_assigned_risk_owner($row) && is_pending_owner_status($current)) {
        return in_array($newStatus, ['Diterima', 'Baiki Semula', 'Ditolak'], true);
    }
    if (is_ptj_coordinator() && user_in_ptj((int)($row['ptj_id'] ?? 0))) {
        return $current === 'Baiki Semula' && $newStatus === 'Perancangan Tindakan';
    }
    if (is_project_coordinator()) {
        return $current === 'Diterima' && $newStatus === 'Menunggu Pengesahan Pengarah';
    }
    if (is_pengarah_pusat_risiko()) {
        return $current === 'Menunggu Pengesahan Pengarah' && $newStatus === 'Disahkan';
    }
    return false;
}

function transition_requires_remark(string $newStatus): bool
{
    return in_array($newStatus, ['Baiki Semula', 'Ditolak', 'Menunggu Pengesahan Pengarah'], true);
}

function transition_label(string $newStatus): string
{
    return [
        'Diterima' => 'Terima',
        'Baiki Semula' => 'Minta Baiki Semula',
        'Ditolak' => 'Tolak',
        'Perancangan Tindakan' => 'Hantar Semula',
        'Menunggu Pengesahan Pengarah' => 'Hantar kepada Pengarah',
        'Disahkan' => 'Sahkan',
    ][$newStatus] ?? $newStatus;
}

function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function risk_level_badge(?string $level): string {
    return [
        'RENDAH'    => 'rendah',
        'SEDERHANA' => 'sederhana',
        'TINGGI'    => 'tinggi',
        'EKSTREM'   => 'ekstrem',
    ][strtoupper(trim((string)$level))] ?? 'unknown';
}

// Preserve administrative deletion of pending risks only.
function can_delete_risk(array $row): bool
{
    return is_pending_owner_status($row['risk_status'] ?? null)
        && (is_admin() || (is_ptj_coordinator() && user_in_ptj((int)($row['ptj_id'] ?? 0))));
}

function status_badge(string $status): string
{
    return [
        'Menunggu Tindakan PTJ' => 'warning',
        'Menunggu Tindakan Pemilik Risiko' => 'warning',
        'Perancangan Tindakan' => 'warning',
        'Diterima' => 'info',
        'Menunggu Pengesahan Pengarah' => 'primary',
        'Disahkan' => 'success',
        'Baiki Semula' => 'info',
        'Ditolak' => 'danger',
        'Batal' => 'secondary',
    ][$status] ?? 'secondary';
}
