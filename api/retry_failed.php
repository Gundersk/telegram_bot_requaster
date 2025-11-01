<?php
// api/retry_failed.php
require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/send_request.php';

header('Content-Type: application/json; charset=utf-8');

$apiKey = $_ENV['BOT_API_KEY'] ?? null;
if (!$apiKey) {
    http_response_code(500);
    echo json_encode(['error' => 'BOT_API_KEY отсутствует'], JSON_UNESCAPED_UNICODE);
    exit;
}

// query params
$id      = isset($_GET['id'])      ? (int)$_GET['id'] : null;   
$limit   = isset($_GET['limit'])   ? max(1, (int)$_GET['limit']) : 50;
$dryRun  = isset($_GET['dry_run']);
$verbose = isset($_GET['verbose']);

$pdo = init_db();

$rows = failed_fetch($pdo, $id, $limit);
if ($id && !$rows) {
    echo json_encode(['ok' => false, 'error' => "Запись id=$id не найдена"], JSON_UNESCAPED_UNICODE);
    exit;
}

$sentIds = [];
$fail    = [];
$preview = [];

foreach ($rows as $row) {
    $payload = json_decode($row['payload_json'] ?? '', true);

    if (!is_array($payload)) {
        failed_delete($pdo, (int)$row['id']);
        log_event(LogLevel::ERROR, 'Corrupt payload_json removed', ['id' => $row['id']]);
        continue;
    }

    if (!isset($payload['chat_id']) || !$payload['chat_id']) {
        $payload['chat_id'] = $row['chat_id'];
    }

    if ($dryRun) {
        $preview[] = [
            'id'      => (int)$row['id'],
            'chat_id' => $row['chat_id'],
            'size'    => strlen($row['payload_json']),
            'created' => $row['created_at'],
        ];
        continue;
    }

    $res = send_message_to_bot($payload, (string)$apiKey);
    if ($res['ok'] ?? false) {
        failed_delete($pdo, (int)$row['id']);
        log_event(LogLevel::INFO, 'Retry success', ['id' => $row['id']]);
        $sentIds[] = (int)$row['id'];
    } else {
        $err = $res['error'] ?? 'unknown';
        log_event(LogLevel::WARNING, 'Retry failed', ['id' => $row['id'], 'error' => $err]);
        if ($verbose) $fail[] = ['id' => (int)$row['id'], 'error' => $err];
    }
}

$out = ['ok' => true];
if ($dryRun) {
    $out['dry_run']    = true;
    $out['candidates'] = count($rows);
    $out['preview']    = $preview;
} else {
    $out['sent_count'] = count($sentIds);
    $out['sent_ids']   = $sentIds;
    if ($verbose) $out['failed'] = $fail;
}

echo json_encode($out, JSON_UNESCAPED_UNICODE);
