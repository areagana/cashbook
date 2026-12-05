<?php
$bookToken = $_GET['bkid'] ?? '';
header('Location: ../items/sale_settings.php' . (is_string($bookToken) && $bookToken !== '' ? '?bkid=' . rawurlencode($bookToken) : ''), true, 303);
exit;
