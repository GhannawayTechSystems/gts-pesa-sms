<?php
require_once __DIR__ . '/../includes/permissions.php';

requirePermission('sms.view');

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function smsDate($value): string
{
    if (!$value) {
        return 'N/A';
    }

    $time = strtotime($value);
    return $time ? date('d M Y, H:i:s', $time) : 'N/A';
}

// Filters
$search = trim($_GET['search'] ?? '');
$status = trim($_GET['status'] ?? '');
$category = trim($_GET['category'] ?? '');

$allowedStatuses = ['received', 'processed', 'ignored', 'failed'];

if (!in_array($status, $allowedStatuses, true)) {
    $status = '';
}

// Pagination
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 20;
$offset = ($page - 1) * $limit;

// Build query
$where = [];
$params = [];

if ($search !== '') {
    $where[] = "(
        s.sender LIKE :search_sender
        OR s.message LIKE :search_message
        OR s.message_hash LIKE :search_hash
        OR CAST(s.id AS CHAR) = :search_id
    )";

    $params['search_sender'] = "%{$search}%";
    $params['search_message'] = "%{$search}%";
    $params['search_hash'] = "%{$search}%";
    $params['search_id'] = $search;
}

if ($status !== '') {
    $where[] = "s.processing_status = :status";
    $params['status'] = $status;
}

if ($category !== '') {
    $where[] = "s.message_category = :category";
    $params['category'] = $category;
}

$whereSql = $where
    ? 'WHERE ' . implode(' AND ', $where)
    : '';

