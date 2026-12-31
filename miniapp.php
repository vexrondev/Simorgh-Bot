<?php
/** صفحه‌ی مینی‌اپ فارسی. نام کاربری ربات از تنظیمات جایگزین می‌شود. */
declare(strict_types=1);

try {
    require __DIR__ . '/src/loader.php';
    $html = (string) file_get_contents(__DIR__ . '/miniapp.html');
    // برای نمایش صفحه هرگز به تلگرام درخواست زده نمی‌شود؛ فقط تنظیمات خوانده می‌شود.
    $username = (string) (cfg('bot_username') ?: setting_get('bot_username', ''));
    $brand = brand_config();
    $animHtml = '';
    if ($brand['show_progress']) {
        $animHtml = match ($brand['animation']) {
            'spinner' => '<span class="spin"></span>',
            'pulse' => '<span class="pulse"></span>',
            'bar' => '<span class="bar"><i></i></span>',
            default => '<span class="dot"></span><span class="dot"></span><span class="dot"></span>',
        };
    }
    $themeClass = $brand['theme'] === 'light' ? 'light' : ($brand['theme'] === 'auto' ? 'auto' : '');
    $html = str_replace(
        ['__BOT_USERNAME__', '__STORE_NAME__', '__BRAND_LOGO_SRC__', '__BRAND_TITLE__', '__BRAND_SUBTITLE__', '__BRAND_ANIM_HTML__', '__BRAND_THEME_CLASS__', '__BRAND_MIN_SPLASH__'],
        [h($username), h(store_name()), h(brand_logo_data_uri()), h($brand['title']), h($brand['subtitle']), $animHtml, $themeClass, (string) (int) $brand['min_splash']],
        $html
    );
} catch (Throwable $e) {
    error_log('[SimorghBot miniapp] ' . $e->getMessage());
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>مینی‌اپ</title></head>'
        . '<body style="font-family:sans-serif;background:#0a0f1b;color:#e2e8f0;text-align:center;padding:48px 20px">'
        . '<p>فروشگاه موقتاً در دسترس نیست؛ کمی بعد دوباره تلاش کنید.</p></body></html>';
    exit;
}

header('Content-Type: text/html; charset=utf-8');
// no-store تا WebView تلگرام نسخه‌ی قدیمی صفحه را نگه ندارد.
header('Cache-Control: no-store, no-cache, must-revalidate');
header("Content-Security-Policy: frame-ancestors 'self' https://web.telegram.org https://telegram.org https://*.telegram.org");
echo $html;
