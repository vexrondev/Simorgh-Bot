<?php
/**
 * API مینی‌اپ. همه‌ی مسیرها با امضای initData تلگرام احراز هویت می‌شوند
 * و قوانین مالی را از domain.php می‌گیرند (هیچ قانونی دوباره نوشته نشده است).
 */
declare(strict_types=1);

const MINIAPI_INITDATA_MAX_AGE = 900;      // ۱۵ دقیقه؛ نشست ذخیره‌شده برای ادامه‌ی کار کافی است.
const MINIAPI_SESSION_TTL = 7 * 86400;     // نشست مینی‌اپ حداکثر ۷ روز.
const MINIAPI_MAX_CHARGE = 100000000;     // سقف مبلغ شارژ (تومان).
const MINIAPI_MAX_PENDING_CHARGES = 5;
const MINIAPI_MAX_OPEN_TICKETS = 5;

/** مقدار اسکالر را رشته می‌کند؛ آرایه/آبجکت ورودی کاربر هشدار PHP نمی‌سازد. */
function miniapi_str($value): string
{
    return is_scalar($value) ? (string) $value : '';
}

/**
 * امضای initData را بررسی می‌کند و [کاربر, auth_date] برمی‌گرداند.
 * تازگی جداگانه سنجیده می‌شود تا initData قدیمیِ همان کاربر، نشست معتبرش را باطل نکند.
 */
function miniapi_verify_init_data_hmac(string $initData): array
{
    if ($initData === '') {
        throw new RuntimeException('برای ورود، مینی‌اپ را از داخل ربات و با دکمه‌ی «ورود به مینی‌اپ» باز کنید.');
    }
    // اگر هدر به‌خاطر نویسه‌های غیرلاتین به‌صورت percent-encoded رسیده باشد، اول باز می‌شود.
    if (!str_contains($initData, '&') && str_contains($initData, '%26')) {
        $initData = rawurldecode($initData);
    }
    parse_str($initData, $data);
    $hash = miniapi_str($data['hash'] ?? '');
    unset($data['hash']);
    if ($hash === '') {
        throw new RuntimeException('اطلاعات ورود معتبر نیست؛ مینی‌اپ را دوباره از داخل ربات باز کنید.');
    }
    ksort($data);
    $pairs = [];
    foreach ($data as $k => $v) {
        if (!is_scalar($v)) {
            throw new RuntimeException('اطلاعات ورود معتبر نیست؛ مینی‌اپ را دوباره از داخل ربات باز کنید.');
        }
        $pairs[] = $k . '=' . $v;
    }
    $secret = hash_hmac('sha256', (string) cfg('bot_token'), 'WebAppData', true);
    $calc = hash_hmac('sha256', implode("\n", $pairs), $secret);
    if (!hash_equals($calc, $hash)) {
        throw new RuntimeException('اطلاعات ورود معتبر نیست؛ مینی‌اپ را دوباره از داخل ربات باز کنید.');
    }
    $user = json_decode(miniapi_str($data['user'] ?? ''), true);
    if (!is_array($user) || !isset($user['id']) || (int) $user['id'] <= 0) {
        throw new RuntimeException('اطلاعات ورود معتبر نیست؛ مینی‌اپ را دوباره از داخل ربات باز کنید.');
    }
    return [$user, (int) miniapi_str($data['auth_date'] ?? '0')];
}

/** امضای initData تلگرام را بررسی و کاربر را برمی‌گرداند (حداکثر ۱۵ دقیقه تازگی). */
function verify_init_data(string $initData): array
{
    [$user, $authDate] = miniapi_verify_init_data_hmac($initData);
    if ($authDate <= 0 || $authDate > time() + 30 || time() - $authDate > MINIAPI_INITDATA_MAX_AGE) {
        throw new RuntimeException('نشست شما منقضی شده است؛ مینی‌اپ را دوباره از داخل ربات باز کنید.');
    }
    return $user;
}

/**
 * محدودیت نرخ per-user با شمارنده‌ی اتمیک در جدول settings.
 * مقدار: "window_start:count"؛ به‌روزرسانی تک‌خطی MySQL است تا درخواست هم‌زمان دورش نزند.
 */
