<?php
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// --- 1. CAPTURE FILTER INPUTS ---
$filter_player_id = isset($_GET['player_id']) && $_GET['player_id'] !== '' ? (int)$_GET['player_id'] : null;
$filter_course_id = isset($_GET['course_id']) && $_GET['course_id'] !== '' ? (int)$_GET['course_id'] : null;
$start_date = isset($_GET['start_date']) && $_GET['start_date'] !== '' ? $_GET['start_date'] : null;
$end_date = isset($_GET['end_date']) && $_GET['end_date'] !== '' ? $_GET['end_date'] : null;

// Fetch all players and courses to populate the dropdown filters
$players_result = db_all("SELECT player_id, name FROM players ORDER BY name ASC");
$courses_result = db_all("SELECT course_id, name FROM courses ORDER BY name ASC");

// --- 2. BUILD DYNAMIC WHERE CLAUSE ---
$conditions = [];
$params = [];
$types = "";

if ($filter_player_id) {
    $conditions[] = "op.player_id = ?";
    $types .= "i";
    $params[] = $filter_player_id;
}
if ($filter_course_id) {
    $conditions[] = "c.course_id = ?";
    $types .= "i";
    $params[] = $filter_course_id;
}
if ($start_date) {
    $conditions[] = "o.play_date >= ?";
    $types .= "s";
    $params[] = $start_date;
}
if ($end_date) {
    $conditions[] = "o.play_date <= ?";
    $types .= "s";
    $params[] = $end_date;
}

$where_sql = count($conditions) > 0 ? "WHERE " . implode(" AND ", $conditions) : "";

/**
 * HELPER FUNCTION: Executes a query with dynamic parameters safely.
 */
function fetchStat($sql, $params) {
    return db_row($sql, $params);
}

// --- 3. THE STAT QUERIES ---

// Stat 1: Total Rounds Played
$sql_rounds = "
    SELECT COUNT(DISTINCT o.outing_id) AS total_rounds
    FROM outings o
    JOIN outing_players op ON o.outing_id = op.outing_id
    JOIN courses c ON o.course_id = c.course_id
    $where_sql
";
$stat_rounds = fetchStat($sql_rounds, $params);
$total_rounds_val = $stat_rounds['total_rounds'] ?? 0;

// Stat 2: Score Distribution (Relative to Par)
$sql_distribution = "
    SELECT 
        SUM(CASE WHEN s.strokes - h.par <= -2 THEN 1 ELSE 0 END) AS eagles_plus,
        SUM(CASE WHEN s.strokes - h.par = -1 THEN 1 ELSE 0 END) AS birdies,
        SUM(CASE WHEN s.strokes - h.par = 0 THEN 1 ELSE 0 END) AS pars,
        SUM(CASE WHEN s.strokes - h.par = 1 THEN 1 ELSE 0 END) AS bogeys,
        SUM(CASE WHEN s.strokes - h.par = 2 THEN 1 ELSE 0 END) AS double_bogeys,
        SUM(CASE WHEN s.strokes - h.par = 3 THEN 1 ELSE 0 END) AS triple_bogeys,
        SUM(CASE WHEN s.strokes - h.par >= 4 THEN 1 ELSE 0 END) AS quad_plus
    FROM scores s
    JOIN holes h ON s.hole_id = h.hole_id
    JOIN outing_players op ON s.outing_player_id = op.outing_player_id
    JOIN outings o ON op.outing_id = o.outing_id
    JOIN courses c ON o.course_id = c.course_id
    $where_sql
";
$stat_dist = fetchStat($sql_distribution, $params);

$e_plus = $stat_dist['eagles_plus'] ?? 0;
$birdies = $stat_dist['birdies'] ?? 0;
$pars = $stat_dist['pars'] ?? 0;
$bogeys = $stat_dist['bogeys'] ?? 0;
$dbogeys = $stat_dist['double_bogeys'] ?? 0;
$tbogeys = $stat_dist['triple_bogeys'] ?? 0;
$quads = $stat_dist['quad_plus'] ?? 0;

