<?php

function khSmsPermissionCatalog(): array
{
    return [
        'sms.dashboard.view' => 'View SMS dashboard and business credit balance',
        'sms.send' => 'Send customer SMS from assigned books',
        'sms.credits.request' => 'Submit SMS credit purchase requests',
        'sms.credits.approve' => 'Verify payments and approve or reject SMS credit requests',
    ];
}

/** Resolve explicit grants against the business on each role assignment. */
function khSmsRoleGrants(int $userId): array
{
    static $cache = [];
    if ($userId <= 0) {
        return [];
    }
    if (isset($cache[$userId])) {
        return $cache[$userId];
    }
    try {
        $rows = prepared_statements(
            "SELECT business.id, business.name, permissions.permission_key
             FROM cashbook_business_profile business
             INNER JOIN (
                 SELECT business_id, role_id FROM cashbook_role_user
                 WHERE user_id=? AND business_id>0
                 UNION
                 SELECT legacy.business_id, legacy.role_id FROM cashbook_users legacy
                 WHERE legacy.id=? AND legacy.business_id>0 AND NOT EXISTS (
                     SELECT 1 FROM cashbook_role_user scoped
                     WHERE scoped.user_id=legacy.id AND scoped.business_id=legacy.business_id
                 )
             ) scoped_roles ON scoped_roles.business_id=business.id
             INNER JOIN cashbook_role_permissions role_grant ON role_grant.role_id=scoped_roles.role_id
             INNER JOIN cashbook_permissions permissions ON permissions.id=role_grant.permission_id
             WHERE permissions.module='sms'
             ORDER BY business.name, business.id",
            'ii', [$userId, $userId]
        );
        $grantsByBusiness = [];
        while ($row = $rows->fetch_assoc()) {
            $grantsByBusiness[$row['permission_key']][(int) $row['id']] = $row;
        }
        return $cache[$userId] = $grantsByBusiness;
    } catch (Throwable $error) {
        error_log('KashHub SMS permission lookup failed, code: ' . (int) $error->getCode());
        return $cache[$userId] = [];
    }
}

function khSmsDashboardBusinesses(int $userId): array
{
    $businesses = khSmsPurchasingBusinesses($userId);
    $grants = khSmsRoleGrants($userId);
    foreach (array_keys(khSmsPermissionCatalog()) as $permission) {
        $businesses += $grants[$permission] ?? [];
    }
    return $businesses;
}

function khSmsCanOpenDashboard(): bool
{
    if (!isVerified() || (int) (auth()->id ?? 0) <= 0) {
        return false;
    }
    try {
        return khIsSuperAdmin() || (bool) khSmsDashboardBusinesses((int) auth()->id);
    } catch (Throwable $error) {
        error_log('KashHub SMS navigation access lookup failed, code: ' . (int) $error->getCode());
        return false;
    }
}

function khSmsCanSendFromBook(object $book): bool
{
    $userId = (int) (auth()->id ?? 0);
    $businessId = (int) ($book->business_id ?? 0);
    $bookId = (int) ($book->id ?? 0);
    if (!isVerified() || $userId <= 0 || $businessId <= 0 || $bookId <= 0) {
        return false;
    }
    if (khIsSuperAdmin() || khCustomerSmsOwnsBook($book)) {
        return true;
    }
    return isset(khSmsRoleGrants($userId)['sms.send'][$businessId]) && (bool) prepared_statements(
        'SELECT 1 FROM cashbook_book_users WHERE book_id=? AND user_id=? LIMIT 1', 'ii', [$bookId, $userId]
    )->num_rows;
}
