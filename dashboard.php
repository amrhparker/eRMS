<?php
require_once 'config/database.php';
include 'includes/header.php';

// ─────────────────────────────────────────────
// Summary cards — use active_risks (excludes Ditolak)
// ─────────────────────────────────────────────
$totalRisks = $conn->query("SELECT COUNT(*) AS total FROM active_risks")->fetch_assoc()['total'] ?? 0;
$avgScore = $conn->query("SELECT AVG(max_impact) AS avg_score FROM active_risks")->fetch_assoc()['avg_score'] ?? null;
// Telah Dinilai includes all stages after owner acceptance.
$assessedRisks = $conn->query("SELECT COUNT(*) AS total FROM active_risks WHERE risk_status IN ('Diterima','Menunggu Pengesahan Pengarah','Disahkan')")->fetch_assoc()['total'] ?? 0;
$highRisk = $conn->query("SELECT COUNT(*) AS total FROM active_risks WHERE risk_level IN ('TINGGI','EKSTREM')")->fetch_assoc()['total'] ?? 0;

// ─────────────────────────────────────────────
// Risk level distribution
// ─────────────────────────────────────────────
$levelResult = $conn->query(
                                                "SELECT risk_level, COUNT(*) AS total 
                                                FROM active_risks 
                                                GROUP BY risk_level"
                                                );
$colorMap = [
    'RENDAH'    => '#198754',
    'SEDERHANA' => '#ffc107',
    'TINGGI'    => '#fd7e14',
    'EKSTREM'   => '#dc3545',
];
$orderedLevels = ['RENDAH', 'SEDERHANA', 'TINGGI', 'EKSTREM'];

$dataLookup = [];
while ($row = $levelResult->fetch_assoc()) {
    $levelName = strtoupper(trim($row['risk_level'] ?? ''));
    $dataLookup[$levelName] = (int)$row['total'];
}

$levels = [];
$levelTotals = [];
$levelColors = [];
foreach ($orderedLevels as $levelName) {
    $levels[] = $levelName;
    $levelTotals[] = $dataLookup[$levelName] ?? 0;
    $levelColors[] = $colorMap[$levelName];
}

// ─────────────────────────────────────────────
// Status distribution — matches the new ENUM
// ─────────────────────────────────────────────
$statusOrder = ['Perancangan Tindakan', 'Diterima', 'Menunggu Pengesahan Pengarah', 'Disahkan', 'Baiki Semula', 'Ditolak'];

$statusColorMap = [
    'Diterima' => '#17a2b8',
    'Perancangan Tindakan' => '#ffc107',
    'Menunggu Pengesahan Pengarah' => '#0d6efd',
    'Disahkan' => '#28a745',
    'Baiki Semula'          => '#17a2b8', // blue   - revision
    'Ditolak'               => '#dc3545', // red    - rejected
];

$statusResult = $conn->query("SELECT risk_status, COUNT(*) AS total FROM risk_register GROUP BY risk_status");
$statusLookup = [];
while ($row = $statusResult->fetch_assoc()) {
    $statusLookup[trim($row['risk_status'] ?? '')] = (int)$row['total'];
}

$statusLabels = [];
$statusTotals = [];
$statusColors = [];
foreach ($statusOrder as $statusName) {
    $statusLabels[] = $statusName;
    $statusTotals[] = $statusLookup[$statusName] ?? 0;
    $statusColors[] = $statusColorMap[$statusName];
}

