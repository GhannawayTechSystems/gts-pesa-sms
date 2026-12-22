<?php
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/api_auth.php';

$data = api_read_json();

$canonical = implode("\n", [
    (string)($data['device_id'] ?? ''),
    (string)($data['nonce'] ?? ''),
    (string)($data['sent_at'] ?? '')
]);

$device = api_verify_device_request($pdo, $data, $canonical);

$integerOrNull = static function ($value): ?int {
    return is_numeric($value) ? max(0, (int)$value) : null;
};

$booleanOrNull = static function ($value): ?int {
    if (is_bool($value)) {
        return $value ? 1 : 0;
    }

    if ($value === 0 || $value === 1 || $value === '0' || $value === '1') {
        return (int)$value;
    }

    return null;
};

$lastSmsAt = null;

if (!empty($data['last_sms_at'])) {
    $time = strtotime((string)$data['last_sms_at']);

    if ($time !== false) {
        $lastSmsAt = date('Y-m-d H:i:s', $time);
    }
}

$appVersion = isset($data['app_version'])
    ? substr((string)$data['app_version'], 0, 30)
    : null;

$connectivity = isset($data['connectivity'])
    ? substr((string)$data['connectivity'], 0, 50)
    : null;

$pending = $integerOrNull($data['pending'] ?? null);
$failed = $integerOrNull($data['failed'] ?? null);
$synced = $integerOrNull($data['synced'] ?? null);
$battery = $integerOrNull($data['battery'] ?? null);
$charging = $booleanOrNull($data['charging'] ?? null);

if ($battery !== null) {
    $battery = min(100, $battery);
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        "INSERT INTO device_heartbeats
        (
            device_id,
            battery_level,
            network_status,
            app_version,
            pending_count,
            failed_count,
            synced_count,
            last_sms_at,
            charging,
            connectivity
        )
        VALUES
        (
            :device_id,
            :battery,
            :network,
            :app_version,
            :pending,
            :failed,
            :synced,
            :last_sms_at,
            :charging,
            :connectivity
        )"
    );

    $stmt->execute([
        'device_id' => $device['id'],
        'battery' => $battery,
        'network' => $connectivity,
        'app_version' => $appVersion,
        'pending' => $pending,
        'failed' => $failed,
        'synced' => $synced,
        'last_sms_at' => $lastSmsAt,
        'charging' => $charging,
        'connectivity' => $connectivity
    ]);

    $stmt = $pdo->prepare(
        "UPDATE devices
         SET last_seen_at = NOW()
         WHERE id = :id"
    );
    $stmt->execute(['id' => $device['id']]);

    $pdo->commit();

    api_respond(200, [
        'status' => 'success',
        'message' => 'Heartbeat received'
    ]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('GTS-Pesa heartbeat error: ' . $e->getMessage());

    api_respond(500, [
        'status' => 'error',
        'message' => 'Unable to save heartbeat'
    ]);
}