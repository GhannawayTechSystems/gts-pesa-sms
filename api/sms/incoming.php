
<?php

header('Content-Type: application/json; charset=utf-8');

date_default_timezone_set('Africa/Nairobi');

function respond($code, $data)
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

/*
|--------------------------------------------------------------------------
| ACCEPT POST REQUESTS ONLY
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, [
        'status' => 'error',
        'message' => 'POST required'
    ]);
}

$rawInput = file_get_contents('php://input');

if ($rawInput === false || strlen($rawInput) > 65536) {
    respond(413, [
        'status' => 'error',
        'message' => 'Request too large'
    ]);
}

$data = json_decode($rawInput, true);

if (!is_array($data)) {
    respond(400, [
        'status' => 'error',
        'message' => 'Invalid JSON'
    ]);
}

/*
|--------------------------------------------------------------------------
| VALIDATE REQUIRED FIELDS
|--------------------------------------------------------------------------
*/

$required = [
    'device_id',
    'sender',
    'message',
    'received_at',
    'sim_slot',
    'message_hash',
    'nonce',
    'sent_at',
    'signature'
];

foreach ($required as $field) {
    if (!array_key_exists($field, $data) || !is_scalar($data[$field])) {
        respond(400, [
            'status' => 'error',
            'message' => 'Missing or invalid field: ' . $field
        ]);
    }
}

$deviceCode = (string)$data['device_id'];
$sender = (string)$data['sender'];
$message = (string)$data['message'];
$receivedAtRaw = (string)$data['received_at'];
$simSlot = (string)$data['sim_slot'];
$messageHash = strtolower((string)$data['message_hash']);
$nonce = (string)$data['nonce'];
$sentAtRaw = (string)$data['sent_at'];
$signature = strtolower((string)$data['signature']);

if (
    $deviceCode === '' ||
    $nonce === '' ||
    strlen($nonce) > 100 ||
    strlen($signature) !== 64 ||
    !preg_match('/^[a-f0-9]{64}$/', $signature) ||
    !preg_match('/^[a-f0-9]{64}$/', $messageHash)
) {
    respond(400, [
        'status' => 'error',
        'message' => 'Invalid request fields'
    ]);
}

if (strlen($message) > 30000 || strlen($sender) > 100) {
    respond(400, [
        'status' => 'error',
        'message' => 'Message is too long'
    ]);
}

/*
|--------------------------------------------------------------------------
| MAIN PROCESSING
|--------------------------------------------------------------------------
*/

$pdo = null;
$stage = 'loading configuration';

