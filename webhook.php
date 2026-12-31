<?php
/**
 * دریافت آپدیت‌های تلگرام از طریق Webhook؛ آدرس این فایل هنگام نصب در تلگرام ثبت می‌شود.
 */
declare(strict_types=1);

// ابتدا فقط تنظیمات پایه خوانده می‌شود تا درخواست‌های ناشناس باعث اتصال به پایگاه‌داده
// یا مهاجرت خودکار نشوند.
require_once __DIR__ . '/src/bootstrap.php';

if (!is_installed()) {
    http_response_code(503);
    exit;
}

// فقط درخواست‌هایی پذیرفته می‌شوند که توکن محرمانه‌ی ثبت‌شده هنگام نصب را داشته باشند.
$expected = (string) cfg('webhook_secret', '');
$given = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
if ($expected === '' || !hash_equals($expected, $given)) {
    http_response_code(403);
    exit;
}

// حین به‌روزرسانی داخلی، آپدیت پردازش نمی‌شود و پاسخ 503 می‌گیرد تا تلگرام آن را دوباره بفرستد؛
// پرچم کهنه (بیش از ۱۵ دقیقه) نادیده گرفته می‌شود تا خرابی آپدیتر ربات را برای همیشه نگه ندارد.
$maintenanceFlag = SB_ROOT . '/storage/update/maintenance.flag';
if (is_file($maintenanceFlag) && (int) @filemtime($maintenanceFlag) > time() - 900) {
    http_response_code(503);
    header('Retry-After: 60');
    exit;
}

require_once __DIR__ . '/src/loader.php';

$update = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($update)) {
    http_response_code(200);
    echo 'ok';
    exit;
}
// آپدیت بدون شناسه‌ی معتبر قابل پردازش امن نیست و نادیده گرفته می‌شود؛
// پاسخ موفق داده می‌شود تا تلگرام آن را بی‌نهایت دوباره نفرستد.
$updateId = $update['update_id'] ?? null;
if (!is_int($updateId) || $updateId <= 0) {
    http_response_code(200);
    echo 'ok';
    exit;
}
// تحویل دوباره‌ی یک آپدیت توسط تلگرام نباید خرید، شارژ یا تیکت را تکرار کند.
if (function_exists('update_claim') && !update_claim($updateId)) {
    http_response_code(200);
    echo 'ok';
    exit;
}
try {
    handle_update($update);
} catch (Throwable $e) {
    error_log('[SimorghBot webhook] update ' . $updateId . ': ' . $e->getMessage());
    // ثبت آپدیت آزاد می‌شود و پاسخ خطا داده می‌شود تا تلگرام دوباره بفرستد و پیام کاربر گم نشود.
    try {
        q('DELETE FROM processed_updates WHERE update_id = ?', [$updateId]);
    } catch (Throwable $releaseError) {
        error_log('[SimorghBot webhook] release claim: ' . $releaseError->getMessage());
    }
    http_response_code(503);
    header('Retry-After: 30');
    exit;
}
http_response_code(200);
echo 'ok';
