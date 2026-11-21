<?php
/**
 * golf.php: handicap math shared by the pages.
 */

/**
 * Handicap differential for one round, scaling 9-hole rounds to an 18-hole equivalent.
 * Returns null unless exactly 9 or 18 holes were played.
 */
function scoreDifferential($score, $holes_played, $rating, $slope) {
    if ($holes_played != 9 && $holes_played != 18) return null;
    $slope = $slope > 0 ? $slope : 113;

    // Smart Rating Adjustment:
    // If they played 9 holes, but the course rating is for 18 holes (e.g. > 50), halve it.
    if ($holes_played == 9 && $rating > 50) {
        $rating = $rating / 2;
    }

    // The Differential Formula
    $diff = ($score - $rating) * 113 / $slope;

    // Scale 9-hole differentials to an 18-hole equivalent
    if ($holes_played == 9) {
        $diff = $diff * 2;
    }
    return $diff;
}

/**
 * Calculates an unofficial Handicap Index, scaling 9-hole rounds to 18-hole equivalents.
 */
function calculateHandicap($player_id) {
    // 1. Fetch the player's last 20 rounds (Accepting both 9 and 18 hole rounds)
    $rows = db_all("
        SELECT
            o.outing_id,
            SUM(s.strokes) AS total_score,
            c.rating,
            c.slope,
            COUNT(s.hole_id) as holes_played
        FROM scores s
        JOIN outing_players op ON s.outing_player_id = op.outing_player_id
        JOIN outings o ON op.outing_id = o.outing_id
        JOIN courses c ON o.course_id = c.course_id
        WHERE op.player_id = ?
        GROUP BY o.outing_id, op.outing_player_id, c.rating, c.slope
        HAVING holes_played IN (9, 18)
        ORDER BY o.play_date DESC, o.outing_id DESC
        LIMIT 20
    ", [(int)$player_id]);

    $differentials = [];
    foreach ($rows as $row) {
        $diff = scoreDifferential($row['total_score'], $row['holes_played'], $row['rating'], $row['slope']);
        $differentials[] = round($diff, 1);
    }

    $num_rounds = count($differentials);

    // You need at least 3 rounds to establish a handicap
    if ($num_rounds < 3) {
        return "N/A (Need " . (3 - $num_rounds) . " more rounds)";
    }

    // Sort differentials from lowest (best) to highest
    sort($differentials);

    // Sliding scale for how many differentials to count
    if ($num_rounds == 3) {
        $calc_diffs = [$differentials[0] - 2.0];
    } elseif ($num_rounds == 4) {
        $calc_diffs = [$differentials[0] - 1.0];
    } elseif ($num_rounds == 5) {
        $calc_diffs = array_slice($differentials, 0, 1);
    } elseif ($num_rounds == 6) {
        $calc_diffs = [($differentials[0] + $differentials[1]) / 2 - 1.0];
    } elseif ($num_rounds >= 7 && $num_rounds <= 8) {
        $calc_diffs = array_slice($differentials, 0, 2);
    } elseif ($num_rounds >= 9 && $num_rounds <= 11) {
        $calc_diffs = array_slice($differentials, 0, 3);
    } elseif ($num_rounds >= 12 && $num_rounds <= 14) {
        $calc_diffs = array_slice($differentials, 0, 4);
    } elseif ($num_rounds >= 15 && $num_rounds <= 16) {
        $calc_diffs = array_slice($differentials, 0, 5);
    } elseif ($num_rounds >= 17 && $num_rounds <= 18) {
        $calc_diffs = array_slice($differentials, 0, 6);
    } elseif ($num_rounds == 19) {
        $calc_diffs = array_slice($differentials, 0, 7);
    } else {
        $calc_diffs = array_slice($differentials, 0, 8); // Lowest 8 of 20
    }

    $index = array_sum($calc_diffs) / count($calc_diffs);

    $formatted_index = round($index, 1);
    if ($formatted_index < 0) {
        return "+" . abs($formatted_index); // Display as a plus handicap
    }

    return number_format($formatted_index, 1);
}
