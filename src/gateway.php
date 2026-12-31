<?php
/**
 * درگاه پرداخت زرین‌پال، نسخه‌ی ۴ API. مبلغ‌ها در ربات تومان و در API زرین‌پال ریال هستند.
 */
declare(strict_types=1);

const ZARIN_REQUEST_URL = 'https://api.zarinpal.com/pg/v4/payment/request.json';
const ZARIN_VERIFY_URL = 'https://api.zarinpal.com/pg/v4/payment/verify.json';
const ZARIN_START_URL = 'https://www.zarinpal.com/pg/StartPay/';

/** بررسی فعال و کامل بودن تنظیمات درگاه. */
function zarinpal_ready(): bool
{
    return setting_get('zarin_enabled', '0') === '1'
        && setting_get('zarin_merchant', '') !== ''
        && (string) cfg('webapp_url', '') !== '';
}

function zarinpal_post(string $url, array $payload): array
{
    return zarinpal_post_detailed($url, $payload)['data'];
}

/** پاسخ درگاه با تفکیک خطای گذرا، مثل قطعی شبکه یا پاسخ خراب، از «پرداخت انجام نشده». */
function zarinpal_post_detailed(string $url, array $payload): array
{
    if (!function_exists('curl_init')) {
        return ['data' => [], 'transport_error' => true];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
    ]);
    $raw = curl_exec($ch);
    $curlError = curl_errno($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data) || $curlError !== 0 || $httpCode >= 500) {
        return ['data' => is_array($data) ? $data : [], 'transport_error' => true];
    }
    return ['data' => $data, 'transport_error' => false];
}

/** درخواست پرداخت تازه می‌سازد و آدرس صفحه‌ی پرداخت را برمی‌گرداند؛ اگر ساخت آن ناموفق باشد null است. */
function zarinpal_start(int $uid, int $toman, string $chargeId): ?string
{
    if (!zarinpal_ready() || $toman < 1000 || $toman > 100000000) {
        return null;
    }
    $callback = rtrim((string) cfg('webapp_url'), '/') . '/zarinpal.php';
    $r = zarinpal_post(ZARIN_REQUEST_URL, [
        'merchant_id' => setting_get('zarin_merchant'),
        'amount' => $toman * 10,
        'callback_url' => $callback,
        'description' => 'شارژ کیف پول',
    ]);
    $authority = (string) ($r['data']['authority'] ?? '');
    if ((int) ($r['data']['code'] ?? 0) !== 100 || $authority === '') {
        return null;
    }
    try {
        // لینک‌های قبلی همین درخواست کنار گذاشته می‌شوند؛ با این حال اگر کاربر با لینک قدیمی پرداخت کرده باشد،
        // بازگشت آن هنوز قابل تأیید است و مبلغ به کیف پول اضافه می‌شود.
        q("UPDATE gateway_payments SET status = 'cancelled' WHERE charge_id = ? AND status = 'pending'", [$chargeId]);
        q('INSERT INTO gateway_payments (authority, user_id, charge_id, amount, status, created_at)
           VALUES (?, ?, ?, ?, ?, ?)', [$authority, $uid, $chargeId, $toman, 'pending', now()]);
    } catch (Throwable $e) {
        error_log('[SimorghBot Zarinpal] start failed: ' . $e->getMessage());
        return null;
    }
    return ZARIN_START_URL . $authority;
}

/** تأیید پرداخت نزد زرین‌پال و برگرداندن کد پیگیری، یا null در صورت ناموفق بودن. */
function zarinpal_verify(string $authority, int $toman): ?string
{
    $result = zarinpal_verify_result($authority, $toman);
    return $result['state'] === 'paid' ? $result['ref'] : null;
}

/**
 * نتیجه‌ی دقیق تأیید پرداخت: paid یعنی پرداخت موفق، unpaid یعنی پرداخت قطعی انجام نشده و error یعنی خطای موقت یا تنظیمات.
 * خطای شبکه و پاسخ نامعتبر نباید پرداخت موفق را برای همیشه ناموفق ثبت کند.
 */
function zarinpal_verify_result(string $authority, int $toman): array
{
    $response = zarinpal_post_detailed(ZARIN_VERIFY_URL, [
        'merchant_id' => setting_get('zarin_merchant'),
        'amount' => $toman * 10,
        'authority' => $authority,
    ]);
    $r = $response['data'];
    $code = (int) ($r['data']['code'] ?? ($r['errors']['code'] ?? 0));
    if ($code === 100 || $code === 101) {
        return ['state' => 'paid', 'ref' => (string) ($r['data']['ref_id'] ?? '0'), 'code' => $code];
    }
    if (!$response['transport_error'] && in_array($code, [-21, -22, -51], true)) {
        return ['state' => 'unpaid', 'ref' => null, 'code' => $code];
    }
    return ['state' => 'error', 'ref' => null, 'code' => $code];
}
