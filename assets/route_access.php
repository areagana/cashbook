<?php

/**
 * Route workspace permissions are configured in Roles & Access. Resolve these
 * explicitly for deployments whose RBAC catalog predates the routes module.
 */
function khCanUseAssignedRoutes(int $bookId, string $permission): bool
{
    if ($bookId <= 0 || !isVerified() ||
        !in_array($permission, ['routes.sales', 'routes.statement', 'routes.customers.create'], true)) {
        return false;
    }

    return (bool) prepared_statements(
        'SELECT bu.id FROM cashbook_book_users bu
         JOIN cashbook_books b ON b.id=bu.book_id
         JOIN cashbook_role_user ru ON ru.user_id=bu.user_id AND ru.business_id=b.business_id
         JOIN cashbook_roles r ON r.id=ru.role_id
         JOIN cashbook_role_permissions rp ON rp.role_id=ru.role_id
         JOIN cashbook_permissions p ON p.id=rp.permission_id
         WHERE bu.book_id=? AND bu.user_id=? AND b.archived_at IS NULL AND p.permission_key=?
         AND LOWER(r.name) NOT IN (\'superadministrator\',\'superadmin\') LIMIT 1',
        'iis', [$bookId, (int) auth()->id, $permission]
    )->fetch_assoc();
}

function khIsRouteManagerInBusiness(int $businessId): bool
{
    if ($businessId <= 0 || !isVerified() || khIsSuperAdmin() || khOwnsBusiness($businessId)) return false;
    $userId = (int) auth()->id;
    return (bool) prepared_statements(
        "SELECT ru.id FROM cashbook_role_user ru JOIN cashbook_roles r ON r.id=ru.role_id
         WHERE ru.user_id=? AND ru.business_id=? AND LOWER(r.name)='route_manager'
         UNION ALL
         SELECT u.id FROM cashbook_users u JOIN cashbook_roles r ON r.id=u.role_id
         WHERE u.id=? AND u.business_id=? AND LOWER(r.name)='route_manager' LIMIT 1",
        'iiii', [$userId, $businessId, $userId, $businessId]
    )->fetch_assoc();
}
