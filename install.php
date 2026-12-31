<?php
/**
 * نصب‌کننده‌ی SimorghBot؛ فقط برای نصب نخست اجرا می‌شود.
 * ترتیب کار: بررسی توکن و مدیر اصلی، اتصال به پایگاه‌داده، ساخت جدول‌ها، نوشتن config.php و قفل نصب، و در پایان ثبت Webhook.
 */
declare(strict_types=1);

require __DIR__ . '/src/loader.php';

/** نمایش صفحه‌ی نصب با سیاست‌های امنیتی مرورگر. */
function install_page(string $title, string $body): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; "
        . "font-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    header('X-Robots-Tag: noindex, nofollow');
    echo '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
        . '<meta name="theme-color" content="#0b0b0d"><meta name="robots" content="noindex,nofollow">'
        . '<link href="assets/vazirmatn.css" rel="stylesheet">'
        . '<title>' . h($title) . '</title><style>'
        . ':root{--bg:#0b0b0d;--card:#131215;--line:#27241e;--text:#f1ebdd;--muted:#968d7d;--amber:#e9a53b;--amber2:#f7cc73;--ok:#8fc27a;--bad:#e26d5c}'
        . '*{box-sizing:border-box}html,body{margin:0;min-height:100%}'
        . 'body{background:var(--bg);color:var(--text);font-family:Vazirmatn,Tahoma,sans-serif;font-size:15px;line-height:1.9;padding:0 0 110px}'
        . 'header{display:flex;align-items:center;gap:12px;padding:18px 18px 10px;max-width:520px;margin:0 auto}'
        . 'header img{width:44px;height:44px;border-radius:12px;border:1px solid var(--line)}'
        . 'header h1{font-size:17px;margin:0;font-weight:700}header p{margin:0;font-size:12px;color:var(--muted)}'
        . '.ver{margin-inline-start:auto;font-size:11px;color:var(--muted);border:1px solid var(--line);padding:3px 9px;border-radius:999px;direction:ltr}'
        . 'main{max-width:520px;margin:0 auto;padding:0 16px}'
        . '.steps{display:flex;gap:8px;overflow-x:auto;padding:6px 0 16px;scrollbar-width:none}.steps::-webkit-scrollbar{display:none}'
        . '.st{flex:0 0 auto;display:flex;align-items:center;gap:7px;padding:7px 12px;border-radius:999px;border:1px solid var(--line);font-size:13px;color:var(--muted);white-space:nowrap}'
        . '.st i{width:20px;height:20px;border-radius:50%;border:1px solid var(--line);display:inline-flex;align-items:center;justify-content:center;font-style:normal;font-size:11px}'
        . '.st.on{background:var(--amber);border-color:var(--amber);color:#17140d;font-weight:700}.st.on i{background:#17140d;color:var(--amber);border-color:#17140d}'
        . '.st.done{color:var(--ok);border-color:rgba(143,194,122,.4)}.st.done i{color:var(--ok);border-color:var(--ok)}'
        . '.card{background:var(--card);border:1px solid var(--line);border-radius:18px;padding:18px 16px;margin-bottom:14px}'
        . '.card h2{font-size:17px;margin:0 0 4px;font-weight:700}.card .lead{margin:0 0 14px;color:var(--muted);font-size:13px}'
        . '.f{margin-bottom:14px}.f label{display:flex;justify-content:space-between;align-items:baseline;font-size:14px;color:#d8d0bf;margin-bottom:6px;gap:8px}'
        . '.f label em{font-style:normal;font-family:monospace;font-size:11px;color:var(--muted);direction:ltr}'
        . '.f input{width:100%;height:50px;padding:0 14px;border-radius:12px;border:1px solid var(--line);background:#0b0b0d;color:var(--text);font:inherit;font-size:15px}'
        . '.f input.ltr{direction:ltr;text-align:left;font-family:monospace}'
        . '.f input::placeholder{color:#55503f;font-size:14px}.f input:focus{outline:none;border-color:var(--amber);box-shadow:0 0 0 4px rgba(233,165,59,.16)}'
        . '.hint{font-size:12px;color:var(--muted);margin-top:6px}'
        . '.tip{background:rgba(233,165,59,.07);border:1px solid rgba(233,165,59,.25);border-radius:14px;padding:12px 14px;font-size:13px;color:#e4dccb;margin-top:6px}'
        . '.err{background:#2a1212;border:1px solid #6b2a24;color:#f6d3cd;border-radius:14px;padding:12px 14px;margin-bottom:14px;font-size:14px}'
        . '.ok{color:#d7ecc9;font-size:14px}.ok ul{padding:0 0 0 18px;margin:10px 0 0}.ok li{margin-bottom:8px}'
        . 'a{color:var(--amber2);direction:ltr;unicode-bidi:isolate;overflow-wrap:anywhere}'
        . '.bar{position:fixed;inset-inline:0;bottom:0;padding:12px 16px calc(12px + env(safe-area-inset-bottom));background:rgba(11,11,13,.94);border-top:1px solid var(--line)}'
        . '.bar button{display:block;width:100%;max-width:520px;margin:0 auto;height:52px;border:0;border-radius:14px;font:inherit;font-weight:700;font-size:16px;color:#17140d;background:linear-gradient(180deg,var(--amber2),var(--amber));cursor:pointer}'
        . '</style></head><body>'
        . '<header><img src="assets/logo.png" width="44" height="44" alt="SimorghBot"><div><h1>نصب SimorghBot</h1><p>راه‌اندازی فروشگاه تلگرامی روی هاست شما</p></div><span class="ver">v3.4.1</span></header>'
        . $body . '</body></html>';
    exit;
}

