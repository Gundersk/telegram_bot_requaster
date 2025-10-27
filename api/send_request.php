<?php

require __DIR__ . '/../vendor/autoload.php';

header('Content-Type: application/json; charset=utf-8');

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..'); 
$dotenv->load(); 

$apiKey = $_ENV['BOT_API_KEY'] ?? null;  
$chatId = $_ENV['TELEGRAM_CHAT_ID'] ?? null;
if(!$apiKey){
    http_response_code(500);
    echo json_encode(['error' => 'BOT_API_KEY не найден в окружении/.env'], JSON_UNESCAPED_UNICODE);
    exit;
}
if(!$chatId){
    http_response_code(500);
    echo json_encode(['error' => 'TELEGRAM_CHAT_ID не найден в окружении/.env'], JSON_UNESCAPED_UNICODE);
    exit;
}


function get_request_data(){
    $json = file_get_contents('php://input') ?? '';
    $data = json_decode($json, true);

    $errors = [];
    $max_message_len = 2000;

    if(!is_array($data)){
        http_response_code(400);
        echo json_encode(['error' => 'Некорректный ввод'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $name = trim((string)($data['name'] ?? ''));
    $phone = trim((string)($data['phone'] ?? ''));
    $email = trim((string)($data['email'] ?? ''));
    $topic = trim((string)($data['topic'] ?? ''));
    $message = trim((string)($data['message'] ?? ''));

    if(!$name){
        $errors['name'] = 'Имя обязательно';
    }
    if(!$phone || !preg_match('/^\+7 \(\d{3}\) \d{3}-\d{2}-\d{2}$/', $phone)){
        $errors['phone'] = 'Некорректный телефон';
    }
    if(!filter_var($email, FILTER_VALIDATE_EMAIL)){
        $errors['email'] = 'Некорректный email';
    }
    if(!$topic){
        $errors['topic'] = 'Тема обращения обязательна';
    }
    if (mb_strlen($message, 'UTF-8') > $max_message_len) {
        $errors['message'] = "Сообщение слишком длинное (до $max_message_len символов)";
    }

    if($errors){
        http_response_code(400);
        echo json_encode(['error' => $errors], JSON_UNESCAPED_UNICODE);
        exit;
    }

    else return [
        'name' => $name,
        'phone' => $phone,
        'email' => $email,
        'topic' => $topic,
        'message' => $message
    ];

}


function build_payload_for_bot($name, $phone, $email, $topic, $message, $chatId){
    $escape = fn($t) => preg_replace('/([_*\[\]()~`>#+\-=|{}.!])/', '\\\\$1', $t);
    $text = <<<MESSAGE
*Новый запрос на звонок\!*
──────────────────────────
*Имя:* {$escape($name)}
*Телефон:* `{$escape($phone)}`
*Email:* {$escape($email)}
*Тема:* {$escape($topic)}
*Сообщение:*
{$escape($message)}
MESSAGE;
    return [
        'chat_id' => $chatId,
        'text' => $text,
        'disable_web_page_preview' => true,
        'parse_mode' => 'MarkdownV2'
    ];
    


}

function send_message_to_bot(array $payload, string $apiKey){
    $url = "https://api.telegram.org/bot{$apiKey}/sendMessage";

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10
        
    ]);

    $responce = curl_exec($ch);
    $errno = curl_errno($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if($errno){
        return[
            'ok'    => false,
            'error' => "Ошибка соединения с Telegram (cURL #{$errno})"
        ];
    }

    $json = json_decode($responce, true);

    if ($status !== 200 || !($json['ok'] ?? false)) {
        $desc = $json['description'] ?? "HTTP {$status}";
        return [
            'ok'    => false,
            'error' => "Telegram вернул ошибку: {$desc}"
        ];
    }

    return [
        'ok'      => true
    ];


}


try{
    $requestData = get_request_data();
    $payload = build_payload_for_bot($requestData['name'], $requestData['phone'], $requestData['email'], $requestData['topic'], $requestData['message'], $chatId);
    $result = send_message_to_bot($payload, $apiKey);
    if (!($result['ok'] ?? false)) {
        http_response_code(502);
        echo json_encode(['error' => $result['error']], JSON_UNESCAPED_UNICODE);
        return;
    }

    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    return;

}catch(Throwable $e){
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}


