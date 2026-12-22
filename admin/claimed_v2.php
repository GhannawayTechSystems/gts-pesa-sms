<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/permissions.php';

requireLogin();
requirePermission('reports.view');

date_default_timezone_set('Africa/Nairobi');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ======================================================
// HELPERS
// ======================================================

function claimedH($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function claimedMoney($value, int $decimals = 2): string
{
    return number_format((float)$value, $decimals);
}

function claimedAmountCell($value): string
{
    $num = (float)$value;
    // Match the printed report: whole numbers without decimals if exact, otherwise 2 decimals
    if (floor($num) == $num) {
        return number_format($num, 0, '.', '');
    }
    return number_format($num, 2, '.', '');
}

function claimedDateValid($date): bool
{
    if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    $parts = explode('-', $date);
    return checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0]);
}

function claimedTimeValid($time): bool
{
    return is_string($time) &&
        preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time);
}

function claimedCsvValue($value): string
{
    $value = (string)($value ?? '');
    if (preg_match('/^[\s]*[=+\-@]/', $value)) {
        return "'" . $value;
    }
    return $value;
}

function claimedCsvRow($handle, array $values): void
{
    fputcsv($handle, array_map('claimedCsvValue', $values));
}

/**
 * Safely inspect table columns so we can pull optional fields
 * (like remarks/notes, transaction cost, or till number) without breaking
 * if your schema uses slightly different column names.
 */
function getTableColumns(PDO $pdo, string $table): array
{
    try {
        return $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        error_log("GTS-Pesa claimed.php column check ({$table}): " . $e->getMessage());
        return [];
    }
}

$mtCols    = getTableColumns($pdo, 'mpesa_transactions');
$claimCols = getTableColumns($pdo, 'claims');

// Detect optional columns on mpesa_transactions
$transCostCol = null;
foreach (['transaction_cost', 'trans_cost', 'cost', 'fee'] as $c) {
    if (in_array($c, $mtCols, true)) {
        $transCostCol = $c;
        break;
    }
}

$tillCol = null;
foreach (['till_number', 'till_no', 'till', 'paybill', 'shortcode', 'business_number', 'device_id'] as $c) {
    if (in_array($c, $mtCols, true)) {
        $tillCol = $c;
        break;
    }
}

// Detect optional remarks/notes column on claims
$remarksCol = null;
foreach (['remarks', 'notes', 'note', 'comment', 'description', 'reason'] as $c) {
    if (in_array($c, $claimCols, true)) {
        $remarksCol = $c;
        break;
    }
}

// ======================================================
// FILTER INPUTS
// ======================================================

$today = date('Y-m-d');

$fromDate = $_GET['from_date'] ?? $today;
$toDate   = $_GET['to_date']   ?? $today;
$fromTime = $_GET['from_time'] ?? '00:00';
$toTime   = $_GET['to_time']   ?? '23:59';

$claimedBy   = $_GET['claimed_by'] ?? 'all';
$tillFilter  = trim((string)($_GET['till_filter'] ?? ''));
$reportTitle = trim((string)($_GET['report_title'] ?? 'GTS-Pesa Transactions'));
if ($reportTitle === '') {
    $reportTitle = 'GTS-Pesa Transactions';
}
$export = $_GET['export'] ?? '';

$allowedExports = ['', 'csv', 'print'];

if (
    !claimedDateValid($fromDate) ||
    !claimedDateValid($toDate) ||
    !claimedTimeValid($fromTime) ||
    !claimedTimeValid($toTime)
) {
    http_response_code(400);
    exit('Invalid date or time filter.');
}

$startDateTime = $fromDate . ' ' . $fromTime . ':00';
$endDateTime   = $toDate . ' ' . $toTime . ':59';

if ($startDateTime > $endDateTime) {
    http_response_code(400);
    exit('Start date and time cannot be later than end date and time.');
}

if (!in_array($export, $allowedExports, true)) {
    http_response_code(400);
    exit('Invalid export option.');
}

