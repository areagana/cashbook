<?php
require_once __DIR__ . '/../../assets/functions.php';
require_once __DIR__ . '/../../assets/sms_marketing.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$token = $_GET['t'] ?? '';
$customer = null;
$notice = '';
try {
    if (!is_string($token) || !preg_match('/^([1-9][0-9]{0,9})\.(join|leave)\.([0-9]{1,11})\.([A-Za-z0-9_-]{43})$/D', $token, $match)
        || ($match[2] === 'join' && (int) $match[3] < time())) {
        throw new DomainException('This subscription link is invalid or expired.');
    }
    $customer = prepared_statements(
        'SELECT c.contact, c.archived_at, b.business_id, p.name FROM cashbook_customers c
         JOIN cashbook_books b ON b.id=c.book_id JOIN cashbook_business_profile p ON p.id=b.business_id WHERE c.id=?',
        'i', [(int) $match[1]]
    )->fetch_assoc();
    $phone = $customer ? khCustomerSmsPhone((string) $customer['contact']) : null;
    $businessId = (int) ($customer['business_id'] ?? 0);
    $expected = $phone ? rtrim(strtr(base64_encode(hash_hmac(
        'sha256', "kashhub-marketing-v1:$businessId:$match[1].$match[2].$match[3]:$phone", khCustomerSmsProviderKey(), true
    )), '+/', '-_'), '=') : '';
    $join = $match[2] === 'join';
    if (!$phone || !hash_equals($expected, $match[4]) || ($join && !empty($customer['archived_at']))) {
        throw new DomainException('This subscription link is no longer available.');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (($_POST['confirm'] ?? '') !== '1') {
            throw new DomainException('Confirm your choice before continuing.');
        }
        $key = hash('sha256', "$businessId:$phone");
        prepared_statements(
            'INSERT INTO cashbook_sms_subscriptions (consent_key,business_id,phone,subscribed) VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE subscribed=VALUES(subscribed), updated_at=NOW()',
            'sisi', [$key, $businessId, $phone, (int) $join]
        );
        $notice = $join ? 'You’re subscribed to marketing updates.' : 'You’re unsubscribed from marketing updates.';
    }
} catch (DomainException $error) {
    $notice = $error->getMessage();
    $customer = null;
} catch (Throwable $error) {
    $notice = 'Subscription settings are temporarily unavailable.';
    $customer = null;
}
$escape = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>SMS preferences</title>
<main style="max-width:36rem;margin:3rem auto;padding:1rem;font:1rem system-ui">
    <h1>SMS preferences</h1>
    <?php if ($notice !== ''): ?><p role="status"><?=$escape($notice);?></p><?php endif; ?>
    <?php if ($customer && $notice === ''): ?>
        <p><?=$escape($customer['name']);?></p>
        <form method="post">
            <label><input name="confirm" type="checkbox" value="1" required>
                <?=$join ? 'I want to receive offers and marketing updates by SMS.' : 'Stop sending me marketing updates by SMS.';?>
            </label>
            <p><button type="submit"><?=$join ? 'Subscribe' : 'Unsubscribe';?></button></p>
        </form>
    <?php endif; ?>
</main></html>
