<?php

require_once __DIR__ . '/../../config/database.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'status' => 'error',
        'message' => 'GET required'
    ]);
    exit;
}

function getSetting(PDO $pdo, string $key, string $default): string
{
    $stmt = $pdo->prepare(
        "SELECT setting_value
         FROM system_settings
         WHERE setting_key = :setting_key
         LIMIT 1"
    );

    $stmt->execute(['setting_key' => $key]);

    $value = $stmt->fetchColumn();

    return $value === false || $value === null
        ? $default
        : (string)$value;
}

try {
    $version = getSetting($pdo, 'app_version', '1.0.0');
    $build = (int)getSetting($pdo, 'app_build', '1');
    $url = getSetting($pdo, 'app_url', '');
    $notes = getSetting($pdo, 'app_notes', '');

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    echo json_encode([
        'version' => $version,
        'build' => $build,
        'url' => $url !== '' ? $url : null,
        'notes' => $notes
    ], JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
    error_log('GTS-Pesa version error: ' . $e->getMessage());

    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');

    echo json_encode([
        'status' => 'error',
        'message' => 'Unable to retrieve app version'
    ]);
}