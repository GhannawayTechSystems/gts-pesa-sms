<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/permissions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

requireLogin();
requirePermission('claims.view');

$currentUserId = (int) currentUserId();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];
$success = '';
$error = '';

function claimsH($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function claimsCan(string $permission): bool
{
    return hasPermission($permission);
}

function claimsRedirect(): void
{
    header('Location: claims.php');
    exit;
}

/**
 * Normalize phone numbers so 07..., 01..., +254..., and 254... match cleanly.
 */
function claimsPhoneVariants(string $input): array
{
    $cleaned = preg_replace('/[^\d+]/', '', trim($input)) ?? '';
    $digitsOnly = ltrim($cleaned, '+');

    if ($digitsOnly === '' || strlen($digitsOnly) < 7) {
        return [];
    }

    $variants = [$digitsOnly];

    if (preg_match('/^254([17]\d{8})$/', $digitsOnly, $m)) {
        $variants[] = '0' . $m[1];
        $variants[] = $m[1];
    } elseif (preg_match('/^0([17]\d{8})$/', $digitsOnly, $m)) {
        $variants[] = '254' . $m[1];
        $variants[] = $m[1];
    } elseif (preg_match('/^([17]\d{8})$/', $digitsOnly, $m)) {
        $variants[] = '0' . $m[1];
        $variants[] = '254' . $m[1];
    }

    return array_values(array_unique(array_filter($variants)));
}

/*
|--------------------------------------------------------------------------
| Handle form actions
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
        $transactionId = (int)($_POST['transaction_id'] ?? 0);
        $lookupQuery = trim($_POST['lookup_query'] ?? '');
        $notes = trim($_POST['notes'] ?? '');

        $pdo->beginTransaction();

        /*
        |--------------------------------------------------------------------------
        | Create a new claim (by dropdown ID OR transaction code / phone number)
        |--------------------------------------------------------------------------
        */

        if ($action === 'create') {
            if (!claimsCan('claims.create')) {
                throw new Exception('You do not have permission to create claims.');
            }

            if ($transactionId > 0) {
                $stmt = $pdo->prepare("
                    SELECT id, transaction_code, sender_phone, amount, handling_status
                    FROM mpesa_transactions
                    WHERE id = ?
                    FOR UPDATE
                ");
                $stmt->execute([$transactionId]);
                $transaction = $stmt->fetch();

                if (!$transaction) {
                    throw new Exception('Transaction not found.');
                }
            } elseif ($lookupQuery !== '') {
                $codeUpper = strtoupper($lookupQuery);
                $phoneVariants = claimsPhoneVariants($lookupQuery);

                $conditions = ["UPPER(TRIM(transaction_code)) = ?"];
                $lookupParams = [$codeUpper];

                foreach ($phoneVariants as $variant) {
                    $conditions[] = "REPLACE(REPLACE(REPLACE(TRIM(sender_phone), '+', ''), ' ', ''), '-', '') = ?";
                    $lookupParams[] = $variant;
                }

                $lookupSql = "
                    SELECT id, transaction_code, sender_phone, amount, handling_status
                    FROM mpesa_transactions
                    WHERE (" . implode(' OR ', $conditions) . ")
                    ORDER BY
                        CASE WHEN handling_status = 'unclaimed' THEN 0 ELSE 1 END,
                        transaction_at DESC,
                        id DESC
                    LIMIT 2
                    FOR UPDATE
                ";

                $stmt = $pdo->prepare($lookupSql);
                $stmt->execute($lookupParams);
                $matches = $stmt->fetchAll();

                if (!$matches) {
                    throw new Exception('No transaction found matching "' . $lookupQuery . '".');
                }

                $unclaimedMatches = array_values(array_filter(
                    $matches,
                    static fn($row) => ($row['handling_status'] ?? '') === 'unclaimed'
                ));

                if (count($unclaimedMatches) > 1) {
                    throw new Exception(
                        'Multiple unclaimed transactions matched "' . $lookupQuery . '". Please select the exact payment from the dropdown.'
                    );
                }

                $transaction = $unclaimedMatches[0] ?? $matches[0];
                $transactionId = (int)$transaction['id'];
            } else {
                throw new Exception('Please select a payment or enter a transaction code or phone number.');
            }

            if ($transaction['handling_status'] !== 'unclaimed') {
                throw new Exception('This transaction is already claimed or completed.');
            }

            $stmt = $pdo->prepare("
                INSERT INTO claims (
                    transaction_id,
                    claimed_by,
                    claim_notes,
                    status,
                    claimed_at
                ) VALUES (?, ?, ?, 'pending', NOW())
            ");

            $stmt->execute([
                $transactionId,
                $currentUserId,
                $notes ?: null
            ]);

            $newClaimId = (int)$pdo->lastInsertId();

            $stmt = $pdo->prepare("
                UPDATE mpesa_transactions
                SET handling_status = 'claimed'
                WHERE id = ?
                  AND handling_status = 'unclaimed'
            ");
            $stmt->execute([$transactionId]);

            if ($stmt->rowCount() !== 1) {
                throw new Exception('This transaction was claimed by someone else while submitting.');
            }

            $stmt = $pdo->prepare("
                INSERT INTO claim_history (
                    claim_id,
                    action,
                    action_by,
                    notes,
                    created_at
                ) VALUES (?, 'created', ?, ?, NOW())
            ");
            $stmt->execute([
                $newClaimId,
                $currentUserId,
                $notes ?: 'Payment claimed for handling.'
            ]);

            $claimedCode = $transaction['transaction_code'] ?: ('Transaction #' . $transactionId);
            $success = 'Payment (' . $claimedCode . ') successfully submitted for claim approval.';
        }

        /*
        |--------------------------------------------------------------------------
        | Approve a claim
        |--------------------------------------------------------------------------
        */

        elseif ($action === 'approve') {
            if (!claimsCan('claims.approve')) {
                throw new Exception('You do not have permission to approve claims.');
            }

            $stmt = $pdo->prepare("
                SELECT id, transaction_id, status
                FROM claims
                WHERE id = ?
                FOR UPDATE
            ");
            $stmt->execute([$claimId]);
            $claim = $stmt->fetch();

            if (!$claim || $claim['status'] !== 'pending') {
                throw new Exception('This claim is not awaiting approval.');
            }

            $stmt = $pdo->prepare("
                UPDATE claims
                SET status = 'approved',
                    reviewed_by = ?,
                    review_notes = ?,
                    reviewed_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([
                $currentUserId,
                $notes ?: null,
                $claimId
            ]);

            $stmt = $pdo->prepare("
                INSERT INTO claim_history (
                    claim_id, action, action_by, notes, created_at
                ) VALUES (?, 'approved', ?, ?, NOW())
            ");
            $stmt->execute([
                $claimId,
                $currentUserId,
                $notes ?: 'Claim approved.'
            ]);

            $success = 'Claim approved successfully.';
        }

        /*
        |--------------------------------------------------------------------------
        | Reject a claim
        |--------------------------------------------------------------------------
        */

        elseif ($action === 'reject') {
            if (!claimsCan('claims.reject')) {
                throw new Exception('You do not have permission to reject claims.');
            }

            $stmt = $pdo->prepare("
                SELECT id, transaction_id, status
                FROM claims
                WHERE id = ?
                FOR UPDATE
            ");
            $stmt->execute([$claimId]);
            $claim = $stmt->fetch();

            if (!$claim || $claim['status'] !== 'pending') {
                throw new Exception('This claim is not awaiting approval.');
            }

            $stmt = $pdo->prepare("
                UPDATE claims
                SET status = 'rejected',
                    reviewed_by = ?,
                    review_notes = ?,
                    reviewed_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([
                $currentUserId,
                $notes ?: null,
                $claimId
            ]);

            $stmt = $pdo->prepare("
                UPDATE mpesa_transactions
                SET handling_status = 'unclaimed'
                WHERE id = ?
            ");
            $stmt->execute([$claim['transaction_id']]);

            $stmt = $pdo->prepare("
                INSERT INTO claim_history (
                    claim_id, action, action_by, notes, created_at
                ) VALUES (?, 'rejected', ?, ?, NOW())
            ");
            $stmt->execute([
                $claimId,
                $currentUserId,
                $notes ?: 'Claim rejected.'
            ]);

            $success = 'Claim rejected. The payment is available for another staff member.';
        }

        /*
        |--------------------------------------------------------------------------
        | Release a claim
        |--------------------------------------------------------------------------
        */

        elseif ($action === 'release') {
            if (!claimsCan('claims.release')) {
                throw new Exception('You do not have permission to release claims.');
            }

            $stmt = $pdo->prepare("
                SELECT id, transaction_id, status
                FROM claims
                WHERE id = ?
                FOR UPDATE
            ");
            $stmt->execute([$claimId]);
            $claim = $stmt->fetch();

            if (!$claim || !in_array($claim['status'], ['pending', 'approved'], true)) {
                throw new Exception('This claim cannot be released.');
            }

            $stmt = $pdo->prepare("
                UPDATE claims
                SET status = 'released',
                    released_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$claimId]);

            $stmt = $pdo->prepare("
                UPDATE mpesa_transactions
                SET handling_status = 'unclaimed'
                WHERE id = ?
            ");
            $stmt->execute([$claim['transaction_id']]);

            $stmt = $pdo->prepare("
                INSERT INTO claim_history (
                    claim_id, action, action_by, notes, created_at
                ) VALUES (?, 'released', ?, ?, NOW())
            ");
            $stmt->execute([
                $claimId,
                $currentUserId,
                $notes ?: 'Claim released.'
            ]);

            $success = 'Claim released. The payment can now be claimed by another staff member.';
        } else {
            throw new Exception('Invalid action.');
        }

        $pdo->commit();

        $_SESSION['claims_flash_success'] = $success;
        claimsRedirect();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('GTS-Pesa claims error: ' . $e->getMessage());

        $_SESSION['claims_flash_error'] = $e instanceof PDOException
            ? 'A database error occurred. Check the server error log.'
            : $e->getMessage();

        claimsRedirect();
    }
}

/*
|--------------------------------------------------------------------------
| Flash messages
|--------------------------------------------------------------------------
*/

$success = $_SESSION['claims_flash_success'] ?? '';
$error = $_SESSION['claims_flash_error'] ?? '';

unset($_SESSION['claims_flash_success'], $_SESSION['claims_flash_error']);

/*
|--------------------------------------------------------------------------
| Dashboard statistics
|--------------------------------------------------------------------------
*/

$stats = [
    'unclaimed' => 0,
    'pending' => 0,
    'approved' => 0,
    'rejected' => 0,
    'released' => 0
];

$stmt = $pdo->query("
    SELECT handling_status, COUNT(*) AS total
    FROM mpesa_transactions
    GROUP BY handling_status
");

foreach ($stmt->fetchAll() as $row) {
    if ($row['handling_status'] === 'unclaimed') {
        $stats['unclaimed'] = (int)$row['total'];
    }
}

$stmt = $pdo->query("
    SELECT status, COUNT(*) AS total
    FROM claims
    GROUP BY status
");

foreach ($stmt->fetchAll() as $row) {
    if (isset($stats[$row['status']])) {
        $stats[$row['status']] = (int)$row['total'];
    }
}

/*
|--------------------------------------------------------------------------
| Search and filters
|--------------------------------------------------------------------------
*/

$search = trim($_GET['search'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');

$allowedStatuses = ['pending', 'approved', 'rejected', 'released'];

if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

$where = [];
$params = [];

if ($search !== '') {
    $where[] = "(
        mt.transaction_code LIKE ?
        OR mt.sender_name LIKE ?
        OR mt.sender_phone LIKE ?
        OR claimant.full_name LIKE ?
    )";

    $term = '%' . $search . '%';

    $params = array_merge($params, [
        $term, $term, $term, $term
    ]);
}

if ($statusFilter !== '') {
    $where[] = "c.status = ?";
    $params[] = $statusFilter;
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

/*
|--------------------------------------------------------------------------
| Load claims
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        c.id,
        c.transaction_id,
        c.claim_notes,
        c.status,
        c.review_notes,
        c.claimed_at,
        c.reviewed_at,
        c.released_at,

        mt.transaction_code,
        mt.transaction_type,
        mt.amount,
        mt.sender_name,
        mt.sender_phone,
        mt.recipient_name,
        mt.transaction_at,
        mt.handling_status,

        claimant.full_name AS claimant_name,
        reviewer.full_name AS reviewer_name

    FROM claims c

    INNER JOIN mpesa_transactions mt
        ON mt.id = c.transaction_id

    LEFT JOIN users claimant
        ON claimant.id = c.claimed_by

    LEFT JOIN users reviewer
        ON reviewer.id = c.reviewed_by

    $whereSql

    ORDER BY c.claimed_at DESC
    LIMIT 200
");

$stmt->execute($params);
$claims = $stmt->fetchAll();

/*
|--------------------------------------------------------------------------
| Load unclaimed transactions
|--------------------------------------------------------------------------
*/

$unclaimedStmt = $pdo->query("
    SELECT
        mt.id,
        mt.transaction_code,
        mt.amount,
        mt.sender_name,
        mt.sender_phone,
        mt.transaction_at
    FROM mpesa_transactions mt
    WHERE mt.handling_status = 'unclaimed'
    ORDER BY mt.transaction_at DESC
    LIMIT 100
");

$unclaimedTransactions = $unclaimedStmt->fetchAll();

/*
|--------------------------------------------------------------------------
| Claim history
|--------------------------------------------------------------------------
*/

$history = [];

if (isset($_GET['history']) && (int)$_GET['history'] > 0) {
    $historyStmt = $pdo->prepare("
        SELECT
            ch.action,
            ch.notes,
            ch.created_at,
            u.full_name AS action_by_name
        FROM claim_history ch
        LEFT JOIN users u ON u.id = ch.action_by
        WHERE ch.claim_id = ?
        ORDER BY ch.created_at DESC
    ");

    $historyStmt->execute([(int)$_GET['history']]);
    $history = $historyStmt->fetchAll();
    $historyClaimId = (int)$_GET['history'];
} else {
    $historyClaimId = 0;
}

function claimStatusClass(string $status): string
{
    switch ($status) {
        case 'approved':
            return 'approved';
        case 'pending':
            return 'pending';
        case 'rejected':
            return 'rejected';
        case 'released':
            return 'released';
        default:
            return 'default';
    }
}

$firstName = $_SESSION['full_name'] ?? 'Administrator';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment Claims | GTS-Pesa</title>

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
            --background: #f1f5f9;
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
            font-size: 12.5px;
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
        .stat:nth-child(2)::before { background: linear-gradient(90deg, #d97706, #fbbf24); }
        .stat:nth-child(3)::before { background: linear-gradient(90deg, #059669, #34d399); }
        .stat:nth-child(4)::before { background: linear-gradient(90deg, #dc2626, #f87171); }
        .stat:nth-child(5)::before { background: linear-gradient(90deg, #64748b, #94a3b8); }

        .stat span {
            display: block;
            color: var(--text-muted);
            font-size: 11px;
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
            margin: 0 0 16px;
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

        /* Forms & Controls */
        .claim-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px;
            align-items: end;
        }

        .field-label {
            display: block;
            font-size: 12px;
            font-weight: 700;
            color: var(--text-main);
            margin-bottom: 6px;
        }

        .claim-footer-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 14px;
            flex-wrap: wrap;
            margin-top: 16px;
        }

        .lookup-match {
            margin-top: 12px;
            padding: 10px 14px;
            border-radius: var(--radius-md);
            background: #f0f9ff;
            border: 1px solid #bae6fd;
            color: var(--primary);
            font-size: 12.5px;
            font-weight: 600;
            display: none;
            overflow-wrap: anywhere;
        }

        .lookup-match.visible {
            display: block;
        }

        .lookup-match.warn {
            background: var(--orange-bg);
            border-color: #fcd34d;
            color: var(--orange-text);
        }

        .filter-form {
            display: grid;
            grid-template-columns: minmax(200px, 2fr) minmax(160px, 1fr) auto auto;
            gap: 10px;
            margin-bottom: 18px;
            align-items: center;
        }

        input, select, textarea {
            width: 100%;
            padding: 11px 14px;
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
            font-family: inherit;
            font-size: 13.5px;
            font-weight: 500;
            background: #f8fafc;
            color: var(--text-main);
            min-width: 0;
            transition: all 0.2s ease;
        }

        input:focus, select:focus, textarea:focus {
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

        .btn-small {
            padding: 7px 11px;
            font-size: 12px;
            border-radius: 8px;
        }

        /* Claims Table (Desktop) & Stacked Cards (Phone) */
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

        tbody tr.claim-row {
            transition: background-color 0.15s ease;
        }

        tbody tr.claim-row:hover {
            background-color: #f8fafc;
        }

        tr.notes-row td {
            background: #f8fafc;
            padding: 10px 16px;
            border-top: 0;
        }

        .notes-pill {
            display: flex;
            flex-wrap: wrap;
            gap: 14px;
            font-size: 12.5px;
            color: #334155;
            overflow-wrap: anywhere;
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

        /* Status Pills */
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

        .released {
            background: var(--slate-bg);
            color: var(--slate-text);
        }

        .default {
            background: var(--slate-bg);
            color: var(--slate-text);
        }

        .action-group {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            align-items: center;
        }

        .action-group form {
            margin: 0;
        }

        /* History Timeline */
        .history-box {
            border-left: 3px solid var(--accent);
            padding: 14px 16px;
            margin: 12px 0;
            background: #f8fafc;
            border-radius: 0 10px 10px 0;
            border-top: 1px solid var(--border);
            border-right: 1px solid var(--border);
            border-bottom: 1px solid var(--border);
            overflow-wrap: anywhere;
        }

        .history-box strong {
            display: block;
            font-size: 14px;
            color: var(--text-main);
            margin-bottom: 4px;
        }

        .history-note {
            margin-top: 8px;
            font-size: 13.5px;
            color: #334155;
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
        @media (max-width: 1150px) {
            .stats {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }

        @media (max-width: 960px) {
            .claim-grid {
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

        /* Mobile Phone Optimization: Transform Table into Touch-Friendly Cards */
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
                border-radius: 14px;
                padding: 14px 16px;
                margin-bottom: 12px;
                box-shadow: var(--shadow-sm);
            }

            tbody tr.claim-row:last-child {
                margin-bottom: 0;
            }

            tbody tr.claim-row.has-notes {
                margin-bottom: 0;
                border-bottom-left-radius: 0;
                border-bottom-right-radius: 0;
                border-bottom: 0;
            }

            tbody tr.notes-row {
                margin-bottom: 12px;
            }

            tbody tr.notes-row:last-child {
                margin-bottom: 0;
            }

            tbody tr.notes-row td {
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

            .action-group {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 8px;
                width: 100%;
            }

            .action-group form,
            .action-group button,
            .action-group a {
                width: 100%;
            }

            .action-group .btn-small {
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
                grid-template-columns: repeat(2, minmax(0, 1fr));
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
            .filter-form .btn,
            .claim-footer-bar button {
                width: 100%;
            }
        }

        @media (max-width: 420px) {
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

<a href="index.php"><span class="nav-icon">▦</span> Dashboard</a>

<?php if (hasPermission('sms.view')): ?>
<a href="sms_messages.php"><span class="nav-icon">✉</span> SMS Messages</a>
<?php endif; ?>

<?php if (hasPermission('transactions.view')): ?>
<a href="transactions.php"><span class="nav-icon">↗</span> Transactions</a>
<?php endif; ?>

<?php if (hasPermission('claims.view')): ?>
<a href="claims.php" class="active"><span class="nav-icon">▤</span> Claims</a>
<?php endif; ?>

<?php if (hasPermission('claims.approve')): ?>
<a href="approvals.php"><span class="nav-icon">✓</span> Approvals</a>
<?php endif; ?>

<div class="sidebar-label">MANAGEMENT</div>

<?php if (hasPermission('users.view')): ?>
<a href="users.php"><span class="nav-icon">♙</span> Users</a>
<?php endif; ?>

<?php if (hasPermission('roles.manage')): ?>
<a href="roles.php"><span class="nav-icon">⚙</span> Roles & Permissions</a>
<?php endif; ?>

<?php if (hasPermission('devices.manage')): ?>
<a href="devices.php"><span class="nav-icon">▣</span> Android Devices</a>
<?php endif; ?>

<?php if (hasPermission('reports.view')): ?>
<a href="reports.php"><span class="nav-icon">▥</span> Reports</a>
<?php endif; ?>

<a href="../logout.php" class="logout"><span class="nav-icon">↪</span> Logout</a>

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
            <span class="topbar-title-text">Claims Management</span>
            <span class="live-indicator"><span class="live-dot"></span> Active</span>
        </div>
    </div>

    <div class="user-info">
        <div class="user-avatar"><?= claimsH(mb_substr($firstName, 0, 1)) ?></div>
        <span class="user-name"><?= claimsH($firstName) ?></span>
    </div>
</header>

<main>

    <div class="page-heading">
        <div>
            <h1>Payment Claims</h1>
            <p>Manage staff responsibility and approvals for received M-Pesa payments.</p>
        </div>

        <a class="back-btn" href="index.php">← Back to Dashboard</a>
    </div>

    <?php if ($success): ?>
        <div class="alert alert-success">
            <span>✓</span> <?= claimsH($success) ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-error">
            <span>!</span> <?= claimsH($error) ?>
        </div>
    <?php endif; ?>

    <!-- Statistics -->

    <div class="stats">
        <div class="stat">
            <span>Available Payments</span>
            <strong style="color:var(--accent)"><?= number_format($stats['unclaimed']) ?></strong>
        </div>

        <div class="stat">
            <span>Pending Claims</span>
            <strong style="color:var(--orange-text)"><?= number_format($stats['pending']) ?></strong>
        </div>

        <div class="stat">
            <span>Approved Claims</span>
            <strong style="color:var(--green-text)"><?= number_format($stats['approved']) ?></strong>
        </div>

        <div class="stat">
            <span>Rejected Claims</span>
            <strong style="color:var(--red-text)"><?= number_format($stats['rejected']) ?></strong>
        </div>

        <div class="stat">
            <span>Released Claims</span>
            <strong><?= number_format($stats['released']) ?></strong>
        </div>
    </div>

    <!-- Create claim -->

    <?php if (claimsCan('claims.create')): ?>
    <div class="panel">
        <h2>Claim a Payment</h2>

        <?php if (!$unclaimedTransactions): ?>
            <div class="empty">
                There are currently no unclaimed payments.
            </div>
        <?php else: ?>

            <form method="POST" id="createClaimForm">
                <input type="hidden" name="csrf_token" value="<?= claimsH($csrfToken) ?>">
                <input type="hidden" name="action" value="create">

                <div class="claim-grid">
                    <div>
                        <label class="field-label" for="lookup_query">Transaction Code or Phone Number</label>
                        <input
                            type="text"
                            name="lookup_query"
                            id="lookup_query"
                            placeholder="e.g. TKP8912XYZ or 0712345678"
                            autocomplete="off"
                        >
                    </div>

                    <div>
                        <label class="field-label" for="transaction_id">Or Select Unclaimed Payment</label>
                        <select name="transaction_id" id="transaction_id">
                            <option value="">Select an unclaimed payment</option>

                            <?php foreach ($unclaimedTransactions as $transaction): ?>
                                <option
                                    value="<?= (int)$transaction['id'] ?>"
                                    data-code="<?= claimsH($transaction['transaction_code'] ?? '') ?>"
                                    data-phone="<?= claimsH($transaction['sender_phone'] ?? '') ?>"
                                    data-sender="<?= claimsH($transaction['sender_name'] ?? '') ?>"
                                    data-amount="<?= number_format((float)$transaction['amount'], 2, '.', '') ?>"
                                >
                                    <?= claimsH($transaction['transaction_code'] ?: 'Transaction #' . $transaction['id']) ?>
                                    |
                                    KSh <?= number_format((float)$transaction['amount'], 2) ?>
                                    |
                                    <?= claimsH($transaction['sender_name']) ?>
                                    <?= $transaction['sender_phone'] ? ' (' . claimsH($transaction['sender_phone']) . ')' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label class="field-label" for="claim_notes">Claim Notes (Optional)</label>
                        <input
                            type="text"
                            name="notes"
                            id="claim_notes"
                            placeholder="Reason or additional claim notes"
                        >
                    </div>
                </div>

                <div id="lookupMatchBox" class="lookup-match" role="status" aria-live="polite"></div>

                <div class="claim-footer-bar">
                    <p class="muted" style="margin: 0;">
                        Enter a transaction code or sender phone number (07..., 01..., or 254...), or choose from the dropdown. Pending claims require approval.
                    </p>

                    <button type="submit" class="btn-green">
                        Submit Claim
                    </button>
                </div>
            </form>

        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Claims list -->

    <div class="panel">
        <div class="panel-header">
            <h2>Claims Register</h2>
            <span class="panel-badge">
                Showing <?= count($claims) ?> claim(s)
            </span>
        </div>

        <form method="GET" class="filter-form">
            <input
                type="text"
                name="search"
                placeholder="Search transaction, sender or staff..."
                value="<?= claimsH($search) ?>"
            >

            <select name="status">
                <option value="">All claim statuses</option>
                <?php foreach ($allowedStatuses as $status): ?>
                    <option
                        value="<?= claimsH($status) ?>"
                        <?= $statusFilter === $status ? 'selected' : '' ?>
                    >
                        <?= ucfirst($status) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <button type="submit">Search</button>
            <a href="claims.php" class="btn btn-grey">Reset</a>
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
                        <th>Status</th>
                        <th>Reviewed By</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody>
                <?php if (!$claims): ?>
                    <tr>
                        <td colspan="8" class="empty">No claims found.</td>
                    </tr>
                <?php else: ?>

                    <?php foreach ($claims as $claim): ?>
                        <?php $hasNotes = !empty($claim['claim_notes']) || !empty($claim['review_notes']); ?>
                        <tr class="claim-row <?= $hasNotes ? 'has-notes' : '' ?>">
                            <td data-label="Transaction">
                                <div>
                                    <span class="txn-code"><?= claimsH($claim['transaction_code'] ?: 'TXN-' . $claim['transaction_id']) ?></span>
                                    <div class="muted" style="margin-top:4px;">
                                        <?= claimsH($claim['transaction_at']) ?>
                                    </div>
                                </div>
                            </td>

                            <td data-label="Amount" class="amount">
                                KSh <?= number_format((float)$claim['amount'], 2) ?>
                            </td>

                            <td data-label="Sender">
                                <div>
                                    <strong><?= claimsH($claim['sender_name']) ?></strong>
                                    <div class="muted">
                                        <?= claimsH($claim['sender_phone']) ?>
                                    </div>
                                </div>
                            </td>

                            <td data-label="Claimed By">
                                <strong><?= claimsH($claim['claimant_name'] ?: 'Unknown') ?></strong>
                            </td>

                            <td data-label="Claim Date">
                                <?= claimsH($claim['claimed_at']) ?>
                            </td>

                            <td data-label="Status">
                                <span class="status <?= claimStatusClass($claim['status']) ?>">
                                    <?= claimsH($claim['status']) ?>
                                </span>
                            </td>

                            <td data-label="Reviewed By">
                                <?= claimsH($claim['reviewer_name'] ?: '-') ?>
                            </td>

                            <td data-label="Actions">
                                <div class="action-group">
                                    <?php if ($claim['status'] === 'pending' && claimsCan('claims.approve')): ?>
                                        <form method="POST"
                                              onsubmit="return confirm('Approve this claim?')">
                                            <input type="hidden" name="csrf_token" value="<?= claimsH($csrfToken) ?>">
                                            <input type="hidden" name="action" value="approve">
                                            <input type="hidden" name="claim_id" value="<?= (int)$claim['id'] ?>">
                                            <button class="btn-green btn-small" type="submit">Approve</button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if ($claim['status'] === 'pending' && claimsCan('claims.reject')): ?>
                                        <form method="POST"
                                              onsubmit="return confirm('Reject this claim?')">
                                            <input type="hidden" name="csrf_token" value="<?= claimsH($csrfToken) ?>">
                                            <input type="hidden" name="action" value="reject">
                                            <input type="hidden" name="claim_id" value="<?= (int)$claim['id'] ?>">
                                            <button class="btn-red btn-small" type="submit">Reject</button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if (in_array($claim['status'], ['pending', 'approved'], true) && claimsCan('claims.release')): ?>
                                        <form method="POST"
                                              onsubmit="return confirm('Release this claim and make the payment available again?')">
                                            <input type="hidden" name="csrf_token" value="<?= claimsH($csrfToken) ?>">
                                            <input type="hidden" name="action" value="release">
                                            <input type="hidden" name="claim_id" value="<?= (int)$claim['id'] ?>">
                                            <button class="btn-grey btn-small" type="submit">Release</button>
                                        </form>
                                    <?php endif; ?>

                                    <a class="btn btn-small"
                                       href="claims.php?history=<?= (int)$claim['id'] ?>">
                                        History
                                    </a>
                                </div>
                            </td>
                        </tr>

                        <?php if ($hasNotes): ?>
                            <tr class="notes-row">
                                <td colspan="8">
                                    <div class="notes-pill">
                                        <?php if ($claim['claim_notes']): ?>
                                            <div>
                                                <strong>Claim notes:</strong>
                                                <?= claimsH($claim['claim_notes']) ?>
                                            </div>
                                        <?php endif; ?>

                                        <?php if ($claim['review_notes']): ?>
                                            <div>
                                                <strong>Review notes:</strong>
                                                <?= claimsH($claim['review_notes']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endif; ?>

                    <?php endforeach; ?>

                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <p class="muted" style="margin: 14px 0 0;">
            Showing the latest 200 claims.
        </p>
    </div>

    <!-- Claim history -->

    <?php if ($historyClaimId > 0): ?>
    <div class="panel">
        <div class="panel-header">
            <h2>History for Claim #<?= $historyClaimId ?></h2>
            <a href="claims.php" class="btn btn-grey btn-small">✕ Close History</a>
        </div>

        <?php if (!$history): ?>
            <div class="empty">No history records found for this claim.</div>
        <?php else: ?>

            <?php foreach ($history as $event): ?>
                <div class="history-box">
                    <strong><?= claimsH(ucfirst($event['action'])) ?></strong>

                    <div class="muted">
                        By <?= claimsH($event['action_by_name'] ?: 'Unknown user') ?>
                        &bull;
                        <?= claimsH($event['created_at']) ?>
                    </div>

                    <div class="history-note">
                        <?= claimsH($event['notes']) ?>
                    </div>
                </div>
            <?php endforeach; ?>

        <?php endif; ?>

        <div style="margin-top: 16px;">
            <a href="claims.php" class="btn btn-grey">Close History</a>
        </div>
    </div>
    <?php endif; ?>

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

(function initClaimLookup() {
    const lookupInput = document.getElementById('lookup_query');
    const selectEl = document.getElementById('transaction_id');
    const matchBox = document.getElementById('lookupMatchBox');
    const formEl = document.getElementById('createClaimForm');

    if (!lookupInput || !selectEl || !matchBox || !formEl) {
        return;
    }

    function normalizePhone(raw) {
        const digits = (raw || '').replace(/[^\d]/g, '');
        if (!digits || digits.length < 7) {
            return [];
        }
        const set = new Set([digits]);
        const m254 = digits.match(/^254([17]\d{8})$/);
        const m0 = digits.match(/^0([17]\d{8})$/);
        const mShort = digits.match(/^([17]\d{8})$/);

        if (m254) {
            set.add('0' + m254[1]);
            set.add(m254[1]);
        } else if (m0) {
            set.add('254' + m0[1]);
            set.add(m0[1]);
        } else if (mShort) {
            set.add('0' + mShort[1]);
            set.add('254' + mShort[1]);
        }
        return Array.from(set);
    }

    const optionsData = Array.from(selectEl.options)
        .filter(opt => opt.value !== '')
        .map(opt => ({
            value: opt.value,
            code: (opt.dataset.code || '').trim().toUpperCase(),
            phoneVariants: normalizePhone(opt.dataset.phone || ''),
            sender: opt.dataset.sender || 'Unknown',
            amount: opt.dataset.amount || '0.00'
        }));

    function hideMatch() {
        matchBox.textContent = '';
        matchBox.classList.remove('visible', 'warn');
    }

    function evaluateLookup() {
        const raw = lookupInput.value.trim();
        if (!raw) {
            hideMatch();
            return;
        }

        const codeUpper = raw.toUpperCase();
        const inputPhones = normalizePhone(raw);

        const matches = optionsData.filter(item => {
            if (item.code && item.code === codeUpper) {
                return true;
            }
            return item.phoneVariants.some(v => inputPhones.includes(v));
        });

        if (matches.length === 1) {
            selectEl.value = matches[0].value;
            matchBox.classList.remove('warn');
            matchBox.classList.add('visible');
            matchBox.textContent =
                'Matched unclaimed payment: ' +
                (matches[0].code || 'TXN #' + matches[0].value) +
                ' · KSh ' + Number(matches[0].amount).toLocaleString(undefined, { minimumFractionDigits: 2 }) +
                ' · ' + matches[0].sender;
        } else if (matches.length > 1) {
            matchBox.classList.add('visible', 'warn');
            matchBox.textContent =
                matches.length + ' unclaimed payments match "' + raw + '". Select the exact one from the dropdown.';
        } else {
            matchBox.classList.add('visible', 'warn');
            matchBox.textContent =
                'No unclaimed payment in the list matches "' + raw + '". Submitting will still check all records.';
        }
    }

    lookupInput.addEventListener('input', evaluateLookup);

    selectEl.addEventListener('change', function () {
        if (selectEl.value !== '') {
            const chosen = optionsData.find(item => item.value === selectEl.value);
            if (chosen && lookupInput.value.trim() !== '') {
                const rawUpper = lookupInput.value.trim().toUpperCase();
                const rawPhones = normalizePhone(lookupInput.value.trim());
                const matchesInput = (chosen.code === rawUpper) || chosen.phoneVariants.some(v => rawPhones.includes(v));
                if (!matchesInput) {
                    lookupInput.value = '';
                    hideMatch();
                }
            }
        }
    });

    formEl.addEventListener('submit', function (e) {
        if (!lookupInput.value.trim() && !selectEl.value) {
            e.preventDefault();
            matchBox.classList.add('visible', 'warn');
            matchBox.textContent = 'Enter a transaction code or phone number, or select an unclaimed payment.';
            lookupInput.focus();
        }
    });
})();
</script>

</body>
</html>