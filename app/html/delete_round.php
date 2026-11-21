<?php
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// Only allow this script to run if it receives a POST request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['outing_id'])) {
    $outing_id = (int)$_POST['outing_id'];

    // Everything for this round goes in one transaction, so a failure can't leave half a round
    $pdo->beginTransaction();
    try {
        // 1. Delete associated scores first (preventing orphaned data)
        db_exec("DELETE FROM scores WHERE outing_player_id IN (SELECT outing_player_id FROM outing_players WHERE outing_id = ?)", [$outing_id]);

        // 2. Delete the players linked to this specific outing
        db_exec("DELETE FROM outing_players WHERE outing_id = ?", [$outing_id]);

        // 3. Finally, delete the outing itself
        db_exec("DELETE FROM outings WHERE outing_id = ?", [$outing_id]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log("delete_round: " . $e->getMessage());
        die("Error deleting round. Nothing was deleted.");
    }

    // Send the user back to the dashboard with a success message in the URL
    header("Location: index.php?msg=deleted");
    exit;
} else {
    die("Invalid request.");
}
?>
