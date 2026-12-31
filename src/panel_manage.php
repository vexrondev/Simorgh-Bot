<?php
/**
 * صفحه‌های مدیریت پنل‌های NX و فروش دستی.
 */
declare(strict_types=1);

/** متن صفحه‌ی مشخصات یک پنل NX. */
function nxp_view_text(array $p): string
{
    $status = (int) $p['enabled'] === 1
        ? '🟢 فعال؛ در فروش‌های تازه استفاده می‌شود'
        : '⚪️ غیرفعال؛ در فروش‌های تازه استفاده نمی‌شود';
    $test = (string) ($p['last_status'] ?? '') !== '' ? (string) $p['last_status'] : 'هنوز بررسی نشده است';
    return '<b>🛰 پنل «' . h((string) $p['name']) . '»</b>' . "\n" .
        RULE . "\n" .
        '🏷 نوع پنل: <b>نکسورا / NX</b>' . "\n" .
        '🌐 آدرس پنل: <code>' . h((string) $p['url']) . '</code>' . "\n" .
        '📡 وضعیت: ' . $status . "\n" .
        '🔗 پلن‌های متصل: <b>' . nx_panel_product_count((int) $p['id']) . '</b>' .
        '   👥 نماینده‌های ساخته‌شده: <b>' . nx_panel_reseller_count((int) $p['id']) . '</b>' . "\n" .
        '🧪 آخرین بررسی اتصال: ' . h($test);
}

/** دکمه‌های صفحه‌ی مشخصات پنل. */
function nxp_view_kb(array $p): string
{
    $id = (int) $p['id'];
    $toggle = (int) $p['enabled'] === 1 ? '⏸ غیرفعال کردن' : '▶️ فعال کردن';
    return kb([
        [btn('🧪 بررسی اتصال', 'nxp_test_' . $id, 'success')],
        [btn('✏️ ویرایش نام', 'nxp_rename_' . $id, ''), btn('🔗 ویرایش آدرس', 'nxp_url_' . $id, '')],
        [btn('🔑 تعویض توکن', 'nxp_token_' . $id, '')],
        [btn($toggle, 'nxp_toggle_' . $id, '')],
        [btn('🗑 حذف پنل', 'nxp_delask_' . $id, 'danger')],
        admin_back('admin_panels'),
    ]);
}

/** متن صفحه‌ی مشخصات یک پنل پاسارگارد. */
function pgp_view_text(array $p): string
{
    $status = (int) $p['enabled'] === 1
        ? '🟢 فعال؛ در فروش‌های تازه استفاده می‌شود'
        : '⚪️ غیرفعال؛ در فروش‌های تازه استفاده نمی‌شود';
    $test = (string) ($p['last_status'] ?? '') !== '' ? (string) $p['last_status'] : 'هنوز بررسی نشده است';
    return '<b>🛰 پنل «' . h((string) $p['name']) . '»</b>' . "\n" .
        RULE . "\n" .
        '🏷 نوع پنل: <b>پاسارگارد (PasarGuard)</b>' . "\n" .
        '🌐 آدرس پنل: <code>' . h((string) $p['url']) . '</code>' . "\n" .
        '📡 وضعیت: ' . $status . "\n" .
        '🔗 پلن‌های متصل: <b>' . pg_panel_product_count((int) $p['id']) . '</b>' .
        '   👥 نماینده‌های ساخته‌شده: <b>' . pg_panel_reseller_count((int) $p['id']) . '</b>' . "\n" .
        '🧪 آخرین بررسی اتصال: ' . h($test);
}

/** دکمه‌های صفحه‌ی مشخصات پنل پاسارگارد. */
function pgp_view_kb(array $p): string
{
    $id = (int) $p['id'];
    $toggle = (int) $p['enabled'] === 1 ? '⏸ غیرفعال کردن' : '▶️ فعال کردن';
    return kb([
        [btn('🧪 بررسی اتصال', 'pgp_test_' . $id, 'success')],
        [btn('✏️ ویرایش نام', 'pgp_rename_' . $id, ''), btn('🔗 ویرایش آدرس', 'pgp_url_' . $id, '')],
        [btn('👤 تعویض نام کاربری', 'pgp_user_' . $id, ''), btn('🔐 تعویض رمز عبور', 'pgp_pass_' . $id, '')],
        [btn($toggle, 'pgp_toggle_' . $id, '')],
        [btn('🗑 حذف پنل', 'pgp_delask_' . $id, 'danger')],
        admin_back('admin_panels'),
    ]);
}