function miniapi_rate_limit(int $uid, string $bucket, int $limit, int $windowSeconds): void
{
    $now = time();
    $key = 'rl:' . $uid . ':' . $bucket;
    q('INSERT INTO settings (k, v) VALUES (?, ?)
       ON DUPLICATE KEY UPDATE v = IF(CAST(SUBSTRING_INDEX(v, \':\', 1) AS UNSIGNED) <= ?,
           ?, CONCAT(SUBSTRING_INDEX(v, \':\', 1), \':\', CAST(SUBSTRING_INDEX(v, \':\', -1) AS UNSIGNED) + 1))',
        [$key, $now . ':1', $now - $windowSeconds, $now . ':1']);
    $parts = explode(':', setting_get($key, '0:0'));
    if ((int) ($parts[1] ?? 0) > $limit) {
        json_out(['ok' => false, 'error' => 'درخواست‌های زیادی فرستاده‌اید؛ چند دقیقه صبر کنید و دوباره تلاش کنید.'], 429);
    }
}

/**
 * کلید idempotency اختیاری (بدنه یا هدر). اگر قبلاً با همین کلید موفق شده‌ایم،
 * همان پاسخ قبلی برگردانده می‌شود؛ اگر در حال انجام است 409 می‌گیرد.
 * خروجی: کلید ذخیره‌سازی برای miniapi_idem_finish/release یا null اگر کلیدی نیست.
 */
function miniapi_idem_claim(int $uid, string $route): ?string
{
    $key = miniapi_str(miniapi_body()['idempotency_key'] ?? ($_SERVER['HTTP_X_IDEMPOTENCY_KEY'] ?? ''));
    if ($key === '') {
        return null;
    }
    if (preg_match('/^[A-Za-z0-9_-]{8,80}$/', $key) !== 1) {
        json_out(['ok' => false, 'error' => 'درخواست نامعتبر است؛ صفحه را تازه‌سازی کنید و دوباره تلاش کنید.'], 400);
    }
    $storeKey = 'idem:' . $uid . ':' . $route . ':' . hash('sha256', $key);
    $st = q('INSERT IGNORE INTO settings (k, v) VALUES (?, ?)', [$storeKey, 'pending:' . time()]);
    if ($st->rowCount() === 1) {
        return $storeKey;
    }
    $existing = setting_get($storeKey, '');
    if (str_starts_with($existing, 'done:')) {
        $result = json_decode(substr($existing, 5), true);
        if (is_array($result)) {
            json_out($result);
        }
    }
    // درخواست قبلی بیش از ۲ دقیقه در حالت pending مانده (کرش/قطع)؛ قابل تصاحب دوباره است.
    if (str_starts_with($existing, 'pending:') && (int) substr($existing, 8) < time() - 120) {
        $st = q('UPDATE settings SET v = ? WHERE k = ? AND v = ?', ['pending:' . time(), $storeKey, $existing]);
        if ($st->rowCount() === 1) {
            return $storeKey;
        }
    }
    json_out(['ok' => false, 'error' => 'این درخواست در حال انجام است؛ چند لحظه صبر کنید.'], 409);
}

/** نتیجه‌ی موفق را برای replay ذخیره و پاسخ را ارسال می‌کند. */
function miniapi_idem_finish(?string $storeKey, array $result): void
{
    if ($storeKey !== null) {
        setting_set($storeKey, 'done:' . (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
    json_out($result);
}

/** آزادکردن ادعای idempotency پس از خطای قابل تلاش مجدد. */
function miniapi_idem_release(?string $storeKey): void
{
    if ($storeKey !== null) {
        q("DELETE FROM settings WHERE k = ? AND v LIKE 'pending:%'", [$storeKey]);
    }
}

/** مبلغ شارژ از بدنه؛ فقط رقم، با سقف. null یعنی نامعتبر. */
function miniapi_charge_amount(): ?int
{
    $raw = str_replace([',', '٬', ' '], '', normalize_digits(miniapi_str(miniapi_body()['amount'] ?? '')));
    if ($raw === '' || !ctype_digit($raw) || strlen(ltrim($raw, '0')) > 10) {
        return null;
    }
    $amount = (int) $raw;
    return $amount >= 1000 && $amount <= MINIAPI_MAX_CHARGE ? $amount : null;
}

/** سقف شارژهای در انتظار هر کاربر. */
function miniapi_pending_charge_guard(int $uid): void
{
    $pending = (int) scalar("SELECT COUNT(*) FROM wallet_charges WHERE user_id = ? AND status IN ('waiting', 'waiting_admin')", [$uid]);
    if ($pending >= MINIAPI_MAX_PENDING_CHARGES) {
        json_out(['ok' => false, 'error' => 'چند درخواست شارژ پرداخت‌نشده دارید؛ اول آن‌ها را پرداخت یا لغو کنید.'], 429);
    }
}

/**
 * عضویت در کانال‌های اجباری با کش کوتاه.
 * خروجی: true/false، یا null اگر تلگرام پاسخ نداد (خطای موقت، نه عدم عضویت).
 */
function miniapi_is_member(int $uid): ?bool
{
    $channels = rows('SELECT channel FROM force_join ORDER BY id');
    if ($channels === []) {
        return true;
    }
    if ((int) setting_get('member_ok_' . $uid, '0') > time() - 600) {
        return true;
    }
    if ((int) setting_get('member_no_' . $uid, '0') > time() - 60) {
        return false;
    }
    foreach ($channels as $row) {
        $chat = trim((string) $row['channel']);
        if (strpos($chat, 'https://t.me/') === 0) {
            $chat = '@' . trim(substr($chat, strlen('https://t.me/')), '/');
        }
        if ($chat !== '' && $chat[0] !== '@' && !ctype_digit(ltrim($chat, '-'))) {
            $chat = '@' . $chat;
        }
        if ($chat === '') {
            continue;
        }
        $r = tg('getChatMember', ['chat_id' => $chat, 'user_id' => $uid]);
        if (empty($r['ok'])) {
            return null;
        }
        $status = (string) ($r['result']['status'] ?? '');
        $member = in_array($status, ['creator', 'administrator', 'member'], true)
            || ($status === 'restricted' && !empty($r['result']['is_member']));
        if (!$member) {
            setting_set('member_no_' . $uid, (string) time());
            return false;
        }
    }
    setting_set('member_ok_' . $uid, (string) time());
    return true;
}

/** شیوه‌ی مؤثر نام کاربری محصول؛ محصول تحویل دستی نام نمایندگی ندارد و تصادفی حساب می‌شود. */
function miniapi_username_mode(array $product): string
{
    if ((int) ($product['nx_enabled'] ?? 0) !== 1 && (int) ($product['pg_enabled'] ?? 0) !== 1) {
        return 'random';
    }
    $mode = (string) ($product['username_mode'] ?? 'random');
    return in_array($mode, ['random', 'customer', 'choice'], true) ? $mode : 'random';
}

/** نام انتخابی مشتری از بدنه؛ هر دو نام فیلد پذیرفته می‌شود. */
function miniapi_chosen_username_input(): string
{
    $body = miniapi_body();
    return trim(miniapi_str($body['username'] ?? ($body['chosen_username'] ?? '')));
}

/**
 * نام انتخابی را بر اساس شیوه‌ی محصول پیش از پرداخت قطعی می‌کند.
 * خروجی موفق: chosen (خالی یعنی تصادفی). نام گرفته‌شده یا نامعتبر پیش از کسر پول خطا می‌دهد
 * تا مشتری همان‌جا نام را اصلاح کند و سفارش/پرداختش از دست نرود.
 */
function miniapi_resolve_chosen_username(array $product, int $uid, string $raw): array
{
    $mode = miniapi_username_mode($product);
    $chosen = trim($raw);
    if ($mode === 'random' || ($mode === 'choice' && $chosen === '')) {
        return ['chosen' => ''];
    }
    if ($chosen === '') {
        return ['error' => 'نام کاربری دلخواه را وارد کنید.', 'code' => 'username_invalid', 'status' => 400];
    }
    $err = reseller_username_validate($chosen);
    if ($err !== '') {
        return ['error' => $err, 'code' => 'username_invalid', 'status' => 400];
    }
    // بررسی دوباره‌ی لحظه‌ی خرید روی پنل محصول؛ محدودیت نرخ جدا دارد تا بررسی
    // username/check (با محدودیت داخلی خودش) و این بررسی، سهمیه‌ی هم را مصرف نکنند.
    miniapi_rate_limit($uid, 'username_buy', 10, 600);
    $snap = order_snapshot_from_product($product);
    $check = reseller_username_available_on_panel(
        (string) $snap['kind'], (int) ($snap['panel_id'] ?? 0), $chosen);
    if (($check['available'] ?? null) === true) {
        return ['chosen' => $chosen];
    }
    if (($check['available'] ?? null) === false && !empty($check['ok'])) {
        return ['error' => 'این نام کاربری روی پنل گرفته شده است؛ نام دیگری انتخاب کنید.',
            'code' => 'username_taken', 'status' => 409];
    }
    return ['error' => (string) ($check['error'] ?? 'بررسی نام کاربری روی پنل انجام نشد؛ چند لحظه دیگر دوباره تلاش کنید.'),
        'code' => 'username_unavailable', 'status' => 503];
}

/** برچسب فارسی نوع نمایندگی. */
function miniapi_reseller_kind_label(string $kind): string
{
    if (function_exists('reseller_kind_label')) {
        $label = trim((string) reseller_kind_label($kind));
        if ($label !== '') {
            return $label;
        }
    }
    return $kind === 'nx' ? 'نکسورا / NX' : 'پاسارگارد';
}

/** برچسب فارسی وضعیت نمایندگی. */
function miniapi_reseller_status_label(array $row): string
{
    if (function_exists('reseller_status_label')) {
        $label = trim((string) reseller_status_label($row));
        if ($label !== '') {
            return $label;
        }
    }
    if ((int) ($row['suspended'] ?? 0) === 1) {
        return 'تعلیق‌شده';
    }
    $expires = trim((string) ($row['expires_at'] ?? ''));
    if ($expires !== '' && strtotime($expires) !== false && strtotime($expires) < time()
        && in_array((string) ($row['status'] ?? ''), ['delivered', 'active'], true)) {
        return 'منقضی‌شده';
    }
    return match ((string) ($row['status'] ?? '')) {
        'delivered', 'active' => 'فعال',
        'suspended' => 'تعلیق‌شده',
        'expired' => 'منقضی‌شده',
        'creating' => 'در حال ساخت',
        'error', 'failed' => 'ساخت ناموفق',
        default => (string) ($row['status'] ?? '') !== '' ? (string) $row['status'] : 'نامشخص',
    };
}

/** آدرس ورود پنل نماینده از ردیف نماینده یا پنل متصل آن. */
function miniapi_reseller_panel_url(string $kind, array $row): string
{
    $url = trim((string) ($row['panel_url'] ?? ''));
    if ($url !== '') {
        return $url;
    }
    $panelId = (int) ($row['panel_id'] ?? 0);
    $panel = null;
    if ($kind === 'nx' && $panelId > 0 && function_exists('nx_panel')) {
        $panel = nx_panel($panelId);
    } elseif ($kind === 'pg' && function_exists('pg_panel_by_id')) {
        $panel = $panelId > 0 ? pg_panel_by_id($panelId)
            : (function_exists('pg_default_panel') ? pg_default_panel() : null);
    }
    return is_array($panel) ? trim((string) ($panel['url'] ?? '')) : '';
}

/** اطلاعات نماینده برای پاسخ API؛ حجم‌ها بایت هستند. */
function miniapi_reseller_info(string $kind, array $row): array
{
    $limit = max(0, (int) ($row['data_limit'] ?? 0));
    $used = max(0, (int) ($row['used_traffic'] ?? 0));
    return [
        'kind' => $kind,
        'kind_label' => miniapi_reseller_kind_label($kind),
        'reseller_id' => (int) ($row['id'] ?? 0),
        'status' => (string) ($row['status'] ?? ''),
        'status_label' => miniapi_reseller_status_label($row),
        'expires_at' => $row['expires_at'] ?? null,
        'data_limit' => $limit,
        'used_traffic' => $used,
        'remaining_traffic' => $limit > 0 ? max(0, $limit - $used) : null,
        'max_users' => max(0, (int) ($row['max_users'] ?? 0)),
        'username' => (string) ($row['username'] ?? ''),
        'panel_url' => miniapi_reseller_panel_url($kind, $row),
    ];
}

/** نماینده‌ی متناظر سفارش یک پنل؛ null یعنی پنل دستی است یا مال این کاربر نیست. */
function miniapi_reseller_for_order(string $orderId, int $uid): ?array
{
    if ($orderId === '') {
        return null;
    }
    foreach (['nx' => 'nx_resellers', 'pg' => 'pg_resellers'] as $kind => $table) {
        $row = one('SELECT * FROM ' . $table . ' WHERE order_id = ?', [$orderId]);
        if ($row === null) {
            continue;
        }
        if (function_exists('reseller_get')) {
            $fresh = reseller_get($kind, (int) $row['id']);
            if (is_array($fresh)) {
                $row = array_merge($row, $fresh);
            }
        }
        if ((int) ($row['user_id'] ?? 0) !== $uid) {
            return null;
        }
        return ['kind' => $kind, 'row' => $row];
    }
    return null;
}

/**
 * نماینده‌ی درخواست تمدید از بدنه/پارامترها با بررسی مالکیت.
 * خطا مستقیم با پاسخ JSON برگردانده می‌شود.
 */
function miniapi_renew_reseller(int $uid): array
{
    $body = miniapi_body();
    $kind = miniapi_str($body['kind'] ?? ($_GET['kind'] ?? ''));
    $resellerId = (int) miniapi_str($body['reseller_id'] ?? ($_GET['reseller_id'] ?? '0'));
    if (!in_array($kind, ['nx', 'pg'], true) || $resellerId <= 0) {
        json_out(['ok' => false, 'error' => 'نمایندگی موردنظر برای تمدید مشخص نیست؛ از بخش «سرویس‌های من» دوباره شروع کنید.'], 400);
    }
    if (!function_exists('reseller_get')) {
        json_out(['ok' => false, 'error' => 'تمدید نمایندگی فعلاً در دسترس نیست؛ کمی بعد دوباره تلاش کنید.'], 503);
    }
    $row = reseller_get($kind, $resellerId);
    if (!is_array($row) || (int) ($row['user_id'] ?? 0) !== $uid) {
        json_out(['ok' => false, 'error' => 'این نمایندگی پیدا نشد؛ از بخش «سرویس‌های من» نمایندگی خودتان را انتخاب کنید.'], 404);
    }
    return ['kind' => $kind, 'reseller_id' => $resellerId, 'row' => $row];
}

/** محصولات فعال تمدید همین نوع و پنل. */
function miniapi_renew_products(string $kind, array $row): array
{
    if (!function_exists('reseller_renew_products')) {
        json_out(['ok' => false, 'error' => 'تمدید نمایندگی فعلاً در دسترس نیست؛ کمی بعد دوباره تلاش کنید.'], 503);
    }
    $panelId = (int) ($row['panel_id'] ?? 0);
    if ($kind === 'pg' && $panelId <= 0 && function_exists('pg_default_panel')) {
        $default = pg_default_panel();
        $panelId = is_array($default) ? (int) ($default['id'] ?? 0) : 0;
    }
    $products = reseller_renew_products($kind, $panelId);
    return is_array($products) ? array_values(array_filter($products, 'is_array')) : [];
}

/** محصول تمدید انتخاب‌شده؛ باید در فهرست محصولات تمدید همین نماینده باشد. */
function miniapi_renew_product(int $uid, array $ctx): array
{
    $productId = (int) miniapi_str(miniapi_body()['product_id'] ?? '0');
    $product = $productId > 0 ? product_by_id($productId) : null;
    if ($product === null || !plan_is_active((int) $product['plan'])) {
        json_out(['ok' => false, 'error' => 'این محصول تمدید دیگر در دسترس نیست؛ محصول دیگری انتخاب کنید.'], 404);
    }
    $inList = false;
    foreach (miniapi_renew_products($ctx['kind'], $ctx['row']) as $candidate) {
        if ((int) ($candidate['id'] ?? 0) === $productId) {
            $inList = true;
            break;
        }
    }
    if (!$inList) {
        json_out(['ok' => false, 'error' => 'این محصول برای تمدید این نمایندگی نیست؛ محصول تمدید همین نمایندگی را انتخاب کنید.'], 400);
    }
    $renew = ['kind' => $ctx['kind'], 'reseller_id' => $ctx['reseller_id']];
    $check = renew_order_validate($uid, $product, $renew);
    if ($check['error'] !== '') {
        json_out(['ok' => false, 'error' => $check['error']], 400);
    }
    return ['product' => $product, 'renew' => $renew];
}

/** مشخصات محصول تمدید برای پاسخ API. */
function miniapi_renew_product_info(array $product, string $kind): array
{
    $snap = order_snapshot_from_product($product);
    if ((string) $snap['kind'] === $kind) {
        $specs = ['data_gb' => (int) $snap['data_gb'], 'days' => (int) $snap['days'],
            'max_users' => (int) $snap['max_users']];
    } else {
        $prefix = $kind === 'nx' ? 'nx_' : 'pg_';
        $specs = [
            'data_gb' => (int) ($product['data_gb'] ?? $product[$prefix . 'data_gb'] ?? 0),
            'days' => (int) ($product['days'] ?? $product[$prefix . 'days'] ?? 0),
            'max_users' => (int) ($product['max_users'] ?? $product[$prefix . 'max_users'] ?? 0),
        ];
    }
    return [
        'id' => (int) $product['id'],
        'plan' => (int) ($product['plan'] ?? 0),
        'name' => (string) ($product['name'] ?? ''),
        'price' => (int) ($product['price'] ?? 0),
        'data_gb' => $specs['data_gb'],
        'days' => $specs['days'],
        'max_users' => $specs['max_users'],
    ];
}

function miniapi_dispatch(string $route, string $method): void
{
    if ($route === 'health') {
        json_out(['ok' => true, 'service' => 'SimorghBot Mini App']);
    }

    if ($route === 'auth' && $method === 'POST') {
        $token = miniapi_str(miniapi_body()['t'] ?? '');
        // اول فقط اعتبار توکن بررسی می‌شود؛ مصرف یک‌بارمصرف آن بعد از اعتبارسنجی initData است
        // تا خطای initData، لینک ورود سالم را نسوزاند.
        $loginUid = auth_verify('login', $token);
        if ($loginUid === null || get_user($loginUid) === null) {
            json_out(['ok' => false, 'error' => 'این لینک ورود دیگر معتبر نیست؛ از داخل ربات دوباره وارد شوید.'], 401);
        }
        // اگر initData هم آمده، باید متعلق به همان کاربر لینک ورود باشد.
        $init = miniapi_str($_SERVER['HTTP_X_TELEGRAM_INIT_DATA'] ?? '');
        if ($init !== '') {
            [$initUser] = miniapi_verify_init_data_hmac($init);
            if ((int) $initUser['id'] !== $loginUid) {
                json_out(['ok' => false, 'error' => 'این لینک ورود برای حساب دیگری است؛ از داخل ربات با حساب خودتان وارد شوید.'], 401);
            }
        }
        if (function_exists('auth_consume_login') && auth_consume_login($token) !== $loginUid) {
            json_out(['ok' => false, 'error' => 'این لینک ورود دیگر معتبر نیست؛ از داخل ربات دوباره وارد شوید.'], 401);
        }
        json_out(['ok' => true, 'session' => auth_sign('session', $loginUid, time() + MINIAPI_SESSION_TTL)]);
    }

    // هویت: initData معتبر و تازه بر نشست ذخیره‌شده مقدم است؛ ناسازگاری هویت رد می‌شود.
    $sessionUid = auth_verify('session', miniapi_str($_SERVER['HTTP_X_SESSION'] ?? ''));
    $init = miniapi_str($_SERVER['HTTP_X_TELEGRAM_INIT_DATA'] ?? '');
    $tgUser = null;
    if ($init !== '') {
        try {
            [$initUser, $authDate] = miniapi_verify_init_data_hmac($init);
        } catch (RuntimeException $e) {
            // نشست معتبر نباید به‌خاطر initData خراب/دست‌کاری‌شده از کار بیفتد؛
            // فقط ناسازگاری هویتِ initData معتبر رد می‌شود.
            if ($sessionUid === null) {
                throw $e;
            }
            error_log('[SimorghBot miniapi] initData نامعتبر با نشست معتبر نادیده گرفته شد.');
            $initUser = null;
            $authDate = 0;
        }
        if ($initUser !== null) {
        $initUid = (int) $initUser['id'];
        if ($sessionUid !== null && $sessionUid !== $initUid) {
            json_out(['ok' => false, 'error' => 'این نشست برای حساب دیگری است؛ دوباره وارد شوید.'], 401);
        }
        if ($authDate > 0 && $authDate <= time() + 30 && time() - $authDate <= MINIAPI_INITDATA_MAX_AGE) {
            $tgUser = $initUser;
        } elseif ($sessionUid === null) {
            json_out(['ok' => false, 'error' => 'نشست شما منقضی شده است؛ مینی‌اپ را دوباره از داخل ربات باز کنید.'], 401);
        }
        }
    }
    if ($tgUser === null) {
        if ($sessionUid === null) {
            // بدون initData و بدون نشست: همان پیام راهنمای ورود.
            verify_init_data('');
        }
        $known = get_user($sessionUid);
        if ($known === null) {
            json_out(['ok' => false, 'error' => 'نشست شما منقضی شده است؛ مینی‌اپ را دوباره از داخل ربات باز کنید.'], 401);
        }
        $tgUser = ['id' => $sessionUid, 'username' => (string) $known['username'], 'first_name' => (string) $known['first_name']];
    }
    $uid = (int) $tgUser['id'];
    upsert_user($uid, miniapi_str($tgUser['username'] ?? ''), miniapi_str($tgUser['first_name'] ?? ''));

    if ($route === 'logout' && $method === 'POST') {
        if (function_exists('auth_revoke_sessions')) {
            auth_revoke_sessions($uid);
        }
        json_out(['ok' => true, 'message' => 'از حساب خارج شدید.']);
    }

    // مسدود بودن کاربر و حالت تعمیرات در مینی‌اپ هم مثل ربات اعمال می‌شود (مدیران مستثنا هستند).
    if (!is_admin($uid)) {
        if (is_blocked($uid)) {
            json_out(['ok' => false, 'error' => 'حساب شما مسدود شده است و امکان خرید از فروشگاه را ندارید.'], 403);
        }
        if (!feature_on('bot_enabled')) {
            json_out(['ok' => false, 'error' => 'فروشگاه موقتاً در دسترس نیست؛ کمی بعد دوباره سر بزنید.'], 503);
        }
        $member = miniapi_is_member($uid);
        if ($member === null) {
            json_out(['ok' => false, 'error' => 'بررسی عضویت در کانال فعلاً ممکن نیست؛ کمی بعد دوباره تلاش کنید.'], 503);
        }
        if (!$member) {
            json_out(['ok' => false, 'error' => 'برای استفاده از فروشگاه، ابتدا در کانال‌های اجباری عضو شوید.'], 403);
        }
    }
    $user = get_user($uid);

    if ($route === 'me' && $method === 'GET') {
        json_out([
            'store_name' => store_name(),
            'test_enabled' => test_enabled(),
            'online_enabled' => zarinpal_ready(),
            'user_id' => $uid,
            'username' => (string) $user['username'],
            'first_name' => (string) $user['first_name'],
            'balance' => (int) $user['balance'],
            'referral_link' => referral_link($uid),
            'referral_count' => (int) scalar('SELECT COUNT(*) FROM referrals WHERE referrer_id = ?', [$uid]),
            'referral_reward_total' => (int) scalar('SELECT COALESCE(SUM(reward),0) FROM referrals WHERE referrer_id = ?', [$uid]),
        ]);
    }

    if ($route === 'avatar' && $method === 'GET') {
        miniapi_avatar($uid);
    }

    if ($route === 'transactions' && $method === 'GET') {
        json_out(['items' => miniapi_transactions($uid)]);
    }

    if ($route === 'panels' && $method === 'GET') {
        $panels = rows('SELECT id, title, details, status, created_at, order_id FROM panels WHERE user_id = ? ORDER BY id DESC', [$uid]);
        foreach ($panels as &$panel) {
            $orderId = (string) ($panel['order_id'] ?? '');
            unset($panel['order_id']);
            // پنل نمایندگی اطلاعات تازه‌ی نماینده را هم دارد؛ پنل دستی reseller ندارد.
            $panel['reseller'] = null;
            $reseller = miniapi_reseller_for_order($orderId, $uid);
            if ($reseller !== null) {
                $panel['reseller'] = miniapi_reseller_info($reseller['kind'], $reseller['row']);
            }
            // جزئیات ذخیره‌شده ماسک شده است؛ اطلاعات ورود نمایندگی هنگام نمایش افزوده می‌شود.
            if ($orderId !== '' && function_exists('reseller_credentials_for_order')) {
                $creds = reseller_credentials_for_order($orderId);
                $text = '';
                if (is_array($creds) && miniapi_str($creds['username'] ?? '') !== '') {
                    $text = 'نام کاربری نمایندگی: ' . miniapi_str($creds['username'])
                        . "\n" . 'رمز عبور نمایندگی: ' . miniapi_str($creds['password'] ?? '');
                } elseif (is_string($creds)) {
                    $text = $creds;
                }
                if ($text !== '' && strpos((string) $panel['details'], $text) === false) {
                    $panel['details'] = rtrim((string) $panel['details']) . "\n" . $text;
                }
            }
        }
        unset($panel);
        json_out(['panels' => $panels]);
    }

    if ($route === 'orders' && $method === 'GET') {
        json_out(['orders' => user_orders($uid, 50),
            'total' => (int) scalar('SELECT COUNT(*) FROM orders WHERE user_id = ?', [$uid])]);
    }

    if ($route === 'products' && $method === 'GET') {
        $plans = array_map(static fn(array $p): array => ['months' => (int) $p['months'],
            'label' => plan_title((int) $p['months'])], plan_durations(true));
        // فقط محصولاتِ پلن‌های فعال نمایش داده می‌شوند.
        $products = rows('SELECT p.id, p.plan, p.name, p.price, p.panel_limit, p.username_mode,
                p.nx_enabled, p.pg_enabled FROM products p
            INNER JOIN plan_durations d ON d.months = p.plan AND d.active = 1 ORDER BY p.plan, p.id');
        foreach ($products as &$product) {
            // شیوه‌ی مؤثر برگردانده می‌شود تا برای محصول دستی نام کاربری خواسته نشود.
            $product['username_mode'] = miniapi_username_mode($product);
            unset($product['nx_enabled'], $product['pg_enabled']);
        }
        unset($product);
        json_out(['products' => $products, 'plans' => $plans]);
    }

    if ($route === 'payment' && $method === 'GET') {
        json_out(payment_info());
    }

    if ($route === 'faqs' && $method === 'GET') {
        json_out(['faqs' => rows('SELECT id, question, answer FROM faqs WHERE active = 1 ORDER BY id')]);
    }

    if ($route === 'test' && $method === 'POST') {
        miniapi_rate_limit($uid, 'test', 5, 3600);
        $r = create_test_request($uid);
        json_out($r['ok']
            ? ['ok' => true, 'message' => 'درخواست تست شما ثبت شد؛ نتیجه پس از بررسی در ربات ارسال می‌شود.']
            : ['ok' => false, 'error' => $r['error']], $r['ok'] ? 200 : 400);
    }

    if ($route === 'wallet/add' && $method === 'POST') {
        $amount = miniapi_charge_amount();
        if ($amount === null) {
            json_out(['ok' => false, 'error' => 'مبلغ شارژ باید بین ۱٬۰۰۰ تا ۱۰۰٬۰۰۰٬۰۰۰ تومان باشد.'], 400);
        }
        miniapi_rate_limit($uid, 'wallet_add', 10, 3600);
        miniapi_pending_charge_guard($uid);
        $idem = miniapi_idem_claim($uid, 'wallet_add');
        try {
            $cid = create_charge($uid, $amount);
        } catch (Throwable $e) {
            miniapi_idem_release($idem);
            json_out(['ok' => false, 'error' => $e->getMessage()], 400);
        }
        try {
            charge_instructions($uid, $amount, $cid);
        } catch (Throwable $e) {
            // شارژ ثبت شده است؛ خطای ارسال راهنما نباید آن را ناموفق نشان دهد.
            error_log('[SimorghBot miniapi] charge_instructions: ' . $e->getMessage());
        }
        miniapi_idem_finish($idem, ['ok' => true, 'charge_id' => $cid, 'message' => 'درخواست شارژ ثبت شد.']);
    }

    if ($route === 'wallet/online' && $method === 'POST') {
        $amount = miniapi_charge_amount();
        if ($amount === null) {
            json_out(['ok' => false, 'error' => 'مبلغ شارژ باید بین ۱٬۰۰۰ تا ۱۰۰٬۰۰۰٬۰۰۰ تومان باشد.'], 400);
        }
        if (!zarinpal_ready()) {
            json_out(['ok' => false, 'error' => 'پرداخت آنلاین فعلاً فعال نیست؛ می‌توانید کارت‌به‌کارت پرداخت کنید.'], 503);
        }
        miniapi_rate_limit($uid, 'wallet_add', 10, 3600);
        miniapi_pending_charge_guard($uid);
        $idem = miniapi_idem_claim($uid, 'wallet_online');
        try {
            $cid = create_charge($uid, $amount);
        } catch (Throwable $e) {
            miniapi_idem_release($idem);
            json_out(['ok' => false, 'error' => $e->getMessage()], 400);
        }
        $url = zarinpal_start($uid, $amount, $cid);
        if ($url === null) {
            q("UPDATE wallet_charges SET status = 'cancelled' WHERE id = ? AND user_id = ?", [$cid, $uid]);
            miniapi_idem_release($idem);
            json_out(['ok' => false, 'error' => 'اتصال به درگاه پرداخت برقرار نشد؛ چند لحظه دیگر دوباره تلاش کنید.'], 502);
        }
        miniapi_idem_finish($idem, ['ok' => true, 'url' => $url, 'charge_id' => $cid]);
    }

    if ($route === 'wallet/resume' && $method === 'POST') {
        $cid = miniapi_str(miniapi_body()['charge_id'] ?? '');
        $charge = one('SELECT * FROM wallet_charges WHERE id = ? AND user_id = ?', [$cid, $uid]);
        if ($charge === null || $charge['status'] !== 'waiting') {
            json_out(['ok' => false, 'error' => 'این درخواست شارژ دیگر قابل پرداخت نیست.'], 400);
        }
        if (!zarinpal_ready()) {
            json_out(['ok' => false, 'error' => 'پرداخت آنلاین فعلاً فعال نیست؛ می‌توانید کارت‌به‌کارت پرداخت کنید.'], 503);
        }
        miniapi_rate_limit($uid, 'wallet_resume', 10, 3600);
        $url = zarinpal_start($uid, (int) $charge['amount'], $cid);
        if ($url === null) {
            json_out(['ok' => false, 'error' => 'اتصال به درگاه پرداخت برقرار نشد؛ چند لحظه دیگر دوباره تلاش کنید.'], 502);
        }
        json_out(['ok' => true, 'url' => $url]);
    }

    if ($route === 'wallet/cancel' && $method === 'POST') {
        $cid = miniapi_str(miniapi_body()['charge_id'] ?? '');
        // اول مالکیت و وضعیت در همان تراکنش ثابت می‌شود؛ بعد پرداخت درگاه لغو می‌شود.
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $st = q("UPDATE wallet_charges SET status = 'cancelled' WHERE id = ? AND user_id = ? AND status = 'waiting'", [$cid, $uid]);
            if ($st->rowCount() !== 1) {
                $pdo->rollBack();
                json_out(['ok' => false, 'error' => 'این درخواست شارژ دیگر قابل لغو نیست.'], 400);
            }
            q("UPDATE gateway_payments SET status = 'cancelled' WHERE charge_id = ? AND status = 'pending'", [$cid]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        json_out(['ok' => true, 'message' => 'درخواست شارژ لغو شد.']);
    }

    if ($route === 'wallet/receipt' && $method === 'POST') {
        miniapi_receipt($uid);
    }

    if ($route === 'discount/check' && $method === 'POST') {
        // محدودیت سخت‌تر: این مسیر نباید اوراکل حدس‌زدن کد تخفیف باشد.
        miniapi_rate_limit($uid, 'discount_check', 15, 900);
        $product = product_by_id((int) miniapi_str(miniapi_body()['product_id'] ?? '0'));
        if ($product === null || !plan_is_active((int) $product['plan'])) {
            json_out(['ok' => false, 'error' => 'این محصول دیگر در دسترس نیست.'], 404);
        }
        $checked = discount_validate(miniapi_str(miniapi_body()['code'] ?? ''), $uid);
        if (isset($checked['error'])) {
            json_out(['ok' => false, 'error' => $checked['error']], 400);
        }
        $pricing = price_with_discount((int) $product['price'], $checked['discount']);
        json_out(['ok' => true, 'price' => $pricing['price'], 'discount' => $pricing['discount'],
            'percent' => $pricing['percent'], 'code' => $pricing['code']]);
    }

    if ($route === 'username/check' && $method === 'POST') {
        // احراز هویت و بررسی‌های حساب بالاتر انجام شده است؛ محدودیت نرخ داخل
        // reseller_username_available اعمال می‌شود.
        $product = product_by_id((int) miniapi_str(miniapi_body()['product_id'] ?? '0'));
        if ($product === null || !plan_is_active((int) $product['plan'])) {
            json_out(['ok' => false, 'error' => 'این محصول دیگر در دسترس نیست.'], 404);
        }
        $name = miniapi_chosen_username_input();
        if (miniapi_username_mode($product) === 'random') {
            json_out(['ok' => true, 'available' => null, 'code' => 'username_not_needed',
                'error' => 'برای این محصول نام کاربری به‌صورت تصادفی ساخته می‌شود.']);
        }
        $err = reseller_username_validate($name);
        if ($err !== '') {
            json_out(['ok' => true, 'available' => false, 'code' => 'username_invalid', 'error' => $err]);
        }
        $check = reseller_username_available($product, $name, $uid);
        $available = $check['available'] ?? null;
        json_out(['ok' => true, 'available' => $available,
            'code' => $available === true ? 'username_available'
                : ($available === false && !empty($check['ok']) ? 'username_taken' : 'username_unavailable'),
            'error' => $available === true ? ''
                : ($available === false && !empty($check['ok'])
                    ? 'این نام کاربری روی پنل گرفته شده است؛ نام دیگری انتخاب کنید.'
                    : (string) ($check['error'] ?? 'بررسی نام کاربری روی پنل انجام نشد؛ چند لحظه دیگر دوباره تلاش کنید.'))]);
    }

    if ($route === 'buy' && $method === 'POST') {
        $productId = (int) miniapi_str(miniapi_body()['product_id'] ?? '0');
        $product = product_by_id($productId);
        if ($product === null || !plan_is_active((int) $product['plan'])) {
            json_out(['ok' => false, 'error' => 'این محصول دیگر در دسترس نیست.'], 404);
        }
        // نام انتخابی پیش از ادعای idempotency و کسر از کیف پول بررسی می‌شود.
        $resolved = miniapi_resolve_chosen_username($product, $uid, miniapi_chosen_username_input());
        if (isset($resolved['error'])) {
            json_out(['ok' => false, 'error' => $resolved['error'], 'code' => $resolved['code']],
                (int) $resolved['status']);
        }
        $code = trim(miniapi_str(miniapi_body()['discount_code'] ?? ''));
        $idem = miniapi_idem_claim($uid, 'buy');
        $r = buy_with_wallet($uid, $productId, $code !== '' ? $code : null, $resolved['chosen']);
        if (!$r['ok']) {
            miniapi_idem_release($idem);
            json_out(['ok' => false, 'error' => $r['error']], 400);
        }
        miniapi_idem_finish($idem, ['ok' => true, 'order_id' => $r['order_id'], 'message' => 'خرید شما ثبت شد؛ سرویس در حال آماده‌سازی است.']);
    }

    if ($route === 'buy/card' && $method === 'POST') {
        $productId = (int) miniapi_str(miniapi_body()['product_id'] ?? '0');
        $product = product_by_id($productId);
        if ($product === null || !plan_is_active((int) $product['plan'])) {
            json_out(['ok' => false, 'error' => 'این محصول دیگر در دسترس نیست.'], 404);
        }
        if (!payment_card_ready()) {
            json_out(['ok' => false, 'error' => 'پرداخت کارت‌به‌کارت فعلاً فعال نیست؛ از موجودی کیف پول پرداخت کنید.'], 503);
        }
        $code = trim(miniapi_str(miniapi_body()['discount_code'] ?? ''));
        if ($code !== '') {
            $checked = discount_validate($code, $uid);
            if (isset($checked['error'])) {
                json_out(['ok' => false, 'error' => $checked['error']], 400);
            }
        }
        $pending = (int) scalar(
            "SELECT COUNT(*) FROM orders WHERE user_id = ? AND status = 'waiting_receipt'", [$uid]);
        if ($pending >= MAX_PENDING_CARD_ORDERS) {
            json_out(['ok' => false,
                'error' => 'چند سفارش کارت‌به‌کارت در انتظار رسید دارید؛ اول رسید آن‌ها را بفرستید یا لغوشان کنید.'], 429);
        }
        // نام انتخابی پیش از ساخت سفارش بررسی می‌شود تا سفارش با نام گرفته‌شده ساخته نشود.
        $resolved = miniapi_resolve_chosen_username($product, $uid, miniapi_chosen_username_input());
        if (isset($resolved['error'])) {
            json_out(['ok' => false, 'error' => $resolved['error'], 'code' => $resolved['code']],
                (int) $resolved['status']);
        }
        miniapi_rate_limit($uid, 'buy_card', 10, 3600);
        $idem = miniapi_idem_claim($uid, 'buy_card');
        $orderId = create_card_order($uid, $productId, $code !== '' ? $code : null, $resolved['chosen']);
        if ($orderId === null) {
            miniapi_idem_release($idem);
            json_out(['ok' => false, 'error' => 'سفارش کارت‌به‌کارت ثبت نشد؛ چند لحظه دیگر دوباره تلاش کنید.'], 400);
        }
        // ارسال تصویر رسید در ربات هم به همین سفارش وصل می‌شود.
        state_set($uid, 'receipt_order', $orderId);
        $order = one('SELECT amount FROM orders WHERE id = ? AND user_id = ?', [$orderId, $uid]);
        miniapi_idem_finish($idem, ['ok' => true, 'order_id' => $orderId,
            'amount' => (int) ($order['amount'] ?? $product['price']),
            'message' => 'سفارش کارت‌به‌کارت ثبت شد؛ مبلغ را واریز کنید و تصویر رسید را بفرستید.']);
    }

    if ($route === 'orders/receipt' && $method === 'POST') {
        miniapi_receipt($uid, true);
    }

    if ($route === 'orders/username' && $method === 'POST') {
        $orderId = trim(miniapi_str(miniapi_body()['order_id'] ?? ''));
        $name = miniapi_chosen_username_input();
        $order = one('SELECT * FROM orders WHERE id = ? AND user_id = ?', [$orderId, $uid]);
        if ($order === null) {
            json_out(['ok' => false, 'error' => 'این سفارش پیدا نشد.'], 404);
        }
        if ((string) $order['status'] !== 'username_taken') {
            json_out(['ok' => false, 'code' => 'order_changed',
                'error' => 'برای این سفارش نیازی به انتخاب نام تازه نیست؛ وضعیت آن را در فهرست سفارش‌ها ببینید.'], 400);
        }
        $err = reseller_username_validate($name);
        if ($err !== '') {
            json_out(['ok' => false, 'error' => $err, 'code' => 'username_invalid'], 400);
        }
        miniapi_rate_limit($uid, 'orders_username', 10, 600);
        // آزاد بودن روی همان پنل snapshot سفارش بررسی می‌شود، نه پنل فعلی محصول.
        $check = reseller_username_available_on_panel(
            (string) ($order['snap_kind'] ?? ''), (int) ($order['snap_panel_id'] ?? 0), $name);
        if (($check['available'] ?? null) === false && !empty($check['ok'])) {
            json_out(['ok' => false, 'code' => 'username_taken',
                'error' => 'این نام کاربری روی پنل گرفته شده است؛ نام دیگری انتخاب کنید.'], 409);
        }
        if (($check['available'] ?? null) !== true) {
            json_out(['ok' => false, 'code' => 'username_unavailable',
                'error' => (string) ($check['error'] ?? 'بررسی نام کاربری روی پنل انجام نشد؛ چند لحظه دیگر دوباره تلاش کنید.')], 503);
        }
        $st = q("UPDATE orders SET chosen_username = ?, status = 'waiting_panel_details'
                 WHERE id = ? AND user_id = ? AND status = 'username_taken'", [$name, $orderId, $uid]);
        if ($st->rowCount() !== 1) {
            json_out(['ok' => false, 'code' => 'order_changed',
                'error' => 'وضعیت این سفارش تغییر کرده است؛ فهرست سفارش‌ها را تازه‌سازی کنید.'], 409);
        }
        $delivery = deliver_paid_order($orderId);
        $fresh = one('SELECT status FROM orders WHERE id = ? AND user_id = ?', [$orderId, $uid]);
        $status = (string) ($fresh['status'] ?? '');
        if (!empty($delivery['delivered'])) {
            json_out(['ok' => true, 'delivered' => true, 'status' => $status,
                'message' => 'نام کاربری تازه ثبت شد و نمایندگی شما آماده است.']);
        }
        if (!empty($delivery['username_taken'])) {
            json_out(['ok' => false, 'delivered' => false, 'status' => $status, 'code' => 'username_taken',
                'error' => 'این نام کاربری روی پنل گرفته شده است؛ نام دیگری انتخاب کنید.'], 409);
        }
        json_out(['ok' => false, 'delivered' => false, 'status' => $status, 'code' => 'delivery_error',
            'error' => (string) ($delivery['error'] ?? 'ساخت نمایندگی انجام نشد؛ سفارش شما حفظ شده است.')], 502);
    }

    if ($route === 'renew/products' && in_array($method, ['GET', 'POST'], true)) {
        $ctx = miniapi_renew_reseller($uid);
        $status = (string) ($ctx['row']['status'] ?? '');
        $blocked = $status === 'deleted'
            ? 'این نمایندگی حذف شده است و امکان تمدید آن وجود ندارد.'
            : ($status === 'creating'
                ? 'ساخت این نمایندگی هنوز کامل نشده است؛ پس از کامل شدن ساخت، تمدید ممکن می‌شود.' : '');
        $products = $blocked !== '' ? [] : array_map(
            static fn(array $p): array => miniapi_renew_product_info($p, $ctx['kind']),
            miniapi_renew_products($ctx['kind'], $ctx['row']));
        json_out([
            'ok' => true,
            'reseller' => miniapi_reseller_info($ctx['kind'], $ctx['row']),
            'products' => $products,
            'message' => $blocked !== '' ? $blocked
                : ($products === []
                    ? 'برای این نمایندگی فعلاً محصول تمدیدی تعریف نشده است؛ تمدید از مینی‌اپ ممکن نیست. برای تمدید با پشتیبانی در تماس باشید.'
                    : ''),
        ]);
    }

    if ($route === 'renew/buy' && $method === 'POST') {
        $ctx = miniapi_renew_reseller($uid);
        $picked = miniapi_renew_product($uid, $ctx);
        $code = trim(miniapi_str(miniapi_body()['discount_code'] ?? ''));
        miniapi_rate_limit($uid, 'renew_buy', 10, 3600);
        $idem = miniapi_idem_claim($uid, 'renew_buy');
        $r = buy_with_wallet($uid, (int) $picked['product']['id'],
            $code !== '' ? $code : null, '', $picked['renew']);
        if (!$r['ok']) {
            miniapi_idem_release($idem);
            json_out(['ok' => false, 'error' => $r['error']], 400);
        }
        miniapi_idem_finish($idem, [
            'ok' => true,
            'order_id' => $r['order_id'],
            'amount' => (int) $r['amount'],
            'delivered' => !empty($r['delivered']),
            'message' => !empty($r['delivered'])
                ? 'تمدید روی همین نمایندگی اعمال شد.'
                : 'پرداخت تمدید ثبت شد و تمدید در حال انجام است؛ نتیجه در ربات اطلاع داده می‌شود.',
        ]);
    }

    if ($route === 'renew/card' && $method === 'POST') {
        $ctx = miniapi_renew_reseller($uid);
        $picked = miniapi_renew_product($uid, $ctx);
        if (!payment_card_ready()) {
            json_out(['ok' => false, 'error' => 'پرداخت کارت‌به‌کارت فعلاً فعال نیست؛ از موجودی کیف پول پرداخت کنید.'], 503);
        }
        $code = trim(miniapi_str(miniapi_body()['discount_code'] ?? ''));
        if ($code !== '') {
            $checked = discount_validate($code, $uid);
            if (isset($checked['error'])) {
                json_out(['ok' => false, 'error' => $checked['error']], 400);
            }
        }
        $pending = (int) scalar(
            "SELECT COUNT(*) FROM orders WHERE user_id = ? AND status = 'waiting_receipt'", [$uid]);
        if ($pending >= MAX_PENDING_CARD_ORDERS) {
            json_out(['ok' => false,
                'error' => 'چند سفارش کارت‌به‌کارت در انتظار رسید دارید؛ اول رسید آن‌ها را بفرستید یا لغوشان کنید.'], 429);
        }
        miniapi_rate_limit($uid, 'renew_card', 10, 3600);
        $idem = miniapi_idem_claim($uid, 'renew_card');
        $orderId = create_card_order($uid, (int) $picked['product']['id'],
            $code !== '' ? $code : null, '', $picked['renew']);
        if ($orderId === null) {
            miniapi_idem_release($idem);
            json_out(['ok' => false, 'error' => 'سفارش کارت‌به‌کارت تمدید ثبت نشد؛ چند لحظه دیگر دوباره تلاش کنید.'], 400);
        }
        // ارسال تصویر رسید در ربات و مینی‌اپ (orders/receipt) به همین سفارش وصل می‌شود.
        state_set($uid, 'receipt_order', $orderId);
        $order = one('SELECT amount FROM orders WHERE id = ? AND user_id = ?', [$orderId, $uid]);
        miniapi_idem_finish($idem, [
            'ok' => true,
            'order_id' => $orderId,
            'amount' => (int) ($order['amount'] ?? $picked['product']['price']),
            'message' => 'سفارش کارت‌به‌کارت تمدید ثبت شد؛ مبلغ را واریز کنید و تصویر رسید را بفرستید. تمدید پس از تأیید رسید روی همین نمایندگی اعمال می‌شود.',
        ]);
    }

    if ($route === 'support' && $method === 'POST') {
        $text = trim(miniapi_str(miniapi_body()['message'] ?? ''));
        if ($text === '' || mb_strlen($text) > 4000) {
            json_out(['ok' => false, 'error' => 'متن پیام را بنویسید (حداکثر ۴٬۰۰۰ نویسه).'], 400);
        }
        miniapi_rate_limit($uid, 'support', 5, 3600);
        $open = (int) scalar("SELECT COUNT(*) FROM tickets WHERE user_id = ? AND status IN ('open', 'answered')", [$uid]);
        if ($open >= MINIAPI_MAX_OPEN_TICKETS) {
            json_out(['ok' => false, 'error' => 'چند تیکت باز دارید؛ لطفاً منتظر پاسخ آن‌ها بمانید.'], 429);
        }
        $idem = miniapi_idem_claim($uid, 'support');
        try {
            $tid = open_ticket($uid, $text);
        } catch (Throwable $e) {
            miniapi_idem_release($idem);
            json_out(['ok' => false, 'error' => $e->getMessage()], 400);
        }
        miniapi_idem_finish($idem, ['ok' => true, 'ticket_id' => $tid, 'message' => 'تیکت شما ثبت شد؛ پاسخ را در ربات دریافت می‌کنید.']);
    }

    json_out(['ok' => false, 'error' => 'not_found'], 404);
}

/** بدنه‌ی JSON درخواست. */
function miniapi_body(): array
{
    static $body = null;
    if ($body === null) {
        $decoded = json_decode((string) file_get_contents('php://input'), true);
        $body = is_array($decoded) ? $decoded : [];
    }
    return $body;
}

/** آپلود رسید شارژ یا سفارش کارت‌به‌کارت از مینی‌اپ. */
function miniapi_receipt(int $uid, bool $isOrder = false): void
{
    miniapi_rate_limit($uid, 'receipt', 10, 3600);
    $cid = miniapi_str($_POST[$isOrder ? 'order_id' : 'charge_id'] ?? '');
    $file = $_FILES['receipt'] ?? null;
    if ($cid === '' || !is_array($file) || (int) miniapi_str($file['error'] ?? '1') !== UPLOAD_ERR_OK
        || !is_string($file['tmp_name'] ?? null)) {
        json_out(['ok' => false, 'error' => 'تصویر رسید را انتخاب کنید.'], 400);
    }
    // مالکیت و وضعیت شارژ/سفارش پیش از هر ارسال به مدیریت بررسی می‌شود.
    $charge = $isOrder
        ? one('SELECT id, status FROM orders WHERE id = ? AND user_id = ?', [$cid, $uid])
        : one('SELECT id, status FROM wallet_charges WHERE id = ? AND user_id = ?', [$cid, $uid]);
    if ($charge === null) {
        json_out(['ok' => false, 'error' => $isOrder
            ? 'این سفارش معتبر نیست؛ سفارش را از فهرست سفارش‌ها دوباره انتخاب کنید.'
            : 'این درخواست شارژ معتبر نیست؛ یک درخواست جدید بسازید.'], 400);
    }
    // ارسال دوباره یا پاسخ گمشده: رسید قبلاً ثبت شده و در حال بررسی است، نه خطا.
    if ($charge['status'] === 'waiting_admin') {
        json_out(['ok' => true, 'message' => 'رسید شما قبلاً ارسال شده و در انتظار بررسی مدیر است.']);
    }
    if ($isOrder && $charge['status'] === 'completed') {
        json_out(['ok' => true, 'message' => 'این سفارش تکمیل شده است.']);
    }
    if (!$isOrder && $charge['status'] === 'approved') {
        json_out(['ok' => true, 'message' => 'این شارژ تأیید شده و مبلغ آن به کیف پول شما اضافه شده است.']);
    }
    if ($charge['status'] !== ($isOrder ? 'waiting_receipt' : 'waiting')) {
        json_out(['ok' => false, 'error' => $isOrder
            ? 'این سفارش دیگر در انتظار رسید نیست.'
            : 'این درخواست شارژ دیگر قابل پرداخت نیست؛ یک درخواست جدید بسازید.'], 400);
    }
    if ((int) miniapi_str($file['size'] ?? '0') > MAX_UPLOAD_BYTES) {
        json_out(['ok' => false, 'error' => 'حجم تصویر رسید نباید بیشتر از ۲ مگابایت باشد.'], 400);
    }
    $head = (string) file_get_contents($file['tmp_name'], false, null, 0, 12);
    $mime = str_starts_with($head, "\xFF\xD8\xFF") ? 'image/jpeg'
        : (str_starts_with($head, "\x89PNG") ? 'image/png'
        : ((substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP') ? 'image/webp' : ''));
    if ($mime === '') {
        json_out(['ok' => false, 'error' => 'فقط تصویر JPG، PNG یا WEBP قابل ارسال است.'], 400);
    }
    // تلگرام فایل را از سرور ما نمی‌خواند؛ عکس را مستقیم برای مدیر می‌فرستیم.
    $upload = tg('sendPhoto', ['chat_id' => (int) cfg('admin_id'),
        'photo' => new CURLFile($file['tmp_name'], $mime, 'receipt.' . ($mime === 'image/png' ? 'png' : ($mime === 'image/webp' ? 'webp' : 'jpg'))),
        'caption' => ($isOrder ? 'رسید سفارش مینی‌اپ' : 'رسید شارژ مینی‌اپ') . "\n" . 'کاربر: ' . $uid
            . "\n" . ($isOrder ? 'سفارش: ' : 'درخواست شارژ: ') . $cid]);
    if (empty($upload['ok']) || !is_array($upload['result']['photo'] ?? null)) {
        json_out(['ok' => false, 'error' => 'ارسال رسید انجام نشد؛ دوباره تلاش کنید.'], 500);
    }
    $photos = $upload['result']['photo'];
    $largest = end($photos);
    $fileId = (string) $largest['file_id'];
    $fileUniqueId = (string) ($largest['file_unique_id'] ?? '');
    // پیام موقت را پاک می‌کنیم تا مدیر فقط یک بار (با دکمه‌ها) رسید را ببیند.
    tg('deleteMessage', ['chat_id' => (int) cfg('admin_id'), 'message_id' => (int) $upload['result']['message_id']]);
    $attached = $isOrder
        ? attach_order_receipt($cid, $uid, $fileId, $fileUniqueId !== '' ? $fileUniqueId : null)
        : attach_charge_receipt($cid, $uid, $fileId, $fileUniqueId !== '' ? $fileUniqueId : null);
    if (!$attached) {
        $now = $isOrder
            ? one('SELECT status FROM orders WHERE id = ? AND user_id = ?', [$cid, $uid])
            : one('SELECT status FROM wallet_charges WHERE id = ? AND user_id = ?', [$cid, $uid]);
        if ($now !== null && $now['status'] === 'waiting_admin') {
            json_out(['ok' => true, 'message' => 'رسید شما قبلاً ارسال شده و در انتظار بررسی مدیر است.']);
        }
        if ($isOrder && $now !== null && $now['status'] === 'completed') {
            json_out(['ok' => true, 'message' => 'این سفارش تکمیل شده است.']);
        }
        if (!$isOrder && $now !== null && $now['status'] === 'approved') {
            json_out(['ok' => true, 'message' => 'این شارژ تأیید شده و مبلغ آن به کیف پول شما اضافه شده است.']);
        }
        json_out(['ok' => false, 'error' => 'این تصویر رسید قبلاً برای درخواست دیگری ثبت شده است؛ تصویر رسید همین پرداخت را بفرستید.'], 409);
    }
    if ($isOrder && state_get($uid, 'receipt_order') === $cid) {
        state_set($uid, 'receipt_order', '');
    }
    json_out(['ok' => true, 'message' => 'رسید شما ارسال شد و در انتظار بررسی مدیر است.']);
}


/** تاریخچه‌ی کیف پول: شارژها و خریدهایی که با کیف پول انجام شده است. */
function miniapi_transactions(int $uid): array
{
    $items = [];
    foreach (rows('SELECT id, amount, status, created_at FROM wallet_charges WHERE user_id = ?
                   ORDER BY created_at DESC LIMIT 30', [$uid]) as $c) {
        $items[] = ['type' => 'charge', 'id' => (string) $c['id'], 'title' => 'افزایش موجودی',
            'amount' => (int) $c['amount'], 'status' => $c['status'], 'date' => $c['created_at']];
    }
    foreach (rows("SELECT o.amount, o.status, o.created_at, p.name AS product_name FROM orders o
                   LEFT JOIN products p ON p.id = o.product_id
                   WHERE o.user_id = ? AND o.payment_method = 'wallet'
                   ORDER BY o.created_at DESC LIMIT 30", [$uid]) as $o) {
        $items[] = ['type' => 'purchase', 'title' => (string) ($o['product_name'] ?? 'خرید پنل'),
            'amount' => -(int) $o['amount'], 'status' => $o['status'], 'date' => $o['created_at']];
    }
    usort($items, static fn(array $a, array $b): int => strcmp((string) $b['date'], (string) $a['date']));
    return array_slice($items, 0, 40);
}

/** عکس پروفایل کاربر از تلگرام؛ یک‌بار در روز کش می‌شود. */
function miniapi_avatar(int $uid): void
{
    $dir = SB_ROOT . '/storage/avatars';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $file = $dir . '/' . $uid . '.jpg';
    if (!is_file($file) || filemtime($file) < time() - 86400) {
        $photos = tg('getUserProfilePhotos', ['user_id' => $uid, 'limit' => 1]);
        if (!empty($photos['ok'])) {
            $sizes = $photos['result']['photos'][0] ?? null;
            if (is_array($sizes) && $sizes !== []) {
                $big = end($sizes);
                $info = tg('getFile', ['file_id' => (string) $big['file_id']]);
                $path = (string) ($info['result']['file_path'] ?? '');
                if ($path !== '') {
                    $bytes = tg_download('https://api.telegram.org/file/bot' . cfg('bot_token') . '/' . $path);
                    if ($bytes !== null) {
                        file_put_contents($file, $bytes);
                    }
                }
            } elseif (is_file($file)) {
                // تلگرام صریحاً عکسی برنگرداند (حذف/خصوصی شده)؛ کش کهنه نباید بماند.
                @unlink($file);
            }
        }
        // خطای موقت تلگرام: کش قبلی دست‌نخورده می‌ماند.
    }
    if (is_file($file)) {
        header('Content-Type: image/jpeg');
        header('Cache-Control: private, max-age=3600');
        readfile($file);
        exit;
    }
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":false}';
    exit;
}
