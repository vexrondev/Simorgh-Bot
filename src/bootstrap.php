<?php
/**
 * هسته‌ی برنامه: تنظیمات، اتصال به پایگاه‌داده‌ی MySQL و توابع کمکی.
 */
declare(strict_types=1);

define('SB_ROOT', dirname(__DIR__));
define('SB_VERSION', '3.4.1');
const MINIAPP_VERSION = '3.4.1';
define('REF_REWARD', 10000);       // مبلغ پیش‌فرض پاداش دعوت، به تومان
define('MAX_UPLOAD_BYTES', 2 * 1024 * 1024);

/** مقدار یک تنظیم را از config.php برمی‌گرداند. */
function cfg(string $key, $default = null)
{
    static $config = null;
    if ($config === null) {
        $file = SB_ROOT . '/config.php';
        $loaded = is_file($file) ? (require $file) : [];
        $config = is_array($loaded) ? $loaded : [];
    }
    return $config[$key] ?? $default;
}

/** بررسی انجام شدن نصب از روی فایل تنظیمات یا قفل نصب. */
function is_installed(): bool
{
    // وجود config یا قفل نصب یعنی ربات نصب شده است و نصب‌کننده دوباره اجرا نمی‌شود.
    return is_file(SB_ROOT . '/config.php') || is_file(SB_ROOT . '/installed.lock');
}

/** اتصال PDO به MySQL؛ در هر درخواست فقط یک بار ساخته می‌شود. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dbHost = (string) cfg('db_host');
        $dbPort = (int) cfg('db_port', 0);
        if ($dbPort <= 0 && preg_match('/^(.+):(\d{1,5})$/', $dbHost, $hm) === 1) {
            $dbHost = $hm[1];
            $dbPort = (int) $hm[2];
        }
        $dsn = 'mysql:host=' . $dbHost . ($dbPort > 0 && $dbPort <= 65535 ? ';port=' . $dbPort : '')
            . ';dbname=' . cfg('db_name') . ';charset=utf8mb4';
        $pdo = new PDO($dsn, cfg('db_user'), cfg('db_pass'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function one(string $sql, array $params = []): ?array
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

function rows(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function scalar(string $sql, array $params = [])
{
    return q($sql, $params)->fetchColumn();
}

function setting_get(string $key, string $default = ''): string
{
    $row = one('SELECT v FROM settings WHERE k = ?', [$key]);
    return $row === null ? $default : (string) $row['v'];
}

function setting_set(string $key, string $value): void
{
    q('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$key, $value]);
}

/** وضعیت گفت‌وگوی هر کاربر، مثل انتظار برای مبلغ شارژ؛ این وضعیت‌ها پس از دو ساعت منقضی می‌شوند. */
function state_get(int $uid, string $name): string
{
    $value = setting_get('st:' . $uid . ':' . $name, '');
    if ($value === '') {
        return '';
    }
    $ts = (int) setting_get('st:' . $uid . ':' . $name . '_ts', '0');
    if ($ts <= 0) {
        // برای وضعیت قدیمیِ بدون زمان ثبت، مهلت انقضا از همین لحظه حساب می‌شود.
        setting_set('st:' . $uid . ':' . $name . '_ts', (string) time());
        return $value;
    }
    if ($ts < time() - 7200) {
        state_set($uid, $name, '');
        return '';
    }
    return $value;
}

function state_set(int $uid, string $name, string $value = ''): void
{
    if ($value === '') {
        q('DELETE FROM settings WHERE k IN (?, ?)',
            ['st:' . $uid . ':' . $name, 'st:' . $uid . ':' . $name . '_ts']);
        return;
    }
    setting_set('st:' . $uid . ':' . $name, $value);
    setting_set('st:' . $uid . ':' . $name . '_ts', (string) time());
}

function clear_states(int $uid): void
{
    q('DELETE FROM settings WHERE k LIKE ?', ['st:' . $uid . ':%']);
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function new_id(string $prefix): string
{
    return $prefix . bin2hex(random_bytes(6));
}

/** قالب‌بندی عدد برای نمایش؛ جداکننده‌ی هزارگان دارد و واحدی به آن اضافه نمی‌شود. */
function fa(string $s): string
{
    return $s; // ارقام لاتین در پیام‌ها خواناترند؛ این تابع برای سازگاری با کدهای قبلی نگه داشته شده است.
}

function money($amount): string
{
    return number_format(is_numeric($amount) ? (int) $amount : 0, 0, '.', ',');
}

function h($text): string
{
    return htmlspecialchars(is_scalar($text) ? (string) $text : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** ارقام فارسی و عربی را به رقم لاتین تبدیل می‌کند. */
function normalize_digits(string $s): string
{
    $map = [];
    foreach (['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'] as $i => $c) {
        $map[$c] = (string) $i;
    }
    foreach (['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'] as $i => $c) {
        $map[$c] = (string) $i;
    }
    return strtr($s, $map);
}

function json_out($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
