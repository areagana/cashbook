<?php

/** Return the balance of the provider's default wallet, in provider units. */
function khSmsFetchProviderBalance(): float
{
    $config = khCustomerSmsGatewayConfig();
    if (!$config) {
        throw new RuntimeException('The SMS gateway is not configured.');
    }

    $payload = json_encode([
        'method' => 'Balance',
        'userdata' => ['username' => $config['user'], 'password' => $config['password']],
    ], JSON_THROW_ON_ERROR);
    $curl = curl_init($config['url']);
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize the provider balance check.');
    }

    try {
        curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8,
        ]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    } finally {
        curl_close($curl);
    }

    $response = is_string($body) ? json_decode($body, true) : null;
    $balance = $response['Balance'] ?? null;
    if ($status < 200 || $status >= 300 || ($response['Status'] ?? null) !== 'OK'
        || !is_numeric($balance) || !is_finite((float) $balance)) {
        throw new RuntimeException('The gateway did not return a valid balance.');
    }

    return (float) $balance;
}
