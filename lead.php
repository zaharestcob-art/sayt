<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$config = require __DIR__ . '/config.php';

function respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function clean(string $value, int $maxLength = 300): string
{
    $value = trim($value);
    $value = str_replace(["\0", "\r"], '', $value);
    if (mb_strlen($value) > $maxLength) {
        $value = mb_substr($value, 0, $maxLength);
    }
    return $value;
}

function digits(string $value): string
{
    return preg_replace('/\D+/', '', $value) ?? '';
}

function logLeadError(array $config, string $message): void
{
    $path = $config['lead_log_path'] ?? (__DIR__ . '/leads/lead-errors.log');
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents($path, '[' . date('c') . '] ' . $message . PHP_EOL, FILE_APPEND);
}

function ensureStorage(array $config): PDO
{
    $path = $config['lead_storage_path'] ?? (__DIR__ . '/leads/leads.sqlite');
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE IF NOT EXISTS leads (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        created_at TEXT NOT NULL,
        name TEXT NOT NULL,
        phone TEXT NOT NULL,
        message TEXT,
        form_type TEXT,
        source_page TEXT,
        calc_depth REAL,
        calc_rate REAL,
        calc_total REAL,
        ip TEXT,
        user_agent TEXT,
        status TEXT DEFAULT "new"
    )');
    return $pdo;
}

function appendCsv(array $config, array $lead): void
{
    $path = $config['lead_csv_path'] ?? (__DIR__ . '/leads/leads.csv');
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $exists = file_exists($path);
    $fp = @fopen($path, 'a');
    if ($fp === false) {
        throw new RuntimeException('CSV file is not writable');
    }
    if (!$exists) {
        fputcsv($fp, ['created_at', 'name', 'phone', 'message', 'form_type', 'source_page', 'calc_depth', 'calc_rate', 'calc_total', 'ip']);
    }
    fputcsv($fp, [
        $lead['created_at'],
        $lead['name'],
        $lead['phone'],
        $lead['message'],
        $lead['form_type'],
        $lead['source_page'],
        $lead['calc_depth'],
        $lead['calc_rate'],
        $lead['calc_total'],
        $lead['ip'],
    ]);
    fclose($fp);
}

function verifySmartCaptcha(array $config, string $token, string $ip): void
{
    if (empty($config['smartcaptcha_enabled'])) {
        return;
    }
    $secret = trim((string)($config['smartcaptcha_secret_key'] ?? ''));
    if ($secret === '') {
        return;
    }
    if ($token === '') {
        throw new RuntimeException('Подтвердите, что вы не робот.');
    }
    $body = http_build_query([
        'secret' => $secret,
        'token' => $token,
        'ip' => $ip,
    ]);
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => $body,
            'timeout' => 10,
        ],
    ]);
    $result = @file_get_contents('https://smartcaptcha.yandexcloud.net/validate', false, $context);
    if ($result === false) {
        throw new RuntimeException('Не удалось проверить капчу. Попробуйте позже.');
    }
    $json = json_decode($result, true);
    if (!is_array($json) || ($json['status'] ?? '') !== 'ok') {
        throw new RuntimeException('Проверка капчи не пройдена.');
    }
}

function sendEmail(array $config, array $lead): void
{
    $recipient = trim((string)($config['recipient_email'] ?? ''));
    if ($recipient === '') {
        throw new RuntimeException('recipient_email is empty');
    }

    $lines = [
        'Новая заявка с сайта',
        'Дата: ' . $lead['created_at'],
        'Имя: ' . $lead['name'],
        'Телефон: ' . $lead['phone'],
        'Сообщение: ' . ($lead['message'] !== '' ? $lead['message'] : '-'),
        'Форма: ' . ($lead['form_type'] !== '' ? $lead['form_type'] : '-'),
        'Страница: ' . ($lead['source_page'] !== '' ? $lead['source_page'] : '-'),
    ];
    if ($lead['calc_depth'] !== null) {
        $lines[] = 'Глубина (м): ' . $lead['calc_depth'];
        $lines[] = 'Цена за метр (₽): ' . $lead['calc_rate'];
        $lines[] = 'Предварительный итог (₽): ' . $lead['calc_total'];
    }
    $text = implode("\n", $lines);

    $subject = '=?UTF-8?B?' . base64_encode((string)($config['mail_subject'] ?? 'Новая заявка с сайта')) . '?=';
    $from = trim((string)($config['from_email'] ?? $recipient));
    $headers = "From: {$from}\r\nReply-To: {$from}\r\nContent-Type: text/plain; charset=UTF-8\r\n";
    $ok = @mail($recipient, $subject, $text, $headers);
    if (!$ok) {
        throw new RuntimeException('mail() failed');
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['ok' => false, 'error' => 'Метод не поддерживается.']);
}

