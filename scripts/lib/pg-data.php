<?php

/**
 * PostgreSQL data snapshot without pg_dump/psql (shared hosting often ships
 * client tools older than the server, which pg_dump refuses to work with).
 *
 * Connects with the credentials OJS itself reads from config.inc.php. The
 * snapshot holds the rows of every table and the sequence values; the schema
 * is left to OJS (take a new snapshot after an OJS upgrade). Restoring needs
 * the database user to own the tables (it drops and recreates foreign keys).
 * Links of issues to Gefest projects made since the snapshot survive a restore.
 *
 *   php pg-data.php dump    OJS_DIR FILE.gz
 *   php pg-data.php restore OJS_DIR FILE.gz
 *   php pg-data.php exec    OJS_DIR "SQL"
 *
 * File format (gzip, one JSON value per line):
 *   {"format":"ojs-pgdata-1","sequences":{...}}
 *   {"table":"name","columns":[...]}  followed by one JSON array per row
 */

if ($argc < 4 || !in_array($argv[1], ['dump', 'restore', 'exec'], true)) {
    fwrite(STDERR, "Usage: php pg-data.php dump|restore OJS_DIR FILE.gz | exec OJS_DIR SQL\n");
    exit(1);
}
[, $command, $ojsDir, $arg] = $argv;

require_once $ojsDir . '/lib/pkp/classes/config/ConfigParser.php';
$config = \PKP\config\ConfigParser::readConfig($ojsDir . '/config.inc.php');
$db = $config['database'] ?? [];
$host = (string) ($db['host'] ?? 'localhost');
$port = $db['port'] ?? null;
if (!$port && preg_match('/^(.*):(\d+)$/', $host, $m)) {
    [$host, $port] = [$m[1], $m[2]];
}
$dsn = 'pgsql:host=' . ($host ?: 'localhost') . ';port=' . ($port ?: 5432) . ';dbname=' . $db['name'];
$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM,
];
// PHP 8.4+: PDO::connect() returns Pdo\Pgsql, the PDO::pgsql* methods are deprecated
$pdo = method_exists(PDO::class, 'connect')
    ? PDO::connect($dsn, (string) $db['username'], (string) $db['password'], $options)
    : new PDO($dsn, (string) $db['username'], (string) $db['password'], $options);

// Emptied by a restore, never saved: visitors' (mostly bots') sessions were a
// third of all rows. Everybody is logged out by a reset anyway.
const EMPTY_TABLES = ['sessions'];

$pdo->exec("SET client_encoding TO 'UTF8'");
$pdo->exec('SET client_min_messages TO warning');

function q(string $name): string
{
    return '"' . str_replace('"', '""', $name) . '"';
}

/**
 * Links between issues and their Gefest projects, by context: [contextId => [issueId => state]].
 * The projects live on in Gefest after a reset, so a restore must not forget them.
 */
function gefestLinks(PDO $pdo, array $tables): array
{
    if (!isset($tables['plugin_settings'], $tables['issues'])) {
        return [];
    }
    $links = [];
    foreach ($pdo->query("SELECT context_id, setting_value FROM plugin_settings WHERE plugin_name = 'gefestexportplugin' AND setting_name = 'issues'")->fetchAll() as [$contextId, $json]) {
        $states = json_decode((string) $json, true);
        $links[(int) $contextId] = is_array($states) ? $states : [];
    }
    return $links;
}

/**
 * Put the links from before the restore back over those of the snapshot. Only
 * issues that exist after the restore: the id of any other one can be reused.
 */
