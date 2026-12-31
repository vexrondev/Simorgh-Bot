<?php
/** PasarGuard reseller-admin integration. Uses official OAuth2 bearer auth and REST endpoints. */
declare(strict_types=1);

/* ------------------------------------------------------------ توابع مشترک پنل‌های NX و PasarGuard */

/** بایت‌های IPv6 بدون وابستگی به افزونه‌ی sockets (inet_pton روی همه‌ی هاست‌ها نیست). */
function panel_ipv6_bytes(string $ip): ?string
{
    if (function_exists('inet_pton') && defined('AF_INET6')) {
        $bin = @inet_pton(AF_INET6, $ip);
        return is_string($bin) && strlen($bin) === 16 ? $bin : null;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
        return null;
    }
    $ip = strtolower($ip);
    if (str_contains($ip, '.')) { // بخش IPv4 پایانی
        $pos = strrpos($ip, ':');
        $v4 = ip2long(substr($ip, $pos + 1));
        if ($v4 === false) return null;
        $ip = substr($ip, 0, $pos + 1) . dechex(($v4 >> 16) & 0xffff) . ':' . dechex($v4 & 0xffff);
    }
    $halves = explode('::', $ip, 2);
    $left = $halves[0] === '' ? [] : explode(':', $halves[0]);
    $right = count($halves) === 2 ? ($halves[1] === '' ? [] : explode(':', $halves[1])) : null;
    if ($right === null && count($left) !== 8) return null;
    if ($right !== null && count($left) + count($right) > 7) return null;
    $groups = $right === null ? $left
        : array_merge($left, array_fill(0, 8 - count($left) - count($right), '0'), $right);
    $bin = '';
    foreach ($groups as $g) {
        if (preg_match('/^[0-9a-f]{1,4}$/', $g) !== 1) return null;
        $bin .= pack('n', hexdec($g));
    }
    return strlen($bin) === 16 ? $bin : null;
}

/** بررسی عمومی بودن IP؛ نشانی‌های خصوصی، رزروشده، loopback و link-local پذیرفته نمی‌شوند. */
function panel_ip_is_public(string $ip): bool
{
    if (str_contains($ip, ':')) {
        $bin = panel_ipv6_bytes($ip);
        if ($bin === null) return false;
        // نشانی IPv4-mapped، مانند ::ffff:127.0.0.1، با همان قواعد IPv4 بررسی می‌شود.
        if (str_starts_with($bin, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            $v4 = substr($bin, 12);
            return panel_ip_is_public(ord($v4[0]) . '.' . ord($v4[1]) . '.' . ord($v4[2]) . '.' . ord($v4[3]));
        }
        $first = ord($bin[0]); $second = ord($bin[1]);
        if ($bin === str_repeat("\0", 15) . "\1" || $bin === str_repeat("\0", 16)) return false;
        if ($first === 0xff) return false;                       // multicast
        if ($first === 0xfe && ($second & 0xc0) === 0x80) return false; // fe80::/10 link-local
        if (($first & 0xfe) === 0xfc) return false;              // fc00::/7 unique-local
        if ($first === 0x20 && $second === 0x01 && ord($bin[2]) === 0x0d && ord($bin[3]) === 0xb8) return false; // بازه‌ی مستندات و مثال
        return true;
    }
    $long = ip2long($ip);
    if ($long === false) return false;
    $ranges = [
        ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
        ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24],
        ['192.88.99.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15],
        ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
    ];
    foreach ($ranges as [$base, $bits]) {
        $mask = $bits === 0 ? 0 : (-1 << (32 - $bits));
        if (($long & $mask) === (ip2long($base) & $mask)) return false;
    }
    return true;
}

/**
 * آدرس پنل فقط وقتی پذیرفته می‌شود که HTTPS باشد، اطلاعات ورود در URL نداشته باشد، مسیر نقطه‌ای مثل ./ و ../ در آن نباشد
 * و به میزبان عمومی اشاره کند؛ تا توکن یا رمز پنل به نشانی داخلی سرور ارسال نشود.
 * دامنه‌ای که به IP خصوصی resolve شود نیز رد می‌شود.
 */
function panel_url_is_public(string $url): bool
{
    static $cache = [];
    if (isset($cache[$url])) return $cache[$url];
    $ok = false;
    $parts = parse_url($url);
    if (is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
        && !isset($parts['user']) && !isset($parts['pass']) && !empty($parts['host'])) {
        $host = trim((string) $parts['host'], '[]');
        $path = (string) ($parts['path'] ?? '');
        $dotSegment = false;
        foreach (explode('/', $path) as $segment) {
            $decoded = rawurldecode($segment);
            if ($decoded === '.' || $decoded === '..') { $dotSegment = true; break; }
        }
        $lower = strtolower($host);
        if (!$dotSegment && $lower !== 'localhost'
            && !str_ends_with($lower, '.localhost') && !str_ends_with($lower, '.local')
            && !str_ends_with($lower, '.internal') && !str_ends_with($lower, '.lan')
            && !str_ends_with($lower, '.home') && !str_ends_with($lower, '.intranet')) {
            if (filter_var($host, FILTER_VALIDATE_IP)) {
                $ok = panel_ip_is_public($host);
            } elseif (preg_match('/^(?=.{1,253}$)[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)+$/', $host) === 1) {
                $ok = true;
                $ips = gethostbynamel($host) ?: [];
                if (function_exists('dns_get_record')) {
                    foreach ((array) @dns_get_record($host, DNS_AAAA) as $rec) {
                        if (!empty($rec['ipv6'])) $ips[] = (string) $rec['ipv6'];
                    }
                }
                foreach ($ips as $ip) {
                    if (!panel_ip_is_public((string) $ip)) { $ok = false; break; }
                }
            }
        }
    }
    return $cache[$url] = $ok;
}

/** اطلاعات محرمانه را پیش از ذخیره یا ارسال از متن خطای پنل حذف می‌کند. */
function panel_error_sanitize(string $text, array $secrets = []): string
{
    foreach ($secrets as $secret) {
        if (is_string($secret) && strlen($secret) >= 4) $text = str_replace($secret, '***', $text);
    }
    $text = preg_replace('/(Authorization\s*:\s*Bearer\s+)\S+/i', '$1***', $text) ?? $text;
    $text = preg_replace('/\b(password|passwd|token|secret|api[_-]?key)\b(\s*[:=]\s*)\S+/i', '$1$2***', $text) ?? $text;
    $text = preg_replace('/\b\d{5,12}:[A-Za-z0-9_-]{30,}\b/', '***', $text) ?? $text; // توکن ربات تلگرام در متن خطا
    return mb_substr(trim($text), 0, 500);
}

/** فیلد detail یا message پنل ممکن است آرایه باشد؛ همیشه متن امن و خوانا برگردانده می‌شود. */
function panel_detail_text($value): string
{
    if (is_string($value)) return $value;
    if (is_int($value) || is_float($value)) return (string) $value;
    if (is_array($value)) {
        $parts = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                foreach (['msg', 'message', 'detail', 'error'] as $k) {
                    if (isset($item[$k]) && is_string($item[$k])) { $parts[] = $item[$k]; break; }
                }
            } elseif (is_string($item)) {
                $parts[] = $item;
            }
        }
        return implode('؛ ', $parts);
    }
    return '';
}

/** مدیر اصلی، دسترسی کامل و مالی؛ خطاهای پنل و سفارش برای نقش پشتیبانی ارسال نمی‌شود. */
function panel_full_admin_ids(): array
{
    $ids = [(int) cfg('admin_id')];
    try {
        foreach (rows("SELECT user_id FROM admins WHERE role IN ('full', 'finance')") as $r) $ids[] = (int) $r['user_id'];
    } catch (Throwable $e) {
        error_log('[SimorghBot panel admins] ' . $e->getMessage());
    }
    return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
}

function panel_notify_full_admins(string $text): void
{
    foreach (panel_full_admin_ids() as $aid) send_text($aid, $text);
}


/* ------------------------------------------------------------ پنل‌های PasarGuard (چندپنلی) */

/** همه‌ی پنل‌های پاسارگارد ثبت‌شده؛ با enabledOnly فقط پنل‌های فعال. */
function pg_panels_all(bool $enabledOnly = false): array
{
    try {
        return rows('SELECT * FROM pg_panels' . ($enabledOnly ? ' WHERE enabled = 1' : '') . ' ORDER BY name ASC');
    } catch (Throwable $e) {
        return [];
    }
}

function pg_panel_by_id(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    try {
        return one('SELECT * FROM pg_panels WHERE id = ?', [$id]);
    } catch (Throwable $e) {
        return null;
    }
}

