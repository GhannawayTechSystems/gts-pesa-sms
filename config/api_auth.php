
<?php

/**
 * Shared authentication functions for GTS-Pesa API.
 */

function api_respond(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function api_read_json(): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        api_respond(405, ['status' => 'error', 'message' => 'POST required']);
    }

    $raw = file_get_contents('php://input');

    if ($raw === false || strlen($raw) > 65536) {
        api_respond(413, ['status' => 'error', 'message' => 'Invalid request size']);
    }

    $data = json_decode($raw, true);

    if (!is_array($data)) {
        api_respond(400, ['status' => 'error', 'message' => 'Invalid JSON']);
    }

    return $data;
}

function api_decrypt_device_secret(?string $encrypted): string
{
    if (!$encrypted) {
        throw new RuntimeException('Device secret is missing');
    }

    $keyPath = __DIR__ . '/device_encryption.key';

    if (!is_file($keyPath)) {
        throw new RuntimeException('Device encryption key file is missing');
    }

    $key = file_get_contents($keyPath);

    if ($key === false || strlen($key) !== 32) {
        throw new RuntimeException('Device encryption key must be exactly 32 bytes');
    }

    $blob = base64_decode($encrypted, true);

    if ($blob === false || strlen($blob) < 29) {
        throw new RuntimeException('Invalid encrypted device secret');
    }

    // Stored format: 12-byte IV + 16-byte GCM tag + ciphertext.
    $iv = substr($blob, 0, 12);
    $tag = substr($blob, 12, 16);
    $ciphertext = substr($blob, 28);

    $secret = openssl_decrypt(
        $ciphertext,
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        $iv,
        $tag
    );

    if ($secret === false || $secret === '') {
        throw new RuntimeException('Unable to decrypt device secret');
    }

    return $secret;
}

/**
 * Verify device identity, timestamp and HMAC, then consume its nonce.
 * $canonical must exactly match the Flutter app's signing format.
 */
function api_verify_device_request(
    PDO $pdo,
    array $data,
    string $canonical
): array {
    foreach (['device_id', 'nonce', 'sent_at', 'signature'] as $field) {
        if (!isset($data[$field]) || !is_scalar($data[$field]) || trim((string)$data[$field]) === '') {
            api_respond(400, [
                'status' => 'error',
                'message' => "Missing field: {$field}"
            ]);
        }
    }

    $deviceCode = (string)$data['device_id'];
    $nonce = (string)$data['nonce'];
    $sentAt = (string)$data['sent_at'];
    $signature = strtolower((string)$data['signature']);

    if (strlen($nonce) > 100 || strlen($deviceCode) > 100) {
        api_respond(400, ['status' => 'error', 'message' => 'Invalid device or nonce']);
    }

    $timestamp = strtotime($sentAt);

    if ($timestamp === false || abs(time() - $timestamp) > 300) {
        api_respond(401, ['status' => 'error', 'message' => 'Request timestamp expired']);
    }

    $stmt = $pdo->prepare(
        "SELECT id, device_code, api_secret_encrypted
         FROM devices
         WHERE device_code = :code AND is_active = 1
         LIMIT 1"
    );
    $stmt->execute(['code' => $deviceCode]);
    $device = $stmt->fetch();

    if (!$device) {
        api_respond(401, ['status' => 'error', 'message' => 'Unknown or inactive device']);
    }

    try {
        $secret = api_decrypt_device_secret($device['api_secret_encrypted']);
    } catch (Throwable $e) {
        error_log('GTS-Pesa authentication: ' . $e->getMessage());
        api_respond(500, ['status' => 'error', 'message' => 'Device authentication configuration error']);
    }

    $expected = hash_hmac('sha256', $canonical, $secret);

    if (!hash_equals($expected, $signature)) {
        api_respond(401, ['status' => 'error', 'message' => 'Invalid signature']);
    }

    // Consume nonce only after successful signature verification.
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO api_nonces (device_id, nonce)
             VALUES (:device_id, :nonce)"
        );
        $stmt->execute([
            'device_id' => $device['id'],
            'nonce' => $nonce
        ]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            api_respond(409, ['status' => 'duplicate', 'message' => 'Nonce already used']);
        }

        error_log('GTS-Pesa nonce error: ' . $e->getMessage());
        api_respond(500, ['status' => 'error', 'message' => 'Unable to validate request nonce']);
    }

    return $device;
}