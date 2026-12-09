<?php
/**
 * backend.php - AJAX/JSON endpoint for the to-do list (todos.php).
 *
 * Actions (all return JSON):
 *   GET  ?action=list                 (todos, each with a nested "subtasks" array)
 *   POST action=add                   todo_name, todo_when, todo_type
 *   POST action=update                id, [todo_name], [todo_when], [todo_type]
 *   POST action=toggle                id, done (0|1)
 *   POST action=delete_done           (deletes every to-do marked done, plus their subtasks)
 *   POST action=add_subtask           todo_id, subtask_name
 *   POST action=update_subtask        id, subtask_name
 *   POST action=update_subtask_priority id, priority (1-5)
 *   POST action=toggle_subtask        id, done (0|1)
 *   POST action=promote_subtask       id
 *
 * Success: {"ok":true, ...}
 * Failure: {"ok":false,"error":{"type","title","message","hint"}}
 *
 * The `subtasks` table must exist (see the CREATE TABLE statement supplied with this update).
 */
declare(strict_types=1);
include __DIR__ . '/db_values.php';


// ---- CONFIGURATION: edit these ------------------------------------------
define('DB_HOST', $db_config_array['DB_HOST']);
define('DB_NAME', $db_config_array['DB_NAME']);
define('DB_USER', $db_config_array['DB_USER']);
define('DB_PASS', $db_config_array['DB_PASS']);
define('DB_CHARSET', $db_config_array['DB_CHARSET']);

// Never let PHP warnings/notices corrupt the JSON output.
ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const WHEN_OPTIONS = [
    'Today', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday',
    'Next Monday', 'Next Tuesday', 'Next Wednesday', 'Next Thursday',
    'Next Friday', 'Next Saturday', 'Next Sunday',
    'Next Weekend', 'Next Month', 'Sold House', 'New PC', '— No day —'
];

const TYPE_OPTIONS = ['normal', 'errand', 'repeating', 'traderdev', 'feature', 'future', 'triage'];

function respond(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $type, string $title, string $message, string $hint = '', int $status = 500): never
{
    respond(['ok' => false, 'error' => [
        'type'    => $type,
        'title'   => $title,
        'message' => $message,
        'hint'    => $hint,
    ]], $status);
}

function row_out(array $r, array $subtasks = []): array
{
    return [
        'id'         => (int)$r['id'],
        'todo_name'  => (string)$r['todo_name'],
        'todo_when'  => $r['todo_when'] === null ? '' : (string)$r['todo_when'],
        'todo_type'  => (string)$r['todo_type'],
        'done'       => (int)$r['done'] === 1,
        'sort_order' => (int)$r['sort_order'],
        'subtasks'   => $subtasks,
    ];
}

function sub_out(array $r): array
{
    return [
        'id'           => (int)$r['id'],
        'todo_id'      => (int)$r['todo_id'],
        'subtask_name' => (string)$r['subtask_name'],
        'done'         => (int)$r['done'] === 1,
        'priority'     => (int)$r['priority'],
        'sort_order'   => (int)$r['sort_order'],
    ];
}

function clean_when(mixed $v): ?string
{
    $v = trim((string)$v);
    if ($v === '') {
        return null;
    }
    if (!in_array($v, WHEN_OPTIONS, true)) {
        fail('validation', 'Invalid day', 'That "when" option is not recognized.', '', 422);
    }
    return $v;
}

function clean_type(mixed $v): string
{
    $v = trim((string)$v);
    if (!in_array($v, TYPE_OPTIONS, true)) {
        fail('validation', 'Invalid type', 'To-do type must be normal, errand, repeating, feature, future or triage.', '', 422);
    }
    return $v;
}

function clean_name(mixed $v, string $label = 'to-do item'): string
{
    $v = trim((string)$v);
    if ($v === '') {
        fail('validation', 'Name required', 'Please enter a name for the ' . $label . '.', '', 422);
    }
    if (mb_strlen($v) > 255) {
        fail('validation', 'Name too long', 'A name can be at most 255 characters.', '', 422);
    }
    return $v;
}

function clean_subtask_priority(mixed $v): int
{
    $priority = filter_var($v, FILTER_VALIDATE_INT);
    if ($priority === false || $priority < 1 || $priority > 5) {
        fail('validation', 'Invalid priority', 'Subtask priority must be an integer from 1 to 5.', '', 422);
    }
    return $priority;
}

function need_id(string $key = 'id'): int
{
    $id = filter_var($_POST[$key] ?? null, FILTER_VALIDATE_INT);
    if ($id === false || $id === null || $id < 1) {
        fail('validation', 'Bad request', 'Missing or invalid item id.', '', 400);
    }
    return $id;
}