/** نام کاربری و رمز مدیر اصلی پنل؛ هر دو رمزنگاری‌شده ذخیره شده‌اند و اینجا فقط برای اتصال باز می‌شوند. */
function pg_panel_credentials(array $panel): array
{
    return [
        'username' => pg_secret_decrypt((string) ($panel['username'] ?? '')),
        'password' => pg_secret_decrypt((string) ($panel['pass_enc'] ?? '')),
    ];
}

function pg_name_taken(string $name, int $exceptId = 0): bool
{
    return (int) scalar('SELECT COUNT(*) FROM pg_panels WHERE name = ? AND id <> ?', [$name, $exceptId]) > 0;
}

function pg_add_panel(string $name, string $url, string $username, string $password): int
{
    q('INSERT INTO pg_panels (name, url, username, pass_enc, enabled, last_status, created_at) VALUES (?, ?, ?, ?, 1, ?, ?)',
        [$name, $url, pg_secret_encrypt($username), pg_secret_encrypt($password),
            'اتصال موفق — ' . date('Y-m-d H:i'), now()]);
    return (int) db()->lastInsertId();
}

function pg_rename_panel(int $id, string $name): void
{
    q('UPDATE pg_panels SET name = ? WHERE id = ?', [$name, $id]);
}

function pg_toggle_panel(int $id): bool
{
    $panel = pg_panel_by_id($id);
    if ($panel === null) {
        return false;
    }
    q('UPDATE pg_panels SET enabled = ? WHERE id = ?', [(int) $panel['enabled'] === 1 ? 0 : 1, $id]);
    return true;
}

function pg_delete_panel(int $id): void
{
    // محصول‌های متصل بی‌صدا به پنل دیگری نمی‌روند؛ فروش خودکارشان خاموش می‌شود تا مدیر تعیین تکلیف کند.
    q('UPDATE products SET pg_enabled = 0 WHERE pg_panel_id = ?', [$id]);
    q('DELETE FROM pg_panels WHERE id = ?', [$id]);
}

function pg_panel_product_count(int $id): int
{
    return (int) scalar('SELECT COUNT(*) FROM products WHERE pg_panel_id = ?', [$id]);
}

function pg_panel_reseller_count(int $id): int
{
    return (int) scalar('SELECT COUNT(*) FROM pg_resellers WHERE panel_id = ?', [$id]);
}

function pg_product_panel_name(array $product): string
{
    $panel = pg_panel_by_id((int) ($product['pg_panel_id'] ?? 0));
    return $panel === null ? '—' : (string) $panel['name'];
}

/** نخستین پنل فعال؛ برای سازگاری با فراخوان‌های قدیمی تک‌پنلی. */
function pg_default_panel(): ?array
{
    $panels = pg_panels_all(true);
    return $panels[0] ?? null;
}

function pg_url(): string
{
    $panel = pg_default_panel();
    return $panel !== null ? rtrim((string) $panel['url'], '/') : rtrim(trim(setting_get('pg_url', '')), '/');
}

function pg_configured(): bool
{
    return pg_default_panel() !== null
        || (pg_url() !== '' && pg_secret_get('pg_username') !== '' && pg_secret_get('pg_password') !== '');
}

function pg_crypto_key(): string { $master=(string)cfg('app_secret',''); if($master==='') $master=(string)cfg('bot_token',''); if($master==='') throw new RuntimeException('کلید رمزنگاری تنظیم نشده است؛ مقدار app_secret یا bot_token در config.php خالی است و اطلاعات پنل ذخیره نشد.'); return hash('sha256', $master . '|SimorghBot|PasarGuard|credential-v1', true); }
function pg_secret_encrypt(string $plain): string {
    if (!function_exists('openssl_encrypt')) throw new RuntimeException('افزونه‌ی OpenSSL روی هاست فعال نیست؛ آن را از بخش Select PHP Version در cPanel فعال کنید.');
    $iv=random_bytes(12); $tag=''; $cipher=openssl_encrypt($plain,'aes-256-gcm',pg_crypto_key(),OPENSSL_RAW_DATA,$iv,$tag,'pg-v1');
    if ($cipher===false) throw new RuntimeException('رمزنگاری اطلاعات اتصال انجام نشد.');
    return base64_encode($iv.$tag.$cipher);
}
function pg_secret_decrypt(string $stored): string {
    try { $key=pg_crypto_key(); } catch (Throwable $e) { return ''; }
    $raw=base64_decode($stored,true); if ($raw===false || strlen($raw)<28) return '';
    $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),'pg-v1');
    return is_string($plain)?$plain:'';
}
function pg_secret_set(string $key, string $plain): void { setting_set($key, pg_secret_encrypt($plain)); }
function pg_secret_get(string $key): string { return pg_secret_decrypt(setting_get($key,'')); }

/** خطای اتصال را به زبان قابل‌فهم برای مدیر تبدیل می‌کند؛ نوع خطا از هم جدا می‌شود. */
function pg_explain_http_error(int $status, int $errno, string $detail = ''): string
{
    if ($errno !== 0) {
        return match (true) {
            $errno === 6 => 'دامنه‌ی پنل پیدا نشد (DNS)؛ آدرس پنل را بررسی کنید.',
            $errno === 7 => 'اتصال به پنل برقرار نشد؛ آدرس و پورت پنل یا فایروال هاست را بررسی کنید.',
            $errno === 28 => 'پاسخ پنل بیش از حد طول کشید (timeout)؛ چند لحظه دیگر دوباره تلاش کنید.',
            in_array($errno, [35, 51, 58, 59, 60, 77, 83], true) => 'خطای گواهی SSL پنل؛ گواهی معتبر برای دامنه‌ی پنل نصب کنید.',
            default => 'ارتباط با پنل برقرار نشد؛ کد خطای cURL: ' . $errno,
        };
    }
    $base = match (true) {
        $status === 401 => 'نام کاربری یا رمز عبور مدیر اصلی پنل نادرست است.',
        $status === 403 => 'دسترسی این حساب برای مدیریت پنل کافی نیست؛ با حساب Owner وارد شوید.',
        $status === 404 => 'مسیر API پنل پیدا نشد؛ آدرس یا مسیر مخفی پنل اشتباه است.',
        $status === 409 => 'این مورد قبلاً در پنل وجود دارد.',
        $status === 422 => 'پنل داده‌های ارسالی را نپذیرفت.',
        $status >= 500 => 'خطای داخلی پنل پاسارگارد؛ لاگ پنل را بررسی کنید.',
        default => 'پنل پاسخ ناموفق داد.',
    };
    return $base . ' (HTTP ' . $status . ($detail !== '' ? ' — ' . mb_substr($detail, 0, 300) : '') . ')';
}

function pg_http(string $method,string $path,?array $body=null,?string $token=null,bool $form=false,?string $baseUrl=null,array $secrets=[]): array {
    if (!function_exists('curl_init')) return ['ok'=>false,'status'=>0,'data'=>null,'error'=>'افزونه‌ی cURL روی هاست فعال نیست؛ آن را از بخش Select PHP Version در cPanel فعال کنید.'];
    $base=rtrim($baseUrl ?? pg_url(),'/');
    if (!panel_url_is_public($base)) return ['ok'=>false,'status'=>0,'data'=>null,'error'=>'آدرس پنل پاسارگارد معتبر نیست یا به شبکه‌ی عمومی اشاره نمی‌کند؛ اتصال انجام نشد.'];
    $url=$base.$path; $headers=['Accept: application/json'];
    if ($token!==null && $token!=='') $headers[]='Authorization: Bearer '.$token;
    $opts=[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>25,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS];
    if ($body!==null) {
        if ($form) { $headers[]='Content-Type: application/x-www-form-urlencoded'; $opts[CURLOPT_POSTFIELDS]=http_build_query($body); }
        else { $headers[]='Content-Type: application/json'; $opts[CURLOPT_POSTFIELDS]=json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); }
    }
    $raw=''; $tooBig=false;
    $opts[CURLOPT_WRITEFUNCTION]=static function ($ch,string $chunk) use (&$raw,&$tooBig): int {
        if (strlen($raw)+strlen($chunk) > 1048576) { $tooBig=true; return 0; }
        $raw.=$chunk; return strlen($chunk);
    };
    $opts[CURLOPT_HTTPHEADER]=$headers; $ch=curl_init($url); curl_setopt_array($ch,$opts);
    $execOk=curl_exec($ch); $errno=curl_errno($ch); $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
    if ($tooBig) return ['ok'=>false,'status'=>$status,'data'=>null,'error'=>'پاسخ پنل پاسارگارد بیش از حد بزرگ بود و برای امنیت پردازش نشد.'];
    if ($execOk===false) return ['ok'=>false,'status'=>0,'data'=>null,'error'=>pg_explain_http_error(0,$errno)];
    $data=json_decode($raw,true); $ok=$status>=200&&$status<300;
    $err='';
    if(!$ok){
        $detail=is_array($data)?panel_detail_text($data['detail']??$data['message']??$data['error']??''):'';
        $detail=panel_error_sanitize($detail,array_merge([(string)$token],$secrets));
        $err=pg_explain_http_error($status,0,$detail);
    }
    return ['ok'=>$ok,'status'=>$status,'data'=>is_array($data)?$data:null,'error'=>$err];
}

