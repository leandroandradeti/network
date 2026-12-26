# Local Setup

## XAMPP on Windows

1. Install XAMPP with Apache and PHP.
2. Enable `pdo_sqlite`, `sqlite3`, `mbstring`, and `openssl` in the `php.ini` used by Apache and CLI. XLSM sync additionally requires the PHP Phar and DOM extensions.
3. Restart Apache.
4. Copy `.env.example` to `.env`.
5. Initialize the demo database.

```powershell
& C:\xampp\php\php.exe database\demo\init.php
& C:\xampp\php\php.exe database\migrate.php
& C:\xampp\php\php.exe database\demo\seed.php
& C:\xampp\php\php.exe database\demo\verify.php
```

## Apache

Place the repository at `C:\xampp\htdocs\network-monitor`. Open `http://localhost/network-monitor/`.

`mod_rewrite` and `AllowOverride All` must be enabled for the project directory. The Apache vhost/document root should prefer `public/`; if the repository is exposed through its root, `index.php` and `.htaccess` route safely to `public/` and block internal directories.

## PHP CLI

CLI and Apache may load different `php.ini` files. Use `& C:\xampp\php\php.exe -m` for CLI modules and check Apache's `phpinfo()` locally for server modules.

## Run Monitor

```powershell
& C:\xampp\php\php.exe monitor\run.php once
& C:\xampp\php\php.exe monitor\run.php loop
```

Stop the loop with `Ctrl+C`. The dashboard does not require a permanent monitor process.

## Optional Integrations

Copy `storage/config/import-database.php.example` to `storage/config/import-database.php` only for a local MySQL/MariaDB catalog. Copy `storage/config/email.php.example` if a PHP configuration file is preferred over environment variables. No credential file is required for demo mode. The PHP XLSM reader uses Phar and DOM; Python is not required by the PHP camera-sync path.
