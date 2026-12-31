<?php
/**
 * مدیریت چند پنل نکسورا / NX (nx-panel)، هرکدام با نام و تنظیمات مستقل.
 *
 * مشخصات هر پنل در جدول nx_panels ذخیره می‌شود: نام، آدرس و مسیر مخفی احتمالی، توکن مدیر به‌صورت رمزنگاری‌شده و وضعیت فعال یا غیرفعال.
 * هر پلن از طریق products.nx_panel_id به یکی از این پنل‌ها متصل می‌شود.
 *
 * مسیرهای API بر اساس مستندات NX در openapi.yaml، بخش /api/v1:
 *   GET  /api/v1/me             بررسی اتصال و اعتبار توکن
 *   GET  /api/v1/admins?q=…     جست‌وجوی نماینده‌ی ساخته‌شده برای جلوگیری از ساخت تکراری
 *   POST   /api/v1/admins             ساخت نمایندگی با نقش resale، سهمیه، تاریخ انقضا و سقف کاربر
 *   PUT    /api/v1/admins/{id}        ویرایش نماینده؛ نام کاربری و نقش resale در هر درخواست الزامی است
 *   PUT    /api/v1/admins/{id}/password  تغییر رمز نماینده
 *   DELETE /api/v1/admins/{id}        حذف نماینده
 * تعلیق مسیر مستقل ندارد: تاریخ پایان اعتبار قبلی در prev_expiry_at ذخیره و expiry پنل به گذشته برده می‌شود
 * و فعال‌سازی همان تاریخ ذخیره‌شده را برمی‌گرداند.
 */
declare(strict_types=1);

const NX_API_PREFIX = '/api/v1';
const NX_PATH_ME = '/me';
const NX_PATH_ADMINS = '/admins';
const NX_NAME_MIN = 2;
const NX_NAME_MAX = 60;

/* ------------------------------------------------------------ رمزنگاری */

function nx_crypto_key(): string
{
    $master = (string) cfg('app_secret', '');
    if ($master === '') {
        $master = (string) cfg('bot_token', '');
    }
    if ($master === '') {
        // اگر کلید واقعی تنظیم نشده باشد، رمزنگاری با کلید قابل حدس انجام نمی‌شود و عملیات متوقف خواهد شد.
        throw new RuntimeException('کلید رمزنگاری تنظیم نشده است؛ مقدار app_secret یا bot_token در config.php خالی است و اطلاعات پنل ذخیره نشد.');
    }
    return hash('sha256', $master . '|SimorghBot|NX|credential-v1', true);
}

/** رمزنگاری با AES-256-GCM و داده‌ی همراه (AAD) مخصوص توکن پنل یا رمز نماینده. */
function nx_encrypt_value(string $value, string $aad = 'nx-panel-v1'): string
{
    $iv = random_bytes(12);
    $tag = '';
    $enc = openssl_encrypt($value, 'aes-256-gcm', nx_crypto_key(), OPENSSL_RAW_DATA, $iv, $tag, $aad);
    if ($enc === false) {
        throw new RuntimeException('رمزنگاری اطلاعات پنل ناموفق بود.');
    }
    return base64_encode($iv . $tag . $enc);
}

function nx_decrypt_value(string $value, string $aad = 'nx-panel-v1'): string
{
    try {
        $key = nx_crypto_key();
    } catch (Throwable $e) {
        return '';
    }
    $raw = base64_decode($value, true);
    if ($raw === false || strlen($raw) < 28) {
        return '';
    }
    // رمزهای نماینده در نسخه‌های قبلی با AAD توکن پنل رمزنگاری شده بودند؛ هنگام خواندن، آن قالب قدیمی هم پشتیبانی می‌شود.
    $candidates = $aad === 'nx-reseller-v1' ? ['nx-reseller-v1', 'nx-panel-v1'] : [$aad];
    foreach ($candidates as $candidate) {
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
            substr($raw, 0, 12), substr($raw, 12, 16), $candidate);
        if (is_string($plain)) {
            return $plain;
        }
    }
    return '';
}

/* ------------------------------------------------------------ آدرس و نام پنل */

/**
 * آدرس پنل را یکدست می‌کند و مسیر مخفی احتمالی، مثل /secret-path، را نگه می‌دارد.
 * فقط HTTPS مجاز است تا توکن مدیر روی اتصال ناامن ارسال نشود؛ خروجی خالی یعنی آدرس معتبر نیست.
 */
function nx_normalize_url(string $raw): string
{
    $raw = trim(str_replace([' ', "\t", "\n", "\r"], '', $raw));
    if ($raw === '') {
        return '';
    }
    if (!preg_match('#^https?://#i', $raw)) {
        $raw = 'https://' . $raw;
    }
    $parts = parse_url($raw);
    if (!is_array($parts) || empty($parts['host']) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
        return '';
    }
    if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
        return '';
    }
    $path = rtrim((string) ($parts['path'] ?? ''), '/');
    $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
    $normalized = 'https://' . $parts['host'] . $port . $path;
    return panel_url_is_public($normalized) ? $normalized : '';
}

function nx_clean_name(string $raw): string
{
    return trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
}

function nx_name_valid(string $name): bool
{
    $len = mb_strlen($name);
    return $len >= NX_NAME_MIN && $len <= NX_NAME_MAX;
}

function nx_name_taken(string $name, int $exceptId = 0): bool
{
    return (int) scalar('SELECT COUNT(*) FROM nx_panels WHERE name = ? AND id <> ?', [$name, $exceptId]) > 0;
}

/* ------------------------------------------------------------ خواندن و انتخاب پنل‌ها */

/** @return array<int, array<string, mixed>> */
function nx_panels(): array
{
    return rows('SELECT * FROM nx_panels ORDER BY id ASC');
}

function nx_panel(int $id): ?array
{
    return one('SELECT * FROM nx_panels WHERE id = ?', [$id]);
}

function nx_panel_token(array $panel): string
{
    return nx_decrypt_value((string) $panel['token_enc']);
}

/**
 * ارسال یک درخواست به API پنل با خروجی یکدست:
 * ['ok' => bool, 'status' => int, 'data' => ?array, 'error' => string]
 */
function nx_request(string $baseUrl, string $token, string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'افزونه‌ی cURL روی هاست فعال نیست؛ آن را از بخش Select PHP Version در cPanel فعال کنید.'];
    }
    if (!panel_url_is_public(rtrim($baseUrl, '/'))) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'آدرس پنل نکسورا / NX معتبر نیست یا به شبکه‌ی عمومی اشاره نمی‌کند؛ اتصال انجام نشد.'];
    }
    $headers = ['Accept: application/json'];
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    if ($idempotencyKey !== null) {
        $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
    }
    $ch = curl_init($baseUrl . NX_API_PREFIX . $path);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    // حجم پاسخ پنل محدود است تا پاسخ بسیار بزرگ یا خراب حافظه‌ی سرور را پر نکند.
    $raw = '';
    $tooBig = false;
    $opts[CURLOPT_WRITEFUNCTION] = static function ($ch, string $chunk) use (&$raw, &$tooBig): int {
        if (strlen($raw) + strlen($chunk) > 1048576) {
            $tooBig = true;
            return 0;
        }
        $raw .= $chunk;
        return strlen($chunk);
    };
    unset($opts[CURLOPT_RETURNTRANSFER]);
    curl_setopt_array($ch, $opts);
    $execOk = curl_exec($ch);
    $errno = curl_errno($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($tooBig) {
        return ['ok' => false, 'status' => $status, 'data' => null, 'error' => 'پاسخ پنل نکسورا / NX بیش از حد بزرگ بود و برای امنیت پردازش نشد.'];
    }
    if ($execOk === false) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'network', 'errno' => $errno];
    }
    $data = json_decode($raw, true);
    $ok = $status >= 200 && $status < 300;
    $detail = is_array($data) ? panel_error_sanitize(panel_detail_text($data['detail'] ?? $data['message'] ?? $data['error'] ?? ''), [$token]) : '';
    return [
        'ok' => $ok,
        'status' => $status,
        'data' => is_array($data) ? $data : null,
        'error' => $ok ? '' : 'HTTP ' . $status . ($detail !== '' ? ' — ' . mb_substr($detail, 0, 200) : ''),
    ];
}

/**
 * توضیح فارسی خطای اتصال؛ پاسخ 404 معمولاً یعنی آدرس یا مسیر پنل اشتباه است، نه اینکه توکن حتماً نامعتبر باشد.
 */