/** ورود OAuth2 به یک پنل مشخص و دریافت توکن. */
function pg_token_for(array $panel): array
{
    $creds = pg_panel_credentials($panel);
    if ($creds['username'] === '' || $creds['password'] === '') {
        return ['ok' => false, 'error' => 'اطلاعات ورود پنل «' . (string) $panel['name'] . '» کامل نیست؛ نام کاربری و رمز مدیر اصلی را دوباره ثبت کنید.'];
    }
    $r = pg_http('POST', '/api/admin/token',
        ['username' => $creds['username'], 'password' => $creds['password']],
        null, true, (string) $panel['url'], [$creds['password']]);
    $token = is_array($r['data']) && is_string($r['data']['access_token'] ?? null) ? $r['data']['access_token'] : '';
    return $r['ok'] && $token !== ''
        ? ['ok' => true, 'token' => $token]
        : ['ok' => false, 'error' => $r['error'] ?: 'توکن ورود از پاسارگارد دریافت نشد؛ نام کاربری و رمز عبور مدیر اصلی را بررسی کنید.'];
}

function pg_token(): array
{
    $panel = pg_default_panel();
    if ($panel !== null) {
        return pg_token_for($panel);
    }
    if (!pg_configured()) return ['ok'=>false,'error'=>'اطلاعات اتصال پاسارگارد کامل نیست؛ ابتدا یک پنل پاسارگارد اضافه کنید.'];
    $r=pg_http('POST','/api/admin/token',['username'=>pg_secret_get('pg_username'),'password'=>pg_secret_get('pg_password')],null,true,null,[pg_secret_get('pg_password')]);
    $token=is_array($r['data']) && is_string($r['data']['access_token']??null) ? $r['data']['access_token'] : '';
    return $r['ok']&&$token!==''?['ok'=>true,'token'=>$token]:['ok'=>false,'error'=>$r['error']?:'توکن ورود از پاسارگارد دریافت نشد.'];
}

/** فراخوانی API روی یک پنل مشخص با ورود تازه. */
function pg_api_for(int $panelId, string $method, string $path, ?array $body = null): array
{
    $panel = pg_panel_by_id($panelId);
    if ($panel === null) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'پنل پاسارگارد پیدا نشد.'];
    }
    $auth = pg_token_for($panel);
    if (!$auth['ok']) {
        return $auth + ['status' => 0, 'data' => null];
    }
    $creds = pg_panel_credentials($panel);
    return pg_http($method, $path, $body, $auth['token'], false, (string) $panel['url'], [$creds['password']]);
}

function pg_api(string $method,string $path,?array $body=null): array {
    $panel = pg_default_panel();
    if ($panel !== null) {
        return pg_api_for((int) $panel['id'], $method, $path, $body);
    }
    $a=pg_token(); if(!$a['ok']) return $a;
    return pg_http($method,$path,$body,$a['token'],false,null,[pg_secret_get('pg_password')]);
}

/** تست اتصال یک پنل مشخص و ثبت نتیجه در last_status. */
function pg_test_panel(int $panelId): array
{
    $panel = pg_panel_by_id($panelId);
    if ($panel === null) {
        return ['ok' => false, 'error' => 'پنل پاسارگارد پیدا نشد.'];
    }
    $auth = pg_token_for($panel);
    if (!$auth['ok']) {
        q('UPDATE pg_panels SET last_status = ? WHERE id = ?',
            ['ناموفق — ' . mb_substr((string) $auth['error'], 0, 200) . ' (' . date('Y-m-d H:i') . ')', $panelId]);
        return $auth;
    }
    $creds = pg_panel_credentials($panel);
    $r = pg_http('GET', '/api/admin', null, $auth['token'], false, (string) $panel['url'], [$creds['password']]);
    $ok = (bool) $r['ok'];
    q('UPDATE pg_panels SET last_status = ? WHERE id = ?',
        [$ok ? 'اتصال موفق — ' . date('Y-m-d H:i')
             : 'ناموفق — ' . mb_substr((string) $r['error'], 0, 200) . ' (' . date('Y-m-d H:i') . ')', $panelId]);
    return $ok
        ? ['ok' => true, 'detail' => 'ورود موفق بود و API مدیریت پنل در دسترس است.']
        : ['ok' => false, 'error' => $r['error']];
}

function pg_test(): array {
    $panel = pg_default_panel();
    if ($panel !== null) {
        return pg_test_panel((int) $panel['id']);
    }
    $a=pg_token(); if(!$a['ok']) return $a;
    $r=pg_http('GET','/api/admin',null,$a['token']);
    return $r['ok']?['ok'=>true,'detail'=>'ورود موفق بود و API مدیریت پنل در دسترس است.']:['ok'=>false,'error'=>$r['error']];
}

/** بررسی اتصال با اطلاعات تازه، پیش از ذخیره‌سازی. */
function pg_test_with(string $url,string $username,string $password): array {
    $r=pg_http('POST','/api/admin/token',['username'=>$username,'password'=>$password],null,true,$url,[$password]);
    $token=is_array($r['data']) && is_string($r['data']['access_token']??null) ? $r['data']['access_token'] : '';
    if (!$r['ok'] || $token==='') return ['ok'=>false,'error'=>panel_error_sanitize((string)($r['error']??''),[$password]) ?: 'توکن ورود از پاسارگارد دریافت نشد؛ نام کاربری و رمز عبور مدیر اصلی را بررسی کنید.'];
    $check=pg_http('GET','/api/admin',null,$token,false,$url,[$password]);
    return $check['ok']?['ok'=>true,'detail'=>'ورود موفق بود و API مدیریت پنل در دسترس است.']:['ok'=>false,'error'=>panel_error_sanitize((string)$check['error'],[$password,$token])];
}

/** سازگاری قدیمی: اطلاعات اتصال روی نخستین پنل ذخیره می‌شود یا پنل تازه ساخته می‌شود. */
function pg_commit_credentials(string $url,string $username,string $password): void {
    $panel = pg_default_panel();
    if ($panel === null) {
        $all = pg_panels_all();
        $panel = $all[0] ?? null;
    }
    if ($panel === null) {
        pg_add_panel('پاسارگارد', $url, $username, $password);
        return;
    }
    q('UPDATE pg_panels SET url = ?, username = ?, pass_enc = ?, last_status = ? WHERE id = ?',
        [$url, pg_secret_encrypt($username), pg_secret_encrypt($password),
            'اتصال موفق — ' . date('Y-m-d H:i'), (int) $panel['id']]);
}

function pg_bytes_from_gb(int $gb): int { if($gb<1||$gb>100000) throw new InvalidArgumentException('حجم سهمیه باید بین ۱ تا ۱۰۰٬۰۰۰ گیگابایت باشد.'); return $gb*1024*1024*1024; }

