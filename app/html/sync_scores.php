<?php
// Receives holes scored offline and saves them. Each hole replaces that hole's scores for the round,
// so re-sending the same data is harmless and a failed sync can simply be retried.
//   GET  -> {"csrf_token": "..."}   (fresh token; the session may have expired during the round)
//   POST -> JSON {outing_id, holes: [{hole_id, scores: {outing_player_id: {strokes, putts, fir, gir}}}]}
//           with header X-CSRF-Token (checked by require_login)
// Not logged in: 401 {"ok": false, "error": "login"}; the phone keeps the scores and asks to log in.
require __DIR__ . '/../includes/bootstrap.php';
require_login(true);
header('Content-Type: application/json');
header('Cache-Control: no-store');

function fail_json($code, $message) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(['ok' => true, 'csrf_token' => csrf_token()]);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail_json(405, 'Method not allowed');

$payload = json_decode(file_get_contents('php://input'), true);
if (!is_array($payload) || !isset($payload['outing_id'], $payload['holes']) || !is_array($payload['holes'])) {
    fail_json(400, 'Malformed request');
}
$outing_id = (int)$payload['outing_id'];

// Valid players and holes for this round
$valid_op_ids = array_column(db_all("SELECT outing_player_id FROM outing_players WHERE outing_id = ?", [$outing_id]), 'outing_player_id');

$valid_hole_ids = array_column(db_all("SELECT h.hole_id FROM holes h JOIN outings o ON h.course_id = o.course_id WHERE o.outing_id = ?", [$outing_id]), 'hole_id');

if (!$valid_op_ids || !$valid_hole_ids) fail_json(404, 'Round not found');
if (count($payload['holes']) > 18) fail_json(400, 'Too many holes');

// Optional 0/1 flag; anything else is stored as "not tracked"
$flag = fn($v) => ($v === 0 || $v === 1 || $v === '0' || $v === '1' || $v === true || $v === false) ? (int)$v : NULL;

$synced = [];
$pdo->beginTransaction();
try {
    foreach ($payload['holes'] as $hole) {
        $hole_id = (int)($hole['hole_id'] ?? 0);
        if (!in_array($hole_id, $valid_hole_ids) || !isset($hole['scores']) || !is_array($hole['scores'])) continue;

        db_exec("DELETE FROM scores WHERE hole_id = ? AND outing_player_id IN (SELECT outing_player_id FROM outing_players WHERE outing_id = ?)", [$hole_id, $outing_id]);

        foreach ($hole['scores'] as $op_id => $sc) {
            $op_id = (int)$op_id;
            $strokes = (int)($sc['strokes'] ?? 0);
            if (!in_array($op_id, $valid_op_ids) || $strokes < 1 || $strokes > 20) continue;

            $putts = (isset($sc['putts']) && $sc['putts'] !== '' && $sc['putts'] !== null) ? max(0, min(10, (int)$sc['putts'])) : NULL;
            $fir = $flag($sc['fir'] ?? null);
            $gir = $flag($sc['gir'] ?? null);

            db_exec("INSERT INTO scores (outing_player_id, hole_id, strokes, putts, fir, gir) VALUES (?, ?, ?, ?, ?, ?)", [$op_id, $hole_id, $strokes, $putts, $fir, $gir]);
        }
        $synced[] = $hole_id;
    }
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    error_log("sync_scores: " . $e->getMessage());
    fail_json(500, 'Database error; nothing was saved');
}

echo json_encode(['ok' => true, 'synced' => $synced]);
