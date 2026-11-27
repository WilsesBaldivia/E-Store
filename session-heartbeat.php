<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';

prevent_protected_page_cache();
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf()) {
    http_response_code(403);
    exit;
}

$user = current_user();
$freshUser = $user ? refresh_authenticated_user($user) : null;
if (!$freshUser || $freshUser['status'] !== 'active' || !in_array($freshUser['role'], ['student', 'staff', 'admin'], true)) {
    clear_authenticated_user();
    http_response_code(401);
    exit;
}

http_response_code(204);