// Stat 3: Nemesis Hole
$sql_nemesis = "
    SELECT 
        c.name AS course_name, 
        h.hole_number, 
        AVG(s.strokes - h.par) AS avg_over_par,
        COUNT(*) AS times_played
    FROM scores s
    JOIN holes h ON s.hole_id = h.hole_id
    JOIN outing_players op ON s.outing_player_id = op.outing_player_id
    JOIN outings o ON op.outing_id = o.outing_id
    JOIN courses c ON h.course_id = c.course_id
    $where_sql
    GROUP BY c.course_id, h.hole_id
    -- Prefer holes with at least 3 scores so a single blow-up doesn't define the stat
    ORDER BY (COUNT(*) >= 3) DESC, avg_over_par DESC
    LIMIT 1
";
$stat_nemesis = fetchStat($sql_nemesis, $params);

// Stat 4: Favorite Course
$sql_favorite = "
    SELECT
        c.name AS course_name,
        AVG(
            CASE WHEN out_total.holes_played = 9
                -- 9-hole round: halve an 18-hole rating, then double the differential
                THEN (out_total.total_score - IIF(c.rating > 50, c.rating / 2, c.rating)) * 113 / COALESCE(NULLIF(c.slope, 0), 113) * 2
                ELSE (out_total.total_score - c.rating) * 113 / COALESCE(NULLIF(c.slope, 0), 113)
            END
        ) AS avg_diff
    FROM (
        SELECT op_inner.outing_id, op_inner.player_id, SUM(s_inner.strokes) AS total_score, COUNT(s_inner.hole_id) AS holes_played
        FROM scores s_inner
        JOIN outing_players op_inner ON s_inner.outing_player_id = op_inner.outing_player_id
        GROUP BY op_inner.outing_id, op_inner.player_id
        HAVING holes_played IN (9, 18)
    ) AS out_total
    JOIN outings o ON out_total.outing_id = o.outing_id
    JOIN courses c ON o.course_id = c.course_id
    JOIN outing_players op ON o.outing_id = op.outing_id AND op.player_id = out_total.player_id
    $where_sql
    GROUP BY c.course_id
    ORDER BY avg_diff ASC
    LIMIT 1
";
$stat_favorite = fetchStat($sql_favorite, $params);

// Stat 5: Favorite Hole
$sql_fav_hole = "
    SELECT 
        c.name AS course_name, 
        h.hole_number, 
        AVG(s.strokes - h.par) AS avg_over_par,
        COUNT(*) AS times_played
    FROM scores s
    JOIN holes h ON s.hole_id = h.hole_id
    JOIN outing_players op ON s.outing_player_id = op.outing_player_id
    JOIN outings o ON op.outing_id = o.outing_id
    JOIN courses c ON h.course_id = c.course_id
    $where_sql
    GROUP BY c.course_id, h.hole_id
    ORDER BY (COUNT(*) >= 3) DESC, avg_over_par ASC
    LIMIT 1
";
$stat_fav_hole = fetchStat($sql_fav_hole, $params);

// --- Stat 6: The Hall of Fame ---
// Lowest 18-Hole Score
$sql_low_18 = "SELECT MIN(total) as val FROM (SELECT SUM(s.strokes) as total FROM scores s JOIN holes h ON s.hole_id = h.hole_id JOIN outing_players op ON s.outing_player_id = op.outing_player_id JOIN outings o ON op.outing_id = o.outing_id JOIN courses c ON h.course_id = c.course_id $where_sql GROUP BY op.outing_id, op.player_id HAVING COUNT(s.hole_id) = 18) as t";
$stat_low_18 = fetchStat($sql_low_18, $params);

// Lowest 9-Hole Score
$sql_low_9 = "SELECT MIN(total) as val FROM (SELECT SUM(s.strokes) as total FROM scores s JOIN holes h ON s.hole_id = h.hole_id JOIN outing_players op ON s.outing_player_id = op.outing_player_id JOIN outings o ON op.outing_id = o.outing_id JOIN courses c ON h.course_id = c.course_id $where_sql GROUP BY op.outing_id, op.player_id HAVING COUNT(s.hole_id) = 9) as t";
$stat_low_9 = fetchStat($sql_low_9, $params);

