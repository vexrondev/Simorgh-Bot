<?php
/** بارگذاری بخش‌های برنامه به ترتیب وابستگی آن‌ها. */
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/telegram.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/pasarguard.php';
require_once __DIR__ . '/nx.php';
require_once __DIR__ . '/resellers.php';
require_once __DIR__ . '/panel_wizard.php';
require_once __DIR__ . '/panel_manage.php';
require_once __DIR__ . '/web_panel.php';
require_once __DIR__ . '/updater.php';
require_once __DIR__ . '/gateway.php';
require_once __DIR__ . '/bot.php';
require_once __DIR__ . '/admin.php';
require_once __DIR__ . '/miniapi.php';

// ارتقای خودکار پایگاه‌داده برای نصب‌های قبلی؛ برای هر نسخه‌ی اسکیما فقط یک بار اجرا می‌شود.
// مهاجرت زیر قفل پایگاه‌داده اجرا می‌شود تا درخواست‌های هم‌زمان پس از به‌روزرسانی با هم تداخل نکنند.
$sbScript = basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
// نصب‌کننده و صفحه‌ی بررسی سلامت حتی با پایگاه‌داده‌ی خراب باید باز شوند تا مشکل دیده و رفع شود؛
// بقیه‌ی ورودی‌ها با اسکیمای ناقص ادامه نمی‌دهند.
$sbSoftLoader = in_array($sbScript, ['install.php', 'selftest.php'], true);
try {
    if (is_installed()) {
        // نبودن جدول settings بن‌بست نیست: یعنی اسکیما هنوز ساخته نشده و خود مهاجرت آن را می‌سازد.
        $sbVersion = '';
        try {
            $sbVersion = setting_get('schema_version', '');
        } catch (Throwable $e) {
            $sbVersion = '';
        }
        if ($sbVersion !== SB_SCHEMA_VERSION) {
            $locked = (int) scalar("SELECT GET_LOCK('simorgh_schema_migration', 10)") === 1;
            if (!$locked) {
                // قفل گرفته نشد؛ شاید درخواست دیگری همین حالا مهاجرت را تمام کرده باشد.
                try {
                    $sbVersion = setting_get('schema_version', '');
                } catch (Throwable $e) {
                    $sbVersion = '';
                }
                if ($sbVersion !== SB_SCHEMA_VERSION) {
                    throw new RuntimeException('به‌روزرسانی پایگاه‌داده در حال انجام است؛ لطفاً چند لحظه دیگر دوباره تلاش کنید.');
                }
            } else {
                try {
                    $sbVersion = '';
                    try {
                        $sbVersion = setting_get('schema_version', '');
                    } catch (Throwable $e) {
                        $sbVersion = '';
                    }
                    if ($sbVersion !== SB_SCHEMA_VERSION) {
                        install_schema(db()); // خودش schema_version و نتیجه‌ی قیدها را در settings ثبت می‌کند.
                    }
                } finally {
                    q("SELECT RELEASE_LOCK('simorgh_schema_migration')");
                }
            }
        }
        if (setting_get('nx_legacy_migrated', '') !== '1') {
            $locked = (int) scalar("SELECT GET_LOCK('simorgh_nx_legacy_migration', 5)") === 1;
            if ($locked) {
                try {
                    nx_migrate_legacy();
                } finally {
                    q("SELECT RELEASE_LOCK('simorgh_nx_legacy_migration')");
                }
            }
            // قفل مهاجرت قدیمی NX گرفته نشد یعنی درخواست دیگری در حال انجام آن است؛ ادامه بی‌خطر است.
        }
    }
} catch (Throwable $e) {
    error_log('[SimorghBot loader] ' . $e->getMessage());
    if (!$sbSoftLoader) {
        // ادامه با اسکیمای ناقص خرید و شارژ را خراب می‌کند؛ پاسخ 503 تمیز داده می‌شود
        // تا تلگرام/کرون بعداً دوباره تلاش کنند. ورودی API استثنا را به JSON تبدیل می‌کند.
        if ($sbScript === 'api.php' || PHP_SAPI === 'cli') {
            throw $e;
        }
        if (!headers_sent()) {
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            header('Retry-After: 60');
        }
        echo 'ربات موقتاً در دسترس نیست؛ لطفاً چند لحظه دیگر دوباره تلاش کنید.';
        exit;
    }
}
