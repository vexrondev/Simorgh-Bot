<?php
/**
 * پنل وب: فعال‌سازی، ورود و محدودیت تلاش.
 * رمز فقط به‌صورت هش (password_hash) ذخیره می‌شود؛ رمز خام تنها یک‌بار در پیام تلگرام نمایش داده می‌شود.
 */
declare(strict_types=1);

const WEB_PANEL_MAX_FAILS = 5;
const WEB_PANEL_LOCK_SECONDS = 900;

/** آدرس عمومی ربات (بدون / انتهایی). از کلید site_url در config.php یا از هاستی که وب‌هوک را می‌گیرد. */
function web_panel_base_url(): string
{
    // اولویت: آدرسی که هنگام نصب ثبت شده (همان دامنه‌ی Webhook)، سپس site_url، و در آخر هاست فعلی.
    foreach (['webapp_url', 'site_url'] as $key) {
        $configured = rtrim((string) cfg($key, ''), '/');
        if ($configured !== '' && web_panel_url_is_valid($configured)) {
            return $configured;
        }
    }
    // هدر Host قابل جعل است؛ فقط نام میزبانِ خوش‌فرم پذیرفته می‌شود وگرنه آدرس نسبی برمی‌گردد.
    $host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
    if (!web_panel_host_is_valid($host)) {
        return '';
    }
    $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    if ($dir !== '' && preg_match('#^[A-Za-z0-9/_\-.~%]+$#', $dir) !== 1) {
        $dir = '';
    }
    return 'https://' . $host . $dir;
}

