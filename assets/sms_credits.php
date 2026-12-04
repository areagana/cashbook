<?php

/** Existing purchasing access, retained alongside explicit SMS grants. */
function khSmsPurchasingBusinesses(int $userId): array
{
    if ($userId <= 0) {
        return [];
    }
    $eligibleRoles = "'owner','partner','admin','administrator','business_admin','business_administrator'";
    $rows = prepared_statements(
        "SELECT business.id, business.name FROM cashbook_business_profile business
         WHERE business.user_id=?
            OR EXISTS (
                SELECT 1 FROM cashbook_role_user membership
                INNER JOIN cashbook_roles assigned_role ON assigned_role.id=membership.role_id
                WHERE membership.user_id=? AND membership.business_id=business.id
                  AND LOWER(TRIM(assigned_role.name)) IN ($eligibleRoles)
            )
            OR EXISTS (
                SELECT 1 FROM cashbook_users legacy_user
                INNER JOIN cashbook_roles legacy_role ON legacy_role.id=legacy_user.role_id
                WHERE legacy_user.id=? AND legacy_user.business_id=business.id
                  AND LOWER(TRIM(legacy_role.name)) IN ($eligibleRoles)
                  AND NOT EXISTS (
                      SELECT 1 FROM cashbook_role_user membership
                      WHERE membership.user_id=legacy_user.id AND membership.business_id=business.id
                  )
            )
         ORDER BY business.name, business.id",
        'iii', [$userId, $userId, $userId]
    )->fetch_all(MYSQLI_ASSOC);
    return array_column($rows, null, 'id');
}

function khSmsBalance(int $businessId): int
{
    $row = prepared_statements(
        'SELECT balance FROM cashbook_sms_wallets WHERE id=?', 'i', [$businessId]
    )->fetch_assoc();
    return (int) ($row['balance'] ?? 0);
}

function khSmsSegmentCount(string $message): int
{
    $basic = '@£$¥èéùìòÇ' . "\n" . 'Øø' . "\r" . 'ÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ'
        . ' !"#¤%&\'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';
    $extension = "^{}\\[~]|€\f";
    $units = 0;
    foreach (preg_split('//u', $message, -1, PREG_SPLIT_NO_EMPTY) as $character) {
        if (str_contains($basic, $character)) {
            $units++;
        } elseif (str_contains($extension, $character)) {
            $units += 2;
        } else {
            $units = strlen(mb_convert_encoding($message, 'UTF-16BE', 'UTF-8')) / 2;
            return $units <= 70 ? 1 : (int) ceil($units / 67);
        }
    }
    return $units <= 160 ? 1 : (int) ceil($units / 153);
}

/** Log and debit together so duplicate submissions and concurrent sends cannot overspend. */
function khSmsReserve(int $businessId, int $bookId, int $userId, string $key, array $customer, string $number, string $message, int $units): int
{
    global $server;
    $server->begin_transaction();
    try {
        $logId = prepared_statements(
            "INSERT INTO cashbook_customer_sms SET request_key=?, book_id=?, customer_id=?, user_id=?,
                customer_name=?, destination=?, message=?, status='pending', credit_units=?",
            'siiisssi', [$key, $bookId, (int) $customer['id'], $userId, $customer['name'], $number, $message, $units]
        );
        if ($logId <= 0) {
            throw new RuntimeException('Unable to reserve the message.');
        }
        $wallet = prepared_statements(
            'SELECT balance FROM cashbook_sms_wallets WHERE id=? FOR UPDATE', 'i', [$businessId]
        )->fetch_assoc();
        if (!$wallet || (int) $wallet['balance'] < $units) {
            $server->rollback();
            return 0;
        }
        prepared_statements(
            'UPDATE cashbook_sms_wallets SET balance=balance-? WHERE id=?', 'ii', [$units, $businessId]
        );
        $server->commit();
        return (int) $logId;
    } catch (Throwable $error) {
        $server->rollback();
        throw $error;
    }
}

function khSmsRecordOutcome(int $businessId, int $bookId, int $logId, string $status, ?string $reference): void
{
    global $server;
    $server->begin_transaction();
    try {
        $message = prepared_statements(
            'SELECT status, credit_units FROM cashbook_customer_sms WHERE id=? AND book_id=? FOR UPDATE',
            'ii', [$logId, $bookId]
        )->fetch_assoc();
        if ($message && $message['status'] === 'pending') {
            prepared_statements(
                'UPDATE cashbook_customer_sms SET status=?, provider_reference=? WHERE id=? AND book_id=?',
                'ssii', [$status, $reference, $logId, $bookId]
            );
            if ($status === 'failed') {
                $wallet = prepared_statements(
                    'SELECT id FROM cashbook_sms_wallets WHERE id=? FOR UPDATE', 'i', [$businessId]
                )->fetch_assoc();
                if (!$wallet) {
                    throw new RuntimeException('Unable to return SMS credits.');
                }
                prepared_statements(
                    'UPDATE cashbook_sms_wallets SET balance=balance+? WHERE id=?',
                    'ii', [(int) $message['credit_units'], $businessId]
                );
            }
        }
        $server->commit();
    } catch (Throwable $error) {
        $server->rollback();
        throw $error;
    }
}

function khSmsReviewPurchase(int $requestId, int $adminId, string $action, string $reference, string $rejectionReason = ''): void
{
    global $server;
    if (!in_array($action, ['approve', 'reject'], true)) {
        throw new DomainException('Choose a valid purchase action.');
    }
    $approval = $action === 'approve';
    $reason = $approval ? null : trim($rejectionReason);
    if (!$approval && ($reason === '' || !mb_check_encoding($reason, 'UTF-8') || mb_strlen($reason, 'UTF-8') > 500)) {
        throw new DomainException('Enter a rejection reason of up to 500 characters.');
    }
    $server->begin_transaction();
    try {
        $purchase = prepared_statements(
            'SELECT p.* FROM cashbook_sms_purchases p
             INNER JOIN cashbook_business_profile b ON b.id=p.business_id WHERE p.id=? FOR UPDATE',
            'i', [$requestId]
        )->fetch_assoc();
        if (!$purchase || $purchase['status'] !== 'pending') {
            throw new DomainException('This request has already been reviewed or is unavailable.');
        }
        if (!khIsSuperAdmin() && !isset(khSmsRoleGrants($adminId)['sms.credits.approve'][(int) $purchase['business_id']])) {
            throw new DomainException('You do not have permission to review requests for this business.');
        }
        if ($approval && !hash_equals($purchase['payment_reference'], $reference)) {
            throw new DomainException('Enter the verified payment reference exactly as submitted.');
        }
        $confirmedReference = $approval ? $reference : null;
        prepared_statements(
            'UPDATE cashbook_sms_purchases SET status=?, confirmed_reference=?, rejection_reason=?, reviewed_by=?, reviewed_at=NOW() WHERE id=?',
            'sssii', [$approval ? 'approved' : 'rejected', $confirmedReference, $reason, $adminId, $requestId]
        );
        if ($approval) {
            $units = (int) $purchase['quantity'];
            prepared_statements(
                'INSERT INTO cashbook_sms_wallets (id, balance) VALUES (?,?)
                 ON DUPLICATE KEY UPDATE balance=balance+?',
                'iii', [(int) $purchase['business_id'], $units, $units]
            );
        }
        $server->commit();
    } catch (Throwable $error) {
        $server->rollback();
        throw $error;
    }
}