/** نام پنل نکسورا / NX متصل به پلن؛ «—» یعنی پلن به پنلی متصل نیست. */
function nx_product_panel_name(array $product): string
{
    $id = (int) ($product['nx_panel_id'] ?? 0);
    if ($id <= 0) {
        return '—';
    }
    $panel = nx_panel($id);
    return $panel === null ? '—' : (string) $panel['name'];
}

/** فهرست پنل‌های نکسورا / NX فعال برای انتخاب هنگام تنظیم پلن. */
function nx_enabled_panels(): array
{
    return rows('SELECT * FROM nx_panels WHERE enabled = 1 ORDER BY name ASC');
}

/* ------------------------------------------------------------ وضعیت فعلی سرور پنل */

/** حجم را به شکل خوانا، با واحد گیگابایت یا مگابایت، نمایش می‌دهد. */
function nx_format_bytes(int $bytes): string
{
    if ($bytes <= 0) {
        return '0 MB';
    }
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    }
    return number_format($bytes / 1048576, 0) . ' MB';
}

/** مدت فعالیت سرور به شکل «۲ روز و ۳ ساعت». */
function nx_format_uptime(int $seconds): string
{
    if ($seconds <= 0) {
        return '—';
    }
    $days = intdiv($seconds, 86400);
    $hours = intdiv($seconds % 86400, 3600);
    $mins = intdiv($seconds % 3600, 60);
    $parts = [];
    if ($days > 0) {
        $parts[] = $days . ' روز';
    }
    if ($hours > 0) {
        $parts[] = $hours . ' ساعت';
    }
    if ($days === 0) {
        $parts[] = $mins . ' دقیقه';
    }
    return implode(' ', $parts);
}

/** درصد مصرف؛ اگر مقدار کل مشخص نباشد، چیزی نمایش داده نمی‌شود. */
function nx_percent(int $used, int $total): string
{
    if ($total <= 0) {
        return '';
    }
    return ' (' . number_format($used * 100 / $total, 1) . '%)';
}

/**
 * وضعیت فعلی سرور پنل از مسیر GET /api/v1/panel/info خوانده می‌شود.
 * اگر پنل پاسخ ندهد، دلیل دقیق، از جمله خطای 404، نمایش داده می‌شود.
 */
function nxp_status_block(array $panel): string
{
    if ((int) $panel['enabled'] !== 1) {
        return '⚪️ <b>پنل غیرفعال است</b>' . "\n" . 'تا وقتی پنل فعال نشود، وضعیت سرور آن نمایش داده نمی‌شود.';
    }
    $r = nx_request((string) $panel['url'], nx_panel_token($panel), 'GET', '/panel/info');
    if (!$r['ok'] || !is_array($r['data'])) {
        return '❌ <b>ارتباط با پنل برقرار نیست</b>' . "\n" . h(nx_explain_error($r));
    }
    $d = $r['data'];
    $num = static fn(string $key): int => is_numeric($d[$key] ?? null) ? (int) $d[$key] : 0;
    $str = static fn(string $key): string => is_string($d[$key] ?? null) && $d[$key] !== '' ? $d[$key] : '—';
    $memTotal = $num('sys_mem_total');
    $memUsed = $num('sys_mem_used');
    $diskTotal = $num('disk_total');
    $diskUsed = $num('disk_used');
    return '🖥 <b>وضعیت فعلی سرور پنل</b>' . "\n" . RULE . "\n" .
        '🏷 نسخه‌ی پنل: <b>' . h($str('version')) . '</b>' . "\n" .
        '⏱ مدت فعالیت سرور: ' . h(nx_format_uptime($num('uptime'))) . "\n" .
        '⚙️ پردازنده: ' . $num('num_cpu') . ' هسته؛ بار فعلی سیستم: ' .
            number_format(is_numeric($d['load_avg_1'] ?? null) ? (float) $d['load_avg_1'] : 0, 2) . "\n" .
        '🧠 حافظه: ' . nx_format_bytes($memUsed) . ' / ' . nx_format_bytes($memTotal) . nx_percent($memUsed, $memTotal) . "\n" .
        '💾 دیسک: ' . nx_format_bytes($diskUsed) . ' / ' . nx_format_bytes($diskTotal) . nx_percent($diskUsed, $diskTotal) . "\n" .
        '🗄 پایگاه‌داده: ' . h($str('db_driver')) . ' · ' . nx_format_bytes($num('db_size'));
}

/* ------------------------------------------------------------ فروش دستی؛ نام و برچسب پنل */

