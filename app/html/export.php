<?php
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// --- 1. CAPTURE FILTER INPUTS (shared by both CSV exports) ---
$filter_player_id = isset($_GET['player_id']) && $_GET['player_id'] !== '' ? (int)$_GET['player_id'] : null;
$filter_course_id = isset($_GET['course_id']) && $_GET['course_id'] !== '' ? (int)$_GET['course_id'] : null;
$filter_outing_id = isset($_GET['outing_id']) && $_GET['outing_id'] !== '' ? (int)$_GET['outing_id'] : null;

// Only accept real YYYY-MM-DD dates
$valid_date = function ($key) {
    $v = $_GET[$key] ?? '';
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $v : null;
};
$start_date = $valid_date('start_date');
$end_date = $valid_date('end_date');

$conditions = [];
$params = [];
$types = "";
if ($filter_player_id) { $conditions[] = "op.player_id = ?"; $types .= "i"; $params[] = $filter_player_id; }
if ($filter_course_id) { $conditions[] = "c.course_id = ?";  $types .= "i"; $params[] = $filter_course_id; }
if ($filter_outing_id) { $conditions[] = "o.outing_id = ?";  $types .= "i"; $params[] = $filter_outing_id; }
if ($start_date)       { $conditions[] = "o.play_date >= ?"; $types .= "s"; $params[] = $start_date; }
if ($end_date)         { $conditions[] = "o.play_date <= ?"; $types .= "s"; $params[] = $end_date; }
$where_sql = $conditions ? "WHERE " . implode(" AND ", $conditions) : "";

function run_query($sql, $params) {
    return db_query($sql, $params);
}

/**
 * Text typed into the app (names, locations) can't start a spreadsheet formula when the CSV is opened.
 */
function csv_text($value) {
    $value = (string)($value ?? '');
    return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
}

/**
 * Sends CSV download headers; the BOM makes Excel read names with accents correctly.
 */
function start_csv($filename) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    return $out;
}

$type = $_GET['type'] ?? '';
$stamp = date('Y-m-d');

