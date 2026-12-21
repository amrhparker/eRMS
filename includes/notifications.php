<?php

function risk_notification_recipients(
    mysqli $conn,
    array $risk,
    string $event
): array {
    $rolesByEvent = [
        'registered' => ['ptj_coordinator'],
        'ptj_forwarded' => ['risk_owner'],
        'correction' => ['program_director'],
        'resubmitted' => ['ptj_coordinator'],
        'accepted' => ['project_coordinator'],
        'rejected' => ['program_director', 'ptj_coordinator'],
        'forwarded' => ['pengarah_pusat_risiko'],
        'verified' => [
            'program_director',
            'ptj_coordinator',
            'risk_owner'
        ]
    ];

    if (!isset($rolesByEvent[$event])) {
        throw new InvalidArgumentException(
            'Unknown notification event: ' . $event
        );
    }

    $ptjId = (int)$risk['ptj_id'];
    $ownerId = (int)$risk['risk_owner_id'];
    $creatorId = (int)$risk['created_by'];

    $recipients = [];

    foreach ($rolesByEvent[$event] as $role) {

        if ($role === 'program_director') {

            $stmt = $conn->prepare("
                SELECT user_id, name, email
                FROM `user`
                WHERE user_id = ?
                  AND role = 'program_director'
                  AND status = 'active'
                  AND deleted_at IS NULL
            ");

            $stmt->bind_param('i', $creatorId);

        } elseif ($role === 'ptj_coordinator') {

            $stmt = $conn->prepare("
                SELECT u.user_id, u.name, u.email
                FROM `user` u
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

        } elseif ($role === 'risk_owner') {

            $stmt = $conn->prepare("
                SELECT u.user_id, u.name, u.email
                FROM `user` u
                WHERE u.role = 'risk_owner'
                  AND u.status = 'active'
                  AND u.deleted_at IS NULL
                  AND (
                      (
                          u.ptj_id = ?
                          AND u.owner_id = ?
                      )
                      OR EXISTS (
                          SELECT 1
                          FROM user_ptj up
                          JOIN risk_owner ro
                            ON ro.ptj_id = up.ptj_id
                          WHERE up.user_id = u.user_id
                            AND up.ptj_id = ?
                            AND ro.owner_id = ?
                            AND ro.is_primary = 1
                      )
                  )
            ");

            $stmt->bind_param(
                'iiii',
                $ptjId,
                $ownerId,
                $ptjId,
                $ownerId
            );

        } else {

            $stmt = $conn->prepare("
                SELECT user_id, name, email
                FROM `user`
                WHERE role = ?
                  AND status = 'active'
                  AND deleted_at IS NULL
            ");

            $stmt->bind_param('s', $role);
        }

        if (!$stmt->execute()) {
            throw new RuntimeException($stmt->error);
        }

        $result = $stmt->get_result();

        while ($recipient = $result->fetch_assoc()) {
            $recipients[(int)$recipient['user_id']] = $recipient;
        }

        $stmt->close();
    }

    return array_values($recipients);
}

function create_risk_notifications(
    mysqli $conn,
    int $riskId,
    string $event,
    ?int $updateId = null,
    string $remarks = ''
): void {
    $stmt = $conn->prepare("
        SELECT
            risk_id,
            risk_number,
            peristiwa,
            ptj_id,
            risk_owner_id,
            created_by
        FROM risk_register
        WHERE risk_id = ?
    ");

    $stmt->bind_param('i', $riskId);

    if (!$stmt->execute()) {
        throw new RuntimeException($stmt->error);
    }

    $risk = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$risk) {
        throw new RuntimeException(
            'Rekod risiko tidak ditemui.'
        );
    }

    $titles = [
        'registered' => 'Risiko Baharu Didaftarkan',
        'ptj_forwarded' => 'Risiko Menunggu Penilaian',
        'correction' => 'Risiko Perlu Dibaiki Semula',
        'resubmitted' => 'Risiko Dihantar Semula',
        'accepted' => 'Risiko Diterima',
        'rejected' => 'Risiko Ditolak',
        'forwarded' => 'Risiko Menunggu Pengesahan',
        'verified' => 'Risiko Disahkan'
    ];

    $descriptions = [
        'registered' =>
            'Risiko baharu telah didaftarkan dan memerlukan semakan Penyelaras PTJ.',

        'ptj_forwarded' =>
            'Risiko telah disemak oleh Penyelaras PTJ dan memerlukan penilaian Pemilik Risiko.',

        'correction' =>
            'Risiko telah dikembalikan kepada Pengarah Program untuk pembetulan.',

        'resubmitted' =>
            'Risiko telah dikemas kini oleh Pengarah Program dan dihantar semula untuk semakan Penyelaras PTJ.',

        'accepted' =>
            'Risiko telah diterima oleh Pemilik Risiko dan memerlukan semakan Penyelaras Projek.',

        'rejected' =>
            'Risiko telah ditolak oleh Pemilik Risiko.',

        'forwarded' =>
            'Risiko telah dihantar kepada Pengarah Pusat Pengurusan Risiko untuk pengesahan.',

        'verified' =>
            'Risiko telah disahkan oleh Pengarah Pusat Pengurusan Risiko.'
    ];

    if (!isset($titles[$event])) {
        throw new InvalidArgumentException(
            'Unknown notification event: ' . $event
        );
    }

    $title = $titles[$event];

    $message =
        'No. Risiko: ' . $risk['risk_number']
        . "\nPeristiwa: " . $risk['peristiwa']
        . "\n\n" . $descriptions[$event];

    if (trim($remarks) !== '') {
        $message .= "\n\nCatatan Semakan:\n" . $remarks;
    }

    $recipients = risk_notification_recipients(
        $conn,
        $risk,
        $event
    );

    if (empty($recipients)) {
        error_log(
            'No active notification recipient for risk '
            . $riskId . ', event: ' . $event
        );

        return;
    }

    $insertStmt = $conn->prepare("
        INSERT INTO notifications
            (user_id, risk_id, update_id, title, message)
        VALUES (?, ?, ?, ?, ?)
    ");

    foreach ($recipients as $recipient) {

        $recipientId = (int)$recipient['user_id'];

        $insertStmt->bind_param(
            'iiiss',
            $recipientId,
            $riskId,
            $updateId,
            $title,
            $message
        );

        if (!$insertStmt->execute()) {
            throw new RuntimeException(
                $insertStmt->error
            );
        }
    }

    $insertStmt->close();
}

function notification_unread_count(mysqli $conn, int $uid): int {
    $stmt = $conn->prepare('SELECT COUNT(*) AS total FROM notifications WHERE user_id=? AND is_read=0');
    $stmt->bind_param('i', $uid); $stmt->execute();
    $count = (int)$stmt->get_result()->fetch_assoc()['total']; $stmt->close(); return $count;
}

function notification_escape($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}