<?php
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// Check if a player filter is active from the URL
$filter_player_id = isset($_GET['player_id']) && $_GET['player_id'] !== '' ? (int)$_GET['player_id'] : null;

// Pagination
$per_page = 20;
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$offset = ($page - 1) * $per_page;

// Fetch all players to populate the dropdown menu
$players_result = db_all("SELECT player_id, name FROM players ORDER BY name ASC");

// One-off message from the previous page (e.g. after first-time setup)
$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

// Build the SQL query based on whether a filter is active
if ($filter_player_id) {
    // FILTERED: Subquery now calculates Albatrosses, Eagles, Birdies, AND Pars
    $sql = "
        SELECT
            o.outing_id,
            o.play_date,
            c.name AS course_name,
            c.location,
            GROUP_CONCAT(DISTINCT p.name) AS player_names,
            player_stats.total_score,
            player_stats.total_par,
            player_stats.pars,
            player_stats.birdies,
            player_stats.eagles,
            player_stats.albatrosses,
            (SELECT COUNT(*) FROM holes hc WHERE hc.course_id = c.course_id) AS course_holes
        FROM outings o
        JOIN courses c ON o.course_id = c.course_id
        JOIN outing_players op_filter ON o.outing_id = op_filter.outing_id AND op_filter.player_id = ?
        LEFT JOIN outing_players op ON o.outing_id = op.outing_id
        LEFT JOIN players p ON op.player_id = p.player_id
        LEFT JOIN (
            SELECT
                op_inner.outing_id,
                SUM(s.strokes) AS total_score,
                SUM(h.par) AS total_par,
                SUM(CASE WHEN s.strokes - h.par = 0 THEN 1 ELSE 0 END) AS pars,
                SUM(CASE WHEN s.strokes - h.par = -1 THEN 1 ELSE 0 END) AS birdies,
                SUM(CASE WHEN s.strokes - h.par = -2 THEN 1 ELSE 0 END) AS eagles,
                SUM(CASE WHEN s.strokes - h.par <= -3 THEN 1 ELSE 0 END) AS albatrosses
            FROM scores s
            JOIN outing_players op_inner ON s.outing_player_id = op_inner.outing_player_id
            JOIN holes h ON s.hole_id = h.hole_id
            WHERE op_inner.player_id = ?
            GROUP BY op_inner.outing_id
        ) player_stats ON o.outing_id = player_stats.outing_id
        GROUP BY o.outing_id, o.play_date, c.course_id, c.name, c.location, player_stats.total_score, player_stats.total_par, player_stats.pars, player_stats.birdies, player_stats.eagles, player_stats.albatrosses
        ORDER BY o.play_date DESC, o.outing_id DESC
        LIMIT ? OFFSET ?
    ";

    $total_rounds = (int)db_value("SELECT COUNT(DISTINCT outing_id) FROM outing_players WHERE player_id = ?", [$filter_player_id]);

    $rounds = db_all($sql, [$filter_player_id, $filter_player_id, $per_page, $offset]);

} else {
    // UNFILTERED: Show all outings
    $sql = "
        SELECT
            o.outing_id,
            o.play_date,
            c.name AS course_name,
            c.location,
            GROUP_CONCAT(DISTINCT p.name) AS player_names,
            NULL as total_score,
            NULL as total_par,
            NULL as pars,
            NULL as birdies,
            NULL as eagles,
            NULL as albatrosses,
            (SELECT COUNT(*) FROM holes hc WHERE hc.course_id = c.course_id) AS course_holes
        FROM outings o
        JOIN courses c ON o.course_id = c.course_id
        LEFT JOIN outing_players op ON o.outing_id = op.outing_id
        LEFT JOIN players p ON op.player_id = p.player_id
        GROUP BY o.outing_id, o.play_date, c.course_id, c.name, c.location
        ORDER BY o.play_date DESC, o.outing_id DESC
        LIMIT ? OFFSET ?
    ";
    $total_rounds = (int)db_value("SELECT COUNT(*) FROM outings");

    $rounds = db_all($sql, [$per_page, $offset]);
}
$total_pages = max(1, (int)ceil($total_rounds / $per_page));

