<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/permissions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

requireLogin();

$currentUserId = (int) currentUserId();

function approvalH($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function approvalCan(string $permission): bool
{
    return hasPermission($permission);
}

function approvalRedirect(): void
{
    header('Location: approvals.php');
    exit;
}

function approvalDate($value): string
{
    if (!$value) {
        return '-';
    }

    $timestamp = strtotime($value);

    return $timestamp ? date('d M Y, h:i A', $timestamp) : '-';
}

/*
|--------------------------------------------------------------------------
| CSRF protection
|--------------------------------------------------------------------------
*/

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];

/*
|--------------------------------------------------------------------------
| Process approval decisions
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $submittedToken = $_POST['csrf_token'] ?? '';

        if (!hash_equals($csrfToken, $submittedToken)) {
            throw new Exception('Invalid security token. Refresh the page and try again.');
        }

        $action = $_POST['action'] ?? '';
        $claimId = (int)($_POST['claim_id'] ?? 0);
        $reviewNotes = trim($_POST['review_notes'] ?? '');

        if ($claimId <= 0) {
            throw new Exception('Invalid claim selected.');
        }

        if (!in_array($action, ['approve', 'reject'], true)) {
            throw new Exception('Invalid approval action.');
        }

        if ($action === 'approve' && !approvalCan('claims.approve')) {
            throw new Exception('You do not have permission to approve claims.');
        }

        if ($action === 'reject' && !approvalCan('claims.reject')) {
            throw new Exception('You do not have permission to reject claims.');
        }

        if ($action === 'reject' && $reviewNotes === '') {
            throw new Exception('Please provide a reason for rejecting this claim.');
        }

        $pdo->beginTransaction();

        /*
        |--------------------------------------------------------------------------
        | Lock the claim while reviewing it
        |--------------------------------------------------------------------------
        */

        $stmt = $pdo->prepare("
            SELECT
                id,
                transaction_id,
                claimed_by,
                status
            FROM claims
            WHERE id = ?
            FOR UPDATE
        ");

        $stmt->execute([$claimId]);
        $claim = $stmt->fetch();

        if (!$claim) {
            throw new Exception('Claim not found.');
        }

        if ($claim['status'] !== 'pending') {
            throw new Exception('This claim has already been reviewed or is no longer pending.');
        }

        /*
        |--------------------------------------------------------------------------
        | Approve claim
        |--------------------------------------------------------------------------
        */

        if ($action === 'approve') {
            $stmt = $pdo->prepare("
                UPDATE claims
                SET
                    status = 'approved',
                    reviewed_by = ?,
                    review_notes = ?,
                    reviewed_at = NOW()
                WHERE id = ?
                  AND status = 'pending'
            ");

            $stmt->execute([
                $currentUserId,
                $reviewNotes ?: null,
                $claimId
            ]);

            if ($stmt->rowCount() !== 1) {
                throw new Exception('The claim could not be approved. Please refresh and try again.');
            }

            $historyStmt = $pdo->prepare("
                INSERT INTO claim_history (
                    claim_id,
                    action,
                    action_by,
                    notes,
                    created_at
                ) VALUES (?, 'approved', ?, ?, NOW())
            ");

            $historyStmt->execute([
                $claimId,
                $currentUserId,
                $reviewNotes ?: 'Claim approved.'
            ]);

            $successMessage = 'Claim approved successfully.';
        }

        /*
        |--------------------------------------------------------------------------
        | Reject claim
        |--------------------------------------------------------------------------
        */

        if ($action === 'reject') {
            $stmt = $pdo->prepare("
                UPDATE claims
                SET
                    status = 'rejected',
                    reviewed_by = ?,
                    review_notes = ?,
                    reviewed_at = NOW()
                WHERE id = ?
                  AND status = 'pending'
            ");

            $stmt->execute([
                $currentUserId,
                $reviewNotes,
                $claimId
            ]);

            if ($stmt->rowCount() !== 1) {
                throw new Exception('The claim could not be rejected. Please refresh and try again.');
            }

            /*
             * Make the payment available for another claim.
             */
            $transactionStmt = $pdo->prepare("
                UPDATE mpesa_transactions
                SET handling_status = 'unclaimed'
                WHERE id = ?
                  AND handling_status = 'claimed'
            ");

            $transactionStmt->execute([
                $claim['transaction_id']
            ]);

            if ($transactionStmt->rowCount() !== 1) {
                throw new Exception(
                    'The transaction status could not be updated. No changes were saved.'
                );
            }

            $historyStmt = $pdo->prepare("
                INSERT INTO claim_history (
                    claim_id,
                    action,
                    action_by,
                    notes,
                    created_at
                ) VALUES (?, 'rejected', ?, ?, NOW())
            ");

            $historyStmt->execute([
                $claimId,
                $currentUserId,
                $reviewNotes
            ]);

            $successMessage = 'Claim rejected. The payment is now available for another staff member.';
        }

        $pdo->commit();

        $_SESSION['approval_flash_success'] = $successMessage;
        approvalRedirect();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('GTS-Pesa approvals error: ' . $e->getMessage());

        $_SESSION['approval_flash_error'] = $e instanceof PDOException
            ? 'A database error occurred. Check the server error log.'
            : $e->getMessage();

        approvalRedirect();
    }
}

/*
|--------------------------------------------------------------------------
| Flash messages
|--------------------------------------------------------------------------
*/

$success = $_SESSION['approval_flash_success'] ?? '';
$error = $_SESSION['approval_flash_error'] ?? '';

unset(
    $_SESSION['approval_flash_success'],
    $_SESSION['approval_flash_error']
);

/*
|--------------------------------------------------------------------------
| Permission checks
|--------------------------------------------------------------------------
*/

$canApprove = approvalCan('claims.approve');
$canReject = approvalCan('claims.reject');

if (!$canApprove && !$canReject) {
    http_response_code(403);
    exit('You do not have permission to access the approvals centre.');
}

/*
|--------------------------------------------------------------------------
| Statistics
|--------------------------------------------------------------------------
*/

$statsStmt = $pdo->query("
    SELECT
        COUNT(*) AS total_claims,
        SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) AS approved,
        SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) AS rejected
    FROM claims
");

$stats = $statsStmt->fetch();

/*
|--------------------------------------------------------------------------
| Search
|--------------------------------------------------------------------------
*/

$search = trim($_GET['search'] ?? '');

$whereSql = "WHERE c.status = 'pending'";
$params = [];

if ($search !== '') {
    $whereSql .= "
        AND (
            mt.transaction_code LIKE ?
            OR mt.sender_name LIKE ?
            OR mt.sender_phone LIKE ?
            OR claimant.full_name LIKE ?
        )
    ";

    $term = '%' . $search . '%';

    $params = [$term, $term, $term, $term];
}

/*
|--------------------------------------------------------------------------
| Pending approval queue
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        c.id AS claim_id,
        c.transaction_id,
        c.claim_notes,
        c.claimed_at,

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

        claimant.full_name AS claimant_name,
        claimant.username AS claimant_username,

        sm.received_at AS sms_received_at,

        d.device_name,
        d.device_code

    FROM claims c

    INNER JOIN mpesa_transactions mt
        ON mt.id = c.transaction_id

    LEFT JOIN users claimant
        ON claimant.id = c.claimed_by

    LEFT JOIN sms_messages sm
        ON sm.id = mt.sms_id

    LEFT JOIN devices d
        ON d.id = sm.device_id

    $whereSql

    ORDER BY c.claimed_at ASC
    LIMIT 200
");

$stmt->execute($params);
$pendingClaims = $stmt->fetchAll();

/*
|--------------------------------------------------------------------------
| Recently reviewed claims
|--------------------------------------------------------------------------
*/

$recentStmt = $pdo->query("
    SELECT
        c.id,
        c.status,
        c.review_notes,
        c.reviewed_at,

        mt.transaction_code,
        mt.amount,
        mt.sender_name,

        claimant.full_name AS claimant_name,
        reviewer.full_name AS reviewer_name

    FROM claims c

    INNER JOIN mpesa_transactions mt
        ON mt.id = c.transaction_id

    LEFT JOIN users claimant
        ON claimant.id = c.claimed_by

    LEFT JOIN users reviewer
        ON reviewer.id = c.reviewed_by

    WHERE c.status IN ('approved', 'rejected')

    ORDER BY c.reviewed_at DESC
    LIMIT 15
");

$recentReviews = $recentStmt->fetchAll();

$firstName = $_SESSION['full_name'] ?? 'Administrator';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Approvals Centre | GTS-Pesa</title>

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

        .muted {
            color: var(--text-muted);
            font-size: 12px;
            overflow-wrap: anywhere;
        }

        /* Alerts */
        .alert {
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

        .alert-success {
            background: var(--green-bg);
            border-left: 4px solid var(--green);
            color: var(--green-text);
        }

        .alert-error {
            background: var(--red-bg);
            border-left: 4px solid var(--red);
            color: var(--red-text);
        }

        /* Stats Grid */
        .stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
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
        .stat:nth-child(2)::before { background: linear-gradient(90deg, #d97706, #fbbf24); }
        .stat:nth-child(3)::before { background: linear-gradient(90deg, #059669, #34d399); }
        .stat:nth-child(4)::before { background: linear-gradient(90deg, #dc2626, #f87171); }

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
            font-size: 24px;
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

        .section-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }

        .section-heading h2,
        .panel > h2 {
            font-size: 17px;
            font-weight: 700;
            margin: 0 0 18px;
            color: var(--text-main);
        }

        .section-heading h2 {
            margin: 0;
        }

        /* Filter Form */
        .filter-form {
            display: grid;
            grid-template-columns: minmax(200px, 420px) auto auto;
            gap: 10px;
            margin-bottom: 18px;
            align-items: center;
        }

        input, textarea {
            width: 100%;
            padding: 10px 13px;
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
            font-family: inherit;
            font-size: 13px;
            font-weight: 500;
            background: #f8fafc;
            color: var(--text-main);
            min-width: 0;
            transition: all 0.2s ease;
        }

        input:focus, textarea:focus {
            outline: none;
            background: var(--surface);
            border-color: var(--accent);
            box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.12);
        }

        textarea {
            min-height: 64px;
            resize: vertical;
        }

        button, .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 9px 14px;
            border: 0;
            border-radius: var(--radius-md);
            cursor: pointer;
            font-family: inherit;
            font-size: 12.5px;
            font-weight: 700;
            text-decoration: none;
            color: white;
            background: linear-gradient(135deg, #0f2942 0%, #0284c7 100%);
            box-shadow: 0 3px 8px rgba(2, 132, 199, 0.2);
            transition: all 0.15s ease;
            white-space: nowrap;
        }

        button:hover, .btn:hover {
            transform: translateY(-1px);
            box-shadow: 0 5px 12px rgba(2, 132, 199, 0.28);
        }

        .btn-green {
            background: linear-gradient(135deg, #059669 0%, #10b981 100%);
            box-shadow: 0 3px 8px rgba(16, 185, 129, 0.22);
        }

        .btn-green:hover {
            box-shadow: 0 5px 12px rgba(16, 185, 129, 0.3);
        }

        .btn-red {
            background: linear-gradient(135deg, #dc2626 0%, #ef4444 100%);
            box-shadow: 0 3px 8px rgba(239, 68, 68, 0.22);
        }

        .btn-red:hover {
            box-shadow: 0 5px 12px rgba(239, 68, 68, 0.3);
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
            font-size: 13.5px;
        }

        th, td {
            padding: 13px 14px;
            border-bottom: 1px solid var(--border);
            text-align: left;
            vertical-align: top;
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

        tbody tr.claim-row {
            transition: background-color 0.15s ease;
        }

        tbody tr.claim-row:hover {
            background-color: #f8fafc;
        }

        tr.meta-row td {
            background: #f8fafc;
            padding: 10px 16px;
            border-top: 0;
        }

        .meta-bar {
            display: flex;
            flex-wrap: wrap;
            gap: 8px 16px;
            font-size: 12px;
            color: var(--text-muted);
            overflow-wrap: anywhere;
        }

        .meta-bar strong {
            color: var(--text-main);
        }

        .txn-code {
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

        .amount {
            font-weight: 800;
            font-variant-numeric: tabular-nums;
            color: var(--text-main);
            white-space: nowrap;
        }

        /* Status Badges with Dot */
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

        .pending {
            background: var(--orange-bg);
            color: var(--orange-text);
        }

        .approved {
            background: var(--green-bg);
            color: var(--green-text);
        }

        .rejected {
            background: var(--red-bg);
            color: var(--red-text);
        }

        .decision-form {
            min-width: 210px;
            display: grid;
            gap: 8px;
        }

        .decision-actions {
            display: flex;
            gap: 8px;
        }

        .decision-actions button {
            flex: 1;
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
        @media (max-width: 1100px) {
            .stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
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

        /* Phone Card View for Queue & Recent Reviews */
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

            tbody tr.claim-row {
                background: #f8fafc;
                border: 1px solid var(--border);
                border-bottom: 0;
                border-radius: 14px 14px 0 0;
                padding: 14px 16px;
                margin-bottom: 0;
                box-shadow: var(--shadow-sm);
            }

            tbody tr.claim-row.solo-card {
                border-radius: 14px;
                border-bottom: 1px solid var(--border);
                margin-bottom: 12px;
            }

            tbody tr.claim-row.solo-card:last-child {
                margin-bottom: 0;
            }

            tbody tr.meta-row {
                margin-bottom: 12px;
            }

            tbody tr.meta-row:last-child {
                margin-bottom: 0;
            }

            tbody tr.meta-row td {
                border: 1px solid var(--border);
                border-top: 1px dashed var(--border);
                border-radius: 0 0 14px 14px;
                padding: 12px 16px;
            }

            tbody tr.claim-row td {
                display: flex;
                justify-content: space-between;
                align-items: flex-start;
                gap: 12px;
                padding: 9px 0;
                border-bottom: 1px solid var(--border);
                text-align: right;
                overflow-wrap: anywhere;
            }

            tbody tr.claim-row td:last-child {
                border-bottom: none;
                padding-top: 12px;
                padding-bottom: 2px;
                display: block;
                text-align: left;
            }

            tbody tr.claim-row td::before {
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

            tbody tr.claim-row td:last-child::before {
                display: none;
            }

            tbody tr.claim-row td.empty {
                display: block;
                text-align: center;
                border-bottom: none;
                background: var(--surface);
                border: 1px solid var(--border);
                border-radius: 14px;
            }

            tbody tr.claim-row td.empty::before {
                display: none;
            }

            .decision-form {
                min-width: 0;
                width: 100%;
            }

            .decision-actions button {
                padding: 10px 12px;
                font-size: 13px;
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
                font-size: 20px;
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

            .filter-form button,
            .filter-form .btn {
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
            <a href="approvals.php"class="active">✓ Approvals</a>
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
            <span class="topbar-title-text">Approvals Centre</span>
            <span class="live-indicator"><span class="live-dot"></span> Review Queue</span>
        </div>
    </div>

    <div class="user-info">
        <div class="user-avatar"><?= approvalH(mb_substr($firstName, 0, 1)) ?></div>
        <span class="user-name"><?= approvalH($firstName) ?></span>
    </div>
</header>

<main>

    <div class="page-heading">
        <div>
            <h1>Approvals Centre</h1>
            <p>Review and decide on staff payment claims.</p>
        </div>

        <a href="index.php" class="back-btn">
            ← Back to Dashboard
        </a>
    </div>

    <?php if ($success): ?>
        <div class="alert alert-success">
            <span>✓</span> <?= approvalH($success) ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-error">
            <span>!</span> <?= approvalH($error) ?>
        </div>
    <?php endif; ?>

    <!-- Statistics -->

    <div class="stats">

        <div class="stat">
            <span>All Claims</span>
            <strong><?= number_format((int)$stats['total_claims']) ?></strong>
        </div>

        <div class="stat">
            <span>Awaiting Approval</span>
            <strong style="color:var(--orange-text)"><?= number_format((int)$stats['pending']) ?></strong>
        </div>

        <div class="stat">
            <span>Approved</span>
            <strong style="color:var(--green-text)"><?= number_format((int)$stats['approved']) ?></strong>
        </div>

        <div class="stat">
            <span>Rejected</span>
            <strong style="color:var(--red-text)"><?= number_format((int)$stats['rejected']) ?></strong>
        </div>

    </div>

    <!-- Pending approval queue -->

    <div class="panel">

        <div class="section-heading">
            <h2>Pending Approval Queue</h2>

            <span class="status pending">
                <?= count($pendingClaims) ?> shown
            </span>
        </div>

        <form method="GET" class="filter-form">

            <input
                type="text"
                name="search"
                placeholder="Search transaction, sender or staff..."
                value="<?= approvalH($search) ?>"
            >

            <button type="submit">Search</button>

            <a href="approvals.php" class="btn btn-grey">
                Reset
            </a>

        </form>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Transaction</th>
                        <th>Amount</th>
                        <th>Sender</th>
                        <th>Claimed By</th>
                        <th>Claim Date</th>
                        <th>Claim Notes</th>
                        <th>Decision</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!$pendingClaims): ?>

                    <tr class="claim-row solo-card">
                        <td colspan="7" class="empty">
                            <strong>No pending approvals.</strong>
                            <div class="muted" style="margin-top:4px;">
                                New staff claims will appear here.
                            </div>
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($pendingClaims as $claim): ?>

                        <tr class="claim-row">

                            <td data-label="Transaction">
                                <div>
                                    <span class="txn-code">
                                        <?= approvalH($claim['transaction_code'] ?: 'TXN-' . $claim['transaction_id']) ?>
                                    </span>

                                    <div class="muted" style="margin-top:4px;">
                                        <?= approvalH(ucwords(str_replace('_', ' ', $claim['transaction_type'] ?? ''))) ?>
                                    </div>

                                    <div class="muted">
                                        <?= approvalH(approvalDate($claim['transaction_at'])) ?>
                                    </div>
                                </div>
                            </td>

                            <td data-label="Amount" class="amount">
                                KSh <?= number_format((float)$claim['amount'], 2) ?>
                            </td>

                            <td data-label="Sender">
                                <div>
                                    <strong><?= approvalH($claim['sender_name'] ?: '-') ?></strong>

                                    <div class="muted">
                                        <?= approvalH($claim['sender_phone'] ?: '-') ?>
                                    </div>
                                </div>
                            </td>

                            <td data-label="Claimed By">
                                <div>
                                    <strong>
                                        <?= approvalH($claim['claimant_name'] ?: 'Unknown') ?>
                                    </strong>

                                    <div class="muted">
                                        <?= approvalH($claim['claimant_username'] ?: '') ?>
                                    </div>
                                </div>
                            </td>

                            <td data-label="Claim Date">
                                <?= approvalH(approvalDate($claim['claimed_at'])) ?>
                            </td>

                            <td data-label="Claim Notes">
                                <?= $claim['claim_notes']
                                    ? approvalH($claim['claim_notes'])
                                    : '<span class="muted">No notes provided</span>' ?>
                            </td>

                            <td data-label="Decision">

                                <?php if ($canApprove || $canReject): ?>

                                    <form method="POST" class="decision-form">

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= approvalH($csrfToken) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="claim_id"
                                            value="<?= (int)$claim['claim_id'] ?>"
                                        >

                                        <textarea
                                            name="review_notes"
                                            placeholder="Review notes or rejection reason..."
                                            <?= $canReject ? 'required' : '' ?>
                                        ></textarea>

                                        <div class="decision-actions">

                                            <?php if ($canApprove): ?>
                                                <button
                                                    type="submit"
                                                    name="action"
                                                    value="approve"
                                                    class="btn-green"
                                                    onclick="return confirm('Approve this payment claim?')"
                                                >
                                                    Approve
                                                </button>
                                            <?php endif; ?>

                                            <?php if ($canReject): ?>
                                                <button
                                                    type="submit"
                                                    name="action"
                                                    value="reject"
                                                    class="btn-red"
                                                    onclick="return confirm('Reject this payment claim?')"
                                                >
                                                    Reject
                                                </button>
                                            <?php endif; ?>

                                        </div>

                                    </form>

                                <?php else: ?>

                                    <span class="muted">View only</span>

                                <?php endif; ?>

                            </td>

                        </tr>

                        <tr class="meta-row">
                            <td colspan="7">
                                <div class="meta-bar">
                                    <span><strong>Recipient:</strong> <?= approvalH($claim['recipient_name'] ?: '-') ?></span>
                                    <span><strong>Recipient phone:</strong> <?= approvalH($claim['recipient_phone'] ?: '-') ?></span>
                                    <span><strong>Account reference:</strong> <?= approvalH($claim['account_reference'] ?: '-') ?></span>
                                    <span><strong>Device:</strong> <?= approvalH($claim['device_name'] ?: $claim['device_code'] ?: '-') ?></span>
                                </div>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <p class="muted" style="margin: 14px 0 0;">
            The approval queue displays up to 200 pending claims.
        </p>

    </div>

    <!-- Recent decisions -->

    <div class="panel">

        <h2>Recently Reviewed Claims</h2>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Transaction</th>
                        <th>Amount</th>
                        <th>Claimed By</th>
                        <th>Decision</th>
                        <th>Reviewed By</th>
                        <th>Review Date</th>
                        <th>Review Notes</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!$recentReviews): ?>

                    <tr class="claim-row solo-card">
                        <td colspan="7" class="empty">
                            No reviewed claims yet.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($recentReviews as $review): ?>

                        <tr class="claim-row solo-card">

                            <td data-label="Transaction">
                                <div>
                                    <span class="txn-code">
                                        <?= approvalH($review['transaction_code'] ?: 'Claim #' . $review['id']) ?>
                                    </span>

                                    <div class="muted" style="margin-top:4px;">
                                        <?= approvalH($review['sender_name'] ?: '-') ?>
                                    </div>
                                </div>
                            </td>

                            <td data-label="Amount" class="amount">
                                KSh <?= number_format((float)$review['amount'], 2) ?>
                            </td>

                            <td data-label="Claimed By">
                                <strong><?= approvalH($review['claimant_name'] ?: 'Unknown') ?></strong>
                            </td>

                            <td data-label="Decision">
                                <span class="status <?= approvalH($review['status']) ?>">
                                    <?= approvalH($review['status']) ?>
                                </span>
                            </td>

                            <td data-label="Reviewed By">
                                <?= approvalH($review['reviewer_name'] ?: 'Unknown') ?>
                            </td>

                            <td data-label="Review Date">
                                <?= approvalH(approvalDate($review['reviewed_at'])) ?>
                            </td>

                            <td data-label="Review Notes">
                                <?= approvalH($review['review_notes'] ?: '-') ?>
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
</script>

</body>
</html>