function nx_explain_error(array $r): string
{
    if (($r['error'] ?? '') === 'network') {
        return 'اتصال به پنل برقرار نشد. دامنه، پورت و در دسترس بودن سرور پنل را بررسی کنید.';
    }
    $status = (int) ($r['status'] ?? 0);
    if ($status === 404) {
        return 'آدرس پنل یا مسیر API پیدا نشد (خطای 404). آدرس را دقیقاً همان‌طور که در مرورگر باز می‌شود وارد کنید؛ '
            . 'اگر پنل مسیر مخفی دارد، آن را هم به آدرس اضافه کنید. نمونه: https://panel.example.com:8443/secret-path';
    }
    if ($status === 401 || $status === 403) {
        return 'توکن معتبر نیست یا دسترسی کافی ندارد. از حساب مدیر اصلی پنل (sudo) یک توکن API تازه بسازید و دوباره وارد کنید.';
    }
    if ($status >= 500) {
        return 'پنل با خطای داخلی پاسخ داد (HTTP ' . $status . '). چند دقیقه دیگر دوباره تلاش کنید.';
    }
    return 'پاسخ پنل قابل خواندن نبود (HTTP ' . $status . ').';
}

/** بررسی آدرس و توکن پیش از ذخیره‌سازی. */
function nx_test_connection(string $url, string $token): array
{
    $r = nx_request($url, $token, 'GET', NX_PATH_ME);
    if ($r['ok']) {
        return ['ok' => true, 'status' => 200, 'error' => ''];
    }
    return ['ok' => false, 'status' => (int) $r['status'], 'error' => nx_explain_error($r)];
}

/** بررسی اتصال پنل ذخیره‌شده و ثبت نتیجه‌ی آن. */
function nx_panel_test(array $panel): array
{
    $r = nx_test_connection((string) $panel['url'], nx_panel_token($panel));
    $stamp = date('Y-m-d H:i');
    q('UPDATE nx_panels SET last_status = ? WHERE id = ?',
        [$r['ok'] ? 'اتصال موفق — ' . $stamp : 'اتصال ناموفق — ' . $stamp . ' — ' . mb_substr($r['error'], 0, 120), (int) $panel['id']]);
    return $r;
}

/* ------------------------------------------------------------ افزودن، ویرایش و حذف پنل */

/** افزودن پنل تازه پس از اعتبارسنجی نام، آدرس و توکن؛ شناسه‌ی پنل برگردانده می‌شود. */
function nx_add_panel(string $name, string $url, string $token): int
{
    // قفل نام‌دار MySQL نمی‌گذارد دو پنل هم‌نام هم‌زمان ساخته شوند.
    $locked = false;
    try {
        $locked = (int) scalar("SELECT GET_LOCK('simorgh_nx_panel_name', 5)") === 1;
        if (nx_name_taken($name)) {
            throw new RuntimeException('پنلی با نام «' . $name . '» از قبل وجود دارد.');
        }
        q('INSERT INTO nx_panels (name, url, token_enc, enabled, last_status, created_at) VALUES (?, ?, ?, 1, ?, ?)',
            [$name, $url, nx_encrypt_value($token), 'اتصال موفق — ' . date('Y-m-d H:i'), now()]);
        return (int) db()->lastInsertId();
    } finally {
        if ($locked) {
            try { scalar("SELECT RELEASE_LOCK('simorgh_nx_panel_name')"); } catch (Throwable $e) { /* با پایان اتصال، قفل خودکار آزاد می‌شود */ }
        }
    }
}

function nx_rename_panel(int $id, string $name): void
{
    q('UPDATE nx_panels SET name = ? WHERE id = ?', [$name, $id]);
}

/**
 * تغییر آدرس پنل: ابتدا بدون توکن بررسی می‌شود که آدرس تازه واقعاً پنل نکسورا / NX باشد،
 * سپس اتصال با توکن فعلی آزمایش و فقط در صورت موفقیت ذخیره می‌شود؛
 * به این ترتیب توکن به آدرس ناشناس ارسال نمی‌شود و آدرس خراب هم ذخیره نمی‌ماند.
 * خروجی: ['ok' => bool, 'error' => string]
 */
function nx_change_panel_url(int $id, string $url): array
{
    $panel = nx_panel($id);
    if ($panel === null) {
        return ['ok' => false, 'error' => 'این پنل دیگر در فهرست پنل‌ها وجود ندارد.'];
    }
    $probe = nx_request($url, '', 'GET', NX_PATH_ME);
    if (!in_array((int) $probe['status'], [200, 401, 403], true)) {
        return ['ok' => false, 'error' => 'آدرس تازه پاسخ یک پنل نکسورا / NX را نداد؛ آدرس قبلی بدون تغییر ماند. ' . nx_explain_error($probe)];
    }
    $test = nx_test_connection($url, nx_panel_token($panel));
    if (!$test['ok']) {
        return ['ok' => false, 'error' => 'اتصال با آدرس تازه برقرار نشد؛ آدرس قبلی بدون تغییر ماند. ' . $test['error']];
    }
    q('UPDATE nx_panels SET url = ?, last_status = ? WHERE id = ?',
        [$url, 'اتصال موفق — ' . date('Y-m-d H:i'), $id]);
    return ['ok' => true, 'error' => ''];
}

/** فعال یا غیرفعال کردن پنل؛ پنل غیرفعال در فروش‌های تازه استفاده نمی‌شود. */
function nx_toggle_panel(int $id): bool
{
    $p = nx_panel($id);
    if ($p === null) {
        return false;
    }
    $new = (int) $p['enabled'] === 1 ? 0 : 1;
    q('UPDATE nx_panels SET enabled = ? WHERE id = ?', [$new, $id]);
    return $new === 1;
}

/**
 * حذف پنل؛ فروش پلن‌های متصل به آن متوقف می‌شود تا سفارشی بدون پنل ثبت نشود.
 * نمایندگی‌های قبلی روی خود پنل باقی می‌مانند و سوابق آن‌ها در ربات حفظ می‌شود.
 */
function nx_delete_panel(int $id): void
{
    q('UPDATE products SET nx_panel_id = NULL, nx_enabled = 0 WHERE nx_panel_id = ?', [$id]);
    q('DELETE FROM nx_panels WHERE id = ?', [$id]);
}

/** تعداد پلن‌های متصل به این پنل برای نمایش در صفحه‌ی مدیریت آن. */
function nx_panel_product_count(int $id): int
{
    return (int) scalar('SELECT COUNT(*) FROM products WHERE nx_panel_id = ?', [$id]);
}

function nx_panel_reseller_count(int $id): int
{
    return (int) scalar('SELECT COUNT(*) FROM nx_resellers WHERE panel_id = ?', [$id]);
}

/** تعویض توکن پنل؛ توکن تازه اول روی همان آدرس تست و فقط در صورت موفقیت ذخیره می‌شود. */
function nx_change_panel_token(int $id, string $token): array
{
    $panel = nx_panel($id);
    if ($panel === null) {
        return ['ok' => false, 'error' => 'این پنل دیگر در فهرست پنل‌ها وجود ندارد.'];
    }
    $test = nx_test_connection((string) $panel['url'], $token);
    if (!$test['ok']) {
        return ['ok' => false, 'error' => 'توکن تازه پذیرفته نشد؛ توکن قبلی بدون تغییر ماند. ' . $test['error']];
    }
    q('UPDATE nx_panels SET token_enc = ?, last_status = ? WHERE id = ?',
        [nx_encrypt_value($token), 'اتصال موفق — ' . date('Y-m-d H:i'), $id]);
    return ['ok' => true, 'error' => ''];
}

/* ------------------------------------------------------------ ساخت نمایندگی */

/**
 * جست‌وجوی نماینده با نام کاربری دقیق.
 * خطای API با «پیدا نشد» یکی گرفته نمی‌شود تا نمایندگی تکراری ساخته نشود.
 * خروجی: ['ok' => bool, 'admin' => ?array, 'error' => string]
 */
function nx_find_admin(array $panel, string $username): array
{
    $r = nx_request((string) $panel['url'], nx_panel_token($panel), 'GET',
        NX_PATH_ADMINS . '?q=' . rawurlencode($username) . '&limit=20');
    if (!$r['ok']) {
        return ['ok' => false, 'admin' => null, 'error' => nx_explain_error($r)];
    }
    if (!is_array($r['data']) || !isset($r['data']['items']) || !is_array($r['data']['items'])) {
        return ['ok' => false, 'admin' => null, 'error' => 'پاسخ فهرست نمایندگان پنل قابل خواندن نبود.'];
    }
    foreach ($r['data']['items'] as $a) {
        if (is_array($a) && is_string($a['username'] ?? null) && $a['username'] === $username && is_numeric($a['id'] ?? null)) {
            return ['ok' => true, 'admin' => $a, 'error' => ''];
        }
    }
    return ['ok' => true, 'admin' => null, 'error' => ''];
}

