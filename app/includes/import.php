<?php
/**
 * import.php
 *
 * Loads a "Full backup" JSON file (Export page, from this app or the original MySQL
 * version) into an empty database. Ids are kept, so every round, score and hole stays
 * linked exactly as before. All or nothing: any problem rolls the whole import back.
 *
 * Backup format: {"app": "Golf Tracker", "exported_at": "...", "tables": {"players": [rows], ...}}
 */

/** Tables in insert order (parents first), with each column and how to read it. */
const IMPORT_TABLES = [
    'players'        => ['player_id' => 'id', 'name' => 'text', 'email' => 'text?'],
    'courses'        => ['course_id' => 'id', 'name' => 'text', 'location' => 'text?', 'rating' => 'real?', 'slope' => 'int?'],
    'holes'          => ['hole_id' => 'id', 'course_id' => 'int', 'hole_number' => 'int', 'par' => 'int', 'yardage' => 'int?'],
    'outings'        => ['outing_id' => 'id', 'course_id' => 'int', 'play_date' => 'date'],
    'outing_players' => ['outing_player_id' => 'id', 'outing_id' => 'int', 'player_id' => 'int'],
    'scores'         => ['score_id' => 'id', 'outing_player_id' => 'int', 'hole_id' => 'int', 'strokes' => 'int?', 'putts' => 'int?', 'fir' => 'int?', 'gir' => 'int?'],
];

/** True if no golf data has been entered yet (accounts don't count). */
function golf_data_is_empty(PDO $pdo) {
    foreach (array_keys(IMPORT_TABLES) as $table) {
        if ((int)$pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn() > 0) {
            return false;
        }
    }
    return true;
}

/** Converts one value from the backup to its column's type, or throws with a readable reason. */
function import_value($value, $kind, $where) {
    $optional = str_ends_with($kind, '?');
    $kind = rtrim($kind, '?');
    if ($value === null || $value === '') {
        if ($optional) {
            return null;
        }
        throw new RuntimeException("{$where} is empty, but it's required.");
    }
    switch ($kind) {
        case 'id':
        case 'int':
            if (is_bool($value)) {
                return (int)$value;
            }
            if (!is_numeric($value) || (float)$value != (int)$value) {
                throw new RuntimeException("{$where} should be a whole number, not " . json_encode($value) . '.');
            }
            return (int)$value;
        case 'real':
            if (!is_numeric($value)) {
                throw new RuntimeException("{$where} should be a number, not " . json_encode($value) . '.');
            }
            return (float)$value;
        case 'date':
            $text = substr((string)$value, 0, 10); // a DATETIME like "2024-05-01 00:00:00" keeps its date
            $date = DateTime::createFromFormat('Y-m-d', $text);
            if (!$date || $date->format('Y-m-d') !== $text) {
                throw new RuntimeException("{$where} should be a date like 2024-05-31, not " . json_encode($value) . '.');
            }
            return $text;
        default: // text
            if (!is_scalar($value)) {
                throw new RuntimeException("{$where} should be text.");
            }
            return (string)$value;
    }
}

/**
 * Imports a backup (the file's JSON text) into $pdo, whose golf tables must be empty.
 * Returns ['counts' => [table => rows], 'ignored_columns' => [table => [names]]].
 * Throws RuntimeException with a message that's safe to show; nothing is saved then.
 * Joins the caller's transaction if one is open, otherwise runs in its own.
 */
function import_backup(PDO $pdo, $json_text) {
    $data = json_decode($json_text, true);
    if (!is_array($data)) {
        throw new RuntimeException("That file isn't valid JSON. Use the \"Full backup\" file from the Export page.");
    }
    if (!isset($data['tables']) || !is_array($data['tables'])) {
        throw new RuntimeException("That JSON file isn't a Golf Tracker backup (it has no \"tables\"). Use the \"Full backup\" file from the Export page.");
    }
    if (!golf_data_is_empty($pdo)) {
        throw new RuntimeException('This database already has golf data. A backup can only be imported into an empty database.');
    }

    $own_transaction = !$pdo->inTransaction();
    if ($own_transaction) {
        $pdo->beginTransaction();
    }
    try {
        $counts = [];
        $ignored = [];
        foreach (IMPORT_TABLES as $table => $columns) {
            $rows = $data['tables'][$table] ?? [];
            if (!is_array($rows) || ($rows && array_is_list($rows) === false)) {
                throw new RuntimeException("The backup's \"{$table}\" table isn't a list of rows.");
            }
            $names = array_keys($columns);
            $stmt = $pdo->prepare("INSERT INTO {$table} (" . implode(', ', $names) . ') VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')');
            foreach ($rows as $n => $row) {
                if (!is_array($row)) {
                    throw new RuntimeException("Row " . ($n + 1) . " of \"{$table}\" isn't an object.");
                }
                $id_column = $names[0];
                $label = "{$table} row " . (isset($row[$id_column]) && is_scalar($row[$id_column]) ? "{$id_column} " . $row[$id_column] : '#' . ($n + 1));
                $values = [];
                foreach ($columns as $column => $kind) {
                    $values[] = import_value($row[$column] ?? null, $kind, "In {$label}, {$column}");
                }
                foreach (array_diff(array_keys($row), $names) as $extra) {
                    $ignored[$table][$extra] = true;
                }
                try {
                    $stmt->execute($values);
                } catch (PDOException $e) {
                    $reason = stripos($e->getMessage(), 'FOREIGN KEY') !== false ? 'it points to a row that isn\'t in the backup'
                        : (stripos($e->getMessage(), 'UNIQUE') !== false ? 'it duplicates another row' : $e->getMessage());
                    throw new RuntimeException("Couldn't import {$label}: {$reason}.");
                }
            }
            $counts[$table] = count($rows);
        }
        if ($own_transaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($own_transaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'counts' => $counts,
        'ignored_columns' => array_map('array_keys', $ignored),
    ];
}

/** One-line summary of an import result, e.g. "4 players, 3 courses, ...". */
function import_summary(array $result) {
    $labels = ['players' => 'players', 'courses' => 'courses', 'holes' => 'holes', 'outings' => 'rounds', 'outing_players' => 'round entries', 'scores' => 'hole scores'];
    $parts = [];
    foreach ($result['counts'] as $table => $n) {
        $parts[] = "{$n} {$labels[$table]}";
    }
    $text = implode(', ', $parts);
    foreach ($result['ignored_columns'] as $table => $columns) {
        $text .= ". Ignored unknown column(s) in {$table}: " . implode(', ', $columns);
    }
    return $text;
}
