<?php

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/api_auth.php';

$data = api_read_json();

$days = filter_var($data['days'] ?? 30, FILTER_VALIDATE_INT);
$limit = filter_var($data['limit'] ?? 500, FILTER_VALIDATE_INT);

if ($days === false || $days < 1 || $days > 365) {
    api_respond(400, ['status' => 'error', 'message' => 'Invalid days value']);
}

if ($limit === false || $limit < 1 || $limit > 500) {
    api_respond(400, ['status' => 'error', 'message' => 'Invalid limit value']);
}

$canonical = implode("\n", [
    'history',
    (string)($data['device_id'] ?? ''),
    (string)($data['nonce'] ?? ''),
    (string)($data['sent_at'] ?? ''),
    (string)$days,
    (string)$limit
]);

$device = api_verify_device_request($pdo, $data, $canonical);

$cutoff = date('Y-m-d H:i:s', time() - ($days * 86400));

try {
    $stmt = $pdo->prepare(
        "SELECT
            id,
            sender,
            message,
            received_at,
            server_received_at,
            sim_slot,
            message_category,
            processing_status
         FROM sms_messages
         WHERE device_id = :device_id
           AND COALESCE(received_at, server_received_at) >= :cutoff
         ORDER BY COALESCE(received_at, server_received_at) DESC, id DESC
         LIMIT :row_limit"
    );

    $stmt->bindValue(':device_id', (int)$device['id'], PDO::PARAM_INT);
    $stmt->bindValue(':cutoff', $cutoff, PDO::PARAM_STR);
    $stmt->bindValue(':row_limit', (int)$limit, PDO::PARAM_INT);
    $stmt->execute();

    $messages = $stmt->fetchAll();

    api_respond(200, [
        'messages' => $messages
    ]);

} catch (Throwable $e) {
    error_log('GTS-Pesa history error: ' . $e->getMessage());

    api_respond(500, [
        'status' => 'error',
        'message' => 'Unable to retrieve SMS history'
    ]);
}