$name = clean((string)($_POST['name'] ?? ''), 120);
$phone = clean((string)($_POST['phone'] ?? ''), 40);
$message = clean((string)($_POST['message'] ?? ''), (int)($config['max_message_length'] ?? 2000));
$formType = clean((string)($_POST['form_type'] ?? 'contact'), 60);
$sourcePage = clean((string)($_POST['source_page'] ?? ''), 500);
$company = clean((string)($_POST['company'] ?? ''), 120);
$consent = (string)($_POST['consent'] ?? '');
$startedAt = (int)($_POST['started_at'] ?? 0);
$captchaToken = clean((string)($_POST['smart-token'] ?? ''), 4000);
$calcDepthRaw = $_POST['calc_depth'] ?? '';
$calcRateRaw = $_POST['calc_rate'] ?? '';
$calcTotalRaw = $_POST['calc_total'] ?? '';

if ($company !== '') {
    respond(200, ['ok' => true]);
}

if ($name === '' || mb_strlen($name) < 2) {
    respond(422, ['ok' => false, 'error' => 'Укажите имя.']);
}

$phoneDigits = digits($phone);
if ($phoneDigits === '' || strlen($phoneDigits) < 10) {
    respond(422, ['ok' => false, 'error' => 'Укажите корректный телефон.']);
}

if ($consent !== 'on' && $consent !== '1' && $consent !== 'true') {
    respond(422, ['ok' => false, 'error' => 'Необходимо согласие на обработку персональных данных.']);
}

$minSeconds = (int)($config['min_submit_seconds'] ?? 3);
if ($startedAt > 0 && (time() - $startedAt) < $minSeconds) {
    respond(422, ['ok' => false, 'error' => 'Пожалуйста, заполните форму внимательно и отправьте ещё раз.']);
}

$ip = clean((string)($_SERVER['REMOTE_ADDR'] ?? ''), 64);
try {
    verifySmartCaptcha($config, $captchaToken, $ip);
} catch (Throwable $e) {
    respond(422, ['ok' => false, 'error' => $e->getMessage()]);
}

$calcDepth = ($calcDepthRaw === '' || $calcDepthRaw === null) ? null : (float)$calcDepthRaw;
$calcRate = ($calcRateRaw === '' || $calcRateRaw === null) ? null : (float)$calcRateRaw;
$calcTotal = ($calcTotalRaw === '' || $calcTotalRaw === null) ? null : (float)$calcTotalRaw;

$lead = [
    'created_at' => date('Y-m-d H:i:s'),
    'name' => $name,
    'phone' => $phone,
    'message' => $message,
    'form_type' => $formType,
    'source_page' => $sourcePage,
    'calc_depth' => $calcDepth,
    'calc_rate' => $calcRate,
    'calc_total' => $calcTotal,
    'ip' => $ip,
    'user_agent' => clean((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 500),
];

try {
    $pdo = ensureStorage($config);
    $stmt = $pdo->prepare('INSERT INTO leads (created_at, name, phone, message, form_type, source_page, calc_depth, calc_rate, calc_total, ip, user_agent, status)
        VALUES (:created_at, :name, :phone, :message, :form_type, :source_page, :calc_depth, :calc_rate, :calc_total, :ip, :user_agent, :status)');
    $stmt->execute([
        ':created_at' => $lead['created_at'],
        ':name' => $lead['name'],
        ':phone' => $lead['phone'],
        ':message' => $lead['message'],
        ':form_type' => $lead['form_type'],
        ':source_page' => $lead['source_page'],
        ':calc_depth' => $lead['calc_depth'],
        ':calc_rate' => $lead['calc_rate'],
        ':calc_total' => $lead['calc_total'],
        ':ip' => $lead['ip'],
        ':user_agent' => $lead['user_agent'],
        ':status' => 'new',
    ]);
    appendCsv($config, $lead);
} catch (Throwable $e) {
    logLeadError($config, 'storage: ' . $e->getMessage());
    respond(500, ['ok' => false, 'error' => 'Не удалось сохранить заявку. Попробуйте позже.']);
}

try {
    sendEmail($config, $lead);
} catch (Throwable $e) {
    logLeadError($config, 'mail: ' . $e->getMessage());
}

respond(200, ['ok' => true, 'message' => 'Заявка отправлена. Мы свяжемся с вами в ближайшее время.']);
