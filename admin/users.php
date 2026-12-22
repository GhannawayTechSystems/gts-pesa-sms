<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/permissions.php';

requireLogin();
requirePermission('users.view');

$message = '';
$error = '';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['csrf_token'];
$currentUser = (int)currentUserId();

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// --------------------------------------------------
// LOAD ROLES
// --------------------------------------------------

$roles = $pdo->query("
    SELECT id, role_name
    FROM roles
    ORDER BY role_name
")->fetchAll(PDO::FETCH_ASSOC);

// --------------------------------------------------
// VALIDATE ROLE
// --------------------------------------------------

function validateRole(PDO $pdo, int $roleId): void {

    if ($roleId === 0) {
        return;
    }

    $stmt = $pdo->prepare("
        SELECT id FROM roles WHERE id = ? LIMIT 1
    ");

    $stmt->execute([$roleId]);

    if (!$stmt->fetch()) {
        throw new Exception('The selected role does not exist.');
    }
}

// --------------------------------------------------
// HANDLE FORM SUBMISSIONS
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    try {

        if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
            throw new Exception('Invalid security token. Refresh the page.');
        }

        $action = $_POST['action'] ?? '';

        // ------------------------------------------
        // CREATE USER
        // ------------------------------------------

        if ($action === 'create') {

            requirePermission('users.create');

            $name = trim($_POST['full_name'] ?? '');
            $username = trim($_POST['username'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            $password = $_POST['password'] ?? '';
            $roleId = (int)($_POST['role_id'] ?? 0);

            if ($name === '' || $username === '' || $password === '') {
                throw new Exception(
                    'Full name, username and password are required.'
                );
            }

            if (strlen($username) > 100) {
                throw new Exception('Username is too long.');
            }

            if (strlen($name) > 150) {
                throw new Exception('Full name is too long.');
            }

            if (strlen($password) < 8) {
                throw new Exception('Password must be at least 8 characters.');
            }

            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Enter a valid email address.');
            }

            validateRole($pdo, $roleId);

            // Check username and email separately.
            $check = $pdo->prepare("
                SELECT id
                FROM users
                WHERE username = ?
                LIMIT 1
            ");

            $check->execute([$username]);

            if ($check->fetch()) {
                throw new Exception('This username is already in use.');
            }

            if ($email !== '') {

                $check = $pdo->prepare("
                    SELECT id
                    FROM users
                    WHERE email = ?
                    LIMIT 1
                ");

                $check->execute([$email]);

                if ($check->fetch()) {
                    throw new Exception('This email is already in use.');
                }
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                INSERT INTO users (
                    full_name,
                    username,
                    email,
                    phone,
                    password_hash,
                    is_active,
                    created_at
                )
                VALUES (?, ?, ?, ?, ?, 1, NOW())
            ");

            $stmt->execute([
                $name,
                $username,
                $email ?: null,
                $phone ?: null,
                password_hash($password, PASSWORD_DEFAULT)
            ]);

            $userId = (int)$pdo->lastInsertId();

            if ($roleId > 0) {

                $stmt = $pdo->prepare("
                    INSERT INTO user_roles (user_id, role_id)
                    VALUES (?, ?)
                ");

                $stmt->execute([$userId, $roleId]);
            }

            $pdo->commit();

            $message = 'Staff account created successfully.';
        }

        // ------------------------------------------
        // UPDATE USER
        // ------------------------------------------

        elseif ($action === 'update') {

            requirePermission('users.edit');

            $userId = (int)($_POST['user_id'] ?? 0);
            $name = trim($_POST['full_name'] ?? '');
            $username = trim($_POST['username'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            $password = $_POST['password'] ?? '';
            $roleId = (int)($_POST['role_id'] ?? 0);

            if ($userId <= 0 || $name === '' || $username === '') {
                throw new Exception('Please provide valid user details.');
            }

            if (strlen($username) > 100 || strlen($name) > 150) {
                throw new Exception('Name or username is too long.');
            }

            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Enter a valid email address.');
            }

            if ($password !== '' && strlen($password) < 8) {
                throw new Exception('New password must be at least 8 characters.');
            }

            validateRole($pdo, $roleId);

            // Ensure account exists.
            $check = $pdo->prepare("
                SELECT id FROM users WHERE id = ? LIMIT 1
            ");

            $check->execute([$userId]);

            if (!$check->fetch()) {
                throw new Exception('Staff account not found.');
            }

            // Check duplicate username.
            $check = $pdo->prepare("
                SELECT id
                FROM users
                WHERE username = ? AND id != ?
                LIMIT 1
            ");

            $check->execute([$username, $userId]);

            if ($check->fetch()) {
                throw new Exception('Username already belongs to another user.');
            }

            // Check duplicate email only when supplied.
            if ($email !== '') {

                $check = $pdo->prepare("
                    SELECT id
                    FROM users
                    WHERE email = ? AND id != ?
                    LIMIT 1
                ");

                $check->execute([$email, $userId]);

                if ($check->fetch()) {
                    throw new Exception('Email already belongs to another user.');
                }
            }

            $pdo->beginTransaction();

            if ($password !== '') {

                $stmt = $pdo->prepare("
                    UPDATE users
                    SET full_name = ?,
                        username = ?,
                        email = ?,
                        phone = ?,
                        password_hash = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ");

                $stmt->execute([
                    $name,
                    $username,
                    $email ?: null,
                    $phone ?: null,
                    password_hash($password, PASSWORD_DEFAULT),
                    $userId
                ]);

            } else {

                $stmt = $pdo->prepare("
                    UPDATE users
                    SET full_name = ?,
                        username = ?,
                        email = ?,
                        phone = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ");

                $stmt->execute([
                    $name,
                    $username,
                    $email ?: null,
                    $phone ?: null,
                    $userId
                ]);
            }

            // Replace existing role assignment.
            $stmt = $pdo->prepare("
                DELETE FROM user_roles WHERE user_id = ?
            ");

            $stmt->execute([$userId]);

            if ($roleId > 0) {

                $stmt = $pdo->prepare("
                    INSERT INTO user_roles (user_id, role_id)
                    VALUES (?, ?)
                ");

                $stmt->execute([$userId, $roleId]);
            }

            $pdo->commit();

            $message = 'Staff account updated successfully.';
        }

        // ------------------------------------------
        // DISABLE USER
        // ------------------------------------------

        elseif ($action === 'disable') {

            requirePermission('users.disable');

            $userId = (int)($_POST['user_id'] ?? 0);

            if ($userId <= 0) {
                throw new Exception('Invalid staff account.');
            }

            if ($userId === $currentUser) {
                throw new Exception('You cannot deactivate your own account.');
            }

            $stmt = $pdo->prepare("
                UPDATE users
                SET is_active = 0
                WHERE id = ?
            ");

            $stmt->execute([$userId]);

            if ($stmt->rowCount() === 0) {

                $check = $pdo->prepare("
                    SELECT id, is_active FROM users WHERE id = ?
                ");

                $check->execute([$userId]);
                $existing = $check->fetch(PDO::FETCH_ASSOC);

                if (!$existing) {
                    throw new Exception('Staff account not found.');
                }
            }

            $message = 'Staff account deactivated.';
        }

        // ------------------------------------------
        // ACTIVATE USER
        // ------------------------------------------

        elseif ($action === 'activate') {

            requirePermission('users.disable');

            $userId = (int)($_POST['user_id'] ?? 0);

            if ($userId <= 0) {
                throw new Exception('Invalid staff account.');
            }

            $stmt = $pdo->prepare("
                UPDATE users
                SET is_active = 1
                WHERE id = ?
            ");

            $stmt->execute([$userId]);

            $message = 'Staff account activated successfully.';
        }

        else {
            throw new Exception('Unknown administrative action.');
        }

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('GTS-Pesa Users: ' . $e->getMessage());
        $error = $e->getMessage();
    }
}

// --------------------------------------------------
// SEARCH AND FILTERS
// --------------------------------------------------

$search = trim($_GET['search'] ?? '');
$filterRole = (int)($_GET['role'] ?? 0);
$filterStatus = $_GET['status'] ?? 'all';

$where = [];
$params = [];

if ($search !== '') {

    $where[] = "(
        u.full_name LIKE ?
        OR u.username LIKE ?
        OR u.email LIKE ?
        OR u.phone LIKE ?
    )";

    $term = '%' . $search . '%';

    array_push($params, $term, $term, $term, $term);
}

if ($filterRole > 0) {
    $where[] = "ur.role_id = ?";
    $params[] = $filterRole;
}

if ($filterStatus === 'active') {
    $where[] = "u.is_active = 1";
} elseif ($filterStatus === 'disabled') {
    $where[] = "u.is_active = 0";
}

$sql = "
    SELECT
        u.id,
        u.full_name,
        u.username,
        u.email,
        u.phone,
        u.is_active,
        u.created_at,
        r.role_name

    FROM users u

    LEFT JOIN user_roles ur ON ur.user_id = u.id
    LEFT JOIN roles r ON r.id = ur.role_id
";

if ($where) {
    $sql .= " WHERE " . implode(' AND ', $where);
}

$sql .= " ORDER BY u.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

// --------------------------------------------------
// STATISTICS
// --------------------------------------------------

$stats = $pdo->query("
    SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active,
        SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) AS disabled
    FROM users
")->fetch(PDO::FETCH_ASSOC);

$totalUsers = (int)($stats['total'] ?? 0);
$activeUsers = (int)($stats['active'] ?? 0);
$disabledUsers = (int)($stats['disabled'] ?? 0);

// --------------------------------------------------
// LOAD USER FOR EDITING
// --------------------------------------------------

$editingUser = null;
$editingRole = 0;

if (isset($_GET['edit']) && hasPermission('users.edit')) {

    $editId = (int)$_GET['edit'];

    $stmt = $pdo->prepare("
        SELECT id, full_name, username, email, phone
        FROM users
        WHERE id = ?
    ");

    $stmt->execute([$editId]);

    $editingUser = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($editingUser) {

        $stmt = $pdo->prepare("
            SELECT role_id
            FROM user_roles
            WHERE user_id = ?
            LIMIT 1
        ");

        $stmt->execute([$editId]);

        $editingRole = (int)$stmt->fetchColumn();
    }
}

$firstName = $_SESSION['full_name'] ?? 'Administrator';
?>

<!DOCTYPE html>
<html lang="en">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Staff Management | GTS-Pesa</title>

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

    --orange: #f59e0b;
    --orange-bg: #fef3c7;
    --orange-text: #92400e;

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

/* Stats Grid */
.stats {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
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
.stat:nth-child(3)::before { background: linear-gradient(90deg, #dc2626, #f87171); }

.stat small {
    display: block;
    color: var(--text-muted);
    font-size: 11.5px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.stat h2 {
    font-size: 28px;
    font-weight: 800;
    letter-spacing: -0.5px;
    margin: 10px 0 0;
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
    margin: 0 0 18px;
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

/* Form Controls */
.grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 14px;
}

.field-group {
    margin-bottom: 12px;
    min-width: 0;
}

label {
    display: block;
    font-size: 12.5px;
    font-weight: 700;
    color: var(--text-main);
    margin-bottom: 6px;
}

input, select {
    width: 100%;
    padding: 11px 13px;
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

input:focus, select:focus {
    outline: none;
    background: var(--surface);
    border-color: var(--accent);
    box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.12);
}

.form-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 8px;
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

.danger {
    background: linear-gradient(135deg, #dc2626 0%, #ef4444 100%);
    box-shadow: 0 3px 8px rgba(239, 68, 68, 0.22);
}

.danger:hover {
    box-shadow: 0 5px 12px rgba(239, 68, 68, 0.3);
}

.green {
    background: linear-gradient(135deg, #059669 0%, #10b981 100%);
    box-shadow: 0 3px 8px rgba(16, 185, 129, 0.22);
}

.green:hover {
    box-shadow: 0 5px 12px rgba(16, 185, 129, 0.3);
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

/* Filter Form */
.filter-form {
    display: grid;
    grid-template-columns: minmax(200px, 2fr) minmax(140px, 1fr) minmax(140px, 1fr) auto auto;
    gap: 12px;
    align-items: center;
    margin-bottom: 18px;
}

/* Table */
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
    padding: 13px 14px;
    border-bottom: 1px solid var(--border);
    text-align: left;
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

.username-pill {
    font-family: 'JetBrains Mono', monospace;
    font-size: 12px;
    font-weight: 600;
    background: #f1f5f9;
    color: var(--primary);
    padding: 4px 8px;
    border-radius: 6px;
    display: inline-block;
    overflow-wrap: anywhere;
}

.role-tag {
    display: inline-block;
    font-size: 12px;
    font-weight: 600;
    color: var(--primary);
    background: var(--accent-light);
    padding: 4px 10px;
    border-radius: 6px;
    white-space: nowrap;
}

.status-active {
    background: var(--green-bg);
    color: var(--green-text);
}

.status-disabled {
    background: var(--red-bg);
    color: var(--red-text);
}

.badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 11px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.3px;
    white-space: nowrap;
}

.badge::before {
    content: "";
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: currentColor;
}

.muted {
    color: var(--text-muted);
    font-size: 12px;
    overflow-wrap: anywhere;
}

.actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}

.inline-form {
    display: inline;
    margin: 0;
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

/* Tablet & Small Desktop */
@media (max-width: 1080px) {
    .filter-form {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .filter-form input[type="text"] {
        grid-column: 1 / -1;
    }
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

/* Mobile Card View for Staff Accounts */
@media (max-width: 820px) {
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
        align-items: flex-start;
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
        padding-top: 2px;
    }

    tbody tr td:last-child::before {
        display: none;
    }

    tbody tr td.empty {
        display: block;
        text-align: center;
        border-bottom: none;
    }

    tbody tr td.empty::before {
        display: none;
    }

    .actions {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
        gap: 8px;
        width: 100%;
    }

    .actions .inline-form,
    .actions .btn,
    .actions button {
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

    .grid {
        grid-template-columns: 1fr;
    }

    .stats {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
        margin-bottom: 18px;
    }

    .stat {
        padding: 15px;
        border-radius: 12px;
    }

    .stat h2 {
        font-size: 22px;
    }

    .panel {
        padding: 15px;
        border-radius: 12px;
        margin-bottom: 18px;
    }

    .filter-form {
        grid-template-columns: 1fr;
        gap: 10px;
    }

    .filter-form input[type="text"] {
        grid-column: auto;
    }

    .filter-form button,
    .filter-form .btn,
    .form-actions button,
    .form-actions .btn {
        width: 100%;
    }
}

@media (max-width: 400px) {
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
            <a href="users.php" class="active">♙ Users</a>
        <?php endif; ?>
        <?php if (hasPermission('roles.manage')): ?>
            <a href="roles.php">⚙ Roles & Permissions</a>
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
            <span class="topbar-title-text">Staff Management</span>
            <span class="live-indicator"><span class="live-dot"></span> Directory</span>
        </div>
    </div>

    <div class="user-info">
        <div class="user-avatar"><?= h(mb_substr($firstName, 0, 1)) ?></div>
        <span class="user-name"><?= h($firstName) ?></span>
    </div>
</header>

<main>

<!-- HEADER -->

<div class="page-heading">

    <div>
        <h1>Staff Management</h1>
        <p>Manage GTS-Pesa users, staff accounts and access roles.</p>
    </div>

    <a href="index.php" class="back-btn">
        ← Back to Dashboard
    </a>

</div>

<?php if ($message): ?>
    <div class="success"><span>✓</span> <?= h($message) ?></div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="error"><span>!</span> <?= h($error) ?></div>
<?php endif; ?>

<!-- STATISTICS -->

<div class="stats">

    <div class="stat">
        <small>Total Accounts</small>
        <h2><?= number_format($totalUsers) ?></h2>
    </div>

    <div class="stat">
        <small>Active Accounts</small>
        <h2 style="color:var(--green-text)">
            <?= number_format($activeUsers) ?>
        </h2>
    </div>

    <div class="stat">
        <small>Disabled Accounts</small>
        <h2 style="color:var(--red-text)">
            <?= number_format($disabledUsers) ?>
        </h2>
    </div>

</div>

<!-- CREATE / EDIT FORM -->

<?php if (hasPermission('users.create') || $editingUser): ?>

<div class="panel">

    <h2>
        <?= $editingUser ? 'Edit Staff Account' : 'Create Staff Account' ?>
    </h2>

    <form method="POST">

        <input type="hidden" name="csrf_token"
            value="<?= h($csrf) ?>">

        <input type="hidden" name="action"
            value="<?= $editingUser ? 'update' : 'create' ?>">

        <?php if ($editingUser): ?>

            <input type="hidden" name="user_id"
                value="<?= (int)$editingUser['id'] ?>">

        <?php endif; ?>

        <div class="grid">

            <div class="field-group">
                <label>Full Name</label>

                <input
                    type="text"
                    name="full_name"
                    maxlength="150"
                    required
                    value="<?= h($editingUser['full_name'] ?? '') ?>"
                    placeholder="Enter full name">
            </div>

            <div class="field-group">
                <label>Username</label>

                <input
                    type="text"
                    name="username"
                    maxlength="100"
                    required
                    value="<?= h($editingUser['username'] ?? '') ?>"
                    placeholder="Enter username">
            </div>

            <div class="field-group">
                <label>Email Address</label>

                <input
                    type="email"
                    name="email"
                    value="<?= h($editingUser['email'] ?? '') ?>"
                    placeholder="staff@example.com">
            </div>

            <div class="field-group">
                <label>Phone Number</label>

                <input
                    type="text"
                    name="phone"
                    value="<?= h($editingUser['phone'] ?? '') ?>"
                    placeholder="2547XXXXXXXX">
            </div>

            <div class="field-group">
                <label>
                    <?= $editingUser
                        ? 'New Password (leave blank to keep current)'
                        : 'Password' ?>
                </label>

                <input
                    type="password"
                    name="password"
                    minlength="8"
                    <?= $editingUser ? '' : 'required' ?>
                    autocomplete="new-password"
                    placeholder="<?= $editingUser ? 'Optional password reset' : 'Minimum 8 characters' ?>">
            </div>

            <div class="field-group">
                <label>Assign Role</label>

                <select name="role_id">

                    <option value="0">No role assigned</option>

                    <?php foreach ($roles as $role): ?>

                        <option
                            value="<?= (int)$role['id'] ?>"
                            <?= $editingRole === (int)$role['id'] ? 'selected' : '' ?>>

                            <?= h($role['role_name']) ?>

                        </option>

                    <?php endforeach; ?>

                </select>
            </div>

        </div>

        <div class="form-actions">
            <button type="submit">
                <?= $editingUser ? 'Save Changes' : 'Create Staff Account' ?>
            </button>

            <?php if ($editingUser): ?>

                <a href="users.php" class="btn secondary">
                    Cancel Editing
                </a>

            <?php endif; ?>
        </div>

    </form>

</div>

<?php endif; ?>

<!-- SEARCH AND FILTER -->

<div class="panel">

    <div class="panel-header">
        <h2>Staff Accounts</h2>
        <span class="panel-badge">
            <?= count($users) ?> matching account(s)
        </span>
    </div>

    <form method="GET" class="filter-form">

        <input
            type="text"
            name="search"
            placeholder="Search name, username, email or phone..."
            value="<?= h($search) ?>">

        <select name="role">

            <option value="0">All Roles</option>

            <?php foreach ($roles as $role): ?>

                <option
                    value="<?= (int)$role['id'] ?>"
                    <?= $filterRole === (int)$role['id'] ? 'selected' : '' ?>>

                    <?= h($role['role_name']) ?>

                </option>

            <?php endforeach; ?>

        </select>

        <select name="status">

            <option value="all" <?= $filterStatus === 'all' ? 'selected' : '' ?>>
                All Statuses
            </option>

            <option value="active" <?= $filterStatus === 'active' ? 'selected' : '' ?>>
                Active
            </option>

            <option value="disabled" <?= $filterStatus === 'disabled' ? 'selected' : '' ?>>
                Disabled
            </option>

        </select>

        <button type="submit">Filter</button>

        <a href="users.php" class="btn secondary">Clear</a>

    </form>

    <div class="table-wrap">

    <table>

        <thead>
        <tr>
            <th>Staff Member</th>
            <th>Username</th>
            <th>Contact</th>
            <th>Role</th>
            <th>Status</th>
            <th>Joined</th>
            <th>Actions</th>
        </tr>
        </thead>

        <tbody>

        <?php if (!$users): ?>

            <tr>
                <td colspan="7" class="empty">No staff accounts found.</td>
            </tr>

        <?php endif; ?>

        <?php foreach ($users as $user): ?>

        <tr>

            <td data-label="Staff Member">
                <strong><?= h($user['full_name']) ?></strong>
            </td>

            <td data-label="Username">
                <span class="username-pill"><?= h($user['username']) ?></span>
            </td>

            <td data-label="Contact">
                <div>
                    <?= h($user['email'] ?: 'No email') ?>
                    <div class="muted">
                        <?= h($user['phone'] ?: 'No phone') ?>
                    </div>
                </div>
            </td>

            <td data-label="Role">
                <span class="role-tag"><?= h($user['role_name'] ?? 'No role') ?></span>
            </td>

            <td data-label="Status">

                <?php if ((int)$user['is_active'] === 1): ?>

                    <span class="badge status-active">
                        Active
                    </span>

                <?php else: ?>

                    <span class="badge status-disabled">
                        Disabled
                    </span>

                <?php endif; ?>

            </td>

            <td data-label="Joined">
                <span class="muted">
                    <?= h($user['created_at'] ?? '') ?>
                </span>
            </td>

            <td data-label="Actions">

                <div class="actions">

                    <?php if (hasPermission('users.edit')): ?>

                        <a
                            class="btn"
                            href="?edit=<?= (int)$user['id'] ?>">

                            Edit

                        </a>

                    <?php endif; ?>

                    <?php if (hasPermission('users.disable')): ?>

                        <?php if ((int)$user['id'] !== $currentUser): ?>

                            <?php if ((int)$user['is_active'] === 1): ?>

                                <form method="POST"
                                    class="inline-form"
                                    onsubmit="return confirm('Deactivate this staff account?');">

                                    <input type="hidden" name="csrf_token"
                                        value="<?= h($csrf) ?>">

                                    <input type="hidden" name="action"
                                        value="disable">

                                    <input type="hidden" name="user_id"
                                        value="<?= (int)$user['id'] ?>">

                                    <button type="submit" class="danger">
                                        Disable
                                    </button>

                                </form>

                            <?php else: ?>

                                <form method="POST"
                                    class="inline-form"
                                    onsubmit="return confirm('Activate this staff account?');">

                                    <input type="hidden" name="csrf_token"
                                        value="<?= h($csrf) ?>">

                                    <input type="hidden" name="action"
                                        value="activate">

                                    <input type="hidden" name="user_id"
                                        value="<?= (int)$user['id'] ?>">

                                    <button type="submit" class="green">
                                        Activate
                                    </button>

                                </form>

                            <?php endif; ?>

                        <?php else: ?>

                            <span class="muted">Your account</span>

                        <?php endif; ?>

                    <?php endif; ?>

                </div>

            </td>

        </tr>

        <?php endforeach; ?>

        </tbody>

    </table>

    </div>

    <p class="muted" style="margin: 14px 0 0;">
        Showing <?= count($users) ?> matching staff accounts.
        Disabled accounts are retained in the database.
    </p>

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
</script>

</body>
</html>