/** شناسه‌ی عددی نماینده را با جست‌وجوی دقیق نام کاربری پیدا می‌کند؛ اگر وجود نداشته باشد null برمی‌گردد. */
function nx_find_admin_id(array $panel, string $username): ?int
{
    $found = nx_find_admin($panel, $username);
    return $found['ok'] && $found['admin'] !== null ? (int) $found['admin']['id'] : null;
}

function nx_random_credentials(string $orderId): array
{
    $suffix = substr(preg_replace('/[^a-f0-9]/', '', hash('sha256', $orderId)), 0, 8);
    return [
        'username' => 'nx_' . $suffix . '_' . bin2hex(random_bytes(2)),
        'password' => rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '='),
    ];
}

/** بدنه‌ی درخواست ساخت نمایندگی بر اساس اسکیمای AdminCreate. */
function nx_admin_payload(string $username, string $password, int $bytes, int $expiryUnix, int $maxUsers): array
{
    return [
        'username' => $username,
        'password' => $password,
        'role' => 'resale',
        'volume' => $bytes,
        'period' => '',
        'expiry' => $expiryUnix,
        'userLimit' => $maxUsers,
    ];
}

function nx_mark_failed(string $orderId, string $error): void
{
    $error = panel_error_sanitize($error);
    q("UPDATE nx_resellers SET status = 'error', last_error = ? WHERE order_id = ?", [mb_substr($error, 0, 500), $orderId]);
    q("UPDATE orders SET status = 'nx_error' WHERE id = ? AND status = 'nx_creating'", [$orderId]);
    panel_notify_full_admins('⚠️ خطای ساخت نمایندگی نکسورا / NX' . "\n" . 'شماره سفارش: <code>' . h($orderId) . '</code>' . "\n" . h($error));
}

/**
 * مغایرت‌های نماینده‌ی خوانده‌شده از پنل با مشخصات سفارش؛ فهرست خالی یعنی همخوان است.
 * فیلدی که پنل برنمی‌گرداند مغایرت حساب نمی‌شود.
 *
 * @return array<int, string>
 */
function nx_reseller_mismatches(array $a, string $username, int $gb, int $maxUsers): array
{
    $out = [];
    $bytes = $gb * 1024 * 1024 * 1024;
    if (isset($a['username']) && is_string($a['username']) && $a['username'] !== $username) {
        $out[] = 'نام کاربری روی پنل «' . $a['username'] . '» است، نه «' . $username . '»';
    }
    foreach (['volume', 'data_limit'] as $key) {
        if (isset($a[$key]) && is_numeric($a[$key]) && (int) round((float) $a[$key]) !== $bytes) {
            $out[] = 'سهمیه روی پنل ' . number_format((int) round((float) $a[$key])) . ' بایت است، نه ' . number_format($bytes) . ' بایت (' . number_format($gb) . ' گیگابایت)';
            break;
        }
    }
    foreach (['userLimit', 'user_limit', 'max_users', 'maxUsers'] as $key) {
        if (isset($a[$key]) && is_numeric($a[$key]) && (int) round((float) $a[$key]) !== $maxUsers) {
            $out[] = 'سقف کاربر روی پنل ' . number_format((int) round((float) $a[$key])) . ' نفر است، نه ' . number_format($maxUsers) . ' نفر';
            break;
        }
    }
    if (isset($a['role']) && is_string($a['role']) && $a['role'] !== 'resale') {
        $out[] = 'نقش نماینده روی پنل «' . $a['role'] . '» است، نه resale';
    }
    $status = strtolower(trim((string) ($a['status'] ?? '')));
    if (in_array($status, ['disabled', 'inactive', 'suspended', 'blocked'], true)) {
        $out[] = 'وضعیت نماینده روی پنل فعال نیست (' . $status . ')';
    }
    foreach (['disabled', 'is_disabled'] as $key) {
        if (array_key_exists($key, $a) && ($a[$key] === true || $a[$key] === 1 || $a[$key] === '1')) {
            $out[] = 'نماینده روی پنل غیرفعال است';
            break;
        }
    }
    foreach (['enabled', 'is_active'] as $key) {
        if (array_key_exists($key, $a) && ($a[$key] === false || $a[$key] === 0 || $a[$key] === '0')) {
            $out[] = 'نماینده روی پنل فعال نیست';
            break;
        }
    }
    if (isset($a['expiry']) && is_numeric($a['expiry']) && (int) $a['expiry'] > 0 && (int) $a['expiry'] <= time()) {
        $out[] = 'اعتبار نماینده روی پنل به پایان رسیده است';
    }
    return array_values(array_unique($out));
}

/**
 * نام انتخابی مشتری روی پنل گرفته شده است: سفارش و پرداخت حفظ می‌شود و سفارش در وضعیت
 * username_taken می‌ماند تا مشتری نام تازه بفرستد؛ اطلاع‌رسانی به مشتری و مدیر با deliver_paid_order است.
 */
function nx_mark_username_taken(string $orderId, string $error): void
{
    $error = panel_error_sanitize($error);
    q("UPDATE nx_resellers SET status = 'error', last_error = ? WHERE order_id = ?", [mb_substr($error, 0, 500), $orderId]);
    q("UPDATE orders SET status = 'username_taken' WHERE id = ? AND status = 'nx_creating'", [$orderId]);
}

/**
 * ساخت نمایندگی روی پنل متصل به پلن و تحویل آن به خریدار.
 * نام نماینده از انتخاب مشتری یا قالب snapshot سفارش می‌آید؛ نام تصادفیِ برخوردخورده با نام تازه
 * از همان قالب جایگزین می‌شود و نام انتخابیِ گرفته‌شده سفارش را به username_taken می‌برد.
 * پس از ساخت، نماینده از پنل دوباره خوانده و با سفارش مقایسه می‌شود؛ تحویل فقط پس از تأیید ثبت می‌شود.
 */
