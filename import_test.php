<?php
if (PHP_SAPI !== "cli") { http_response_code(403); exit("Forbidden"); }

/**
 * Import script for the 2025 Daftar Risiko dataset.
 * Run from command line: php import_test.php
 *
 * Expects a CSV at data/import_test.csv with columns matching:
 * No, Tahun, Keterangan Risiko, Pemilik Risiko, PTJ, Tarikh Daftar,
 * Tarikh Kemaskini, Kebarangkalian (P6), Impak:Manusia (P1),
 * Impak:Reputasi (P2), Impak: Kewangan (P3), Impak: Operasi (P4),
 * Impak: Objektif (P5), Purata, Indeks Risiko, Tahap Risiko,
 * Kawalan Sedia Ada, Cadangan Kawalan Tambahan, Status,
 * Kategori, Penanda, Klassifikasi
 *
 * Dates in the CSV can stay in DD-MM-YY format (e.g. 17-12-25) --
 * this script converts them to MySQL's YYYY-MM-DD format automatically.
 */

require_once 'config/database.php';
// Switch to the temporary test database
if (!$conn->select_db('ermsdb_test')) {
    die("Could not select test database.");
}

// Safety check
$result = $conn->query(
    "SELECT DATABASE() AS db_name"
);

$currentDb = $result->fetch_assoc()['db_name'];

if ($currentDb !== 'ermsdb_test') {
    die("Import stopped: Incorrect database.");
}

echo "Connected to test database: "
    . $currentDb . PHP_EOL;
/**
 * Converts a date string like "17-12-25" (DD-MM-YY) into "2025-12-17" (YYYY-MM-DD).
 * Returns null if the input is empty or doesn't match the expected pattern.
 */
function convertDate($value) {
    $value = trim($value);
    if ($value === '') return null;

    // Already in YYYY-MM-DD? leave it alone.
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return $value;
    }

    // Expecting DD-MM-YY
    if (preg_match('/^(\d{2})-(\d{2})-(\d{2})$/', $value, $m)) {
        $day = $m[1];
        $month = $m[2];
        $year = (int)$m[3];
        $fullYear = $year < 70 ? 2000 + $year : 1900 + $year; // adjust cutoff if needed
        return sprintf('%04d-%02d-%02d', $fullYear, $month, $day);
    }

    // Unrecognised format -- return null so the row can be flagged rather than
    // silently inserting a wrong date.
    return null;
}

$csvFile = __DIR__ . '/data/import_test.csv';

if (!file_exists($csvFile)) {
    die("CSV file not found at: $csvFile\n");
}

$handle = fopen($csvFile, 'r');
if ($handle === false) {
    die("Could not open CSV file.\n");
}

// Skip header row
$header = fgetcsv($handle, 0, ",", '"', "");

// Caches so we don't re-query the DB for every row
$ptjCache = [];
$ownerCache = [];

function getOrCreatePtj($conn, &$cache, $ptjName) {
    $ptjName = trim($ptjName);
    if ($ptjName === '') return null;
    if (isset($cache[$ptjName])) return $cache[$ptjName];

    $stmt = $conn->prepare("SELECT ptj_id FROM ptj WHERE ptj_name = ?");
    $stmt->bind_param("s", $ptjName);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($row = $result->fetch_assoc()) {
        $cache[$ptjName] = $row['ptj_id'];
        return $row['ptj_id'];
    }
    $stmt->close();

    $insert = $conn->prepare("INSERT INTO ptj (ptj_name) VALUES (?)");
    $insert->bind_param("s", $ptjName);
    $insert->execute();
    $newId = $conn->insert_id;
    $insert->close();
    $cache[$ptjName] = $newId;
    return $newId;
}

function getOrCreateOwner($conn, &$cache, $ownerName) {
    $ownerName = trim($ownerName);
    if ($ownerName === '') return null;
    if (isset($cache[$ownerName])) return $cache[$ownerName];

    $stmt = $conn->prepare("SELECT owner_id FROM risk_owner WHERE owner_name = ?");
    $stmt->bind_param("s", $ownerName);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($row = $result->fetch_assoc()) {
        $cache[$ownerName] = $row['owner_id'];
        return $row['owner_id'];
    }
    $stmt->close();

    $insert = $conn->prepare("INSERT INTO risk_owner (owner_name) VALUES (?)");
    $insert->bind_param("s", $ownerName);
    $insert->execute();
    $newId = $conn->insert_id;
    $insert->close();
    $cache[$ownerName] = $newId;
    return $newId;
}

