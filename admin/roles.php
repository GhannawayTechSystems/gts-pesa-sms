<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/permissions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

requireLogin();
requirePermission('roles.manage');

function roleH($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['csrf_token'];
$message = '';
$error = '';

/*
|--------------------------------------------------------------------------
| Load permissions
|--------------------------------------------------------------------------
*/

$permissions = $pdo->query("
    SELECT id, permission_key
    FROM permissions
    ORDER BY permission_key
")->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Group permissions by their first key section
|--------------------------------------------------------------------------
| Example:
| claims.create -> Claims
| devices.manage -> Devices
|--------------------------------------------------------------------------
*/

$permissionGroups = [];

foreach ($permissions as $permission) {
    $parts = explode('.', $permission['permission_key']);
    $group = ucfirst($parts[0] ?? 'Other');

    $permissionGroups[$group][] = $permission;
}

/*
|--------------------------------------------------------------------------
| Handle create and update
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
            throw new Exception('Invalid security token. Refresh the page.');
        }

        $action = $_POST['action'] ?? '';
        $roleName = trim($_POST['role_name'] ?? '');

        $rawPermissions = $_POST['permissions'] ?? [];

        if (!is_array($rawPermissions)) {
            throw new Exception('Invalid permissions submitted.');
        }

        $selectedPermissions = array_values(array_unique(array_filter(
            array_map('intval', $rawPermissions),
            function ($id) {
                return $id > 0;
            }
        )));

        if ($roleName === '') {
            throw new Exception('Enter a role name.');
        }

        if (strlen($roleName) > 100) {
            throw new Exception('Role name cannot exceed 100 characters.');
        }

        /*
        |--------------------------------------------------------------------------
        | Protect Super Admin
        |--------------------------------------------------------------------------
        */

        if (strcasecmp($roleName, 'Super Admin') === 0) {
            throw new Exception('The Super Admin role name is reserved.');
        }

        /*
        |--------------------------------------------------------------------------
        | Validate permission IDs
        |--------------------------------------------------------------------------
        */

        if (!empty($selectedPermissions)) {
            $placeholders = implode(
                ',',
                array_fill(0, count($selectedPermissions), '?')
            );

            $check = $pdo->prepare("
                SELECT COUNT(*)
                FROM permissions
                WHERE id IN ($placeholders)
            ");

            $check->execute($selectedPermissions);

            if ((int)$check->fetchColumn() !== count($selectedPermissions)) {
                throw new Exception('One or more selected permissions are invalid.');
            }
        }

        $pdo->beginTransaction();

        /*
        |--------------------------------------------------------------------------
        | Create role
        |--------------------------------------------------------------------------
        */

        if ($action === 'create') {
            $check = $pdo->prepare("
                SELECT id
                FROM roles
                WHERE role_name = ?
                LIMIT 1
            ");

            $check->execute([$roleName]);

            if ($check->fetch()) {
                throw new Exception('This role already exists.');
            }

            $stmt = $pdo->prepare("
                INSERT INTO roles (role_name)
                VALUES (?)
            ");

            $stmt->execute([$roleName]);

            $roleId = (int)$pdo->lastInsertId();

        /*
        |--------------------------------------------------------------------------
        | Update role
        |--------------------------------------------------------------------------
        */

        } elseif ($action === 'update') {
            $roleId = (int)($_POST['role_id'] ?? 0);

            if ($roleId <= 0) {
                throw new Exception('Invalid role selected.');
            }

            $stmt = $pdo->prepare("
                SELECT role_name
                FROM roles
                WHERE id = ?
                FOR UPDATE
            ");

            $stmt->execute([$roleId]);

            $existingName = $stmt->fetchColumn();

            if (!$existingName) {
                throw new Exception('Role not found.');
            }

            if (strcasecmp($existingName, 'Super Admin') === 0) {
                throw new Exception('The Super Admin role is protected.');
            }

            $check = $pdo->prepare("
                SELECT id
                FROM roles
                WHERE role_name = ?
                  AND id != ?
                LIMIT 1
            ");

            $check->execute([$roleName, $roleId]);

            if ($check->fetch()) {
                throw new Exception('Another role already uses this name.');
            }

            $stmt = $pdo->prepare("
                UPDATE roles
                SET role_name = ?
                WHERE id = ?
            ");

            $stmt->execute([$roleName, $roleId]);

            /*
             * Replace the role's existing permissions.
             */
            $stmt = $pdo->prepare("
                DELETE FROM role_permissions
                WHERE role_id = ?
            ");

            $stmt->execute([$roleId]);

        } else {
            throw new Exception('Invalid action.');
        }

        /*
        |--------------------------------------------------------------------------
        | Assign selected permissions
        |--------------------------------------------------------------------------
        */

        if (!empty($selectedPermissions)) {
            $insert = $pdo->prepare("
                INSERT INTO role_permissions (
                    role_id,
                    permission_id
                ) VALUES (?, ?)
            ");

            foreach ($selectedPermissions as $permissionId) {
                $insert->execute([
                    $roleId,
                    $permissionId
                ]);
            }
        }

        $pdo->commit();

        $_SESSION['roles_flash_success'] =
            'Role and permissions saved successfully.';

        header('Location: roles.php');
        exit;

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('GTS-Pesa roles error: ' . $e->getMessage());

        $error = $e instanceof PDOException
            ? 'A database error occurred. Check the server error log.'
            : $e->getMessage();
    }
}

/*
|--------------------------------------------------------------------------
| Flash messages
|--------------------------------------------------------------------------
*/

if (!empty($_SESSION['roles_flash_success'])) {
    $message = $_SESSION['roles_flash_success'];
    unset($_SESSION['roles_flash_success']);
}

/*
|--------------------------------------------------------------------------
| Load role being edited
|--------------------------------------------------------------------------
*/

$editingRole = null;
$assignedPermissions = [];

if (isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];

    if ($editId > 0) {
        $stmt = $pdo->prepare("
            SELECT id, role_name
            FROM roles
            WHERE id = ?
        ");

        $stmt->execute([$editId]);

        $editingRole = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($editingRole) {
            if (strcasecmp($editingRole['role_name'], 'Super Admin') === 0) {
                $editingRole = null;
                $error = 'The Super Admin role is protected.';
            } else {
                $stmt = $pdo->prepare("
                    SELECT permission_id
                    FROM role_permissions
                    WHERE role_id = ?
                ");

                $stmt->execute([$editId]);

                $assignedPermissions = array_map(
                    'intval',
                    $stmt->fetchAll(PDO::FETCH_COLUMN)
                );
            }
        } else {
            $error = 'The selected role could not be found.';
        }
    }
}

/*
|--------------------------------------------------------------------------
| Search existing roles
|--------------------------------------------------------------------------
*/

$search = trim($_GET['search'] ?? '');

if ($search !== '') {
    $stmt = $pdo->prepare("
        SELECT
            r.id,
            r.role_name,
            COUNT(rp.permission_id) AS permission_count
        FROM roles r
        LEFT JOIN role_permissions rp
            ON rp.role_id = r.id
        WHERE r.role_name LIKE ?
        GROUP BY r.id, r.role_name
        ORDER BY r.role_name
    ");

    $stmt->execute(['%' . $search . '%']);

    $roles = $stmt->fetchAll(PDO::FETCH_ASSOC);

} else {
    $roles = $pdo->query("
        SELECT
            r.id,
            r.role_name,
            COUNT(rp.permission_id) AS permission_count
        FROM roles r
        LEFT JOIN role_permissions rp
            ON rp.role_id = r.id
        GROUP BY r.id, r.role_name
        ORDER BY r.role_name
    ")->fetchAll(PDO::FETCH_ASSOC);
}

/*
|--------------------------------------------------------------------------
| Statistics
|--------------------------------------------------------------------------
*/

$totalRoles = count($roles);
$totalPermissions = count($permissions);

$firstName = $_SESSION['full_name'] ?? 'Administrator';
?>

<!DOCTYPE html>
<html lang="en">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Roles & Permissions | GTS-Pesa</title>

<!-- Modern Typography -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<style>
:root {
    --primary: #0f2942;
    --primary-hover: #1a3d5f;
    --accent: #0284c7;
    --accent-light: #e0f2fe;
    --sidebar-bg: #0b192c;
    --sidebar-hover: rgba(255, 255, 255, 0.07);
    --background: #cae4ff;
    --surface: #ffffff;
    --text-main: #0f172a;
    --text-muted: #64748b;
    --border: #e2e8f0;

    /* Status & Accent Colors */
    --green: #10b981;
    --green-bg: #d1fae5;
    --green-text: #065f46;

    --red: #ef4444;
    --red-bg: #fee2e2;
    --red-text: #991b1b;

    --blue-bg: #dbeafe;
    --blue-text: #1e40af;

    --slate-bg: #f1f5f9;
    --slate-text: #475569;

    /* Shadows & Radii */
    --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
    --shadow-md: 0 4px 6px -1px rgba(15, 23, 42, 0.05), 0 2px 4px -2px rgba(15, 23, 42, 0.03);
    --shadow-lg: 0 10px 25px -5px rgba(15, 23, 42, 0.08), 0 8px 10px -6px rgba(15, 23, 42, 0.04);
    --radius-md: 10px;
    --radius-lg: 16px;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: var(--background);
    color: var(--text-main);
    font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif;
    -webkit-font-smoothing: antialiased;
    line-height: 1.5;
    overflow-x: hidden;
}

a {
    text-decoration: none;
}

/* Custom Scrollbar */
::-webkit-scrollbar {
    width: 6px;
    height: 6px;
}
::-webkit-scrollbar-track {
    background: transparent;
}
::-webkit-scrollbar-thumb {
    background: #cbd5e1;
    border-radius: 10px;
}
::-webkit-scrollbar-thumb:hover {
    background: #94a3b8;
}

.layout {
    display: flex;
    min-height: 100vh;
}

/* Sidebar */
.sidebar {
    width: 260px;
    background: linear-gradient(180deg, #0b192c 0%, #102542 100%);
    color: #f8fafc;
    padding: 24px 16px;
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
    border-right: 1px solid rgba(255,255,255,0.06);
}

.brand {
    font-size: 22px;
    font-weight: 800;
    letter-spacing: -0.5px;
    padding: 4px 12px 28px;
    display: flex;
    align-items: center;
    gap: 10px;
    color: white;
}

.brand-badge {
    background: linear-gradient(135deg, #38bdf8, #0284c7);
    color: white;
    width: 32px;
    height: 32px;
    border-radius: 8px;
    display: grid;
    place-items: center;
    font-size: 16px;
    font-weight: 800;
    box-shadow: 0 4px 12px rgba(2, 132, 199, 0.4);
    flex-shrink: 0;
}

.brand span {
    color: #38bdf8;
}

.sidebar nav {
    display: flex;
    flex-direction: column;
    flex: 1;
}

.sidebar-label {
    color: #64748b;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 1.2px;
    padding: 18px 12px 8px;
    text-transform: uppercase;
}

.sidebar a {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 11px 14px;
    margin-bottom: 4px;
    border-radius: var(--radius-md);
    color: #cbd5e1;
    font-size: 14px;
    font-weight: 500;
    transition: all 0.2s ease;
}

.sidebar a:hover {
    background: var(--sidebar-hover);
    color: #ffffff;
    transform: translateX(2px);
}

.sidebar a.active {
    background: linear-gradient(90deg, rgba(56, 189, 248, 0.16) 0%, rgba(56, 189, 248, 0.04) 100%);
    color: #38bdf8;
    font-weight: 600;
    box-shadow: inset 3px 0 0 #38bdf8;
}

.nav-icon {
    width: 18px;
    text-align: center;
    font-size: 15px;
    opacity: 0.85;
    flex-shrink: 0;
}

.sidebar .logout {
    margin-top: auto;
    padding-top: 12px;
    color: #fca5a5;
    border-top: 1px solid rgba(255,255,255,0.08);
}

.sidebar .logout:hover {
    background: rgba(239, 68, 68, 0.15);
    color: #fecaca;
}

/* Main Content Area */
.content {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
}

.topbar {
    height: 72px;
    background: rgba(255, 255, 255, 0.88);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
    border-bottom: 1px solid var(--border);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 0 32px;
    position: sticky;
    top: 0;
    z-index: 20;
}

.topbar-left {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
}

.drawer-toggle {
    display: none;
    width: 38px;
    height: 38px;
    border-radius: 9px;
    border: 1px solid var(--border);
    background: var(--surface);
    color: var(--text-main);
    font-size: 18px;
    line-height: 1;
    cursor: pointer;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.drawer-toggle:hover {
    border-color: var(--accent);
    color: var(--accent);
}

.topbar-title {
    font-weight: 700;
    font-size: 16px;
    color: var(--text-main);
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
}

.topbar-title-text {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.live-indicator {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 11px;
    font-weight: 600;
    background: var(--green-bg);
    color: var(--green-text);
    padding: 4px 10px;
    border-radius: 20px;
    flex-shrink: 0;
}

.live-dot {
    width: 6px;
    height: 6px;
    background: var(--green);
    border-radius: 50%;
    animation: pulse 2s infinite;
}

@keyframes pulse {
    0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7); }
    70% { box-shadow: 0 0 0 6px rgba(16, 185, 129, 0); }
    100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
}

.user-info {
    display: flex;
    align-items: center;
    gap: 10px;
    color: var(--text-main);
    font-size: 13px;
    font-weight: 600;
    background: var(--background);
    padding: 6px 14px 6px 8px;
    border-radius: 30px;
    border: 1px solid var(--border);
    flex-shrink: 0;
    max-width: 220px;
}

.user-name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.user-avatar {
    width: 28px;
    height: 28px;
    border-radius: 50%;
    background: var(--primary);
    color: white;
    display: grid;
    place-items: center;
    font-size: 12px;
    font-weight: 700;
    flex-shrink: 0;
}

.drawer-backdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.5);
    z-index: 35;
}

.drawer-backdrop.open {
    display: block;
}

main {
    padding: 32px;
    max-width: 1480px;
    width: 100%;
    margin: 0 auto;
}

.page-heading {
    display: flex;
    justify-content: space-between;
    align-items: flex-end;
    margin-bottom: 24px;
    gap: 16px;
    flex-wrap: wrap;
}

.page-heading h1 {
    margin: 0 0 6px;
    font-size: 26px;
    font-weight: 800;
    letter-spacing: -0.5px;
    color: var(--text-main);
}

.page-heading p {
    margin: 0;
    color: var(--text-muted);
    font-size: 14px;
}

.back-btn {
    background: var(--surface);
    border: 1px solid var(--border);
    padding: 10px 16px;
    border-radius: var(--radius-md);
    color: var(--text-main);
    font-size: 13px;
    font-weight: 600;
    box-shadow: var(--shadow-sm);
    display: inline-flex;
    align-items: center;
    gap: 8px;
    transition: all 0.2s ease;
    white-space: nowrap;
}

.back-btn:hover {
    border-color: var(--accent);
    color: var(--accent);
    transform: translateY(-1px);
}

.muted {
    color: var(--text-muted);
    font-size: 13px;
    overflow-wrap: anywhere;
}

/* Stats Grid */
.stats {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
    margin-bottom: 22px;
}

.stat {
    background: var(--surface);
    padding: 20px 22px;
    border-radius: var(--radius-lg);
    border: 1px solid var(--border);
    box-shadow: var(--shadow-md);
    position: relative;
    overflow: hidden;
    min-width: 0;
    transition: transform 0.2s ease, box-shadow 0.2s ease;
}

.stat:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-lg);
}

.stat::before {
    content: "";
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 3px;
}

.stat:nth-child(1)::before { background: linear-gradient(90deg, #0284c7, #38bdf8); }
.stat:nth-child(2)::before { background: linear-gradient(90deg, #059669, #34d399); }

.stat span {
    display: block;
    color: var(--text-muted);
    font-size: 11.5px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    margin-bottom: 8px;
}

.stat strong {
    font-size: 28px;
    font-weight: 800;
    letter-spacing: -0.5px;
    color: var(--text-main);
    font-variant-numeric: tabular-nums;
}

/* Panels */
.panel {
    background: var(--surface);
    padding: 22px;
    border-radius: var(--radius-lg);
    margin-bottom: 22px;
    border: 1px solid var(--border);
    box-shadow: var(--shadow-md);
}

.panel-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 18px;
}

.panel-header h2,
.panel > h2 {
    margin: 0 0 12px;
    font-size: 17px;
    font-weight: 700;
    color: var(--text-main);
}

.panel-header h2 {
    margin: 0;
}

.panel-badge {
    font-size: 12px;
    font-weight: 600;
    color: var(--text-muted);
    background: var(--background);
    padding: 5px 12px;
    border-radius: 20px;
    border: 1px solid var(--border);
}

h3 {
    margin: 0 0 4px;
    font-size: 15px;
    font-weight: 700;
    color: var(--text-main);
}

label.field-label {
    display: block;
    font-size: 12.5px;
    font-weight: 700;
    color: var(--text-main);
    margin-bottom: 7px;
}

input[type=text] {
    width: 100%;
    padding: 11px 14px;
    border: 1px solid var(--border);
    border-radius: var(--radius-md);
    background: #f8fafc;
    color: var(--text-main);
    font-family: inherit;
    font-size: 13.5px;
    font-weight: 500;
    min-width: 0;
    transition: all 0.2s ease;
}

input[type=text]:focus {
    outline: none;
    background: var(--surface);
    border-color: var(--accent);
    box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.12);
}

.role-name-input {
    margin-bottom: 20px;
}

button, .btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 10px 15px;
    border: 0;
    border-radius: var(--radius-md);
    background: linear-gradient(135deg, #0f2942 0%, #0284c7 100%);
    color: white;
    cursor: pointer;
    text-decoration: none;
    font-family: inherit;
    font-size: 13px;
    font-weight: 700;
    box-shadow: 0 3px 8px rgba(2, 132, 199, 0.2);
    transition: all 0.15s ease;
    white-space: nowrap;
}

button:hover, .btn:hover {
    transform: translateY(-1px);
    box-shadow: 0 5px 12px rgba(2, 132, 199, 0.28);
}

.secondary {
    background: var(--background);
    color: var(--text-main);
    border: 1px solid var(--border);
    box-shadow: none;
}

.secondary:hover {
    background: #e2e8f0;
    box-shadow: none;
}

/* Alerts */
.success, .error {
    padding: 14px 18px;
    border-radius: var(--radius-md);
    margin-bottom: 20px;
    font-size: 13.5px;
    font-weight: 600;
    display: flex;
    align-items: center;
    gap: 10px;
    overflow-wrap: anywhere;
}

.success {
    background: var(--green-bg);
    border-left: 4px solid var(--green);
    color: var(--green-text);
}

.error {
    background: var(--red-bg);
    border-left: 4px solid var(--red);
    color: var(--red-text);
}

/* Permissions Matrix */
.permission-toolbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    margin: 18px 0 16px;
    padding-top: 16px;
    border-top: 1px solid var(--border);
}

.toolbar-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.permission-groups {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px;
}

.permission-group {
    border: 1px solid var(--border);
    border-radius: 12px;
    overflow: hidden;
    background: #fafbfc;
    min-width: 0;
}

.group-header {
    padding: 12px 16px;
    background: #f1f5f9;
    border-bottom: 1px solid var(--border);
    font-weight: 700;
    font-size: 13.5px;
    color: var(--primary);
    text-transform: capitalize;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
}

.group-count {
    font-size: 11px;
    font-weight: 700;
    color: var(--text-muted);
    background: var(--surface);
    padding: 2px 8px;
    border-radius: 12px;
    border: 1px solid var(--border);
    flex-shrink: 0;
}

.permission-list {
    padding: 12px;
    display: grid;
    gap: 8px;
}

.permission {
    padding: 10px 12px;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 8px;
    overflow-wrap: anywhere;
    transition: border-color 0.15s ease, background-color 0.15s ease;
}

.permission:hover {
    border-color: var(--accent);
    background: #f0f9ff;
}

.permission label {
    display: flex;
    align-items: center;
    gap: 10px;
    cursor: pointer;
    font-family: 'JetBrains Mono', monospace;
    font-size: 12.5px;
    font-weight: 500;
    color: var(--text-main);
    margin: 0;
    overflow-wrap: anywhere;
}

.permission input {
    width: 17px;
    height: 17px;
    accent-color: var(--accent);
    flex-shrink: 0;
    cursor: pointer;
}

.form-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 20px;
}

/* Search & Table */
.search-form {
    display: grid;
    grid-template-columns: minmax(200px, 380px) auto auto;
    gap: 10px;
    margin-bottom: 18px;
    align-items: center;
}

.table-wrap {
    width: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    border-radius: 12px;
    border: 1px solid var(--border);
}

table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13.5px;
}

th, td {
    padding: 14px 16px;
    text-align: left;
    border-bottom: 1px solid var(--border);
    vertical-align: middle;
}

th {
    background: #f8fafc;
    color: var(--text-muted);
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.6px;
    white-space: nowrap;
}

tbody tr {
    transition: background-color 0.15s ease;
}

tbody tr:hover {
    background-color: #f8fafc;
}

.badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: var(--accent-light);
    color: var(--primary);
    padding: 5px 11px;
    border-radius: 20px;
    font-size: 11.5px;
    font-weight: 700;
    white-space: nowrap;
}

.protected {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    color: var(--slate-text);
    background: var(--slate-bg);
    border: 1px solid var(--border);
    padding: 6px 12px;
    border-radius: 8px;
    font-size: 12px;
    font-weight: 600;
    white-space: nowrap;
}

.empty {
    padding: 36px 20px;
    text-align: center;
    color: var(--text-muted);
    font-size: 14px;
}

.footer {
    text-align: center;
    color: var(--text-muted);
    padding: 28px 16px;
    font-size: 12.5px;
    margin-top: auto;
}

/* Slide-out Drawer on Narrow Screens */
@media (max-width: 900px) {
    .drawer-toggle {
        display: inline-flex;
    }

    .sidebar {
        position: fixed;
        top: 0;
        left: 0;
        bottom: 0;
        width: 265px;
        z-index: 40;
        transform: translateX(-100%);
        transition: transform 0.24s ease;
        box-shadow: var(--shadow-lg);
        overflow-y: auto;
    }

    .sidebar.open {
        transform: translateX(0);
    }

    .topbar {
        padding: 0 18px;
    }

    main {
        padding: 22px 18px;
    }
}

/* Responsive Card Layout for Roles Table */
@media (max-width: 820px) {
    .permission-groups {
        grid-template-columns: 1fr;
    }

    .table-wrap {
        border: none;
        overflow-x: visible;
    }

    table, thead, tbody, th, td, tr {
        display: block;
        width: 100%;
    }

    thead {
        display: none;
    }

    tbody tr {
        background: #f8fafc;
        border: 1px solid var(--border);
        border-radius: 14px;
        padding: 14px 16px;
        margin-bottom: 12px;
        box-shadow: var(--shadow-sm);
    }

    tbody tr:last-child {
        margin-bottom: 0;
    }

    tbody tr td {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        padding: 9px 0;
        border-bottom: 1px solid var(--border);
        text-align: right;
        overflow-wrap: anywhere;
    }

    tbody tr td:last-child {
        border-bottom: none;
        padding-top: 12px;
        padding-bottom: 2px;
        display: block;
        text-align: left;
    }

    tbody tr td::before {
        content: attr(data-label);
        font-size: 11px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: var(--text-muted);
        text-align: left;
        flex-shrink: 0;
    }

    tbody tr td:last-child::before {
        display: none;
    }

    tbody tr td.empty {
        display: block;
        text-align: center;
        border-bottom: none;
        background: var(--surface);
        border: 1px solid var(--border);
        border-radius: 14px;
    }

    tbody tr td.empty::before {
        display: none;
    }

    tbody tr td:last-child .btn,
    tbody tr td:last-child .protected {
        width: 100%;
    }
}

/* Phone View */
@media (max-width: 680px) {
    .topbar {
        height: 64px;
        padding: 0 14px;
    }

    .topbar-title {
        font-size: 14.5px;
        gap: 8px;
    }

    .live-indicator {
        display: none;
    }

    .user-info {
        padding: 5px 10px 5px 6px;
        max-width: 140px;
        font-size: 12px;
    }

    main {
        padding: 18px 12px;
    }

    .page-heading {
        margin-bottom: 18px;
        align-items: stretch;
    }

    .page-heading h1 {
        font-size: 22px;
    }

    .back-btn {
        justify-content: center;
    }

    .stats {
        gap: 10px;
        margin-bottom: 18px;
    }

    .stat {
        padding: 15px;
        border-radius: 12px;
    }

    .stat strong {
        font-size: 22px;
    }

    .panel {
        padding: 15px;
        border-radius: 12px;
        margin-bottom: 18px;
    }

    .search-form {
        grid-template-columns: 1fr;
        gap: 10px;
    }

    .search-form button,
    .search-form .btn,
    .toolbar-actions button,
    .form-actions button,
    .form-actions .btn {
        flex: 1;
    }
}

@media (max-width: 480px) {
    .stats {
        grid-template-columns: 1fr;
    }
}
</style>
</head>

<body>

<div class="drawer-backdrop" id="drawerBackdrop" onclick="closeSidebar()"></div>

<div class="layout">

<aside class="sidebar" id="sidebar">

<a href="index.php" class="brand">
    <div class="brand-badge">G</div>
    <div>GTS<span>-Pesa</span></div>
</a>

    <nav>
        <div class="sidebar-label">MAIN MENU</div>
        <a href="index.php">▦ Dashboard</a>
        <?php if (hasPermission('sms.view')): ?>
            <a href="sms_messages.php">✉ SMS Messages</a>
        <?php endif; ?>
        <?php if (hasPermission('transactions.view')): ?>
            <a href="transactions.php">↗ Transactions</a>
        <?php endif; ?>
        <?php if (hasPermission('claims.view')): ?>
            <a href="claims.php">▤ Claims</a>
        <?php endif; ?>
        <?php if (hasPermission('claims.approve')): ?>
            <a href="approvals.php">✓ Approvals</a>
        <?php endif; ?>

        <div class="sidebar-label">MANAGEMENT</div>
        <?php if (hasPermission('users.view')): ?>
            <a href="users.php">♙ Users</a>
        <?php endif; ?>
        <?php if (hasPermission('roles.manage')): ?>
            <a href="roles.php" class="active">⚙ Roles & Permissions</a>
        <?php endif; ?>
        <?php if (hasPermission('devices.manage')): ?>
            <a href="devices.php">▣ Android Devices</a>
        <?php endif; ?>
        <?php if (hasPermission('reports.view')): ?>
            <a href="reports.php">▥ Reports</a>
            <a href="claimed.php">▤ Claimed Report</a>
        <?php endif; ?>
        <a href="../logout.php" class="logout">↪ Logout</a>
    </nav>
</aside>

<div class="content">

<header class="topbar">
    <div class="topbar-left">
        <button
            type="button"
            class="drawer-toggle"
            id="drawerToggle"
            aria-label="Toggle navigation menu"
            aria-expanded="false"
            onclick="toggleSidebar()"
        >☰</button>
        <div class="topbar-title">
            <span class="topbar-title-text">Access Control</span>
            <span class="live-indicator"><span class="live-dot"></span> RBAC Active</span>
        </div>
    </div>

    <div class="user-info">
        <div class="user-avatar"><?= roleH(mb_substr($firstName, 0, 1)) ?></div>
        <span class="user-name"><?= roleH($firstName) ?></span>
    </div>
</header>

<main>

    <!-- Header -->

    <div class="page-heading">
        <div>
            <h1>Roles & Permissions</h1>
            <p>Control what each staff role can access and manage across GTS-Pesa.</p>
        </div>

        <a class="back-btn" href="index.php">
            ← Back to Dashboard
        </a>
    </div>

    <!-- Messages -->

    <?php if ($message): ?>
        <div class="success"><span>✓</span> <?= roleH($message) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="error"><span>!</span> <?= roleH($error) ?></div>
    <?php endif; ?>

    <!-- Statistics -->

    <div class="stats">

        <div class="stat">
            <span>Roles Found</span>
            <strong><?= number_format($totalRoles) ?></strong>
        </div>

        <div class="stat">
            <span>Available Permissions</span>
            <strong style="color:var(--accent)"><?= number_format($totalPermissions) ?></strong>
        </div>

    </div>

    <!-- Create / Edit Role -->

    <div class="panel">

        <h2>
            <?= $editingRole ? 'Edit Role' : 'Create New Role' ?>
        </h2>

        <p class="muted" style="margin: 0 0 18px;">
            Give the role a name, then select the permissions its users should have.
        </p>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= roleH($csrf) ?>"
            >

            <input
                type="hidden"
                name="action"
                value="<?= $editingRole ? 'update' : 'create' ?>"
            >

            <?php if ($editingRole): ?>
                <input
                    type="hidden"
                    name="role_id"
                    value="<?= (int)$editingRole['id'] ?>"
                >
            <?php endif; ?>

            <div class="role-name-input">
                <label class="field-label">Role Name</label>

                <input
                    type="text"
                    name="role_name"
                    maxlength="100"
                    required
                    placeholder="Example: Branch Supervisor"
                    value="<?= roleH($editingRole['role_name'] ?? '') ?>"
                >
            </div>

            <div class="permission-toolbar">
                <div>
                    <h3>Available Permissions</h3>
                    <span class="muted">
                        Select the actions this role is allowed to perform.
                    </span>
                </div>

                <div class="toolbar-actions">
                    <button type="button" class="secondary" onclick="selectAllPermissions()">
                        Select All
                    </button>

                    <button type="button" class="secondary" onclick="clearPermissions()">
                        Clear All
                    </button>
                </div>
            </div>

            <?php if (!$permissions): ?>

                <div class="empty">
                    No permissions have been created in the database yet.
                </div>

            <?php else: ?>

                <div class="permission-groups">

                    <?php foreach ($permissionGroups as $groupName => $groupPermissions): ?>

                        <div class="permission-group">

                            <div class="group-header">
                                <span><?= roleH($groupName) ?> Permissions</span>
                                <span class="group-count"><?= count($groupPermissions) ?></span>
                            </div>

                            <div class="permission-list">

                                <?php foreach ($groupPermissions as $permission): ?>

                                    <div class="permission">

                                        <label>
                                            <input
                                                type="checkbox"
                                                class="permission-checkbox"
                                                name="permissions[]"
                                                value="<?= (int)$permission['id'] ?>"
                                                <?= in_array(
                                                    (int)$permission['id'],
                                                    $assignedPermissions,
                                                    true
                                                ) ? 'checked' : '' ?>
                                            >

                                            <?= roleH($permission['permission_key']) ?>
                                        </label>

                                    </div>

                                <?php endforeach; ?>

                            </div>

                        </div>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

            <div class="form-actions">

                <button type="submit">
                    <?= $editingRole ? 'Save Role Changes' : 'Create Role' ?>
                </button>

                <?php if ($editingRole): ?>
                    <a class="btn secondary" href="roles.php">
                        Cancel Editing
                    </a>
                <?php endif; ?>

            </div>

        </form>

    </div>

    <!-- Existing Roles -->

    <div class="panel">

        <div class="panel-header">
            <h2>Existing Roles</h2>
            <span class="panel-badge"><?= number_format($totalRoles) ?> role(s)</span>
        </div>

        <form method="GET" class="search-form">

            <input
                type="text"
                name="search"
                placeholder="Search role name..."
                value="<?= roleH($search) ?>"
            >

            <button type="submit">Search</button>

            <a href="roles.php" class="btn secondary">Reset</a>

        </form>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Role Name</th>
                        <th>Assigned Permissions</th>
                        <th>Management</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (!$roles): ?>

                        <tr>
                            <td colspan="3" class="empty">
                                No roles found.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($roles as $role): ?>

                            <tr>

                                <td data-label="Role Name">
                                    <strong><?= roleH($role['role_name']) ?></strong>
                                </td>

                                <td data-label="Assigned Permissions">
                                    <span class="badge">
                                        <?= number_format((int)$role['permission_count']) ?>
                                        Permissions
                                    </span>
                                </td>

                                <td data-label="Management">

                                    <?php if (strcasecmp($role['role_name'], 'Super Admin') !== 0): ?>

                                        <a
                                            class="btn"
                                            href="roles.php?edit=<?= (int)$role['id'] ?>"
                                        >
                                            Manage Role
                                        </a>

                                    <?php else: ?>

                                        <span class="protected">
                                            Protected Role
                                        </span>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</main>

<footer class="footer">
    <strong>GTS-Pesa</strong> Payment Management System &bull; Ghannaway Tech Systems
</footer>

</div>
</div>

<script>
function toggleSidebar() {
    const sidebar = document.getElementById('sidebar');
    const backdrop = document.getElementById('drawerBackdrop');
    const toggleBtn = document.getElementById('drawerToggle');
    const isOpen = sidebar.classList.toggle('open');
    backdrop.classList.toggle('open', isOpen);
    if (toggleBtn) {
        toggleBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    }
}

function closeSidebar() {
    const sidebar = document.getElementById('sidebar');
    const backdrop = document.getElementById('drawerBackdrop');
    const toggleBtn = document.getElementById('drawerToggle');
    sidebar.classList.remove('open');
    backdrop.classList.remove('open');
    if (toggleBtn) {
        toggleBtn.setAttribute('aria-expanded', 'false');
    }
}

document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
        closeSidebar();
    }
});

function selectAllPermissions() {
    document.querySelectorAll('.permission-checkbox').forEach(function (checkbox) {
        checkbox.checked = true;
    });
}

function clearPermissions() {
    document.querySelectorAll('.permission-checkbox').forEach(function (checkbox) {
        checkbox.checked = false;
    });
}
</script>

</body>
</html>