// Staff list for filter dropdown
$staffStmt = $pdo->query("
    SELECT DISTINCT u.id, u.full_name
    FROM users u
    INNER JOIN claims c ON c.claimed_by = u.id
    ORDER BY u.full_name ASC
");
$claimingStaff = $staffStmt->fetchAll(PDO::FETCH_ASSOC);

if ($claimedBy !== 'all' && $claimedBy !== 'unclaimed') {
    $claimedById = filter_var($claimedBy, FILTER_VALIDATE_INT);
    if (!$claimedById || $claimedById < 1) {
        http_response_code(400);
        exit('Invalid staff selection.');
    }
    $claimedBy = (string)$claimedById;
}

// ======================================================
// BUILD QUERY
// ======================================================

$where = [
    'mt.transaction_at >= :start_datetime',
    'mt.transaction_at <= :end_datetime'
];

$params = [
    ':start_datetime' => $startDateTime,
    ':end_datetime'   => $endDateTime
];

if ($claimedBy === 'unclaimed') {
    $where[] = "latest_claim.claimed_by IS NULL";
} elseif ($claimedBy !== 'all') {
    $where[] = "latest_claim.claimed_by = :claimed_by";
    $params[':claimed_by'] = (int)$claimedBy;
}

if ($tillCol !== null && $tillFilter !== '') {
    $where[] = "mt.`{$tillCol}` = :till_filter";
    $params[':till_filter'] = $tillFilter;
}

$whereSQL = implode(' AND ', $where);

$transCostSelect = $transCostCol ? "COALESCE(mt.`{$transCostCol}`, 0)" : "0.0";
$tillSelect      = $tillCol ? "COALESCE(NULLIF(TRIM(mt.`{$tillCol}`), ''), '01 02')" : "'01 02'";
$remarksInner    = $remarksCol ? ", c1.`{$remarksCol}` AS claim_remarks" : ", '' AS claim_remarks";

$sql = "
    SELECT
        mt.id,
        mt.transaction_at,
        mt.transaction_code,
        COALESCE(NULLIF(TRIM(mt.sender_name), ''), 'N/A') AS sender_name,
        COALESCE(NULLIF(TRIM(mt.sender_phone), ''), 'N/A') AS sender_phone,
        COALESCE(NULLIF(TRIM(mt.account_reference), ''), 'N/A') AS account_reference,
        COALESCE(latest_claim.claim_remarks, '') AS remarks,
        {$transCostSelect} AS trans_cost,
        COALESCE(mt.amount, 0) AS amount,
        {$tillSelect} AS till_no,
        CASE
            WHEN claim_user.id IS NULL THEN 'UNCLAIMED'
            ELSE claim_user.full_name
        END AS claimed_by_name,
        CASE
            WHEN claim_user.id IS NULL THEN 0
            ELSE 1
        END AS is_claimed
    FROM mpesa_transactions mt
    LEFT JOIN (
        SELECT
            c1.transaction_id,
            c1.claimed_by
            {$remarksInner}
        FROM claims c1
        INNER JOIN (
            SELECT transaction_id, MAX(id) AS latest_claim_id
            FROM claims
            GROUP BY transaction_id
        ) latest ON latest.latest_claim_id = c1.id
    ) latest_claim ON latest_claim.transaction_id = mt.id
    LEFT JOIN users claim_user ON claim_user.id = latest_claim.claimed_by
    WHERE {$whereSQL}
    ORDER BY
        till_no ASC,
        is_claimed ASC,
        claimed_by_name ASC,
        mt.transaction_at DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ======================================================
// GROUP BY TILL -> CLAIMED BY
// ======================================================

$grouped = [];
$grandTotal = 0.0;
$totalCount = 0;

foreach ($rows as $r) {
    $till    = $r['till_no'];
    $claimer = $r['claimed_by_name'];

    if (!isset($grouped[$till])) {
        $grouped[$till] = [
            'total'   => 0.0,
            'groups'  => []
        ];
    }
    if (!isset($grouped[$till]['groups'][$claimer])) {
        $grouped[$till]['groups'][$claimer] = [
            'subtotal' => 0.0,
            'items'    => []
        ];
    }

    $amt = (float)$r['amount'];
    $grouped[$till]['groups'][$claimer]['items'][] = $r;
    $grouped[$till]['groups'][$claimer]['subtotal'] += $amt;
    $grouped[$till]['total'] += $amt;
    $grandTotal += $amt;
    $totalCount++;
}

// ======================================================
// EXPORT: CSV (MATCHES PRINTED REPORT STRUCTURE)
// ======================================================

if ($export === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mpesa-claimed-report-' . date('Ymd-His') . '.csv"');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");

    claimedCsvRow($out, [$reportTitle]);
    claimedCsvRow($out, ['GTS-Pesa Transactions']);
    claimedCsvRow($out, ["From: {$fromDate} {$fromTime}", "To: {$toDate} {$toTime}:59"]);
    claimedCsvRow($out, []);
    claimedCsvRow($out, ['DT received', 'Ref', 'Name', 'No#', 'Acc No', 'Remarks', 'Trans Cost', 'AMOUNT']);

    foreach ($grouped as $tillNo => $tillData) {
        claimedCsvRow($out, ["TILL: {$tillNo}"]);
        foreach ($tillData['groups'] as $claimerName => $groupData) {
            claimedCsvRow($out, ["Claimed By: {$claimerName}"]);
            foreach ($groupData['items'] as $item) {
                $dtFormatted = date('Y-m-d H:i', strtotime($item['transaction_at']));
                claimedCsvRow($out, [
                    $dtFormatted,
                    $item['transaction_code'] ?: 'N/A',
                    $item['sender_name'],
                    $item['sender_phone'],
                    $item['account_reference'],
                    $item['remarks'],
                    number_format((float)$item['trans_cost'], 1, '.', ''),
                    claimedAmountCell($item['amount'])
                ]);
            }
            claimedCsvRow($out, ['', '', '', '', '', '', 'Subtotal', claimedMoney($groupData['subtotal'], 2)]);
        }
        claimedCsvRow($out, ['', '', '', '', '', '', 'Till total:', claimedMoney($tillData['total'], 2)]);
        claimedCsvRow($out, []);
    }

    fclose($out);
    exit;
}

