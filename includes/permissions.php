
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

function hasPermission(string $permission): bool
{
    global $pdo;

    if (empty($_SESSION['user_id'])) {
        return false;
    }

    $sql = "
        SELECT COUNT(*)
        FROM user_roles ur
        JOIN role_permissions rp ON rp.role_id = ur.role_id
        JOIN permissions p ON p.id = rp.permission_id
        JOIN users u ON u.id = ur.user_id
        WHERE ur.user_id = ?
          AND u.is_active = 1
          AND p.permission_key = ?
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$_SESSION['user_id'], $permission]);

    return (int)$stmt->fetchColumn() > 0;
}

function requirePermission(string $permission): void
{
    requireLogin();

    if (!hasPermission($permission)) {
        http_response_code(403);
        exit('Access denied. You do not have permission to access this page.');
    }
}