/** نام جدول‌های ربات از فایل schema خوانده می‌شود. */
function bot_table_names(): array
{
    preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+)/', (string) file_get_contents(SB_ROOT . '/src/schema.php'), $m);
    return array_values(array_unique($m[1]));
}

/** حذف جدول‌های خود ربات؛ جدول‌های دیگر پایگاه‌داده دست نمی‌خورند. */
function reset_bot_tables(PDO $pdo): void
{
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach (bot_table_names() as $table) {
        $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
}


/** خواندن مقدار متنی فرم، بدون هشدار در برابر ورودی‌های نامعتبر. */
function install_post(string $name): string
{
    $value = $_POST[$name] ?? '';
    return is_string($value) ? $value : '';
}

/** وجود config یا قفل نصب یعنی ربات نصب شده است؛ نصب ناقص هم دوباره باز نمی‌شود. */
function install_already_done(): bool
{
    return is_file(SB_ROOT . '/config.php') || is_file(SB_ROOT . '/installed.lock');
}

/**
 * کلید راه‌اندازی در فایل install-key.txt، کنار نصب‌کننده، ساخته می‌شود.
 * این کلید فقط از File Manager هاست خوانده می‌شود و دسترسی وب به آن بسته است.
 */
function install_setup_key(): ?string
{
    $file = SB_ROOT . '/install-key.txt';
    if (is_file($file)) {
        $key = trim((string) @file_get_contents($file));
        if ($key !== '') {
            return $key;
        }
        // فایل خالی/ناقص (مثلاً قطع شدن ساخت قبلی) نباید نصب‌کننده را برای همیشه قفل کند.
        $key = bin2hex(random_bytes(16));
        if (@file_put_contents($file, $key . "\n", LOCK_EX) === strlen($key) + 1) {
            @chmod($file, 0600);
            return $key;
        }
        return null;
    }
    $key = bin2hex(random_bytes(16));
    $fh = @fopen($file, 'xb');
    if ($fh === false) {
        // شاید درخواست هم‌زمان دیگری آن را ساخته باشد.
        $existing = is_file($file) ? trim((string) @file_get_contents($file)) : '';
        return $existing !== '' ? $existing : null;
    }
    $written = fwrite($fh, $key . "\n");
    $closed = fclose($fh);
    @chmod($file, 0600);
    return $written === strlen($key) + 1 && $closed ? $key : null;
}

/** توکن CSRF با کوکی double-submit؛ نیازی به Session روی هاست اشتراکی نیست. */
function install_csrf_token(): string
{
    $cookie = $_COOKIE['sb_install_csrf'] ?? '';
    if (is_string($cookie) && preg_match('/^[a-f0-9]{64}$/', $cookie) === 1) {
        return $cookie;
    }
    $token = bin2hex(random_bytes(32));
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    setcookie('sb_install_csrf', $token, [
        'expires' => time() + 3600,
        'path' => rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    $_COOKIE['sb_install_csrf'] = $token;
    return $token;
}

function install_csrf_valid(): bool
{
    $cookie = $_COOKIE['sb_install_csrf'] ?? '';
    return is_string($cookie) && $cookie !== '' && hash_equals($cookie, install_post('csrf'));
}

/** نوشتن امن فایل: ابتدا در فایل موقت، سپس جایگزینی نهایی پس از بررسی کامل نوشتن. */
function install_write_atomic(string $target, string $content): bool
{
    $tmp = $target . '.tmp-' . bin2hex(random_bytes(6));
    $fh = @fopen($tmp, 'xb');
    if ($fh === false) {
        return false;
    }
    $written = fwrite($fh, $content);
    $flushed = fflush($fh);
    $closed = fclose($fh);
    @chmod($tmp, 0600);
    if ($written !== strlen($content) || !$flushed || !$closed || !@rename($tmp, $target)) {
        @unlink($tmp);
        return false;
    }
    @chmod($target, 0600);
    return is_file($target);
}

/** ساخت آدرس پایه‌ی Webhook از روی دامنه و مسیر معتبر؛ به هدر Host به‌تنهایی اعتماد نمی‌شود. */
function install_base_url(): ?string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    if (!$https) {
        return null;
    }
    $host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
    if (preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*(?::\d{1,5})?$/', $host) !== 1) {
        return null;
    }
    if (str_contains($host, ':')) {
        $port = (int) substr($host, strrpos($host, ':') + 1);
        if ($port < 1 || $port > 65535) {
            return null;
        }
    }
    $dir = rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    if ($dir !== '' && (preg_match('#^/[A-Za-z0-9/_.\-]+$#', $dir) !== 1 || str_contains($dir, '..'))) {
        return null;
    }
    return 'https://' . $host . $dir;
}

if (install_already_done()) {
    @unlink(SB_ROOT . '/install-key.txt');
    install_page('نصب انجام شده', '<main><div class="card"><h2>ربات قبلاً نصب شده است</h2>'
        . '<p class="lead">نصب روی این هاست انجام شده و نصب‌کننده دیگر اجرا نمی‌شود. برای تغییر تنظیمات، فایل config.php را ویرایش کنید.</p></div></main>');
}

$errors = [];
$values = ['admin' => '', 'db_host' => 'localhost', 'db_name' => '', 'db_user' => ''];
$done = null;
$setupKey = install_setup_key();
$csrfToken = install_csrf_token();
if ($setupKey === null) {
    $errors[] = 'فایل کلید راه‌اندازی ساخته نشد. در File Manager بررسی کنید پوشه‌ی ربات قابل نوشتن باشد، سپس این صفحه را دوباره باز کنید.';
}

$installLock = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // دو نصب هم‌زمان نباید با هم تداخل کنند؛ دومی پیام روشن می‌گیرد و چیزی را تغییر نمی‌دهد.
    if (!is_dir(SB_ROOT . '/storage')) {
        @mkdir(SB_ROOT . '/storage', 0700, true);
    }
    $installLock = @fopen(SB_ROOT . '/storage/install.lock', 'c');
    if ($installLock === false || !flock($installLock, LOCK_EX | LOCK_NB)) {
        $errors[] = 'نصب دیگری در حال انجام است؛ چند لحظه صبر کنید و دوباره تلاش کنید.';
        $installLock = null;
    } elseif (install_already_done()) {
        $errors[] = 'ربات قبلاً نصب شده است و نصب‌کننده دیگر اجرا نمی‌شود.';
    }
    $botToken = trim(install_post('token'));
    $values['admin'] = normalize_digits(trim(install_post('admin')));
    $values['db_host'] = trim(install_post('db_host')) ?: 'localhost';
    $values['db_name'] = trim(install_post('db_name'));
    $values['db_user'] = trim(install_post('db_user'));
    $dbPass = install_post('db_pass');
    $resetConfirm = trim(install_post('reset_confirm'));

    // پیش از هر بررسی یا اتصالی: کلید راه‌اندازی و CSRF باید درست باشند.
    if ($setupKey === null || !hash_equals($setupKey, trim(install_post('setup_key')))) {
        $errors[] = 'کلید راه‌اندازی درست نیست. فایل install-key.txt را از File Manager باز کنید و کلید داخل آن را دقیقاً همان‌طور که هست وارد کنید.';
    }
    if (!install_csrf_valid()) {
        $errors[] = 'این درخواست معتبر نیست. صفحه را تازه‌سازی کنید و فرم را دوباره ارسال کنید.';
    }

    $base = install_base_url();
    if ($base === null) {
        $errors[] = 'نصب باید از آدرس HTTPS دامنه انجام شود؛ تلگرام Webhook را فقط روی آدرس امن می‌پذیرد.';
    }
    $base = $base ?? '';

    if (!preg_match('/^\d{5,12}:[A-Za-z0-9_-]{30,}$/', $botToken)) {
        $errors[] = 'توکن ربات درست وارد نشده است. توکن را از @BotFather کپی و دوباره وارد کنید.';
    }
    if (!preg_match('/^\d{5,15}$/', $values['admin'])) {
        $errors[] = 'شناسه‌ی عددی مدیر اصلی را وارد کنید؛ فقط عدد، بدون @ و فاصله.';
    }
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $values['db_name']) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $values['db_user'])) {
        $errors[] = 'نام پایگاه‌داده و نام کاربری آن فقط می‌تواند شامل حروف انگلیسی، عدد، خط زیر (_) و خط تیره (-) باشد.';
    }
    $dbHostOnly = $values['db_host'];
    $dbPort = null;
    if (preg_match('/^(.+):(\d{1,5})$/', $values['db_host'], $hostMatch) === 1) {
        $dbHostOnly = $hostMatch[1];
        $dbPort = (int) $hostMatch[2];
        if ($dbPort < 1 || $dbPort > 65535) {
            $errors[] = 'پورت پایگاه‌داده معتبر نیست؛ عددی بین ۱ تا ۶۵۵۳۵ وارد کنید.';
        }
    }
    if (!preg_match('/^[A-Za-z0-9._-]{1,128}$/', $dbHostOnly)) {
        $errors[] = 'میزبان پایگاه‌داده معتبر نیست. در بیشتر هاست‌های cPanel مقدار localhost درست است.';
    }
    if ($resetConfirm !== '' && $resetConfirm !== 'حذف') {
        $errors[] = 'برای پاک‌سازی اطلاعات قبلی، دقیقاً کلمه‌ی «حذف» را بنویسید؛ در غیر این صورت این قسمت را خالی بگذارید.';
    }

    $botUsername = '';
    if (!$errors) {
        $me = tg_raw($botToken, 'getMe');
        if (empty($me['ok'])) {
            $errors[] = 'تلگرام این توکن را قبول نکرد. توکن ربات را در @BotFather بررسی و دوباره وارد کنید.';
        } else {
            $botUsername = (string) $me['result']['username'];
        }
    }

    // ترتیب امن: اول همه‌ی اعتبارسنجی‌ها و اتصال‌ها، بعد ساخت جدول‌ها و نوشتن config،
    // و فقط در پایان ثبت Webhook؛ تا تلگرام پیش از آماده شدن ربات آپدیت نفرستد.
    $pdo = null;
    if (!$errors) {
        try {
            $dsn = 'mysql:host=' . $dbHostOnly . ($dbPort !== null ? ';port=' . $dbPort : '')
                . ';dbname=' . $values['db_name'] . ';charset=utf8mb4';
            $pdo = new PDO($dsn, $values['db_user'], $dbPass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 8]);
            $pdo->query('SELECT 1');
        } catch (Throwable $e) {
            error_log('[SimorghBot install] ' . $e->getMessage());
            $errors[] = 'اتصال به پایگاه‌داده برقرار نشد. نام کامل پایگاه‌داده، نام کاربری و رمز آن را با اطلاعات cPanel تطبیق دهید.';
            $pdo = null;
        }
    }

    // پیش از هر کار مخربی مطمئن می‌شویم پوشه‌ی ربات قابل نوشتن است.
    if (!$errors) {
        $probe = SB_ROOT . '/.install-probe-' . bin2hex(random_bytes(6));
        $fh = @fopen($probe, 'xb');
        $probeOk = $fh !== false && fwrite($fh, 'ok') === 2;
        if ($fh !== false) {
            $probeOk = fclose($fh) && $probeOk;
        }
        if (!$probeOk || !@unlink($probe)) {
            @unlink($probe);
            $errors[] = 'پوشه‌ی ربات قابل نوشتن نیست. سطح دسترسی پوشه را در File Manager بررسی کنید و دوباره تلاش کنید.';
        }
    }

    $secret = bin2hex(random_bytes(24));
    if (!$errors && $pdo !== null) {
        try {
            if ($resetConfirm === 'حذف') {
                reset_bot_tables($pdo);
            }
            install_schema($pdo);
            $seed = $pdo->prepare('INSERT IGNORE INTO settings (k, v) VALUES (?, ?)');
            foreach ([['bot_username', $botUsername], ['test_limit', '1'],
                      ['payment_card', 'ثبت نشده'], ['payment_owner', 'ثبت نشده']] as [$k, $v]) {
                $seed->execute([$k, $v]);
            }
            // نسخه‌ی اسکیمای نصب تازه همین حالا ثبت می‌شود تا نخستین درخواست مهاجرت اضافه اجرا نکند.
            $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
                ->execute(['schema_version', SB_SCHEMA_VERSION]);
        } catch (Throwable $e) {
            error_log('[SimorghBot install] ' . $e->getMessage());
            $errors[] = 'جدول‌های ربات ساخته نشدند. مطمئن شوید کاربر پایگاه‌داده به آن اضافه شده و دسترسی کامل (ALL PRIVILEGES) دارد، سپس دوباره تلاش کنید.';
        }
    }

    if (!$errors && $pdo !== null) {
        $config = [
            'bot_token' => $botToken,
            'bot_username' => $botUsername,
            'admin_id' => (int) $values['admin'],
            'db_host' => $dbHostOnly,
            'db_port' => $dbPort,
            'db_name' => $values['db_name'],
            'db_user' => $values['db_user'],
            'db_pass' => $dbPass,
            'webhook_secret' => $secret,
            'app_secret' => bin2hex(random_bytes(32)),
            'store_name' => '',
            'webapp_url' => $base,
        ];
        $configContent = "<?php\n// تنظیمات SimorghBot — این فایل حاوی اطلاعات محرمانه است؛ آن را در اختیار دیگران نگذارید.\nreturn "
            . var_export($config, true) . ";\n";
        if (!install_write_atomic(SB_ROOT . '/config.php', $configContent)) {
            $errors[] = 'فایل تنظیمات ساخته نشد. قابل نوشتن بودن پوشه‌ی ربات را بررسی کنید و دوباره تلاش کنید.';
        } elseif (!install_write_atomic(SB_ROOT . '/installed.lock', 'installed ' . date('c') . "\n")) {
            // config نوشته شده و نصب از این لحظه «انجام‌شده» حساب می‌شود تا قابل تصرف نباشد.
            $errors[] = 'فایل قفل نصب ساخته نشد، اما config.php ایجاد شده است. '
                . 'فایل installed.lock را دستی در پوشه‌ی ربات بسازید و سپس install.php را حذف کنید.';
        } else {
            // Webhook آخرین قدم است؛ ربات و پایگاه‌داده آماده‌اند و تازه حالا تلگرام آپدیت می‌فرستد.
            $hook = tg_raw($botToken, 'setWebhook', [
                'url' => $base . '/webhook.php',
                'secret_token' => $secret,
                'allowed_updates' => json_encode(['message', 'callback_query']),
                'drop_pending_updates' => 'true',
            ]);
            if (empty($hook['ok'])) {
                error_log('[SimorghBot install] setWebhook: ' . (string) ($hook['description'] ?? ''));
                // نصب ناتمام نباید قفل شود؛ config و قفل برداشته می‌شوند تا پس از رفع مشکل دوباره تلاش شود.
                @unlink(SB_ROOT . '/config.php');
                @unlink(SB_ROOT . '/installed.lock');
                $errors[] = 'ثبت Webhook در تلگرام انجام نشد. فعال بودن SSL دامنه و در دسترس بودن هاست را بررسی کنید و دوباره تلاش کنید.';
            } else {
                $keyRemoved = @unlink(SB_ROOT . '/install-key.txt');
                $done = ['username' => $botUsername, 'base' => $base,
                    'key' => substr(hash('sha256', $secret), 0, 16),
                    'key_removed' => $keyRemoved];
            }
        }
    }
}