/** عنوان نمایشی پنل فروش دستی: نام انتخابی مدیر و در نبود آن، نام کاربری. */
function stock_label(array $s): string
{
    $title = trim((string) ($s['title'] ?? ''));
    return $title !== '' ? $title : (string) ($s['name'] ?? '—');
}

/** عنوان هر مرحله‌ی افزودن پنل فروش دستی؛ اگر تعداد مراحل مشخص نباشد، فقط عنوان نمایش داده می‌شود. */
function manual_step_text(int $step, int $total, string $title): string
{
    $head = '<b>➕ افزودن پنل فروش دستی</b>' . "\n" . RULE . "\n";
    if ($total > 0) {
        $head .= '📍 مرحله‌ی ' . $step . ' از ' . $total . ' — <b>' . h($title) . '</b>' . "\n\n";
    } else {
        $head = '<b>' . h($title) . '</b>' . "\n" . RULE . "\n";
    }
    return $head;
}

/** بررسی تکراری نبودن نام پنل فروش دستی یا NX. */
function manual_title_taken(string $title, int $exceptStockId = 0): bool
{
    return (int) scalar('SELECT COUNT(*) FROM panel_stock WHERE title = ? AND id <> ?', [$title, $exceptStockId]) > 0
        || nx_name_taken($title);
}

/** پیام موفقیت پس از ثبت پنل فروش دستی. */
function manual_success_text(string $title, string $plan, int $ready): string
{
    return '✅ <b>پنل «' . h($title) . '» ثبت شد</b>' . "\n" . RULE . "\n" .
        '📦 پلن متصل: <b>' . h($plan) . '</b>' . "\n" .
        '🟢 وضعیت: آماده‌ی فروش' . "\n" .
        '📊 موجودی آماده‌ی فروش این پلن: <b>' . $ready . '</b>' . "\n\n" .
        '💡 پس از خرید و تأیید سفارش، مشخصات این پنل به‌صورت خودکار برای مشتری ارسال می‌شود.';
}

/* ------------------------------------------------------------ فروش دستی؛ پنل در حال تکمیل */

/** مشخصاتی که برای آماده شدن پنل هنوز لازم است؛ فهرست خالی یعنی پنل کامل شده است. */
function manual_missing_fields(array $s): array
{
    $missing = [];
    if ((int) ($s['product_id'] ?? 0) <= 0) {
        $missing[] = 'پلن';
    }
    if (trim((string) ($s['address'] ?? '')) === '') {
        $missing[] = 'آدرس';
    }
    if (trim((string) ($s['name'] ?? '')) === '') {
        $missing[] = 'نام کاربری';
    }
    if (trim((string) ($s['password'] ?? '')) === '') {
        $missing[] = 'رمز عبور';
    }
    return $missing;
}

/** وضعیت نمایشی پنل فروش دستی. */
function stock_status_label(array $s): string
{
    if ((string) $s['status'] === 'sold') {
        return '🔴 فروخته شد';
    }
    if ((string) $s['status'] === 'available') {
        return '🟢 آماده‌ی فروش';
    }
    $missing = manual_missing_fields($s);
    return '⚪️ در انتظار تکمیل مشخصات' . ($missing !== [] ? ' (' . implode('، ', $missing) . ')' : '');
}

/** اگر همه‌ی مشخصات کامل شده باشد، پنل در حال تکمیل آماده‌ی فروش می‌شود. */
function stock_refresh_status(int $id): void
{
    $s = one('SELECT * FROM panel_stock WHERE id = ?', [$id]);
    if ($s !== null && (string) $s['status'] === 'draft' && manual_missing_fields($s) === []) {
        q("UPDATE panel_stock SET status = 'available' WHERE id = ? AND status = 'draft'", [$id]);
    }
}

/* ------------------------------------------------------------ وضعیت قابلیت‌های ربات */

function feat_state_label(bool $on, string $onText, string $offText): string
{
    return $on ? '🟢 ' . $onText : '🔴 ' . $offText;
}

/** متن صفحه‌ی قابلیت‌ها همراه با وضعیت فعلی هرکدام. */
function feat_menu_text(): string
{
    return '<b>⚙️ وضعیت قابلیت‌های ربات</b>' . "\n" . RULE . "\n" .
        '🤖 ربات: ' . feat_state_label(feature_on('bot_enabled'), 'فعال', 'غیرفعال؛ کاربران پیام تعمیرات را می‌بینند') . "\n" .
        '📜 قوانین: ' . feat_state_label(feature_on('rules_enabled'), 'فعال؛ پذیرش قوانین برای ادامه لازم است', 'غیرفعال؛ قوانین به کاربر نمایش داده نمی‌شود') . "\n" .
        '📱 احراز شماره تلفن: ' . feat_phone_label() . "\n\n" .
        '💡 متن پیام تعمیرات و قوانین را می‌توانید از بخش «متن‌های ربات» تغییر دهید.';
}

