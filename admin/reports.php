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

function reportH($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function reportMoney($value): string
{
    return 'Ksh ' . number_format((float)$value, 2);
}

function reportCount($value): string
{
    return number_format((int)($value ?? 0));
}

function reportDateValid($date): bool
{
    if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }

    $parts = explode('-', $date);

    return checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0]);
}

function reportTimeValid($time): bool
{
    return is_string($time) &&
        preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time);
}

function reportCsvValue($value): string
{
    $value = (string)($value ?? '');

    if (preg_match('/^[\s]*[=+\-@]/', $value)) {
        return "'" . $value;
    }

    return $value;
}

function reportCsvRow($handle, array $values): void
{
    fputcsv(
        $handle,
        array_map('reportCsvValue', $values)
    );
}

// Detect optional approval column on claims table safely
function detectClaimApproverColumn(PDO $pdo): ?string
{
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM claims")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['approved_by', 'reviewed_by', 'decided_by', 'actioned_by'] as $candidate) {
            if (in_array($candidate, $cols, true)) {
                return $candidate;
            }
        }
    } catch (Throwable $e) {
        error_log('GTS-Pesa reports column check: ' . $e->getMessage());
    }
    return null;
}

$approverCol = detectClaimApproverColumn($pdo);

// ======================================================
// FILTER INPUTS
// ======================================================

$today = date('Y-m-d');

$fromDate = $_GET['from_date'] ?? $today;
$toDate = $_GET['to_date'] ?? $today;

$fromTime = $_GET['from_time'] ?? '00:00';
$toTime = $_GET['to_time'] ?? '23:59';

$transactionType = $_GET['transaction_type'] ?? 'all';
$handlingStatus = $_GET['handling_status'] ?? 'all';
$claimedBy = $_GET['claimed_by'] ?? 'all';
$approvedBy = $_GET['approved_by'] ?? 'all';

$export = $_GET['export'] ?? '';

$allowedTypes = [
    'payment_received',
    'payment_sent',
    'reversal',
    'withdrawal',
    'deposit',
    'balance_notification',
    'other_mpesa'
];

$allowedStatuses = [
    'unclaimed',
    'claimed',
    'completed'
];

$allowedExports = [
    '',
    'detailed_csv',
    'summary_csv',
    'staff_csv',
    'print'
];

// ======================================================
// VALIDATE FILTERS
// ======================================================

if (
    !reportDateValid($fromDate) ||
    !reportDateValid($toDate) ||
    !reportTimeValid($fromTime) ||
    !reportTimeValid($toTime)
) {
    http_response_code(400);
    exit('Invalid date or time filter.');
}

$startDateTime = $fromDate . ' ' . $fromTime . ':00';
$endDateTime = $toDate . ' ' . $toTime . ':59';

if ($startDateTime > $endDateTime) {
    http_response_code(400);
    exit('Start date and time cannot be later than end date and time.');
}

if (
    $transactionType !== 'all' &&
    !in_array($transactionType, $allowedTypes, true)
) {
    http_response_code(400);
    exit('Invalid transaction type.');
}

if (
    $handlingStatus !== 'all' &&
    !in_array($handlingStatus, $allowedStatuses, true)
) {
    http_response_code(400);
    exit('Invalid handling status.');
}

if (!in_array($export, $allowedExports, true)) {
    http_response_code(400);
    exit('Invalid export option.');
}

// ======================================================
// STAFF LISTS (CLAIMERS & APPROVERS)
// ======================================================