function nx_create_reseller_for_order(string $orderId): array
{
    $order = one('SELECT o.*, p.name AS product_name, p.nx_enabled, p.nx_panel_id, p.nx_data_gb, p.nx_days, p.nx_max_users
                  FROM orders o LEFT JOIN products p ON p.id = o.product_id WHERE o.id = ?', [$orderId]);
    if (!$order) {
        return ['ok' => false, 'error' => 'این سفارش پیدا نشد.'];
    }
    $fromSnap = (string) ($order['snap_kind'] ?? '') === 'nx';
    if (!$fromSnap && (int) ($order['nx_enabled'] ?? 0) !== 1) {
        return ['ok' => false, 'error' => 'فروش نمایندگی نکسورا / NX برای این پلن فعال نشده است.'];
    }
    if (!in_array($order['status'], ['waiting_admin', 'waiting_panel_details', 'nx_error', 'nx_creating', 'username_taken'], true)) {
        return ['ok' => false, 'error' => 'وضعیت فعلی سفارش اجازه‌ی ساخت نمایندگی نمی‌دهد.'];
    }
    $snapPanelId = $fromSnap ? (int) ($order['snap_panel_id'] ?? 0) : (int) ($order['nx_panel_id'] ?? 0);
    $panel = $snapPanelId > 0 ? nx_panel($snapPanelId) : null;
    if ($panel === null) {
        return ['ok' => false, 'error' => 'پنل نکسورا / NX متصل به این پلن پیدا نشد. از بخش «مدیریت پنل» پنل را دوباره به پلن متصل کنید.'];
    }
    if ((int) $panel['enabled'] !== 1) {
        return ['ok' => false, 'error' => 'پنل «' . (string) $panel['name'] . '» غیرفعال است. ابتدا آن را از بخش «مدیریت پنل» فعال کنید.'];
    }

    $existing = one('SELECT * FROM nx_resellers WHERE order_id = ?', [$orderId]);
    if ($existing && $existing['status'] === 'delivered') {
        return ['ok' => true, 'already' => true, 'message' => 'این نمایندگی قبلاً ساخته و تحویل شده است.'];
    }
    // اگر ساخت نمایندگی به دلیل خطا یا وقفه ناتمام مانده باشد، پس از ۱۰ دقیقه می‌توان دوباره تلاش کرد؛
    // پیش از ساخت، وجود نماینده با همان نام کاربری بررسی می‌شود تا نمونه‌ی تکراری ساخته نشود.
    if ($existing && $existing['status'] === 'creating') {
        $started = strtotime((string) ($existing['created_at'] ?? '')) ?: 0;
        if ($started > 0 && $started > time() - 600) {
            return ['ok' => false, 'error' => 'ساخت نمایندگی این سفارش هم‌اکنون در حال انجام است؛ لطفاً چند لحظه صبر کنید.'];
        }
    }

    $gb = $fromSnap ? (int) $order['snap_data_gb'] : (int) $order['nx_data_gb'];
    $days = $fromSnap ? (int) $order['snap_days'] : (int) $order['nx_days'];
    $max = $fromSnap ? (int) $order['snap_max_users'] : (int) $order['nx_max_users'];
    if ($gb < 1 || $gb > 100000 || $days < 1 || $days > 3650 || $max < 1 || $max > 100000) {
        return ['ok' => false, 'error' => 'تنظیمات سهمیه، مدت اعتبار یا سقف کاربر این پلن کامل نیست یا خارج از محدوده‌ی مجاز است.'];
    }

    $chosen = trim((string) ($order['chosen_username'] ?? ''));
    if ($chosen !== '' && function_exists('reseller_username_validate')) {
        $nameError = reseller_username_validate($chosen);
        if ($nameError !== '') {
            return ['ok' => false, 'error' => 'نام کاربری انتخابی معتبر نیست: ' . $nameError];
        }
    }
    $productName = trim((string) ($order['product_name'] ?? ''));
    $template = (string) ($order['snap_username_template'] ?? '');
    $makeRandomName = static function () use ($template, $orderId, $order, $productName): string {
        // قالب خالی یعنی پیش‌فرض nx_{order}_{random}؛ خود تابع دامنه آن را اعمال می‌کند.
        return reseller_username_from_template($template, 'nx', $orderId, (int) $order['user_id'], $productName);
    };
    // نام تازه‌ی برخوردخورده: از قالب، متفاوت از نام فعلی و بدون برخورد با رکورد نماینده‌ی سفارش دیگری.
    $renameRandom = function () use ($makeRandomName, $orderId, &$creds, &$priorUsername, &$priorPanelAdminId): void {
        $fresh = $makeRandomName();
        for ($i = 0; $i < 5 && ($fresh === $creds['username']
            || (int) scalar('SELECT COUNT(*) FROM nx_resellers WHERE username = ? AND order_id <> ?', [$fresh, $orderId]) > 0); $i++) {
            $fresh = $makeRandomName();
            if ($fresh === $creds['username']) {
                // قالب بدون {random} هر بار همان نام را می‌دهد؛ پسوند تصادفی برخورد را می‌شکند.
                $fresh = substr($fresh, 0, 29) . '_' . bin2hex(random_bytes(2));
            }
        }
        $creds['username'] = $fresh;
        $priorUsername = '';
        $priorPanelAdminId = 0;
        q('UPDATE nx_resellers SET username = ?, panel_admin_id = NULL WHERE order_id = ?', [$fresh, $orderId]);
    };
    // سابقه‌ی رکورد پیش از همگام‌سازی نام نگه داشته می‌شود تا نماینده‌ی همین سفارش از حساب دیگران جدا شود.
    $priorUsername = $existing ? (string) $existing['username'] : '';
    $priorPanelAdminId = $existing ? (int) ($existing['panel_admin_id'] ?? 0) : 0;
    $priorTaken = $order['status'] === 'username_taken'
        || ($existing && str_contains((string) ($existing['last_error'] ?? ''), 'نام کاربری انتخابی'));
    $desiredUsername = $chosen !== '' ? $chosen
        : ($priorUsername !== '' ? $priorUsername : $makeRandomName());

    if ($existing) {
        $password = nx_decrypt_value((string) $existing['password_enc'], 'nx-reseller-v1');
        if ($password === '') {
            return ['ok' => false, 'error' => 'رمز این نمایندگی به‌صورت امن قابل بازیابی نیست؛ برای جلوگیری از ساخت نمایندگی تکراری، عملیات متوقف شد.'];
        }
        $creds = ['username' => $desiredUsername, 'password' => $password];
    } else {
        $creds = ['username' => $desiredUsername, 'password' => nx_random_credentials($orderId)['password']];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (!$existing) {
            // تاریخ انقضا هنگام تحویل موفق ثبت می‌شود، نه از نخستین تلاش برای ساخت.
            q("INSERT INTO nx_resellers (order_id, user_id, username, password_enc, panel_id, status, expires_at, created_at)
               VALUES (?, ?, ?, ?, ?, 'creating', NULL, ?)",
                [$orderId, (int) $order['user_id'], $creds['username'], nx_encrypt_value($creds['password'], 'nx-reseller-v1'),
                    (int) $panel['id'], now()]);
        } else {
            // نام تازه‌ی مشتری با رکورد خطادار همگام می‌شود؛ رمز قبلی می‌ماند و شناسه‌ی نماینده‌ی نام قبلی کنار گذاشته می‌شود.
            $renamed = $priorUsername !== $creds['username'];
            q("UPDATE nx_resellers SET username = ?, status = 'creating', last_error = NULL, panel_id = ?,
               panel_admin_id = ?, created_at = ? WHERE order_id = ?",
                [$creds['username'], (int) $panel['id'], $renamed ? null : ($priorPanelAdminId > 0 ? $priorPanelAdminId : null),
                    now(), $orderId]);
            if ($renamed) {
                $priorPanelAdminId = 0;
            }
        }
        q("UPDATE orders SET status = 'nx_creating' WHERE id = ?", [$orderId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SimorghBot nx_create] ' . $e->getMessage());
        // نام انتخابی در رکورد نماینده‌ی سفارش دیگری هم یکتاست؛ چنین نامی گرفته‌شده حساب می‌شود.
        if ($chosen !== '' && $e instanceof PDOException && (string) $e->getCode() === '23000') {
            q("UPDATE orders SET status = 'username_taken' WHERE id = ?
               AND status IN ('waiting_admin', 'waiting_panel_details', 'nx_error', 'username_taken')", [$orderId]);
            return ['ok' => false, 'username_taken' => true,
                'error' => 'نام کاربری انتخابی «' . $chosen . '» قبلاً برای نمایندگی دیگری ثبت شده است؛ سفارش و پرداخت حفظ شد و پس از انتخاب نام تازه، ساخت ادامه پیدا می‌کند.'];
        }
        return ['ok' => false, 'error' => 'ثبت وضعیت سفارش در پایگاه‌داده انجام نشد.'];
    }

    $adminId = null;
    $builtOnPanel = false;
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $found = nx_find_admin($panel, $creds['username']);
        if (!$found['ok']) {
            $msg = 'بررسی وجود نماینده‌ی قبلی انجام نشد: ' . $found['error'];
            nx_mark_failed($orderId, $msg);
            return ['ok' => false, 'error' => $msg . ' برای جلوگیری از ساخت نمایندگی تکراری، عملیات متوقف شد.'];
        }
        if ($found['admin'] !== null) {
            $a = $found['admin'];
            $mismatches = nx_reseller_mismatches($a, $creds['username'], $gb, $max);
            $definitelyOurs = $priorPanelAdminId > 0 && $priorPanelAdminId === (int) $a['id'];
            $assumedOurs = $definitelyOurs || ($priorUsername === $creds['username'] && !$priorTaken);
            if ($mismatches === [] && $assumedOurs) {
                // تلاش دوباره‌ی همان سفارش: نماینده‌ی موجود دقیقاً با مشخصات سفارش می‌خواند و دومی ساخته نمی‌شود.
                $adminId = (int) $a['id'];
                $builtOnPanel = true;
                break;
            }
            if ($definitelyOurs) {
                $msg = 'نماینده‌ی ساخته‌شده‌ی این سفارش روی پنل نکسورا / NX با مشخصات سفارش نمی‌خواند: ' . implode('؛ ', $mismatches) . '.';
                nx_mark_failed($orderId, $msg);
                return ['ok' => false, 'error' => $msg . ' برای جلوگیری از تحویل اشتباه، عملیات متوقف شد و نیازمند بررسی مدیر است.'];
            }
            if ($chosen !== '') {
                $msg = 'نام کاربری انتخابی «' . $chosen . '» روی پنل نکسورا / NX گرفته شده است'
                    . ($mismatches !== [] ? ' و مشخصات نماینده‌ی موجود با این سفارش نمی‌خواند (' . implode('؛ ', $mismatches) . ')' : ' و سابقه‌ی ساخت آن برای این سفارش وجود ندارد')
                    . '؛ سفارش و پرداخت حفظ شد و پس از انتخاب نام تازه، ساخت ادامه پیدا می‌کند.';
                nx_mark_username_taken($orderId, $msg);
                return ['ok' => false, 'username_taken' => true, 'error' => $msg];
            }
            // برخورد نام تصادفی: نام تازه از قالب ساخته و رکورد نماینده به‌روز می‌شود.
            if ($attempt >= 4) {
                $msg = 'نام کاربری تصادفی نمایندگی نکسورا / NX پس از چند تلاش هم روی پنل آزاد نبود؛ لطفاً دوباره تلاش کنید.';
                nx_mark_failed($orderId, $msg);
                return ['ok' => false, 'error' => $msg];
            }
            $renameRandom();
            continue;
        }

        $payload = nx_admin_payload($creds['username'], $creds['password'], $gb * 1024 * 1024 * 1024, time() + $days * 86400, $max);
        $created = nx_request((string) $panel['url'], nx_panel_token($panel), 'POST', NX_PATH_ADMINS, $payload, 'simorgh-nx-' . $orderId . '-' . substr(hash('sha256', $creds['username']), 0, 12));
        if (!$created['ok']) {
            if ((int) ($created['status'] ?? 0) === 409) {
                // نام بین بررسی و ساخت گرفته شده است.
                if ($chosen !== '') {
                    $msg = 'نام کاربری انتخابی «' . $chosen . '» روی پنل نکسورا / NX گرفته شده است؛ سفارش و پرداخت حفظ شد و پس از انتخاب نام تازه، ساخت ادامه پیدا می‌کند.';
                    nx_mark_username_taken($orderId, $msg);
                    return ['ok' => false, 'username_taken' => true, 'error' => $msg];
                }
                if ($attempt < 4) {
                    $renameRandom();
                    continue;
                }
            }
            $msg = 'ساخت نمایندگی در پنل نکسورا / NX انجام نشد: ' . nx_explain_error($created);
            nx_mark_failed($orderId, $msg);
            return ['ok' => false, 'error' => $msg];
        }
        $builtOnPanel = true;
        $adminId = (is_array($created['data']) && is_numeric($created['data']['id'] ?? null))
            ? (int) $created['data']['id'] : null;
        break;
    }
    if (!$builtOnPanel) {
        $msg = 'ساخت نمایندگی نکسورا / NX پس از چند تلاش انجام نشد؛ لطفاً دوباره تلاش کنید.';
        nx_mark_failed($orderId, $msg);
        return ['ok' => false, 'error' => $msg];
    }
    if ($adminId !== null && $adminId > 0) {
        q('UPDATE nx_resellers SET panel_admin_id = ? WHERE order_id = ?', [$adminId, $orderId]);
    }

    // نماینده از پنل دوباره خوانده و با سفارش مقایسه می‌شود؛ مغایرت یا خوانده نشدن یعنی تحویل موفق نیست.
    $verify = nx_find_admin($panel, $creds['username']);
    if (!$verify['ok'] || $verify['admin'] === null) {
        $msg = !$verify['ok']
            ? 'نمایندگی در پنل نکسورا / NX ساخته شد، اما خواندن دوباره‌ی آن برای تأیید تحویل انجام نشد: ' . $verify['error']
            : 'نمایندگی در پنل نکسورا / NX ساخته شد، اما هنگام خواندن دوباره روی پنل پیدا نشد.';
        nx_mark_failed($orderId, $msg);
        return ['ok' => false, 'error' => $msg . ' تحویل ثبت نشد؛ پیش از تلاش دوباره، پنل را بررسی کنید.'];
    }
    $mismatches = nx_reseller_mismatches($verify['admin'], $creds['username'], $gb, $max);
    if ($adminId !== null && $adminId > 0 && (int) $verify['admin']['id'] !== $adminId) {
        $mismatches[] = 'شناسه‌ی نماینده‌ی خوانده‌شده از پنل با شناسه‌ی ساخته‌شده یکی نیست';
    }
    if ($mismatches !== []) {
        $msg = 'نماینده‌ی خوانده‌شده از پنل نکسورا / NX با مشخصات سفارش نمی‌خواند: ' . implode('؛ ', $mismatches) . '.';
        nx_mark_failed($orderId, $msg);
        return ['ok' => false, 'error' => $msg . ' تحویل ثبت نشد و نیازمند بررسی مدیر است.'];
    }
    $adminId = (int) $verify['admin']['id'];
    q('UPDATE nx_resellers SET panel_admin_id = ? WHERE order_id = ?', [$adminId, $orderId]);

    // در متن ذخیره‌شده در پایگاه‌داده رمز عبور نیست؛ رمز کامل فقط در پیام تحویل برای خریدار ارسال می‌شود.
    $panelUrl = rtrim((string) $panel['url'], '/') . '/';
    $deliveryProduct = $productName !== '' ? $productName : (string) $panel['name'];
    $storedDetail = reseller_delivery_text('نکسورا / NX', $deliveryProduct, $panelUrl,
        $creds['username'], '••••••••', $gb, $max, $days);
    $detail = reseller_delivery_text('نکسورا / NX', $deliveryProduct, $panelUrl,
        $creds['username'], $creds['password'], $gb, $max, $days);

    try {
        $pdo->beginTransaction();
        $resellerUpdate = q("UPDATE nx_resellers SET status = 'delivered', data_limit = ?, max_users = ?, days = ?,
                             delivered_at = ?, expires_at = DATE_ADD(NOW(), INTERVAL ? DAY), last_error = NULL, suspended = 0
                             WHERE order_id = ? AND status = 'creating'",
            [$gb * 1024 * 1024 * 1024, $max, $days, now(), $days, $orderId]);
        $orderUpdate = q("UPDATE orders SET status = 'completed', panel_details = ? WHERE id = ? AND status = 'nx_creating'",
            [$storedDetail, $orderId]);
        if ($resellerUpdate->rowCount() !== 1 || $orderUpdate->rowCount() !== 1) {
            throw new RuntimeException('وضعیت سفارش هنگام ثبت تحویل تغییر کرده بود.');
        }
        q('INSERT INTO panels (user_id, title, details, status, order_id, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [(int) $order['user_id'], $deliveryProduct, $storedDetail, 'active', $orderId, now()]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        nx_mark_failed($orderId, 'ثبت نهایی تحویل در ربات انجام نشد: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'نمایندگی در پنل ساخته شد، اما ثبت نهایی آن در ربات انجام نشد. لطفاً دوباره تلاش کنید و اگر مشکل ادامه داشت، پنل را بررسی کنید.'];
    }

    $sent = send_text((int) $order['user_id'], $detail);
    if (empty($sent['ok'])) {
        $sent = send_text((int) $order['user_id'], $detail);
    }
    if (empty($sent['ok'])) {
        panel_notify_full_admins('⚠️ نمایندگی نکسورا / NX ساخته شد، اما پیام تحویل به خریدار نرسید.' . "\n"
            . 'شماره سفارش: <code>' . h($orderId) . '</code>' . "\n"
            . 'نام کاربری: <code>' . h($creds['username']) . '</code>');
    }
    if (function_exists('referral_credit_first_order')) {
        referral_credit_first_order((int) $order['user_id']);
    }
    send_purchase_report($orderId, '✅ نمایندگی نکسورا / NX ساخته و تحویل داده شد', '✅');
    return ['ok' => true, 'username' => $creds['username'], 'delivery_failed' => empty($sent['ok'])];
}

/**
 * تعلیق نماینده‌ی این سفارش پس از رد سفارش و بازگشت وجه.
 * در کد و مستندات داخل پروژه مسیر تعلیق نماینده‌ی نکسورا / NX (PUT/PATCH روی /admins/{id}) مشخص نیست،
 * پس درخواست حدسی به پنل فرستاده نمی‌شود: وضعیت داخلی suspended ثبت و از مدیر اصلی خواسته می‌شود
 * نماینده را دستی روی پنل تعلیق کند. خروجی false یعنی تعلیق روی خود پنل انجام نشده است.
 */
function nx_suspend_reseller_for_order(string $orderId): bool
{
    $reseller = one('SELECT * FROM nx_resellers WHERE order_id = ?', [$orderId]);
    if ($reseller === null) {
        return true; // نماینده‌ای برای این سفارش ساخته نشده است.
    }
    if ((string) $reseller['status'] === 'suspended') {
        return false; // قبلاً ثبت و به مدیر اطلاع داده شده است؛ هشدار تکراری فرستاده نمی‌شود.
    }
    if (in_array((string) $reseller['status'], ['deleted', 'expired'], true)) {
        q("UPDATE panels SET status = 'expired' WHERE order_id = ? AND status = 'active'", [$orderId]);
        return true; // اعتبار نماینده تمام شده و روی پنل فعال نیست.
    }
    if ((int) ($reseller['panel_admin_id'] ?? 0) <= 0
        && str_contains((string) ($reseller['last_error'] ?? ''), 'نام کاربری انتخابی')) {
        // ساخت به دلیل گرفته بودن نام انتخابی متوقف شده بود؛ آن حساب روی پنل مال این سفارش نیست.
        q("UPDATE nx_resellers SET status = 'suspended', suspended = 1 WHERE order_id = ?", [$orderId]);
        q("UPDATE panels SET status = 'expired' WHERE order_id = ? AND status = 'active'", [$orderId]);
        return true;
    }
    $panel = (int) ($reseller['panel_id'] ?? 0) > 0 ? nx_panel((int) $reseller['panel_id']) : null;
    $onPanel = (int) ($reseller['panel_admin_id'] ?? 0) > 0
        || in_array((string) $reseller['status'], ['delivered', 'expired'], true);
    $checkFailed = false;
    if (!$onPanel && $panel !== null) {
        $found = nx_find_admin($panel, (string) $reseller['username']);
        if ($found['ok']) {
            $onPanel = $found['admin'] !== null;
            if ($onPanel) {
                q('UPDATE nx_resellers SET panel_admin_id = ? WHERE order_id = ?', [(int) $found['admin']['id'], $orderId]);
            }
        } else {
            $checkFailed = true;
        }
    } elseif (!$onPanel && $panel === null) {
        $checkFailed = true;
    }
    if (!$onPanel && !$checkFailed) {
        q("UPDATE nx_resellers SET status = 'suspended', suspended = 1, last_error = NULL WHERE order_id = ?", [$orderId]);
        q("UPDATE panels SET status = 'expired' WHERE order_id = ? AND status = 'active'", [$orderId]);
        return true;
    }
    $note = $checkFailed
        ? 'وجود نماینده روی پنل نکسورا / NX بررسی نشد؛ مدیر باید دستی بررسی و در صورت وجود، آن را تعلیق کند.'
        : 'تعلیق خودکار نماینده روی پنل نکسورا / NX در API مستند پروژه نیست؛ مدیر باید آن را دستی روی پنل تعلیق کند.';
    q("UPDATE nx_resellers SET status = 'suspended', suspended = 1, last_error = ? WHERE order_id = ?",
        [mb_substr($note, 0, 500), $orderId]);
    q("UPDATE panels SET status = 'expired' WHERE order_id = ? AND status = 'active'", [$orderId]);
    panel_notify_full_admins('⚠️ نماینده‌ی نکسورا / NX سفارش ردشده باید دستی تعلیق شود.' . "\n"
        . 'شماره سفارش: <code>' . h($orderId) . '</code>' . "\n"
        . 'نام کاربری: <code>' . h((string) $reseller['username']) . '</code>' . "\n"
        . ($panel !== null ? 'پنل: <b>' . h((string) $panel['name']) . '</b>' . "\n" : '')
        . h($note));
    return false;
}

/* ------------------------------------------------------------ انقضا */

/**
 * انقضای نمایندگی را خود پنل نکسورا / NX با فیلد expiry اعمال می‌کند؛ ربات فقط وضعیت را به‌روز و مدیر را مطلع می‌کند.
 */
function nx_expire_tick(): int
{
    // سفارش‌های ناتمامِ ساخت نمایندگی به وضعیت خطا برمی‌گردند تا مدیر بتواند دوباره تلاش کند.
    foreach (rows("SELECT order_id FROM nx_resellers WHERE status = 'creating' AND created_at IS NOT NULL
                   AND created_at <= DATE_SUB(NOW(), INTERVAL 10 MINUTE) LIMIT 50") as $stale) {
        $claimed = q("UPDATE nx_resellers SET status = 'error', last_error = ?
                      WHERE order_id = ? AND status = 'creating'
                        AND created_at <= DATE_SUB(NOW(), INTERVAL 10 MINUTE)",
            ['ساخت نمایندگی ناتمام ماند؛ لطفاً دوباره تلاش کنید.', $stale['order_id']]);
        if ($claimed->rowCount() === 1) {
            q("UPDATE orders SET status = 'nx_error' WHERE id = ? AND status = 'nx_creating'", [$stale['order_id']]);
            panel_notify_full_admins('⚠️ ساخت نمایندگی نکسورا / NX ناتمام ماند و سفارش برای تلاش دوباره آماده شد.' . "\n"
                . 'شماره سفارش: <code>' . h((string) $stale['order_id']) . '</code>');
        }
    }
    $count = 0;
    foreach (rows("SELECT * FROM nx_resellers WHERE status = 'delivered' AND expires_at <= NOW() LIMIT 50") as $a) {
        // فقط یک اجرای هم‌زمان وضعیت را تغییر می‌دهد؛ نمایندگی‌های تمدیدشده با تاریخ انقضای تازه منقضی نمی‌شوند.
        $done = q("UPDATE nx_resellers SET status = 'expired'
                   WHERE order_id = ? AND status = 'delivered' AND expires_at <= NOW()", [$a['order_id']]);
        if ($done->rowCount() !== 1) {
            continue;
        }
        // رکورد سرویس کاربر هم منقضی می‌شود تا «پنل‌های من» و آمار درست بمانند.
        q("UPDATE panels SET status = 'expired' WHERE order_id = ? AND status = 'active'", [$a['order_id']]);
        $count++;
        panel_notify_full_admins('⏰ اعتبار نمایندگی نکسورا / NX با نام کاربری ' . h((string) $a['username']) . ' به پایان رسید.');
    }
    return $count;
}

/* ------------------------------------------------------------ ویرایش و همگام‌سازی نماینده */

/** رکورد نماینده را با شناسه‌ی داخلی یا شماره سفارش پیدا می‌کند. */
function nx_reseller_row(int|string $idOrOrder): ?array
{
    return is_int($idOrOrder) || ctype_digit((string) $idOrOrder)
        ? one('SELECT * FROM nx_resellers WHERE id = ?', [(int) $idOrOrder])
        : one('SELECT * FROM nx_resellers WHERE order_id = ?', [(string) $idOrOrder]);
}

/**
 * همگام‌سازی وضعیت نماینده از پنل: مصرف، سهمیه، سقف کاربر، تاریخ پایان اعتبار و تعلیق.
 * تعلیق در نکسورا / NX مسیر مستقل ندارد؛ نماینده‌ی تحویل‌شده‌ای که تاریخ پایان اعتبارش روی پنل
 * گذشته باشد تعلیق‌شده حساب می‌شود و تاریخ قبلی آن در prev_expiry_at نگه داشته شده است.
 */
function nx_sync_reseller(int|string $idOrOrder): array
{
    $reseller = nx_reseller_row($idOrOrder);
    if ($reseller === null) {
        return ['ok' => false, 'error' => 'نماینده پیدا نشد.'];
    }
    $panel = (int) ($reseller['panel_id'] ?? 0) > 0 ? nx_panel((int) $reseller['panel_id']) : null;
    if ($panel === null) {
        return ['ok' => false, 'error' => 'پنل این نماینده پیدا نشد؛ شاید پنل آن از فهرست پنل‌ها حذف شده باشد.'];
    }
    $found = nx_find_admin($panel, (string) $reseller['username']);
    if (!$found['ok']) {
        return ['ok' => false, 'error' => 'وضعیت نماینده از پنل خوانده نشد: ' . $found['error']];
    }
    if ($found['admin'] === null) {
        q('UPDATE nx_resellers SET synced_at = ?, last_error = ? WHERE id = ?',
            [now(), 'نماینده روی پنل پیدا نشد.', (int) $reseller['id']]);
        return ['ok' => false, 'error' => 'این نماینده روی پنل پیدا نشد؛ شاید حذف شده باشد.', 'missing' => true];
    }
    $admin = $found['admin'];
    $used = (int) ($reseller['used_traffic'] ?? 0);
    foreach (['used', 'volume_used', 'used_traffic', 'used_volume', 'volumeUsed'] as $key) {
        if (is_numeric($admin[$key] ?? null)) {
            $used = max(0, (int) round((float) $admin[$key]));
            break;
        }
    }
    $limit = (int) ($reseller['data_limit'] ?? 0);
    foreach (['volume', 'data_limit'] as $key) {
        if (is_numeric($admin[$key] ?? null)) {
            $limit = max(0, (int) round((float) $admin[$key]));
            break;
        }
    }
    $maxUsers = (int) ($reseller['max_users'] ?? 0);
    foreach (['userLimit', 'user_limit', 'max_users', 'maxUsers'] as $key) {
        if (is_numeric($admin[$key] ?? null)) {
            $maxUsers = max(0, (int) round((float) $admin[$key]));
            break;
        }
    }
    $expiryUnix = is_numeric($admin['expiry'] ?? null) ? (int) $admin['expiry'] : 0;
    $expiresAt = $expiryUnix > 0 ? date('Y-m-d H:i:s', $expiryUnix) : ($reseller['expires_at'] ?? null);
    $suspended = (int) ($reseller['suspended'] ?? 0);
    if ((string) $reseller['status'] === 'suspended') {
        $suspended = 1;
    } elseif ((string) $reseller['status'] === 'delivered' && $expiryUnix > 0) {
        $suspended = $expiryUnix <= time() ? 1 : 0;
    }
    $panelAdminId = is_numeric($admin['id'] ?? null) ? (int) $admin['id'] : (int) ($reseller['panel_admin_id'] ?? 0);
    // اگر تعلیق روی خود پنل برداشته شده باشد، تاریخ ذخیره‌شده‌ی تعلیق دیگر لازم نیست.
    $prevExpiryAt = (string) $reseller['status'] === 'delivered' && $expiryUnix > time()
        ? null : ($reseller['prev_expiry_at'] ?? null);
    q('UPDATE nx_resellers SET used_traffic = ?, data_limit = ?, max_users = ?, expires_at = ?, suspended = ?,
       prev_expiry_at = ?, panel_admin_id = ?, panel_id = ?, synced_at = ?, last_error = NULL WHERE id = ?',
        [$used, $limit, $maxUsers, $expiresAt, $suspended, $prevExpiryAt,
            $panelAdminId > 0 ? $panelAdminId : null, (int) $panel['id'], now(), (int) $reseller['id']]);
    return ['ok' => true, 'error' => '', 'used_traffic' => $used, 'data_limit' => $limit,
        'max_users' => $maxUsers, 'expires_at' => $expiresAt, 'suspended' => $suspended === 1,
        'panel_admin_id' => $panelAdminId, 'admin' => $admin];
}

/**
 * ویرایش نماینده روی پنل نکسورا / NX: حجم، سقف کاربر، تاریخ پایان اعتبار، رمز، تعلیق/فعال‌سازی و حذف.
 * کلیدهای $changes: data_limit_bytes، max_users، expiry_unix، password (خالی یعنی ساخت رمز تازه)،
 * suspend (bool)، delete (bool).
 *
 * ویرایش با PUT /api/v1/admins/{id} انجام می‌شود و نام کاربری و نقش resale در هر درخواست فرستاده می‌شود؛
 * بقیه‌ی فیلدها از وضعیت فعلی پنل خوانده و با تغییرات ترکیب می‌شوند تا چیزی ناخواسته بازنشانی نشود.
 * تعلیق مسیر مستقل ندارد: تاریخ پایان اعتبار فعلی در prev_expiry_at ذخیره و expiry پنل به گذشته برده می‌شود؛
 * فعال‌سازی همان تاریخ ذخیره‌شده را برمی‌گرداند.
 */
function nx_update_reseller(int|string $idOrOrder, array $changes): array
{
    $reseller = nx_reseller_row($idOrOrder);
    if ($reseller === null) {
        return ['ok' => false, 'error' => 'نماینده پیدا نشد.'];
    }
    $panel = (int) ($reseller['panel_id'] ?? 0) > 0 ? nx_panel((int) $reseller['panel_id']) : null;
    if ($panel === null) {
        return ['ok' => false, 'error' => 'پنل این نماینده پیدا نشد؛ شاید پنل آن از فهرست پنل‌ها حذف شده باشد.'];
    }
    $token = nx_panel_token($panel);
    if ($token === '') {
        return ['ok' => false, 'error' => 'توکن پنل این نماینده قابل بازیابی نیست؛ اتصال پنل را از بخش «مدیریت پنل» بررسی کنید.'];
    }
    // وضعیت فعلی نماینده از خود پنل خوانده می‌شود؛ هم شناسه‌ی نماینده قطعی می‌شود و هم مقادیر
    // فعلی حجم، سقف کاربر و تاریخ پایان اعتبار برای ترکیب با تغییرات در دست است.
    $found = nx_find_admin($panel, (string) $reseller['username']);
    if (!$found['ok']) {
        return ['ok' => false, 'error' => 'وضعیت نماینده از پنل خوانده نشد: ' . $found['error']];
    }
    if ($found['admin'] === null) {
        q('UPDATE nx_resellers SET synced_at = ?, last_error = ? WHERE id = ?',
            [now(), 'نماینده روی پنل پیدا نشد.', (int) $reseller['id']]);
        return ['ok' => false, 'error' => 'این نماینده روی پنل پیدا نشد؛ شاید حذف شده باشد.', 'missing' => true];
    }
    $admin = $found['admin'];
    $panelAdminId = (int) $admin['id'];
    $path = NX_PATH_ADMINS . '/' . $panelAdminId;

    if (!empty($changes['delete'])) {
        $r = nx_request((string) $panel['url'], $token, 'DELETE', $path);
        if (!$r['ok'] && (int) ($r['status'] ?? 0) !== 404) {
            return ['ok' => false, 'error' => 'حذف نماینده انجام نشد: ' . nx_explain_error($r)];
        }
        q("UPDATE nx_resellers SET status = 'deleted', suspended = 1, panel_admin_id = ?, synced_at = ?, last_error = NULL WHERE id = ?",
            [$panelAdminId, now(), (int) $reseller['id']]);
        q("UPDATE panels SET status = 'expired' WHERE order_id = ? AND status = 'active'", [(string) $reseller['order_id']]);
        return ['ok' => true, 'error' => '', 'deleted' => true];
    }

    $currentLimit = (int) ($reseller['data_limit'] ?? 0);
    foreach (['volume', 'data_limit'] as $key) {
        if (is_numeric($admin[$key] ?? null)) {
            $currentLimit = max(0, (int) round((float) $admin[$key]));
            break;
        }
    }
    $currentMaxUsers = (int) ($reseller['max_users'] ?? 0);
    foreach (['userLimit', 'user_limit', 'max_users', 'maxUsers'] as $key) {
        if (is_numeric($admin[$key] ?? null)) {
            $currentMaxUsers = max(0, (int) round((float) $admin[$key]));
            break;
        }
    }
    $currentExpiry = is_numeric($admin['expiry'] ?? null) && (int) $admin['expiry'] > 0
        ? (int) $admin['expiry']
        : (strtotime((string) ($reseller['expires_at'] ?? '')) ?: 0);
    $prevExpiry = strtotime((string) ($reseller['prev_expiry_at'] ?? '')) ?: 0;
    $wasSuspended = (int) ($reseller['suspended'] ?? 0) === 1 || (string) $reseller['status'] === 'suspended';

    $newLimit = isset($changes['data_limit_bytes']) ? max(0, (int) $changes['data_limit_bytes']) : $currentLimit;
    $newMaxUsers = isset($changes['max_users']) ? max(1, (int) $changes['max_users']) : max(1, $currentMaxUsers);
    $newExpiry = $currentExpiry;
    $newPrevExpiry = $prevExpiry;
    $suspended = $wasSuspended;
    $expiredRestore = false;
    if (isset($changes['expiry_unix'])) {
        $newExpiry = (int) $changes['expiry_unix'];
        if ($newExpiry <= 0) {
            return ['ok' => false, 'error' => 'تاریخ پایان اعتبار معتبر نیست.'];
        }
        if ($newExpiry > time()) {
            // اعتبار تازه به آینده رفته است؛ تعلیق قبلی هم با همین ویرایش برداشته می‌شود.
            $suspended = false;
            $newPrevExpiry = 0;
        }
    }
    if (array_key_exists('suspend', $changes)) {
        if ($changes['suspend']) {
            if ($wasSuspended && $prevExpiry > 0 && $currentExpiry <= time()) {
                return ['ok' => true, 'error' => '', 'already' => true, 'suspended' => true,
                    'expires_at' => date('Y-m-d H:i:s', $currentExpiry),
                    'prev_expiry_at' => date('Y-m-d H:i:s', $prevExpiry)];
            }
            // تاریخ پایان اعتبار واقعی پیش از تعلیق نگه داشته می‌شود تا فعال‌سازی همان را برگرداند؛
            // اگر نماینده از قبل منقضی شده باشد، همان تاریخ گذشته ذخیره می‌شود.
            $newPrevExpiry = $currentExpiry > 0 ? $currentExpiry : time();
            $newExpiry = time() - 60;
            $suspended = true;
        } else {
            $restore = $prevExpiry > 0 ? $prevExpiry : $currentExpiry;
            if ($restore <= 0) {
                return ['ok' => false, 'error' => 'تاریخ پایان اعتبار قبلی این نماینده ذخیره نشده است؛ برای فعال‌سازی، ابتدا اعتبار آن را تمدید کنید.'];
            }
            $newExpiry = $restore;
            $newPrevExpiry = 0;
            $suspended = false;
            $expiredRestore = $restore <= time();
        }
    }
    if ($newExpiry <= 0) {
        return ['ok' => false, 'error' => 'تاریخ پایان اعتبار این نماینده مشخص نیست؛ ابتدا همگام‌سازی کنید یا اعتبار آن را تمدید کنید.'];
    }

    $mainChanged = isset($changes['data_limit_bytes']) || isset($changes['max_users'])
        || isset($changes['expiry_unix']) || array_key_exists('suspend', $changes);
    if ($mainChanged) {
        // تاریخ قبلی پیش از درخواست روی پنل ذخیره می‌شود تا اگر پاسخ در میانه گم شد،
        // فعال‌سازی بعدی هنوز تاریخ واقعی را داشته باشد؛ در خطای قطعی، مقدار قبلی برمی‌گردد.
        if (!empty($changes['suspend'])) {
            q('UPDATE nx_resellers SET prev_expiry_at = ? WHERE id = ?',
                [date('Y-m-d H:i:s', $newPrevExpiry), (int) $reseller['id']]);
        }
        $body = [
            'username' => (string) $reseller['username'],
            'role' => 'resale',
            'volume' => $newLimit,
            'expiry' => $newExpiry,
            'userLimit' => $newMaxUsers,
        ];
        $r = nx_request((string) $panel['url'], $token, 'PUT', $path, $body);
        if (!$r['ok']) {
            if (!empty($changes['suspend'])) {
                q('UPDATE nx_resellers SET prev_expiry_at = ? WHERE id = ?',
                    [$prevExpiry > 0 ? date('Y-m-d H:i:s', $prevExpiry) : null, (int) $reseller['id']]);
            }
            return ['ok' => false, 'error' => 'ویرایش نماینده انجام نشد: ' . nx_explain_error($r)];
        }
    }

    $newPassword = null;
    if (array_key_exists('password', $changes)) {
        $newPassword = (string) $changes['password'] !== ''
            ? (string) $changes['password']
            : rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        $r = nx_request((string) $panel['url'], $token, 'PUT', $path . '/password', ['password' => $newPassword]);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => 'تغییر رمز نماینده انجام نشد: ' . nx_explain_error($r)
                . ($mainChanged ? ' بقیه‌ی تغییرات این ویرایش روی پنل اعمال شده است.' : '')];
        }
    }

    $status = (string) $reseller['status'];
    if ($suspended) {
        // وضعیت تحویل‌شده می‌ماند تا تعلیق دستی از انقضای طبیعی جدا باشد؛ پرچم suspended تعلیق را نشان می‌دهد.
        if ($status === 'suspended' && !empty($changes['suspend'])) {
            $status = 'delivered';
        }
    } elseif ($newExpiry > time()) {
        if (in_array($status, ['expired', 'suspended'], true)) {
            $status = 'delivered';
        }
    } elseif ($expiredRestore || isset($changes['expiry_unix'])) {
        $status = 'expired';
    }
    $sets = ['data_limit = ?', 'max_users = ?', 'expires_at = ?', 'prev_expiry_at = ?', 'suspended = ?',
        'status = ?', 'panel_admin_id = ?', 'panel_id = ?', 'synced_at = ?', 'last_error = NULL'];
    $params = [$newLimit, $newMaxUsers, date('Y-m-d H:i:s', $newExpiry),
        $newPrevExpiry > 0 ? date('Y-m-d H:i:s', $newPrevExpiry) : null,
        $suspended ? 1 : 0, $status, $panelAdminId, (int) $panel['id'], now()];
    if ($newPassword !== null) {
        $sets[] = 'password_enc = ?';
        $params[] = nx_encrypt_value($newPassword, 'nx-reseller-v1');
    }
    $params[] = (int) $reseller['id'];
    q('UPDATE nx_resellers SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
    if ($suspended || $newExpiry <= time()) {
        q("UPDATE panels SET status = 'expired' WHERE order_id = ? AND status = 'active'", [(string) $reseller['order_id']]);
    } elseif ($status === 'delivered') {
        q("UPDATE panels SET status = 'active' WHERE order_id = ? AND status = 'expired'", [(string) $reseller['order_id']]);
    }
    return ['ok' => true, 'error' => '', 'password' => $newPassword, 'suspended' => $suspended,
        'expired' => $newExpiry <= time() && !$suspended,
        'data_limit' => $newLimit, 'max_users' => $newMaxUsers,
        'expires_at' => date('Y-m-d H:i:s', $newExpiry),
        'prev_expiry_at' => $newPrevExpiry > 0 ? date('Y-m-d H:i:s', $newPrevExpiry) : null];
}

/* ------------------------------------------------------------ انتقال تنظیمات نسخه‌ی تک‌پنلی */

/**
 * تنظیمات قدیمی تک‌پنلی NX، شامل nx_url و nx_token، یک بار به جدول پنل‌ها منتقل می‌شود.
 * پلن‌های فعال NX و نمایندگی‌های قبلی نیز به همین پنل متصل می‌شوند.
 */
function nx_migrate_legacy(): void
{
    if (setting_get('nx_legacy_migrated', '') === '1') {
        return;
    }
    $legacyUrl = trim((string) setting_get('nx_url', ''));
    $legacyToken = trim((string) setting_get('nx_token', ''));
    if ($legacyUrl === '' && $legacyToken === '') {
        setting_set('nx_legacy_migrated', '1'); // تنظیمات قدیمی برای انتقال وجود ندارد
        return;
    }
    $url = nx_normalize_url($legacyUrl);
    $token = nx_decrypt_value($legacyToken, 'nx-v1');
    if ($token === '') {
        $token = nx_decrypt_value($legacyToken); // ممکن است با قالب جدید رمزنگاری ذخیره شده باشد
    }
    if ($url === '' || $token === '') {
        // انتقال فعلاً ممکن نیست؛ وضعیت «انجام شد» ثبت نمی‌شود تا در اجرای بعدی دوباره تلاش شود.
        error_log('[SimorghBot nx_migrate] legacy NX settings present but not migratable yet');
        return;
    }
    $locked = false;
    try {
        $locked = (int) scalar("SELECT GET_LOCK('simorgh_nx_migrate', 5)") === 1;
        if (!$locked || setting_get('nx_legacy_migrated', '') === '1') {
            return;
        }
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $existingPanel = one('SELECT id FROM nx_panels ORDER BY id ASC LIMIT 1');
            if ($existingPanel !== null) {
                $id = (int) $existingPanel['id'];
            } else {
                q('INSERT INTO nx_panels (name, url, token_enc, enabled, last_status, created_at) VALUES (?, ?, ?, 1, ?, ?)',
                    ['NX', $url, nx_encrypt_value($token), 'اتصال موفق — ' . date('Y-m-d H:i'), now()]);
                $id = (int) $pdo->lastInsertId();
            }
            q('UPDATE products SET nx_panel_id = ? WHERE nx_enabled = 1 AND nx_panel_id IS NULL', [$id]);
            q('UPDATE nx_resellers SET panel_id = ? WHERE panel_id IS NULL', [$id]);
            setting_set('nx_legacy_migrated', '1');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    } catch (Throwable $e) {
        // ناموفق بودن انتقال نباید کل ربات را از کار بیندازد؛ در درخواست بعدی دوباره تلاش می‌شود.
        error_log('[SimorghBot nx_migrate] ' . $e->getMessage());
    } finally {
        if ($locked) {
            try { scalar("SELECT RELEASE_LOCK('simorgh_nx_migrate')"); } catch (Throwable $e) { /* با پایان اتصال، قفل خودکار آزاد می‌شود */ }
        }
    }
}