function feat_menu_kb(): string
{
    $bot = feature_on('bot_enabled');
    $rules = feature_on('rules_enabled');
    return kb([
        [btn($bot ? '⏸ غیرفعال کردن ربات' : '▶️ فعال کردن ربات', 'feat_bot', $bot ? 'danger' : 'success')],
        [btn($rules ? '⏸ غیرفعال کردن قوانین' : '▶️ فعال کردن قوانین', 'feat_rules', $rules ? 'danger' : 'success')],
        [btn('📱 احراز شماره تلفن', 'feat_phone', '')],
        admin_back('admin_support'),
    ]);
}

/** برچسب کوتاه وضعیت احراز شماره تلفن. */
function feat_phone_label(): string
{
    return match (phone_mode()) {
        'iran' => '🟢 فقط شماره‌های ایرانی',
        'all' => '🟢 همه‌ی شماره‌ها',
        default => '🔴 غیرفعال',
    };
}

/** صفحه‌ی انتخاب شیوه‌ی احراز شماره تلفن. */
function feat_phone_text(): string
{
    return '<b>📱 احراز شماره تلفن</b>' . "\n" . RULE . "\n" .
        'شیوه‌ی فعلی: <b>' . feat_phone_label() . '</b>' . "\n\n" .
        '🇮🇷 <b>فقط شماره‌های ایرانی:</b> کاربر باید شماره‌ی ایرانی خود را با دکمه‌ی اشتراک‌گذاری ارسال کند.' . "\n" .
        '🌍 <b>همه‌ی شماره‌ها:</b> شماره‌ی معتبر هر کشور پذیرفته می‌شود.' . "\n" .
        '⛔️ <b>غیرفعال:</b> از کاربر شماره تلفن خواسته نمی‌شود.';
}

function feat_phone_kb(): string
{
    $mode = phone_mode();
    $mark = static fn(string $m, string $label): string => ($mode === $m ? '✅ ' : '') . $label;
    return kb([
        [btn($mark('iran', '🇮🇷 فقط شماره‌های ایرانی'), 'feat_pmode_iran', $mode === 'iran' ? 'success' : '')],
        [btn($mark('all', '🌍 همه‌ی شماره‌ها'), 'feat_pmode_all', $mode === 'all' ? 'success' : '')],
        [btn($mark('off', '⛔️ غیرفعال'), 'feat_pmode_off', $mode === 'off' ? 'danger' : '')],
        admin_back('feat_menu'),
    ]);
}


/* ------------------------------------------------------------ پنل مدیریت تحت وب */

/** متن صفحه‌ی فعال‌سازی پنل مدیریت وب. */
function web_panel_text(): string
{
    $url = web_panel_address();
    $text = '<b>🌐 فعال‌سازی پنل مدیریت وب</b>' . "\n" . RULE . "\n" .
        ($url !== ''
            ? '🔗 آدرس ورود: <a href="' . h($url) . '">' . h($url) . '</a>' . "\n"
            : 'آدرس ورود پس از فعال‌سازی در همین صفحه نمایش داده می‌شود.' . "\n");
    if (web_panel_is_active()) {
        // اطلاعات ورود فعلی زیر آدرس می‌آید تا مدیر بدون تغییر رمز هم بتواند وارد شود.
        $text .= '👤 نام کاربری: <code>' . h((string) setting_get('web_panel_user', '')) . '</code>' . "\n";
        $pass = web_panel_current_password();
        $text .= $pass !== ''
            ? '🔑 رمز عبور: <code>' . h($pass) . '</code>' . "\n\n" .
              'با همین اطلاعات می‌توانید وارد شوید؛ اگر خواستید، از دکمه‌ی زیر رمز را تغییر دهید.'
            : "\n" . 'رمز فعلی از نسخه‌ی قبلی قابل نمایش نیست؛ یک بار دکمه‌ی «تغییر رمز» را بزنید تا رمز تازه ساخته و از این پس همین‌جا نمایش داده شود.';
        return $text;
    }
    return $text . "\n" . 'برای ساخت نام کاربری و رمز ورود، دکمه‌ی زیر را بزنید.';
}