// --- 2. ROUNDS: one row per player per round ---
if ($type === 'rounds') {
    $result = run_query("
        SELECT
            o.outing_id, o.play_date,
            c.name AS course_name, c.location, c.rating, c.slope,
            (SELECT COUNT(*) FROM holes hc WHERE hc.course_id = c.course_id) AS course_holes,
            p.name AS player_name,
            COUNT(s.score_id) AS holes_played,
            SUM(s.strokes) AS strokes,
            SUM(h.par) AS par,
            SUM(s.putts) AS putts,
            COUNT(s.putts) AS putts_recorded,
            SUM(h.par > 3 AND s.fir = 1) AS fir_hit,
            SUM(h.par > 3 AND s.fir IS NOT NULL) AS fir_possible,
            SUM(s.gir = 1) AS gir_hit,
            COUNT(s.gir) AS gir_possible
        FROM outing_players op
        JOIN outings o ON op.outing_id = o.outing_id
        JOIN courses c ON o.course_id = c.course_id
        JOIN players p ON op.player_id = p.player_id
        LEFT JOIN scores s ON s.outing_player_id = op.outing_player_id
        LEFT JOIN holes h ON s.hole_id = h.hole_id
        $where_sql
        GROUP BY op.outing_player_id, o.outing_id, o.play_date, c.course_id, c.name, c.location, c.rating, c.slope, p.name
        ORDER BY o.play_date DESC, o.outing_id DESC, p.name
    ", $params);

    $out = start_csv("golf-rounds-$stamp.csv");
    fputcsv($out, ['Date', 'Course', 'Location', 'Player', 'Holes Played', 'Course Holes', 'Strokes', 'Par', 'To Par',
                   'Putts', 'Fairways Hit', 'Fairways Possible', 'Greens Hit', 'Greens Possible',
                   'Course Rating', 'Slope', 'Differential', 'Round ID']);
    while ($r = $result->fetch()) {
        $played = (int)$r['holes_played'];
        $diff = $played ? scoreDifferential($r['strokes'], $played, $r['rating'], $r['slope']) : null;
        fputcsv($out, [
            $r['play_date'],
            csv_text($r['course_name']),
            csv_text($r['location']),
            csv_text($r['player_name']),
            $played,
            $r['course_holes'],
            $played ? $r['strokes'] : '',
            $played ? $r['par'] : '',
            $played ? $r['strokes'] - $r['par'] : '',
            $r['putts_recorded'] > 0 ? $r['putts'] : '',
            $r['fir_possible'] > 0 ? $r['fir_hit'] : '',
            $r['fir_possible'] > 0 ? $r['fir_possible'] : '',
            $r['gir_possible'] > 0 ? $r['gir_hit'] : '',
            $r['gir_possible'] > 0 ? $r['gir_possible'] : '',
            format_rating($r['rating']),
            $r['slope'],
            $diff !== null ? round($diff, 1) : '', // only for complete 9- or 18-hole rounds
            $r['outing_id'],
        ]);
    }
    exit;
}

// --- 3. HOLE-BY-HOLE: one row per player per hole ---
if ($type === 'holes') {
    $result = run_query("
        SELECT
            o.outing_id, o.play_date,
            c.name AS course_name,
            p.name AS player_name,
            h.hole_number, h.par, h.yardage,
            s.strokes, s.putts, s.fir, s.gir
        FROM scores s
        JOIN outing_players op ON s.outing_player_id = op.outing_player_id
        JOIN outings o ON op.outing_id = o.outing_id
        JOIN courses c ON o.course_id = c.course_id
        JOIN players p ON op.player_id = p.player_id
        JOIN holes h ON s.hole_id = h.hole_id
        $where_sql
        ORDER BY o.play_date DESC, o.outing_id DESC, p.name, h.hole_number
    ", $params);

    $yes_no = fn($v) => $v === null ? '' : ($v == 1 ? 'Y' : 'N');
    $filename = $filter_outing_id ? "golf-round-$filter_outing_id-holes.csv" : "golf-holes-$stamp.csv";
    $out = start_csv($filename);
    fputcsv($out, ['Date', 'Course', 'Player', 'Hole', 'Par', 'Yardage', 'Strokes', 'To Par', 'Putts', 'Fairway Hit', 'Green Hit', 'Round ID']);
    while ($r = $result->fetch()) {
        fputcsv($out, [
            $r['play_date'],
            csv_text($r['course_name']),
            csv_text($r['player_name']),
            $r['hole_number'],
            $r['par'],
            $r['yardage'] ?? '',
            $r['strokes'],
            $r['strokes'] - $r['par'],
            $r['putts'] ?? '',
            $r['par'] > 3 ? $yes_no($r['fir']) : '', // no fairway on a par 3
            $yes_no($r['gir']),
            $r['outing_id'],
        ]);
    }
    exit;
}

// --- 4. FULL BACKUP: every golf table as JSON (filters don't apply) ---
// Same format as the original MySQL version, so it can be imported on a fresh install
// (setup page or bin/import.php). Accounts are not included.
if ($type === 'backup') {
    $tables = ['players', 'courses', 'holes', 'outings', 'outing_players', 'scores'];
    $backup = ['app' => 'Golf Tracker', 'exported_at' => date('c'), 'tables' => []];
    foreach ($tables as $t) {
        // Table names come from the fixed list above, never from the request
        $backup['tables'][$t] = db_all("SELECT * FROM $t");
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="golf-tracker-backup-' . $stamp . '.json"');
    header('Cache-Control: no-store');
    echo json_encode($backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

// --- 5. NO DOWNLOAD REQUESTED: SHOW THE EXPORT PAGE ---
$players_result = db_all("SELECT player_id, name FROM players ORDER BY name ASC");
$courses_result = db_all("SELECT course_id, name FROM courses ORDER BY name ASC");
$counts = db_row("
    SELECT (SELECT COUNT(*) FROM outings) AS rounds,
           (SELECT COUNT(*) FROM scores) AS scores,
           (SELECT COUNT(*) FROM players) AS players,
           (SELECT COUNT(*) FROM courses) AS courses
");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Export - Golf Tracker</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php include __DIR__ . '/../includes/head.php'; ?>
    <style>
        .export-option { cursor: pointer; }
        .export-option:has(input:checked) { border-color: var(--bs-primary) !important; background-color: var(--bs-primary-bg-subtle); }
    </style>
</head>
<body class="bg-body-tertiary">

<?php include __DIR__ . '/../includes/navbar.php'; ?>

<div class="container pb-5" style="max-width: 800px;">
    <h2>Export Scores</h2>
    <p class="text-muted">
        Download your data to open in Excel or Google Sheets, or keep a backup.
        The database currently holds <?= $counts['rounds'] ?> rounds, <?= $counts['scores'] ?> hole scores,
        <?= $counts['players'] ?> players and <?= $counts['courses'] ?> courses.
    </p>

    <form method="GET" action="export.php" class="card shadow-sm border-0 bg-body">
        <div class="card-body p-4">

            <h5 class="mb-3">1. What to export</h5>
            <div class="d-grid gap-2 mb-4">
                <label class="export-option border rounded p-3 d-flex gap-3">
                    <input class="form-check-input mt-1" type="radio" name="type" value="rounds" checked onchange="toggleFilters()">
                    <span>
                        <strong>Rounds</strong> <span class="badge text-bg-secondary">CSV</span><br>
                        <span class="text-muted small">One row per player per round: score, to par, putts, fairways, greens and handicap differential.</span>
                    </span>
                </label>
                <label class="export-option border rounded p-3 d-flex gap-3">
                    <input class="form-check-input mt-1" type="radio" name="type" value="holes" onchange="toggleFilters()">
                    <span>
                        <strong>Hole-by-hole scores</strong> <span class="badge text-bg-secondary">CSV</span><br>
                        <span class="text-muted small">One row per player per hole: par, yardage, strokes, putts, fairway and green.</span>
                    </span>
                </label>
                <label class="export-option border rounded p-3 d-flex gap-3">
                    <input class="form-check-input mt-1" type="radio" name="type" value="backup" onchange="toggleFilters()">
                    <span>
                        <strong>Full backup</strong> <span class="badge text-bg-secondary">JSON</span><br>
                        <span class="text-muted small">Everything in the database (players, courses, holes, rounds, scores) in one file. Filters don't apply.</span>
                    </span>
                </label>
            </div>

            <fieldset id="filters">
                <h5 class="mb-3">2. Filters <span class="text-muted fw-normal small">(optional)</span></h5>
                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Player</label>
                        <select name="player_id" class="form-select">
                            <option value="">All Players</option>
                            <?php foreach ($players_result as $player): ?>
                                <option value="<?= $player['player_id'] ?>"><?= htmlspecialchars($player['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold">Course</label>
                        <select name="course_id" class="form-select">
                            <option value="">All Courses</option>
                            <?php foreach ($courses_result as $course): ?>
                                <option value="<?= $course['course_id'] ?>"><?= htmlspecialchars($course['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-bold">From Date</label>
                        <input type="date" name="start_date" class="form-control">
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-bold">To Date</label>
                        <input type="date" name="end_date" class="form-control">
                    </div>
                </div>
            </fieldset>

            <button type="submit" class="btn btn-primary btn-lg w-100 fw-bold">⬇ Download</button>
        </div>
    </form>
</div>

<script>
// The full backup ignores filters, so grey them out when it's selected
function toggleFilters() {
    const backup = document.querySelector('input[name="type"]:checked').value === 'backup';
    document.getElementById('filters').disabled = backup;
    document.getElementById('filters').style.opacity = backup ? 0.4 : 1;
}
toggleFilters();
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
