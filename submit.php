<?php
declare(strict_types=1);

/*
 * CareMint form mailer. The page posts the summary of a submitted form here
 * and it is emailed to Pharmint through Resend. Nothing is stored.
 *
 * Environment:
 *   RESEND_API_KEY, MAIL_FROM, MAIL_TO (comma separated)
 *   RECAPTCHA_SECRET     optional; when set, a valid token is required
 *   RECAPTCHA_MIN_SCORE  optional, reCAPTCHA v3 only, default 0.5
 */

const SUBJECTS = [
    'donation' => 'Donation offer',
    'bulk' => 'Stock list',
    'request' => 'Request',
    'recall' => 'Recall report',
];
const MAX_BODY = 200000;
const MAX_TEXT = 150000;
const PER_VISITOR = [5, 600];   // sends allowed per window (seconds) from one address
const OVERALL = [60, 3600];     // sends allowed per window across all visitors

function respond(int $status, string $error = ''): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    echo json_encode($error === '' ? ['ok' => true] : ['ok' => false, 'error' => $error]);
    exit;
}

/** Sliding window counter kept in the temp directory. */
function allow(string $bucket, int $limit, int $window): bool
{
    $handle = fopen(sys_get_temp_dir() . '/caremint-' . hash('sha256', $bucket), 'c+');
    if ($handle === false || !flock($handle, LOCK_EX)) {
        return true;
    }
    $now = time();
    $seen = json_decode(stream_get_contents($handle) ?: '[]', true);
    $seen = array_values(array_filter(
        is_array($seen) ? $seen : [],
        static fn ($at) => is_int($at) && $at > $now - $window
    ));
    $allowed = count($seen) < $limit;
    if ($allowed) {
        $seen[] = $now;
    }
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($seen));
    flock($handle, LOCK_UN);
    fclose($handle);

    return $allowed;
}

/** @return array{0:int,1:array} HTTP status and decoded JSON body */
function http_post(string $url, array $headers, string $body): array
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ]);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $decoded = is_string($response) ? json_decode($response, true) : null;

    return [$status, is_array($decoded) ? $decoded : []];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, 'method');
}
if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
    respond(415, 'type');
}

// Browsers send Origin on every POST; it has to be the site itself.
$host = strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]);
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && strtolower((string) parse_url($origin, PHP_URL_HOST)) !== $host) {
    respond(403, 'origin');
}

$raw = (string) file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
if (strlen($raw) > MAX_BODY) {
    respond(413, 'size');
}
$input = json_decode($raw, true);
if (!is_array($input)) {
    respond(400, 'invalid');
}

$type = is_string($input['type'] ?? null) ? $input['type'] : '';
$text = is_string($input['text'] ?? null) ? $input['text'] : '';
// Drops control characters except newline and tab; null means the text is not valid UTF-8.
$text = preg_replace('/[^\P{C}\n\t]/u', '', str_replace(["\r\n", "\r"], "\n", $text));
$text = trim((string) $text);
if (!isset(SUBJECTS[$type]) || mb_strlen($text) < 20 || mb_strlen($text) > MAX_TEXT) {
    respond(400, 'invalid');
}

$forwarded = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
$visitor = filter_var($forwarded, FILTER_VALIDATE_IP) ? $forwarded : ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
if (!allow('visitor:' . $visitor, ...PER_VISITOR)) {
    respond(429, 'busy');
}

$apiKey = (string) getenv('RESEND_API_KEY');
$from = (string) getenv('MAIL_FROM');
$to = array_values(array_filter(array_map('trim', explode(',', (string) getenv('MAIL_TO')))));
if ($apiKey === '' || $from === '' || $to === []) {
    error_log('caremint mailer: RESEND_API_KEY, MAIL_FROM or MAIL_TO is not set');
    respond(503, 'unavailable');
}

$secret = (string) getenv('RECAPTCHA_SECRET');
if ($secret !== '') {
    $token = is_string($input['token'] ?? null) ? $input['token'] : '';
    if ($token === '' || strlen($token) > 4096) {
        respond(403, 'captcha');
    }
    [$status, $check] = http_post(
        'https://www.google.com/recaptcha/api/siteverify',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['secret' => $secret, 'response' => $token, 'remoteip' => $visitor])
    );
    $minScore = (float) (getenv('RECAPTCHA_MIN_SCORE') ?: 0.5);
    $human = $status === 200
        && ($check['success'] ?? false) === true
        && strtolower((string) ($check['hostname'] ?? '')) === $host
        // score and action are only present on v3 tokens
        && (!isset($check['score']) || ((float) $check['score'] >= $minScore && ($check['action'] ?? '') === 'submit'));
    if (!$human) {
        error_log('caremint mailer: reCAPTCHA rejected a submission: ' . json_encode([
            'status' => $status,
            'score' => $check['score'] ?? null,
            'action' => $check['action'] ?? null,
            'hostname' => $check['hostname'] ?? null,
            'errors' => $check['error-codes'] ?? null,
        ]));
        respond(403, 'captcha');
    }
}

if (!allow('overall', ...OVERALL)) {
    error_log('caremint mailer: overall send limit reached');
    respond(429, 'busy');
}

$subject = 'CareMint: ' . SUBJECTS[$type];
if (preg_match('/^(?:From|Company): (.+)$/mu', $text, $match)) {
    $subject .= ' from ' . mb_substr(trim($match[1]), 0, 80);
}
$message = [
    'from' => $from,
    'to' => $to,
    'subject' => $subject,
    'text' => $text . "\n\nSent from the form on " . $host . ' at ' . gmdate('Y-m-d H:i') . ' UTC.',
];
$reply = is_string($input['reply'] ?? null) ? trim($input['reply']) : '';
if ($reply !== '' && filter_var($reply, FILTER_VALIDATE_EMAIL)) {
    $message['reply_to'] = $reply;
}

// Resend rejects requests that have no User-Agent header.
[$status, $sent] = http_post(
    'https://api.resend.com/emails',
    ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json', 'User-Agent: caremint-forms/1.0'],
    (string) json_encode($message, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
);
if ($status !== 200 || !isset($sent['id'])) {
    error_log('caremint mailer: Resend returned ' . $status . ' ' . json_encode([
        'name' => $sent['name'] ?? null,
        'message' => $sent['message'] ?? null,
    ]));
    respond(502, 'send');
}

respond(200);
