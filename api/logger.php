<?php
enum LogLevel: string {
    case INFO='INFO'; case WARNING='WARNING'; case ERROR='ERROR'; case DEBUG='DEBUG';
}
function log_event(LogLevel $level, string $message, array $context = []): void {
    $logDir = __DIR__ . '/../logs';
    if (!is_dir($logDir)) mkdir($logDir, 0777, true);
    $file = $logDir . '/app.log';
    $time = date('Y-m-d H:i:s');
    $ctx  = $context ? json_encode($context, JSON_UNESCAPED_UNICODE) : '';
    file_put_contents($file, "[$time] [{$level->value}] $message".($ctx?" $ctx":"")."\n", FILE_APPEND);
}
