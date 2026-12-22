<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/permissions.php';

requireLogin();
requirePermission('devices.manage');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['csrf_token'];
$message = '';
$error = '';
$newCredentials = null;
$search = trim($_GET['search'] ?? '');

if (!function_exists('h')) {
    function h($value) {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

function deviceTime($value) {
    if (!$value) {
        return 'Never';
    }

    return date('d M Y, h:i A', strtotime($value));
}

// --------------------------------------------------
// HANDLE ADMINISTRATIVE ACTIONS
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
            throw new Exception('Invalid security token. Refresh the page.');
        }

        $action = $_POST['action'] ?? '';

        // REGISTER DEVICE
        if ($action === 'register') {

            $name = trim($_POST['device_name'] ?? '');
            $phone = trim($_POST['phone_number'] ?? '');
            $simSlot = (int)($_POST['sim_slot'] ?? 1);

            if ($name === '') {
                throw new Exception('Enter a device name.');
            }

            if (!in_array($simSlot, [1, 2], true)) {
                throw new Exception('SIM slot must be 1 or 2.');
            }

            $deviceId = 'PHONE_' . strtoupper(bin2hex(random_bytes(6)));
            $secret = bin2hex(random_bytes(32));

            $keyFile = dirname(__DIR__) . '/config/device_encryption.key';

            if (!file_exists($keyFile)) {
                $key = random_bytes(32);

                if (file_put_contents($keyFile, $key, LOCK_EX) === false) {
                    throw new Exception('Cannot create encryption key.');
                }

                @chmod($keyFile, 0600);
            }

            $key = file_get_contents($keyFile);

            if ($key === false || strlen($key) !== 32) {
                throw new Exception('Device encryption key is invalid.');
            }

            $iv = random_bytes(12);

            $encrypted = openssl_encrypt(
                $secret,
                'aes-256-gcm',
                $key,
                OPENSSL_RAW_DATA,
                $iv,
                $tag
            );

            if ($encrypted === false) {
                throw new Exception('Could not encrypt device secret.');
            }

            $encryptedSecret = base64_encode($iv . $tag . $encrypted);

            $stmt = $pdo->prepare("
                INSERT INTO devices (
                    device_code,
                    device_name,
                    phone_number,
                    sim_slot,
                    api_secret_encrypted,
                    is_active
                ) VALUES (?, ?, ?, ?, ?, 1)
            ");

            $stmt->execute([
                $deviceId,
                $name,
                $phone ?: null,
                $simSlot,
                $encryptedSecret
            ]);

            $newCredentials = [
                'device_id' => $deviceId,
                'secret' => $secret
            ];

            $message = 'Android device registered successfully.';
        }

        // EDIT DEVICE
        elseif ($action === 'update') {

            $id = (int)($_POST['device_id'] ?? 0);
            $name = trim($_POST['device_name'] ?? '');
            $phone = trim($_POST['phone_number'] ?? '');
            $simSlot = (int)($_POST['sim_slot'] ?? 1);

            if ($id <= 0 || $name === '') {
                throw new Exception('Invalid device details.');
            }

            if (!in_array($simSlot, [1, 2], true)) {
                throw new Exception('SIM slot must be 1 or 2.');
            }

            $stmt = $pdo->prepare("
                UPDATE devices
                SET device_name = ?,
                    phone_number = ?,
                    sim_slot = ?
                WHERE id = ?
            ");

            $stmt->execute([
                $name,
                $phone ?: null,
                $simSlot,
                $id
            ]);

            $message = 'Device details updated successfully.';
        }

        // ENABLE / DISABLE DEVICE
        elseif ($action === 'toggle') {

            $id = (int)($_POST['device_id'] ?? 0);
            $active = (int)($_POST['is_active'] ?? 0);

            if ($id <= 0 || !in_array($active, [0, 1], true)) {
                throw new Exception('Invalid device status request.');
            }

            $stmt = $pdo->prepare("
                UPDATE devices
                SET is_active = ?
                WHERE id = ?
            ");

            $stmt->execute([$active, $id]);

            $message = $active
                ? 'Device enabled successfully.'
                : 'Device disabled successfully.';
        }

        else {
            throw new Exception('Unknown administrative action.');
        }

    } catch (Throwable $e) {
        error_log('GTS-Pesa Device Management: ' . $e->getMessage());
        $error = $e->getMessage();
    }
}

// --------------------------------------------------
// LOAD DEVICE INFORMATION
// --------------------------------------------------

$sql = "
    SELECT
        d.id,
        d.device_code,
        d.device_name,
        d.phone_number,
        d.sim_slot,
        d.is_active,
        d.last_seen_at,
        h.reported_at AS heartbeat_at,
        h.battery_level,
        h.network_status,
        h.connectivity,
        h.app_version,
        h.pending_count,
        h.failed_count,
        h.synced_count,
        h.last_sms_at,
        h.charging,

        (
            SELECT COUNT(*)
            FROM sms_messages sm
            WHERE sm.device_id = d.id
        ) AS total_sms,

        (
            SELECT COUNT(*)
            FROM sms_messages sm
            WHERE sm.device_id = d.id
            AND sm.processing_status = 'failed'
        ) AS failed_sms

    FROM devices d

    LEFT JOIN device_heartbeats h
        ON h.id = (
            SELECT MAX(h2.id)
            FROM device_heartbeats h2
            WHERE h2.device_id = d.id
        )
";

$params = [];

if ($search !== '') {
    $sql .= "
        WHERE d.device_code LIKE ?
        OR d.device_name LIKE ?
        OR d.phone_number LIKE ?
    ";

    $term = '%' . $search . '%';

    $params = [$term, $term, $term];
}

$sql .= " ORDER BY d.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$devices = $stmt->fetchAll(PDO::FETCH_ASSOC);

// --------------------------------------------------
// DEVICE STATISTICS
// --------------------------------------------------

$totalDevices = count($devices);
$onlineDevices = 0;
$offlineDevices = 0;
$disabledDevices = 0;
$totalSms = 0;

foreach ($devices as $device) {

    $totalSms += (int)$device['total_sms'];

    if (!(int)$device['is_active']) {
        $disabledDevices++;
        continue;
    }

    $heartbeat = $device['heartbeat_at'];

    if (
        $heartbeat &&
        strtotime($heartbeat) >= time() - 300
    ) {
        $onlineDevices++;
    } else {
        $offlineDevices++;
    }
}

$firstName = $_SESSION['full_name'] ?? 'Administrator';
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Device Management | GTS-Pesa</title>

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

.header-actions {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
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
    cursor: pointer;
    font-family: inherit;
    transition: all 0.2s ease;
    white-space: nowrap;
}

.back-btn:hover {
    border-color: var(--accent);
    color: var(--accent);
    transform: translateY(-1px);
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
.stat:nth-child(2)::before { background: linear-gradient(90deg, #059669, #34d399); }
.stat:nth-child(3)::before { background: linear-gradient(90deg, #dc2626, #f87171); }
.stat:nth-child(4)::before { background: linear-gradient(90deg, #64748b, #94a3b8); }
.stat:nth-child(5)::before { background: linear-gradient(90deg, #d97706, #fbbf24); }

.stat small {
    display: block;
    color: var(--text-muted);
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.stat h2 {
    font-size: 24px;
    font-weight: 800;
    letter-spacing: -0.5px;
    margin: 9px 0 0;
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
    margin: 0 0 18px;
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

/* Form Layout */
.register-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
    align-items: end;
}

.field-group {
    margin-bottom: 12px;
    min-width: 0;
}

label {
    display: block;
    font-size: 12.5px;
    font-weight: 700;
    color: var(--text-main);
    margin-bottom: 6px;
}

input, select {
    width: 100%;
    padding: 10px 13px;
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

input:focus, select:focus {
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
    padding: 10px 15px;
    background: linear-gradient(135deg, #0f2942 0%, #0284c7 100%);
    color: white;
    border: 0;
    border-radius: var(--radius-md);
    cursor: pointer;
    text-decoration: none;
    font-family: inherit;
    font-size: 13px;
    font-weight: 700;
    box-shadow: 0 3px 8px rgba(2, 132, 199, 0.2);
    transition: all 0.15s ease;
    white-space: nowrap;
}

button:hover, .btn:hover {
    transform: translateY(-1px);
    box-shadow: 0 5px 12px rgba(2, 132, 199, 0.28);
}

.secondary {
    background: var(--background);
    color: var(--text-main);
    border: 1px solid var(--border);
    box-shadow: none;
}

.secondary:hover {
    background: #e2e8f0;
    box-shadow: none;
}

.green {
    background: linear-gradient(135deg, #059669 0%, #10b981 100%);
    box-shadow: 0 3px 8px rgba(16, 185, 129, 0.22);
}

.green:hover {
    box-shadow: 0 5px 12px rgba(16, 185, 129, 0.3);
}

.red {
    background: linear-gradient(135deg, #dc2626 0%, #ef4444 100%);
    box-shadow: 0 3px 8px rgba(239, 68, 68, 0.22);
}

.red:hover {
    box-shadow: 0 5px 12px rgba(239, 68, 68, 0.3);
}

/* Alerts & Credentials Box */
.success, .error {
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

.success {
    background: var(--green-bg);
    border-left: 4px solid var(--green);
    color: var(--green-text);
}

.error {
    background: var(--red-bg);
    border-left: 4px solid var(--red);
    color: var(--red-text);
}

.credentials {
    background: linear-gradient(135deg, #f0f9ff 0%, #e0f2fe 100%);
    border: 1px solid #7dd3fc;
}

.credentials h2 {
    color: var(--primary);
    margin: 0 0 6px;
}

.credentials-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 14px;
    margin: 14px 0 16px;
}

.credentials-grid > div {
    min-width: 0;
}

.credentials input {
    font-family: 'JetBrains Mono', monospace;
    font-size: 12.5px;
    background: var(--surface);
    color: var(--primary);
    font-weight: 600;
}

.copy-row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
}

.copy-feedback {
    font-size: 12.5px;
    font-weight: 700;
    color: var(--green-text);
}

/* Search Form */
.search-form {
    display: grid;
    grid-template-columns: minmax(200px, 380px) auto auto;
    gap: 10px;
    margin-bottom: 18px;
    align-items: center;
}

/* Table */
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

th, td {
    padding: 13px 12px;
    text-align: left;
    border-bottom: 1px solid var(--border);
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

tbody tr {
    transition: background-color 0.15s ease;
}

tbody tr:hover {
    background-color: #f8fafc;
}

.device-name {
    font-weight: 700;
    font-size: 14px;
    color: var(--text-main);
    margin-bottom: 6px;
    overflow-wrap: anywhere;
}

.device-code {
    font-family: 'JetBrains Mono', monospace;
    font-size: 11.5px;
    font-weight: 600;
    background: #f1f5f9;
    color: var(--primary);
    padding: 3px 7px;
    border-radius: 6px;
    display: inline-block;
    margin-bottom: 6px;
    overflow-wrap: anywhere;
}

.muted {
    color: var(--text-muted);
    font-size: 12px;
    line-height: 1.55;
    overflow-wrap: anywhere;
}

.telemetry-stack {
    display: grid;
    gap: 4px;
    font-size: 12px;
    color: var(--text-muted);
    overflow-wrap: anywhere;
}

.telemetry-stack strong {
    color: var(--text-main);
    font-variant-numeric: tabular-nums;
}

.battery-bar {
    width: 72px;
    height: 7px;
    background: #e2e8f0;
    border-radius: 99px;
    overflow: hidden;
    margin-top: 6px;
}

.battery-fill {
    height: 100%;
    border-radius: 99px;
    background: var(--green);
}

.battery-fill.low {
    background: var(--red);
}

.battery-fill.mid {
    background: var(--orange);
}

/* Badges with Dot */
.badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.3px;
    white-space: nowrap;
    margin-bottom: 6px;
}

.badge::before {
    content: "";
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: currentColor;
}

.online {
    background: var(--green-bg);
    color: var(--green-text);
}

.offline {
    background: var(--red-bg);
    color: var(--red-text);
}

.disabled {
    background: var(--slate-bg);
    color: var(--slate-text);
}

.edit-form {
    min-width: 195px;
    background: #f8fafc;
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 10px;
}

.edit-form .mini-field {
    margin-bottom: 8px;
}

.edit-form label {
    font-size: 11px;
    color: var(--text-muted);
    margin-bottom: 3px;
}

.edit-form input,
.edit-form select {
    padding: 7px 9px;
    font-size: 12px;
    background: var(--surface);
}

.edit-form button {
    width: 100%;
    padding: 8px 10px;
    font-size: 12px;
}

.action-form {
    margin-top: 8px;
}

.action-form button {
    width: 100%;
    padding: 8px 10px;
    font-size: 12px;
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
@media (max-width: 1200px) {
    .stats {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}

@media (max-width: 960px) {
    .register-grid {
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

/* Mobile Card View for Registered Devices */
@media (max-width: 860px) {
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
        padding: 14px 16px;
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
        padding: 9px 0;
        border-bottom: 1px solid var(--border);
        text-align: right;
        overflow-wrap: anywhere;
    }

    tbody tr td:last-child {
        border-bottom: none;
        padding-top: 12px;
        padding-bottom: 2px;
        display: block;
        text-align: left;
    }

    tbody tr td::before {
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

    tbody tr td:last-child::before {
        display: none;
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

    .telemetry-stack {
        text-align: right;
    }

    .battery-bar {
        margin-left: auto;
    }

    .edit-form {
        min-width: 0;
        width: 100%;
        background: var(--surface);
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

    .header-actions {
        width: 100%;
    }

    .header-actions .back-btn {
        flex: 1;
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

    .stat h2 {
        font-size: 21px;
    }

    .panel {
        padding: 15px;
        border-radius: 12px;
        margin-bottom: 18px;
    }

    .credentials-grid {
        grid-template-columns: 1fr;
    }

    .copy-row button {
        width: 100%;
    }

    .search-form {
        grid-template-columns: 1fr;
        gap: 10px;
    }

    .search-form button,
    .search-form .btn,
    .register-grid + button {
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
            <a href="devices.php" class="active">▣ Android Devices</a>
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
            <span class="topbar-title-text">SMS Gateway Fleet</span>
            <span class="live-indicator"><span class="live-dot"></span> <?= (int)$onlineDevices ?> Online</span>
        </div>
    </div>

    <div class="user-info">
        <div class="user-avatar"><?= h(mb_substr($firstName, 0, 1)) ?></div>
        <span class="user-name"><?= h($firstName) ?></span>
    </div>
</header>

<main>

<div class="page-heading">
    <div>
        <h1>Android Device Management</h1>
        <p>Manage Android phones and monitor the GTS-Pesa SMS gateway.</p>
    </div>

    <div class="header-actions">
        <button type="button" class="back-btn" onclick="window.location.reload()">
            ↻ Refresh Status
        </button>
        <a href="index.php" class="back-btn">
            ← Back to Dashboard
        </a>
    </div>
</div>

<?php if ($message): ?>
<div class="success"><span>✓</span> <?= h($message) ?></div>
<?php endif; ?>

<?php if ($error): ?>
<div class="error"><span>!</span> <?= h($error) ?></div>
<?php endif; ?>

<?php if ($newCredentials): ?>
<div class="panel credentials">

    <h2>Device Registered Successfully</h2>

    <p class="muted" style="margin: 0;">
        Save these credentials now. The device secret will not be displayed again.
    </p>

    <div class="credentials-grid">
        <div>
            <label>Device ID</label>
            <input readonly id="deviceId"
                value="<?= h($newCredentials['device_id']) ?>">
        </div>

        <div>
            <label>Device Secret</label>
            <input readonly id="deviceSecret"
                value="<?= h($newCredentials['secret']) ?>">
        </div>
    </div>

    <div class="copy-row">
        <button type="button" onclick="copyCredentials()">
            Copy Device Credentials
        </button>
        <span id="copyFeedback" class="copy-feedback"></span>
    </div>

    <p class="muted" style="margin: 12px 0 0;">
        Store the secret securely. Anyone with this secret could authenticate as this device.
    </p>
</div>
<?php endif; ?>

<!-- STATISTICS -->

<div class="stats">

    <div class="stat">
        <small>Total Devices</small>
        <h2><?= number_format($totalDevices) ?></h2>
    </div>

    <div class="stat">
        <small>Online</small>
        <h2 style="color:var(--green-text)"><?= number_format($onlineDevices) ?></h2>
    </div>

    <div class="stat">
        <small>Offline</small>
        <h2 style="color:var(--red-text)"><?= number_format($offlineDevices) ?></h2>
    </div>

    <div class="stat">
        <small>Disabled</small>
        <h2 style="color:var(--slate-text)"><?= number_format($disabledDevices) ?></h2>
    </div>

    <div class="stat">
        <small>Total SMS Received</small>
        <h2 style="color:var(--accent)"><?= number_format($totalSms) ?></h2>
    </div>

</div>

<!-- REGISTER DEVICE -->

<div class="panel">

    <h2>Register Android Phone</h2>

    <form method="POST">

        <input type="hidden" name="csrf_token"
            value="<?= h($csrf) ?>">

        <input type="hidden" name="action" value="register">

        <div class="register-grid">
            <div class="field-group">
                <label>Device Name</label>
                <input type="text"
                    name="device_name"
                    placeholder="Example: Nairobi Office Phone"
                    maxlength="150"
                    required>
            </div>

            <div class="field-group">
                <label>Phone Number</label>
                <input type="text"
                    name="phone_number"
                    placeholder="2547XXXXXXXX"
                    maxlength="30">
            </div>

            <div class="field-group">
                <label>SIM Slot</label>
                <select name="sim_slot">
                    <option value="1">SIM 1</option>
                    <option value="2">SIM 2</option>
                </select>
            </div>
        </div>

        <button type="submit">Register Device</button>

    </form>

</div>

<!-- DEVICE LIST -->

<div class="panel">

    <div class="panel-header">
        <h2>Registered Devices</h2>
        <span class="panel-badge"><?= number_format($totalDevices) ?> device(s)</span>
    </div>

    <form method="GET" class="search-form">
        <input
            type="text"
            name="search"
            placeholder="Search device name, ID or phone..."
            value="<?= h($search) ?>">

        <button type="submit">Search</button>

        <a href="devices.php" class="btn secondary">Clear</a>
    </form>

    <div class="table-wrap">

    <table>

    <thead>
    <tr>
        <th>Device</th>
        <th>Connection</th>
        <th>Battery</th>
        <th>SMS Synchronization</th>
        <th>Last SMS</th>
        <th>App / Network</th>
        <th>Administration</th>
    </tr>
    </thead>

    <tbody>

    <?php if (!$devices): ?>

        <tr>
            <td colspan="7" class="empty">No devices found.</td>
        </tr>

    <?php endif; ?>

    <?php foreach ($devices as $device): ?>

    <?php
        $isEnabled = (int)$device['is_active'] === 1;

        $heartbeat = $device['heartbeat_at'];

        $isOnline = $isEnabled &&
            $heartbeat &&
            strtotime($heartbeat) >= time() - 300;

        $battery = $device['battery_level'];

        $batteryText = $battery !== null
            ? (int)$battery . '%'
            : 'Unknown';

        $batteryLevel = $battery !== null ? max(0, min(100, (int)$battery)) : 0;
        $batteryClass = $batteryLevel <= 20 ? 'low' : ($batteryLevel <= 50 ? 'mid' : '');

        $charging = $device['charging'];
    ?>

    <tr>

        <!-- DEVICE -->

        <td data-label="Device">
            <div>
                <div class="device-name">
                    <?= h($device['device_name']) ?>
                </div>
                <div class="device-code">
                    <?= h($device['device_code']) ?>
                </div>
                <div class="muted">
                    <?= h($device['phone_number'] ?: 'No phone number') ?><br>
                    SIM <?= h($device['sim_slot']) ?>
                </div>
            </div>
        </td>

        <!-- CONNECTION -->

        <td data-label="Connection">
            <div>
                <?php if (!$isEnabled): ?>

                    <span class="badge disabled">Disabled</span>

                <?php elseif ($isOnline): ?>

                    <span class="badge online">Online</span>

                <?php else: ?>

                    <span class="badge offline">Offline</span>

                <?php endif; ?>

                <div class="telemetry-stack" style="margin-top: 4px;">
                    <span>Heartbeat: <strong><?= h(deviceTime($heartbeat)) ?></strong></span>
                    <span>Last seen: <strong><?= h(deviceTime($device['last_seen_at'])) ?></strong></span>
                </div>
            </div>
        </td>

        <!-- BATTERY -->

        <td data-label="Battery">
            <div>
                <strong><?= h($batteryText) ?></strong>

                <div class="muted">
                    <?php
                    if ($charging === null) {
                        echo 'Charging status unknown';
                    } elseif ((int)$charging === 1) {
                        echo 'Charging';
                    } else {
                        echo 'Not charging';
                    }
                    ?>
                </div>

                <?php if ($battery !== null): ?>
                    <div class="battery-bar">
                        <div class="battery-fill <?= $batteryClass ?>" style="width: <?= $batteryLevel ?>%;"></div>
                    </div>
                <?php endif; ?>
            </div>
        </td>

        <!-- SMS SYNCHRONIZATION -->

        <td data-label="SMS Sync">
            <div class="telemetry-stack">
                <span>Pending: <strong><?= (int)($device['pending_count'] ?? 0) ?></strong></span>
                <span>Synced: <strong><?= (int)($device['synced_count'] ?? 0) ?></strong></span>
                <span>Failed: <strong><?= (int)($device['failed_count'] ?? 0) ?></strong></span>
                <span>Total received: <strong><?= number_format((int)$device['total_sms']) ?></strong></span>
                <span>Failed processing: <strong><?= (int)$device['failed_sms'] ?></strong></span>
            </div>
        </td>

        <!-- LAST SMS -->

        <td data-label="Last SMS">
            <span class="muted">
                <?= h(deviceTime($device['last_sms_at'])) ?>
            </span>
        </td>

        <!-- APP AND NETWORK -->

        <td data-label="App / Network">
            <div class="telemetry-stack">
                <span>App: <strong><?= h($device['app_version'] ?: 'Unknown') ?></strong></span>
                <span>Network: <strong><?= h($device['connectivity'] ?: $device['network_status'] ?: 'Unknown') ?></strong></span>
            </div>
        </td>

        <!-- ADMINISTRATION -->

        <td data-label="Administration">

            <form method="POST" class="edit-form">

                <input type="hidden" name="csrf_token"
                    value="<?= h($csrf) ?>">

                <input type="hidden" name="action" value="update">

                <input type="hidden" name="device_id"
                    value="<?= (int)$device['id'] ?>">

                <div class="mini-field">
                    <label>Device Name</label>
                    <input type="text"
                        name="device_name"
                        value="<?= h($device['device_name']) ?>"
                        maxlength="150"
                        required>
                </div>

                <div class="mini-field">
                    <label>Phone Number</label>
                    <input type="text"
                        name="phone_number"
                        value="<?= h($device['phone_number']) ?>"
                        maxlength="30">
                </div>

                <div class="mini-field">
                    <label>SIM Slot</label>
                    <select name="sim_slot">
                        <option value="1"
                            <?= (int)$device['sim_slot'] === 1 ? 'selected' : '' ?>>
                            SIM 1
                        </option>

                        <option value="2"
                            <?= (int)$device['sim_slot'] === 2 ? 'selected' : '' ?>>
                            SIM 2
                        </option>
                    </select>
                </div>

                <button type="submit">Save Changes</button>

            </form>

            <form method="POST" class="action-form"
                onsubmit="return confirm('Change this device status?');">

                <input type="hidden" name="csrf_token"
                    value="<?= h($csrf) ?>">

                <input type="hidden" name="action" value="toggle">

                <input type="hidden" name="device_id"
                    value="<?= (int)$device['id'] ?>">

                <input type="hidden" name="is_active"
                    value="<?= $isEnabled ? 0 : 1 ?>">

                <?php if ($isEnabled): ?>

                    <button type="submit" class="red">
                        Disable Device
                    </button>

                <?php else: ?>

                    <button type="submit" class="green">
                        Enable Device
                    </button>

                <?php endif; ?>

            </form>

        </td>

    </tr>

    <?php endforeach; ?>

    </tbody>

    </table>

    </div>

    <p class="muted" style="margin: 14px 0 0;">
        Online means the device has sent a heartbeat within the last five minutes. Refresh to update live gateway telemetry.
    </p>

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

function copyCredentials() {

    const deviceId = document.getElementById('deviceId').value;
    const secret = document.getElementById('deviceSecret').value;
    const feedback = document.getElementById('copyFeedback');

    const text =
        'Device ID: ' + deviceId +
        '\nDevice Secret: ' + secret;

    if (navigator.clipboard && window.isSecureContext) {

        navigator.clipboard.writeText(text).then(() => {
            if (feedback) {
                feedback.textContent = 'Copied to clipboard!';
            } else {
                alert('Device credentials copied. Save them securely.');
            }
        }).catch(() => {
            alert('Copy failed. Please copy the credentials manually.');
        });

    } else {

        alert('Please copy the device ID and secret manually.');

    }
}
</script>

</body>
</html>