// --- EACH PLAYER'S SCORE IN EACH ROUND ON THIS PAGE ---
$round_scores = []; // outing_id => list of players with strokes / to-par / holes
if ($rounds) {
    $ids = array_column($rounds, 'outing_id');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $rs_rows = db_all("
        SELECT op.outing_id, p.name, SUM(s.strokes) AS strokes, SUM(h.par) AS par, COUNT(s.score_id) AS holes
        FROM outing_players op
        JOIN players p ON op.player_id = p.player_id
        LEFT JOIN scores s ON s.outing_player_id = op.outing_player_id
        LEFT JOIN holes h ON s.hole_id = h.hole_id
        WHERE op.outing_id IN ($placeholders)
        GROUP BY op.outing_player_id, op.outing_id, p.name
        ORDER BY p.name
    ", $ids);
    foreach ($rs_rows as $row) $round_scores[$row['outing_id']][] = $row;
}

/**
 * Link to another page of results, keeping the player filter.
 */
function page_url($page, $filter_player_id) {
    $params = ['page' => $page];
    if ($filter_player_id) $params['player_id'] = $filter_player_id;
    return 'index.php?' . http_build_query($params);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Dashboard - Golf Tracker</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <?php include __DIR__ . '/../includes/head.php'; ?>
</head>
<body class="bg-body-tertiary">

<?php include __DIR__ . '/../includes/navbar.php'; ?>

<div class="container pb-5">
    <div class="row align-items-center mb-3">
        <div class="col-md-6">
            <h2 class="mb-0">
                Your Rounds
                <?php
                if ($filter_player_id) {
                    $handicap = calculateHandicap($filter_player_id);
                    echo "<span class='badge bg-success ms-2' style='font-size: 0.5em; vertical-align: middle;'>Index: $handicap</span>";
                }
                ?>
            </h2>
        </div>
        <div class="col-md-6">
            <form method="GET" action="index.php" class="d-flex justify-content-end align-items-center gap-2 mt-2 mt-md-0">
                <label class="fw-bold text-nowrap mb-0">Filter by Player:</label>
                <select name="player_id" class="form-select form-select-sm w-auto" onchange="this.form.submit()">
                    <option value="">Show All Rounds</option>
                    <?php foreach ($players_result as $player): ?>
                        <option value="<?= $player['player_id'] ?>" <?= ($filter_player_id == $player['player_id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($player['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
    </div>

    <?php if ($flash): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <?= h($flash) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (($_GET['msg'] ?? '') === 'deleted'): ?>
        <div class="alert alert-success alert-dismissible fade show">
            Round deleted.
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="card shadow-sm border-0">
        <div class="card-body p-0 table-responsive">
            <table class="table table-striped table-hover mb-0 align-middle">
                <thead class="table-dark">
                    <tr>
                        <th class="ps-3">Date</th>
                        <th>Course</th>
                        <th>Players</th>
                        <?php if ($filter_player_id): ?>
                            <th class="text-center text-warning">Score</th>
                        <?php endif; ?>
                        <th class="text-end pe-3">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($rounds) > 0): ?>
                        <?php foreach ($rounds as $row): ?>
                            <tr>
                                <td class="fw-bold text-nowrap ps-3">
                                    <?= date('M j, Y', strtotime($row['play_date'])) ?>
                                </td>
                                <td>
                                    <?= htmlspecialchars($row['course_name']) ?>
                                    <div class="small text-muted"><?= htmlspecialchars($row['location'] ?? '') ?></div>
                                </td>
                                <td>
                                    <?php
                                    $entries = $round_scores[$row['outing_id']] ?? [];
                                    // Lowest score among players who've played the most holes (so a partial round can't "win")
                                    $most_holes = $entries ? max(array_column($entries, 'holes')) : 0;
                                    $low = null;
                                    if (count($entries) > 1 && $most_holes > 0) {
                                        foreach ($entries as $e) {
                                            if ($e['holes'] == $most_holes && ($low === null || $e['strokes'] < $low)) $low = $e['strokes'];
                                        }
                                    }
                                    ?>
                                    <?php if (!$entries): ?>
                                        <span class="text-muted">No players</span>
                                    <?php endif; ?>
                                    <?php foreach ($entries as $e): ?>
                                        <?php $is_low = $low !== null && $e['holes'] == $most_holes && $e['strokes'] == $low; ?>
                                        <div class="text-nowrap <?= $is_low ? 'fw-bold' : '' ?>">
                                            <?= htmlspecialchars($e['name']) ?>
                                            <?php if ($e['holes'] > 0): ?>
                                                <?php
                                                $tp = $e['strokes'] - $e['par'];
                                                $tp_str = $tp > 0 ? "+$tp" : ($tp < 0 ? "$tp" : "E");
                                                $tp_cls = $tp > 0 ? "text-danger" : ($tp < 0 ? "text-success" : "text-secondary");
                                                ?>
                                                <span class="ms-1"><?= $e['strokes'] ?></span>
                                                <span class="small <?= $tp_cls ?>">(<?= $tp_str ?>)</span>
                                                <?php if ($e['holes'] < $row['course_holes']): ?>
                                                    <span class="small text-muted">thru <?= $e['holes'] ?></span>
                                                <?php endif; ?>
                                                <?php if ($is_low): ?><span title="Low score">🏅</span><?php endif; ?>
                                            <?php else: ?>
                                                <span class="small text-muted ms-1">no scores</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </td>

                                <?php if ($filter_player_id): ?>
                                    <td class="text-center align-middle">
                                        <div class="fw-bold fs-5">
                                            <?php
                                            if ($row['total_score']) {
                                                $score = $row['total_score'];
                                                $diff = $score - $row['total_par'];

                                                if ($diff > 0) {
                                                    $to_par = "<span class='text-danger'>+$diff</span>";
                                                } elseif ($diff < 0) {
                                                    $to_par = "<span class='text-success'>$diff</span>";
                                                } else {
                                                    $to_par = "<span class='text-secondary'>E</span>";
                                                }
                                                echo "$score ($to_par)";
                                            } else {
                                                echo '<span class="text-muted small">N/A</span>';
                                            }
                                            ?>
                                        </div>

                                        <?php if ($row['total_score']): ?>
                                            <div class="mt-2 d-flex gap-2 justify-content-center flex-wrap">
                                                <?php if ($row['albatrosses'] > 0): ?>
                                                    <span class="badge bg-warning text-dark border border-warning shadow-sm">
                                                        <?= $row['albatrosses'] ?> Albatross<?= $row['albatrosses'] > 1 ? 'es' : '' ?>
                                                    </span>
                                                <?php endif; ?>

                                                <?php if ($row['eagles'] > 0): ?>
                                                    <span class="badge bg-info text-dark shadow-sm">
                                                        <?= $row['eagles'] ?> Eagle<?= $row['eagles'] > 1 ? 's' : '' ?>
                                                    </span>
                                                <?php endif; ?>

                                                <?php if ($row['birdies'] > 0): ?>
                                                    <span class="badge bg-success shadow-sm">
                                                        <?= $row['birdies'] ?> Birdie<?= $row['birdies'] > 1 ? 's' : '' ?>
                                                    </span>
                                                <?php endif; ?>

                                                <?php if ($row['pars'] > 0): ?>
                                                    <span class="badge bg-secondary shadow-sm">
                                                        <?= $row['pars'] ?> Par<?= $row['pars'] > 1 ? 's' : '' ?>
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>

                                    </td>
                                <?php endif; ?>

                                <td class="text-end pe-3">
                                    <a href="view_round.php?outing_id=<?= $row['outing_id'] ?>" class="btn btn-sm btn-primary">
                                        View / Edit
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="<?= $filter_player_id ? 5 : 4 ?>" class="text-center text-muted py-5">
                                <h5>No rounds found.</h5>
                                <?php if (!$filter_player_id): ?>
                                    <p>Get out there and play some golf!</p>
                                    <a href="create_outing.php" class="btn btn-success mt-2">Start a Round</a>
                                <?php else: ?>
                                    <p>This player hasn't logged any rounds yet.</p>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($total_pages > 1): ?>
        <nav class="d-flex justify-content-between align-items-center mt-3" aria-label="Rounds pages">
            <a class="btn btn-outline-secondary btn-sm <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= page_url($page - 1, $filter_player_id) ?>">&larr; Newer</a>
            <span class="text-muted small">Page <?= $page ?> of <?= $total_pages ?> &middot; <?= $total_rounds ?> rounds</span>
            <a class="btn btn-outline-secondary btn-sm <?= $page >= $total_pages ? 'disabled' : '' ?>" href="<?= page_url($page + 1, $filter_player_id) ?>">Older &rarr;</a>
        </nav>
    <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
