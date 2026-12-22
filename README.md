## GTS Pesa SMS
<img width="1344" height="756" alt="GTS-Pesa" src="https://github.com/user-attachments/assets/0e5d6f21-8d03-4484-879c-79f26e596284" />


GTS Pesa SMS is a PHP-based administration and SMS transaction platform. It provides an admin dashboard, role-based access, transaction and claim management, device tracking, report generation, and API endpoints for connected devices and SMS history.

## Features

- Secure admin authentication
- Role and user management
- Approval workflows
- Transaction and claims management
- Android/device registration and heartbeat monitoring
- Incoming SMS processing and synchronization
- SMS message history and reporting
- API authentication and app version endpoint
- MySQL database storage

## Technology

- PHP
- MySQL
- PDO
- HTML, CSS, and JavaScript
- Apache-compatible configuration

## Requirements

- PHP 7.4 or newer
- MySQL 5.7 or newer / MariaDB
- Apache or another PHP-capable web server
- PHP PDO MySQL extension

## Installation

### 1. Clone the repository

```bash
git clone https://github.com/GhannawayTechSystems/gts-pesa-sms.git
cd gts-pesa-sms
```

### 2. Create the database

Create a MySQL database named `gts_pesa`, then import the SQL schema:

```bash
mysql -u root -p -e "CREATE DATABASE gts_pesa CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root -p gts_pesa < database/gts_pesa.sql
```

### 3. Configure the database

Edit `config/database.php` and set the database host, name, username, and password:

```php
$host = 'localhost';
$dbname = 'gts_pesa';
$username = 'root';
$password = '';
```

### 4. Configure the web server

Point the web server document root to the repository directory. For a local PHP server:

```bash
php -S localhost:8000
```

Open `http://localhost:8000` in a browser.

> Apache uses the included `.htaccess` file for URL handling. Allow override rules and enable `mod_rewrite` if required.

### 5. Create an administrator

Use `setup-admin.php` through the browser or run it through the web server to create the initial administrator account.

## Directory Structure

```text
admin/       Administration dashboard and management pages
api/app/     Application API endpoints
api/sms/     SMS, device, heartbeat, and history endpoints
assets/      Static assets
config/      Database and API configuration
database/    Database schema and exports
includes/    Shared PHP includes
index.php    Public entry point
login.php    Authentication entry point
logout.php   Session logout
```

## API Areas

- `/api/app/version.php` — application version information
- `/api/sms/heartbeat.php` — device heartbeat updates
- `/api/sms/history.php` — SMS history synchronization
- `/api/sms/incoming.php` — incoming SMS processing

API endpoints may require authentication credentials configured in `config/api_auth.php`. Store secrets outside public source control and restrict access to authorized clients.

## Security

- Do not commit database passwords or API secrets.
- Use HTTPS in production.
- Restrict access to `admin/`, configuration, and setup files.
- Replace development credentials before deployment.
- Review and rotate `config/device_encryption.key` through an appropriate deployment process.
- Keep PHP and server dependencies updated.

## Database Export

SQL schema files are located in `database/gts_pesa.sql` and `api/sms/sms_messages.sql`. Generated summary exports may also appear in `database/`.

## Contributing

1. Fork the repository.
2. Create a feature branch.
3. Make and test changes.
4. Submit a pull request.

## License

No license is currently specified. Add a license file before using or distributing this project publicly.
