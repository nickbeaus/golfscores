<?php
// JSON snapshot of one round for offline scoring: course holes, players, saved scores, and a fresh CSRF token.
require __DIR__ . '/../includes/bootstrap.php';
require_login(true);
header('Content-Type: application/json');
header('Cache-Control: no-store');

$outing_id = isset($_GET['outing_id']) ? (int)$_GET['outing_id'] : 0;

$outing = db_row("SELECT o.outing_id, o.play_date, c.course_id, c.name AS course_name FROM outings o JOIN courses c ON o.course_id = c.course_id WHERE o.outing_id = ?", [$outing_id]);

if (!$outing) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Round not found']);
    exit;
}

$holes = db_all("SELECT hole_id, hole_number, par, yardage FROM holes WHERE course_id = ? ORDER BY hole_number", [$outing['course_id']]);

$players = db_all("SELECT op.outing_player_id, p.name FROM outing_players op JOIN players p ON op.player_id = p.player_id WHERE op.outing_id = ? ORDER BY p.name", [$outing_id]);

// scores[hole_id][outing_player_id] = {strokes, putts, fir, gir}
$scores = [];
foreach (db_all("SELECT s.outing_player_id, s.hole_id, s.strokes, s.putts, s.fir, s.gir FROM scores s JOIN outing_players op ON s.outing_player_id = op.outing_player_id WHERE op.outing_id = ?", [$outing_id]) as $row) {
    $scores[$row['hole_id']][$row['outing_player_id']] = [
        'strokes' => $row['strokes'],
        'putts' => $row['putts'],
        'fir' => $row['fir'],
        'gir' => $row['gir'],
    ];
}

echo json_encode([
    'ok' => true,
    'outing_id' => (int)$outing['outing_id'],
    'play_date' => $outing['play_date'],
    'course_name' => $outing['course_name'],
    'holes' => $holes,
    'players' => $players,
    // Keyed by id, so always encode as objects (never as JSON lists)
    'scores' => (object)array_map(fn($by_player) => (object)$by_player, $scores),
    'csrf_token' => csrf_token(),
]);