/** رمز قوی سازگار با سیاست پاسارگارد: حداقل ۱۲ نویسه، دو رقم، دو حرف بزرگ، دو حرف کوچک و یک نویسه‌ی خاص، بدون کوتیشن. */
function pg_strong_password(): string
{
    $pick = static function (string $set, int $count): string {
        $out = '';
        for ($i = 0; $i < $count; $i++) {
            $out .= $set[random_int(0, strlen($set) - 1)];
        }
        return $out;
    };
    $password = $pick('ABCDEFGHJKLMNPQRSTUVWXYZ', 4)
        . $pick('abcdefghjkmnpqrstuvwxyz', 6)
        . $pick('23456789', 4)
        . $pick('!@#$%^&*()-_=+', 2);
    $chars = str_split($password);
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

function pg_random_credentials(string $orderId): array {
    $suffix=strtolower(substr(preg_replace('/[^a-f0-9]/','',hash('sha256',$orderId)),0,8));
    return ['username'=>'pg_'.$suffix.'_'.strtolower(bin2hex(random_bytes(2))),'password'=>pg_strong_password()];
}

/** نقش مشترک محدود نماینده؛ فقط کاربران خودش (own) و بقیه‌ی مجوزها none. سقف کاربر هر نماینده با permission_overrides اعمال می‌شود. */
function pg_role_payload(string $name): array {
    $own=['scope'=>1];
    $none=['scope'=>0];
    return ['name'=>$name,'permissions'=>[
        'users'=>['create'=>$own,'read'=>$own,'read_simple'=>$own,'update'=>$own,'delete'=>$own,'reset_usage'=>$own,'revoke_sub'=>$own],
        'admins'=>['read_simple'=>$own,'create'=>$none,'read'=>$none,'update'=>$none,'delete'=>$none],
        'nodes'=>['create'=>$none,'read'=>$none,'update'=>$none,'delete'=>$none],
        'hosts'=>['create'=>$none,'read'=>$none,'update'=>$none,'delete'=>$none],
        'templates'=>['create'=>$none,'read'=>$none,'update'=>$none,'delete'=>$none],
        'groups'=>['create'=>$none,'read'=>$none,'update'=>$none,'delete'=>$none],
        'settings'=>['read'=>$none,'update'=>$none],
    ],'limits'=>['max_users'=>0,'data_limit_min'=>0,'expire_min'=>0],
        'features'=>['can_use_reset_strategy'=>false,'can_use_next_plan'=>false],
        'access'=>['require_template'=>false,'allowed_template_ids'=>null,'allowed_group_ids'=>null],
        'disabled_when_limited'=>true,'disconnect_users_when_limited'=>true,'disconnect_users_when_disabled'=>true];
}

const PG_RESELLER_ROLE = 'SimorghBot-Reseller';

function pg_find_role(string $name,string $token,?string $baseUrl=null): array {
    $r=pg_http('GET','/api/admin-roles?search='.rawurlencode($name).'&limit=100',null,$token,false,$baseUrl);
    if(!$r['ok']||!is_array($r['data'])||!isset($r['data']['roles'])||!is_array($r['data']['roles'])) return ['ok'=>false,'id'=>null,'role'=>null];
    foreach($r['data']['roles'] as $role) {
        if(!is_array($role)) continue;
        if(is_string($role['name']??null) && $role['name']===$name && is_numeric($role['id']??null)) return ['ok'=>true,'id'=>(int)$role['id'],'role'=>$role];
    }
    return ['ok'=>true,'id'=>null,'role'=>null];
}

/** نقش مشترک نماینده را پیدا یا (فقط با حساب Owner) می‌سازد؛ برای هر سفارش نقش تازه ساخته نمی‌شود. */
function pg_ensure_reseller_role(string $token, ?string $baseUrl = null): array
{
    $found = pg_find_role(PG_RESELLER_ROLE, $token, $baseUrl);
    if (!$found['ok']) {
        return ['ok' => false, 'error' => 'فهرست نقش‌های موجود از پاسارگارد خوانده نشد؛ برای جلوگیری از ساخت نقش تکراری، عملیات متوقف شد.'];
    }
    if ($found['id'] !== null) {
        return ['ok' => true, 'id' => $found['id']];
    }
    $r = pg_http('POST', '/api/admin-role', pg_role_payload(PG_RESELLER_ROLE), $token, false, $baseUrl);
    if (!$r['ok']) {
        return ['ok' => false, 'error' => 'ساخت نقش مشترک نماینده در پاسارگارد انجام نشد؛ برای ساخت نقش باید با حساب Owner متصل باشید. ' . $r['error']];
    }
    $id = is_array($r['data']) && is_numeric($r['data']['id'] ?? null) ? (int) $r['data']['id'] : 0;
    if ($id <= 0) {
        $again = pg_find_role(PG_RESELLER_ROLE, $token, $baseUrl);
        $id = $again['ok'] && $again['id'] !== null ? $again['id'] : 0;
    }
    return $id > 0 ? ['ok' => true, 'id' => $id]
        : ['ok' => false, 'error' => 'پاسارگارد شناسه‌ی نقش ساخته‌شده را برنگرداند؛ پیش از تلاش دوباره، نقش‌های پنل را بررسی کنید.'];
}

/** نماینده را با نام کاربری روی پنل مشخص پیدا می‌کند؛ null یعنی نیست، false یعنی بررسی نشد. */
function pg_find_admin(array $panel, string $token, string $username): array|false|null
{
    $creds = pg_panel_credentials($panel);
    $check = pg_http('GET', '/api/admins?username=' . rawurlencode($username) . '&limit=10',
        null, $token, false, (string) $panel['url'], [$creds['password']]);
    if (!$check['ok'] || !is_array($check['data']) || !isset($check['data']['admins']) || !is_array($check['data']['admins'])) {
        return false;
    }
    foreach ($check['data']['admins'] as $a) {
        if (is_array($a) && is_string($a['username'] ?? null) && $a['username'] === $username) {
            return $a;
        }
    }
    return null;
}

/**
 * مغایرت‌های نماینده‌ی خوانده‌شده از پاسارگارد با مشخصات سفارش؛ فهرست خالی یعنی همخوان است.
 * فیلدی که پنل برنمی‌گرداند مغایرت حساب نمی‌شود.
 *
 * @return array<int, string>
 */
function pg_reseller_mismatches(array $a, string $username, int $gb, int $maxUsers): array
{
    $out = [];
    $bytes = pg_bytes_from_gb($gb);
    if (isset($a['username']) && is_string($a['username']) && $a['username'] !== $username) {
        $out[] = 'نام کاربری روی پنل «' . $a['username'] . '» است، نه «' . $username . '»';
    }
    if (isset($a['data_limit']) && is_numeric($a['data_limit']) && (int) round((float) $a['data_limit']) !== $bytes) {
        $out[] = 'سهمیه روی پنل ' . number_format((int) round((float) $a['data_limit'])) . ' بایت است، نه ' . number_format($bytes) . ' بایت (' . number_format($gb) . ' گیگابایت)';
    }
    $panelMax = null;
    if (isset($a['permission_overrides']) && is_array($a['permission_overrides'])
        && isset($a['permission_overrides']['max_users']) && is_numeric($a['permission_overrides']['max_users'])) {
        $panelMax = (int) round((float) $a['permission_overrides']['max_users']);
    } elseif (isset($a['max_users']) && is_numeric($a['max_users'])) {
        $panelMax = (int) round((float) $a['max_users']);
    }
    if ($panelMax !== null && $panelMax !== $maxUsers) {
        $out[] = 'سقف کاربر روی پنل ' . number_format($panelMax) . ' نفر است، نه ' . number_format($maxUsers) . ' نفر';
    }
    if (isset($a['status']) && is_string($a['status']) && strtolower($a['status']) === 'disabled') {
        $out[] = 'وضعیت نماینده روی پنل غیرفعال است (disabled)';
    }
    return array_values(array_unique($out));
}

/**
 * نام انتخابی مشتری روی پنل گرفته شده است: سفارش و پرداخت حفظ می‌شود و سفارش در وضعیت
 * username_taken می‌ماند تا مشتری نام تازه بفرستد؛ اطلاع‌رسانی به مشتری و مدیر با deliver_paid_order است.
 */
function pg_mark_username_taken(string $orderId, string $error): void
{
    $error = panel_error_sanitize($error, [pg_secret_get('pg_password')]);
    q("UPDATE pg_resellers SET status = 'error', last_error = ? WHERE order_id = ?", [mb_substr($error, 0, 500), $orderId]);
    q("UPDATE orders SET status = 'username_taken' WHERE id = ? AND status = 'pg_creating'", [$orderId]);
}

/**
 * ساخت نمایندگی پاسارگارد و تحویل آن به خریدار.
 * نام نماینده از انتخاب مشتری یا قالب snapshot سفارش می‌آید؛ نام تصادفیِ برخوردخورده با نام تازه
 * از همان قالب جایگزین می‌شود و نام انتخابیِ گرفته‌شده سفارش را به username_taken می‌برد.
 * پس از ساخت، نماینده از پنل دوباره خوانده و با سفارش مقایسه می‌شود؛ تحویل فقط پس از تأیید ثبت می‌شود.
 */
function pg_create_reseller_for_order(string $orderId): array {
    $order=one('SELECT o.*,p.name AS product_name,p.pg_enabled,p.pg_panel_id,p.pg_data_gb,p.pg_days,p.pg_max_users
                FROM orders o LEFT JOIN products p ON p.id=o.product_id WHERE o.id=?',[$orderId]);
    if(!$order) return ['ok'=>false,'error'=>'این سفارش پیدا نشد.'];
    // شرایط تحویل از snapshot لحظه‌ی ثبت سفارش خوانده می‌شود؛ سفارش‌های قدیمی بدون snapshot از محصول می‌خوانند.
    $fromSnap = (string) ($order['snap_kind'] ?? '') === 'pg';
    if (!$fromSnap && (int)($order['pg_enabled']??0)!==1) return ['ok'=>false,'error'=>'فروش خودکار نمایندگی پاسارگارد برای این پلن فعال نشده است.'];
    if(!in_array($order['status'],['waiting_admin','waiting_panel_details','pg_error','pg_creating','username_taken'],true)) return ['ok'=>false,'error'=>'وضعیت فعلی سفارش اجازه‌ی ساخت نمایندگی نمی‌دهد.'];
    $panelId = $fromSnap ? (int) ($order['snap_panel_id'] ?? 0) : (int) ($order['pg_panel_id'] ?? 0);
    $panel = pg_panel_by_id($panelId);
    if ($panel === null) {
        $panel = pg_default_panel();
    }
    if ($panel === null) {
        return ['ok'=>false,'error'=>'پنل پاسارگارد متصل به این پلن پیدا نشد. از بخش «مدیریت پنل» یک پنل اضافه و به پلن وصل کنید.'];
    }
    if ((int) $panel['enabled'] !== 1) {
        return ['ok'=>false,'error'=>'پنل «' . (string) $panel['name'] . '» غیرفعال است. ابتدا آن را از بخش «مدیریت پنل» فعال کنید.'];
    }
    $existing=one('SELECT * FROM pg_resellers WHERE order_id=?',[$orderId]);
    if($existing && $existing['status']==='delivered') return ['ok'=>true,'already'=>true,'message'=>'این نمایندگی قبلاً ساخته و تحویل شده است.'];
    if($existing && $existing['status']==='creating') {
        $started=strtotime((string)($existing['created_at']??'')) ?: 0;
        if($started>0 && $started>time()-600) return ['ok'=>false,'error'=>'ساخت نمایندگی این سفارش هم‌اکنون در حال انجام است؛ لطفاً چند لحظه صبر کنید.'];
    }
    $gb = $fromSnap ? (int) $order['snap_data_gb'] : (int) $order['pg_data_gb'];
    $days = $fromSnap ? (int) $order['snap_days'] : (int) $order['pg_days'];
    $max = $fromSnap ? (int) $order['snap_max_users'] : (int) $order['pg_max_users'];
    if($gb<1||$gb>100000||$days<1||$days>3650||$max<1||$max>100000) return ['ok'=>false,'error'=>'تنظیمات سهمیه، مدت اعتبار یا سقف کاربر این پلن کامل نیست یا خارج از محدوده‌ی مجاز است.'];

    $chosen = trim((string) ($order['chosen_username'] ?? ''));
    if ($chosen !== '' && function_exists('reseller_username_validate')) {
        $nameError = reseller_username_validate($chosen);
        if ($nameError !== '') {
            return ['ok'=>false,'error'=>'نام کاربری انتخابی معتبر نیست: ' . $nameError];
        }
    }
    $productName = trim((string) ($order['product_name'] ?? ''));
    $template = (string) ($order['snap_username_template'] ?? '');
    $makeRandomName = static function () use ($template, $orderId, $order, $productName): string {
        // قالب خالی یعنی پیش‌فرض pg_{order}_{random}؛ خود تابع دامنه آن را اعمال می‌کند.
        return reseller_username_from_template($template, 'pg', $orderId, (int) $order['user_id'], $productName);
    };
    // نام تازه‌ی برخوردخورده: از قالب، متفاوت از نام فعلی و بدون برخورد با رکورد نماینده‌ی سفارش دیگری.
    $renameRandom = function () use ($makeRandomName, $orderId, &$creds, &$priorUsername, &$priorPanelAdminId): void {
        $fresh = $makeRandomName();
        for ($i = 0; $i < 5 && ($fresh === $creds['username']
            || (int) scalar('SELECT COUNT(*) FROM pg_resellers WHERE username = ? AND order_id <> ?', [$fresh, $orderId]) > 0); $i++) {
            $fresh = $makeRandomName();
            if ($fresh === $creds['username']) {
                // قالب بدون {random} هر بار همان نام را می‌دهد؛ پسوند تصادفی برخورد را می‌شکند.
                $fresh = substr($fresh, 0, 29) . '_' . bin2hex(random_bytes(2));
            }
        }
        $creds['username'] = $fresh;
        $priorUsername = '';
        $priorPanelAdminId = 0;
        q('UPDATE pg_resellers SET username = ?, panel_admin_id = NULL WHERE order_id = ?', [$fresh, $orderId]);
    };
    // سابقه‌ی رکورد پیش از همگام‌سازی نام نگه داشته می‌شود تا نماینده‌ی همین سفارش از حساب دیگران جدا شود.
    $priorUsername = $existing ? (string) $existing['username'] : '';
    $priorPanelAdminId = $existing ? (int) ($existing['panel_admin_id'] ?? 0) : 0;
    $priorTaken = $order['status'] === 'username_taken'
        || ($existing && str_contains((string) ($existing['last_error'] ?? ''), 'نام کاربری انتخابی'));
    $desiredUsername = $chosen !== '' ? $chosen
        : ($priorUsername !== '' ? $priorUsername : $makeRandomName());
    if ($existing) {
        $password = pg_decrypt_value((string) $existing['password_enc']);
        if ($password === '') {
            return ['ok'=>false,'error'=>'رمز این نمایندگی به‌صورت امن قابل بازیابی نیست؛ برای جلوگیری از ساخت تکراری، عملیات متوقف شد.'];
        }
        $creds = ['username' => $desiredUsername, 'password' => $password];
    } else {
        $creds = ['username' => $desiredUsername, 'password' => pg_strong_password()];
    }

    $pdo=db(); $pdo->beginTransaction();
    try {
        if(!$existing){
            q("INSERT INTO pg_resellers(order_id,user_id,username,password_enc,panel_id,status,expires_at,created_at) VALUES(?,?,?,?,?,'creating',NULL,?)",
                [$orderId,(int)$order['user_id'],$creds['username'],pg_encrypt_value($creds['password']),(int)$panel['id'],now()]);
        } else {
            // نام تازه‌ی مشتری با رکورد خطادار همگام می‌شود؛ رمز قبلی می‌ماند و شناسه‌ی نماینده‌ی نام قبلی کنار گذاشته می‌شود.
            $renamed = $priorUsername !== $creds['username'];
            q("UPDATE pg_resellers SET username=?,status='creating',last_error=NULL,panel_id=?,panel_admin_id=?,created_at=? WHERE order_id=?",
                [$creds['username'],(int)$panel['id'],$renamed ? null : ($priorPanelAdminId > 0 ? $priorPanelAdminId : null),now(),$orderId]);
            if ($renamed) {
                $priorPanelAdminId = 0;
            }
        }
        q("UPDATE orders SET status='pg_creating' WHERE id=?",[$orderId]); $pdo->commit();
    } catch(Throwable $e){
        if($pdo->inTransaction()) $pdo->rollBack();
        error_log('[SimorghBot pg_create] '.$e->getMessage());
        // نام انتخابی در رکورد نماینده‌ی سفارش دیگری هم یکتاست؛ چنین نامی گرفته‌شده حساب می‌شود.
        if ($chosen !== '' && $e instanceof PDOException && (string) $e->getCode() === '23000') {
            q("UPDATE orders SET status = 'username_taken' WHERE id = ?
               AND status IN ('waiting_admin', 'waiting_panel_details', 'pg_error', 'username_taken')", [$orderId]);
            return ['ok'=>false,'username_taken'=>true,
                'error'=>'نام کاربری انتخابی «' . $chosen . '» قبلاً برای نمایندگی دیگری ثبت شده است؛ سفارش و پرداخت حفظ شد و پس از انتخاب نام تازه، ساخت ادامه پیدا می‌کند.'];
        }
        return ['ok'=>false,'error'=>'ثبت وضعیت سفارش در پایگاه‌داده انجام نشد.'];
    }
    $auth=pg_token_for($panel); if(!$auth['ok']) { pg_mark_failed($orderId,$auth['error']); return $auth; }
    $token=$auth['token'];
    $role=pg_ensure_reseller_role($token, (string) $panel['url']);
    if(!$role['ok']) { pg_mark_failed($orderId,$role['error']); return $role; }
    $credsPanel = pg_panel_credentials($panel);

    $panelAdminId = 0;
    $builtOnPanel = false;
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $foundAdmin = pg_find_admin($panel, $token, $creds['username']);
        if ($foundAdmin === false) {
            pg_mark_failed($orderId,'بررسی وجود مدیر نماینده‌ی قبلی انجام نشد.');
            return ['ok'=>false,'error'=>'بررسی وجود مدیر نماینده‌ی قبلی انجام نشد؛ برای جلوگیری از ساخت نمایندگی تکراری، عملیات متوقف شد.'];
        }
        if ($foundAdmin !== null) {
            $mismatches = pg_reseller_mismatches($foundAdmin, $creds['username'], $gb, $max);
            $foundId = is_numeric($foundAdmin['id'] ?? null) ? (int) $foundAdmin['id'] : 0;
            $definitelyOurs = $priorPanelAdminId > 0 && $foundId > 0 && $priorPanelAdminId === $foundId;
            $assumedOurs = $definitelyOurs || ($priorUsername === $creds['username'] && !$priorTaken);
            if ($mismatches === [] && $assumedOurs) {
                // تلاش دوباره‌ی همان سفارش: نماینده‌ی موجود دقیقاً با مشخصات سفارش می‌خواند و دومی ساخته نمی‌شود.
                $panelAdminId = $foundId;
                $builtOnPanel = true;
                break;
            }
            if ($definitelyOurs) {
                $msg = 'نماینده‌ی ساخته‌شده‌ی این سفارش روی پنل پاسارگارد با مشخصات سفارش نمی‌خواند: ' . implode('؛ ', $mismatches) . '.';
                pg_mark_failed($orderId, $msg);
                return ['ok'=>false,'error'=>$msg . ' برای جلوگیری از تحویل اشتباه، عملیات متوقف شد و نیازمند بررسی مدیر است.'];
            }
            if ($chosen !== '') {
                $msg = 'نام کاربری انتخابی «' . $chosen . '» روی پنل پاسارگارد گرفته شده است'
                    . ($mismatches !== [] ? ' و مشخصات نماینده‌ی موجود با این سفارش نمی‌خواند (' . implode('؛ ', $mismatches) . ')' : ' و سابقه‌ی ساخت آن برای این سفارش وجود ندارد')
                    . '؛ سفارش و پرداخت حفظ شد و پس از انتخاب نام تازه، ساخت ادامه پیدا می‌کند.';
                pg_mark_username_taken($orderId, $msg);
                return ['ok'=>false,'username_taken'=>true,'error'=>$msg];
            }
            // برخورد نام تصادفی: نام تازه از قالب ساخته و رکورد نماینده به‌روز می‌شود.
            if ($attempt >= 4) {
                $msg = 'نام کاربری تصادفی نمایندگی پاسارگارد پس از چند تلاش هم روی پنل آزاد نبود؛ لطفاً دوباره تلاش کنید.';
                pg_mark_failed($orderId, $msg);
                return ['ok'=>false,'error'=>$msg];
            }
            $renameRandom();
            continue;
        }

        // telegram_id فرستاده نمی‌شود؛ در پاسارگارد یکتاست و خرید دوم همان مشتری را خراب می‌کند.
        $payload=['username'=>$creds['username'],'password'=>$creds['password'],'role_id'=>$role['id'],
            'data_limit'=>pg_bytes_from_gb($gb),
            'permission_overrides'=>['max_users'=>$max],
            'note'=>'SimorghBot order '.$orderId];
        $created=pg_http('POST','/api/admin',$payload,$token,false,(string)$panel['url'],[$credsPanel['password']]);
        if(!$created['ok']) {
            if ((int) ($created['status'] ?? 0) === 409) {
                // نام بین بررسی و ساخت گرفته شده است.
                if ($chosen !== '') {
                    $msg = 'نام کاربری انتخابی «' . $chosen . '» روی پنل پاسارگارد گرفته شده است؛ سفارش و پرداخت حفظ شد و پس از انتخاب نام تازه، ساخت ادامه پیدا می‌کند.';
                    pg_mark_username_taken($orderId, $msg);
                    return ['ok'=>false,'username_taken'=>true,'error'=>$msg];
                }
                if ($attempt < 4) {
                    $renameRandom();
                    continue;
                }
            }
            pg_mark_failed($orderId,'ساخت مدیر نماینده در پاسارگارد انجام نشد: '.$created['error']);
            return ['ok'=>false,'error'=>'ساخت مدیر نماینده در پاسارگارد انجام نشد: '.$created['error']];
        }
        $builtOnPanel = true;
        $panelAdminId = is_array($created['data']) && is_numeric($created['data']['id'] ?? null) ? (int) $created['data']['id'] : 0;
        break;
    }
    if (!$builtOnPanel) {
        $msg = 'ساخت نمایندگی پاسارگارد پس از چند تلاش انجام نشد؛ لطفاً دوباره تلاش کنید.';
        pg_mark_failed($orderId, $msg);
        return ['ok'=>false,'error'=>$msg];
    }
    if ($panelAdminId > 0) {
        q('UPDATE pg_resellers SET panel_admin_id = ? WHERE order_id = ?', [$panelAdminId, $orderId]);
    }

    // نماینده از پنل دوباره خوانده و با سفارش مقایسه می‌شود؛ مغایرت یا خوانده نشدن یعنی تحویل موفق نیست.
    $verify = pg_find_admin($panel, $token, $creds['username']);
    if ($verify === false || $verify === null) {
        $msg = $verify === false
            ? 'نمایندگی در پاسارگارد ساخته شد، اما خواندن دوباره‌ی آن برای تأیید تحویل انجام نشد.'
            : 'نمایندگی در پاسارگارد ساخته شد، اما هنگام خواندن دوباره روی پنل پیدا نشد.';
        pg_mark_failed($orderId, $msg);
        return ['ok'=>false,'error'=>$msg . ' تحویل ثبت نشد؛ پیش از تلاش دوباره، پنل را بررسی کنید.'];
    }
    $mismatches = pg_reseller_mismatches($verify, $creds['username'], $gb, $max);
    $verifyId = is_numeric($verify['id'] ?? null) ? (int) $verify['id'] : 0;
    if ($panelAdminId > 0 && $verifyId > 0 && $verifyId !== $panelAdminId) {
        $mismatches[] = 'شناسه‌ی نماینده‌ی خوانده‌شده از پنل با شناسه‌ی ساخته‌شده یکی نیست';
    }
    if ($mismatches !== []) {
        $msg = 'نماینده‌ی خوانده‌شده از پنل پاسارگارد با مشخصات سفارش نمی‌خواند: ' . implode('؛ ', $mismatches) . '.';
        pg_mark_failed($orderId, $msg);
        return ['ok'=>false,'error'=>$msg . ' تحویل ثبت نشد و نیازمند بررسی مدیر است.'];
    }
    if ($verifyId > 0) {
        $panelAdminId = $verifyId;
        q('UPDATE pg_resellers SET panel_admin_id = ? WHERE order_id = ?', [$panelAdminId, $orderId]);
    }

    $adminUrl=rtrim((string)$panel['url'],'/').'/dashboard/';
    $deliveryProduct = $productName !== '' ? $productName : 'نمایندگی پاسارگارد';
    // در متن ذخیره‌شده در پایگاه‌داده رمز عبور نیست؛ رمز کامل فقط در پیام تحویل برای خریدار ارسال می‌شود.
    $storedDetail = reseller_delivery_text('پاسارگارد', $deliveryProduct, $adminUrl,
        $creds['username'], '••••••••', $gb, $max, $days);
    $detail = reseller_delivery_text('پاسارگارد', $deliveryProduct, $adminUrl,
        $creds['username'], $creds['password'], $gb, $max, $days);
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $resellerUpdate = q(
            "UPDATE pg_resellers SET status='delivered',role_id=?,panel_id=?,panel_admin_id=?,data_limit=?,max_users=?,days=?,delivered_at=?,expires_at=DATE_ADD(NOW(),INTERVAL ? DAY),last_error=NULL,suspended=0
             WHERE order_id=? AND status='creating'",
            [$role['id'], (int) $panel['id'], $panelAdminId > 0 ? $panelAdminId : null, pg_bytes_from_gb($gb), $max, $days, now(), $days, $orderId]
        );
        $orderUpdate = q(
            "UPDATE orders SET status='completed',panel_details=? WHERE id=? AND status='pg_creating'",
            [$storedDetail, $orderId]
        );
        if ($resellerUpdate->rowCount() !== 1 || $orderUpdate->rowCount() !== 1) {
            throw new RuntimeException('وضعیت سفارش هنگام ثبت تحویل تغییر کرده بود.');
        }
        q('INSERT INTO panels(user_id,title,details,status,order_id,created_at) VALUES(?,?,?,?,?,?)',
            [(int)$order['user_id'], $deliveryProduct, $storedDetail, 'active', $orderId, now()]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        pg_mark_failed($orderId, 'ثبت نهایی تحویل در پایگاه‌داده انجام نشد: ' . $e->getMessage());
        return ['ok'=>false,'error'=>'نمایندگی در پاسارگارد ساخته شد، اما ثبت نهایی آن در ربات انجام نشد. لطفاً دوباره تلاش کنید و اگر مشکل ادامه داشت، پنل را بررسی کنید.'];
    }
    $sent=send_text((int)$order['user_id'],$detail);
    if(empty($sent['ok'])) $sent=send_text((int)$order['user_id'],$detail);
    if(empty($sent['ok'])) {
        panel_notify_full_admins('⚠️ نمایندگی پاسارگارد ساخته شد، اما پیام تحویل به خریدار نرسید.'."\n".'شماره سفارش: <code>'.h($orderId).'</code>'."\n".'نام کاربری: <code>'.h($creds['username']).'</code>');
    }
    if(function_exists('referral_credit_first_order')) referral_credit_first_order((int)$order['user_id']);
    send_purchase_report($orderId,'✅ نمایندگی پاسارگارد ساخته و تحویل داده شد','✅');
    return ['ok'=>true,'username'=>$creds['username'],'delivery_failed'=>empty($sent['ok'])];
}

/**
 * تعلیق نماینده‌ی این سفارش پس از رد سفارش و بازگشت وجه.
 * اگر نماینده روی پنل ساخته شده باشد با pg_update_reseller تعلیق می‌شود؛ خروجی false یعنی
 * تعلیق روی خود پنل تأیید نشده و مدیر اصلی برای تعلیق دستی مطلع شده است.
 */
function pg_suspend_reseller_for_order(string $orderId): bool
{
    $reseller = one('SELECT * FROM pg_resellers WHERE order_id = ?', [$orderId]);
    if ($reseller === null) {
        return true; // نماینده‌ای برای این سفارش ساخته نشده است.
    }
    if (in_array((string) $reseller['status'], ['deleted', 'expired'], true)
        || ((string) $reseller['status'] === 'suspended' && (int) ($reseller['suspended'] ?? 0) === 1)) {
        q("UPDATE panels SET status = 'expired' WHERE order_id = ? AND status = 'active'", [$orderId]);
        return true;
    }
    if ((int) ($reseller['panel_admin_id'] ?? 0) <= 0
        && str_contains((string) ($reseller['last_error'] ?? ''), 'نام کاربری انتخابی')) {
        // ساخت به دلیل گرفته بودن نام انتخابی متوقف شده بود؛ آن حساب روی پنل مال این سفارش نیست و تعلیق نمی‌شود.
        q("UPDATE pg_resellers SET status = 'suspended', suspended = 1 WHERE order_id = ?", [$orderId]);
        q("UPDATE panels SET status = 'expired' WHERE order_id = ? AND status = 'active'", [$orderId]);
        return true;
    }
    $result = pg_update_reseller((int) $reseller['id'], ['suspend' => true]);
    if (!empty($result['ok'])) {
        q("UPDATE pg_resellers SET status = 'suspended', suspended = 1, last_error = NULL WHERE order_id = ?", [$orderId]);
        q("UPDATE panels SET status = 'expired' WHERE order_id = ? AND status = 'active'", [$orderId]);
        return true;
    }
    if (!empty($result['missing'])) {
        // نماینده روی پنل نیست؛ چیزی برای تعلیق وجود ندارد.
        q("UPDATE pg_resellers SET status = 'suspended', suspended = 1, last_error = NULL WHERE order_id = ?", [$orderId]);
        q("UPDATE panels SET status = 'expired' WHERE order_id = ? AND status = 'active'", [$orderId]);
        return true;
    }
    $note = 'تعلیق نماینده‌ی پاسارگارد انجام نشد؛ مدیر باید آن را دستی روی پنل تعلیق کند. '
        . panel_error_sanitize((string) ($result['error'] ?? ''), [pg_secret_get('pg_password')]);
    q("UPDATE pg_resellers SET status = 'error', suspended = 1, last_error = ? WHERE order_id = ?",
        [mb_substr($note, 0, 500), $orderId]);
    q("UPDATE panels SET status = 'expired' WHERE order_id = ? AND status = 'active'", [$orderId]);
    panel_notify_full_admins('⚠️ نماینده‌ی پاسارگارد سفارش ردشده باید دستی تعلیق شود.' . "\n"
        . 'شماره سفارش: <code>' . h($orderId) . '</code>' . "\n"
        . 'نام کاربری: <code>' . h((string) $reseller['username']) . '</code>' . "\n"
        . h($note));
    return false;
}

function pg_encrypt_value(string $value): string { $iv=random_bytes(12);$tag='';$enc=openssl_encrypt($value,'aes-256-gcm',pg_crypto_key(),OPENSSL_RAW_DATA,$iv,$tag,'pg-reseller-v1');if($enc===false)throw new RuntimeException('encryption failed');return base64_encode($iv.$tag.$enc); }
function pg_decrypt_value(string $value): string { try{$key=pg_crypto_key();}catch(Throwable $e){return '';} $raw=base64_decode($value,true);if($raw===false||strlen($raw)<28)return ''; $v=openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),'pg-reseller-v1');return is_string($v)?$v:''; }

