<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

try {
    require_once __DIR__ . '/functions.php';
    $input = json_decode(stream_get_contents(STDIN, 16384), true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($input)) {
        throw new InvalidArgumentException('Supply the provider settings as a JSON object on standard input.');
    }
    $url = trim(is_string($input['request_link'] ?? null) ? $input['request_link'] : '');
    $user = trim(is_string($input['username'] ?? null) ? $input['username'] : '');
    $sender = trim(is_string($input['sender_id'] ?? null) ? $input['sender_id'] : 'EDUC-ITECH');
    $password = is_string($input['password'] ?? null) ? $input['password'] : '';
    khCustomerSmsValidateProvider($url, $user, $sender);
    if ($password === '' || strlen($password) > 4096) {
        throw new InvalidArgumentException('Supply the current gateway password.');
    }
    $encrypted = khCustomerSmsEncryptPassword($password);
    prepared_statements(
        'INSERT INTO cashbook_sms_providers (id, request_link, username, password, sender_id)
         VALUES (1, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE request_link=?, username=?, password=?, sender_id=?',
        'ssssssss',
        [$url, $user, $encrypted, $sender, $url, $user, $encrypted, $sender]
    );
    fwrite(STDOUT, "EgoSMS provider saved.\n");
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, "Provider setup failed. Check the migration, encryption key and JSON input.\n");
    exit(1);
}