try {
    // Summary statistics
    $stats = $pdo->query("
        SELECT
            COUNT(*) AS total,
            SUM(processing_status = 'received') AS received,
            SUM(processing_status = 'processed') AS processed,
            SUM(processing_status = 'failed') AS failed,
            SUM(processing_status = 'ignored') AS ignored
        FROM sms_messages
    ")->fetch();

    // Total matching records
    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM sms_messages s
        {$whereSql}
    ");

    $countStmt->execute($params);
    $totalRows = (int)$countStmt->fetchColumn();

    $totalPages = max(1, (int)ceil($totalRows / $limit));

    if ($page > $totalPages) {
        $page = $totalPages;
        $offset = ($page - 1) * $limit;
    }

    // SMS records
    $stmt = $pdo->prepare("
        SELECT
            s.id,
            s.device_id,
            s.sender,
            s.message,
            s.message_hash,
            s.received_at,
            s.server_received_at,
            s.sim_slot,
            s.processing_status,
            s.message_category,
            s.processing_error,
            d.device_name,
            d.device_code
        FROM sms_messages s
        LEFT JOIN devices d ON d.id = s.device_id
        {$whereSql}
        ORDER BY s.id DESC
        LIMIT {$limit} OFFSET {$offset}
    ");

    $stmt->execute($params);
    $messages = $stmt->fetchAll();

    // Available categories
    $categories = $pdo->query("
        SELECT DISTINCT message_category
        FROM sms_messages
        WHERE message_category IS NOT NULL
          AND message_category != ''
        ORDER BY message_category
    ")->fetchAll(PDO::FETCH_COLUMN);

} catch (PDOException $e) {
    error_log('GTS-Pesa SMS page error: ' . $e->getMessage());
    die('Unable to load SMS messages. Check the PHP error log.');
}

$queryParams = $_GET;
unset($queryParams['page']);

function pageUrl($pageNumber, $queryParams): string
{
    $queryParams['page'] = $pageNumber;

    return '?' . http_build_query($queryParams);
}

$firstName = $_SESSION['full_name'] ?? 'Administrator';
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>SMS Messages | GTS-Pesa</title>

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

/* Summary Cards */
.cards {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 16px;
    margin-bottom: 22px;
}

.card {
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

.card:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-lg);
}

.card::before {
    content: "";
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 3px;
}

.card:nth-child(1)::before { background: linear-gradient(90deg, #0284c7, #38bdf8); }
.card:nth-child(2)::before { background: linear-gradient(90deg, #d97706, #fbbf24); }
.card:nth-child(3)::before { background: linear-gradient(90deg, #059669, #34d399); }
.card:nth-child(4)::before { background: linear-gradient(90deg, #dc2626, #f87171); }
.card:nth-child(5)::before { background: linear-gradient(90deg, #64748b, #94a3b8); }

.card p {
    color: var(--text-muted);
    font-size: 11.5px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    margin: 0 0 8px;
}

.card h2 {
    margin: 0;
    font-size: 24px;
    font-weight: 800;
    letter-spacing: -0.5px;
    color: var(--text-main);
    font-variant-numeric: tabular-nums;
}

/* Filters Panel */
.filters {
    background: var(--surface);
    padding: 18px 20px;
    border-radius: var(--radius-lg);
    border: 1px solid var(--border);
    box-shadow: var(--shadow-md);
    margin-bottom: 22px;
}

.filter-form {
    display: grid;
    grid-template-columns: minmax(220px, 2fr) minmax(150px, 1fr) minmax(150px, 1fr) auto auto;
    gap: 12px;
    align-items: center;
}

input, select {
    width: 100%;
    padding: 11px 14px;
    border-radius: var(--radius-md);
    border: 1px solid var(--border);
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

button[type="submit"] {
    background: linear-gradient(135deg, #0f2942 0%, #0284c7 100%);
    color: white;
    border: none;
    padding: 11px 20px;
    border-radius: var(--radius-md);
    cursor: pointer;
    font-family: inherit;
    font-size: 13.5px;
    font-weight: 700;
    transition: all 0.2s ease;
    box-shadow: 0 4px 10px rgba(2, 132, 199, 0.2);
    white-space: nowrap;
}

button[type="submit"]:hover {
    transform: translateY(-1px);
    box-shadow: 0 6px 14px rgba(2, 132, 199, 0.3);
}

.reset {
    color: var(--text-muted);
    background: var(--background);
    border: 1px solid var(--border);
    padding: 11px 16px;
    border-radius: var(--radius-md);
    font-size: 13px;
    font-weight: 600;
    text-align: center;
    transition: all 0.2s ease;
    white-space: nowrap;
}

.reset:hover {
    color: var(--text-main);
    background: #e2e8f0;
}

/* Table Panel */
.table-panel {
    background: var(--surface);
    border-radius: var(--radius-lg);
    border: 1px solid var(--border);
    box-shadow: var(--shadow-md);
    padding: 22px;
    overflow: hidden;
}

.table-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 18px;
}

.table-header h3 {
    margin: 0;
    font-size: 16px;
    font-weight: 700;
    color: var(--text-main);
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

.table-wrap {
    width: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    border-radius: 10px;
    border: 1px solid var(--border);
}

table {
    border-collapse: collapse;
    width: 100%;
    min-width: 920px;
    font-size: 13.5px;
}

th {
    background: #f8fafc;
    text-align: left;
    padding: 13px 15px;
    color: var(--text-muted);
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.6px;
    border-bottom: 1px solid var(--border);
    white-space: nowrap;
}

td {
    padding: 14px 15px;
    border-top: 1px solid var(--border);
    color: var(--text-main);
    vertical-align: middle;
}

tbody tr {
    transition: background-color 0.15s ease;
}

tbody tr:hover {
    background-color: #f8fafc;
}

.sms-id {
    font-family: 'JetBrains Mono', monospace;
    font-size: 12px;
    font-weight: 600;
    background: #f1f5f9;
    color: var(--primary);
    padding: 4px 8px;
    border-radius: 6px;
    white-space: nowrap;
}

.sender {
    font-weight: 700;
    color: var(--text-main);
    overflow-wrap: anywhere;
}

.small {
    display: block;
    color: var(--text-muted);
    font-size: 12px;
    margin-top: 2px;
    overflow-wrap: anywhere;
}

.category-tag {
    display: inline-block;
    font-size: 12px;
    font-weight: 600;
    color: var(--primary);
    background: var(--accent-light);
    padding: 4px 10px;
    border-radius: 6px;
    white-space: nowrap;
}

.message-preview {
    max-width: 340px;
    white-space: normal;
    line-height: 1.5;
    color: #334155;
    overflow-wrap: anywhere;
}

/* Status Badges with Dot */
.badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 11px;
    border-radius: 20px;
    font-size: 11.5px;
    font-weight: 700;
    text-transform: capitalize;
    letter-spacing: 0.2px;
    white-space: nowrap;
}

.badge::before {
    content: "";
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: currentColor;
}

.received { background: var(--orange-bg); color: var(--orange-text); }
.processed { background: var(--green-bg); color: var(--green-text); }
.failed { background: var(--red-bg); color: var(--red-text); }
.ignored { background: var(--slate-bg); color: var(--slate-text); }

.view-btn {
    background: var(--accent-light);
    color: var(--primary);
    padding: 7px 14px;
    border-radius: 8px;
    border: 1px solid transparent;
    cursor: pointer;
    font-family: inherit;
    font-size: 12.5px;
    font-weight: 700;
    transition: all 0.15s ease;
    white-space: nowrap;
}

.view-btn:hover {
    background: var(--accent);
    color: white;
    box-shadow: 0 3px 8px rgba(2, 132, 199, 0.25);
}

/* Mobile Card List (hidden on desktop/tablet table view) */
.mobile-sms-list {
    display: none;
}

.sms-mobile-card {
    background: #f8fafc;
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 14px;
    margin-bottom: 12px;
}

.sms-mobile-card:last-child {
    margin-bottom: 0;
}

.sms-mobile-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    margin-bottom: 10px;
    flex-wrap: wrap;
}

.sms-mobile-sender-row {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 8px;
    margin-bottom: 8px;
    flex-wrap: wrap;
}

.sms-mobile-msg {
    font-size: 13px;
    line-height: 1.5;
    color: #334155;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 8px;
    padding: 10px 12px;
    margin-bottom: 10px;
    overflow-wrap: anywhere;
}

.sms-mobile-meta {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    color: var(--text-muted);
    flex-wrap: wrap;
}

.sms-mobile-actions {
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
    padding: 18px 4px 2px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}

.pagination-buttons {
    display: flex;
    align-items: center;
    gap: 8px;
}

.pagination a {
    padding: 9px 14px;
    background: var(--surface);
    border: 1px solid var(--border);
    color: var(--text-main);
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
    box-shadow: var(--shadow-sm);
    transition: all 0.15s ease;
    white-space: nowrap;
}

.pagination a:hover {
    border-color: var(--accent);
    color: var(--accent);
    background: var(--accent-light);
}

.pagination span {
    color: var(--text-muted);
    font-size: 13px;
    font-weight: 600;
}

.empty {
    text-align: center;
    padding: 36px 20px;
    color: var(--text-muted);
    font-size: 14px;
}

/* Modal */
.modal {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.6);
    backdrop-filter: blur(4px);
    -webkit-backdrop-filter: blur(4px);
    z-index: 50;
    padding: 14px;
    align-items: center;
    justify-content: center;
}

.modal-box {
    background: var(--surface);
    width: 100%;
    max-width: 660px;
    max-height: 90vh;
    overflow: auto;
    -webkit-overflow-scrolling: touch;
    border-radius: var(--radius-lg);
    padding: 24px;
    border: 1px solid var(--border);
    box-shadow: var(--shadow-lg);
}

.modal-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 18px;
    padding-bottom: 14px;
    border-bottom: 1px solid var(--border);
}

.modal-top h3 {
    margin: 0;
    font-size: 18px;
    font-weight: 800;
    color: var(--text-main);
}

.modal-top button {
    background: var(--background);
    color: var(--text-main);
    border: 1px solid var(--border);
    padding: 7px 14px;
    border-radius: 8px;
    cursor: pointer;
    font-family: inherit;
    font-size: 12.5px;
    font-weight: 700;
    transition: all 0.15s ease;
}

.modal-top button:hover {
    background: #e2e8f0;
}

.modal-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 12px;
}

.detail {
    background: #f8fafc;
    border: 1px solid var(--border);
    padding: 12px 14px;
    border-radius: 10px;
    font-size: 13.5px;
    font-weight: 600;
    color: var(--text-main);
    min-width: 0;
    overflow-wrap: anywhere;
}

.detail strong {
    display: block;
    color: var(--text-muted);
    margin-bottom: 4px;
    font-size: 10.5px;
    font-weight: 700;
    letter-spacing: 0.6px;
    text-transform: uppercase;
}

.raw-message {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    background: var(--surface);
    border: 1px solid var(--border);
    padding: 14px;
    border-radius: 8px;
    line-height: 1.6;
    font-family: 'JetBrains Mono', monospace;
    font-size: 12.5px;
    font-weight: 500;
    color: var(--text-main);
    margin-top: 6px;
}

.footer {
    text-align: center;
    color: var(--text-muted);
    padding: 28px 16px;
    font-size: 12.5px;
    margin-top: auto;
}

/* Tablet & Small Desktop */
@media (max-width: 1180px) {
    .cards {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }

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

/* Mobile View: Card layout for SMS rows + stacked filters */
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

    .cards {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
        margin-bottom: 18px;
    }

    .card {
        padding: 14px;
        border-radius: 12px;
    }

    .card h2 {
        font-size: 20px;
    }

    .filters {
        padding: 14px;
        border-radius: 12px;
        margin-bottom: 18px;
    }

    .filter-form {
        grid-template-columns: 1fr;
        gap: 10px;
    }

    .filter-form button[type="submit"],
    .filter-form .reset {
        width: 100%;
    }

    .table-panel {
        padding: 14px;
        border-radius: 12px;
    }

    .table-wrap {
        display: none;
    }

    .mobile-sms-list {
        display: block;
    }

    .pagination {
        flex-direction: column;
        align-items: stretch;
        text-align: center;
        padding-top: 16px;
    }

    .pagination-buttons {
        justify-content: space-between;
    }

    .pagination-buttons a {
        flex: 1;
        text-align: center;
    }

    .modal {
        padding: 10px;
        align-items: flex-end;
    }

    .modal-box {
        padding: 18px;
        border-radius: 14px;
        max-height: 92vh;
    }

    .modal-grid {
        grid-template-columns: 1fr;
        gap: 10px;
    }
}

@media (max-width: 380px) {
    .cards {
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
            <a href="sms_messages.php" class="active">✉ SMS Messages</a>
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
            <span class="topbar-title-text">SMS Gateway Logs</span>
            <span class="live-indicator"><span class="live-dot"></span> Listener Ready</span>
        </div>
    </div>

    <div class="user-info">
        <div class="user-avatar"><?= h(mb_substr($firstName, 0, 1)) ?></div>
        <span class="user-name"><?= h($firstName) ?></span>
    </div>
</header>

<main>

<div class="page-heading">
    <div>
        <h1>SMS Messages</h1>
        <p>Monitor incoming SMS messages from your Android gateway devices.</p>
    </div>

    <a href="index.php" class="back-btn">← Back to Dashboard</a>
</div>

<section class="cards">

<div class="card">
    <p>Total SMS</p>
    <h2><?= number_format((int)$stats['total']) ?></h2>
</div>

<div class="card">
    <p>Received</p>
    <h2><?= number_format((int)$stats['received']) ?></h2>
</div>

<div class="card">
    <p>Processed</p>
    <h2 style="color:var(--green)"><?= number_format((int)$stats['processed']) ?></h2>
</div>

<div class="card">
    <p>Failed</p>
    <h2 style="color:var(--red)"><?= number_format((int)$stats['failed']) ?></h2>
</div>

<div class="card">
    <p>Ignored</p>
    <h2><?= number_format((int)$stats['ignored']) ?></h2>
</div>

</section>

<section class="filters">

<form method="GET" class="filter-form">

<input
    type="text"
    name="search"
    placeholder="Search sender, message, hash or ID..."
    value="<?= h($search) ?>"
>

<select name="status">
    <option value="">All statuses</option>

    <?php foreach ($allowedStatuses as $item): ?>
    <option value="<?= h($item) ?>"
        <?= $status === $item ? 'selected' : '' ?>>
        <?= ucfirst($item) ?>
    </option>
    <?php endforeach; ?>
</select>

<select name="category">
    <option value="">All categories</option>

    <?php foreach ($categories as $item): ?>
    <option value="<?= h($item) ?>"
        <?= $category === $item ? 'selected' : '' ?>>
        <?= h(ucwords(str_replace('_', ' ', $item))) ?>
    </option>
    <?php endforeach; ?>
</select>

<button type="submit">Filter SMS</button>

<a href="sms_messages.php" class="reset">Reset</a>

</form>

</section>

<section class="table-panel">

<div class="table-header">
    <h3>Incoming SMS records</h3>

    <span class="panel-badge">
        <?= number_format($totalRows) ?> matching messages
    </span>
</div>

<div class="table-wrap">

<table>

<thead>
<tr>
    <th>ID</th>
    <th>Sender</th>
    <th>Message</th>
    <th>Device</th>
    <th>Category</th>
    <th>Received</th>
    <th>Status</th>
    <th>Details</th>
</tr>
</thead>

<tbody>

<?php if (!$messages): ?>

<tr>
    <td colspan="8" class="empty">
        No SMS messages found.
    </td>
</tr>

<?php else: ?>

<?php foreach ($messages as $sms): ?>

<tr>

<td><span class="sms-id">#<?= (int)$sms['id'] ?></span></td>

<td>
    <span class="sender"><?= h($sms['sender'] ?: 'Unknown') ?></span>
    <span class="small">SIM <?= h($sms['sim_slot'] ?? 'N/A') ?></span>
</td>

<td>
    <div class="message-preview">
        <?= h(mb_strimwidth($sms['message'], 0, 110, '...')) ?>
    </div>
</td>

<td>
    <span class="sender"><?= h($sms['device_name'] ?: $sms['device_code'] ?: 'Unknown') ?></span>
    <span class="small"><?= h($sms['device_code'] ?? '') ?></span>
</td>

<td><span class="category-tag"><?= h($sms['message_category'] ?: 'Unclassified') ?></span></td>

<td>
    <?= h(smsDate($sms['received_at'] ?: $sms['server_received_at'])) ?>
</td>

<td>
    <span class="badge <?= h($sms['processing_status']) ?>">
        <?= h($sms['processing_status']) ?>
    </span>
</td>

<td>
    <button
        type="button"
        class="view-btn"
        onclick="showSms(this)"
        data-id="<?= (int)$sms['id'] ?>"
        data-sender="<?= h($sms['sender']) ?>"
        data-message="<?= h($sms['message']) ?>"
        data-category="<?= h($sms['message_category']) ?>"
        data-status="<?= h($sms['processing_status']) ?>"
        data-error="<?= h($sms['processing_error']) ?>"
        data-hash="<?= h($sms['message_hash']) ?>"
        data-received="<?= h(smsDate($sms['received_at'])) ?>"
        data-server="<?= h(smsDate($sms['server_received_at'])) ?>"
        data-device="<?= h($sms['device_code']) ?>"
    >View</button>
</td>

</tr>

<?php endforeach; ?>

<?php endif; ?>

</tbody>

</table>

</div>

<!-- Mobile Cards (<= 680px) -->
<div class="mobile-sms-list">
<?php if (!$messages): ?>
    <div class="empty">No SMS messages found.</div>
<?php else: ?>
    <?php foreach ($messages as $sms): ?>
        <div class="sms-mobile-card">
            <div class="sms-mobile-top">
                <span class="sms-id">#<?= (int)$sms['id'] ?></span>
                <span class="badge <?= h($sms['processing_status']) ?>">
                    <?= h($sms['processing_status']) ?>
                </span>
            </div>

            <div class="sms-mobile-sender-row">
                <span class="sender"><?= h($sms['sender'] ?: 'Unknown') ?></span>
                <span class="category-tag"><?= h($sms['message_category'] ?: 'Unclassified') ?></span>
            </div>

            <div class="sms-mobile-msg">
                <?= h(mb_strimwidth($sms['message'], 0, 140, '...')) ?>
            </div>

            <div class="sms-mobile-meta">
                <span>Device: <strong><?= h($sms['device_name'] ?: $sms['device_code'] ?: 'Unknown') ?></strong> (SIM <?= h($sms['sim_slot'] ?? 'N/A') ?>)</span>
                <span><?= h(smsDate($sms['received_at'] ?: $sms['server_received_at'])) ?></span>
            </div>

            <div class="sms-mobile-actions">
                <span class="small" style="margin:0;"><?= h($sms['device_code'] ?? '') ?></span>
                <button
                    type="button"
                    class="view-btn"
                    onclick="showSms(this)"
                    data-id="<?= (int)$sms['id'] ?>"
                    data-sender="<?= h($sms['sender']) ?>"
                    data-message="<?= h($sms['message']) ?>"
                    data-category="<?= h($sms['message_category']) ?>"
                    data-status="<?= h($sms['processing_status']) ?>"
                    data-error="<?= h($sms['processing_error']) ?>"
                    data-hash="<?= h($sms['message_hash']) ?>"
                    data-received="<?= h(smsDate($sms['received_at'])) ?>"
                    data-server="<?= h(smsDate($sms['server_received_at'])) ?>"
                    data-device="<?= h($sms['device_code']) ?>"
                >View Details</button>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>
</div>

<div class="pagination">
    <span>Page <?= $page ?> of <?= $totalPages ?></span>

    <div class="pagination-buttons">
        <?php if ($page > 1): ?>
        <a href="<?= h(pageUrl($page - 1, $queryParams)) ?>">← Previous</a>
        <?php endif; ?>

        <?php if ($page < $totalPages): ?>
        <a href="<?= h(pageUrl($page + 1, $queryParams)) ?>">Next →</a>
        <?php endif; ?>
    </div>
</div>

</section>

</main>

<footer class="footer">
    <strong>GTS-Pesa</strong> Payment Management System &bull; Ghannaway Tech Systems
</footer>

</div>
</div>

<div class="modal" id="smsModal" onclick="closeOutside(event)">

<div class="modal-box">

<div class="modal-top">
    <h3>SMS Details</h3>
    <button type="button" onclick="closeSms()">Close</button>
</div>

<div class="modal-grid">
    <div class="detail">
        <strong>SMS ID</strong>
        <span id="mId"></span>
    </div>

    <div class="detail">
        <strong>Sender</strong>
        <span id="mSender"></span>
    </div>

    <div class="detail">
        <strong>Device</strong>
        <span id="mDevice"></span>
    </div>

    <div class="detail">
        <strong>Category</strong>
        <span id="mCategory"></span>
    </div>

    <div class="detail">
        <strong>Processing status</strong>
        <span id="mStatus"></span>
    </div>

    <div class="detail">
        <strong>Processing error</strong>
        <span id="mError"></span>
    </div>

    <div class="detail">
        <strong>Phone received time</strong>
        <span id="mReceived"></span>
    </div>

    <div class="detail">
        <strong>Server received time</strong>
        <span id="mServer"></span>
    </div>
</div>

<div class="detail" style="margin-bottom:12px">
    <strong>Message hash</strong>
    <span id="mHash" style="font-family:'JetBrains Mono',monospace;font-size:12px;overflow-wrap:anywhere"></span>
</div>

<div class="detail" style="margin-bottom:0">
    <strong>Original SMS message</strong>
    <div class="raw-message" id="mMessage"></div>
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

document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
        closeSidebar();
        closeSms();
    }
});

function showSms(button) {
    const fields = {
        mId: 'id',
        mSender: 'sender',
        mDevice: 'device',
        mCategory: 'category',
        mStatus: 'status',
        mError: 'error',
        mReceived: 'received',
        mServer: 'server',
        mHash: 'hash',
        mMessage: 'message'
    };

    for (const [elementId, attribute] of Object.entries(fields)) {
        document.getElementById(elementId).textContent =
            button.dataset[attribute] || 'N/A';
    }

    document.getElementById('smsModal').style.display = 'flex';
}

function closeSms() {
    document.getElementById('smsModal').style.display = 'none';
}

function closeOutside(event) {
    if (event.target.id === 'smsModal') {
        closeSms();
    }
}
</script>

</body>
</html>