function restoreGefestLinks(PDO $pdo, array $tables, array $kept): int
{
    $count = 0;
    $restored = gefestLinks($pdo, $tables);
    $issueExists = $kept ? $pdo->prepare('SELECT 1 FROM issues WHERE issue_id = ? AND journal_id = ?') : null;
    foreach ($kept as $contextId => $states) {
        $merged = $restored[$contextId] ?? [];
        foreach ($states as $issueId => $state) {
            $issueExists->execute([(int) $issueId, $contextId]);
            if (!empty($state['projectId']) && $issueExists->fetchColumn() && ($merged[$issueId] ?? null) !== $state) {
                $merged[$issueId] = $state;
                $count++;
            }
        }
        if ($merged === ($restored[$contextId] ?? [])) {
            continue;
        }
        $sql = isset($restored[$contextId])
            ? "UPDATE plugin_settings SET setting_value = ? WHERE context_id = ? AND plugin_name = 'gefestexportplugin' AND setting_name = 'issues'"
            : "INSERT INTO plugin_settings (setting_value, context_id, plugin_name, setting_name, setting_type) VALUES (?, ?, 'gefestexportplugin', 'issues', 'string')";
        $pdo->prepare($sql)->execute([json_encode((object) $merged, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $contextId]);
    }
    return $count;
}

/** Tables of the current schema. */
function tablesInOrder(PDO $pdo): array
{
    return $pdo->query("SELECT tablename FROM pg_tables WHERE schemaname = current_schema() ORDER BY tablename")->fetchAll(PDO::FETCH_COLUMN);
}

/** A row as one line of COPY's text format. */
function copyLine(array $values): string
{
    foreach ($values as &$v) {
        if ($v === null) {
            $v = '\\N';
        } elseif (is_bool($v)) {
            $v = $v ? 't' : 'f';
        } elseif (is_array($v)) { // bytea
            $v = '\\\\x' . bin2hex(base64_decode($v['$b']));
        } else {
            $v = strtr((string) $v, ['\\' => '\\\\', "\t" => '\\t', "\n" => '\\n', "\r" => '\\r']);
        }
    }
    return implode("\t", $values) . "\n";
}

function encodeValue($v)
{
    if (is_resource($v)) { // bytea
        return ['$b' => base64_encode(stream_get_contents($v))];
    }
    return $v;
}

if ($command === 'exec') {
    echo $pdo->exec($arg), "\n";
    exit(0);
}

if ($command === 'dump') {
    $out = gzopen($arg, 'wb6');
    $pdo->exec('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
    $sequences = [];
    foreach ($pdo->query("SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind = 'S' AND n.nspname = current_schema()")->fetchAll(PDO::FETCH_COLUMN) as $seq) {
        [$last, $called] = $pdo->query('SELECT last_value, is_called FROM ' . q($seq))->fetch();
        $sequences[$seq] = [(int) $last, (bool) $called];
    }
    gzwrite($out, json_encode(['format' => 'ojs-pgdata-1', 'sequences' => $sequences]) . "\n");
    $total = 0;
    foreach (tablesInOrder($pdo) as $table) {
        $columns = $pdo->query("SELECT attname FROM pg_attribute WHERE attrelid = " . $pdo->quote(q($table)) . "::regclass AND attnum > 0 AND NOT attisdropped ORDER BY attnum")->fetchAll(PDO::FETCH_COLUMN);
        gzwrite($out, json_encode(['table' => $table, 'columns' => $columns], JSON_UNESCAPED_UNICODE) . "\n");
        if (in_array($table, EMPTY_TABLES, true)) {
            continue;
        }
        $pdo->exec('DECLARE snap NO SCROLL CURSOR FOR SELECT ' . implode(', ', array_map('q', $columns)) . ' FROM ' . q($table) . ' ORDER BY 1');
        do {
            $rows = $pdo->query('FETCH 2000 FROM snap')->fetchAll();
            foreach ($rows as $row) {
                gzwrite($out, json_encode(array_map('encodeValue', $row), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
            }
            $total += count($rows);
        } while ($rows);
        $pdo->exec('CLOSE snap');
    }
    $pdo->exec('COMMIT');
    gzclose($out);
    echo "$total rows\n";
    exit(0);
}

// restore
$in = gzopen($arg, 'rb');
$header = json_decode((string) gzgets($in), true);
if (($header['format'] ?? '') !== 'ojs-pgdata-1') {
    fwrite(STDERR, "Not an ojs-pgdata snapshot: $arg\n");
    exit(1);
}
$existing = array_flip($pdo->query("SELECT tablename FROM pg_tables WHERE schemaname = current_schema()")->fetchAll(PDO::FETCH_COLUMN));

// first pass: which tables does the snapshot hold
$snapshotTables = [];
while (($line = gzgets($in)) !== false) {
    if (str_starts_with($line, '{"table":')) {
        $snapshotTables[] = json_decode($line, true)['table'];
    }
}
gzrewind($in);
gzgets($in);

// Lock every table before changing anything. The site keeps answering requests
// during a reset, and taking the locks one ALTER TABLE at a time ends in a
// deadlock with them. lock_timeout is shorter than PostgreSQL's deadlock_timeout
// (1 s), so on a conflict it is this script that lets go and tries again.
const LOCK_ATTEMPTS = 90;
$lockSql = 'LOCK TABLE ' . implode(', ', array_map('q', array_keys($existing))) . ' IN ACCESS EXCLUSIVE MODE';
for ($attempt = 1; $existing; $attempt++) {
    $pdo->beginTransaction();
    try {
        $pdo->exec("SET LOCAL lock_timeout = '500ms'");
        $pdo->exec($lockSql);
        $pdo->exec('SET LOCAL lock_timeout = 0');
        if ($attempt > 1) {
            echo "tables locked at attempt $attempt; ";
        }
        break;
    } catch (PDOException $e) {
        $pdo->rollBack();
        // 55P03 lock_not_available, 40P01 deadlock_detected
        if (!in_array($e->getCode(), ['55P03', '40P01'], true)) {
            throw $e;
        }
        if ($attempt >= LOCK_ATTEMPTS) {
            fwrite(STDERR, "The database stayed busy, tables not locked after $attempt attempts; nothing was changed\n");
            exit(1);
        }
        usleep(random_int(500000, 1500000));
    }
}
if (!$pdo->inTransaction()) {
    $pdo->beginTransaction();
}
$keptGefest = gefestLinks($pdo, $existing); // read under the lock, put back before the commit
// The OJS schema has circular foreign keys (submissions <-> publications), so
// rows cannot be loaded table by table in a valid order. The foreign keys are
// dropped for the load and recreated from their own definitions afterwards
// (which also re-checks them), all within one transaction.
$foreignKeys = $pdo->query("SELECT c.relname, k.conname, pg_get_constraintdef(k.oid) FROM pg_constraint k
    JOIN pg_class c ON c.oid = k.conrelid JOIN pg_namespace n ON n.oid = c.relnamespace
    WHERE k.contype = 'f' AND n.nspname = current_schema()")->fetchAll();
foreach ($foreignKeys as [$fkTable, $fkName]) {
    $pdo->exec('ALTER TABLE ' . q($fkTable) . ' DROP CONSTRAINT ' . q($fkName));
}
$truncate = array_values(array_filter($snapshotTables, fn ($t) => isset($existing[$t])));
if ($truncate) {
    $pdo->exec('TRUNCATE ' . implode(', ', array_map('q', $truncate)));
}

$table = null;
$columns = [];
$batch = [];
$total = 0;
$flush = function () use ($pdo, &$table, &$columns, &$batch, &$total) {
    if (!$batch || $table === null) {
        $batch = [];
        return;
    }
    // COPY: several times faster than INSERT, and the site waits meanwhile
    $lines = array_map('copyLine', $batch);
    $fields = implode(', ', array_map('q', $columns));
    if ($pdo instanceof \Pdo\Pgsql) {
        $pdo->copyFromArray(q($table), $lines, "\t", '\\\\N', $fields);
    } else {
        $pdo->pgsqlCopyFromArray(q($table), $lines, "\t", '\\\\N', $fields);
    }
    $total += count($batch);
    $batch = [];
};
$skipped = [];
while (($line = gzgets($in)) !== false) {
    $data = json_decode($line, true);
    if (isset($data['table']) && isset($data['columns'])) {
        $flush();
        $table = isset($existing[$data['table']]) ? $data['table'] : null;
        if (in_array($table, EMPTY_TABLES, true)) { // rows in older snapshots
            $table = null;
        } elseif ($table === null) {
            $skipped[] = $data['table'];
        }
        $columns = $data['columns'];
        continue;
    }
    $batch[] = $data;
    if (count($batch) * max(1, count($columns)) >= 20000) {
        $flush();
    }
}
$flush();
gzclose($in);

foreach ($foreignKeys as [$fkTable, $fkName, $fkDefinition]) {
    $pdo->exec('ALTER TABLE ' . q($fkTable) . ' ADD CONSTRAINT ' . q($fkName) . ' ' . $fkDefinition);
}
foreach ($header['sequences'] as $seq => [$value, $called]) {
    if ($pdo->query("SELECT to_regclass(" . $pdo->quote(q($seq)) . ")")->fetchColumn()) {
        $pdo->query('SELECT setval(' . $pdo->quote(q($seq)) . ', ' . max(1, (int) $value) . ', ' . ($called ? 'true' : 'false') . ')');
    }
}
$keptCount = restoreGefestLinks($pdo, $existing, $keptGefest); // after the sequences: may insert a row
$pdo->commit();
echo "$total rows" . ($keptCount ? "; Gefest links kept: $keptCount" : '') . ($skipped ? '; tables missing in the database, skipped: ' . implode(', ', $skipped) : '') . "\n";