$action  = $_REQUEST['action'] ?? '';
$isWrite = ($action !== 'list');

if ($isWrite && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('validation', 'Bad request', 'This action must be sent with POST.', '', 405);
}

// ---- Connect ---------------------------------------------------------------
try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET,
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    error_log('[todos] DB connect failed: ' . $e->getMessage());
    fail(
        'database',
        'Can\'t reach the database',
        'The to-do list could not connect to its MySQL database, so nothing can be loaded or saved right now.',
        'Check that MySQL is running and the credentials at the top of backend.php are correct.'
    );
}

// ---- Handle the request ----------------------------------------------------
try {
    // Created on first use. sort_order is no longer used for display (the UI sorts by todo_when);
    // the column is kept so existing tables keep working.
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS todos (
            id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            todo_name  VARCHAR(255) NOT NULL,
            todo_when  VARCHAR(20)  NULL DEFAULT NULL,
            todo_type  VARCHAR(10)  NOT NULL DEFAULT 'normal',
            done       TINYINT(1)   NOT NULL DEFAULT 0,
            sort_order INT          NOT NULL DEFAULT 0,
            KEY idx_sort (sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    // Upgrade path for tables created before todo_type existed (needs ALTER privilege once).
    // if (!$pdo->query("SHOW COLUMNS FROM todos LIKE 'todo_type'")->fetch()) {
    //     $pdo->exec("ALTER TABLE todos ADD COLUMN todo_type VARCHAR(10) NOT NULL DEFAULT 'normal' AFTER todo_when");
    // }

    // if (!$pdo->query("SHOW COLUMNS FROM subtasks LIKE 'priority'")->fetch()) {
    //     $pdo->exec("ALTER TABLE subtasks ADD COLUMN priority TINYINT UNSIGNED NOT NULL DEFAULT 3 AFTER done");
    // }

    switch ($action) {
        case 'list':
            $rows = $pdo->query('SELECT * FROM todos ORDER BY id ASC')->fetchAll();
            $subs = [];
            foreach ($pdo->query('SELECT * FROM subtasks ORDER BY priority ASC, sort_order ASC, id ASC') as $s) {
                $subs[(int)$s['todo_id']][] = sub_out($s);
            }
            respond(['ok' => true, 'todos' => array_map(
                fn(array $r): array => row_out($r, $subs[(int)$r['id']] ?? []),
                $rows
            )]);

        case 'add':
            $name = clean_name($_POST['todo_name'] ?? '');
            $when = clean_when($_POST['todo_when'] ?? '');
            $type = clean_type($_POST['todo_type'] ?? 'normal');
            $next = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM todos')->fetchColumn();
            $st = $pdo->prepare('INSERT INTO todos (todo_name, todo_when, todo_type, done, sort_order) VALUES (?, ?, ?, 0, ?)');
            $st->execute([$name, $when, $type, $next]);
            $id = (int)$pdo->lastInsertId();
            $row = $pdo->prepare('SELECT * FROM todos WHERE id = ?');
            $row->execute([$id]);
            respond(['ok' => true, 'todo' => row_out($row->fetch())]);

        case 'update':
            $id = need_id();
            $sets = [];
            $args = [];
            if (array_key_exists('todo_name', $_POST)) {
                $sets[] = 'todo_name = ?';
                $args[] = clean_name($_POST['todo_name']);
            }
            if (array_key_exists('todo_when', $_POST)) {
                $sets[] = 'todo_when = ?';
                $args[] = clean_when($_POST['todo_when']);
            }
            if (array_key_exists('todo_type', $_POST)) {
                $sets[] = 'todo_type = ?';
                $args[] = clean_type($_POST['todo_type']);
            }
            if (!$sets) {
                fail('validation', 'Nothing to update', 'No fields were provided.', '', 400);
            }
            $args[] = $id;
            $pdo->prepare('UPDATE todos SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($args);
            respond(['ok' => true]);

        case 'toggle':
            $id   = need_id();
            $done = ((string)($_POST['done'] ?? '0') === '1') ? 1 : 0;
            $pdo->prepare('UPDATE todos SET done = ? WHERE id = ?')->execute([$done, $id]);
            respond(['ok' => true, 'done' => $done === 1]);

        case 'delete_done':
            $pdo->beginTransaction();
            $ids = $pdo->query('SELECT id FROM todos WHERE done = 1')->fetchAll(PDO::FETCH_COLUMN);
            if ($ids) {
                // Explicit subtask delete as well, so this works even if the FK cascade is missing.
                $pdo->exec('DELETE FROM subtasks WHERE todo_id IN (SELECT id FROM todos WHERE done = 1)');
                $pdo->exec('DELETE FROM todos WHERE done = 1');
            }
            $pdo->commit();
            respond(['ok' => true, 'deleted_ids' => array_map('intval', $ids)]);

        case 'add_subtask':
            $tid  = need_id('todo_id');
            $name = clean_name($_POST['subtask_name'] ?? '', 'subtask');
            $chk  = $pdo->prepare('SELECT 1 FROM todos WHERE id = ?');
            $chk->execute([$tid]);
            if (!$chk->fetchColumn()) {
                fail('validation', 'Item not found', 'That to-do no longer exists, so a subtask can\'t be added to it.', 'Reload the list and try again.', 404);
            }
            $nx = $pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM subtasks WHERE todo_id = ?');
            $nx->execute([$tid]);
            $next = (int)$nx->fetchColumn();
            $st = $pdo->prepare('INSERT INTO subtasks (todo_id, subtask_name, done, sort_order) VALUES (?, ?, 0, ?)');
            $st->execute([$tid, $name, $next]);
            $sid = (int)$pdo->lastInsertId();
            $row = $pdo->prepare('SELECT * FROM subtasks WHERE id = ?');
            $row->execute([$sid]);
            respond(['ok' => true, 'subtask' => sub_out($row->fetch())]);

        case 'update_subtask':
            $id   = need_id();
            $name = clean_name($_POST['subtask_name'] ?? '', 'subtask');
            $pdo->prepare('UPDATE subtasks SET subtask_name = ? WHERE id = ?')->execute([$name, $id]);
            respond(['ok' => true]);

        case 'update_subtask_priority':
            $id = need_id();
            $priority = clean_subtask_priority($_POST['priority'] ?? null);
            $pdo->prepare('UPDATE subtasks SET priority = ? WHERE id = ?')->execute([$priority, $id]);
            respond(['ok' => true, 'priority' => $priority]);

        case 'toggle_subtask':
            $id   = need_id();
            $done = ((string)($_POST['done'] ?? '0') === '1') ? 1 : 0;
            $pdo->prepare('UPDATE subtasks SET done = ? WHERE id = ?')->execute([$done, $id]);
            respond(['ok' => true, 'done' => $done === 1]);

        case 'promote_subtask':
            $id = need_id();
            $pdo->beginTransaction();
            $st = $pdo->prepare(
                'SELECT s.subtask_name, s.done, t.todo_when, t.todo_type
                 FROM subtasks s
                 JOIN todos t ON t.id = s.todo_id
                 WHERE s.id = ?
                 FOR UPDATE'
            );
            $st->execute([$id]);
            $subtask = $st->fetch();
            if (!$subtask) {
                fail('validation', 'Item not found', 'That subtask no longer exists, so it can\'t be converted.', 'Reload the list and try again.', 404);
            }
            $next = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM todos')->fetchColumn();
            $insert = $pdo->prepare(
                'INSERT INTO todos (todo_name, todo_when, todo_type, done, sort_order) VALUES (?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $subtask['subtask_name'],
                $subtask['todo_when'],
                $subtask['todo_type'],
                (int)$subtask['done'],
                $next,
            ]);
            $todoId = (int)$pdo->lastInsertId();
            $pdo->prepare('DELETE FROM subtasks WHERE id = ?')->execute([$id]);
            $pdo->commit();
            $row = $pdo->prepare('SELECT * FROM todos WHERE id = ?');
            $row->execute([$todoId]);
            respond(['ok' => true, 'todo' => row_out($row->fetch())]);

        default:
            fail('validation', 'Unknown action', 'The requested action does not exist.', '', 400);
    }
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[todos] DB error during "' . $action . '": ' . $e->getMessage());

    // Most likely cause right after this update: the subtasks table hasn't been created yet.
    if ((string)$e->getCode() === '42S02' && stripos($e->getMessage(), 'subtasks') !== false) {
        fail(
            'database',
            'Subtasks table is missing',
            'The database has no "subtasks" table yet, so the list can\'t be loaded or saved.',
            'Run the CREATE TABLE subtasks statement in MySQL, then reload.'
        );
    }
    if ($isWrite) {
        fail(
            'database',
            'Your change wasn\'t saved',
            'The database reported a problem while saving, so this change was not stored.',
            'Please try again. If it keeps happening, check the MySQL server and table permissions.'
        );
    }
    fail(
        'database',
        'Couldn\'t load your to-dos',
        'The database reported a problem while reading your list.',
        'Please try again. If it keeps happening, check the MySQL server and table permissions.'
    );
} catch (Throwable $e) {
    error_log('[todos] Unexpected error: ' . $e->getMessage());
    fail('server', 'Something went wrong', 'An unexpected error occurred on the server.', 'Please try again.');
}
