<?php
// health.php: used by Docker's HEALTHCHECK every minute. Prints "ok" if PHP and the
// database answer. Starts no session, so it leaves nothing behind in /data/sessions.
require __DIR__ . '/../includes/bootstrap.php';
header('Content-Type: text/plain');
header('Cache-Control: no-store');
echo $pdo->query('SELECT 1')->fetchColumn() == 1 ? 'ok' : 'error';
