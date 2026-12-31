<?php
/**
 * اجرای کارهای زمان‌بندی‌شده‌ی ربات؛ در cPanel برای اجرای هر دقیقه تنظیم می‌شود.
 */
declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');
if (!is_installed()) {
    http_response_code(503);
    echo 'not installed';
    exit;
}
// حین به‌روزرسانی داخلی کرون اجرا نمی‌شود؛ اجرای بعدی (یک دقیقه بعد) کارها را ادامه می‌دهد.
// پرچم کهنه‌ی بیش از ۱۵ دقیقه نادیده گرفته می‌شود.
$maintenanceFlag = SB_ROOT . '/storage/update/maintenance.flag';
if (is_file($maintenanceFlag) && (int) @filemtime($maintenanceFlag) > time() - 900) {
    http_response_code(503);
    echo 'maintenance';
    exit;
}

$key = is_string($_GET['key'] ?? null) ? $_GET['key'] : '';
try {
    $real = (string) setting_get('cron_key', '');
} catch (Throwable $e) {
    // اسکیما هنوز مهاجرت نشده (مثلاً جدول settings نیست)؛ اول مهاجرت اجرا می‌شود، بعد کلید خوانده می‌شود.
    require_once __DIR__ . '/src/loader.php';
    try {
        $real = (string) setting_get('cron_key', '');
    } catch (Throwable $e2) {
        error_log('[SimorghBot cron] ' . $e2->getMessage());
        http_response_code(503);
        echo 'database unavailable';
        exit;
    }
}
if ($real === '' || !hash_equals($real, $key)) {
    http_response_code(403);
    echo 'forbidden';
    exit;
}

// فقط درخواست دارای کلید معتبر می‌تواند ماژول‌ها را بارگذاری و کارهای زمان‌بندی‌شده را اجرا کند.
require_once __DIR__ . '/src/loader.php';
if (!is_dir(SB_ROOT . '/storage')) {
    @mkdir(SB_ROOT . '/storage', 0700, true);
}

// بررسی سلامت اجرا؛ فقط ثبت می‌کند که سایت توانسته به خودش درخواست بفرستد.
if (isset($_GET['ping'])) {
    setting_set('ping_last', now());
    echo 'pong';
    exit;
}

// اگر رسیدی نزدیک موعد تأیید خودکار نباشد، اجرای پس‌زمینه لازم نیست.
function auto_confirm_due_soon(int $withinSeconds): bool
{
    $min = (int) setting_get('auto_confirm_min', '0');
    if ($min <= 0) {
        return false;
    }
    $next = scalar("SELECT MIN(receipt_at) FROM wallet_charges
                    WHERE status = 'waiting_admin' AND receipt_at IS NOT NULL");
    if (!is_string($next) || $next === '') {
        return false;
    }
    return strtotime($next) + $min * 60 <= time() + $withinSeconds;
}

// بررسی پس‌زمینه‌ی تأیید خودکار قفل جداگانه دارد تا کارهای عادی Cron، مثل ارسال همگانی،
// انقضا و پشتیبان‌گیری، پشت آن متوقف نشوند و فقط وقتی رسیدی نزدیک موعد است ادامه پیدا کند.
if (isset($_GET['auto'])) {
    $autoLock = fopen(SB_ROOT . '/storage/cron_auto.lock', 'c');
    if ($autoLock === false || !flock($autoLock, LOCK_EX | LOCK_NB)) {
        echo 'busy';
        exit;
    }
    ignore_user_abort(true);
    @set_time_limit(60);
    for ($i = 0; $i < 4; $i++) {
        auto_confirm_pass(true);
        setting_set('auto_run_last', now());
        if (!auto_confirm_waiting() || !auto_confirm_due_soon(10)) {
            break;
        }
        sleep(8);
    }
    $rekick = auto_confirm_waiting() && auto_confirm_due_soon(60);
    flock($autoLock, LOCK_UN);
    fclose($autoLock);
    if ($rekick) {
        auto_confirm_kick();
    }
    echo 'auto ok';
    exit;
}

// در هر لحظه فقط یک نمونه اجرا می‌شود تا صف ارسال همگانی دوبار فرستاده نشود.
$lock = fopen(SB_ROOT . '/storage/cron.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo 'busy';
    exit;
}

ignore_user_abort(true);
@set_time_limit(90);
$start = time();
$batches = 0;
// رسیدهای شارژ هر دقیقه برای تأیید خودکار بررسی می‌شوند، بدون اینکه به پیام تازه‌ی کاربر نیاز باشد؛
// اگر بررسی پس‌زمینه در حال اجرا باشد، اینجا دوباره آغاز نمی‌شود.
$autoLock = fopen(SB_ROOT . '/storage/cron_auto.lock', 'c');
if ($autoLock !== false && flock($autoLock, LOCK_EX | LOCK_NB)) {
    auto_confirm_pass(true);
    flock($autoLock, LOCK_UN);
    fclose($autoLock);
}
if (function_exists('expire_stale_pending')) {
    try { expire_stale_pending(); } catch (Throwable $e) { report_error('expire_stale_pending', $e->getMessage()); }
}
// یادآوری انقضا پیش از tickهای انقضا اجرا می‌شود تا نماینده‌ی تازه‌منقضی‌شده هم یادآوری روز پایان را بگیرد.
try { reseller_expiry_reminders(); } catch (Throwable $e) { report_error('reseller_expiry_reminders', $e->getMessage()); }
try { pg_expire_tick(); } catch (Throwable $e) { report_error('pasarguard_expiry', $e->getMessage()); }
try { nx_expire_tick(); } catch (Throwable $e) { report_error('nx_expiry', $e->getMessage()); }
setting_set('auto_run_last', now());
while (time() - $start < 50 && broadcast_tick(30)) {
    $batches++;
}
try {
    backup_maybe_run();
} catch (Throwable $e) {
    report_error('backup', $e->getMessage());
}
setting_set('cron_last', now());
echo 'ok ' . $batches;

flock($lock, LOCK_UN);
fclose($lock);

// ارسال همگانی هنوز تمام نشده است؛ اجرای بعدی از همین نقطه ادامه می‌دهد.
if (broadcast_pending()) {
    broadcast_chain();
}
