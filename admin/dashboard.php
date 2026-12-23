<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/permissions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

requireLogin();

if (!hasPermission('dashboard.view')) {
    header('Location: claims.php');
    exit;
}

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function money($value): string
{
    return 'KES ' . number_format((float)$value, 2);
}

$totalAmount = 0;
$todayAmount = 0;
$unclaimed = 0;
$pending = 0;
$approved = 0;
$totalTransactions = 0;
$totalDevices = 0;
$activeDevices = 0;
$recentTransactions = [];
$recentDevices = [];
$chartLabels = [];
$chartValues = [];

$allowedStatusFilters = ['all', 'unclaimed', 'claimed', 'completed'];
$txStatusFilter = strtolower(trim($_GET['tx_status'] ?? 'all'));
if (!in_array($txStatusFilter, $allowedStatusFilters, true)) {
    $txStatusFilter = 'all';
}

try {
    // Financial statistics
    $totalAmount = (float)$pdo->query("
        SELECT COALESCE(SUM(amount), 0)
        FROM mpesa_transactions
    ")->fetchColumn();

    $todayAmount = (float)$pdo->query("
        SELECT COALESCE(SUM(amount), 0)
        FROM mpesa_transactions
        WHERE transaction_at >= CURDATE()
          AND transaction_at < CURDATE() + INTERVAL 1 DAY
    ")->fetchColumn();

    $unclaimed = (int)$pdo->query("
        SELECT COUNT(*)
        FROM mpesa_transactions
        WHERE handling_status = 'unclaimed'
    ")->fetchColumn();

    $totalTransactions = (int)$pdo->query("
        SELECT COUNT(*)
        FROM mpesa_transactions
    ")->fetchColumn();

    $pending = (int)$pdo->query("
        SELECT COUNT(*)
        FROM claims
        WHERE status = 'pending'
    ")->fetchColumn();

    $approved = (int)$pdo->query("
        SELECT COUNT(*)
        FROM claims
        WHERE status = 'approved'
    ")->fetchColumn();

    // Device statistics
    $totalDevices = (int)$pdo->query("
        SELECT COUNT(*)
        FROM devices
    ")->fetchColumn();

    $activeDevices = (int)$pdo->query("
        SELECT COUNT(*)
        FROM devices
        WHERE is_active = 1
    ")->fetchColumn();

    // Recent M-Pesa transactions (supports optional terminal status filter)
    if ($txStatusFilter !== 'all') {
        $stmt = $pdo->prepare("
            SELECT
                transaction_code,
                sender_name,
                sender_phone,
                amount,
                transaction_at,
                handling_status
            FROM mpesa_transactions
            WHERE handling_status = ?
            ORDER BY transaction_at DESC, id DESC
            LIMIT 10
        ");
        $stmt->execute([$txStatusFilter]);
    } else {
        $stmt = $pdo->query("
            SELECT
                transaction_code,
                sender_name,
                sender_phone,
                amount,
                transaction_at,
                handling_status
            FROM mpesa_transactions
            ORDER BY transaction_at DESC, id DESC
            LIMIT 10
        ");
    }

    $recentTransactions = $stmt->fetchAll();

    // Latest Android device activity
    $stmt = $pdo->query("
        SELECT
            d.device_code,
            d.device_name,
            d.phone_number,
            d.is_active,
            d.last_seen_at,
            hb.battery_level,
            hb.network_status,
            hb.app_version,
            hb.reported_at
        FROM devices d
        LEFT JOIN device_heartbeats hb
            ON hb.id = (
                SELECT MAX(h2.id)
                FROM device_heartbeats h2
                WHERE h2.device_id = d.id
            )
        ORDER BY d.last_seen_at DESC, d.id DESC
        LIMIT 8
    ");

    $recentDevices = $stmt->fetchAll();

    // Last seven days' collections
    $stmt = $pdo->query("
        SELECT
            DATE(transaction_at) AS payment_date,
            COALESCE(SUM(amount), 0) AS daily_total
        FROM mpesa_transactions
        WHERE transaction_at >= CURDATE() - INTERVAL 6 DAY
          AND transaction_at < CURDATE() + INTERVAL 1 DAY
        GROUP BY DATE(transaction_at)
        ORDER BY payment_date ASC
    ");

    $dailyResults = $stmt->fetchAll();

    $dailyMap = [];

    foreach ($dailyResults as $day) {
        $dailyMap[$day['payment_date']] = (float)$day['daily_total'];
    }

    for ($i = 6; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime("-$i days"));

        $chartLabels[] = strtoupper(date('D', strtotime($date)));
        $chartValues[] = $dailyMap[$date] ?? 0;
    }

} catch (PDOException $e) {
    error_log('GTS-Pesa dashboard error: ' . $e->getMessage());
    $dashboardError = 'Some dashboard information could not be loaded.';
}

$chartMaximum = max($chartValues ?: [0]);
$chartMaximum = $chartMaximum > 0 ? $chartMaximum : 1;
$sevenDayTotal = array_sum($chartValues);
$sevenDayAvg = count($chartValues) > 0 ? ($sevenDayTotal / count($chartValues)) : 0;
$avgTicket = $totalTransactions > 0 ? ($totalAmount / $totalTransactions) : 0;
$claimRate = $totalTransactions > 0 ? ((($totalTransactions - $unclaimed) / $totalTransactions) * 100) : 0;

$firstName = $_SESSION['full_name'] ?? 'Administrator';
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Terminal Dashboard | GTS-Pesa</title>

<!-- Modern Typography -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<style>
:root {
    --primary: #0f2942;
    --primary-hover: #1a3d5f;
    --accent: #0284c7;
    --accent-light: #e0f2fe;
    --sidebar-bg: #07111f;
    --sidebar-hover: rgba(56, 189, 248, 0.08);
    --background: #cae4ff;
    --surface: #ffffff;
    --terminal-surface: #0b1320;
    --terminal-border: #1e293b;
    --text-main: #0f172a;
    --text-muted: #64748b;
    --border: #e2e8f0;

    /* Trading Status & Accent Colors */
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

    --purple: #8b5cf6;
    --purple-bg: #ede9fe;
    --purple-text: #5b21b6;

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

.mono {
    font-family: 'JetBrains Mono', monospace;
    font-variant-numeric: tabular-nums;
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
    background: linear-gradient(180deg, #07111f 0%, #0d1b2e 100%);
    color: #f8fafc;
    padding: 24px 16px;
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
    border-right: 1px solid rgba(56, 189, 248, 0.12);
}

.brand {
    font-size: 22px;
    font-weight: 800;
    letter-spacing: -0.5px;
    padding: 4px 12px 24px;
    display: flex;
    align-items: center;
    gap: 10px;
    color: white;
}

.brand-badge {
    background: linear-gradient(135deg, #10b981, #0284c7);
    color: white;
    width: 32px;
    height: 32px;
    border-radius: 8px;
    display: grid;
    place-items: center;
    font-size: 16px;
    font-weight: 800;
    box-shadow: 0 4px 12px rgba(16, 185, 129, 0.35);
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
    background: linear-gradient(90deg, rgba(16, 185, 129, 0.18) 0%, rgba(56, 189, 248, 0.04) 100%);
    color: #34d399;
    font-weight: 600;
    box-shadow: inset 3px 0 0 #10b981;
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
    height: 70px;
    background: rgba(255, 255, 255, 0.9);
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

.product-badge {
    display: inline-flex;
    align-items: center;
    padding: 5px 9px;
    border: 1px solid #bae6fd;
    border-radius: 8px;
    background: var(--accent-light);
    color: #0369a1;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.02em;
    flex-shrink: 0;
}

.live-indicator {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-family: 'JetBrains Mono', monospace;
    font-size: 11px;
    font-weight: 700;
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

/* Trading Market Strip */
.ticker-strip {
    background: var(--terminal-surface);
    color: #e2e8f0;
    border-bottom: 1px solid var(--terminal-border);
    padding: 10px 32px;
    display: flex;
    align-items: center;
    gap: 20px;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    font-size: 12px;
}

.ticker-item {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    white-space: nowrap;
    flex-shrink: 0;
}

.ticker-sym {
    font-family: 'JetBrains Mono', monospace;
    font-weight: 700;
    color: #94a3b8;
    font-size: 11px;
    letter-spacing: 0.5px;
}

.ticker-val {
    font-family: 'JetBrains Mono', monospace;
    font-weight: 700;
    color: #f8fafc;
}

.ticker-up {
    color: #34d399;
    font-family: 'JetBrains Mono', monospace;
    font-weight: 600;
}

.ticker-warn {
    color: #fbbf24;
    font-family: 'JetBrains Mono', monospace;
    font-weight: 600;
}

.ticker-sep {
    color: #334155;
    user-select: none;
}

main {
    padding: 28px 32px;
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
    font-size: 25px;
    font-weight: 800;
    letter-spacing: -0.5px;
    color: var(--text-main);
}

.page-heading p {
    margin: 0;
    color: var(--text-muted);
    font-size: 14px;
}

.date-label {
    background: var(--surface);
    border: 1px solid var(--border);
    padding: 10px 16px;
    border-radius: var(--radius-md);
    color: var(--text-main);
    font-size: 12.5px;
    font-weight: 600;
    box-shadow: var(--shadow-sm);
    display: flex;
    align-items: center;
    gap: 8px;
    white-space: nowrap;
}

/* KPI Stat Cards */
.stats {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 18px;
}

.stat-card {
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

.stat-card:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-lg);
}

.stat-card::before {
    content: "";
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 3px;
}

.stat-card:nth-child(1)::before { background: linear-gradient(90deg, #0284c7, #38bdf8); }
.stat-card:nth-child(2)::before { background: linear-gradient(90deg, #059669, #34d399); }
.stat-card:nth-child(3)::before { background: linear-gradient(90deg, #d97706, #fbbf24); }
.stat-card:nth-child(4)::before { background: linear-gradient(90deg, #7c3aed, #a78bfa); }

.stat-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 14px;
}

.stat-icon {
    width: 40px;
    height: 40px;
    border-radius: 11px;
    display: grid;
    place-items: center;
    font-size: 18px;
    flex-shrink: 0;
}

.tag-pill {
    font-family: 'JetBrains Mono', monospace;
    font-size: 10.5px;
    font-weight: 700;
    padding: 3px 8px;
    border-radius: 6px;
    letter-spacing: 0.3px;
}

.tag-up {
    background: var(--green-bg);
    color: var(--green-text);
}

.tag-warn {
    background: var(--orange-bg);
    color: var(--orange-text);
}

.tag-info {
    background: var(--blue-bg);
    color: var(--blue-text);
}

.tag-purple {
    background: var(--purple-bg);
    color: var(--purple-text);
}

.blue { background: var(--blue-bg); color: var(--blue-text); }
.green { background: var(--green-bg); color: var(--green-text); }
.orange { background: var(--orange-bg); color: var(--orange-text); }
.purple { background: var(--purple-bg); color: var(--purple-text); }

.stat-card p {
    margin: 0 0 6px;
    font-size: 12px;
    font-weight: 700;
    color: var(--text-muted);
    text-transform: uppercase;
    letter-spacing: 0.4px;
}

.stat-card h2 {
    margin: 0;
    font-family: 'JetBrains Mono', monospace;
    font-size: 21px;
    font-weight: 700;
    letter-spacing: -0.5px;
    color: var(--text-main);
    overflow-wrap: anywhere;
    font-variant-numeric: tabular-nums;
}

.stat-footer {
    color: var(--text-muted);
    font-size: 12px;
    font-weight: 500;
    margin-top: 12px;
    padding-top: 10px;
    border-top: 1px solid #f1f5f9;
    overflow-wrap: anywhere;
}

/* Middle Grid: Chart & Quick Actions */
.grid-two {
    display: grid;
    grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr);
    gap: 20px;
    margin-top: 22px;
}

.panel {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-md);
    padding: 22px;
    min-width: 0;
}

.panel-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    flex-wrap: wrap;
    margin-bottom: 18px;
}

.panel-header h3 {
    margin: 0;
    font-size: 16px;
    font-weight: 700;
    color: var(--text-main);
}

.panel-header-right {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

.panel-badge {
    font-family: 'JetBrains Mono', monospace;
    font-size: 11.5px;
    font-weight: 600;
    color: var(--text-muted);
    background: var(--background);
    padding: 4px 10px;
    border-radius: 6px;
    border: 1px solid var(--border);
}

.panel-header a {
    color: var(--accent);
    font-size: 13px;
    font-weight: 600;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    transition: color 0.15s;
    white-space: nowrap;
}

.panel-header a:hover {
    color: var(--primary);
}

/* Terminal Chart Box */
.terminal-chart-box {
    background: var(--terminal-surface);
    border: 1px solid var(--terminal-border);
    border-radius: 12px;
    padding: 16px 14px 10px;
    color: #e2e8f0;
}

.terminal-stats-row {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    padding: 0 4px 12px;
    border-bottom: 1px solid rgba(148, 163, 184, 0.14);
    font-size: 11.5px;
}

.terminal-stat-item span {
    color: #94a3b8;
    margin-right: 4px;
}

.terminal-stat-item strong {
    font-family: 'JetBrains Mono', monospace;
    color: #f8fafc;
}

.chart {
    display: flex;
    align-items: flex-end;
    gap: 10px;
    height: 195px;
    padding: 26px 4px 0;
    border-bottom: 1px solid rgba(148, 163, 184, 0.25);
    background-image: linear-gradient(to bottom, rgba(148, 163, 184, 0.1) 1px, transparent 1px);
    background-size: 100% 45px;
}

.chart-column {
    flex: 1;
    min-width: 0;
    height: 100%;
    display: flex;
    flex-direction: column;
    justify-content: flex-end;
    align-items: center;
    gap: 8px;
    position: relative;
}

.bar {
    width: 100%;
    max-width: 44px;
    background: linear-gradient(180deg, #34d399 0%, #059669 100%);
    border-radius: 6px 6px 0 0;
    min-height: 4px;
    position: relative;
    transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
    cursor: pointer;
    box-shadow: 0 0 12px rgba(16, 185, 129, 0.18);
}

.bar:hover {
    background: linear-gradient(180deg, #6ee7b7 0%, #10b981 100%);
    transform: scaleY(1.03);
    transform-origin: bottom;
    box-shadow: 0 0 16px rgba(52, 211, 153, 0.45);
}

.bar::after {
    content: attr(title);
    position: absolute;
    bottom: calc(100% + 8px);
    left: 50%;
    transform: translateX(-50%) translateY(4px);
    background: #020617;
    color: #34d399;
    border: 1px solid rgba(52, 211, 153, 0.35);
    font-family: 'JetBrains Mono', monospace;
    font-size: 11px;
    font-weight: 700;
    padding: 5px 9px;
    border-radius: 6px;
    white-space: nowrap;
    opacity: 0;
    pointer-events: none;
    transition: all 0.2s ease;
    box-shadow: var(--shadow-md);
    z-index: 10;
}

.bar:hover::after {
    opacity: 1;
    transform: translateX(-50%) translateY(0);
}

.bar-label {
    font-family: 'JetBrains Mono', monospace;
    color: #94a3b8;
    font-size: 11px;
    font-weight: 600;
    padding-bottom: 4px;
}

.chart-caption {
    margin-top: 12px;
    font-size: 12px;
    color: var(--text-muted);
    display: flex;
    justify-content: space-between;
    gap: 10px;
    flex-wrap: wrap;
}

/* Quick Links Grid */
.quick-links {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 11px;
}

.quick-links a {
    border: 1px solid var(--border);
    background: #fafbfc;
    border-radius: 12px;
    padding: 13px 15px;
    color: var(--text-main);
    font-size: 13px;
    font-weight: 700;
    transition: all 0.2s ease;
    display: flex;
    flex-direction: column;
    min-width: 0;
}

.quick-links a:hover {
    background: var(--surface);
    border-color: var(--accent);
    box-shadow: 0 4px 12px rgba(2, 132, 199, 0.08);
    transform: translateY(-2px);
    color: var(--accent);
}

.quick-links span {
    display: block;
    font-size: 11.5px;
    font-weight: 500;
    color: var(--text-muted);
    margin-top: 3px;
}

/* Filter Pills on Order Book / Transactions */
.filter-pills {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
}

.filter-pill {
    font-family: 'JetBrains Mono', monospace;
    font-size: 11px;
    font-weight: 700;
    padding: 5px 10px;
    border-radius: 7px;
    border: 1px solid var(--border);
    background: var(--background);
    color: var(--text-muted);
    transition: all 0.15s ease;
}

.filter-pill:hover {
    border-color: var(--accent);
    color: var(--accent);
}

.filter-pill.active {
    background: var(--primary);
    border-color: var(--primary);
    color: #ffffff;
}

/* Tables & Data Sections */
.section-panel {
    margin-top: 22px;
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

th {
    text-align: left;
    color: var(--text-muted);
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.6px;
    padding: 13px 16px;
    background: #f8fafc;
    border-bottom: 1px solid var(--border);
    white-space: nowrap;
}

td {
    padding: 14px 16px;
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

.code-pill {
    font-family: 'JetBrains Mono', monospace;
    font-size: 12px;
    font-weight: 700;
    background: #f1f5f9;
    padding: 4px 8px;
    border-radius: 6px;
    color: var(--primary);
    letter-spacing: 0.3px;
    display: inline-block;
    overflow-wrap: anywhere;
}

.amount-cell {
    font-family: 'JetBrains Mono', monospace;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    color: var(--text-main);
    white-space: nowrap;
}

/* Status Pills with Dot Indicators */
.status {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 11px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.2px;
    white-space: nowrap;
}

.status::before {
    content: "";
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: currentColor;
}

.status.unclaimed,
.status.pending {
    background: var(--orange-bg);
    color: var(--orange-text);
}

.status.claimed {
    background: var(--blue-bg);
    color: var(--blue-text);
}

.status.completed,
.status.approved,
.status.online {
    background: var(--green-bg);
    color: var(--green-text);
}

.status.offline {
    background: var(--red-bg);
    color: var(--red-text);
}

/* Device Metrics Header Pills */
.device-metrics-bar {
    display: flex;
    gap: 14px;
    margin-bottom: 18px;
    flex-wrap: wrap;
}

.device-metric-pill {
    background: #f8fafc;
    border: 1px solid var(--border);
    padding: 10px 16px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    gap: 12px;
}

.device-metric-pill strong {
    font-family: 'JetBrains Mono', monospace;
    font-size: 18px;
    font-weight: 700;
}

.device-name {
    font-weight: 700;
    color: var(--text-main);
    font-size: 13.5px;
    overflow-wrap: anywhere;
}

.device-sub {
    display: block;
    color: var(--text-muted);
    font-size: 12px;
    margin-top: 2px;
    overflow-wrap: anywhere;
}

.empty {
    padding: 32px 18px;
    color: var(--text-muted);
    text-align: center;
    font-size: 14px;
}

.battery {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    font-family: 'JetBrains Mono', monospace;
    font-weight: 700;
    font-size: 12px;
    color: var(--green-text);
    background: var(--green-bg);
    padding: 3px 9px;
    border-radius: 6px;
    white-space: nowrap;
}

.alert {
    padding: 14px 18px;
    border-radius: var(--radius-md);
    background: var(--orange-bg);
    border-left: 4px solid var(--orange);
    color: var(--orange-text);
    margin-bottom: 20px;
    font-size: 13.5px;
    font-weight: 600;
}

.footer {
    text-align: center;
    color: var(--text-muted);
    padding: 28px 16px;
    font-size: 12.5px;
    margin-top: auto;
}

/* Tablet & Small Desktop */
@media (max-width: 1150px) {
    .stats {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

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

    .grid-two {
        grid-template-columns: 1fr;
    }

    .topbar,
    .ticker-strip {
        padding-left: 18px;
        padding-right: 18px;
    }

    main {
        padding: 22px 18px;
    }
}

/* Responsive Card Layout for Dashboard Tables */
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
        padding: 12px 15px;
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
        padding: 8px 0;
        border-top: none;
        border-bottom: 1px solid var(--border);
        text-align: right;
        overflow-wrap: anywhere;
    }

    tbody tr td:last-child {
        border-bottom: none;
    }

    tbody tr td::before {
        content: attr(data-label);
        font-size: 10.5px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: var(--text-muted);
        text-align: left;
        flex-shrink: 0;
        padding-top: 2px;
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
}

/* Phone View */
@media (max-width: 680px) {
    .topbar {
        height: 64px;
        padding: 0 14px;
    }

    .ticker-strip {
        padding: 8px 14px;
        gap: 14px;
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

    .date-label {
        justify-content: center;
    }

    .stats {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
    }

    .stat-card {
        padding: 15px;
        border-radius: 12px;
    }

    .stat-card h2 {
        font-size: 17px;
    }

    .panel {
        padding: 15px;
        border-radius: 12px;
    }

    .chart {
        gap: 6px;
        height: 170px;
    }
}

@media (max-width: 420px) {
    .stats, .quick-links {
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
        <a href="index.php" class="active">▦ Dashboard</a>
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
            <span class="product-badge">GTS-Pesa</span>
            <span class="topbar-title-text">Live Terminal</span>
            <span class="live-indicator"><span class="live-dot"></span> LIVE FEED</span>
        </div>
    </div>

    <div class="user-info">
        <div class="user-avatar"><?= h(mb_substr($firstName, 0, 1)) ?></div>
        <span class="user-name"><?= h($firstName) ?></span>
    </div>
</header>

<div class="ticker-strip" aria-label="Live operational ticker">
    <div class="ticker-item">
        <span class="ticker-sym">24H VOL</span>
        <span class="ticker-val"><?= h(money($todayAmount)) ?></span>
    </div>
    <span class="ticker-sep">|</span>
    <div class="ticker-item">
        <span class="ticker-sym">AVG TICKET</span>
        <span class="ticker-val"><?= h(money($avgTicket)) ?></span>
    </div>
    <span class="ticker-sep">|</span>
    <div class="ticker-item">
        <span class="ticker-sym">CLAIM RATIO</span>
        <span class="ticker-up"><?= number_format($claimRate, 1) ?>%</span>
    </div>
    <span class="ticker-sep">|</span>
    <div class="ticker-item">
        <span class="ticker-sym">OPEN QUEUE</span>
        <span class="ticker-warn"><?= number_format($unclaimed) ?> UNCLAIMED</span>
    </div>
    <span class="ticker-sep">|</span>
    <div class="ticker-item">
        <span class="ticker-sym">GATEWAYS</span>
        <span class="ticker-up"><?= number_format($activeDevices) ?>/<?= number_format($totalDevices) ?> ONLINE</span>
    </div>
</div>

<main>

<div class="page-heading">

<div>
    <h1>Transactions &amp; Collections Terminal</h1>
    <p>Real-time M-Pesa sms telemetry, claim queue depth, and Android gateway health.</p>
</div>

<div class="date-label">
    <span>📅</span> <span class="mono"><?= date('D, d M Y · H:i') ?> EAT</span>
</div>

</div>

<?php if (!empty($dashboardError)): ?>
<div class="alert"><?= h($dashboardError) ?></div>
<?php endif; ?>

<section class="stats">

<div class="stat-card">
    <div class="stat-top">
        <div class="stat-icon blue">💰</div>
        <span class="tag-pill tag-info"><?= number_format($totalTransactions) ?> TXNS</span>
    </div>
    <p>Cumulative Volume</p>
    <h2><?= money($totalAmount) ?></h2>
    <div class="stat-footer">
        Avg ticket: <strong class="mono"><?= h(money($avgTicket)) ?></strong>
    </div>
</div>

<div class="stat-card">
    <div class="stat-top">
        <div class="stat-icon green">↗</div>
        <span class="tag-pill tag-up">TODAY</span>
    </div>
    <p>Today's Inflow</p>
    <h2 style="color:var(--green-text)"><?= money($todayAmount) ?></h2>
    <div class="stat-footer">Payments received today (EAT)</div>
</div>

<div class="stat-card">
    <div class="stat-top">
        <div class="stat-icon orange">⌛</div>
        <span class="tag-pill tag-warn">BID QUEUE</span>
    </div>
    <p>Unclaimed Payments</p>
    <h2 style="color:var(--orange-text)"><?= number_format($unclaimed) ?></h2>
    <div class="stat-footer">Awaiting staff claim execution</div>
</div>

<div class="stat-card">
    <div class="stat-top">
        <div class="stat-icon purple">✓</div>
        <span class="tag-pill tag-purple"><?= number_format($approved) ?> SETTLED</span>
    </div>
    <p>Pending Approvals</p>
    <h2 style="color:var(--purple-text)"><?= number_format($pending) ?></h2>
    <div class="stat-footer">
        <?= number_format($approved) ?> claims approved
    </div>
</div>

</section>

<section class="grid-two">

<div class="panel">

<div class="panel-header">
    <h3>7-Day Inflow Volume</h3>
    <span class="panel-badge">7D · KES</span>
</div>

<div class="terminal-chart-box">
    <div class="terminal-stats-row">
        <div class="terminal-stat-item">
            <span>7D SUM:</span>
            <strong><?= h(money($sevenDayTotal)) ?></strong>
        </div>
        <div class="terminal-stat-item">
            <span>7D AVG:</span>
            <strong><?= h(money($sevenDayAvg)) ?></strong>
        </div>
        <div class="terminal-stat-item">
            <span>7D PEAK:</span>
            <strong style="color:#34d399"><?= h(money($chartMaximum)) ?></strong>
        </div>
    </div>

    <div class="chart">

    <?php foreach ($chartValues as $i => $value): ?>

    <div class="chart-column">

    <div class="bar"
         title="<?= h($chartLabels[$i] . ': ' . money($value)) ?>"
         style="height:<?= max(4, ($value / $chartMaximum) * 100) ?>%">
    </div>

    <div class="bar-label">
        <?= h($chartLabels[$i]) ?>
    </div>

    </div>

    <?php endforeach; ?>

    </div>
</div>

<div class="chart-caption">
    <span>Daily M-Pesa collection bars in KES.</span>
    <span>Hover or tap bars for exact figures</span>
</div>

</div>

<div class="panel">

<div class="panel-header">
    <h3>Execution Desk</h3>
    <span class="panel-badge">QUICK ACTIONS</span>
</div>

<div class="quick-links">

<?php if (hasPermission('claims.create') || hasPermission('claims.view')): ?>
<a href="claims.php">
    ▤ Claim Desk
    <span>Claim by code, phone or list</span>
</a>
<?php endif; ?>

<?php if (hasPermission('claims.approve')): ?>
<a href="approvals.php">
    ✓ Approvals Queue
    <span>Review pending claims</span>
</a>
<?php endif; ?>

<?php if (hasPermission('transactions.view')): ?>
<a href="transactions.php">
    ↗ Order / Txn Ledger
    <span>Inspect all M-Pesa entries</span>
</a>
<?php endif; ?>

<?php if (hasPermission('sms.view')): ?>
<a href="sms_messages.php">
    ✉ SMS Stream
    <span>Monitor raw gateway SMS</span>
</a>
<?php endif; ?>

<?php if (hasPermission('devices.manage')): ?>
<a href="devices.php">
    ▣ Gateways
    <span>Manage Android devices</span>
</a>
<?php endif; ?>

<?php if (hasPermission('reports.view')): ?>
<a href="reports.php">
    ▥ Analytics &amp; CSV
    <span>Financial &amp; staff reports</span>
</a>
<?php endif; ?>

<?php if (hasPermission('users.view')): ?>
<a href="users.php">
    ♙ Operators
    <span>Manage staff accounts</span>
</a>
<?php endif; ?>

</div>

</div>
</section>

<section class="panel section-panel">

<div class="panel-header">
    <h3>Live Transaction Tape</h3>
    <div class="panel-header-right">
        <div class="filter-pills" role="group" aria-label="Filter recent transactions by status">
            <?php foreach ($allowedStatusFilters as $pill): ?>
                <?php
                $pillUrl = $pill === 'all'
                    ? 'index.php'
                    : 'index.php?tx_status=' . urlencode($pill);
                ?>
                <a
                    href="<?= h($pillUrl) ?>"
                    class="filter-pill <?= $txStatusFilter === $pill ? 'active' : '' ?>"
                ><?= h(strtoupper($pill)) ?></a>
            <?php endforeach; ?>
        </div>

        <?php if (hasPermission('transactions.view')): ?>
        <a href="transactions.php">Full ledger →</a>
        <?php endif; ?>
    </div>
</div>

<div class="table-wrap">

<table>
<thead>
<tr>
    <th>Code</th>
    <th>Counterparty</th>
    <th>Amount</th>
    <th>Timestamp</th>
    <th>Status</th>
</tr>
</thead>

<tbody>

<?php if (empty($recentTransactions)): ?>

<tr>
    <td colspan="5" class="empty">No transactions found for this filter.</td>
</tr>

<?php else: ?>

<?php foreach ($recentTransactions as $transaction): ?>

<tr>
    <td data-label="Code"><strong class="code-pill"><?= h($transaction['transaction_code'] ?: 'N/A') ?></strong></td>

    <td data-label="Counterparty">
        <div>
            <strong><?= h($transaction['sender_name'] ?: 'Unknown sender') ?></strong>
            <span class="device-sub mono"><?= h($transaction['sender_phone'] ?? '') ?></span>
        </div>
    </td>

    <td data-label="Amount" class="amount-cell"><?= money($transaction['amount']) ?></td>

    <td data-label="Timestamp" class="mono">
        <?= $transaction['transaction_at']
            ? h(date('d M Y H:i', strtotime($transaction['transaction_at'])))
            : 'N/A' ?>
    </td>

    <td data-label="Status">
        <span class="status <?= h($transaction['handling_status']) ?>">
            <?= h($transaction['handling_status']) ?>
        </span>
    </td>
</tr>

<?php endforeach; ?>

<?php endif; ?>

</tbody>
</table>

</div>
</section>

<section class="panel section-panel">

<div class="panel-header">
    <h3>Android Gateway Nodes</h3>

    <?php if (hasPermission('devices.manage')): ?>
    <a href="devices.php">Manage gateways →</a>
    <?php endif; ?>
</div>

<div class="device-metrics-bar">
    <div class="device-metric-pill">
        <div>
            <strong><?= number_format($totalDevices) ?></strong>
            <span class="device-sub">Registered nodes</span>
        </div>
    </div>

    <div class="device-metric-pill">
        <div>
            <strong style="color:var(--green)">
                <?= number_format($activeDevices) ?>
            </strong>
            <span class="device-sub">Active nodes</span>
        </div>
    </div>
</div>

<div class="table-wrap">

<table>
<thead>
<tr>
    <th>Node</th>
    <th>Phone</th>
    <th>Battery</th>
    <th>Network</th>
    <th>Last Heartbeat</th>
    <th>Feed Status</th>
</tr>
</thead>

<tbody>

<?php if (empty($recentDevices)): ?>

<tr>
    <td colspan="6" class="empty">No Android devices registered yet.</td>
</tr>

<?php else: ?>

<?php foreach ($recentDevices as $device): ?>

<?php
$lastHeartbeat = $device['reported_at'] ?? null;
$isOnline = $device['is_active'] &&
    $lastHeartbeat &&
    strtotime($lastHeartbeat) >= time() - 300;
?>

<tr>

<td data-label="Node">
    <div>
        <span class="device-name">
            <?= h($device['device_name'] ?: $device['device_code']) ?>
        </span>
        <span class="device-sub mono"><?= h($device['device_code']) ?></span>
    </div>
</td>

<td data-label="Phone" class="mono"><?= h($device['phone_number'] ?: 'N/A') ?></td>

<td data-label="Battery">
    <?php if ($device['battery_level'] !== null): ?>
        <span class="battery">⚡ <?= (int)$device['battery_level'] ?>%</span>
    <?php else: ?>
        N/A
    <?php endif; ?>
</td>

<td data-label="Network" class="mono"><?= h($device['network_status'] ?: 'Unknown') ?></td>

<td data-label="Last Heartbeat" class="mono">
    <?= $lastHeartbeat
        ? h(date('d M H:i', strtotime($lastHeartbeat)))
        : 'Never' ?>
</td>

<td data-label="Feed Status">
    <span class="status <?= $isOnline ? 'online' : ($device['is_active'] ? 'offline' : 'unclaimed') ?>">
        <?= $isOnline ? 'Online' : ($device['is_active'] ? 'Offline' : 'Disabled') ?>
    </span>
</td>

</tr>

<?php endforeach; ?>

<?php endif; ?>

</tbody>
</table>

</div>
</section>

</main>

<footer class="footer">
    <strong>GTS-Pesa</strong> Mpesa &amp; Payment Terminal &bull; Ghannaway Tech Systems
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