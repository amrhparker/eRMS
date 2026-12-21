<?php

const LEGACY_AUDIT_LAST_UPDATE_ID = 23;

function format_audit_timestamp($updateDate, $updateId): string
{
    if (empty($updateDate)) {
        return '-';
    }

    $timestamp = DateTimeImmutable::createFromFormat(
        '!Y-m-d H:i:s',
        $updateDate,
        new DateTimeZone('Asia/Kuala_Lumpur')
    );

    if ($timestamp === false) {
        return '-';
    }

    if ((int)$updateId <= LEGACY_AUDIT_LAST_UPDATE_ID) {
        return $timestamp->format('d/m/Y');
    }

    return $timestamp->format('d/m/Y, h:i:s A');
}