if ($done !== null) {
    install_page('نصب انجام شد', '<main><div class="card ok"><h2>نصب کامل شد</h2>'
        . '<p class="lead">ربات شما، <a href="https://t.me/' . h($done['username']) . '">@' . h($done['username']) . '</a> ، آماده‌ی استفاده است.</p>'
        . '<ul><li>در تلگرام ربات را باز کنید و دستور <b>/start</b> را بفرستید.</li>'
        . '<li>با همان حساب مدیر اصلی وارد پنل مدیریت شوید و شماره کارت، صاحب کارت و پلن‌ها را ثبت کنید.</li>'
        . '<li>آدرس مینی‌اپ: <a href="' . h($done['base']) . '/miniapp.php">' . h($done['base']) . '/miniapp.php</a></li>'
        . '<li>صفحه‌ی بررسی سلامت: <a href="' . h($done['base']) . '/selftest.php?key=' . h($done['key']) . '">selftest.php</a></li>'
        . ($done['key_removed'] ? '' : '<li><b>فایل install-key.txt را از File Manager حذف کنید.</b></li>')
        . '<li><b>در پایان، فایل install.php را هم از هاست حذف کنید.</b></li></ul></div></main>');
}

$errHtml = '';
if ($errors) {
    $errHtml = '<div class="err">' . implode('<br>', array_map('h', $errors)) . '</div>';
}

