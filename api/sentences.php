<?php
header('Content-Type: application/json');

$pdo = new PDO(
    'mysql:host=localhost;dbname=skwazlwj_notesync;charset=utf8',
    'skwazlwj',
    'z7PXBkkJ4JYE',
    [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ]
);



// Determine which table we're working with.
// GET  → ?type=books|amazon  (default: sentences)
// POST → body JSON includes "type": "books"|"amazon"  (default: sentences)

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $type = $_GET['type'] ?? 'sentences';
    $action = $_GET['action'] ?? 'list';
    if ($type === 'sentences' && $action === 'archived') {
        $stmt = $pdo->prepare(
            "SELECT id, text FROM basics_sentences
             WHERE COALESCE(archived, 0) = 1
             ORDER BY sort_order LIMIT 10"
        );
        $stmt->execute();
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        exit;
    }

} else {
    $body = json_decode(file_get_contents('php://input'), true);
    $type = $body['type'] ?? 'sentences';
}

if ($type === 'books') {
    $table = 'book_lines';
} elseif ($type === 'amazon') {
    $table = 'amazon_list';
} else {
    $table = 'basics_sentences';
}




/* ── GET: return all rows ordered by sort_order ── */
if ($method === 'GET') {
    if ( $table === 'book_lines' ) {
      $limit = 7; // Limit to 6 rows for performance
    } else {
      $limit = 10; // No limit for sentences
    }

    $where = $table === 'basics_sentences'
        ? ' WHERE COALESCE(archived, 0) = 0'
        : '';
    $stmt = $pdo->prepare("SELECT id, text FROM `$table`$where ORDER BY sort_order LIMIT $limit");
    $stmt->execute();
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

/* ── POST: archived or update a single row ── */
if ($method === 'POST') {
    $action = $body['action'] ?? 'update';
    $text   = isset($body['text']) ? trim($body['text']) : '';

    if ($action === 'archived') {
        if ($type !== 'sentences' || $text === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Missing text']);
            exit;
        }

        $stmt = $pdo->prepare("INSERT INTO basics_sentences (text, archived) VALUES (?, 1)");
        $ok   = $stmt->execute([$text]);
        echo json_encode(['success' => $ok, 'id' => (int)$pdo->lastInsertId()]);
        exit;
    }

    if ($action === 'replace') {
        $id = isset($body['id']) ? (int)$body['id'] : 0;
        $archivedId = isset($body['archivedId']) ? (int)$body['archivedId'] : 0;

        if ($type !== 'sentences' || !$id || !$archivedId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Missing sentence ids']);
            exit;
        }

        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                "SELECT sort_order FROM basics_sentences
                 WHERE id = ? AND COALESCE(archived, 0) = 0"
            );
            $stmt->execute([$id]);
            $current = $stmt->fetch(PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare(
                "SELECT text FROM basics_sentences
                 WHERE id = ? AND COALESCE(archived, 0) = 1"
            );
            $stmt->execute([$archivedId]);
            $archived = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$current || !$archived) {
                throw new RuntimeException('Sentence not found');
            }

            $stmt = $pdo->prepare(
                "INSERT INTO basics_sentences (text, archived, sort_order)
                 VALUES (?, 0, ?)"
            );
            $stmt->execute([$archived['text'], $current['sort_order']]);
            $newId = (int)$pdo->lastInsertId();

            $stmt = $pdo->prepare("DELETE FROM basics_sentences WHERE id = ?");
            $stmt->execute([$id]);

            $stmt = $pdo->prepare("DELETE FROM basics_sentences WHERE id = ?");
            $stmt->execute([$archivedId]);

            $pdo->commit();
            echo json_encode([
                'success' => true,
                'id' => $newId,
                'text' => $archived['text']
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    $id   = isset($body['id'])   ? (int)$body['id']          : 0;

    if (!$id || $text === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Missing id or text']);
        exit;
    }

    $stmt = $pdo->prepare("UPDATE `$table` SET text = ? WHERE id = ?");
    $ok   = $stmt->execute([$text, $id]);
    echo json_encode(['success' => $ok]);
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => 'Method not allowed']);