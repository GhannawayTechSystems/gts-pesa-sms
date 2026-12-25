# GTS Pesa SMS

<p align="center">
  <img width="1344" height="756" alt="GTS-Pesa administration dashboard" src="https://github.com/user-attachments/assets/e0ab7396-0081-4d59-9a90-fd10da465d1d">
</p>

GTS Pesa SMS is a PHP-based administration and SMS transaction platform. It receives SMS messages from registered Android devices, stores raw messages, parses supported M-Pesa payment notifications, and provides role-based transaction, claim, approval, reporting, and audit workflows.

Project repository: [GhannawayTechSystems/gts-pesa-sms-gateway](https://github.com/GhannawayTechSystems/gts-pesa-sms-gateway)

## Contents

- [Features](#features)
- [Architecture](#architecture)
- [Requirements](#requirements)
- [Repository layout](#repository-layout)
- [Installation](#installation)
  - [Windows with XAMPP](#windows-with-xampp)
  - [Linux with Apache](#linux-with-apache)
- [Initial configuration](#initial-configuration)
- [Android gateway](#android-gateway)
- [API](#api)
- [Web administration](#web-administration)
- [Security](#security)
- [Troubleshooting](#troubleshooting)
- [Development](#development)

## Features

- Role-based authentication and permissions.
- Dashboard for received, claimed, completed, and pending payment activity.
- SMS inbox with raw message history and processing status.
- M-Pesa payment parsing for standard received payments and supported business, bank, KopoKopo, and till-to-till formats.
- Payment claims with verification using the last three transaction-code characters.
- Claim approval, rejection, release, notes, and history tracking.
- Customer prompts that can automatically match incoming unclaimed payments.
- Device registration and device heartbeat monitoring.
- Replay protection through signed requests and one-time nonces.
- Application version information for the Android gateway.
- Reports, transaction search, and audit logs.

## Architecture

```text
Android SMS gateway
		│ HTTPS + JSON + HMAC signature
		▼
PHP API (api/)
		│
		├── sms_messages       Raw received SMS records
		├── mpesa_transactions  Parsed payment records
		├── devices             Registered gateway devices
		└── device_heartbeats   Device health information
		│
		▼
PHP web administration (admin/)
		│
		└── Users, claims, approvals, reports, and audit history
```

## Requirements

- PHP 8.2 or later with:
  - PDO MySQL
  - OpenSSL
  - JSON
  - Mbstring
- MySQL 8 or MariaDB 10.4 or later.
- Apache with PHP support. The repository includes an `.htaccess` file.
- HTTPS for any non-local deployment.
- An Android phone with SMS access and a working data connection for the gateway app.

## Repository layout

| Path | Purpose |
| --- | --- |
| `admin/` | Authenticated administration pages for users, devices, transactions, claims, approvals, and reports. |
| `api/app/version.php` | Public application-version endpoint. |
| `api/sms/incoming.php` | Authenticated inbound SMS endpoint. |
| `api/sms/heartbeat.php` | Authenticated device-health endpoint. |
| `api/sms/history.php` | Authenticated SMS-history endpoint. |
| `config/database.php` | PDO database connection configuration. |
| `config/api_auth.php` | Shared device authentication, HMAC, and nonce validation. |
| `config/device_encryption.key` | 32-byte key used to decrypt registered device secrets. |
| `database/gts_pesa.sql` | Main database schema and seed data. |
| `includes/mpesa_parser.php` | M-Pesa message parser. |
| `android/app/GTS-PesaSMS.apk` | Prebuilt Android gateway APK. |
| `setup-admin.php` | One-time first Super Admin setup page. |

## Installation

### Windows with XAMPP

1. Install XAMPP with Apache, PHP, and MySQL/MariaDB.
2. Clone or copy the project into the Apache document root, for example:

   ```text
   C:\xampp\htdocs\gts-pesa
   ```

3. Start **Apache** and **MySQL** from the XAMPP Control Panel.
4. Create a database named `gts_pesa` in phpMyAdmin, or create it from the MySQL shell:

   ```sql
   CREATE DATABASE gts_pesa CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

5. Import [`database/gts_pesa.sql`](database/gts_pesa.sql) into `gts_pesa`.
6. Edit [`config/database.php`](config/database.php) and set the database host, database name, username, and password:

   ```php
   $host = 'localhost';
   $dbname = 'gts_pesa';
   $username = 'root';
   $password = ''; // Set the password used by your MySQL installation.
   ```

7. Open the application in a browser:

   ```text
   http://localhost/gts-pesa/
   ```

8. If the imported database has no users, open `setup-admin.php` and create the first Super Admin account:

   ```text
   http://localhost/gts-pesa/setup-admin.php
   ```

   The setup page locks itself after the first user is created.

### Linux with Apache

The following example assumes Debian or Ubuntu. Adjust package names and paths for your distribution.

1. Install the required packages:

   ```bash
   sudo apt update
   sudo apt install apache2 mysql-server php php-mysql php-mbstring php-curl php-xml php-zip openssl
   ```

2. Copy the project into the web root or configure an Apache virtual host:

   ```bash
   sudo mkdir -p /var/www/gts-pesa
   sudo cp -R . /var/www/gts-pesa/
   sudo chown -R www-data:www-data /var/www/gts-pesa
   ```

3. Create the database:

   ```bash
   sudo mysql
   ```

   ```sql
   CREATE DATABASE gts_pesa CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'gts_pesa_user'@'localhost' IDENTIFIED BY 'replace-with-a-long-password';
   GRANT ALL PRIVILEGES ON gts_pesa.* TO 'gts_pesa_user'@'localhost';
   FLUSH PRIVILEGES;
   EXIT;
   ```

4. Import the schema:

   ```bash
   mysql -u gts_pesa_user -p gts_pesa < database/gts_pesa.sql
   ```

5. Update [`config/database.php`](config/database.php) with the production database credentials.
6. Enable the required Apache modules and restart Apache:

   ```bash
   sudo a2enmod rewrite headers ssl
   sudo systemctl restart apache2
   ```

7. Configure a virtual host and TLS certificate before exposing the application to the internet. The application should be accessed using an HTTPS URL such as:

   ```text
   https://pesa.example.com/
   ```

8. If the imported database has no users, open `/setup-admin.php` once and create the first Super Admin. Remove or restrict access to the setup page after initialization.

## Initial configuration

### Database dump and first account

The main SQL dump contains the database schema and seed data, including roles and permissions. Review the dump before production use. If you want to use `setup-admin.php`, import a schema without an existing user record, or remove the seed user and user-role inserts before importing. Do not publish or reuse an unknown seed password.

### Device encryption key

`config/device_encryption.key` must contain exactly 32 bytes. It protects the encrypted API secret stored for each registered device.

- Keep the file outside public downloads where possible.
- Do not commit a production key to a public repository.
- Back it up securely; changing it makes existing encrypted device secrets unreadable.
- Use restrictive filesystem permissions on Linux:

  ```bash
  sudo chown www-data:www-data config/device_encryption.key
  sudo chmod 600 config/device_encryption.key
  ```

Register and activate the Android device from the administration interface. The device must have a matching active record and encrypted API secret before API requests are accepted.

### Application URL and version

The Android gateway can read application metadata from:

```text
GET /api/app/version.php
```

The response is based on the `system_settings` values `app_version`, `app_build`, `app_url`, and `app_notes`.

## Android gateway

The repository currently includes the prebuilt APK at [`android/app/GTS-PesaSMS.apk`](android/app/GTS-PesaSMS.apk). Android source code and Gradle build files are not included, so the APK cannot be rebuilt from this repository.

1. Install the APK on a dedicated Android phone.
2. Grant the SMS, phone, notification, and background/data permissions requested by the app.
3. Configure the HTTPS base URL of this installation.
4. Configure the device ID and its API secret obtained during device registration.
5. Confirm that the device is active in the administration interface.
6. Send a test SMS and confirm that it appears in the SMS inbox and, when recognized as a payment, in the transactions list.
7. Disable battery optimization for the gateway app if Android stops background delivery.

Use a real HTTPS certificate. Do not use a development HTTP URL on a production phone.

## API

All API paths below are relative to the installation root. Requests must be sent as JSON over HTTPS.

### Version

```http
GET /api/app/version.php
```

This endpoint does not use device authentication and returns the configured version, build, URL, and release notes.

### Incoming SMS

```http
POST /api/sms/incoming.php
Content-Type: application/json
```

Required JSON fields:

```json
{
  "device_id": "registered-device-code",
  "sender": "MPESA",
  "message": "raw SMS text",
  "received_at": "2026-01-01T10:00:00+03:00",
  "sim_slot": "1",
  "message_hash": "sha256-hex-of-sender-message-received_at",
  "nonce": "unique-random-value",
  "sent_at": "2026-01-01T10:00:01+03:00",
  "signature": "hmac-sha256-hex"
}
```

The incoming signature is an HMAC-SHA256 of these values joined with newline characters, in this order:

```text
 device_id
 sender
 message
 received_at
 sim_slot
 message_hash
 nonce
 sent_at
```

The API validates the device, timestamp, signature, message hash, and nonce before saving the SMS. Reusing a nonce returns a duplicate response. A duplicate message hash is also treated as already received.

### Device heartbeat

```http
POST /api/sms/heartbeat.php
Content-Type: application/json
```

The authenticated request contains `device_id`, `nonce`, `sent_at`, and `signature`. The signed canonical string is:

```text
 device_id
 nonce
 sent_at
```

Optional health fields include `last_sms_at`, `app_version`, `connectivity`, `pending`, `failed`, `synced`, `battery`, and `charging`.

### SMS history

```http
POST /api/sms/history.php
Content-Type: application/json
```

Include `days` from 1 to 365 and `limit` from 1 to 500. The signed canonical string is:

```text
 history
 device_id
 nonce
 sent_at
 days
 limit
```

The endpoint returns recent messages for the authenticated device only.

## Web administration

After signing in, access is controlled by roles and permissions. Common workflows are:

1. Register and activate a gateway device.
2. Install and configure the Android APK.
3. Confirm incoming messages in the SMS inbox.
4. Review parsed unclaimed payments in Transactions.
5. Create and verify claims from the Claims page.
6. Approve, reject, or release claims according to the assigned permissions.
7. Use Reports and Audit Logs for reconciliation and investigation.

The claims page intentionally lists unclaimed parsed payment transactions. Non-payment messages remain available in the SMS inbox and are not claimable.

## Security

- Use HTTPS outside a local development machine.
- Replace development database credentials before deployment.
- Keep `config/device_encryption.key` private and do not email or commit it.
- Use a separate least-privilege database user in production.
- Use a unique password of at least 12 characters for the first Super Admin.
- Remove, restrict, or monitor `setup-admin.php` after initial setup.
- Keep the APK and server API pointed at the same trusted installation.
- Rotate device credentials through the device-management workflow if a phone is lost.
- Back up the database and encryption key separately and securely.
- Do not expose phpMyAdmin or database ports to the public internet.
- Review web-server logs and application audit logs regularly.

## Troubleshooting

### Unable to connect to the database

- Confirm MySQL/MariaDB is running.
- Verify the values in `config/database.php`.
- Confirm the database exists and the configured user has privileges.
- Check the PHP error log for the underlying connection error.

### The Android device receives authentication errors

- Confirm the device code exists and is active.
- Confirm the encrypted device secret was registered using the current `device_encryption.key`.
- Check that the phone clock is correct; signed requests expire after five minutes.
- Confirm the app is using the exact HTTPS base URL.
- Check for nonce reuse caused by retrying an already accepted request.

### SMS arrives but no payment appears

- Check the SMS inbox for the raw message and processing status.
- Confirm the message is a supported payment notification and includes a transaction code, amount, and transaction time.
- Review the parser in `includes/mpesa_parser.php` when adding a new provider or message template.
- Bank, KopoKopo, and till-to-till wording can vary; add a tested parser matcher for a new format rather than weakening authentication or claim verification.

### The app stops sending messages in the background

- Remove Android battery optimization for the gateway app.
- Confirm the app has SMS and background-data permissions.
- Check the device heartbeat and network connectivity.
- Confirm the API certificate is valid and the server is reachable from the phone.

## Development

Run PHP syntax checks before committing changes:

```bash
php -l path/to/changed-file.php
```

For local testing, use XAMPP or a PHP-enabled Apache installation and a separate development database. Do not test with production device secrets or production SMS data.

When adding a new incoming SMS format:

1. Preserve the raw SMS in the inbox.
2. Add a focused matcher in `includes/mpesa_parser.php`.
3. Ensure the parser returns the transaction code, amount, transaction time, transaction type, and sender information required by the transaction table.
4. Test both successful parsing and non-payment messages.
5. Confirm the message can be found in the SMS inbox and, when appropriate, appears as an unclaimed transaction.

## License

No license file is currently included. Add a license before distributing this project outside the owning organization.
