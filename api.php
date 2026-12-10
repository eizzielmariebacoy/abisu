<?php
session_start();

header('Content-Type: application/json; charset=utf-8');

function jsonResponse(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

function saveMessageHistory(
    string $email,
    string $sendTarget,
    string $message,
    int $acceptedCount,
    bool $partial,
    string $host,
    string $user,
    string $pass,
    string $database
): bool {
    try {
        $historyConn = new mysqli($host, $user, $pass, $database);
        if ($historyConn->connect_error) {
            throw new RuntimeException($historyConn->connect_error);
        }

        $action = $partial ? 'SMS Partially Sent' : 'SMS Message Sent';
        $details = "Target: {$sendTarget}\nAccepted recipients: {$acceptedCount}\n\nMessage:\n{$message}";
        $stmt = $historyConn->prepare(
            'INSERT INTO history (user_email, action, details, created_at) VALUES (?, ?, ?, NOW())'
        );
        if (!$stmt) {
            throw new RuntimeException($historyConn->error);
        }

        $stmt->bind_param('sss', $email, $action, $details);
        if (!$stmt->execute()) {
            throw new RuntimeException($stmt->error);
        }

        $stmt->close();
        $historyConn->close();
        return true;
    } catch (Throwable $error) {
        error_log('Message history save failed: ' . $error->getMessage());
        return false;
    }
}

if (!isset($_SESSION['email'])) {
    jsonResponse(401, ['status' => 'error', 'message' => 'Please log in again.']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(405, ['status' => 'error', 'message' => 'Method Not Allowed']);
}

$csrfToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';
if ($sessionToken === '' || !hash_equals($sessionToken, $csrfToken)) {
    jsonResponse(403, ['status' => 'error', 'message' => 'Invalid CSRF token']);
}

$message = trim($_POST['message'] ?? '');
$sendTarget = trim($_POST['send_target'] ?? '');
$allowedTargets = ['all', '1st Year', '2nd Year', '3rd Year', '4th Year'];

if ($message === '') {
    jsonResponse(400, ['status' => 'error', 'message' => 'Message is required']);
}

if (!in_array($sendTarget, $allowedTargets, true)) {
    jsonResponse(400, ['status' => 'error', 'message' => 'Invalid send target']);
}

$recipients = [];
try {
    require_once __DIR__ . '/connect.php';
    $sql = "SELECT phone_number FROM student_info WHERE phone_number IS NOT NULL AND TRIM(phone_number) <> ''";
    if ($sendTarget !== 'all') {
        $sql .= ' AND year_level = ?';
    }

    $stmt = $conn->prepare($sql);
    if ($sendTarget !== 'all') {
        $stmt->bind_param('s', $sendTarget);
    }
    $stmt->execute();
    $stmt->bind_result($phoneValue);

    while ($stmt->fetch()) {
        $phone = preg_replace('/[^0-9+]/', '', trim($phoneValue));
        if ($phone === '') {
            continue;
        }
        if (str_starts_with($phone, '09') && strlen($phone) === 11) {
            $phone = '+63' . substr($phone, 1);
        }

        $recipients[$phone] = true;
    }

    $stmt->close();
    $conn->close();
} catch (mysqli_sql_exception $error) {
    error_log('Recipient lookup failed: ' . $error->getMessage());
    jsonResponse(500, ['status' => 'error', 'message' => 'Could not load SMS recipients from the database']);
}

if (!$recipients) {
    jsonResponse(400, ['status' => 'error', 'message' => 'No recipients found for the selected target']);
}

$config = require __DIR__ . '/sms_config.php';
$apiKey = $config['api_key'] ?? '';
$apiSecret = $config['api_secret'] ?? '';

if ($apiKey === '' || $apiSecret === '') {
    jsonResponse(500, ['status' => 'error', 'message' => 'SMS provider credentials are not configured']);
}

function sendSms(string $recipient, string $message, string $apiKey, string $apiSecret): array
{
    $url = 'https://api.cloudsms.io/v1/sms/send';
    $payload = json_encode([
        'destination' => preg_replace('/\D/', '', $recipient),
        'message' => $message,
    ], JSON_UNESCAPED_SLASHES);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_USERPWD => "{$apiKey}:{$apiSecret}",
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/json',
            'Idempotency-Key: ' . uniqid('sms_', true),
        ],
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_TIMEOUT => 30,
    ]);

    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $curlError !== '') {
        throw new RuntimeException('SMS provider connection failed: ' . $curlError);
    }

    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        $decoded = [];
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        $providerDetail = trim((string) $response);
        $sensitiveValues = array_filter([$apiKey, $apiSecret, $recipient, $message]);
        $providerDetail = str_replace($sensitiveValues, '[redacted]', $providerDetail);
        if (strlen($providerDetail) > 800) {
            $providerDetail = substr($providerDetail, 0, 800) . '...';
        }

        throw new RuntimeException(
            $providerDetail !== ''
                ? "SMS provider rejected the request: {$providerDetail}"
                : 'SMS provider rejected the request without an error message.',
            $httpCode
        );
    }

    $data = $decoded['data'] ?? null;
    $messageId = is_array($data) ? ($data['message_id'] ?? '') : '';
    if (($decoded['success'] ?? false) !== true || !is_string($messageId) || $messageId === '') {
        throw new RuntimeException('SMS provider returned an unexpected success response.', 502);
    }

    return [
        'provider_http_code' => $httpCode,
        'message_id' => $messageId,
        'status' => is_string($data['status'] ?? null) ? $data['status'] : 'CREATED',
    ];
}

$acceptedMessages = [];
$providerHttpCode = 0;
$providerDetail = '';

try {
    foreach (array_keys($recipients) as $recipient) {
        $result = sendSms($recipient, $message, $apiKey, $apiSecret);
        $acceptedMessages[] = [
            'message_id' => $result['message_id'],
            'status' => $result['status'],
        ];
        $providerHttpCode = $result['provider_http_code'];
    }
} catch (Throwable $error) {
    $providerHttpCode = (int) $error->getCode();
    $providerDetail = $error->getMessage();
    $historySaved = null;
    if ($acceptedMessages) {
        $historySaved = saveMessageHistory(
            $_SESSION['email'],
            $sendTarget,
            $message,
            count($acceptedMessages),
            true,
            $host,
            $user,
            $pass,
            $db
        );
    }

    jsonResponse(
        $providerHttpCode >= 400 ? $providerHttpCode : 502,
        [
            'status' => 'error',
            'message' => count($acceptedMessages) > 0
                ? 'The provider accepted some messages before a later request failed.'
                    . ($historySaved === false ? ' The accepted messages could not be saved to local history.' : '')
                : 'SMS could not be accepted by the provider.',
            'accepted_count' => count($acceptedMessages),
            'history_saved' => $historySaved,
            'provider_messages' => $acceptedMessages,
            'provider_http_code' => $providerHttpCode ?: null,
            'detail' => $providerDetail,
        ]
    );
}

$historySaved = saveMessageHistory(
    $_SESSION['email'],
    $sendTarget,
    $message,
    count($acceptedMessages),
    false,
    $host,
    $user,
    $pass,
    $db
);

jsonResponse(200, [
    'status' => 'success',
    'message' => $historySaved
        ? 'The provider accepted the message submission; delivery is not confirmed yet.'
        : 'The provider accepted the message submission, but it could not be saved to local history.',
    'accepted_count' => count($acceptedMessages),
    'history_saved' => $historySaved,
    'provider_messages' => $acceptedMessages,
    'provider_http_code' => $providerHttpCode,
]);
