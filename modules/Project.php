<?php
require_once '../config/database.php';
include '../includes/header.php';

// Fetch risks according to the current user's visibility.
$globalView = is_admin()
    || is_project_coordinator()
    || is_pengarah_pusat_risiko();

$visibility = risk_visibility_sql('r');

$result = $conn->query("
    SELECT
        r.ptj_id,
        r.risk_owner_id,
        r.created_by,
        r.risk_id,
        r.risk_number,
        r.peristiwa,
        r.root_cause,
        r.impact_description,
        o.owner_name,
        p.ptj_name,
        r.risk_index,
        r.risk_level,
        r.risk_status,
        r.workflow_stage,
        r.update_date,
        r.registration_date,
        CASE
            WHEN r.risk_status = 'Baiki Semula'
                AND r.workflow_stage = 'program_director'
            THEN (
                SELECT ru.remarks
                FROM risk_update ru
                WHERE ru.risk_id = r.risk_id
                AND ru.new_status = 'Baiki Semula'
                ORDER BY ru.update_id DESC
                LIMIT 1
            )
            ELSE NULL
        END AS latest_correction_remarks
    FROM risk_register r
    LEFT JOIN risk_owner o
        ON r.risk_owner_id = o.owner_id
    LEFT JOIN ptj p
        ON r.ptj_id = p.ptj_id
    WHERE {$visibility}
    ORDER BY
        CAST(r.risk_number AS UNSIGNED) ASC,
        r.update_date DESC
");

$rows = array_values(
    array_filter(
        $result->fetch_all(MYSQLI_ASSOC),
        'can_view_risk'
    )
);

function displayOrDash($value) {
    return ($value === null || $value === '') ? '-' : htmlspecialchars($value);
}

// Quarter buckets match the dashboard heatmap: Q1 = Jan-Apr, Q2 = May-Aug, Q3 = Sep-Dec
function quarterOf($date) {
    if (!$date) return '';
    $m = (int)date('n', strtotime($date));
    return $m <= 4 ? '1' : ($m <= 8 ? '2' : '3');
}

function levelColorClass($level) {
    static $map = [
        'RENDAH'    => 'text-rendah',
        'SEDERHANA' => 'text-sederhana',
        'TINGGI'    => 'text-tinggi',
        'EKSTREM'   => 'text-ekstrem',
    ];
    $key = strtoupper(trim((string)$level));
    return $map[$key] ?? '';
}


// Build distinct option lists for the filter dropdowns.
$preferredLevelOrder = ['RENDAH', 'SEDERHANA', 'TINGGI', 'EKSTREM'];
$preferredStatusOrder = ['Perancangan Tindakan', 'Diterima', 'Menunggu Pengesahan Pengarah', 'Disahkan', 'Baiki Semula', 'Ditolak'];
// Only show options that actually appear in the data, but in the preferred order.
$presentLevels = array_flip(array_filter(array_column($rows, 'risk_level')));
$presentStatuses = array_flip(array_filter(array_column($rows, 'risk_status')));

$levelOptions = array_values(array_filter(
    $preferredLevelOrder,
    fn($lvl) => isset($presentLevels[$lvl])
));

$statusOptions = array_values(array_filter(
    $preferredStatusOrder,
    fn($s) => isset($presentStatuses[$s])
));
?>
<style>
    #searchInput::-webkit-search-cancel-button {
        filter: grayscale(100%);
        cursor: pointer;
    }
</style>
<h4 class="mb-3">Penilaian Risiko Projek</h4>

<?php if (isset($_GET['deleted'])): ?>
    <?php if ($_GET['deleted'] === '1'): ?>
        <div class="alert alert-success">Rekod risiko berjaya dipadam.</div>
    <?php else: ?>
        <div class="alert alert-danger">Gagal memadam rekod risiko.</div>
    <?php endif; ?>
<?php endif; ?>

<?php if (isset($_GET['denied'])): ?>
    <?php
    $deniedMessages = [
        'csrf'        => 'Token keselamatan tidak sah. Sila cuba semula.',
        'not_allowed' => 'Anda tidak dibenarkan memadam risiko ini.',
        'generic'     => 'Anda tidak mempunyai kebenaran untuk melakukan tindakan ini.',
    ];
    $deniedMsg = $deniedMessages[$_GET['denied']] ?? $deniedMessages['generic'];
    ?>
    <div class="alert alert-danger"><?php echo htmlspecialchars($deniedMsg); ?></div>