/** ساخت فیلد فرم؛ مقدار فیلدهای رمز هیچ‌وقت دوباره در صفحه نمایش داده نمی‌شود. */
$field = static function (string $name, string $label, string $hint, string $type = 'text', string $cls = '') use (&$values): string {
    $val = $type === 'password' ? '' : h($values[$name] ?? '');
    return '<div class="f"><label><span>' . h($label) . '</span><em>' . h($hint) . '</em></label>'
        . '<input class="' . $cls . '" type="' . $type . '" name="' . $name . '" value="' . $val . '"'
        . ' autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="256">'
        . '</div>';
};

install_page('نصب SimorghBot', '<main>'
    . '<nav class="steps" aria-label="مراحل نصب">'
    . '<div class="st on"><i>۱</i>ربات تلگرام</div>'
    . '<div class="st"><i>۲</i>مدیر اصلی</div>'
    . '<div class="st"><i>۳</i>پایگاه‌داده</div>'
    . '<div class="st"><i>۴</i>پایان</div></nav>'
    . $errHtml
    . '<form id="install" method="post" novalidate>'
    . '<input type="hidden" name="csrf" value="' . h($csrfToken) . '">'
    . '<section class="card"><h2>کلید راه‌اندازی</h2><p class="lead">این کلید ثابت می‌کند نصب را صاحب هاست انجام می‌دهد. در cPanel وارد '
    . '<b>File Manager</b> شوید، در پوشه‌ی ربات فایل <b>install-key.txt</b> را باز کنید و کلید داخل آن را اینجا وارد کنید. '
    . 'این فایل از طریق اینترنت خوانده نمی‌شود و پس از نصب حذف خواهد شد.</p>'
    . $field('setup_key', 'کلید راه‌اندازی', 'داخل فایل install-key.txt', 'password', 'ltr')
    . '</section>'
    . '<section class="card"><h2>ربات تلگرام</h2><p class="lead">توکن ربات را از @BotFather بگیرید. شناسه‌ی عددی مدیر اصلی هم با @userinfobot مشخص می‌شود.</p>'
    . $field('token', 'توکن ربات', 'مثال: 123456789:AAHxxxxxxxxxxxx', 'password', 'ltr')
    . $field('admin', 'شناسه‌ی عددی مدیر اصلی', 'مثال: 123456789', 'text', 'ltr')
    . '</section>'
    . '<section class="card"><h2>پایگاه‌داده</h2><p class="lead">اگر هنوز پایگاه‌داده نساخته‌اید، اول در cPanel از بخش MySQL Databases آن را بسازید، یک کاربر به آن اضافه کنید و دسترسی کامل بدهید. نام‌ها را دقیقاً همان‌طور که cPanel نشان می‌دهد وارد کنید.</p>'
    . $field('db_host', 'میزبان پایگاه‌داده', 'مثال: localhost', 'text', 'ltr')
    . $field('db_name', 'نام پایگاه‌داده', 'مثال: cpuser_simorgh', 'text', 'ltr')
    . $field('db_user', 'نام کاربری پایگاه‌داده', 'مثال: cpuser_simorgh', 'text', 'ltr')
    . $field('db_pass', 'رمز پایگاه‌داده', 'رمز کاربر پایگاه‌داده', 'password', 'ltr')
    . $field('reset_confirm', 'پاک‌سازی اطلاعات قبلی (اختیاری)', 'برای حذف کامل بنویسید: حذف', 'text', 'ltr')
    . '<div class="tip"><b>توجه:</b> اگر کلمه‌ی <b>حذف</b> را بنویسید، همه‌ی اطلاعات قبلی ربات پاک می‌شود و برگشتی ندارد. فقط وقتی این کار را انجام دهید که از اطلاعات فعلی نسخه‌ی پشتیبان دارید. در نصب تازه، این قسمت را خالی بگذارید.</div>'
    . '<div class="tip">نام پایگاه‌داده در cPanel معمولاً با پیشوند نام کاربری هاست ساخته می‌شود؛ مثلاً <b>cpuser_simorgh</b>.</div>'
    . '</section>'
    . '</form></main>'
    . '<div class="bar"><button type="submit" form="install">شروع نصب</button></div>');
