<?php
// api/send_request.php
require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');

// .env
$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();

$API_KEY         = $_ENV['BOT_API_KEY']       ?? null;
$CHAT_ID         = $_ENV['TELEGRAM_CHAT_ID']  ?? null;
$APP_ENV         = $_ENV['APP_ENV']           ?? 'prod'; // 'dev' пропускает капчу
$RECAPTCHA_SECRET= $_ENV['RECAPTCHA_SECRET']  ?? '';

if (!$API_KEY || !$CHAT_ID) {
    if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'])) {
        http_response_code(500);
        echo json_encode(['error' => 'BOT_API_KEY или TELEGRAM_CHAT_ID отсутствует'], JSON_UNESCAPED_UNICODE);
    }
}

#отправить запрос боту
function send_message_to_bot(array $payload, string $apiKey): array {
    $url = "https://api.telegram.org/bot{$apiKey}/sendMessage";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json; charset=utf-8'],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $response = curl_exec($ch);
    $errno    = curl_errno($ch);
    $status   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno) return ['ok'=>false,'error'=>"Ошибка соединения (cURL #{$errno})"];
    $json = json_decode($response, true);
    if ($status !== 200 || !($json['ok'] ?? false)) {
        $desc = $json['description'] ?? "HTTP {$status}";
        return ['ok'=>false,'error'=>"Telegram вернул ошибку: {$desc}"];
    }
    return ['ok'=>true];
}

#получение запроса от клиента
function sr_get_request_data(): array {
    $json = file_get_contents('php://input') ?: '';
    $data = json_decode($json, true);

    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(['error' => 'Некорректный JSON'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $errors = [];
    $max_message_len = 2000;

    $name    = trim((string)($data['name'] ?? ''));
    $phone   = trim((string)($data['phone'] ?? ''));
    $email   = trim((string)($data['email'] ?? ''));
    $topic   = trim((string)($data['topic'] ?? ''));
    $message = trim((string)($data['message'] ?? ''));
    $token   = trim((string)($data['token'] ?? ''));

    $errors = [];

    if (!$name) {
        $errors['name'] = 'Имя обязательно';
    }

    if (
        !$phone ||
        !preg_match('/^\+7 \(\d{3}\) \d{3}-\d{2}-\d{2}$/', $phone)
    ) {
        $errors['phone'] = 'Телефон в формате +7 (999) 123-45-67';
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Некорректный email';
    }

    $allowedTopics = ['Общий вопрос', 'Техническая поддержка', 'Продажи'];
    if (!in_array($topic, $allowedTopics, true)) {
        $errors['topic'] = 'Выберите тему из списка';
    }

    if (mb_strlen($message, 'UTF-8') > $max_message_len) {
        $errors['message'] = "Сообщение до {$max_message_len} символов";
    }

    if ($errors) {
        http_response_code(400);
        echo json_encode(['error' => $errors], JSON_UNESCAPED_UNICODE);
        exit;
    }

    return compact('name','phone','email','topic','message','token');
}

#проверить каптчу
function sr_verify_captcha(string $token, string $appEnv, string $secret): bool {
    if ($appEnv === 'dev') {
        log_event(LogLevel::DEBUG, 'Captcha bypassed (dev)');
        return true;
    }
    if (!$secret) {
        log_event(LogLevel::ERROR, 'RECAPTCHA_SECRET not configured');
        return false;
    }
    if (!$token) {
        log_event(LogLevel::WARNING, 'Captcha token missing');
        return false;
    }

    $url  = 'https://www.google.com/recaptcha/api/siteverify';
    $post = http_build_query(['secret' => $secret, 'response' => $token], '', '&');

    $ctx = stream_context_create([
        'http' => [
            'method'  => 'POST',
            'header'  => "Content-type: application/x-www-form-urlencoded\r\n",
            'content' => $post,
            'timeout' => 5,
        ]
    ]);
    $result = @file_get_contents($url, false, $ctx);
    if ($result === false) {
        log_event(LogLevel::ERROR, 'Captcha network error');
        return false;
    }
    $json = json_decode($result, true);
    if (!($json['success'] ?? false)) {
        log_event(LogLevel::WARNING, 'Captcha failed', ['resp' => $json]);
        return false;
    }
    return true;
}

#подготовить полезную нагрузку 
function sr_build_payload_for_bot(string $name, string $phone, string $email, string $topic, string $message, string $chatId): array {
    $escape = fn($t) => preg_replace('/([_*\[\]()~`>#+\-=|{}.!])/', '\\\\$1', $t);
    $text = <<<MSG
*Новый запрос на звонок\!*
──────────────────────────
*Имя:* {$escape($name)}
*Телефон:* `{$escape($phone)}`
*Email:* {$escape($email)}
*Тема:* {$escape($topic)}
*Сообщение:*
{$escape($message)}
MSG;

    return [
        'chat_id' => $chatId,
        'text' => $text,
        'disable_web_page_preview' => true,
        'parse_mode' => 'MarkdownV2',
    ];
}

#основной обработчик
if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'])) {
    try {
        log_event(LogLevel::INFO, 'Submit request received');

        global $API_KEY, $CHAT_ID, $APP_ENV, $RECAPTCHA_SECRET;

        $req = sr_get_request_data();
        log_event(LogLevel::DEBUG, 'Validated request', ['has_token' => (bool)$req['token']]);

        if (!sr_verify_captcha($req['token'], (string)$APP_ENV, (string)$RECAPTCHA_SECRET)) {
            http_response_code(400);
            echo json_encode(['error' => 'captcha_failed'], JSON_UNESCAPED_UNICODE);
            return;
        }

        $payload = sr_build_payload_for_bot($req['name'], $req['phone'], $req['email'], $req['topic'], $req['message'], (string)$CHAT_ID);
        $result  = send_message_to_bot($payload, (string)$API_KEY);

        if (!($result['ok'] ?? false)) {
            $pdo = init_db();
            failed_add($pdo, $payload, (string)$CHAT_ID, $result['error'] ?? 'unknown');
            http_response_code(502);
            echo json_encode(['error' => $result['error'] ?? 'telegram_error'], JSON_UNESCAPED_UNICODE);
            return;
        }

        log_event(LogLevel::INFO, 'Message sent to Telegram');
        echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);

    } catch (Throwable $e) {
        log_event(LogLevel::ERROR, 'Unhandled exception', ['message' => $e->getMessage()]);
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
}
