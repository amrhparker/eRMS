<?php

/**
 * Find active Risk Owner accounts assigned directly or through user_ptj.
 * Include inconsistent assignments so callers can detect conflicts rather
 * than silently ignore an active account.
 */
function active_risk_owner_accounts(mysqli $conn, int $ptjId): array
{
    if ($ptjId <= 0) {
        return [];
    }

    $stmt = $conn->prepare("
        SELECT u.user_id, u.name, u.ptj_id, u.owner_id
        FROM `user` u
        WHERE u.role = 'risk_owner'
          AND u.status = 'active'
          AND u.deleted_at IS NULL
          AND (
              u.ptj_id = ?
              OR EXISTS (
                  SELECT 1 FROM user_ptj up
                  WHERE up.user_id = u.user_id AND up.ptj_id = ?
              )
          )
        ORDER BY u.user_id
    ");
    $stmt->bind_param('ii', $ptjId, $ptjId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** Resolve the unique primary owner master record, including vacant PTJs. */
function primary_risk_owner_record(mysqli $conn, int $ptjId): ?array
{
    if ($ptjId <= 0) {
        return null;
    }

    $stmt = $conn->prepare("
        SELECT owner_id, owner_name, ptj_id
        FROM risk_owner
        WHERE ptj_id = ? AND is_primary = 1
    ");
    $stmt->bind_param('i', $ptjId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return count($rows) === 1 ? $rows[0] : null;
}

/**
 * Resolve operational responsibility, independently of historical risk_owner_id.
 * Fail closed when the active account or primary master record is ambiguous.
 */
function current_risk_owner(mysqli $conn, int $ptjId): ?array
{
    if ($ptjId <= 0) {
        return null;
    }

    $stmt = $conn->prepare("
        SELECT u.user_id, u.name, u.email, r.owner_id, r.owner_name, r.ptj_id
        FROM risk_owner r
        JOIN `user` u ON u.role = 'risk_owner'
          AND u.status = 'active' AND u.deleted_at IS NULL
          AND (
              u.ptj_id = r.ptj_id
              OR EXISTS (
                  SELECT 1 FROM user_ptj up
                  WHERE up.user_id = u.user_id AND up.ptj_id = r.ptj_id
              )
          )
        WHERE r.ptj_id = ? AND r.is_primary = 1
    ");
    $stmt->bind_param('i', $ptjId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    if (count($rows) !== 1) {
        return null;
    }

    $row = $rows[0];
    $userId = (int)$row['user_id'];
    $ownerId = (int)$row['owner_id'];
    $stmt = $conn->prepare("
        SELECT 1 FROM `user` u
        WHERE u.user_id = ? AND u.role = 'risk_owner'
          AND u.status = 'active' AND u.deleted_at IS NULL
          AND (
              (u.ptj_id = ? AND u.owner_id = ?)
              OR (u.ptj_id <> ? AND EXISTS (
                  SELECT 1 FROM user_ptj up
                  WHERE up.user_id = u.user_id AND up.ptj_id = ?
              ))
          )
    ");
    $stmt->bind_param('iiiii', $userId, $ptjId, $ownerId, $ptjId, $ptjId);
    $stmt->execute();
    $valid = $stmt->get_result()->num_rows === 1;
    $stmt->close();
    return $valid ? $row : null;
}

/**
 * Acquire PTJ row locks in a deterministic order. Call only inside a
 * transaction, before reading assignment state or making changes.
 * All assignment writers must follow the same locking protocol.
 */
function lock_risk_owner_ptjs(mysqli $conn, array $ptjIds): void
{
    $ids = array_values(array_unique(array_map('intval', $ptjIds)));
    sort($ids, SORT_NUMERIC);
    if (!$ids || min($ids) <= 0) {
        throw new InvalidArgumentException('PTJ tidak sah.');
    }

    $stmt = $conn->prepare('SELECT ptj_id FROM ptj WHERE ptj_id = ? FOR UPDATE');
    foreach ($ids as $id) {
        $stmt->bind_param('i', $id);
        $stmt->execute();
        if ($stmt->get_result()->num_rows !== 1) {
            $stmt->close();
            throw new DomainException('PTJ tidak dijumpai.');
        }
    }
    $stmt->close();
}

function replacement_plan(mysqli $conn, int $ptjId): ?array
{
    $accounts = active_risk_owner_accounts($conn, $ptjId);
    if (!$accounts) return null;
    $current = current_risk_owner($conn, $ptjId);
    if (count($accounts) !== 1 || !$current) {
        throw new DomainException('Penugasan Pemilik Risiko tidak konsisten.');
    }
    $a = $accounts[0];
    $uid = (int)$a['user_id'];
    $direct = (int)$a['ptj_id'];
    $s = $conn->prepare('SELECT ptj_id,is_primary FROM user_ptj WHERE user_id=? ORDER BY ptj_id FOR UPDATE');
    $s->bind_param('i', $uid);
    $s->execute();
    $rows = $s->get_result()->fetch_all(MYSQLI_ASSOC);
    $s->close();
    $ids = [$direct];
    foreach ($rows as $row) {
        $id = (int)$row['ptj_id'];
        if ((int)$row['is_primary'] !== (int)($id === $direct)) {
            throw new DomainException('Penugasan PTJ tidak konsisten.');
        }
        $ids[] = $id;
    }
    $ids = array_values(array_unique($ids));
    sort($ids, SORT_NUMERIC);
    $owners = [];
    foreach ($ids as $id) {
        $o = current_risk_owner($conn, $id);
        if (!$o || (int)$o['user_id'] !== $uid) throw new DomainException('Penugasan Pemilik Risiko tidak konsisten.');
        $owners[$id] = (int)$o['owner_id'];
    }
    $remaining = array_values(array_diff($ids, [$ptjId]));
    $next = $remaining ? ($direct === $ptjId ? $remaining[0] : $direct) : null;
    return ['user_id'=>$uid, 'name'=>$a['name'], 'target'=>$ptjId, 'direct'=>$direct,
        'owners'=>$owners, 'assignments'=>$rows, 'remaining'=>$remaining, 'next'=>$next];
}

function apply_replacement_plan(mysqli $conn, array $plan): void
{
    $uid = $plan['user_id'];
    $target = $plan['target'];
    if (!$plan['remaining']) {
        $s = $conn->prepare("UPDATE user SET status='inactive' WHERE user_id=? AND status='active' AND role='risk_owner'");
        $s->bind_param('i', $uid);
        $s->execute();
        if ($s->affected_rows !== 1) throw new RuntimeException('Outgoing account update failed');
        $s->close();
    } else {
        $s = $conn->prepare('DELETE FROM user_ptj WHERE user_id=? AND ptj_id=?');
        $s->bind_param('ii', $uid, $target);
        $s->execute();
        $s->close();
        if ($plan['direct'] === $target) {
            $next = $plan['next'];
            $owner = $plan['owners'][$next];
            $s = $conn->prepare('UPDATE user_ptj SET is_primary=(ptj_id=?) WHERE user_id=?');
            $s->bind_param('ii', $next, $uid);
            $s->execute();
            $s->close();
            $s = $conn->prepare("UPDATE user SET ptj_id=?,owner_id=? WHERE user_id=? AND status='active' AND role='risk_owner'");
            $s->bind_param('iii', $next, $owner, $uid);
            $s->execute();
            if ($s->affected_rows !== 1) throw new RuntimeException('Primary assignment update failed');
            $s->close();
        }
    }
    if (active_risk_owner_accounts($conn, $target)) throw new RuntimeException('Outgoing assignment remains active');
    foreach ($plan['remaining'] as $id) {
        $o = current_risk_owner($conn, $id);
        if (!$o || (int)$o['user_id'] !== $uid || (int)$o['owner_id'] !== $plan['owners'][$id]) {
            throw new RuntimeException('Remaining assignment verification failed');
        }
    }
}
