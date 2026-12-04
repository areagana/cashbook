<?php
$secret = (string) getenv('KASHHUB_SMS_WEBHOOK_TOKEN');
$token = $_GET['token'] ?? null;
if (strlen($secret) < 32 || !is_string($token) || !hash_equals($secret, $token)) {
    http_response_code(404);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

require_once __DIR__ . '/../../assets/functions.php';
$data = json_decode(file_get_contents('php://input', false, null, 0, 8193), true);
$reference = $data['MsgFollowUpUniqueCode'] ?? null;
$number = $data['number'] ?? null;
$outcome = $data['Status'] ?? null;
$timestamp = $data['deliveryDate'] ?? null;
if (!is_string($reference) || strlen($reference) > 190 || trim($reference) === ''
    || !is_string($number) || !($number = khCustomerSmsPhone($number))
    || !is_string($outcome) || !is_string($timestamp)
    || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $timestamp)) {
    http_response_code(400);
    exit;
}

$status = match (strtolower(trim($outcome))) {
    'success', 'delivered' => 'delivered',
    'failed', 'failure', 'undelivered', 'rejected', 'expired' => 'failed',
    default => null,
};
if ($status === null) {
    http_response_code(200);
    exit;
}

try {
    $reportedAt = (new DateTimeImmutable($timestamp))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $key = hash('sha256', $reference . ':' . $number);
    prepared_statements(
        'INSERT INTO cashbook_sms_delivery_reports (match_key, status, reported_at) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE
             status=IF(VALUES(reported_at)>reported_at OR
                (VALUES(reported_at)=reported_at AND VALUES(status)=\'delivered\'), VALUES(status), status),
             reported_at=GREATEST(reported_at, VALUES(reported_at))',
        'sss', [$key, $status, $reportedAt]
    );
    http_response_code(200);
} catch (Throwable $error) {
    error_log('KashHub SMS delivery report storage failed.');
    http_response_code(503);
}