<?php endif; ?>

<div class="d-flex flex-wrap gap-2 justify-content-between mb-3">
    <div class="d-flex gap-2 align-items-center" style="max-width: 420px; width: 100%;">
        <input
            type="search"
            id="searchInput"
            class="form-control"
            style="max-width: 320px;"
            placeholder="Cari risiko..."
            aria-label="Cari risiko"
            title="Cari berdasarkan no. risiko, peristiwa, punca utama, keterangan impak, pemilik risiko atau PTJ"
            oninput="filterTable()"
        >
    </div>
    <div class="d-flex gap-2">
        <select id="filterLevel" class="form-select" onchange="filterTable()">
            <option value="">Semua Tahap</option>
            <?php foreach ($levelOptions as $opt): ?>
                <option value="<?php echo htmlspecialchars($opt); ?>"><?php echo htmlspecialchars($opt); ?></option>
            <?php endforeach; ?>
        </select>

        <select id="filterQuarter" class="form-select" onchange="filterTable()">
            <option value="">Semua Suku Tahun</option>
            <option value="1">Q1 (Jan–Apr)</option>
            <option value="2">Q2 (May–Aug)</option>
            <option value="3">Q3 (Sep–Dec)</option>
        </select>

        <select id="filterStatus" class="form-select" onchange="filterTable()">
            <option value="">Semua Status</option>
            <?php foreach ($statusOptions as $opt): ?>
                <option value="<?php echo htmlspecialchars($opt); ?>"><?php echo htmlspecialchars($opt); ?></option>
            <?php endforeach; ?>
        </select>

        <button class="btn btn-outline-secondary" onclick="resetFilters()">Reset</button>
    </div>
</div>

