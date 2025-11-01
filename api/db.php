<?php
require_once __DIR__ . '/logger.php';

function get_db(): PDO {
    $dbPath = __DIR__ . '/../storage/app.sqlite';
    $dir = dirname($dbPath);
    if (!is_dir($dir)) mkdir($dir, 0777, true);

    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');

    log_event(LogLevel::INFO, 'DB opened', ['path' => $dbPath]);
    return $pdo;
}

function init_db(): PDO {
    $pdo = get_db();
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS failed_messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            chat_id TEXT NOT NULL,
            payload_json TEXT NOT NULL,
            error TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
    log_event(LogLevel::INFO, 'DB initialized (failed_messages ensured)');
    return $pdo;
}

function failed_add(PDO $pdo, array $payload, string $chatId, string $error): void {
    $stmt = $pdo->prepare("
        INSERT INTO failed_messages (chat_id, payload_json, error)
        VALUES (:chat_id, :payload_json, :error)
    ");
    $stmt->execute([
        ':chat_id'      => $chatId,
        ':payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
        ':error'        => $error,
    ]);
    log_event(LogLevel::WARNING, 'Failed message saved', [
        'chat_id' => $chatId,
        'error'   => $error,
    ]);
}

function failed_delete(PDO $pdo, int $id): void {
    $stmt = $pdo->prepare("DELETE FROM failed_messages WHERE id = :id");
    $stmt->execute([':id' => $id]);
    log_event(LogLevel::INFO, 'Failed message deleted', ['id' => $id]);
}

function failed_fetch(PDO $pdo, ?int $id = null, int $limit = 50): array {
    if ($id !== null) {
        $stmt = $pdo->prepare("SELECT id, chat_id, payload_json, error, created_at FROM failed_messages WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ? [$row] : [];
    }
    $stmt = $pdo->prepare("SELECT id, chat_id, payload_json, error, created_at FROM failed_messages ORDER BY id ASC LIMIT :lim");
    $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}