$staffStmt = $pdo->query("
    SELECT DISTINCT
        u.id,
        u.full_name
    FROM users u
    INNER JOIN claims c ON c.claimed_by = u.id
    ORDER BY u.full_name ASC
");
$claimingStaff = $staffStmt->fetchAll(PDO::FETCH_ASSOC);

$approvingStaff = [];
if ($approverCol !== null) {
    $approverStmt = $pdo->query("
        SELECT DISTINCT
            u.id,
            u.full_name
        FROM users u
        INNER JOIN claims c ON c.{$approverCol} = u.id
        ORDER BY u.full_name ASC
    ");
    $approvingStaff = $approverStmt->fetchAll(PDO::FETCH_ASSOC);
}

if ($claimedBy !== 'all' && $claimedBy !== 'none') {
    $claimedById = filter_var($claimedBy, FILTER_VALIDATE_INT);
    if (!$claimedById || $claimedById < 1) {
        http_response_code(400);
        exit('Invalid staff selection.');
    }
    $claimedBy = (string)$claimedById;
}

if ($approvedBy !== 'all' && $approvedBy !== 'none') {
    $approvedById = filter_var($approvedBy, FILTER_VALIDATE_INT);
    if (!$approvedById || $approvedById < 1) {
        http_response_code(400);
        exit('Invalid approver selection.');
    }
    $approvedBy = (string)$approvedById;
}

// ======================================================
// BUILD COMMON TRANSACTION FILTERS
// ======================================================

$where = [
    'mt.transaction_at >= :start_datetime',
    'mt.transaction_at <= :end_datetime'
];

$params = [
    ':start_datetime' => $startDateTime,
    ':end_datetime' => $endDateTime
];

if ($transactionType !== 'all') {
    $where[] = 'mt.transaction_type = :transaction_type';
    $params[':transaction_type'] = $transactionType;
}

if ($handlingStatus !== 'all') {
    $where[] = 'mt.handling_status = :handling_status';
    $params[':handling_status'] = $handlingStatus;
}

if ($claimedBy === 'none') {
    $where[] = "
        NOT EXISTS (
            SELECT 1
            FROM claims c
            WHERE c.transaction_id = mt.id
        )
    ";
} elseif ($claimedBy !== 'all') {
    $where[] = "
        EXISTS (
            SELECT 1
            FROM claims c
            WHERE c.transaction_id = mt.id
              AND c.claimed_by = :claimed_by
        )
    ";
    $params[':claimed_by'] = (int)$claimedBy;
}

if ($approvedBy !== 'all' && $approverCol !== null) {
    if ($approvedBy === 'none') {
        $where[] = "COALESCE(latest_claim.approved_by_id, 0) = 0";
    } else {
        $where[] = "latest_claim.approved_by_id = :approved_by";
        $params[':approved_by'] = (int)$approvedBy;
    }
}

$whereSQL = implode(' AND ', $where);

// ======================================================
// LATEST CLAIM PER TRANSACTION
// ======================================================

$approverSelectInner = $approverCol ? ", c1.{$approverCol} AS approved_by_id" : ", NULL AS approved_by_id";
$approverJoinOuter = $approverCol
    ? "LEFT JOIN users approver_user ON approver_user.id = latest_claim.approved_by_id"
    : "";
$approverExpr = $approverCol
    ? "COALESCE(approver_user.full_name, 'Pending / None')"
    : "'Not tracked'";

$latestClaimJoin = "
    LEFT JOIN (
        SELECT
            c1.transaction_id,
            c1.claimed_by
            {$approverSelectInner}
        FROM claims c1
        INNER JOIN (
            SELECT
                transaction_id,
                MAX(id) AS latest_claim_id
            FROM claims
            GROUP BY transaction_id
        ) latest
            ON latest.latest_claim_id = c1.id
    ) latest_claim
        ON latest_claim.transaction_id = mt.id

    LEFT JOIN users claim_user
        ON claim_user.id = latest_claim.claimed_by

    {$approverJoinOuter}
";

// ======================================================
// EXPORT 1: DETAILED CSV
// ======================================================

if ($export === 'detailed_csv') {

    $sql = "
        SELECT
            mt.id,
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
            COALESCE(claim_user.full_name, 'Not claimed') AS claimed_by,
            {$approverExpr} AS approved_by

        FROM mpesa_transactions mt

        $latestClaimJoin

        WHERE $whereSQL

        ORDER BY mt.transaction_at DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="gts-pesa-detailed-' . date('Ymd-His') . '.csv"');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");

    reportCsvRow($output, [
        'Transaction ID',
        'Transaction Code',
        'Transaction Type',
        'Amount',
        'Sender Name',
        'Sender Phone',
        'Sender Reference',
        'Recipient Name',
        'Recipient Phone',
        'Account Reference',
        'Transaction Date',
        'Handling Status',
        'Claimed By',
        'Approved By'
    ]);

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        reportCsvRow($output, array_values($row));
    }

    fclose($output);
    exit;
}

// ======================================================
// EXPORT 2: SUMMARY CSV
// ======================================================

if ($export === 'summary_csv') {

    $sql = "
        SELECT
            DATE(mt.transaction_at) AS report_date,
            mt.transaction_type,
            mt.handling_status,
            COUNT(*) AS transaction_count,
            COALESCE(SUM(mt.amount), 0) AS total_amount

        FROM mpesa_transactions mt

        $latestClaimJoin

        WHERE $whereSQL

        GROUP BY
            DATE(mt.transaction_at),
            mt.transaction_type,
            mt.handling_status

        ORDER BY report_date DESC, mt.transaction_type ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="gts-pesa-summary-' . date('Ymd-His') . '.csv"');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");

    reportCsvRow($output, [
        'Date',
        'Transaction Type',
        'Handling Status',
        'Transaction Count',
        'Total Amount'
    ]);

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        reportCsvRow($output, array_values($row));
    }

    fclose($output);
    exit;
}

// ======================================================
// EXPORT 3: STAFF PERFORMANCE CSV
// ======================================================

if ($export === 'staff_csv') {

    $approvalsApprovedExpr = $approverCol
        ? "SUM(CASE WHEN latest_claim.approved_by_id IS NOT NULL THEN 1 ELSE 0 END)"
        : "0";

    $sql = "
        SELECT
            COALESCE(claim_user.full_name, 'Not claimed') AS staff_name,
            COUNT(*) AS transaction_count,
            COALESCE(SUM(mt.amount), 0) AS total_amount,

            SUM(
                CASE WHEN mt.handling_status = 'completed'
                THEN 1 ELSE 0 END
            ) AS completed_count,

            SUM(
                CASE WHEN mt.handling_status = 'claimed'
                THEN 1 ELSE 0 END
            ) AS claimed_count,

            SUM(
                CASE WHEN mt.handling_status = 'unclaimed'
                THEN 1 ELSE 0 END
            ) AS unclaimed_count,

            {$approvalsApprovedExpr} AS approved_count

        FROM mpesa_transactions mt

        $latestClaimJoin

        WHERE $whereSQL

        GROUP BY latest_claim.claimed_by, claim_user.full_name

        ORDER BY total_amount DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="gts-pesa-staff-report-' . date('Ymd-His') . '.csv"');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");

    reportCsvRow($output, [
        'Staff Member',
        'Transactions',
        'Total Transaction Value',
        'Completed',
        'Claimed',
        'Unclaimed',
        'Approved Actions'
    ]);

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        reportCsvRow($output, array_values($row));
    }

    fclose($output);
    exit;
}

// ======================================================
// SUMMARY STATISTICS
// ======================================================

$summaryStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total_transactions,
        COALESCE(SUM(mt.amount), 0) AS total_amount,
        COALESCE(AVG(mt.amount), 0) AS average_amount,
        COUNT(DISTINCT mt.sender_phone) AS unique_senders,

        SUM(CASE
            WHEN mt.handling_status = 'unclaimed'
            THEN 1 ELSE 0 END
        ) AS unclaimed_count,

        SUM(CASE
            WHEN mt.handling_status = 'claimed'
            THEN 1 ELSE 0 END
        ) AS claimed_count,

        SUM(CASE
            WHEN mt.handling_status = 'completed'
            THEN 1 ELSE 0 END
        ) AS completed_count

    FROM mpesa_transactions mt

    $latestClaimJoin

    WHERE $whereSQL
");

$summaryStmt->execute($params);
$summary = $summaryStmt->fetch(PDO::FETCH_ASSOC);

// ======================================================
// PAYMENT RECEIVED SUMMARY
// ======================================================

$receivedStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS received_count,
        COALESCE(SUM(mt.amount), 0) AS received_amount

    FROM mpesa_transactions mt

    $latestClaimJoin

    WHERE $whereSQL
      AND mt.transaction_type = 'payment_received'
");

$receivedStmt->execute($params);
$received = $receivedStmt->fetch(PDO::FETCH_ASSOC);

// ======================================================
// TRANSACTION TYPE BREAKDOWN
// ======================================================

$typeStmt = $pdo->prepare("
    SELECT
        mt.transaction_type,
        COUNT(*) AS total_count,
        COALESCE(SUM(mt.amount), 0) AS total_amount

    FROM mpesa_transactions mt

    $latestClaimJoin

    WHERE $whereSQL

    GROUP BY mt.transaction_type

    ORDER BY total_count DESC
");

$typeStmt->execute($params);
$typeRows = $typeStmt->fetchAll(PDO::FETCH_ASSOC);

// ======================================================
// DAILY REPORT
// ======================================================

$dailyStmt = $pdo->prepare("
    SELECT
        DATE(mt.transaction_at) AS report_date,
        COUNT(*) AS total_count,
        COALESCE(SUM(mt.amount), 0) AS total_amount

    FROM mpesa_transactions mt

    $latestClaimJoin

    WHERE $whereSQL

    GROUP BY DATE(mt.transaction_at)

    ORDER BY report_date ASC
");

$dailyStmt->execute($params);
$dailyRows = $dailyStmt->fetchAll(PDO::FETCH_ASSOC);

// ======================================================
// TOP PAYMENT SENDERS
// ======================================================

$senderStmt = $pdo->prepare("
    SELECT
        COALESCE(NULLIF(mt.sender_name, ''), 'Unknown sender') AS sender_name,
        mt.sender_phone,
        COUNT(*) AS transaction_count,
        COALESCE(SUM(mt.amount), 0) AS total_amount

    FROM mpesa_transactions mt

    $latestClaimJoin

    WHERE $whereSQL
      AND mt.transaction_type = 'payment_received'

    GROUP BY mt.sender_name, mt.sender_phone

    ORDER BY total_amount DESC

    LIMIT 10
");

$senderStmt->execute($params);
$topSenders = $senderStmt->fetchAll(PDO::FETCH_ASSOC);

// ======================================================
// STAFF PERFORMANCE (CLAIMING & APPROVALS)
// ======================================================

$approverBreakdown = [];
if ($approverCol !== null) {
    $approverBreakdownStmt = $pdo->prepare("
        SELECT
            COALESCE(approver_user.full_name, 'Pending / None') AS approver_name,
            COUNT(*) AS approved_count,
            COALESCE(SUM(mt.amount), 0) AS approved_amount
        FROM mpesa_transactions mt
        $latestClaimJoin
        WHERE $whereSQL
        GROUP BY latest_claim.approved_by_id, approver_user.full_name
        ORDER BY approved_count DESC, approved_amount DESC
    ");
    $approverBreakdownStmt->execute($params);
    $approverBreakdown = $approverBreakdownStmt->fetchAll(PDO::FETCH_ASSOC);
}

$approvalsApprovedExpr = $approverCol
    ? ", SUM(CASE WHEN latest_claim.approved_by_id IS NOT NULL THEN 1 ELSE 0 END) AS approved_count"
    : ", 0 AS approved_count";

$staffReportStmt = $pdo->prepare("
    SELECT
        COALESCE(claim_user.full_name, 'Not claimed') AS staff_name,
        COUNT(*) AS transaction_count,
        COALESCE(SUM(mt.amount), 0) AS total_amount,

        SUM(CASE
            WHEN mt.handling_status = 'completed'
            THEN 1 ELSE 0 END
        ) AS completed_count,

        SUM(CASE
            WHEN mt.handling_status = 'claimed'
            THEN 1 ELSE 0 END
        ) AS claimed_count,

        SUM(CASE
            WHEN mt.handling_status = 'unclaimed'
            THEN 1 ELSE 0 END
        ) AS unclaimed_count
        {$approvalsApprovedExpr}

    FROM mpesa_transactions mt

    $latestClaimJoin

    WHERE $whereSQL

    GROUP BY latest_claim.claimed_by, claim_user.full_name

    ORDER BY total_amount DESC
");

$staffReportStmt->execute($params);
$staffReport = $staffReportStmt->fetchAll(PDO::FETCH_ASSOC);

// ======================================================
// SMS GATEWAY REPORT
// ======================================================

$smsStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total_sms,

        SUM(CASE
            WHEN processing_status = 'received'
            THEN 1 ELSE 0 END
        ) AS received,

        SUM(CASE
            WHEN processing_status = 'processed'
            THEN 1 ELSE 0 END
        ) AS processed,

        SUM(CASE
            WHEN processing_status = 'failed'
            THEN 1 ELSE 0 END
        ) AS failed,

        SUM(CASE
            WHEN processing_status = 'ignored'
            THEN 1 ELSE 0 END
        ) AS ignored

    FROM sms_messages

    WHERE server_received_at >= :sms_start
      AND server_received_at <= :sms_end
");

$smsStmt->execute([
    ':sms_start' => $startDateTime,
    ':sms_end' => $endDateTime
]);

$smsStats = $smsStmt->fetch(PDO::FETCH_ASSOC);

// ======================================================
// DEVICE REPORT
// ======================================================

$deviceStmt = $pdo->query("
    SELECT
        COUNT(*) AS total_devices,
        SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active_devices
    FROM devices
");

$deviceStats = $deviceStmt->fetch(PDO::FETCH_ASSOC);

// ======================================================
// RECENT TRANSACTIONS
// ======================================================

$transactionStmt = $pdo->prepare("
    SELECT
        mt.id,
        mt.transaction_code,
        mt.transaction_type,
        mt.amount,
        mt.sender_name,
        mt.sender_phone,
        mt.recipient_name,
        mt.transaction_at,
        mt.handling_status,

        COALESCE(claim_user.full_name, 'Not claimed') AS claimed_by,
        {$approverExpr} AS approved_by

    FROM mpesa_transactions mt

    $latestClaimJoin

    WHERE $whereSQL

    ORDER BY mt.transaction_at DESC

    LIMIT 100
");

$transactionStmt->execute($params);
$recentTransactions = $transactionStmt->fetchAll(PDO::FETCH_ASSOC);

// ======================================================
// CHART DATA
// ======================================================

$chartLabels = [];
$chartAmounts = [];
$chartCounts = [];

foreach ($dailyRows as $row) {
    $chartLabels[] = $row['report_date'];
    $chartAmounts[] = (float)$row['total_amount'];
    $chartCounts[] = (int)$row['total_count'];
}

$typeLabels = [];
$typeCounts = [];

foreach ($typeRows as $row) {
    $typeLabels[] = ucwords(str_replace('_', ' ', $row['transaction_type']));
    $typeCounts[] = (int)$row['total_count'];
}

$approverLabels = [];
$approverCounts = [];
foreach ($approverBreakdown as $ab) {
    $approverLabels[] = $ab['approver_name'];
    $approverCounts[] = (int)$ab['approved_count'];
}

$firstName = $_SESSION['full_name'] ?? 'Administrator';
?>

<!DOCTYPE html>
<html lang="en">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Advanced Reports | GTS-Pesa</title>

<!-- Modern Typography -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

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

    --purple: #7c3aed;
    --purple-bg: #ede9fe;
    --purple-text: #5b21b6;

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
    background: var(--accent-light);
    color: var(--primary);
    padding: 4px 10px;
    border-radius: 20px;
    flex-shrink: 0;
}

.live-dot {
    width: 6px;
    height: 6px;
    background: var(--accent);
    border-radius: 50%;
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
    max-width: 1520px;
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
    font-size: 12.5px;
    overflow-wrap: anywhere;
}

/* Buttons */
.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    border: none;
    border-radius: var(--radius-md);
    padding: 10px 15px;
    background: linear-gradient(135deg, #0f2942 0%, #0284c7 100%);
    color: white;
    text-decoration: none;
    font-family: inherit;
    font-weight: 700;
    font-size: 12.5px;
    cursor: pointer;
    box-shadow: 0 3px 8px rgba(2, 132, 199, 0.2);
    transition: all 0.15s ease;
    white-space: nowrap;
}

.btn:hover {
    transform: translateY(-1px);
    box-shadow: 0 5px 12px rgba(2, 132, 199, 0.28);
}

.btn-dark {
    background: var(--primary);
    box-shadow: none;
}

.btn-dark:hover {
    background: var(--primary-hover);
    box-shadow: none;
}

.btn-green {
    background: linear-gradient(135deg, #059669 0%, #10b981 100%);
    box-shadow: 0 3px 8px rgba(16, 185, 129, 0.22);
}

.btn-purple {
    background: linear-gradient(135deg, #6d28d9 0%, #7c3aed 100%);
    box-shadow: 0 3px 8px rgba(124, 58, 237, 0.22);
}

.btn-orange {
    background: linear-gradient(135deg, #d97706 0%, #f59e0b 100%);
    box-shadow: 0 3px 8px rgba(245, 158, 11, 0.22);
}

/* Panels */
.filters,
.panel {
    background: var(--surface);
    border-radius: var(--radius-lg);
    padding: 22px;
    margin-bottom: 22px;
    border: 1px solid var(--border);
    box-shadow: var(--shadow-md);
    min-width: 0;
}

.filters h3,
.panel h3 {
    margin: 0 0 14px;
    font-size: 16px;
    font-weight: 700;
    color: var(--text-main);
}

.filter-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
}

.field {
    min-width: 0;
}

.field label {
    display: block;
    font-size: 12px;
    font-weight: 700;
    color: var(--text-main);
    margin-bottom: 6px;
}

.field input,
.field select {
    width: 100%;
    padding: 10px 12px;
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

.field input:focus,
.field select:focus {
    outline: none;
    background: var(--surface);
    border-color: var(--accent);
    box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.12);
}

.filter-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 9px;
    margin-top: 16px;
}

.period {
    background: var(--accent-light);
    border: 1px solid #bae6fd;
    color: var(--primary);
    padding: 12px 15px;
    border-radius: var(--radius-md);
    margin-top: 16px;
    font-size: 12.5px;
    font-weight: 600;
    overflow-wrap: anywhere;
}

/* KPI Cards */
.cards {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 16px;
    margin-bottom: 22px;
}

.stat-card {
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
    background: linear-gradient(90deg, #0284c7, #38bdf8);
}

.stat-card.green::before { background: linear-gradient(90deg, #059669, #34d399); }
.stat-card.orange::before { background: linear-gradient(90deg, #d97706, #fbbf24); }
.stat-card.purple::before { background: linear-gradient(90deg, #6d28d9, #a78bfa); }
.stat-card.red::before { background: linear-gradient(90deg, #dc2626, #f87171); }

.stat-card .label {
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    color: var(--text-muted);
    margin-bottom: 8px;
}

.stat-card .value {
    font-size: 21px;
    font-weight: 800;
    letter-spacing: -0.4px;
    color: var(--text-main);
    font-variant-numeric: tabular-nums;
    overflow-wrap: anywhere;
}

.stat-card .small {
    color: var(--text-muted);
    font-size: 11.5px;
    margin-top: 6px;
    overflow-wrap: anywhere;
}

/* Charts & Grids */
.chart-grid {
    display: grid;
    grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
    gap: 18px;
}

.chart-wrap {
    position: relative;
    height: 300px;
    width: 100%;
}

.two-column {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
}

/* Tables */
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
    font-size: 13px;
}

th,
td {
    padding: 12px 14px;
    text-align: left;
    border-bottom: 1px solid var(--border);
    vertical-align: middle;
}

th {
    background: #f8fafc;
    color: var(--text-muted);
    text-transform: uppercase;
    font-size: 10.5px;
    font-weight: 700;
    letter-spacing: 0.6px;
    white-space: nowrap;
}

tbody tr {
    transition: background-color 0.15s ease;
}

tbody tr:hover {
    background-color: #f8fafc;
}

.code-pill {
    font-family: 'JetBrains Mono', monospace;
    font-size: 11.5px;
    font-weight: 600;
    background: #f1f5f9;
    color: var(--primary);
    padding: 3px 7px;
    border-radius: 6px;
    display: inline-block;
    overflow-wrap: anywhere;
}

.status {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 10px;
    border-radius: 20px;
    font-size: 10.5px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.3px;
    background: var(--slate-bg);
    color: var(--slate-text);
    white-space: nowrap;
}

.status::before {
    content: "";
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: currentColor;
}

.status.completed,
.status.processed {
    background: var(--green-bg);
    color: var(--green-text);
}

.status.claimed {
    background: var(--blue-bg);
    color: var(--blue-text);
}

.status.unclaimed,
.status.received {
    background: var(--orange-bg);
    color: var(--orange-text);
}

.status.failed {
    background: var(--red-bg);
    color: var(--red-text);
}

.status.ignored {
    background: var(--slate-bg);
    color: var(--slate-text);
}

.empty {
    text-align: center;
    color: var(--text-muted);
    padding: 28px 18px;
    font-size: 13.5px;
}

.footer {
    text-align: center;
    color: var(--text-muted);
    padding: 28px 16px;
    font-size: 12.5px;
    margin-top: auto;
}

/* Tablet & Small Desktop */
@media (max-width: 1100px) {
    .cards {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .filter-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .chart-grid {
        grid-template-columns: 1fr;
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

/* Responsive Card Layout for Report Tables */
@media (max-width: 820px) {
    .two-column {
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

    .stat-card {
        padding: 15px;
        border-radius: 12px;
    }

    .stat-card .value {
        font-size: 18px;
    }

    .filter-grid {
        grid-template-columns: 1fr;
        gap: 12px;
    }

    .filters,
    .panel {
        padding: 15px;
        border-radius: 12px;
        margin-bottom: 18px;
    }

    .filter-actions .btn {
        flex: 1 1 calc(50% - 6px);
    }

    .chart-wrap {
        height: 250px;
    }
}

@media (max-width: 400px) {
    .cards {
        grid-template-columns: 1fr;
    }

    .filter-actions .btn {
        flex: 1 1 100%;
    }
}

@media print {
    body {
        background: white;
        color: black;
        overflow-x: visible;
    }

    .sidebar,
    .topbar,
    .drawer-toggle,
    .drawer-backdrop,
    .filters,
    .back-btn,
    .filter-actions,
    .footer {
        display: none !important;
    }

    main {
        padding: 0;
        max-width: none;
    }

    .panel,
    .stat-card {
        box-shadow: none;
        border: 1px solid #ddd;
        break-inside: avoid;
    }

    .chart-wrap {
        height: 230px;
    }

    th,
    td {
        font-size: 10px;
        padding: 7px;
    }

    .cards {
        grid-template-columns: repeat(4, 1fr);
    }

    .two-column {
        grid-template-columns: 1fr 1fr;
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
            <a href="roles.php">⚙ Roles & Permissions</a>
        <?php endif; ?>
        <?php if (hasPermission('devices.manage')): ?>
            <a href="devices.php">▣ Android Devices</a>
        <?php endif; ?>
        <?php if (hasPermission('reports.view')): ?>
            <a href="reports.php" class="active">▥ Reports</a>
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
            <span class="topbar-title-text">Advanced Analytics & Reports</span>
            <span class="live-indicator"><span class="live-dot"></span> EAT (UTC+3)</span>
        </div>
    </div>

    <div class="user-info">
        <div class="user-avatar"><?= reportH(mb_substr($firstName, 0, 1)) ?></div>
        <span class="user-name"><?= reportH($firstName) ?></span>
    </div>
</header>

<main>

    <!-- HEADER -->

    <div class="page-heading">

        <div>
            <h1>Advanced Reports</h1>
            <p>Financial, approval audit, staff performance, and SMS gateway analytics.</p>
        </div>

        <a href="index.php" class="back-btn">
            ← Back to Dashboard
        </a>

    </div>

    <!-- FILTERS -->

    <div class="filters">

        <h3>Report Filters</h3>

        <form method="GET" action="reports.php" id="reportForm">

            <div class="filter-grid">

                <div class="field">
                    <label>Start Date</label>
                    <input
                        type="date"
                        name="from_date"
                        id="from_date"
                        value="<?= reportH($fromDate) ?>"
                        required
                    >
                </div>

                <div class="field">
                    <label>Start Time</label>
                    <input
                        type="time"
                        name="from_time"
                        id="from_time"
                        value="<?= reportH($fromTime) ?>"
                        required
                    >
                </div>

                <div class="field">
                    <label>End Date</label>
                    <input
                        type="date"
                        name="to_date"
                        id="to_date"
                        value="<?= reportH($toDate) ?>"
                        required
                    >
                </div>

                <div class="field">
                    <label>End Time</label>
                    <input
                        type="time"
                        name="to_time"
                        id="to_time"
                        value="<?= reportH($toTime) ?>"
                        required
                    >
                </div>

                <div class="field">
                    <label>Transaction Type</label>

                    <select name="transaction_type">

                        <option value="all">All Transaction Types</option>

                        <?php foreach ($allowedTypes as $type): ?>

                            <option
                                value="<?= reportH($type) ?>"
                                <?= $transactionType === $type ? 'selected' : '' ?>
                            >
                                <?= reportH(ucwords(str_replace('_', ' ', $type))) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="field">
                    <label>Handling Status</label>

                    <select name="handling_status">

                        <option value="all">All Statuses</option>

                        <?php foreach ($allowedStatuses as $status): ?>

                            <option
                                value="<?= reportH($status) ?>"
                                <?= $handlingStatus === $status ? 'selected' : '' ?>
                            >
                                <?= reportH(ucfirst($status)) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="field">
                    <label>Claimed By Staff</label>

                    <select name="claimed_by">

                        <option value="all"
                            <?= $claimedBy === 'all' ? 'selected' : '' ?>>
                            All Staff
                        </option>

                        <option value="none"
                            <?= $claimedBy === 'none' ? 'selected' : '' ?>>
                            No Claim Record
                        </option>

                        <?php foreach ($claimingStaff as $staff): ?>

                            <option
                                value="<?= (int)$staff['id'] ?>"
                                <?= $claimedBy === (string)$staff['id'] ? 'selected' : '' ?>
                            >
                                <?= reportH($staff['full_name']) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="field">
                    <label>Approved By</label>

                    <select name="approved_by" <?= $approverCol === null ? 'disabled' : '' ?>>

                        <option value="all" <?= $approvedBy === 'all' ? 'selected' : '' ?>>
                            <?= $approverCol === null ? 'Approval Column Not Detected' : 'All Approvers' ?>
                        </option>

                        <?php if ($approverCol !== null): ?>
                            <option value="none" <?= $approvedBy === 'none' ? 'selected' : '' ?>>
                                Pending / Not Approved
                            </option>

                            <?php foreach ($approvingStaff as $approver): ?>
                                <option
                                    value="<?= (int)$approver['id'] ?>"
                                    <?= $approvedBy === (string)$approver['id'] ? 'selected' : '' ?>
                                >
                                    <?= reportH($approver['full_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        <?php endif; ?>

                    </select>
                </div>

            </div>

            <div class="filter-actions">

                <button type="submit" class="btn">
                    Apply Filters
                </button>

                <button type="button" class="btn btn-dark" onclick="setToday()">
                    Today
                </button>

                <button type="button" class="btn btn-green" onclick="setLast7Days()">
                    Last 7 Days
                </button>

                <button type="button" class="btn btn-purple" onclick="setLast30Days()">
                    Last 30 Days
                </button>

                <a href="reports.php" class="btn btn-orange">
                    Reset Filters
                </a>

            </div>

            <div class="period">

                Selected period:
                <strong><?= reportH($startDateTime) ?></strong>
                to
                <strong><?= reportH($endDateTime) ?></strong>
                · Kenya time (EAT)

            </div>

        </form>

        <!-- EXPORT OPTIONS -->

        <div style="margin-top:20px;border-top:1px solid var(--border);padding-top:16px;">

            <h3>Export Reports</h3>

            <p class="muted" style="margin:0 0 12px;">
                All exports below use the date, time, status, staff, and approval filters selected above.
            </p>

            <div class="filter-actions" style="margin-top:10px;">

                <button
                    type="button"
                    class="btn btn-green"
                    onclick="exportReport('detailed_csv')"
                >
                    ↓ Detailed Transactions CSV
                </button>

                <button
                    type="button"
                    class="btn"
                    onclick="exportReport('summary_csv')"
                >
                    ↓ Daily Summary CSV
                </button>

                <button
                    type="button"
                    class="btn btn-purple"
                    onclick="exportReport('staff_csv')"
                >
                    ↓ Staff Performance CSV
                </button>

                <button
                    type="button"
                    class="btn btn-dark"
                    onclick="printReport()"
                >
                    Print / Save PDF
                </button>

            </div>

        </div>

    </div>

    <!-- FINANCIAL SUMMARY -->

    <div class="cards">

        <div class="stat-card">
            <div class="label">Total Transactions</div>
            <div class="value">
                <?= reportCount($summary['total_transactions']) ?>
            </div>
            <div class="small">Matching selected filters</div>
        </div>

        <div class="stat-card green">
            <div class="label">Total Transaction Value</div>
            <div class="value" style="color:var(--green-text)">
                <?= reportH(reportMoney($summary['total_amount'])) ?>
            </div>
            <div class="small">All matching transaction types</div>
        </div>

        <div class="stat-card orange">
            <div class="label">Payments Received</div>
            <div class="value" style="color:var(--orange-text)">
                <?= reportH(reportMoney($received['received_amount'])) ?>
            </div>
            <div class="small">
                <?= reportCount($received['received_count']) ?> received payments
            </div>
        </div>

        <div class="stat-card purple">
            <div class="label">Average Transaction</div>
            <div class="value" style="color:var(--purple-text)">
                <?= reportH(reportMoney($summary['average_amount'])) ?>
            </div>
            <div class="small">Average value per transaction</div>
        </div>

        <div class="stat-card">
            <div class="label">Unique Senders</div>
            <div class="value">
                <?= reportCount($summary['unique_senders']) ?>
            </div>
            <div class="small">Distinct sender phone numbers</div>
        </div>

        <div class="stat-card green">
            <div class="label">Completed</div>
            <div class="value" style="color:var(--green-text)">
                <?= reportCount($summary['completed_count']) ?>
            </div>
            <div class="small">Completed transactions</div>
        </div>

        <div class="stat-card orange">
            <div class="label">Claimed</div>
            <div class="value" style="color:var(--orange-text)">
                <?= reportCount($summary['claimed_count']) ?>
            </div>
            <div class="small">Currently claimed</div>
        </div>

        <div class="stat-card red">
            <div class="label">Unclaimed</div>
            <div class="value" style="color:var(--red-text)">
                <?= reportCount($summary['unclaimed_count']) ?>
            </div>
            <div class="small">Awaiting handling</div>
        </div>

    </div>

    <!-- SMS PERFORMANCE -->

    <div class="panel">

        <h3>SMS Gateway Performance</h3>

        <div class="cards" style="margin-bottom:14px;">

            <div class="stat-card">
                <div class="label">Total SMS</div>
                <div class="value">
                    <?= reportCount($smsStats['total_sms']) ?>
                </div>
            </div>

            <div class="stat-card green">
                <div class="label">Processed</div>
                <div class="value" style="color:var(--green-text)">
                    <?= reportCount($smsStats['processed']) ?>
                </div>
            </div>

            <div class="stat-card orange">
                <div class="label">Received / Pending</div>
                <div class="value" style="color:var(--orange-text)">
                    <?= reportCount($smsStats['received']) ?>
                </div>
            </div>

            <div class="stat-card red">
                <div class="label">Failed</div>
                <div class="value" style="color:var(--red-text)">
                    <?= reportCount($smsStats['failed']) ?>
                </div>
            </div>

        </div>

        <p class="muted" style="margin:0 0 4px;">
            Ignored SMS: <strong><?= reportCount($smsStats['ignored']) ?></strong>
            · Total devices: <strong><?= reportCount($deviceStats['total_devices']) ?></strong>
            · Active devices: <strong><?= reportCount($deviceStats['active_devices']) ?></strong>
        </p>

        <p class="muted" style="margin:0;">
            SMS figures use server reception time. Transaction figures use the M-Pesa transaction time.
        </p>

    </div>

    <!-- CHARTS -->

    <div class="chart-grid">

        <div class="panel">
            <h3>Daily Transaction Value & Volume</h3>

            <div class="chart-wrap">
                <canvas id="dailyChart"></canvas>
            </div>
        </div>

        <div class="panel">
            <h3>Transaction Type Breakdown</h3>

            <div class="chart-wrap">
                <canvas id="typeChart"></canvas>
            </div>
        </div>

    </div>

    <?php if ($approverCol !== null): ?>
    <div class="panel">
        <h3>Approvals Breakdown (Who Approved)</h3>
        <div class="two-column" style="align-items:center;">
            <div class="chart-wrap" style="height:260px;">
                <canvas id="approverChart"></canvas>
            </div>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Approver</th>
                            <th>Approved Actions</th>
                            <th>Total Value</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$approverBreakdown): ?>
                            <tr><td colspan="3" class="empty">No approval records found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($approverBreakdown as $ab): ?>
                                <tr>
                                    <td data-label="Approver"><strong><?= reportH($ab['approver_name']) ?></strong></td>
                                    <td data-label="Approved Actions"><?= reportCount($ab['approved_count']) ?></td>
                                    <td data-label="Total Value"><?= reportH(reportMoney($ab['approved_amount'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- DAILY SUMMARY -->

    <div class="panel">

        <h3>Daily Transaction Summary</h3>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Transactions</th>
                        <th>Total Value</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!$dailyRows): ?>

                    <tr>
                        <td colspan="3" class="empty">
                            No transactions found for this period.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($dailyRows as $row): ?>

                        <tr>
                            <td data-label="Date"><span class="code-pill"><?= reportH($row['report_date']) ?></span></td>

                            <td data-label="Transactions"><?= reportCount($row['total_count']) ?></td>

                            <td data-label="Total Value"><strong><?= reportH(reportMoney($row['total_amount'])) ?></strong></td>
                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

    <!-- TOP SENDERS AND TYPE BREAKDOWN -->

    <div class="two-column">

        <div class="panel">

            <h3>Top Payment Senders</h3>

            <div class="table-wrap">

                <table>

                    <thead>
                        <tr>
                            <th>Sender</th>
                            <th>Phone</th>
                            <th>Count</th>
                            <th>Total</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!$topSenders): ?>

                        <tr>
                            <td colspan="4" class="empty">
                                No payment senders found.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($topSenders as $sender): ?>

                            <tr>
                                <td data-label="Sender"><strong><?= reportH($sender['sender_name']) ?></strong></td>

                                <td data-label="Phone"><span class="code-pill"><?= reportH($sender['sender_phone'] ?: 'N/A') ?></span></td>

                                <td data-label="Count"><?= reportCount($sender['transaction_count']) ?></td>

                                <td data-label="Total"><strong><?= reportH(reportMoney($sender['total_amount'])) ?></strong></td>
                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

        <div class="panel">

            <h3>Transaction Type Summary</h3>

            <div class="table-wrap">

                <table>

                    <thead>
                        <tr>
                            <th>Transaction Type</th>
                            <th>Count</th>
                            <th>Total Value</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!$typeRows): ?>

                        <tr>
                            <td colspan="3" class="empty">
                                No transaction types found.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($typeRows as $row): ?>

                            <tr>
                                <td data-label="Transaction Type">
                                    <strong><?= reportH(ucwords(str_replace('_', ' ', $row['transaction_type']))) ?></strong>
                                </td>

                                <td data-label="Count"><?= reportCount($row['total_count']) ?></td>

                                <td data-label="Total Value"><strong><?= reportH(reportMoney($row['total_amount'])) ?></strong></td>
                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

    </div>

    <!-- STAFF PERFORMANCE -->

    <div class="panel">

        <h3>Staff Performance Report</h3>

        <p class="muted" style="margin:0 0 14px;">
            Transactions are attributed to the latest claim record for each transaction.
        </p>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Staff Member</th>
                        <th>Transactions</th>
                        <th>Total Transaction Value</th>
                        <th>Completed</th>
                        <th>Claimed</th>
                        <th>Unclaimed</th>
                        <th>Approved</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!$staffReport): ?>

                    <tr>
                        <td colspan="7" class="empty">
                            No staff performance records found.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($staffReport as $staff): ?>

                        <tr>

                            <td data-label="Staff Member">
                                <strong><?= reportH($staff['staff_name']) ?></strong>
                            </td>

                            <td data-label="Transactions"><?= reportCount($staff['transaction_count']) ?></td>

                            <td data-label="Total Value"><strong><?= reportH(reportMoney($staff['total_amount'])) ?></strong></td>

                            <td data-label="Completed"><?= reportCount($staff['completed_count']) ?></td>

                            <td data-label="Claimed"><?= reportCount($staff['claimed_count']) ?></td>

                            <td data-label="Unclaimed"><?= reportCount($staff['unclaimed_count']) ?></td>

                            <td data-label="Approved"><?= reportCount($staff['approved_count']) ?></td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

    <!-- TRANSACTION DETAILS -->

    <div class="panel">

        <h3>Transaction Details</h3>

        <p class="muted" style="margin:0 0 14px;">
            Latest 100 transactions matching your filters.
        </p>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Transaction Code</th>
                        <th>Type</th>
                        <th>Amount</th>
                        <th>Sender</th>
                        <th>Recipient</th>
                        <th>Date & Time</th>
                        <th>Status</th>
                        <th>Claimed By</th>
                        <th>Approved By</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!$recentTransactions): ?>

                    <tr>
                        <td colspan="9" class="empty">
                            No transactions found for the selected filters.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($recentTransactions as $row): ?>

                        <tr>

                            <td data-label="Code">
                                <span class="code-pill"><?= reportH($row['transaction_code'] ?: 'N/A') ?></span>
                            </td>

                            <td data-label="Type">
                                <?= reportH(ucwords(str_replace('_', ' ', $row['transaction_type']))) ?>
                            </td>

                            <td data-label="Amount"><strong><?= reportH(reportMoney($row['amount'])) ?></strong></td>

                            <td data-label="Sender">
                                <div>
                                    <strong><?= reportH($row['sender_name'] ?: 'N/A') ?></strong>
                                    <div class="muted">
                                        <?= reportH($row['sender_phone'] ?: '') ?>
                                    </div>
                                </div>
                            </td>

                            <td data-label="Recipient">
                                <?= reportH($row['recipient_name'] ?: 'N/A') ?>
                            </td>

                            <td data-label="Date & Time">
                                <span class="muted"><?= reportH($row['transaction_at']) ?></span>
                            </td>

                            <td data-label="Status">
                                <span class="status <?= reportH($row['handling_status']) ?>">
                                    <?= reportH(ucfirst($row['handling_status'])) ?>
                                </span>
                            </td>

                            <td data-label="Claimed By">
                                <?= reportH($row['claimed_by']) ?>
                            </td>

                            <td data-label="Approved By">
                                <strong><?= reportH($row['approved_by']) ?></strong>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

    <footer class="footer">
        <strong>GTS-Pesa</strong> Advanced Reporting &bull; Ghannaway Tech Systems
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

function formatDate(date) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

function setPeriod(days) {
    const now = new Date();
    const start = new Date(now);
    start.setDate(start.getDate() - (days - 1));

    document.getElementById('from_date').value = formatDate(start);
    document.getElementById('from_time').value = '00:00';
    document.getElementById('to_date').value = formatDate(now);
    document.getElementById('to_time').value = '23:59';
    document.getElementById('reportForm').submit();
}

function setToday() {
    setPeriod(1);
}

function setLast7Days() {
    setPeriod(7);
}

function setLast30Days() {
    setPeriod(30);
}

function exportReport(exportType) {
    const form = document.getElementById('reportForm');
    const formData = new FormData(form);
    const params = new URLSearchParams();

    for (const [key, value] of formData.entries()) {
        params.append(key, value);
    }

    params.set('export', exportType);
    window.location.href = 'reports.php?' + params.toString();
}

function printReport() {
    window.print();
}

const dailyLabels = <?= json_encode($chartLabels) ?>;
const dailyAmounts = <?= json_encode($chartAmounts) ?>;
const dailyCounts = <?= json_encode($chartCounts) ?>;

new Chart(document.getElementById('dailyChart'), {
    type: 'bar',
    data: {
        labels: dailyLabels,
        datasets: [
            {
                label: 'Transaction Value (Ksh)',
                data: dailyAmounts,
                backgroundColor: 'rgba(2, 132, 199, 0.78)',
                borderColor: '#0284c7',
                borderWidth: 1,
                borderRadius: 6,
                yAxisID: 'y'
            },
            {
                label: 'Transaction Count',
                data: dailyCounts,
                type: 'line',
                borderColor: '#10b981',
                backgroundColor: 'rgba(16, 185, 129, 0.15)',
                borderWidth: 2.5,
                tension: 0.3,
                fill: false,
                yAxisID: 'y1'
            }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
            tooltip: {
                callbacks: {
                    label: function(context) {
                        if (context.datasetIndex === 0) {
                            return 'Value: Ksh ' + Number(context.raw).toLocaleString();
                        }
                        return 'Count: ' + Number(context.raw).toLocaleString();
                    }
                }
            }
        },
        scales: {
            y: {
                beginAtZero: true,
                position: 'left'
            },
            y1: {
                beginAtZero: true,
                position: 'right',
                grid: { drawOnChartArea: false }
            }
        }
    }
});

const typeLabels = <?= json_encode($typeLabels) ?>;
const typeCounts = <?= json_encode($typeCounts) ?>;

new Chart(document.getElementById('typeChart'), {
    type: 'doughnut',
    data: {
        labels: typeLabels,
        datasets: [
            {
                data: typeCounts,
                backgroundColor: [
                    '#0284c7',
                    '#10b981',
                    '#f59e0b',
                    '#7c3aed',
                    '#ef4444',
                    '#0f2942',
                    '#14b8a6'
                ],
                borderWidth: 2,
                borderColor: '#ffffff'
            }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        cutout: '62%',
        plugins: {
            legend: {
                position: 'bottom'
            }
        }
    }
});

<?php if ($approverCol !== null): ?>
const approverLabels = <?= json_encode($approverLabels) ?>;
const approverCounts = <?= json_encode($approverCounts) ?>;

new Chart(document.getElementById('approverChart'), {
    type: 'bar',
    data: {
        labels: approverLabels,
        datasets: [
            {
                label: 'Approved Actions',
                data: approverCounts,
                backgroundColor: 'rgba(124, 58, 237, 0.78)',
                borderColor: '#7c3aed',
                borderWidth: 1,
                borderRadius: 6
            }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            legend: { display: false }
        },
        scales: {
            y: { beginAtZero: true, ticks: { precision: 0 } }
        }
    }
});
<?php endif; ?>
</script>

<?php if ($export === 'print'): ?>
<script>
window.addEventListener('load', function () {
    window.print();
});
</script>
<?php endif; ?>

</body>
</html>