function pg_mark_failed(string $orderId,string $error): void {
    $error=panel_error_sanitize($error,[pg_secret_get('pg_password')]);
    q("UPDATE pg_resellers SET status='error',last_error=? WHERE order_id=?",[mb_substr($error,0,500),$orderId]);
    q("UPDATE orders SET status='pg_error' WHERE id=? AND status='pg_creating'",[$orderId]);
    panel_notify_full_admins('⚠️ خطای ساخت نمایندگی پاسارگارد'."\n".'شماره سفارش: <code>'.h($orderId).'</code>'."\n".h($error));
}

/** رکورد نماینده را با شناسه‌ی داخلی یا شماره سفارش پیدا می‌کند. */
function pg_reseller_row(int|string $idOrOrder): ?array
{
    return is_int($idOrOrder) || ctype_digit((string) $idOrOrder)
        ? one('SELECT * FROM pg_resellers WHERE id = ?', [(int) $idOrOrder])
        : one('SELECT * FROM pg_resellers WHERE order_id = ?', [(string) $idOrOrder]);
}

/** همگام‌سازی وضعیت نماینده از پنل: مصرف، سهمیه، تعلیق و شناسه‌ی مدیر در پنل. */
function pg_sync_reseller(int|string $idOrOrder): array
{
    $reseller = pg_reseller_row($idOrOrder);
    if ($reseller === null) {
        return ['ok' => false, 'error' => 'نماینده پیدا نشد.'];
    }
    $panel = pg_panel_by_id((int) ($reseller['panel_id'] ?? 0)) ?? pg_default_panel();
    if ($panel === null) {
        return ['ok' => false, 'error' => 'پنل این نماینده پیدا نشد.'];
    }
    $auth = pg_token_for($panel);
    if (!$auth['ok']) {
        return $auth;
    }
    $admin = pg_find_admin($panel, $auth['token'], (string) $reseller['username']);
    if ($admin === false) {
        return ['ok' => false, 'error' => 'وضعیت نماینده از پنل خوانده نشد؛ اتصال پنل را بررسی کنید.'];
    }
    if ($admin === null) {
        q('UPDATE pg_resellers SET synced_at = ?, last_error = ? WHERE id = ?',
            [now(), 'نماینده روی پنل پیدا نشد.', (int) $reseller['id']]);
        return ['ok' => false, 'error' => 'این نماینده روی پنل پیدا نشد؛ شاید حذف شده باشد.', 'missing' => true];
    }
    $used = 0;
    foreach (['used_traffic', 'used_data', 'data_used', 'traffic_used'] as $key) {
        if (is_numeric($admin[$key] ?? null)) {
            $used = (int) $admin[$key];
            break;
        }
    }
    $limit = is_numeric($admin['data_limit'] ?? null) ? (int) $admin['data_limit'] : (int) $reseller['data_limit'];
    $suspended = (string) ($admin['status'] ?? '') === 'disabled' ? 1 : 0;
    $panelAdminId = is_numeric($admin['id'] ?? null) ? (int) $admin['id'] : (int) ($reseller['panel_admin_id'] ?? 0);
    q('UPDATE pg_resellers SET used_traffic = ?, data_limit = ?, suspended = ?, panel_admin_id = ?, panel_id = ?, synced_at = ?, last_error = NULL WHERE id = ?',
        [$used, $limit, $suspended, $panelAdminId > 0 ? $panelAdminId : null, (int) $panel['id'], now(), (int) $reseller['id']]);
    return ['ok' => true, 'used_traffic' => $used, 'data_limit' => $limit, 'suspended' => $suspended === 1,
        'panel_admin_id' => $panelAdminId, 'admin' => $admin];
}