$printTimestamp = date('n/j/Y H.i.s');
$firstName = $_SESSION['full_name'] ?? 'Administrator';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Claimed Transactions Report | GTS-Pesa</title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<style>
:root {
    --primary: #0f2942;
    --primary-hover: #1a3d5f;
    --accent: #0284c7;
    --accent-light: #e0f2fe;
    --background: #cae4ff;
    --surface: #ffffff;
    --text-main: #0f172a;
    --text-muted: #64748b;
    --border: #e2e8f0;
    --radius-md: 10px;
    --radius-lg: 14px;
    --shadow-md: 0 4px 6px -1px rgba(15, 23, 42, 0.06);
}

* { box-sizing: border-box; }

body {
    margin: 0;
    background: var(--background);
    color: var(--text-main);
    font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif;
    line-height: 1.4;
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
}
.brand {
    font-size: 22px;
    font-weight: 800;
    padding: 4px 12px 28px;
    display: flex;
    align-items: center;
    gap: 10px;
    color: white;
    text-decoration: none;
}
.brand-badge {
    background: linear-gradient(135deg, #38bdf8, #0284c7);
    width: 32px; height: 32px;
    border-radius: 8px;
    display: grid; place-items: center;
    font-size: 16px; font-weight: 800;
}
.brand span { color: #38bdf8; }
.sidebar nav { display: flex; flex-direction: column; flex: 1; }
.sidebar-label {
    color: #64748b;
    font-size: 11px; font-weight: 700;
    letter-spacing: 1.2px;
    padding: 18px 12px 8px;
    text-transform: uppercase;
}
.sidebar a {
    display: flex; align-items: center; gap: 12px;
    padding: 11px 14px; margin-bottom: 4px;
    border-radius: var(--radius-md);
    color: #cbd5e1; font-size: 14px; font-weight: 500;
    text-decoration: none;
}
.sidebar a:hover { background: rgba(255,255,255,0.07); color: #fff; }
.sidebar a.active {
    background: linear-gradient(90deg, rgba(56,189,248,0.16) 0%, rgba(56,189,248,0.04) 100%);
    color: #38bdf8; font-weight: 600;
    box-shadow: inset 3px 0 0 #38bdf8;
}
.sidebar .logout {
    margin-top: auto;
    color: #fca5a5;
    border-top: 1px solid rgba(255,255,255,0.08);
    padding-top: 12px;
}

.content { flex: 1; min-width: 0; display: flex; flex-direction: column; }

.topbar {
    height: 72px;
    background: rgba(255,255,255,0.9);
    border-bottom: 1px solid var(--border);
    display: flex; align-items: center; justify-content: space-between;
    padding: 0 32px;
    position: sticky; top: 0; z-index: 20;
}
.topbar-title { font-weight: 700; font-size: 16px; }
.user-info {
    display: flex; align-items: center; gap: 10px;
    font-size: 13px; font-weight: 600;
    background: var(--background);
    padding: 6px 14px 6px 8px;
    border-radius: 30px;
}
.user-avatar {
    width: 28px; height: 28px; border-radius: 50%;
    background: var(--primary); color: #fff;
    display: grid; place-items: center; font-size: 12px;
}

main {
    padding: 28px 32px;
    max-width: 1200px;
    width: 100%;
    margin: 0 auto;
}

.page-heading {
    display: flex; justify-content: space-between; align-items: flex-end;
    margin-bottom: 20px; gap: 16px; flex-wrap: wrap;
}
.page-heading h1 { margin: 0 0 4px; font-size: 24px; font-weight: 800; }
.page-heading p { margin: 0; color: var(--text-muted); font-size: 13.5px; }

.filters {
    background: var(--surface);
    border-radius: var(--radius-lg);
    padding: 20px;
    margin-bottom: 24px;
    border: 1px solid var(--border);
    box-shadow: var(--shadow-md);
}
.filter-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 12px;
}
.field label {
    display: block; font-size: 12px; font-weight: 700; margin-bottom: 5px;
}
.field input, .field select {
    width: 100%;
    padding: 9px 11px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: #f8fafc;
    font-family: inherit;
    font-size: 13px;
}
.filter-actions {
    display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px;
}
.btn {
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    border: none; border-radius: 8px;
    padding: 9px 14px;
    background: linear-gradient(135deg, #0f2942 0%, #0284c7 100%);
    color: #fff; font-family: inherit; font-weight: 700; font-size: 12.5px;
    cursor: pointer; text-decoration: none;
}
.btn-dark { background: var(--primary); }
.btn-green { background: linear-gradient(135deg, #059669 0%, #10b981 100%); }
.btn-orange { background: linear-gradient(135deg, #d97706 0%, #f59e0b 100%); }

/* ======================================================
   PRINTABLE REPORT SHEET (MATCHES PHOTO LAYOUT)
   ====================================================== */
.report-sheet {
    background: #ffffff;
    color: #000000;
    font-family: Arial, Helvetica, sans-serif;
    padding: 36px 42px;
    border: 1px solid #d1d5db;
    box-shadow: var(--shadow-md);
    border-radius: 6px;
}

.sheet-title {
    text-align: center;
    font-size: 20px;
    font-weight: 700;
    text-decoration: underline;
    margin: 0 0 18px;
    letter-spacing: 0.5px;
}

.sheet-timestamp {
    text-align: right;
    font-size: 11px;
    margin-bottom: 18px;
}

.sheet-heading {
    font-size: 15px;
    font-weight: 700;
    text-decoration: underline;
    margin: 0 0 6px;
}

.sheet-range {
    font-size: 12px;
    margin-bottom: 22px;
}
.sheet-range span {
    margin-right: 20px;
}

.report-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 11px;
}

.report-table thead th {
    text-align: left;
    font-weight: 700;
    text-decoration: underline;
    padding: 4px 6px 6px 0;
    vertical-align: bottom;
    border-bottom: 1.5px solid #000;
    white-space: nowrap;
}

.report-table thead th.num,
.report-table tbody td.num {
    text-align: right;
    padding-right: 0;
    padding-left: 8px;
    white-space: nowrap;
}

.report-table tbody td {
    padding: 5px 6px 5px 0;
    vertical-align: top;
}

.till-row td {
    font-weight: 700;
    font-size: 11.5px;
    padding-top: 10px;
    padding-bottom: 4px;
}

.claimer-row td {
    font-weight: 700;
    font-size: 11.5px;
    padding-top: 8px;
    padding-bottom: 4px;
    padding-left: 36px;
}
.claimer-row span {
    text-decoration: underline;
}

.subtotal-row td {
    font-weight: 700;
    font-size: 11.5px;
    padding-top: 6px;
    padding-bottom: 10px;
}

.till-total-row td {
    font-weight: 700;
    font-size: 12px;
    padding-top: 14px;
    padding-bottom: 10px;
}
.till-total-val {
    text-decoration: underline;
}

.sheet-empty {
    text-align: center;
    padding: 30px;
    font-size: 13px;
    color: #555;
}

.sheet-footer {
    display: none;
    text-align: center;
    font-size: 11px;
    margin-top: 24px;
}

.sheet-watermark {
    font-size: 9.5px;
    color: #777777;
    letter-spacing: 0.3px;
    margin-top: 3px;
}

/* ======================================================
   80MM THERMAL RECEIPT TEMPLATE (HIDDEN ON SCREEN/A4)
   ====================================================== */
.thermal-receipt {
    display: none;
}

@media (max-width: 900px) {
    .sidebar { display: none; }
    .filter-grid { grid-template-columns: repeat(2, 1fr); }
    main { padding: 16px; }
    .report-sheet { padding: 20px; overflow-x: auto; }
}

@media print {
    @page {
        size: A4 portrait;
        margin: 14mm 12mm 16mm 12mm;
    }

    body {
        background: #ffffff !important;
        color: #000000 !important;
    }

    .sidebar,
    .topbar,
    .page-heading,
    .filters {
        display: none !important;
    }

    main {
        padding: 0 !important;
        margin: 0 !important;
        max-width: none !important;
    }

    .report-sheet {
        border: none !important;
        box-shadow: none !important;
        padding: 0 !important;
        border-radius: 0 !important;
    }

    .report-table thead {
        display: table-header-group;
    }

    .report-table tr {
        break-inside: avoid;
        page-break-inside: avoid;
    }

    .sheet-footer {
        display: block;
        position: fixed;
        bottom: 0;
        left: 0;
        right: 0;
    }

    .page-number::after {
        content: "Page " counter(page) " of " counter(pages);
    }

    /* 80mm Thermal Print Mode */
    body.print-thermal {
        width: 100% !important;
        margin: 0 !important;
        padding: 0 !important;
        background: #ffffff !important;
    }

    body.print-thermal .layout,
    body.print-thermal .content {
        display: block !important;
        width: 100% !important;
        min-height: 0 !important;
        margin: 0 !important;
        padding: 0 !important;
    }

    body.print-thermal main {
        width: 100% !important;
        max-width: none !important;
        margin: 0 !important;
        padding: 0 !important;
    }

    body.print-thermal .report-sheet {
        display: none !important;
    }

    body.print-thermal .thermal-receipt {
        display: block !important;
        width: 100% !important;
        max-width: none !important;
        margin: 0 !important;
        padding: 4mm 6mm !important;
        font-family: 'Courier New', Courier, monospace;
        font-size: 13px;
        line-height: 1.4;
        color: #000000;
    }

    .thermal-center { text-align: center; }
    .thermal-bold { font-weight: 700; }
    .thermal-title {
        font-size: 16px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        margin-bottom: 2px;
    }
    .thermal-subtitle {
        font-size: 13px;
        font-weight: 700;
        margin-bottom: 4px;
    }
    .thermal-meta {
        font-size: 11px;
        margin-bottom: 4px;
    }
    .thermal-divider {
        border: 0;
        border-top: 1px dashed #000;
        margin: 6px 0;
    }
    .thermal-divider-solid {
        border: 0;
        border-top: 1.5px solid #000;
        margin: 6px 0;
    }
    .thermal-till {
        font-size: 13px;
        font-weight: 700;
        margin: 6px 0 3px;
        text-transform: uppercase;
    }
    .thermal-claimer {
        font-size: 12px;
        font-weight: 700;
        text-decoration: underline;
        margin: 5px 0 3px;
    }
    .thermal-item {
        margin-bottom: 6px;
        padding-bottom: 4px;
        border-bottom: 1px dotted #999;
    }
    .thermal-row {
        display: flex;
        justify-content: space-between;
        gap: 6px;
        align-items: flex-start;
    }
    .thermal-name {
        font-size: 11.5px;
        font-weight: 700;
        word-break: break-word;
    }
    .thermal-sub {
        font-size: 11px;
        word-break: break-word;
    }
    .thermal-subtotal {
        display: flex;
        justify-content: space-between;
        font-weight: 700;
        font-size: 12px;
        margin: 4px 0 6px;
    }
    .thermal-total {
        display: flex;
        justify-content: space-between;
        font-weight: 700;
        font-size: 13.5px;
        margin: 6px 0;
    }
    .thermal-footer {
        text-align: center;
        font-size: 10.5px;
        margin-top: 10px;
        color: #000000;
    }
}
</style>
</head>
<body>

<div class="layout">

<aside class="sidebar">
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
            <a href="roles.php">⚙ Roles & Permissions</a>
        <?php endif; ?>
        <?php if (hasPermission('devices.manage')): ?>
            <a href="devices.php">▣ Android Devices</a>
        <?php endif; ?>
        <?php if (hasPermission('reports.view')): ?>
            <a href="reports.php">▥ Reports</a>
            <a href="claimed.php" class="active">▤ Claimed Report</a>
        <?php endif; ?>
        <a href="../logout.php" class="logout">↪ Logout</a>
    </nav>
</aside>

<div class="content">

<header class="topbar">
    <div class="topbar-title">Claimed Transactions Report</div>
    <div class="user-info">
        <div class="user-avatar"><?= claimedH(mb_substr($firstName, 0, 1)) ?></div>
        <span><?= claimedH($firstName) ?></span>
    </div>
</header>

<main>
    <div class="page-heading">
        <div>
            <h1>MPESA Transactions (Claimed Report)</h1>
            <p>Filter by date &amp; time, grouped by Till and Claimed By, ready to print or download.</p>
        </div>
        <a href="reports.php" class="btn btn-dark">← Back to Reports</a>
    </div>

    <!-- FILTER PANEL -->
    <div class="filters">
        <form method="GET" action="claimed.php" id="claimedForm">
            <div class="filter-grid">
                <div class="field">
                    <label>Start Date</label>
                    <input type="date" name="from_date" id="from_date" value="<?= claimedH($fromDate) ?>" required>
                </div>
                <div class="field">
                    <label>Start Time</label>
                    <input type="time" name="from_time" id="from_time" value="<?= claimedH($fromTime) ?>" required>
                </div>
                <div class="field">
                    <label>End Date</label>
                    <input type="date" name="to_date" id="to_date" value="<?= claimedH($toDate) ?>" required>
                </div>
                <div class="field">
                    <label>End Time</label>
                    <input type="time" name="to_time" id="to_time" value="<?= claimedH($toTime) ?>" required>
                </div>

                <div class="field">
                    <label>Claimed By</label>
                    <select name="claimed_by">
                        <option value="all" <?= $claimedBy === 'all' ? 'selected' : '' ?>>All (Unclaimed &amp; Claimed)</option>
                        <option value="unclaimed" <?= $claimedBy === 'unclaimed' ? 'selected' : '' ?>>UNCLAIMED Only</option>
                        <?php foreach ($claimingStaff as $staff): ?>
                            <option value="<?= (int)$staff['id'] ?>" <?= $claimedBy === (string)$staff['id'] ? 'selected' : '' ?>>
                                <?= claimedH($staff['full_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label>Report Header Title</label>
                    <input type="text" name="report_title" value="<?= claimedH($reportTitle) ?>" placeholder="GTS-Pesa Transactions">
                </div>

                <?php if ($tillCol !== null): ?>
                <div class="field">
                    <label>Till Number (Optional)</label>
                    <input type="text" name="till_filter" value="<?= claimedH($tillFilter) ?>" placeholder="e.g. 01 02">
                </div>
                <?php endif; ?>
            </div>

            <div class="filter-actions">
                <button type="submit" class="btn">Apply Filters</button>
                <button type="button" class="btn btn-dark" onclick="setToday()">Today</button>
                <button type="button" class="btn btn-green" onclick="downloadCsv()">↓ Download CSV Report</button>
                <button type="button" class="btn btn-dark" onclick="printA4()">Print A4 / Save PDF</button>
                <button type="button" class="btn btn-orange" onclick="printThermal()">Print 80mm Thermal</button>
                <a href="claimed.php" class="btn btn-orange" style="background: #64748b;">Reset</a>
            </div>
        </form>
    </div>

    <!-- PRINTABLE REPORT SHEET -->
    <div class="report-sheet">
        <div class="sheet-title"><?= claimedH($reportTitle) ?></div>
        <div class="sheet-timestamp"><?= claimedH($printTimestamp) ?></div>

        <div class="sheet-heading">GTS-Pesa Transactions</div>
        <div class="sheet-range">
            <span><strong>From:</strong> <?= claimedH($fromDate . ' ' . $fromTime) ?></span>
            <span><strong>To:</strong> <?= claimedH($toDate . ' ' . $toTime . ':59') ?></span>
        </div>

        <table class="report-table">
            <thead>
                <tr>
                    <th style="width:14%;">DT received</th>
                    <th style="width:12%;">Ref</th>
                    <th style="width:24%;">Name</th>
                    <th style="width:14%;">No#</th>
                    <th style="width:9%;">Acc No</th>
                    <th style="width:10%;">Remarks:</th>
                    <th class="num" style="width:7%;">Trans<br>Cost:</th>
                    <th class="num" style="width:10%;">AMOUNT</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$grouped): ?>
                    <tr>
                        <td colspan="8" class="sheet-empty">
                            No transactions found for the selected date and time range.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($grouped as $tillNo => $tillData): ?>
                        <tr class="till-row">
                            <td colspan="8">TILL: <?= claimedH($tillNo) ?></td>
                        </tr>

                        <?php foreach ($tillData['groups'] as $claimerName => $groupData): ?>
                            <tr class="claimer-row">
                                <td colspan="8">
                                    Claimed By:<span><?= claimedH($claimerName) ?></span>
                                </td>
                            </tr>

                            <?php foreach ($groupData['items'] as $item): ?>
                                <tr>
                                    <td><?= claimedH(date('Y-m-d H:i', strtotime($item['transaction_at']))) ?>:</td>
                                    <td><?= claimedH($item['transaction_code'] ?: 'N/A') ?></td>
                                    <td><?= claimedH($item['sender_name']) ?></td>
                                    <td><?= claimedH($item['sender_phone']) ?></td>
                                    <td><?= claimedH($item['account_reference']) ?></td>
                                    <td><?= claimedH($item['remarks']) ?></td>
                                    <td class="num"><?= claimedH(number_format((float)$item['trans_cost'], 1, '.', '')) ?></td>
                                    <td class="num"><?= claimedH(claimedAmountCell($item['amount'])) ?></td>
                                </tr>
                            <?php endforeach; ?>

                            <tr class="subtotal-row">
                                <td colspan="7"></td>
                                <td class="num"><?= claimedH(claimedMoney($groupData['subtotal'], 2)) ?></td>
                            </tr>
                        <?php endforeach; ?>

                        <tr class="till-total-row">
                            <td colspan="7" style="text-align:right; padding-right:10px;">Till total:</td>
                            <td class="num till-total-val"><?= claimedH(claimedMoney($tillData['total'], 2)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="sheet-footer">
            <div class="page-number"></div>
            <div class="sheet-watermark">Generated by GTS-Pesa Transactions Platform</div>
        </div>
    </div>

    <!-- 80MM THERMAL RECEIPT TEMPLATE -->
    <div class="thermal-receipt" id="thermalReceipt">
        <div class="thermal-center thermal-title"><?= claimedH($reportTitle) ?></div>
        <div class="thermal-center thermal-subtitle">MPESA TRANSACTIONS</div>
        <div class="thermal-center thermal-meta">
            Printed: <?= claimedH($printTimestamp) ?><br>
            From: <?= claimedH($fromDate . ' ' . $fromTime) ?><br>
            To: <?= claimedH($toDate . ' ' . $toTime . ':59') ?>
        </div>
        <hr class="thermal-divider-solid">

        <?php if (!$grouped): ?>
            <div class="thermal-center" style="padding: 10px 0;">
                No transactions found.
            </div>
        <?php else: ?>
            <?php foreach ($grouped as $tillNo => $tillData): ?>
                <div class="thermal-till">TILL: <?= claimedH($tillNo) ?></div>
                <hr class="thermal-divider">

                <?php foreach ($tillData['groups'] as $claimerName => $groupData): ?>
                    <div class="thermal-claimer">Claimed By: <?= claimedH($claimerName) ?></div>

                    <?php foreach ($groupData['items'] as $item): ?>
                        <div class="thermal-item">
                            <div class="thermal-row thermal-bold">
                                <span><?= claimedH($item['transaction_code'] ?: 'N/A') ?></span>
                                <span><?= claimedH(claimedMoney($item['amount'], 2)) ?></span>
                            </div>
                            <div class="thermal-name"><?= claimedH($item['sender_name']) ?></div>
                            <div class="thermal-row thermal-sub">
                                <span><?= claimedH(date('Y-m-d H:i', strtotime($item['transaction_at']))) ?></span>
                                <span><?= claimedH($item['sender_phone']) ?></span>
                            </div>
                            <?php if ($item['account_reference'] !== 'N/A' || $item['remarks'] !== '' || (float)$item['trans_cost'] > 0): ?>
                                <div class="thermal-sub">
                                    <?php if ($item['account_reference'] !== 'N/A'): ?>
                                        Acc: <?= claimedH($item['account_reference']) ?>
                                    <?php endif; ?>
                                    <?php if ($item['remarks'] !== ''): ?>
                                        | <?= claimedH($item['remarks']) ?>
                                    <?php endif; ?>
                                    <?php if ((float)$item['trans_cost'] > 0): ?>
                                        | Cost: <?= claimedH(number_format((float)$item['trans_cost'], 2)) ?>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>

                    <div class="thermal-subtotal">
                        <span>Subtotal (<?= count($groupData['items']) ?>)</span>
                        <span><?= claimedH(claimedMoney($groupData['subtotal'], 2)) ?></span>
                    </div>
                <?php endforeach; ?>

                <hr class="thermal-divider-solid">
                <div class="thermal-total">
                    <span>TILL TOTAL:</span>
                    <span><?= claimedH(claimedMoney($tillData['total'], 2)) ?></span>
                </div>
                <hr class="thermal-divider">
            <?php endforeach; ?>

            <div class="thermal-total">
                <span>GRAND TOTAL (<?= (int)$totalCount ?>):</span>
                <span><?= claimedH(claimedMoney($grandTotal, 2)) ?></span>
            </div>
        <?php endif; ?>

        <hr class="thermal-divider">
        <div class="thermal-footer">
            Generated by<br>
            <strong>GTS-Pesa Transactions Platform</strong>
        </div>
    </div>
</main>

</div>
</div>

<script>
function formatDate(date) {
    const y = date.getFullYear();
    const m = String(date.getMonth() + 1).padStart(2, '0');
    const d = String(date.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
}

function setToday() {
    const now = new Date();
    document.getElementById('from_date').value = formatDate(now);
    document.getElementById('from_time').value = '00:00';
    document.getElementById('to_date').value = formatDate(now);
    document.getElementById('to_time').value = '23:59';
    document.getElementById('claimedForm').submit();
}

function downloadCsv() {
    const form = document.getElementById('claimedForm');
    const params = new URLSearchParams(new FormData(form));
    params.set('export', 'csv');
    window.location.href = 'claimed.php?' + params.toString();
}

function setPageSizeRule(sizeCss) {
    let styleEl = document.getElementById('dynamic-page-size');
    if (!styleEl) {
        styleEl = document.createElement('style');
        styleEl.id = 'dynamic-page-size';
        document.head.appendChild(styleEl);
    }
    styleEl.textContent = `@media print { @page { ${sizeCss} } }`;
}

function printA4() {
    document.body.classList.remove('print-thermal');
    setPageSizeRule('size: A4 portrait; margin: 14mm 12mm 16mm 12mm;');
    window.print();
}

function printThermal() {
    document.body.classList.add('print-thermal');
    setPageSizeRule('size: A4 portrait; margin: 10mm;');
    window.print();
}

window.addEventListener('afterprint', function () {
    document.body.classList.remove('print-thermal');
    setPageSizeRule('size: A4 portrait; margin: 14mm 12mm 16mm 12mm;');
});
</script>

</body>
</html>