<?php
/**
 * ورودی API مینی‌اپ.
 * مسیر مستقیم: api.php?r=me (بدون نیاز به بازنویسی .htaccess)؛
 * مسیر /api/me هم با قاعده‌ی .htaccess به همین فایل می‌رسد.
 * پاسخ همیشه JSON است؛ حتی اگر بارگذاری هسته خطا بدهد.
 */
declare(strict_types=1);

try {
    require_once __DIR__ . '/src/bootstrap.php';

    if (!is_installed()) {
        json_out(['ok' => false, 'error' => 'ربات هنوز نصب نشده است.'], 503);
    }

    $route = trim(is_string($_GET['r'] ?? null) ? $_GET['r'] : '', '/');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($route === 'health' && $method === 'GET') {
        json_out(['ok' => true, 'service' => 'SimorghBot Mini App']);
    }

    require_once __DIR__ . '/src/loader.php';
    miniapi_dispatch($route, $method);
} catch (RuntimeException $e) {
    // فقط خطای احراز هویت initData پاسخ 401 می‌گیرد؛ سایر خطاها پاسخ عمومی سرور دارند و جزئیات داخلی نمایش داده نمی‌شود.
    $authPrefixes = ['برای ورود، مینی‌اپ', 'امضای نامعتبر', 'نشست مینی‌اپ', 'اطلاعات کاربر نامعتبر', 'اطلاعات ورود معتبر نیست', 'نشست شما منقضی'];
    foreach ($authPrefixes as $prefix) {
        if (str_starts_with($e->getMessage(), $prefix) && function_exists('json_out')) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 401);
        }
    }
    error_log('[SimorghBot API] ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    // گزارش تلگرامی هم‌زمان در مسیر API انجام نمی‌شود؛ کندی تلگرام پاسخ JSON را از مهلت مینی‌اپ رد می‌کند.
    api_fail_json();
} catch (Throwable $e) {
    error_log('[SimorghBot API] ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    // گزارش تلگرامی هم‌زمان در مسیر API انجام نمی‌شود؛ کندی تلگرام پاسخ JSON را از مهلت مینی‌اپ رد می‌کند.
    api_fail_json();
}

/** پاسخ خطای JSON؛ حتی وقتی هسته بارگذاری نشده و json_out وجود ندارد. */
function api_fail_json(): void
{
    if (function_exists('json_out')) {
        json_out(['ok' => false, 'error' => 'خطایی در سرور رخ داد. لطفاً دوباره تلاش کنید.'], 500);
    }
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'error' => 'خطایی در سرور رخ داد. لطفاً دوباره تلاش کنید.'], JSON_UNESCAPED_UNICODE);
    exit;
}
