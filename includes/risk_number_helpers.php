<?php

function allocate_risk_number(mysqli $conn): string
{
    // Caller must hold an active transaction until the risk is inserted.
    $row = $conn->query("SELECT last_used FROM risk_number_sequence WHERE id = 1 FOR UPDATE")->fetch_assoc();
    if (!$row) {
        throw new RuntimeException('Rekod turutan nombor risiko tidak ditemui.');
    }
    $next = (int)$row['last_used'] + 1;
    $stmt = $conn->prepare("UPDATE risk_number_sequence SET last_used = ? WHERE id = 1");
    $stmt->bind_param('i', $next);
    $stmt->execute();
    $stmt->close();
    return (string)$next;
}