// Most Birdies in a Round
$sql_max_birdies = "SELECT MAX(b_count) as val FROM (SELECT SUM(CASE WHEN s.strokes - h.par = -1 THEN 1 ELSE 0 END) as b_count FROM scores s JOIN holes h ON s.hole_id = h.hole_id JOIN outing_players op ON s.outing_player_id = op.outing_player_id JOIN outings o ON op.outing_id = o.outing_id JOIN courses c ON h.course_id = c.course_id $where_sql GROUP BY op.outing_id, op.player_id) as t";
$stat_max_birdies = fetchStat($sql_max_birdies, $params);

// --- Stat 7: Trendline Data (Handicap Differentials) ---
// One line per player, each showing that player's last 20 complete rounds
$sql_trend = "
    SELECT
        op.player_id,
        p.name AS player_name,
        o.play_date,
        COUNT(s.hole_id) AS holes_played,
        SUM(s.strokes) AS total_score,
        c.rating,
        c.slope
    FROM scores s
    JOIN holes h ON s.hole_id = h.hole_id
    JOIN outing_players op ON s.outing_player_id = op.outing_player_id
    JOIN players p ON op.player_id = p.player_id
    JOIN outings o ON op.outing_id = o.outing_id
    JOIN courses c ON h.course_id = c.course_id
    $where_sql
    GROUP BY op.outing_id, op.player_id, p.name, o.play_date, c.rating, c.slope
    HAVING holes_played IN (9, 18)
    ORDER BY o.play_date DESC, op.outing_id DESC
";

// We can't use our helper function here because we need ALL rows, not just one
$trend_result = db_all($sql_trend, $params);

// Each player keeps the same color everywhere: slot = position in player_id order (8 slots, then grey)
$color_slots = [];
foreach (db_all("SELECT player_id FROM players ORDER BY player_id") as $row) {
    $n = count($color_slots);
    $color_slots[$row['player_id']] = $n < 8 ? $n : null;
}

$series = [];      // player_id => ['name', 'slot', 'by_date' => [date => [diffs]]]
$all_dates = [];
foreach ($trend_result as $row) {
    $pid = $row['player_id'];
    if (!isset($series[$pid])) {
        $series[$pid] = ['name' => $row['player_name'], 'slot' => $color_slots[$pid] ?? null, 'rounds' => 0, 'by_date' => []];
    }
    if ($series[$pid]['rounds'] >= 20) continue; // last 20 rounds per player
    $series[$pid]['rounds']++;

    $diff = scoreDifferential($row['total_score'], $row['holes_played'], $row['rating'], $row['slope']);

    $series[$pid]['by_date'][$row['play_date']][] = $diff;
    $all_dates[$row['play_date']] = true;
}

// Shared x-axis: every date any shown player played, oldest to newest
$all_dates = array_keys($all_dates);
sort($all_dates);
$years = array_unique(array_map(fn($d) => substr($d, 0, 4), $all_dates));
$label_format = count($years) > 1 ? 'M j, Y' : 'M j';
$trend_labels = array_map(fn($d) => date($label_format, strtotime($d)), $all_dates);

