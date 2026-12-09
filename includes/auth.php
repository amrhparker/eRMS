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

// Risk page access is separate from permission to approve a risk.
function can_access_risk_pages(): bool
{
    return is_admin() || is_ptj_coordinator() || is_risk_owner()
        || is_project_coordinator() || is_pengarah_pusat_risiko();
}

function can_review_risks(): bool
{
    return is_ptj_coordinator() || is_risk_owner()
        || is_project_coordinator() || is_pengarah_pusat_risiko();
}

function user_in_ptj(int $ptjId): bool
{
    return is_admin() || ($ptjId > 0 && $ptjId === (int)($_SESSION['ptj_id'] ?? 0));
}

function is_assigned_risk_owner(array $row): bool
{
    $ownerId = (int)($_SESSION['owner_id'] ?? 0);
    return is_risk_owner() && $ownerId > 0
        && $ownerId === (int)($row['risk_owner_id'] ?? 0)
        && user_in_ptj((int)($row['ptj_id'] ?? 0));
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
    if (is_admin() || is_project_coordinator() || is_pengarah_pusat_risiko()) {
        return true;
    }
    return (is_ptj_coordinator() || is_risk_owner())
        && user_in_ptj((int)($row['ptj_id'] ?? 0));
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
    return is_ptj_coordinator();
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