<div class="card p-3">
    <div class="table-responsive">
    <table class="table table-hover" id="projectTable">
        <thead>
            <tr>
                <th>No</th>
                <th>Keterangan Risiko</th>
                <th>Pemilik Risiko</th>
                <?php if ($globalView): ?>
                    <th>PTJ</th>
                <?php endif; ?>
                <th>Indeks Risiko</th>
                <th>Tahap Risiko</th>
                <th>Status</th>
                <th>Tarikh Kemaskini</th>
                <th>Tindakan</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
        <tr
            data-risk-number="<?php echo htmlspecialchars((string)($row['risk_number'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
            data-peristiwa="<?php echo htmlspecialchars((string)($row['peristiwa'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
            data-root-cause="<?php echo htmlspecialchars((string)($row['root_cause'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
            data-impact-description="<?php echo htmlspecialchars((string)($row['impact_description'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
            data-owner="<?php echo htmlspecialchars((string)($row['owner_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
            data-ptj="<?php echo htmlspecialchars((string)($row['ptj_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
            data-level="<?php echo htmlspecialchars(strtolower((string)$row['risk_level'])); ?>"
            data-status="<?php echo htmlspecialchars(strtolower((string)$row['risk_status'])); ?>"
            data-quarter="<?php echo quarterOf($row['registration_date']); ?>"
        >
            <td><?php echo displayOrDash($row['risk_number']); ?></td>
            <td class="risk-desc" onclick="this.classList.toggle('expanded')" style="cursor: pointer;" title="Klik untuk lihat penuh">
                <strong>Peristiwa:</strong>
                <?php echo nl2br(displayOrDash($row['peristiwa'])); ?>
                <br>
            
                <?php if ( is_pending_program_correction($row) && !empty($row['latest_correction_remarks'])): ?>
                    <?php
                    $correctionPreview = trim(
                        $row['latest_correction_remarks']
                    );
            
                    if (mb_strlen($correctionPreview, 'UTF-8') > 150) {
                        $correctionPreview = mb_substr(
                            $correctionPreview,
                            0,
                            150,
                            'UTF-8'
                        ) . '...';
                    }
                    ?>
            
                    <div class="small text-danger mt-2">
                        <strong>Catatan Baiki Semula:</strong>
                        <?php echo displayOrDash($correctionPreview); ?>
                    </div>
            
                <?php endif; ?>
            </td>
            <td class="owner-name" title="<?php echo displayOrDash($row['owner_name']); ?>">
                <?php echo displayOrDash($row['owner_name']); ?>
            </td>
            <?php if ($globalView): ?>
                <td class="ptj-name"><?php echo displayOrDash($row['ptj_name']); ?></td>
            <?php endif; ?>
            <td><?php echo displayOrDash($row['risk_index']); ?></td>
            <td >
                <span class="badge level-badge level-<?php echo risk_level_badge($row['risk_level']); ?>"><?php echo displayOrDash($row['risk_level']); ?></span>
            </td>
            <td><span class="badge bg-<?php echo status_badge((string)$row['risk_status']); ?> text-wrap"><?php echo displayOrDash($row['risk_status']); ?></span></td>
            <td><?php echo displayOrDash($row['update_date']); ?></td>
            <td>
                <div class="d-flex gap-1">
                    <a href="ProjectDetails.php?id=<?php echo $row['risk_id']; ?>" class="btn btn-outline-primary btn-sm">Lihat</a>

                    <?php if (can_edit_risk($row)): ?>
                        <a href="EditRisk.php?id=<?php echo $row['risk_id']; ?>" class="btn btn-outline-secondary btn-sm">Edit</a>
                    <?php else: ?>
                        <button class="btn btn-outline-secondary btn-sm" disabled title="Anda tidak boleh edit risiko ini">Edit</button>
                    <?php endif; ?>

                    <?php if (can_delete_risk($row)): ?>
                        <form method="POST" action="DeleteRisk.php" class="d-inline" onsubmit="return confirm('Padam rekod risiko ini? Tindakan ini tidak boleh dibatalkan.');">
                            <input type="hidden" name="risk_id" value="<?php echo $row['risk_id']; ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                            <button type="submit" class="btn btn-outline-danger btn-sm">Padam</button>
                        </form>
                    <?php else: ?>
                        <button class="btn btn-outline-danger btn-sm" disabled title="Anda tidak dibenarkan memadam risiko ini">Padam</button>
                    <?php endif; ?>
                </div>
            </td>
        </tr>
        <?php endforeach; ?>
        <tr id="noResultsMsg" style="display:none;">
            <td colspan="<?php echo $globalView ? 9 : 8; ?>" class="text-center text-muted py-4">Tiada rekod ditemui.</td>
        </tr>
        </tbody>
        </table>
    </div>

    <div class="d-flex flex-wrap justify-content-between align-items-center mt-3" id="paginationBar">
        <span class="text-muted small" id="paginationInfo"></span>
        <nav>
            <ul class="pagination pagination-sm mb-0" id="paginationControls"></ul>
        </nav>
    </div>
</div>

<script>
const itemsPerPage = 10;
let currentPage = 1;
// Set when arriving from the dashboard heatmap: the heatmap only counts active risks (excludes Ditolak)
let activeOnly = false;

function normalizeSearchText(value) {
    return String(value ?? '')
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .trim();
}

function getFilteredRows() {
    const input = normalizeSearchText(
        document.getElementById('searchInput').value
    );

    const levelFilter = document.getElementById('filterLevel').value.toLowerCase();
    const statusFilter = document.getElementById('filterStatus').value.toLowerCase();
    const quarterFilter = document.getElementById('filterQuarter').value;

    const rows = Array.from(
        document.querySelectorAll(
            '#projectTable tbody tr:not(#noResultsMsg)'
        )
    );

    return rows.filter(row => {
        const searchableFields = [
            row.dataset.riskNumber,
            row.dataset.peristiwa,
            row.dataset.rootCause,
            row.dataset.impactDescription,
            row.dataset.owner,
            row.dataset.ptj
        ];

        const level = row.dataset.level || '';
        const status = row.dataset.status || '';
        const quarter = row.dataset.quarter || '';

        const searchMatches = input === '' ||
            searchableFields.some(field =>
                normalizeSearchText(field).includes(input)
            );

        const levelMatches = levelFilter === '' || level === levelFilter;
        const statusMatches = statusFilter === '' || status === statusFilter;
        const quarterMatches = quarterFilter === '' || quarter === quarterFilter;
        const activeMatches = !activeOnly || status !== 'ditolak';

        return searchMatches &&
            levelMatches &&
            statusMatches &&
            quarterMatches &&
            activeMatches;
    });
}