// Align each player to the shared axis (null where they didn't play; two rounds on one day are averaged)
uasort($series, fn($a, $b) => strcmp($a['name'], $b['name']));
$trend_series = [];
foreach ($series as $pid => $sr) {
    $data = [];
    foreach ($all_dates as $d) {
        $data[] = isset($sr['by_date'][$d]) ? round(array_sum($sr['by_date'][$d]) / count($sr['by_date'][$d]), 1) : null;
    }
    $trend_series[] = ['name' => $sr['name'], 'slot' => $sr['slot'], 'data' => $data];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Global Stats - Golf Tracker</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php include __DIR__ . '/../includes/head.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.js"></script>
    <style>
        .stat-card { border-radius: 12px; transition: transform 0.2s; }
        .stat-card:hover { transform: translateY(-3px); }
        .stat-value { font-size: 3rem; font-weight: 800; line-height: 1; color: #0d6efd; }
        .stat-label { font-size: 0.9rem; font-weight: bold; text-transform: uppercase; color: #6c757d; letter-spacing: 1px; margin-top: 10px; }
    </style>
</head>
<body class="bg-body-tertiary">

<?php include __DIR__ . '/../includes/navbar.php'; ?>

<div class="container pb-5">

    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2>Performance Stats</h2>
        <?php
        // Same filters as the page, so the download matches what's shown
        $export_params = array_filter([
            'type' => 'rounds',
            'player_id' => $filter_player_id,
            'course_id' => $filter_course_id,
            'start_date' => $start_date,
            'end_date' => $end_date,
        ]);
        ?>
        <a href="export.php?<?= htmlspecialchars(http_build_query($export_params)) ?>" class="btn btn-outline-secondary btn-sm" title="Download the rounds matching these filters as a spreadsheet">⬇ Export these rounds</a>
    </div>

    <div class="card shadow-sm border-0 mb-4 bg-body">
        <div class="card-body">
            <form method="GET" action="stats.php" class="row g-3 align-items-end" id="statsFilter">

                <div class="col-md-3">
                    <label class="form-label fw-bold">Player</label>
                    <select name="player_id" class="form-select">
                        <option value="">All Players</option>
                        <?php foreach ($players_result as $player): ?>
                            <option value="<?= $player['player_id'] ?>" <?= ($filter_player_id == $player['player_id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($player['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-3">
                    <label class="form-label fw-bold">Course</label>
                    <select name="course_id" class="form-select">
                        <option value="">All Courses</option>
                        <?php foreach ($courses_result as $course): ?>
                            <option value="<?= $course['course_id'] ?>" <?= ($filter_course_id == $course['course_id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($course['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label fw-bold">From Date</label>
                    <input type="date" name="start_date" class="form-control" value="<?= htmlspecialchars($start_date ?? '') ?>">
                </div>

                <div class="col-md-2">
                    <label class="form-label fw-bold">To Date</label>
                    <input type="date" name="end_date" class="form-control" value="<?= htmlspecialchars($end_date ?? '') ?>">
                </div>

                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary w-100 fw-bold">Apply</button>
                </div>

                <div class="col-12 d-flex flex-wrap align-items-center gap-2">
                    <span class="text-muted small">Quick ranges:</span>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="setRange('year')">This year</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="setRange('30d')">Last 30 days</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="setRange('12m')">Last 12 months</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="setRange('all')">All time</button>
                </div>

            </form>
        </div>
    </div>

    <div class="row g-4">

        <div class="col-6 col-md-4 col-lg-3">
            <div class="card shadow-sm border-0 h-100 stat-card text-center py-4">
                <div class="card-body d-flex flex-column justify-content-center">
                    <div class="stat-value"><?= $total_rounds_val ?></div>
                    <div class="stat-label">Rounds Played</div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-8 col-lg-6">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-body">
                    <h5 class="card-title text-muted text-uppercase fw-bold mb-3" style="font-size: 0.9rem; letter-spacing: 1px;">Score Distribution</h5>
                    <div style="position: relative; height: 300px; width: 100%; display: flex; justify-content: center;">
                        <canvas id="distributionChart"></canvas>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100 stat-card border-top border-danger border-4">
                <div class="card-body text-center">
                    <div class="stat-label text-danger">Nemesis Hole</div>
                    <?php if ($stat_nemesis): ?>
                        <div class="stat-value text-body" style="font-size: 2rem;">
                            Hole <?= $stat_nemesis['hole_number'] ?>
                        </div>
                        <div class="fw-bold text-muted"><?= htmlspecialchars($stat_nemesis['course_name']) ?></div>
                        <div class="badge bg-danger mt-2">Avg: <?= $stat_nemesis['avg_over_par'] > 0 ? '+' : '' ?><?= round($stat_nemesis['avg_over_par'], 1) ?></div>
                        <div class="small text-muted mt-1">over <?= $stat_nemesis['times_played'] ?> score<?= $stat_nemesis['times_played'] == 1 ? '' : 's' ?></div>
                    <?php else: ?>
                        <div class="text-muted mt-3">No data available</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100 stat-card border-top border-primary border-4">
                <div class="card-body text-center">
                    <div class="stat-label text-primary">Favorite Hole</div>
                    <?php if ($stat_fav_hole): ?>
                        <div class="stat-value text-body" style="font-size: 2rem;">
                            Hole <?= $stat_fav_hole['hole_number'] ?>
                        </div>
                        <div class="fw-bold text-muted"><?= htmlspecialchars($stat_fav_hole['course_name']) ?></div>
                        <div class="badge bg-primary mt-2">
                            Avg: <?= $stat_fav_hole['avg_over_par'] > 0 ? '+' : '' ?><?= round($stat_fav_hole['avg_over_par'], 1) ?>
                        </div>
                        <div class="small text-muted mt-1">over <?= $stat_fav_hole['times_played'] ?> score<?= $stat_fav_hole['times_played'] == 1 ? '' : 's' ?></div>
                    <?php else: ?>
                        <div class="text-muted mt-3">No data available</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-12 col-lg-6">
            <div class="card shadow-sm border-0 h-100 stat-card border-top border-warning border-4">
                <div class="card-body">
                    <h5 class="card-title text-muted text-uppercase fw-bold mb-4 text-center" style="font-size: 0.9rem; letter-spacing: 1px;">🏆 The Hall of Fame</h5>

                    <div class="row text-center align-items-center">
                        <div class="col-4 border-end">
                            <div class="stat-label text-warning mb-2" style="font-size: 0.75rem;">Lowest 18</div>
                            <div class="stat-value text-body fs-2"><?= $stat_low_18['val'] ?? '-' ?></div>
                        </div>
                        <div class="col-4 border-end">
                            <div class="stat-label text-warning mb-2" style="font-size: 0.75rem;">Lowest 9</div>
                            <div class="stat-value text-body fs-2"><?= $stat_low_9['val'] ?? '-' ?></div>
                        </div>
                        <div class="col-4">
                            <div class="stat-label text-warning mb-2" style="font-size: 0.75rem;">Most Birdies</div>
                            <div class="stat-value text-body fs-2"><?= $stat_max_birdies['val'] ?? '-' ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100 stat-card border-top border-success border-4">
                <div class="card-body text-center">
                    <div class="stat-label text-success">Favorite Course</div>
                    <?php if ($stat_favorite): ?>
                        <div class="stat-value text-body" style="font-size: 1.5rem; line-height: 1.2;">
                            <?= htmlspecialchars($stat_favorite['course_name']) ?>
                        </div>
                        <div class="badge bg-success mt-2">Avg Diff: <?= round($stat_favorite['avg_diff'], 1) ?></div>
                    <?php else: ?>
                        <div class="text-muted mt-3">No data available</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-12 mt-4">
            <div class="card shadow-sm border-0">
                <div class="card-body">
                    <h5 class="card-title text-muted text-uppercase fw-bold mb-3" style="font-size: 0.9rem; letter-spacing: 1px;">Handicap Differential Trend <span class="fw-normal text-lowercase">(last 20 rounds<?= count($trend_series) > 1 ? ' per player' : '' ?><?= count($trend_series) == 1 ? ' &middot; ' . htmlspecialchars($trend_series[0]['name']) : '' ?>)</span></h5>
                    <div style="position: relative; height: 300px; width: 100%;">
                        <canvas id="trendChart"></canvas>
                    </div>
                    <div class="text-center mt-2 small text-muted">
                        *Plots the Handicap Differential per round. Lower is better!
                    </div>
                    <?php if ($trend_series): ?>
                        <details class="mt-2 small">
                            <summary class="text-muted">Show data table</summary>
                            <div class="table-responsive mt-2">
                                <table class="table table-sm table-striped mb-0 text-center">
                                    <thead>
                                        <tr>
                                            <th class="text-start">Date</th>
                                            <?php foreach ($trend_series as $ts): ?><th><?= htmlspecialchars($ts['name']) ?></th><?php endforeach; ?>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($trend_labels as $i => $label): ?>
                                            <tr>
                                                <td class="text-start text-nowrap"><?= $label ?></td>
                                                <?php foreach ($trend_series as $ts): ?><td><?= $ts['data'][$i] ?? '' ?></td><?php endforeach; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    <?php endif; ?>
                </div>
            </div>
        </div>

    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
// --- Theme helpers: charts read their ink and series colors from the active light/dark theme ---
// Series palette: 8 fixed slots (validated light + dark steps); a player's slot never changes with filters
const SERIES_COLORS = {
    light: ['#2a78d6', '#eb6834', '#1baf7a', '#eda100', '#e87ba4', '#008300', '#6250d6', '#e34948'],
    dark:  ['#3987e5', '#d95926', '#199e70', '#c98500', '#d55181', '#008300', '#9085e9', '#e66767']
};
const OTHER_COLOR = { light: '#8a8985', dark: '#8f8e89' };

function isDark() { return document.documentElement.getAttribute('data-bs-theme') === 'dark'; }
function cssVar(name) { return getComputedStyle(document.body).getPropertyValue(name).trim(); }
function seriesColor(slot) {
    const mode = isDark() ? 'dark' : 'light';
    return slot === null ? OTHER_COLOR[mode] : SERIES_COLORS[mode][slot];
}
function applyChartTheme() {
    Chart.defaults.color = cssVar('--bs-secondary-color');
    Chart.defaults.borderColor = cssVar('--bs-border-color-translucent');
}

// --- Quick date ranges ---
function setRange(range) {
    const fmt = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    const today = new Date();
    let start = '';
    if (range === 'year') start = fmt(new Date(today.getFullYear(), 0, 1));
    if (range === '30d') start = fmt(new Date(today.getFullYear(), today.getMonth(), today.getDate() - 30));
    if (range === '12m') start = fmt(new Date(today.getFullYear() - 1, today.getMonth(), today.getDate()));
    const form = document.getElementById('statsFilter');
    form.start_date.value = start;
    form.end_date.value = range === 'all' ? '' : fmt(today);
    form.submit();
}

let distChart = null;
let trendChart = null;

document.addEventListener("DOMContentLoaded", function() {
    applyChartTheme();

    // Grab the PHP variables and encode them into a JavaScript array
    const distData = [
        <?= $e_plus ?>,
        <?= $birdies ?>,
        <?= $pars ?>,
        <?= $bogeys ?>,
        <?= $dbogeys ?>,
        <?= $tbogeys ?>,
        <?= $quads ?>
    ];

    // Only draw the chart if there is actual data to show
    const totalScores = distData.reduce((a, b) => a + b, 0);

    function drawDist() {
        const ctx = document.getElementById('distributionChart').getContext('2d');
            distChart = new Chart(ctx, {
                type: 'pie', // Changed to 'pie' (or you can try 'doughnut'!)
                data: {
                    labels: ['Eagle or Better', 'Birdie', 'Par', 'Bogey', 'Double Bogey', 'Triple Bogey', 'Quad+'],
                    datasets: [{
                        data: distData,
                        backgroundColor: [
                            '#0dcaf0', // Info Blue (Eagle)
                            '#198754', // Success Green (Birdie)
                            '#6c757d', // Secondary Grey (Par)
                            '#ffc107', // Warning Yellow (Bogey)
                            '#fd7e14', // Orange (Double)
                            '#dc3545', // Danger Red (Triple)
                            '#842029'  // Dark Red (Quad)
                        ],
                        borderWidth: 1,
                        borderColor: cssVar('--bs-body-bg')
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'right',
                            labels: { boxWidth: 12 }
                        },
                        // NEW: Custom Tooltip Logic
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    // Get the raw number for this slice
                                    let value = context.raw;

                                    // Sum up all the slices to get the total holes
                                    let total = context.dataset.data.reduce((a, b) => a + b, 0);

                                    // Calculate the percentage
                                    let percentage = Math.round((value / total) * 100) + '%';

                                    // Format the output: "Birdie: 4 (15%)"
                                    return context.label + ': ' + value + ' (' + percentage + ')';
                                }
                            }
                        }
                    }
                }
            });
    }
    if (totalScores > 0) {
        drawDist();
    } else {
        // Fallback text if the filtered player has zero recorded scores
        document.getElementById('distributionChart').parentElement.innerHTML =
            "<div class='d-flex align-items-center justify-content-center h-100 text-muted'>No score data available for this filter.</div>";
    }

    // --- Trendline Chart Logic ---
    const trendLabels = <?= json_encode($trend_labels) ?>;
    const trendSeries = <?= json_encode($trend_series) ?>;
    const multi = trendSeries.length > 1;
    const directLabels = multi && trendSeries.length <= 4;

    // Names at the end of each line (up to 4 players), in body text color; the legend carries the color key
    const endLabels = {
        id: 'endLabels',
        afterDatasetsDraw(chart) {
            if (!directLabels) return;
            const c = chart.ctx;
            c.save();
            c.font = '12px system-ui, -apple-system, "Segoe UI", sans-serif';
            c.fillStyle = cssVar('--bs-body-color');
            c.textBaseline = 'middle';
            chart.data.datasets.forEach((ds, i) => {
                const meta = chart.getDatasetMeta(i);
                if (meta.hidden) return;
                for (let j = ds.data.length - 1; j >= 0; j--) {
                    if (ds.data[j] !== null) {
                        c.fillText(ds.label, meta.data[j].x + 8, meta.data[j].y);
                        break;
                    }
                }
            });
            c.restore();
        }
    };

    function drawTrend() {
        const ctxTrend = document.getElementById('trendChart').getContext('2d');
        trendChart = new Chart(ctxTrend, {
            type: 'line',
            data: {
                labels: trendLabels,
                datasets: trendSeries.map(sr => ({
                    label: sr.name,
                    slot: sr.slot,
                    data: sr.data,
                    borderColor: seriesColor(sr.slot),
                    backgroundColor: seriesColor(sr.slot),
                    pointBackgroundColor: seriesColor(sr.slot),
                    pointBorderColor: cssVar('--bs-body-bg'), // ring keeps overlapping points apart
                    pointBorderWidth: 2,
                    borderWidth: 2,
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    spanGaps: true, // connect a player's rounds across dates they didn't play
                    tension: 0.2
                }))
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                layout: { padding: { right: directLabels ? 70 : 8 } },
                plugins: {
                    legend: {
                        display: multi, // a single line is named in the card title
                        position: 'bottom',
                        labels: { usePointStyle: true, boxWidth: 8 }
                    },
                    tooltip: {
                        filter: item => item.raw !== null,
                        callbacks: {
                            label: item => item.dataset.label + ': ' + item.formattedValue
                        }
                    }
                },
                scales: {
                    x: { grid: { display: false } },
                    y: {
                        // Reverse the Y axis so the line goes UP when you play better (lower score)
                        reverse: true,
                        title: {
                            display: true,
                            text: 'Differential'
                        }
                    }
                }
            },
            plugins: [endLabels]
        });
    }
    if (trendSeries.length > 0) {
        drawTrend();
    } else {
        document.getElementById('trendChart').parentElement.innerHTML =
            "<div class='d-flex align-items-center justify-content-center h-100 text-muted'>Not enough rounds played to establish a trend.</div>";
    }

    // Called by the navbar's theme toggle: redraw both charts in the new theme's colors
    window.onThemeChange = function () {
        applyChartTheme();
        if (distChart) { distChart.destroy(); drawDist(); }
        if (trendChart) { trendChart.destroy(); drawTrend(); }
    };
});

</script>
</body>
</html>