// ─────────────────────────────────────────────
// Heatmap: risk level × custom quarter
// Q1 = Jan-Apr, Q2 = May-Aug, Q3 = Sep-Dec
// Uses registration_date (universally populated)
// ─────────────────────────────────────────────
$heatmapResult = $conn->query("
    SELECT
        risk_level,
        CASE
            WHEN MONTH(registration_date) BETWEEN 1 AND 4 THEN 1
            WHEN MONTH(registration_date) BETWEEN 5 AND 8 THEN 2
            ELSE 3
        END AS quarter,
        COUNT(*) AS total
    FROM active_risks
    WHERE registration_date IS NOT NULL
    GROUP BY risk_level, quarter
");

$heatmapLevels = ['RENDAH', 'SEDERHANA', 'TINGGI', 'EKSTREM'];
$heatmapData = [];
$heatmapLookup = [];

while ($row = $heatmapResult->fetch_assoc()) {
    $key = strtoupper(trim($row['risk_level'] ?? '')) . '-' . $row['quarter'];
    $heatmapLookup[$key] = (int)$row['total'];
}

foreach ($heatmapLevels as $level) {
    for ($q = 1; $q <= 3; $q++) {
        $key = $level . '-' . $q;
        $heatmapData[] = [
            'x' => $q,
            'y' => $level,
            'v' => $heatmapLookup[$key] ?? 0
        ];
    }
}
?>

<h4 class="mb-4">Selamat Datang, <?php echo htmlspecialchars($_SESSION['user_name'] ?? ''); ?>!</h4>

<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card text-center p-3">
            <div class="text-muted small">Jumlah Risiko Didaftarkan</div>
            <div class="fs-3 fw-bold text-primary"><?php echo $totalRisks; ?></div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card text-center p-3">
            <div class="text-muted small">Purata Impak Maksimum</div>
            <div class="fs-3 fw-bold text-primary"><?php echo $avgScore === null ? '-' : round((float)$avgScore, 1); ?></div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card text-center p-3">
            <div class="text-muted small">Jumlah Risiko Telah Dinilai</div>
            <div class="fs-3 fw-bold text-primary"><?php echo $assessedRisks; ?></div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card text-center p-3">
            <div class="text-muted small">Risiko Tahap Tinggi & Ekstrem</div>
            <div class="fs-3 fw-bold text-danger"><?php echo $highRisk; ?></div>
        </div>
    </div>
</div>

<div class="row g-3">
    <div class="col-md-4">
        <div class="card p-3">
            <h6>Level Risiko</h6>
            <div class="chart-box">
                <canvas id="riskLevelChart"></canvas>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card p-3">
            <h6>Status Penilaian Risiko</h6>
            <div class="chart-box">
                <canvas id="statusChart"></canvas>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card p-3">
            <h6>Trend Risiko Mengikut Suku Tahun</h6>
            <div class="chart-box">
                <canvas id="heatmapChart"></canvas>
            </div>
            <div class="d-flex align-items-center justify-content-center gap-2 mt-2 small text-muted">
                <span>Sedikit</span>
                <div style="width:140px;height:10px;border-radius:5px;background:linear-gradient(to right,#ede4f5,#5b2482);"></div>
                <span>Banyak (<span id="heatmapMax">0</span>)</span>
            </div>
        </div>
    </div>
</div>

<script>
// ── Risk level bar chart ─────────────────────
new Chart(document.getElementById('riskLevelChart'), {
    type: 'bar',
    data: {
        labels: <?php echo json_encode($levels); ?>,
        datasets: [{
            label: 'Bilangan Risiko',
            data: <?php echo json_encode($levelTotals); ?>,
            backgroundColor: <?php echo json_encode($levelColors); ?>
        }]
    },
    options: {
        maintainAspectRatio: false,
        plugins: { legend: { display: false } }
    }
});

// ── Status horizontal bar chart ──────────────
new Chart(document.getElementById('statusChart'), {
    type: 'bar',
    data: {
        labels: <?php echo json_encode($statusLabels); ?>,
        datasets: [{
            label: 'Bilangan Risiko',
            data: <?php echo json_encode($statusTotals); ?>,
            backgroundColor: <?php echo json_encode($statusColors); ?>
        }]
    },
    options: {
        maintainAspectRatio: false,
        indexAxis: 'y',
        plugins: { legend: { display: false } }
    }
});

// ── Heatmap: level × custom quarter ──────────
// Risk list page (absolute path, same style as the navbar links in header.php)
const PROJECT_PAGE_URL = '/modules/Project.php';
// Only system-wide viewers can click through to matching counts.
const HEATMAP_CLICKABLE = <?php echo (is_admin() || is_project_coordinator() || is_pengarah_pusat_risiko()) ? 'true' : 'false'; ?>;
const quarterLabels = ['Q1 (Jan–Apr)', 'Q2 (May–Aug)', 'Q3 (Sep–Dec)'];
// Convert numeric quarter (1-3) into the matching x-axis label so cells align with the category ticks
const heatmapData = <?php echo json_encode($heatmapData); ?>.map(d => ({
    x: quarterLabels[d.x - 1],
    y: d.y,
    v: d.v,
    q: d.x   // numeric quarter (1-3), used for the redirect link
}));
const heatmapLevels = <?php echo json_encode($heatmapLevels); ?>;

const maxVal = Math.max(...heatmapData.map(d => d.v), 0);
document.getElementById('heatmapMax').textContent = maxVal;

// Single-hue purple scale (matches the navbar): paler = fewer risks, darker = more risks.
// Colour only shows quantity, so it can't be mistaken for risk severity. Zero = neutral grey.
const HEAT_LOW  = [237, 228, 245];   // #ede4f5
const HEAT_HIGH = [ 91,  36, 130];   // #5b2482 (theme primary)
const HEAT_ZERO = '#f1f1f1';

function getHeatColor(value) {
    if (!value) return HEAT_ZERO;
    const ratio = maxVal === 0 ? 0 : value / maxVal;
    const c = HEAT_LOW.map((lo, i) => Math.round(lo + (HEAT_HIGH[i] - lo) * ratio));
    return `rgb(${c[0]}, ${c[1]}, ${c[2]})`;
}

// Prints each cell's count inside the cell (white text on dark cells, dark text on light ones)
const heatmapCellLabels = {
    id: 'heatmapCellLabels',
    afterDatasetsDraw(chart) {
        const ctx = chart.ctx;
        const meta = chart.getDatasetMeta(0);
        ctx.save();
        ctx.font = '600 14px Inter, sans-serif';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        meta.data.forEach((el, i) => {
            const v = chart.data.datasets[0].data[i].v;
            const ratio = maxVal === 0 ? 0 : v / maxVal;
            ctx.fillStyle = !v ? '#9aa0a6' : (ratio > 0.45 ? '#ffffff' : '#3b1654');
            const c = el.getCenterPoint();   // matrix elements are anchored top-left, so use the centre
            ctx.fillText(v, c.x, c.y);
        });
        ctx.restore();
    }
};

new Chart(document.getElementById('heatmapChart'), {
    type: 'matrix',
    plugins: [heatmapCellLabels],
    data: {
        datasets: [{
            label: 'Jumlah Risiko',
            data: heatmapData,
            backgroundColor: (ctx) => getHeatColor(ctx.raw.v),
            width: ({chart}) => ((chart.chartArea || {}).width / 3) - 4,
            height: ({chart}) => ((chart.chartArea || {}).height / 4) - 4
        }]
    },
    options: {
        maintainAspectRatio: false,
        // Click a cell -> open Project.php filtered by that risk level and quarter.
        // Works out the cell from the click position (more reliable than element hit-testing on matrix charts)
        onClick: (evt, elements, chart) => {
            if (!HEATMAP_CLICKABLE) return;
            const area = chart.chartArea;
            if (!area || evt.x < area.left || evt.x > area.right || evt.y < area.top || evt.y > area.bottom) return;

            const qIndex = Math.round(chart.scales.x.getValueForPixel(evt.x)); // 0-2
            const lIndex = Math.round(chart.scales.y.getValueForPixel(evt.y)); // 0-3
            const level = heatmapLevels[lIndex];
            if (level === undefined || qIndex < 0 || qIndex > 2) return;

            window.location.href = PROJECT_PAGE_URL + '?level=' + encodeURIComponent(level) +
                '&quarter=' + (qIndex + 1) + '&active=1';
        },
        onHover: (evt, elements, chart) => {
            const a = chart.chartArea;
            const inside = HEATMAP_CLICKABLE && a && evt.x >= a.left && evt.x <= a.right && evt.y >= a.top && evt.y <= a.bottom;
            evt.native.target.style.cursor = inside ? 'pointer' : 'default';
        },
        scales: {
            x: {
                type: 'category',
                labels: quarterLabels,
                offset: true,
                grid: { display: false },
                ticks: { display: true },
                title: { display: true, text: 'Suku Tahun' }
            },
            y: {
                type: 'category',
                labels: heatmapLevels,
                offset: true,
                grid: { display: false },
                title: { display: true, text: 'Level Risiko' }
            }
        },
        plugins: {
            legend: { display: false },
            tooltip: {
                callbacks: {
                    label: (ctx) => {
                        return `${ctx.raw.x} · ${ctx.raw.y}: ${ctx.raw.v} risiko`;
                    }
                }
            }
        }
    }
});
</script>

<?php include 'includes/footer.php'; ?>