<?php
/**
 * import.php: loads a "Full backup" JSON file into an empty database (ids are kept).
 * The same import the first-run setup page offers, for when setup is already done.
 *
 *   php bin/import.php <backup.json>
 *
 * In Docker, copy the file into the container first:
 *   docker compose cp golf-tracker-backup.json web:/tmp/backup.json
 *   docker compose exec web php bin/import.php /tmp/backup.json
 */
require __DIR__ . '/_cli.php';

$file = $argv[1] ?? '';
if ($file === '') {
    fwrite(STDERR, "Usage: php bin/import.php <backup.json>\n");
    exit(2);
}
if (!is_readable($file)) {
    fail("Can't read {$file}.");
}
$pdo = cli_db();
try {
    $result = import_backup($pdo, file_get_contents($file));
} catch (Throwable $e) {
    fail($e->getMessage() . ' Nothing was imported.');
}
echo 'Imported ' . import_summary($result) . ".\n";