$insertStmt = $conn->prepare("
    INSERT INTO risk_register (
        risk_number, year, peristiwa, root_cause, impact_description, likelihood, human_impact, reputation_impact,
        financial_impact, operational_impact, objective_impact, max_impact,
        risk_index, risk_level, existing_controls,
        risk_status,
        registration_date, update_date, risk_owner_id, ptj_id
    ) VALUES (?,?,?,NULL,NULL,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
");

// Prepare additional controls insertion
$insertControlStmt = $conn->prepare("
    INSERT INTO additional_controls (
        risk_id,
        control_description,
        pic
    ) VALUES (?, ?, NULL)
");

if (!$insertControlStmt) {
    die(
        "Could not prepare additional controls statement: "
        . $conn->error . "\n"
    );
}

$rowCount = 0;
$errorCount = 0;

// Start from wherever the sequence currently is. If the table is empty,
// this is 1; if some rows already exist, we continue from there.
$seqRes = $conn->query("SELECT last_used FROM risk_number_sequence WHERE id = 1");
if (!$seqRes) {
    die("Could not read risk_number_sequence. Did you run the migration?\n");
}
$seqRow = $seqRes->fetch_assoc();
$nextNumber = ((int)($seqRow['last_used'] ?? 0)) + 1;

while (($row = fgetcsv($handle, 0, ",", '"', "")) !== false) {
    // Column order per your header:
    // 0:No 1:Tahun 2:Keterangan 3:Pemilik 4:PTJ 5:TarikhDaftar 6:TarikhKemaskini
    // 7:Kebarangkalian 8:P1 9:P2 10:P3 11:P4 12:P5 13:Purata 14:Indeks
    // 15:Tahap 16:KawalanSediaAda 17:KawalanTambahan 18:Status 19:Kategori (ignored)
    // 20:Penanda (ignored) 21:Klassifikasi (ignored)

    if (count($row) < 22) {

        echo "Skipped row: Expected 22 columns, found "
            . count($row) . PHP_EOL;
    
        print_r($row);
    
        $errorCount++;
        continue;
    }

    // Validate legacy CSV status before creating any related records.
    $statusMap = [
        'Menunggu Tindakan PTJ' => 'Perancangan Tindakan',
        'Menunggu Tindakan Pemilik Risiko' => 'Perancangan Tindakan',
        'Perancangan Tindakan' => 'Perancangan Tindakan',
        'Diterima' => 'Diterima',
        'Baiki Semula' => 'Baiki Semula',
        'Ditolak' => 'Ditolak',
        'Batal' => 'Ditolak',
    ];
    $rawStatus = trim((string)$row[18]);
    if (!isset($statusMap[$rawStatus])) {
        echo "Skipped row " . ($rowCount + $errorCount + 2)
            . ": unsupported or empty risk status." . PHP_EOL;
        $errorCount++;
        continue;
    }
    $status = $statusMap[$rawStatus];

    $ptjId = getOrCreatePtj($conn, $ptjCache, $row[4]);
    $ownerId = getOrCreateOwner($conn, $ownerCache, $row[3]);

    $year = (int)$row[1];
    $peristiwa = $row[2]; // Preserve the original CSV description.
    // Validate raw CSV scores before converting to integers.
    $scores = array_map(static function ($value) {
        $value = trim((string)$value);
        return preg_match('/^[1-5]$/D', $value) ? (int)$value : null;
    }, array_slice($row, 7, 6));
    [$likelihood, $p1, $p2, $p3, $p4, $p5] = $scores;
    $impacts = [$p1, $p2, $p3, $p4, $p5];
    $maxImpact = in_array(null, $impacts, true) ? null : max($impacts);
    $index = ($likelihood === null || $maxImpact === null)
        ? null : $likelihood * $maxImpact;
    $level = $index === null ? null : ($index >= 13 ? 'EKSTREM'
        : ($index >= 8 ? 'TINGGI' : ($index >= 4 ? 'SEDERHANA' : 'RENDAH')));
    if ($index === null) {
        echo "Warning: incomplete or invalid assessment on row " . ($rowCount + $errorCount + 2) . "\n";
    }
    // Legacy CSV columns 13–15 are intentionally ignored.
    $existingControls = $row[16];
    $proposedControls = $row[17];
    $regDate = convertDate($row[5]);
    $updateDate = convertDate($row[6]);

    // Flag rows where a date couldn't be parsed, but still attempt the insert
    // (registration_date/update_date columns allow NULL)
    if ($regDate === null && trim($row[5]) !== '') {
        echo "Warning: could not parse registration date '{$row[5]}' on row " . ($rowCount + $errorCount + 2) . "\n";
    }
    if ($updateDate === null && trim($row[6]) !== '') {
        echo "Warning: could not parse update date '{$row[6]}' on row " . ($rowCount + $errorCount + 2) . "\n";
    }

    while (true) {
        $checkStmt = $conn->prepare("SELECT 1 FROM risk_register WHERE risk_number = ? LIMIT 1");
        $checkStr = (string)$nextNumber;
        $checkStmt->bind_param('s', $checkStr);
        $checkStmt->execute();
        $checkStmt->store_result();
        $taken = $checkStmt->num_rows > 0;
        $checkStmt->close();
        if (!$taken) break;
        $nextNumber++;
    }
    $riskNumberValue = (string)$nextNumber;

    $insertStmt->bind_param(
        "sisiiiiiiiisssssii",
        $riskNumberValue, $year, $peristiwa, $likelihood, $p1, $p2, $p3, $p4, $p5, $maxImpact,
        $index, $level, $existingControls,
        $status,
        $regDate, $updateDate, $ownerId, $ptjId
    );

    $conn->begin_transaction();
    try {
        // Insert risk information
        if (!$insertStmt->execute()) {
            throw new Exception($insertStmt->error);
        }

        // Retrieve the newly inserted risk ID
        $newRiskId = $insertStmt->insert_id;

        // Insert additional control if available
        if (trim($proposedControls) !== '') {
            $insertControlStmt->bind_param(
                'is',
                $newRiskId,
                $proposedControls
            );
            if (!$insertControlStmt->execute()) {
                throw new Exception(
                    $insertControlStmt->error
                );
            }
        }

        // Commit risk and additional control
        if (!$conn->commit()) {
            throw new Exception($conn->error);
        }
        $rowCount++;
    } catch (Throwable $e) {
        $conn->rollback();
        $errorCount++;
        echo "Row failed: " . $e->getMessage() . "\n";
    }
}

$updateSeq = $conn->prepare("UPDATE risk_number_sequence SET last_used = ? WHERE id = 1");
$updateSeq->bind_param('i', $nextNumber);
if (!$updateSeq->execute()) {
    echo "Warning: failed to update risk_number_sequence: " . $updateSeq->error . "\n";
}
$updateSeq->close();

fclose($handle);
$insertStmt->close();
$insertControlStmt->close();

echo "Import complete. $rowCount rows inserted, $errorCount rows skipped/failed.\n";
?>