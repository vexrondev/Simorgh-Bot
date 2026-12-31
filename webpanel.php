<?php
/**
 * پنل مدیریت تحت وب سیمرغ.
 * ورود با رمز ساخته‌شده از ربات (هش، قفل ۵ تلاش). تغییر رمز اختیاری است.
 */
declare(strict_types=1);

require __DIR__ . '/src/loader.php';
// لایه‌ی نماینده‌ها؛ اگر در loader ثبت شده باشد require_once دوباره بارگذاری نمی‌کند.
if (is_file(__DIR__ . '/src/resellers.php')) {
    require_once __DIR__ . '/src/resellers.php';
}

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
// اسکریپت‌های داخلی فقط با nonce این درخواست اجرا می‌شوند (بدون unsafe-inline).
// استایل پنل داخلی و آماده است (بدون اسکریپت خارجی)؛ فونت از assets/ سرو می‌شود.
// بلوک <style> داخلی به style-src 'unsafe-inline' نیاز دارد.
$wpNonce = bin2hex(random_bytes(16));
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-" . $wpNonce . "'; "
    . "style-src 'self' 'unsafe-inline'; font-src 'self'; img-src 'self' data:; "
    . "frame-ancestors 'none'; base-uri 'self'; form-action 'self'");

if (!is_installed()) {
    exit('ربات هنوز نصب نشده است.');
}

// پیشوند __Host- یعنی کوکی فقط با Secure و Path=/ و بدون Domain پذیرفته می‌شود؛
// زیردامنه/اپ همسایه نمی‌تواند کوکی نشست پنل را جعل یا بازنویسی کند.
session_name('__Host-simorgh_panel');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

const WP_PAGES = [
    'dashboard' => 'داشبورد',
    'users' => 'کاربران',
    'resellers' => 'نماینده‌ها',
    'orders' => 'سفارش‌ها',
    'transactions' => 'تراکنش‌ها',
    'products' => 'محصولات',
    'categories' => 'دسته‌بندی‌ها',
    'settings' => 'تنظیمات',
];
const WP_PER = ['users' => 25, 'resellers' => 25, 'orders' => 30, 'transactions' => 25, 'products' => 30];

/** ظاهرهای پنل وب؛ مدیر از تنظیمات > ظاهر پنل انتخاب می‌کند. */
const WP_THEMES = [
    'gold'    => ['name' => 'سیمرغ طلایی', 'desc' => 'مشکی و طلایی؛ هماهنگ با مینی‌اپ', 'bg' => '#0d0b08', 'surface' => '#171310', 'accent' => '#d9b36a', 'grad' => 'linear-gradient(135deg,#e8c987,#b98a3e)'],
    'ocean'   => ['name' => 'اقیانوسی', 'desc' => 'آبی و فیروزه‌ای', 'bg' => '#0a0f1b', 'surface' => '#111a2c', 'accent' => '#22d3ee', 'grad' => 'linear-gradient(135deg,#06b6d4,#3b82f6)'],
    'violet'  => ['name' => 'بنفش نئونی', 'desc' => 'بنفش و صورتی؛ مدرن و چشمگیر', 'bg' => '#120a24', 'surface' => '#1d1238', 'accent' => '#c4b5fd', 'grad' => 'linear-gradient(135deg,#8b5cf6,#ec4899)'],
    'light'   => ['name' => 'روشن مینیمال', 'desc' => 'سفید و خاکستری؛ تمیز و رسمی', 'bg' => '#f4f6fa', 'surface' => '#ffffff', 'accent' => '#2563eb', 'grad' => 'linear-gradient(135deg,#2563eb,#06b6d4)'],
    'emerald' => ['name' => 'زمردی', 'desc' => 'سبز تیره؛ آرام و حرفه‌ای', 'bg' => '#071410', 'surface' => '#0d2019', 'accent' => '#34d399', 'grad' => 'linear-gradient(135deg,#10b981,#0d9488)'],
    'sunset'  => ['name' => 'غروب', 'desc' => 'نارنجی و قرمز؛ گرم و پرانرژی', 'bg' => '#170d0a', 'surface' => '#241511', 'accent' => '#fb923c', 'grad' => 'linear-gradient(135deg,#f97316,#ef4444)'],
];

/** ظاهر فعلی پنل؛ پیش‌فرض اقیانوسی است. */
function wp_theme(): string
{
    try {
        $theme = setting_get('web_panel_theme', 'ocean');
    } catch (Throwable $e) {
        return 'ocean';
    }
    return array_key_exists($theme, WP_THEMES) ? $theme : 'ocean';
}

/* ------------------------------------------------------------ ابزارها */

function wp_csrf(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return (string) $_SESSION['csrf'];
}

function wp_check_csrf(): bool
{
    return isset($_POST['csrf']) && is_scalar($_POST['csrf']) && hash_equals(wp_csrf(), (string) $_POST['csrf']);
}

/** مقدار اسکالر ورودی؛ آرایه‌ی ارسالی هشدار «Array to string» نمی‌سازد. */
function wp_str($value): string
{
    return is_scalar($value) ? (string) $value : '';
}

function wp_redirect(string $to): void
{
    header('Location: ' . $to, true, 303);
    exit;
}

const WP_IDLE_SECONDS = 7200;       // خروج خودکار پس از ۲ ساعت بی‌فعالیتی
const WP_ABSOLUTE_SECONDS = 86400;  // سقف عمر نشست: ۲۴ ساعت از ورود

/** نابودی کامل نشست و کوکی آن. */
function wp_destroy_session(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', true, true);
    }
    session_destroy();
    // نشست تازه‌ی خالی تا توکن CSRF صفحه‌ی ورود بعدی ذخیره شود (کاربر همچنان خارج است).
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
}

/**
 * اعتبار نشست در هر درخواست: اثر انگشت اطلاعات ورود (تغییر رمز = ابطال همه‌ی نشست‌ها)،
 * مهلت بی‌فعالیتی و سقف عمر مطلق. نشست‌های قدیمیِ بدون این فیلدها معتبر نیستند.
 */
function wp_logged_in(): bool
{
    if (($_SESSION['wp_ok'] ?? false) !== true) {
        return false;
    }
    $now = time();
    $loginAt = (int) ($_SESSION['wp_login_at'] ?? 0);
    $lastAt = (int) ($_SESSION['wp_last_at'] ?? 0);
    $cred = (string) ($_SESSION['wp_cred'] ?? '');
    if ($loginAt <= 0 || $lastAt <= 0 || $cred === ''
        || !hash_equals(web_panel_cred_fingerprint(), $cred)
        || $now - $loginAt > WP_ABSOLUTE_SECONDS
        || $now - $lastAt > WP_IDLE_SECONDS) {
        wp_destroy_session();
        return false;
    }
    $_SESSION['wp_last_at'] = $now;
    return true;
}

/** ارقام فارسی و عربی را لاتین می‌کند و غیرعددها را حذف می‌کند. */
function wp_digits($v): string
{
    $map = ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];
    return preg_replace('/\D/', '', strtr(wp_str($v), $map)) ?? '';
}

/** عدد صحیح سخت‌گیرانه: منفی، اعشاری یا دارای حرف رد می‌شود و بی‌صدا تبدیل نمی‌شود. */
function wp_parse_int($v, bool $allowEmpty = false): ?int
{
    $map = ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '٬' => ',', '،' => ','];
    $t = trim(strtr(wp_str($v), $map));
    if ($t === '') {
        return $allowEmpty ? 0 : null;
    }
    // فقط رقم و جداکننده‌ی هزارگانِ درست‌جا پذیرفته می‌شود.
    if (preg_match('/^\d{1,3}(,\d{3})*$|^\d+$/', $t) !== 1) {
        return null;
    }
    $digits = ltrim(str_replace(',', '', $t), '0');
    if (strlen($digits) > 15) {
        return null;
    }
    return $digits === '' ? 0 : (int) $digits;
}

function wp_money(int $n): string
{
    return number_format($n) . ' تومان';
}

function wp_short(int $n): string
{
    return $n >= 1000000 ? number_format($n / 1000000, 1) . ' میلیون' : number_format($n);
}

function wp_icon(string $name): string
{
    $paths = [
        'dashboard' => 'M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z',
        'users' => 'M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z',
        'resellers' => 'M8.684 13.342C8.886 12.938 9 12.482 9 12c0-.482-.114-.938-.316-1.342m0 2.684a3 3 0 110-2.684m0 2.684l6.632 3.316m-6.632-6l6.632-3.316m0 0a3 3 0 105.367-2.684 3 3 0 00-5.367 2.684zm0 9.316a3 3 0 105.368 2.684 3 3 0 00-5.368-2.684z',
        'orders' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z',
        'transactions' => 'M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z',
        'products' => 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4',
        'categories' => 'M3 7v10a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-6l-2-2H5a2 2 0 00-2 2z',
        'settings' => 'M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065zM15 12a3 3 0 11-6 0 3 3 0 016 0z',
        'menu' => 'M4 6h16M4 12h16M4 18h16',
        'logout' => 'M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1',
        'check' => 'M5 13l4 4L19 7',
        'back' => 'M15 19l-7-7 7-7',
        'close' => 'M6 18L18 6M6 6l12 12',
        'search' => 'M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z',
        'shield' => 'M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z',
        'server' => 'M5 12h14M5 12a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v4a2 2 0 01-2 2M5 12a2 2 0 00-2 2v4a2 2 0 002 2h14a2 2 0 002-2v-4a2 2 0 00-2-2',
        'plus' => 'M12 4v16m8-8H4',
        'edit' => 'M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z',
    ];
    return '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="'
        . ($paths[$name] ?? $paths['dashboard']) . '"/></svg>';
}

/** عنوان فارسی وضعیت‌ها؛ وضعیت ناشناخته «نامشخص» نشان داده می‌شود. */
function wp_status_map(): array
{
    return [
        'completed' => ['تکمیل‌شده', 'emerald'], 'paid' => ['پرداخت‌شده', 'emerald'], 'approved' => ['تأییدشده', 'emerald'],
        'active' => ['فعال', 'emerald'], 'waiting' => ['در انتظار پرداخت', 'amber'], 'waiting_admin' => ['در انتظار تأیید', 'amber'],
        'waiting_receipt' => ['در انتظار رسید', 'amber'], 'rejected' => ['ردشده', 'red'], 'cancelled' => ['لغوشده', 'slate'],
        'expired' => ['منقضی', 'slate'], 'inactive' => ['غیرفعال', 'slate'],
    ];
}

function wp_status_label(string $status): string
{
    return wp_status_map()[$status][0] ?? 'نامشخص';
}

function wp_badge(string $status): string
{
    $map = wp_status_map();
    [$label, $color] = $map[$status] ?? ['نامشخص', 'slate'];
    $cls = [
        'emerald' => 'bg-emerald-500/10 text-emerald-400 ring-emerald-500/20',
        'amber' => 'bg-amber-500/10 text-amber-400 ring-amber-500/20',
        'red' => 'bg-red-500/10 text-red-400 ring-red-500/20',
        'slate' => 'bg-slate-500/10 text-slate-400 ring-slate-500/20',
    ][$color];
    return '<span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-medium ring-1 ' . $cls . '">' . h($label) . '</span>';
}

/** عنوان نوع نماینده از لایه‌ی نماینده‌ها؛ نبودنش صفحه را خراب نمی‌کند. */
function wp_reseller_kind_label(string $kind): string
{
    if (function_exists('reseller_kind_label')) {
        $label = reseller_kind_label($kind);
        if (is_string($label) && trim($label) !== '') {
            return $label;
        }
    }
    return $kind === 'pg' ? 'پاسارگارد' : 'نکسورا / NX';
}

/** برچسب وضعیت نماینده با عنوان لایه‌ی نماینده‌ها و رنگ متناسب با وضعیت. */
function wp_reseller_badge(array $row): string
{
    $label = '';
    if (function_exists('reseller_status_label')) {
        $fromLayer = reseller_status_label($row);
        $label = is_string($fromLayer) ? trim($fromLayer) : '';
    }
    $status = (string) ($row['status'] ?? '');
    if ($label === '') {
        $label = [
            'creating' => 'در حال ساخت', 'delivered' => 'فعال', 'active' => 'فعال',
            'suspended' => 'تعلیق‌شده', 'expired' => 'منقضی', 'error' => 'خطا', 'deleted' => 'حذف‌شده',
        ][$status] ?? 'نامشخص';
    }
    $color = 'slate';
    if (!empty($row['suspended']) || $status === 'suspended' || $status === 'creating') {
        $color = 'amber';
    } elseif ($status === 'delivered' || $status === 'active') {
        $color = 'emerald';
    } elseif ($status === 'error') {
        $color = 'red';
    }
    $cls = [
        'emerald' => 'bg-emerald-500/10 text-emerald-400 ring-emerald-500/20',
        'amber' => 'bg-amber-500/10 text-amber-400 ring-amber-500/20',
        'red' => 'bg-red-500/10 text-red-400 ring-red-500/20',
        'slate' => 'bg-slate-500/10 text-slate-400 ring-slate-500/20',
    ][$color];
    return '<span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-medium ring-1 ' . $cls . '">' . h($label) . '</span>';
}

/** حجم بایتی به گیگابایت خوانا؛ صفر یعنی سقف مشخصی ثبت نشده است. */
function wp_gb($bytes): string
{
    $gb = max(0, (int) $bytes) / 1073741824;
    if ($gb <= 0) {
        return '0';
    }
    $text = number_format($gb, $gb >= 100 ? 0 : 2);
    return rtrim(rtrim($text, '0'), '.');
}

/** صفحه‌بندی با حفظ فیلترها؛ $total و $per و $cur از بیرون آمده‌اند. */
function wp_pager(int $total, int $per, int $cur): string
{
    if ($total === 0) {
        return '';
    }
    $pages = max(1, (int) ceil($total / $per));
    $base = $_GET;
    unset($base['page'], $base['s'], $base['e']);
    $url = static fn(int $n): string => '?' . http_build_query(array_merge($base, ['page' => $n]));
    $btn = 'inline-flex h-8 min-w-[2rem] items-center justify-center rounded-lg px-2 text-xs transition';
    $html = '<div class="flex flex-wrap items-center justify-between gap-3 border-t border-white/5 px-4 py-3 text-[11px] text-slate-400">'
        . '<span>' . number_format($total) . ' مورد · صفحه‌ی ' . $cur . ' از ' . $pages . '</span><div class="flex items-center gap-1">';
    if ($cur > 1) {
        $html .= '<a href="' . h($url($cur - 1)) . '" class="' . $btn . ' text-slate-300 hover:bg-white/5">‹</a>';
    }
    for ($i = max(1, $cur - 2); $i <= min($pages, $cur + 2); $i++) {
        $on = $i === $cur ? 'bg-cyan-500 text-white' : 'text-slate-300 hover:bg-white/5';
        $html .= '<a href="' . h($url($i)) . '" class="' . $btn . ' ' . $on . '">' . $i . '</a>';
    }
    if ($cur < $pages) {
        $html .= '<a href="' . h($url($cur + 1)) . '" class="' . $btn . ' text-slate-300 hover:bg-white/5">›</a>';
    }
    return $html . '</div></div>';
}

/* ------------------------------------------------------------ عمل‌ها (POST) */

if (!web_panel_is_active()) {
    $state = 'inactive';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && wp_str($_GET['a'] ?? '') === 'login') {
    if (!wp_check_csrf()) {
        wp_redirect('?a=login&e=csrf');
    }
    $user = wp_digits($_POST['user'] ?? ''); // ارقام فارسی/عربی نام کاربری هم پذیرفته می‌شود
    $pass = wp_str($_POST['pass'] ?? '');
    if (web_panel_login($user, $pass)) {
        session_regenerate_id(true);
        $_SESSION['wp_ok'] = true;
        $_SESSION['wp_cred'] = web_panel_cred_fingerprint();
        $_SESSION['wp_login_at'] = time();
        $_SESSION['wp_last_at'] = time();
        $_SESSION['wp_at'] = date('Y/m/d H:i:s');
        $_SESSION['wp_ip'] = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $_SESSION['wp_welcome'] = true;
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        wp_redirect('?p=dashboard');
    }
    wp_redirect('?a=login&e=bad');
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && wp_str($_GET['a'] ?? '') === 'logout') {
    // خروج حتی با CSRF نامعتبر هم نشست را نابود می‌کند؛ کاربر نباید فکر کند خارج شده ولی نشست زنده باشد.
    wp_destroy_session();
    wp_redirect('?a=login');
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && wp_str($_GET['a'] ?? '') === 'theme') {
    if (!wp_logged_in() || !wp_check_csrf()) {
        wp_redirect('?a=login&e=csrf');
    }
    $theme = wp_str($_POST['theme'] ?? '');
    if (!array_key_exists($theme, WP_THEMES)) {
        wp_redirect('?p=settings&tab=theme&e=theme');
    }
    setting_set('web_panel_theme', $theme);
    wp_redirect('?p=settings&tab=theme&s=1');
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && wp_str($_GET['a'] ?? '') === 'branding') {
    if (!wp_logged_in() || !wp_check_csrf()) {
        wp_redirect('?a=login&e=csrf');
    }
    $title = trim((string) preg_replace('/\s+/u', ' ', wp_str($_POST['brand_title'] ?? '')));
    $subtitle = trim((string) preg_replace('/\s+/u', ' ', wp_str($_POST['brand_subtitle'] ?? '')));
    $anim = wp_str($_POST['brand_animation'] ?? 'dots');
    $btheme = wp_str($_POST['brand_theme'] ?? 'auto');
    $minSplash = wp_parse_int($_POST['brand_min_splash'] ?? '500');
    if (mb_strlen($title) > 80 || mb_strlen($subtitle) > 120
        || !in_array($anim, ['spinner', 'pulse', 'bar', 'dots'], true)
        || !in_array($btheme, ['auto', 'light', 'dark'], true)
        || $minSplash === null || $minSplash < 0 || $minSplash > 5000) {
        wp_redirect('?p=settings&tab=branding&e=brand_invalid');
    }
    // لوگو: اگر فایلی فرستاده شده، اول کامل بررسی و بعد جایگزین می‌شود.
    $logo = $_FILES['brand_logo'] ?? null;
    if (is_array($logo) && (int) ($logo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ((int) $logo['error'] !== UPLOAD_ERR_OK || (int) ($logo['size'] ?? 0) <= 0 || (int) $logo['size'] > 2097152
            || !is_uploaded_file((string) ($logo['tmp_name'] ?? ''))) {
            wp_redirect('?p=settings&tab=branding&e=brand_logo');
        }
        $info = @getimagesize((string) $logo['tmp_name']);
        $exts = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
        if ($info === false || !isset($exts[(string) ($info['mime'] ?? '')])) {
            wp_redirect('?p=settings&tab=branding&e=brand_logo');
        }
        $dir = SB_ROOT . '/storage/brand';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $name = 'logo-' . bin2hex(random_bytes(8)) . '.' . $exts[(string) $info['mime']];
        if (!move_uploaded_file((string) $logo['tmp_name'], $dir . '/' . $name)) {
            wp_redirect('?p=settings&tab=branding&e=brand_logo');
        }
        $old = trim((string) setting_get('brand_logo_file', ''));
        setting_set('brand_logo_file', $name);
        if ($old !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $old) === 1 && is_file($dir . '/' . $old)) {
            @unlink($dir . '/' . $old);
        }
    }
    setting_set('brand_title', $title);
    setting_set('brand_subtitle', $subtitle);
    setting_set('brand_animation', $anim);
    setting_set('brand_theme', $btheme);
    setting_set('brand_min_splash', (string) $minSplash);
    setting_set('brand_show_progress', isset($_POST['brand_show_progress']) ? '1' : '0');
    wp_redirect('?p=settings&tab=branding&s=1');
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && wp_str($_GET['a'] ?? '') === 'branding_logo_delete') {
    if (!wp_logged_in() || !wp_check_csrf()) {
        wp_redirect('?a=login&e=csrf');
    }
    $old = trim((string) setting_get('brand_logo_file', ''));
    if ($old !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $old) === 1) {
        $file = SB_ROOT . '/storage/brand/' . $old;
        if (is_file($file)) {
            @unlink($file);
        }
    }
    setting_set('brand_logo_file', '');
    wp_redirect('?p=settings&tab=branding&s=2');
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && wp_str($_GET['a'] ?? '') === 'password') {
    if (!wp_logged_in() || !wp_check_csrf()) {
        wp_redirect('?a=login&e=csrf');
    }
    $current = wp_str($_POST['current'] ?? '');
    $new = wp_str($_POST['new'] ?? '');
    $confirm = wp_str($_POST['confirm'] ?? '');
    if (web_panel_throttle_locked('pwchange')) {
        wp_redirect('?p=settings&tab=security&e=locked');
    }
    if (!password_verify($current, (string) setting_get('web_panel_hash', ''))) {
        web_panel_throttle_fail('pwchange');
        wp_redirect('?p=settings&tab=security&e=current');
    }
    web_panel_throttle_clear('pwchange');
    if (mb_strlen($new) < 10 || mb_strlen($new) > 128 || !hash_equals($new, $confirm)) {
        wp_redirect('?p=settings&tab=security&e=invalid');
    }
    setting_set('web_panel_hash', password_hash($new, PASSWORD_DEFAULT));
    if (function_exists('web_panel_store_password')) {
        web_panel_store_password($new);
    }
    setting_set('web_panel_pass_changed_at', date('Y-m-d H:i'));
    // نشست فعلی با اثر انگشت جدید ادامه می‌دهد؛ بقیه‌ی نشست‌ها در درخواست بعدی باطل می‌شوند.
    session_regenerate_id(true);
    $_SESSION['wp_cred'] = web_panel_cred_fingerprint();
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
    wp_redirect('?p=settings&tab=security&s=1');
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && wp_str($_GET['a'] ?? '') === 'product_save') {
    if (!wp_logged_in() || !wp_check_csrf()) {
        wp_redirect('?a=login&e=csrf');
    }
    $id = wp_parse_int($_POST['id'] ?? '0');
    $name = trim((string) preg_replace('/\s+/u', ' ', wp_str($_POST['name'] ?? '')));
    $price = wp_parse_int($_POST['price'] ?? '');
    $gb = wp_parse_int($_POST['volume'] ?? '', true);
    $days = wp_parse_int($_POST['days'] ?? '', true);
    $months = wp_parse_int($_POST['plan'] ?? '');
    $maxUsers = wp_parse_int($_POST['max_users'] ?? '', true);
    if ($id === null) {
        wp_redirect('?p=products&e=missing');
    }
    // انتخاب روش تحویل: 0 = تحویل دستی توسط مدیر، nx:<id> = پنل نکسورا / NX و pg:<id> = پنل پاسارگارد افزوده‌شده در ربات.
    $panelChoice = trim(wp_str($_POST['panel'] ?? '0'));
    $isPg = $panelChoice === 'pg' || preg_match('/^pg:\d+$/', $panelChoice) === 1;
    $panelId = 0;
    $pgPanelId = 0;
    $panelChoiceValid = true;
    if (preg_match('/^nx:(\d+)$/', $panelChoice, $pm) === 1) {
        $panelId = (int) $pm[1];
    } elseif (preg_match('/^pg:(\d+)$/', $panelChoice, $pm) === 1) {
        $pgPanelId = (int) $pm[1];
    } elseif ($panelChoice === 'pg') {
        $defaultPg = function_exists('pg_default_panel') ? pg_default_panel() : null;
        $pgPanelId = $defaultPg !== null ? (int) $defaultPg['id'] : 0;
        if ($pgPanelId <= 0) {
            $panelChoiceValid = false;
        }
    } elseif (ctype_digit($panelChoice)) {
        $panelId = (int) $panelChoice; // سازگاری با فرم قدیمی
    } else {
        $panelChoiceValid = false; // مقدار ناشناخته نباید بی‌صدا تحویل دستی شود.
    }
    // روش تحویل فعلی محصول؛ اگر پنلش غیرفعال یا قطع شده، حفظش مجاز است تا ویرایش آن را عوض نکند.
    $currentProduct = $id > 0 ? one('SELECT * FROM products WHERE id = ?', [$id]) : null;
    $keepNx = $currentProduct !== null && $panelId > 0
        && (int) ($currentProduct['nx_panel_id'] ?? 0) === $panelId && !empty($currentProduct['nx_enabled']);
    $keepPg = $currentProduct !== null && $isPg && !empty($currentProduct['pg_enabled'])
        && (int) ($currentProduct['pg_panel_id'] ?? 0) === $pgPanelId;
    $desc = trim(wp_str($_POST['description'] ?? ''));
    // شیوه‌ی نام کاربری نماینده، قالب نام تصادفی و تأیید دستی مدیر؛
    // برای محصول تحویل دستی هم ذخیره می‌شوند ولی اثری در تحویل ندارند.
    $usernameMode = trim(wp_str($_POST['username_mode'] ?? 'random'));
    $usernameTemplate = trim(wp_str($_POST['username_template'] ?? ''));
    $manualApprove = isset($_POST['manual_approve']) ? 1 : 0;
    // اگر ذخیره به‌خاطر خطا برگشت، همین سه مقدار در فرم از دست نمی‌روند.
    $_SESSION['wp_product_username_old'] = ['id' => $id, 'mode' => $usernameMode,
        'template' => $usernameTemplate, 'manual' => $manualApprove];
    $back = '?p=products' . ($id > 0 ? '&edit=' . $id : '&new=1');
    if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
        wp_redirect($back . '&e=name');
    }
    if ($price === null || $price < 1 || $price > 1000000000000) {
        wp_redirect($back . '&e=price');
    }
    if ($gb === null || $gb > 100000) {
        wp_redirect($back . '&e=volume');
    }
    if ($days === null || $days > 36500) {
        wp_redirect($back . '&e=days');
    }
    $currentPlan = $currentProduct !== null ? (int) $currentProduct['plan'] : 0;
    if ($months === null || (!plan_is_active($months) && $months !== $currentPlan)) {
        wp_redirect($back . '&e=plan');
    }
    if ($maxUsers === null || $maxUsers > 100000) {
        wp_redirect($back . '&e=users');
    }
    if (!$panelChoiceValid) {
        wp_redirect($back . '&e=panel');
    }
    if ($panelId > 0 && !$keepNx && one('SELECT id FROM nx_panels WHERE id = ? AND enabled = 1', [$panelId]) === null) {
        wp_redirect($back . '&e=panel');
    }
    if ($isPg && !$keepPg && one('SELECT id FROM pg_panels WHERE id = ? AND enabled = 1', [$pgPanelId]) === null) {
        wp_redirect($back . '&e=panel');
    }
    if (($panelId > 0 || $isPg) && ($gb <= 0 || $days <= 0 || $maxUsers <= 0)) {
        wp_redirect($back . '&e=nx');
    }
    if (mb_strlen($desc) > 500) {
        wp_redirect($back . '&e=desc');
    }
    if (!in_array($usernameMode, ['random', 'customer', 'choice'], true)) {
        wp_redirect($back . '&e=username_mode');
    }
    // قالب پیش از ذخیره اعتبارسنجی می‌شود و دلیل دقیق خطا به مدیر نشان داده می‌شود.
    $templateError = function_exists('reseller_username_template_validate')
        ? reseller_username_template_validate($usernameTemplate) : '';
    if ($templateError !== '') {
        $_SESSION['wp_product_error_msg'] = $templateError;
        wp_redirect($back . '&e=username_template');
    }
    $panelParam = $panelId > 0 ? $panelId : null;
    $nxEnabled = $panelId > 0 ? 1 : 0;
    $pgEnabled = $isPg ? 1 : 0;
    // ظرفیت نمایش‌داده‌شده به مشتری همان سقف کاربر محصول است.
    $panelLimit = max(1, $maxUsers);
    if ($id > 0) {
        if ($currentProduct === null) {
            wp_redirect('?p=products&e=missing');
        }
        q('UPDATE products SET name = ?, price = ?, plan = ?, panel_limit = ?, description = ?,
             nx_panel_id = ?, nx_enabled = ?, nx_data_gb = ?, nx_days = ?, nx_max_users = ?,
             pg_enabled = ?, pg_panel_id = ?, pg_data_gb = ?, pg_days = ?, pg_max_users = ?,
             username_mode = ?, username_template = ?, manual_approve = ? WHERE id = ?',
            [$name, $price, $months, $panelLimit, $desc,
             $panelParam, $nxEnabled, $nxEnabled ? $gb : 0, $nxEnabled ? $days : 0, $nxEnabled ? $maxUsers : 0,
             $pgEnabled, $pgEnabled ? $pgPanelId : null, $pgEnabled ? $gb : 0, $pgEnabled ? $days : 0, $pgEnabled ? $maxUsers : 0,
             $usernameMode, $usernameTemplate !== '' ? $usernameTemplate : null, $manualApprove, $id]);
    } else {
        q('INSERT INTO products (plan, name, price, panel_limit, description, created_at,
             nx_panel_id, nx_enabled, nx_data_gb, nx_days, nx_max_users,
             pg_enabled, pg_panel_id, pg_data_gb, pg_days, pg_max_users,
             username_mode, username_template, manual_approve)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$months, $name, $price, $panelLimit, $desc, now(),
             $panelParam, $nxEnabled, $nxEnabled ? $gb : 0, $nxEnabled ? $days : 0, $nxEnabled ? $maxUsers : 0,
             $pgEnabled, $pgEnabled ? $pgPanelId : null, $pgEnabled ? $gb : 0, $pgEnabled ? $days : 0, $pgEnabled ? $maxUsers : 0,
             $usernameMode, $usernameTemplate !== '' ? $usernameTemplate : null, $manualApprove]);
    }
    unset($_SESSION['wp_product_username_old'], $_SESSION['wp_product_error_msg']);
    wp_redirect('?p=products&s=1');
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && wp_str($_GET['a'] ?? '') === 'plan_save') {
    if (!wp_logged_in() || !wp_check_csrf()) {
        wp_redirect('?a=login&e=csrf');
    }
    $orig = wp_parse_int($_POST['orig'] ?? '0');
    $label = trim((string) preg_replace('/\s+/u', ' ', wp_str($_POST['label'] ?? '')));
    if ($orig === null) {
        wp_redirect('?p=categories&e=missing');
    }
    $back = $orig > 0 ? '?p=categories&edit=' . $orig : '?p=categories&new=1';
    if (mb_strlen($label) < 2 || mb_strlen($label) > 60) {
        wp_redirect($back . '&e=label');
    }
    if ($orig > 0) {
        if (one('SELECT months FROM plan_durations WHERE months = ?', [$orig]) === null) {
            wp_redirect('?p=categories&e=missing');
        }
        q('UPDATE plan_durations SET label = ? WHERE months = ?', [$label, $orig]);
        wp_redirect('?p=categories&s=1');
    }
    // مدت واقعی دسته‌بندی را مدیر به ماه وارد می‌کند؛ خودکار ساخته نمی‌شود.
    $months = wp_parse_int($_POST['months'] ?? '');
    if ($months === null || $months < 1 || $months > 120) {
        wp_redirect($back . '&e=months');
    }
    if (one('SELECT months FROM plan_durations WHERE months = ?', [$months]) !== null) {
        wp_redirect($back . '&e=months_exist');
    }
    try {
        q('INSERT INTO plan_durations (months, label, active, created_at) VALUES (?, ?, 1, ?)', [$months, $label, now()]);
    } catch (PDOException $e) {
        // ارسال هم‌زمان/تکراری نباید خطای ۵۰۰ یا پیام موفقیت اشتباه بسازد.
        error_log('[SimorghBot webpanel] plan insert: ' . $e->getMessage());
        wp_redirect($back . '&e=months_exist');
    }
    wp_redirect('?p=categories&s=1');
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && wp_str($_GET['a'] ?? '') === 'product_delete') {
    if (!wp_logged_in() || !wp_check_csrf()) {
        wp_redirect('?a=login&e=csrf');
    }
    $id = wp_parse_int($_POST['id'] ?? '');
    if ($id === null || one('SELECT id FROM products WHERE id = ?', [$id]) === null) {
        wp_redirect('?p=products&e=missing');
    }
    if (one('SELECT id FROM orders WHERE product_id = ? LIMIT 1', [$id]) !== null) {
        wp_redirect('?p=products&e=in_use');
    }
    if (one('SELECT id FROM panel_stock WHERE product_id = ? LIMIT 1', [$id]) !== null) {
        wp_redirect('?p=products&e=stock_in_use');
    }
    q('DELETE FROM products WHERE id = ?', [$id]);
    wp_redirect('?p=products&s=2');
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && wp_str($_GET['a'] ?? '') === 'plan_delete') {
    if (!wp_logged_in() || !wp_check_csrf()) {
        wp_redirect('?a=login&e=csrf');
    }
    $months = wp_parse_int($_POST['months'] ?? '');
    if ($months === null || one('SELECT months FROM plan_durations WHERE months = ?', [$months]) === null) {
        wp_redirect('?p=categories&e=missing');
    }
    if ((int) scalar('SELECT COUNT(*) FROM products WHERE plan = ?', [$months]) > 0) {
        wp_redirect('?p=categories&e=in_use');
    }
    q('DELETE FROM plan_durations WHERE months = ?', [$months]);
    wp_redirect('?p=categories&s=2');
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && wp_str($_GET['a'] ?? '') === 'plan_toggle') {
    if (!wp_logged_in() || !wp_check_csrf()) {
        wp_redirect('?a=login&e=csrf');
    }
    $months = wp_parse_int($_POST['months'] ?? '');
    $plan = $months === null ? null : one('SELECT active FROM plan_durations WHERE months = ?', [$months]);
    if ($plan === null) {
        wp_redirect('?p=categories&e=missing');
    }
    // آخرین دسته‌بندی فعال نباید غیرفعال شود؛ وگرنه فروشگاه بدون دسته‌بندی می‌ماند.
    if ((int) $plan['active'] === 1
        && (int) scalar('SELECT COUNT(*) FROM plan_durations WHERE active = 1') <= 1) {
        wp_redirect('?p=categories&e=last_active');
    }
    q('UPDATE plan_durations SET active = 1 - active WHERE months = ?', [$months]);
    wp_redirect('?p=categories&s=1');
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && wp_str($_GET['a'] ?? '') === 'reseller_op') {
    // پنل وب فقط در اختیار مدیر اصلی است؛ شناسه‌ی او برای ثبت رویداد به لایه داده می‌شود.
    if (!wp_logged_in() || !wp_check_csrf()) {
        wp_redirect('?a=login&e=csrf');
    }
    $kind = wp_str($_POST['kind'] ?? '');
    $id = wp_parse_int($_POST['id'] ?? '');
    $op = wp_str($_POST['op'] ?? '');
    $ops = ['sync', 'add_volume', 'extend_days', 'set_max_users', 'reset_password',
        'resend_credentials', 'set_suspended', 'delete'];
    $detail = '?p=resellers&rkind=' . urlencode($kind) . '&rid=' . (int) $id;
    if (!in_array($kind, ['nx', 'pg'], true) || $id === null || $id <= 0 || !in_array($op, $ops, true)) {
        $_SESSION['wp_reseller_error'] = 'درخواست معتبر نیست؛ صفحه را تازه‌سازی کنید و دوباره تلاش کنید.';
        wp_redirect('?p=resellers&e=op');
    }
    $fail = static function (string $message) use ($detail, $op): void {
        $_SESSION['wp_reseller_error'] = $message;
        // خطای حذف به همان مرحله‌ی تأیید برمی‌گردد تا مدیر دوباره تصمیم بگیرد.
        wp_redirect($detail . ($op === 'delete' ? '&confirm_delete=1' : '') . '&e=op');
    };
    if (!function_exists('reseller_sync')) {
        $fail('بخش مدیریت نماینده‌ها هنوز در دسترس نیست؛ کمی بعد دوباره تلاش کنید.');
    }
    $adminId = (int) setting_get('web_panel_user', '0');
    $amount = null;
    if ($op === 'add_volume') {
        $amount = wp_parse_int($_POST['gb'] ?? '');
        if ($amount === null || $amount < 1 || $amount > 100000) {
            $fail('حجم افزایشی را به گیگابایت، به‌صورت عددی بین ۱ تا ۱۰۰٬۰۰۰ وارد کنید.');
        }
    } elseif ($op === 'extend_days') {
        $amount = wp_parse_int($_POST['days'] ?? '');
        if ($amount === null || $amount < 1 || $amount > 36500) {
            $fail('مدت تمدید را به روز، به‌صورت عددی بین ۱ تا ۳۶٬۵۰۰ وارد کنید.');
        }
    } elseif ($op === 'set_max_users') {
        $amount = wp_parse_int($_POST['max_users'] ?? '');
        if ($amount === null || $amount < 1 || $amount > 100000) {
            $fail('سقف کاربر را به‌صورت عددی بین ۱ تا ۱۰۰٬۰۰۰ وارد کنید.');
        }
    } elseif ($op === 'delete' && wp_str($_POST['confirm_delete'] ?? '') !== '1') {
        $fail('برای حذف نماینده، تأیید نهایی را هم علامت بزنید.');
    }
    $suspend = wp_str($_POST['suspended'] ?? '') === '1';
    try {
        $result = match ($op) {
            'sync' => reseller_sync($kind, $id, $adminId),
            'add_volume' => reseller_add_volume($kind, $id, (int) $amount, $adminId),
            'extend_days' => reseller_extend_days($kind, $id, (int) $amount, $adminId),
            'set_max_users' => reseller_set_max_users($kind, $id, (int) $amount, $adminId),
            'reset_password' => reseller_reset_password($kind, $id, $adminId),
            'resend_credentials' => reseller_resend_credentials($kind, $id, $adminId),
            'set_suspended' => reseller_set_suspended($kind, $id, $suspend, $adminId),
            'delete' => reseller_delete($kind, $id, $adminId),
        };
    } catch (Throwable $e) {
        error_log('[SimorghBot webpanel] reseller ' . $op . ': ' . $e->getMessage());
        $result = ['ok' => false, 'error' => 'انجام عملیات ممکن نشد؛ کمی بعد دوباره تلاش کنید.'];
    }
    if (!is_array($result) || empty($result['ok'])) {
        $message = is_array($result) && is_string($result['error'] ?? null) && trim($result['error']) !== ''
            ? trim($result['error']) : 'انجام عملیات ممکن نشد؛ کمی بعد دوباره تلاش کنید.';
        $fail(mb_substr($message, 0, 500));
    }
    $_SESSION['wp_reseller_flash'] = match ($op) {
        'sync' => 'اطلاعات نماینده با پنل همگام‌سازی شد.',
        'add_volume' => 'حجم نماینده افزایش یافت.',
        'extend_days' => 'مدت نمایندگی تمدید شد.',
        'set_max_users' => 'سقف کاربر نماینده به‌روزرسانی شد.',
        'reset_password' => 'رمز عبور نماینده بازنشانی شد.',
        'resend_credentials' => 'مشخصات ورود دوباره برای مشتری ارسال شد.',
        'set_suspended' => $suspend ? 'نمایندگی تعلیق شد.' : 'نمایندگی دوباره فعال شد.',
        'delete' => 'نماینده حذف شد.',
        default => 'ذخیره شد.',
    };
    wp_redirect($op === 'delete' ? '?p=resellers&s=1' : $detail . '&s=1');
}

$state ??= wp_logged_in() ? 'panel' : 'login';
$page = wp_str($_GET['p'] ?? 'dashboard');
if (!array_key_exists($page, WP_PAGES)) {
    $page = 'dashboard';
}
$q = mb_substr(trim(wp_str($_GET['q'] ?? '')), 0, 60);
$like = '%' . $q . '%';
$cur = max(1, (int) wp_str($_GET['page'] ?? '1'));
$adminId = (string) setting_get('web_panel_user', '');

/* ------------------------------------------------------------ داده‌ها */

$D = [];
if ($state === 'panel') {
    switch ($page) {
        case 'dashboard':
            $D['users'] = (int) scalar('SELECT COUNT(*) FROM users');
            $D['revenue'] = (int) scalar("SELECT COALESCE(SUM(amount), 0) FROM orders WHERE status = 'completed'");
            $D['services'] = (int) scalar("SELECT COUNT(*) FROM panels WHERE status = 'active'");
            // فقط شارژهای در انتظار تأیید مدیر؛ همان مواردی که مقصد کارت نشان می‌دهد.
            $D['pending'] = (int) scalar("SELECT COUNT(*) FROM wallet_charges WHERE status = 'waiting_admin'");
            $D['today_sales'] = (int) scalar("SELECT COALESCE(SUM(amount),0) FROM orders WHERE status = 'completed' AND DATE(created_at) = CURDATE()");
            $D['today_orders'] = (int) scalar("SELECT COUNT(*) FROM orders WHERE status = 'completed' AND DATE(created_at) = CURDATE()");
            $D['today_users'] = (int) scalar('SELECT COUNT(*) FROM users WHERE DATE(joined_at) = CURDATE()');
            $D['recent'] = rows('SELECT o.user_id, o.amount, o.status, p.name AS pname FROM orders o
                LEFT JOIN products p ON p.id = o.product_id ORDER BY o.id DESC LIMIT 8');
            break;

        case 'users':
            $uid = (int) wp_digits($_GET['uid'] ?? '');
            if ($uid > 0) {
                $D['detail'] = one('SELECT user_id, username, first_name, balance, phone, joined_at FROM users WHERE user_id = ?', [$uid]);
                $D['d_orders'] = rows('SELECT o.amount, o.status, o.created_at, p.name AS pname FROM orders o
                    LEFT JOIN products p ON p.id = o.product_id WHERE o.user_id = ? ORDER BY o.id DESC LIMIT 10', [$uid]);
                $D['d_charges'] = rows('SELECT id, amount, status, created_at FROM wallet_charges WHERE user_id = ? ORDER BY id DESC LIMIT 10', [$uid]);
                break;
            }
            $where = [];
            $params = [];
            if ($q !== '') {
                $where[] = '(CAST(u.user_id AS CHAR) LIKE ? OR u.username LIKE ? OR u.first_name LIKE ?)';
                array_push($params, $like, $like, $like);
            }
            $f = wp_str($_GET['f'] ?? '');
            if ($f === 'orders') {
                $where[] = 'EXISTS (SELECT 1 FROM orders o WHERE o.user_id = u.user_id)';
            } elseif ($f === 'none') {
                $where[] = 'NOT EXISTS (SELECT 1 FROM orders o WHERE o.user_id = u.user_id)';
            }
            $sqlWhere = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
            $D['total'] = (int) scalar('SELECT COUNT(*) FROM users u' . $sqlWhere, $params);
            $per = WP_PER['users'];
            $pages = max(1, (int) ceil($D['total'] / $per));
            $cur = min($cur, $pages);
            $D['rows'] = rows('SELECT u.user_id, u.username, (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.user_id) AS cnt
                FROM users u' . $sqlWhere . ' ORDER BY u.user_id DESC LIMIT ' . $per . ' OFFSET ' . (($cur - 1) * $per), $params);
            break;

        case 'orders':
            $where = [];
            $params = [];
            if ($q !== '') {
                $where[] = '(CAST(o.user_id AS CHAR) LIKE ? OR p.name LIKE ?)';
                array_push($params, $like, $like);
            }
            $st = wp_str($_GET['st'] ?? '');
            if ($st !== '') {
                $where[] = 'o.status = ?';
                $params[] = $st;
            }
            $sqlWhere = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
            $D['statuses'] = rows('SELECT DISTINCT status FROM orders ORDER BY status');
            $D['total'] = (int) scalar('SELECT COUNT(*) FROM orders o LEFT JOIN products p ON p.id = o.product_id' . $sqlWhere, $params);
            $per = WP_PER['orders'];
            $pages = max(1, (int) ceil($D['total'] / $per));
            $cur = min($cur, $pages);
            $D['rows'] = rows('SELECT o.id, o.user_id, o.amount, o.status, o.created_at, p.name AS pname FROM orders o
                LEFT JOIN products p ON p.id = o.product_id' . $sqlWhere . ' ORDER BY o.id DESC LIMIT ' . $per . ' OFFSET ' . (($cur - 1) * $per), $params);
            break;

        case 'transactions':
            $D['waiting'] = (int) scalar("SELECT COUNT(*) FROM wallet_charges WHERE status = 'waiting_admin'");
            $D['all'] = (int) scalar('SELECT COUNT(*) FROM wallet_charges');
            $D['sum'] = (int) scalar("SELECT COALESCE(SUM(amount), 0) FROM orders WHERE status = 'completed'");
            $where = [];
            $params = [];
            if ($q !== '') {
                $where[] = '(CAST(user_id AS CHAR) LIKE ? OR CAST(id AS CHAR) LIKE ?)';
                array_push($params, $like, $like);
            }
            $st = wp_str($_GET['st'] ?? '');
            if ($st !== '') {
                $where[] = 'status = ?';
                $params[] = $st;
            }
            $sqlWhere = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
            $D['statuses'] = rows('SELECT DISTINCT status FROM wallet_charges ORDER BY status');
            $D['total'] = (int) scalar('SELECT COUNT(*) FROM wallet_charges' . $sqlWhere, $params);
            $per = WP_PER['transactions'];
            $pages = max(1, (int) ceil($D['total'] / $per));
            $cur = min($cur, $pages);
            $D['rows'] = rows('SELECT id, user_id, amount, status, created_at FROM wallet_charges' . $sqlWhere
                . ' ORDER BY id DESC LIMIT ' . $per . ' OFFSET ' . (($cur - 1) * $per), $params);
            break;

        case 'products':
            $D['plans'] = plan_durations(true);
            // همه‌ی پنل‌های افزوده‌شده در ربات با نامشان نشان داده می‌شوند؛ غیرفعال‌ها مشخص‌اند.
            $D['panels'] = rows('SELECT id, name, enabled FROM nx_panels ORDER BY enabled DESC, name');
            $D['pg_panels'] = rows('SELECT id, name, enabled FROM pg_panels ORDER BY enabled DESC, name');
            $D['edit'] = (int) wp_str($_GET['edit'] ?? '0') > 0 ? one('SELECT * FROM products WHERE id = ?', [(int) wp_str($_GET['edit'] ?? '0')]) : null;
            // دسته‌بندی فعلی محصولِ در حال ویرایش، حتی اگر غیرفعال شده باشد، در فهرست می‌ماند.
            if ($D['edit'] !== null) {
                $editPlan = (int) $D['edit']['plan'];
                $known = array_map(static fn(array $pl): int => (int) $pl['months'], $D['plans']);
                if (!in_array($editPlan, $known, true)) {
                    $row = plan_find($editPlan);
                    if ($row !== null) {
                        $D['plans'][] = $row;
                    }
                }
            }
            $where = [];
            $params = [];
            if ($q !== '') {
                $where[] = 'p.name LIKE ?';
                $params[] = $like;
            }
            $sqlWhere = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
            $D['total'] = (int) scalar('SELECT COUNT(*) FROM products p' . $sqlWhere, $params);
            $per = WP_PER['products'];
            $pages = max(1, (int) ceil($D['total'] / $per));
            $cur = min($cur, $pages);
            $D['rows'] = rows('SELECT p.id, p.name, p.price, p.plan, p.nx_data_gb, p.nx_days, p.nx_enabled, p.pg_enabled, p.pg_data_gb, p.pg_days,
                    CASE WHEN p.pg_enabled = 1 THEN pp.name ELSE np.name END AS panel
                FROM products p LEFT JOIN nx_panels np ON np.id = p.nx_panel_id
                LEFT JOIN pg_panels pp ON pp.id = p.pg_panel_id' . $sqlWhere
                . ' ORDER BY p.plan, p.price LIMIT ' . $per . ' OFFSET ' . (($cur - 1) * $per), $params);
            break;

        case 'categories':
            $D['rows'] = plan_durations(false);
            $D['counts'] = [];
            foreach (rows('SELECT plan, COUNT(*) AS cnt FROM products GROUP BY plan') as $c) {
                $D['counts'][(int) $c['plan']] = (int) $c['cnt'];
            }
            $D['edit'] = (int) wp_str($_GET['edit'] ?? '0') > 0 ? plan_find((int) $_GET['edit']) : null;
            $D['next'] = (int) scalar('SELECT COALESCE(MAX(months), 0) + 1 FROM plan_durations');
            break;

        case 'resellers':
            // فقط پنل‌های واقعاً افزوده‌شده در ربات، با نام و نوعشان، در فیلتر می‌آیند.
            $D['panels'] = rows('SELECT id, name, enabled FROM nx_panels ORDER BY enabled DESC, name');
            $D['pg_panels'] = rows('SELECT id, name, enabled FROM pg_panels ORDER BY enabled DESC, name');
            $D['available'] = function_exists('reseller_list') && function_exists('reseller_get');
            $D['rows'] = [];
            $D['total'] = 0;
            $D['detail'] = null;
            $D['load_error'] = '';
            $rkind = wp_str($_GET['rkind'] ?? '');
            $rid = (int) wp_digits($_GET['rid'] ?? '');
            if ($rid > 0 && in_array($rkind, ['nx', 'pg'], true)) {
                if ($D['available']) {
                    try {
                        $detail = reseller_get($rkind, $rid);
                        $D['detail'] = is_array($detail) && $detail !== [] ? $detail : null;
                    } catch (Throwable $e) {
                        error_log('[SimorghBot webpanel] reseller_get: ' . $e->getMessage());
                        $D['load_error'] = 'خواندن مشخصات نماینده ممکن نشد؛ کمی بعد دوباره تلاش کنید.';
                    }
                }
                break;
            }
            $kind = wp_str($_GET['kind'] ?? '');
            if (!in_array($kind, ['nx', 'pg'], true)) {
                $kind = '';
            }
            $status = wp_str($_GET['status'] ?? '');
            if (!in_array($status, ['active', 'suspended', 'expired', 'error'], true)) {
                $status = '';
            }
            // شناسه‌ی پنل در دو جدول جدا ممکن است یکی باشد؛ نوع پنل همراهش می‌آید (nx:3 یا pg:3).
            $panel = wp_str($_GET['panel'] ?? '');
            $panelId = 0;
            if (preg_match('/^(nx|pg):(\d+)$/', $panel, $pm) === 1) {
                $kind = $pm[1];
                $panelId = (int) $pm[2];
            } else {
                $panel = '';
            }
            $D['kind'] = $kind;
            $D['status'] = $status;
            $D['panel'] = $panel;
            if ($D['available']) {
                try {
                    $list = reseller_list(
                        ['q' => $q, 'kind' => $kind, 'panel_id' => $panelId, 'status' => $status],
                        $cur,
                        WP_PER['resellers']
                    );
                    $D['rows'] = is_array($list['rows'] ?? null) ? $list['rows'] : [];
                    $D['total'] = max(0, (int) ($list['total'] ?? 0));
                    $cur = max(1, (int) ($list['page'] ?? $cur));
                } catch (Throwable $e) {
                    error_log('[SimorghBot webpanel] reseller_list: ' . $e->getMessage());
                    $D['load_error'] = 'خواندن فهرست نماینده‌ها ممکن نشد؛ کمی بعد دوباره تلاش کنید.';
                }
            }
            break;

        case 'settings':
            $D['mysql'] = (string) scalar('SELECT VERSION()');
            break;
    }
}

$cur = max(1, $cur);
$welcome = $state === 'panel' && !empty($_SESSION['wp_welcome']);
unset($_SESSION['wp_welcome']);
$secErr = match (wp_str($_GET['e'] ?? '')) {
    'current' => 'رمز فعلی درست نیست؛ دوباره وارد کنید.',
    'invalid' => 'رمز جدید باید دست‌کم ۱۰ نویسه باشد و با تکرارش یکی باشد.',
    'locked' => 'به‌دلیل تلاش‌های ناموفق، ۱۵ دقیقه دیگر دوباره تلاش کنید.',
    default => '',
};
$loginErr = match (wp_str($_GET['e'] ?? '')) {
    'bad' => 'نام کاربری یا رمز عبور درست نیست. پس از ۵ تلاش ناموفق، ورود ۱۵ دقیقه قفل می‌شود.',
    'csrf' => 'نشست منقضی شده است؛ صفحه را تازه‌سازی کنید و دوباره تلاش کنید.',
    default => '',
};
$flash = '';
$flashKey = wp_str($_GET['s'] ?? '');
// پیام دقیق عملیات نماینده‌ها یک بار از نشست خوانده می‌شود و با همان toast نمایش داده می‌شود.
$resellerErr = '';
if ($page === 'resellers' && $flashKey !== ''
    && is_string($_SESSION['wp_reseller_flash'] ?? null) && $_SESSION['wp_reseller_flash'] !== '') {
    $flash = $_SESSION['wp_reseller_flash'];
}
unset($_SESSION['wp_reseller_flash']);
if ($page === 'resellers' && wp_str($_GET['e'] ?? '') !== ''
    && is_string($_SESSION['wp_reseller_error'] ?? null) && $_SESSION['wp_reseller_error'] !== '') {
    $resellerErr = $_SESSION['wp_reseller_error'];
}
unset($_SESSION['wp_reseller_error']);
if ($flash === '' && in_array($flashKey, ['1', '2'], true)) {
    $flash = match ($page) {
        'products' => $flashKey === '2' ? 'محصول حذف شد.' : 'محصول ذخیره شد.',
        'categories' => $flashKey === '2' ? 'دسته‌بندی حذف شد.' : 'تغییرات دسته‌بندی ذخیره شد.',
        'settings' => wp_str($_GET['tab'] ?? '') === 'theme' ? 'ظاهر پنل تغییر کرد.' : (wp_str($_GET['tab'] ?? '') === 'branding' ? ($flashKey === '2' ? 'لوگو حذف شد و لوگوی پیش‌فرض برگشت.' : 'برندینگ ذخیره شد.') : 'رمز عبور تغییر کرد.'),
        default => 'ذخیره شد.',
    };
}
$errKey = wp_str($_GET['e'] ?? '');
$productErr = [
    'name' => 'نام محصول باید ۲ تا ۱۲۰ نویسه باشد.',
    'price' => 'قیمت محصول را درست وارد کنید.',
    'volume' => 'حجم محصول را درست وارد کنید.',
    'days' => 'مدت محصول را درست وارد کنید.',
    'plan' => 'دسته‌بندی انتخاب‌شده فعال نیست؛ دسته‌بندی دیگری انتخاب کنید.',
    'panel' => 'پنل انتخاب‌شده فعال یا متصل نیست؛ اول آن را در ربات فعال کنید یا پنل دیگری انتخاب کنید.',
    'nx' => 'برای تحویل خودکار، حجم، مدت و سقف کاربر باید بیشتر از صفر باشند.',
    'users' => 'سقف کاربر را درست وارد کنید.',
    'desc' => 'توضیحات محصول نباید بیشتر از ۵۰۰ نویسه باشد.',
    'username_mode' => 'شیوه‌ی نام کاربری را درست انتخاب کنید.',
    'username_template' => 'قالب نام کاربری درست نیست؛ آن را اصلاح کنید و دوباره ذخیره کنید.',
    'missing' => 'این محصول دیگر وجود ندارد.',
    'in_use' => 'این محصول سفارش دارد و قابل حذف نیست.',
    'stock_in_use' => 'برای این محصول موجودی دستی ثبت شده است و قابل حذف نیست؛ اول موجودی‌های دستی آن را حذف کنید.',
];
$catErr = [
    'label' => 'عنوان دسته‌بندی باید ۲ تا ۶۰ نویسه باشد.',
    'months' => 'مدت دسته‌بندی را به ماه، به‌صورت عددی بین ۱ تا ۱۲۰ وارد کنید.',
    'months_exist' => 'دسته‌بندی با این مدت از قبل وجود دارد؛ مدت دیگری وارد کنید.',
    'missing' => 'این دسته‌بندی دیگر وجود ندارد.',
    'in_use' => 'این دسته‌بندی محصول دارد و قابل حذف نیست؛ اول محصول‌ها را به دسته‌بندی دیگری منتقل کنید.',
    'last_active' => 'این آخرین دسته‌بندی فعال است و نمی‌توان آن را غیرفعال کرد؛ اول دسته‌بندی دیگری را فعال کنید.',
];
$tab = wp_str($_GET['tab'] ?? 'security');
if (!in_array($tab, ['security', 'theme', 'branding', 'system'], true)) {
    $tab = 'security';
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title><?= h($state === 'panel' ? WP_PAGES[$page] . ' | پنل سیمرغ' : 'ورود | پنل سیمرغ') ?></title>
    <link href="assets/vazirmatn.css" rel="stylesheet">
    <!-- استایل پنل به‌صورت داخلی و آماده است؛ به فایل یا اسکریپت خارجی وابسته نیست. -->
    <style>*,:after,:before{--tw-border-spacing-x:0;--tw-border-spacing-y:0;--tw-translate-x:0;--tw-translate-y:0;--tw-rotate:0;--tw-skew-x:0;--tw-skew-y:0;--tw-scale-x:1;--tw-scale-y:1;--tw-pan-x: ;--tw-pan-y: ;--tw-pinch-zoom: ;--tw-scroll-snap-strictness:proximity;--tw-gradient-from-position: ;--tw-gradient-via-position: ;--tw-gradient-to-position: ;--tw-ordinal: ;--tw-slashed-zero: ;--tw-numeric-figure: ;--tw-numeric-spacing: ;--tw-numeric-fraction: ;--tw-ring-inset: ;--tw-ring-offset-width:0px;--tw-ring-offset-color:#fff;--tw-ring-color:rgba(59,130,246,.5);--tw-ring-offset-shadow:0 0 #0000;--tw-ring-shadow:0 0 #0000;--tw-shadow:0 0 #0000;--tw-shadow-colored:0 0 #0000;--tw-blur: ;--tw-brightness: ;--tw-contrast: ;--tw-grayscale: ;--tw-hue-rotate: ;--tw-invert: ;--tw-saturate: ;--tw-sepia: ;--tw-drop-shadow: ;--tw-backdrop-blur: ;--tw-backdrop-brightness: ;--tw-backdrop-contrast: ;--tw-backdrop-grayscale: ;--tw-backdrop-hue-rotate: ;--tw-backdrop-invert: ;--tw-backdrop-opacity: ;--tw-backdrop-saturate: ;--tw-backdrop-sepia: ;--tw-contain-size: ;--tw-contain-layout: ;--tw-contain-paint: ;--tw-contain-style: }::backdrop{--tw-border-spacing-x:0;--tw-border-spacing-y:0;--tw-translate-x:0;--tw-translate-y:0;--tw-rotate:0;--tw-skew-x:0;--tw-skew-y:0;--tw-scale-x:1;--tw-scale-y:1;--tw-pan-x: ;--tw-pan-y: ;--tw-pinch-zoom: ;--tw-scroll-snap-strictness:proximity;--tw-gradient-from-position: ;--tw-gradient-via-position: ;--tw-gradient-to-position: ;--tw-ordinal: ;--tw-slashed-zero: ;--tw-numeric-figure: ;--tw-numeric-spacing: ;--tw-numeric-fraction: ;--tw-ring-inset: ;--tw-ring-offset-width:0px;--tw-ring-offset-color:#fff;--tw-ring-color:rgba(59,130,246,.5);--tw-ring-offset-shadow:0 0 #0000;--tw-ring-shadow:0 0 #0000;--tw-shadow:0 0 #0000;--tw-shadow-colored:0 0 #0000;--tw-blur: ;--tw-brightness: ;--tw-contrast: ;--tw-grayscale: ;--tw-hue-rotate: ;--tw-invert: ;--tw-saturate: ;--tw-sepia: ;--tw-drop-shadow: ;--tw-backdrop-blur: ;--tw-backdrop-brightness: ;--tw-backdrop-contrast: ;--tw-backdrop-grayscale: ;--tw-backdrop-hue-rotate: ;--tw-backdrop-invert: ;--tw-backdrop-opacity: ;--tw-backdrop-saturate: ;--tw-backdrop-sepia: ;--tw-contain-size: ;--tw-contain-layout: ;--tw-contain-paint: ;--tw-contain-style: }/*! tailwindcss v3.4.17 | MIT License | https://tailwindcss.com*/*,:after,:before{box-sizing:border-box;border:0 solid #e5e7eb}:after,:before{--tw-content:""}:host,html{line-height:1.5;-webkit-text-size-adjust:100%;-moz-tab-size:4;-o-tab-size:4;tab-size:4;font-family:ui-sans-serif,system-ui,sans-serif,Apple Color Emoji,Segoe UI Emoji,Segoe UI Symbol,Noto Color Emoji;font-feature-settings:normal;font-variation-settings:normal;-webkit-tap-highlight-color:transparent}body{margin:0;line-height:inherit}hr{height:0;color:inherit;border-top-width:1px}abbr:where([title]){-webkit-text-decoration:underline dotted;text-decoration:underline dotted}h1,h2,h3,h4,h5,h6{font-size:inherit;font-weight:inherit}a{color:inherit;text-decoration:inherit}b,strong{font-weight:bolder}code,kbd,pre,samp{font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,Liberation Mono,Courier New,monospace;font-feature-settings:normal;font-variation-settings:normal;font-size:1em}small{font-size:80%}sub,sup{font-size:75%;line-height:0;position:relative;vertical-align:baseline}sub{bottom:-.25em}sup{top:-.5em}table{text-indent:0;border-color:inherit;border-collapse:collapse}button,input,optgroup,select,textarea{font-family:inherit;font-feature-settings:inherit;font-variation-settings:inherit;font-size:100%;font-weight:inherit;line-height:inherit;letter-spacing:inherit;color:inherit;margin:0;padding:0}button,select{text-transform:none}button,input:where([type=button]),input:where([type=reset]),input:where([type=submit]){-webkit-appearance:button;background-color:transparent;background-image:none}:-moz-focusring{outline:auto}:-moz-ui-invalid{box-shadow:none}progress{vertical-align:baseline}::-webkit-inner-spin-button,::-webkit-outer-spin-button{height:auto}[type=search]{-webkit-appearance:textfield;outline-offset:-2px}::-webkit-search-decoration{-webkit-appearance:none}::-webkit-file-upload-button{-webkit-appearance:button;font:inherit}summary{display:list-item}blockquote,dd,dl,figure,h1,h2,h3,h4,h5,h6,hr,p,pre{margin:0}fieldset{margin:0}fieldset,legend{padding:0}menu,ol,ul{list-style:none;margin:0;padding:0}dialog{padding:0}textarea{resize:vertical}input::-moz-placeholder,textarea::-moz-placeholder{opacity:1;color:#9ca3af}input::placeholder,textarea::placeholder{opacity:1;color:#9ca3af}[role=button],button{cursor:pointer}:disabled{cursor:default}audio,canvas,embed,iframe,img,object,svg,video{display:block;vertical-align:middle}img,video{max-width:100%;height:auto}[hidden]:where(:not([hidden=until-found])){display:none}.pointer-events-none{pointer-events:none}.static{position:static}.fixed{position:fixed}.absolute{position:absolute}.relative{position:relative}.sticky{position:sticky}.inset-0{inset:0}.inset-x-0{left:0;right:0}.inset-y-0{top:0;bottom:0}.-bottom-40{bottom:-10rem}.-left-40{left:-10rem}.-right-40{right:-10rem}.-top-40{top:-10rem}.bottom-0{bottom:0}.left-1\/2{left:50%}.left-3{left:.75rem}.right-0{right:0}.right-3{right:.75rem}.top-0{top:0}.top-20{top:5rem}.isolate{isolation:isolate}.z-40{z-index:40}.z-50{z-index:50}.mx-auto{margin-left:auto;margin-right:auto}.mb-1\.5{margin-bottom:.375rem}.mb-2{margin-bottom:.5rem}.mb-4{margin-bottom:1rem}.mb-5{margin-bottom:1.25rem}.mb-6{margin-bottom:1.5rem}.mb-7{margin-bottom:1.75rem}.mt-1{margin-top:.25rem}.mt-1\.5{margin-top:.375rem}.mt-10{margin-top:2.5rem}.mt-2{margin-top:.5rem}.mt-3{margin-top:.75rem}.mt-4{margin-top:1rem}.mt-5{margin-top:1.25rem}.mt-6{margin-top:1.5rem}.mt-7{margin-top:1.75rem}.block{display:block}.inline-block{display:inline-block}.flex{display:flex}.inline-flex{display:inline-flex}.table{display:table}.grid{display:grid}.hidden{display:none}.h-0\.5{height:.125rem}.h-1\.5{height:.375rem}.h-10{height:2.5rem}.h-11{height:2.75rem}.h-14{height:3.5rem}.h-16{height:4rem}.h-3\.5{height:.875rem}.h-4{height:1rem}.h-5{height:1.25rem}.h-7{height:1.75rem}.h-8{height:2rem}.h-9{height:2.25rem}.h-96{height:24rem}.h-full{height:100%}.min-h-screen{min-height:100vh}.w-1\.5{width:.375rem}.w-10{width:2.5rem}.w-12{width:3rem}.w-14{width:3.5rem}.w-3\.5{width:.875rem}.w-4{width:1rem}.w-5{width:1.25rem}.w-7{width:1.75rem}.w-72{width:18rem}.w-8{width:2rem}.w-9{width:2.25rem}.w-96{width:24rem}.w-full{width:100%}.min-w-0{min-width:0}.min-w-\[2rem\]{min-width:2rem}.min-w-\[8rem\]{min-width:8rem}.min-w-\[9rem\]{min-width:9rem}.max-w-5xl{max-width:64rem}.max-w-md{max-width:28rem}.max-w-sm{max-width:24rem}.shrink-0{flex-shrink:0}.-translate-x-1\/2{--tw-translate-x:-50%}.-translate-x-1\/2,.transform{transform:translate(var(--tw-translate-x),var(--tw-translate-y)) rotate(var(--tw-rotate)) skewX(var(--tw-skew-x)) skewY(var(--tw-skew-y)) scaleX(var(--tw-scale-x)) scaleY(var(--tw-scale-y))}.cursor-pointer{cursor:pointer}.grid-cols-1{grid-template-columns:repeat(1,minmax(0,1fr))}.grid-cols-2{grid-template-columns:repeat(2,minmax(0,1fr))}.grid-cols-5{grid-template-columns:repeat(5,minmax(0,1fr))}.flex-col{flex-direction:column}.flex-wrap{flex-wrap:wrap}.items-end{align-items:flex-end}.items-center{align-items:center}.justify-end{justify-content:flex-end}.justify-center{justify-content:center}.justify-between{justify-content:space-between}.gap-1{gap:.25rem}.gap-1\.5{gap:.375rem}.gap-2{gap:.5rem}.gap-2\.5{gap:.625rem}.gap-3{gap:.75rem}.gap-4{gap:1rem}.space-y-2>:not([hidden])~:not([hidden]){--tw-space-y-reverse:0;margin-top:calc(.5rem*(1 - var(--tw-space-y-reverse)));margin-bottom:calc(.5rem*var(--tw-space-y-reverse))}.space-y-4>:not([hidden])~:not([hidden]){--tw-space-y-reverse:0;margin-top:calc(1rem*(1 - var(--tw-space-y-reverse)));margin-bottom:calc(1rem*var(--tw-space-y-reverse))}.divide-y>:not([hidden])~:not([hidden]){--tw-divide-y-reverse:0;border-top-width:calc(1px*(1 - var(--tw-divide-y-reverse)));border-bottom-width:calc(1px*var(--tw-divide-y-reverse))}.divide-white\/5>:not([hidden])~:not([hidden]){border-color:hsla(0,0%,100%,.05)}.overflow-hidden,.truncate{overflow:hidden}.truncate{text-overflow:ellipsis;white-space:nowrap}.whitespace-normal{white-space:normal}.whitespace-nowrap{white-space:nowrap}.rounded{border-radius:.25rem}.rounded-2xl{border-radius:1rem}.rounded-3xl{border-radius:1.5rem}.rounded-full{border-radius:9999px}.rounded-lg{border-radius:.5rem}.rounded-md{border-radius:.375rem}.rounded-xl{border-radius:.75rem}.border{border-width:1px}.border-b{border-bottom-width:1px}.border-l{border-left-width:1px}.border-t{border-top-width:1px}.border-emerald-500\/30{border-color:rgba(16,185,129,.3)}.border-red-500\/20{border-color:rgba(239,68,68,.2)}.border-slate-600{--tw-border-opacity:1;border-color:rgb(71 85 105/var(--tw-border-opacity,1))}.border-white\/10{border-color:hsla(0,0%,100%,.1)}.border-white\/5{border-color:hsla(0,0%,100%,.05)}.bg-\[\#0a0f1b\]{--tw-bg-opacity:1;background-color:rgb(10 15 27/var(--tw-bg-opacity,1))}.bg-\[\#0b1322\]{--tw-bg-opacity:1;background-color:rgb(11 19 34/var(--tw-bg-opacity,1))}.bg-\[\#0c1424\]{--tw-bg-opacity:1;background-color:rgb(12 20 36/var(--tw-bg-opacity,1))}.bg-\[\#0c1424\]\/90{background-color:rgba(12,20,36,.9)}.bg-\[\#0c1424\]\/95{background-color:rgba(12,20,36,.95)}.bg-amber-500\/10{background-color:rgba(245,158,11,.1)}.bg-amber-500\/70{background-color:rgba(245,158,11,.7)}.bg-black\/60{background-color:rgba(0,0,0,.6)}.bg-blue-500\/70{background-color:rgba(59,130,246,.7)}.bg-blue-600\/10{background-color:rgba(37,99,235,.1)}.bg-cyan-400{--tw-bg-opacity:1;background-color:rgb(34 211 238/var(--tw-bg-opacity,1))}.bg-cyan-500{--tw-bg-opacity:1;background-color:rgb(6 182 212/var(--tw-bg-opacity,1))}.bg-cyan-500\/10{background-color:rgba(6,182,212,.1)}.bg-cyan-500\/15{background-color:rgba(6,182,212,.15)}.bg-cyan-500\/70{background-color:rgba(6,182,212,.7)}.bg-emerald-500{--tw-bg-opacity:1;background-color:rgb(16 185 129/var(--tw-bg-opacity,1))}.bg-emerald-500\/10{background-color:rgba(16,185,129,.1)}.bg-emerald-500\/15{background-color:rgba(16,185,129,.15)}.bg-emerald-500\/70{background-color:rgba(16,185,129,.7)}.bg-red-500\/10{background-color:rgba(239,68,68,.1)}.bg-rose-500\/70{background-color:rgba(244,63,94,.7)}.bg-slate-500\/10{background-color:rgba(100,116,139,.1)}.bg-transparent{background-color:transparent}.bg-white\/5{background-color:hsla(0,0%,100%,.05)}.bg-white\/\[0\.03\]{background-color:hsla(0,0%,100%,.03)}.object-cover{-o-object-fit:cover;object-fit:cover}.p-1{padding:.25rem}.p-3{padding:.75rem}.p-4{padding:1rem}.p-5{padding:1.25rem}.p-6{padding:1.5rem}.p-7{padding:1.75rem}.p-8{padding:2rem}.px-2{padding-left:.5rem;padding-right:.5rem}.px-2\.5{padding-left:.625rem;padding-right:.625rem}.px-3{padding-left:.75rem;padding-right:.75rem}.px-4{padding-left:1rem;padding-right:1rem}.px-5{padding-left:1.25rem;padding-right:1.25rem}.py-0\.5{padding-top:.125rem;padding-bottom:.125rem}.py-1\.5{padding-top:.375rem;padding-bottom:.375rem}.py-10{padding-top:2.5rem;padding-bottom:2.5rem}.py-12{padding-top:3rem;padding-bottom:3rem}.py-2{padding-top:.5rem;padding-bottom:.5rem}.py-2\.5{padding-top:.625rem;padding-bottom:.625rem}.py-3{padding-top:.75rem;padding-bottom:.75rem}.py-4{padding-top:1rem;padding-bottom:1rem}.py-8{padding-top:2rem;padding-bottom:2rem}.pb-28{padding-bottom:7rem}.pb-3{padding-bottom:.75rem}.pb-4{padding-bottom:1rem}.pl-11{padding-left:2.75rem}.pl-4{padding-left:1rem}.pr-10{padding-right:2.5rem}.pt-1{padding-top:.25rem}.pt-2{padding-top:.5rem}.pt-4{padding-top:1rem}.pt-5{padding-top:1.25rem}.text-center{text-align:center}.font-mono{font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,Liberation Mono,Courier New,monospace}.text-2xl{font-size:1.5rem;line-height:2rem}.text-\[10px\]{font-size:10px}.text-\[11px\]{font-size:11px}.text-base{font-size:1rem;line-height:1.5rem}.text-lg{font-size:1.125rem;line-height:1.75rem}.text-sm{font-size:.875rem;line-height:1.25rem}.text-xl{font-size:1.25rem;line-height:1.75rem}.text-xs{font-size:.75rem;line-height:1rem}.font-bold{font-weight:700}.font-medium{font-weight:500}.font-normal{font-weight:400}.font-semibold{font-weight:600}.leading-6{line-height:1.5rem}.leading-7{line-height:1.75rem}.text-amber-400{--tw-text-opacity:1;color:rgb(251 191 36/var(--tw-text-opacity,1))}.text-cyan-300{--tw-text-opacity:1;color:rgb(103 232 249/var(--tw-text-opacity,1))}.text-cyan-400{--tw-text-opacity:1;color:rgb(34 211 238/var(--tw-text-opacity,1))}.text-emerald-300{--tw-text-opacity:1;color:rgb(110 231 183/var(--tw-text-opacity,1))}.text-emerald-400{--tw-text-opacity:1;color:rgb(52 211 153/var(--tw-text-opacity,1))}.text-red-400{--tw-text-opacity:1;color:rgb(248 113 113/var(--tw-text-opacity,1))}.text-rose-400{--tw-text-opacity:1;color:rgb(251 113 133/var(--tw-text-opacity,1))}.text-slate-100{--tw-text-opacity:1;color:rgb(241 245 249/var(--tw-text-opacity,1))}.text-slate-200{--tw-text-opacity:1;color:rgb(226 232 240/var(--tw-text-opacity,1))}.text-slate-300{--tw-text-opacity:1;color:rgb(203 213 225/var(--tw-text-opacity,1))}.text-slate-400{--tw-text-opacity:1;color:rgb(148 163 184/var(--tw-text-opacity,1))}.text-slate-500{--tw-text-opacity:1;color:rgb(100 116 139/var(--tw-text-opacity,1))}.text-slate-600{--tw-text-opacity:1;color:rgb(71 85 105/var(--tw-text-opacity,1))}.text-white{--tw-text-opacity:1;color:rgb(255 255 255/var(--tw-text-opacity,1))}.antialiased{-webkit-font-smoothing:antialiased;-moz-osx-font-smoothing:grayscale}.placeholder-slate-600::-moz-placeholder{--tw-placeholder-opacity:1;color:rgb(71 85 105/var(--tw-placeholder-opacity,1))}.placeholder-slate-600::placeholder{--tw-placeholder-opacity:1;color:rgb(71 85 105/var(--tw-placeholder-opacity,1))}.accent-cyan-500{accent-color:#06b6d4}.shadow-2xl{--tw-shadow:0 25px 50px -12px rgba(0,0,0,.25);--tw-shadow-colored:0 25px 50px -12px var(--tw-shadow-color)}.shadow-2xl,.shadow-lg{box-shadow:var(--tw-ring-offset-shadow,0 0 #0000),var(--tw-ring-shadow,0 0 #0000),var(--tw-shadow)}.shadow-lg{--tw-shadow:0 10px 15px -3px rgba(0,0,0,.1),0 4px 6px -4px rgba(0,0,0,.1);--tw-shadow-colored:0 10px 15px -3px var(--tw-shadow-color),0 4px 6px -4px var(--tw-shadow-color)}.shadow-xl{--tw-shadow:0 20px 25px -5px rgba(0,0,0,.1),0 8px 10px -6px rgba(0,0,0,.1);--tw-shadow-colored:0 20px 25px -5px var(--tw-shadow-color),0 8px 10px -6px var(--tw-shadow-color);box-shadow:var(--tw-ring-offset-shadow,0 0 #0000),var(--tw-ring-shadow,0 0 #0000),var(--tw-shadow)}.shadow-cyan-500\/20{--tw-shadow-color:rgba(6,182,212,.2);--tw-shadow:var(--tw-shadow-colored)}.outline{outline-style:solid}.ring-1{--tw-ring-offset-shadow:var(--tw-ring-inset) 0 0 0 var(--tw-ring-offset-width) var(--tw-ring-offset-color);--tw-ring-shadow:var(--tw-ring-inset) 0 0 0 calc(1px + var(--tw-ring-offset-width)) var(--tw-ring-color);box-shadow:var(--tw-ring-offset-shadow),var(--tw-ring-shadow),var(--tw-shadow,0 0 #0000)}.ring-amber-500\/20{--tw-ring-color:rgba(245,158,11,.2)}.ring-cyan-400\/30{--tw-ring-color:rgba(34,211,238,.3)}.ring-cyan-500\/20{--tw-ring-color:rgba(6,182,212,.2)}.ring-emerald-500\/20{--tw-ring-color:rgba(16,185,129,.2)}.ring-red-500\/20{--tw-ring-color:rgba(239,68,68,.2)}.ring-slate-500\/20{--tw-ring-color:rgba(100,116,139,.2)}.blur-3xl{--tw-blur:blur(64px)}.blur-3xl,.filter{filter:var(--tw-blur) var(--tw-brightness) var(--tw-contrast) var(--tw-grayscale) var(--tw-hue-rotate) var(--tw-invert) var(--tw-saturate) var(--tw-sepia) var(--tw-drop-shadow)}.backdrop-blur{--tw-backdrop-blur:blur(8px)}.backdrop-blur,.backdrop-blur-md{-webkit-backdrop-filter:var(--tw-backdrop-blur) var(--tw-backdrop-brightness) var(--tw-backdrop-contrast) var(--tw-backdrop-grayscale) var(--tw-backdrop-hue-rotate) var(--tw-backdrop-invert) var(--tw-backdrop-opacity) var(--tw-backdrop-saturate) var(--tw-backdrop-sepia);backdrop-filter:var(--tw-backdrop-blur) var(--tw-backdrop-brightness) var(--tw-backdrop-contrast) var(--tw-backdrop-grayscale) var(--tw-backdrop-hue-rotate) var(--tw-backdrop-invert) var(--tw-backdrop-opacity) var(--tw-backdrop-saturate) var(--tw-backdrop-sepia)}.backdrop-blur-md{--tw-backdrop-blur:blur(12px)}.backdrop-blur-sm{--tw-backdrop-blur:blur(4px);-webkit-backdrop-filter:var(--tw-backdrop-blur) var(--tw-backdrop-brightness) var(--tw-backdrop-contrast) var(--tw-backdrop-grayscale) var(--tw-backdrop-hue-rotate) var(--tw-backdrop-invert) var(--tw-backdrop-opacity) var(--tw-backdrop-saturate) var(--tw-backdrop-sepia);backdrop-filter:var(--tw-backdrop-blur) var(--tw-backdrop-brightness) var(--tw-backdrop-contrast) var(--tw-backdrop-grayscale) var(--tw-backdrop-hue-rotate) var(--tw-backdrop-invert) var(--tw-backdrop-opacity) var(--tw-backdrop-saturate) var(--tw-backdrop-sepia)}.transition{transition-property:color,background-color,border-color,text-decoration-color,fill,stroke,opacity,box-shadow,transform,filter,-webkit-backdrop-filter;transition-property:color,background-color,border-color,text-decoration-color,fill,stroke,opacity,box-shadow,transform,filter,backdrop-filter;transition-property:color,background-color,border-color,text-decoration-color,fill,stroke,opacity,box-shadow,transform,filter,backdrop-filter,-webkit-backdrop-filter;transition-timing-function:cubic-bezier(.4,0,.2,1);transition-duration:.15s}.ease-out{transition-timing-function:cubic-bezier(0,0,.2,1)}.hover\:bg-amber-500\/20:hover{background-color:rgba(245,158,11,.2)}.hover\:bg-emerald-500\/20:hover{background-color:rgba(16,185,129,.2)}.hover\:bg-red-500\/20:hover{background-color:rgba(239,68,68,.2)}.hover\:bg-white\/10:hover{background-color:hsla(0,0%,100%,.1)}.hover\:bg-white\/5:hover{background-color:hsla(0,0%,100%,.05)}.hover\:text-cyan-300:hover{--tw-text-opacity:1;color:rgb(103 232 249/var(--tw-text-opacity,1))}.hover\:text-cyan-400:hover{--tw-text-opacity:1;color:rgb(34 211 238/var(--tw-text-opacity,1))}.hover\:text-slate-300:hover{--tw-text-opacity:1;color:rgb(203 213 225/var(--tw-text-opacity,1))}.hover\:text-white:hover{--tw-text-opacity:1;color:rgb(255 255 255/var(--tw-text-opacity,1))}.hover\:underline:hover{text-decoration-line:underline}.active\:scale-\[\.99\]:active{--tw-scale-x:.99;--tw-scale-y:.99;transform:translate(var(--tw-translate-x),var(--tw-translate-y)) rotate(var(--tw-rotate)) skewX(var(--tw-skew-x)) skewY(var(--tw-skew-y)) scaleX(var(--tw-scale-x)) scaleY(var(--tw-scale-y))}.disabled\:opacity-70:disabled{opacity:.7}@media (min-width:768px){.md\:grid-cols-2{grid-template-columns:repeat(2,minmax(0,1fr))}.md\:grid-cols-3{grid-template-columns:repeat(3,minmax(0,1fr))}.md\:grid-cols-4{grid-template-columns:repeat(4,minmax(0,1fr))}.md\:grid-cols-\[200px_1fr\]{grid-template-columns:200px 1fr}}</style>
    <style>
        body { font-family: 'Vazirmatn', sans-serif; -webkit-font-smoothing: antialiased; }
        .ltr { direction: ltr; unicode-bidi: isolate; }
        .card { background: linear-gradient(180deg, #141f33 0%, #111a2c 100%); border: 1px solid rgba(255,255,255,.06); }
        .field { background: #0b1322; border: 1px solid rgba(255,255,255,.08); transition: border-color .15s, box-shadow .15s; }
        .field:focus { outline: none; border-color: #22d3ee; box-shadow: 0 0 0 3px rgba(34,211,238,.15); }
        .btn-primary { background: linear-gradient(135deg, #06b6d4, #3b82f6); }
        .btn-primary:hover { filter: brightness(1.08); }
        .grid-cols-3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        .text-3xl { font-size: 1.875rem; line-height: 2.25rem; }
        .pb-1 { padding-bottom: .25rem; }
        .pb-0\.5 { padding-bottom: .125rem; }
        .h-1 { height: .25rem; }
        .h-2 { height: .5rem; }
        .h-6 { height: 1.5rem; }
        .w-6 { width: 1.5rem; }
        .w-1\/3 { width: 33.333333%; }
        .w-2\/3 { width: 66.666667%; }
        .mt-0\.5 { margin-top: .125rem; }
        .p-2 { padding: .5rem; }
        .text-left { text-align: left; }
        .text-right { text-align: right; }
        .leading-5 { line-height: 1.25rem; }
        .border-cyan-400\/60 { border-color: rgba(34,211,238,.6); }
        /* ---------- ظاهر پنل (تم) ---------- */
        body { --wp-bg:#0a0f1b; --wp-surface:#111a2c; --wp-surface2:#0b1322; --wp-line:rgba(255,255,255,.08);
               --wp-text:#e2e8f0; --wp-strong:#ffffff; --wp-muted:#94a3b8; --wp-faint:#64748b;
               --wp-accent:#22d3ee; --wp-soft:rgba(34,211,238,.12); --wp-grad:linear-gradient(135deg,#06b6d4,#3b82f6); --wp-on:#ffffff; }
        body[data-theme="gold"] { --wp-bg:#0d0b08; --wp-surface:#171310; --wp-surface2:#100d0a; --wp-line:rgba(217,179,106,.18);
               --wp-text:#f3ead8; --wp-strong:#fff8ea; --wp-muted:#b3a78e; --wp-faint:#8a7f68;
               --wp-accent:#d9b36a; --wp-soft:rgba(217,179,106,.14); --wp-grad:linear-gradient(135deg,#e8c987,#b98a3e); --wp-on:#1c1508; }
        body[data-theme="violet"] { --wp-bg:#120a24; --wp-surface:#1d1238; --wp-surface2:#170e2e; --wp-line:rgba(167,139,250,.2);
               --wp-text:#ede9fe; --wp-strong:#ffffff; --wp-muted:#b3aad6; --wp-faint:#8b84b8;
               --wp-accent:#c4b5fd; --wp-soft:rgba(139,92,246,.18); --wp-grad:linear-gradient(135deg,#8b5cf6,#ec4899); --wp-on:#ffffff; }
        body[data-theme="light"] { --wp-bg:#f4f6fa; --wp-surface:#ffffff; --wp-surface2:#eef2f7; --wp-line:rgba(15,23,42,.1);
               --wp-text:#1e293b; --wp-strong:#0f172a; --wp-muted:#64748b; --wp-faint:#94a3b8;
               --wp-accent:#2563eb; --wp-soft:rgba(37,99,235,.1); --wp-grad:linear-gradient(135deg,#2563eb,#06b6d4); --wp-on:#ffffff; }
        body[data-theme="emerald"] { --wp-bg:#071410; --wp-surface:#0d2019; --wp-surface2:#0a1a14; --wp-line:rgba(52,211,153,.18);
               --wp-text:#e6f4ee; --wp-strong:#ffffff; --wp-muted:#9dbfb2; --wp-faint:#739184;
               --wp-accent:#34d399; --wp-soft:rgba(52,211,153,.13); --wp-grad:linear-gradient(135deg,#10b981,#0d9488); --wp-on:#04120c; }
        body[data-theme="sunset"] { --wp-bg:#170d0a; --wp-surface:#241511; --wp-surface2:#1d110d; --wp-line:rgba(251,146,60,.2);
               --wp-text:#fdf0e7; --wp-strong:#ffffff; --wp-muted:#c9ae9c; --wp-faint:#a1836f;
               --wp-accent:#fb923c; --wp-soft:rgba(249,115,22,.14); --wp-grad:linear-gradient(135deg,#f97316,#ef4444); --wp-on:#ffffff; }
        body { background:var(--wp-bg) !important; color:var(--wp-text) !important; }
        .card { background:var(--wp-surface) !important; border-color:var(--wp-line) !important; }
        .field { background:var(--wp-surface2) !important; border-color:var(--wp-line) !important; color:var(--wp-text) !important; }
        .field:focus { border-color:var(--wp-accent) !important; box-shadow:0 0 0 3px var(--wp-soft) !important; }
        .btn-primary { background:var(--wp-grad) !important; color:var(--wp-on) !important; }
        .tbl th { color:var(--wp-muted) !important; }
        .tbl tbody tr { border-top-color:var(--wp-line) !important; }
        .tbl tbody tr:hover { background:var(--wp-soft) !important; }
        .nav-item.active { color:var(--wp-accent) !important; }
        .nav-item.active::before { background:var(--wp-accent) !important; }
        .text-white { color:var(--wp-strong) !important; }
        .text-slate-100, .text-slate-200 { color:var(--wp-text) !important; }
        .text-slate-300 { color:var(--wp-text) !important; opacity:.92; }
        .text-slate-400 { color:var(--wp-muted) !important; }
        .text-slate-500, .text-slate-600 { color:var(--wp-faint) !important; }
        .text-cyan-300, .text-cyan-400 { color:var(--wp-accent) !important; }
        .hover\:text-cyan-300:hover, .hover\:text-cyan-400:hover { color:var(--wp-accent) !important; }
        .hover\:text-white:hover, .hover\:text-slate-300:hover { color:var(--wp-strong) !important; }
        .bg-cyan-500\/10, .bg-cyan-500\/15 { background-color:var(--wp-soft) !important; }
        .bg-cyan-400 { background-color:var(--wp-accent) !important; }
        .ring-cyan-400\/30, .ring-cyan-500\/20 { --tw-ring-color:var(--wp-soft) !important; }
        .border-white\/5, .border-white\/10 { border-color:var(--wp-line) !important; }
        .divide-white\/5 > :not([hidden]) ~ :not([hidden]) { border-color:var(--wp-line) !important; }
        .bg-white\/5, .bg-white\/\[0\.03\] { background-color:var(--wp-soft) !important; }
        .hover\:bg-white\/5:hover, .hover\:bg-white\/10:hover { background-color:var(--wp-soft) !important; }
        .bg-\[\#0a0f1b\] { background-color:var(--wp-bg) !important; }
        .bg-\[\#0b1322\], .bg-\[\#0c1424\] { background-color:var(--wp-surface2) !important; }
        .bg-\[\#0c1424\]\/90, .bg-\[\#0c1424\]\/95 { background-color:var(--wp-surface) !important; }
        .placeholder-slate-600::placeholder { color:var(--wp-faint) !important; }
        select.field option { background:var(--wp-surface); color:var(--wp-text); }
        .accent-cyan-500 { accent-color:var(--wp-accent) !important; }
        .wp-check { display:flex; align-items:flex-start; gap:.6rem; cursor:pointer; }
        .wp-check input { margin-top:.15rem; flex:none; }
        .ltr-field { direction:ltr; text-align:left; }
        .ltr-field::placeholder { direction:rtl; text-align:right; }
        .table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .tbl th { font-weight: 500; color: #94a3b8; }
        .tbl td, .tbl th { padding: .7rem .6rem; text-align: right; white-space: normal; vertical-align: middle; }
        .tbl tbody tr { border-top: 1px solid rgba(255,255,255,.05); }
        .tbl tbody tr:hover { background: rgba(255,255,255,.02); }
        .nav-item.active { color: #22d3ee; }
        .nav-item.active::before { content: ''; position: absolute; top: 0; left: 50%; transform: translateX(-50%); width: 32px; height: 3px; border-radius: 0 0 4px 4px; background: #22d3ee; }
        .toast-in { animation: toastIn .35s ease-out both; }
        @keyframes toastIn { from { opacity: 0; transform: translate(-50%, -8px); } to { opacity: 1; transform: translate(-50%, 0); } }
        .toast-out { transition: opacity .4s, transform .4s; opacity: 0; transform: translate(-50%, -8px); }
        /* جلوگیری از سرریز افقی: هیچ کارت یا جدولی از عرض صفحه بیشتر نمی‌شود */
        html, body { max-width: 100%; overflow-x: hidden; }
        main, .card, .grid > * { min-width: 0; max-width: 100%; }
        .table-wrap { max-width: 100%; }
        .tbl { width: 100%; }
        /* ---------- صفحه‌ی نماینده‌ها ---------- */
        .wp-reseller-filters { display:grid; grid-template-columns:1fr; gap:.75rem; }
        @media (min-width:768px) { .wp-reseller-filters { grid-template-columns:2fr 1fr 1fr 1.4fr; align-items:end; } }
        .wp-warn { border:1px solid rgba(245,158,11,.35); background:rgba(245,158,11,.1); color:#fbbf24; }
        body[data-theme="light"] .wp-warn { color:#b45309; }
        .wp-break { word-break:break-all; }
        @media (prefers-reduced-motion: reduce) { *, *::before { animation: none !important; transition: none !important; } }
    </style>
</head>
<body data-theme="<?= h(wp_theme()) ?>" class="min-h-screen bg-[#0a0f1b] text-slate-200 antialiased">

<?php if ($state === 'inactive'): ?>
    <main class="flex min-h-screen items-center justify-center p-6">
        <div class="card max-w-sm rounded-2xl p-7 text-center">
            <h1 class="mb-2 text-lg font-bold text-white">پنل مدیریت هنوز فعال نشده است</h1>
            <p class="text-sm leading-7 text-slate-400">در ربات، از بخش «🎧 پشتیبانی و تست» گزینه‌ی «🌐 فعال‌سازی پنل وب» را بزنید تا رمز ورود ساخته شود.</p>
        </div>
    </main>

<?php elseif ($state === 'login'): ?>
    <main class="relative flex min-h-screen items-center justify-center overflow-hidden p-5">
        <div class="pointer-events-none absolute -top-40 -right-40 h-96 w-96 rounded-full bg-cyan-500/10 blur-3xl"></div>
        <div class="pointer-events-none absolute -bottom-40 -left-40 h-96 w-96 rounded-full bg-blue-600/10 blur-3xl"></div>
        <div class="card relative w-full max-w-sm rounded-3xl p-8 shadow-2xl">
            <div class="mb-7 text-center">
                <div class="mx-auto mb-4 h-14 w-14 overflow-hidden rounded-2xl ring-1 ring-cyan-400/30">
                    <img src="data:image/jpeg;base64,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" alt="سیمرغ" class="h-full w-full object-cover">
                </div>
                <h1 class="text-xl font-bold text-white">ورود به پنل سیمرغ</h1>
                <p class="mt-1.5 text-xs text-slate-400">نام کاربری و رمز عبور را از ربات بگیرید.</p>
            </div>
            <?php if ($loginErr !== ''): ?>
                <div class="mb-5 rounded-xl border border-red-500/20 bg-red-500/10 p-3 text-xs leading-6 text-red-400"><?= h($loginErr) ?></div>
            <?php endif; ?>
            <form method="post" action="?a=login" id="loginForm" class="space-y-4" novalidate>
                <input type="hidden" name="csrf" value="<?= h(wp_csrf()) ?>">
                <div>
                    <label for="username" class="mb-1.5 block text-xs text-slate-400">نام کاربری</label>
                    <input id="username" name="user" required autocomplete="username" inputmode="numeric" dir="ltr"
                        class="field w-full rounded-xl px-4 py-3 text-sm text-slate-100 placeholder-slate-600" placeholder="شناسه‌ی عددی مدیر">
                </div>
                <div>
                    <label for="password" class="mb-1.5 block text-xs text-slate-400">رمز عبور</label>
                    <div class="relative">
                        <input id="password" name="pass" type="password" required autocomplete="current-password" dir="ltr"
                            class="field w-full rounded-xl px-4 py-3 pl-11 text-sm text-slate-100 placeholder-slate-600" placeholder="••••••••••••">
                        <button type="button" id="togglePass" aria-label="نمایش رمز" class="absolute inset-y-0 left-3 flex items-center text-slate-500 hover:text-slate-300">
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                        </button>
                    </div>
                </div>
                <label class="flex cursor-pointer items-center gap-2.5 pt-1 text-xs text-slate-400">
                    <input type="checkbox" id="remember" class="h-4 w-4 rounded border-slate-600 bg-transparent accent-cyan-500">
                    ذخیره‌ی نام کاربری
                </label>
                <button type="submit" id="loginBtn" class="btn-primary mt-2 flex w-full items-center justify-center gap-2 rounded-xl py-3 text-sm font-semibold text-white shadow-lg shadow-cyan-500/20 transition active:scale-[.99] disabled:opacity-70">
                    <span id="loginLabel">ورود</span>
                </button>
            </form>
            <div class="mt-7 flex items-center justify-between border-t border-white/5 pt-5 font-mono text-[11px] text-slate-500" dir="ltr">
                <span class="flex items-center gap-1.5"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>نشست امن</span>
                <span>v<?= h(SB_VERSION) ?></span>
            </div>
        </div>
    </main>
    <script nonce="<?= h($wpNonce) ?>">
        (function () {
            var f = document.getElementById('loginForm'), btn = document.getElementById('loginBtn');
            var lbl = document.getElementById('loginLabel'), user = document.getElementById('username');
            var pass = document.getElementById('password'), rem = document.getElementById('remember');
            try { var saved = localStorage.getItem('simorgh_user'); if (saved) { user.value = saved; rem.checked = true; } } catch (e) {}
            document.getElementById('togglePass').addEventListener('click', function () {
                pass.type = pass.type === 'password' ? 'text' : 'password';
            });
            f.addEventListener('submit', function (e) {
                if (!f.checkValidity()) { e.preventDefault(); f.reportValidity(); return; }
                try { if (rem.checked) localStorage.setItem('simorgh_user', user.value); else localStorage.removeItem('simorgh_user'); } catch (x) {}
                btn.disabled = true;
                lbl.textContent = 'در حال بررسی…';
            });
        })();
    </script>

<?php else: ?>
    <?php
    $icon = static fn(string $n): string => wp_icon($n);
    $tabs = [
        'dashboard' => 'داشبورد', 'users' => 'کاربران', 'orders' => 'سفارش', 'transactions' => 'تراکنش', 'settings' => 'تنظیمات',
    ];
    ?>

    <header class="sticky top-0 z-40 flex h-16 items-center justify-between gap-4 border-b border-white/5 bg-[#0c1424]/90 px-4 backdrop-blur-md">
        <div class="flex items-center gap-3">
            <button type="button" id="menuBtn" aria-label="منو" class="flex h-10 w-10 items-center justify-center rounded-xl border border-white/10 bg-white/[0.03] text-slate-300 transition hover:bg-white/10"><?= $icon('menu') ?></button>
            <h1 class="min-w-0 truncate text-base font-bold text-white"><?= h(WP_PAGES[$page]) ?></h1>
        </div>
        <div class="flex items-center gap-2.5">
            <a href="?p=settings" aria-label="تنظیمات" class="flex h-10 w-10 items-center justify-center rounded-xl border border-white/10 bg-white/[0.03] text-slate-300 transition hover:bg-white/10"><?= $icon('settings') ?></a>
            <form method="post" action="?a=logout">
                <input type="hidden" name="csrf" value="<?= h(wp_csrf()) ?>">
                <button type="submit" aria-label="خروج" class="flex h-10 w-10 items-center justify-center rounded-xl border border-white/10 bg-white/[0.03] text-slate-300 transition hover:bg-white/10"><?= $icon('logout') ?></button>
            </form>
        </div>
    </header>

    <div id="drawer" class="fixed inset-0 z-50 hidden">
        <div id="drawerOverlay" class="absolute inset-0 bg-black/60 backdrop-blur-sm"></div>
        <aside class="absolute top-0 right-0 flex h-full w-72 flex-col border-l border-white/5 bg-[#0c1424] p-4 shadow-2xl">
            <div class="mb-6 flex items-center gap-3 px-2">
                <div class="h-10 w-10 overflow-hidden rounded-xl ring-1 ring-cyan-400/30"><img src="data:image/jpeg;base64,/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAMCAgMCAgMDAwMEAwMEBQgFBQQEBQoHBwYIDAoMDAsKCwsNDhIQDQ4RDgsLEBYQERMUFRUVDA8XGBYUGBIUFRT/2wBDAQMEBAUEBQkFBQkUDQsNFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBT/wAARCAGAAYADASIAAhEBAxEB/8QAHQAAAAYDAQAAAAAAAAAAAAAAAQIEBQYHAAMICf/EAFIQAAEDAwIDBAYGBgYGCAYDAAECAwQABREGIQcSMRNBUWEIFCIycYEjQlJikaEVM3KCscEkQ1OS0fAJFjSiwuEXJWNzg6Oy8SY1RJOz4oS00//EABwBAAAHAQEAAAAAAAAAAAAAAAECAwQFBgcACP/EAEERAAECBAMECAUCBQMDBQEAAAECAwAEESEFMUESUWFxBhMiMoGRobEUQsHR8FLhFSNicvEzkqIWJLJDU2OC0nP/2gAMAwEAAhEDEQA/APLACjYrBWVIQlGVlDQV0dGdaMBQAUPSjQBgcUBFD50I3oYCC4ocb1goa4QED1FYU1gFD1o0FgMYGKyh7qEChpHRgocZrAKOBSgTWAghGKzBrYU1ut9uk3SWiNFZU++sEhCfAAqJ+AAJJ8BSgaUbARwvYQkxtQ4o2MjPjWUnSkdAAZFYE0YJoQK4CArGDYYrAMb0bGawJOaNQwWsAKwCjlNB0rqQFYIU0UijnegxRaQaCigNGIoOtdSBgoG9DilU+1ybY623JaU0pxpD6M9FIWkKSoHvBB/j4Vox40oWlCxEDlYxrIxQZyKORQYApMpIjoLQEbUYigNEpBqwTFBij4oOXei0joAVm9DjBrKCkDBDWUJ60FFgYDNZWAVmN66BgDWUOKCiwMZigxQ1hoDHRlZWCsFDHQIrKzurPOujoEDNCdqys60eCxndQgVgGKyugIGsrPjQ7UMBADejAUAGaMPxo6RWCwGKECjctPNs0fdLrp+8XtiPi12oN+syV7JC3FhKG0+KyTnHgCTS6WlKNEisJOOoaG0s0FQL7yaAeJNBxhlG5rYlNaxsakOjNG3fXV8YtNlhqmzHd8A8qW0jqtajshI71HanTDRWsJAvCueUI7PZpl9uEaBAivTJslwNMx2EFbjizsEpSNyTV5XThqngpwwvk64LbXqOe0LdzIVzJZLuymm1DrhCXCpQ2JAA2GT016O3o72/h3bg+0BctRSEFuRdUoPsJUMFmOk7pSc7q95fkDy1zn6aWuod018nSNpcQ7btOqW1IdbOUuzVYD2COobCUtDzSs99aC3KNYawtbo/mEED+mtiedMt1a55OQjqk7Rzjm5YwTRQK2KHMaFDZNZ24iqjSGZNIKE0cN5rahkmlLcXHXA+O1LtSylmgEIqcAhIlqh7JXhTxDtDsxYSygvK8GxzH8qlFs4V6kuvL6tYrk/noW4Tqs/gmrLK9HZuZH8tBhquZSnOK/LR8KKpvFWTcOEOprZziTp66MFPvByC6nHxymopPsT8FeJDC2D4OJKT+dLzHRaeYTtKbMAiaQrKI8UUBTgU4LhknYZ+FaHI5T1BFVl2QdaN0w6DgMIyKO2MEVsLWKAJINNEslKriFQoGOgNG8PY3GfhBBaadRGvtldXAbkuH2UgntGkOH+zUlRAP1SgnpkVSGodNXHS12lWy7QnrfcIq+zejvp5VIP8wRuCNiCCMg1cvoja+g6U4nM2i9PIYsOoQi3yHnThEd7m+geJ7glZ5Se5Lij3V2Fx99HG26+sTkK8NKg323IU3Cu7beXGgCfonQP1jec7dU7lJ3KToQlWMQlmyBRwCn9wGR5gWPCh5vgjrU1GYjzCUminapRrzQF54eXlVuvMXsXDlTLyDzMyEZxztr6KH5joQDtUYUMmqJNMFlZQRQiGpBBoYJ8aDG9PkrR90i6VhajVH57PLkORESUHIQ8jBLa/skggjPUdOhplximS2lt94UhNt1DoJQqtCR4ixHMGC9KCjGi43puRCsAetAaE1gokDBcUGKORRaKRA1gMUBoxG1FosGEFrKNjes2oIGC1hoaAmimBjKGgoegoY6MoaDpQijQEDQ9KwCh6UYQWMrMZrKHODQwFYAUOKwnNYKEQEGFbEI5ugoiN6l/D7RD2sroUFz1O3R8KlTVJyG0nolI+stWDyp+JOACak5KWcm3kstJqpRoAIbPvIYQXHDQCJBwU4KXPjDqRMNhZg2lhSTOuS05Syk9EpH1nFfVT8zgAmr79Ma3WHhLwt0bw70/HEQS3VXR9vmystIy2hTh+spbhcJP/AGe2AAKlWhtWWThxZG0JLNns8JpTiEZ5lJTjK3Vd63FY6nqcAYGAKB1bcbhxv13N1pqNC2YLoQiBbCo5RFQOVlCvBPKMnG6iVHYHJ1FzAHZHYkmhtPOC+4DidBXXUigimMFeMTyZh0Uaaukf1aE8QKnh715oXhpcdbPodAMS2c/IqWtOedWfdbH1j+Q7z3V2Pwj4dWrSbBZtkQR2VJCHZCjlxwZyStZ94k93QY2AqI6ahNRmY6HFIZ7JICWWk7pPgEpGwA2AqQa34wWzhHZo0ubbX5txlNH9G218BAfI2C1jPMloHqcAqwUpPUpscvhUj0blVTLpqul1H2SOPmeVovbRqeETvjp6QcbgNw/MWyyUDWV3YUi2ttnJhNHKVzFE943DfivKuiN/OR55T7hWtRUpRyVKOST8all5m3LiFqSdqLVl0U5Klr7R50co2AwlA+qhKQAlKRkAAADanG3a+07o3e02tMyWkbSCN8/94sE/3UiqU+yubrMzzqWGz+o1URwSKqPkBxhN2Y2zRsV5ffKEGmeE2p9UJQ5EtTjMdfSVNUI7RHiFLIz+6DVl270Z4lsYTJ1XrGDaGccxSykAY/7x4oH4JNVtd+NurLoSGJwtSDt/QU8rhHm4cr/MVCn3ZVzkqekPOSn1bqdeWVqPxJyagHJvCmDsy7anTvUdgf7U1P8AyERS2Zxw3cCBwFT5m3pHSEdr0fNGq/pcqfqp9HUIW66kn4IDSP8AeNO8D0oeFukVJOnuEsR9xHuvS2YzZ+OVJdV+dcupgKxzKOfhRgGWupGfDqabnEH/AJG0NjgPqqp9YROHNLs4ta//ALEegpHXLf8ApFNQW9PLZdFWO2pB2y86rHyR2Yp0t3+lG4r2dxK4cewsrHRJiPL/APU9XGCppSCGxyjx76V26KVLEh04CfaAPU+Zo7U8t1XV0C99QKCCfwuTZIcDYBGWZPrHZM7/AEovFu9OFVwRYnnAOXkEN1sfgl0Ypplf6RLU9w9i66Vsk5BGFBLr6Cf75WPyrk64NF5RkN+1ze0oDr8RSNM9WMLHOPHvpwvETLnq0pCaZEACvlCasJlJhRdW3UnPQ+YvHT030qtBanWf9YeF8LKvecYZjOn8ezbV+dNrlw4B6wUeRuVpp9XQczzCR+Pao/hXOqUsSDgLSknuVsaxy2rR7pIPnTlvHZ9IqQlxO4gfSkInBZdP+k642eCz7KqIv6Z6PmnL7GMjS+r25Ce5EltLyP8A7jBUR80Cq61Vwc1FpkOuCM3dYjfvS7U6JLYHmE+0n95IqAIMm3vodacXHeScpdaUUqHwUN6lVs4vantpT2s39IpSMD11POsfBwYWPxp6Mawqb7E9LFs/qRQ0/wDr2fcmHrMrOMZPBwcRQ+Yt6RGm3Cyv4bEV6N+jL6RrfGzQ7Wmr9ICtaWOKEF1w+3cYaAAl4HvcbGErHekJXv7eOGpuv7Nqwf8AXNuS1JIx22Mn/wC4nCv7wVTbbn5uj71C1Bpa7OxZ0N0PxpDaxztqHTChse8EEAEEgggmnCGCwOvw55L6BegJChzSqih4VETDUz1agHAU+3nlHc/FTQ9uvkJyBc4aJ9tKistryCgn66FDdCx9od2xyMiuLuJnB2doSRIlRFruVkSr/aeXDjAPQOpHTw5x7J8jtXWPDTjlauLunuZ5ce1apjIxPtSlcgcH9swDsps96dyg7bpINJb5ESouqRypSpCkEEZBSe4g7EeXeKuasMkuk0oHknZcFgrWu5Q4eY0NMzPubJqLiIN6E6LTr61604d32K1Nhy44ubUZ045wjCHuXvCgC2sEbjkJ7qqLjzwHuPBrUakJLk7T8pxQg3BSdzjctOY2DgHyUNx3gSNmJcOEuurZrPR7XJcba+XXrWMlDiQCHUo7yhaCoKR1AUSnI2HROrdd6e4saSK2S3cLPc2EuqiPH2wOuPELQcjI3BTkVV/4G7OE4dMDZdQKpOhFdDqPUE3GkZFiT810fxlOIylVy8xZxO5YAG0NxIpwVQ10I8/ltlNa8VPOJWgHNFz0qZcMy0yCfVZZGCe8oWB7q0946EbjbpBF7Gs1npRySeUy6KKGcarKzLc20l5o1Sfzz3wQ0HShJrO6osw9jOtARQ4xWZ2osDBTRTR6CggRBCNqCjUB3osGgtAaHFZRSINGd1DQUO1dHRgowoKGjQUwNDjNAOlGo4gsBmgOaGhAro6C1JLFpVyTp25ajmJLdogqSwlR29ZkrHsMp8cDK1EdEp8SKd+EXCi4cVtTJgRyY1vYAdnTeXIYbJwAPFatwlPecnoDU59JUw7TqCycPtOsKRb7KynMVv2lLlPAHB+0rlKMn7S1VNy8gr4Vc66OyLJ/qV9hmd+W+kK/PoM0mQaPbpVX9KR9TkN1a7q1Bp2yP3+4JjNKDaEjndfWPZaQOqj+QA7yQB1q4LZOi2OC3GiILMJjIbQTlS1HqtXipWBk9wAA2AqOwba1pqCLe2tK3SQuU8jcLcHcD3pTuB4nJ7xTpYoSbzKLz6SbfHI50ZI7VXUNgjx6qPcPNQrT8Akk4K2H1ir69N1dPufoIiZpZn127gy+/wBv3MOjDUjU7rUm5ZNv5wpqIrpIUDnnX4oGNh0Ud+g3mFqt59YW7IQoEr5kpxucdCf8KCHF7QolOqBdI9hsJAA2646ADoB+HSmTXfEdPD+ChLK2Xry8nLEcDnDaf7Rzy8E958hvclTrOHMrnJtd9TqdwHsBzOZJMlKoAAbbFokmuOK9s4ZWzsURnJd8fbJjxFOJbS3no66Bk8veE7FWO4b1zFetV3HUN1k3O5SnLjcpBy5JfOc9wAHcANgBgAbAVuslg1JxQ1WmFaoFw1LqCe4VBiI0p991R6qwkE48T0HkKtjVnovjg7GQeK+r7bpK8LbDqNK2wC63nlO4LrbakssAg/1roPgk1hWM9JJjFZjrCdlI7o3ceZ1PlE8GwBTSKOdeelEdq4peOgJ2HwHdQobAp6vz2nlq7OxRLm2lKt5FxktqUsf92hACf7yqakJK1pQOpqvgqdO2okk784KbWEboUQyl7+y0Op8fhS6V2FvQADzLPRCfDxJoVvJhRspGfqpHiabEhb6y4tRyTnm7zUuoolkBCBVZ13QzALh2jZMbldvKx2iw0j7PT8qF1lmM1kZcWdhnpS6BZmpEGbNcCuxihAVlXvLWrCU/ko/BJpC9C7Mdo2oqSDnkV1pLYVslVKnnUjwjgpJOyDSkbosdLYC14LnXfoK1Tbj2qS22Tg+8rx8hSd18upCQTjqa0pxzb0kuYonqm7DWFA3U7Ss4Ww55Z+jczyjofCt0ppt9POjCXD0I6Gm1Zyc+NbGXigFJOx3rkTFU9U5caRxbvtJzhQyw1KbUT9G4nY46fhRm3pEA4acDjfek7j8P8KGNb+2JW8ooQd+VPX50DsZhJwhCh5829LhDiUhwDZO+tCfCE6pJ2TcQrbltTmykpwvvbI2+VIJUctHmAJR591alIU0oLSo5BzkdRTi3IExkqUPa6LA/jR9v4oFLllj1gKdUapyhpWiitOuxlFTTim1HqUnr8fGty2y24pB+XnTjZF2Vp4i9RJ77RIwuBJQ2tA+C0KCvxFRJ2mztJsRuh2k1sYS27UM203GPPiSHIU+MsOMyY6uVSFDvH+d66l4dccIXEiAi3TIaY2okN+22y5lErA3cbSoHB7ygHbqNukC0V6M1v42t9hwu1zbrxqTlKhpHUaBabm75R1FS48g+SXEq7+UVVms9A6u4QarNq1JZrnpa/wARQcSxMZUw6kg7LQe8bbKSSPOp3B+kUzhUz1yTtA95J1/fcfOojnGQtOzlHSl+ghx1LjYWH0qC89Dt/A4/hUSuNuk6eC7pbv8AZlkuzYYGAFd77eOnT2wP2h0VQ8OeKJ17FMK5OIRfGU8xSE4ElI6rSBsFD6w+Y22ErU+HG1N5CJDZ5m8DdQ6n4nv+Ga9AomJbGZZE3LK5HVJ1BHoRqMtDFKnW1NlSVio1G8b/AN4iMm6xL/bH40tr1mJISEvs5woH6q0nuUDuD4+RINJap02/pu4mO4e2YcHaMSUjAdRnGcdxB2I7iD5ZtO9QE2OcXowCYTqsdmno0ojPJ+ycEp+BHdSedDi6mtq7ZJWlvnPPHkL/AKh3oFH7pHsq8sHqkVR8fw44q2VUo+j14fb94byDv8OXVF21Z/fmNd430EV5dtJuJ0tb9SQkly2PuGHJxk+qykjJQryWnC0nvyodUmo4Ac1ePo4PtN64uOgtQxe0tmoW1QZMN7omS3lTZ8lZCkgjvUkjoKjHGjg7N4S6oVCUpcq1SQXYE0px2red0q7gtJwFD4EbEVl7mHqVLJmmhbJQ3H7H3qN0TEvi6EYgrDHz26bSD+pB+qTUcQArfStVbUFbFjBxiiEY6VCEUizwFFIo9ARRKQMEIrKE0FFg0FNAd6MRRT8aKYMIysFZQjvrhHQIowrAKMKPSCxgoDRqLRqQWAJpxsNkm6jvMK2W9hUmdLdSyy0n6yidt+4d5PcAT3U343rof0cNKtWS3P6rmt/0qSlbEHP1GRs64PNRBQD4BfjU3guFu4vOolG9czuAzP5rSI3Ep1MhLKeOeg3nQfmkdJcGdC2rh1p5qAyULg25tc65zQMGStCCt1z4BKSEjuSE95OePYt0f1FqK+62uAAuFylPLjjPuLWeZxY/YSoIT4FX3a6e4qa4To/gJqnsyBcrjHRbG/NchY7TH/hpdFcvx4jibeww2kqTHaCdh39VH5qJrXpqVa+NTKNo7DABA4nL2r4RmuClbrL044aqdVQngLnzJpTdaErodmSmYsdIW+8sNoT3EnoPh3ny+FWDaIkeLHajNKC2GRhJIwXlH3lY+8d/IADuFQ/TMNTcuRMc9gNJLSFK7ioe0f7u37xp3Y1A0yh6QT2bLaSrmHUJHee4U1Q/sKLzpvkOQzP59YtyRWiUw86xvv8AqVZFXOShMh95XZxmXVbOuYyfZH1UjBPxA6mtvo2eiNqf0m70rUl+lv2TSbj57a7KbBfmrB9puKg7HGOXnPsIxjcjlo3AXhErjxq1WqtXB5nRdvc7JmKVkKmqTv2IV1CBnLixvuEpwTlPcPHDi7D9H3gq/qGMG4MxxsWrTtsYQEBTxR7JCQMIaaR7ZA64SkY5iayzHcYcxR3ZSaNpyG/jzPoPGLVKsBlF89YrL0gfSE0Z6E+lH+F3BK0wrXrWS0BdLwgB5+3pIyO0dUMuyVA5APsNAghIUQE+cE64S7xOkTZ0l6bMkOKdfkyHC446snKlKUokqJPUneguE+VeLhJnTZDkuZJcU89IeUVLcWo5UpRPUkknNaj4Cq+2gJuYXUqsDnHSllvaKlqV3AYz50lQkqUEjqe+nBTqYbA5d/sjxNSkskbXWLyENXCabI1hPcHeZ8I+qgdK0qWo4yeUeArObJLijlR76Jkk0k4vaUVb4OlNBSLH0ZaBfuEOvY7CQ5cYMm33RKB75YbEhDuPIB3mP7NV+iU4nCVnmSPHqKkfDfW0rQOqIt0jkKQn6N9pSeZLjZIyFJ+sNuneMjvqwOJXBqLItj2r9EYl2FafWJdpbV2ki1A75A6uRt/ZdHuj2V4IyZhuTW/KCYls0WWPGoVyNacCOIiB+I+EnFszB7LhBQdAaBJTwyqN9SM6Vpl7BVzJ6HehZhvSQ6WmluBpBcWUjPKkYyo+A3G/mKAo38utdA+inwtXxeg8TtNww2b1O06GrWleApcpMht9tsE9O0McNfFxNRAaU4ogC9z5CsTwNI56xWxnAWFK6Det0uA7DfW062tpxCilTbiSlSSDggg9CDsR5UmIPSkyktquMo6u1G5yc4ociCUJP4mtRyd+Yk0UDBrCaBS1KuoxwSBlGxK1Y2OfI1vgqxJCR0WCMfwpLk5yK2cxwFpJChvkUdteyoK3QVSaikKZ7fKtJ7+maSE42NOkV1MxhQWBnoofzpvdbKVqRndPf4inb7daOoyVCbavlOka2JL0KS1IYcWy+0sONutqKVIUDkKBG4IO4I6V6Uein6VGlvSz00xwT9IGBD1FeFoLdiv1w9l2UrGzReGFNSsD2HUkdpjlVlXveavQ4NC065FkNvMuLadbUFocQopUlQOQQR0IO+aiXGwq8O0qpHVvpYeg/qH0bbirVukJcu+aKadCxN5cTLUvPspkBIwU9wdA5T0UEkjMa0Lq0azsBlpLbdziKCZLCdilX1XE/dOPkdvDPdHoq+kDI48cEVyri8m7aksgFvvsR5AUt1Ckns5BSdltupCgoEbKSsEcqhXHHpN8BP8AoZ1EniBoRC2tKSHuSXb2VH+gKWfc82FnZJOeRWEn6pNi6PY49g8xc1bVZQ+vMeuXJrOyiZlu2YyhjvcD9KRXJRbLbSyGZTQHuK6hafI45h4FJFQEldulOx3SC60rlJHRXgR5Eb/OpPH1aH4aX2z2sWU2ApxOxKc5HMnxBHUeBpn1DC7RLUtsDmQQyvzByUH/ANQ/CtnfcS+BMMmpGfEHI/nGKE2lTLhaX3Tl+enlCW6uPx5lr1TCWG7hb3mQ4pPUlBBZcPnlPIfgjxrtfidpeycV9EtsOKQIF3itzoUsJyYrq2wttY+HMUqHeMjwrikRlJiuNPZDEhsoPwPQ/IgH5V0bwQ1orUHAm0R3FD1u1Ov2477jkX2jf+64B8BTViVQJwsLTQPAmnHX7+Jik9K5d3qpadlzRbK6AjQKFR5FPkaRxnqrTk7Sl9nWm5M+rzobqmXW85AI7we8EYIPeCDTKetdPek1o9GorLG1fBazJhoQxO5Rutg7NrPmhR5SfBSfs1zEoYNZFjmHLwudXLr5jiDkfzWNbwLExisiiYIorJQ3KGf3HAiAxQVhyPhQ1XosMARRTRjRTRTAiCmi0Y0U0UwcRlGAoBRhXCOMD4UYUCRtWxIpZIqYITBSKzFbQnNWNp7h+FcHNVaulMkhMiNboRI6KU4FOrHwASnP3lVLSkg5NEhIyBPlDCanG5RKVOHvKSkc1EAe9eQiDaZsT2pdQW+1MK5HJj6WefGyAT7Sj5JGT8q6knXWFbmY0SEjsoLCW2Y7fg0hI5QfM4GfMmqT4OxRCuNyvCkhSojIYayOi3CeY/JtKx+9Uqvk5cu5NNtKICUHmPgCcfwFbL0Kk04ZJuzzgqtZ2RyBv5mteUU3G1KnJkS/yoFTzIr7U8zAcWtWyr/FsNv5gYKpypCgeq1toxn4DnI+JNX7wN0nw1uPB7U111XcRDurDZbYSSQVEpJQE9xUSlWxzsnu61zBrqSlc+wtoASlpl47dBlSR/KpBq65vad0/p7TxJbeWwm5TE9D2kgAtpP7LIb+biqdKnUtT04taiCSm44JSaX0Nx4xBTmGmZkpaTYUUEkm1jQE1Jp4DdUitRaGy9SvViIjK/YWSpRHfnc/yHypui2F/WuorZpeI6WEySX5r4GQxHTupR+QJA7zyjvpG/ND0pS1HCR3+HfVjcC7eEWy4390csm6vFttR+rHb6AfFY/8sVnWPTnWEobttmnJIz+3jF+w1jZoVae8dh8C9NNSzEtkKIIlltjKGWm28ENjuH3le8onvUrJ61yp/pA+LKdf8aXNNW1z/wCHtHNm1MIQrKXJWQZTvmS5hvPg0K690pq9jhdwzmXZxATJtVseu0htR954N86En59kjH+Ned9p4fT9Q6T1XrS7OOCDbUBTshXvSprywENg95ysrUe4DxUKpzGHuzKlKSOykViWm51mUQFOqpUgcySAAOJJAitAnAzQIGTW15PL0rWfZpoU7JhcGojdHGVKPhsKJJdLruO5Owo7C+VJPzpONzmlCohsJGsFA7VYwnJ67UvszsSPcWHJ8VcyEFfSsNu9kpae/lXg8p7wSCMgZBGRT3p3hjqTUzSXoVrdTFUMiVJIZaI8QpeM/LNW5pj0UHsNzNWaoh2O1qQVpMCM9MkPeAQgpQP3icDzqUlMHn5yimWFKByOyaHkcoK4oISSo0jNMei7E4nQhP0Dr2w3GORly335arbNik/UdGFt+XMF8qu7wEri+jlxs4OxmZabW3JiNKLjD1nvEZ5xkn6zRS4CQe9I2P40ypb0Bw0miZps3l27RFYanyri5GcJ7/YQ2kAHvScg9+amVo9M22TkGDq2wSWEjYS7M+EpP7bR2PxSf3a1KW6PzGBJTOPnqjlmCb523bwaxnc9M4o4lSGmA83/AFCivIKoeYAOlDEMesGkru6uPxF0zc9JX2SsrauduY9S9ZyevYuJ7Fas9Ujkz3K7q26W047wb16xe9BaiTq23GOtUmOyyqNcmWU8q1LLBJCi2pKXMtqVsg7AZp/vHGDTOq5CYkS8Nt2Z4kOIeQZHZeClR1BJUPHlBPgD0pfbPRS4j3xUTWnCW42XU8uA6mXHe0heEesR1pOQoxX+zcbPkBjqMEbUniDGHS6Pi2SkrFCFJNBUaHvI8lDiCYk8KmZp4BLrZQMtk3I9lDlQ+UPfG3QmlPSrgSNe6HlQLTxESgLvlkLiWmLs5j/aWCcBDq+pBwlZzuleebmDT/CifftN63dSw8zqDS6WZkq1PIKH/U+ZaJDnZkZy0osqV4IUpXRJNd7aJ0Tw+41yBbddaTuPBfjyhtQkM2xH6Pbu+B7T7Md1JjvBQ3W0OVQOcEjBGnUPoucRtKX2BqXRmprPqW+WhJEMTUm3XFtGMFlSlc7bzSkkp5Frxg7YqiOfwqfcKm1lk/pUKjwIrQDcRlrF0CCBe8eaa2+U9KJgYrpbjh6ON9ix16sb0TdNDNuyCi426bEUmDFcJ3W06nmDaN88ijjBy2VJ9lPPl7sE/TtyfgXKK5DmMkBbTg3wRlJBGxSoEEKGQQQQSDUHMya5c3uDkQag8iP8jWhgtxnDURWJODRyKIRio41EGzjbFdLLw8Dsa3ycc6Vd/umkR3pQ+vmaHng05bX/ACymE1J7QMa3U70HJzpB76Hm5sg1tjJ5kj40QJ2lQYmgi/vQX4xo4O8fbK7cHy3pu/EWW7JJwlLbqgG3vItu9mvPgFDvNd3ekFZRaJsyLKiokWm4JcYkR3B9G5nZxCh4KG+3QjI7q80pfDGSeG9o1fACnrfKddgy1J3MWWg5APgFoKVJPjzDuGfRi3cQE8XuAenpUhwO3K42hlbyyckS2wW1H4lxtX96nT+Huy+w6pPZUIRk51maSsNKrskg8CDQj0+uUef2o9Mq4Ya0uWmS4qTa3SZlrkOdXGFE7H7wwQfvIV40eC4J7bkZS8EJHLnvxuP4YqYcc4Crxphu6tpxPs7oko8Q0SlLqPx5VfJXjVVNXLlcafbPsnByPA1duj2IdSnqHbhPqk/aIfEpXaVtozPuI6p4r6b4bj0etMXnT0xT+oVKTHmJTnCVFBWpKvAju6beNUlwY1Q9aU6ltqSBGMhmWE43SVApJ+GyfypJoe8OXW1X/S5CnVy46pENPU+sR+ZxIHmpvtkfvCmThrLS1qG8cxHZvQkZ8/pB/jV9E+h+ek1JJJ21Vrn2gq3IE0HKKLL4aWJKalHlFdCFCudCQQfMKHMGlBaL1tN4jXVt62yx28J5RYfb+20vIUPwJrk3V2nXdKaluNpdX2iojym0uf2iOqF/vJKT86vG3XM2y8BIVlstqUFHv5en5GoVxkgInP2W7tjK32FRHiO9bRHKfmhaR+5SHTfDxPyqJpsdts7J5H7GnmYf9H6yE4podxweoqfavpFWUOKsi/8ADsp4Nac1hGZIHrsm2zVDxC+ZlZ+RUnPkmq5xisQmJNyVUEuDMA+caFLzTcylSmzkSk80mh/N0ayMCiEb1tUKIRTBQpDwGCUUijmiKNJGDiAG9HFFT1o4O9cI4wZNHFFTRkmnTYhMwtt0R2bKaYZbLrzqwhCEjJUonAA+JNdu8Q+Gn+rXotXuzxGw6LOIi5C0j3lh5Par/vun5VzF6PdqRdOKNoddSFR7eVXBYV0+iHMgfNfIK7XvNwVfODut7Sy4FvTrbKAT3qKAHAPiS1W0dGpQJki/s1BUAeVQT6RjnTGfUjFJCXr2ErSpX+6g8qHzjjDS6U2rR0d3GFSJrzqsfYQlCB+ZXRWLiFypCs7JCUBXjjP+NIoVx7XT1vazlLZe2+LhJ/lRdNwlXy8MWpp5tlcqS2yl55XKhPMQApR8BUyX+obYZbyufOp+sW4sba3FKzqfeEGppvaTbecZ9h1GT3+6af8AUcpOoNMWvUMhwqujckWuUSNnw2ylTTpP2gjCFePIk9Sa0ca9Ff8AR5qlVlNxYuiobqSZMdJSkhaM7pO6SNgQaRheeGjI8b6f/wCqKpE44tE4+hV60PokfQw6caCUMqGYJHga1HLI8wDpEZmzS3b5Ct+ZQIHz2q+tEcluYsloG7Y7BgjzJHP/ABVXPL6ypTTKuinkA/jV/ttGzTdFz1pwmW2Vrxtl0LWRn4JW1+FVXq3JlxawKhAFeFT/AIicS4hnZQc1E08BF08R7hN1Xwy1Bb4KuadeJEK3N52B7WQlZHkkJaJPkDTf6SOmIOh/RdsFktuExlXZlsq6KfKGnXFuHxKlkE/IdwpDo7VRREksq5Fo7RlQKhulQ5xkfJZH71N/pg355zhlomGlX0Hr0latt+cMtj+BNaR8CmSwtUyruq9gKf8AkYyvFphye6SSMoe4hRUeKtgkHwtTmY48kDDgHnWhzqK3PqyrPhWlRzWNOkFRpGwJygzZyhY78VOLXcLZw3DbyoLF41UML5JiAuLbj1AKOjjo78+yg7bkHEIYcXFebdQeVxJC0nwIORRVKU64VKJUpRJKicknvNLMPdQdoJBVpUVpxobV3Vy50IVSoJqRnEvu3FnV9+ddXL1BN5XTlaGXOySf7uNqtG0Q9Wr0xHvGpLi1bo7jafUmVw0LnSE4HKs4xyII6KcOT1CVDeozwRtFhsaZOuNVNNS7dbHks2+2Op5xOm45hlH10NJwtQOAVKbCjgnOviPxmvWvZ7yI4MCKXFLBSvmecUepUvu/dA+dap0emZllJnZxxxSSaBKVHaUedbJ0tfdxjJtKnaJTY7zpyht1A49cJy0GQ4VnblLnLnzPSo1cLbIGW21BShuUtuFZA8wBU10FwPlastqr5cXFR7WVqShWfpJKh73KT0SO9W++wyQcK9UWq3aPY9XfkMWljHMmG0kqedHcrk945+0sj41a591c+w5MzrIZR+ouVPAXSDz7Q4AxApxJhD/wzC9tYzAGvhWp8LamGzhrbuFU2Q3D4iPaqsTmQP0lZPV5TR3O62lp50bY3SV/s10Hp3TfAnQspu9aJ15rGZPbHNHm2y8ssvtq7stFptY+BGK5stOgr7rdhU61WN2LZeblXeboC3GQPHmxg/BPMfKrn4U8EuF8++x7VI1HF1VdMguqdmMW5hJ+y2h9aSr4qBJ+yKw0KYlporaVtp31KfI29jFp7TjdFih8/SLFuPpX6WvjzFv4raGia1MdfNF1Pl223RlWfZcWWHMdoOvOhPd0p/096WV94YPM33Udj/6UuHjsgojajMlKblFUrKgy7Jb2WsD+1QlR8qbeJ/C+1aRgvp07wstepI5AQoF71hSFY6odihCgep3UUnHSqe0to+AuXIsuoGJNlakJ/pKGW+VbQO6CpBXhwDPx+dapgeE4dj6HCpGyQKjMn0Unxokc8ojktvtODYctqDl4ajzI4R3to/8A0lXCW9XOGlZvNmsryRHlNzI4eVHBzlSwkrS619obKHUBW4pfxt9HPgNx20/E9SnRrE2+lT9ovlh5HIzQVlSg1jZTJJKlR9uUgqb5SVhXCMjTWndFaMvOmptntOqGpxT+j9R211lNwhFKgSn2yMoODucEZIOe6udH6x4h8JWJENl179CyF9qYxfQtGeb2XE4JAUfFJ376isW6MMSBbKErSDmRUp0vlUZ0vXI1pqu1NOrW4263s7JsTSihvFD6GhERLi/wsvXBniDd9IX5LX6QtzgHbR1c7MhpQCm3mlfWQtBSoHwODuDUJVXZ2tvR4196TnDuy670/KtV91LBhrZf0azI5b41AS6osvFlRBWnJXypAzylOOY7Djy5W2TaZr8SZHdiymFqadYfbKHG1g4UlSTggg7EHcVmMwhCXVIbUFAHMaw8FRmIRY3rYo/RJFazR0p5th3Cmyd0GMFTuqlUY4VikqdlE1vaUc5pZo0Igi7iO3/RCtNv1NwN17ZLm2JEFctrtG/rJDjSgFJ8CFNAg+Ipdwo9b0Nw5XaJyyHrTepsRKht2iCGXkLHkQ8VD41A/Qz1Ou32rXcLm+iejxFkHxC3QD/vGn7V+snHrfGawkJMh1S1Abk8qEjPwCCK2uXkRPYZ19Own/8AND6xkEg+5I9J5xhPcc2TyVsi/iM95pEX4gTGJd5vFuBCo8px1skDYIcBIA/v/lXNdueW3C7FfvsqLZ+Rq/WUN3y76hJwsx4CnG1HqHeVHJjz2V8s1z32uZ9wA6GQtQ+ZrNVNKlXUODJW0BxpGqqWl4KRqmnrFgaXkp05py8alZXm5Nvt26Ft+oW804pb+ftJQhSUjuK+b6oqN6XlFi5TVp2HYIRt3e1n+VOrYCeGd1xvy3uIM/8A8WRR+Dmj1a91ezaBNageuPdn27oKgkJQVHCRuo+AHU1aZQrVPMITalT6Kv5xCNthYfUbkkDwATQepPMmFcy7FZYUDsFFJ+Y6Uo1AoXLRcgdVRJbDiT5KC0K/Mp/Cm3Wdr/1X1NOtBlNSzClLZ9YYPsL5cjmFHjy0J0xeUOEcpbYKMnoQ+j+WavKpjri8w5uFfCh+kM1MdWW1AXBHvHU3DDhmzq70V4Nkko5DeBNcaWoe4725DS/kptP51wzOhOwZT0d9stPtLLbjauqVA4I+RBr0k0zqJi0cLNC20qbZVEtMVC0p2IW4C6rPnl2uJ/SVsiLRxcvLzQSGLlyXJvkGB9KMr/8AMC6q/SWRBYExSgqQOVSR6RWOiM+tzEp5gnsqWpQ8DQ+dR5RVBFENbFdDRFVkCxQxrgjWetENHIzRVU2MKiAFHAonSjg71wjjBxQ5ooOKHqNqcJNITi1+Bcv9FuXycB7RbZjc3gFLK1f/AIxXQ/DbVrb9yYRLVzQ23yt9AO6m85WPmNvnXOfDBpv/AFRuqwSHzMQB8A2SPzNTPQ12Uh6QM+6vCgfxxXqnocywvo+y2rvObZ9SPYRk3SGTTNvPr1FPYRXmrbOvRmrb9p9QUBbp7rLZV1KOb2FfNOD86YFyCyXsHBUgn51YPHqMDf7XqJs8wuUYRpJ8H2QEjP7TZaPx5qq5972FK78EYPmKyjE33JWZXLuGim1EeGh8jF4klibYQ+PmF+evrEy4rYl6z1KjOT644QT4g5p7sulbjfuDL06HDefjRLx2j7zbZKWgqMEgqI6DIx86jOu3wvWt7eBCkuSS6hQOQpKgFJI8iCDVh8DuOMnR9iumiZzgRpa8LPrXIjLrQUACtHjjAyk5yBtgnNL4eGJifAmPmGz6+9K040EQ88ZtGHNuyqNpSShRHCg2qcaZRSl5YXDeC1DcKC/mK6PvdsVf7Pb24x5XY6GZcXfYqShOU/vJyPjy0xzuGNqvutbvZAptbwtkl1pSVZQHOVKmXUnvQeZJB+yqt2mtQLk6Ut6HQW5kRv1OQ2ffQ417CgfkAakpfC25Gdm5Rw1bdTYjgQT4jaBgVT6Z1LTjPeRQ+ChbwNDB9NakSmCooUFBby/iPdAH5U++kqTdeE9nmp9r1O6hKjnol1lYH5tfnVeymjby/MaI7GY8pzlHRLhA5h88BQ+J8KsWfNb1zww1DZ0ArkSICZUVCBnLzBDwA+KEOp+Kqtk7L/F9GCwgdttBP+1Vz40iMclUjFGp3cr/AMhT2McqqOc5rX1rcoeG4PStJTg15pXnGkiHuFpubdrRc7jHaK41sS0qSoAnkDi+RBPgObbJ8vEU2tw3Xn0MtNlbqjhKB1JqxOB3GaVwa1U9ckQWLtbJ8VdvudslNocblRlkEpKVgpJCkpUOYEZGD1qa624t6GuBXI05bo1jLgPO1CtCY69+44UU/wC8RVuwrD8Pn1D4qYDQGdd3DSvjHISTFW3RtdptTMdxxSkxkEEZOApRyQn4n+FH4f2FvVeo4sCVJEWC2hUqfIScBphAyvfxOyR5qFMWoL6b1I9hCmo6CSlC1cylH7Sj4/wqV6MsKY2mnrnISQiQtWM7Zbb6/wC9zf3atK8RaxHEUyeHWl200rcdkZnfeyam9yczaNxFfVMKIVRRsDxO7ln4RZGsuPabFbTA0pGDMt1kR2pzqPZgxkn2URmz7pVjPOrfG+MnmqgzGkXd52W8446XFEqedUVKdV3kk7n407sQ16guElT7iY7CUmRLkE4Sy3nAA8zskCiS7whmU2YzCVQWSAELBAcA6Dx5f49/WoSfc/iTipqbV2BZKR9BokanU2uRSI7DZFjDUlqWT2zdRNz4n2HjS9YctE8N9R8UL9C07YYkq5T3QS1HCiENNj3nF9zbY6kn+JAPTsHg5w99HdmA5fo9k1bqtQ9lnUUtDMMO9xLJOQ2n74ycZPcmqN4OzNf61vz2i9MX2TYmb4Q7cDAPZKU0j7a04cWBnZvmwVK6bk1PuKHCS18MoMi18iTIYR2s24OqC1JBAOFKHVZPX4gCqsthL76ktJokDX3O76RYUrKEAqNzFg8U+Pirgq22HRGuYbl/dQWHGdDWt9iMtZ37JvOO0QMe8rA2JASKqG9auvdoS9H1bJOqH3SFlx+Y4sIURvyH2SVDpkKIONsionoe6aj0TEmX+wTE2pdwjmMmWI6FPNsKPtBClJJQVAYJTuRtnGcxR6/y1vz7hLQ7cbk8oJTOuDqnVoH1sAnqrYZzsNgN81PSap7CNh8psoVH9u/XwyhoXGpglKFXGfPdD3eNS296S1IiMuMOMqCuyccU40rHcpCiQR86vjgX6QIcbW2xpOxQpcNQV2keNDKX8/ZQ8guBQ6+wsD4d/MbjyUxV3C4htyU4eWPEACAe8rITjCB0HeT37GmeROelE85CUdzbaQlI+QpHF8WViCgt9R2joK+t6DwqYXaCk2z4/aPV/RvpiW+03yHfL5plMe8Q2lxo94cthecYbXjnQFEKcQhWBkIcV092ue/9IiNM8UGrNxZ05Gjxp0mSLVeVRVBTUwlsuRZQI94qShxsq7+ROdwa4oh3mfA/2WdKjeTL60fwNSpzifcZfDO4aQmLdltybsxdESXXMlspQ6lafPmU4lXkQr7RqoUQLpFDzh2TUUMQ01sZOM1q6UZJwDRkGhrCRFoA7HajpJBFasnFbUAnH8aMk3gCI6T9GB8W3ROs5ikpJkSIcVBPUcqXlnB8PaSD8RTZqrUpEZ9OeUNvdSfBZz/E0t0atGkOFtmiKwmTNLl1fHQhLuEtg/8AhtIV+/UNiMi+sSHHHEpaZUh9aVH9YorylsDzwSfJJr0xhTIkeixQ533UKI8e77iM8blg7ibs4R8w8k0H09YsLQNv9Qjrdkj6eY4X3gT0TykIR8knJ81Hwrmy3q9ZkuODotzmxV6S9ROWmw3KZnmcbjOdmO9TixyIx+8sfhUH1BoU2W8aRsMBA/Ski2oclKcISkPF54rKldyUJTgqPQIJrNsYaQDLNNDstC54rNvEkKPnFhllFsOvOfMfIAE+QESCXoy6Wjgk7dZcB5mHNuzLjElaCEO8rDwVg9+CaifCzLGtNMJJ5Sq5x1H4l1P/ACqYcSOPV21Loi3cPocwP6Vti09i4W+VcjkGO0PgCSSE4Bxy5yRUM4e8y9fadLf9XPZdUe5KEKC1KPkEpJPkKVm32PikGW+UbNuJ98q84j5BM38K85OJCSpSlAD9NKCtcjTMf4hnfe7WQAdyCT+dPFihu6hvFrsLWea5zWY23gVDJ+Wc/KoyiQHlqcB6nb4VZfAiHzaluGoXP1dnjlqOSNlSXgUJ/uo7VXkUik5CYcmJpDLN1OKA8NT4JBMSc6sSsut4/KLc9PWkX1r3UcKLeZKrW2pm2KfQI7K1ZLaAQEjPwAHyqi/SGlJuq9P3LGV9m/EUfJCkrSP/ADTUl1vd0peZAUSFrBTjvGCcfwqDcUUA6RtTizl8TXObx9psbfD2a1Lpi0ynA3W05t7B9QL+Bil4BLCXmGnSLqqPT9oq4miqrM+NFJry2pVY1YCMO1a1UZVEVSBg4jB1o4FEFGB3oBAmDUrhwlS2pS09I7JeV8OZKf8AipJUx4c21u5ybs29syYRQs+CVLQnPyyD8ql8MlDPzaJZOarDnp6wmpQSNo5Q7cLnyu1XdkdW3WnD8ClSc/kKf7XNFvu8hOcdugHH3k/8j+VQrQkt2x6ilw3kHLjamXEj7SDzbePQ/jUrulrmS4ztzgMOSI8JSVOvNpJSjmJACj3ZwRW5dHJtbODMqT3mlKBGuZJ9FRSp9oCaWF2SulPQD1EPN5ZTq/T0yzlQ7Z4h+KVHZMhGeQeXMCpH7w8KpZtwqBS4ClaTyqSoYIPnVjRbmFpQUq2IG4qM69ZbkTheGOVDkg4ltAYy5/aAeCup8FZ8RVc6XIS+pOJtXNAFjeNFeGR4U3Q6wurCzLnum44H9/ccYdn9PTr1ouJqRAQtiGj1GSArK+VCsNuEDuCVJSc/ZB6GojJ7RlQWnIUndJFKLBqCdZX0vwJj0R1J5kqZWU79Nx0O2Rg7EHB2qVQmrXrlJjANWbUigSyhtGIc5X2UgfqXT3AZQo7ex311RYm2kFslKqDXNQ1rpWxA363iUec+FNSnsDM505imXEVprQCsLeF+v/VdTWgy3PbZbdiNOq6lpxCh2R8gsgp8MqHhiSXuQqNf5VwbALEwhUlI+qsDAd/D2VfBJ7jVO220uXL1tUUqTNjhMhpA+uAcED7wJSR8xU+Y1N67EjTGVFpzqU5wUqHvAfPu8DV56LLRiEm7KT1l120K5dlXlYKGZSrkYjJiUQ1MdczqKEev1rzEOBmNylqtzxKG3jyIX9hfVKv4j5mlekdSTtLvI3CJNufChncHPtI+KThQpt1DZkNWNi4Q1LQ6SoPROU5YxjCkHvT346px3jpH5F6eufqqmG1vyFgMqaaTlSlEj2QB13wR8ae/GvYK4pmZstPiFINjTeK3B1uDwXUyl1NBcGHXi7w9i2JUPUWnkOO6SuqlIYWrcxJCUpU5FWfFIUlSc+8hQP1VYrVY8etdH+jVrLT0zUknQGvF82gtapbt01761vlAn1Oe0T7q2lrIJ70OOA5BxVaceuCmoOAHE286L1GyEzoDmW5DYPZS2Fbtvtk9ULG/kQUncGsZxWWbZmFdT3Tcct3h7UMTLKiUCuYzit8HpQHI2NGIwaO0+5EkNPNHkdbUFJVgHBHTY7VB6Q6ESvhhwrvvFjUSLVZI5WEgOS5ih9DDazu44ruHgOqjgAEmrA47z7VpGMzpW0KUhcZtMbs1Edoy0nvcx0cWd+XqATnqKjj/AKTXEtWmk6fj6odtlpSMer2qJHhc3iVKZbQonzJz51WCy5IcUpRU44pWSSclRP8AEmpaWxL4KWdaYT23BQq3J1A56nyGsR7soZh9Djp7KLgbzvPLd6xIrImRcrf6uU9nBac5ylP9e+RspZ7+UdB0GfMkyDTeiJeqryi3wwkJQgvPSHMhDLYO61eWSAANySAN6dbhAiaNscSDIwZrbXP2CfecdV7yie5IO2fujHl0Xwk4cPad4XF92Kh+9XCMm6SQ6ShKioZYZJG6UNtK5yBvla+/FW6dZTg0m0wsVeUL/wBOtDxGQHic7tJRfxi1OIFEVtx4/nLlp01ctE+jRw6Dd+dU3qC+NfpB2PEwq4yYoBEdgkfqW3DzOryQOQpHtHFc+8SOLV84yOvpdYRarEyovCEyoqK1YP0jyzutQGcbBKe4DqdPGhufJ1Ypy7uesXKcovrV2SWgllHsNoShOyE+zgJHQJ6nrTJopKrxck2FrGHXFreWe9IwAgfPc/hUZgsmicmkpmT2VnZA/Uo5A8ASCeAMSEw51aCU6egi+OHlhg8VWtST7Wwsad0+yzFjIWnlKyUKUt5Q7s8gSkdw8yahF/4VTJl7t0X1bskrdSlTSR7y+VR2+STt4mlWmtX3LhdoDUibWyXI94nQ21kHb6GQXcfBaElPwNdrR9L6c11a9K6qtATItk55JjyQcBDjgPZhXelQWkt+IWoDvrUFFLIMniQ2jZW1oamtOQoABoKRh+IYjOYFNlxtJLKyUp1pstpJrxUdo8aEiPN7jFYXtOcRbtZ3mOwNt7GElOdiltlACx5K9/8AeqFFGK70/wBIf6Pr9pctXEtKUtC4MNQpywnlZfcbSEtOJV0S72YSlTZxzcgWjmBWlHCz0coJyMVhs0z/ADFKGVT7xtUnMiYl23RkpIPmIR8tCNjR1JxRDkmo8iJAXjMZNZ1TijDb40CO+hpSArGJRmp7wq4eI1ndJEq6Kei6YtaUPXWYyn2koUrlQ0gnbtXFZSkeAWrog0m4TcML9xi17Z9Iaahmbebo8GWGycJT3qWs/VQlIKlHuANXp6Sc6wcL50Pg9ouUJFk0gtX6ZuoHKbxelJ5ZD6/uNJ+hbT9UBzvUSZnC5REzNNtumicz/aM/PIftCDqyEEjPTnEA1xq1d4dkOR2AyiURGjxm9+RGAEoT+yhIH4U2vOJskdmAhYdf/WurT9tQGAPHlSPzNMEG8IRKXJkcyDHQQnnBTygjJIB3ycjfwxipHoy0IvTLt3ujoAcXhuMkkKdz5j3UAYGRuTsPEbTMTzmMKRLyYqpdAkDJKE6ndU5cBTOIcMoYTwHvCyxLFyuEd1xQMOG52iEHB53xnCj4hGdvvHypj4r6sKL3LjNOJXKXFahvPp6oZA5i0D4qUolXkAO9VK37xEsEyY+hCEQ2SrkabGBgbAAd2T/GoNfrI9C9SlT1KN0nFyW8wR+qQT7IP3ieY47gAOuajelLbchhrUhLDadKttat3yDwNSEjcCc6mF2w2pSQvLQb6X9PsOEIYLSsFS/eVuR4VOLJp242nQt51cUIZjut/oyL2iuVw9seVbiEn3h2YcTkfaPhRZcO06IbSxIQ3edSABTkZYzDgnGeVzvecGRlOyEnY85yBENRahmXeUt+bKdlPudVuqz0GNh0AAwABgAbDaqO2WJNol29AaUPzHWvDOm+Bac+MVZPYOuVeQ3cTSoyqDWG9b3Kj2Bkk4Skd5q7bG2dJaci2PIRIZJkzPEyVgc6T+wlKEfFKvGqw0EwGrj+l3ACqIcxUKGR2vcsjwT18zy+BqTSLkVuKXzEZJKlE/Mk1Yuibfw6zib26iBwOavoOFd8R2KAzCgwO6LnidPIep4Q6Xad+kLtGSD+pQVZ81Hb8h+dM/FB/lslnjk+0t91z5BKU/zpRZYzgSJstKmw7lSFLBA5emx7+mNvhTLrt5eotQ262w2iFNtIaSD1K3Fc2T4bFPwAqwdIJtb2EPKPeeKQBrmCLckw1kmf+8bQnJNfY/UxEp1vXBREU5t6wwH0j7pUoD/00kqb8Vre3bLvbGWf1CLe022fFKFLQD8+XPzqEVieJSipCaclVZoNDz19Yu6gAbQVRoh3o5oiqiTHCMx40YdaKOtGrhAmDA7VP+EaUu3e4RlKSkPwXACfuFLn8EGoAnepdomR+gZsC+vH+hx56Iz6R1KHEK5/9zmq1dHHkyuItTK8kEE8gb+kJL2bBWRtDlqaGYt4ZuDCf6QwQHk+PL0V+Gx+VOVu1RK02+87F5XYkpGVMubpWkggHyUApQz3ZPWlmqoxD63EYyglCj4gbA/Ooa5KSwyWHVcrWcpUf6snqPga9E4tItyDrqmTs7R2gchWlz468eERuISQWaKTUZEcP2h2uMAW1aJEJ4y7RJJVGkhOCFYyppwfVcT3jvG4yKPp+bFXc/U7iymVBnNqiuNk4OTuhST3KCgMHz7wSKZ4d0fs6nCzyPx3QA9Hc9pp4A5HMAeo6hQwQdwRR7zBRKgLu1mW4uI2Qp9hZBegrztzY95BPuuAY7iEnGclemzLKPWpqAa7JyI1HEeoHKsM2KsuJ2zwB++4nyJyoSBCO+6ImWVbsqCo3G3J3LjafpGx/wBojqn4jKfPupph3B2LIYlML5H2HEutLH1VpIIP4gVN42oBKabktLLS1DmPKcFCvrDPx/lThb4lk1AxOauVvQqe4rtkS2Fdk7nACunsnoDgpPf0zVhnug6HSl3AHwpty4Qo3AIqKK14A0I1JiQVMpUSlxMRq9yWbLrBE+Okt2y5NiU1t0ad3KR+wvmT+5W6S8W3XHGxntDl5Hcs9yh4K/iPOjOQHbbHVaZyF3SzBwrSlAAlRFnqtrOxztlOeVWN8HBCByI7bg2gvJlx1g+rymwQh5A7t90qHeg7j86gpFU5hzi5KcbKFbW0n+lRsaG4INgMwbpNzQxydkhIBqQKV/UBl47x4iwieaYvCdV2L1RbnJcbekJbdOwU19Xm79vdz3YGeu0FupkaWvzUplJbcYfQ8WxtyqSoKBSR8O75UkhzptmukebA/wBpSrATjmC87FKk94NSW6X6361i8iWxGltg5ZUr22z38p+sP84qSmpsYxK/BvK2JhvuVttDShOtLEa2N7kB1a5d3rAKtqz4c+G6H/XGk0X9568WgJTJey+9FawA9n2u0bA6LIOSnv6jfY9Scc7lF9LH0NdN65cCF6+0NBSJbo/WS4SVBqUlXeShYQ8M9ApfjXOvAeLa9a6htekr3cDbVTSbW3cACfVXlj+iPFIOVI7QJbUPsqON8VcfDuPdOEmrbxorU1sMSUFOLlxirmamxH09k8ts9FoUMkKHercAggQuMSkpNAPS/YWRtFPHI7PI1ChpmLQeSU80C27cA0r9/C4McSPJ3I8KId0/CpBrzSUnQ2r7vYJWS7b5CmAv+0QN0LHkpBSoeSqj2KzIxOiCkVJeG0aHJ11Zv0isIt7L/rMgn+zaSXVD5hGPnUbNGbdWyoqQsoUQU5ScbEYI+YJFC2vq3ErpWhBhN5svNLbBoSCK7qjOJvZ3pXELVs2ZJOVTX2WQgb8gccCUpHwSTXfFr1eiPxWnWfskG1h39FtoAHIs85StefABAA8gT31wNYGXNN6K/TCXFMzpkzkt6Un21KaHvjySpXXxGKvj0pb3cOFJtmnIczkvk63tPTHk4LjTTkdKVb/VU4SvfrjJ7xVqn1FcrLl07TigpStbqUSK8SCDyodYaShTtLS3ZKTQeAp6G0VLx21vbte8XdU3GwqItQkiHAcHT1ZociVjzWQpf71Ra1tvaPDtx7JSnCw6wnH1VOIKUq+RIPyqOwnjGjkIA7V1fIn4dCf5VYpksSdOxbQgJ9cekCQsr7m0DHXzUR/dNT+AySJuWuqjiANk7lLVbxrc8KQSacKF5WOfIC8TjRF0i6l4S3iC6lvMJlp15Cz7bbjbiDzjyKOffzV4VaOmHNXaD0XcGtOs/pfR12aVEu9tdcIbbcUR2UppQIUw8lYQedJwVIbJznahr7pO66L1GgwU+zPhPMLS4nKJLWVIWCnvBSQfIgEVcnox+kPA0pLGlNYNtR3VI9QVLkn+iy2lDl5Hz9QlJ2X06EkEZOhuTamm+oxFkKFgFaKKLXPyqKaXyCgeQhvhEOdtFxWtN3+CPaOoeEPpVTWOG110xxssUm9aScjmJL1LaIiZK2UEDDsyIpJxjqXEJWnIyUDOTxd6SXAWVpqS9q3SUqyay4cvHEfUOkkfQtg7hMthKlGK7vuFBKD9XvA7j4RW9my6+maZfltwrzCbTJEFwhX6QgObtSEI+ukjIVye6tKwdiMm4yegtp9u7Oa00G3LsEFxBN2hWOQqM/BUer8ZQ2UyeqmlApSegA2TmmJSki9NqMi4EhYsDltfpJ+UnStq2OYh9KoEqz1YTQDdoDuG7gPCPJBac9CD51rAwc10B6RHor6v4SA6mdeGp9Iz3sNaihtciUOn+qktj9Q75H2VdUqVVAOJKTiqO8yts9oUiXSoKFjBDvmjIG1BjNOWn7HM1NfLfabejtZ059EZhPitSgBnyGck+ANNYV4R3h6Fibf6OXo+6w41S0Nr1VcYkpmzocG7MNnIKh4dtICUk/Zax9auW9C6MfvlwF71Mv1pcl0yfVZByZDilFRde8iok8vf1O2x6K17EuWqbXZeGGk7cbsVNR7dAjt4CfVY3Kpx9ZOyUFYSpSlbe0c+FVLxziQeFGpJ+lYE9VxuVvjtwZU1OQl64LTzSCgHcNtBYQM7koycFWBfcDlJNhZmJ01IFdnfTfwrQAanhERPLeUkNsW4/b3J0EU7dZbusNYXSWvmkIkzXHEpSMl32iE7DuAA2/lVg3S4taJ0qt0uoN2mpMaOkAENDHtrH7I2z4kAd9Rux3W0aFgF6RlUpaeVDCCO1cGNwfspP+c1HLzd7hqS9rmXFpTS0gIbj8pAZR1CQDv35z35zVglJs4W0ppCgZhzOnyjjxzoNK15olBfWFUohPr+a+UOFqHMWXHcLLagpptW4Cu5R8SO7w69ehrE63qPXK58wl2121tUqQT9ZlkZ5c/fWUo+LgpLFgyLkX2G1Jittt88iY/lLcZs7cxxkknolI3UegNLo0NmY23Z4PbWyyFSVPOKQDLmqHRTgzhI+yjOE9TzHKqTmficQcbkpRsrINTTUiwBOVBetTQZC4pCKkhRUkHtEUr+kHXnuGepteIvcLg7LkSZ0lfPIkOKeeX4qUSpX5k04ad0DO1A43MuCzabUrf1h1OVuJ/7JvYrPnsnxNWFekaVsFsiW+z2ZtU9Cg89cprhefzggJHRCRvnZPXG+wqPSdQhCH5T7inezHMSoklR7gT8cCp1noWiodxp7q20XKE5mlzVWg5VJ3iLCwEooKQGrLnb2buzbrQx6rbbbHRHQgnKlLPtOLWr6yipW58gBgAUjhsCc9yPuGPDCQ7KkBPN2TX1QB3qWcBKe/4Zpus1s/on6bvTimYTy1FpsD6aavO4bB+oD7yz7I6DJ2ojtydnK5MBtkLK0so6cx6kn6yvM/DYbVVmpwPnsp2Ukmidya2HKlt5HMGImZIedUW/Pdy4jyBz1ESuTqeVfWYLEkpRAtrKg2hCQA23sVEnvJwBnxxSXQ8Rcya/dpH+1y1kMpP1Enqr8PZHlnypgbfTNT6m2SYvMDIcT/WkdEJP2Qdye8/AVYejojYKXXMNhR5QegQnvP4fwq/4RLnEZpt9w1Si4OhVv5JyB1JNLC77DpPYVWlK5cv3iH8aXwvV7ccbeqwmGiPAkFZ/9dQH51I9WyHtQT5uof8A6WbOdaaz1AQlJSP7ik/hUcVWD4u/8XPPTIyWoqHImo9IfqUlaiU5QQ0U0Y0U1BmBEYKNRU0YDNcI4wdA3qXuxuThalz+1ubjmD4IQ2kf+tVRJsZNWBqGOYnCfTwPR/tnyB5yFJ/g2KtODNhQmFn5Wln0p9YjJtVFNDeofU/SN1nvwvGn2FPLCnmUiO6SdzgeyT8U/wADTNdGEpJGAc9M99Irzan9A6kchPFT0V1pp9t1IwH47qEuNOp+KVJPxyPGtsh0qQMKCm1bpWj3SPGtZwvpGnF8KQw/dxoBJ4gWB8RYnfXeKyrytoVMMzgcjbNjtGu5B95Pw8RW22XSTb5bcyDIUzIRkBad9jsUkHYgjYgggjYitjm+cbkbnH8aIzDTIkpPuKP1h/Os/m5VRdAYNq2G7kdKbvKkRyikpIWLe/OHu3JZvMspgtNwJz26oCjysPq/7En3FH7Cjg9AegoxkvWqUApoocbOVNOgpI/w/wA9avzUHo86Yd4P6dvmmNQC7aokNJXNtqHEqd93Kyhoe2ORQxjc43qmJ11h3CMY9wWpi5t5SqWoZafx9sdUL8Vbg9+DknQJWVfw6XCVvbN+ycqEG40Kb6908DUmpSOLMYiVKlqkJJSQQdoUNK3uQdNfodc6NqRH0DgbmAY9WeUErV+yTsr5b+VMUh5+3iRHWOdDn6xpxPUjorB6KHcetNVyhBGRygg9CndJ+B6GjMvT1we1S760yzstp32uy8Md4B8jUXPYxNTjpbmm9pYHeTqNap1tnTStqViwol00qg23Qdl9otYkLU08g5bkI8R0JA3B8x+VSxq7QNSw0OTmGH5yBh1SkjKj9sKG+/x2NQR6Qp08xYUkH7ByPzoIWFTWQzLEN1SwkOukoSjJxlRwdvGoZjHfhDsOtpWg2O0KEjSysyNDnc1JrZV2XDgrWhG79ok0u3zLXIbutuU8gMK9l8ZPKob45vw6+Vei3C3iFp/0ouFkS66hYSb/AG09hLfjAesW6WU7uoPUNvAcxScoUeYHdAI4KkaF15bzySbUXsj2ZEOWypKgehHKvGD/ADpRw911rXgBrVrUFvivxnOXsZUR9BLEtkkEtOch6bAg9UkAjcU2xeV60B+XQtIzoUlNMt+WQyJEISU2y52Q4lXEKB9o6M9KP0WL/dNFRNZWuILq9bmiyubASVonRU5IBHVD7Qz7Cveb90q5Bnh1SPn5ivV3gR6bGmNUS23LZMiwJUkBu46avLqEF7xCScJdxuQtPtfaSOlZx59Ajhh6QLsjUXC28w9CaskBT71lmZEGUvGVewMqZX3ko5kHryjc1nri6qJWM90TZRbsx5PlNChIyNs1bPEj0XuJnC+4vRr1pOa402T/AE22J9djLA+sHGuYAftYPlUZ0HpKzXi8JRqPULWnoLavpUmO69KXj6rbaU4yemVEAefSnUtKrmnUtN3Jhq++JdsuLBoNwJPgACT4CHrQthmaqclainpbRa7MymNGbUk9iFndLSE9+E8yjvklQJOVZpDxU1XctY6mumpdQSDLulyfVJdcVsVE+4kDuAGMJGwSEjuqxtea1gRLdDtGlbBNTp2ChXYJfZUy28vqVOOKALilHBUdvAYGMUi81P1bd+aY8HFqJW4pICUNpzufAeH4Vpk0iXw2SbkJdPWzKyb0ttGgpU50oBQVFRekVvDlzMwpUxMJ6tvRJzAGVRvNyd1aCucJbYwIymXnELcUAXAhP1jj2RnuHSlmnpD8nUTL7qiS8vstug8AB4ZFEu89qKgxIJS64r2VOo90eST3/Gphb9Ms2rR36RkSRHmqXywmkH6Z1acDmSO4BR3V0GPHApjhssBMJbYc7LBC1fpKhYCupNCOZoLkxLvvBKNpYuuw3/n2ieI1o3deJCWVrTJFnYjxARuF+2VPn8Ty/Kpdxr4a2LT+tbPKtam5MK4WsPrZWnCuZL7jZSfPlCfwFc86RW7p2bFvDgUplDqm3vvNE8qj8uvyqytZa6XB4r21ia7mFFhtQX3F7htxX0mfLBWAfnWiYbjqFMS7s/2T1pqNNl3bKVcAkkiu4XzhBLewsobuKeopWHHibpzVdkGjnHp0xVmgpWiyyUuKD0AEpcUyh0e12ftBxAz7IWrHfXUvAX05OJHCz1P/AFtZPE3Rqx2C5vKEXOOnPKpJc910joUubn7YqIam1xbtUcAZNhnR21XCxLaejPIAC0pbWMZ8R2TjiflUn4M2C12hmfbZq2XLLd0o5XVJ/wBnePsgr+4oeyVdR7JOQMhzMYRhoYeRNSoJCjUCx2TcKSRffQcOQhdL1SFAxdt2476B0hqOFb50lo8MNYMuJt1yloPqzZ29Ytk9JHMwtsrSUqUCAlaFAjHNXnF6WHAU8CeJb0KDIXP0vdEGdZJ6yCXY5VgtrI2LjZ9lRGyhyrGyxXW2rODDeqNN6h0g/IUb6gIuNne5hyySgK7PPccjnaURuCoHocHmvU1ovs7h1D0jc3kjTZk+tWZ+eSV2acEfSxgRkhh5vJCegU2kjHKrObY3gpS0X5VRcAIB30PdJ37ibXGV7JNOIQ7sg0B0+357RzeE5Ph8a7I9FP0W9QTLe7qiVE9QlS2CiLLmJKWrdHUn23ld5ecSeVDY3CFFR5edJFkejdwE4E8L7badX62ux17qF088O1PM9jCYcHRRZyVO4P1nCEg/UJq0eMvpl6X0Wz/1xdockpTiNp2wqQ47jqlJxs2MnJUvG5zhR2rO3GHmDVaKc4l0FKsjWEOttX6Z9GXhrP1HbUJeuHKmO27Kx6xc5QyWmvJsHKykeylIUd1HJ82VyLlqy9PXm7SXX5Et5bzsjcZUtRUs83iSSTjfepXxM4naq466uTdZUB1uCyS3AtUYFTMRBO4Cl45lnAKlnc4HQAADD0Bre6crdvsSW+Yfr5s1hCE/iurZhUkpIMxMJWRnQJUa04j6mkRc5NtN9krSniSB7wQ3Oy6Rh+txoccy8ENKUApxxfiVKycDqTnyqCu3JckuvF8yJj6y45Ic3yonJPmfypsuSlm5SEyJSZzzaygusErbVg49g4A5fDFFbfWyoKTHU4PvHH8KeOYyJhVGmwhsWFBlXM0TkT400IN4Vbl9hNSak7/3iQxn5MtDLAUpYSrKGkjqroVYHVXn1pzU6iwZMp1KJI6RkEKd+Y6I/e38qjbl2urUEcjgt8d44CI45FO+OVD2iB5nFabfCL6hyoGB1UogJHxJ2qdkMZmZdwIlUUVvVnfUD1BOlLR3Upa7aocV3F6c8o4UeZWeRPtEnz8a3THGrc4ET2RMktHKYAP0LasdXiPeIz7ifmeopfDnwrYOxirRIuCzypfQn6Fk+Kf7RXh3D71Xhob0ftIq4aaivGsdRGyX2Owp2Hb3VpQ8o8pKVLbV7Z5lbBOx7++p9yWmMTly0HtqpG0c7k2FqlV7k90cTlXsRxlnDkhczUBRAAAJUa2sBeg8/rzRdbzJuMtUue+t99QCeY4ASkDASkDZKQNgkAAdwrQ0l2ccK+iZP1QfaV8fAVtmREtS1YVznPvHu+Fb4xSkb7A9PE1QWJEiZUiZV2Qct/M613edYtLQRsgIFvaHizxkgJTslI8P4CnrUl+Nr00+EEodkgx2sbdR7Z+AScfFQpiYmhrCluJabSN1EbJFJIUGVxCv7jbZcagw4rsl1wjmEeM0krWs+Z/NSkjwq2Yxj7eGYYqXlzRbg2RTQanysOJ4GJRtWym0LlRUL4TsOITlTFyStR/7xDiT/wDjTUMVtVj6fYTJ4QahGMllMd8eXLKCD+TlVy5WZ4w0EdQsDvNtn/iB9Ih5RVS4Nyj9/rGo70U0Y0U1VzEkIEbUYUQUdPShEAYUMJyoVbPEmD6nwp0Zgbm1MO/Nb7yv51VUNOXE/Grx4sRw9we0i8PqWOD+TqwaveANbbE6f/hX6UMQM+sJcYr+sexiacPOGkH0o/RsiW23uMx+JmhnnIUJTywlNxgOlT7UZaj7pCy+G1HYEcpwFAp5lkxrhpW6y7Tdor8GRGdLUiLIbKHWFjYgpOCD5VYHo0cVzwn4mRJcl9TNmuCfUbgQdkNqIKXf3FhKvhzeNdh8ZuHmmOJ0YI1Nbz+lUDs494hEIlIA6J5sYcSPsLBGPdKetVKUcel1h2XNFD88onyQc44DXEWUpeZWHWzul1vOP+R8q1cxQfaBQrOedI/iP8KsfVno86i0pJdd0/cI+oonUoZIYkY++ws+0dvqKXVeTHF26QY91gSLbKHvJdaUk/3VYI/OrSjE2Xv9X+WrjkeR08fMw0W2od24jab3MZQjlfWAghSVtqPskdDnqD+FKZ2tnL5tfoybsvp68FdlMHxdAPaf+IFHzFMbj8dZy27v3EeyaOywiYC2kpXIPuJzgueQI7/4/GufmZiaOwl2u69QeGvgKHzhqZdkkKUi41yI8cxxhwiM2+Qh1qDJcKt1p7VBbXy94UASDjxB7+grbYpkjTN4YuKUB0tLBU06nKHB4Eio+04qBLS60rkdbVnlX+YI/Kn9DzU1kPtKx9pAOSk+B/x76s/R7qZ5KUA7Ew1cUNlDOtK5jIiotTO8KOJLYqDUHfDrqK8WzVFxlTo0KJbXn3C4qE0VNoQSc4QckEfHeozNZZQVYZUgZ6dpnH5U7GU8uOGlBKm0kqHM2k4PzFIHbcX8rLDfxHKkVL47KKcbCwkFZ1CaV8KKvyoOEJtHZtW0Tfh1xXatLcay31Tn6KSeRmcMrcip8CBupA8BuO7I2q7Llw4sF6svr8bVMe+wlpJSu0AOBPkskZR8FAHyrlFy1ISCS40nHUJPMfyzT9adA6kSpEthD9pbUnmRKdWWStPikA8yh8NqhcLxvGZfZklNdcjRIzA5gWA4jxAiBn8Ily58Sy71Sjc5EE8t/I+EdccEPScsvBuSnTvEXRlp4k6KBCGnrhaoki5QAOnZuLT9KgfYWcj6qh0rqC58U+DnFPT7UvSNv0/2SAFss2suQZ0QjpltpSVtqGPs48Ca8t7rZropkOSbncZryE4Ut5xXLjyO/wCZphs90XpTUMO7CLFuDkZwOerXFvtmXR3oWnIJSRkbEHvBBwagukEght0TLcv1ROY2q+otWJ2QfUUbC17XGkeqEv0xYmkgn9J6Jg3VxpIbFzgoaamgjov20hKz47oJ8apTif6ZEPWTTkVm5foyY6faEtlTb+/gQkj5hVN/D/j96PutbY03dtNRuH95CRzsXAyp0BawOrTqlq5QT9VxIx05ldai2vJmjpT771p1DZVMuK5WmbbIjFSj3JShscxPkBVdlJrqF1bok8bxIONhYveKc19qKHPdWty6Oy1qGVlBW6pflzHYD4mq9d09Jfb7dxLjDD+FJYUdyPqkgfHYefnV/u8FF2mIu9aqLdkZx2keNdnAwsjqFuBZBA8EY5j3gDY1DxB1zbUOux7K/wCvvnZU0JIbR48mQCo/eIAHdnrTibnjM9t9VT+enpCaGtmyREJ7LsrmlttKFKjnmIUMgK7h8ql9piJVEXNlvKce5CpSlnJCRk48h1OBtUQszCkuLCjlRAyT8acdQ3sR7d6gwv6Zz9dj6qfs/E/w+NWXB3msNk1zswMqkDerIDn7CpyrDCaQp5wNI8+GsWZoLTsfUulpjLiMuiKrs2h1W4pOUj8cVnEbhy/aNItzpnM9cFONuSXFHJUtasKOf3vypu0ZqRenV2+S0oDdpQBHUjBqy+LGtI0/QC23Fp9Zm3CKhpPintCtX4cg/vVoDzbCsPU4qlkAV50p9IhEuLTMBI1MQjR9+ckcONVQ5Tq/XLfbXUFZO7jKklLZPmlR5fmmr64M6ua1NpeJdMnkXHbYdbB915KeR1P94c3wWK5ovdrlwbYsxFFAkBMOWAPebUtKgP7zYNST0etYOab1NcdLyXOWJc2zIi83RMptJx/eSCPilNFE1MyE6yxM1LZSG68ySgnl3fGsO1KS4ypbeYv9/vHS3EDVV10y/aNZ6fQucm2yA+qGo4HaIITIaTjol1BQvHcspUOm++BG09x+0PrOLYSpTc31tyzuuJKDzNlT8dJHctKgWz5FQ6YrRwqvDGr9Pamsz6+YktzGTjpkrbXj4jsz8qp3SWul8BuPN00yytQiRtTwpTCcnlAUpPbJ+BQuhxYtsPfD1p1gUjxoFIPl2TvNDviNSpT6esSLpIPhWhH184ScDeKundNRS5qODbH4y8FT82MHXx5A4UTjwwanOs/SPRrVhWmtB2aLpjTLnsyrsm1xGbjJHeltSUfQo8wSs95Hu1yPrSK1C4gahjMENMt3OU012fsjlDywAMeQFPVnau/ZAMXq4RVD3TGfUcfEZ/nWfYQ6idcC3ZfrNnSoF+JMT83tNN0bXs11MX49w/sGnLE1NfvSLIxjKn7oQEL/AGcAEnySFE1S+u+LKLjFkWTT5cbtruUSZp9hySn7KQd0IPfnc9DgbGP3fQmpJfa3B9T14aaSVOSQ6XFoSO9QWcgfiKYYdpRKAw4zk9y1ch/3sD86lMUxnFpkGSQz1CDmDmRzIyPAXyrSIiQwqXSr4h53rVA2yAB5b+flGyI22UBKWSfAlf8Ayp8tE+2WCW1JmRI1wLas+pLWV8/krfAH5+VNxtAhL5fV2lK6dUrH8SKcFuy4sExwhAZWoKKUtJGSOm4GcVM4JIuJR1hbG0nXZ2gOQom/iRvBieUraNjCe+SZeq7y/cCwlntVfRtNjDbKO5AKu4DbxrXOgQLY0y1cJjnrC/bUlhHOUo7gkEgZJ7yRgDoc0pTIbt0f1uUSoDZCM7rV4D+Z7qjK3Tc5i3nllx91WyUfgAPyAFQ2PhiSSUV25hw1NTZI3kV7yshc0FTQWh0lO0kkxI4OslWP/wCQRU2tzGPXlK7WZ8nCAG//AAwk+ZpH+lpjwWtTizzklTjiveJ6kk9T+NJJMdu3rDCyhEgfrE5Ci2fsknbPj4dOuaIh+MlfM7IyfP2v4VXmJqYlCU9bs76EAD81FPWGoYaBKkpudcyfHPlG7k7VWU5Ue9RG3yH+Nb0M9ihTrq+Rsblav89fKsgyXJ74jWm2yLlJV0S22pX+6nJ/hVg6U9H2/wCrJjS9R3KPp+GDu2cPyQPBLKDhJ/bUmk3MTaZr1X8xfCtBzP284eobV81hFdRI9z1pd4Vls0KROlSnQ1Hhx0Fbr6z09kdf4Dr510rxd4bwPRb9G5rTMhxiXxG13JbN2kMq5kw7fHUl0xW1DqC92POobKUggZCATefBTQWk+FkR1GmoKUSltlMu9TVByQtAGVBTmwQgAZKEAAAe1zYrir0jeLS+MfFGfd2nFKtMZIg21Ku6OgnCyPFaipZ/bx3VUZpx6Zc6x81Jh1WmULuH0T1nhPrJPJ7toW7nzTLYNVQ6nBNXRw6QGeEmr1k45rE988ymRVMv+8au3SFnYZkv/wCLf1iDkVVW9/efpCY0VRo5FEV1qgqiaECKMkUVNbBQpgDCyIcKFX5rJk3DgFplwe1izKT8C1MeB/IVQEdRChXROnki/wDAW1Mk8ymX7hBI8iUOj/8AMa0vokjr3XZYZuNrT5pP2iqY2erQ07+laT7xzaRhVdrejDxNY4s6Zj6FvD5Oq7cz2dsWrdVyjJGzP3nmgNh1UgDG6DninBAAOx7807hm46ZuiUntoM+MtLiFIUULbVspC0qHT6qgoHwIqgMBQcCgMosylgdmt46o4nQHre7KhvhUiIrmSptQw4jx3PvfPf41RtwuE/slRVSnnIg2DTpKkY/ZVkCrStXpNtcQrUmFxCuEiLd46AG703ETKbl4GPp28cyV/fRkK70g5UYpqudCfUHIFybntuDKHo0ZTYPzKE/hWrYfJyk/L7bNKjvJvUeFKeUJlNdYq6fZWRlXYowe9Axj8KZX7cltWySB8am8ozAOchsgf2rSST+VMc9ZcScx2UAd6UqH/FUNP4UyO63Q8hHdpOsamZVsuzPJdy/HmJ2RcGEdqVj7LqMjOO5YOe4hWxG632lMeR20G+W5ONsuOqb5h4FK001qjKIBCEgfP/GjRGQl9JWPYB3ApnKNPJfQqgCqiirg86288+MJLJ2ewqkWRp+26euTqUak1CxbGQP18BJlpP7iQFD4jNMF6NkjvFuDcUSWQo9mEsOhSvDYpG9XfYIPBfUPD2Ay0zPhasZZ/pTU+YEMS3P+yUAAB0wjIV5mqxvwdtvaRocJm0t5wUxUciiPNZ9o/M1uE1NYmiXNVpXahKkX4EbJFQdCT61ilS2IiYmFtlK0qSadqiQeIzJ55RXUyYlZWGo73XGXByAfzpTpzXuodHEots3kjqOVQ3UB5lR8eRYIB8xg05NWNc1a1qCi2j3ld5PhRJdp7Jkr7NERjpznbPxUdz/nasem5HEXl/FBZRTIjs030Iv5mLP10utPVLSCDob+8Td9+4amtDc+fcrGCoBXqNqdCnE7dXMrPKfujPyqDXYRrepSUqbaW4CVFSgTjx76jcyMlS/Y3T9sjc/Af41vh6alTJjcWOypx9W6kBJJbT3qV4YoxxqafaTKJZ6xzLbKiokm1hSt8rH7xzUo2z2tuid1KARqRHM91fq+VIB3dVsPgPE0KYr1udDrLq2XmzlLqFFKgfIjpUpmW9qyRkoUewaQMDtDylR8T5mmtSmnUCWtYaiA+ytzYvK+6nqQP40rPdG2pWjUysdcbm4oBqeCRvOfMgQ4RMlV092GSQ08+O1kuLddPe4oqV+JpPGbDstDYGUg5PyrdcZolOlLQKW89VdVf4U5W6NFtED1ma4A+8MtsJ3Xy+JHdnz7h51TES0u7NdWyQG0XUo5UH3NuOloeqcUhFVZnIRsU6qDDWttPI6TlTxOcDuCR49d6aRHUpBeUDhZV136f+9KRJcuT5WtPI0jZLY338fM0/X21pt8NLW2G2EtZHe4d1f7yj+FSy2jiCVOt16tANK799ON+O/cGvWBlQQe8qN2lZv6SfSwEnsosVCU571ZHMr8gPgKWcQb27OmRrakfRWklalA9XTykj5BIHxJpl0tdf0OuYhlBcnyQ2zGGPZQeYkrPw2wO8+Qpyv9tbtWlpLiiVSFrCedRyVKUd9/gCasTLq5vBFtlXcClLP9tdlI42B5ADWI1aUtzgURnQDxpU+/4IsCXc4sp9bOMpBKhg/WHQ1Wep33rPqBiXEcLcmOlMhtQ6pUFkj+FPNscW892h223ydhtkmo1Kl/pybcJYP0RUG2s/ZAwP8AH51Y+kU6J6WQ2LLWTTfRIJJ8DTzhrIMdQ4dwF/GOwPRn7d6+rQyAoSbcyB4HmW2RVD8Vr6nVHHXU+oGCHGHriuW0pPe228UJI+KWwavTh64nhr6PkrV7j3ZXCVbotutY6FyU42ogj9hP0hP3R4iuXNQupscue0lZD7VuYhpB687ntK/BJPzomLTTS+qm3Mkgf7ijap5JpzMM8OClFxCdSR4A09zDJHlC93iXJdKVqlvrdUCRsVKKv51OhGk2C3GfBuVqblNjmVGuTiUlwY6oIVufunr491VU3BWpSUqRjnGUZ+t5DzpbBhpS5h5JCenMlO4+I7/lvWb4fiDsu0WUt0UclhRBB8B7mkWOalg6Qduw0pWsOWodbX7VhSi4TO0jpOUxG0BpkHx5E4BPmcmtlpuTDQS0/FkD7zSe0H5b0uYtC3YaHEtolRhsHE+0kfBQ3Hw/Ktn6JciKSpKVJBPsHOx8s+NT0jKz7L3xQWVE5lQ2q+d6cjDZTrGx1SEgAaC355QrgOWS4SSZFwTDaR1Uthzm/AA1I7mnT8VgtWW7s3Q8v625H1NtB8kHmUr5lNZpYO3WS1FuMGPeGs4CZSOdSR5LHtD5GrP15F4NWHhxLjw4UqVq95ADIt80rixHM7lxSgrm2yOQHPiRWvyk9iBlgELS3tapTfiTtVoBvBPnFYexH4ebbYSlZKjTs0UkDerIj2jnmbp5uZIU/P1HaQQNuV1xzA+ylKGz+G1JnJdssrRashekz3Bhy5vN9l2ae9LKMkpz3rJ5u4BO+UMmPzPKKd0E9DQtRTthI+GD/jWJzMs47MKUE9qt1ZqJ1NTv35xdkKVTtqrCePaEOKxyc58zT/B08w0EqUw2o9crTn+NJogeYOEttkfaKSf50/wzKdPNzlAx1QgfxxUvh+ES5F2qnkIVAWs5w62Wc/b8MIU56us4LLRISr5DY1fPCnTc6+TGW1tLbiqP6pr9Yr4ke6Phv5iqo0i9aoQ9YuN5at7KD7bjjalkfgDmpPqn0qWdGWhy18Np9wcuD6Sl6/SmgwI4IwfVmtzz4/rV45fqpBwoLYxKy2HMbTlAojsjU+FKeOXjDlLWwKqMTD0ueLsLh9p1/hnYFN/p2SgNXp5g7QWOvqgx0cXsXPsp9k7qUBxUOtL24s6+zneQOSpKg4+4tRJOACta1KPgASSaQpQV+yBurYfOslUFKVtHWB2gTSL4sTBt/A/UyiMc1qjNH4uS2D/I1R7/AFroLVjabRwOupCSn1ibb4KT48qXnFD/AMpNc+vHNal0zb+HmES3/toQnySPvEFhaSG1LPzKJhOdqIqth6URVZQqJ4Rg2o6e6iUdNCnOOMb2jvXQnBOUJ/C7UcPP0lvukaYn9l1pxtX+8y3+Nc8JNXB6Ol25NRXq0KVhN0tTwQk97rJTIT+Tbg/eq99E5v4XFJdZ/UB52PoYhcTlviZZbf5a8Vnqq3fojU1yi/VakK5c/ZJ5h+RFX5oGy6e43cLGY1wUYmqtNIERM5sZW5DJJZ50/XSk8zfinCcHfFVRxhgiPqVqSkYTJYGdvrIPKfy5aa+HeupnD7U8a7RB2qU5bkRlKwmQyrZbZ+I6HuIB7qVUGsEx16WmE1bCyCP6a1B8qERHYnJvz8ghcurZeRRSTxAuDwUKg1tqcoc9YcO7rp2U4nsBLZSdn4p50kfD3h8xUXt95uGn5BchSnIqx7yPqn4pOx+YrpvVlph6jssW+2OR29smJLjLh2wR7yFAe4tJ2UPHfoQTT10jPMyOWS0SOhKgFA/A1q7/AEJlp5KZ7DZkoBuDStORBFIaYLjS5lAS53xY6EEZ1G/fEeVxLff/ANttsOQcbra5mSfPAJT+VJXdVwpThUq3vgH6qXUkD/dp8esLBQVMNoSVbnCQU/h3Uyy7Y6ysgtKQR39341V8RwXHZAfzprbH9oV6m/nF2UsrFVJrCV2/sK9y3u/BboA/JNIn7w84r6JliOPupKj+Ks1tXHwTkoB8jk/gK1GOkHZBX5r6fgP8ao77mIKsXfIAH/iKwkNkZgCExkuuElay54lRpWzfbk00lhudIDOQA12hKfgB/hWkRXHsnYITsVq2Sn/PgKXW26SNNTG5NvXyS0Z+kdbSsAHu5VAj8d/hTBCX67a1qSnU6nkK386bzCbiQU2SCdK5exp5RKRq7VF4jJixGojDLaQlTsaC0220PDm5cZ+G/wATSY2h+Q+2lTj1zmrISH3cnc7YQk+6Pz+FKI/FFVzUhmfbDKcUQkKhuFBUemAghQ+QxVlQOJOiNBWeQw9py43XUj6OVBVMaQ3HBBBQOVKiVdAVDzA8a0SU/hk011rk0pwIp3gqidwAPZrxqT+mmUU99czJ0SzK9o5BOzfeSai3OnnFaSLCbO8W0f0iV07RIyEK8EDvP3j8sdai9wfciOrbiSFoUdnXGnCAfu5B38+6n2+6om6jlrbeSza4icqXDhAlWO5K1k5JPTBO2+1MMoIOUNt8oVgBA3J8AKr2JGXeQpMokpQNT3jvtem41vpQUiclA6KKe7x/OXlbjDWmOqUtSlEqA95ajkn50sdhhhgc/vcvMc/VT3D+f4U6swFMMp5kjlQd/AqP+fwFJLkB2nYklTivbX5Du/E7/Kov+FplGC4sdo795/Pcw/6/rFUGUMzbZKFE9ep+dA02VvKzuE9TS50BpnJGw3JpEMhhR71nJ8fhVddYSypIOgr+eP1h2lRUDDtbgEtt8u+/Mojx6/4U6Xud64GIqTktDtnT94j2QfkSfmKbVKFhittuAGVy5DZ7id8q8vLvpRAtrqWEOuZU699Ksnrv0/z51c5frOr+BQO1QFY/TSlBzJz4A74jFhJV1p8OMKLM01DWZa/1u6WgOo8VfyHzot4nvX6bBtad0h0cwH2lEAD5DP4mtNyki3tBasduvdtsfhzHy/jSa3pkxwh2MvEpzP0veCrYkHuO53+NC66Qn+HN92xWBmRUW5m3IC+cFSip6856Vh91TNTAS5bIiwtw5TIdT0SPsA+Pj4dPGmiK0I1sQSQkuAub9Bnp+WKMYqWGEtJwSo8gV4nvV/E08Wu0i8XaLHUUtRWvpnlrOENsoGSSe4dB86mXGnZmYW+sAKICUprZNTlXhqda1hJJSy2E+JO+kX3qvW1t1ZI05AQhcXROkbShhlKk8pe7NlAfkqH9o6sAJB3ACE9c1y3qO9v6nvs+5PjlXLfW92Y6Jydkj4DA+VTbVusFzrPLZio7C3rcDbZ3C5BHQq8EpypWPEpz0FQOKwFpHnUL0ofbfcZkJQ/ykCvOtqnmBbga6wGGslrbfcHaOm7X63hRZnEOOIYlOkMqOEKcV7KFHxz0B8amSNOP3F3sHUFucjAS4oe8nu5vHu9r4dah7UXldAI2X4+NS/SWspujprSGjGms4Bah3FOWz4pQ4CCg+Wcb0jhAaaSETiaormMxuzpXheoyvUAdPdaQVy/e3fv71trURiLO/BdXyvv224JOO3aOMkbcq0j3h+fx6UZWptT2xl1iWzDeadHKJL8JpbSvIr5QEnwJxv4dasi8cTtGaxtoLulrladUR8odbaltqbfAxgELQkpUN99+4HuNV49xeXakvMWu0piLVlBcmul1Sf3AEp+RzVknFYZKNhxuZU2FV7oV2tDtAUTXxBGsQEuubmxR2V7QzCim3EEE25V5ViFTLzdFJXFkzJPKn2VNKWQPmB1/OkaJL0c5bcU2T3oOM05zrvJ1A+p25Ods+fdeShKSkeAAAGPLbypN6g4yQo4LatgtO6SfA+fkaoa23XFdYytShvPeHA39a09oubYCU3SAdaZew9oNGvj7H6xhiUPvoKT+KSKXo1NF+va3B/3bwP8AFNI0RWyMOIU395vcfMH+RraiEkkJQ60v58qvwOKlpdzE2eyl7zCVf+QJhXs5hIMLEaxhR+lueUe8LdA/4a3f9JkmOP8Aq+3RIisfrF5dV+eB+VZEsbylD6I79+M0+MWJmE2lxxpAUndPMkdfHzNXKUwvpBPp7M3sJ3hITTkRQ+sOkLUkVApEIlTp+pJvrEt5yZIVsMJ6fAJGB8hUp0vwuu+oX2wpCLfHJ9p+WeXA8Qke0fw+dP8AbY0qS6kMtr5TtlPsD8atCysQ9H6flX2+uclviAEhGynVn3WkA9Vq6DwGSdgammeg8lJtLncTmCpIuTSleJJKq+8VPF8VMtZBqtRoBmSTw3xEuKEKx8H+G7Wm7KTIv2ogF3C4PAB4xEKyEAf1aFuJHsjchs5J2xTGlIP6T1Jbo53Sp5Klfsp9o/kK26y1XN1vqOZeJ5HbSFbNp91pA2Q2n7qQAB+PfUk4Q2r1m8TJyxlEVkIB++4cf+kLrLJRLWNY+wywjZbKwANyQanxpUnjEjLMrlpY9aarNyeJ+1gOUWFxnkrt3CfSlvJwqfdJs9Y+62200j/eU7+dUI4atr0iLuHtR2S0J9lNos7DK093aulUlZ+P0yR+7VRrOTS/Syc+LxOYWP1EeRoPQQ8Zb6pARugla1VsNa1Vn6odiMBo4ogo2cUURxjYDUk4f6kOktZWa8HduHKbcdT9pvOHE/NBUPnUZFbEKwafyzpbWFDSCERc/Gm0Jchy0pAU9bJHNzD6zSjyf/5mqUzgZFXpBnNan0xbJkkc6JMUwJhPettPZqV8eTs1/E1SM2I7b5b8V8crzK1NrH3gcGtN6dMB92WxhodiYbBP9yQAR5UHgYBLfVjZ/KRNeGPFq6cOZLyGUIn2iUR63bJGOzdwMBSSQeRYHRQHkQRtV02uLpjibHcmWa+Q4soDK7XNwzLB8Eo6OfFsn4DpXLQODitqHCB5dahej/TDEMAOw0dpG4/TdFbxDA2ppz4lhRbd/UKX5jXnY8aCLm1LoZ21pc9YjLYUCQC82UFXwB3/ABqDzrQiHygo9tZwlPUqNLeH101HqC4ItEbWrdibUn6JN3uDjMZZ+yFEKQk+HNgedTrUfo4atiyETb5cXHwtHOHYiVuIUD9lwgJx5pyK0odJk9JE0lZCr2/aTQbzUgRKSyi3ssTCht8NfS3mYqlcdLS+Vaglfcnv/ChWy2jHKkuq8Oif8T+VSxPD5UJa0NoDaScEn2lqpkvzMeyKDbqg2pQyEndWPHFRs7IPSbRcmkJQOJqPM0B8hEsqXIvSGZ/mPLj2ljoR7qP2R/P/AN6aZboJKEKyPrK8fIVuk3F64FTMZsoR3nvI8z3Udi2hkAq+kWfwHwrNpp4zyimXunVWnhqfzSGxog1UYNbLkbM0pyKjE1QwJC9y0D15B3KP2j8sda1dq7HcUvnUZaveczlSPIH7Xn3dKUvNmKspGDJGxx0a/wD2/h8eiNx9UFbfZAF3qMjOPA/Gm69phAStRATu05DVR9Mq17qeyComlz+eUL8ItccJWoJ5vaV4lXl8KkOhtLyL2pdxWwtEdAIYyPePQrPw6Dz+FQZSFuKKnFFazupSjmls++XS4xw1LnyXmEJCUtLdPIAOg5elOpbFWmX0uuMkoR3U1pcaqNNM6AXOZtDd+XccRsNqAJzP2H7xJ9X3W32wtxYbiJb6MlXIoKQg+ZGxPkKZ7dAccimS/nmdy6pa/DuJPh30wR0ALQpaO0SDkozjI8M0tuV5l3dSUvKShrblZaHKgD4d/wA6X/jYmnlzk2i9KIQkUSOJJ4W1JqchAolS0gNIPMnOCz5HrSw2z+rKtj9qjBBTIQW8DszkHGdx0rIcVTyudZ7FhAxzd6j4DzrbKWGmkpaABI6Ae6P+dMy2taVTT2vhluGgr+ZmHFQKITDjpXTrupLweZK3o7R7R5Z3Kz3Anz7/ACBp5v8AfYVsdUzbyidLGQpY3abPx+sfIbeZ6UzoudwmWdEFsiFax1YYGO3V3qWrqr57bYA2pP6mhhpSjhDaRlSqn5SYdl5EtyiNkrupw58k7kgfMbmpNBWI1bZdd2njYWCR9ePAeZhreS5MlBT61OOvKytZ6476dkOpyVDDbaBjyAprZc7RTslXsJ91PkPCivvrlMAAcjY91P2j4mq3LzSZNKnBcquN5pkTwrU8YklIK6J0EPUJ8yCqUQeTdDIPh3n4n+VOUdl2dzsJWUNu47QZwlQByOY+A3PhtnupLCYCVJZSMhoBOPP/ADvWu93pLbCrdEVsfZkPJ+ufsDyHf4ny66AFtysmXZs1O79S9RyBtwSKbhEYQXHNlsfsPz1hDcJSLpPSzHUTFYHI0MYKh3rx5nf4Y8KTlRtU0B1BUw4ArbqPEim9IUk8ySQpJ6g7ilUq4vS43ZPpS6pByl3GFDxz45rNFTgeC3nah2tQdP7aaClhmLDIRK9Vs0SO7+Xib2/TrOo7c56k8l48vNlvdSD3Ep6jB/Ko5MtcxSnIElCkTI5yWlj2ht+YI6H4UxsqcZWl5la21jcKQogj5ilMu53Ce4y7JmyJDrSeVpx1wqUhOc4BO4Gaeu4o3MNpCmaGlFUNlDloQcrnjoQ0RLOtrNFgp0qLg/X0hQ5MflhkOKUZLICWns+0pI6JJ8R3Hw28Ky4Szdk9rJTiYBgvJGO1A+0PteY69/jWlqQZxcD2A9nOwxnxPxpwhtCZ9ErCZfQZ6Pf/ALf+r49UG0l9GyFVSrfrSwruI0PhzW2Qgg0oR+eUNUN0ZDaiOUn2VHu8qfobr0Y8yBnblUlQBCvJQOxHxpulWbtgVNEc3fg7H4igtd0VapHZzWluMnbr7Q8we/4U+lFrkFhuZGynRWnjCqdl01SbxIP6I81+pVGd8E5Ug/DO6fhuPhWr9HB/ZopdUOqUncfEdRT5YmYeowpMZ1LjiDgpGy/JXL1I/HBp5HC9y4OgSkKHKNlo9hwfA1p8rJPT7Idl0JcHA09RUDyMP0SxUMojdpszb+FhCVo5t8bFJ7x5Hyq0dP6Bdu0dtcOOt9Q2WIzXOtOfFI7vMUz2b0eNberybppq6LQy3u45KKmAkeKnMFAHmoioBrTVeqokyRaJusXb0ykBLn6PuK3YpPgCMJXjxGR4E0unpX/0ynqnpApe1O0mngRWG80y42goQKKOp/L+kXZd5WmuGDBXeLnHkzwOZFrhFLsknwWN0tfFZz901RnEnihdeI9xaXKS3Dt0bKYluj/qmAep+8s4GVnc+QAAiClHGOgoo3NZl0g6W4h0gOy+dlH6Rl47/wAtFdkcFalXfiXlFx3edP7Rp5k8aWgwG3nV68GtPD9BQUuHszcpBeWo7crQPID8glavnVLWi1v3y7Q7dGGX5TqWUeRUcZ+A6/Kr9v8AdWtKaKu78U8iG4wtcI9DlxPZgjz7IOK+NTvQVoSzk1jLg7Mug0/uVYelR4iLCEhagDziltb6hOqtWXe7nOJspx5AP1UFXsJ+SeUfKo+TWxZz0rWetZzMulxZUTAZmpgpoh60eiHrUaYOIAGjii0KTQCBMHBoRsaKKNilkmkEMWXwquYlQLtY3Fe8n1+OD9pAw6kfFs5/8OmrihaFIlRLuhP0ctPYvEdzzYAyf2kch+IVUb0/eXrBeYdxYHM7GdS4EHooDqk+RGQfI1aupoTF3hSrewrmiz0IkwFq8cczJ8shSmz5k+FbTg6f+o+jMxhIu8wesb3kagevioQptWFeX2ilj0zVgcM7HpvXLqdO3eX+gLu8rFuu4AUytZ/qH0kjqfdcBBB2OQRiv1JKFKSoFKgcEEbg+FYk8tY604GnApSajUHWGE2wqYaLaFlCtCMweWR4g2MWpqL0e9ZaamusphM3FLaikqhvp5vmhfKofDFKbbdOIuirY5Aty75aWzgrZZeU23/d5uU/hTzw99IBD9sj2HWa3XmGUhuNekgreaSNgh4DdaB3KHtAbYUMYmN30su4xxMt0hNwhO7tyoxDzSvgpPf5Hcd4rW8Fw3DZ5Bcw99SVEXQaVHKwqON/OM+XimJSboYxNCbGygDRXEGtK8KAjdSKPudw1tdXVsTbpLCynn7N2RylY8uXrSBjR2AXJS1uuHcjoPmepq3XNLSbernfKU9+FHl/LeoxdpLrq1iNGaSUbKWQVDPjg7Z8qlXOi8u0OumVLdVoFGv7RdpbEFTaKlXvER/RhQn2AG2k9VbJQn4npSR11KDyRApT3QyDkY/YHd+0d/DFOz7L0yR2bi1vLTtv0T5ADYfIVolyYFjTyqPrlwUcJisnPL+2e74Df4VDzEu2ynadIbbGuvIceAqfCHKUlR7MMzzbdsY7V5J5eiU9Cs/56mkbcVayX3Rl1e+ANh5ClyYMq8XFLssgqG5QkYQ2kfVA8KcZMcMoUpvdY25vs/Dz/hUAJUzRLpRstp7oOfEkb9w0vrAFaUWSa1zMMSmQcNjcg5WfPw+X8fhSeUjmcSynqfaX5CnGUtq2xws4LihhCPHzPlSeCwpCC45krd9pR7wKZOSocWJYZ5q4DQcz7VMKBRA2z4QURgmOFHq4cJH3R1P47fI1oajKfkqS2OYj2QB3mpFatLXjUql/ou3vyw2N1IQezaT4qV0SB50tXp9jTZRFXKbMlz9Y+sHPmEI97HmQM+VWOV6PqmXE7Y2Wk3Uo0A4AE5qJuBmLVtSCh0AG94Y0W4obB/WKBxnu+A8q32Syqv13MQZDLKS7JcT9RAIGB5kkJHhnypReJ6VsFqE2qNFaHtSHf1i8/knPh186tzhFw8UxoNNzfQhhVwUqWt148qW46AQlSlHokALWT5ipL+Hys1iDchL2bAKlqNhspzpW9CaJ2jStyN8Q+KT6cOly6tVyaDmfsKxBJtkLaVL5UtNtoKjn2UoQOm/cP899QG93ITXUss5EZByCRguH7RHd5Du+NSnW+rU6nujsC1lQtDSyrtCnlVJI2C1DuT9lPd1O52iEuOW5TbRGFco2+J/9qqfSLFmpxwy0jZqtCf1ctyfeHeHMuJQHHxRR03c+PtzjWhpclTDA2yoISB4k9acLjF9TjIWkYAcAST5DP+Fb9NxQ9qqBGd2+mUk/tAH+YqTajsDn+rKZXJlpmShKiO4LQcH8UH8agpSX69axqBT0iTWrZpEfTJXbLGh3OZMonkV377qV+Bx8/KmNlrK1J6d9KZsnnatzSicsIU2sHu9okH8CPwo77KkNB5oZW176fFP/AC/nU2+sTShs1KGUpFNe6CvxrUnUhNISbTsVrmon3tCYs8kkJ/tBkfEVvTD52wR1T7Kh5dx/l+FbHEJnwi6wcvNHnCe8eIpREUJLIdb6H2VJ8/CifAoLuyLhQ2k01BzpxBzGdDHFZArDXHa5X1sH4p86VNRgpQbIwTug+fh8/wCPxrdOiKWgPM7PNe15kfzpSwWrnD7RvCVI3cT9n/lTZuRCHCycxccU6jmPsYErqNoQ1vw1o+mb9laN6cY6G7owXG04Kcc6O9Jp0YiiWgtuA9t0/b/5/wAab1W2Vap6n4mzo37NweytJ6pIp8mTVKnrAkqbV3gM67xx4a+UJdYlVlGh0hay+lSgJo+k6es4Jz+2Buf2hv4g0sVZEy0pPKhxlfRacKQr4Gttset+pAlltQizuiorxwc/cJ974dfI0siW6VaXltNKcjPg4PL3+HMk7H5irIxKh9AU2Q42dRnyPHgaGCqBQb2hlf0EoLCozyo7g3GcqAPljcU62m78RbRypjXW5IQjOE+tA4A7wFHIFTjTS37kptmUxGRIT9YJLQd+ByUhXlgZ7vCnx/TC7mtCY2CsHdp7YpPw2zUwx0UYd/nsbbe8JNPPMeUc5OOS7ZKT7xEb7cOIeutOx7XORfLuwhXaITJfU6jP7JVyj8KSaU9GnWmqprbLkaLaULP6ybISVfJCOZR/L41bNm0uuxwHbleJjNptrZwqXJUGmx5AncnyTknuFVzxR9IP9IW57T+kC9CtTiS1KuLg5JExPelI6ttnw95XfgezTLpDJ4bKpSufeKlgUCBsg+NK0HGKC3iWLTjxl8OSm5ushRCeNzQncL+AuINxMt2mNMSE2DT0o3yRGV/T74sBLbzo27OOgE4bT3qJJWe8JAzBU+NGJKjWyNHdmSWo7DannnVhtttAypaicAAeJJArG33A6srSKDQCNElWTLtBtSys6k5k6ncOQoBkBSLE4N2fkduF9eRswn1OMT/bOD21D9lvm+biaUcZbv2arZY21bR2/XJCR3OugciT+y2E/wB81OIFuh6St7NvdUlUGysLdmuIOzzg3eIPfzL5W0+QRVDXu7SL5dZlwlK5pEl1Tq8dMk5wPIdB5CtbxUDo/wBHJfCsnXj1jn0B9BzSYcNubQURyhAo5op2oxoqqx5ZrBhBc0QmjUU0gYUEZnFGFFFGG1cI4wI2o4NFzRgaUEEMCNjVhaNuf6VsTtvWrMq3hTzHipgnLiR+yo848lL8Kr2l9ju79jukadGIDzCwtIVulXik+IIJBHgTVq6PYuvBsQbmk5CxG9JzH1HECCKG0kpOsPWu7Th5u7tJwiSrkkAdEvgZJ+Cx7Xx5/CopjKat6axCnQ8t8xsl1a5kH3lNb9P221jHmB4KqrbrbJFluL0KUkJeaVg8pylQIyFA94IIIPgRUx0vwpuUmxPSt2Hu0KZAm5HjmPEaQky6XAUq7ybH7+MIiCmnXT2sb1pR9xy0XOTby5+sSyvCHPJaT7KvmDTccKG9aSn2iKoQKmlBbZoRqLGFlIQ6kocFRuNxFnwOPVwHKm6WO03VP1iEORlL+PZKA/Kk9z4tKmJcTFsUKFzJISVOuOcnwBwPxzVdIUWnErTjmScjIyPwPWrN0fxuVplDaXtI6ZuCkjHrBt6WJH99vG/nirlh3SHESerenFJTx7XveIt1oyKCqSYCicxWnlW3tDLbdL6p1G326UOQLe57z6wWm1Dvx9Zfyz8aeYejY9paKGGy+9j2n1jc/wAkjy/M1Irl6RVvuQJd0koOfaTciof7zZqKzeMz6gr1Oyw2SehkLU9y+ePZH4g1Z2Zvo7Kfz3H1uu7ykkjgkGw8/GIMLxmaOy4zsJ3bSaeJBJP5aHVjTLrbKtsLc9pWO5Pme4fGobe9QRGJK2o2JKWfdWP1al+Oe8Du8Tv0Ay2XvV941CT69NccbJyWkAIb/upwD86aE5SoEdQc1X8U6TNvJDOHNlCR8xoVHwyF75mvC9bLLyxbALhqYerZZ5V0cM6SlRazkKWMBX/IUsmzIUBJT2gku/YaORnzV0HyzTEpUiaodo649+2onFWVoj0fNSauis3CW2LJaXEh1uRMSQ4+j7TTYHMoeCjhPmaJIzjwQJfDZcqcVmtXaJOppSg8SoDXUwZ0Ng7TqrbojWkbdfNWT/ULSHnnVe0pIcUlmOjvUo5wkeZ3+JqxZHChnRelnL7dFmHbOfsjcpCeVcx3r2UZonmcPw9kDdShtVp2eHYeD+m1PPh6FbI2XZHZBIkST9VJJyedZ2T3gZOEgE1zVr/XFz4jXxdxn4ZZRlESC2oluK2TnkTncnvKjuo5JqzvLdwJtCVAOTRFd6UVzPFR365CgrWPSFTSye62PMw03W4L1JcWY8Zj1aOpwNx44OTlRwCo/WUe8/IYFXl6T2vWrMtnhpYVBqFaWmo1zeb6uONpSEsZ+yjlBUO9fX3KoOy3N2z3uBcmEpcchSG320q6KWhQUM+WQKnvD/Qc3XM246kvBW9bY8jnlPunebLXlaWQe8ndayPdQD3qTmhCcmFJeJUSXaBStSN3In0G6CzOGomp1h9zuMgkD+o0oT/aAacTXMQi05o59EKOlSCJs3lWQofqkHdGfl7R8iKjGUXXUvMzu0t8cm31E9PyA/GrZ17OGmtMyXVOE3K6c0dggYIb/r3PIYIbH7Svs1DtH6Yet+n5WpJTCkRw39CojrvhAHmteAPIE9KfYRIibnW0K/00dpR3JTc+eQ4qESri9hJOphs1hDf0TxLmlbWDEniU230CkFQWB8CDiulLHw2t+soNwiNvJZt92iBUOSs4QgHC2XD5A8nN4DmqCccdMMa64d6e4h2sF2WIwYu7SU4KFjZw4+44VA/dcQegqT+h/wAToVyS1w/vTqGZpcK7I+7gJeKj9JEJ8TlSm89VFSeqk0hOuKw2fcU3ZDnaTyJqPLI8RSDpAdSK6RQutdEz7Bcp0GbEXFuttdUxKjLHtApOFD4j8xTTankNFCFuhvJ+jdX7nwUe749PGvTbix6LbXGizMP21TMDiBbWQyzIePI3dWUDCWXSfddQkAJWeoACtsFPnjrfh3ddB3WfEuNtfgCM8WJMaQ2UuQ3fsLSdwD3HocjyJuCFS8/TFMPISsf6if0kZKpmUnU6GhzrRgVFhXVO5aHfw57v8Qy3nRsyAsSYjTkd4DmUx0PjzNn6wPXH4ZFRuLNdhyFOJA3PtoIwFeRHd/KrD0bq5WmHERLi29PsazhTbeC9GGd1Nc2x80K2P3TuLKvnBywa2tzdwtLwSZKeePPjN4Q4OmVI279iOoORQP4B8ceuwwlp5PaLZNj/AFNnK+ooBpYUq569I71wfy8UvHm2+5JSEOiM9/ZvHH4K6H8jTZcrRKtDvrkZKuxIPMUjKQD1B7ik1Kda8CdW6JtztykW5U2zNkBdxhAuNN56doOrfxUAPM1AmXn4issvOMn7iin+FVSen3FfyMQYKXU5KT2SDvpkfAgHTQwZttIO02bRM9IXiDdFMwpriIcnHIh91XK2vHQFR9042ydtutTe4aPffQhTqT2qcgE758QT31R+SSSakOmtf37SSezt09aIpPMYryUusk+PIoED4jBp7hfSdDCAxPt7acqjPxGR8x4xHzsk852pZQB3HLz08jE5lcPo13T2TyDEfHuvoTuPiOih88+BpouVl1po3s5T4duNuaT2aJGC+wlOcgHvR88Y7qdrbx8cQoG4acgyVd5jPOMZ88HnA+VS+2+lLAtbWI2i0hfiu6KCfmEtjNTr830fmv8AuJd9bL28Aiv9wFj5+cVvrselDREv1id20mngSajyPKIZaOOHqQSJemoM0BOFFqS6zzHxOCfwrdd/SOu8qKI9sstptCQP13Zrku/i6opH92tOuOOrurg4G9IaUti19ZDNqQ7IPxccz/CqtIKySep36VVp3pDiderbnFKHDs+14tssp6aarNshB3VCvOgAhfetQ3LUUn1i5zn5zw91TyyQkeCR0SPIAUgCSrYUKU5UBW5OEg4G1VQlbyitxVSdTcmHoCW0hKBQRqI5R13qx+Edi9WW9qZ8Y9VUWIAI96SRu4PJtJz+0tvzqEWGyydSXmNb4vKlx5WOdfutpAypavupAJPkKu7mt1ntqni2pNgszAQhtfsreyTypP33Vkk+AKu5NXnolhSJyaM9NWYY7RJyJFwPqfAaxGzsyWkhpF1qyiNcU78IFli2Nk8siVyy5eOqWx+pbPx3cP8A4dVQrc0uvV3k326Sp8tfaSZLhdcIGBk9wHcBsAO4AU353qGx3FV4tOrmV5HIbgMh+aw+aR1aAndAGgIoTQKqsmFoKRRCM0Ymi0mYUEZRk0XrQ5oBAmD0KRQDpQg4o4ghg3dWJ2oOtCDSoMFid8Or8z2i7FPcS3DmLCmHnDhMeR0SonuSsYSrw9lX1aetX6RfvMRbHZKRebclSUNKThbraSSprH2knJSO/wBpP2aq1Bwau/Q9/Gu7Slhx0jU1taCkrz7cyOgbLB6lxsAZ7ykBXVKq1fo3Oy+KyqsBxA0Cu4r9Kt3nccajIxCz23LqE01pmN4/Py0Uck93Xwoix7XhVi8SdIfrL7CaCApWZ0dCcBpZP61I+woncfVUfBQxXh3HmKz7E8NmMKmVyk0KKT5EaEcD+2YiSl5huZQHGzYwQisAOOmx76EjAz3GpbodqBemZljuCgwZBS/FlkfqXUgg58UqSdx90EbikJCTVPzCZZs0Uqw4nQeOQ4kQ7SNq0RHloqk1I9TaNuWmHAJjH0Ct0SWjzsuDxSobfI4PlUeVjHWgnZJ6RdLL6SFDQwUEwUJrY02VrCQCSTgAb5pysWlrvqVZTbLe/LA95xCcNo/aWfZHzNWFb+HzOkWUzprpfltjmLoThlk/dJ6n7x+Q76nMA6OzmNvANJ2Wx3lnuga31PAeNBeI+an2ZbsqVVW4Z/tFn8KtL6U4MxGr9qRmHqPVhRzsWl1Aei249ynh0dd+4fYR38ytkul14u3TUt1ckOPuOSHVgbn3VE+A6q+PTb5Ug3dVXCSpxrn9VaOAVk+2r/Af4Ul1FqJVvYVCjOck19OHF5x2KD7yie5RHTy+Ir0c01g+AYWZtAqgWBObh0CeBPnQk9kVMXKya3HC++ak+QHL84w48V9Zq1nekworhVaoCiEcpyH3ui3T4+A8gT9Y1X0lSVgttKykbLcHf5D+ZoVPF9kR44KI/Qq6Kc8vIVLOFfC++cWtbW/TOnYqZEx/K1uOHlYjMp3W86r6raRuT37AZJAOLT02ia2nFHvXWvQ8E/0gWrqMrXM0lJB9hDxwa4H3Pi1qJq3RHEQYzbfrMye8klmDFBwp5zG58EpG61EAdcjq/Uul7BpXTMYspVZ9IaejHl7cAuJQTlbzgHvPuq5cjxKEDZIroHRnCvTnAzhyi0w1NphNI9ful4mYaVLWlO8h8n3G0/VQThCR3lRJ88PSR47HjHqUWHTBdY0hFfKmS4ChU50DBkujuSE55En3U5J9pRxT5/EW5lxLEk3RAsN6j+o89BoKDeYXS3sAqWYrfX2tXtc6gmXdTPqkPAjwogOQwwk+wjPedyVHvUpR76mdr1xctYaNbjSJIdctTglRohQlLQdaSfZ5UgAhTfMBnoQMY3zVVzLbTDaGs9mT7OeuB3/POadtESlQb0WubCXEHbxUn2h/Aj51acAd6jEUYaT2HAEE7lqNUKHEKpThWGUyjrWisc+Y1HlFnTeIV60RoN1EWX6mby6Zr8RKEqQtx1vAThQPspaxzdOYqOc7YpNjnIStCihxCspUk4IPUYx0qbcWLou66sahLAZbjoCeRA2SpZ5vyBQPlUIg/ri2rbm2Hxpl0ke63EhJ5obqiv6l5rUeKl+FKUgZNBQztam/IaDwEd7+i96f0Z2ND0rxWf5HxyssarUCrnA9wSwn2gpPc+nf7Y+vXZHGXgBpr0gdFQ5jkpCphi/0HVFr7N53sT0BIy3KY+02rI70lJOa8RpEZaD2ydlDr/jVscCvSY4jcCpDrmjdQvxIRPPKssn+kQXx3lTCtv3k8qh41T0yrzL1GlbKhlpXkYfKWhaKLFRCjjPwi1NwB1au2antza7TJWr1C720KVFkpHUo5twR3tqwpPgRglbwe4mNcOrwkyCq56TlLzKZY3VHWRjtmweigMcyDjmAx1AI6VtvpjcOPSBsbmmOJdjY02qdgPBxxbttdX3LQ7+sjLBOyjkD7eMg8v8AH/0e7twHuzVztctd20dcT/QbsgpUMEZDT3L7JVjooeysDKcEEJuUh0kmJNKZefTtJGShZaeRyI4HMWqIaqlkKu3+0X1qHivcdMTUTrJNTLtTiTnkSh1tTahkEJUN0KT1T08u6qL4m6L0/rNl+/aSjxrPcwC7KsbHsMPDGSuMlR9hXUloEg/Ux7lR7hxxHQ0puyXEhqE7kNLXulpZPu5PRCs9/Q+RNOVxiOWa7uICFmIVFaUg4IHfj4H/ADvWzpYwLpdhm0e8nslSR2knMEjVJ3HlnlGqU5JnKKe2276DlBq17rom26yaVJtslEK596XkcrTx8FcueRX3sYPeB1qu71py6abkqYucF+EsHGXU+yfgroR8DWAY30encEdKX07SNFi6VDnoeBv4XiWafQ8Oyb7tYbOSjgYoRgdSB8am2geFV7186VxGExoCBzO3GYezjtjv9o+8fupyfKoiTknZ10NMiqjBluBsbSsohJSQM4OOmazAqyOMsWy6akWrS1hUqQxbGi7LmuDlckyncFSlDflAQlACfqg43OSa4AwCe6izUqqVeUwvNOfPXyygUrCkhQgWxlWfAUDis5A6d9CDypOOpqzOGGiiwhnUE9kKJPNbo6xspQP69Q+ykj2R9ZQz0Tu7wzDZjFZhEnLCqleQGpPAftnDaZmUSrZdcyHrD/oHRD9ht6GCwpV8uXKl5sD2mkEgoZ8lE4Uvw9kfVNRTinqpidKbslteS7bICyVvoPsypHRbg8Uj3UeWT9Y1PuImqhoOwuW1lz/4nujOXl5yuFFWN8nuddB+KUEnqsYoJxW9X7pFOsYZKpwLDz2Ud8/qV/nPjbIRB4Y05MuGdfzOQ4fmXC+sEJ3oDWGgNZSoxZ4CimhJoDsKTMGAgpoDQmgJohg4jKwVlD0oIGBowNEBowo4gsGoxFFFDmjiCQdFONnusuy3KNPgyFxZkZxLrL7RwpCwcgim0GtqDT1lewoEQmoVjpKzzonEawrvNuaZZuMZITdbYlIKG+b2e0QnvYWTjH1CeU7FJNO8QNAK066Z8FtRtTquUpJJVGWfqKPek/VV39DuN0GjdXXHRd9jXa1yOwmMEgcyQpC0kYUhaTspChkFJ2INdOWRuzcVdNv3qysNgoQEXWyOnnMXm2791sKPur6g4SohQBVtTLkr0wkEyc6oJmEDsL38Fc/3zzpE0XcDc+JaFWj3hu/bcdOUcfJSFApPxFYy65EeQ4hRQ4ghSVA9DVh8TOFEnSC1XCCFvWgq3Kt3IpJ2SvxHgvv6HB618QHdjsrw8fhWRzcjM4ZMFh9JQ4n8BB9iIt0pOMzjQfYVVJ9OcS+0awdcAb5+Un3oq3CltX7Jzt8PwzUjt9705FWFzdJh17HvLWlf5KA/OqpcbLY3GU+Nbo90lxU4ZkuIT9nmyPwNXGX6YvbIRPo2yNaJPooEeRA4Qm/JIfuFEciR7ERdkjjLIjRPVbVAVGYG6W3Hfo0nxDaABn51ESu98RbkvtZK5DbHtPOrPKxGHie4HwHU/DJqAP3OXJBDkhZB7gcfwo0q8zZcRqK7JcVEa9yODhtJ8eUbZ88Zo030xMyQlQUpA0smvCibDnc8swlKYVLSytsJv6+ZvE4v+obTp6KmLaHUzpY2KwOZpnzz9dXft7I8T0qCx47lwkOPPKUsElSlqJJWr41rgxHLhMZjNDLjqgkeXn8hvUvetiIMcpa9xsYRnqT4/wA6eSxn+mLqpycswxQBIskbkgchcmpyBtlMKJCeyKQ1wrXLutxjW23R3JdxlOJYZYZGVLWo4CEjxya9GPR74cWjgPo9xt+VHRNdaEu/XdawhsJQObk5z7rLedvtHKupSBz/AOiZw6/RjDmuJkcOTXlqh2lC/qp9154eZJLYPcA55GoZ6TXpBv66kvaO09MH+rEd4KmSWDtcn0nrnvZQc8g6E+2fq4pWMPl58tJyBoBx1MFQNm8OnpZel5N40yXdL6beehaFjuguLUCh67OJOzro+q2D7jXdspWVY5aAYaNqt+f/AKmYjJ8UMk7D4rxn9kD7VFsdrRLkqW+kqhxkds+BtzDOEoz4qUQn5k91KbqpakPy3sF0gqJxgEk4AA8BsAPAV2HyJbQqYPyg39z5WHjqIZuvBaw2PH6D6+W+GtlkXG6ttf1TYys+CU+0o/xpw06jtNV2lC8gPyUoOO7mVy/8VI7SlbUV1zOA77AA7x1JPzwPxpTbrkiyaps85xPOiJIZkKT4hLgUfyFSTVZWVbnzZW2F+o2R4AEjgYOqpKkDKlIceJDLiOJGpmVEFyNOdYyPFtXJ/wANR+7RyxK7ZAKEPBL7fkFbn8FZHyp11Hfk6o13qC8JbDSbnNky0oH1Q46pYH4GhlRxO0+rlyX4SyvH/ZK978Dg/M1wlf4nKPzIuqql+Rqf+KifCE0LU0GwvcAfznAQ0C6RQ8kAKTs4MbA/4GkL0RcV5LjKlNLScoWk4KT4Z/z/ABolqnqs80KOVR3ByuJ8R4/Edf8A3qZzrOjJUCHGXUhQUjcKSRkKH8RT2VlU4xLE/wDqo730UOfv4Q3ddMs5Q905faG60KiahStt5pEa5oTk9kAkOjvUE9CfEbeI8pvpHiNqDhvbnrHLab1PoO4gty7BNWoxXgd1dmr3mHRsQpO4IBwqq2n212G+FtLLb7RC0OIOCO8KFTPS98ausB1bzCXQrDM+JnAX4LH2T1IUNwcjpsU5WUD6zJTIqb0Op3+I1GovoYUW6QOtb8YiuvdMW+yzUTrDLeuGm5pJiOyUhMhk7FTD6RsHUZAJHsrGFJ2OAvsOvvWLY1abw6pLTRzFuASVrYOMALT1WjuONwOmcCl+q9HmIvsW3lOQpKA/FkdAsZIHMBsFJPMkjuOe4jNcutLjurbcSUuIJSpJ7jUc61PdGnuul1nYXauhpmDxGmoNwQRDhK25pJSoXi2rC7GvLq2oryTMb99plYUSPtJP1h5/iBUnhv3GI0tkckto7KZX7J/A7Vz8hxba0rQpSFJOQpJwQfEGpLE4l6nhNBtu9ylITsA6Uu4+awTVxkunwDXVzrJJ1KSL80m3P2EQUzhLxNWFim419xWLYt8SSJJMPTcb1jOe0jx2grPicJ2/CmXU/EqXZ1Fpyci4XBv2UR0Odqyz+2c4Vj7A229rwNcXbXWoL80pqfeZshhQwWS6Utn90YH5UztoKvJNRE50uJSW8Ma6uutq+SQAOZJg8vhSwrbmlA8BU+p+w5wokSX7lLdkPuLefdWXHHVnKlKJyST4k1rcxnkHQdaNzdmOVA9r+FWLw04TvajS1d7o241Zub6FpJKXJpB3CT9VsH3nPknJyU1KTkZjEn0y0unacV+Z6DedIl35huVQXXTRIhHw54ffpopu91YUbO2opbZyUqmuD6gPUIB95Q/ZG5yLhvt/Y4eWRu/XJpmRdJSSLRbHEDkcKfZ7ZaOgYbxgJ6LUnlHspXh+u0m08PNPx9QakYQ42tvktNjZPZeuBGwAA3bjIOyljcnKU5UVKTzPrPWNy1vf5V3ur/bzJBGeVIQhtIGEtoSNkISAEpSNgABWvPqleh8gqTlFBUwsdte7+lPAfvn3a+lpWKuB54UQMhDVd7tLvNxkzp0hyVMkuKeefdVzLcWo5KifEmkGc0ZZolYk+4VqJMWhIoKCANBWdaAnApkYUEAd6BR2oc0UmiGDiCmgIzQ0FEg0CKGg7qygEdGUcUSjCjiAMGB3o1B3VmaOIIYMKMjrRKMk0qk0gpjeg4NSfRGtbtoa/wAW72aYuFOYJwsAFK0nZSFpOy0KGxScgjrUVSrFbm14qckZtUusLSYbONhaSk5R3Voa9ae4+2lblmjNW7U7LKlXCwK9tDiAPbcY5s9o1jqg5UgdeZPtVz/xc9H2RZZL87T0ZxxkZW9bEgqW13ktd60/d94d3MOlY6e1JO09co0+3S3oM2M4HWZMdwocbWNwpKhuCPEV1tw89IqxcUo7Vs1u7HsupMBLV8wG4ktXd2wAwy4f7QewT1COp1T4mS6Qy6WJzvDI/Mk8P1J3jP3GZTOHT2BPmcwrtIPeb/8Azv5ZjSoNI4pS5jKXOh7/APGtamcbiuseN3o+ty578gNC13YjnMhKMtSARkFYTsc9zievU83WuX77YLjpiYYtwjKYXuU53Q4PFKhsR8PnWdYxgU3hVFPDabPdWLg/Y8D4Vi6YTjUtiyNpo7K9UnMff8qBDScA4IwaKQK3kpX/AIGtKklJ8qqahTKLIDEn4fMI/SE2UsA+rxjy/tKUE/wKqemW3r5eoltip5n5TqIzafFa1BI/MiozpSZ2CpzQOO1ZB/uqB/hVjcA4wufF3TRcH6uQuSP2m2luJ/NIraMCxJMj0cDbPeKlqPMUFD4UhVeSQPy8W/6R+tmOF+gIGk7G72T8lg29haThTUNscjjnkXFZTnzcrkuJH5UDb2jv8KnPHzUStUcXLs2F9pGt7ibax4BLPsqI+K+0V+9UYZiLkYbb99whCfiTgfmRWc4ayZpa5hdwP8n84w0eWEACJBa7ZyWaMwhJ7WTma78N0tD+6Fq/8QUz61Z9V9Shpz2iwXVD7pOEf8VW9F08XNRzmmW/oo7pjtjG3I2A2kfgkfjVZa9jBXEK7MNkragr9WQD3BsBGPxzWoYjhCmMJZlkDtvKCTvA7yj6esVPD50TE1nkCrz08K25QxxmQottJ3CRgCm+9pAur6B0bIbHyAB/PNPtraAnICvrKSPkTTFK5pd0eUTu4+d/iqoLpFL9ThbDdLrWfAIFAP8AlFoYNSTBLUP+smEnopXJ+IxUissxu3XdsSUhUdwFl4H7CwUqPyBz8qjzSTFuLfi28Onkqne8NKLxUdicg0h0dCmJF11I7TSwabwoU+kGfSF0rrCOVbXGVPR3AC6y4ppWPtJODVg8KVJ1LBk2J3HrsNBejk/XZz7afiknmHkVeFQ6Ev8ASs6WMkulpDqv2gAlR/gaWaYvR0TrKz3sAlESSkvox77R2cT80FQ+dNpVRwyYbxBq6ASlXFNaEHjSiucROINqmGVso74unnSo88vGJjqHS60NOKKAOyOAMfVPT/ez/eqF2h82HVMVTnsRpR9Wfz0wTgH5HB+VdF8S7VDgzbo1GdD0f2uydxjnbG6FfMAH51zzraKPVXnEdW1JUD88Z/Ord0jlEyo+Nl800WPC/qK+cQGBT5nEAKyNvOLUXZ1zNNXOD2RekweeXHSnrsn20j9pCSMeKUeFUzrSGhEqJNbIUiWyFcw6EjG/zBTXYfAbTovmoLfJkt8ypUFl0BQ2Uo9mopPxClfjXIeq0oYtpgg7wLnJioB6hse7/h8qiOkc1LvMvSqRbZStP9wUkeqFH/bxi0sMqQpLnMHl/mIuk0OATsM0CE5PlW4KSgfyFZEBXOJQmMbYB3OP5Ucr5sJT+NLLNZJ+pJgjQmC6r6x6IbHipXQD/Iq+uFvB0RZzCorX6Su2CoyinDbAHvKRnZIHe4rGOvs1bsF6PzmMqqwNlod5arJG/meA8aCI2am0SyaqurQD8/OMRzhlwVMh5ifqJg4OFM2pWQpXgp89Up+57x7+Udeg9ZagsHBGzNy9RR27rqOSylcDToPIAjHsOSQnBaZAA5WxhSwNuVJ5qrzV3HCz8MkLgaQej3zUQBDl7wHIkNXf2AIw84D/AFihyA7pCzhQ5yu98mXqa/MnSnpkt9ZcdfkOFbjiyclSlHcknvNaSJ7C+jrBlpDtK+ZWqjz0TuA/c1JOHTWKTAmZ80Qnup+/5U62tDjrjW9215qCVeLzMVMmyCMqICUoSBhKEJGyEJGAlKQAAABUaUaFTma1KNZRPzy5twrWYuyEBIoIKTvRc0KjQYqAUawvGZop3oSaDNJwYQHQUU9aMelFNFgwgKA9KGiqpMwaMFGFFBoetAIEwasHhQUI2o4MBB6HNEzRs0cQWkG6mszg0UGho1YLSDg0dC8VqBxQg0slVIIRCtC6UMylNnIO9N4XijhdSLMyps1BhFSAYuzhl6Q920dAbsd1ZTqPS4JAtspwpXHz1Md3BLR7+XBQe9PfVjXe0ad4nWdyTpmS3eWCkuSLRJRyzY3mprPtAf2jRUPHl6Vyih0pPWlsK6vwnmnmHnGHm1c6HWlFK0K8QRuD5ir9hfSpyVQWXkhaDmDkef5zrFcm8FYfc69vsubx9d/vxh91Pw8VCecXb1koyfoHjuPgrv8An+JqFvtOxnC28hSFjqlYwas5vi07dmgzqSMLorp+kGcNSx+0ccrv7w5vvU3TYUG/N5gSW5ycZ7BY5H0/uHr+6TTWdwvCcV/m4Wvq1n5D9P2r/aIkpZyaZAS+Nobx+fm+IHDk+qym3QMhJwoeIOxH4Zq4PR9uEe3cW9EzHlYiOXFphxR2wl0lo5/v1Vc+ylhaggqQQd0ODpSjTt6XaJKG3lqaaCw428nq0sHIUPLIH4ZqGw1a5BxclO2bXUV0CjQVO4aHzidaWlywMBcS8/rC4qkZD6pT5c5uvNzqz8809WNSY13t63MdmiWwpWfAOpzSXWkps69lXNKA2zOeE3lTukdr7S8eQUVY8gK23GC4hpwD2VdxHx61J4HKuIk5hkp7aCQRzFB6gw0mmSsGvKOreFdrh3rWHqz+Eh2Tykk9/P8A4VQWtLMiPxW19D3Co9xlj2jv7MlQOfxFSTSGu3kTYs5olDjig7sei+8f3gaiWsLg3D4v3mQ4rEW4yFulatsIfAXn5KUP7tbTMYiwl+UnVXbKgOArn5pPpGZ4PJPMT7yFG6kinDZNx41HlEXkZizWlKGOUgkjyNSTgpwym8R+IEeJHjqfjRnu3klKcgIC/ZH7yuVI+NNOobeuPJW2oHmQo5Hw61MuCOu5nCjXlr1QwFrt7DqGrlHR/WMKICvy6HuUEmmmKYUH8SUKVDZKgOJAz4VArzqYuM/8Y1JOiTH83ZOzXeIYeNPDOdw04izIE2MuOy5ILzIWgp9kr3Tg96TlJHlUbUwqct547JJJAqyeNus5PFfiDeNXvJdbt0uQ4i2MOqJUlhKiEn+OT3qKvCoXYGW56uw5glGSM/LrTSXwZLbykU2etINNKge1Sfww7woTbsqyJz/UIFabzDdpGOpWsWI6P66O6lQx19hSv+EUo1bajGQ+CN+TPzFOXC2N+luJ4eYTzx2WZDgP3A0pIP4kfjTrxEiiOuUCCShgnHmQTj8xVTYlm38JnFju9Yuh4bIv9YjZmY6vFEspPyj3MSV7UDt30naFvEqeXbmUqJO5IbCM/gmq61k83+hJIBy8VpbT4kEk/wDDUkStUa2QonT1dhponxKUjI/HNK+D2gDxY462GyKSVW2A4Z9yWBkIYaIWsH9rCGx5rFN8bmnBhqGyKqKUo8SKfeHmF4YJc1A1P7R2LaYUXhtbIsqaBFOm7A2/JJ23aYQog+ZU1j4kV5sTbm7cC4t45ddfckOHxUrGf512B6bXGJtCZOhYDiXL5LeD9+daIwwlJ5m4pI+tnC1j6vKhPXmA5EhWkvKTz5UonZCO+qNPJXOTCZeV7WykJJ0ravsB5xY3lIbtCNlpyQ4G2kKcWeiUDJqXae0GqW4lc9RCe5lpW5+Ku75fjSuBFhWZsGbIbhjqWW087yv3R/xEUrc4nP20KbsDP6MOMeuuEOSj+yrGG/3Rn71T0phWFYZR3E19YsfIPr+9ORiLcW6uyBsj1i14lhsnD21syNSSmrKwG+1j2lhAVNk+BDWfYB/tHSB4c3Sq64gcarlqmG5aLaynT+nVEc1viuFSpGOipDpwXT38uAgdyR1qu5dwdlvOPPOreecUVLccUVKWfEk7k+ZpKpWaNi3Sh6dbEuyNhsZJTYcOftuAhBqVSg7RuYMtwqO5zRFKohVRSreqIt8qzMSITAk0UmsJoO6malVg8YTmgJxQnagIpOBgM5oCKGgJopgwgKL0oT0oDRDBoyik0NAaIYMIAb0PSszig60EDBhQ0XoaNnahEBA5oRRaGjgwWDChotCCMUaApAg0PdRRvQ5owMARBgaNzVrBoc0cKpBaRsC62BdaAdqHNKhykFKY3FeaAqrVnehzRusrAUhf+m5akBDznrSBsA+OYj4K6j8a1OvRnh+rUyT135k/4/xpLmsVvToz75TsrVtDjf1zHgYEJEHfdcXGRH7RLzLZJbBPtIz1A78HwqaaYkI1DaVRlr/p0ZHKpB6rbHRQ+GwPyNQUjetsKa/bZbUmM6pl9o8yFp6g1KYNjSsKnOvKdpChsqTXNPDcRp5ZQ6QsVou4idxS5bJCoxykO5cZV98bqT+WR86Sa5WbpFhXIDLjSfVnj5ZJQT+Kh+FOELVdo1TEVFugTa5a8FMhA+iCx0Wk/UOe47ddxRHYb5eVb5iEdu8ggFsgtS0fbaV0J7+XqCPkNOfdlZ+XMvKOhTbl06FKswlQ0NbDRSSUpqReLmZENOibZuBn7H83wgt2oG7vHhx5LnLMbcSyVq37VBGEn4g8oPiN+41PuHdnE/UsK1yGg41LdEdTZ250rPKpPxwTjzxVLzYTlrlqZczzJOUq6ZHcRV36AvBvUWBeI5DVxhyGw8R9R5J5kLx4K5c/FKhUr0Pxp6amF4fOmjyRRNczQUKTxAA50JziUYQl1QI/zCPiuGo2oplviN9gxGUYzTIOexZQeVCc955RknvyT31W8+6N2qE/GjrzMdUppZH9WnYH5ncfDNS7XdzfgOO3J9KXZs2U4vJGBzHKlKx4AqTtVcW22Sr3dI8KI0uVNlOpabbG6lrUcAfMmmPTHGVyj3wbBo5s7J/pBAoBxIOenOlFHqNKJy+kXR6Otn9WtGor+6koCkotzCz07nXT8glsfvUg1CgXS4FTp5kvvcxR4pHtEfkkfOpxOZZ0bpJjTkeQ21EhNc0uZ9RRJ5nHPPmV0HXlCB1NVzdtRQ7IHJctJM15ATHtwV9I0z1T2pHuKUfaUOvugDbNOUNs4RhrMlOrCSRtLroDmKan5ABcmpAIBpUZDDFTM+ufdskkeQyHjSpHOEWprobTGL3MO0VlLKftL7z8B3/Id9THR3G6FwJ4eT7XolSZvEC/nmu2qnP1dvaB9iPEB3WsElSniMBWOQHkSuqQu91k3ucqVKWFLIwlKRhKEjolI7gP870lrHsZxY4jNBxuobTXZGt8yeJ4ZC1dTa1LANEZQtMpKpDj76nZkhxRWtxaj7aickknJJJ3rYbzK5VIZWIyD1SwOUn4q6n8abgaEKqNTPPITsNnZHC3rmfEw11rG4K/OgKqJzZoCabdZBaQYqoCaKFUBpMrrBqQOcmgNYDQHekyYGkCdqCs7qzoKLA0gCazHnWHesJ2oIGAoOlCTQGiwIgM0BoTQEUWDQBOKKaMaCiQMBQ0FZQQMD30NANqHNDAQPSsoAaGjCAgazNBmsoY6BzQg0WszihrAQfO9ZRM0IVihrAUg3ShBonNQ82aNWOpB+aszmig5rBQ1gKQbNCDRTvWCugKQKt6ACsoRXR0B0reiS6loNBxaWwrnCAo4CvHHj51qrPClULKTaBrEmiXaLfWhDvK+zc/qrgBlSD9/wAR4n8fGpHwoMmycRGbBLPZIuhTBWObKCtRBYWD0I5+XB8FHxqt+Yg07xL89GEB3mzJtzqHYrh6gBQVyE+AIyPDJ8atktjSw43MLP8ANbIIVqQNFb+Bz+U1BGzzJ6hxKxoYeuKstStZzYAUeztyjEAPctJ+k/3+YfIVZfDfR0PhrpdWrdQuog3OU2UxEvDeK0pPXl6qdcSdkjcJO+ObaCaWlW+3y5WuNSsJuCnJLjsC0qP+2ySoqK1+DLZO5+srCRnCsRvWWt7vru7ruF4lKkPEnkQPZbaBPuoT3D8z3k09RjDaJteKvjbeUSpKTkCclK5fKnxsKVB1YmXFKrav4OQ/bfDrr3iNJ1a76vGC4trbX2iWyfpHV9y3CO/wSNk+ZyahhJJJO5JyT41mMCh61VJ6efn31TEyraUrM/mQ3AQYmAFYRQmgqOrBIzurM0GawGgrHQOazNBmgJoKx1IE7VmfwoOaszXVgYyszWHeg6UFYGBzigJzWZrM0EdGGsoCaAmugYHNB0FZWZopgYCsNZmsosDBTQGhNATRYNGCsouaHNFrHQNDRc0OaGsdAihotZmhgIN30NFBoc0NY6BNZQUNDARlZWVmaGOjKysrKGOgRsaGiihBxQiAgwrOtFFDmhgINWA0XNDmhrAQY1gouaGhjoNQZoM1gOaGsBG16Q7I5O0WV8iQ2kHolI6AeA6/iaJRQazNdUmOAoKCDZrKDNZmujozesJrCaLmggYHvrMZNZWV0dAj86A0Gaw0EdGd9DQGgJ3oIGBNZmgJoM0FY6kCaygzWE5rqx0ZWUFZQVg0ZWd1BmsotY6MzQE5rCaA0WBjKKTQ5xQGikwMf//Z" alt="" class="h-full w-full object-cover"></div>
                <div>
                    <div class="text-sm font-bold text-white">پنل سیمرغ</div>
                    <div class="ltr text-[11px] text-slate-500"><?= h($adminId) ?></div>
                </div>
            </div>
            <nav class="flex flex-col gap-1">
                <?php foreach (WP_PAGES as $key => $label): $on = $key === $page; ?>
                    <a href="?p=<?= h($key) ?>" class="flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm transition <?= $on ? 'bg-cyan-500/10 text-cyan-400' : 'text-slate-400 hover:bg-white/5 hover:text-white' ?>">
                        <?= $icon($key === 'settings' ? 'settings' : $key) ?><span><?= h($label) ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>
        </aside>
    </div>

    <main class="mx-auto max-w-5xl px-4 pt-5 pb-28">

        <?php if ($flash !== ''): ?>
            <div id="flash" class="toast-in fixed top-20 left-1/2 z-50 -translate-x-1/2 whitespace-nowrap rounded-2xl border border-emerald-500/30 bg-emerald-500/15 px-5 py-3 text-sm font-medium text-emerald-300 shadow-xl backdrop-blur">
                <span class="inline-flex items-center gap-2"><?= $icon('check') ?> <?= h($flash) ?></span>
            </div>
        <?php endif; ?>
        <?php if ($welcome): ?>
            <div id="welcome" class="toast-in fixed top-20 left-1/2 z-50 -translate-x-1/2 whitespace-nowrap rounded-2xl border border-emerald-500/30 bg-emerald-500/15 px-5 py-3 text-sm font-medium text-emerald-300 shadow-xl backdrop-blur">
                <span class="inline-flex items-center gap-2"><?= $icon('check') ?> خوش‌آمدید، <span class="ltr"><?= h($adminId) ?></span></span>
            </div>
        <?php endif; ?>

        <?php if ($page === 'dashboard'): ?>
            <section class="card relative overflow-hidden rounded-3xl p-5">
                <div class="absolute inset-x-0 top-0 h-1" style="background:var(--wp-grad)"></div>
                <div class="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <div class="text-xs text-slate-400">فروش امروز</div>
                        <div class="mt-2 flex items-end gap-1.5 text-3xl font-bold text-white"><?= h(wp_short($D['today_sales'])) ?><span class="pb-1 text-xs font-normal text-slate-500">تومان</span></div>
                        <div class="mt-1.5 text-[11px] text-slate-500"><?= number_format($D['today_orders']) ?> سفارش تکمیل‌شده · <?= number_format($D['today_users']) ?> کاربر جدید</div>
                    </div>
                    <div class="text-left">
                        <div class="text-xs text-slate-400">فروش کل</div>
                        <div class="mt-2 flex items-end gap-1.5 text-xl font-bold text-white"><?= h(wp_short($D['revenue'])) ?><span class="pb-0.5 text-[11px] font-normal text-slate-500">تومان</span></div>
                    </div>
                </div>
            </section>

            <div class="mt-3 grid grid-cols-3 gap-3">
                <div class="card rounded-2xl p-4 text-center">
                    <div class="text-[11px] text-slate-400">کاربران</div>
                    <div class="mt-2 text-xl font-bold text-white"><?= number_format($D['users']) ?></div>
                </div>
                <div class="card rounded-2xl p-4 text-center">
                    <div class="text-[11px] text-slate-400">سرویس فعال</div>
                    <div class="mt-2 text-xl font-bold text-white"><?= number_format($D['services']) ?></div>
                </div>
                <a href="?p=transactions&st=waiting_admin" class="card rounded-2xl p-4 text-center transition hover:bg-white/5">
                    <div class="text-[11px] text-slate-400">نیازمند بررسی</div>
                    <div class="mt-2 text-xl font-bold <?= $D['pending'] > 0 ? 'text-rose-400' : 'text-white' ?>"><?= number_format($D['pending']) ?></div>
                </a>
            </div>

            <section class="card mt-4 overflow-hidden rounded-2xl">
                <div class="flex items-center justify-between px-5 py-4">
                    <h2 class="text-sm font-bold text-white">سفارش‌های اخیر</h2>
                    <a href="?p=orders" class="text-[11px] text-cyan-400 hover:underline">همه‌ی سفارش‌ها ←</a>
                </div>
                <div class="table-wrap">
                    <table class="tbl w-full text-xs">
                        <thead class="bg-[#0b1322] text-slate-400"><tr><th>کاربر</th><th>محصول</th><th>مبلغ</th><th>وضعیت</th></tr></thead>
                        <tbody>
                            <?php foreach ($D['recent'] as $o): ?>
                                <tr>
                                    <td class="ltr font-mono text-slate-300"><?= h((string) $o['user_id']) ?></td>
                                    <td class="text-slate-200"><?= h((string) ($o['pname'] ?? 'سرویس تست')) ?></td>
                                    <td class="ltr text-slate-300"><?= wp_money((int) $o['amount']) ?></td>
                                    <td><?= wp_badge((string) $o['status']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if ($D['recent'] === []): ?><tr><td colspan="4" class="py-10 text-center text-slate-500">هنوز سفارشی ثبت نشده است.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

        <?php elseif ($page === 'users'): ?>
            <?php if (!empty($D['detail'])): $du = $D['detail']; ?>
                <a href="?p=users" class="mb-4 inline-flex items-center gap-1 text-xs text-cyan-400 hover:text-cyan-300"><?= $icon('back') ?> بازگشت به کاربران</a>
                <div class="card grid grid-cols-2 gap-4 rounded-2xl p-5 md:grid-cols-3">
                    <div><div class="text-[11px] text-slate-500">شناسه‌ی کاربری</div><div class="ltr mt-1 font-mono text-white"><?= h((string) $du['user_id']) ?></div></div>
                    <div><div class="text-[11px] text-slate-500">نام کاربری</div><div class="ltr mt-1 text-cyan-400"><?= h((string) ($du['username'] ?: '—')) ?></div></div>
                    <div><div class="text-[11px] text-slate-500">نام</div><div class="mt-1 text-slate-200"><?= h((string) ($du['first_name'] ?: '—')) ?></div></div>
                    <div><div class="text-[11px] text-slate-500">موجودی</div><div class="ltr mt-1 text-slate-200"><?= wp_money((int) $du['balance']) ?></div></div>
                    <div><div class="text-[11px] text-slate-500">شماره‌ی تماس</div><div class="ltr mt-1 text-slate-200"><?= h((string) ($du['phone'] ?: '—')) ?></div></div>
                    <div><div class="text-[11px] text-slate-500">تاریخ عضویت</div><div class="ltr mt-1 text-slate-200"><?= h((string) ($du['joined_at'] ?: '—')) ?></div></div>
                </div>
                <section class="card mt-5 overflow-hidden rounded-2xl">
                    <h2 class="px-5 py-4 text-sm font-bold text-white">آخرین سفارش‌ها</h2>
                    <div class="table-wrap"><table class="tbl w-full text-xs">
                        <thead class="bg-[#0b1322]"><tr><th>محصول</th><th>مبلغ</th><th>تاریخ</th><th>وضعیت</th></tr></thead>
                        <tbody>
                            <?php foreach ($D['d_orders'] as $o): ?>
                                <tr><td class="text-slate-200"><?= h((string) ($o['pname'] ?? 'سرویس تست')) ?></td><td class="ltr text-slate-300"><?= number_format((int) $o['amount']) ?></td><td class="ltr text-slate-400"><?= h((string) ($o['created_at'] ?? '—')) ?></td><td><?= wp_badge((string) $o['status']) ?></td></tr>
                            <?php endforeach; ?>
                            <?php if ($D['d_orders'] === []): ?><tr><td colspan="4" class="py-8 text-center text-slate-500">هنوز سفارشی ثبت نشده است.</td></tr><?php endif; ?>
                        </tbody>
                    </table></div>
                </section>
                <section class="card mt-5 overflow-hidden rounded-2xl">
                    <h2 class="px-5 py-4 text-sm font-bold text-white">شارژ کیف پول</h2>
                    <div class="table-wrap"><table class="tbl w-full text-xs">
                        <thead class="bg-[#0b1322]"><tr><th>شماره</th><th>مبلغ</th><th>تاریخ</th><th>وضعیت</th></tr></thead>
                        <tbody>
                            <?php foreach ($D['d_charges'] as $c): ?>
                                <tr><td class="ltr font-mono text-slate-400"><?= h((string) $c['id']) ?></td><td class="ltr text-slate-300"><?= number_format((int) $c['amount']) ?></td><td class="ltr text-slate-400"><?= h((string) ($c['created_at'] ?? '—')) ?></td><td><?= wp_badge((string) $c['status']) ?></td></tr>
                            <?php endforeach; ?>
                            <?php if ($D['d_charges'] === []): ?><tr><td colspan="4" class="py-8 text-center text-slate-500">هنوز شارژی ثبت نشده است.</td></tr><?php endif; ?>
                        </tbody>
                    </table></div>
                </section>
            <?php elseif (isset($_GET['uid'])): ?>
                <div class="rounded-xl border border-red-500/20 bg-red-500/10 p-4 text-sm text-red-400">کاربری با این مشخصات پیدا نشد.</div>
            <?php else: ?>
                <div class="mb-4 flex items-end justify-between gap-3">
                    <div>
                        <h1 class="text-lg font-bold text-white">کاربران</h1>
                        <p class="mt-1 text-xs text-slate-500">همه‌ی کاربران ثبت‌شده در ربات</p>
                    </div>
                    <span class="rounded-lg border border-white/10 bg-white/[0.03] px-3 py-1.5 text-xs text-slate-300">کاربران (<?= number_format($D['total']) ?>)</span>
                </div>
                <form method="get" class="card mb-4 grid grid-cols-1 gap-3 rounded-2xl p-4 md:grid-cols-[200px_1fr]">
                    <input type="hidden" name="p" value="users">
                    <select name="f" data-autosubmit="1" class="field w-full rounded-xl px-3 py-2.5 text-sm text-slate-200">
                        <?php $f = wp_str($_GET['f'] ?? ''); ?>
                        <option value="" <?= $f === '' ? 'selected' : '' ?>>همه کاربران</option>
                        <option value="orders" <?= $f === 'orders' ? 'selected' : '' ?>>دارای سفارش</option>
                        <option value="none" <?= $f === 'none' ? 'selected' : '' ?>>بدون سفارش</option>
                    </select>
                    <div class="flex gap-2">
                        <input type="text" name="q" value="<?= h($q) ?>" placeholder="شناسه، نام کاربری یا نام…" class="field w-full rounded-xl px-3 py-2.5 text-sm placeholder-slate-600">
                        <button class="btn-primary shrink-0 rounded-xl px-5 text-sm font-medium text-white">جست‌وجو</button>
                    </div>
                </form>
                <section class="card overflow-hidden rounded-2xl">
                    <div class="table-wrap">
                        <table class="tbl w-full text-xs">
                            <thead class="bg-[#0b1322]"><tr><th class="w-12 text-center">#</th><th>شناسه</th><th>نام کاربری</th><th>تعداد سفارش</th></tr></thead>
                            <tbody>
                                <?php foreach ($D['rows'] as $i => $u): ?>
                                    <tr>
                                        <td class="text-center text-slate-500"><?= (($cur - 1) * WP_PER['users']) + $i + 1 ?></td>
                                        <td class="ltr font-mono"><a href="?p=users&uid=<?= (int) $u['user_id'] ?>" class="text-slate-200 hover:text-cyan-400"><?= h((string) $u['user_id']) ?></a></td>
                                        <td class="ltr text-cyan-400"><?= h((string) ($u['username'] ?: '—')) ?></td>
                                        <td class="ltr text-slate-300"><?= (int) $u['cnt'] ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if ($D['rows'] === []): ?><tr><td colspan="4" class="py-12 text-center text-slate-500">کاربری با این مشخصات پیدا نشد.</td></tr><?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?= wp_pager($D['total'], WP_PER['users'], $cur) ?>
                </section>
            <?php endif; ?>

        <?php elseif ($page === 'orders'): ?>
            <div class="mb-4 flex items-end justify-between gap-3">
                <div>
                    <h1 class="text-lg font-bold text-white">سفارش‌ها</h1>
                    <p class="mt-1 text-xs text-slate-500">همه‌ی سفارش‌های ثبت‌شده در ربات</p>
                </div>
                <span class="rounded-lg border border-white/10 bg-white/[0.03] px-3 py-1.5 text-xs text-slate-300">سفارش‌ها (<?= number_format($D['total']) ?>)</span>
            </div>
            <form method="get" class="card mb-4 grid grid-cols-1 gap-3 rounded-2xl p-4 md:grid-cols-[200px_1fr]">
                <input type="hidden" name="p" value="orders">
                <select name="st" data-autosubmit="1" class="field w-full rounded-xl px-3 py-2.5 text-sm text-slate-200">
                    <?php $st = wp_str($_GET['st'] ?? ''); ?>
                    <option value="" <?= $st === '' ? 'selected' : '' ?>>همه وضعیت‌ها</option>
                    <?php foreach ($D['statuses'] as $s): ?>
                        <option value="<?= h((string) $s['status']) ?>" <?= $st === (string) $s['status'] ? 'selected' : '' ?>><?= h(wp_status_label((string) $s['status'])) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="flex gap-2">
                    <input type="text" name="q" value="<?= h($q) ?>" placeholder="شناسه‌ی کاربر یا نام محصول…" class="field w-full rounded-xl px-3 py-2.5 text-sm placeholder-slate-600">
                    <button class="btn-primary shrink-0 rounded-xl px-5 text-sm font-medium text-white">جست‌وجو</button>
                </div>
            </form>
            <section class="card overflow-hidden rounded-2xl">
                <div class="table-wrap">
                    <table class="tbl w-full text-[11px]">
                        <thead class="bg-[#0b1322]"><tr><th class="w-8 text-center">#</th><th>کاربر</th><th>محصول</th><th>قیمت</th><th>تاریخ</th><th>وضعیت</th></tr></thead>
                        <tbody>
                            <?php foreach ($D['rows'] as $i => $o): ?>
                                <tr>
                                    <td class="text-center text-slate-500"><?= (($cur - 1) * WP_PER['orders']) + $i + 1 ?></td>
                                    <td class="whitespace-nowrap ltr font-mono text-slate-300"><?= h((string) $o['user_id']) ?></td>
                                    <td class="min-w-[8rem] whitespace-normal text-slate-200"><?= h((string) ($o['pname'] ?? 'سرویس تست')) ?></td>
                                    <td class="whitespace-nowrap ltr text-slate-300"><?= number_format((int) $o['amount']) ?> <span class="text-[10px] text-slate-600">تومان</span></td>
                                    <td class="whitespace-nowrap ltr text-slate-400"><?= h((string) ($o['created_at'] ?? '—')) ?></td>
                                    <td><?= wp_badge((string) $o['status']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if ($D['rows'] === []): ?><tr><td colspan="6" class="py-12 text-center text-slate-500">سفارشی با این مشخصات پیدا نشد.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <?= wp_pager($D['total'], WP_PER['orders'], $cur) ?>
            </section>

        <?php elseif ($page === 'transactions'): ?>
            <div class="mb-4">
                <h1 class="text-lg font-bold text-white">تراکنش‌ها</h1>
                <p class="mt-1 text-xs text-slate-500">شارژهای کیف پول و پرداخت‌های آنلاین</p>
            </div>
            <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
                <div class="card relative overflow-hidden rounded-2xl p-4">
                    <div class="absolute inset-x-0 top-0 h-0.5 bg-amber-500/70"></div>
                    <div class="text-xs text-slate-400">در انتظار تأیید</div>
                    <div class="mt-3 flex items-end justify-between"><span class="ltr text-2xl font-bold text-white"><?= number_format($D['waiting']) ?></span><span class="text-[11px] text-slate-500">شارژ کارت‌به‌کارت</span></div>
                </div>
                <div class="card relative overflow-hidden rounded-2xl p-4">
                    <div class="absolute inset-x-0 top-0 h-0.5 bg-cyan-500/70"></div>
                    <div class="text-xs text-slate-400">تعداد کل</div>
                    <div class="mt-3 flex items-end justify-between"><span class="ltr text-2xl font-bold text-white"><?= number_format($D['all']) ?></span><span class="text-[11px] text-slate-500">تراکنش ثبت‌شده</span></div>
                </div>
                <div class="card relative overflow-hidden rounded-2xl p-4">
                    <div class="absolute inset-x-0 top-0 h-0.5 bg-emerald-500/70"></div>
                    <div class="text-xs text-slate-400">مجموع پرداخت‌های موفق</div>
                    <div class="mt-3 flex items-end justify-between"><span class="ltr text-xl font-bold text-white"><?= number_format($D['sum']) ?> <span class="text-[10px] font-normal text-slate-500">تومان</span></span><span class="text-[11px] text-slate-500">از ابتدا</span></div>
                </div>
            </div>
            <form method="get" class="card mt-4 grid grid-cols-1 gap-3 rounded-2xl p-4 md:grid-cols-[200px_1fr]">
                <input type="hidden" name="p" value="transactions">
                <select name="st" data-autosubmit="1" class="field w-full rounded-xl px-3 py-2.5 text-sm text-slate-200">
                    <?php $st = wp_str($_GET['st'] ?? ''); ?>
                    <option value="" <?= $st === '' ? 'selected' : '' ?>>همه وضعیت‌ها</option>
                    <?php foreach ($D['statuses'] as $s): ?>
                        <option value="<?= h((string) $s['status']) ?>" <?= $st === (string) $s['status'] ? 'selected' : '' ?>><?= h(wp_status_label((string) $s['status'])) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="flex gap-2">
                    <input type="text" name="q" value="<?= h($q) ?>" placeholder="شناسه‌ی کاربر یا شماره‌ی تراکنش…" class="field w-full rounded-xl px-3 py-2.5 text-sm placeholder-slate-600">
                    <button class="btn-primary shrink-0 rounded-xl px-5 text-sm font-medium text-white">جست‌وجو</button>
                </div>
            </form>
            <section class="card mt-4 overflow-hidden rounded-2xl">
                <div class="table-wrap">
                    <table class="tbl w-full text-xs">
                        <thead class="bg-[#0b1322]"><tr><th>شماره تراکنش</th><th>کاربر</th><th>مبلغ</th><th>تاریخ</th><th>وضعیت</th></tr></thead>
                        <tbody>
                            <?php foreach ($D['rows'] as $t): ?>
                                <tr>
                                    <td class="ltr font-mono text-slate-400"><?= h((string) $t['id']) ?></td>
                                    <td class="ltr font-mono text-slate-300"><?= h((string) $t['user_id']) ?></td>
                                    <td class="ltr text-slate-200"><?= number_format((int) $t['amount']) ?> <span class="text-[10px] text-slate-600">تومان</span></td>
                                    <td class="ltr text-slate-400"><?= h((string) ($t['created_at'] ?? '—')) ?></td>
                                    <td><?= wp_badge((string) $t['status']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if ($D['rows'] === []): ?><tr><td colspan="5" class="py-12 text-center text-slate-500">تراکنشی با این مشخصات پیدا نشد.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <?= wp_pager($D['total'], WP_PER['transactions'], $cur) ?>
            </section>

        <?php elseif ($page === 'products'): ?>
            <?php $editing = $D['edit'] ?? null; $showForm = $editing !== null || isset($_GET['new']); ?>
            <?php
            // پیام دقیق اعتبارسنجی قالب از نشست می‌آید و فقط یک بار نشان داده می‌شود.
            $productErrMsg = $productErr[$errKey] ?? '';
            if ($errKey === 'username_template' && is_string($_SESSION['wp_product_error_msg'] ?? null)
                && $_SESSION['wp_product_error_msg'] !== '') {
                $productErrMsg = $_SESSION['wp_product_error_msg'];
            }
            unset($_SESSION['wp_product_error_msg']);
            ?>
            <?php if ($productErrMsg !== ''): ?><div class="mx-auto mb-4 max-w-md rounded-xl border border-red-500/20 bg-red-500/10 p-3 text-xs text-red-400"><?= h($productErrMsg) ?></div><?php endif; ?>
            

            <?php if ($showForm): ?>
                <div class="mx-auto max-w-md">
                    <div class="mb-4 flex items-center justify-between">
                        <a href="?p=products" aria-label="بستن" class="flex h-9 w-9 items-center justify-center rounded-xl border border-white/10 text-slate-400 hover:text-white"><?= $icon('close') ?></a>
                        <h1 class="text-base font-bold text-white"><?= $editing ? 'ویرایش محصول' : 'افزودن محصول' ?></h1>
                        <span class="w-9"></span>
                    </div>
                    <form method="post" action="?a=product_save" class="card space-y-4 rounded-2xl p-5">
                        <input type="hidden" name="csrf" value="<?= h(wp_csrf()) ?>">
                        <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
                        <div>
                            <label class="mb-1.5 block text-xs text-slate-400">نام محصول <span class="text-red-400">*</span></label>
                            <input type="text" name="name" required maxlength="120" value="<?= h((string) ($editing['name'] ?? '')) ?>" placeholder="مثلاً ۵۰ گیگابایت، یک‌ماهه" class="field h-11 w-full rounded-xl px-3 text-sm placeholder-slate-600">
                        </div>
                        <div>
                            <label class="mb-1.5 block text-xs text-slate-400">قیمت (تومان)</label>
                            <input type="text" inputmode="numeric" name="price" value="<?= ($editing && (int) $editing['price'] > 0) ? h((string) $editing['price']) : '' ?>" placeholder="0" class="field h-11 w-full rounded-xl px-3 text-sm placeholder-slate-600">
                        </div>
                        <?php
                        $editGb = $editing ? (int) (!empty($editing['pg_enabled']) ? $editing['pg_data_gb'] : $editing['nx_data_gb']) : 0;
                        $editDays = $editing ? (int) (!empty($editing['pg_enabled']) ? $editing['pg_days'] : $editing['nx_days']) : 0;
                        $editUsers = $editing ? (int) (!empty($editing['pg_enabled']) ? $editing['pg_max_users']
                            : (!empty($editing['nx_enabled']) ? $editing['nx_max_users'] : ($editing['panel_limit'] ?? 0))) : 0;
                        $curNx = $editing !== null && !empty($editing['nx_enabled']) ? (int) $editing['nx_panel_id'] : 0;
                        $curPg = $editing !== null && !empty($editing['pg_enabled']) ? (int) ($editing['pg_panel_id'] ?? 0) : 0;
                        // مقادیر برگشتی از ذخیره‌ی ناموفق، فقط برای همین فرم و همین محصول.
                        $unameOld = $_SESSION['wp_product_username_old'] ?? null;
                        unset($_SESSION['wp_product_username_old']);
                        if (!is_array($unameOld) || $errKey === ''
                            || (int) ($unameOld['id'] ?? -1) !== (int) ($editing['id'] ?? 0)) {
                            $unameOld = null;
                        }
                        $editUnameMode = (string) ($unameOld['mode'] ?? ($editing['username_mode'] ?? 'random'));
                        if (!in_array($editUnameMode, ['random', 'customer', 'choice'], true)) {
                            $editUnameMode = 'random';
                        }
                        $editUnameTpl = (string) ($unameOld['template'] ?? ($editing['username_template'] ?? ''));
                        $editManualApprove = (int) ($unameOld['manual'] ?? ($editing['manual_approve'] ?? 0)) === 1;
                        ?>
                        <div class="grid grid-cols-3 gap-3">
                            <div>
                                <label class="mb-1.5 block text-xs text-slate-400">حجم (گیگابایت)</label>
                                <input type="text" inputmode="numeric" name="volume" value="<?= $editGb > 0 ? h((string) $editGb) : '' ?>" placeholder="0" class="field h-11 w-full rounded-xl px-3 text-sm placeholder-slate-600">
                            </div>
                            <div>
                                <label class="mb-1.5 block text-xs text-slate-400">مدت (روز)</label>
                                <input type="text" inputmode="numeric" name="days" value="<?= $editDays > 0 ? h((string) $editDays) : '' ?>" placeholder="0" class="field h-11 w-full rounded-xl px-3 text-sm placeholder-slate-600">
                            </div>
                            <div>
                                <label class="mb-1.5 block text-xs text-slate-400">سقف کاربر</label>
                                <input type="text" inputmode="numeric" name="max_users" value="<?= $editUsers > 0 ? h((string) $editUsers) : '' ?>" placeholder="0" class="field h-11 w-full rounded-xl px-3 text-sm placeholder-slate-600">
                            </div>
                        </div>
                        <div>
                            <label class="mb-1.5 block text-xs text-slate-400">دسته‌بندی <span class="text-red-400">*</span></label>
                            <select name="plan" required class="field h-11 w-full rounded-xl px-3 text-sm">
                                <option value="" disabled <?= $editing ? '' : 'selected' ?>>انتخاب کنید</option>
                                <?php foreach ($D['plans'] as $pl): ?>
                                    <option value="<?= (int) $pl['months'] ?>" <?= (int) ($editing['plan'] ?? 0) === (int) $pl['months'] ? 'selected' : '' ?>><?= h(plan_title((int) $pl['months'])) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($D['plans'] === []): ?><p class="mt-1.5 text-[11px] text-amber-400">اول در «دسته‌بندی‌ها» یک دسته‌بندی فعال بسازید.</p><?php endif; ?>
                        </div>
                        <div>
                            <label class="mb-1.5 block text-xs text-slate-400">روش تحویل محصول</label>
                            <select name="panel" class="field h-11 w-full rounded-xl px-3 text-sm">
                                <option value="0" <?= ($curNx === 0 && !$curPg) ? 'selected' : '' ?>>تحویل دستی توسط مدیر</option>
                                <?php foreach ($D['panels'] as $pn): $isCur = $curNx === (int) $pn['id']; ?>
                                    <?php /* پنل فعلی حتی اگر غیرفعال شده باشد قابل انتخاب می‌ماند تا ویرایش، تحویل را عوض نکند. */ ?>
                                    <option value="nx:<?= (int) $pn['id'] ?>" <?= (empty($pn['enabled']) && !$isCur) ? 'disabled' : '' ?> <?= $isCur ? 'selected' : '' ?>>نکسورا / NX — <?= h((string) $pn['name']) ?><?= empty($pn['enabled']) ? ' (غیرفعال)' : '' ?></option>
                                <?php endforeach; ?>
                                <?php foreach ($D['pg_panels'] as $pn): $isCur = $curPg === (int) $pn['id']; ?>
                                    <option value="pg:<?= (int) $pn['id'] ?>" <?= (empty($pn['enabled']) && !$isCur) ? 'disabled' : '' ?> <?= $isCur ? 'selected' : '' ?>>پاسارگارد — <?= h((string) $pn['name']) ?><?= empty($pn['enabled']) ? ' (غیرفعال)' : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="mt-1.5 text-[11px] leading-5 text-slate-500">پنل‌های نکسورا / NX و پاسارگارد و غیره که در ربات افزوده و وصل کرده‌اید اینجا با نامشان می‌آیند؛ محصول از همان پنل ساخته و تحویل داده می‌شود.</p>
                        </div>
                        <div>
                            <label class="mb-1.5 block text-xs text-slate-400">شیوه‌ی نام کاربری نماینده</label>
                            <select name="username_mode" class="field h-11 w-full rounded-xl px-3 text-sm">
                                <option value="random" <?= $editUnameMode === 'random' ? 'selected' : '' ?>>فقط تصادفی</option>
                                <option value="customer" <?= $editUnameMode === 'customer' ? 'selected' : '' ?>>فقط دلخواه مشتری</option>
                                <option value="choice" <?= $editUnameMode === 'choice' ? 'selected' : '' ?>>انتخاب مشتری (تصادفی یا دلخواه)</option>
                            </select>
                            <p class="mt-1.5 text-[11px] leading-5 text-slate-500">نام کاربری نمایندگی روی پنل نکسورا / NX یا پاسارگارد با این شیوه ساخته می‌شود؛ برای تحویل دستی توسط مدیر ذخیره می‌شود ولی اثری ندارد.</p>
                        </div>
                        <div>
                            <label class="mb-1.5 block text-xs text-slate-400">قالب نام کاربری تصادفی</label>
                            <input type="text" name="username_template" maxlength="80" autocomplete="off" spellcheck="false" value="<?= h($editUnameTpl) ?>" placeholder="خالی = قالب پیش‌فرض پنل" class="field ltr-field h-11 w-full rounded-xl px-3 text-sm placeholder-slate-600">
                            <p class="mt-1.5 text-[11px] leading-5 text-slate-500">خالی بگذارید تا قالب پیش‌فرض پنل استفاده شود. جای‌نگهدارها: <span class="ltr">{random}</span> کد تصادفی، <span class="ltr">{order}</span> شناسه‌ی سفارش، <span class="ltr">{user}</span> شناسه‌ی مشتری و <span class="ltr">{product}</span> نام محصول. قالب باید دست‌کم یکی از <span class="ltr">{random}</span> یا <span class="ltr">{order}</span> را داشته باشد؛ نمونه: <span class="ltr">nx_{order}_{random}</span></p>
                        </div>
                        <div>
                            <label class="wp-check">
                                <input type="checkbox" name="manual_approve" value="1" <?= $editManualApprove ? 'checked' : '' ?> class="h-4 w-4 rounded border-slate-600 bg-transparent accent-cyan-500">
                                <span>
                                    <span class="block text-xs text-slate-300">تأیید دستی مدیر پیش از تحویل</span>
                                    <span class="mt-1 block text-[11px] leading-5 text-slate-500">پس از پرداخت قطعی، ساخت نمایندگی روی پنل تا تأیید مدیر انجام نمی‌شود و سفارش در صف بررسی می‌ماند.</span>
                                </span>
                            </label>
                        </div>
                        <div>
                            <label class="mb-1.5 block text-xs text-slate-400">توضیحات</label>
                            <textarea name="description" rows="3" maxlength="500" placeholder="توضیح کوتاه محصول (اختیاری)" class="field w-full rounded-xl px-3 py-2.5 text-sm placeholder-slate-600"><?= h((string) ($editing['description'] ?? '')) ?></textarea>
                        </div>
                        <div class="space-y-2 pt-2">
                            <button type="submit" class="btn-primary flex h-11 w-full items-center justify-center gap-2 rounded-xl text-sm font-semibold text-white"><?= $icon('plus') ?> <?= $editing ? 'ذخیره‌ی تغییرات' : 'افزودن محصول' ?></button>
                            <a href="?p=products" class="flex h-11 w-full items-center justify-center rounded-xl border border-white/10 text-sm text-slate-300 hover:bg-white/5">انصراف</a>
                        </div>
                    </form>
                </div>
            <?php else: ?>
                <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <a href="?p=products&new=1" class="btn-primary inline-flex items-center gap-1.5 rounded-xl px-5 py-2.5 text-sm font-medium text-white"><?= $icon('plus') ?> افزودن محصول</a>
                    <span class="text-xs text-slate-400"><?= number_format($D['total']) ?> محصول ثبت‌شده</span>
                </div>
                <section class="card overflow-hidden rounded-2xl">
                    <div class="flex items-center justify-between gap-3 px-5 pt-5 pb-3">
                        <h2 class="text-sm font-bold text-white">فهرست محصولات <span class="text-xs font-normal text-slate-500">(<?= number_format($D['total']) ?>)</span></h2>
                    </div>
                    <form method="get" class="px-5 pb-4">
                        <input type="hidden" name="p" value="products">
                        <div class="relative">
                            <input type="text" name="q" value="<?= h($q) ?>" placeholder="جست‌وجو…" class="field w-full rounded-xl py-2.5 pr-10 pl-4 text-sm placeholder-slate-600">
                            <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-slate-500"><?= $icon('search') ?></span>
                        </div>
                    </form>
                    <div class="table-wrap border-t border-white/5">
                        <table class="tbl w-full text-[11px]">
                            <thead class="bg-[#0b1322] text-[11px]">
                                <tr><th class="w-8 text-center">#</th><th>نام محصول</th><th>قیمت</th><th>حجم</th><th>مدت</th><th>دسته‌بندی</th><th>پنل</th><th>شناسه</th><th class="text-center">عملیات</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($D['rows'] as $i => $p): ?>
                                    <tr>
                                        <td class="text-center text-slate-500"><?= (($cur - 1) * WP_PER['products']) + $i + 1 ?></td>
                                        <td class="min-w-[9rem] whitespace-normal font-medium text-slate-100"><?= h((string) $p['name']) ?></td>
                                        <td class="whitespace-nowrap ltr text-slate-300"><?= (int) $p['price'] > 0 ? number_format((int) $p['price']) . ' تومان' : '—' ?></td>
                                        <td class="whitespace-nowrap ltr text-slate-300"><?= (int) (!empty($p['pg_enabled']) ? $p['pg_data_gb'] : $p['nx_data_gb']) > 0 ? (int) (!empty($p['pg_enabled']) ? $p['pg_data_gb'] : $p['nx_data_gb']) . ' گیگابایت' : '—' ?></td>
                                        <td class="whitespace-nowrap ltr text-slate-300"><?= (int) (!empty($p['pg_enabled']) ? $p['pg_days'] : $p['nx_days']) > 0 ? (int) (!empty($p['pg_enabled']) ? $p['pg_days'] : $p['nx_days']) . ' روز' : '—' ?></td>
                                        <td class="whitespace-nowrap"><span class="inline-flex items-center gap-1.5 rounded-full bg-cyan-500/10 px-2.5 py-0.5 text-[11px] text-cyan-300 ring-1 ring-cyan-500/20"><span class="h-1.5 w-1.5 rounded-full bg-cyan-400"></span><?= h(plan_title((int) $p['plan'])) ?></span></td>
                                        <td class="whitespace-nowrap text-slate-300"><?= !empty($p['pg_enabled']) ? 'پاسارگارد' : h((string) ($p['panel'] ?? '—')) ?></td>
                                        <td class="whitespace-nowrap ltr font-mono text-slate-400"><?= (int) $p['id'] ?></td>
                                        <td class="whitespace-nowrap">
                                            <div class="flex items-center justify-center gap-1.5">
                                                <a href="?p=products&edit=<?= (int) $p['id'] ?>" aria-label="ویرایش" class="flex h-7 w-7 items-center justify-center rounded-md bg-white/5 text-slate-300 hover:bg-white/10 hover:text-white"><?= $icon('edit') ?></a>
                                                <form method="post" action="?a=product_delete" data-confirm="این محصول حذف شود؟ این کار برگشت‌پذیر نیست.">
                                                    <input type="hidden" name="csrf" value="<?= h(wp_csrf()) ?>">
                                                    <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                                                    <button type="submit" aria-label="حذف" class="flex h-7 w-7 items-center justify-center rounded-md bg-red-500/10 text-red-400 hover:bg-red-500/20"><svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg></button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if ($D['rows'] === []): ?>
                                    <tr><td colspan="9" class="py-12 text-center text-slate-500">محصولی پیدا نشد.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?= wp_pager($D['total'], WP_PER['products'], $cur) ?>
                </section>
            <?php endif; ?>

        <?php elseif ($page === 'categories'): ?>
            <?php $catEdit = $D['edit'] ?? null; $showCat = $catEdit !== null || isset($_GET['new']); ?>
            <?php if (isset($catErr[$errKey])): ?><div class="mb-4 rounded-xl border border-red-500/20 bg-red-500/10 p-3 text-xs text-red-400"><?= h($catErr[$errKey]) ?></div><?php endif; ?>
            

            <?php if ($showCat): ?>
                <div class="mx-auto max-w-md">
                    <a href="?p=categories" class="mb-4 inline-flex items-center gap-1 text-xs text-cyan-400 hover:text-cyan-300"><?= $icon('back') ?> بازگشت به دسته‌بندی‌ها</a>
                    <form method="post" action="?a=plan_save" class="card rounded-2xl p-6">
                        <input type="hidden" name="csrf" value="<?= h(wp_csrf()) ?>">
                        <h1 class="text-base font-bold text-white"><?= $catEdit ? 'ویرایش دسته‌بندی' : 'افزودن دسته‌بندی' ?></h1>
                        <p class="mb-5 mt-1 text-xs text-slate-500"><?= 'عنوانی که مشتری در فروشگاه می‌بیند.' ?></p>
                        <?php if ($catEdit): ?>
                            <input type="hidden" name="orig" value="<?= (int) $catEdit['months'] ?>">
                        <?php endif; ?>
                        <label class="mb-1.5 block text-xs text-slate-400">مدت دسته‌بندی (ماه) <span class="text-red-400">*</span></label>
                        <input type="text" inputmode="numeric" name="months" required <?= $catEdit ? 'disabled' : '' ?> value="<?= $catEdit ? (int) $catEdit['months'] : '' ?>" placeholder="مثلاً ۳" class="field mb-4 w-full rounded-xl px-3 py-2.5 text-sm placeholder-slate-600">
                        <?php if ($catEdit): ?><p class="mb-4 text-[11px] text-slate-500">مدت دسته‌بندی پس از ساخت تغییر نمی‌کند؛ برای مدت تازه، دسته‌بندی جدید بسازید.</p><?php endif; ?>
                        <label class="mb-1.5 block text-xs text-slate-400">عنوان دسته‌بندی <span class="text-red-400">*</span></label>
                        <input type="text" name="label" required minlength="2" maxlength="60" value="<?= h((string) ($catEdit['label'] ?? '')) ?>" placeholder="مثلاً شش‌ماهه" class="field w-full rounded-xl px-3 py-2.5 text-sm placeholder-slate-600">
                        <div class="mt-6 flex items-center justify-end gap-2 border-t border-white/5 pt-4">
                            <a href="?p=categories" class="rounded-xl border border-white/10 px-5 py-2.5 text-sm text-slate-300 hover:bg-white/5">انصراف</a>
                            <button type="submit" class="btn-primary rounded-xl px-5 py-2.5 text-sm font-medium text-white"><?= $catEdit ? 'ذخیره‌ی تغییرات' : 'افزودن دسته‌بندی' ?></button>
                        </div>
                    </form>
                </div>
            <?php else: ?>
                <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 class="text-lg font-bold text-white">دسته‌بندی‌ها</h1>
                        <p class="mt-1 text-xs text-slate-500">مدت‌های خرید و عنوان نمایشی آن‌ها در فروشگاه</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="rounded-lg border border-white/10 bg-white/[0.03] px-3 py-1.5 text-xs text-slate-300"><?= count($D['rows']) ?> دسته‌بندی</span>
                        <a href="?p=categories&new=1" class="btn-primary inline-flex items-center gap-1.5 rounded-xl px-4 py-2 text-xs font-medium text-white"><?= $icon('plus') ?> افزودن دسته‌بندی</a>
                    </div>
                </div>
                <section class="card overflow-hidden rounded-2xl">
                    <div class="table-wrap">
                        <table class="tbl w-full text-xs">
                            <thead class="bg-[#0b1322]"><tr><th class="w-12 text-center">#</th><th>عنوان</th><th>تعداد محصول</th><th>وضعیت</th><th class="text-center">عملیات</th></tr></thead>
                            <tbody>
                                <?php foreach ($D['rows'] as $i => $c): $m = (int) $c['months']; $on = (int) $c['active'] === 1; ?>
                                    <tr>
                                        <td class="text-center text-slate-500"><?= $i + 1 ?></td>
                                        <td class="font-medium text-slate-200"><?= h(plan_title($m)) ?></td>
                                        <td class="ltr text-slate-300"><?= (int) ($D['counts'][$m] ?? 0) ?></td>
                                        <td><?= $on ? wp_badge('active') : wp_badge('inactive') ?></td>
                                        <td class="text-center">
                                            <div class="flex items-center justify-center gap-2">
                                                <a href="?p=categories&edit=<?= $m ?>" class="rounded-lg bg-white/5 px-3 py-1.5 text-[11px] text-slate-300 hover:bg-white/10 hover:text-white">ویرایش</a>
                                                <form method="post" action="?a=plan_toggle">
                                                    <input type="hidden" name="csrf" value="<?= h(wp_csrf()) ?>">
                                                    <input type="hidden" name="months" value="<?= $m ?>">
                                                    <button type="submit" class="rounded-lg px-3 py-1.5 text-[11px] <?= $on ? 'bg-amber-500/10 text-amber-400 hover:bg-amber-500/20' : 'bg-emerald-500/10 text-emerald-400 hover:bg-emerald-500/20' ?>"><?= $on ? 'غیرفعال‌کردن' : 'فعال‌کردن' ?></button>
                                                </form>
                                                <form method="post" action="?a=plan_delete" data-confirm="این دسته‌بندی حذف شود؟ این کار برگشت‌پذیر نیست.">
                                                    <input type="hidden" name="csrf" value="<?= h(wp_csrf()) ?>">
                                                    <input type="hidden" name="months" value="<?= $m ?>">
                                                    <button type="submit" class="rounded-lg bg-red-500/10 px-3 py-1.5 text-[11px] text-red-400 hover:bg-red-500/20">حذف</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if ($D['rows'] === []): ?><tr><td colspan="5" class="py-12 text-center text-slate-500">هنوز دسته‌بندی‌ای ثبت نشده است.</td></tr><?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>

        <?php elseif ($page === 'resellers'): ?>
            <?php if ($resellerErr !== ''): ?><div class="mb-4 rounded-xl border border-red-500/20 bg-red-500/10 p-3 text-xs leading-6 text-red-400"><?= h($resellerErr) ?></div><?php endif; ?>
            <?php if (empty($D['available'])): ?>
                <div class="wp-warn rounded-xl p-4 text-sm leading-7">بخش مدیریت نماینده‌ها هنوز در دسترس نیست؛ کمی بعد دوباره تلاش کنید.</div>
            <?php elseif (!empty($D['detail'])): $r = $D['detail']; ?>
                <?php
                $rKind = in_array((string) ($r['kind'] ?? ''), ['nx', 'pg'], true) ? (string) $r['kind'] : wp_str($_GET['rkind'] ?? 'nx');
                $rId = (int) ($r['id'] ?? 0) > 0 ? (int) $r['id'] : (int) wp_digits($_GET['rid'] ?? '');
                $rSuspended = !empty($r['suspended']) || (string) ($r['status'] ?? '') === 'suspended';
                $rLimit = max(0, (int) ($r['data_limit'] ?? 0));
                $rUsed = max(0, (int) ($r['used_traffic'] ?? 0));
                $rPercent = $rLimit > 0 ? min(100, (int) round($rUsed * 100 / $rLimit)) : 0;
                $rPanelUrl = trim((string) ($r['panel_url'] ?? ''));
                $rHidden = static function (string $op) use ($rKind, $rId): string {
                    return '<input type="hidden" name="csrf" value="' . h(wp_csrf()) . '">'
                        . '<input type="hidden" name="kind" value="' . h($rKind) . '">'
                        . '<input type="hidden" name="id" value="' . $rId . '">'
                        . '<input type="hidden" name="op" value="' . h($op) . '">';
                };
                $rFields = [
                    ['نوع نمایندگی', wp_reseller_kind_label($rKind), false],
                    ['پنل', (string) ($r['panel_name'] ?? '') ?: '—', false],
                    ['مشتری', (string) ($r['customer_name'] ?? '') ?: '—', false],
                    ['شناسه‌ی مشتری', (string) ($r['user_id'] ?? '') ?: '—', true],
                    ['شماره‌ی سفارش', (string) ($r['order_id'] ?? '') ?: '—', true],
                    ['محصول', (string) ($r['product_name'] ?? '') ?: '—', false],
                    ['سقف کاربر', (int) ($r['max_users'] ?? 0) > 0 ? number_format((int) $r['max_users']) . ' کاربر' : '—', false],
                    ['مدت اشتراک', (int) ($r['days'] ?? 0) > 0 ? number_format((int) $r['days']) . ' روز' : '—', false],
                    ['تاریخ انقضا', (string) ($r['expires_at'] ?? '') ?: '—', true],
                    ['تاریخ ساخت', (string) ($r['created_at'] ?? '') ?: '—', true],
                    ['تاریخ تحویل', (string) ($r['delivered_at'] ?? '') ?: '—', true],
                    ['آخرین همگام‌سازی', (string) ($r['synced_at'] ?? '') ?: '—', true],
                ];
                ?>
                <a href="?p=resellers" class="mb-4 inline-flex items-center gap-1 text-xs text-cyan-400 hover:text-cyan-300"><?= $icon('back') ?> بازگشت به نماینده‌ها</a>
                <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 class="ltr text-lg font-bold text-white"><?= h((string) ($r['username'] ?? '—')) ?></h1>
                        <p class="mt-1 text-xs text-slate-500"><?= h(wp_reseller_kind_label($rKind)) ?><?= !empty($r['panel_name']) ? ' · ' . h((string) $r['panel_name']) : '' ?></p>
                    </div>
                    <?= wp_reseller_badge($r) ?>
                </div>

                <div class="card grid grid-cols-2 gap-4 rounded-2xl p-5 md:grid-cols-3">
                    <?php foreach ($rFields as [$rLabel, $rValue, $rLtr]): ?>
                        <div><div class="text-[11px] text-slate-500"><?= h($rLabel) ?></div><div class="<?= $rLtr ? 'ltr ' : '' ?>mt-1 text-sm text-slate-200"><?= h($rValue) ?></div></div>
                    <?php endforeach; ?>
                    <?php if ($rPanelUrl !== ''): ?>
                        <div><div class="text-[11px] text-slate-500">نشانی پنل نماینده</div>
                            <div class="ltr wp-break mt-1 text-sm"><?php if (preg_match('#^https?://#i', $rPanelUrl) === 1): ?><a href="<?= h($rPanelUrl) ?>" target="_blank" rel="noopener noreferrer" class="text-cyan-400 hover:underline"><?= h($rPanelUrl) ?></a><?php else: ?><span class="text-slate-200"><?= h($rPanelUrl) ?></span><?php endif; ?></div>
                        </div>
                    <?php endif; ?>
                </div>

                <section class="card mt-4 rounded-2xl p-5">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <h2 class="text-sm font-bold text-white">سهمیه و مصرف</h2>
                        <span class="ltr text-xs text-slate-300"><?= h(wp_gb($rUsed)) ?> از <?= $rLimit > 0 ? h(wp_gb($rLimit)) : '—' ?> گیگابایت<?= $rLimit > 0 ? ' (' . $rPercent . '٪)' : '' ?></span>
                    </div>
                    <?php if ($rLimit > 0): ?>
                        <div class="mt-3 h-1.5 overflow-hidden rounded-full bg-white/5"><div class="h-full rounded-full bg-cyan-400" style="width:<?= $rPercent ?>%"></div></div>
                    <?php else: ?>
                        <p class="mt-2 text-[11px] leading-5 text-slate-500">برای این نماینده سقف حجمی ثبت نشده است؛ با «همگام‌سازی با پنل» آخرین مقدار از پنل خوانده می‌شود.</p>
                    <?php endif; ?>
                    <?php if (!empty($r['last_error'])): ?>
                        <div class="mt-4 rounded-xl border border-red-500/20 bg-red-500/10 p-3 text-xs leading-6 text-red-400"><span class="font-medium">آخرین خطا:</span> <span class="wp-break"><?= h((string) $r['last_error']) ?></span></div>
                    <?php endif; ?>
                </section>

                <h2 class="mt-6 mb-4 text-sm font-bold text-white">عملیات مدیریت</h2>
                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <form method="post" action="?a=reseller_op" class="card rounded-2xl p-5">
                        <?= $rHidden('sync') ?>
                        <h3 class="text-sm font-bold text-white">همگام‌سازی با پنل</h3>
                        <p class="mt-1 mb-4 text-[11px] leading-5 text-slate-500">مصرف، سهمیه، سقف کاربر و وضعیت نماینده از پنل خوانده و در ربات به‌روز می‌شود.</p>
                        <button type="submit" class="w-full rounded-xl border border-white/10 bg-white/[0.03] py-2.5 text-sm font-medium text-slate-200 hover:bg-white/5">همگام‌سازی</button>
                    </form>
                    <form method="post" action="?a=reseller_op" class="card rounded-2xl p-5">
                        <?= $rHidden('resend_credentials') ?>
                        <h3 class="text-sm font-bold text-white">ارسال دوباره‌ی مشخصات</h3>
                        <p class="mt-1 mb-4 text-[11px] leading-5 text-slate-500">نشانی پنل، نام کاربری و رمز عبور فعلی دوباره برای مشتری ارسال می‌شود.</p>
                        <button type="submit" class="w-full rounded-xl border border-white/10 bg-white/[0.03] py-2.5 text-sm font-medium text-slate-200 hover:bg-white/5">ارسال مشخصات</button>
                    </form>
                    <form method="post" action="?a=reseller_op" class="card rounded-2xl p-5">
                        <?= $rHidden('add_volume') ?>
                        <h3 class="text-sm font-bold text-white">افزایش حجم</h3>
                        <p class="mt-1 mb-4 text-[11px] leading-5 text-slate-500">حجم واردشده به سهمیه‌ی فعلی نماینده اضافه می‌شود.</p>
                        <label class="mb-1.5 block text-xs text-slate-400">حجم افزایشی (گیگابایت)</label>
                        <div class="flex gap-2">
                            <input type="text" inputmode="numeric" name="gb" required placeholder="مثلاً ۵۰" class="field h-11 w-full rounded-xl px-3 text-sm placeholder-slate-600">
                            <button type="submit" class="btn-primary shrink-0 rounded-xl px-5 text-sm font-medium text-white">افزایش حجم</button>
                        </div>
                    </form>
                    <form method="post" action="?a=reseller_op" class="card rounded-2xl p-5">
                        <?= $rHidden('extend_days') ?>
                        <h3 class="text-sm font-bold text-white">تمدید مدت</h3>
                        <p class="mt-1 mb-4 text-[11px] leading-5 text-slate-500">روزهای واردشده به مدت نمایندگی اضافه و تاریخ انقضا جلو برده می‌شود.</p>
                        <label class="mb-1.5 block text-xs text-slate-400">مدت تمدید (روز)</label>
                        <div class="flex gap-2">
                            <input type="text" inputmode="numeric" name="days" required placeholder="مثلاً ۳۰" class="field h-11 w-full rounded-xl px-3 text-sm placeholder-slate-600">
                            <button type="submit" class="btn-primary shrink-0 rounded-xl px-5 text-sm font-medium text-white">تمدید</button>
                        </div>
                    </form>
                    <form method="post" action="?a=reseller_op" class="card rounded-2xl p-5">
                        <?= $rHidden('set_max_users') ?>
                        <h3 class="text-sm font-bold text-white">سقف کاربر</h3>
                        <p class="mt-1 mb-4 text-[11px] leading-5 text-slate-500">بیشترین تعداد کاربری که این نماینده می‌تواند بسازد.</p>
                        <label class="mb-1.5 block text-xs text-slate-400">سقف کاربر تازه</label>
                        <div class="flex gap-2">
                            <input type="text" inputmode="numeric" name="max_users" required value="<?= (int) ($r['max_users'] ?? 0) > 0 ? (int) $r['max_users'] : '' ?>" placeholder="مثلاً ۱۰۰" class="field h-11 w-full rounded-xl px-3 text-sm placeholder-slate-600">
                            <button type="submit" class="btn-primary shrink-0 rounded-xl px-5 text-sm font-medium text-white">ذخیره</button>
                        </div>
                    </form>
                    <form method="post" action="?a=reseller_op" data-confirm="رمز عبور این نماینده بازنشانی شود؟ رمز قبلی دیگر کار نمی‌کند." class="card rounded-2xl p-5">
                        <?= $rHidden('reset_password') ?>
                        <h3 class="text-sm font-bold text-white">بازنشانی رمز عبور</h3>
                        <p class="mt-1 mb-4 text-[11px] leading-5 text-slate-500">رمز تازه ساخته می‌شود و رمز قبلی از کار می‌افتد؛ مشخصات تازه را برای مشتری بفرستید.</p>
                        <button type="submit" class="wp-warn w-full rounded-xl py-2.5 text-sm font-medium">بازنشانی رمز</button>
                    </form>
                    <form method="post" action="?a=reseller_op"<?= $rSuspended ? '' : ' data-confirm="این نمایندگی تعلیق شود؟ دسترسی همه‌ی کاربران زیرمجموعه‌ی آن قطع می‌شود."' ?> class="card rounded-2xl p-5">
                        <?= $rHidden('set_suspended') ?>
                        <input type="hidden" name="suspended" value="<?= $rSuspended ? '0' : '1' ?>">
                        <h3 class="text-sm font-bold text-white"><?= $rSuspended ? 'فعال‌سازی نمایندگی' : 'تعلیق نمایندگی' ?></h3>
                        <p class="mt-1 mb-4 text-[11px] leading-5 text-slate-500"><?= $rSuspended
                            ? 'با فعال‌سازی، نماینده و کاربران زیرمجموعه‌اش دوباره به سرویس دسترسی پیدا می‌کنند.'
                            : 'با تعلیق، ورود نماینده بسته می‌شود و دسترسی همه‌ی کاربران زیرمجموعه‌ی او هم قطع خواهد شد.' ?></p>
                        <button type="submit" class="<?= $rSuspended ? 'btn-primary text-white' : 'wp-warn' ?> w-full rounded-xl py-2.5 text-sm font-medium"><?= $rSuspended ? 'فعال‌سازی' : 'تعلیق نمایندگی' ?></button>
                    </form>
                    <div class="card rounded-2xl p-5">
                        <h3 class="text-sm font-bold text-red-400">حذف نماینده</h3>
                        <?php if (wp_str($_GET['confirm_delete'] ?? '') === '1'): ?>
                            <div class="mt-3 rounded-xl border border-red-500/20 bg-red-500/10 p-3 text-xs leading-6 text-red-400">
                                نماینده‌ی <span class="ltr font-medium"><?= h((string) ($r['username'] ?? '')) ?></span> و همه‌ی کاربران زیرمجموعه‌اش از پنل حذف می‌شوند. این کار برگشت‌پذیر نیست.
                            </div>
                            <form method="post" action="?a=reseller_op" class="mt-4">
                                <?= $rHidden('delete') ?>
                                <label class="wp-check">
                                    <input type="checkbox" name="confirm_delete" value="1" required class="h-4 w-4 rounded border-slate-600 bg-transparent accent-cyan-500">
                                    <span class="block text-xs leading-5 text-slate-300">می‌دانم این نماینده و کاربران زیرمجموعه‌اش حذف می‌شوند و این کار برگشت‌پذیر نیست.</span>
                                </label>
                                <div class="mt-4 flex gap-2">
                                    <button type="submit" class="w-full rounded-xl border border-red-500/20 bg-red-500/10 py-2.5 text-sm font-medium text-red-400 hover:bg-red-500/20">حذف نهایی نماینده</button>
                                    <a href="?p=resellers&rkind=<?= h($rKind) ?>&rid=<?= $rId ?>" class="flex w-full items-center justify-center rounded-xl border border-white/10 py-2.5 text-sm text-slate-300 hover:bg-white/5">انصراف</a>
                                </div>
                            </form>
                        <?php else: ?>
                            <p class="mt-1 mb-4 text-[11px] leading-5 text-slate-500">نماینده و همه‌ی کاربران زیرمجموعه‌اش از پنل حذف می‌شوند و این کار برگشت‌پذیر نیست.</p>
                            <a href="?p=resellers&rkind=<?= h($rKind) ?>&rid=<?= $rId ?>&confirm_delete=1" class="flex w-full items-center justify-center rounded-xl border border-red-500/20 bg-red-500/10 py-2.5 text-sm font-medium text-red-400 hover:bg-red-500/20">حذف نماینده…</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php elseif ((int) wp_digits($_GET['rid'] ?? '') > 0): ?>
                <a href="?p=resellers" class="mb-4 inline-flex items-center gap-1 text-xs text-cyan-400 hover:text-cyan-300"><?= $icon('back') ?> بازگشت به نماینده‌ها</a>
                <div class="rounded-xl border border-red-500/20 bg-red-500/10 p-4 text-sm leading-7 text-red-400"><?= h($D['load_error'] !== '' ? $D['load_error'] : 'نماینده‌ای با این مشخصات پیدا نشد؛ شاید حذف شده باشد.') ?></div>
            <?php else: ?>
                <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 class="text-lg font-bold text-white">نماینده‌ها</h1>
                        <p class="mt-1 text-xs text-slate-500">نمایندگی‌های ساخته‌شده روی پنل‌های نکسورا / NX و پاسارگارد</p>
                    </div>
                    <span class="rounded-lg border border-white/10 bg-white/[0.03] px-3 py-1.5 text-xs text-slate-300">نماینده‌ها (<?= number_format($D['total']) ?>)</span>
                </div>
                <?php if ($D['load_error'] !== ''): ?><div class="mb-4 rounded-xl border border-red-500/20 bg-red-500/10 p-3 text-xs leading-6 text-red-400"><?= h($D['load_error']) ?></div><?php endif; ?>
                <form method="get" class="card mb-4 rounded-2xl p-4">
                    <input type="hidden" name="p" value="resellers">
                    <div class="wp-reseller-filters">
                        <div>
                            <label class="mb-1.5 block text-xs text-slate-400">جست‌وجو</label>
                            <div class="flex gap-2">
                                <input type="text" name="q" value="<?= h($q) ?>" placeholder="نام کاربری، مشتری یا شماره‌ی سفارش…" class="field h-11 w-full rounded-xl px-3 text-sm placeholder-slate-600">
                                <button class="btn-primary shrink-0 rounded-xl px-5 text-sm font-medium text-white">جست‌وجو</button>
                            </div>
                        </div>
                        <div>
                            <label class="mb-1.5 block text-xs text-slate-400">نوع نمایندگی</label>
                            <select name="kind" data-autosubmit="1" data-reseller-kind="1" class="field h-11 w-full rounded-xl px-3 text-sm text-slate-200">
                                <option value="" <?= $D['kind'] === '' ? 'selected' : '' ?>>همه‌ی نوع‌ها</option>
                                <option value="nx" <?= $D['kind'] === 'nx' ? 'selected' : '' ?>><?= h(wp_reseller_kind_label('nx')) ?></option>
                                <option value="pg" <?= $D['kind'] === 'pg' ? 'selected' : '' ?>><?= h(wp_reseller_kind_label('pg')) ?></option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1.5 block text-xs text-slate-400">وضعیت</label>
                            <select name="status" data-autosubmit="1" class="field h-11 w-full rounded-xl px-3 text-sm text-slate-200">
                                <option value="" <?= $D['status'] === '' ? 'selected' : '' ?>>همه‌ی وضعیت‌ها</option>
                                <?php foreach (['active' => 'فعال', 'suspended' => 'تعلیق‌شده', 'expired' => 'منقضی', 'error' => 'دارای خطا'] as $stKey => $stLabel): ?>
                                    <option value="<?= h($stKey) ?>" <?= $D['status'] === $stKey ? 'selected' : '' ?>><?= h($stLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1.5 block text-xs text-slate-400">پنل</label>
                            <select name="panel" data-autosubmit="1" data-reseller-panel="1" class="field h-11 w-full rounded-xl px-3 text-sm text-slate-200">
                                <option value="" <?= $D['panel'] === '' ? 'selected' : '' ?>>همه‌ی پنل‌ها</option>
                                <?php foreach ($D['panels'] as $pn): $pnValue = 'nx:' . (int) $pn['id']; ?>
                                    <option value="<?= h($pnValue) ?>" <?= $D['panel'] === $pnValue ? 'selected' : '' ?>><?= h(wp_reseller_kind_label('nx')) ?> — <?= h((string) $pn['name']) ?><?= empty($pn['enabled']) ? ' (غیرفعال)' : '' ?></option>
                                <?php endforeach; ?>
                                <?php foreach ($D['pg_panels'] as $pn): $pnValue = 'pg:' . (int) $pn['id']; ?>
                                    <option value="<?= h($pnValue) ?>" <?= $D['panel'] === $pnValue ? 'selected' : '' ?>><?= h(wp_reseller_kind_label('pg')) ?> — <?= h((string) $pn['name']) ?><?= empty($pn['enabled']) ? ' (غیرفعال)' : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <?php if ($q !== '' || $D['kind'] !== '' || $D['status'] !== '' || $D['panel'] !== ''): ?>
                        <a href="?p=resellers" class="mt-3 inline-flex items-center gap-1 text-[11px] text-cyan-400 hover:underline">پاک‌کردن جست‌وجو و فیلترها</a>
                    <?php endif; ?>
                </form>
                <section class="card overflow-hidden rounded-2xl">
                    <div class="table-wrap">
                        <table class="tbl w-full text-[11px]">
                            <thead class="bg-[#0b1322]"><tr><th>نام کاربری</th><th>نوع / پنل</th><th>مشتری</th><th>سفارش</th><th>سهمیه / مصرف</th><th>انقضا</th><th>وضعیت</th></tr></thead>
                            <tbody>
                                <?php foreach ($D['rows'] as $r): ?>
                                    <?php $rKind = in_array((string) ($r['kind'] ?? ''), ['nx', 'pg'], true) ? (string) $r['kind'] : 'nx'; ?>
                                    <tr>
                                        <td class="whitespace-nowrap">
                                            <a href="?p=resellers&rkind=<?= h($rKind) ?>&rid=<?= (int) ($r['id'] ?? 0) ?>" class="ltr font-medium text-cyan-400 hover:underline"><?= h((string) ($r['username'] ?? '—')) ?></a>
                                            <?php if (!empty($r['product_name'])): ?><div class="mt-0.5 text-[10px] text-slate-500"><?= h((string) $r['product_name']) ?></div><?php endif; ?>
                                        </td>
                                        <td class="whitespace-nowrap text-slate-300"><?= h(wp_reseller_kind_label($rKind)) ?><?php if (!empty($r['panel_name'])): ?><div class="mt-0.5 text-[10px] text-slate-500"><?= h((string) $r['panel_name']) ?></div><?php endif; ?></td>
                                        <td class="whitespace-nowrap text-slate-200"><?= h((string) ($r['customer_name'] ?? '') ?: '—') ?><?php if (!empty($r['user_id'])): ?><div class="ltr mt-0.5 font-mono text-[10px] text-slate-500"><?= h((string) $r['user_id']) ?></div><?php endif; ?></td>
                                        <td class="whitespace-nowrap ltr font-mono text-slate-400"><?= h((string) ($r['order_id'] ?? '') ?: '—') ?></td>
                                        <td class="whitespace-nowrap ltr text-slate-300"><?= h(wp_gb($r['used_traffic'] ?? 0)) ?> از <?= (int) ($r['data_limit'] ?? 0) > 0 ? h(wp_gb($r['data_limit'])) : '—' ?> <span class="text-[10px] text-slate-600">گیگابایت</span></td>
                                        <td class="whitespace-nowrap ltr text-slate-400"><?= h((string) ($r['expires_at'] ?? '') ?: '—') ?></td>
                                        <td class="whitespace-nowrap"><?= wp_reseller_badge($r) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if ($D['rows'] === []): ?><tr><td colspan="7" class="py-12 text-center text-slate-500">نماینده‌ای با این مشخصات پیدا نشد.</td></tr><?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?= wp_pager($D['total'], WP_PER['resellers'], $cur) ?>
                </section>
            <?php endif; ?>

        <?php elseif ($page === 'settings'): ?>
            <div class="mb-4">
                <h1 class="text-lg font-bold text-white">تنظیمات</h1>
                <p class="mt-1 text-xs text-slate-500">امنیت حساب، ظاهر پنل، برندینگ مینی‌اپ و اطلاعات سیستم</p>
            </div>
            
            <div class="mb-4 inline-flex rounded-xl border border-white/5 bg-[#0b1322] p-1 text-xs">
                <a href="?p=settings&tab=security" class="rounded-lg px-4 py-2 transition <?= $tab === 'security' ? 'bg-cyan-500/15 text-cyan-300' : 'text-slate-400 hover:text-white' ?>">امنیت</a>
                <a href="?p=settings&tab=theme" class="rounded-lg px-4 py-2 transition <?= $tab === 'theme' ? 'bg-cyan-500/15 text-cyan-300' : 'text-slate-400 hover:text-white' ?>">ظاهر پنل</a>
                <a href="?p=settings&tab=branding" class="rounded-lg px-4 py-2 transition <?= $tab === 'branding' ? 'bg-cyan-500/15 text-cyan-300' : 'text-slate-400 hover:text-white' ?>">برندینگ و لودینگ</a>
                <a href="?p=settings&tab=system" class="rounded-lg px-4 py-2 transition <?= $tab === 'system' ? 'bg-cyan-500/15 text-cyan-300' : 'text-slate-400 hover:text-white' ?>">سیستم</a>
            </div>

            <?php if ($tab === 'security'): ?>
                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div class="card rounded-2xl p-5">
                        <div class="mb-4 flex items-center justify-between">
                            <h2 class="text-sm font-bold text-white">نشست فعلی</h2>
                            <form method="post" action="?a=logout">
                                <input type="hidden" name="csrf" value="<?= h(wp_csrf()) ?>">
                                <button class="inline-flex items-center gap-1.5 rounded-lg border border-red-500/20 bg-red-500/10 px-3 py-1.5 text-[11px] text-red-400 hover:bg-red-500/20"><?= $icon('logout') ?> خروج</button>
                            </form>
                        </div>
                        <dl class="divide-y divide-white/5 text-xs">
                            <div class="flex items-center justify-between py-3"><dt class="text-slate-400">شناسه‌ی مدیر</dt><dd class="ltr font-mono text-slate-200"><?= h($adminId) ?></dd></div>
                            <div class="flex items-center justify-between py-3"><dt class="text-slate-400">زمان ورود</dt><dd class="ltr text-slate-200"><?= h((string) ($_SESSION['wp_at'] ?? '—')) ?></dd></div>
                            <div class="flex items-center justify-between py-3"><dt class="text-slate-400">آی‌پی</dt><dd class="ltr text-slate-200"><?= h((string) ($_SESSION['wp_ip'] ?? '—')) ?></dd></div>
                        </dl>
                    </div>
                    <div class="card rounded-2xl p-5">
                        <h2 class="text-sm font-bold text-white">تغییر رمز عبور</h2>
                        <p class="mb-4 mt-1 text-[11px] text-slate-500">تغییر رمز اختیاری است؛ می‌توانید همان رمز ساخته‌شده در ربات را نگه دارید.</p>
                        <?php if ($secErr !== ''): ?><div class="mb-4 rounded-xl border border-red-500/20 bg-red-500/10 p-3 text-xs text-red-400"><?= h($secErr) ?></div><?php endif; ?>
                        <form method="post" action="?a=password" class="space-y-4">
                            <input type="hidden" name="csrf" value="<?= h(wp_csrf()) ?>">
                            <div><label class="mb-1.5 block text-xs text-slate-400">رمز فعلی</label><input type="password" name="current" required autocomplete="current-password" class="field ltr w-full rounded-xl px-3 py-2.5 text-sm"></div>
                            <div><label class="mb-1.5 block text-xs text-slate-400">رمز جدید (دست‌کم ۱۰ نویسه)</label><input type="password" name="new" required minlength="10" autocomplete="new-password" class="field ltr w-full rounded-xl px-3 py-2.5 text-sm"></div>
                            <div><label class="mb-1.5 block text-xs text-slate-400">تکرار رمز جدید</label><input type="password" name="confirm" required minlength="10" autocomplete="new-password" class="field ltr w-full rounded-xl px-3 py-2.5 text-sm"></div>
                            <button type="submit" class="btn-primary w-full rounded-xl py-2.5 text-sm font-medium text-white">تغییر رمز عبور</button>
                        </form>
                    </div>
                </div>
            <?php elseif ($tab === 'theme'): ?>
                <div class="card rounded-2xl p-5">
                    <h2 class="text-sm font-bold text-white">ظاهر پنل</h2>
                    <p class="mb-5 mt-1 text-[11px] leading-5 text-slate-500">یکی از ظاهرها را انتخاب کنید؛ بلافاصله روی کل پنل وب اعمال می‌شود و برای ورودهای بعدی هم می‌ماند.</p>
                    <?php if ($errKey === 'theme'): ?><div class="mb-4 rounded-xl border border-red-500/20 bg-red-500/10 p-3 text-xs text-red-400">ظاهر انتخاب‌شده معتبر نیست؛ یکی از ظاهرهای زیر را انتخاب کنید.</div><?php endif; ?>
                    <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
                        <?php foreach (WP_THEMES as $key => $th): $active = wp_theme() === $key; ?>
                            <form method="post" action="?a=theme">
                                <input type="hidden" name="csrf" value="<?= h(wp_csrf()) ?>">
                                <input type="hidden" name="theme" value="<?= h($key) ?>">
                                <button type="submit" class="block w-full rounded-2xl border p-3 text-right transition <?= $active ? 'border-cyan-400/60 bg-cyan-500/10' : 'border-white/10 bg-white/[0.03] hover:bg-white/5' ?>">
                                    <span class="block rounded-xl p-3" style="background:<?= h($th['bg']) ?>;border:1px solid <?= h($th['accent']) ?>33">
                                        <span class="mb-2 flex items-center justify-between">
                                            <span class="inline-block h-6 w-6 rounded-lg" style="background:<?= h($th['grad']) ?>"></span>
                                            <span class="inline-block h-2 w-14 rounded-full" style="background:<?= h($th['accent']) ?>55"></span>
                                        </span>
                                        <span class="mb-1.5 block rounded-lg p-2" style="background:<?= h($th['surface']) ?>">
                                            <span class="block h-2 w-2/3 rounded-full" style="background:<?= h($th['accent']) ?>88"></span>
                                            <span class="mt-1.5 block h-2 w-1/3 rounded-full" style="background:<?= h($th['accent']) ?>44"></span>
                                        </span>
                                        <span class="block rounded-lg py-1.5 text-center text-[11px] font-bold" style="background:<?= h($th['grad']) ?>;color:#fff">دکمه</span>
                                    </span>
                                    <span class="mt-3 flex items-center justify-between">
                                        <span class="text-sm font-bold text-white"><?= h($th['name']) ?></span>
                                        <?php if ($active): ?><span class="rounded-full bg-cyan-500/15 px-2.5 py-0.5 text-[11px] text-cyan-300">فعال</span><?php endif; ?>
                                    </span>
                                    <span class="mt-0.5 block text-[11px] text-slate-500"><?= h($th['desc']) ?></span>
                                </button>
                            </form>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php elseif ($tab === 'branding'): $brand = brand_config(); ?>
                <style>
                .brand-phone{width:270px;max-width:100%;margin:0 auto;border-radius:36px;padding:12px;background:#0b1322;border:1px solid rgba(255,255,255,.12);box-shadow:0 24px 60px rgba(0,0,0,.45)}
                .brand-screen{border-radius:28px;min-height:480px;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:14px;padding:28px 20px;text-align:center;transition:background .3s,color .3s}
                .brand-screen.dark{background:linear-gradient(160deg,#101827,#0a0f1b);color:#f1f5f9}
                .brand-screen.light{background:linear-gradient(160deg,#ffffff,#eef2f7);color:#0f172a}
                .brand-screen img{width:132px;height:132px;object-fit:contain;border-radius:28px}
                .brand-anim{height:26px;display:flex;align-items:center;justify-content:center;gap:7px}
                .brand-anim .dot{width:9px;height:9px;border-radius:50%;background:#0ea5e9;animation:brandBounce 1s infinite}
                .brand-anim .dot:nth-child(2){animation-delay:.15s}.brand-anim .dot:nth-child(3){animation-delay:.3s}
                .brand-anim .spin{width:30px;height:30px;border-radius:50%;border:3px solid rgba(14,165,233,.25);border-top-color:#0ea5e9;animation:brandSpin .8s linear infinite}
                .brand-anim .pulse{width:16px;height:16px;border-radius:50%;background:#0ea5e9;animation:brandPulse 1.1s ease-in-out infinite}
                .brand-anim .bar{width:150px;height:6px;border-radius:99px;background:rgba(14,165,233,.2);overflow:hidden}
                .brand-anim .bar i{display:block;height:100%;width:40%;border-radius:99px;background:linear-gradient(90deg,#0284c7,#22d3ee);animation:brandBar 1.2s ease-in-out infinite}
                @keyframes brandBounce{0%,100%{transform:translateY(0);opacity:.5}50%{transform:translateY(-8px);opacity:1}}
                @keyframes brandSpin{to{transform:rotate(360deg)}}
                @keyframes brandPulse{0%,100%{transform:scale(1);opacity:.6}50%{transform:scale(1.7);opacity:1}}
                @keyframes brandBar{0%{transform:translateX(160%)}100%{transform:translateX(-260%)}}
                </style>
                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div class="card rounded-2xl p-5">
                        <h2 class="text-sm font-bold text-white">برندینگ و لودینگ مینی‌اپ</h2>
                        <p class="mb-5 mt-1 text-[11px] leading-5 text-slate-500">لوگو و صفحه‌ی لودینگ مینی‌اپ را تنظیم کنید؛ پیش‌نمایش زنده کنار فرم، نتیجه را قبل از ذخیره نشان می‌دهد.</p>
                        <?php if ($errKey === 'brand_invalid'): ?><div class="mb-4 rounded-xl border border-red-500/20 bg-red-500/10 p-3 text-xs text-red-400">مقادیر فرم معتبر نیست؛ تیتر حداکثر ۸۰ و زیرتیتر حداکثر ۱۲۰ نویسه و حداقل مکث بین ۰ تا ۵۰۰۰ میلی‌ثانیه باشد.</div><?php endif; ?>
                        <?php if ($errKey === 'brand_logo'): ?><div class="mb-4 rounded-xl border border-red-500/20 bg-red-500/10 p-3 text-xs text-red-400">لوگو پذیرفته نشد؛ فقط تصویر PNG، JPG یا WEBP با حجم حداکثر ۲ مگابایت بفرستید.</div><?php endif; ?>
                        <form method="post" action="?a=branding" enctype="multipart/form-data" class="space-y-4" id="brandForm">
                            <input type="hidden" name="csrf" value="<?= h(wp_csrf()) ?>">
                            <div>
                                <label class="mb-1.5 block text-xs text-slate-400">لوگوی مینی‌اپ</label>
                                <input type="file" name="brand_logo" id="brandLogoInput" accept="image/png,image/jpeg,image/webp" class="field w-full rounded-xl px-3 py-2.5 text-sm">
                                <p class="mt-1.5 text-[11px] text-slate-500">PNG، JPG یا WEBP، حداکثر ۲ مگابایت. <?= $brand['logo_file'] !== '' ? 'لوگوی سفارشی فعال است.' : 'فعلاً لوگوی پیش‌فرض سیمرغ نمایش داده می‌شود.' ?></p>
                            </div>
                            <div><label class="mb-1.5 block text-xs text-slate-400">تیتر صفحه لودینگ</label><input type="text" name="brand_title" id="brandTitle" maxlength="80" value="<?= h($brand['title']) ?>" class="field w-full rounded-xl px-3 py-2.5 text-sm"></div>
                            <div><label class="mb-1.5 block text-xs text-slate-400">زیرتیتر لودینگ</label><input type="text" name="brand_subtitle" id="brandSubtitle" maxlength="120" value="<?= h($brand['subtitle']) ?>" class="field w-full rounded-xl px-3 py-2.5 text-sm"></div>
                            <div class="grid grid-cols-2 gap-3">
                                <div><label class="mb-1.5 block text-xs text-slate-400">انیمیشن</label>
                                    <select name="brand_animation" id="brandAnim" class="field w-full rounded-xl px-3 py-2.5 text-sm">
                                        <?php foreach (['dots' => 'نقطه‌ای', 'spinner' => 'چرخان', 'pulse' => 'ضربانی', 'bar' => 'نوار پیشرفت'] as $v => $label): ?><option value="<?= $v ?>" <?= $brand['animation'] === $v ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
                                    </select></div>
                                <div><label class="mb-1.5 block text-xs text-slate-400">تم لودینگ</label>
                                    <select name="brand_theme" id="brandTheme" class="field w-full rounded-xl px-3 py-2.5 text-sm">
                                        <?php foreach (['auto' => 'خودکار', 'light' => 'روشن', 'dark' => 'تیره'] as $v => $label): ?><option value="<?= $v ?>" <?= $brand['theme'] === $v ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
                                    </select></div>
                            </div>
                            <div><label class="mb-1.5 block text-xs text-slate-400">حداقل مکث لودینگ (میلی‌ثانیه)</label><input type="number" name="brand_min_splash" id="brandMin" min="0" max="5000" step="50" value="<?= (int) $brand['min_splash'] ?>" class="field ltr w-full rounded-xl px-3 py-2.5 text-sm"></div>
                            <label class="flex items-center justify-between rounded-xl border border-white/5 bg-white/[0.03] px-3 py-2.5 text-xs text-slate-300">نمایش شاخص پیشرفت
                                <input type="checkbox" name="brand_show_progress" id="brandProgress" value="1" <?= $brand['show_progress'] ? 'checked' : '' ?> class="h-4 w-4 accent-cyan-500"></label>
                            <button type="submit" class="btn-primary w-full rounded-xl py-2.5 text-sm font-medium text-white">✓ ذخیره برندینگ</button>
                        </form>
                        <?php if ($brand['logo_file'] !== ''): ?>
                            <form method="post" action="?a=branding_logo_delete" class="mt-3">
                                <input type="hidden" name="csrf" value="<?= h(wp_csrf()) ?>">
                                <button type="submit" class="w-full rounded-xl border border-red-500/20 bg-red-500/10 py-2.5 text-sm text-red-400 hover:bg-red-500/20">حذف لوگو و برگشت به پیش‌فرض</button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <div class="card rounded-2xl p-5">
                        <div class="mb-4 flex items-center justify-between">
                            <h2 class="text-sm font-bold text-white">شبیه‌ساز تمام‌نما صفحه لودینگ</h2>
                            <button type="button" id="brandReplay" class="rounded-lg border border-white/10 bg-white/[0.03] px-3 py-1.5 text-[11px] text-slate-300 hover:bg-white/10">پیش‌نمایش</button>
                        </div>
                        <div class="brand-phone"><div class="brand-screen dark" id="brandScreen">
                            <img id="brandPreviewLogo" src="<?= h(brand_logo_data_uri()) ?>" alt="لوگو">
                            <div id="brandPreviewTitle" class="text-base font-bold leading-7"></div>
                            <div id="brandPreviewSubtitle" class="text-xs opacity-70"></div>
                            <div class="brand-anim" id="brandPreviewAnim"></div>
                            <div class="ltr text-[11px] opacity-50" id="brandPreviewMin"></div>
                        </div></div>
                    </div>
                </div>
                <script>
                (function(){
                    var title=document.getElementById('brandTitle'),sub=document.getElementById('brandSubtitle'),
                        anim=document.getElementById('brandAnim'),theme=document.getElementById('brandTheme'),
                        min=document.getElementById('brandMin'),prog=document.getElementById('brandProgress'),
                        screen=document.getElementById('brandScreen'),logo=document.getElementById('brandPreviewLogo'),
                        file=document.getElementById('brandLogoInput');
                    function animHtml(){
                        if(!prog.checked) return '';
                        if(anim.value==='spinner') return '<span class="spin"></span>';
                        if(anim.value==='pulse') return '<span class="pulse"></span>';
                        if(anim.value==='bar') return '<span class="bar"><i></i></span>';
                        return '<span class="dot"></span><span class="dot"></span><span class="dot"></span>';
                    }
                    function render(){
                        document.getElementById('brandPreviewTitle').textContent=title.value||'در حال آماده‌سازی فروشگاه…';
                        document.getElementById('brandPreviewSubtitle').textContent=sub.value||'اتصال امن به فروشگاه';
                        document.getElementById('brandPreviewAnim').innerHTML=animHtml();
                        document.getElementById('brandPreviewMin').textContent='Min Splash: '+(min.value||0)+' ms';
                        var dark=theme.value==='dark'||(theme.value==='auto'&&window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches);
                        screen.className='brand-screen '+(dark?'dark':'light');
                    }
                    [title,sub,anim,theme,min,prog].forEach(function(el){el.addEventListener('input',render);el.addEventListener('change',render);});
                    file.addEventListener('change',function(){
                        if(file.files&&file.files[0]){var r=new FileReader();r.onload=function(){logo.src=r.result;};r.readAsDataURL(file.files[0]);}
                    });
                    document.getElementById('brandReplay').addEventListener('click',function(){
                        screen.style.opacity='0';setTimeout(function(){render();screen.style.opacity='1';},180);
                    });
                    render();
                })();
                </script>
            <?php else: ?>
                <div class="card rounded-2xl p-5">
                    <h2 class="mb-2 text-sm font-bold text-white">اطلاعات سیستم</h2>
                    <dl class="divide-y divide-white/5 text-xs">
                        <div class="flex justify-between py-3"><dt class="text-slate-400">نسخه‌ی ربات</dt><dd class="ltr text-slate-200"><?= h(SB_VERSION) ?></dd></div>
                        <div class="flex justify-between py-3"><dt class="text-slate-400">PHP</dt><dd class="ltr text-slate-200"><?= h(PHP_VERSION) ?></dd></div>
                        <div class="flex justify-between py-3"><dt class="text-slate-400">MySQL</dt><dd class="ltr text-slate-200"><?= h((string) $D['mysql']) ?></dd></div>
                        <div class="flex justify-between py-3"><dt class="text-slate-400">سرور وب</dt><dd class="ltr text-slate-200"><?= h((string) ($_SERVER['SERVER_SOFTWARE'] ?? '—')) ?></dd></div>
                        <div class="flex justify-between py-3"><dt class="text-slate-400">زمان سرور</dt><dd class="ltr text-slate-200"><?= h(date('Y/m/d H:i:s')) ?></dd></div>
                        <div class="flex justify-between py-3"><dt class="text-slate-400">سقف حافظه‌ی PHP</dt><dd class="ltr text-slate-200"><?= h((string) ini_get('memory_limit')) ?></dd></div>
                    </dl>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <p class="mt-10 text-center text-[11px] text-slate-600">پنل مدیریت سیمرغ · نسخه‌ی <?= h(SB_VERSION) ?> · <?= h(date('Y/m/d H:i')) ?></p>
    </main>

    <nav class="fixed inset-x-0 bottom-0 z-40 border-t border-white/5 bg-[#0c1424]/95 backdrop-blur-md" style="padding-bottom: env(safe-area-inset-bottom)">
        <div class="mx-auto grid max-w-5xl grid-cols-5">
            <?php foreach ($tabs as $key => $label): $on = $key === $page; ?>
                <a href="?p=<?= h($key) ?>" class="nav-item relative flex flex-col items-center gap-1 py-3 text-[11px] transition <?= $on ? 'active' : 'text-slate-500 hover:text-slate-300' ?>">
                    <?= $icon($key) ?>
                    <span><?= h($label) ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </nav>

    <script nonce="<?= h($wpNonce) ?>">
        (function () {
            var drawer = document.getElementById('drawer');
            document.getElementById('menuBtn').addEventListener('click', function () { drawer.classList.remove('hidden'); });
            document.getElementById('drawerOverlay').addEventListener('click', function () { drawer.classList.add('hidden'); });
            ['welcome', 'flash'].forEach(function (id) {
                var t = document.getElementById(id);
                if (!t) return;
                setTimeout(function () {
                    t.classList.add('toast-out');
                    setTimeout(function () { t.remove(); }, 450);
                }, 3500);
            });
            // فیلتر نماینده‌ها: انتخاب پنل نوع را تعیین می‌کند و تغییر نوع، پنل ناسازگار را پاک می‌کند.
            var rKind = document.querySelector('select[data-reseller-kind]');
            var rPanel = document.querySelector('select[data-reseller-panel]');
            if (rKind && rPanel) {
                rPanel.addEventListener('change', function () {
                    if (rPanel.value) rKind.value = rPanel.value.split(':')[0];
                });
                rKind.addEventListener('change', function () {
                    if (rPanel.value && rPanel.value.split(':')[0] !== rKind.value) rPanel.value = '';
                });
            }
            document.querySelectorAll('select[data-autosubmit]').forEach(function (sel) {
                sel.addEventListener('change', function () { sel.form.submit(); });
            });
            document.querySelectorAll('form[data-confirm]').forEach(function (form) {
                form.addEventListener('submit', function (e) {
                    if (!window.confirm(form.getAttribute('data-confirm'))) e.preventDefault();
                });
            });
            // محافظ دابل‌سابمیت همه‌ی فرم‌های POST (ساخت محصول/دسته‌بندی و…).
            document.querySelectorAll('form[method="post"]').forEach(function (form) {
                form.addEventListener('submit', function (e) {
                    if (e.defaultPrevented) return;
                    if (form.dataset.submitted === '1') { e.preventDefault(); return; }
                    form.dataset.submitted = '1';
                    form.querySelectorAll('button[type="submit"], button:not([type])').forEach(function (b) { b.disabled = true; });
                });
            });
            try {
                var u = new URL(window.location.href);
                if (u.searchParams.has('s') || u.searchParams.has('e')) {
                    u.searchParams.delete('s');
                    u.searchParams.delete('e');
                    window.history.replaceState(null, '', u.pathname + u.search);
                }
            } catch (err) {}
        })();
    </script>
<?php endif; ?>
</body>
</html>
