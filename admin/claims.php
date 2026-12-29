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

function claimsH($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function claimsCan(string $permission): bool
{
    return hasPermission($permission);
}

function claimsRedirect(string $query = ''): void
{
    header('Location: claims.php' . ($query !== '' ? '?' . $query : ''));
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

/**
 * Mask transaction codes so full codes are hidden in the UI.
 */
function claimsMaskCode(?string $code, int $fallbackId = 0): string
{
    $clean = strtoupper(trim((string)$code));
    if ($clean === '') {
        return 'TXN-#' . $fallbackId;
    }
    if (mb_strlen($clean) <= 3) {
        return '•••' . $clean;
    }
    $tail = mb_substr($clean, -3);
    return '••••' . $tail;
}

/**
 * Ensure customer prompt table exists so prompting works out-of-the-box.
 */
function claimsEnsurePromptTable(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS claim_prompts (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            customer_phone VARCHAR(32) NOT NULL,
            expected_amount DECIMAL(12,2) NULL,
            prompt_notes VARCHAR(255) NULL,
            prompted_by INT UNSIGNED NOT NULL,
            status ENUM('waiting', 'matched', 'cancelled') NOT NULL DEFAULT 'waiting',
            matched_transaction_id INT UNSIGNED NULL,
            matched_claim_id INT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            matched_at DATETIME NULL,
            INDEX idx_prompt_status (status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/**
 * Auto-claim unclaimed transactions that match an active customer prompt.
 * Returns count of auto-claimed transactions.
 */
function claimsProcessAutoPrompts(PDO $pdo): int
{
    claimsEnsurePromptTable($pdo);

    $autoClaimedCount = 0;

    $promptsStmt = $pdo->query("
        SELECT id, customer_phone, expected_amount, prompt_notes, prompted_by, created_at
        FROM claim_prompts
        WHERE status = 'waiting'
        ORDER BY created_at ASC, id ASC
        LIMIT 100
    ");
    $waitingPrompts = $promptsStmt->fetchAll();

    foreach ($waitingPrompts as $prompt) {
        $variants = claimsPhoneVariants((string)$prompt['customer_phone']);
        if (!$variants) {
            continue;
        }

        $placeholders = implode(',', array_fill(0, count($variants), '?'));
        $sql = "
            SELECT id, transaction_code, sender_phone, amount, transaction_at, handling_status
            FROM mpesa_transactions
            WHERE handling_status = 'unclaimed'
              AND REPLACE(REPLACE(REPLACE(TRIM(sender_phone), '+', ''), ' ', ''), '-', '') IN ($placeholders)
        ";
        $params = $variants;

        if ($prompt['expected_amount'] !== null && (float)$prompt['expected_amount'] > 0) {
            $sql .= " AND ABS(amount - ?) <= 0.01";
            $params[] = (float)$prompt['expected_amount'];
        }

        $sql .= " ORDER BY transaction_at DESC, id DESC LIMIT 1";

        $txStmt = $pdo->prepare($sql);
        $txStmt->execute($params);
        $tx = $txStmt->fetch();

        if (!$tx) {
            continue;
        }

        $pdo->beginTransaction();
        try {
            $lockStmt = $pdo->prepare("
                SELECT id, transaction_code, amount, handling_status
                FROM mpesa_transactions
                WHERE id = ? AND handling_status = 'unclaimed'
                FOR UPDATE
            ");
            $lockStmt->execute([(int)$tx['id']]);
            $lockedTx = $lockStmt->fetch();

            if (!$lockedTx) {
                $pdo->rollBack();
                continue;
            }

            $promptedBy = (int)$prompt['prompted_by'];
            $autoNote = 'Auto-claimed from customer prompt #' . (int)$prompt['id']
                . ($prompt['prompt_notes'] ? ' (' . $prompt['prompt_notes'] . ')' : '');

            $insClaim = $pdo->prepare("
                INSERT INTO claims (
                    transaction_id,
                    claimed_by,
                    claim_notes,
                    status,
                    claimed_at
                ) VALUES (?, ?, ?, 'pending', NOW())
            ");
            $insClaim->execute([(int)$lockedTx['id'], $promptedBy, $autoNote]);
            $newClaimId = (int)$pdo->lastInsertId();

            $updTx = $pdo->prepare("
                UPDATE mpesa_transactions
                SET handling_status = 'claimed'
                WHERE id = ? AND handling_status = 'unclaimed'
            ");
            $updTx->execute([(int)$lockedTx['id']]);

            if ($updTx->rowCount() !== 1) {
                $pdo->rollBack();
                continue;
            }

            $insHist = $pdo->prepare("
                INSERT INTO claim_history (
                    claim_id, action, action_by, notes, created_at
                ) VALUES (?, 'created', ?, ?, NOW())
            ");
            $insHist->execute([$newClaimId, $promptedBy, $autoNote]);

            $updPrompt = $pdo->prepare("
                UPDATE claim_prompts
                SET status = 'matched',
                    matched_transaction_id = ?,
                    matched_claim_id = ?,
                    matched_at = NOW()
                WHERE id = ? AND status = 'waiting'
            ");
            $updPrompt->execute([(int)$lockedTx['id'], $newClaimId, (int)$prompt['id']]);

            $pdo->commit();
            $autoClaimedCount++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('GTS-Pesa auto-prompt error: ' . $e->getMessage());
        }
    }

    return $autoClaimedCount;
}

/*
|--------------------------------------------------------------------------
| Run automatic prompt matching before rendering / handling actions
|--------------------------------------------------------------------------
*/
$autoClaimedNow = 0;
try {
    $autoClaimedNow = claimsProcessAutoPrompts($pdo);
} catch (Throwable $e) {
    error_log('GTS-Pesa prompt init error: ' . $e->getMessage());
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
        $lastThreeDigits = strtoupper(trim($_POST['last_three_digits'] ?? ''));
        $customerPhone = trim($_POST['customer_phone'] ?? '');
        $expectedAmountRaw = trim($_POST['expected_amount'] ?? '');
        $promptId = (int)($_POST['prompt_id'] ?? 0);
        $notes = trim($_POST['notes'] ?? '');

        /*
        |--------------------------------------------------------------------------
        | Verify & claim selected SMS/transaction using last 3 digits of code
        |--------------------------------------------------------------------------
        */
        if ($action === 'create') {
            if (!claimsCan('claims.create')) {
                throw new Exception('You do not have permission to create claims.');
            }

            if ($transactionId <= 0) {
                throw new Exception('Please select a date/time-filtered SMS payment first.');
            }

            if (!preg_match('/^[A-Z0-9]{3}$/', $lastThreeDigits)) {
                throw new Exception('Please enter the exact last 3 characters/digits of the SMS transaction code.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT id, transaction_code, sender_phone, amount, handling_status
                FROM mpesa_transactions
                WHERE id = ?
                FOR UPDATE
            ");
            $stmt->execute([$transactionId]);
            $transaction = $stmt->fetch();

            if (!$transaction) {
                throw new Exception('Selected SMS payment was not found.');
            }

            if ($transaction['handling_status'] !== 'unclaimed') {
                throw new Exception('This payment has already been claimed or processed.');
            }

            $fullCode = strtoupper(trim((string)($transaction['transaction_code'] ?? '')));
            $actualTail = $fullCode !== '' ? mb_substr($fullCode, -3) : '';

            if ($actualTail === '' || !hash_equals($actualTail, $lastThreeDigits)) {
                throw new Exception('Last 3 digits did not match the selected SMS payment. Check the SMS and try again.');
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
                $notes ?: ('Verified via last 3 code chars: •••' . $lastThreeDigits)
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
                throw new Exception('This payment was claimed by someone else while submitting.');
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
                $notes ?: ('Claimed after verifying last 3 code chars (•••' . $lastThreeDigits . ').')
            ]);

            $pdo->commit();

            $_SESSION['claims_flash_success'] = 'Verified & claimed payment (' . claimsMaskCode($fullCode, $transactionId) . '). Pending approval.';
            claimsRedirect();
        }

        /*
        |--------------------------------------------------------------------------
        | Prompt a customer (auto-claims when matching SMS arrives)
        |--------------------------------------------------------------------------
        */
        elseif ($action === 'prompt_customer') {
            if (!claimsCan('claims.create')) {
                throw new Exception('You do not have permission to prompt customers.');
            }

            $variants = claimsPhoneVariants($customerPhone);
            if (!$variants) {
                throw new Exception('Enter a valid customer phone number (e.g. 0712345678 or 254712345678).');
            }

            $expectedAmount = null;
            if ($expectedAmountRaw !== '') {
                if (!is_numeric($expectedAmountRaw) || (float)$expectedAmountRaw <= 0) {
                    throw new Exception('Expected amount must be a positive number.');
                }
                $expectedAmount = round((float)$expectedAmountRaw, 2);
            }

            claimsEnsurePromptTable($pdo);
            $pdo->beginTransaction();

            $insPrompt = $pdo->prepare("
                INSERT INTO claim_prompts (
                    customer_phone,
                    expected_amount,
                    prompt_notes,
                    prompted_by,
                    status,
                    created_at
                ) VALUES (?, ?, ?, ?, 'waiting', NOW())
            ");
            $insPrompt->execute([
                $customerPhone,
                $expectedAmount,
                $notes ?: null,
                $currentUserId
            ]);
            $newPromptId = (int)$pdo->lastInsertId();

            $pdo->commit();

            $matchedCount = claimsProcessAutoPrompts($pdo);

            if ($matchedCount > 0) {
                $_SESSION['claims_flash_success'] = 'Customer prompted (' . $customerPhone . ') and matching SMS was automatically claimed for you!';
            } else {
                $_SESSION['claims_flash_success'] = 'Prompt #' . $newPromptId . ' active for ' . $customerPhone . '. It will auto-claim as soon as their SMS arrives.';
            }

            claimsRedirect();
        }

        /*
        |--------------------------------------------------------------------------
        | Sync / check waiting prompts against incoming SMS transactions
        |--------------------------------------------------------------------------
        */
        elseif ($action === 'sync_prompts') {
            $matchedCount = claimsProcessAutoPrompts($pdo);
            if ($matchedCount > 0) {
                $_SESSION['claims_flash_success'] = $matchedCount . ' prompted SMS payment(s) matched and auto-claimed for you.';
            } else {
                $_SESSION['claims_flash_success'] = 'Checked waiting prompts — no new matching SMS yet.';
            }
            claimsRedirect();
        }

        /*
        |--------------------------------------------------------------------------
        | Cancel a waiting customer prompt
        |--------------------------------------------------------------------------
        */
        elseif ($action === 'cancel_prompt') {
            claimsEnsurePromptTable($pdo);
            if ($promptId <= 0) {
                throw new Exception('Invalid prompt selected.');
            }

            $stmt = $pdo->prepare("
                UPDATE claim_prompts
                SET status = 'cancelled'
                WHERE id = ?
                  AND prompted_by = ?
                  AND status = 'waiting'
            ");
            $stmt->execute([$promptId, $currentUserId]);

            $_SESSION['claims_flash_success'] = 'Customer prompt cancelled.';
            claimsRedirect();
        }

        /*
        |--------------------------------------------------------------------------
        | Approve a claim (only user's own claim)
        |--------------------------------------------------------------------------
        */
        elseif ($action === 'approve') {
            if (!claimsCan('claims.approve')) {
                throw new Exception('You do not have permission to approve claims.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT id, transaction_id, claimed_by, status
                FROM claims
                WHERE id = ? AND claimed_by = ?
                FOR UPDATE
            ");
            $stmt->execute([$claimId, $currentUserId]);
            $claim = $stmt->fetch();

            if (!$claim || $claim['status'] !== 'pending') {
                throw new Exception('This claim is not awaiting approval or does not belong to you.');
            }

            $stmt = $pdo->prepare("
                UPDATE claims
                SET status = 'approved',
                    reviewed_by = ?,
                    review_notes = ?,
                    reviewed_at = NOW()
                WHERE id = ? AND claimed_by = ?
            ");
            $stmt->execute([
                $currentUserId,
                $notes ?: null,
                $claimId,
                $currentUserId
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

            $pdo->commit();
            $_SESSION['claims_flash_success'] = 'Claim approved successfully.';
            claimsRedirect();
        }

        /*
        |--------------------------------------------------------------------------
        | Reject a claim (only user's own claim)
        |--------------------------------------------------------------------------
        */
        elseif ($action === 'reject') {
            if (!claimsCan('claims.reject')) {
                throw new Exception('You do not have permission to reject claims.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT id, transaction_id, claimed_by, status
                FROM claims
                WHERE id = ? AND claimed_by = ?
                FOR UPDATE
            ");
            $stmt->execute([$claimId, $currentUserId]);
            $claim = $stmt->fetch();

            if (!$claim || $claim['status'] !== 'pending') {
                throw new Exception('This claim is not awaiting approval or does not belong to you.');
            }

            $stmt = $pdo->prepare("
                UPDATE claims
                SET status = 'rejected',
                    reviewed_by = ?,
                    review_notes = ?,
                    reviewed_at = NOW()
                WHERE id = ? AND claimed_by = ?
            ");
            $stmt->execute([
                $currentUserId,
                $notes ?: null,
                $claimId,
                $currentUserId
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

            $pdo->commit();
            $_SESSION['claims_flash_success'] = 'Claim rejected. The payment is available again.';
            claimsRedirect();
        }

        /*
        |--------------------------------------------------------------------------
        | Release a claim (only user's own claim)
        |--------------------------------------------------------------------------
        */
        elseif ($action === 'release') {
            if (!claimsCan('claims.release')) {
                throw new Exception('You do not have permission to release claims.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT id, transaction_id, claimed_by, status
                FROM claims
                WHERE id = ? AND claimed_by = ?
                FOR UPDATE
            ");
            $stmt->execute([$claimId, $currentUserId]);
            $claim = $stmt->fetch();

            if (!$claim || !in_array($claim['status'], ['pending', 'approved'], true)) {
                throw new Exception('This claim cannot be released.');
            }

            $stmt = $pdo->prepare("
                UPDATE claims
                SET status = 'released',
                    released_at = NOW()
                WHERE id = ? AND claimed_by = ?
            ");
            $stmt->execute([$claimId, $currentUserId]);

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

            $pdo->commit();
            $_SESSION['claims_flash_success'] = 'Claim released. The payment can now be claimed again.';
            claimsRedirect();
        } else {
            throw new Exception('Invalid action.');
        }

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

if ($autoClaimedNow > 0 && $success === '') {
    $success = $autoClaimedNow . ' prompted customer SMS payment(s) were automatically claimed for you.';
}

/*
|--------------------------------------------------------------------------
| Current user's claim statistics
|--------------------------------------------------------------------------
*/

$stats = [
    'unclaimed' => 0,
    'pending' => 0,
    'approved' => 0,
    'rejected' => 0,
    'released' => 0
];

$stats['unclaimed'] = (int)$pdo->query("
    SELECT COUNT(*)
    FROM mpesa_transactions
    WHERE handling_status = 'unclaimed'
")->fetchColumn();

$userStatsStmt = $pdo->prepare("
    SELECT status, COUNT(*) AS total
    FROM claims
    WHERE claimed_by = ?
    GROUP BY status
");
$userStatsStmt->execute([$currentUserId]);

foreach ($userStatsStmt->fetchAll() as $row) {
    if (isset($stats[$row['status']])) {
        $stats[$row['status']] = (int)$row['total'];
    }
}

/*
|--------------------------------------------------------------------------
| Search, status, and date-range filters (scoped to current user's claims)
|--------------------------------------------------------------------------
*/

$search = trim($_GET['search'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');
$fromDate = trim($_GET['from_date'] ?? '');
$toDate = trim($_GET['to_date'] ?? '');

$allowedStatuses = ['pending', 'approved', 'rejected', 'released'];

if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

$fromDateValid = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate) ? $fromDate : '';
$toDateValid = preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate) ? $toDate : '';

$where = ["c.claimed_by = ?"];
$params = [$currentUserId];

if ($search !== '') {
    $where[] = "(
        mt.transaction_code LIKE ?
        OR mt.sender_name LIKE ?
        OR mt.sender_phone LIKE ?
        OR c.claim_notes LIKE ?
    )";

    $term = '%' . $search . '%';
    $params = array_merge($params, [$term, $term, $term, $term]);
}

if ($statusFilter !== '') {
    $where[] = "c.status = ?";
    $params[] = $statusFilter;
}

if ($fromDateValid !== '') {
    $where[] = "c.claimed_at >= ?";
    $params[] = $fromDateValid . ' 00:00:00';
}

if ($toDateValid !== '') {
    $where[] = "c.claimed_at <= ?";
    $params[] = $toDateValid . ' 23:59:59';
}

$whereSql = 'WHERE ' . implode(' AND ', $where);

/*
|--------------------------------------------------------------------------
| Total claimed by user within the active filter range
|--------------------------------------------------------------------------
*/

$rangeStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total_count,
        COALESCE(SUM(mt.amount), 0) AS total_amount
    FROM claims c
    INNER JOIN mpesa_transactions mt
        ON mt.id = c.transaction_id
    $whereSql
");
$rangeStmt->execute($params);
$rangeSummary = $rangeStmt->fetch() ?: ['total_count' => 0, 'total_amount' => 0];
$filteredClaimCount = (int)($rangeSummary['total_count'] ?? 0);
$filteredClaimAmount = (float)($rangeSummary['total_amount'] ?? 0);

/*
|--------------------------------------------------------------------------
| Load current user's claims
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
| Load unclaimed SMS transactions (with date/time for filtering, code hidden)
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
    ORDER BY mt.transaction_at DESC, mt.id DESC
    LIMIT 150
");

$unclaimedTransactions = $unclaimedStmt->fetchAll();

/*
|--------------------------------------------------------------------------
| Load active & recent prompts created by current user
|--------------------------------------------------------------------------
*/

$activePrompts = [];
try {
    claimsEnsurePromptTable($pdo);
    $pStmt = $pdo->prepare("
        SELECT
            cp.id,
            cp.customer_phone,
            cp.expected_amount,
            cp.prompt_notes,
            cp.status,
            cp.created_at,
            cp.matched_at,
            u.full_name AS prompted_by_name
        FROM claim_prompts cp
        LEFT JOIN users u ON u.id = cp.prompted_by
        WHERE cp.prompted_by = ?
          AND cp.status IN ('waiting', 'matched')
        ORDER BY FIELD(cp.status, 'waiting', 'matched'), cp.created_at DESC
        LIMIT 20
    ");
    $pStmt->execute([$currentUserId]);
    $activePrompts = $pStmt->fetchAll();
} catch (Throwable $e) {
    error_log('GTS-Pesa prompts load error: ' . $e->getMessage());
}

/*
|--------------------------------------------------------------------------
| Claim history for modal pop-up (only for current user's claim)
|--------------------------------------------------------------------------
*/

$history = [];
$historyClaimId = 0;

if (isset($_GET['history']) && (int)$_GET['history'] > 0) {
    $requestedHistoryId = (int)$_GET['history'];
    $verifyOwnStmt = $pdo->prepare("
        SELECT id FROM claims WHERE id = ? AND claimed_by = ? LIMIT 1
    ");
    $verifyOwnStmt->execute([$requestedHistoryId, $currentUserId]);
    if ($verifyOwnStmt->fetchColumn()) {
        $historyClaimId = $requestedHistoryId;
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
        $historyStmt->execute([$historyClaimId]);
        $history = $historyStmt->fetchAll();
    }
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
    <title>My Payment Claims | GTS-Pesa</title>

    <!-- Modern Typography -->
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Cdefs%3E%3ClinearGradient id='g' x1='0%25' y1='0%25' x2='100%25' y2='100%25'%3E%3Cstop offset='0%25' stop-color='%2322d3ee'/%3E%3Cstop offset='100%25' stop-color='%2310b981'/%3E%3C/linearGradient%3E%3C/defs%3E%3Crect x='2' y='2' width='60' height='60' rx='16' fill='%2307151b' stroke='url(%23g)' stroke-width='3'/%3E%3Ccircle cx='49' cy='15' r='4.5' fill='%2310b981'/%3E%3Cpath d='M32 18c-8.3 0-15 6.5-15 14.5S23.7 47 32 47c7.4 0 13.6-5.2 14.8-12.2H32v-5.6h20.5v2.8C52.5 43.3 43.4 52.5 32 52.5S11.5 43.3 11.5 32 20.7 11.5 32 11.5c5.8 0 11 2.4 14.7 6.2l-4.2 4C39.8 19.4 36.1 18 32 18z' fill='url(%23g)'/%3E%3C/svg%3E">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        :root {
            --primary: #0f2942;
            --primary-hover: #1a3d5f;
            --accent: #0284c7;
            --accent-light: #e0f2fe;
            --sidebar-bg: #0b192c;
            --sidebar-hover: rgba(255, 255, 255, 0.07);
            --background: #cae4ff;
            --surface: #d99a9a00;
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
            background: #ffe29d4f;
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

        /* Filter Range Summary Banner */
        .range-summary-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 14px;
            flex-wrap: wrap;
            padding: 14px 16px;
            margin-bottom: 16px;
            border-radius: 12px;
            background: #ffd600;
            border: 1px solid var(--border);
        }

        .range-summary-stats {
            display: flex;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
        }

        .range-metric-label {
            display: block;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: var(--text-muted);
        }

        .range-metric-value {
            font-family: 'JetBrains Mono', monospace;
            font-size: 16px;
            font-weight: 700;
            color: var(--primary);
            font-variant-numeric: tabular-nums;
        }

        /* Two-column action layout on desktop */
        .two-col-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
            margin-bottom: 22px;
        }

        .two-col-grid > .panel {
            margin-bottom: 0;
            display: flex;
            flex-direction: column;
        }

        .date-filter-row {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 10px;
            margin-bottom: 12px;
        }

        .verify-row {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 160px;
            gap: 12px;
            margin-top: 12px;
            align-items: end;
        }

        .prompt-form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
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
            gap: 12px;
            flex-wrap: wrap;
            margin-top: 16px;
        }

        .verify-feedback {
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

        .verify-feedback.visible {
            display: block;
        }

        .verify-feedback.ok {
            background: var(--green-bg);
            border-color: #6ee7b7;
            color: var(--green-text);
        }

        .verify-feedback.warn {
            background: var(--orange-bg);
            border-color: #fcd34d;
            color: var(--orange-text);
        }

        .filter-form {
            display: grid;
            grid-template-columns: minmax(180px, 1.8fr) minmax(145px, 1fr) minmax(145px, 1fr) minmax(145px, 1fr) auto auto;
            gap: 10px;
            margin-bottom: 16px;
            align-items: end;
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

        .code-last3-input {
            font-family: 'JetBrains Mono', monospace;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: 4px;
            text-transform: uppercase;
            text-align: center;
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

        /* Prompt Queue List */
        .prompt-list {
            margin-top: 16px;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .prompt-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            padding: 10px 12px;
            background: #f8fafc;
            border: 1px solid var(--border);
            border-radius: 10px;
            font-size: 12.5px;
        }

        .prompt-item-main {
            min-width: 0;
            overflow-wrap: anywhere;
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
            background: ##c5c5c5;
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
            font-family: 'JetBrains Mono', monospace;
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

        /* Front Pop-Up History Modal */
        .history-modal-backdrop {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.62);
            backdrop-filter: blur(4px);
            z-index: 60;
            align-items: center;
            justify-content: center;
            padding: 18px;
        }

        .history-modal-backdrop.open {
            display: flex;
        }

        .history-modal {
            width: 100%;
            max-width: 620px;
            max-height: 85vh;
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
                transform: translateY(10px) scale(0.98);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        .history-modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 18px 22px;
            border-bottom: 1px solid var(--border);
            background: #f8fafc;
        }

        .history-modal-header h2 {
            margin: 0;
            font-size: 17px;
            font-weight: 800;
            color: var(--text-main);
        }

        .history-modal-body {
            padding: 18px 22px;
            overflow-y: auto;
        }

        .history-modal-footer {
            padding: 14px 22px;
            border-top: 1px solid var(--border);
            background: #f8fafc;
            display: flex;
            justify-content: flex-end;
        }

        .history-box {
            border-left: 3px solid var(--accent);
            padding: 13px 15px;
            margin: 10px 0;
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
            padding: 28px 18px;
            text-align: center;
            color: var(--text-muted);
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
        @media (max-width: 1150px) {
            .stats {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }

            .filter-form {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }

        @media (max-width: 980px) {
            .two-col-grid {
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
                background: #c5c5c5;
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

            .date-filter-row,
            .verify-row,
            .prompt-form-grid,
            .filter-form {
                grid-template-columns: 1fr;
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

<body class="<?= $historyClaimId > 0 ? 'modal-open' : '' ?>">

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
            <a href="claims.php" class="active">▤ Claims</a>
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
            <span class="topbar-title-text">My Claims</span>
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
            <h1>My Payment Claims</h1>
            <p>Viewing claims made by <strong><?= claimsH($firstName) ?></strong>. Full transaction codes are hidden.</p>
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
        <div class="range-summary-bar">
            <div class="range-summary-stats">
                <div>
                    <span class="range-metric-label">My Claimed Total (Filter Range)</span>
                    <span class="range-metric-value">KSh <?= number_format($filteredClaimAmount, 2) ?></span>
                </div>
                <div>
                    <span class="range-metric-label">Claims in Range</span>
                    <span class="range-metric-value"><?= number_format($filteredClaimCount) ?></span>
                </div>
            </div>
            <div class="muted">
                <?php
                $rangeParts = [];
                if ($fromDateValid !== '' || $toDateValid !== '') {
                    $rangeParts[] = 'Date: ' . ($fromDateValid ?: 'Start') . ' → ' . ($toDateValid ?: 'Now');
                } else {
                    $rangeParts[] = 'All Dates';
                }
                if ($statusFilter !== '') {
                    $rangeParts[] = 'Status: ' . ucfirst($statusFilter);
                }
                if ($search !== '') {
                    $rangeParts[] = 'Query: "' . $search . '"';
                }
                echo claimsH(implode(' · ', $rangeParts));
                ?>
            </div>
        </div>
    <!-- Statistics -->

    <div class="stats">
        <div class="stat">
            <span>Available Payments</span>
            <strong style="color:var(--accent)"><?= number_format($stats['unclaimed']) ?></strong>
        </div>

        <div class="stat">
            <span>My Pending Claims</span>
            <strong style="color:var(--orange-text)"><?= number_format($stats['pending']) ?></strong>
        </div>

        <div class="stat">
            <span>My Approved Claims</span>
            <strong style="color:var(--green-text)"><?= number_format($stats['approved']) ?></strong>
        </div>

        <div class="stat">
            <span>My Rejected Claims</span>
            <strong style="color:var(--red-text)"><?= number_format($stats['rejected']) ?></strong>
        </div>

        <div class="stat">
            <span>My Released Claims</span>
            <strong><?= number_format($stats['released']) ?></strong>
        </div>
    </div>

    <?php if (claimsCan('claims.create')): ?>
    <div class="two-col-grid">

        <!-- Verify SMS by Date/Time + Last 3 Characters -->
        <div class="panel">
            <div class="panel-header">
                <h2>Verify &amp; Claim by SMS Date/Time</h2>
                <span class="panel-badge">Code Hidden · Last 3 Chars</span>
            </div>

            <?php if (!$unclaimedTransactions): ?>
                <div class="empty">
                    There are currently no unclaimed SMS payments to verify.
                </div>
            <?php else: ?>
                <form method="POST" id="verifyClaimForm">
                    <input type="hidden" name="csrf_token" value="<?= claimsH($csrfToken) ?>">
                    <input type="hidden" name="action" value="create">

                    <label class="field-label">1. Filter Unclaimed SMS by Date &amp; Time</label>
                    <div class="date-filter-row">
                        <div>
                            <label class="muted" for="filter_from_dt">From Date/Time</label>
                            <input type="datetime-local" id="filter_from_dt">
                        </div>
                        <div>
                            <label class="muted" for="filter_to_dt">To Date/Time</label>
                            <input type="datetime-local" id="filter_to_dt">
                        </div>
                        <div>
                            <label class="muted" for="filter_sender">Sender / Phone</label>
                            <input type="text" id="filter_sender" placeholder="Name or 07...">
                        </div>
                    </div>

                    <div style="margin-top: 10px;">
                        <label class="field-label" for="transaction_id">2. Select Matching SMS Payment</label>
                        <select name="transaction_id" id="transaction_id" required>
                            <option value="">Select a date/time-filtered SMS payment</option>

                            <?php foreach ($unclaimedTransactions as $transaction): ?>
                                <?php
                                $rawCode = strtoupper(trim((string)($transaction['transaction_code'] ?? '')));
                                $last3 = $rawCode !== '' ? mb_substr($rawCode, -3) : '';
                                $txAtRaw = (string)($transaction['transaction_at'] ?? '');
                                $txIsoLocal = $txAtRaw !== '' ? date('Y-m-d\TH:i', strtotime($txAtRaw)) : '';
                                $txFormatted = $txAtRaw !== '' ? date('d M Y, H:i', strtotime($txAtRaw)) : 'Time N/A';
                                ?>
                                <option
                                    value="<?= (int)$transaction['id'] ?>"
                                    data-dt="<?= claimsH($txIsoLocal) ?>"
                                    data-dt-label="<?= claimsH($txFormatted) ?>"
                                    data-sender="<?= claimsH($transaction['sender_name'] ?? 'Unknown') ?>"
                                    data-phone="<?= claimsH($transaction['sender_phone'] ?? '') ?>"
                                    data-amount="<?= number_format((float)$transaction['amount'], 2, '.', '') ?>"
                                    data-last3="<?= claimsH($last3) ?>"
                                >
                                    <?= claimsH($txFormatted) ?> | KSh <?= number_format((float)$transaction['amount'], 2) ?> | <?= claimsH($transaction['sender_name'] ?: 'Unknown') ?><?= $transaction['sender_phone'] ? ' (' . claimsH($transaction['sender_phone']) . ')' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="verify-row">
                        <div>
                            <label class="field-label" for="claim_notes">Notes (Optional)</label>
                            <input
                                type="text"
                                name="notes"
                                id="claim_notes"
                                placeholder="Order or customer reference"
                            >
                        </div>

                        <div>
                            <label class="field-label" for="last_three_digits">3. Last 3 Chars</label>
                            <input
                                type="text"
                                name="last_three_digits"
                                id="last_three_digits"
                                class="code-last3-input"
                                maxlength="3"
                                minlength="3"
                                placeholder="XYZ"
                                autocomplete="off"
                                required
                            >
                        </div>
                    </div>

                    <div id="verifyFeedback" class="verify-feedback" role="status" aria-live="polite"></div>

                    <div class="claim-footer-bar">
                        <span class="muted" id="filteredCountText">
                            Showing <?= count($unclaimedTransactions) ?> unclaimed SMS payment(s)
                        </span>

                        <button type="submit" class="btn-green">
                            Verify &amp; Claim
                        </button>
                    </div>
                </form>
            <?php endif; ?>
        </div>

    </div>
    <?php endif; ?>

    <!-- Current user's claims list & filter-range total -->

    <div class="panel">
        <div class="panel-header">
            <h2>My Claims Register</h2>
            <span class="panel-badge">
                Showing <?= count($claims) ?> of <?= number_format($filteredClaimCount) ?> claim(s)
            </span>
        </div>

        <form method="GET" class="filter-form">
            <div>
                <label class="muted" for="claims_search">Search</label>
                <input
                    type="text"
                    id="claims_search"
                    name="search"
                    placeholder="Sender, phone or notes..."
                    value="<?= claimsH($search) ?>"
                >
            </div>

            <div>
                <label class="muted" for="claims_status">Status</label>
                <select id="claims_status" name="status">
                    <option value="">All statuses</option>
                    <?php foreach ($allowedStatuses as $status): ?>
                        <option
                            value="<?= claimsH($status) ?>"
                            <?= $statusFilter === $status ? 'selected' : '' ?>
                        >
                            <?= ucfirst($status) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="muted" for="claims_from_date">From Date</label>
                <input
                    type="date"
                    id="claims_from_date"
                    name="from_date"
                    value="<?= claimsH($fromDateValid) ?>"
                >
            </div>

            <div>
                <label class="muted" for="claims_to_date">To Date</label>
                <input
                    type="date"
                    id="claims_to_date"
                    name="to_date"
                    value="<?= claimsH($toDateValid) ?>"
                >
            </div>

            <button type="submit">Filter</button>
            <a href="claims.php" class="btn btn-grey">Reset</a>
        </form>

        <div class="range-summary-bar">
            <div class="range-summary-stats">
                <div>
                    <span class="range-metric-label">My Claimed Total (Filter Range)</span>
                    <span class="range-metric-value">KSh <?= number_format($filteredClaimAmount, 2) ?></span>
                </div>
                <div>
                    <span class="range-metric-label">Claims in Range</span>
                    <span class="range-metric-value"><?= number_format($filteredClaimCount) ?></span>
                </div>
            </div>
            <div class="muted">
                <?php
                $rangeParts = [];
                if ($fromDateValid !== '' || $toDateValid !== '') {
                    $rangeParts[] = 'Date: ' . ($fromDateValid ?: 'Start') . ' → ' . ($toDateValid ?: 'Now');
                } else {
                    $rangeParts[] = 'All Dates';
                }
                if ($statusFilter !== '') {
                    $rangeParts[] = 'Status: ' . ucfirst($statusFilter);
                }
                if ($search !== '') {
                    $rangeParts[] = 'Query: "' . $search . '"';
                }
                echo claimsH(implode(' · ', $rangeParts));
                ?>
            </div>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Ref / SMS Time</th>
                        <th>Amount</th>
                        <th>Sender</th>
                        <th>Claim Date</th>
                        <th>Status</th>
                        <th>Reviewed By</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody>
                <?php if (!$claims): ?>
                    <tr>
                        <td colspan="7" class="empty">No claims found for your account in this filter range.</td>
                    </tr>
                <?php else: ?>

                    <?php foreach ($claims as $claim): ?>
                        <?php $hasNotes = !empty($claim['claim_notes']) || !empty($claim['review_notes']); ?>
                        <tr class="claim-row <?= $hasNotes ? 'has-notes' : '' ?>">
                            <td data-label="Ref / SMS Time">
                                <div>
                                    <span class="txn-code"><?= claimsH(claimsMaskCode($claim['transaction_code'] ?? '', (int)$claim['transaction_id'])) ?></span>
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
                                <td colspan="7">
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
            Showing your latest 200 claims.
        </p>
    </div>

</main>

<footer class="footer">
    <strong>GTS-Pesa</strong> Payment Management System &bull; Ghannaway Tech Systems
</footer>

</div>
</div>

<!-- Front Pop-Up History Modal -->
<div
    class="history-modal-backdrop <?= $historyClaimId > 0 ? 'open' : '' ?>"
    id="historyModalBackdrop"
    role="dialog"
    aria-modal="true"
    aria-labelledby="historyModalTitle"
    onclick="handleHistoryBackdropClick(event)"
>
    <div class="history-modal" onclick="event.stopPropagation()">
        <div class="history-modal-header">
            <h2 id="historyModalTitle">History for Claim #<?= $historyClaimId > 0 ? $historyClaimId : '' ?></h2>
            <button type="button" class="btn btn-grey btn-small" onclick="closeHistoryModal()" aria-label="Close history modal">✕</button>
        </div>

        <div class="history-modal-body">
            <?php if ($historyClaimId > 0): ?>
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
            <?php endif; ?>
        </div>

        <div class="history-modal-footer">
            <button type="button" class="btn btn-grey" onclick="closeHistoryModal()">Close</button>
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

function closeHistoryModal() {
    const modal = document.getElementById('historyModalBackdrop');
    if (modal) {
        modal.classList.remove('open');
    }
    document.body.classList.remove('modal-open');

    const url = new URL(window.location.href);
    if (url.searchParams.has('history')) {
        url.searchParams.delete('history');
        window.history.replaceState({}, '', url.pathname + (url.searchParams.toString() ? '?' + url.searchParams.toString() : ''));
    }
}

function handleHistoryBackdropClick(event) {
    if (event.target === event.currentTarget) {
        closeHistoryModal();
    }
}

document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
        closeHistoryModal();
        closeSidebar();
    }
});

(function initSmsDateTimeAndLast3Verify() {
    const fromDtInput = document.getElementById('filter_from_dt');
    const toDtInput = document.getElementById('filter_to_dt');
    const senderInput = document.getElementById('filter_sender');
    const selectEl = document.getElementById('transaction_id');
    const last3Input = document.getElementById('last_three_digits');
    const feedbackEl = document.getElementById('verifyFeedback');
    const countTextEl = document.getElementById('filteredCountText');
    const formEl = document.getElementById('verifyClaimForm');

    if (!selectEl || !last3Input || !feedbackEl || !formEl) {
        return;
    }

    const optionEntries = Array.from(selectEl.options)
        .filter(opt => opt.value !== '')
        .map(opt => ({
            option: opt,
            dt: opt.dataset.dt || '',
            dtLabel: opt.dataset.dtLabel || '',
            sender: (opt.dataset.sender || '').toLowerCase(),
            phone: (opt.dataset.phone || '').toLowerCase(),
            amount: opt.dataset.amount || '0.00',
            last3: (opt.dataset.last3 || '').trim().toUpperCase()
        }));

    function applyDateTimeFilter() {
        const fromVal = fromDtInput ? fromDtInput.value : '';
        const toVal = toDtInput ? toDtInput.value : '';
        const senderQuery = senderInput ? senderInput.value.trim().toLowerCase() : '';

        let visibleCount = 0;

        optionEntries.forEach(entry => {
            let show = true;
            if (fromVal && entry.dt && entry.dt < fromVal) {
                show = false;
            }
            if (toVal && entry.dt && entry.dt > toVal) {
                show = false;
            }
            if (senderQuery) {
                const matchSender = entry.sender.includes(senderQuery) || entry.phone.includes(senderQuery);
                if (!matchSender) {
                    show = false;
                }
            }

            entry.option.hidden = !show;
            entry.option.disabled = !show;
            if (show) {
                visibleCount++;
            }
        });

        const currentSelected = optionEntries.find(e => e.option.value === selectEl.value);
        if (currentSelected && currentSelected.option.disabled) {
            selectEl.value = '';
        }

        if (countTextEl) {
            countTextEl.textContent = 'Showing ' + visibleCount + ' of ' + optionEntries.length + ' unclaimed SMS payment(s)';
        }

        evaluateMatch();
    }

    function evaluateMatch() {
        const selected = optionEntries.find(e => e.option.value === selectEl.value && !e.option.disabled);
        const typed3 = last3Input.value.trim().toUpperCase();

        feedbackEl.classList.remove('visible', 'ok', 'warn');
        feedbackEl.textContent = '';

        if (!selected && !typed3) {
            return;
        }

        if (!selected) {
            feedbackEl.classList.add('visible', 'warn');
            feedbackEl.textContent = 'Select a date/time-filtered SMS payment first, then enter its last 3 characters.';
            return;
        }

        if (typed3.length < 3) {
            feedbackEl.classList.add('visible');
            feedbackEl.textContent =
                'Selected SMS (' + selected.dtLabel + ' · KSh ' +
                Number(selected.amount).toLocaleString(undefined, { minimumFractionDigits: 2 }) +
                '). Enter the last 3 characters of the transaction code to verify.';
            return;
        }

        if (selected.last3 && typed3 === selected.last3) {
            feedbackEl.classList.add('visible', 'ok');
            feedbackEl.textContent = '✓ Last 3 characters match this SMS payment. Ready to claim!';
        } else {
            feedbackEl.classList.add('visible', 'warn');
            feedbackEl.textContent = 'Last 3 characters do not match the selected SMS payment.';
        }
    }

    if (fromDtInput) fromDtInput.addEventListener('change', applyDateTimeFilter);
    if (toDtInput) toDtInput.addEventListener('change', applyDateTimeFilter);
    if (senderInput) senderInput.addEventListener('input', applyDateTimeFilter);

    selectEl.addEventListener('change', evaluateMatch);
    last3Input.addEventListener('input', function () {
        last3Input.value = last3Input.value.replace(/[^a-zA-Z0-9]/g, '').toUpperCase().slice(0, 3);
        evaluateMatch();
    });

    formEl.addEventListener('submit', function (e) {
        const selected = optionEntries.find(e => e.option.value === selectEl.value && !e.option.disabled);
        const typed3 = last3Input.value.trim().toUpperCase();

        if (!selected) {
            e.preventDefault();
            feedbackEl.classList.add('visible', 'warn');
            feedbackEl.textContent = 'Please select an SMS payment from the list.';
            selectEl.focus();
            return;
        }

        if (typed3.length !== 3) {
            e.preventDefault();
            feedbackEl.classList.add('visible', 'warn');
            feedbackEl.textContent = 'Please enter all 3 last characters of the transaction code.';
            last3Input.focus();
            return;
        }

        if (selected.last3 && typed3 !== selected.last3) {
            e.preventDefault();
            feedbackEl.classList.add('visible', 'warn');
            feedbackEl.textContent = 'Last 3 characters do not match this SMS payment.';
            last3Input.focus();
        }
    });
})();
</script>

</body>
</html>
