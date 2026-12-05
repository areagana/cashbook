<?php
function khSmsMarketingUrl(int $businessId, int $customerId, string $phone, bool $subscribe): string
{
    $action = $subscribe ? 'join' : 'leave';
    $expires = $subscribe ? time() + 7 * 86400 : 0;
    $token = "$customerId.$action.$expires";
    $signature = hash_hmac('sha256', "kashhub-marketing-v1:$businessId:$token:$phone", khCustomerSmsProviderKey(), true);
    $signature = rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    $base = rtrim((string) (getenv('KASHHUB_SMS_PUBLIC_URL') ?: 'https://cashbook.educitech.com'), '/');
    return $base . '/customers/sms/subscription.php?t=' . $token . '.' . $signature;
}

function khSmsMarketingSubscribed(int $businessId, string $phone): bool
{
    return (bool) prepared_statements(
        'SELECT 1 FROM cashbook_sms_subscriptions WHERE consent_key=? AND subscribed=1 LIMIT 1',
        's', [hash('sha256', "$businessId:$phone")]
    )->num_rows;
}
