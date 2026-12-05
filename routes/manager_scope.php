<?php
// Include immediately after functions.php and before output in routes/index.php.
require_once __DIR__ . '/../assets/functions.php';
require_once __DIR__ . '/../assets/route_access.php';

if (!isVerified()) {
    http_response_code(403);
    exit('Sign in to open your routes.');
}
$khRouteBookToken = $_GET['bsid'] ?? $_GET['bkid'] ?? '';
$khRouteBookId = is_string($khRouteBookToken) && $khRouteBookToken !== ''
    ? (int) encryptor('decrypt', $khRouteBookToken) : 0;
$khRouteBook = $khRouteBookId > 0 ? bookFind($khRouteBookId) : null;

$khRouteBusinessId = (int) ($khRouteBook->business_id ?? auth()->business_id ?? 0);
if (khIsRouteManagerInBusiness($khRouteBusinessId)) {
    if (!$khRouteBook || (!khCanUseAssignedRoutes($khRouteBookId, 'routes.statement') &&
        !khCanUseAssignedRoutes($khRouteBookId, 'routes.customers.create'))) {
        http_response_code(403);
        exit('You do not have access to the assigned-route workspace for this book.');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(403);
        exit('Manage customers from the assigned-route workspace.');
    }
    header('Location: ../books/my_routes.php?bkid=' . rawurlencode($khRouteBookToken), true, 303);
    exit;
}
