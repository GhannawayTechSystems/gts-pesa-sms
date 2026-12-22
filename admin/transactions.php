<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/permissions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

requireLogin();
requirePermission('transactions.view');

function txnH($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function txnStatusClass(string $status): string
{
    switch ($status) {
        case 'unclaimed':
            return 'unclaimed';
        case 'claimed':
            return 'claimed';
        case 'completed':
            return 'completed';
        default:
            return 'default';
    }
}

function txnDate($date): string
{
    if (!$date) {
        return '-';
    }

    $timestamp = strtotime($date);

    return $timestamp ? date('d M Y, h:i A', $timestamp) : '-';
}

/*
|--------------------------------------------------------------------------
| Filters
|--------------------------------------------------------------------------
*/

$search = trim($_GET['search'] ?? '');
$status = trim($_GET['status'] ?? '');
$type = trim($_GET['type'] ?? '');
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo = trim($_GET['date_to'] ?? '');

$allowedStatuses = ['unclaimed', 'claimed', 'completed'];

if (!in_array($status, $allowedStatuses, true)) {
    $status = '';
}

/*
|--------------------------------------------------------------------------
| Validate date filters
|--------------------------------------------------------------------------
*/

if ($dateFrom !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $dateFrom = '';
}

if ($dateTo !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $dateTo = '';
}

/*
|--------------------------------------------------------------------------
| Build query conditions
|--------------------------------------------------------------------------
*/

$where = [];
$params = [];

if ($search !== '') {
    $where[] = "(
        mt.transaction_code LIKE ?
        OR mt.sender_name LIKE ?
        OR mt.sender_phone LIKE ?
        OR mt.recipient_name LIKE ?
        OR mt.recipient_phone LIKE ?
        OR mt.account_reference LIKE ?
        OR mt.sender_reference LIKE ?
    )";

    $term = '%' . $search . '%';

    for ($i = 0; $i < 7; $i++) {
        $params[] = $term;
    }
}

if ($status !== '') {
    $where[] = 'mt.handling_status = ?';
    $params[] = $status;
}

if ($type !== '') {
    $where[] = 'mt.transaction_type = ?';
    $params[] = $type;
}

if ($dateFrom !== '') {
    $where[] = 'mt.transaction_at >= ?';
    $params[] = $dateFrom . ' 00:00:00';
}