function renderTable() {
    const allRows = Array.from(document.querySelectorAll('#projectTable tbody tr:not(#noResultsMsg)'));
    const filtered = getFilteredRows();

    // Hide everything first, then reveal only the current page's slice
    allRows.forEach(row => row.style.display = 'none');

    const totalPages = Math.max(1, Math.ceil(filtered.length / itemsPerPage));
    if (currentPage > totalPages) currentPage = totalPages;

    const start = (currentPage - 1) * itemsPerPage;
    const pageRows = filtered.slice(start, start + itemsPerPage);
    pageRows.forEach(row => row.style.display = '');

    document.getElementById('noResultsMsg').style.display = filtered.length === 0 ? '' : 'none';

    renderPaginationControls(totalPages, filtered.length);
}

function renderPaginationControls(totalPages, totalItems) {
    const infoEl = document.getElementById('paginationInfo');
    const controlsEl = document.getElementById('paginationControls');
    controlsEl.innerHTML = '';

    if (totalItems === 0) {
        infoEl.textContent = '';
        return;
    }

    const start = (currentPage - 1) * itemsPerPage + 1;
    const end = Math.min(currentPage * itemsPerPage, totalItems);
    infoEl.textContent = `Memaparkan ${start}-${end} daripada ${totalItems} rekod`;

    const makePageItem = (label, page, disabled, active) => {
        const li = document.createElement('li');
        li.className = 'page-item' + (disabled ? ' disabled' : '') + (active ? ' active' : '');
        const a = document.createElement('a');
        a.className = 'page-link';
        a.href = '#';
        a.textContent = label;
        a.onclick = (e) => {
            e.preventDefault();
            if (disabled || active) return;
            currentPage = page;
            renderTable();
        };
        li.appendChild(a);
        return li;
    };

    const makeEllipsis = () => {
        const li = document.createElement('li');
        li.className = 'page-item disabled';
        li.innerHTML = '<span class="page-link">&hellip;</span>';
        return li;
    };

    controlsEl.appendChild(makePageItem('\u00ab', currentPage - 1, currentPage === 1, false));

    //show the condensed list of page numbers to show: first 2, last 2, and a window of 1 page on either side of the current page.
    const pagesToShow = new Set([1, 2, totalPages - 1, totalPages,
        currentPage - 1, currentPage, currentPage + 1]);

    let lastShown = 0;
    for (let i = 1; i <= totalPages; i++) {
        if (i < 1 || i > totalPages || !pagesToShow.has(i)) continue;
        if (lastShown && i - lastShown > 1) {
            controlsEl.appendChild(makeEllipsis());
        }
        controlsEl.appendChild(makePageItem(i, i, false, i === currentPage));
        lastShown = i;
    }

    controlsEl.appendChild(makePageItem('\u00bb', currentPage + 1, currentPage === totalPages, false));
}

function filterTable() {
    currentPage = 1; // any new search/filter goes back to page 1
    renderTable();
}

function resetFilters() {
    document.getElementById('searchInput').value = '';
    document.getElementById('filterLevel').value = '';
    document.getElementById('filterStatus').value = '';
    document.getElementById('filterQuarter').value = '';
    activeOnly = false;
    currentPage = 1;
    renderTable();
}

// Apply filters passed in the URL, e.g. Project.php?level=EKSTREM&quarter=1&active=1 (from the dashboard heatmap)
function applyUrlFilters() {
    const params = new URLSearchParams(window.location.search);

    const level = (params.get('level') || '').toUpperCase();
    const levelSelect = document.getElementById('filterLevel');
    if (level && Array.from(levelSelect.options).some(o => o.value === level)) {
        levelSelect.value = level;
    }

    const quarter = params.get('quarter');
    if (['1', '2', '3'].includes(quarter)) {
        document.getElementById('filterQuarter').value = quarter;
    }
    
    const status = params.get('status') || '';
    const statusSelect = document.getElementById('filterStatus');

    if ( status && Array.from(statusSelect.options).some(option => option.value === status)) {
        statusSelect.value = status;
    }
    activeOnly = params.get('active') === '1';
}

document.addEventListener('DOMContentLoaded', () => {
    applyUrlFilters();
    renderTable();
});
</script>

<?php include '../includes/footer.php'; ?>