<?php
/**
 * بازگشت کاربر از درگاه زرین‌پال؛ هر پرداخت فقط یک بار تأیید و کیف پول فقط یک بار شارژ می‌شود.
 */
declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

$authority = trim(is_string($_GET['Authority'] ?? null) ? $_GET['Authority'] : '');
$status = is_string($_GET['Status'] ?? null) ? $_GET['Status'] : '';
$row = is_installed() && $authority !== ''
    ? one('SELECT * FROM gateway_payments WHERE authority = ?', [$authority])
    : null;

// درخواست بدون شناسه‌ی معتبر نباید باعث بارگذاری کامل ربات یا مهاجرت پایگاه‌داده شود.
if ($row !== null) {
    require_once __DIR__ . '/src/loader.php';
}

$ok = false;
$text = 'اطلاعات این پرداخت معتبر نیست. اگر مبلغی از حساب شما کسر شده است، با پشتیبانی تماس بگیرید.';

if ($row !== null) {
    if ($row['status'] === 'paid') {
        $ok = true;
        $text = 'این پرداخت قبلاً ثبت شده و مبلغ آن به کیف پول شما اضافه شده است.';
    } elseif (in_array($row['status'], ['pending', 'verifying', 'cancelled', 'failed'], true) && $status === 'OK') {
        // نخستین بازگشت، پرداخت را وارد مرحله‌ی بررسی می‌کند؛ بازگشت تکراری می‌تواند
        // تسویه‌ی ناتمام را بدون شارژ دوباره ادامه دهد.
        // اگر کاربر پس از لغو درخواست در مینی‌اپ پرداخت کرده باشد، چون مبلغ کسر شده است پرداخت تأیید و کیف پول شارژ می‌شود.
        // پرداخت ناموفقِ قبلی هم دوباره بررسی می‌شود تا یک خطای گذرا آن را برای همیشه از دست ندهد.
        $claim = q("UPDATE gateway_payments SET status = 'verifying' WHERE authority = ? AND status IN ('pending', 'cancelled', 'failed')", [$authority]);
        if ($claim->rowCount() === 1 || $row['status'] === 'verifying') {
            $verify = zarinpal_verify_result($authority, (int) $row['amount']);
            if ($verify['state'] === 'paid') {
                if (approve_online_charge((string) $row['charge_id'], $authority, (string) $verify['ref'])) {
                    $ok = true;
                    $text = 'پرداخت شما تأیید شد و مبلغ به کیف پولتان اضافه شد.';
                } else {
                    // اگر ثبت موجودی با خطا روبه‌رو شود، پرداخت در وضعیت بررسی می‌ماند تا دستی رسیدگی شود؛
                    // موفقیت پرداخت پیش از افزایش واقعی موجودی اعلام نمی‌شود.
                    error_log('[SimorghBot Zarinpal] verified payment could not be settled: ' . $authority);
                    $text = 'پرداخت شما در زرین‌پال تأیید شده، اما افزودن مبلغ به کیف پول موقتاً انجام نشد. لطفاً کد پیگیری پرداخت را برای پشتیبانی ارسال کنید تا مبلغ دستی ثبت شود.';
                }
            } elseif ($verify['state'] === 'unpaid') {
                q("UPDATE gateway_payments SET status = 'failed' WHERE authority = ? AND status = 'verifying'", [$authority]);
                $text = 'پرداخت تأیید نشد. اگر مبلغی از حساب شما کسر شده است، کد پیگیری را برای پشتیبانی ارسال کنید.';
            } else {
                // در خطای گذرا، مثل قطعی شبکه یا مشکل تنظیمات مرچنت، پرداخت ناموفق ثبت نمی‌شود
                // و با باز کردن دوباره‌ی همین صفحه، بررسی آن از سر گرفته می‌شود.
                error_log('[SimorghBot Zarinpal] verify temporarily failed (code ' . $verify['code'] . '): ' . $authority);
                $text = 'بررسی پرداخت موقتاً انجام نشد. اگر مبلغی کسر شده است، چند دقیقه دیگر همین صفحه را دوباره باز کنید؛ پرداخت شما از بین نمی‌رود.';
            }
        } else {
            // بازگشت هم‌زمان دیگری در حال بررسی پرداخت است؛ وضعیت تازه خوانده می‌شود.
            $fresh = one('SELECT status FROM gateway_payments WHERE authority = ?', [$authority]);
            if (($fresh['status'] ?? '') === 'paid') {
                $ok = true;
                $text = 'این پرداخت قبلاً ثبت شده و مبلغ آن به کیف پول شما اضافه شده است.';
            } elseif (($fresh['status'] ?? '') === 'verifying') {
                $text = 'پرداخت شما در حال بررسی نهایی است. اگر مبلغ کسر شده است، چند لحظه صبر کنید و موجودی کیف پول را در ربات بررسی کنید؛ اگر مبلغ اضافه نشده بود، با پشتیبانی تماس بگیرید.';
            }
        }
    } elseif ($row['status'] === 'pending' && $status !== 'OK') {
        q("UPDATE gateway_payments SET status = 'cancelled' WHERE authority = ? AND status = 'pending'", [$authority]);
        q("UPDATE wallet_charges SET status = 'cancelled' WHERE id = ? AND status = 'waiting'", [(string) $row['charge_id']]);
        $text = 'پرداخت را لغو کردید و مبلغی از حساب شما کسر نشد.';
    } elseif ($row['status'] === 'verifying') {
        $text = 'پرداخت شما در حال بررسی نهایی است. اگر مبلغ کسر شده است، چند لحظه صبر کنید و موجودی کیف پول را در ربات بررسی کنید؛ اگر مبلغ اضافه نشده بود، با پشتیبانی تماس بگیرید.';
    }
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
echo '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="UTF-8">'
    . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>نتیجه‌ی پرداخت</title>'
    . '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0f1115;color:#eceef3;'
    . 'font-family:Tahoma,system-ui,sans-serif;padding:24px}.box{max-width:420px;text-align:center;background:#171a21;'
    . 'border:1px solid #262b36;border-radius:16px;padding:28px}.ok{color:#3ccf8e}.bad{color:#ef5b5b}'
    . 'p{line-height:2;margin:10px 0}</style></head><body><div class="box">'
    . '<h2 class="' . ($ok ? 'ok' : 'bad') . '">' . ($ok ? 'پرداخت موفق' : 'پرداخت ناموفق') . '</h2>'
    . '<p>' . h($text) . '</p><p>حالا می‌توانید به ربات در تلگرام برگردید.</p></div></body></html>';