/** رمز فعلی پنل وب از نسخه‌ی رمزنگاری‌شده؛ اگر با هش فعلی نخواند، خالی برمی‌گردد. */
function web_panel_current_password(): string
{
    $enc = (string) setting_get('web_panel_pass_enc', '');
    if ($enc === '' || !function_exists('nx_decrypt_value')) {
        return '';
    }
    $pass = nx_decrypt_value($enc, 'web-panel-v1');
    if ($pass === '' || !password_verify($pass, (string) setting_get('web_panel_hash', ''))) {
        return '';
    }
    return $pass;
}

/** ذخیره‌ی نسخه‌ی رمزنگاری‌شده‌ی رمز پنل وب برای نمایش به مدیر در ربات. */
function web_panel_store_password(string $pass): void
{
    if (function_exists('nx_encrypt_value')) {
        setting_set('web_panel_pass_enc', nx_encrypt_value($pass, 'web-panel-v1'));
    }
}

function web_panel_kb(): string
{
    return kb([
        [btn(web_panel_is_active() ? '🔑 تغییر رمز' : '🔑 ساخت رمز ورود', 'web_gen', 'success')],
        admin_back('admin_support'),
    ]);
}

/** پیام تحویل اطلاعات ورود پنل وب. */
function web_credentials_text(string $url, string $user, string $pass): string
{
    return '✅ <b>پنل مدیریت وب فعال شد</b>' . "\n" . RULE . "\n" .
        '🔗 آدرس ورود: <a href="' . h($url) . '">' . h($url) . '</a>' . "\n" .
        '👤 نام کاربری: <code>' . h($user) . '</code>' . "\n" .
        '🔑 رمز عبور: <code>' . h($pass) . '</code>' . "\n\n" .
        '🔐 تغییر این رمز اختیاری است؛ می‌توانید همین رمز را نگه دارید، اما برای امنیت بیشتر بهتر است پس از ورود آن را تغییر دهید.' . "\n" .
        '⚠️ اگر دوباره رمز تازه بسازید، رمز قبلی باطل می‌شود و نشست‌های قبلی نیز از کار می‌افتند.';
}

/**
 * ساخت رمز تازه‌ی ورود؛ هش برای بررسی ورود و نسخه‌ی رمزنگاری‌شده برای نمایش به مدیر ذخیره می‌شود.
 * نام کاربری همان شناسه‌ی عددی مدیر است.
 */
function web_new_credentials(int $adminId): array
{
    $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
    $pass = '';
    for ($k = 0; $k < 12; $k++) {
        $pass .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    // آدرس ورود از دامنه‌ی همین هاست ساخته می‌شود و مدیر نیازی به وارد کردن آن ندارد.
    $url = web_panel_address();
    // همه‌ی اطلاعات ورود یکجا ذخیره می‌شود تا قطع شدن کار در میانه، وضعیت ناسازگار ایجاد نکند.
    $pdo = db();
    $pdo->beginTransaction();
    try {
        setting_set('web_panel_user', (string) $adminId);
        setting_set('web_panel_hash', password_hash($pass, PASSWORD_DEFAULT));
        web_panel_store_password($pass);
        setting_set('web_panel_must_change', '0');
        setting_set('web_panel_fail_count', '0');
        setting_set('web_panel_lock_until', '0');
        // شماره‌ی نسخه‌ی اطلاعات ورود برای باطل کردن نشست‌های قبلی پنل وب.
        setting_set('web_panel_cred_version', bin2hex(random_bytes(8)));
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['url' => $url, 'user' => (string) $adminId, 'password' => $pass];
}


/**
 * اطلاعات ورود نمایندگی سفارش، NX یا PasarGuard، را از رکورد رمزنگاری‌شده برمی‌گرداند.
 * متن ذخیره‌شده‌ی سفارش و پنل رمز عبور ندارد؛ برای نمایش دوباره‌ی رمز باید از همین تابع استفاده شود.
 */
function reseller_credentials_for_order(string $orderId): ?array
{
    $nx = one('SELECT username, password_enc FROM nx_resellers WHERE order_id = ?', [$orderId]);
    if ($nx !== null) {
        $password = nx_decrypt_value((string) $nx['password_enc'], 'nx-reseller-v1');
        return $password === '' ? null
            : ['username' => (string) $nx['username'], 'password' => $password];
    }
    $pg = one('SELECT username, password_enc FROM pg_resellers WHERE order_id = ?', [$orderId]);
    if ($pg !== null) {
        $password = pg_decrypt_value((string) $pg['password_enc']);
        return $password === '' ? null
            : ['username' => (string) $pg['username'], 'password' => $password];
    }
    return null;
}