/** نام میزبان خوش‌فرم (با پورت اختیاری)؟ */
function web_panel_host_is_valid(string $host): bool
{
    if ($host === '' || strlen($host) > 255) {
        return false;
    }
    if (preg_match('/^\[(?<ip>[0-9a-f:]+)\](?::(?<port>\d{1,5}))?$/', $host, $m) === 1) {
        return filter_var($m['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            && (!isset($m['port']) || (int) $m['port'] <= 65535);
    }
    if (preg_match('/^(?<name>[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*)(?::(?<port>\d{1,5}))?$/', $host, $m) !== 1) {
        return false;
    }
    return !isset($m['port']) || (int) $m['port'] <= 65535;
}

/** آدرس تنظیم‌شده فقط اگر https و دارای میزبان معتبر باشد پذیرفته می‌شود. */
function web_panel_url_is_valid(string $url): bool
{
    $parts = parse_url($url);
    return is_array($parts)
        && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
        && web_panel_host_is_valid(strtolower((string) ($parts['host'] ?? '')) . (isset($parts['port']) ? ':' . $parts['port'] : ''))
        && !isset($parts['user']) && !isset($parts['pass']);
}

/** آدرس ورود پنل وب؛ همیشه از دامنه‌ی ربات ساخته می‌شود (مثل آدرس مینی‌اپ). */
function web_panel_address(): string
{
    return web_panel_base_url() . '/webpanel.php';
}

function web_panel_is_active(): bool
{
    return setting_get('web_panel_hash', '') !== '' && setting_get('web_panel_user', '') !== '';
}

/** رمز تصادفی بدون کاراکترهای مشابه (مثل 0 و O). */
function web_panel_new_password(int $length = 14): string
{
    $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return $out;
}

/** آی‌پی واقعی درخواست؛ هدرهای پروکسی (X-Forwarded-For و…) قابل جعل‌اند و استفاده نمی‌شوند. */
function web_panel_client_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : 'unknown';
}

/**
 * شمارنده‌ی تلاش ناموفق برای یک «سطل» (ورود/تغییر رمز) به‌صورت per-IP.
 * مقدار ذخیره‌شده: "fails:lock_until:window_start". به‌روزرسانی زیر قفل نام‌دار
 * MySQL انجام می‌شود تا درخواست‌های هم‌زمان شمارنده را دور نزنند.
 */
function web_panel_throttle_key(string $bucket, string $scope): string
{
    return 'wp_throttle_' . $bucket . '_' . $scope;
}

function web_panel_throttle_state(string $key): array
{
    $parts = explode(':', setting_get($key, '0:0:0'));
    return [(int) ($parts[0] ?? 0), (int) ($parts[1] ?? 0), (int) ($parts[2] ?? 0)];
}

/** آیا این سطل برای آی‌پی فعلی (یا در مقیاس سراسری) قفل است؟ */
function web_panel_throttle_locked(string $bucket): bool
{
    $now = time();
    [, $ipLock] = web_panel_throttle_state(web_panel_throttle_key($bucket, hash('sha256', web_panel_client_ip())));
    if ($now < $ipLock) {
        return true;
    }
    [, $globalLock] = web_panel_throttle_state(web_panel_throttle_key($bucket, 'global'));
    return $now < $globalLock;
}

/** ثبت یک تلاش ناموفق؛ قفل اصلی per-IP است و قفل سراسری فقط با حجم بالای حمله و کوتاه فعال می‌شود. */
function web_panel_throttle_fail(string $bucket): void
{
    $now = time();
    $locked = false;
    try {
        $locked = (int) scalar("SELECT GET_LOCK('sb_wp_throttle', 3)") === 1;
    } catch (Throwable $e) {
        $locked = false;
    }
    try {
        // per-IP: ۵ خطا در پنجره‌ی ۱۵ دقیقه‌ای → قفل ۱۵ دقیقه‌ای همان آی‌پی.
        $ipKey = web_panel_throttle_key($bucket, hash('sha256', web_panel_client_ip()));
        [$fails, $lockUntil, $window] = web_panel_throttle_state($ipKey);
        if ($now >= $lockUntil) {
            if ($window <= $now - WEB_PANEL_LOCK_SECONDS) {
                $fails = 0;
                $window = $now;
            }
            $fails++;
            if ($fails >= WEB_PANEL_MAX_FAILS) {
                $lockUntil = $now + WEB_PANEL_LOCK_SECONDS;
                $fails = 0;
                $window = $now;
            }
            setting_set($ipKey, $fails . ':' . $lockUntil . ':' . $window);
        }
        // سراسریِ نرم: فقط حمله‌ی پرحجم (۱۰۰ خطا در ۱۵ دقیقه از همه‌ی آی‌پی‌ها) قفل کوتاه ۵ دقیقه‌ای می‌گیرد؛
        // پس چند تلاش اشتباه نمی‌تواند مدیر واقعی را برای همیشه بیرون نگه دارد.
        $gKey = web_panel_throttle_key($bucket, 'global');
        [$gFails, $gLock, $gWindow] = web_panel_throttle_state($gKey);
        if ($now >= $gLock) {
            if ($gWindow <= $now - WEB_PANEL_LOCK_SECONDS) {
                $gFails = 0;
                $gWindow = $now;
            }
            $gFails++;
            if ($gFails >= 100) {
                $gLock = $now + 300;
                $gFails = 0;
                $gWindow = $now;
            }
            setting_set($gKey, $gFails . ':' . $gLock . ':' . $gWindow);
        }
    } finally {
        if ($locked) {
            try {
                scalar("SELECT RELEASE_LOCK('sb_wp_throttle')");
            } catch (Throwable $e) {
            }
        }
    }
}

/** پاک‌کردن شمارنده‌های این آی‌پی و سراسری پس از موفقیت. */
function web_panel_throttle_clear(string $bucket): void
{
    setting_set(web_panel_throttle_key($bucket, hash('sha256', web_panel_client_ip())), '0:0:0');
    setting_set(web_panel_throttle_key($bucket, 'global'), '0:0:0');
}

/** اثر انگشت اطلاعات ورود فعلی؛ با تغییر رمز/نام کاربری عوض می‌شود و نشست‌های قبلی باطل می‌شوند. */
function web_panel_cred_fingerprint(): string
{
    return hash('sha256', (string) setting_get('web_panel_user', '') . '|' . (string) setting_get('web_panel_hash', ''));
}

/** ورود: کاربر و رمز را بررسی می‌کند و تلاش‌های ناموفق را محدود می‌کند. */
function web_panel_login(string $user, string $pass): bool
{
    if (!web_panel_is_active()) {
        return false;
    }
    // قفل قدیمیِ سراسری (نسخه‌های قبل) تا انقضایش محترم شمرده می‌شود، ولی دیگر ساخته نمی‌شود.
    if (time() < (int) setting_get('web_panel_lock_until', '0') || web_panel_throttle_locked('login')) {
        return false;
    }
    $okUser = hash_equals((string) setting_get('web_panel_user', ''), $user);
    $okPass = password_verify($pass, (string) setting_get('web_panel_hash', ''));
    if ($okUser && $okPass) {
        web_panel_throttle_clear('login');
        setting_set('web_panel_fail_count', '0');
        setting_set('web_panel_lock_until', '0');
        return true;
    }
    web_panel_throttle_fail('login');
    return false;
}