try {

    /*
    |--------------------------------------------------------------------------
    | DATABASE AND PARSER
    |--------------------------------------------------------------------------
    */

    require_once dirname(__DIR__, 2) . '/config/database.php';
    require_once dirname(__DIR__, 2) . '/includes/mpesa_parser.php';

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException('PDO connection variable not found.');
    }

    if (!function_exists('parseMpesaMessage')) {
        throw new RuntimeException('parseMpesaMessage function not found.');
    }

    /*
    |--------------------------------------------------------------------------
    | VERIFY TIMESTAMPS
    |--------------------------------------------------------------------------
    */

    $stage = 'validating timestamps';

    try {
        $receivedDate = new DateTimeImmutable($receivedAtRaw);
        $sentDate = new DateTimeImmutable($sentAtRaw);

        $receivedAt = $receivedDate
            ->setTimezone(new DateTimeZone('Africa/Nairobi'))
            ->format('Y-m-d H:i:s');

        $sentAt = $sentDate
            ->setTimezone(new DateTimeZone('Africa/Nairobi'))
            ->format('Y-m-d H:i:s');

    } catch (Throwable $e) {
        respond(400, [
            'status' => 'error',
            'message' => 'Invalid timestamp'
        ]);
    }

    if (abs(time() - $sentDate->getTimestamp()) > 300) {
        respond(400, [
            'status' => 'error',
            'message' => 'Request timestamp expired'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | VERIFY MESSAGE HASH
    |--------------------------------------------------------------------------
    */

    $stage = 'verifying message hash';

    $calculatedHash = hash(
        'sha256',
        $sender . '|' . $message . '|' . $receivedAtRaw
    );

    if (!hash_equals($calculatedHash, $messageHash)) {
        respond(400, [
            'status' => 'error',
            'message' => 'Message hash mismatch'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | FIND REGISTERED DEVICE
    |--------------------------------------------------------------------------
    */

    $stage = 'finding registered device';

    $stmt = $pdo->prepare("
        SELECT id, device_code, api_secret_encrypted
        FROM devices
        WHERE device_code = ?
          AND is_active = 1
        LIMIT 1
    ");

    $stmt->execute([$deviceCode]);

    $device = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$device || empty($device['api_secret_encrypted'])) {
        respond(401, [
            'status' => 'error',
            'message' => 'Unknown or inactive device'
        ]);
    }

    $deviceId = (int)$device['id'];

    /*
    |--------------------------------------------------------------------------
    | DECRYPT DEVICE SECRET
    |--------------------------------------------------------------------------
    */

    $stage = 'decrypting device secret';

    $keyFile = dirname(__DIR__, 2) . '/config/device_encryption.key';

    if (!file_exists($keyFile)) {
        throw new RuntimeException('Device encryption key file is missing.');
    }

    $encryptionKey = file_get_contents($keyFile);

    if ($encryptionKey === false || strlen($encryptionKey) !== 32) {
        throw new RuntimeException('Invalid device encryption key.');
    }

    $encryptedData = base64_decode(
        $device['api_secret_encrypted'],
        true
    );

    if ($encryptedData === false || strlen($encryptedData) < 29) {
        throw new RuntimeException('Invalid encrypted device secret.');
    }

    $iv = substr($encryptedData, 0, 12);
    $tag = substr($encryptedData, 12, 16);
    $ciphertext = substr($encryptedData, 28);

    $secret = openssl_decrypt(
        $ciphertext,
        'aes-256-gcm',
        $encryptionKey,
        OPENSSL_RAW_DATA,
        $iv,
        $tag
    );

    if ($secret === false || $secret === '') {
        throw new RuntimeException('Could not decrypt device secret.');
    }

    /*
    |--------------------------------------------------------------------------
    | VERIFY FLUTTER HMAC SIGNATURE
    |--------------------------------------------------------------------------
    */

    $stage = 'verifying device signature';

    $stringToSign = implode("\n", [
        $deviceCode,
        $sender,
        $message,
        $receivedAtRaw,
        $simSlot,
        $messageHash,
        $nonce,
        $sentAtRaw
    ]);

    $expectedSignature = hash_hmac(
        'sha256',
        $stringToSign,
        $secret
    );

    if (!hash_equals($expectedSignature, $signature)) {
        respond(401, [
            'status' => 'error',
            'message' => 'Invalid device signature'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | START DATABASE TRANSACTION
    |--------------------------------------------------------------------------
    */

    $stage = 'starting database transaction';

    $pdo->beginTransaction();

    /*
    |--------------------------------------------------------------------------
    | SAVE NONCE
    |--------------------------------------------------------------------------
    */

    $stage = 'saving API nonce';

    try {

        $nonceStmt = $pdo->prepare("
            INSERT INTO api_nonces (
                device_id,
                nonce
            ) VALUES (?, ?)
        ");

        $nonceStmt->execute([
            $deviceId,
            $nonce
        ]);

    } catch (PDOException $e) {

        $sqlState = $e->errorInfo[0] ?? $e->getCode();

        if ((string)$sqlState === '23000') {

            $pdo->rollBack();

            respond(409, [
                'status' => 'duplicate',
                'message' => 'Nonce already used'
            ]);
        }

        throw $e;
    }

    /*
    |--------------------------------------------------------------------------
    | CHECK DUPLICATE SMS
    |--------------------------------------------------------------------------
    */

    $stage = 'checking duplicate SMS';

    $checkStmt = $pdo->prepare("
        SELECT id
        FROM sms_messages
        WHERE device_id = ?
          AND message_hash = ?
        LIMIT 1
    ");

    $checkStmt->execute([
        $deviceId,
        $messageHash
    ]);

    if ($checkStmt->fetch()) {

        $pdo->commit();

        respond(200, [
            'status' => 'duplicate',
            'message' => 'SMS already received'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | SAVE RAW SMS
    |--------------------------------------------------------------------------
    */

    $stage = 'saving SMS message';

    $insertStmt = $pdo->prepare("
        INSERT INTO sms_messages (
            device_id,
            sender,
            message,
            message_hash,
            received_at,
            sim_slot,
            nonce,
            sent_at,
            signature,
            processing_status
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'received')
    ");

    $insertStmt->execute([
        $deviceId,
        $sender,
        $message,
        $messageHash,
        $receivedAt,
        $simSlot,
        $nonce,
        $sentAt,
        $signature
    ]);

    $smsId = (int)$pdo->lastInsertId();

    /*
    |--------------------------------------------------------------------------
    | PARSE M-PESA MESSAGE
    |--------------------------------------------------------------------------
    */

    $stage = 'parsing M-Pesa message';

    $parsed = parseMpesaMessage($message);

    if (!is_array($parsed)) {
        throw new RuntimeException('M-Pesa parser returned an invalid result.');
    }

    $category = $parsed['category'] ?? 'unknown';

    /*
    |--------------------------------------------------------------------------
    | SAVE RECEIVED PAYMENT
    |--------------------------------------------------------------------------
    */

    if (
        $category === 'payment_received' &&
        !empty($parsed['transaction_code']) &&
        isset($parsed['amount']) &&
        (float)$parsed['amount'] > 0 &&
        !empty($parsed['transaction_at'])
    ) {

        $stage = 'checking duplicate M-Pesa transaction';

        $duplicateCheck = $pdo->prepare("
            SELECT id
            FROM mpesa_transactions
            WHERE transaction_code = ?
            LIMIT 1
        ");

        $duplicateCheck->execute([
            $parsed['transaction_code']
        ]);

        if ($duplicateCheck->fetch()) {

            $category = 'duplicate_payment';

        } else {

            $stage = 'saving M-Pesa transaction';

            $paymentStmt = $pdo->prepare("
                INSERT INTO mpesa_transactions (
                    sms_id,
                    transaction_code,
                    transaction_type,
                    amount,
                    sender_name,
                    sender_phone,
                    sender_reference,
                    recipient_name,
                    recipient_phone,
                    account_reference,
                    transaction_at,
                    raw_details,
                    handling_status
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'unclaimed')
            ");

            $paymentStmt->execute([
                $smsId,
                $parsed['transaction_code'],
                'payment_received',
                $parsed['amount'],
                $parsed['sender_name'] ?? null,
                $parsed['sender_phone'] ?? null,
                $parsed['sender_reference'] ?? null,
                $parsed['recipient_name'] ?? null,
                $parsed['recipient_phone'] ?? null,
                $parsed['account_reference'] ?? null,
                $parsed['transaction_at'],
				json_encode([
					'original_sms' => $message,
					'parsed_data' => $parsed
				], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ]);

            $category = 'payment_received';
        }
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE SMS PROCESSING STATUS
    |--------------------------------------------------------------------------
    */

    $stage = 'updating SMS processing status';

    $statusStmt = $pdo->prepare("
        UPDATE sms_messages
        SET processing_status = 'processed',
            message_category = ?,
            processing_error = NULL
        WHERE id = ?
    ");

    $statusStmt->execute([
        $category,
        $smsId
    ]);

    /*
    |--------------------------------------------------------------------------
    | UPDATE DEVICE ACTIVITY
    |--------------------------------------------------------------------------
    */

    $stage = 'updating device activity';

    $updateStmt = $pdo->prepare("
        UPDATE devices
        SET last_seen_at = NOW()
        WHERE id = ?
    ");

    $updateStmt->execute([$deviceId]);

    /*
    |--------------------------------------------------------------------------
    | COMMIT
    |--------------------------------------------------------------------------
    */

    $stage = 'committing database transaction';

    $pdo->commit();

    respond(200, [
        'status' => 'accepted',
        'message' => 'SMS received successfully',
        'sms_id' => $smsId,
        'category' => $category
    ]);

} catch (Throwable $e) {

    /*
    |--------------------------------------------------------------------------
    | ROLLBACK ON FAILURE
    |--------------------------------------------------------------------------
    */

    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    /*
    |--------------------------------------------------------------------------
    | LOG EXACT ERROR
    |--------------------------------------------------------------------------
    */

    error_log(
        'GTS-Pesa ERROR' .
        ' | Stage: ' . $stage .
        ' | Type: ' . get_class($e) .
        ' | Message: ' . $e->getMessage() .
        ' | File: ' . $e->getFile() .
        ' | Line: ' . $e->getLine()
    );

    respond(500, [
        'status' => 'error',
        'message' => 'Could not save SMS',
        'stage' => $stage
    ]);
}