if ($dateTo !== '') {
    $where[] = 'mt.transaction_at <= ?';
    $params[] = $dateTo . ' 23:59:59';
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

/*
|--------------------------------------------------------------------------
| Pagination
|--------------------------------------------------------------------------
*/

$perPage = 25;

$page = max(1, (int)($_GET['page'] ?? 1));

$countStmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM mpesa_transactions mt
    $whereSql
");

$countStmt->execute($params);

$totalRecords = (int)$countStmt->fetchColumn();

$totalPages = max(1, (int)ceil($totalRecords / $perPage));

$page = min($page, $totalPages);

$offset = ($page - 1) * $perPage;

/*
|--------------------------------------------------------------------------
| Dashboard statistics
|--------------------------------------------------------------------------
*/

$statsStmt = $pdo->query("
    SELECT
        COUNT(*) AS total_transactions,
        COALESCE(SUM(amount), 0) AS total_amount,
        SUM(CASE WHEN handling_status = 'unclaimed' THEN 1 ELSE 0 END) AS unclaimed,
        SUM(CASE WHEN handling_status = 'claimed' THEN 1 ELSE 0 END) AS claimed,
        SUM(CASE WHEN handling_status = 'completed' THEN 1 ELSE 0 END) AS completed
    FROM mpesa_transactions
");

$stats = $statsStmt->fetch();

/*
|--------------------------------------------------------------------------
| Transaction types for filter
|--------------------------------------------------------------------------
*/

$typeStmt = $pdo->query("
    SELECT DISTINCT transaction_type
    FROM mpesa_transactions
    WHERE transaction_type IS NOT NULL
      AND transaction_type <> ''
    ORDER BY transaction_type
");

$transactionTypes = $typeStmt->fetchAll(PDO::FETCH_COLUMN);

/*
|--------------------------------------------------------------------------
| Load transactions
|--------------------------------------------------------------------------
*/

$sql = "
    SELECT
        mt.id,
        mt.sms_id,
        mt.transaction_code,
        mt.transaction_type,
        mt.amount,
        mt.sender_name,
        mt.sender_phone,
        mt.sender_reference,
        mt.recipient_name,
        mt.recipient_phone,
        mt.account_reference,
        mt.transaction_at,
        mt.handling_status,
        mt.created_at,

        sm.sender AS sms_sender,
        sm.received_at AS sms_received_at,

        d.device_name,
        d.device_code

    FROM mpesa_transactions mt

    LEFT JOIN sms_messages sm
        ON sm.id = mt.sms_id

    LEFT JOIN devices d
        ON d.id = sm.device_id

    $whereSql

    ORDER BY mt.transaction_at DESC, mt.id DESC
    LIMIT $perPage OFFSET $offset
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$transactions = $stmt->fetchAll();

/*
|--------------------------------------------------------------------------
| Transaction details (for front pop-up modal)
|--------------------------------------------------------------------------
*/

$selectedTransaction = null;
$rawDetails = null;

$detailId = (int)($_GET['details'] ?? 0);

if ($detailId > 0) {
    $detailStmt = $pdo->prepare("
        SELECT
            mt.*,
            sm.sender AS sms_sender,
            sm.message_category,
            sm.processing_status,
            sm.received_at AS sms_received_at,
            sm.server_received_at,
            sm.processing_error,
            d.device_name,
            d.device_code,
            d.phone_number AS device_phone

        FROM mpesa_transactions mt

        LEFT JOIN sms_messages sm
            ON sm.id = mt.sms_id

        LEFT JOIN devices d
            ON d.id = sm.device_id

        WHERE mt.id = ?
        LIMIT 1
    ");

    $detailStmt->execute([$detailId]);
    $selectedTransaction = $detailStmt->fetch();

    if ($selectedTransaction && !empty($selectedTransaction['raw_details'])) {
        $decoded = json_decode($selectedTransaction['raw_details'], true);

        if (json_last_error() === JSON_ERROR_NONE) {
            $rawDetails = json_encode(
                $decoded,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        } else {
            $rawDetails = $selectedTransaction['raw_details'];
        }
    }
}

/*
|--------------------------------------------------------------------------
| Pagination & modal URL helpers
|--------------------------------------------------------------------------
*/

function txnPageUrl(int $page): string
{
    $query = $_GET;
    unset($query['details']);
    $query['page'] = $page;

    return 'transactions.php?' . http_build_query($query);
}

function txnDetailsUrl(int $id, int $page): string
{
    $query = $_GET;
    $query['page'] = $page;
    $query['details'] = $id;

    return 'transactions.php?' . http_build_query($query);
}

function txnCloseDetailsUrl(): string
{
    $query = $_GET;
    unset($query['details']);

    return 'transactions.php' . ($query ? '?' . http_build_query($query) : '');
}

$firstName = $_SESSION['full_name'] ?? 'Administrator';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>M-Pesa Transactions | GTS-Pesa</title>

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

        body.modal-open {
            overflow: hidden;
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
            font-size: 12px;
        }

        .small {
            display: block;
            color: var(--text-muted);
            font-size: 11.5px;
            margin-top: 2px;
        }

        /* Stats Grid */
        .stats {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 22px;
        }

        .stat {
            background: var(--surface);
            padding: 18px 20px;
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
        .stat:nth-child(3)::before { background: linear-gradient(90deg, #d97706, #fbbf24); }
        .stat:nth-child(4)::before { background: linear-gradient(90deg, #2563eb, #60a5fa); }
        .stat:nth-child(5)::before { background: linear-gradient(90deg, #10b981, #6ee7b7); }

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
            font-size: 21px;
            font-weight: 800;
            letter-spacing: -0.4px;
            color: var(--text-main);
            font-variant-numeric: tabular-nums;
            overflow-wrap: anywhere;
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
            font-size: 17px;
            font-weight: 700;
            margin: 0 0 18px;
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

        /* Filters */
        .filters {
            display: grid;
            grid-template-columns: minmax(210px, 2fr) repeat(4, minmax(130px, 1fr)) auto auto;
            gap: 12px;
            margin-bottom: 18px;
            align-items: center;
        }

        input, select {
            width: 100%;
            padding: 11px 13px;
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
            background: #f8fafc;
            color: var(--text-main);
            font-family: inherit;
            font-size: 13px;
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

        button, .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            border: 0;
            border-radius: var(--radius-md);
            padding: 11px 16px;
            cursor: pointer;
            font-family: inherit;
            font-size: 13px;
            font-weight: 700;
            text-decoration: none;
            color: white;
            background: linear-gradient(135deg, #0f2942 0%, #0284c7 100%);
            box-shadow: 0 4px 10px rgba(2, 132, 199, 0.2);
            transition: all 0.2s ease;
            white-space: nowrap;
        }

        button:hover, .btn:hover {
            transform: translateY(-1px);
            box-shadow: 0 6px 14px rgba(2, 132, 199, 0.3);
        }

        .btn-grey {
            background: var(--background);
            color: var(--text-main);
            border: 1px solid var(--border);
            box-shadow: none;
        }

        .btn-grey:hover {
            background: #e2e8f0;
            box-shadow: none;
        }

        .btn-small {
            padding: 7px 13px;
            font-size: 12px;
            border-radius: 8px;
        }

        /* Table */
        .table-wrap {
            width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            border-radius: 10px;
            border: 1px solid var(--border);
            margin-top: 8px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1020px;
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

        .txn-code {
            font-family: 'JetBrains Mono', monospace;
            font-size: 12px;
            font-weight: 600;
            background: #f1f5f9;
            color: var(--primary);
            padding: 4px 8px;
            border-radius: 6px;
            letter-spacing: 0.2px;
            white-space: nowrap;
        }

        .amount {
            font-weight: 700;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
            color: var(--text-main);
        }

        .type-tag {
            display: inline-block;
            font-size: 12px;
            font-weight: 600;
            color: var(--primary);
            background: var(--accent-light);
            padding: 4px 9px;
            border-radius: 6px;
            white-space: nowrap;
        }

        /* Status Pills with Dot */
        .status {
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

        .status::before {
            content: "";
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: currentColor;
        }

        .unclaimed {
            background: var(--orange-bg);
            color: var(--orange-text);
        }

        .claimed {
            background: var(--blue-bg);
            color: var(--blue-text);
        }

        .completed {
            background: var(--green-bg);
            color: var(--green-text);
        }

        .default {
            background: var(--slate-bg);
            color: var(--slate-text);
        }

        /* Mobile Card List (hidden on desktop/tablet table view) */
        .mobile-txn-list {
            display: none;
        }

        .txn-mobile-card {
            background: #f8fafc;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 14px;
            margin-bottom: 12px;
        }

        .txn-mobile-card:last-child {
            margin-bottom: 0;
        }

        .txn-mobile-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            margin-bottom: 10px;
            flex-wrap: wrap;
        }

        .txn-mobile-amount-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            margin-bottom: 10px;
            flex-wrap: wrap;
        }

        .txn-mobile-amount {
            font-size: 16px;
            font-weight: 800;
            color: var(--text-main);
            font-variant-numeric: tabular-nums;
        }

        .txn-mobile-meta {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 8px 12px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 10px 12px;
            font-size: 12px;
        }

        .txn-mobile-meta-label {
            display: block;
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: var(--text-muted);
            margin-bottom: 2px;
        }

        .txn-mobile-meta-val {
            font-weight: 600;
            color: var(--text-main);
            overflow-wrap: anywhere;
        }

        .txn-mobile-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-top: 12px;
            padding-top: 10px;
            border-top: 1px solid var(--border);
        }

        /* Pagination */
        .pagination {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-top: 18px;
            padding-top: 4px;
        }

        .pagination-links {
            display: flex;
            gap: 6px;
            flex-wrap: wrap;
        }

        .pagination-links a {
            padding: 8px 13px;
            border-radius: 8px;
            background: var(--surface);
            border: 1px solid var(--border);
            color: var(--text-main);
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            box-shadow: var(--shadow-sm);
            transition: all 0.15s ease;
        }

        .pagination-links a:hover {
            border-color: var(--accent);
            color: var(--accent);
            background: var(--accent-light);
        }

        .pagination-links a.active {
            background: linear-gradient(135deg, #0f2942 0%, #0284c7 100%);
            border-color: transparent;
            color: white;
        }

        /* Front Pop-Up Details Modal */
        .details-modal-backdrop {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.62);
            backdrop-filter: blur(4px);
            -webkit-backdrop-filter: blur(4px);
            z-index: 60;
            align-items: center;
            justify-content: center;
            padding: 18px;
        }

        .details-modal-backdrop.open {
            display: flex;
        }

        .details-modal {
            width: 100%;
            max-width: 780px;
            max-height: 88vh;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow-lg);
            display: flex;
            flex-direction: column;
            overflow: hidden;
            animation: modalPop 0.18s ease-out;
        }

        @keyframes modalPop {
            from {
                opacity: 0;
                transform: translateY(12px) scale(0.98);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        .details-modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 16px 22px;
            border-bottom: 1px solid var(--border);
            background: #f8fafc;
            flex-shrink: 0;
        }

        .details-modal-header h2 {
            margin: 0;
            font-size: 17px;
            font-weight: 800;
            color: var(--text-main);
        }

        .details-modal-body {
            padding: 20px 22px;
            overflow-y: auto;
            -webkit-overflow-scrolling: touch;
            flex: 1;
        }

        .details-modal-footer {
            padding: 14px 22px;
            border-top: 1px solid var(--border);
            background: #f8fafc;
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            flex-shrink: 0;
        }

        .detail-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
            gap: 12px;
        }

        .detail-item {
            padding: 12px 14px;
            background: #f8fafc;
            border: 1px solid var(--border);
            border-radius: 10px;
            overflow-wrap: anywhere;
            min-width: 0;
        }

        .detail-item span {
            display: block;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-muted);
            margin-bottom: 5px;
        }

        .detail-item strong {
            font-size: 13.5px;
            font-weight: 700;
            color: var(--text-main);
        }

        .details-modal-body h3 {
            font-size: 13px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-muted);
            margin: 18px 0 10px;
        }

        .error-box {
            background: var(--red-bg);
            border: 1px solid #fecaca;
            border-left: 4px solid var(--red);
            color: var(--red-text);
            font-weight: 600;
        }

        pre {
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            background: #0b192c;
            color: #e0f2fe;
            font-family: 'JetBrains Mono', monospace;
            padding: 14px 16px;
            border-radius: 10px;
            border: 1px solid #1e3a5f;
            font-size: 12px;
            line-height: 1.6;
            overflow-x: auto;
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
        @media (max-width: 1250px) {
            .stats {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }

            .filters {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }

            .filters .search-field {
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

        /* Mobile View */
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
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 10px;
                margin-bottom: 18px;
            }

            .stat {
                padding: 15px;
                border-radius: 12px;
            }

            .stat strong {
                font-size: 18px;
            }

            .panel {
                padding: 15px;
                border-radius: 12px;
                margin-bottom: 18px;
            }

            .filters {
                grid-template-columns: 1fr;
                gap: 10px;
            }

            .filters .search-field {
                grid-column: auto;
            }

            .filters button,
            .filters .btn {
                width: 100%;
            }

            .table-wrap {
                display: none;
            }

            .mobile-txn-list {
                display: block;
            }

            .txn-mobile-meta {
                grid-template-columns: 1fr;
            }

            .txn-mobile-footer .btn-small {
                padding: 9px 14px;
                font-size: 13px;
            }

            .pagination {
                flex-direction: column;
                align-items: stretch;
                text-align: center;
            }

            .pagination-links {
                justify-content: center;
            }

            /* Mobile Modal Sheet */
            .details-modal-backdrop {
                padding: 0;
                align-items: flex-end;
            }

            .details-modal {
                max-width: 100%;
                max-height: 92vh;
                border-bottom-left-radius: 0;
                border-bottom-right-radius: 0;
            }

            .details-modal-header,
            .details-modal-body,
            .details-modal-footer {
                padding-left: 15px;
                padding-right: 15px;
            }

            .detail-grid {
                grid-template-columns: 1fr;
                gap: 10px;
            }

            .details-modal-footer .btn {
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

<body class="<?= $detailId > 0 ? 'modal-open' : '' ?>">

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
            <a href="transactions.php" class="active">↗ Transactions</a>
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
            <span class="topbar-title-text">Transaction Ledger</span>
            <span class="live-indicator"><span class="live-dot"></span> Synced</span>
        </div>
    </div>

    <div class="user-info">
        <div class="user-avatar"><?= txnH(mb_substr($firstName, 0, 1)) ?></div>
        <span class="user-name"><?= txnH($firstName) ?></span>
    </div>
</header>

<main>

    <div class="page-heading">
        <div>
            <h1>M-Pesa Transactions</h1>
            <p>View and monitor all payments received by GTS-Pesa.</p>
        </div>

        <a href="index.php" class="back-btn">
            ← Back to Dashboard
        </a>
    </div>

    <!-- Statistics -->

    <div class="stats">

        <div class="stat">
            <span>Total Transactions</span>
            <strong><?= number_format((int)$stats['total_transactions']) ?></strong>
        </div>

        <div class="stat">
            <span>Total Transaction Value</span>
            <strong style="color:var(--green-text)">KSh <?= number_format((float)$stats['total_amount'], 2) ?></strong>
        </div>

        <div class="stat">
            <span>Unclaimed</span>
            <strong style="color:var(--orange-text)"><?= number_format((int)$stats['unclaimed']) ?></strong>
        </div>

        <div class="stat">
            <span>Claimed</span>
            <strong style="color:var(--blue-text)"><?= number_format((int)$stats['claimed']) ?></strong>
        </div>

        <div class="stat">
            <span>Completed</span>
            <strong style="color:var(--green-text)"><?= number_format((int)$stats['completed']) ?></strong>
        </div>

    </div>

    <!-- Filters & Register -->

    <div class="panel">

        <div class="panel-header">
            <h2>Transaction Register</h2>
            <span class="panel-badge">
                Found <?= number_format($totalRecords) ?> transaction(s)
            </span>
        </div>

        <form method="GET" class="filters">

            <input
                class="search-field"
                type="text"
                name="search"
                placeholder="Search code, sender, phone or reference..."
                value="<?= txnH($search) ?>"
            >

            <select name="status">
                <option value="">All statuses</option>

                <?php foreach ($allowedStatuses as $item): ?>
                    <option
                        value="<?= txnH($item) ?>"
                        <?= $status === $item ? 'selected' : '' ?>
                    >
                        <?= ucfirst($item) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <select name="type">
                <option value="">All transaction types</option>

                <?php foreach ($transactionTypes as $item): ?>
                    <option
                        value="<?= txnH($item) ?>"
                        <?= $type === $item ? 'selected' : '' ?>
                    >
                        <?= txnH(ucwords(str_replace('_', ' ', $item))) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <input
                type="date"
                name="date_from"
                value="<?= txnH($dateFrom) ?>"
                title="From date"
            >

            <input
                type="date"
                name="date_to"
                value="<?= txnH($dateTo) ?>"
                title="To date"
            >

            <button type="submit">Apply Filters</button>

            <a href="transactions.php" class="btn btn-grey">
                Reset
            </a>

        </form>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Transaction Code</th>
                        <th>Type</th>
                        <th>Amount</th>
                        <th>Sender</th>
                        <th>Sender Phone</th>
                        <th>Recipient</th>
                        <th>Transaction Date</th>
                        <th>Device</th>
                        <th>Status</th>
                        <th>Details</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!$transactions): ?>

                    <tr>
                        <td colspan="10" class="empty">
                            No transactions found.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($transactions as $transaction): ?>

                        <tr>

                            <td>
                                <span class="txn-code">
                                    <?= txnH($transaction['transaction_code'] ?: 'TXN-' . $transaction['id']) ?>
                                </span>
                            </td>

                            <td>
                                <span class="type-tag">
                                    <?= txnH(ucwords(str_replace('_', ' ', $transaction['transaction_type'] ?? ''))) ?>
                                </span>
                            </td>

                            <td class="amount">
                                KSh <?= number_format((float)$transaction['amount'], 2) ?>
                            </td>

                            <td>
                                <strong><?= txnH($transaction['sender_name'] ?: '-') ?></strong>
                            </td>

                            <td>
                                <?= txnH($transaction['sender_phone'] ?: '-') ?>
                            </td>

                            <td>
                                <strong><?= txnH($transaction['recipient_name'] ?: '-') ?></strong>

                                <?php if ($transaction['recipient_phone']): ?>
                                    <div class="muted">
                                        <?= txnH($transaction['recipient_phone']) ?>
                                    </div>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?= txnDate($transaction['transaction_at']) ?>
                            </td>

                            <td>
                                <strong><?= txnH($transaction['device_name'] ?: $transaction['device_code'] ?: '-') ?></strong>
                            </td>

                            <td>
                                <span class="status <?= txnStatusClass($transaction['handling_status']) ?>">
                                    <?= txnH($transaction['handling_status']) ?>
                                </span>
                            </td>

                            <td>
                                <a
                                    class="btn btn-small"
                                    href="<?= txnH(txnDetailsUrl((int)$transaction['id'], $page)) ?>"
                                >
                                    View
                                </a>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <!-- Mobile Cards (<= 680px) -->
        <div class="mobile-txn-list">
            <?php if (!$transactions): ?>
                <div class="empty">No transactions found.</div>
            <?php else: ?>
                <?php foreach ($transactions as $transaction): ?>
                    <div class="txn-mobile-card">
                        <div class="txn-mobile-top">
                            <span class="txn-code">
                                <?= txnH($transaction['transaction_code'] ?: 'TXN-' . $transaction['id']) ?>
                            </span>
                            <span class="status <?= txnStatusClass($transaction['handling_status']) ?>">
                                <?= txnH($transaction['handling_status']) ?>
                            </span>
                        </div>

                        <div class="txn-mobile-amount-row">
                            <span class="txn-mobile-amount">
                                KSh <?= number_format((float)$transaction['amount'], 2) ?>
                            </span>
                            <span class="type-tag">
                                <?= txnH(ucwords(str_replace('_', ' ', $transaction['transaction_type'] ?? ''))) ?>
                            </span>
                        </div>

                        <div class="txn-mobile-meta">
                            <div>
                                <span class="txn-mobile-meta-label">Sender</span>
                                <span class="txn-mobile-meta-val"><?= txnH($transaction['sender_name'] ?: '-') ?></span>
                                <?php if ($transaction['sender_phone']): ?>
                                    <span class="small"><?= txnH($transaction['sender_phone']) ?></span>
                                <?php endif; ?>
                            </div>

                            <div>
                                <span class="txn-mobile-meta-label">Recipient</span>
                                <span class="txn-mobile-meta-val"><?= txnH($transaction['recipient_name'] ?: '-') ?></span>
                                <?php if ($transaction['recipient_phone']): ?>
                                    <span class="small"><?= txnH($transaction['recipient_phone']) ?></span>
                                <?php endif; ?>
                            </div>

                            <div>
                                <span class="txn-mobile-meta-label">Transaction Date</span>
                                <span class="txn-mobile-meta-val"><?= txnDate($transaction['transaction_at']) ?></span>
                            </div>

                            <div>
                                <span class="txn-mobile-meta-label">Device</span>
                                <span class="txn-mobile-meta-val"><?= txnH($transaction['device_name'] ?: $transaction['device_code'] ?: '-') ?></span>
                            </div>
                        </div>

                        <div class="txn-mobile-footer">
                            <span class="muted">ID #<?= (int)$transaction['id'] ?></span>
                            <a
                                class="btn btn-small"
                                href="<?= txnH(txnDetailsUrl((int)$transaction['id'], $page)) ?>"
                            >
                                View Details
                            </a>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <!-- Pagination -->

        <div class="pagination">

            <div class="muted">
                Page <?= $page ?> of <?= $totalPages ?>
                |
                Showing <?= count($transactions) ?> of <?= number_format($totalRecords) ?>
            </div>

            <div class="pagination-links">

                <?php if ($page > 1): ?>
                    <a href="<?= txnH(txnPageUrl(1)) ?>">First</a>
                    <a href="<?= txnH(txnPageUrl($page - 1)) ?>">Previous</a>
                <?php endif; ?>

                <?php
                $startPage = max(1, $page - 2);
                $endPage = min($totalPages, $page + 2);
                ?>

                <?php for ($p = $startPage; $p <= $endPage; $p++): ?>
                    <a
                        class="<?= $p === $page ? 'active' : '' ?>"
                        href="<?= txnH(txnPageUrl($p)) ?>"
                    >
                        <?= $p ?>
                    </a>
                <?php endfor; ?>

                <?php if ($page < $totalPages): ?>
                    <a href="<?= txnH(txnPageUrl($page + 1)) ?>">Next</a>
                    <a href="<?= txnH(txnPageUrl($totalPages)) ?>">Last</a>
                <?php endif; ?>

            </div>

        </div>

    </div>

</main>

<footer class="footer">
    <strong>GTS-Pesa</strong> Payment Management System &bull; Ghannaway Tech Systems
</footer>

</div>
</div>

<!-- Front Pop-Up Transaction Details Modal -->
<div
    class="details-modal-backdrop <?= $detailId > 0 ? 'open' : '' ?>"
    id="detailsModalBackdrop"
    role="dialog"
    aria-modal="true"
    aria-labelledby="detailsModalTitle"
    onclick="handleDetailsBackdropClick(event)"
>
    <div class="details-modal" onclick="event.stopPropagation()">
        <div class="details-modal-header">
            <h2 id="detailsModalTitle">
                Transaction Details<?= $selectedTransaction && !empty($selectedTransaction['transaction_code']) ? ' · ' . txnH($selectedTransaction['transaction_code']) : ($detailId > 0 ? ' #' . $detailId : '') ?>
            </h2>
            <button
                type="button"
                class="btn btn-grey btn-small"
                onclick="closeDetailsModal()"
                aria-label="Close transaction details"
            >✕</button>
        </div>

        <div class="details-modal-body">
            <?php if ($detailId > 0): ?>
                <?php if (!$selectedTransaction): ?>

                    <div class="empty">Transaction not found.</div>

                <?php else: ?>

                    <div class="detail-grid">

                        <div class="detail-item">
                            <span>Transaction Code</span>
                            <strong><span class="txn-code"><?= txnH($selectedTransaction['transaction_code'] ?: '-') ?></span></strong>
                        </div>

                        <div class="detail-item">
                            <span>Amount</span>
                            <strong>KSh <?= number_format((float)$selectedTransaction['amount'], 2) ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>Transaction Type</span>
                            <strong><?= txnH($selectedTransaction['transaction_type']) ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>Handling Status</span>
                            <strong>
                                <span class="status <?= txnStatusClass($selectedTransaction['handling_status']) ?>">
                                    <?= txnH($selectedTransaction['handling_status']) ?>
                                </span>
                            </strong>
                        </div>

                        <div class="detail-item">
                            <span>Sender Name</span>
                            <strong><?= txnH($selectedTransaction['sender_name'] ?: '-') ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>Sender Phone</span>
                            <strong><?= txnH($selectedTransaction['sender_phone'] ?: '-') ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>Sender Reference</span>
                            <strong><?= txnH($selectedTransaction['sender_reference'] ?: '-') ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>Recipient Name</span>
                            <strong><?= txnH($selectedTransaction['recipient_name'] ?: '-') ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>Recipient Phone</span>
                            <strong><?= txnH($selectedTransaction['recipient_phone'] ?: '-') ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>Account Reference</span>
                            <strong><?= txnH($selectedTransaction['account_reference'] ?: '-') ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>Transaction Date</span>
                            <strong><?= txnDate($selectedTransaction['transaction_at']) ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>SMS Received</span>
                            <strong><?= txnDate($selectedTransaction['sms_received_at']) ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>Receiving Device</span>
                            <strong><?= txnH($selectedTransaction['device_name'] ?: 'Unknown device') ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>Device Code</span>
                            <strong><?= txnH($selectedTransaction['device_code'] ?: '-') ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>SMS Processing Status</span>
                            <strong><?= txnH($selectedTransaction['processing_status'] ?: '-') ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>SMS Category</span>
                            <strong><?= txnH($selectedTransaction['message_category'] ?: '-') ?></strong>
                        </div>

                    </div>

                    <?php if (!empty($selectedTransaction['processing_error'])): ?>
                        <h3>SMS Processing Error</h3>
                        <div class="detail-item error-box">
                            <?= txnH($selectedTransaction['processing_error']) ?>
                        </div>
                    <?php endif; ?>

                    <h3>Stored Transaction Data</h3>

                    <?php if ($rawDetails !== null): ?>
                        <pre><?= txnH($rawDetails) ?></pre>
                    <?php else: ?>
                        <div class="empty">No stored transaction details.</div>
                    <?php endif; ?>

                <?php endif; ?>
            <?php endif; ?>
        </div>

        <div class="details-modal-footer">
            <button type="button" class="btn btn-grey" onclick="closeDetailsModal()">
                Close Details
            </button>
        </div>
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

function closeDetailsModal() {
    const modal = document.getElementById('detailsModalBackdrop');
    if (modal) {
        modal.classList.remove('open');
    }
    document.body.classList.remove('modal-open');

    const url = new URL(window.location.href);
    if (url.searchParams.has('details')) {
        url.searchParams.delete('details');
        window.history.replaceState({}, '', url.pathname + (url.searchParams.toString() ? '?' + url.searchParams.toString() : ''));
    }
}

function handleDetailsBackdropClick(event) {
    if (event.target === event.currentTarget) {
        closeDetailsModal();
    }
}

document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
        closeDetailsModal();
        closeSidebar();
    }
});
</script>

</body>
</html>