/**
 * ویرایش نماینده روی پنل: حجم، سقف کاربر، رمز، تعلیق/فعال‌سازی، حذف و ریست مصرف.
 * کلیدهای $changes: data_gb یا data_limit_bytes، max_users، password (خالی یعنی ساخت رمز تازه)،
 * suspend (bool)، delete (bool)، reset_usage (bool).
 */
function pg_update_reseller(int|string $idOrOrder, array $changes): array
{
    $reseller = pg_reseller_row($idOrOrder);
    if ($reseller === null) {
        return ['ok' => false, 'error' => 'نماینده پیدا نشد.'];
    }
    $panel = pg_panel_by_id((int) ($reseller['panel_id'] ?? 0)) ?? pg_default_panel();
    if ($panel === null) {
        return ['ok' => false, 'error' => 'پنل این نماینده پیدا نشد.'];
    }
    $panelAdminId = (int) ($reseller['panel_admin_id'] ?? 0);
    if ($panelAdminId <= 0) {
        $sync = pg_sync_reseller((int) $reseller['id']);
        if (!$sync['ok']) {
            return $sync;
        }
        $panelAdminId = (int) $sync['panel_admin_id'];
        $reseller = pg_reseller_row((int) $reseller['id']) ?? $reseller;
    }
    if ($panelAdminId <= 0) {
        return ['ok' => false, 'error' => 'شناسه‌ی نماینده در پنل مشخص نیست؛ ابتدا همگام‌سازی کنید.'];
    }
    $path = '/api/admin/by-id/' . $panelAdminId;
    if (!empty($changes['delete'])) {
        $r = pg_api_for((int) $panel['id'], 'DELETE', $path);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => 'حذف نماینده انجام نشد: ' . $r['error']];
        }
        q("UPDATE pg_resellers SET status = 'deleted', suspended = 1, synced_at = ? WHERE id = ?", [now(), (int) $reseller['id']]);
        q("UPDATE panels SET status = 'expired' WHERE order_id = ? AND status = 'active'", [(string) $reseller['order_id']]);
        return ['ok' => true, 'deleted' => true];
    }
    if (!empty($changes['reset_usage'])) {
        $r = pg_api_for((int) $panel['id'], 'POST', $path . '/reset');
        if (!$r['ok']) {
            return ['ok' => false, 'error' => 'ریست مصرف نماینده انجام نشد: ' . $r['error']];
        }
        q('UPDATE pg_resellers SET used_traffic = 0, synced_at = ? WHERE id = ?', [now(), (int) $reseller['id']]);
        if (count($changes) === 1) {
            return ['ok' => true, 'reset' => true];
        }
    }
    $body = [];
    $newPassword = null;
    if (isset($changes['data_gb'])) {
        $body['data_limit'] = pg_bytes_from_gb((int) $changes['data_gb']);
    } elseif (isset($changes['data_limit_bytes'])) {
        $body['data_limit'] = max(0, (int) $changes['data_limit_bytes']);
    }
    if (isset($changes['max_users'])) {
        $body['permission_overrides'] = ['max_users' => max(1, (int) $changes['max_users'])];
    }
    if (array_key_exists('password', $changes)) {
        $newPassword = (string) $changes['password'] !== '' ? (string) $changes['password'] : pg_strong_password();
        $body['password'] = $newPassword;
    }
    if (array_key_exists('suspend', $changes)) {
        $body['status'] = $changes['suspend'] ? 'disabled' : 'active';
    }
    if ($body === []) {
        return ['ok' => true];
    }
    $r = pg_api_for((int) $panel['id'], 'PUT', $path, $body);
    if (!$r['ok']) {
        return ['ok' => false, 'error' => 'ویرایش نماینده انجام نشد: ' . $r['error']];
    }
    $sets = ['synced_at = ?'];
    $params = [now()];
    if (isset($body['data_limit'])) {
        $sets[] = 'data_limit = ?';
        $params[] = $body['data_limit'];
    }
    if (isset($changes['max_users'])) {
        $sets[] = 'max_users = ?';
        $params[] = max(1, (int) $changes['max_users']);
    }
    if ($newPassword !== null) {
        $sets[] = 'password_enc = ?';
        $params[] = pg_encrypt_value($newPassword);
    }
    if (array_key_exists('suspend', $changes)) {
        $sets[] = 'suspended = ?';
        $params[] = $changes['suspend'] ? 1 : 0;
    }
    $params[] = (int) $reseller['id'];
    q('UPDATE pg_resellers SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
    return ['ok' => true, 'password' => $newPassword];
}

