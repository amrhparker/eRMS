<?php
function create_rejection_notifications(mysqli $conn, array $risk, int $updateId, string $remarks): void {
    $message = 'No. Risiko: ' . $risk['risk_number'] . "\nPeristiwa: " . $risk['peristiwa'] . "\nSebab: " . $remarks;
    $stmt = $conn->prepare("INSERT INTO notifications (user_id,risk_id,update_id,title,message) SELECT user_id, ?, ?, 'Risiko Ditolak', ? FROM `user` WHERE role='ptj_coordinator' AND status='active' AND deleted_at IS NULL AND ptj_id=?");
    $stmt->bind_param('iisi', $risk['risk_id'], $updateId, $message, $risk['ptj_id']);
    if (!$stmt->execute()) { throw new RuntimeException($stmt->error); }
    $stmt->close();
}
function notification_unread_count(mysqli $conn, int $uid): int {
    $stmt = $conn->prepare('SELECT COUNT(*) AS total FROM notifications WHERE user_id=? AND is_read=0');
    $stmt->bind_param('i', $uid); $stmt->execute();
    $count = (int)$stmt->get_result()->fetch_assoc()['total']; $stmt->close(); return $count;
}
function notification_escape($value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