function pg_expire_tick(): int {
    foreach(rows("SELECT order_id,username FROM pg_resellers WHERE status='creating' AND created_at IS NOT NULL AND created_at<=DATE_SUB(NOW(),INTERVAL 10 MINUTE) LIMIT 50") as $stale) {
        $claimed=q("UPDATE pg_resellers SET status='error',last_error=? WHERE order_id=? AND status='creating' AND created_at<=DATE_SUB(NOW(),INTERVAL 10 MINUTE)",
            ['ساخت نمایندگی ناتمام ماند؛ لطفاً دوباره تلاش کنید.',$stale['order_id']]);
        if($claimed->rowCount()===1) {
            q("UPDATE orders SET status='pg_error' WHERE id=? AND status='pg_creating'",[$stale['order_id']]);
            panel_notify_full_admins('⚠️ ساخت نمایندگی پاسارگارد ناتمام ماند و سفارش برای تلاش دوباره آماده شد.'."\n".'شماره سفارش: <code>'.h((string)$stale['order_id']).'</code>');
        }
    }
    // نماینده‌ی پاسارگارد در API انقضا ندارد؛ غیرفعال‌سازی در موعد مقرر با Cron و روی همان پنل انجام می‌شود.
    $list=rows("SELECT * FROM pg_resellers WHERE status='delivered' AND expires_at<=NOW() LIMIT 50"); $count=0;
    foreach($list as $a){
        $r = pg_update_reseller((int) $a['id'], ['suspend' => true]);
        if(!empty($r['ok'])){
            $done=q("UPDATE pg_resellers SET status='expired', suspended=1 WHERE order_id=? AND status='delivered' AND expires_at<=NOW()",[$a['order_id']]);
            if($done->rowCount()===1){q("UPDATE panels SET status='expired' WHERE order_id=? AND status='active'",[$a['order_id']]);$count++;panel_notify_full_admins('⏰ اعتبار نمایندگی پاسارگارد با نام کاربری '.h((string)$a['username']).' به پایان رسید و حساب آن غیرفعال شد.');}
        } else {
            $alertKey='pg_expire_alert_'.preg_replace('/[^A-Za-z0-9_-]/','_',(string)$a['order_id']);
            if((int)setting_get($alertKey,'0')<time()-3600){
                setting_set($alertKey,(string)time());
                panel_notify_full_admins('⚠️ غیرفعال‌سازی نمایندگی منقضی پاسارگارد انجام نشد؛ در اجرای بعدی Cron دوباره تلاش خواهد شد.'."\n".'نام کاربری: <code>'.h((string)$a['username']).'</code>'."\n".h(panel_error_sanitize((string)($r['error']??''),[pg_secret_get('pg_password')])));
            }
        }
    }
    return $count;
}

/**
 * آدرس پنل را از متن واردشده توسط مدیر استخراج می‌کند؛ مسیر مخفی حفظ و مسیر داشبورد حذف می‌شود.
 * فقط HTTPS پذیرفته می‌شود و خروجی خالی یعنی آدرس معتبر نیست.
 */
function pg_normalize_url(string $raw): string
{
    $raw = trim(str_replace([' ', "\t", "\n", "\r"], '', $raw));
    if ($raw === '') {
        return '';
    }
    if (!preg_match('#^https?://#i', $raw)) {
        $raw = 'https://' . $raw;
    }
    $parts = parse_url($raw);
    if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
        return '';
    }
    $scheme = strtolower((string) $parts['scheme']);
    $host = (string) $parts['host'];
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
        return '';
    }
    if ($scheme !== 'https' || preg_match('/^[A-Za-z0-9.\-]+$/', $host) !== 1) {
        return '';
    }
    $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
    $path = rtrim((string) ($parts['path'] ?? ''), '/');
    if (str_ends_with(strtolower($path), '/dashboard')) {
        $path = rtrim(substr($path, 0, -strlen('/dashboard')), '/');
    }
    $normalized = $scheme . '://' . $host . $port . $path;
    return panel_url_is_public($normalized) ? $normalized : '';
}
