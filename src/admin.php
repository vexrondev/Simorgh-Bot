<?php
/**
 * پنل مدیریت کامل: آمار، در انتظار بررسی، کاربران، محصولات، پرداخت، تست رایگان،
 * عضویت اجباری، مدیران، تیکت‌ها، ارسال همگانی، رنگ دکمه‌ها، گزارش‌ها و تنظیمات فروشگاه.
 */
declare(strict_types=1);

const ADMIN_PREFIXES = ['admin_', 'fin_', 'zarin_', 'users_', 'user_', 'pending', 'product_', 'set_', 'force_', 'pg_', 'pgp_', 'nx_', 'nxp_', 'feat_', 'web_', 'sys_', 'upd_', 'ticket_', 'res_',
    'wallet_approve_', 'wallet_reject_', 'order_reply_', 'order_reject_', 'order_rename_', 'order_manual_',
    'test_reply_', 'test_reject_',
    'color_', 'setcolor_', 'bc_', 'report_', 'store_', 'test_toggle', 'layout_', 'label_', 'role_', 'umsg_', 'apanel_', 'order_view_', 'admin_orders', 'dcode_', 'product_view_', 'product_pname_', 'product_pprice_', 'stock_', 'bulk_', 'svc_', 'referral_set', 'alabel_', 'dur_', 'txt_', 'bkp_', 'faqadm_', 'reports_', 'noop'];

const USERS_PER_PAGE = 8;

/** مدیر اصلی (مالک)؛ برخی عملیات حساس فقط برای اوست. */
function admin_is_owner(int $uid): bool
{
    return $uid === (int) cfg('admin_id');
}

/** عملیات فقط‌مالک: مدیریت مدیران، کارت/درگاه پرداخت، ارسال پشتیبان پایگاه داده، به‌روزرسانی ربات. */
function admin_owner_only_data(string $data): bool
{
    return in_array($data, ['admin_admins', 'admin_add', 'fin_card', 'set_card', 'set_owner', 'set_cardok', 'set_ownerok',
            'fin_gateway', 'zarin_toggle', 'zarin_merchant', 'bkp_now', 'upd_status', 'upd_confirm', 'upd_apply'], true)
        || preg_match('/^(admin_remove_|admin_removeok_|role_)/', $data) === 1;
}

/** پارس سخت‌گیرانه‌ی عدد صحیح: فقط رقم (و جداکننده‌ی هزارگان)، بدون پسوند/اعشاری/نمایی. */
function admin_parse_int(string $text, int $min, int $max, bool $allowNegative = false): ?int
{
    $t = str_replace([',', '٬', ' '], '', normalize_digits(trim($text)));
    if (preg_match($allowNegative ? '/^-?\d+$/' : '/^\d+$/', $t) !== 1) {
        return null;
    }
    $digits = ltrim(ltrim($t, '-'), '0');
    if (strlen($digits) > 10) {
        return null;
    }
    $n = (int) $t;
    return ($n >= $min && $n <= $max) ? $n : null;
}

function admin_token(): string
{
    return bin2hex(random_bytes(8));
}

/** مصرف یک‌بارمصرف توکن ذخیره‌شده در state؛ مقایسه‌ی زمان‌ثابت و پاک‌کردن فوری. */
function admin_consume_token(int $uid, string $state, string $given): bool
{
    $stored = state_get($uid, $state);
    state_set($uid, $state, '');
    $ts = (int) state_get($uid, '__ts');
    if ($ts > 0 && time() - $ts > ADMIN_STATE_TTL) {
        return false;
    }
    $storedToken = explode('|', $stored, 2)[0];
    return $storedToken !== '' && $given !== '' && hash_equals($storedToken, $given);
}

const ADMIN_STATE_TTL = 1800;

/** ثبت زمان شروع/ادامه‌ی حالت در انتظار برای انقضا. */
function admin_touch_state(int $uid): void
{
    state_set($uid, '__ts', (string) time());
}

/** پاک‌کردن همه‌ی حالت‌های در انتظار و پیش‌نویس‌ها (شامل رمز پنل دستی). */
function admin_clear_pending(int $uid): void
{
    // فیلترهای فهرست نماینده‌ها مرحله‌ی در انتظار نیستند و با ناوبری پاک نمی‌شوند
    $resFilters = [];
    foreach (['res_fq', 'res_fkind', 'res_fpanel', 'res_fstatus', 'res_fpage'] as $key) {
        $resFilters[$key] = state_get($uid, $key);
    }
    clear_states($uid);
    foreach ($resFilters as $key => $value) {
        if ($value !== '') {
            state_set($uid, $key, $value);
        }
    }
    setting_set('stockdraft:' . $uid, '');
    setting_set('faqdraft:' . $uid, '');
    setting_set('forcedraft:' . $uid, '');
    setting_set('umsgp:' . $uid, '');
}

/** آیا این کال‌بک ادامه‌ی یک مرحله‌ی در حال انجام است (نباید حالت را پاک کند)؟ */
function admin_callback_keeps_state(string $data): bool
{
    return preg_match('/^(dcode_(pct|exp|sc|max)_|dcode_custom|dcode_expc|dcode_maxc|stock_prod_|umsg_(yes|no)_|bulk_yes_|role_|user_balyes_|set_(card|owner)ok|pg_wizard|nx_wizard|nx_wiz_token|res_(pwok|susok|actok|del1|delok)_)/', $data) === 1;
}

/** آیا این کال‌بک یک حالت ورودی جدید شروع می‌کند؟ (برای ثبت زمان انقضا) */
function admin_callback_starts_state(string $data): bool
{
    return preg_match('/^(admin_add|product_add|set_card|set_owner|set_test_limit|force_add|ticket_reply_|bc_(buy|referral|wallet|none)|report_set|referral_set|admin_welcome|label_|store_name|zarin_merchant|order_reply_|order_rename_|order_manual_|test_reply_|user_balplus_|user_balminus_|user_msg_|nxp_(rename|url|token)_|pgp_(rename|url|user|pass)_|pg_set_|fin_auto_custom|fin_auto_max|stock_type_manual|stock_rename_|stock_(rtitle|raddr|rpass)_|apanel_edit_|dcode_(add|custom|expc|maxc)|product_p(name|price)_|product_unametpl_|product_pg(data|days|users)_|product_nx(data|days|users)_|svc_search|users_search|users_bulk|res_search|res_(vol|days|users)_|dur_add|dur_rename_|txt_edit_|faqadm_(add|q|a)_|alabel_)/', $data) === 1;
}

/** بررسی دوباره‌ی سطح دسترسی برای ورودی در حال انجام (بعد از تنزل نقش هم اعمال می‌شود). */
function admin_input_allowed(int $uid, string $input): bool
{
    if (admin_is_owner($uid)) {
        return true;
    }
    $role = admin_role($uid);
    if (in_array($input, ['card', 'owner', 'zarin_merchant', 'add_admin'], true)) {
        return false; // فقط مالک
    }
    if ($role === 'full') {
        return true;
    }
    if (str_starts_with($input, 'res_')) {
        return false; // نماینده‌ها فقط برای مدیر اصلی و مدیر با دسترسی کامل است
    }
    if ($role === 'finance') {
        return str_starts_with($input, 'bal:') || str_starts_with($input, 'balneg:')
            || str_starts_with($input, 'order_rename:')
            || $input === 'order_reply' || $input === 'autoconf' || $input === 'autoconf_max';
    }
    if ($role === 'support') {
        return str_starts_with($input, 'umsg:') || $input === 'test_limit'
            || $input === 'ticket_reply' || $input === 'test_reply';
    }
    return false;
}

/** نام نمایشی کاربر برای صفحه‌های تأیید. */
function admin_user_label(int $target): string
{
    $u = get_user($target);
    if ($u === null) {
        return '<code>' . $target . '</code>';
    }
    $name = trim((string) $u['first_name']);
    $label = ($name !== '' ? '<b>' . h($name) . '</b> ' : '') . '<code>' . $target . '</code>';
    if (!empty($u['username'])) {
        $label .= ' (@' . h((string) $u['username']) . ')';
    }
    return $label;
}

function admin_is_action(string $data): bool
{
    foreach (ADMIN_PREFIXES as $prefix) {
        if (str_starts_with($data, $prefix)) {
            return true;
        }
    }
    return false;
}

/** شیوه‌ی نام کاربری نمایندگی محصول؛ مقدار ناشناخته همان پیش‌فرض تصادفی است. */
function admin_username_mode(array $product): string
{
    $mode = (string) ($product['username_mode'] ?? 'random');
    return in_array($mode, ['random', 'customer', 'choice'], true) ? $mode : 'random';
}

function admin_username_mode_label(string $mode): string
{
    return ['random' => '🎲 نام تصادفی سامانه', 'customer' => '✏️ نام دلخواه مشتری',
        'choice' => '🔀 انتخاب مشتری (تصادفی یا دلخواه)'][$mode] ?? '🎲 نام تصادفی سامانه';
}

/** برچسب فارسی وضعیت سفارش در صفحه‌های مدیریت. */
function admin_order_status_label(string $status): string
{
    $labels = ['completed' => '✅ تکمیل‌شده', 'waiting_receipt' => '🕓 منتظر رسید',
        'waiting_admin' => 'در انتظار بررسی', 'waiting_panel_details' => '🕓 در انتظار ارسال پنل',
        'nx_error' => '⚠️ خطای ساخت نکسورا / NX', 'pg_error' => '⚠️ خطای ساخت پاسارگارد',
        'username_taken' => '⚠️ نام کاربری انتخابی گرفته شده است',
        'nx_creating' => '🕓 در حال ساخت نکسورا / NX', 'pg_creating' => '🕓 در حال ساخت پاسارگارد',
        'rejected' => '❌ ردشده', 'cancelled' => '🚫 لغوشده'];
    return $labels[$status] ?? h($status);
}

/** دکمه‌های سفارش خطادار: تلاش دوباره، تغییر نام، تحویل دستی و بازگشت وجه. */
function admin_error_order_rows(string $orderId): array
{
    return [
        [btn('🔁 تلاش دوباره تحویل', 'order_reply_' . $orderId, 'success'),
         btn('✏️ تغییر نام کاربری', 'order_rename_' . $orderId, '')],
        [btn('🖐 تحویل دستی', 'order_manual_' . $orderId, ''),
         btn('💸 بازگشت وجه', 'order_reject_' . $orderId, 'danger')],
    ];
}

/** نام‌های پیش‌فرض بخش‌های مدیریت. مدیر می‌تواند هرکدام را تغییر دهد. */
const ADMIN_MENU_LABELS = [
    'panels' => '🛠 مدیریت پنل',
    'services' => '🧾 سرویس‌های فروخته‌شده',
    'shop' => '🛍 فروشگاه و سفارش',
    'finance' => '💰 امور مالی',
    'users' => '👥 مدیریت کاربران',
    'support' => '🎧 پشتیبانی و تست',
    'report' => '📢 گزارش ربات',
    'store' => '⚙️ تنظیمات',
];

function admin_label(string $key): string
{
    $custom = trim(setting_get('alabel_' . $key, ''));
    return $custom !== '' ? $custom : ADMIN_MENU_LABELS[$key];
}

function admin_menu_markup(?int $uid = null): string
{
    $rows = [
        [btn('📊 آمار کلی', 'admin_stats', '')],
        [btn('➕ افزودن پنل', 'stock_add', ''), btn(admin_label('panels'), 'admin_panels', '')],
        [btn(admin_label('services'), 'admin_services', ''), btn('🤝 نماینده‌ها', 'res_list', '')],
        [btn(admin_label('shop'), 'admin_shop', ''), btn(admin_label('finance'), 'admin_finance', '')],
        [btn(admin_label('store'), 'admin_store', '')],
        [btn(admin_label('support'), 'admin_support', '')],
        [btn(admin_label('report'), 'admin_report', '')],
        [btn('‹ منوی اصلی', 'back_main', '')],
    ];
    if ($uid !== null && !admin_is_owner($uid)) {
        // فقط بخش‌های مجاز نقش فعلی نمایش داده می‌شوند
        $rows = array_values(array_filter(array_map(static function (array $row) use ($uid): array {
            return array_values(array_filter($row, static fn(array $b): bool =>
                ($b['callback_data'] ?? '') === 'back_main'
                || (admin_allowed($uid, (string) $b['callback_data']) && !admin_owner_only_data((string) $b['callback_data']))));
        }, $rows), static fn(array $row): bool => $row !== []));
    }
    return kb($rows);
}

/** پیام ورود به پنل مدیریت: نسخه‌ی ربات، نام مینی‌اپ و یادآوری‌های ثابت. */
function admin_info_text(): string
{
    return '<b>نسخه‌ی ربات:</b> ' . h(SB_VERSION) . "\n" .
        '<b>نسخه‌ی مینی‌اپ:</b> ' . h(MINIAPP_VERSION) . "\n" .
        '<b>نام مینی‌اپ:</b> ' . h(store_name()) . "\n\n" .
        '<b>🛠 پنل مدیریت ربات</b>' . "\n" .
        '<blockquote>این ربات رایگان است و تیم سیمرغ آن را توسعه داده است.</blockquote>' . "\n" .
        '<blockquote>فروش این ربات یا دریافت وجه بابت استفاده از آن، تخلف است.</blockquote>' . "\n" .
        '<blockquote>اگر کسی بابت این ربات از شما وجهی گرفته است، موضوع را پیگیری و مبلغ را پس بگیرید.</blockquote>' . "\n" .
        '<blockquote>اگر در عملکرد ربات خطایی دیدید، از بخش «گزارش ربات» همین پنل به ما خبر بدهید.</blockquote>';
}

/** صفحه‌ی مدیریت (متنی و بدون تصویر). */
function admin_screen(int $chat, ?int $old, string $text, ?string $markup, bool $forceGlass = false): void
{
    // منوی اصلی مدیریت (که دکمه‌ی admin_stats دارد) همیشه تابع تنظیم چیدمان است و در کیبورد پایین صفحه نشان داده می‌شود.
    // بخش پنل‌ها و فهرست مدیران شیشه‌ای زیر پیام هستند.
    $isMainMenu = $markup !== null && str_contains($markup, '"admin_stats"');
    $glassOnly = $forceGlass || $markup === null || (!$isMainMenu && (str_contains($markup, '"stock_') || str_contains($markup, '"admin_remove_')));
    if (!$glassOnly && menu_style() === 'keyboard') {
        $rows = json_decode($markup, true)['inline_keyboard'] ?? [];
        $map = [];
        $reply = [];
        $hasLink = false;
        $choices = 0;
        foreach ($rows as $row) {
            $line = [];
            foreach ($row as $b) {
                if (isset($b['url']) || isset($b['web_app'])) {
                    $hasLink = true;
                    continue;
                }
                if (!isset($b['callback_data'])) {
                    continue;
                }
                $choices++;
                $label = (string) $b['text'];
                while (isset($map[$label])) {
                    $label .= "\u{200B}";
                }
                $map[$label] = (string) $b['callback_data'];
                $line[] = ['text' => $label];
            }
            if ($line !== []) {
                $reply[] = $line;
            }
        }
        if (!$hasLink && $reply !== [] && $choices <= 12) {
            setting_set('akbmap:' . $chat, json_encode($map, JSON_UNESCAPED_UNICODE));
            setting_set('akbmap_ts:' . $chat, (string) time());
            $keyboard = json_encode(['keyboard' => $reply, 'resize_keyboard' => true, 'is_persistent' => false,
                'input_field_placeholder' => 'یک گزینه را انتخاب کنید'], JSON_UNESCAPED_UNICODE);
            $sent = send_text($chat, $text, $keyboard);
            $prev = (int) setting_get('akblast:' . $chat, '0');
            if ($prev > 0) {
                delete_message($chat, $prev);
            }
            setting_set('akblast:' . $chat, (string) (int) ($sent['result']['message_id'] ?? 0));
            if ($old !== null && $old > 0 && $old !== $prev) {
                delete_message($chat, $old);
            }
            return;
        }
    }
    if (setting_get('akbmap:' . $chat, '') !== '') {
        hide_reply_keyboard($chat);
        setting_set('akbmap:' . $chat, '');
        setting_set('akbmap_ts:' . $chat, '');
    }
    screen_edit($chat, $old, $text, $markup);
}

/** ساخت کد تخفیف از مراحل ویزارد. */
function dcode_finalize(int $uid, int $chat): void
{
    $pct = (int) state_get($uid, 'dcode_pct');
    $name = state_get($uid, 'dcode_nm');
    $hours = (int) state_get($uid, 'dcode_exp');
    $max = (int) state_get($uid, 'dcode_max');
    $scope = state_get($uid, 'dcode_sc');
    if ($scope === '') {
        $scope = 'all_once';
    }
    if ($pct < 1 || $pct > 90 || $name === '' || preg_match('/^[A-Z0-9_-]{3,20}$/', $name) !== 1
        || !in_array($scope, ['first_order', 'all_once', 'all'], true)
        || $hours < 0 || $hours > 8760 || $max < 0 || $max > 100000) {
        send_text($chat, 'اطلاعات کد تخفیف ناقص است. لطفاً از ابتدا دوباره شروع کنید.', kb([[admin_back('admin_discounts')]]));
        clear_states($uid);
        return;
    }
    if (one('SELECT id FROM discount_codes WHERE code = ?', [$name]) !== null) {
        send_text($chat, '⚠️ این نام قبلاً ثبت شده است. لطفاً نام دیگری انتخاب کنید.', kb([[admin_back('admin_discounts')]]));
        clear_states($uid);
        return;
    }
    $expires = $hours > 0 ? date('Y-m-d H:i:s', time() + $hours * 3600) : null;
    $maxUses = $max > 0 ? $max : null;
    q('INSERT INTO discount_codes (code, percent, active, used_count, created_at, expires_at, max_uses, scope)
       VALUES (?, ?, 1, 0, ?, ?, ?, ?)', [$name, $pct, now(), $expires, $maxUses, $scope]);
    $id = (int) db()->lastInsertId();
    clear_states($uid);
    send_text($chat, '✅ <b>کد تخفیف ایجاد شد</b>' . "\n" . RULE . "\n" .
        'کد: <code>' . h($name) . '</code>' . "\n" .
        'میزان تخفیف: <b>' . $pct . '٪</b>' . "\n" .
        'محدوده: ' . h(dcode_scope_label($scope)) . "\n" .
        'انقضا: ' . ($expires ?? 'بدون انقضا') . "\n" .
        'سقف استفاده: ' . ($maxUses === null ? 'نامحدود' : fa((string) $maxUses) . ' بار'),
        kb([[btn('🏷 مشاهده‌ی کد', 'dcode_view_' . $id, '')], [admin_back('admin_discounts')]]));
}

/** برچسب محدوده‌ی کد تخفیف. */
function dcode_scope_label(string $scope): string
{
    return ['first_order' => 'فقط اولین خرید کاربر', 'all_once' => 'همه‌ی خریدها (هر کاربر یک بار)',
        'all' => 'همه‌ی خریدها (بدون محدودیت هر کاربر)'][$scope] ?? 'همه‌ی خریدها (هر کاربر یک بار)';
}

/** مرحله‌ی انتخاب محدوده‌ی کد تخفیف. */
function dcode_scope_prompt(int $chat, ?int $old): void
{
    screen($chat, $old, '<b>➕ افزودن کد تخفیف</b>' . "\n" . RULE . "\n" .
        'مرحله ۴ از ۵: محدوده‌ی استفاده از کد را انتخاب کنید.' . "\n\n" .
        '<b>اولین خرید:</b> فقط برای خرید اول هر کاربر.' . "\n" .
        '<b>همه‌ی خریدها (یک بار):</b> برای هر خرید، اما هر کاربر فقط یک بار.' . "\n" .
        '<b>همه‌ی خریدها:</b> بدون محدودیت تعداد برای هر کاربر.',
        kb([
            [btn('🎯 اولین خرید', 'dcode_sc_first_order', '')],
            [btn('🔁 همه‌ی خریدها (یک بار)', 'dcode_sc_all_once', '')],
            [btn('🛍 همه‌ی خریدها', 'dcode_sc_all', '')],
            [admin_back('admin_discounts')],
        ]));
}

/** برچسب وضعیت کد تخفیف برای نمایش به مدیر. */
function dcode_status_label(array $d): string
{
    return ['active' => 'فعال', 'disabled' => 'غیرفعال', 'expired' => 'منقضی', 'exhausted' => 'ظرفیت تکمیل'][discount_state($d)] ?? '';
}

function dcode_usage_label(array $d): string
{
    return $d['max_uses'] === null ? 'نامحدود' : fa((string) $d['used_count']) . ' از ' . fa((string) $d['max_uses']);
}

/** دکمه‌ی بازگشت پنل مدیریت (بدون رنگ). */
/** برچسب فارسی وضعیت موجودی دستی؛ هر چهار وضعیت draft/reserved/available/sold پوشش داده می‌شود. */
function admin_stock_status_label(array $s): string
{
    return match ((string) ($s['status'] ?? '')) {
        'available' => '🟢 آماده‌ی فروش',
        'reserved' => '🟡 رزروشده',
        'sold' => '🔴 فروخته شد',
        'draft' => function_exists('stock_status_label') ? stock_status_label($s) : '⚪️ در انتظار تکمیل مشخصات',
        default => '⚪️ ' . h((string) ($s['status'] ?? 'نامشخص')),
    };
}

function admin_back(string $callback = 'admin_home'): array
{
    if ($callback === 'admin_home') {
        return [btn('🏠 منوی اصلی پنل', 'admin_home', '')];
    }
    return [btn('⬅️ بازگشت', $callback, ''), btn('🏠 منوی اصلی پنل', 'admin_home', '')];
}

function admin_home_text(): string
{
    return '<b>پنل مدیریت ' . h(store_name()) . '</b>' . "\n━━━━━━━━━━━━━━━━━━━━\n" .
        'یکی از بخش‌های زیر را انتخاب کنید.';
}

/* ------------------------------------------------------------------ پیام‌های ورودی مدیر */

/** مراحل افزودن پنل (آدرس، نام، رمز، پلن) و تغییر نام پنل. */
function admin_stock_input(string $input, int $uid, int $chat, string $text, int $msgId = 0): void
{
    $text = trim($text);
    $cancel = kb([[btn('✖️ انصراف', 'admin_cancel', '')]]);
    if (str_starts_with($input, 'stock_rtitle:')) {
        $id = (int) substr($input, 13);
        $title = nx_clean_name($text);
        if (!nx_name_valid($title) || manual_title_taken($title, $id)) {
            state_set($uid, 'input', 'stock_rtitle:' . $id);
            send_text($chat, '⚠️ این نام معتبر نیست یا قبلاً ثبت شده است. (' . NX_NAME_MIN . ' تا ' . NX_NAME_MAX . ' نویسه، یکتا)', $cancel);
            return;
        }
        $st = q("UPDATE panel_stock SET title = ? WHERE id = ? AND status IN ('draft', 'available')", [$title, $id]);
        send_text($chat, ($st->rowCount() === 1 || one("SELECT id FROM panel_stock WHERE id = ? AND status IN ('draft', 'available')", [$id]) !== null) ? '✅ نام پنل به «' . h($title) . '» تغییر کرد.' : '⚠️ این پنل دیگر قابل ویرایش نیست.',
            kb([admin_back('stock_view_' . $id)]));
        return;
    }
    if (str_starts_with($input, 'stock_raddr:')) {
        $id = (int) substr($input, 12);
        if (mb_strlen($text) > 255 || preg_match('#^https?://[A-Za-z0-9._-]+(:[0-9]{1,5})?(/\S*)?$#', $text) !== 1) {
            state_set($uid, 'input', 'stock_raddr:' . $id);
            send_text($chat, '⚠️ آدرس معتبر نیست. نمونه: https://panel.example.com:2053', $cancel);
            return;
        }
        $st = q("UPDATE panel_stock SET address = ? WHERE id = ? AND status IN ('draft', 'available')", [$text, $id]);
        stock_refresh_status($id);
        send_text($chat, ($st->rowCount() === 1 || one("SELECT id FROM panel_stock WHERE id = ? AND status IN ('draft', 'available')", [$id]) !== null) ? '✅ آدرس پنل به‌روز شد.' : '⚠️ این پنل دیگر قابل ویرایش نیست.',
            kb([admin_back('stock_view_' . $id)]));
        return;
    }
    if (str_starts_with($input, 'stock_rpass:')) {
        $id = (int) substr($input, 12);
        if (mb_strlen($text) < 1 || mb_strlen($text) > 120 || preg_match('/[\r\n]/', $text) === 1) {
            state_set($uid, 'input', 'stock_rpass:' . $id);
            send_text($chat, '⚠️ رمز عبور باید بین ۱ تا ۱۲۰ نویسه باشد.', $cancel);
            return;
        }
        $st = q("UPDATE panel_stock SET password = ? WHERE id = ? AND status IN ('draft', 'available')", [$text, $id]);
        if ($msgId > 0) {
            delete_message($chat, $msgId);
        }
        stock_refresh_status($id);
        send_text($chat, ($st->rowCount() === 1 || one("SELECT id FROM panel_stock WHERE id = ? AND status IN ('draft', 'available')", [$id]) !== null) ? '✅ رمز عبور به‌روز شد.' : '⚠️ این پنل دیگر قابل ویرایش نیست.',
            kb([admin_back('stock_view_' . $id)]));
        return;
    }
    if (str_starts_with($input, 'stock_rename:')) {
        $id = (int) substr($input, 13);
        if (mb_strlen($text) < 2 || mb_strlen($text) > 60 || preg_match('/[\r\n]/', $text) === 1) {
            state_set($uid, 'input', $input);
            send_text($chat, '⚠️ نام کاربری باید بین ۲ تا ۶۰ نویسه باشد.', $cancel);
            return;
        }
        $st = q("UPDATE panel_stock SET name = ? WHERE id = ? AND status IN ('draft', 'available')", [$text, $id]);
        stock_refresh_status($id);
        send_text($chat, ($st->rowCount() === 1 || one("SELECT id FROM panel_stock WHERE id = ? AND status IN ('draft', 'available')", [$id]) !== null) ? '✅ نام کاربری به‌روز شد.' : '⚠️ این پنل دیگر قابل ویرایش نیست.',
            kb([admin_back('stock_view_' . $id)]));
        return;
    }
    $draft = json_decode(setting_get('stockdraft:' . $uid, ''), true);
    if (!is_array($draft)) {
        $draft = ['kind' => 'manual'];
    }
    if ($input === 'stock_title') {
        $title = nx_clean_name($text);
        if (!nx_name_valid($title) || manual_title_taken($title)) {
            state_set($uid, 'input', 'stock_title');
            send_text($chat, '⚠️ نام باید بین ' . NX_NAME_MIN . ' تا ' . NX_NAME_MAX . ' نویسه و یکتا باشد.', $cancel);
            return;
        }
        q("INSERT INTO panel_stock (product_id, kind, name, title, address, password, status, created_at)
           VALUES (0, 'manual', '', ?, '', '', 'draft', ?)", [$title, now()]);
        $id = (int) db()->lastInsertId();
        state_set($uid, 'input', '');
        setting_set('stockdraft:' . $uid, '');
        send_text($chat, '✅ <b>پنل «' . h($title) . '» ثبت شد</b>' . "\n" . RULE . "\n" .
            'برای فعال شدن فروش، از «🛠 مدیریت پنل» آدرس، نام کاربری، رمز و پلن این پنل را تنظیم کنید.',
            kb([
                [btn('🛠 مدیریت این پنل', 'stock_view_' . $id, 'success')],
                [btn('➕ افزودن پنل دیگر', 'stock_add', '')],
                admin_back('admin_panels'),
            ]));
        return;
    }
    if ($input === 'stock_address') {
        if (mb_strlen($text) > 255 || preg_match('#^https?://[A-Za-z0-9._-]+(:[0-9]{1,5})?(/\S*)?$#', $text) !== 1) {
            state_set($uid, 'input', 'stock_address');
            send_text($chat, '⚠️ آدرس معتبر نیست. نمونه: https://panel.example.com:2053', $cancel);
            return;
        }
        $draft['address'] = $text;
        setting_set('stockdraft:' . $uid, json_encode($draft, JSON_UNESCAPED_UNICODE));
        state_set($uid, 'input', 'stock_name');
        send_text($chat, manual_step_text(3, 4, 'نام کاربری پنل') .
            'نام کاربری ورود به پنل را ارسال کنید (۲ تا ۶۰ نویسه).', $cancel);
        return;
    }
    if ($input === 'stock_name') {
        if (mb_strlen($text) < 2 || mb_strlen($text) > 60 || preg_match('/[\r\n]/', $text) === 1) {
            state_set($uid, 'input', 'stock_name');
            send_text($chat, '⚠️ نام کاربری باید بین ۲ تا ۶۰ نویسه باشد.', $cancel);
            return;
        }
        $draft['name'] = $text;
        setting_set('stockdraft:' . $uid, json_encode($draft, JSON_UNESCAPED_UNICODE));
        state_set($uid, 'input', 'stock_pass');
        send_text($chat, manual_step_text(4, 4, 'رمز عبور پنل') .
            'رمز عبور ورود به پنل را ارسال کنید (۱ تا ۱۲۰ نویسه).', $cancel);
        return;
    }
    if ($input === 'stock_pass') {
        if (mb_strlen($text) < 1 || mb_strlen($text) > 120 || preg_match('/[\r\n]/', $text) === 1) {
            state_set($uid, 'input', 'stock_pass');
            send_text($chat, '⚠️ رمز عبور باید بین ۱ تا ۱۲۰ نویسه باشد.', $cancel);
            return;
        }
        $draft['password'] = $text;
        if ($msgId > 0) {
            delete_message($chat, $msgId);
        }
        setting_set('stockdraft:' . $uid, json_encode($draft, JSON_UNESCAPED_UNICODE));
        state_set($uid, 'input', '');
        $products = rows('SELECT * FROM products ORDER BY plan, price LIMIT 40');
        if ($products === []) {
            send_text($chat, 'ابتدا یک پلن در بخش فروشگاه ثبت کنید.', kb([admin_back('admin_panels')]));
            return;
        }
        $rows = [];
        foreach ($products as $p) {
            $rows[] = [btn((string) $p['name'] . ' · ' . (int) $p['plan'] . ' ماهه · ' . money($p['price']) . ' تومان',
                'stock_prod_' . (int) $p['id'], '')];
        }
        $rows[] = admin_back('admin_panels');
        send_text($chat, '<b>📦 انتخاب پلن</b>' . "\n" . RULE . "\n" .
            'این پنل به کدام پلن متصل شود؟', kb($rows));
    }
}

/** صفحه‌ی جزئیات یک دسته‌بندی. */
function admin_dur_detail(int $chat, ?int $old, int $months): void
{
    $p = plan_find($months);
    if ($p === null) {
        admin_screen($chat, $old, '⚠️ این دسته‌بندی پیدا نشد.', kb([admin_back('admin_plans')]));
        return;
    }
    $active = (int) $p['active'] === 1;
    $count = (int) scalar('SELECT COUNT(*) FROM products WHERE plan = ?', [$months]);
    admin_screen($chat, $old, '<b>📅 ' . h(plan_title($months)) . '</b>' . "\n" . RULE . "\n" .
        'مدت: <b>' . fa((string) $months) . ' ماه</b>' . "\n" .
        'وضعیت: <b>' . ($active ? '🟢 فعال' : '⏸ غیرفعال') . '</b>' . "\n" .
        'تعداد پلن‌های این دسته‌بندی: <b>' . fa((string) $count) . '</b>' . "\n\n" .
        ($active ? 'با غیرفعال کردن، این دسته‌بندی از فروشگاه و مینی‌اپ پنهان می‌شود.'
            : 'این دسته‌بندی برای کاربران نمایش داده نمی‌شود.'),
        kb([
            [btn('✏️ تغییر نام', 'dur_rename_' . $months, ''), btn($active ? '⏸ غیرفعال کردن' : '▶️ فعال کردن', 'dur_toggle_' . $months, '')],
            [btn('🗑 حذف دسته‌بندی', 'dur_delete_' . $months, '')],
            admin_back('admin_plans'),
        ]));
}

/** ورودی‌های مدیریت دسته‌بندی‌های فروشگاه: تعداد ماه، سپس نام. */
function admin_duration_input(string $input, int $uid, int $chat, string $text): void
{
    $text = trim($text);
    $cancel = kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_plans')]);
    if ($input === 'dur_new_months') {
        $months = admin_parse_int($text, 1, 36);
        if ($months === null) {
            state_set($uid, 'input', 'dur_new_months');
            send_text($chat, '⚠️ تعداد ماه باید عددی بین ۱ و ۳۶ باشد.', $cancel);
            return;
        }
        if (plan_find($months) !== null) {
            send_text($chat, '⚠️ این دسته‌بندی قبلاً ثبت شده است.', kb([admin_back('admin_plans')]));
            return;
        }
        state_set($uid, 'input', 'dur_new_label:' . $months);
        send_text($chat, '<b>نام دسته‌بندی</b>' . "\n" . RULE . "\n" .
            'نامی برای نمایش این دسته‌بندی ارسال کنید (۲ تا ۳۰ نویسه). برای نام پیش‌فرض، عبارت «پیش‌فرض» را ارسال کنید.', $cancel);
        return;
    }
    if (str_starts_with($input, 'dur_new_label:')) {
        $months = (int) substr($input, 14);
        $label = $text === 'پیش‌فرض' ? '' : $text;
        if ($label !== '' && (mb_strlen($label) < 2 || mb_strlen($label) > 30 || preg_match('/[\r\n]/', $label) === 1)) {
            state_set($uid, 'input', $input);
            send_text($chat, '⚠️ نام باید بین ۲ تا ۳۰ نویسه و در یک سطر باشد.', $cancel);
            return;
        }
        q('INSERT INTO plan_durations (months, label, active, created_at) VALUES (?, ?, 1, ?)', [$months, $label, now()]);
        send_text($chat, '✅ دسته‌بندی ثبت شد: <b>' . h(plan_title($months)) . '</b>', kb([admin_back('admin_plans')]));
        return;
    }
    if (str_starts_with($input, 'dur_name:')) {
        $months = (int) substr($input, 9);
        $label = $text === 'پیش‌فرض' ? '' : $text;
        if ($label !== '' && (mb_strlen($label) < 2 || mb_strlen($label) > 30 || preg_match('/[\r\n]/', $label) === 1)) {
            state_set($uid, 'input', $input);
            send_text($chat, '⚠️ نام باید بین ۲ تا ۳۰ نویسه و در یک سطر باشد.', $cancel);
            return;
        }
        $st = q('UPDATE plan_durations SET label = ? WHERE months = ?', [$label, $months]);
        send_text($chat, $st->rowCount() === 1 || plan_find($months) !== null
            ? '✅ نام دسته‌بندی ذخیره شد: <b>' . h(plan_title($months)) . '</b>'
            : '⚠️ این دسته‌بندی پیدا نشد.', kb([admin_back('dur_def_' . $months)]));
    }
}

/** نمایش متن فعلی یک بخش، همراه با پیش‌نمایش آن. */
function admin_text_detail(int $chat, ?int $old, string $key): void
{
    $part = bot_text_parts()[$key];
    $current = bot_text($key);
    $preview = $current !== '' ? $current : '(متن پیش‌فرض سیستم)';
    admin_screen($chat, $old, '<b>✏️ ' . h($part['title']) . '</b>' . "\n" . RULE . "\n" .
        h($part['hint']) . "\n\n" . '<b>پیش‌نمایش متن فعلی:</b>' . "\n" . $preview,
        kb([
            [btn('✏️ ویرایش متن', 'txt_edit_' . $key, ''), btn('♻️ بازنشانی', 'txt_reset_' . $key, '')],
            admin_back('admin_texts'),
        ]));
}

/** ذخیره‌ی متن جدید بخش‌های قابل ویرایش ربات. */
function admin_text_input(string $key, int $uid, int $chat, string $text): void
{
    $parts = bot_text_parts();
    if (!isset($parts[$key])) {
        send_text($chat, '⚠️ این بخش پیدا نشد.', kb([admin_back('admin_texts')]));
        return;
    }
    $text = trim($text);
    if ($text === 'پیش‌فرض') {
        setting_set($parts[$key]['setting'], '');
        send_text($chat, '✅ متن به حالت پیش‌فرض بازگشت.', kb([admin_back('txt_def_' . $key)]));
        return;
    }
    if (mb_strlen($text) < 2 || mb_strlen($text) > 3000) {
        state_set($uid, 'input', 'txt:' . $key);
        send_text($chat, '⚠️ متن باید بین ۲ تا ۳۰۰۰ نویسه باشد.', kb([[btn('✖️ انصراف', 'admin_cancel', '')]]));
        return;
    }
    if (!bot_text_is_valid($text)) {
        state_set($uid, 'input', 'txt:' . $key);
        send_text($chat, '⚠️ قالب‌بندی متن معتبر نیست. فقط برچسب‌های <b>، <i>، <u>، <code> و <blockquote> مجازند و هر برچسب باید بسته شود.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')]]));
        return;
    }
    setting_set($parts[$key]['setting'], $text);
    send_text($chat, '✅ متن ذخیره شد. نمایش در ربات به‌روز است.', kb([admin_back('txt_def_' . $key)]));
}

/** صفحه‌ی جزئیات یک پرسش متداول. */
function admin_faq_detail(int $chat, ?int $old, int $id): void
{
    $f = one('SELECT * FROM faqs WHERE id = ?', [$id]);
    if ($f === null) {
        admin_screen($chat, $old, '⚠️ این پرسش پیدا نشد.', kb([admin_back('admin_faqs')]));
        return;
    }
    $active = (int) $f['active'] === 1;
    admin_screen($chat, $old, '<b>❓ ' . h((string) $f['question']) . '</b>' . "\n" . RULE . "\n" .
        'وضعیت: <b>' . ($active ? '🟢 نمایش به کاربر' : '⏸ پنهان') . '</b>' . "\n\n" .
        '<b>پاسخ:</b>' . "\n" . h((string) $f['answer']),
        kb([
            [btn('✏️ ویرایش پرسش', 'faqadm_q_' . $id, ''), btn('✏️ ویرایش پاسخ', 'faqadm_a_' . $id, '')],
            [btn($active ? '⏸ پنهان کردن' : '▶️ نمایش دادن', 'faqadm_t_' . $id, ''), btn('🗑 حذف', 'faqadm_del_' . $id, '')],
            admin_back('admin_faqs'),
        ]));
}

/** اعتبارسنجی و ذخیره‌ی ورودی‌های مدیریت پرسش‌های متداول. */
function admin_faq_input(string $input, int $uid, int $chat, string $text): void
{
    $text = trim($text);
    $cancel = kb([[btn('✖️ انصراف', 'admin_cancel', '')]]);
    $qOk = mb_strlen($text) >= 3 && mb_strlen($text) <= 150 && preg_match('/[\r\n]/', $text) !== 1;
    $aOk = mb_strlen($text) >= 2 && mb_strlen($text) <= 3000;
    if ($input === 'faqadm_newq') {
        if (!$qOk) {
            state_set($uid, 'input', $input);
            send_text($chat, '⚠️ پرسش باید بین ۳ تا ۱۵۰ نویسه و در یک سطر باشد.', $cancel);
            return;
        }
        setting_set('faqdraft:' . $uid, $text);
        state_set($uid, 'input', 'faqadm_newa');
        send_text($chat, '<b>پاسخ</b>' . "\n" . RULE . "\nپاسخ را ارسال کنید (۲ تا ۳۰۰۰ نویسه). می‌توانید چند سطر بنویسید.", $cancel);
        return;
    }
    if ($input === 'faqadm_newa') {
        $question = (string) setting_get('faqdraft:' . $uid, '');
        if ($question === '' || !$aOk) {
            state_set($uid, 'input', $input);
            send_text($chat, '⚠️ پاسخ باید بین ۲ تا ۳۰۰۰ نویسه باشد.', $cancel);
            return;
        }
        q('INSERT INTO faqs (question, answer, active) VALUES (?, ?, 1)', [$question, $text]);
        $id = (int) db()->lastInsertId();
        setting_set('faqdraft:' . $uid, '');
        state_set($uid, 'input', '');
        send_text($chat, '✅ پرسش متداول ثبت شد و برای کاربران نمایش داده می‌شود.',
            kb([[btn('❓ مشاهده‌ی پرسش', 'faqadm_def_' . $id, '')], admin_back('admin_faqs')]));
        return;
    }
    if (preg_match('/^faqadm_editq:(\d+)$/', $input, $mm) === 1) {
        if (!$qOk) {
            state_set($uid, 'input', $input);
            send_text($chat, '⚠️ پرسش باید بین ۳ تا ۱۵۰ نویسه و در یک سطر باشد.', $cancel);
            return;
        }
        $st = q('UPDATE faqs SET question = ? WHERE id = ?', [$text, (int) $mm[1]]);
        send_text($chat, $st->rowCount() === 1 || one('SELECT id FROM faqs WHERE id = ?', [(int) $mm[1]]) !== null
            ? '✅ پرسش به‌روز شد.' : '⚠️ این پرسش پیدا نشد.', kb([admin_back('faqadm_def_' . (int) $mm[1])]));
        return;
    }
    if (preg_match('/^faqadm_edita:(\d+)$/', $input, $mm) === 1) {
        if (!$aOk) {
            state_set($uid, 'input', $input);
            send_text($chat, '⚠️ پاسخ باید بین ۲ تا ۳۰۰۰ نویسه باشد.', $cancel);
            return;
        }
        $st = q('UPDATE faqs SET answer = ? WHERE id = ?', [$text, (int) $mm[1]]);
        send_text($chat, $st->rowCount() === 1 || one('SELECT id FROM faqs WHERE id = ?', [(int) $mm[1]]) !== null
            ? '✅ پاسخ به‌روز شد.' : '⚠️ این پرسش پیدا نشد.', kb([admin_back('faqadm_def_' . (int) $mm[1])]));
        return;
    }
}

/** فهرست مدیران: مدیر اصلی بالای فهرست، و کنار هر مدیر یک ❌ برای حذف دسترسی. */
function admin_admins_screen(int $chat, int $old, string $note = ''): void
{
    $roles = ['full' => 'دسترسی کامل', 'finance' => 'مالی', 'support' => 'پشتیبانی'];
    $lines = ['<b>👑 مدیران ربات</b>'];
    if ($note !== '') {
        $lines[] = $note;
    }
    $lines[] = '<b>مدیر اصلی:</b> <code>' . (int) cfg('admin_id') . '</code>';
    $rows = [];
    $count = 0;
    foreach (rows('SELECT user_id, role FROM admins ORDER BY user_id') as $adm) {
        $count++;
        $label = $roles[(string) $adm['role']] ?? (string) $adm['role'];
        $lines[] = '• <code>' . (int) $adm['user_id'] . '</code> — ' . h($label);
        $rows[] = [btn('❌ ' . (int) $adm['user_id'], 'admin_remove_' . (int) $adm['user_id'], '')];
    }
    if ($count === 0) {
        $lines[] = 'هیچ مدیر دیگری ثبت نشده است.';
    }
    $rows[] = [btn('➕ افزودن مدیر', 'admin_add', '')];
    $rows[] = admin_back('admin_store');
    // فهرست مدیران همیشه زیر پیام و به‌صورت شیشه‌ای نمایش داده می‌شود
    screen($chat, $old > 0 ? $old : null, implode("\n", $lines), kb($rows));
}

function admin_message_flow(array $m, int $uid, int $chat, string $text): bool
{
    $msgId = (int) $m['message_id'];

    $input = state_get($uid, 'input');
    $product = state_get($uid, 'product');
    $orderId = state_get($uid, 'order_reply');
    $testId = state_get($uid, 'test_reply');
    $ticketId = state_get($uid, 'ticket_reply');
    $broadcast = state_get($uid, 'broadcast');
    $hasPending = $input !== '' || $product !== '' || $orderId !== '' || $testId !== '' || $ticketId !== '' || $broadcast !== '';

    // انقضای حالت در انتظار: پیام دیرهنگام نباید به‌عنوان پاسخ مرحله‌ی قدیمی مصرف شود
    if ($hasPending) {
        $ts = (int) state_get($uid, '__ts');
        if ($ts > 0 && time() - $ts > ADMIN_STATE_TTL) {
            admin_clear_pending($uid);
            send_text($chat, '⚠️ زمان این مرحله تمام شده است. لطفاً از پنل مدیریت دوباره شروع کنید.', kb([admin_back('admin_home')]));
            return true;
        }
    }

    // برچسب کیبورد فقط وقتی معتبر است که ورودی در انتظاری نباشد و تازه باشد
    if (!$hasPending && $text !== '') {
        $labels = json_decode(setting_get('akbmap:' . $chat, ''), true);
        $mapTs = (int) setting_get('akbmap_ts:' . $chat, '0');
        if (is_array($labels) && isset($labels[$text]) && $mapTs > 0 && time() - $mapTs <= ADMIN_STATE_TTL) {
            admin_clear_pending($uid);
            dispatch_callback((string) $labels[$text], $uid, '', $chat, 0);
            return true;
        }
    }

    if ($input !== '') {
        // رسانه/متن خالی نباید تنظیمات را با مقدار خالی بازنویسی کند (پیام مستقیم استثناست)
        if ($text === '' && !str_starts_with($input, 'umsg:')) {
            send_text($chat, '⚠️ لطفاً مقدار را به‌صورت متن ارسال کنید، یا انصراف دهید.', kb([[btn('✖️ انصراف', 'admin_cancel', '')]]));
            return true;
        }
        if (!admin_input_allowed($uid, $input)) {
            admin_clear_pending($uid);
            send_text($chat, '⚠️ این بخش برای سطح دسترسی شما فعال نیست.', kb([admin_back('admin_home')]));
            return true;
        }
        state_set($uid, 'input', '');
        admin_apply_input($input, $uid, $chat, trim($text), $msgId);
        return true;
    }

    if ($product !== '') {
        if ($text === '') {
            send_text($chat, '⚠️ لطفاً مقدار را به‌صورت متن ارسال کنید، یا انصراف دهید.', kb([[btn('✖️ انصراف', 'admin_cancel', '')]]));
            return true;
        }
        if (!admin_input_allowed($uid, 'product')) {
            admin_clear_pending($uid);
            send_text($chat, '⚠️ این بخش برای سطح دسترسی شما فعال نیست.', kb([admin_back('admin_home')]));
            return true;
        }
        return admin_product_step($product, $uid, $chat, trim($text));
    }

    if ($orderId !== '') {
        state_set($uid, 'order_reply', '');
        if (!admin_input_allowed($uid, 'order_reply')) {
            admin_clear_pending($uid);
            send_text($chat, '⚠️ این بخش برای سطح دسترسی شما فعال نیست.', kb([admin_back('admin_home')]));
            return true;
        }
        $order = one('SELECT status FROM orders WHERE id = ?', [$orderId]);
        if ($order === null || !in_array((string) $order['status'],
            ['waiting_admin', 'waiting_panel_details', 'pg_error', 'nx_error', 'username_taken'], true)) {
            send_text($chat, '⚠️ این سفارش در وضعیت قابل تحویل نیست.', kb([admin_back('admin_pending')]));
            return true;
        }
        if ((string) $order['status'] === 'username_taken') {
            // تحویل دستی مدیر جای نام تازه را می‌گیرد؛ سفارش به صف تحویل برمی‌گردد تا تکمیل شود.
            q("UPDATE orders SET status = 'waiting_panel_details'
               WHERE id = ? AND status = 'username_taken'", [$orderId]);
        }
        $ok = complete_order($orderId, $chat, $msgId, $text !== '' ? $text : '✅ اطلاعات پنل به‌صورت رسانه ارسال شد.');
        send_text($chat, $ok ? '✅ اطلاعات برای کاربر ارسال شد.' : '⚠️ این سفارش دیگر قابل تکمیل نیست.',
            kb([admin_back('admin_pending')]));
        return true;
    }

    if ($testId !== '') {
        state_set($uid, 'test_reply', '');
        if (!admin_input_allowed($uid, 'test_reply')) {
            admin_clear_pending($uid);
            send_text($chat, '⚠️ این بخش برای سطح دسترسی شما فعال نیست.', kb([admin_back('admin_home')]));
            return true;
        }
        $req = one("SELECT * FROM test_requests WHERE id = ? AND status = 'waiting'", [$testId]);
        if ($req === null) {
            send_text($chat, '⚠️ این درخواست دیگر فعال نیست.', kb([admin_back('admin_home')]));
            return true;
        }
        // ادعای اتمیک درخواست؛ دو مدیر هم‌زمان فقط یک پاسخ می‌فرستند
        $claim = q("UPDATE test_requests SET status = 'answered' WHERE id = ? AND status = 'waiting'", [$testId]);
        if ($claim->rowCount() !== 1) {
            send_text($chat, '⚠️ این درخواست قبلاً پاسخ داده شده است.', kb([admin_back('admin_home')]));
            return true;
        }
        $sent = copy_message((int) $req['user_id'], $chat, $msgId);
        if (empty($sent['ok'])) {
            q("UPDATE test_requests SET status = 'waiting' WHERE id = ? AND status = 'answered'", [$testId]);
            send_text($chat, '⚠️ ارسال تست ناموفق بود. لطفاً دوباره تلاش کنید.', kb([admin_back('admin_home')]));
            return true;
        }
        q('UPDATE users SET test_count = test_count + 1 WHERE user_id = ?', [(int) $req['user_id']]);
        send_text($chat, '✅ تست برای کاربر ارسال شد.', kb([admin_back('admin_home')]));
        return true;
    }

    if ($ticketId !== '') {
        state_set($uid, 'ticket_reply', '');
        if (!admin_input_allowed($uid, 'ticket_reply')) {
            admin_clear_pending($uid);
            send_text($chat, '⚠️ این بخش برای سطح دسترسی شما فعال نیست.', kb([admin_back('admin_home')]));
            return true;
        }
        $t = one('SELECT * FROM tickets WHERE id = ?', [(int) $ticketId]);
        if ($t === null || $t['status'] === 'closed') {
            send_text($chat, '⚠️ تیکت بسته است یا پیدا نشد.', kb([admin_back('admin_tickets')]));
            return true;
        }
        $copied = copy_message((int) $t['user_id'], $chat, $msgId);
        if (empty($copied['ok'])) {
            send_text($chat, '⚠️ پاسخ تیکت ارسال نشد؛ وضعیت تیکت تغییری نکرد. لطفاً دوباره تلاش کنید.',
                kb([admin_back('admin_tickets')]));
            return true;
        }
        // rowCount در MySQL فقط ردیف‌های تغییرکرده را می‌شمارد؛ پاسخ دوم در همان ثانیه نباید خطا بدهد.
        q("UPDATE tickets SET status = 'answered', updated_at = ? WHERE id = ? AND status <> 'closed'", [now(), (int) $ticketId]);
        send_text((int) $t['user_id'], '<b>پاسخ پشتیبانی #' . (int) $ticketId . '</b>' . "\nپیام مدیریت برای شما ارسال شد.");
        send_text($chat, '✅ پاسخ تیکت #' . (int) $ticketId . ' ارسال شد.', kb([admin_back('admin_tickets')]));
        return true;
    }

    if ($broadcast !== '') {
        state_set($uid, 'broadcast', '');
        if (!admin_input_allowed($uid, 'broadcast')) {
            admin_clear_pending($uid);
            send_text($chat, '⚠️ این بخش برای سطح دسترسی شما فعال نیست.', kb([admin_back('admin_home')]));
            return true;
        }
        admin_run_broadcast($chat, $msgId, $broadcast);
        return true;
    }
    return false;
}

function admin_run_broadcast(int $chat, int $msgId, string $type): void
{
    $total = (int) scalar('SELECT COUNT(*) FROM users WHERE blocked = 0 AND user_id <> ?', [bot_user_id()]);
    if ($total === 0) {
        send_text($chat, '⚠️ کاربری برای ارسال وجود ندارد.', kb([admin_back('admin_home')]));
        return;
    }
    q("INSERT INTO broadcast_jobs (admin_id, from_chat, msg_id, markup_type, status, last_user, total, ok_count, fail_count, progress_msg, created_at)
       VALUES (?, ?, ?, ?, 'running', 0, ?, 0, 0, 0, ?)", [$chat, $chat, $msgId, $type, $total, now()]);
    $jobId = (int) db()->lastInsertId();
    $job = ['id' => $jobId, 'admin_id' => $chat, 'total' => $total, 'ok_count' => 0, 'fail_count' => 0, 'progress_msg' => 0];
    $sent = send_text($chat, '<b>📤 ارسال همگانی در حال انجام است</b>' . "\n" . RULE . "\n" .
        'پیشرفت: <b>0</b> از <b>' . fa((string) $total) . '</b>' . "\n" .
        'ارسال به‌صورت دسته‌ای و خودکار انجام می‌شود.',
        kb([[btn('✖️ لغو عملیات', 'bc_cancel_' . $jobId, '')]]));
    $pm = (int) ($sent['result']['message_id'] ?? 0);
    q('UPDATE broadcast_jobs SET progress_msg = ? WHERE id = ?', [$pm, $jobId]);
    $job['progress_msg'] = $pm;
    // ارسال فوری در دسته‌های کوچک؛ فهرست‌های خیلی بزرگ در ادامه با زمان‌بندی (در صورت تنظیم) کامل می‌شوند
    @set_time_limit(90);
    $deadline = time() + 45;
    while (time() < $deadline && broadcast_tick(30)) {
    }
    if (broadcast_pending()) {
        broadcast_chain();
    }
}

/** مقادیری که مدیر در مرحله‌ی input وارد می‌کند. */
function admin_apply_input(string $input, int $uid, int $chat, string $text, int $msgId): void
{
    admin_touch_state($uid);
    $back = kb([admin_back('admin_home')]);
    if (str_starts_with($input, 'res_')) {
        admin_res_input($input, $uid, $chat, $text);
        return;
    }
    if ($input === 'card') {
        $card = str_replace([' ', '-'], '', normalize_digits(trim($text)));
        $luhn = 0;
        if (preg_match('/^\d{16}$/', $card) === 1) {
            for ($i = 0; $i < 16; $i++) {
                $d = (int) $card[$i];
                if ($i % 2 === 0) {
                    $d *= 2;
                    if ($d > 9) {
                        $d -= 9;
                    }
                }
                $luhn += $d;
            }
        }
        if (preg_match('/^\d{16}$/', $card) !== 1 || $luhn % 10 !== 0) {
            state_set($uid, 'input', 'card');
            send_text($chat, '⚠️ شماره‌ی کارت معتبر نیست. شماره‌ی ۱۶ رقمی کارت را دوباره ارسال کنید.', kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('fin_card')]));
            return;
        }
        $token = admin_token();
        state_set($uid, 'card_pending', $token . '|' . $card);
        send_text($chat, '<b>💳 تأیید شماره‌ی کارت</b>' . "\n" . RULE . "\n" .
            'شماره‌ی کارت جدید: <code>' . h($card) . '</code>' . "\n" .
            'این شماره به کاربران برای پرداخت نمایش داده می‌شود. آیا تأیید می‌کنید؟',
            kb([[btn('✅ بله، ذخیره شود', 'set_cardok_' . $token, '')], [btn('✖️ انصراف', 'admin_cancel', '')]]));
    } elseif ($input === 'owner') {
        $owner = trim($text);
        if (mb_strlen($owner) < 2 || mb_strlen($owner) > 60 || preg_match('/[\r\n]/', $owner) === 1) {
            state_set($uid, 'input', 'owner');
            send_text($chat, '⚠️ نام صاحب کارت باید بین ۲ تا ۶۰ نویسه و در یک سطر باشد.', kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('fin_card')]));
            return;
        }
        $token = admin_token();
        state_set($uid, 'owner_pending', $token . '|' . $owner);
        send_text($chat, '<b>💳 تأیید نام صاحب کارت</b>' . "\n" . RULE . "\n" .
            'نام جدید: <b>' . h($owner) . '</b>' . "\n" . 'آیا تأیید می‌کنید؟',
            kb([[btn('✅ بله، ذخیره شود', 'set_ownerok_' . $token, '')], [btn('✖️ انصراف', 'admin_cancel', '')]]));
    } elseif ($input === 'test_limit') {
        $limit = admin_parse_int($text, 0, 1000);
        if ($limit === null) {
            state_set($uid, 'input', 'test_limit');
            send_text($chat, '⚠️ سقف تست باید عددی بین ۰ و ۱۰۰۰ باشد.', kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_test')]));
            return;
        }
        setting_set('test_limit', (string) $limit);
        send_text($chat, '✅ سقف تست ذخیره شد.', kb([admin_back('admin_test')]));
    } elseif ($input === 'autoconf') {
        $n = admin_parse_int($text, 1, 1440);
        if ($n === null) {
            state_set($uid, 'input', 'autoconf');
            send_text($chat, '⚠️ عدد معتبر بین ۱ تا ۱۴۴۰ دقیقه وارد کنید.', kb([[btn('✖️ انصراف', 'fin_auto', '')], admin_back('fin_auto')]));
            return;
        }
        setting_set('auto_confirm_min', (string) $n);
        clear_states($uid);
        send_text($chat, fin_auto_text(), fin_auto_markup());
        return;
    } elseif ($input === 'autoconf_max') {
        $n = admin_parse_int($text, 0, 100000000);
        if ($n === null) {
            state_set($uid, 'input', 'autoconf_max');
            send_text($chat, '⚠️ سقف مبلغ را به تومان وارد کنید (۰ یعنی تأیید خودکار هیچ مبلغی را تأیید نکند).', kb([[btn('✖️ انصراف', 'fin_auto', '')], admin_back('fin_auto')]));
            return;
        }
        setting_set('auto_confirm_max', (string) $n);
        clear_states($uid);
        send_text($chat, fin_auto_text(), fin_auto_markup());
        return;
    } elseif (str_starts_with($input, 'wiz_')) {
        wiz_handle_input($uid, $chat, $msgId, $input, $text);
        return;
    } elseif ($input === 'pg_url') {
        $url = pg_normalize_url($text);
        if ($url === '' || mb_strlen($url) > 200) {
            state_set($uid, 'input', 'pg_url');
            send_text($chat, '⚠️ آدرس نامعتبر است. نمونه‌ی درست: <code>https://panel.example.com:8443</code> (فقط دامنه و پورت، بدون مسیر مثل /dashboard).', kb([[btn('✖️ انصراف', 'pg_setup', '')]]));
            return;
        }
        $curUser = pg_secret_get('pg_username');
        $curPass = pg_secret_get('pg_password');
        if ($curUser !== '' && $curPass !== '') {
            // پنل فعال است: آدرس جدید فقط بعد از تست موفق با همان اطلاعات ورود ذخیره می‌شود.
            $t = pg_test_with($url, $curUser, $curPass);
            if (!$t['ok']) {
                state_set($uid, 'input', 'pg_url');
                send_text($chat, '⚠️ اتصال با آدرس جدید برقرار نشد؛ آدرس قبلی حفظ شد. خطا: ' . h((string) $t['error']), kb([[btn('✖️ انصراف', 'pg_setup', '')]]));
                return;
            }
            pg_commit_credentials($url, $curUser, $curPass);
        } else {
            setting_set('pg_url', $url);
            setting_set('pg_status', '');
        }
        clear_states($uid);
        send_text($chat, '✅ آدرس پنل ثبت شد.', kb([[btn('⬅️ بازگشت به پنل پاسارگارد', 'pg_setup', '')]]));
        return;
    } elseif ($input === 'pg_username') {
        delete_message($chat, $msgId);
        if (preg_match('/^[A-Za-z0-9_.@-]{2,64}$/', $text) !== 1) {
            state_set($uid, 'input', 'pg_username');
            send_text($chat, 'نام کاربری مدیر اصلی معتبر نیست.', kb([[btn('✖️ انصراف', 'pg_setup', '')]])); return;
        }
        $curUrl = pg_url();
        $curPass = pg_secret_get('pg_password');
        if ($curUrl !== '' && $curPass !== '') {
            $t = pg_test_with($curUrl, $text, $curPass);
            if (!$t['ok']) {
                state_set($uid, 'input', 'pg_username');
                send_text($chat, '⚠️ ورود با نام کاربری جدید ناموفق بود؛ اطلاعات قبلی حفظ شد. خطا: ' . h((string) $t['error']), kb([[btn('✖️ انصراف', 'pg_setup', '')]])); return;
            }
            pg_commit_credentials($curUrl, $text, $curPass);
            clear_states($uid);
            send_text($chat, '✅ نام کاربری ذخیره و اتصال تأیید شد.', kb([[btn('⬅️ بازگشت', 'pg_setup', '')]])); return;
        }
        pg_secret_set('pg_username', $text); clear_states($uid);
        send_text($chat, '✅ نام کاربری ذخیره شد. رمز عبور را نیز ثبت کنید.', kb([[btn('🔐 ثبت رمز عبور', 'pg_set_password', '')],[btn('⬅️ بازگشت', 'pg_setup', '')]])); return;
    } elseif ($input === 'pg_password') {
        delete_message($chat, $msgId);
        if (strlen($text) < 8 || strlen($text) > 256) { state_set($uid, 'input', 'pg_password'); send_text($chat, 'رمز باید بین ۸ تا ۲۵۶ نویسه باشد.', kb([[btn('✖️ انصراف', 'pg_setup', '')]])); return; }
        $curUrl = pg_url();
        $curUser = pg_secret_get('pg_username');
        if ($curUrl !== '' && $curUser !== '') {
            $t = pg_test_with($curUrl, $curUser, $text);
            if (!$t['ok']) {
                state_set($uid, 'input', 'pg_password');
                send_text($chat, '⚠️ ورود با رمز جدید ناموفق بود؛ رمز قبلی حفظ شد. خطا: ' . h((string) $t['error']), kb([[btn('✖️ انصراف', 'pg_setup', '')]])); return;
            }
            pg_commit_credentials($curUrl, $curUser, $text);
            clear_states($uid);
            send_text($chat, '✅ رمز عبور ذخیره و اتصال تأیید شد.', kb([[btn('⬅️ بازگشت', 'pg_setup', '')]])); return;
        }
        pg_secret_set('pg_password', $text); clear_states($uid);
        send_text($chat, '✅ رمز عبور به‌صورت رمزنگاری‌شده ذخیره شد و پیام ورودی حذف شد.', kb([[btn('🧪 تست اتصال', 'pg_test', 'success')],[btn('⬅️ بازگشت', 'pg_setup', '')]])); return;
    } elseif (preg_match('/^pgp_(data_gb|days|max_users):(\d+)$/', $input, $pm)) {
        $field=$pm[1]; $pid=(int)$pm[2];
        $bounds=['data_gb'=>[1,100000],'days'=>[1,3650],'max_users'=>[1,100000]];
        $n=admin_parse_int($text,$bounds[$field][0],$bounds[$field][1]);
        if($n===null){state_set($uid,'input',$input);send_text($chat,'عدد خارج از محدوده است. دوباره وارد کنید.',kb([[btn('✖️ انصراف','product_view_'.$pid,'')]]));return;}
        $st=q('UPDATE products SET pg_'.$field.'=? WHERE id=?',[$n,$pid]); clear_states($uid);
        send_text($chat,$st->rowCount()===1||product_by_id($pid)!==null?'✅ مشخصات نمایندگی ذخیره شد.':'⚠️ این پلن پیدا نشد.',kb([[admin_back('product_view_'.$pid)]])); return;
    } elseif (preg_match('/^nxp_(name|url):(\d+)$/', $input, $pm)) {
        $pid = (int) $pm[2];
        $panel = nx_panel($pid);
        if ($panel === null) {
            clear_states($uid);
            send_text($chat, '⚠️ این پنل دیگر وجود ندارد.', kb([admin_back('admin_panels')]));
            return;
        }
        if ($pm[1] === 'name') {
            $newName = nx_clean_name($text);
            if (!nx_name_valid($newName) || nx_name_taken($newName, $pid)) {
                state_set($uid, 'input', $input);
                send_text($chat, '⚠️ این نام معتبر نیست یا قبلاً ثبت شده است. (' . NX_NAME_MIN . ' تا ' . NX_NAME_MAX . ' نویسه، یکتا)',
                    kb([[btn('✖️ انصراف', 'nxp_view_' . $pid, '')]]));
                return;
            }
            nx_rename_panel($pid, $newName);
            clear_states($uid);
            send_text($chat, '✅ نام پنل به «' . h($newName) . '» تغییر کرد.',
                kb([[btn('🛠 مدیریت این پنل', 'nxp_view_' . $pid, 'success')], admin_back('admin_panels')]));
            return;
        }
        $newUrl = nx_normalize_url($text);
        if ($newUrl === '' || mb_strlen($newUrl) > 200) {
            state_set($uid, 'input', $input);
            send_text($chat, '⚠️ آدرس معتبر نیست. آدرس باید با <b>https</b> باشد و بدون پارامتر یا #.',
                kb([[btn('✖️ انصراف', 'nxp_view_' . $pid, '')]]));
            return;
        }
        $r = nx_change_panel_url($pid, $newUrl);
        clear_states($uid);
        send_text($chat, ($r['ok']
                ? '✅ آدرس ذخیره شد و اتصال تأیید شد.'
                : '⚠️ آدرس ذخیره نشد؛ آدرس قبلی بدون تغییر باقی ماند. خطا: ' . h((string) ($r['error'] ?? ''))),
            kb([[btn('🛠 مدیریت این پنل', 'nxp_view_' . $pid, 'success')], admin_back('admin_panels')]));
        return;
    } elseif (preg_match('/^nxp_token:(\d+)$/', $input, $pm)) {
        delete_message($chat, $msgId);
        $pid = (int) $pm[1];
        if (nx_panel($pid) === null) {
            clear_states($uid);
            send_text($chat, '⚠️ این پنل دیگر وجود ندارد.', kb([admin_back('admin_panels')]));
            return;
        }
        if (mb_strlen($text) < 16 || mb_strlen($text) > 512 || preg_match('/\s/u', $text) === 1) {
            state_set($uid, 'input', $input);
            send_text($chat, '⚠️ توکن معتبر نیست؛ آن را بدون فاصله ارسال کنید.', kb([[btn('✖️ انصراف', 'nxp_view_' . $pid, '')]]));
            return;
        }
        $r = nx_change_panel_token($pid, $text);
        clear_states($uid);
        if ($r['ok']) {
            audit_log_write($uid, 'nx_panel_token', 'nx_panel:' . $pid);
        }
        send_text($chat, $r['ok'] ? '✅ توکن تازه ذخیره شد و اتصال تأیید شد.' : '⚠️ ' . h((string) $r['error']),
            kb([[btn('🛠 مدیریت این پنل', 'nxp_view_' . $pid, 'success')], admin_back('admin_panels')]));
        return;
    } elseif (preg_match('/^pgpanel_(name|url|user|pass):(\d+)$/', $input, $pm)) {
        $pid = (int) $pm[2];
        $panel = pg_panel_by_id($pid);
        if ($panel === null) {
            clear_states($uid);
            send_text($chat, '⚠️ این پنل دیگر وجود ندارد.', kb([admin_back('admin_panels')]));
            return;
        }
        if ($pm[1] === 'user' || $pm[1] === 'pass') {
            delete_message($chat, $msgId);
        }
        $creds = pg_panel_credentials($panel);
        $newUrl = (string) $panel['url'];
        $newUser = $creds['username'];
        $newPass = $creds['password'];
        if ($pm[1] === 'name') {
            $newName = nx_clean_name($text);
            if (mb_strlen($newName) < 2 || mb_strlen($newName) > 80 || pg_name_taken($newName, $pid)) {
                state_set($uid, 'input', $input);
                send_text($chat, '⚠️ این نام معتبر نیست یا قبلاً ثبت شده است. (۲ تا ۸۰ نویسه، یکتا)',
                    kb([[btn('✖️ انصراف', 'pgp_view_' . $pid, '')]]));
                return;
            }
            pg_rename_panel($pid, $newName);
            audit_log_write($uid, 'pg_panel_rename', 'pg_panel:' . $pid, $newName);
            clear_states($uid);
            send_text($chat, '✅ نام پنل به «' . h($newName) . '» تغییر کرد.',
                kb([[btn('🛠 مدیریت این پنل', 'pgp_view_' . $pid, 'success')], admin_back('admin_panels')]));
            return;
        }
        if ($pm[1] === 'url') {
            $newUrl = pg_normalize_url($text);
            if ($newUrl === '' || mb_strlen($newUrl) > 200) {
                state_set($uid, 'input', $input);
                send_text($chat, '⚠️ آدرس معتبر نیست؛ باید با <b>HTTPS</b> باشد. نمونه: <code>https://panel.example.com:8443</code>',
                    kb([[btn('✖️ انصراف', 'pgp_view_' . $pid, '')]]));
                return;
            }
        } elseif ($pm[1] === 'user') {
            if (mb_strlen($text) < 2 || mb_strlen($text) > 64 || preg_match('/\s/u', $text) === 1) {
                state_set($uid, 'input', $input);
                send_text($chat, '⚠️ نام کاربری معتبر نیست؛ نباید فاصله داشته باشد.', kb([[btn('✖️ انصراف', 'pgp_view_' . $pid, '')]]));
                return;
            }
            $newUser = $text;
        } else {
            if (mb_strlen($text) < 8 || mb_strlen($text) > 256) {
                state_set($uid, 'input', $input);
                send_text($chat, '⚠️ رمز عبور باید بین ۸ تا ۲۵۶ نویسه باشد.', kb([[btn('✖️ انصراف', 'pgp_view_' . $pid, '')]]));
                return;
            }
            $newPass = $text;
        }
        // اطلاعات تازه فقط پس از تست موفق اتصال ذخیره می‌شود.
        $t = pg_test_with($newUrl, $newUser, $newPass);
        if (!$t['ok']) {
            state_set($uid, 'input', $input);
            send_text($chat, '⚠️ اتصال با اطلاعات تازه برقرار نشد؛ اطلاعات قبلی حفظ شد. خطا: ' . h((string) $t['error']),
                kb([[btn('✖️ انصراف', 'pgp_view_' . $pid, '')]]));
            return;
        }
        q('UPDATE pg_panels SET url = ?, username = ?, pass_enc = ?, last_status = ? WHERE id = ?',
            [$newUrl, pg_secret_encrypt($newUser), pg_secret_encrypt($newPass),
                'اتصال موفق — ' . date('Y-m-d H:i'), $pid]);
        audit_log_write($uid, 'pg_panel_credentials', 'pg_panel:' . $pid, $pm[1]);
        clear_states($uid);
        send_text($chat, '✅ اطلاعات پنل ذخیره شد و اتصال تأیید شد.',
            kb([[btn('🛠 مدیریت این پنل', 'pgp_view_' . $pid, 'success')], admin_back('admin_panels')]));
        return;
    } elseif (preg_match('/^nxp_(data_gb|days|max_users):(\d+)$/', $input, $nm)) {
        $field = $nm[1]; $pid = (int) $nm[2];
        $bounds = ['data_gb' => [1, 100000], 'days' => [1, 3650], 'max_users' => [1, 100000]];
        $n = admin_parse_int($text, $bounds[$field][0], $bounds[$field][1]);
        if ($n === null) {
            state_set($uid, 'input', $input);
            send_text($chat, 'عدد خارج از محدوده است. دوباره وارد کنید.', kb([[btn('✖️ انصراف', 'product_view_' . $pid, '')]]));
            return;
        }
        $st = q('UPDATE products SET nx_' . $field . ' = ? WHERE id = ?', [$n, $pid]);
        clear_states($uid);
        send_text($chat, $st->rowCount() === 1 || product_by_id($pid) !== null ? '✅ مشخصات نمایندگی نکسورا / NX ذخیره شد.' : '⚠️ این پلن پیدا نشد.', kb([admin_back('product_view_' . $pid)]));
        return;
    } elseif ($input === 'force_name') {
        $name = trim($text);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 40 || preg_match('/[\r\n]/', $name) === 1) {
            state_set($uid, 'input', 'force_name');
            send_text($chat, '⚠️ نام باید بین ۲ تا ۴۰ نویسه و در یک سطر باشد.', kb([[btn('✖️ انصراف', 'admin_cancel', '')]]));
            return;
        }
        setting_set('forcedraft:' . $uid, $name);
        state_set($uid, 'input', 'force_add');
        send_text($chat, '<b>شناسه‌ی کانال</b>' . "\n" . RULE . "\n"
            . 'نام کاربری کانال عمومی (مثلاً @your_channel) یا شناسه‌ی عددی کانال را ارسال کنید.' . "\n"
            . 'برای کانال خصوصی، شناسه‌ی عددی لازم است؛ شناسه با <code>-100</code> شروع می‌شود (مثلاً <code>-1001234567890</code>) و ربات باید در آن کانال مدیر باشد. لینک دعوت به‌تنهایی قابل بررسی نیست و عضویت با آن سنجیده نمی‌شود.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_force')]));
    } elseif ($input === 'force_add') {
        $channel = trim(normalize_digits($text));
        if (preg_match('#^https?://t\.me/([A-Za-z][A-Za-z0-9_]{4,31})/?$#', $channel, $cm) === 1) {
            $channel = '@' . $cm[1];
        } elseif (preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/', $channel) === 1) {
            $channel = '@' . $channel;
        }
        $isUsername = preg_match('/^@[A-Za-z][A-Za-z0-9_]{4,31}$/', $channel) === 1;
        $isNumeric = preg_match('/^-100\d{5,}$/', $channel) === 1;
        if (!$isUsername && !$isNumeric) {
            state_set($uid, 'input', 'force_add');
            send_text($chat, '⚠️ شناسه‌ی کانال معتبر نیست. نام کاربری کانال عمومی (مثلاً @your_channel) یا شناسه‌ی عددی کانال خصوصی را ارسال کنید؛ شناسه‌ی عددی با <code>-100</code> شروع می‌شود (مثلاً <code>-1001234567890</code>) و ربات باید در کانال مدیر باشد. لینک دعوت پذیرفته نمی‌شود، چون عضویت با آن قابل بررسی نیست.',
                kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_force')]));
            return;
        }
        if (one('SELECT id FROM force_join WHERE channel = ?', [$channel]) !== null) {
            setting_set('forcedraft:' . $uid, '');
            send_text($chat, '⚠️ این کانال قبلاً در فهرست عضویت اجباری ثبت شده است.', kb([admin_back('admin_force')]));
            return;
        }
        // ربات باید بتواند کانال را ببیند و عضویت کاربر را بررسی کند، وگرنه همه قفل می‌شوند
        $chatInfo = tg_raw((string) cfg('bot_token'), 'getChat', ['chat_id' => $channel]);
        if (empty($chatInfo['ok'])) {
            state_set($uid, 'input', 'force_add');
            send_text($chat, '⚠️ ربات به این کانال دسترسی ندارد. ابتدا ربات را در کانال عضو و مدیر کنید، سپس دوباره شناسه را ارسال کنید.',
                kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_force')]));
            return;
        }
        $botId = bot_user_id();
        if ($botId > 0) {
            $member = tg('getChatMember', ['chat_id' => $channel, 'user_id' => $botId]);
            $status = (string) ($member['result']['status'] ?? '');
            if (empty($member['ok']) || !in_array($status, ['creator', 'administrator'], true)) {
                state_set($uid, 'input', 'force_add');
                send_text($chat, '⚠️ ربات در این کانال مدیر نیست؛ بدون دسترسی مدیریت نمی‌تواند عضویت کاربران را بررسی کند. ربات را مدیر کانال کنید و دوباره ارسال کنید.',
                    kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_force')]));
                return;
            }
        }
        $title = trim((string) setting_get('forcedraft:' . $uid, ''));
        $st = q('INSERT IGNORE INTO force_join (channel, title) VALUES (?, ?)', [$channel, $title]);
        setting_set('forcedraft:' . $uid, '');
        send_text($chat, $st->rowCount() === 1 ? '✅ کانال اضافه شد.' : '⚠️ این کانال قبلاً ثبت شده است.', kb([admin_back('admin_force')]));
    } elseif ($input === 'add_admin') {
        $aid = admin_parse_int($text, 1, 9999999999);
        if ($aid === null) {
            state_set($uid, 'input', 'add_admin');
            send_text($chat, '⚠️ شناسه‌ی عددی معتبر نیست. فقط عدد شناسه‌ی تلگرام را ارسال کنید.', kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_admins')]));
            return;
        }
        if ($aid === (int) cfg('admin_id')) {
            send_text($chat, '⚠️ این کاربر مدیر اصلی ربات است.', kb([admin_back('admin_admins')]));
            return;
        }
        $target = get_user($aid);
        if ($target === null) {
            send_text($chat, '⚠️ این کاربر هنوز ربات را راه‌اندازی نکرده است (/start).', kb([admin_back('admin_admins')]));
            return;
        }
        if ((int) $target['blocked'] === 1) {
            send_text($chat, '⚠️ این کاربر مسدود است و نمی‌تواند مدیر شود.', kb([admin_back('admin_admins')]));
            return;
        }
        $token = admin_token();
        state_set($uid, 'role_pending', $token . '|' . $aid);
        send_text($chat, '<b>🔐 سطح دسترسی</b>' . "\n" . RULE . "\n" .
            'مدیر جدید: ' . admin_user_label($aid) . "\n" .
            'سطح دسترسی او را انتخاب کنید.', kb([
            [btn('👑 دسترسی کامل', 'role_' . $aid . '_full_' . $token, '')],
            [btn('💰 مالی و سفارش‌ها', 'role_' . $aid . '_finance_' . $token, '')],
            [btn('🎧 پشتیبانی و کاربران', 'role_' . $aid . '_support_' . $token, '')],
            [admin_back('admin_admins')],
        ]));
    } elseif ($input === 'store_name') {
        if (mb_strlen($text) < 2 || mb_strlen($text) > 40 || strpbrk($text, "\r\n") !== false) {
            send_text($chat, '⚠️ نام باید بین ۲ تا ۴۰ نویسه باشد و در یک سطر نوشته شود.', kb([admin_back('admin_texts')]));
            return;
        }
        setting_set('store_name', $text);
        send_text($chat, 'نام فروشگاه به «' . h($text) . '» تغییر کرد.', kb([admin_back('admin_texts')]));
    } elseif ($input === 'report_chat') {
        $chatId = normalize_digits($text);
        if (!preg_match('/^-100\d{5,}$/', $chatId)) {
            send_text($chat, '⚠️ شناسه‌ی سوپرگروه باید به شکل -1001234567890 باشد.', kb([admin_back('admin_reports')]));
            return;
        }
        $r = set_report_chat($chatId);
        send_text($chat, $r['ok'] ? '✅ گروه گزارش متصل شد: <b>' . h($r['title']) . '</b>' . "\nتاپیک‌ها ساخته شدند."
            : '' . $r['error'], kb([admin_back('admin_reports')]));
    } elseif ($input === 'zarin_merchant') {
        $code = strtolower(trim($text));
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $code)) {
            send_text($chat, '⚠️ کد پذیرنده باید ۳۶ نویسه با خط تیره باشد.', kb([admin_back('fin_gateway')]));
            return;
        }
        setting_set('zarin_merchant', $code);
        install_schema(db());
        send_text($chat, '✅ کد پذیرنده ذخیره شد.', kb([admin_back('fin_gateway')]));
    } elseif (str_starts_with($input, 'panel_edit:')) {
        $pid = (int) substr($input, 11);
        if (mb_strlen($text) < 1 || mb_strlen($text) > 4000) {
            send_text($chat, '⚠️ متن اطلاعات پنل باید بین ۱ تا ۴۰۰۰ نویسه باشد.', kb([admin_back('apanel_view_' . $pid)]));
            return;
        }
        $st = q('UPDATE panels SET details = ? WHERE id = ?', [$text, $pid]);
        send_text($chat, $st->rowCount() === 1 || one('SELECT id FROM panels WHERE id = ?', [$pid]) !== null
            ? '✅ اطلاعات پنل به‌روز شد.' : '⚠️ این سرویس پیدا نشد.', kb([admin_back('apanel_view_' . $pid)]));
    } elseif ($input === 'dcode_percent') {
        $pct = admin_parse_int($text, 1, 90);
        if ($pct === null) {
            state_set($uid, 'input', 'dcode_percent');
            send_text($chat, '⚠️ درصد تخفیف باید عددی بین ۱ و ۹۰ باشد.', kb([[admin_back('admin_discounts')]]));
            return;
        }
        state_set($uid, 'dcode_pct', (string) $pct);
        state_set($uid, 'input', 'dcode_name');
        send_text($chat, '<b>➕ افزودن کد تخفیف</b>' . "\n" . RULE . "\n" .
            'مرحله ۲ از ۵: نام کد را ارسال کنید. فقط حروف انگلیسی، عدد، «_» و «-» (۳ تا ۲۰ نویسه) مجاز است.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')]]));
    } elseif ($input === 'dcode_name') {
        $name = strtoupper(trim($text));
        if (!preg_match('/^[A-Z0-9_-]{3,20}$/', $name)) {
            state_set($uid, 'input', 'dcode_name');
            send_text($chat, '⚠️ نام کد نامعتبر است. فقط حروف انگلیسی، عدد، «_» و «-» (۳ تا ۲۰ نویسه) مجاز است.',
                kb([[btn('✖️ انصراف', 'admin_cancel', '')]]));
            return;
        }
        if (one('SELECT id FROM discount_codes WHERE code = ?', [$name]) !== null) {
            state_set($uid, 'input', 'dcode_name');
            send_text($chat, '⚠️ این نام قبلاً ثبت شده است. نام دیگری ارسال کنید.', kb([[btn('✖️ انصراف', 'admin_cancel', '')]]));
            return;
        }
        state_set($uid, 'dcode_nm', $name);
        send_text($chat, '<b>➕ افزودن کد تخفیف</b>' . "\n" . RULE . "\n" .
            'مرحله ۳ از ۵: مدت اعتبار کد را انتخاب کنید.', kb([
            [btn('۱ ساعت', 'dcode_exp_1', ''), btn('۱ روز', 'dcode_exp_24', '')],
            [btn('۱۰ روز', 'dcode_exp_240', ''), btn('۳۰ روز', 'dcode_exp_720', '')],
            [btn('♾ بدون انقضا', 'dcode_exp_0', ''), btn('✏️ مدت دلخواه', 'dcode_expc', '')],
            [btn('✖️ انصراف', 'admin_cancel', '')],
        ]));
    } elseif ($input === 'dcode_expday') {
        $days = admin_parse_int($text, 1, 365);
        if ($days === null) {
            state_set($uid, 'input', 'dcode_expday');
            send_text($chat, '⚠️ تعداد روز باید عددی بین ۱ و ۳۶۵ باشد.', kb([[btn('✖️ انصراف', 'admin_cancel', '')]]));
            return;
        }
        state_set($uid, 'dcode_exp', (string) ($days * 24));
        dcode_scope_prompt($chat, null);
    } elseif ($input === 'dcode_maxval') {
        $max = admin_parse_int($text, 1, 100000);
        if ($max === null) {
            state_set($uid, 'input', 'dcode_maxval');
            send_text($chat, '⚠️ تعداد باید عددی بین ۱ و ۱۰۰٬۰۰۰ باشد.', kb([[btn('✖️ انصراف', 'admin_cancel', '')]]));
            return;
        }
        state_set($uid, 'dcode_max', (string) $max);
        dcode_finalize($uid, $chat);
    } elseif (str_starts_with($input, 'edit_pname:')) {
        $pid = (int) substr($input, 11);
        if (mb_strlen($text) < 2 || mb_strlen($text) > 120 || preg_match('/[\r\n]/', $text) === 1) {
            send_text($chat, '⚠️ نام پلن باید بین ۲ تا ۱۲۰ نویسه و در یک سطر باشد.', kb([[admin_back('product_view_' . $pid)]]));
            state_set($uid, 'input', $input);
            return;
        }
        $st = q('UPDATE products SET name = ? WHERE id = ?', [$text, $pid]);
        send_text($chat, $st->rowCount() === 1 || product_by_id($pid) !== null ? '✅ نام پلن به‌روز شد.' : '⚠️ این پلن پیدا نشد.', kb([[admin_back('product_view_' . $pid)]]));
    } elseif (str_starts_with($input, 'edit_unametpl:')) {
        $pid = (int) substr($input, 14);
        $product = product_by_id($pid);
        if ($product === null) {
            clear_states($uid);
            send_text($chat, '⚠️ این پلن پیدا نشد.', kb([admin_back('admin_products')]));
            return;
        }
        // «پیش‌فرض» یعنی قالب خالی؛ نام تصادفی با قالب پیش‌فرض فعلی پنل ساخته می‌شود.
        $tpl = in_array($text, ['پیش‌فرض', '-'], true) ? '' : trim($text);
        $tplError = reseller_username_template_validate($tpl);
        if ($tplError !== '') {
            state_set($uid, 'input', $input);
            send_text($chat, '⚠️ ' . h($tplError) . "\nقالب دیگری بفرستید، یا برای قالب پیش‌فرض «پیش‌فرض» را ارسال کنید.",
                kb([[btn('✖️ انصراف', 'product_view_' . $pid, '')]]));
            return;
        }
        q('UPDATE products SET username_template = ? WHERE id = ?', [$tpl, $pid]);
        clear_states($uid);
        send_text($chat, $tpl === ''
            ? '✅ قالب نام تصادفی به پیش‌فرض پنل برگشت.'
            : '✅ قالب نام تصادفی ذخیره شد: <code>' . h($tpl) . '</code>',
            kb([[admin_back('product_view_' . $pid)]]));
    } elseif (str_starts_with($input, 'order_rename:')) {
        $orderId = substr($input, 13);
        $order = one('SELECT * FROM orders WHERE id = ?', [$orderId]);
        if ($order === null || in_array((string) $order['status'], ['completed', 'rejected', 'cancelled'], true)) {
            clear_states($uid);
            send_text($chat, '⚠️ نام کاربری این سفارش دیگر تغییر نمی‌کند.', kb([admin_back('admin_pending')]));
            return;
        }
        $nameError = reseller_username_validate($text);
        if ($nameError !== '') {
            state_set($uid, 'input', $input);
            send_text($chat, '⚠️ ' . h($nameError) . "\nنام کاربری تازه را بفرستید.",
                kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_pending')]));
            return;
        }
        $pdo = db();
        try {
            $pdo->beginTransaction();
            $st = q("UPDATE orders SET chosen_username = ?
                     WHERE id = ? AND status NOT IN ('completed', 'rejected', 'cancelled')",
                [$text, $orderId]);
            if ($st->rowCount() !== 1 && trim((string) ($order['chosen_username'] ?? '')) !== $text) {
                $pdo->rollBack();
                clear_states($uid);
                send_text($chat, '⚠️ نام کاربری این سفارش دیگر تغییر نمی‌کند.', kb([admin_back('admin_pending')]));
                return;
            }
            // رکورد خطادار نماینده هم نام تازه را می‌گیرد تا تلاش بعدی با همان نام ساخته شود؛
            // نماینده‌ی تحویل‌شده دست نمی‌خورد.
            q("UPDATE nx_resellers SET username = ?, panel_admin_id = NULL
               WHERE order_id = ? AND status <> 'delivered'", [$text, $orderId]);
            q("UPDATE pg_resellers SET username = ?, panel_admin_id = NULL
               WHERE order_id = ? AND status <> 'delivered'", [$text, $orderId]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SimorghBot order_rename] ' . $e->getMessage());
            state_set($uid, 'input', $input);
            send_text($chat, '⚠️ این نام کاربری قابل ثبت نیست؛ نام دیگری بفرستید.',
                kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_pending')]));
            return;
        }
        clear_states($uid);
        send_text($chat, '✅ نام کاربری سفارش <code>' . h($orderId) . '</code> به <code>' . h($text) . '</code> تغییر کرد.'
            . "\n" . 'برای ساخت نمایندگی با نام تازه، «تلاش دوباره تحویل» را بزنید.',
            kb(array_merge(admin_error_order_rows($orderId), [admin_back('admin_pending')])));
    } elseif (str_starts_with($input, 'edit_pprice:')) {
        $pid = (int) substr($input, 12);
        $price = admin_parse_int($text, 1, 1000000000);
        if ($price === null) {
            send_text($chat, '⚠️ قیمت معتبر نیست.', kb([[admin_back('product_view_' . $pid)]]));
            state_set($uid, 'input', $input);
            return;
        }
        $st = q('UPDATE products SET price = ? WHERE id = ?', [$price, $pid]);
        send_text($chat, $st->rowCount() === 1 || product_by_id($pid) !== null ? '✅ قیمت پلن به‌روز شد.' : '⚠️ این پلن پیدا نشد.', kb([[admin_back('product_view_' . $pid)]]));
    } elseif ($input === 'stock_address' || $input === 'stock_name' || $input === 'stock_pass' || $input === 'stock_title' || str_starts_with($input, 'stock_rename:') || str_starts_with($input, 'stock_rtitle:') || str_starts_with($input, 'stock_raddr:') || str_starts_with($input, 'stock_rpass:')) {
        admin_stock_input($input, $uid, $chat, $text, $msgId);
    } elseif ($input === 'user_search') {
        $q = ltrim(trim(normalize_digits($text)), '@');
        $found = ctype_digit($q) && strlen($q) <= 10
            ? one('SELECT user_id, first_name FROM users WHERE user_id = ?', [(int) $q])
            : one('SELECT user_id, first_name FROM users WHERE username = ?', [$q]);
        if ($found === null) {
            state_set($uid, 'input', 'user_search');
            send_text($chat, '⚠️ کاربری با این مشخصات پیدا نشد. دوباره ارسال کنید یا انصراف دهید.', kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back_users($uid)]));
            return;
        }
        send_text($chat, '✅ <b>کاربر پیدا شد</b>' . "
" . RULE . "
" .
            h((string) $found['first_name']) . ' · <code>' . (int) $found['user_id'] . '</code>',
            kb([[btn('👤 مشاهده‌ی پروفایل', 'user_' . (int) $found['user_id'], '')], admin_back_users($uid)]));
    } elseif ($input === 'bulk_amount') {
        $amount = admin_parse_int($text, -1000000000, 1000000000, true);
        if ($amount === null || $amount === 0) {
            state_set($uid, 'input', 'bulk_amount');
            send_text($chat, '⚠️ مبلغ معتبر نیست. عددی غیرصفر و کمتر از ۱٬۰۰۰٬۰۰۰٬۰۰۰ ارسال کنید.', kb([[btn('✖️ انصراف', 'admin_cancel', '')]]));
            return;
        }
        $count = (int) scalar('SELECT COUNT(*) FROM users WHERE blocked = 0');
        $token = admin_token();
        state_set($uid, 'bulk_pending', $token . '|' . $amount);
        send_text($chat, '<b>⚠️ تأیید تغییر گروهی</b>' . "
" . RULE . "
" .
            'مبلغ: <b>' . money($amount) . '</b>' . "
" .
            'تعداد کاربران: <b>' . fa((string) $count) . '</b>' . "

" .
            'کاربران مسدود تغییر نمی‌کنند. آیا تأیید می‌کنید؟',
            kb([[btn('✅ بله، تأیید می‌کنم', 'bulk_yes_' . $token, '')], admin_back_users($uid)]));
    } elseif ($input === 'svc_search') {
        $id = admin_parse_int($text, 1, 9999999999);
        if ($id === null) {
            state_set($uid, 'input', 'svc_search');
            send_text($chat, '⚠️ شناسه‌ی عددی معتبر نیست.', kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_services')]));
            return;
        }
        $totalSvc = (int) scalar('SELECT COUNT(*) FROM panels WHERE user_id = ?', [$id]);
        $list = rows('SELECT id, title, status FROM panels WHERE user_id = ? ORDER BY id DESC LIMIT 20', [$id]);
        $rows = [];
        foreach ($list as $p) {
            $rows[] = [btn(mb_substr((string) $p['title'], 0, 30), 'apanel_view_' . (int) $p['id'], '')];
        }
        if ($list === []) {
            $rows[] = [btn('این کاربر سرویسی ندارد', 'admin_services', '')];
        }
        $rows[] = admin_back('admin_services');
        send_text($chat, '<b>سرویس‌های کاربر</b>' . "
" . RULE . "
" .
            'شناسه‌ی کاربر: <code>' . $id . '</code>' . "
" .
            'تعداد سرویس: <b>' . fa((string) $totalSvc) . '</b>' .
            ($totalSvc > count($list) ? "\n" . 'فقط ۲۰ سرویس جدیدتر نمایش داده شده است.' : ''), kb($rows));
    } elseif (str_starts_with($input, 'alabel:')) {
        $key = substr($input, 7);
        if (!isset(ADMIN_MENU_LABELS[$key])) {
            send_text($chat, '⚠️ بخش نامعتبر است.', kb([admin_back('admin_texts')]));
            return;
        }
        if ($text === 'پیش‌فرض') {
            setting_set('alabel_' . $key, '');
            send_text($chat, '✅ نام بخش به حالت پیش‌فرض بازگشت.', kb([admin_back('admin_texts')]));
            return;
        }
        if (mb_strlen($text) < 2 || mb_strlen($text) > 32 || preg_match('/[
]/', $text) === 1) {
            state_set($uid, 'input', $input);
            send_text($chat, '⚠️ نام باید بین ۲ تا ۳۲ نویسه و در یک سطر باشد.', kb([[btn('✖️ انصراف', 'admin_cancel', '')]]));
            return;
        }
        setting_set('alabel_' . $key, $text);
        send_text($chat, '✅ نام بخش ذخیره شد.', kb([admin_back('admin_texts')]));
    } elseif (str_starts_with($input, 'dur_') || $input === 'dur_new_months') {
        admin_duration_input($input, $uid, $chat, $text);
    } elseif (str_starts_with($input, 'txt:')) {
        admin_text_input(substr($input, 4), $uid, $chat, $text);
    } elseif (str_starts_with($input, 'faqadm_')) {
        admin_faq_input($input, $uid, $chat, $text);
    } elseif ($input === 'referral_reward') {
        $amount = admin_parse_int($text, 0, 100000000);
        if ($amount === null) {
            send_text($chat, '⚠️ مبلغ معتبر نیست.', kb([admin_back('admin_texts')]));
            return;
        }
        setting_set('referral_reward', (string) $amount);
        send_text($chat, 'مبلغ هر دعوت ' . money($amount) . ' تومان ذخیره شد.', kb([admin_back('admin_texts')]));
    } elseif ($input === 'welcome') {
        if ($text === 'پیش‌فرض') {
            q("DELETE FROM settings WHERE k = 'welcome_text'");
        } elseif (mb_strlen($text) < 2 || mb_strlen($text) > 600) {
            send_text($chat, '⚠️ متن باید بین ۲ تا ۶۰۰ نویسه باشد.', kb([admin_back('admin_texts')]));
            return;
        } elseif (!bot_text_is_valid($text)) {
            state_set($uid, 'input', 'welcome');
            send_text($chat, '⚠️ قالب‌بندی متن معتبر نیست. فقط برچسب‌های <b>، <i>، <u>، <code> و <blockquote> مجازند و هر برچسب باید بسته شود.', kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_texts')]));
            return;
        } else {
            setting_set('welcome_text', $text);
        }
        send_text($chat, '✅ متن خوش‌آمد ذخیره شد.', kb([admin_back('admin_texts')]));
    } elseif (str_starts_with($input, 'label:')) {
        $key = substr($input, 6);
        if (!isset(MENU_LABELS[$key])) {
            send_text($chat, '⚠️ دکمه‌ی نامعتبر است.', kb([admin_back('admin_texts')]));
            return;
        }
        if ($text === 'پیش‌فرض') {
            q('DELETE FROM settings WHERE k = ?', ['label_' . $key]);
        } elseif (mb_strlen($text) < 2 || mb_strlen($text) > 32 || strpbrk($text, "\r\n") !== false) {
            send_text($chat, '⚠️ متن دکمه باید بین ۲ تا ۳۲ نویسه باشد.', kb([admin_back('admin_texts')]));
            return;
        } else {
            setting_set('label_' . $key, $text);
        }
        send_text($chat, '✅ متن دکمه ذخیره شد.', kb([admin_back('admin_texts')]));
    } elseif (str_starts_with($input, 'balneg:') || str_starts_with($input, 'bal:')) {
        $negative = str_starts_with($input, 'balneg:');
        $target = (int) substr($input, $negative ? 7 : 4);
        $parsed = admin_parse_int($text, $negative ? 1 : -100000000, 100000000, !$negative);
        $delta = $parsed === null ? 0 : ($negative ? -$parsed : $parsed);
        $targetUser = get_user($target);
        if ($parsed === null || $delta === 0 || $targetUser === null) {
            state_set($uid, 'input', $input);
            send_text($chat, $targetUser === null ? '⚠️ کاربر پیدا نشد.'
                : '⚠️ مبلغ معتبر نیست. عددی غیرصفر و حداکثر ۱۰۰٬۰۰۰٬۰۰۰ تومان ارسال کنید.',
                kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('user_bal_' . $target)]));
            return;
        }
        $token = admin_token();
        state_set($uid, 'bal_pending', $token . '|' . $target . '|' . $delta);
        send_text($chat, '<b>💳 تأیید تغییر موجودی</b>' . "\n" . RULE . "\n" .
            'کاربر: ' . admin_user_label($target) . "\n" .
            'موجودی فعلی: <b>' . money((int) $targetUser['balance']) . ' تومان</b>' . "\n" .
            ($delta > 0 ? 'افزایش: <b>' . money($delta) . ' تومان</b>' : 'کاهش: <b>' . money(-$delta) . ' تومان</b>') . "\n" .
            'آیا تأیید می‌کنید؟',
            kb([[btn('✅ بله، اعمال شود', 'user_balyes_' . $token, '')],
                [btn('✖️ انصراف', 'admin_cancel', '')], admin_back('user_' . $target)]));
    } elseif (str_starts_with($input, 'umsg:')) {
        $target = (int) substr($input, 5);
        if (get_user($target) === null) {
            send_text($chat, '⚠️ کاربر پیدا نشد.', kb([admin_back_users($uid)]));
            return;
        }
        $token = admin_token();
        setting_set('umsgp:' . $uid, $target . '|' . $msgId . '|' . $token);
        send_text($chat, '<b>💬 اجازه‌ی پاسخ</b>' . "\n" . RULE . "\n" .
            'گیرنده: ' . admin_user_label($target) . "\n" .
            'آیا کاربر می‌تواند به این پیام پاسخ دهد؟', kb([
            [btn('✅ بله، پاسخ مجاز است', 'umsg_yes_' . $token, '')],
            [btn('✖️ خیر، فقط مشاهده', 'umsg_no_' . $token, '')],
            [admin_back('user_' . $target)],
        ]));
    } else {
        send_text($chat, '⚠️ ورودی نامعتبر است.', $back);
    }
}

/** مراحل افزودن محصول: plan -> name:N -> price:N:NAME */
function admin_product_step(string $state, int $uid, int $chat, string $text): bool
{
    admin_touch_state($uid);
    $cancel = kb([[btn('✖️ انصراف', 'admin_cancel', '')]]);
    if ($state === 'plan') {
        $plan = admin_parse_int($text, 1, 36);
        if ($plan === null || !plan_is_active($plan)) {
            send_text($chat, '⚠️ این دسته‌بندی وجود ندارد یا فعال نیست. یکی از دسته‌بندی‌های فعال را ارسال کنید: ' . plan_list_text(), $cancel);
            return true;
        }
        state_set($uid, 'product', 'name:' . $plan);
        send_text($chat, 'نام پلن را ارسال کنید. نمونه: ۳۰ روزه، ۲۰ گیگابایت', $cancel);
        return true;
    }
    if (str_starts_with($state, 'name:')) {
        $name = trim($text);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || preg_match('/[\r\n]/', $name) === 1) {
            send_text($chat, '⚠️ نام پلن باید بین ۲ تا ۱۲۰ نویسه و در یک سطر باشد.', $cancel);
            return true;
        }
        state_set($uid, 'product', 'price:' . substr($state, 5) . ':' . $name);
        send_text($chat, 'قیمت را به تومان ارسال کنید.', $cancel);
        return true;
    }
    if (str_starts_with($state, 'price:')) {
        [, $plan, $name] = explode(':', $state, 3);
        $price = admin_parse_int($text, 1, 1000000000);
        if ($price === null) {
            send_text($chat, '⚠️ قیمت معتبر نیست. عددی بین ۱ و ۱٬۰۰۰٬۰۰۰٬۰۰۰ ارسال کنید.', $cancel);
            return true;
        }
        if (!plan_is_active((int) $plan)) {
            state_set($uid, 'product', '');
            send_text($chat, '⚠️ این دسته‌بندی دیگر فعال نیست. پلن ثبت نشد.', kb([admin_back('admin_products')]));
            return true;
        }
        q('INSERT INTO products (plan, name, price, panel_limit, created_at) VALUES (?, ?, ?, 1, ?)',
            [(int) $plan, $name, $price, now()]);
        state_set($uid, 'product', '');
        send_text($chat, 'محصول «' . h($name) . '» اضافه شد.', kb([admin_back('admin_products')]));
        return true;
    }
    return false;
}

/* ------------------------------------------------------------------ دکمه‌های مدیریت */

/** دکمه‌ی بازگشت از بخش کاربران: اگر مدیر از لینک گزارش‌ها آمده باشد، به پنل اصلی برمی‌گردد. */
function admin_back_users(int $uid): array
{
    return admin_back((string) setting_get('from_link:' . $uid, '') === '1' ? 'admin_home' : 'admin_users');
}

/* ------------------------------------------------------------------ نماینده‌ها */

/** فیلترهای فهرست نماینده‌ها از state مدیر؛ برگشت از جزئیات آن‌ها را حفظ می‌کند. */
function admin_res_filters(int $uid): array
{
    $kind = state_get($uid, 'res_fkind');
    $status = state_get($uid, 'res_fstatus');
    return [
        'q' => mb_substr(trim(state_get($uid, 'res_fq')), 0, 80),
        'kind' => in_array($kind, ['pg', 'nx'], true) ? $kind : '',
        'panel_id' => max(0, (int) state_get($uid, 'res_fpanel')),
        'status' => in_array($status, ['active', 'expired', 'suspended', 'error'], true) ? $status : '',
        'page' => max(0, (int) state_get($uid, 'res_fpage')),
    ];
}

function admin_res_set_filters(int $uid, array $f): void
{
    state_set($uid, 'res_fq', (string) ($f['q'] ?? ''));
    state_set($uid, 'res_fkind', (string) ($f['kind'] ?? ''));
    state_set($uid, 'res_fpanel', (int) ($f['panel_id'] ?? 0) > 0 ? (string) (int) $f['panel_id'] : '');
    state_set($uid, 'res_fstatus', (string) ($f['status'] ?? ''));
    state_set($uid, 'res_fpage', (string) max(0, (int) ($f['page'] ?? 0)));
}

function admin_res_kind_label(string $kind): string
{
    if (function_exists('reseller_kind_label')) {
        $label = trim((string) reseller_kind_label($kind));
        if ($label !== '') {
            return $label;
        }
    }
    return $kind === 'nx' ? 'نکسورا / NX' : 'پاسارگارد';
}

function admin_res_status_filter_label(string $status): string
{
    return ['active' => 'فعال', 'expired' => 'منقضی', 'suspended' => 'تعلیق‌شده',
        'error' => 'خطادار'][$status] ?? 'همه';
}

/** حجم بایتی را خوانا و با واحد گیگابایت (یا مگابایت برای مقادیر کوچک) نشان می‌دهد. */
function admin_res_bytes($bytes): string
{
    $bytes = is_numeric($bytes) ? (int) $bytes : 0;
    if ($bytes <= 0) {
        return '0 گیگابایت';
    }
    if ($bytes >= 1073741824) {
        $gb = rtrim(rtrim(number_format($bytes / 1073741824, 2, '.', ''), '0'), '.');
        return $gb . ' گیگابایت';
    }
    return number_format($bytes / 1048576, 0, '.', ',') . ' مگابایت';
}

function admin_res_date($value): string
{
    $value = trim((string) ($value ?? ''));
    return ($value === '' || str_starts_with($value, '0000-')) ? '—' : h($value);
}

/** نام پنل انتخاب‌شده در فیلتر؛ شناسه‌ی پنل فقط همراه نوع آن معنا دارد. */
function admin_res_panel_name(string $kind, int $panelId): string
{
    if ($panelId <= 0) {
        return 'همه‌ی پنل‌ها';
    }
    $table = $kind === 'nx' ? 'nx_panels' : 'pg_panels';
    $panel = one('SELECT name FROM ' . $table . ' WHERE id = ?', [$panelId]);
    return $panel === null ? 'پنل حذف‌شده (#' . $panelId . ')'
        : (string) $panel['name'] . ' (' . admin_res_kind_label($kind) . ')';
}

function admin_res_unavailable(int $chat, ?int $old): void
{
    screen($chat, $old !== null && $old > 0 ? $old : null,
        '⚠️ بخش نماینده‌ها هنوز فعال نشده است. لطفاً بعداً دوباره تلاش کنید.',
        kb([admin_back('admin_home')]));
}

/** فهرست نماینده‌ها با فیلترهای ذخیره‌شده و صفحه‌بندی. */
function admin_res_list_screen(int $chat, ?int $old, int $uid, ?int $page = null, string $note = ''): void
{
    if (!function_exists('reseller_list')) {
        admin_res_unavailable($chat, $old);
        return;
    }
    $f = admin_res_filters($uid);
    $page = $page ?? $f['page'];
    $result = reseller_list(
        ['q' => $f['q'], 'kind' => $f['kind'], 'panel_id' => $f['panel_id'], 'status' => $f['status']],
        max(0, $page), 8);
    $rows = is_array($result['rows'] ?? null) ? $result['rows'] : [];
    $total = max(0, (int) ($result['total'] ?? 0));
    $pages = max(1, (int) ($result['pages'] ?? 1));
    $page = min(max(0, (int) ($result['page'] ?? $page)), $pages - 1);
    $f['page'] = $page;
    admin_res_set_filters($uid, $f);

    $hasFilter = $f['q'] !== '' || $f['kind'] !== '' || $f['panel_id'] > 0 || $f['status'] !== '';
    $lines = [];
    if ($note !== '') {
        $lines[] = $note;
        $lines[] = '';
    }
    $lines[] = '<b>🤝 نماینده‌ها</b>';
    $lines[] = RULE;
    $lines[] = 'تعداد: <b>' . fa((string) $total) . '</b> · صفحه ' . fa((string) ($page + 1))
        . ' از ' . fa((string) $pages);
    $lines[] = 'نوع: <b>' . h($f['kind'] === '' ? 'همه' : admin_res_kind_label($f['kind'])) . '</b>'
        . ' · وضعیت: <b>' . h(admin_res_status_filter_label($f['status'])) . '</b>';
    $lines[] = 'پنل: <b>' . h(admin_res_panel_name($f['kind'], $f['panel_id'])) . '</b>';
    if ($f['q'] !== '') {
        $lines[] = 'جست‌وجو: <code>' . h($f['q']) . '</code>';
    }
    if ($rows === []) {
        $lines[] = '';
        $lines[] = $hasFilter ? 'نماینده‌ای با این فیلترها پیدا نشد.' : 'هنوز نماینده‌ای ثبت نشده است.';
    }

    $buttons = [];
    foreach ($rows as $r) {
        $kind = (string) ($r['kind'] ?? '');
        if (!in_array($kind, ['pg', 'nx'], true)) {
            continue;
        }
        $status = function_exists('reseller_status_label') ? trim((string) reseller_status_label($r)) : '';
        $label = '👤 ' . mb_substr((string) ($r['username'] ?? '—'), 0, 24)
            . ' · ' . admin_res_kind_label($kind)
            . ($status !== '' ? ' · ' . $status : '');
        $buttons[] = [btn(mb_substr($label, 0, 60), 'res_view_' . $kind . '_' . (int) ($r['id'] ?? 0), '')];
    }
    $nav = page_row('res_list_', $page, $pages);
    if ($nav !== []) {
        $buttons[] = $nav;
    }
    $buttons[] = [btn('🔍 جست‌وجو', 'res_search', ''), btn('🧩 نوع: ' . ($f['kind'] === '' ? 'همه' : admin_res_kind_label($f['kind'])), 'res_kind', '')];
    $buttons[] = [btn('📌 وضعیت: ' . admin_res_status_filter_label($f['status']), 'res_status', ''),
        btn('🛠 پنل: ' . mb_substr(admin_res_panel_name($f['kind'], $f['panel_id']), 0, 24), 'res_panel', '')];
    if ($hasFilter) {
        $buttons[] = [btn('🧹 پاک‌کردن فیلترها', 'res_clear', '')];
    }
    $buttons[] = admin_back('admin_home');
    screen($chat, $old !== null && $old > 0 ? $old : null, implode("\n", $lines), kb($buttons, false));
}

/** جزئیات یک نماینده و دکمه‌های عملیات روی آن. */
function admin_res_detail_screen(int $chat, ?int $old, int $uid, string $kind, int $id, string $note = ''): void
{
    if (!function_exists('reseller_get')) {
        admin_res_unavailable($chat, $old);
        return;
    }
    $r = reseller_get($kind, $id);
    if (!is_array($r) || $r === []) {
        admin_res_list_screen($chat, $old, $uid, null, '⚠️ این نماینده پیدا نشد یا حذف شده است.');
        return;
    }
    $limit = is_numeric($r['data_limit'] ?? null) ? (int) $r['data_limit'] : 0;
    $used = is_numeric($r['used_traffic'] ?? null) ? (int) $r['used_traffic'] : 0;
    $remaining = $limit > 0 ? max(0, $limit - $used) : 0;
    $percent = $limit > 0 ? ' (' . number_format($used * 100 / $limit, 1, '.', '') . '٪ مصرف)' : '';
    $maxUsers = (int) ($r['max_users'] ?? 0);
    $days = (int) ($r['days'] ?? 0);
    $suspended = !empty($r['suspended']);
    $status = function_exists('reseller_status_label') ? trim((string) reseller_status_label($r)) : '';
    $customer = trim((string) ($r['customer_name'] ?? ''));
    $panelUrl = trim((string) ($r['panel_url'] ?? ''));
    $lastError = trim((string) ($r['last_error'] ?? ''));

    $expiryNote = '';
    $expiresAt = trim((string) ($r['expires_at'] ?? ''));
    if ($expiresAt !== '' && !str_starts_with($expiresAt, '0000-')) {
        $left = (int) floor((strtotime($expiresAt) - time()) / 86400);
        $expiryNote = $left >= 0 ? ' (' . fa((string) $left) . ' روز مانده)' : ' (منقضی شده است)';
    }

    $lines = [];
    if ($note !== '') {
        $lines[] = $note;
        $lines[] = '';
    }
    $lines[] = '<b>🤝 نماینده‌ی ' . h(admin_res_kind_label($kind)) . '</b>';
    $lines[] = RULE;
    $lines[] = 'وضعیت: <b>' . h($status !== '' ? $status : (string) ($r['status'] ?? 'نامشخص')) . '</b>';
    $lines[] = 'مشتری: <b>' . h($customer !== '' ? $customer : '—') . '</b>'
        . ' (<code>' . (int) ($r['user_id'] ?? 0) . '</code>)';
    $lines[] = 'سفارش: <code>' . h((string) ($r['order_id'] ?? '—')) . '</code>';
    $lines[] = 'محصول: ' . h((string) (($r['product_name'] ?? '') !== '' ? $r['product_name'] : '—'));
    $lines[] = 'پنل: <b>' . h((string) (($r['panel_name'] ?? '') !== '' ? $r['panel_name'] : '—')) . '</b>'
        . ' (' . h(admin_res_kind_label($kind)) . ')';
    if ($panelUrl !== '') {
        $lines[] = 'آدرس پنل: <code>' . h($panelUrl) . '</code>';
    }
    $lines[] = 'نام کاربری: <code>' . h((string) ($r['username'] ?? '—')) . '</code>';
    $lines[] = '';
    $lines[] = 'سهمیه: <b>' . ($limit > 0 ? admin_res_bytes($limit) : '—') . '</b>';
    $lines[] = 'مصرف: <b>' . admin_res_bytes($used) . '</b>' . $percent;
    $lines[] = 'باقی‌مانده: <b>' . ($limit > 0 ? admin_res_bytes($remaining) : '—') . '</b>';
    $lines[] = 'سقف کاربر: <b>' . ($maxUsers > 0 ? fa((string) $maxUsers) . ' کاربر' : '—') . '</b>';
    if ($days > 0) {
        $lines[] = 'مدت پلن: <b>' . fa((string) $days) . ' روز</b>';
    }
    $lines[] = '';
    $lines[] = 'تاریخ ساخت: ' . admin_res_date($r['created_at'] ?? null);
    if (!empty($r['delivered_at'])) {
        $lines[] = 'تاریخ تحویل: ' . admin_res_date($r['delivered_at']);
    }
    $lines[] = 'تاریخ انقضا: ' . admin_res_date($r['expires_at'] ?? null) . $expiryNote;
    $lines[] = 'آخرین همگام‌سازی: ' . admin_res_date($r['synced_at'] ?? null);
    if ($lastError !== '') {
        $lines[] = '';
        $lines[] = '⚠️ <b>آخرین خطا:</b> ' . h(mb_substr($lastError, 0, 300));
    }

    $suffix = '_' . $kind . '_' . $id;
    $buttons = [
        [btn('🔄 همگام‌سازی', 'res_sync' . $suffix, ''), btn('📩 ارسال دوباره‌ی مشخصات', 'res_resend' . $suffix, '')],
        [btn('➕ افزایش حجم', 'res_vol' . $suffix, ''), btn('🗓 تمدید مدت', 'res_days' . $suffix, '')],
        [btn('👥 تغییر سقف کاربر', 'res_users' . $suffix, ''), btn('🔑 بازنشانی رمز', 'res_pw' . $suffix, '')],
        [$suspended
            ? btn('▶️ فعال‌سازی نماینده', 'res_act' . $suffix, 'success')
            : btn('⏸ تعلیق نماینده', 'res_sus' . $suffix, '')],
        [btn('🗑 حذف نماینده', 'res_del' . $suffix, 'danger')],
    ];
    if (preg_match('#^https?://#', $panelUrl) === 1) {
        $buttons[] = [btn_url('🌐 باز کردن پنل', $panelUrl, '')];
    }
    $buttons[] = admin_back('res_list_' . admin_res_filters($uid)['page']);
    screen($chat, $old !== null && $old > 0 ? $old : null, implode("\n", $lines), kb($buttons, false));
}

/** نتیجه‌ی عملیات لایه‌ی نماینده‌ها را روی صفحه‌ی جزئیات (یا فهرست، پس از حذف) نشان می‌دهد. */
function admin_res_op_result(int $chat, ?int $old, int $uid, string $kind, int $id, $result, string $okText, bool $deleted = false): void
{
    $ok = is_array($result) && !empty($result['ok']);
    if ($ok && $deleted) {
        admin_res_list_screen($chat, $old, $uid, null, $okText);
        return;
    }
    if ($ok) {
        $note = $okText;
        if (is_array($result) && array_key_exists('sent', $result) && empty($result['sent'])) {
            $note .= "\n" . '⚠️ مشخصات برای مشتری ارسال نشد؛ از «ارسال دوباره‌ی مشخصات» استفاده کنید.';
        }
        admin_res_detail_screen($chat, $old, $uid, $kind, $id, $note);
        return;
    }
    $error = is_array($result) ? trim((string) ($result['error'] ?? '')) : '';
    admin_res_detail_screen($chat, $old, $uid, $kind, $id,
        '⚠️ عملیات انجام نشد.' . ($error !== '' ? "\n" . h(mb_substr($error, 0, 500)) : ' لطفاً دوباره تلاش کنید.'));
}

/** صفحه‌ی تأیید عملیات حساس با توکن یک‌بارمصرف؛ کلیک تأیید جدا از کلیک شروع است. */
function admin_res_confirm_screen(int $chat, ?int $old, int $uid, string $action, string $kind, int $id, string $title, string $body, string $confirmLabel, string $confirmStyle = 'success'): void
{
    $token = admin_token();
    state_set($uid, 'res_pending', $token . '|' . $action . '|' . $kind . '|' . $id);
    admin_touch_state($uid);
    screen($chat, $old !== null && $old > 0 ? $old : null,
        '<b>' . $title . '</b>' . "\n" . RULE . "\n" . $body,
        kb([
            [btn($confirmLabel, 'res_' . $action . '_' . $kind . '_' . $id . '_' . $token, $confirmStyle)],
            admin_back('res_view_' . $kind . '_' . $id),
        ], false));
}

/** مصرف توکن تأیید و اطمینان از اینکه برای همین عملیات و همین نماینده صادر شده است. */
function admin_res_consume_confirm(int $uid, string $action, string $kind, int $id, string $token): bool
{
    $parts = explode('|', state_get($uid, 'res_pending'));
    if (count($parts) !== 4 || $parts[1] !== $action || $parts[2] !== $kind || (int) $parts[3] !== $id) {
        state_set($uid, 'res_pending', '');
        return false;
    }
    return admin_consume_token($uid, 'res_pending', $token);
}

/** ورودی‌های متنی بخش نماینده‌ها: جست‌وجو، حجم، روز و سقف کاربر. */
function admin_res_input(string $input, int $uid, int $chat, string $text): void
{
    if (admin_role($uid) !== 'full') {
        send_text($chat, '⚠️ این بخش برای سطح دسترسی شما فعال نیست.', kb([admin_back('admin_home')]));
        return;
    }
    $text = trim($text);
    if ($input === 'res_search') {
        if (mb_strlen($text) > 80 || preg_match('/[\r\n]/', $text) === 1) {
            state_set($uid, 'input', 'res_search');
            send_text($chat, '⚠️ عبارت جست‌وجو باید حداکثر ۸۰ نویسه و در یک سطر باشد.',
                kb([[btn('✖️ انصراف', 'res_list', '')]]));
            return;
        }
        $f = admin_res_filters($uid);
        $f['q'] = in_array($text, ['-', 'حذف', 'پاک'], true) ? '' : $text;
        $f['page'] = 0;
        admin_res_set_filters($uid, $f);
        admin_res_list_screen($chat, null, $uid, 0);
        return;
    }
    if (preg_match('/^res_(vol|days|users):(pg|nx):(\d+)$/', $input, $mm) !== 1) {
        admin_res_list_screen($chat, null, $uid, null, '⚠️ این مرحله دیگر معتبر نیست. لطفاً دوباره شروع کنید.');
        return;
    }
    [, $field, $kind, $idText] = $mm;
    $id = (int) $idText;
    $spec = [
        'vol' => [1, 100000, 'حجم افزایشی باید عددی صحیح بین ۱ تا ۱۰۰٬۰۰۰ گیگابایت باشد.'],
        'days' => [1, 3650, 'مدت تمدید باید عددی صحیح بین ۱ تا ۳٬۶۵۰ روز باشد.'],
        'users' => [1, 100000, 'سقف کاربر باید عددی صحیح بین ۱ تا ۱۰۰٬۰۰۰ باشد.'],
    ][$field];
    $value = admin_parse_int($text, $spec[0], $spec[1]);
    if ($value === null) {
        state_set($uid, 'input', $input);
        send_text($chat, '⚠️ ' . $spec[2],
            kb([[btn('✖️ انصراف', 'res_view_' . $kind . '_' . $id, '')]]));
        return;
    }
    if ($field === 'vol') {
        $result = function_exists('reseller_add_volume') ? reseller_add_volume($kind, $id, $value, $uid) : null;
        admin_res_op_result($chat, null, $uid, $kind, $id, $result,
            '✅ حجم نماینده به‌اندازه‌ی <b>' . fa((string) $value) . ' گیگابایت</b> افزایش یافت.');
    } elseif ($field === 'days') {
        $result = function_exists('reseller_extend_days') ? reseller_extend_days($kind, $id, $value, $uid) : null;
        admin_res_op_result($chat, null, $uid, $kind, $id, $result,
            '✅ مدت نماینده به‌اندازه‌ی <b>' . fa((string) $value) . ' روز</b> تمدید شد.');
    } else {
        $result = function_exists('reseller_set_max_users') ? reseller_set_max_users($kind, $id, $value, $uid) : null;
        admin_res_op_result($chat, null, $uid, $kind, $id, $result,
            '✅ سقف کاربر نماینده به <b>' . fa((string) $value) . ' کاربر</b> تغییر کرد.');
    }
}

/** همه‌ی کال‌بک‌های res_ بخش نماینده‌ها؛ فقط مدیر اصلی و مدیر با دسترسی کامل به اینجا می‌رسند. */
function admin_res_callback(string $data, int $uid, int $chat, int $old): bool
{
    $oldOrNull = $old > 0 ? $old : null;
    if ($data === 'res_list' || preg_match('/^res_list_(\d+)$/', $data, $mm) === 1) {
        admin_res_list_screen($chat, $oldOrNull, $uid, isset($mm[1]) ? (int) $mm[1] : null);
        return true;
    }
    if ($data === 'res_clear') {
        admin_res_set_filters($uid, ['q' => '', 'kind' => '', 'panel_id' => 0, 'status' => '', 'page' => 0]);
        admin_res_list_screen($chat, $oldOrNull, $uid, 0);
        return true;
    }
    if ($data === 'res_search') {
        state_set($uid, 'input', 'res_search');
        admin_touch_state($uid);
        $q = admin_res_filters($uid)['q'];
        screen($chat, $oldOrNull, '<b>🔍 جست‌وجوی نماینده</b>' . "\n" . RULE . "\n" .
            'نام کاربری نماینده، نام مشتری یا شماره‌ی سفارش را ارسال کنید.' .
            ($q !== '' ? "\n" . 'جست‌وجوی فعلی: <code>' . h($q) . '</code>' . "\n" . 'برای پاک‌کردن آن، «-» را ارسال کنید.' : ''),
            kb([[btn('✖️ انصراف', 'res_list', '')]]));
        return true;
    }
    if ($data === 'res_kind' || preg_match('/^res_kind_(all|pg|nx)$/', $data, $mm) === 1) {
        if (isset($mm[1])) {
            $f = admin_res_filters($uid);
            $f['kind'] = $mm[1] === 'all' ? '' : $mm[1];
            $f['panel_id'] = 0; // شناسه‌ی پنلِ نوع قبلی برای نوع تازه معنا ندارد
            $f['page'] = 0;
            admin_res_set_filters($uid, $f);
            admin_res_list_screen($chat, $oldOrNull, $uid, 0);
            return true;
        }
        $current = admin_res_filters($uid)['kind'];
        $mark = static fn(string $value): string => $current === $value ? '✅ ' : '';
        screen($chat, $oldOrNull, '<b>🧩 فیلتر نوع نماینده</b>' . "\n" . RULE . "\n" . 'نوع نماینده را انتخاب کنید.',
            kb([
                [btn($mark('') . 'همه', 'res_kind_all', '')],
                [btn($mark('pg') . 'پاسارگارد', 'res_kind_pg', ''), btn($mark('nx') . 'نکسورا / NX', 'res_kind_nx', '')],
                admin_back('res_list'),
            ]));
        return true;
    }
    if ($data === 'res_status' || preg_match('/^res_status_(all|active|expired|suspended|error)$/', $data, $mm) === 1) {
        if (isset($mm[1])) {
            $f = admin_res_filters($uid);
            $f['status'] = $mm[1] === 'all' ? '' : $mm[1];
            $f['page'] = 0;
            admin_res_set_filters($uid, $f);
            admin_res_list_screen($chat, $oldOrNull, $uid, 0);
            return true;
        }
        $current = admin_res_filters($uid)['status'];
        $mark = static fn(string $value): string => $current === $value ? '✅ ' : '';
        screen($chat, $oldOrNull, '<b>📌 فیلتر وضعیت نماینده</b>' . "\n" . RULE . "\n" . 'وضعیت نماینده را انتخاب کنید.',
            kb([
                [btn($mark('') . 'همه', 'res_status_all', '')],
                [btn($mark('active') . 'فعال', 'res_status_active', ''), btn($mark('expired') . 'منقضی', 'res_status_expired', '')],
                [btn($mark('suspended') . 'تعلیق‌شده', 'res_status_suspended', ''), btn($mark('error') . 'خطادار', 'res_status_error', '')],
                admin_back('res_list'),
            ]));
        return true;
    }
    if ($data === 'res_panel' || $data === 'res_panel_all'
        || preg_match('/^res_panel_(pg|nx)_(\d+)$/', $data, $mm) === 1) {
        if ($data === 'res_panel_all' || isset($mm[1])) {
            $f = admin_res_filters($uid);
            if ($data === 'res_panel_all') {
                $f['panel_id'] = 0;
            } else {
                // انتخاب پنل، نوع فیلتر را هم همان نوع پنل می‌کند تا شناسه‌ی پنل اشتباه تفسیر نشود
                $f['kind'] = $mm[1];
                $f['panel_id'] = (int) $mm[2];
            }
            $f['page'] = 0;
            admin_res_set_filters($uid, $f);
            admin_res_list_screen($chat, $oldOrNull, $uid, 0);
            return true;
        }
        $f = admin_res_filters($uid);
        $buttons = [[btn(($f['panel_id'] === 0 ? '✅ ' : '') . 'همه‌ی پنل‌ها', 'res_panel_all', '')]];
        foreach (['pg' => 'pg_panels', 'nx' => 'nx_panels'] as $kind => $table) {
            foreach (rows('SELECT id, name FROM ' . $table . ' ORDER BY name ASC, id ASC') as $panel) {
                $selected = $f['kind'] === $kind && $f['panel_id'] === (int) $panel['id'];
                $buttons[] = [btn(($selected ? '✅ ' : '') . mb_substr((string) $panel['name'], 0, 36)
                    . ' · ' . admin_res_kind_label($kind),
                    'res_panel_' . $kind . '_' . (int) $panel['id'], '')];
            }
        }
        if (count($buttons) === 1) {
            $buttons[] = [btn('پنلی ثبت نشده است', 'res_panel', '')];
        }
        $buttons[] = admin_back('res_list');
        screen($chat, $oldOrNull, '<b>🛠 فیلتر پنل</b>' . "\n" . RULE . "\n" .
            'پنل را انتخاب کنید. با انتخاب هر پنل، فیلتر نوع هم روی همان نوع تنظیم می‌شود.',
            kb($buttons, false));
        return true;
    }
    if (preg_match('/^res_view_(pg|nx)_(\d+)$/', $data, $mm) === 1) {
        admin_res_detail_screen($chat, $oldOrNull, $uid, $mm[1], (int) $mm[2]);
        return true;
    }
    if (preg_match('/^res_sync_(pg|nx)_(\d+)$/', $data, $mm) === 1) {
        $result = function_exists('reseller_sync') ? reseller_sync($mm[1], (int) $mm[2], $uid) : null;
        admin_res_op_result($chat, $oldOrNull, $uid, $mm[1], (int) $mm[2], $result,
            '✅ اطلاعات نماینده با پنل همگام‌سازی شد.');
        return true;
    }
    if (preg_match('/^res_resend_(pg|nx)_(\d+)$/', $data, $mm) === 1) {
        $result = function_exists('reseller_resend_credentials')
            ? reseller_resend_credentials($mm[1], (int) $mm[2], $uid) : null;
        admin_res_op_result($chat, $oldOrNull, $uid, $mm[1], (int) $mm[2], $result,
            '✅ مشخصات نماینده دوباره برای مشتری ارسال شد.');
        return true;
    }
    if (preg_match('/^res_(vol|days|users)_(pg|nx)_(\d+)$/', $data, $mm) === 1) {
        [, $field, $kind, $idText] = $mm;
        $id = (int) $idText;
        state_set($uid, 'input', 'res_' . $field . ':' . $kind . ':' . $id);
        admin_touch_state($uid);
        $prompt = [
            'vol' => '<b>➕ افزایش حجم نماینده</b>' . "\n" . RULE . "\n"
                . 'حجم افزایشی را به گیگابایت ارسال کنید (عدد صحیح، ۱ تا ۱۰۰٬۰۰۰). این مقدار به سهمیه‌ی فعلی اضافه می‌شود.',
            'days' => '<b>🗓 تمدید مدت نماینده</b>' . "\n" . RULE . "\n"
                . 'تعداد روزهای تمدید را ارسال کنید (عدد صحیح، ۱ تا ۳٬۶۵۰). این مدت به تاریخ انقضای فعلی اضافه می‌شود.',
            'users' => '<b>👥 تغییر سقف کاربر نماینده</b>' . "\n" . RULE . "\n"
                . 'سقف تازه‌ی تعداد کاربر را ارسال کنید (عدد صحیح، ۱ تا ۱۰۰٬۰۰۰).',
        ][$field];
        screen($chat, $oldOrNull, $prompt,
            kb([[btn('✖️ انصراف', 'res_view_' . $kind . '_' . $id, '')]]));
        return true;
    }
    if (preg_match('/^res_pw_(pg|nx)_(\d+)$/', $data, $mm) === 1) {
        admin_res_confirm_screen($chat, $oldOrNull, $uid, 'pwok', $mm[1], (int) $mm[2],
            '🔑 بازنشانی رمز نماینده',
            'رمز فعلی نماینده باطل و رمز تازه‌ای ساخته می‌شود. مشخصات تازه برای مشتری ارسال خواهد شد و نماینده باید با رمز جدید وارد پنل شود.' . "\n\n" . 'آیا تأیید می‌کنید؟',
            '✅ بله، رمز بازنشانی شود');
        return true;
    }
    if (preg_match('/^res_pwok_(pg|nx)_(\d+)_([a-f0-9]{16})$/', $data, $mm) === 1) {
        if (!admin_res_consume_confirm($uid, 'pwok', $mm[1], (int) $mm[2], $mm[3])) {
            admin_res_detail_screen($chat, $oldOrNull, $uid, $mm[1], (int) $mm[2],
                '⚠️ این تأیید دیگر معتبر نیست. لطفاً دوباره تلاش کنید.');
            return true;
        }
        $result = function_exists('reseller_reset_password')
            ? reseller_reset_password($mm[1], (int) $mm[2], $uid) : null;
        admin_res_op_result($chat, $oldOrNull, $uid, $mm[1], (int) $mm[2], $result,
            '✅ رمز نماینده بازنشانی و مشخصات تازه برای مشتری ارسال شد.');
        return true;
    }
    if (preg_match('/^res_(sus|act)_(pg|nx)_(\d+)$/', $data, $mm) === 1) {
        $suspend = $mm[1] === 'sus';
        admin_res_confirm_screen($chat, $oldOrNull, $uid, $suspend ? 'susok' : 'actok', $mm[2], (int) $mm[3],
            $suspend ? '⏸ تعلیق نماینده' : '▶️ فعال‌سازی نماینده',
            $suspend
                ? 'با تعلیق نماینده، دسترسی او به پنل قطع می‌شود و سرویس کاربران زیرمجموعه‌ی او نیز از کار می‌افتد. اطلاعات نماینده و زیرمجموعه‌ها حذف نمی‌شود و بعداً می‌توانید او را دوباره فعال کنید.' . "\n\n" . 'آیا تأیید می‌کنید؟'
                : 'نماینده دوباره فعال می‌شود و دسترسی او و کاربران زیرمجموعه‌اش به سرویس برمی‌گردد.' . "\n\n" . 'آیا تأیید می‌کنید؟',
            $suspend ? '✅ بله، تعلیق شود' : '✅ بله، فعال شود',
            $suspend ? 'danger' : 'success');
        return true;
    }
    if (preg_match('/^res_(susok|actok)_(pg|nx)_(\d+)_([a-f0-9]{16})$/', $data, $mm) === 1) {
        if (!admin_res_consume_confirm($uid, $mm[1], $mm[2], (int) $mm[3], $mm[4])) {
            admin_res_detail_screen($chat, $oldOrNull, $uid, $mm[2], (int) $mm[3],
                '⚠️ این تأیید دیگر معتبر نیست. لطفاً دوباره تلاش کنید.');
            return true;
        }
        $suspend = $mm[1] === 'susok';
        $result = function_exists('reseller_set_suspended')
            ? reseller_set_suspended($mm[2], (int) $mm[3], $suspend, $uid) : null;
        admin_res_op_result($chat, $oldOrNull, $uid, $mm[2], (int) $mm[3], $result,
            $suspend ? '✅ نماینده تعلیق شد.' : '✅ نماینده دوباره فعال شد.');
        return true;
    }
    if (preg_match('/^res_del_(pg|nx)_(\d+)$/', $data, $mm) === 1) {
        admin_res_confirm_screen($chat, $oldOrNull, $uid, 'del1', $mm[1], (int) $mm[2],
            '🗑 حذف نماینده — مرحله‌ی ۱ از ۲',
            'نماینده از پنل حذف می‌شود و همه‌ی کاربران زیرمجموعه‌ی او نیز حذف خواهند شد. این کار <b>قابل برگشت نیست</b>.' . "\n\n" . 'برای ادامه، دکمه‌ی زیر را بزنید.',
            'ادامه‌ی حذف', 'danger');
        return true;
    }
    if (preg_match('/^res_del1_(pg|nx)_(\d+)_([a-f0-9]{16})$/', $data, $mm) === 1) {
        if (!admin_res_consume_confirm($uid, 'del1', $mm[1], (int) $mm[2], $mm[3])) {
            admin_res_detail_screen($chat, $oldOrNull, $uid, $mm[1], (int) $mm[2],
                '⚠️ این تأیید دیگر معتبر نیست. لطفاً دوباره تلاش کنید.');
            return true;
        }
        admin_res_confirm_screen($chat, $oldOrNull, $uid, 'delok', $mm[1], (int) $mm[2],
            '🗑 حذف نماینده — مرحله‌ی ۲ از ۲',
            'این آخرین هشدار است: نماینده و <b>همه‌ی کاربران زیرمجموعه‌ی او</b> برای همیشه حذف می‌شوند و امکان بازگردانی وجود ندارد.' . "\n\n" . 'حذف نهایی را تأیید می‌کنید؟',
            '✅ بله، برای همیشه حذف شود', 'danger');
        return true;
    }
    if (preg_match('/^res_delok_(pg|nx)_(\d+)_([a-f0-9]{16})$/', $data, $mm) === 1) {
        if (!admin_res_consume_confirm($uid, 'delok', $mm[1], (int) $mm[2], $mm[3])) {
            admin_res_detail_screen($chat, $oldOrNull, $uid, $mm[1], (int) $mm[2],
                '⚠️ این تأیید دیگر معتبر نیست. لطفاً دوباره تلاش کنید.');
            return true;
        }
        $result = function_exists('reseller_delete')
            ? reseller_delete($mm[1], (int) $mm[2], $uid) : null;
        admin_res_op_result($chat, $oldOrNull, $uid, $mm[1], (int) $mm[2], $result,
            '✅ نماینده و کاربران زیرمجموعه‌ی او حذف شدند.', true);
        return true;
    }
    admin_res_list_screen($chat, $oldOrNull, $uid, null, '⚠️ این گزینه دیگر معتبر نیست.');
    return true;
}

function admin_callback(string $data, int $uid, int $chat, int $old): bool
{
    if ($data === 'noop') {
        return true;
    }
    if ($data === 'admin_home' || $data === 'admin_panel') {
        setting_set('from_link:' . $uid, '');
    }
    // تغییر نام و تحویل دستی سفارش خطادار هم کار مالی و سفارش است؛ مدیر مالی به آن دسترسی دارد.
    $financeOrderAction = admin_role($uid) === 'finance'
        && preg_match('/^order_(rename|manual)_/', $data) === 1;
    if (!admin_allowed($uid, $data) && !$financeOrderAction) {
        screen($chat, $old > 0 ? $old : null, '⚠️ این بخش برای سطح دسترسی شما فعال نیست.', kb([admin_back('admin_home')]));
        return true;
    }
    // نماینده‌ها فقط برای مدیر اصلی و مدیر با دسترسی کامل است؛ مالی و پشتیبانی دسترسی ندارند
    if (str_starts_with($data, 'res_') && admin_role($uid) !== 'full') {
        screen($chat, $old > 0 ? $old : null, '⚠️ این بخش برای سطح دسترسی شما فعال نیست.', kb([admin_back('admin_home')]));
        return true;
    }
    if (admin_owner_only_data($data) && !admin_is_owner($uid)) {
        screen($chat, $old > 0 ? $old : null, '⚠️ این بخش فقط برای مدیر اصلی ربات فعال است.', kb([admin_back('admin_home')]));
        return true;
    }
    // هر ناوبری/عملیات دیگر، حالت در انتظار قبلی را باطل می‌کند تا پیام بعدی اشتباهی مصرف نشود
    if (admin_callback_keeps_state($data)) {
        if (preg_match('/^(dcode_|stock_prod_|pg_wizard|nx_wizard|nx_wiz_token)/', $data) === 1) {
            admin_touch_state($uid);
        }
    } else {
        admin_clear_pending($uid);
        if (admin_callback_starts_state($data)) {
            admin_touch_state($uid);
        }
    }
    $show = static fn(string $text, ?string $markup) => admin_screen($chat, $old > 0 ? $old : null, $text, $markup);
    $showGlass = static fn(string $text, ?string $markup) => admin_screen($chat, $old > 0 ? $old : null, $text, $markup, true);
    if ($data === 'admin_panels' || preg_match('/^(nxp_|pgp_|stock_|pg_setup|pg_wizard|nx_wiz_token|feat_|web_)/', $data) === 1) {
        $show = $showGlass;
    }

    if ($data === 'admin_panel') {
        clear_states($uid);
        send_text($chat, admin_info_text());
        $show(admin_home_text(), admin_menu_markup($uid));
        return true;
    }

    if ($data === 'admin_home' || $data === 'admin_cancel') {
        clear_states($uid);
        $show(admin_home_text(), admin_menu_markup($uid));
        return true;
    }

    if (preg_match('/^set_(card|owner)ok_([a-f0-9]{16})$/', $data, $mm) === 1) {
        $state = $mm[1] === 'card' ? 'card_pending' : 'owner_pending';
        $pending = state_get($uid, $state);
        $parts = explode('|', $pending, 2);
        if (count($parts) !== 2 || !admin_consume_token($uid, $state, $mm[2])) {
            $show('⚠️ این تأیید دیگر معتبر نیست. لطفاً دوباره تلاش کنید.', kb([admin_back('fin_card')]));
            return true;
        }
        setting_set($mm[1] === 'card' ? 'payment_card' : 'payment_owner', $parts[1]);
        $show($mm[1] === 'card' ? '✅ شماره کارت ذخیره شد.' : '✅ نام صاحب کارت ذخیره شد.', kb([admin_back('fin_card')]));
        return true;
    }

    if (preg_match('/^user_balyes_([a-f0-9]{16})$/', $data, $mm) === 1) {
        $pending = state_get($uid, 'bal_pending');
        $parts = explode('|', $pending);
        if (count($parts) !== 3 || !admin_consume_token($uid, 'bal_pending', $mm[1])) {
            $show('⚠️ این تأیید دیگر معتبر نیست. لطفاً دوباره تلاش کنید.', kb([admin_back_users($uid)]));
            return true;
        }
        $target = (int) $parts[1];
        $delta = (int) $parts[2];
        if ($delta === 0 || abs($delta) > 100000000 || get_user($target) === null || !adjust_balance($target, $delta)) {
            $show('⚠️ تغییر موجودی انجام نشد.', kb([admin_back('user_' . $target)]));
            return true;
        }
        send_text($target, $delta > 0
            ? 'مبلغ ' . money($delta) . ' تومان به کیف پول شما اضافه شد.'
            : 'مبلغ ' . money(-$delta) . ' تومان از کیف پول شما کسر شد.');
        $audit = '💳 <b>تغییر دستی موجودی</b>' . "\n" .
            'کاربر: ' . admin_user_label($target) . "\n" .
            'مبلغ: <b>' . money($delta) . ' تومان</b>' . "\n" .
            'توسط مدیر: <code>' . $uid . '</code>';
        send_report('finance', $audit);
        if (!admin_is_owner($uid)) {
            send_text((int) cfg('admin_id'), $audit);
        }
        $show('✅ موجودی کاربر به‌روز شد. موجودی جدید: ' . money((int) get_user($target)['balance']) . ' تومان',
            kb([admin_back('user_' . $target)]));
        return true;
    }

    if ($data === 'admin_stats') {
        $cnt = static fn(string $sql, array $p = []): int => (int) scalar($sql, $p);
        $num = static fn(int $n): string => fa((string) $n);
        $todaySales = $cnt("SELECT COALESCE(SUM(amount),0) FROM orders WHERE status = 'completed' AND DATE(created_at) = CURDATE()");
        $todayOrders = $cnt("SELECT COUNT(*) FROM orders WHERE status = 'completed' AND DATE(created_at) = CURDATE()");
        $todayUsers = $cnt('SELECT COUNT(*) FROM users WHERE DATE(joined_at) = CURDATE()');
        $pending = $cnt("SELECT COUNT(*) FROM wallet_charges WHERE status = 'waiting_admin'")
            + $cnt("SELECT COUNT(*) FROM orders WHERE status IN ('waiting_admin','waiting_panel_details','waiting_receipt','nx_error','pg_error','username_taken')");
        $tickets = $cnt("SELECT COUNT(*) FROM tickets WHERE status IN ('open','answered')");
        $tests = $cnt("SELECT COUNT(*) FROM test_requests WHERE status = 'waiting'");
        $action = $pending + $tickets + $tests;
        $show('<b>📊 آمار کلی</b>' . "\n" . RULE . "\n\n" .
            '<b>امروز</b>' . "\n" .
            '💰 فروش: <b>' . money($todaySales) . ' تومان</b>' . "\n" .
            '🛍 سفارش تکمیل‌شده: <b>' . $num($todayOrders) . '</b>' . '   👥 کاربر جدید: <b>' . $num($todayUsers) . '</b>' . "\n\n" .
            '<b>مجموع</b>' . "\n" .
            '💰 فروش کل: <b>' . money($cnt("SELECT COALESCE(SUM(amount),0) FROM orders WHERE status = 'completed'")) . ' تومان</b>' . "\n" .
            '👥 کاربران: <b>' . $num($cnt('SELECT COUNT(*) FROM users')) . '</b>' .
            '   🛒 خریداران: <b>' . $num($cnt("SELECT COUNT(DISTINCT user_id) FROM orders WHERE status = 'completed'")) . '</b>' . "\n" .
            '📦 سرویس فعال: <b>' . $num($cnt("SELECT COUNT(*) FROM panels WHERE status = 'active'")) . '</b>' .
            '   🗄 پنل آماده‌ی فروش: <b>' . $num($cnt("SELECT COUNT(*) FROM panel_stock WHERE status = 'available'")) . '</b>' . "\n" .
            '👛 موجودی کیف پول کاربران: <b>' . money($cnt('SELECT COALESCE(SUM(balance),0) FROM users')) . ' تومان</b>' . "\n\n" .
            '<b>' . ($action > 0 ? '⚠️ نیازمند اقدام' : '✅ نیازمند اقدام') . '</b>' . "\n" .
            '⏳ پرداخت و سفارش در انتظار: <b>' . $num($pending) . '</b>' . "\n" .
            '🎧 تیکت باز: <b>' . $num($tickets) . '</b>' . '   🧪 تست در انتظار: <b>' . $num($tests) . '</b>',
            kb([admin_back('admin_home')]));
        return true;
    }


    if ($data === 'admin_pending' || preg_match('/^admin_pending_(\d+)$/', $data, $mm) === 1) {
        $page = isset($mm[1]) ? (int) $mm[1] : 0;
        $totalPending = max(
            (int) scalar("SELECT COUNT(*) FROM wallet_charges WHERE status = 'waiting_admin'"),
            (int) scalar("SELECT COUNT(*) FROM orders WHERE status IN ('waiting_admin','waiting_panel_details','nx_error','pg_error','username_taken')"));
        $pages = max(1, (int) ceil($totalPending / 10));
        $page = min(max(0, $page), $pages - 1);
        $offset = $page * 10;
        $lines = ['<b>⏳ در انتظار بررسی</b>', ''];
        $rows = [];
        foreach (rows("SELECT * FROM wallet_charges WHERE status = 'waiting_admin' ORDER BY created_at LIMIT 10 OFFSET " . $offset) as $c) {
            $lines[] = 'شارژ ' . money($c['amount']) . ' تومان | کاربر ' . $c['user_id'];
            $rows[] = [btn('✅ تأیید شارژ', 'wallet_approve_' . $c['id'], ''), btn('❌ رد', 'wallet_reject_' . $c['id'], '')];
        }
        foreach (rows("SELECT o.*, p.name AS pname FROM orders o LEFT JOIN products p ON p.id = o.product_id
                       WHERE o.status IN ('waiting_admin','waiting_panel_details','nx_error','pg_error','username_taken') ORDER BY o.created_at LIMIT 10 OFFSET " . $offset) as $o) {
            $isError = in_array((string) $o['status'], ['nx_error', 'pg_error', 'username_taken'], true);
            $lines[] = '' . h($o['pname'] ?? 'محصول') . ' | ' . money($o['amount']) . ' تومان | کاربر ' . $o['user_id']
                . ((string) $o['status'] === 'username_taken'
                    ? ' | ⚠️ نام کاربری انتخابی گرفته شده است'
                    : ($isError ? ' | ⚠️ خطای ساخت نمایندگی' : ''))
                . (trim((string) ($o['chosen_username'] ?? '')) !== ''
                    ? ' | نام کاربری: <code>' . h(trim((string) $o['chosen_username'])) . '</code>' : '');
            if ($isError) {
                foreach (admin_error_order_rows((string) $o['id']) as $errorRow) {
                    $rows[] = $errorRow;
                }
            } else {
                $rows[] = [btn('✅ تأیید و تحویل', 'order_reply_' . $o['id'], ''),
                    btn('❌ رد', 'order_reject_' . $o['id'], '')];
            }
        }
        if (count($lines) === 2) {
            $lines[] = 'موردی برای بررسی وجود ندارد.';
        }
        $nav = page_row('admin_pending_', $page, $pages);
        if ($nav !== []) {
            $rows[] = $nav;
        }
        $rows[] = admin_back(admin_role($uid) === 'finance' ? 'admin_finance' : 'admin_shop');
        $show(implode("\n", $lines), kb($rows));
        return true;
    }

    if ($data === 'admin_users' || preg_match('/^users_(\d+)$/', $data, $mm) === 1) {
        $page = isset($mm[1]) ? (int) $mm[1] : 0;
        $totalUsers = (int) scalar('SELECT COUNT(*) FROM users');
        $pages = max(1, (int) ceil($totalUsers / USERS_PER_PAGE));
        $page = min(max(0, $page), $pages - 1);
        $items = rows('SELECT user_id, first_name, username FROM users ORDER BY joined_at DESC, user_id DESC LIMIT '
            . USERS_PER_PAGE . ' OFFSET ' . ($page * USERS_PER_PAGE));
        $rows = [[btn('شناسه', 'users_' . $page, ''), btn('نام کاربری', 'users_' . $page, ''), btn('عملیات', 'users_' . $page, '')]];
        foreach ($items as $u) {
            $uid_ = (int) $u['user_id'];
            $name = $u['username'] ? '@' . $u['username'] : mb_substr((string) ($u['first_name'] ?: 'بی‌نام'), 0, 16);
            $rows[] = [btn((string) $uid_, 'user_' . $uid_, ''), btn($name, 'user_' . $uid_, ''), btn('⚙️ مدیریت', 'user_' . $uid_, '')];
        }
        $nav = page_row('users_', $page, $pages);
        if ($nav !== []) {
            $rows[] = $nav;
        }
        $rows[] = [btn('🔍 جست‌وجو با شناسه', 'users_search', ''), btn('🚫 کاربران مسدود', 'users_blocked_0', '')];
        if (admin_role($uid) === 'full') {
            $rows[] = [btn('💳 تغییر موجودی همه‌ی کاربران', 'users_bulk', '')];
        }
        $rows[] = admin_back('admin_home');
        $show('<b>👥 کاربران</b>' . "\nتعداد کل: " . fa((string) $totalUsers) . "\nصفحه " .
            fa((string) ($page + 1)) . ' از ' . fa((string) $pages), kb($rows));
        return true;
    }

    if (preg_match('/^user_(\d+)$/', $data, $mm) === 1) {
        $target = (int) $mm[1];
        $u = get_user($target);
        if ($u === null) {
            $show('⚠️ کاربر پیدا نشد.', kb([admin_back_users($uid)]));
            return true;
        }
        $orders = (int) scalar('SELECT COUNT(*) FROM orders WHERE user_id = ?', [$target]);
        $completed = (int) scalar("SELECT COUNT(*) FROM orders WHERE user_id = ? AND status = 'completed'", [$target]);
        $spent = (int) scalar("SELECT COALESCE(SUM(amount),0) FROM orders WHERE user_id = ? AND status = 'completed'", [$target]);
        $active = (int) scalar("SELECT COUNT(*) FROM panels WHERE user_id = ? AND status = 'active'", [$target]);
        $refs = (int) scalar('SELECT COUNT(*) FROM referrals WHERE referrer_id = ?', [$target]);
        $blocked = (int) $u['blocked'] === 1;
        $show('<b>👤 ' . h((string) $u['first_name']) . '</b>' . "\n" . RULE . "\n" .
            'شناسه‌ی عددی: <code>' . $target . '</code>' . "\n" .
            'نام کاربری: ' . ($u['username'] ? '@' . h((string) $u['username']) : 'ثبت نشده') . "\n" .
            'وضعیت: <b>' . ($blocked ? '🚫 مسدود' : '🟢 فعال') . '</b>' . "\n" .
            'تاریخ عضویت: ' . h((string) $u['joined_at']) . "\n\n" .
            '<b>💰 مالی</b>' . "\n" .
            'موجودی کیف پول: <b>' . money((int) $u['balance']) . '</b>' . "\n" .
            'مجموع خرید: <b>' . money($spent) . '</b>' . "\n" .
            'سفارش‌ها: ' . fa((string) $orders) . ' (تکمیل‌شده: ' . fa((string) $completed) . ')' . "\n\n" .
            '<b>📦 سرویس و دعوت</b>' . "\n" .
            'سرویس‌های فعال: ' . fa((string) $active) . "\n" .
            'تست رایگان استفاده‌شده: ' . fa((string) (int) $u['test_count']) . "\n" .
            'دعوت‌های موفق: ' . fa((string) $refs),
            kb(array_values(array_filter([
                [btn('🧾 سفارش‌ها', 'user_orders_' . $target, ''), btn('📦 سرویس‌ها', 'user_panels_' . $target, '')],
                array_values(array_filter([
                    admin_role($uid) !== 'support' ? btn('💳 تغییر موجودی', 'user_bal_' . $target, '') : null,
                    btn('✉️ ارسال پیام', 'user_msg_' . $target, ''),
                ])),
                ($target === (int) cfg('admin_id') || is_admin($target))
                    ? []
                    : [$blocked ? btn('✅ رفع مسدودی', 'user_unblock_' . $target, '') : btn('🚫 مسدود کردن', 'user_block_' . $target, '')],
                [btn('♻️ بازنشانی تست رایگان', 'user_resettest_' . $target, '')],
                admin_back_users($uid),
            ], static fn(array $row): bool => $row !== []))));
        return true;
    }

    if (preg_match('/^user_resettest_(\d+)$/', $data, $mm) === 1) {
        $target = (int) $mm[1];
        if (get_user($target) === null) {
            $show('⚠️ کاربر پیدا نشد.', kb([admin_back_users($uid)]));
            return true;
        }
        $show('<b>♻️ بازنشانی تست رایگان</b>' . "\n" . RULE . "\n" .
            'شمارنده‌ی تست کاربر ' . admin_user_label($target) . ' صفر شود؟',
            kb([[btn('✅ بله، بازنشانی شود', 'user_resetok_' . $target, '')], admin_back('user_' . $target)]));
        return true;
    }

    if (preg_match('/^user_resetok_(\d+)$/', $data, $mm) === 1) {
        $st = q('UPDATE users SET test_count = 0 WHERE user_id = ?', [(int) $mm[1]]);
        $show($st->rowCount() === 1 || get_user((int) $mm[1]) !== null
            ? '✅ شمارنده‌ی تست رایگان این کاربر بازنشانی شد.' : '⚠️ کاربر پیدا نشد.',
            kb([admin_back('user_' . (int) $mm[1])]));
        return true;
    }

    if (preg_match('/^user_bal_(\d+)$/', $data, $mm) === 1) {
        $target = (int) $mm[1];
        $show('<b>💳 تغییر موجودی کاربر</b>' . "\n" . RULE . "\n" .
            'نوع تغییر را انتخاب کنید.',
            kb([
                [btn('➕ افزایش موجودی', 'user_balplus_' . $target, ''), btn('➖ کاهش موجودی', 'user_balminus_' . $target, '')],
                admin_back('user_' . $target),
            ]));
        return true;
    }

    if (preg_match('/^user_balplus_(\d+)$/', $data, $mm) === 1) {
        state_set($uid, 'input', 'bal:' . (int) $mm[1]);
        $show('<b>➕ افزایش موجودی</b>' . "\n" . RULE . "\n" .
            'مبلغ افزایش را به تومان ارسال کنید. نمونه: ۵۰٬۰۰۰',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('user_bal_' . (int) $mm[1])]));
        return true;
    }

    if (preg_match('/^user_balminus_(\d+)$/', $data, $mm) === 1) {
        state_set($uid, 'input', 'balneg:' . (int) $mm[1]);
        $show('<b>➖ کاهش موجودی</b>' . "\n" . RULE . "\n" .
            'مبلغ کاهش را به تومان ارسال کنید. نمونه: ۵۰٬۰۰۰',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('user_bal_' . (int) $mm[1])]));
        return true;
    }


    if (preg_match('/^user_msg_(\d+)$/', $data, $mm) === 1) {
        state_set($uid, 'input', 'umsg:' . (int) $mm[1]);
        $show('پیام خود را برای کاربر ارسال کنید (متن، عکس یا فایل).',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('user_' . (int) $mm[1])]));
        return true;
    }

    if (preg_match('/^user_orders_(\d+)$/', $data, $mm) === 1) {
        $target = (int) $mm[1];
        $lines = ['<b>سفارش‌های کاربر ' . $target . '</b>', ''];
        foreach (user_orders($target) as $o) {
            $lines[] = '' . h($o['product_name'] ?? 'محصول') . ' | ' . money($o['amount']) . ' تومان | ' . h($o['status']);
        }
        if (count($lines) === 2) {
            $lines[] = 'سفارشی ثبت نشده است.';
        }
        $show(implode("\n", $lines), kb([admin_back('user_' . $target)]));
        return true;
    }

    if (preg_match('/^user_panels_(\d+)(?:_(\d+))?$/', $data, $mm) === 1) {
        $target = (int) $mm[1];
        $page = isset($mm[2]) ? (int) $mm[2] : 0;
        $totalPanels = (int) scalar('SELECT COUNT(*) FROM panels WHERE user_id = ?', [$target]);
        $pages = max(1, (int) ceil($totalPanels / 5));
        $page = min(max(0, $page), $pages - 1);
        $canSeeCreds = admin_role($uid) === 'full';
        $lines = ['<b>پنل‌های کاربر ' . $target . '</b>', 'تعداد کل: <b>' . fa((string) $totalPanels) . '</b>', ''];
        foreach (rows('SELECT * FROM panels WHERE user_id = ? ORDER BY id DESC LIMIT 5 OFFSET ' . ($page * 5), [$target]) as $p) {
            $lines[] = '' . h($p['title']) . ' | ' . h($p['status']) . "\n<code>"
                . h($canSeeCreds ? mb_substr((string) $p['details'], 0, 400) : '••••••••') . '</code>';
        }
        if ($totalPanels === 0) {
            $lines[] = 'پنلی ثبت نشده است.';
        }
        $rows = [];
        $nav = page_row('user_panels_' . $target . '_', $page, $pages);
        if ($nav !== []) {
            $rows[] = $nav;
        }
        $rows[] = admin_back('user_' . $target);
        $show(implode("\n", $lines), kb($rows));
        return true;
    }

    if ($data === 'admin_products') {
        $show('<b>📦 مدیریت پلن‌ها</b>', kb([
            [btn('➕ افزودن پلن', 'product_add', ''), btn('📋 فهرست پلن‌ها', 'product_list', '')],
            admin_back('admin_shop'),
        ]));
        return true;
    }

    if ($data === 'product_add') {
        state_set($uid, 'product', 'plan');
        $show('دسته‌بندی پلن را بر اساس مدت (ماه) انتخاب کنید: ' . plan_list_text(),
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_products')]));
        return true;
    }

    if ($data === 'product_list' || preg_match('/^product_list_(\d+)$/', $data, $mm) === 1) {
        $page = isset($mm[1]) ? (int) $mm[1] : 0;
        $totalProducts = (int) scalar('SELECT COUNT(*) FROM products');
        $pages = max(1, (int) ceil($totalProducts / 15));
        $page = min(max(0, $page), $pages - 1);
        $rows = [];
        $lines = ['<b>📦 پلن‌ها</b>', 'تعداد کل: <b>' . fa((string) $totalProducts) . '</b>', ''];
        foreach (rows('SELECT * FROM products ORDER BY plan, price LIMIT 15 OFFSET ' . ($page * 15)) as $p) {
            $lines[] = '' . $p['id'] . ' | ' . fa((string) $p['plan']) . ' ماهه | ' . h($p['name']) . ' | ' . money($p['price']) . ' تومان';
            $rows[] = [btn((string) $p['name'] . ' · ' . money($p['price']) . ' تومان', 'product_view_' . $p['id'], '')];
        }
        if ($totalProducts === 0) {
            $lines[] = 'پلنی ثبت نشده است.';
        }
        $nav = page_row('product_list_', $page, $pages);
        if ($nav !== []) {
            $rows[] = $nav;
        }
        $rows[] = admin_back('admin_products');
        $show(implode("\n", $lines), kb($rows));
        return true;
    }

    if (preg_match('/^product_delete_(\d+)$/', $data, $mm) === 1) {
        $p = product_by_id((int) $mm[1]);
        if ($p === null) {
            $show('⚠️ این پلن پیدا نشد.', kb([admin_back('admin_products')]));
            return true;
        }
        $stockCount = (int) scalar('SELECT COUNT(*) FROM panel_stock WHERE product_id = ?', [(int) $mm[1]]);
        $openOrders = (int) scalar("SELECT COUNT(*) FROM orders WHERE product_id = ?
            AND status NOT IN ('completed', 'rejected', 'cancelled')", [(int) $mm[1]]);
        if ($stockCount > 0 || $openOrders > 0) {
            $show('⚠️ این پلن حذف نمی‌شود؛ ' . fa((string) $stockCount) . ' پنل دستی و '
                . fa((string) $openOrders) . ' سفارش غیرنهایی به آن متصل است. ابتدا موجودی دستی را حذف یا منتقل کنید و سفارش‌های باز را تعیین تکلیف کنید.',
                kb([admin_back('product_view_' . (int) $mm[1])]));
            return true;
        }
        $show('<b>🗑 حذف پلن</b>' . "\n" . RULE . "\n" .
            'پلن <b>' . h((string) $p['name']) . '</b> (' . money($p['price']) . ' تومان) برای همیشه حذف شود؟',
            kb([[btn('✅ بله، حذف شود', 'product_delok_' . (int) $mm[1], 'danger')], admin_back('product_view_' . (int) $mm[1])]));
        return true;
    }

    if (preg_match('/^product_delok_(\d+)$/', $data, $mm) === 1) {
        $stockCount = (int) scalar('SELECT COUNT(*) FROM panel_stock WHERE product_id = ?', [(int) $mm[1]]);
        $openOrders = (int) scalar("SELECT COUNT(*) FROM orders WHERE product_id = ?
            AND status NOT IN ('completed', 'rejected', 'cancelled')", [(int) $mm[1]]);
        if ($stockCount > 0 || $openOrders > 0) {
            $show('⚠️ این پلن حذف نشد؛ ' . fa((string) $stockCount) . ' پنل دستی و '
                . fa((string) $openOrders) . ' سفارش غیرنهایی به آن متصل است.',
                kb([admin_back('product_view_' . (int) $mm[1])]));
            return true;
        }
        $st = q('DELETE FROM products WHERE id = ?', [(int) $mm[1]]);
        $show($st->rowCount() === 1 ? '✅ پلن حذف شد.' : '⚠️ این پلن پیدا نشد.', kb([admin_back('admin_products')]));
        return true;
    }

    if ($data === 'admin_finance') {
        $sales = (int) scalar("SELECT COALESCE(SUM(amount),0) FROM orders WHERE status = 'completed'");
        $today = (int) scalar("SELECT COALESCE(SUM(amount),0) FROM orders WHERE status = 'completed' AND DATE(created_at) = CURDATE()");
        $balances = (int) scalar('SELECT COALESCE(SUM(balance),0) FROM users');
        $online = (int) scalar("SELECT COALESCE(SUM(amount),0) FROM gateway_payments WHERE status = 'paid'");
        $pendCharge = (int) scalar("SELECT COUNT(*) FROM wallet_charges WHERE status = 'waiting_admin'");
        $manualReview = 0;
        try {
            $manualReview = (int) scalar("SELECT COUNT(*) FROM gateway_payments WHERE status = 'manual_review'");
        } catch (Throwable $e) {
            $manualReview = 0;
        }
        $pendOrder = (int) scalar("SELECT COUNT(*) FROM orders WHERE status IN ('waiting_admin','waiting_panel_details','nx_error','pg_error','username_taken')");
        $show('<b>💰 امور مالی</b>' . "\n" . RULE . "\n" .
            'کل فروش: <b>' . money($sales) . ' تومان</b>' . "\n" .
            'فروش امروز: <b>' . money($today) . ' تومان</b>' . "\n" .
            'موجودی کاربران: <b>' . money($balances) . ' تومان</b>' . "\n" .
            'پرداخت آنلاین موفق: <b>' . money($online) . ' تومان</b>' . "\n" .
            'در انتظار تأیید: ' . fa((string) $pendCharge) . ' شارژ و ' . fa((string) $pendOrder) . ' سفارش',
            kb(array_values(array_filter([
                [btn('⏳ در انتظار تأیید', 'admin_pending', '')],
                admin_is_owner($uid) ? [btn('💳 کارت پرداخت', 'fin_card', ''), btn('🏦 درگاه زرین‌پال', 'fin_gateway', '')] : [],
                [btn('📈 گزارش فروش', 'fin_sales', '')],
                [btn('⏱ تأیید خودکار رسید', 'fin_auto', '')],
                $manualReview > 0 ? [btn('🧾 پرداخت نیازمند بررسی دستی (' . $manualReview . ')', 'fin_manual', 'danger')] : [],
                [admin_back('admin_home')],
            ], static fn(array $row): bool => $row !== []))));
        return true;
    }

    if ($data === 'fin_card') {
        $p = payment_info();
        $show('<b>💳 کارت پرداخت</b>' . "\n" . RULE . "\n" .
            'شماره‌ی کارت: <code>' . h($p['card']) . '</code>' . "\n" .
            'به نام: <b>' . h($p['owner']) . '</b>',
            kb([
                [btn('✏️ تغییر شماره‌ی کارت', 'set_card', '')],
                [btn('✏️ تغییر نام صاحب کارت', 'set_owner', '')],
                [admin_back('admin_finance')],
            ]));
        return true;
    }

    if ($data === 'fin_gateway') {
        $enabled = setting_get('zarin_enabled', '0') === '1';
        $merchant = setting_get('zarin_merchant', '');
        $masked = $merchant === '' ? 'ثبت نشده' : substr($merchant, 0, 8) . '…' . substr($merchant, -4);
        $show('<b>🏦 درگاه زرین‌پال</b>' . "\n" . RULE . "\n" .
            'وضعیت: <b>' . ($enabled ? 'فعال' : 'غیرفعال') . '</b>' . "\n" .
            'کد پذیرنده: <code>' . h($masked) . '</code>' . "\n\n" .
            'با فعال بودن درگاه، در شارژ کیف پول دکمه‌ی پرداخت آنلاین نمایش داده می‌شود.',
            kb([
                [btn('✏️ تغییر کد پذیرنده', 'zarin_merchant', '')],
                [btn($enabled ? '⏸ غیرفعال کردن درگاه' : '▶️ فعال کردن درگاه', 'zarin_toggle', '')],
                [admin_back('admin_finance')],
            ]));
        return true;
    }

    if ($data === 'zarin_toggle') {
        if (setting_get('zarin_merchant', '') === '') {
            $show('⚠️ ابتدا کد پذیرنده‌ی زرین‌پال را ثبت کنید.', kb([[admin_back('fin_gateway')]]));
            return true;
        }
        setting_set('zarin_enabled', setting_get('zarin_enabled', '0') === '1' ? '0' : '1');
        return admin_callback('fin_gateway', $uid, $chat, $old);
    }

    if ($data === 'zarin_merchant') {
        state_set($uid, 'input', 'zarin_merchant');
        $show('کد پذیرنده‌ی زرین‌پال (Merchant ID) را ارسال کنید.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], [admin_back('fin_gateway')]]));
        return true;
    }

    if ($data === 'fin_sales') {
        $lines = ['<b>📈 گزارش فروش</b>', RULE];
        foreach (rows("SELECT o.*, p.name AS pname FROM orders o LEFT JOIN products p ON p.id = o.product_id
                       WHERE o.status = 'completed' ORDER BY o.created_at DESC LIMIT 10") as $o) {
            $lines[] = h($o['created_at']) . ' | ' . h($o['pname'] ?? 'پلن') . ' | ' . money($o['amount']) . ' تومان';
        }
        if (count($lines) === 2) {
            $lines[] = 'فروشی ثبت نشده است.';
        }
        $show(implode("\n", $lines), kb([[admin_back('admin_finance')]]));
        return true;
    }

    if ($data === 'set_card' || $data === 'set_owner') {
        $input = $data === 'set_card' ? 'card' : 'owner';
        state_set($uid, 'input', $input);
        $show($data === 'set_card' ? 'شماره‌ی کارت جدید را ارسال کنید.' : 'نام صاحب کارت را ارسال کنید.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('fin_card')]));
        return true;
    }

    if ($data === 'admin_test') {
        $on = test_enabled();
        $show('<b>🎁 تست رایگان</b>' . "\n" . RULE . "\n" .
            'وضعیت: <b>' . ($on ? 'فعال' : 'غیرفعال') . '</b>' . "\n" .
            'سقف هر کاربر: <b>' . fa((string) test_limit()) . '</b>' . "\n\n" .
            ($on ? 'با غیرفعال کردن، دکمه‌ی تست از منوی کاربران و مینی‌اپ حذف می‌شود.'
                 : 'دکمه‌ی تست برای کاربران پنهان است و درخواست جدیدی پذیرفته نمی‌شود.'),
            kb(array_values(array_filter([
                admin_role($uid) === 'full'
                    ? [btn($on ? '⏸ غیرفعال کردن تست' : '▶️ فعال کردن تست', 'test_toggle', $on ? 'danger' : 'success')] : [],
                [btn('✏️ تغییر سقف تست', 'set_test_limit', '')],
                admin_back('admin_support'),
            ], static fn(array $row): bool => $row !== []))));
        return true;
    }

    if ($data === 'test_toggle') {
        setting_set('test_enabled', test_enabled() ? '0' : '1');
        return admin_callback('admin_test', $uid, $chat, $old);
    }

    if ($data === 'set_test_limit') {
        state_set($uid, 'input', 'test_limit');
        $show('سقف تست رایگان هر کاربر را به عدد ارسال کنید. نمونه: ۱', kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_test')]));
        return true;
    }

    if ($data === 'admin_force') {
        $lines = ['<b>📢 عضویت اجباری</b>', RULE];
        $count = 0;
        foreach (rows('SELECT id, channel, title FROM force_join ORDER BY id') as $c) {
            $count++;
            $label = (string) $c['title'] !== '' ? (string) $c['title'] : (string) $c['channel'];
            $lines[] = '• <b>' . h($label) . '</b> — <code>' . h((string) $c['channel']) . '</code>';
        }
        $lines[] = $count === 0 ? 'کانالی ثبت نشده است.' : 'تعداد کانال‌ها: <b>' . fa((string) $count) . '</b>';
        $rows = [[btn('➕ افزودن کانال', 'force_add', '')]];
        if ($count > 0) {
            $rows[] = [btn('🗑 حذف کانال', 'force_delpick', '')];
        }
        $rows[] = admin_back('admin_store');
        $show(implode("\n", $lines), kb($rows));
        return true;
    }

    if ($data === 'force_delpick') {
        $rows = [];
        foreach (rows('SELECT id, channel, title FROM force_join ORDER BY id') as $c) {
            $label = (string) $c['title'] !== '' ? (string) $c['title'] : (string) $c['channel'];
            $rows[] = [btn('🗑 ' . mb_substr($label, 0, 30) . ' · ' . (string) $c['channel'], 'force_delete_' . (int) $c['id'], '')];
        }
        $rows[] = admin_back('admin_force');
        $show('<b>🗑 حذف کانال عضویت</b>' . "\n" . RULE . "\n" .
            'کانال موردنظر را برای حذف انتخاب کنید.', kb($rows));
        return true;
    }

    if ($data === 'force_add') {
        setting_set('forcedraft:' . $uid, '');
        state_set($uid, 'input', 'force_name');
        $show('<b>➕ افزودن کانال</b>' . "\n" . RULE . "\n" .
            'نام نمایشی کانال را ارسال کنید (۲ تا ۴۰ نویسه). این نام روی دکمه‌ی عضویت برای کاربران نمایش داده می‌شود. نمونه: کانال رسمی سیمرغ',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_force')]));
        return true;
    }

    if (preg_match('/^force_delete_(\d+)$/', $data, $mm) === 1) {
        $c = one('SELECT * FROM force_join WHERE id = ?', [(int) $mm[1]]);
        if ($c === null) {
            $show('⚠️ این کانال پیدا نشد.', kb([admin_back('admin_force')]));
            return true;
        }
        $show('<b>🗑 حذف کانال عضویت</b>' . "\n" . RULE . "\n" .
            'کانال <b>' . h((string) ($c['title'] !== '' ? $c['title'] : $c['channel'])) . '</b> (<code>' . h((string) $c['channel']) . '</code>) از عضویت اجباری حذف شود؟',
            kb([[btn('✅ بله، حذف شود', 'force_delok_' . (int) $mm[1], 'danger')], admin_back('admin_force')]));
        return true;
    }

    if (preg_match('/^force_delok_(\d+)$/', $data, $mm) === 1) {
        $st = q('DELETE FROM force_join WHERE id = ?', [(int) $mm[1]]);
        $show($st->rowCount() === 1 ? '✅ کانال حذف شد.' : '⚠️ این کانال پیدا نشد.', kb([admin_back('admin_force')]));
        return true;
    }

    if ($data === 'admin_admins') {
        admin_admins_screen($chat, $old);
        return true;
    }

    if ($data === 'admin_add') {
        state_set($uid, 'input', 'add_admin');
        $show('شناسه‌ی عددی تلگرام کاربر را ارسال کنید. کاربر باید ربات را راه‌اندازی کرده باشد (/start).',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_admins')]));
        return true;
    }

    if (preg_match('/^admin_remove_(\d+)$/', $data, $mm) === 1) {
        $removed = (int) $mm[1];
        if (one('SELECT user_id FROM admins WHERE user_id = ?', [$removed]) === null) {
            admin_admins_screen($chat, $old, '⚠️ این مدیر قبلاً حذف شده است.');
            return true;
        }
        $show('<b>🗑 حذف مدیر</b>' . "\n" . RULE . "\n" .
            'دسترسی مدیریت ' . admin_user_label($removed) . ' حذف شود؟',
            kb([[btn('✅ بله، حذف شود', 'admin_removeok_' . $removed, 'danger')], admin_back('admin_admins')]));
        return true;
    }

    if (preg_match('/^admin_removeok_(\d+)$/', $data, $mm) === 1) {
        $removed = (int) $mm[1];
        $st = q('DELETE FROM admins WHERE user_id = ?', [$removed]);
        if ($st->rowCount() !== 1) {
            admin_admins_screen($chat, $old, '⚠️ این مدیر قبلاً حذف شده است.');
            return true;
        }
        admin_clear_pending($removed);
        send_text($removed, '<b>دسترسی مدیریت شما حذف شد.</b>' . "\n" . RULE . "\n"
            . 'برای اطلاعات بیشتر با مدیر اصلی در ارتباط باشید.');
        admin_admins_screen($chat, $old, '✅ دسترسی مدیر حذف شد.');
        return true;
    }


    if ($data === 'admin_tickets' || preg_match('/^admin_tickets_(\d+)$/', $data, $mm) === 1) {
        $page = isset($mm[1]) ? (int) $mm[1] : 0;
        $totalTickets = (int) scalar("SELECT COUNT(*) FROM tickets WHERE status IN ('open','answered')");
        $pages = max(1, (int) ceil($totalTickets / 15));
        $page = min(max(0, $page), $pages - 1);
        $rows = [];
        $lines = ['<b>🎧 تیکت‌های فعال</b>', 'تعداد کل: <b>' . fa((string) $totalTickets) . '</b>', ''];
        foreach (rows("SELECT * FROM tickets WHERE status IN ('open','answered') ORDER BY id DESC LIMIT 15 OFFSET " . ($page * 15)) as $t) {
            $lines[] = '#' . $t['id'] . ' • کاربر <code>' . $t['user_id'] . '</code> • ' . h(mb_substr((string) $t['message'], 0, 50));
            $rows[] = [btn('💬 پاسخ #' . $t['id'], 'ticket_reply_' . $t['id'], ''),
                btn('🎫 بستن', 'ticket_close_' . $t['id'], '')];
        }
        if ($totalTickets === 0) {
            $lines[] = 'تیکت باز وجود ندارد.';
        }
        $nav = page_row('admin_tickets_', $page, $pages);
        if ($nav !== []) {
            $rows[] = $nav;
        }
        $rows[] = admin_back('admin_support');
        $show(implode("\n", $lines), kb($rows));
        return true;
    }

    if (preg_match('/^ticket_reply_(\d+)$/', $data, $mm) === 1) {
        state_set($uid, 'ticket_reply', $mm[1]);
        $show('پاسخ تیکت #' . $mm[1] . ' را ارسال کنید (متن، عکس یا فایل).',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_support')]));
        return true;
    }

    if (preg_match('/^ticket_close_(\d+)$/', $data, $mm) === 1) {
        $t = one('SELECT * FROM tickets WHERE id = ?', [(int) $mm[1]]);
        if ($t === null || $t['status'] === 'closed') {
            $show('⚠️ این تیکت بسته است یا پیدا نشد.', kb([admin_back('admin_tickets')]));
            return true;
        }
        $show('<b>🎫 بستن تیکت</b>' . "\n" . RULE . "\n" .
            'تیکت <b>#' . (int) $mm[1] . '</b> از کاربر ' . admin_user_label((int) $t['user_id']) . ' بسته شود؟',
            kb([[btn('✅ بله، بسته شود', 'ticket_closeok_' . (int) $mm[1], 'danger')], admin_back('admin_tickets')]));
        return true;
    }

    if (preg_match('/^ticket_closeok_(\d+)$/', $data, $mm) === 1) {
        $t = one('SELECT * FROM tickets WHERE id = ?', [(int) $mm[1]]);
        $st = q("UPDATE tickets SET status = 'closed', updated_at = ? WHERE id = ? AND status <> 'closed'", [now(), (int) $mm[1]]);
        if ($st->rowCount() === 1 && $t !== null) {
            send_text((int) $t['user_id'], 'تیکت <b>#' . $mm[1] . '</b> توسط مدیریت بسته شد.');
            $show('✅ تیکت بسته شد.', kb([admin_back('admin_support')]));
        } else {
            $show('⚠️ این تیکت بسته است یا پیدا نشد.', kb([admin_back('admin_tickets')]));
        }
        return true;
    }

    if ($data === 'admin_broadcast') {
        $show('<b>📣 ارسال همگانی</b>' . "\n\nابتدا دکمه‌ی همراه پیام را انتخاب کنید:", kb([
            [btn('🛍 دکمه‌ی خرید', 'bc_buy', ''), btn('🎁 دکمه‌ی دعوت', 'bc_referral', '')],
            [btn('💰 دکمه‌ی کیف پول', 'bc_wallet', ''), btn('🚫 بدون دکمه', 'bc_none', '')],
            admin_back('admin_store'),
        ]));
        return true;
    }

    if (preg_match('/^bc_(buy|referral|wallet|none)$/', $data, $mm) === 1) {
        state_set($uid, 'broadcast', $mm[1]);
        $show('پیام همگانی را ارسال کنید (متن، عکس، ویدیو یا فایل).' . "\nپیام به همه‌ی کاربران ارسال می‌شود.",
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_store')]));
        return true;
    }

    if ($data === 'admin_colors') {
        $rows = [];
        foreach (COLOR_CATEGORIES as $key => $label) {
            $rows[] = [btn($label . ': ' . COLOR_OPTIONS[color_of($key)], 'color_' . $key, '')];
        }
        $rows[] = admin_back('admin_store');
        $show('<b>🎨 رنگ دکمه‌ها</b>' . "\n" . RULE . "\n" .
            'برای هر بخش رنگ دلخواه را انتخاب کنید. «پیش‌فرض تلگرام» یعنی بدون رنگ خاص.', kb($rows));
        return true;
    }

    if (preg_match('/^color_([a-z]+)$/', $data, $mm) === 1 && isset(COLOR_CATEGORIES[$mm[1]])) {
        $cat = $mm[1];
        $opt = static fn(string $key, string $style): array => btn(COLOR_OPTIONS[$key], 'setcolor_' . $cat . '_' . $key, $style);
        $show('رنگ «' . COLOR_CATEGORIES[$cat] . '»' . "\n" . RULE . "\n" .
            'رنگ فعلی: <b>' . COLOR_OPTIONS[color_of($cat)] . '</b>', kb([
            [$opt('primary', 'primary'), $opt('success', 'success')],
            [$opt('danger', 'danger'), $opt('default', '')],
            admin_back('admin_store'),
        ]));
        return true;
    }

    if (preg_match('/^setcolor_([a-z]+)_(primary|success|danger|default)$/', $data, $mm) === 1
        && isset(COLOR_CATEGORIES[$mm[1]])) {
        setting_set('color_' . $mm[1], $mm[2]);
        $show('✅ رنگ ذخیره شد.', kb([admin_back('admin_store')]));
        return true;
    }

    if ($data === 'admin_layout') {
        $keyboard = menu_style() === 'keyboard';
        $show('<b>⌨️ چیدمان دکمه‌ها</b>' . "\n" . RULE . "\n" .
            '<b>شیشه‌ای:</b> دکمه‌ها زیر پیام قرار می‌گیرند و با هر صفحه تغییر می‌کنند.' . "\n" .
            '<b>کیبورد:</b> دکمه‌ها در بخش پایین صفحه‌ی گفتگو ثابت می‌مانند.' . "\n\n" .
            'حالت فعلی: <b>' . ($keyboard ? 'کیبورد پایین صفحه' : 'شیشه‌ای (زیر پیام)') . '</b>',
            kb([
                [btn('🪟 شیشه‌ای (زیر پیام)', 'layout_inline', $keyboard ? 'primary' : 'success')],
                [btn('⌨️ کیبورد پایین صفحه', 'layout_keyboard', $keyboard ? 'success' : 'primary')],
                admin_back('admin_store'),
            ]));
        return true;
    }

    if ($data === 'layout_inline' || $data === 'layout_keyboard') {
        setting_set('menu_style', $data === 'layout_keyboard' ? 'keyboard' : 'inline');
        $show('✅ چیدمان ذخیره شد. برای مشاهده‌ی تغییر، دستور /start را در ربات ارسال کنید.', kb([admin_back('admin_store')]));
        return true;
    }

    if ($data === 'admin_reports') {
        $chatId = report_chat();
        $created = 0;
        foreach (array_keys(REPORT_TOPICS) as $cat) {
            if (setting_get('report_topic2_' . $cat, '') !== '') {
                $created++;
            }
        }
        $show('<b>📑 مرکز گزارش‌ها</b>' . "\n━━━━━━━━━━━━━━━━━━━━\n" .
            'گروه: ' . ($chatId !== '' ? '<code>' . h($chatId) . '</code>' : 'تنظیم نشده') . "\n" .
            'تاپیک‌های ساخته‌شده: ' . fa((string) $created) . ' از ' . fa((string) count(REPORT_TOPICS)) . "\n\n" .
            'گروه باید <b>سوپرگروه با قابلیت تاپیک</b> باشد و ربات در آن با دسترسی مدیریت تاپیک‌ها، مدیر باشد.',
            kb([
                [btn('⚙️ تنظیم گروه گزارش', 'report_set', '')],
                [btn('🧩 ساخت یا بازسازی تاپیک‌ها', 'report_create', ''), btn('♻️ بازنشانی تاپیک‌ها', 'report_reset', '')],
                [btn('🗑 حذف تاپیک‌های قدیمی', 'reports_oldclean', '')],
                admin_back('admin_store'),
            ]));
        return true;
    }

    if ($data === 'report_set') {
        state_set($uid, 'input', 'report_chat');
        $show('شناسه‌ی عددی سوپرگروه را ارسال کنید. نمونه: -1001234567890',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_reports')]));
        return true;
    }

    if ($data === 'report_create') {
        if (report_chat() === '') {
            $show('⚠️ ابتدا گروه گزارش را تنظیم کنید.', kb([admin_back('admin_reports')]));
            return true;
        }
        $show('<b>🧩 بازسازی تاپیک‌های گزارش</b>' . "\n" . RULE . "\n" .
            'تاپیک‌های فعلی کنار گذاشته و تاپیک‌های جدید ساخته می‌شوند. آیا تأیید می‌کنید؟',
            kb([[btn('✅ بله، بازسازی شود', 'report_createok', 'danger')], admin_back('admin_reports')]));
        return true;
    }

    if ($data === 'report_createok') {
        if (report_chat() === '') {
            $show('⚠️ ابتدا گروه گزارش را تنظیم کنید.', kb([admin_back('admin_reports')]));
            return true;
        }
        foreach (array_keys(REPORT_TOPICS) as $cat) {
            setting_set('report_topic2_' . $cat, '');
            ensure_topic($cat);
        }
        $show('✅ تاپیک‌ها ساخته شدند.', kb([admin_back('admin_reports')]));
        return true;
    }

    if ($data === 'report_reset') {
        $show('<b>♻️ بازنشانی تنظیمات گزارش</b>' . "\n" . RULE . "\n" .
            'گروه گزارش و تاپیک‌های ثبت‌شده پاک می‌شوند. آیا تأیید می‌کنید؟',
            kb([[btn('✅ بله، بازنشانی شود', 'report_resetok', 'danger')], admin_back('admin_reports')]));
        return true;
    }

    if ($data === 'report_resetok') {
        foreach (array_keys(REPORT_TOPICS) as $cat) {
            setting_set('report_topic2_' . $cat, '');
        }
        setting_set('report_chat_id', '');
        $show('✅ تنظیمات گزارش پاک شد.', kb([admin_back('admin_reports')]));
        return true;
    }

    if ($data === 'admin_store') {
        $welcome = setting_get('welcome_text', '');
        $show('<b>⚙️ تنظیمات فروشگاه</b>' . "\n" . RULE . "\n" .
            'نام فروشگاه: <b>' . h(store_name()) . '</b>' . "\n" .
            'مبلغ هر دعوت: <b>' . money(referral_reward()) . ' تومان</b>' . "\n" .
            'متن خوش‌آمد: ' . ($welcome !== '' ? 'سفارشی' : 'پیش‌فرض'),
            kb(array_values(array_filter([
                [btn('🎁 مبلغ هر دعوت', 'referral_set', '')],
                [btn('⌨️ چیدمان دکمه‌ها', 'admin_layout', ''), btn('🎨 رنگ دکمه‌ها', 'admin_colors', '')],
                array_values(array_filter([
                    btn('📑 مرکز گزارش‌ها', 'admin_reports', ''),
                    admin_is_owner($uid) ? btn('👑 مدیران و دسترسی', 'admin_admins', '') : null,
                ])),
                [btn('📣 ارسال همگانی', 'admin_broadcast', ''), btn('📢 عضویت اجباری', 'admin_force', '')],
                admin_is_owner($uid) ? [btn('🔄 به‌روزرسانی ربات', 'upd_status', '')] : [],
                [btn('🩺 وضعیت سیستم', 'sys_status', '')],
                admin_is_owner($uid) ? [btn('📦 پشتیبان‌گیری', 'admin_backup', '')] : [],
                [btn('✏️ ویرایش متن‌های ربات', 'admin_texts', '')],
                [admin_back('admin_home')],
            ], static fn(array $row): bool => $row !== []))));
        return true;
    }

    if ($data === 'referral_set') {
        state_set($uid, 'input', 'referral_reward');
        $show('<b>🎁 مبلغ هر دعوت</b>' . "\n" . RULE . "\n" .
            'مبلغ پاداش هر دعوت موفق را به تومان ارسال کنید. نمونه: ۱۰٬۰۰۰',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], [admin_back('admin_store')]]));
        return true;
    }

    if ($data === 'admin_welcome') {
        state_set($uid, 'input', 'welcome');
        $show('<b>👋 متن خوش‌آمد</b>' . "\n" . RULE . "\n" .
            'متن جدید را ارسال کنید. برای نام کاربر از {name} و برای نام فروشگاه از {store} استفاده کنید.' . "\n" .
            'برای بازگشت به متن پیش‌فرض، عبارت «پیش‌فرض» را ارسال کنید.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_store')]));
        return true;
    }

    if ($data === 'admin_labels') {
        $rows = [];
        foreach (MENU_LABELS as $key => $default) {
            $rows[] = [btn(label_of($key), 'label_' . $key, '')];
        }
        $rows[] = admin_back('admin_texts');
        $show('<b>🔤 متن دکمه‌های منو</b>' . "\n" . RULE . "\n" .
            'دکمه‌ی موردنظر را انتخاب کنید تا متن آن تغییر کند.', kb($rows));
        return true;
    }

    if (preg_match('/^label_([a-z]+)$/', $data, $mm) === 1 && isset(MENU_LABELS[$mm[1]])) {
        state_set($uid, 'input', 'label:' . $mm[1]);
        $show('<b>' . h(MENU_LABELS[$mm[1]]) . '</b>' . "\n" . RULE . "\n" .
            'متن جدید دکمه را ارسال کنید (۲ تا ۳۲ نویسه). برای بازگشت به حالت پیش‌فرض، «پیش‌فرض» را ارسال کنید.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_labels')]));
        return true;
    }

    if ($data === 'store_name') {
        state_set($uid, 'input', 'store_name');
        $show('نام جدید فروشگاه را ارسال کنید (۲ تا ۴۰ نویسه).',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_texts')]));
        return true;
    }

    // تأیید/رد از دکمه‌های پیام‌های مدیران یا صفحه‌ی در انتظار بررسی
    if (preg_match('/^wallet_approve_(.+)$/', $data, $mm) === 1) {
        $charge = one('SELECT user_id FROM wallet_charges WHERE id = ?', [$mm[1]]);
        $done = approve_charge($mm[1]);
        if ($done && $charge !== null) {
            card_set_status($chat, $old, '✅ تأییدشده', (int) $charge['user_id']);
        }
        send_text($chat, $done ? '✅ شارژ تأیید و به کیف پول کاربر اضافه شد.' : '⚠️ این درخواست قبلاً بررسی شده است.',
            kb([admin_back('admin_pending')]));
        return true;
    }

    if (preg_match('/^wallet_reject_(?!ok_)(.+)$/', $data, $mm) === 1) {
        $charge = one('SELECT * FROM wallet_charges WHERE id = ?', [$mm[1]]);
        if ($charge === null || !in_array((string) $charge['status'], ['waiting', 'waiting_admin'], true)) {
            send_text($chat, '⚠️ این درخواست قبلاً بررسی شده است.', kb([admin_back('admin_pending')]));
            return true;
        }
        send_text($chat, '<b>❌ رد شارژ کیف پول</b>' . "\n" . RULE . "\n" .
            'شارژ <b>' . money($charge['amount']) . ' تومان</b> از کاربر ' . admin_user_label((int) $charge['user_id']) . ' رد شود؟',
            kb([[btn('✅ بله، رد شود', 'wallet_reject_ok_' . $mm[1], 'danger')],
                [btn('✖️ انصراف', 'admin_pending', '')]]));
        return true;
    }

    if (preg_match('/^wallet_reject_ok_(.+)$/', $data, $mm) === 1) {
        $charge = one('SELECT user_id FROM wallet_charges WHERE id = ?', [$mm[1]]);
        $done = reject_charge($mm[1]);
        if ($done && $charge !== null) {
            card_set_status($chat, $old, '❌ ردشده', (int) $charge['user_id']);
        }
        send_text($chat, $done ? '❌ شارژ رد شد.' : '⚠️ این درخواست قبلاً بررسی شده است.',
            kb([admin_back('admin_pending')]));
        return true;
    }

    if (preg_match('/^order_reply_(.+)$/', $data, $mm) === 1) {
        $pending = one('SELECT * FROM orders WHERE id = ?', [$mm[1]]);
        if ($pending === null || !in_array($pending['status'],
            ['waiting_admin', 'waiting_panel_details', 'pg_error', 'nx_error', 'username_taken'], true)) {
            send_text($chat, '⚠️ این سفارش در وضعیت قابل تحویل نیست.', kb([admin_back('admin_pending')]));
            return true;
        }
        if ((string) $pending['status'] === 'username_taken') {
            // ساخت نماینده فقط از وضعیت صف تحویل شروع می‌شود؛ اگر نام باز هم گرفته باشد،
            // تحویل سفارش را به وضعیت «نام گرفته شده» برمی‌گرداند و به مشتری خبر می‌دهد.
            $st = q("UPDATE orders SET status = 'waiting_panel_details'
                     WHERE id = ? AND status = 'username_taken'", [$mm[1]]);
            if ($st->rowCount() !== 1) {
                send_text($chat, '⚠️ وضعیت این سفارش تغییر کرده است؛ آن را در «در انتظار بررسی» دوباره ببینید.',
                    kb([admin_back('admin_pending')]));
                return true;
            }
        }
        // همان مسیر تحویل خرید کیف‌پولی/مینی‌اپ: نکسورا / NX، بعد پاسارگارد، بعد موجودی دستی.
        $delivery = deliver_paid_order((string) $pending['id']);
        if ($delivery['delivered']) {
            card_set_status($chat, $old, '✅ تحویل شده', (int) $pending['user_id']);
            send_text($chat, '✅ سفارش تحویل شد و مشخصات برای خریدار ارسال شد.', kb([admin_back('admin_pending')]));
            return true;
        }
        if (!$delivery['manual']) {
            $label = $delivery['kind'] === 'nx' ? 'نکسورا / NX' : 'پاسارگارد';
            card_set_status($chat, $old, '⚠️ خطای ساخت ' . $label . '؛ نیازمند بررسی', (int) $pending['user_id']);
            send_text($chat, '⚠️ نمایندگی ' . $label . ' ساخته نشد. سفارش در «در انتظار بررسی» باقی ماند؛ پس از رفع مشکل دوباره تلاش کنید، نام کاربری را تغییر دهید یا تحویل دستی انجام دهید.'
                . "\n" . h((string) $delivery['error']),
                kb(array_merge(admin_error_order_rows((string) $pending['id']), [admin_back('admin_pending')])));
            return true;
        }
        // موجودی دستی آماده نیست؛ مشخصات را مدیر دستی ارسال می‌کند.
        state_set($uid, 'order_reply', $mm[1]);
        admin_touch_state($uid);
        $show('اطلاعات پنل را برای کاربر ارسال کنید (متن یا فایل).',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_pending')]));
        return true;
    }

    // تغییر نام کاربری سفارش خطادار توسط مدیر؛ نام فعلی پیش از تغییر نشان داده می‌شود.
    if (preg_match('/^order_rename_(.+)$/', $data, $mm) === 1) {
        $order = one('SELECT * FROM orders WHERE id = ?', [$mm[1]]);
        if ($order === null || in_array((string) $order['status'], ['completed', 'rejected', 'cancelled'], true)) {
            send_text($chat, '⚠️ نام کاربری این سفارش دیگر تغییر نمی‌کند.', kb([admin_back('admin_pending')]));
            return true;
        }
        $current = trim((string) ($order['chosen_username'] ?? ''));
        if ($current === '') {
            $reseller = one('SELECT username FROM nx_resellers WHERE order_id = ?', [$mm[1]])
                ?? one('SELECT username FROM pg_resellers WHERE order_id = ?', [$mm[1]]);
            $current = trim((string) ($reseller['username'] ?? ''));
        }
        state_set($uid, 'input', 'order_rename:' . $mm[1]);
        admin_touch_state($uid);
        $show('<b>✏️ تغییر نام کاربری سفارش</b>' . "\n" . RULE . "\n"
            . 'شماره سفارش: <code>' . h((string) $order['id']) . '</code>' . "\n"
            . 'وضعیت: <b>' . admin_order_status_label((string) $order['status']) . '</b>' . "\n"
            . 'نام کاربری فعلی: ' . ($current !== '' ? '<code>' . h($current) . '</code>'
                : 'ثبت نشده است (هنگام ساخت، نام تصادفی ساخته می‌شود)') . "\n\n"
            . 'نام کاربری تازه را بفرستید. نام باید ۳ تا ۳۴ نویسه، با حرف انگلیسی شروع شود و فقط حرف و عدد انگلیسی و _ و - و . داشته باشد.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_pending')]));
        return true;
    }

    // تحویل دستی سفارش خطادار: همان حالت ارسال مشخصات توسط مدیر فعال می‌شود.
    if (preg_match('/^order_manual_(.+)$/', $data, $mm) === 1) {
        $order = one('SELECT * FROM orders WHERE id = ?', [$mm[1]]);
        if ($order === null || !in_array((string) $order['status'],
            ['waiting_admin', 'waiting_panel_details', 'pg_error', 'nx_error', 'username_taken'], true)) {
            send_text($chat, '⚠️ این سفارش در وضعیت قابل تحویل دستی نیست.', kb([admin_back('admin_pending')]));
            return true;
        }
        state_set($uid, 'order_reply', $mm[1]);
        admin_touch_state($uid);
        $chosen = trim((string) ($order['chosen_username'] ?? ''));
        $show('<b>🖐 تحویل دستی سفارش</b>' . "\n" . RULE . "\n"
            . 'شماره سفارش: <code>' . h((string) $order['id']) . '</code>' . "\n"
            . ($chosen !== '' ? 'نام کاربری انتخابی مشتری: <code>' . h($chosen) . '</code>' . "\n" : '')
            . 'مشخصات پنل را برای خریدار ارسال کنید (متن یا فایل)؛ سفارش پس از ارسال تکمیل می‌شود.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_pending')]));
        return true;
    }

    if (preg_match('/^order_reject_(?!ok_)(.+)$/', $data, $mm) === 1) {
        $order = one('SELECT * FROM orders WHERE id = ?', [$mm[1]]);
        if ($order === null || in_array((string) $order['status'], ['completed', 'rejected', 'cancelled'], true)) {
            send_text($chat, '⚠️ وضعیت این سفارش قبلاً مشخص شده است.', kb([admin_back('admin_pending')]));
            return true;
        }
        $isError = in_array((string) $order['status'], ['nx_error', 'pg_error', 'username_taken'], true);
        send_text($chat, '<b>' . ($isError ? '💸 بازگشت وجه سفارش' : '❌ رد سفارش') . '</b>' . "\n" . RULE . "\n" .
            'سفارش <code>' . h((string) $order['id']) . '</code> به مبلغ <b>' . money($order['amount']) . ' تومان</b> از کاربر '
            . admin_user_label((int) $order['user_id']) . ' رد شود؟'
            . ((string) $order['payment_method'] === 'wallet'
                ? "\n" . 'مبلغ پرداختی به کیف پول مشتری برمی‌گردد.'
                : "\n" . 'پرداخت کارت‌به‌کارت بوده است؛ بازگشت وجه به کارت مشتری را خودتان انجام دهید.'),
            kb([[btn($isError ? '✅ بله، وجه برگردد' : '✅ بله، رد شود', 'order_reject_ok_' . $mm[1], 'danger')],
                [btn('✖️ انصراف', 'admin_pending', '')]]));
        return true;
    }

    if (preg_match('/^order_reject_ok_(.+)$/', $data, $mm) === 1) {
        $order = one('SELECT user_id FROM orders WHERE id = ?', [$mm[1]]);
        $done = reject_order($mm[1]);
        if ($done && $order !== null) {
            card_set_status($chat, $old, '❌ ردشده', (int) $order['user_id']);
        }
        send_text($chat, $done ? '❌ سفارش رد شد.' : '⚠️ وضعیت این سفارش قبلاً مشخص شده است.',
            kb([admin_back('admin_pending')]));
        return true;
    }

    if (preg_match('/^test_reply_(.+)$/', $data, $mm) === 1) {
        state_set($uid, 'test_reply', $mm[1]);
        admin_touch_state($uid);
        $show('متن یا فایل تست را ارسال کنید.', kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_home')]));
        return true;
    }

    if (preg_match('/^test_reject_(?!ok_)(.+)$/', $data, $mm) === 1) {
        $req = one("SELECT * FROM test_requests WHERE id = ? AND status = 'waiting'", [$mm[1]]);
        if ($req === null) {
            $show('⚠️ این درخواست دیگر فعال نیست.', kb([admin_back('admin_home')]));
            return true;
        }
        $show('<b>❌ رد درخواست تست</b>' . "\n" . RULE . "\n" .
            'درخواست تست کاربر ' . admin_user_label((int) $req['user_id']) . ' رد شود؟',
            kb([[btn('✅ بله، رد شود', 'test_reject_ok_' . $mm[1], 'danger')], admin_back('admin_home')]));
        return true;
    }

    if (preg_match('/^test_reject_ok_(.+)$/', $data, $mm) === 1) {
        $req = one("SELECT * FROM test_requests WHERE id = ? AND status = 'waiting'", [$mm[1]]);
        $st = q("UPDATE test_requests SET status = 'rejected' WHERE id = ? AND status = 'waiting'", [$mm[1]]);
        if ($st->rowCount() === 1 && $req !== null) {
            send_text((int) $req['user_id'], 'درخواست تست رایگان شما تأیید نشد.');
            $show('❌ درخواست تست رد شد.', kb([admin_back('admin_home')]));
        } else {
            $show('⚠️ این درخواست دیگر فعال نیست.', kb([admin_back('admin_home')]));
        }
        return true;
    }

    if ($data === 'admin_support') {
        $open = (int) scalar("SELECT COUNT(*) FROM tickets WHERE status IN ('open','answered')");
        $tests = (int) scalar("SELECT COUNT(*) FROM test_requests WHERE status = 'waiting'");
        $show('<b>🎧 پشتیبانی و تست</b>' . "\n" . RULE . "\n" .
            'تیکت‌های باز: <b>' . $open . '</b>' . "\n" .
            'درخواست‌های تست در انتظار: <b>' . $tests . '</b>' . "\n" .
            'سقف تست هر کاربر: <b>' . test_limit() . '</b>',
            kb(array_values(array_filter([
                [btn('🎫 تیکت‌ها', 'admin_tickets', ''), btn('🎁 تست رایگان', 'admin_test', '')],
                [btn('👥 مدیریت کاربران', 'admin_users', '')],
                admin_role($uid) === 'full' ? [btn('⚙️ وضعیت قابلیت‌های ربات', 'feat_menu', '')] : [],
                admin_role($uid) === 'full' ? [btn('🌐 فعال‌سازی پنل وب', 'web_panel', '')] : [],
                [admin_back('admin_home')],
            ], static fn(array $row): bool => $row !== []))));
        return true;
    }

    if ($data === 'admin_shop') {
        $products = (int) scalar('SELECT COUNT(*) FROM products');
        $channels = (int) scalar('SELECT COUNT(*) FROM force_join');
        $waiting = (int) scalar("SELECT COUNT(*) FROM orders WHERE status IN ('waiting_admin','waiting_panel_details','nx_error','pg_error','username_taken')");
        $show('<b>🛍 فروشگاه و سفارش</b>' . "\n" . RULE . "\n" .
            'محصولات: <b>' . $products . '</b>' . "\n" .
            'سفارش‌های در انتظار: <b>' . $waiting . '</b>' . "\n" .
            'کانال‌های عضویت اجباری: <b>' . $channels . '</b>',
            kb([
                [btn('📦 پلن‌ها', 'admin_products', ''), btn('⏳ سفارش‌های در انتظار', 'admin_pending', '')],
                [btn('🧾 همه‌ی سفارش‌ها', 'admin_orders', ''), btn('🏷 کدهای تخفیف', 'admin_discounts', '')],
                [btn('📅 دسته‌بندی‌ها', 'admin_plans', '')],
                [admin_back('admin_home')],
            ]));
        return true;
    }

    if (preg_match('/^user_block_(\d+)$/', $data, $mm) === 1) {
        $target = (int) $mm[1];
        if ($target === (int) cfg('admin_id') || is_admin($target)) {
            $show('⚠️ مدیر اصلی و مدیران ربات قابل مسدود کردن نیستند.', kb([[admin_back('user_' . $target)]]));
            return true;
        }
        if (get_user($target) === null) {
            $show('⚠️ کاربر پیدا نشد.', kb([admin_back_users($uid)]));
            return true;
        }
        $show('<b>🚫 مسدود کردن کاربر</b>' . "\n" . RULE . "\n" .
            'کاربر ' . admin_user_label($target) . ' مسدود شود؟',
            kb([[btn('✅ بله، مسدود شود', 'user_blockok_' . $target, 'danger')], admin_back('user_' . $target)]));
        return true;
    }

    if (preg_match('/^user_blockok_(\d+)$/', $data, $mm) === 1) {
        $target = (int) $mm[1];
        if ($target === (int) cfg('admin_id') || is_admin($target)) {
            $show('⚠️ مدیر اصلی و مدیران ربات قابل مسدود کردن نیستند.', kb([[admin_back('user_' . $target)]]));
            return true;
        }
        $st = q('UPDATE users SET blocked = 1 WHERE user_id = ?', [$target]);
        $show($st->rowCount() === 1 || get_user($target) !== null ? '🚫 کاربر مسدود شد.' : '⚠️ کاربر پیدا نشد.',
            kb([[admin_back('user_' . $target)]]));
        return true;
    }

    if (preg_match('/^user_unblock_(\d+)$/', $data, $mm) === 1) {
        $st = q('UPDATE users SET blocked = 0 WHERE user_id = ?', [(int) $mm[1]]);
        if ($st->rowCount() === 1 || get_user((int) $mm[1]) !== null) {
            send_text((int) $mm[1], 'دسترسی شما به ربات دوباره فعال شد.');
            $show('✅ مسدودی کاربر برداشته شد.', kb([[admin_back('user_' . (int) $mm[1])]]));
        } else {
            $show('⚠️ کاربر پیدا نشد.', kb([admin_back_users($uid)]));
        }
        return true;
    }

    if (preg_match('/^role_(\d+)_(full|finance|support)_([a-f0-9]{16})$/', $data, $mm) === 1) {
        $aid = (int) $mm[1];
        $pending = state_get($uid, 'role_pending');
        if (!admin_consume_token($uid, 'role_pending', $mm[3]) || explode('|', $pending)[1] !== (string) $aid) {
            $show('⚠️ این دکمه دیگر معتبر نیست. لطفاً از بخش مدیران دوباره شروع کنید.', kb([[admin_back('admin_admins')]]));
            return true;
        }
        $target = get_user($aid);
        if ($aid === (int) cfg('admin_id') || $target === null || (int) $target['blocked'] === 1) {
            $show('⚠️ این کاربر نمی‌تواند مدیر شود.', kb([[admin_back('admin_admins')]]));
            return true;
        }
        q('INSERT INTO admins (user_id, added_at, role) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE role = VALUES(role)',
            [$aid, now(), $mm[2]]);
        admin_clear_pending($aid);
        send_text($aid, 'دسترسی مدیریت برای شما فعال شد.');
        send_report('users', report_card('🛡', 'مدیر جدید اضافه شد', [report_user_line($aid), 'سطح دسترسی: <b>' . h(admin_role_label($mm[2])) . '</b>']), null, report_markup($aid));
        $show('✅ مدیر ' . admin_user_label($aid) . ' با سطح دسترسی تعیین‌شده اضافه شد.', kb([[admin_back('admin_admins')]]));
        return true;
    }

    if (preg_match('/^umsg_(yes|no)_([a-f0-9]{16})$/', $data, $mm) === 1) {
        $pending = setting_get('umsgp:' . $uid, '');
        $parts = explode('|', $pending);
        $ts = (int) state_get($uid, '__ts');
        setting_set('umsgp:' . $uid, '');
        if (count($parts) !== 3 || !hash_equals((string) $parts[2], $mm[2])
            || ($ts > 0 && time() - $ts > ADMIN_STATE_TTL)) {
            $show('⚠️ پیام معلقی وجود ندارد یا این دکمه قدیمی است.', kb([[admin_back('admin_home')]]));
            return true;
        }
        $target = (int) $parts[0];
        $msgId = (int) $parts[1];
        $markup = $mm[1] === 'yes' ? kb([[btn('↩️ پاسخ به پیام', 'ureply_' . $uid, '')]]) : null;
        $copied = copy_message($target, $chat, $msgId, $markup);
        $show(empty($copied['ok'])
            ? '⚠️ پیام برای کاربر ارسال نشد؛ لطفاً دوباره تلاش کنید.'
            : ($mm[1] === 'yes' ? '✅ پیام با امکان پاسخ برای کاربر ارسال شد.' : '✅ پیام برای کاربر (بدون امکان پاسخ) ارسال شد.'),
            kb([[admin_back('user_' . $target)]]));
        return true;
    }

    if ($data === 'admin_panels') {
        clear_states($uid);
        $rows = [];
        foreach (pg_panels_all() as $p) {
            $rows[] = [btn(((int) $p['enabled'] === 1 ? '🟢 ' : '⚪️ ') . (string) $p['name'] . ' — پاسارگارد', 'pgp_view_' . (int) $p['id'], '')];
        }
        foreach (nx_panels() as $p) {
            $rows[] = [btn(((int) $p['enabled'] === 1 ? '🟢 ' : '⚪️ ') . (string) $p['name'] . ' — نکسورا / NX', 'nxp_view_' . (int) $p['id'], '')];
        }
        $stockTotal = (int) scalar('SELECT COUNT(*) FROM panel_stock');
        foreach (rows('SELECT id, name, title FROM panel_stock ORDER BY id DESC LIMIT 20') as $m) {
            $rows[] = [btn(stock_label($m), 'stock_view_' . (int) $m['id'], '')];
        }
        if ($stockTotal > 20) {
            $rows[] = [btn('📋 همه‌ی پنل‌های دستی (' . fa((string) $stockTotal) . ')', 'stock_list_0', '')];
        }
        $conflicts = trim((string) setting_get('panel_migration_conflicts', ''));
        $show('<b>🛠 مدیریت پنل‌ها</b>' . "\n" . RULE . "\n" .
            ($conflicts !== ''
                ? '⚠️ محصول‌های شماره‌ی ' . h($conflicts) . ' قبلاً هر دو تحویل پاسارگارد و نکسورا / NX را فعال داشتند؛ '
                    . 'تحویل پاسارگاردشان خاموش و تأیید دستی روشن شد. لطفاً منبع تحویل هرکدام را از بخش فروشگاه تعیین کنید.' . "\n\n"
                : '') .
            ($rows === [] ? 'هنوز پنلی ثبت نشده است.' : 'پنل‌های ثبت‌شده:'),
            kb(array_merge($rows, [[btn('➕ افزودن پنل', 'stock_add', 'success')], admin_back('admin_home')])));
        return true;
    }

    if (preg_match('/^pgp_(view|test|toggle|delask|delyes|rename|url|user|pass)_(\d+)$/', $data, $mm) === 1) {
        $op = $mm[1];
        $pid = (int) $mm[2];
        $p = pg_panel_by_id($pid);
        if ($p === null) {
            $show('⚠️ این پنل پیدا نشد یا قبلاً حذف شده است.', kb([admin_back('admin_panels')]));
            return true;
        }
        $name = h((string) $p['name']);
        switch ($op) {
            case 'view':
                clear_states($uid);
                $show(pgp_view_text($p), pgp_view_kb($p));
                return true;
            case 'test':
                $r = pg_test_panel($pid);
                $p = pg_panel_by_id($pid);
                $show(($r['ok'] ? '✅ اتصال به پنل برقرار است.' : '❌ ' . h((string) $r['error'])) . "\n\n" .
                    pgp_view_text($p), pgp_view_kb($p));
                return true;
            case 'toggle':
                pg_toggle_panel($pid);
                audit_log_write($uid, 'pg_panel_toggle', 'pg_panel:' . $pid);
                $p = pg_panel_by_id($pid);
                $show(pgp_view_text($p), pgp_view_kb($p));
                return true;
            case 'delask':
                $show('⚠️ <b>حذف پنل «' . $name . '»</b>' . "\n" . RULE . "\n" .
                    'پلن‌های متصل به این پنل: <b>' . pg_panel_product_count($pid) . '</b>' . "\n" .
                    'نماینده‌های ساخته‌شده روی این پنل: <b>' . pg_panel_reseller_count($pid) . '</b>' . "\n\n" .
                    'با حذف پنل، فروش خودکار پلن‌های متصل خاموش می‌شود و نماینده‌های قبلی روی خود پنل باقی می‌مانند، '
                    . 'اما ربات دیگر نمی‌تواند آن‌ها را مدیریت کند. این کار قابل بازگشت نیست.',
                    kb([
                        [btn('✅ بله، حذف شود', 'pgp_delyes_' . $pid, 'danger')],
                        [btn('✖️ انصراف', 'pgp_view_' . $pid, '')],
                    ]));
                return true;
            case 'delyes':
                pg_delete_panel($pid);
                audit_log_write($uid, 'pg_panel_delete', 'pg_panel:' . $pid, (string) $p['name']);
                $show('🗑 پنل «' . $name . '» حذف شد.', kb([admin_back('admin_panels')]));
                return true;
            case 'rename':
                state_set($uid, 'input', 'pgpanel_name:' . $pid);
                $show('✏️ <b>ویرایش نام پنل</b>' . "\n" . RULE . "\n" . 'نام جدید را ارسال کنید. (نام فعلی: ' . $name . ')',
                    kb([[btn('✖️ انصراف', 'pgp_view_' . $pid, '')]]));
                return true;
            case 'url':
                state_set($uid, 'input', 'pgpanel_url:' . $pid);
                $show('🔗 <b>ویرایش آدرس پنل</b>' . "\n" . RULE . "\n" .
                    'آدرس جدید را با <b>HTTPS</b> ارسال کنید؛ اتصال با اطلاعات فعلی تست و فقط در صورت موفقیت ذخیره می‌شود.' . "\n" .
                    '(آدرس فعلی: <code>' . h((string) $p['url']) . '</code>)',
                    kb([[btn('✖️ انصراف', 'pgp_view_' . $pid, '')]]));
                return true;
            case 'user':
                state_set($uid, 'input', 'pgpanel_user:' . $pid);
                $show('👤 <b>تعویض نام کاربری مدیر اصلی</b>' . "\n" . RULE . "\n" .
                    'نام کاربری تازه را ارسال کنید؛ پیام شما حذف و اتصال پیش از ذخیره تست می‌شود.',
                    kb([[btn('✖️ انصراف', 'pgp_view_' . $pid, '')]]));
                return true;
            case 'pass':
                state_set($uid, 'input', 'pgpanel_pass:' . $pid);
                $show('🔐 <b>تعویض رمز عبور مدیر اصلی</b>' . "\n" . RULE . "\n" .
                    'رمز تازه را ارسال کنید؛ پیام شما بلافاصله حذف و اتصال پیش از ذخیره تست می‌شود.',
                    kb([[btn('✖️ انصراف', 'pgp_view_' . $pid, '')]]));
                return true;
        }
        return true;
    }

    if (preg_match('/^nxp_(view|test|toggle|delask|delyes|rename|url|token)_(\d+)$/', $data, $mm) === 1) {
        $op = $mm[1];
        $pid = (int) $mm[2];
        $p = nx_panel($pid);
        if ($p === null) {
            $show('⚠️ این پنل پیدا نشد یا قبلاً حذف شده است.', kb([admin_back('admin_panels')]));
            return true;
        }
        $name = h((string) $p['name']);
        switch ($op) {
            case 'view':
                clear_states($uid);
                $show(nxp_status_block($p) . "\n\n" . nxp_view_text($p), nxp_view_kb($p));
                return true;
            case 'test':
                $r = nx_panel_test($p);
                $p = nx_panel($pid);
                $show(($r['ok'] ? '✅ اتصال به پنل برقرار است.' : '❌ ' . h($r['error'])) . "\n\n" .
                    nxp_status_block($p) . "\n\n" . nxp_view_text($p), nxp_view_kb($p));
                return true;
            case 'toggle':
                nx_toggle_panel($pid);
                audit_log_write($uid, 'nx_panel_toggle', 'nx_panel:' . $pid);
                $p = nx_panel($pid);
                $show(nxp_view_text($p), nxp_view_kb($p));
                return true;
            case 'delask':
                $show('⚠️ <b>حذف پنل «' . $name . '»</b>' . "\n" . RULE . "\n" .
                    'پلن‌های متصل به این پنل: <b>' . nx_panel_product_count($pid) . '</b>' . "\n" .
                    'نماینده‌های ساخته‌شده روی این پنل: <b>' . nx_panel_reseller_count($pid) . '</b>' . "\n\n" .
                    'با حذف پنل، فروش پلن‌های متصل غیرفعال می‌شود و نماینده‌های قبلی روی خود پنل باقی می‌مانند، '
                    . 'اما ربات دیگر نمی‌تواند آن‌ها را مدیریت کند. این کار قابل بازگشت نیست.',
                    kb([
                        [btn('✅ بله، حذف شود', 'nxp_delyes_' . $pid, 'danger')],
                        [btn('✖️ انصراف', 'nxp_view_' . $pid, '')],
                    ]));
                return true;
            case 'delyes':
                nx_delete_panel($pid);
                audit_log_write($uid, 'nx_panel_delete', 'nx_panel:' . $pid, (string) $p['name']);
                $show('🗑 پنل «' . $name . '» حذف شد.', kb([admin_back('admin_panels')]));
                return true;
            case 'rename':
                state_set($uid, 'input', 'nxp_name:' . $pid);
                $show('✏️ <b>ویرایش نام پنل</b>' . "\n" . RULE . "\n" .
                    'نام جدید را ارسال کنید. (نام فعلی: ' . $name . ')',
                    kb([[btn('✖️ انصراف', 'nxp_view_' . $pid, '')]]));
                return true;
            case 'token':
                state_set($uid, 'input', 'nxp_token:' . $pid);
                $show('🔑 <b>تعویض توکن پنل</b>' . "\n" . RULE . "\n" .
                    'توکن API تازه‌ی حساب مدیر اصلی را ارسال کنید؛ پیام شما بلافاصله حذف و توکن پیش از ذخیره تست می‌شود.',
                    kb([[btn('✖️ انصراف', 'nxp_view_' . $pid, '')]]));
                return true;
            case 'url':
                state_set($uid, 'input', 'nxp_url:' . $pid);
                $show('🔗 <b>ویرایش آدرس پنل</b>' . "\n" . RULE . "\n" .
                    'آدرس جدید را با <b>https</b> ارسال کنید. (آدرس فعلی: <code>' . h((string) $p['url']) . '</code>)',
                    kb([[btn('✖️ انصراف', 'nxp_view_' . $pid, '')]]));
                return true;
        }
        return true;
    }

    if ($data === 'feat_bot') {
        $on = feature_on('bot_enabled');
        $show('<b>' . ($on ? '⏸ غیرفعال کردن ربات' : '▶️ فعال کردن ربات') . '</b>' . "\n" . RULE . "\n" .
            ($on ? 'ربات برای کاربران غیرفعال می‌شود. آیا تأیید می‌کنید؟' : 'ربات برای کاربران فعال می‌شود. آیا تأیید می‌کنید؟'),
            kb([[btn('✅ بله، تأیید می‌کنم', 'feat_botok', 'danger')], admin_back('feat_menu')]));
        return true;
    }
    if ($data === 'feat_botok') {
        setting_set('bot_enabled', feature_on('bot_enabled') ? '0' : '1');
        $data = 'feat_menu';
    }
    if ($data === 'feat_rules') {
        setting_set('rules_enabled', feature_on('rules_enabled') ? '0' : '1');
        $data = 'feat_menu';
    }
    if (preg_match('/^feat_pmode_(off|iran|all)$/', $data, $mm) === 1) {
        setting_set('phone_mode', $mm[1]);
        $data = 'feat_phone';
    }
    if ($data === 'feat_phone') {
        $show(feat_phone_text(), feat_phone_kb());
        return true;
    }
    if ($data === 'feat_menu') {
        $show(feat_menu_text(), feat_menu_kb());
        return true;
    }

    if ($data === 'web_panel') {
        clear_states($uid);
        $show(web_panel_text(), web_panel_kb());
        return true;
    }
    if ($data === 'web_gen') {
        $show('<b>🔑 تغییر رمز پنل وب</b>' . "\n" . RULE . "\n" .
            'با تغییر رمز، رمز قبلی و نشست‌های فعال باطل می‌شوند. آیا تأیید می‌کنید؟',
            kb([[btn('✅ بله، رمز تغییر کند', 'web_genok', 'danger')], admin_back('web_panel')]));
        return true;
    }
    if ($data === 'web_genok') {
        $c = web_new_credentials($uid);
        $show(web_credentials_text($c['url'], $c['user'], $c['password']),
            kb([
                [btn('🔑 تغییر رمز', 'web_gen', 'success')],
                admin_back('admin_support'),
            ]));
        return true;
    }

    if ($data === 'nx_wiz_token') {
        $p = wiz_nx_retry_token($uid);
        $show($p['text'], $p['kb']);
        return true;
    }

    if ($data === 'pg_wizard' || $data === 'nx_wizard') {
        $kind = $data === 'pg_wizard' ? 'pg' : 'nx';
        $p = wiz_start($uid, $kind);
        $show($p['text'], $p['kb']);
        return true;
    }

    if ($data === 'pg_setup') {
        $panel = pg_default_panel() ?? (pg_panels_all()[0] ?? null);
        if ($panel !== null) {
            return admin_callback('pgp_view_' . (int) $panel['id'], $uid, $chat, $old);
        }
        $show('<b>🛰 پنل پاسارگارد (PasarGuard)</b>' . "\n" . RULE . "\n" .
            'هنوز پنل پاسارگاردی ثبت نشده است.', kb([
            [btn('➕ افزودن پنل پاسارگارد', 'pg_wizard', 'success')],
            admin_back('admin_panels'),
        ]));
        return true;
    }

    if ($data === 'pg_set_url') {
        state_set($uid, 'input', 'pg_url');
        $show('<b>🔗 آدرس پنل</b>' . "\n" . RULE . "\n" .
            'آدرس کامل پنل را با https ارسال کنید. نمونه: <code>https://panel.example.com:8000</code>',
            kb([[btn('✖️ انصراف', 'pg_setup', '')]]));
        return true;
    }

    if ($data === 'pg_set_username') {
        state_set($uid, 'input', 'pg_username');
        $show('نام کاربری مدیر اصلی پاسارگارد را ارسال کنید.', kb([[btn('✖️ انصراف', 'pg_setup', '')]])); return true;
    }
    if ($data === 'pg_set_password') {
        state_set($uid, 'input', 'pg_password');
        $show('رمز عبور مدیر اصلی پاسارگارد را ارسال کنید. پیام ورودی پس از ذخیره حذف می‌شود.', kb([[btn('✖️ انصراف', 'pg_setup', '')]])); return true;
    }

    if ($data === 'pg_test') {
        if (!pg_configured()) {
            $show('<b>⚠️ اتصال کامل نیست</b>' . "\n" . RULE . "\n" .
                'ابتدا آدرس پنل، نام کاربری و رمز مدیر اصلی را ثبت کنید.',
                kb([[btn('⬅️ بازگشت', 'pg_setup', '')]]));
            return true;
        }
        $r = pg_test();
        $status = $r['ok'] ? 'موفق — ' . date('Y-m-d H:i') : 'ناموفق — ' . $r['error'];
        setting_set('pg_status', $status);
        $detail = (string) ($r['detail'] ?? '') !== ''
            ? "\n\n" . '<b>جزئیات پاسخ پنل:</b>' . "\n" . '<code>' . h((string) $r['detail']) . '</code>'
            : '';
        $show($r['ok']
            ? '<b>✅ اتصال به پنل برقرار است</b>' . "\n" . RULE . "\n" . 'آدرس و اطلاعات ورود معتبر هستند.' . $detail
            : '<b>❌ اتصال ناموفق بود</b>' . "\n" . RULE . "\n" . h((string) $r['error']) . $detail,
            kb([[btn('⬅️ بازگشت به پنل پاسارگارد', 'pg_setup', '')]]));
        return true;
    }

    if ($data === 'fin_auto') {
        $show(fin_auto_text(), fin_auto_markup());
        return true;
    }

    if (preg_match('/^fin_auto_set_(\d{1,4})$/', $data, $mm) === 1) {
        if ((int) $mm[1] > 1440) {
            $show('⚠️ مقدار معتبر نیست.', kb([admin_back('fin_auto')]));
            return true;
        }
        setting_set('auto_confirm_min', (string) (int) $mm[1]);
        $show(fin_auto_text(), fin_auto_markup());
        return true;
    }

    if ($data === 'fin_auto_max') {
        state_set($uid, 'input', 'autoconf_max');
        $show('<b>💰 سقف مبلغ تأیید خودکار</b>' . "\n" . RULE . "\n" .
            'سقف فعلی: <b>' . money(auto_confirm_max()) . ' تومان</b>' . "\n" .
            'مبلغ جدید را به تومان ارسال کنید. نمونه: <code>۵۰۰٬۰۰۰</code> (۰ یعنی هیچ مبلغی خودکار تأیید نشود)',
            kb([[btn('✖️ انصراف', 'fin_auto', '')], admin_back('fin_auto')]));
        return true;
    }

    if ($data === 'fin_manual') {
        $list = rows("SELECT id, charge_id, user_id, amount, ref_id, created_at FROM gateway_payments
                      WHERE status = 'manual_review' ORDER BY id DESC LIMIT 10");
        $lines = ['<b>🧾 پرداخت‌های نیازمند بررسی دستی</b>', RULE,
            'این پرداخت‌ها در درگاه موفق بوده‌اند ولی به‌علت تکراری بودن یا وضعیت شارژ، خودکار اعتبار نگرفته‌اند؛ مبلغ را دستی برگردانید یا شارژ کنید.', ''];
        if ($list === []) {
            $lines[] = 'موردی وجود ندارد. ✅';
        }
        foreach ($list as $g) {
            $lines[] = '• کاربر <code>' . (int) $g['user_id'] . '</code> — ' . money((int) $g['amount']) . ' تومان'
                . "\n  شارژ: <code>" . h((string) $g['charge_id']) . '</code>'
                . ($g['ref_id'] ? ' — کد پیگیری: <code>' . h((string) $g['ref_id']) . '</code>' : '')
                . ' — ' . h((string) $g['created_at']);
        }
        $show(implode("\n", $lines), kb([admin_back('admin_finance')]));
        return true;
    }

    if ($data === 'fin_auto_custom') {
        state_set($uid, 'input', 'autoconf');
        $show('<b>✏️ عدد دلخواه</b>' . "\n" . RULE . "\n" .
            'تعداد دقیقه را بین ۱ تا ۱۴۴۰ ارسال کنید. نمونه: <code>۱۵</code>',
            kb([[btn('✖️ انصراف', 'fin_auto', '')], admin_back('fin_auto')]));
        return true;
    }

    if ($data === 'upd_status') {
        $c = upd_check();
        if (!$c['ok']) {
            $text = '<b>🔄 به‌روزرسانی ربات</b>' . "\n" . RULE . "\n" .
                'نسخه‌ی فعلی: <b>' . h(SB_VERSION) . '</b>' . "\n" . h((string) $c['error']);
            $rows = [[btn('🔍 بررسی دوباره', 'upd_status', '')], admin_back('admin_store')];
        } elseif ($c['available']) {
            $notes = trim((string) $c['notes']);
            $snippet = $notes === '' ? '' : "\n\n<b>تغییرات:</b>\n" . h(mb_substr($notes, 0, 600));
            $text = '<b>🔄 به‌روزرسانی ربات</b>' . "\n" . RULE . "\n" .
                'نسخه‌ی فعلی: <b>' . h(SB_VERSION) . '</b>' . "\n" .
                'نسخه‌ی جدید: <b>' . h($c['version']) . '</b>' . $snippet;
            $rows = [[btn('⬇️ نصب نسخه‌ی ' . $c['version'], 'upd_confirm', 'success')],
                [btn('🔍 بررسی دوباره', 'upd_status', '')], admin_back('admin_store')];
        } else {
            $text = '<b>🔄 به‌روزرسانی ربات</b>' . "\n" . RULE . "\n" .
                'نسخه‌ی فعلی: <b>' . h(SB_VERSION) . '</b>' . "\n" . '✅ ربات به‌روز است و نسخه‌ی جدیدی منتشر نشده است.';
            $rows = [[btn('🔍 بررسی دوباره', 'upd_status', '')], admin_back('admin_store')];
        }
        $last = (string) setting_get('update_last', '');
        if ($last !== '') {
            $text .= "\n\n" . 'آخرین به‌روزرسانی: ' . h($last) . ' (از ' . h((string) setting_get('update_from', '')) . ' به ' . h((string) setting_get('update_to', '')) . ')';
        }
        $show($text, kb($rows));
        return true;
    }

    if ($data === 'upd_confirm') {
        $show('<b>⚠️ تأیید نصب</b>' . "\n" . RULE . "\n" .
            'پیش از نصب، از کد فعلی پشتیبان گرفته می‌شود. تنظیمات، پایگاه‌داده و پوشه‌ی storage تغییر نمی‌کنند.' . "\n" .
            'در صورت خطا، همه‌ی تغییرات خودکار برگردانده می‌شوند.',
            kb([[btn('✅ بله، نصب شود', 'upd_apply', 'success')], [btn('✖️ انصراف', 'upd_status', '')]]));
        return true;
    }

    if ($data === 'upd_apply') {
        $r = upd_apply();
        $show(($r['ok'] ? '<b>✅ به‌روزرسانی انجام شد</b>' : '<b>❌ به‌روزرسانی انجام نشد</b>') . "\n" . RULE . "\n" . h((string) $r['message']),
            kb([[btn('🔍 بررسی وضعیت', 'upd_status', '')], admin_back('admin_store')]));
        return true;
    }

    if ($data === 'sys_status') {
        $show(system_status_text(), kb([
            [btn('🔄 بررسی تأیید خودکار همین حالا', 'sys_run', 'success')],
            [btn('🧪 تست اجرای پس‌زمینه', 'sys_ping', '')],
            [btn('♻️ تازه‌سازی', 'sys_status', '')],
            admin_back('admin_store'),
        ]));
        return true;
    }

    if ($data === 'sys_run') {
        if ((int) setting_get('auto_confirm_min', '0') <= 0) {
            $msg = 'تأیید خودکار خاموش است. ابتدا آن را در امور مالی روشن کنید.';
        } else {
            $n = auto_confirm_pass(true);
            setting_set('auto_run_last', now());
            $msg = $n > 0
                ? 'تعداد رسیدهای تأییدشده: <b>' . fa((string) $n) . '</b>'
                : 'رسیدی که موعدش رسیده باشد پیدا نشد.';
        }
        $show('<b>🔄 بررسی انجام شد</b>' . "\n" . RULE . "\n" . $msg,
            kb([[btn('⬅️ بازگشت به وضعیت سیستم', 'sys_status', '')]]));
        return true;
    }

    if ($data === 'sys_ping') {
        $r = self_ping();
        $show($r['ok']
            ? '<b>✅ اجرای پس‌زمینه ممکن است</b>' . "\n" . RULE . "\n" .
              'سایت می‌تواند به خودش درخواست بفرستد (' . fa((string) $r['ms']) . ' میلی‌ثانیه). تأیید خودکار بدون نیاز به پیام کاربر کار می‌کند.'
            : '<b>❌ اجرای پس‌زمینه ممکن نیست</b>' . "\n" . RULE . "\n" . h((string) $r['error']) . "\n\n" .
              'در این حالت تأیید خودکار فقط با cron هر دقیقه دقیق کار می‌کند. دستور آن در امور مالی ← تأیید خودکار رسید نمایش داده می‌شود.',
            kb([[btn('⬅️ بازگشت به وضعیت سیستم', 'sys_status', '')]]));
        return true;
    }

    if ($data === 'stock_add') {
        clear_states($uid);
        setting_set('stockdraft:' . $uid, '');
        $show('<b>➕ افزودن پنل</b>' . "\n" . RULE . "\n" .
            'نوع پنل را انتخاب کنید. برای پاسارگارد و NX، ربات مراحل اتصال را یکی‌یکی از شما می‌پرسد.', kb([
            [btn('🛰 پنل پاسارگارد (PasarGuard)', 'pg_wizard', 'success')],
            [btn('🛰 پنل نکسورا / NX', 'nx_wizard', 'success')],
            [btn('🧾 فروش دستی', 'stock_type_manual', '')],
            admin_back('admin_home'),
        ], false));
        return true;
    }

    if ($data === 'stock_type_manual') {
        state_set($uid, 'input', 'stock_title');
        $show('<b>➕ افزودن پنل فروش دستی</b>' . "\n" . RULE . "\n" .
            'نامی برای این پنل ارسال کنید (۲ تا ۶۰ نویسه).' . "\n" .
            'پنل بلافاصله در «🛠 مدیریت پنل» ساخته می‌شود و آدرس، نام کاربری، رمز و پلن را از همان‌جا تنظیم می‌کنید.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('stock_add')]));
        return true;
    }

    if (preg_match('/^stock_list_(\d+)$/', $data, $mm) === 1) {
        $totalStock = (int) scalar('SELECT COUNT(*) FROM panel_stock');
        $pages = max(1, (int) ceil($totalStock / 8));
        $page = min(max(0, (int) $mm[1]), $pages - 1);
        $items = rows('SELECT s.id, s.name, s.status, p.name AS pname
            FROM panel_stock s LEFT JOIN products p ON p.id = s.product_id ORDER BY s.id DESC LIMIT 8 OFFSET ' . ($page * 8));
        $rows = [];
        foreach ($items as $it) {
            $rows[] = [btn(mb_substr((string) $it['name'], 0, 24) . ' · ' . mb_substr((string) ($it['pname'] ?? 'بدون پلن'), 0, 16) .
                ' · ' . admin_stock_status_label($it), 'stock_view_' . $it['id'], '')];
        }
        if ($items === []) {
            $rows[] = [btn('پنلی ثبت نشده است', 'admin_panels', '')];
        }
        $nav = page_row('stock_list_', $page, $pages);
        if ($nav !== []) {
            $rows[] = $nav;
        }
        $rows[] = admin_back('admin_panels');
        $show('<b>📋 فهرست پنل‌ها</b>' . "\n" . RULE . "\nصفحه‌ی " . fa((string) ($page + 1)) . ' از ' . fa((string) $pages), kb($rows));
        return true;
    }

    if (preg_match('/^stock_view_(\d+)$/', $data, $mm) === 1) {
        $s = one('SELECT s.*, p.name AS pname FROM panel_stock s LEFT JOIN products p ON p.id = s.product_id WHERE s.id = ?', [(int) $mm[1]]);
        if ($s === null) {
            $show('⚠️ این پنل پیدا نشد.', kb([admin_back('admin_panels')]));
            return true;
        }
        $id = (int) $s['id'];
        $available = in_array((string) $s['status'], ['draft', 'available'], true);
        $details = panel_details_html('آدرس پنل: ' . $s['address'] . "\n" . 'نام کاربری: ' . $s['name'] . "\n" . 'رمز عبور: ' . $s['password']);
        $head = '<b>' . h(stock_label($s)) . '</b>' . "\n" .
            'پلن: ' . h((string) ($s['pname'] ?? 'بدون پلن')) . "\n" .
            'وضعیت: <b>' . admin_stock_status_label($s) . '</b>' . "\n" .
            'تاریخ ثبت: ' . h((string) $s['created_at']);
        $tail = '';
        if ((string) $s['status'] === 'sold') {
            $tail = "\n\n" . 'شماره سفارش: <code>' . h((string) $s['order_id']) . '</code>' . "\n" .
                'شناسه‌ی خریدار: <code>' . (int) $s['user_id'] . '</code>';
        }
        $rows = [];
        if ($available) {
            $rows[] = [btn('✏️ تغییر نام پنل', 'stock_rtitle_' . $id, ''), btn('🌐 تغییر آدرس', 'stock_raddr_' . $id, '')];
            $rows[] = [btn('👤 تغییر نام کاربری', 'stock_rename_' . $id, ''), btn('🔑 تغییر رمز', 'stock_rpass_' . $id, '')];
            $rows[] = [btn('📦 تغییر پلن', 'stock_rplan_' . $id, '')];
            $rows[] = [btn('🗑 حذف پنل', 'stock_del_' . $id, 'danger')];
        }
        $rows[] = admin_back('admin_panels');
        $show($head . "\n" . RULE . "\n" . $details . $tail, kb($rows));
        return true;
    }

    if (preg_match('/^stock_rename_(\d+)$/', $data, $mm) === 1) {
        if (one("SELECT id FROM panel_stock WHERE id = ? AND status IN ('draft', 'available')", [(int) $mm[1]]) === null) {
            $show('⚠️ این پنل دیگر قابل ویرایش نیست.', kb([admin_back('admin_panels')]));
            return true;
        }
        state_set($uid, 'input', 'stock_rename:' . (int) $mm[1]);
        $show('نام کاربری جدید را ارسال کنید (۲ تا ۶۰ نویسه).',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('stock_view_' . (int) $mm[1])]));
        return true;
    }

    if (preg_match('/^stock_(rtitle|raddr|rpass)_(\d+)$/', $data, $mm) === 1) {
        $id = (int) $mm[2];
        if (one("SELECT id FROM panel_stock WHERE id = ? AND status IN ('draft', 'available')", [$id]) === null) {
            $show('⚠️ این پنل دیگر قابل ویرایش نیست.', kb([admin_back('admin_panels')]));
            return true;
        }
        $field = $mm[1];
        state_set($uid, 'input', 'stock_' . $field . ':' . $id);
        $prompt = ['rtitle' => manual_step_text(0, 0, 'نام جدید پنل') . 'نام جدید را ارسال کنید (۲ تا ۶۰ نویسه).',
            'raddr' => manual_step_text(0, 0, 'آدرس جدید پنل') . 'آدرس جدید را ارسال کنید. نمونه: https://panel.example.com:2053',
            'rpass' => manual_step_text(0, 0, 'رمز جدید') . 'رمز عبور جدید را ارسال کنید (۱ تا ۱۲۰ نویسه).'][$field];
        $show($prompt, kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('stock_view_' . $id)]));
        return true;
    }

    if (preg_match('/^stock_rplan_(\d+)$/', $data, $mm) === 1) {
        $id = (int) $mm[1];
        if (one("SELECT id FROM panel_stock WHERE id = ? AND status IN ('draft', 'available')", [$id]) === null) {
            $show('⚠️ این پنل دیگر قابل ویرایش نیست.', kb([admin_back('admin_panels')]));
            return true;
        }
        $rows = [];
        foreach (rows('SELECT * FROM products ORDER BY plan, price LIMIT 40') as $p) {
            $rows[] = [btn((string) $p['name'] . ' · ' . fa((string) $p['plan']) . ' ماهه', 'stock_setplan_' . $id . '_' . (int) $p['id'], '')];
        }
        $rows[] = admin_back('stock_view_' . $id);
        $show('<b>📦 انتخاب پلن</b>' . "\n" . RULE . "\nاین پنل به کدام پلن متصل شود؟", kb($rows));
        return true;
    }

    if (preg_match('/^stock_setplan_(\d+)_(\d+)$/', $data, $mm) === 1) {
        $id = (int) $mm[1];
        $pid = (int) $mm[2];
        if (product_by_id($pid) === null) {
            $show('⚠️ این پلن پیدا نشد.', kb([admin_back('stock_view_' . $id)]));
            return true;
        }
        $st = q("UPDATE panel_stock SET product_id = ? WHERE id = ? AND status IN ('draft', 'available')", [$pid, $id]);
        if ($st->rowCount() !== 1 && one("SELECT id FROM panel_stock WHERE id = ? AND status IN ('draft', 'available')", [$id]) === null) {
            $show('⚠️ این پنل دیگر قابل ویرایش نیست.', kb([admin_back('admin_panels')]));
            return true;
        }
        stock_refresh_status($id);
        $show('✅ پلن این پنل به‌روز شد.', kb([admin_back('stock_view_' . $id)]));
        return true;
    }

    if (preg_match('/^stock_del_(\d+)$/', $data, $mm) === 1) {
        $id = (int) $mm[1];
        $s = one('SELECT s.*, p.name AS pname FROM panel_stock s LEFT JOIN products p ON p.id = s.product_id WHERE s.id = ?', [$id]);
        if ($s === null) {
            $show('⚠️ این پنل پیدا نشد.', kb([admin_back('admin_panels')]));
            return true;
        }
        if (!in_array((string) $s['status'], ['draft', 'available'], true)) {
            $show('⚠️ این پنل فروخته شده و قابل حذف نیست.', kb([admin_back('stock_view_' . $id)]));
            return true;
        }
        $show('<b>🗑 حذف پنل</b>' . "\n" . RULE . "\n" .
            'پلن: ' . h((string) ($s['pname'] ?? 'بدون پلن')) . "\n" .
            'نام کاربری: <b>' . h((string) $s['name']) . '</b>' . "\n\n" .
            'پنل برای همیشه حذف می‌شود. آیا تأیید می‌کنید؟',
            kb([[btn('✅ بله، حذف شود', 'stock_delok_' . $id, '')], admin_back('stock_view_' . $id)]));
        return true;
    }

    if (preg_match('/^stock_delok_(\d+)$/', $data, $mm) === 1) {
        $st = q("DELETE FROM panel_stock WHERE id = ? AND status IN ('draft', 'available')", [(int) $mm[1]]);
        $show($st->rowCount() === 1 ? '✅ پنل حذف شد.' : '⚠️ این پنل حذف نشد؛ احتمالاً قبلاً فروخته شده است.',
            kb([admin_back('admin_panels')]));
        return true;
    }

    if (preg_match('/^stock_delpick_(\d+)$/', $data, $mm) === 1) {
        $totalStock = (int) scalar("SELECT COUNT(*) FROM panel_stock WHERE status IN ('draft', 'available')");
        $pages = max(1, (int) ceil($totalStock / 8));
        $page = min(max(0, (int) $mm[1]), $pages - 1);
        $items = rows("SELECT s.id, s.name, p.name AS pname FROM panel_stock s
            LEFT JOIN products p ON p.id = s.product_id WHERE s.status IN ('draft', 'available') ORDER BY s.id DESC LIMIT 8 OFFSET " . ($page * 8));
        $rows = [];
        foreach ($items as $it) {
            $rows[] = [btn(mb_substr((string) ($it['pname'] ?? 'بدون پلن'), 0, 16) . ' · ' . mb_substr((string) $it['name'], 0, 24),
                'stock_del_' . $it['id'], '')];
        }
        if ($items === []) {
            $rows[] = [btn('پنل آماده‌ای برای حذف وجود ندارد', 'admin_panels', '')];
        }
        $nav = page_row('stock_delpick_', $page, $pages);
        if ($nav !== []) {
            $rows[] = $nav;
        }
        $rows[] = admin_back('admin_panels');
        $show('<b>🗑 حذف پنل</b>' . "\n" . RULE . "\nپنلی را که می‌خواهید حذف شود انتخاب کنید.", kb($rows));
        return true;
    }

    if (preg_match('/^stock_prod_(\d+)$/', $data, $mm) === 1) {
        $draft = json_decode(setting_get('stockdraft:' . $uid, ''), true);
        $p = product_by_id((int) $mm[1]);
        if (!is_array($draft) || !isset($draft['address'], $draft['name'], $draft['password']) || $p === null) {
            $show('⚠️ اطلاعات پنل ناقص است. لطفاً از ابتدا دوباره شروع کنید.', kb([admin_back('stock_add')]));
            return true;
        }
        $title = (string) ($draft['title'] ?? $draft['name']);
        q('INSERT INTO panel_stock (product_id, kind, name, title, address, password, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [(int) $p['id'], 'manual', (string) $draft['name'], $title, (string) $draft['address'], (string) $draft['password'], 'available', now()]);
        $id = (int) db()->lastInsertId();
        setting_set('stockdraft:' . $uid, '');
        $ready = (int) scalar("SELECT COUNT(*) FROM panel_stock WHERE product_id = ? AND status = 'available'", [(int) $p['id']]);
        $show(manual_success_text($title, (string) $p['name'], $ready),
            kb([
                [btn('🛠 مدیریت این پنل', 'stock_view_' . $id, 'success')],
                [btn('➕ افزودن پنل دیگر', 'stock_add', '')],
                admin_back('admin_panels'),
            ]));
        return true;
    }

    if ($data === 'admin_services' || preg_match('/^apanel_list_(\d+)$/', $data, $mm) === 1) {
        $page = isset($mm[1]) ? (int) $mm[1] : 0;
        $counts = ['active' => 0, 'inactive' => 0, 'suspended' => 0, 'expired' => 0];
        foreach (rows('SELECT status, COUNT(*) AS c FROM panels GROUP BY status') as $c) {
            $counts[$c['status']] = (int) $c['c'];
        }
        $totalServices = (int) scalar('SELECT COUNT(*) FROM panels');
        $pages = max(1, (int) ceil($totalServices / 8));
        $page = min(max(0, $page), $pages - 1);
        $items = rows('SELECT id, title, status FROM panels ORDER BY id DESC LIMIT 8 OFFSET ' . ($page * 8));
        $labels = ['active' => 'فعال', 'inactive' => 'غیرفعال', 'suspended' => 'متوقف', 'expired' => 'منقضی'];
        $rows = [];
        foreach ($items as $p) {
            $rows[] = [btn(mb_substr((string) $p['title'], 0, 30) . ' · ' . ($labels[$p['status']] ?? $p['status']),
                'apanel_view_' . $p['id'], '')];
        }
        $nav = page_row('apanel_list_', $page, $pages);
        if ($nav !== []) {
            $rows[] = $nav;
        }
        $rows[] = [btn('🔍 جست‌وجو با شناسه‌ی کاربر', 'svc_search', '')];
        $rows[] = [admin_back('admin_home')];
        $show('<b>🧾 سرویس‌های فروخته‌شده</b>' . "\n" . RULE . "\n" .
            'فعال: <b>' . $counts['active'] . '</b> | غیرفعال: <b>' . $counts['inactive'] . '</b>' . "\n" .
            'متوقف: <b>' . $counts['suspended'] . '</b> | منقضی: <b>' . $counts['expired'] . '</b>' . "\n" .
            'صفحه‌ی ' . fa((string) ($page + 1)) . ' از ' . fa((string) $pages), kb($rows));
        return true;
    }

    if (preg_match('/^apanel_view_(\d+)$/', $data, $mm) === 1) {
        $p = one('SELECT pn.*, u.first_name, u.username FROM panels pn LEFT JOIN users u ON u.user_id = pn.user_id WHERE pn.id = ?', [(int) $mm[1]]);
        if ($p === null) {
            $show('⚠️ سرویس پیدا نشد.', kb([admin_back('admin_services')]));
            return true;
        }
        $pid = (int) $p['id'];
        $labels = ['active' => 'فعال', 'inactive' => 'غیرفعال', 'suspended' => 'متوقف', 'expired' => 'منقضی'];
        $statusRow = [];
        foreach ($labels as $key => $label) {
            if ($key !== $p['status']) {
                $statusRow[] = btn($label, 'apanel_status_' . $pid . '_' . $key, '');
            }
        }
        $details = mb_substr((string) $p['details'], 0, 500);
        $show('<b>' . h($p['title']) . '</b>' . "\n" . RULE . "\n" .
            'وضعیت: <b>' . ($labels[$p['status']] ?? h($p['status'])) . '</b>' . "\n" .
            'کاربر: ' . h($p['first_name'] ?? '') . ($p['username'] ? ' @' . h($p['username']) : '') .
            ' (<code>' . (int) $p['user_id'] . '</code>)' . "\n" .
            'تاریخ ثبت: ' . h((string) $p['created_at']) . "\n" .
            'سفارش: <code>' . h((string) $p['order_id']) . '</code>' . "\n\n" .
            '<code>' . h($details) . '</code>',
            kb([
                $statusRow,
                [btn('✏️ ویرایش اطلاعات', 'apanel_edit_' . $pid, '')],
                [btn('🗑 حذف پنل', 'apanel_del_' . $pid, '')],
                [admin_back('admin_services')],
            ]));
        return true;
    }

    if (preg_match('/^apanel_status_(\d+)_(active|inactive|suspended|expired)$/', $data, $mm) === 1) {
        $pid = (int) $mm[1];
        $p = one('SELECT user_id FROM panels WHERE id = ?', [$pid]);
        if ($p === null) {
            $show('⚠️ سرویس پیدا نشد.', kb([admin_back('admin_services')]));
            return true;
        }
        $st = q('UPDATE panels SET status = ? WHERE id = ?', [$mm[2], $pid]);
        if ($st->rowCount() === 1) {
            $fa = ['active' => 'فعال', 'inactive' => 'غیرفعال', 'suspended' => 'متوقف', 'expired' => 'منقضی'][$mm[2]];
            send_text((int) $p['user_id'], 'وضعیت سرویس شما به «' . $fa . '» تغییر کرد.');
        }
        return admin_callback('apanel_view_' . $pid, $uid, $chat, $old);
    }

    if (preg_match('/^apanel_edit_(\d+)$/', $data, $mm) === 1) {
        state_set($uid, 'input', 'panel_edit:' . (int) $mm[1]);
        $show('اطلاعات جدید پنل را ارسال کنید (متن کامل).',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], [admin_back('apanel_view_' . (int) $mm[1])]]));
        return true;
    }

    if (preg_match('/^apanel_del_(\d+)$/', $data, $mm) === 1) {
        $p = one('SELECT title, user_id FROM panels WHERE id = ?', [(int) $mm[1]]);
        if ($p === null) {
            $show('⚠️ سرویس پیدا نشد.', kb([admin_back('admin_services')]));
            return true;
        }
        $show('<b>🗑 حذف پنل</b>' . "\n" . RULE . "\n" .
            'سرویس <b>' . h((string) $p['title']) . '</b> از کاربر ' . admin_user_label((int) $p['user_id']) . ' برای همیشه حذف می‌شود. تأیید می‌کنید؟',
            kb([
                [btn('✅ بله، حذف شود', 'apanel_delok_' . (int) $mm[1], '')],
                [admin_back('apanel_view_' . (int) $mm[1])],
            ]));
        return true;
    }

    if (preg_match('/^apanel_delok_(\d+)$/', $data, $mm) === 1) {
        $st = q('DELETE FROM panels WHERE id = ?', [(int) $mm[1]]);
        $show($st->rowCount() === 1 ? '✅ پنل حذف شد.' : '⚠️ این سرویس پیدا نشد.', kb([admin_back('admin_services')]));
        return true;
    }

    if ($data === 'admin_orders' || preg_match('/^admin_orders_(\d+)$/', $data, $mm) === 1) {
        $page = isset($mm[1]) ? (int) $mm[1] : 0;
        $totalOrders = (int) scalar('SELECT COUNT(*) FROM orders');
        $pages = max(1, (int) ceil($totalOrders / 15));
        $page = min(max(0, $page), $pages - 1);
        $rows = [];
        foreach (rows("SELECT o.id, o.status, o.amount, p.name AS pname FROM orders o
                       LEFT JOIN products p ON p.id = o.product_id ORDER BY o.created_at DESC LIMIT 15 OFFSET " . ($page * 15)) as $o) {
            $rows[] = [btn(mb_substr((string) ($o['pname'] ?? 'محصول'), 0, 24) . ' · ' . admin_order_status_label((string) $o['status']),
                'order_view_' . $o['id'], '')];
        }
        if ($rows === []) {
            $rows[] = [btn('سفارشی ثبت نشده است', 'admin_shop', '')];
        }
        $nav = page_row('admin_orders_', $page, $pages);
        if ($nav !== []) {
            $rows[] = $nav;
        }
        $rows[] = [admin_back(admin_role($uid) === 'finance' ? 'admin_finance' : 'admin_shop')];
        $show('<b>🧾 همه‌ی سفارش‌ها</b>' . "\n" . RULE . "\n" .
            'تعداد کل: <b>' . fa((string) $totalOrders) . '</b> · صفحه ' . fa((string) ($page + 1)) . ' از ' . fa((string) $pages), kb($rows));
        return true;
    }

    if (preg_match('/^order_view_([A-Za-z0-9]+)$/', $data, $mm) === 1) {
        $o = one('SELECT o.*, p.name AS pname FROM orders o LEFT JOIN products p ON p.id = o.product_id WHERE o.id = ?', [$mm[1]]);
        if ($o === null) {
            $show('⚠️ سفارش پیدا نشد.', kb([admin_back('admin_orders')]));
            return true;
        }
        $buttons = [];
        $isError = in_array((string) $o['status'], ['nx_error', 'pg_error', 'username_taken'], true);
        if ($isError) {
            foreach (admin_error_order_rows((string) $o['id']) as $errorRow) {
                $buttons[] = $errorRow;
            }
        } elseif (in_array($o['status'], ['waiting_admin', 'waiting_panel_details'], true)) {
            $buttons[] = [btn('📤 تحویل سفارش', 'order_reply_' . $o['id'], '')];
            if (in_array((string) ($o['snap_kind'] ?? ''), ['nx', 'pg'], true)
                || trim((string) ($o['chosen_username'] ?? '')) !== '') {
                $buttons[] = [btn('✏️ تغییر نام کاربری', 'order_rename_' . $o['id'], '')];
            }
        }
        if (!$isError && !in_array($o['status'], ['rejected', 'cancelled', 'completed'], true)) {
            $buttons[] = [btn('❌ رد سفارش', 'order_reject_' . $o['id'], '')];
        }
        $buttons[] = [admin_back('admin_orders')];
        $chosen = trim((string) ($o['chosen_username'] ?? ''));
        $show('<b>🧾 جزئیات سفارش</b>' . "\n" . RULE . "\n" .
            'شماره: <code>' . h((string) $o['id']) . '</code>' . "\n" .
            'محصول: ' . h((string) ($o['pname'] ?? 'پلن حذف‌شده')) . "\n" .
            'مبلغ: <b>' . money($o['amount']) . ' تومان</b>' . "\n" .
            'روش پرداخت: ' . ($o['payment_method'] === 'wallet' ? 'کیف پول' : 'کارت‌به‌کارت') . "\n" .
            'وضعیت: <b>' . admin_order_status_label((string) $o['status']) . '</b>' . "\n" .
            ($chosen !== '' ? 'نام کاربری انتخابی مشتری: <code>' . h($chosen) . '</code>' . "\n" : '') .
            'تاریخ: ' . h((string) $o['created_at']) . "\n" .
            'کاربر: <code>' . (int) $o['user_id'] . '</code>', kb($buttons));
        return true;
    }

    if ($data === 'admin_discounts' || preg_match('/^admin_discounts_(\d+)$/', $data, $mm) === 1) {
        $page = isset($mm[1]) ? (int) $mm[1] : 0;
        $total = (int) scalar('SELECT COUNT(*) FROM discount_codes');
        $pages = max(1, (int) ceil($total / 20));
        $page = min(max(0, $page), $pages - 1);
        $lines = ['<b>🏷 کدهای تخفیف</b>', RULE, 'تعداد کل: <b>' . $total . '</b>', ''];
        $rows = [];
        foreach (rows('SELECT * FROM discount_codes ORDER BY id DESC LIMIT 20 OFFSET ' . ($page * 20)) as $d) {
            $lines[] = '<code>' . h((string) $d['code']) . '</code> · ' . (int) $d['percent'] . '٪ · ' . dcode_status_label($d);
            $rows[] = [btn((string) $d['code'] . ' · ' . dcode_status_label($d), 'dcode_view_' . (int) $d['id'], '')];
        }
        if ($total === 0) {
            $lines[] = 'کد تخفیفی ثبت نشده است.';
        }
        $nav = page_row('admin_discounts_', $page, $pages);
        if ($nav !== []) {
            $rows[] = $nav;
        }
        $rows[] = [btn('➕ افزودن کد تخفیف', 'dcode_add', '')];
        $rows[] = [admin_back('admin_shop')];
        $show(implode("\n", $lines), kb($rows));
        return true;
    }

    if ($data === 'dcode_add') {
        clear_states($uid);
        $show('<b>➕ افزودن کد تخفیف</b>' . "\n" . RULE . "\n" .
            'مرحله ۱ از ۵: درصد تخفیف را انتخاب کنید یا عدد دلخواه را ارسال کنید.', kb([
            [btn('۱۰٪', 'dcode_pct_10', ''), btn('۱۵٪', 'dcode_pct_15', ''), btn('۲۰٪', 'dcode_pct_20', '')],
            [btn('۲۵٪', 'dcode_pct_25', ''), btn('۳۰٪', 'dcode_pct_30', ''), btn('✏️ عدد دلخواه', 'dcode_custom', '')],
            [admin_back('admin_discounts')],
        ]));
        return true;
    }

    if (preg_match('/^dcode_pct_(\d+)$/', $data, $mm) === 1) {
        if ((int) $mm[1] < 1 || (int) $mm[1] > 90) {
            $show('⚠️ درصد تخفیف باید بین ۱ و ۹۰ باشد.', kb([[admin_back('admin_discounts')]]));
            return true;
        }
        state_set($uid, 'dcode_pct', $mm[1]);
        state_set($uid, 'input', 'dcode_name');
        $show('<b>➕ افزودن کد تخفیف</b>' . "\n" . RULE . "\n" .
            'مرحله ۲ از ۵: نام کد را ارسال کنید. فقط حروف انگلیسی، عدد، «_» و «-» (۳ تا ۲۰ نویسه) مجاز است.' . "\n" .
            'درصد انتخاب‌شده: <b>' . (int) $mm[1] . '٪</b>',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], [admin_back('admin_discounts')]]));
        return true;
    }

    if ($data === 'dcode_custom') {
        state_set($uid, 'input', 'dcode_percent');
        $show('درصد تخفیف دلخواه را ارسال کنید (عددی بین ۱ و ۹۰).',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], [admin_back('admin_discounts')]]));
        return true;
    }

    if ($data === 'dcode_expc') {
        state_set($uid, 'input', 'dcode_expday');
        $show('تعداد روزهای اعتبار کد را ارسال کنید (عددی بین ۱ و ۳۶۵).',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], [admin_back('dcode_add')]]));
        return true;
    }

    if (preg_match('/^dcode_exp_(\d+)$/', $data, $mm) === 1) {
        if ((int) $mm[1] > 8760) {
            $show('⚠️ مدت اعتبار معتبر نیست.', kb([[admin_back('admin_discounts')]]));
            return true;
        }
        state_set($uid, 'dcode_exp', $mm[1]);
        dcode_scope_prompt($chat, $old > 0 ? $old : null);
        return true;
    }

    if (preg_match('/^dcode_sc_([a-z_]+)$/', $data, $mm) === 1) {
        if (!in_array($mm[1], ['first_order', 'all_once', 'all'], true)) {
            $show('⚠️ محدوده‌ی کد تخفیف معتبر نیست.', kb([[admin_back('admin_discounts')]]));
            return true;
        }
        state_set($uid, 'dcode_sc', $mm[1]);
        $show('<b>➕ افزودن کد تخفیف</b>' . "\n" . RULE . "\n" .
            'مرحله ۵ از ۵: سقف تعداد کل استفاده را انتخاب کنید.', kb([
            [btn('♾ نامحدود', 'dcode_max_0', ''), btn('۱۰ بار', 'dcode_max_10', '')],
            [btn('۵۰ بار', 'dcode_max_50', ''), btn('۱۰۰ بار', 'dcode_max_100', '')],
            [btn('✏️ تعداد دلخواه', 'dcode_maxc', '')],
            [admin_back('admin_discounts')],
        ]));
        return true;
    }

    if (preg_match('/^dcode_max_(\d+)$/', $data, $mm) === 1) {
        if ((int) $mm[1] > 100000) {
            $show('⚠️ سقف استفاده معتبر نیست.', kb([[admin_back('admin_discounts')]]));
            return true;
        }
        state_set($uid, 'dcode_max', $mm[1]);
        dcode_finalize($uid, $chat);
        return true;
    }

    if ($data === 'dcode_maxc') {
        state_set($uid, 'input', 'dcode_maxval');
        $show('تعداد دفعات مجاز استفاده از کد را ارسال کنید (عددی بین ۱ و ۱۰۰٬۰۰۰).',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], [admin_back('admin_discounts')]]));
        return true;
    }

    if (preg_match('/^dcode_view_(\d+)$/', $data, $mm) === 1) {
        $d = one('SELECT * FROM discount_codes WHERE id = ?', [(int) $mm[1]]);
        if ($d === null) {
            $show('⚠️ کد تخفیف پیدا نشد.', kb([[admin_back('admin_discounts')]]));
            return true;
        }
        $id = (int) $d['id'];
        $show('<b>🏷 کد تخفیف</b>' . "\n" . RULE . "\n" .
            'کد: <code>' . h((string) $d['code']) . '</code>' . "\n" .
            'تخفیف: <b>' . (int) $d['percent'] . '٪</b>' . "\n" .
            'وضعیت: <b>' . dcode_status_label($d) . '</b>' . "\n" .
            'انقضا: ' . h((string) ($d['expires_at'] ?? 'بدون انقضا')) . "\n" .
            'محدوده: ' . h(dcode_scope_label((string) ($d['scope'] ?? 'all_once'))) . "\n" .
            'استفاده: ' . dcode_usage_label($d) . "\n" .
            'ایجاد: ' . h((string) $d['created_at']), kb([
            [btn((int) $d['active'] === 1 ? '⏸ غیرفعال کردن' : '▶️ فعال کردن', 'dcode_toggle_' . $id, '')],
            [btn('🗑 حذف کد', 'dcode_del_' . $id, '')],
            [admin_back('admin_discounts')],
        ]));
        return true;
    }

    if (preg_match('/^dcode_toggle_(\d+)$/', $data, $mm) === 1) {
        $st = q('UPDATE discount_codes SET active = 1 - active WHERE id = ?', [(int) $mm[1]]);
        if ($st->rowCount() !== 1) {
            $show('⚠️ کد تخفیف پیدا نشد.', kb([[admin_back('admin_discounts')]]));
            return true;
        }
        return admin_callback('dcode_view_' . (int) $mm[1], $uid, $chat, $old);
    }

    if (preg_match('/^dcode_del_(\d+)$/', $data, $mm) === 1) {
        $d = one('SELECT code FROM discount_codes WHERE id = ?', [(int) $mm[1]]);
        if ($d === null) {
            $show('⚠️ کد تخفیف پیدا نشد.', kb([[admin_back('admin_discounts')]]));
            return true;
        }
        $show('<b>🗑 حذف کد تخفیف</b>' . "\n" . RULE . "\n" .
            'کد <code>' . h((string) $d['code']) . '</code> برای همیشه حذف می‌شود و سفارش‌های قبلی تغییری نمی‌کنند. تأیید می‌کنید؟',
            kb([[btn('✅ بله، حذف شود', 'dcode_delok_' . (int) $mm[1], '')], [admin_back('dcode_view_' . (int) $mm[1])]]));
        return true;
    }

    if (preg_match('/^dcode_delok_(\d+)$/', $data, $mm) === 1) {
        q('DELETE FROM discount_uses WHERE code_id = ?', [(int) $mm[1]]);
        $st = q('DELETE FROM discount_codes WHERE id = ?', [(int) $mm[1]]);
        $show($st->rowCount() === 1 ? '✅ کد تخفیف حذف شد.' : '⚠️ کد تخفیف پیدا نشد.', kb([[admin_back('admin_discounts')]]));
        return true;
    }

    if (preg_match('/^product_view_(\d+)$/', $data, $mm) === 1) {
        $p = product_by_id((int) $mm[1]);
        if ($p === null) {
            $show('⚠️ این پلن پیدا نشد.', kb([[admin_back('admin_products')]]));
            return true;
        }
        $pid = (int) $p['id'];
        $show('<b>' . h((string) $p['name']) . '</b>' . "\n" . RULE . "\n" .
            'دسته‌بندی: ' . fa((string) $p['plan']) . ' ماهه' . "\n" .
            'قیمت: <b>' . money($p['price']) . ' تومان</b>' . "\n" .
            'ظرفیت پنل دستی: ' . (int) $p['panel_limit'] . "\n" .
            'فروش نمایندگی پاسارگارد: ' . ((int)($p['pg_enabled']??0)===1?'فعال':'غیرفعال') . "\n" .
            'سهمیه نمایندگی: ' . (int)($p['pg_data_gb']??0) . ' گیگابایت' . "\n" .
            'اعتبار نمایندگی: ' . (int)($p['pg_days']??0) . ' روز' . "\n" .
            'حداکثر حساب زیرمجموعه: ' . (int)($p['pg_max_users']??0) . "\n" .
            'پنل پاسارگارد: ' . h(pg_product_panel_name($p)) . "\n" .
            'فروش نمایندگی نکسورا / NX: ' . ((int)($p['nx_enabled']??0)===1?'فعال':'غیرفعال') . "\n" .
            'سهمیه نکسورا / NX: ' . (int)($p['nx_data_gb']??0) . ' گیگابایت' . "\n" .
            'اعتبار نکسورا / NX: ' . (int)($p['nx_days']??0) . ' روز' . "\n" .
            'حداکثر حساب نکسورا / NX: ' . (int)($p['nx_max_users']??0) . "\n" .
            'پنل نکسورا / NX: ' . h(nx_product_panel_name($p)) . "\n" .
            'تأیید دستی مدیر پیش از تحویل: ' . ((int)($p['manual_approve']??0)===1?'فعال':'غیرفعال') . "\n" .
            'شیوه‌ی نام کاربری نمایندگی: ' . admin_username_mode_label(admin_username_mode($p)) . "\n" .
            'قالب نام تصادفی: ' . (trim((string)($p['username_template']??'')) !== ''
                ? '<code>' . h(trim((string)$p['username_template'])) . '</code>'
                : 'پیش‌فرض پنل (<code>' . h(reseller_username_default_template(
                    (int)($p['pg_enabled']??0)===1 && (int)($p['nx_enabled']??0)!==1 ? 'pg' : 'nx')) . '</code>)'), kb([
            [btn('✏️ ویرایش نام', 'product_pname_' . $pid, ''), btn('💲 ویرایش قیمت', 'product_pprice_' . $pid, '')],
            [btn('📦 تنظیم حجم نمایندگی', 'product_pgdata_' . $pid, ''), btn('⏳ تنظیم اعتبار', 'product_pgdays_' . $pid, '')],
            [btn('👥 تنظیم سقف حساب', 'product_pgusers_' . $pid, '')],
            [btn(((int)($p['pg_enabled']??0)===1?'⛔ غیرفعال‌کردن':'✅ فعال‌کردن').' فروش نمایندگی', 'product_pgtoggle_' . $pid, '')],
            [btn('🛰 پنل پاسارگارد این پلن', 'product_pgpanel_' . $pid, '')],
            [btn(((int)($p['nx_enabled']??0)===1?'⛔ غیرفعال‌کردن':'✅ فعال‌کردن').' فروش نکسورا / NX', 'product_nxtoggle_' . $pid, '')],
            [btn('🛰 پنل نکسورا / NX این پلن', 'product_nxpanel_' . $pid, '')],
            [btn('📦 تنظیم حجم نکسورا / NX', 'product_nxdata_' . $pid, ''), btn('⏳ تنظیم اعتبار نکسورا / NX', 'product_nxdays_' . $pid, '')],
            [btn('👥 تنظیم سقف نکسورا / NX', 'product_nxusers_' . $pid, '')],
            [btn(((int)($p['manual_approve']??0)===1?'⛔ غیرفعال‌کردن':'✅ فعال‌کردن').' تأیید دستی مدیر', 'product_manualtoggle_' . $pid, '')],
            [btn('👤 شیوه‌ی نام کاربری: ' . admin_username_mode_label(admin_username_mode($p)), 'product_unamemode_' . $pid, '')],
            [btn('🧩 قالب نام تصادفی', 'product_unametpl_' . $pid, '')],
            [btn('🗑 حذف پلن', 'product_delete_' . $pid, '')],
            [admin_back('admin_products')],
        ]));
        return true;
    }

    if (preg_match('/^product_pg(data|days|users)_(\d+)$/', $data, $mm) === 1) {
        $field=['data'=>'data_gb','days'=>'days','users'=>'max_users'][$mm[1]]; $pid=(int)$mm[2];
        state_set($uid,'input','pgp_'.$field.':'.$pid);
        $prompt=['data'=>'حجم سهمیه کل نمایندگی را به گیگابایت وارد کنید. نمونه: ۱۰۲۴ برای ۱ ترابایت.','days'=>'مدت اعتبار نمایندگی را به روز وارد کنید. نمونه: ۳۰','users'=>'حداکثر تعداد حساب VPN که نماینده می‌تواند بسازد را وارد کنید. نمونه: ۵۰'][$mm[1]];
        $show($prompt,kb([[btn('✖️ انصراف','product_view_'.$pid,'')]])); return true;
    }
    if (preg_match('/^product_pgtoggle_(\d+)$/',$data,$mm)===1) {
        $pid=(int)$mm[1]; $p=product_by_id($pid);
        if(!$p){$show('محصول پیدا نشد.',kb([admin_back('admin_products')]));return true;}
        $enable=(int)($p['pg_enabled']??0)===1?0:1;
        if($enable && ((int)$p['pg_data_gb']<1||(int)$p['pg_days']<1||(int)$p['pg_max_users']<1)){$show('ابتدا حجم، اعتبار و سقف حساب را تنظیم کنید.',kb([admin_back('product_view_'.$pid)]));return true;}
        if($enable){$panel=(int)($p['pg_panel_id']??0)>0?pg_panel_by_id((int)$p['pg_panel_id']):null;
            if($panel===null||(int)$panel['enabled']!==1){$show('ابتدا یک پنل پاسارگارد فعال را به این پلن وصل کنید.',kb([[btn('🛰 انتخاب پنل پاسارگارد','product_pgpanel_'.$pid,'success')],admin_back('product_view_'.$pid)]));return true;}}
        // فعال‌سازی پاسارگارد، NX همین پلن را غیرفعال می‌کند تا تحویل فقط از یک مسیر باشد.
        $st=q('UPDATE products SET pg_enabled=?, nx_enabled=IF(?=1,0,nx_enabled) WHERE id=?',[$enable,$enable,$pid]); $show($st->rowCount()===1||product_by_id($pid)!==null?($enable?'✅ فروش نمایندگی پاسارگارد برای این پلن فعال و فروش نکسورا / NX آن غیرفعال شد.':'⛔ فروش خودکار نمایندگی غیرفعال شد.'):'⚠️ این پلن پیدا نشد.',kb([admin_back('product_view_'.$pid)]));return true;
    }

    if (preg_match('/^product_nx(data|days|users)_(\d+)$/', $data, $mm) === 1) {
        $field = ['data' => 'data_gb', 'days' => 'days', 'users' => 'max_users'][$mm[1]]; $pid = (int) $mm[2];
        state_set($uid, 'input', 'nxp_' . $field . ':' . $pid);
        $prompt = ['data' => 'حجم سهمیه کل نمایندگی نکسورا / NX را به گیگابایت وارد کنید. نمونه: ۱۰۲۴', 'days' => 'مدت اعتبار نمایندگی نکسورا / NX را به روز وارد کنید. نمونه: ۳۰', 'users' => 'حداکثر تعداد حساب VPN که نماینده می‌تواند بسازد را وارد کنید. نمونه: ۵۰'][$mm[1]];
        $show($prompt, kb([[btn('✖️ انصراف', 'product_view_' . $pid, '')]]));
        return true;
    }
    if (preg_match('/^product_nxtoggle_(\d+)$/', $data, $mm) === 1) {
        $pid = (int) $mm[1];
        $p = product_by_id($pid);
        if (!$p) { $show('محصول پیدا نشد.', kb([admin_back('admin_products')])); return true; }
        $enable = (int) ($p['nx_enabled'] ?? 0) === 1 ? 0 : 1;
        if ($enable) {
            if ((int) $p['nx_data_gb'] < 1 || (int) $p['nx_days'] < 1 || (int) $p['nx_max_users'] < 1) {
                $show('ابتدا حجم، اعتبار و سقف حساب نکسورا / NX را تنظیم کنید.', kb([admin_back('product_view_' . $pid)]));
                return true;
            }
            $panel = (int) ($p['nx_panel_id'] ?? 0) > 0 ? nx_panel((int) $p['nx_panel_id']) : null;
            if ($panel === null || (int) $panel['enabled'] !== 1) {
                $show('ابتدا یک پنل نکسورا / NX فعال را به این پلن وصل کنید.', kb([
                    [btn('🛰 انتخاب پنل نکسورا / NX', 'product_nxpanel_' . $pid, 'success')],
                    admin_back('product_view_' . $pid),
                ]));
                return true;
            }
        }
        // فعال‌سازی NX، پاسارگارد همین پلن را غیرفعال می‌کند تا تحویل فقط از یک مسیر باشد.
        $st = q('UPDATE products SET nx_enabled = ?, pg_enabled = IF(? = 1, 0, pg_enabled) WHERE id = ?', [$enable, $enable, $pid]);
        $show($st->rowCount() === 1 || product_by_id($pid) !== null
            ? ($enable ? '✅ فروش نمایندگی نکسورا / NX برای این پلن فعال و فروش پاسارگارد آن غیرفعال شد.' : '⛔ فروش خودکار نمایندگی نکسورا / NX غیرفعال شد.')
            : '⚠️ این پلن پیدا نشد.',
            kb([admin_back('product_view_' . $pid)]));
        return true;
    }

    if (preg_match('/^product_manualtoggle_(\d+)$/', $data, $mm) === 1) {
        $pid = (int) $mm[1];
        $p = product_by_id($pid);
        if (!$p) { $show('محصول پیدا نشد.', kb([admin_back('admin_products')])); return true; }
        $enable = (int) ($p['manual_approve'] ?? 0) === 1 ? 0 : 1;
        q('UPDATE products SET manual_approve = ? WHERE id = ?', [$enable, $pid]);
        $show($enable
            ? '✅ تأیید دستی مدیر فعال شد؛ سفارش پرداخت‌شده پیش از تحویل در صف بررسی مدیر می‌ماند.'
            : '⛔ تأیید دستی مدیر غیرفعال شد؛ تحویل پس از پرداخت قطعی خودکار انجام می‌شود.',
            kb([admin_back('product_view_' . $pid)]));
        return true;
    }

    // شیوه‌ی نام کاربری نمایندگی با هر کلیک میان سه حالت می‌چرخد: تصادفی، دلخواه مشتری، انتخاب مشتری.
    if (preg_match('/^product_unamemode_(\d+)$/', $data, $mm) === 1) {
        $pid = (int) $mm[1];
        $p = product_by_id($pid);
        if (!$p) { $show('محصول پیدا نشد.', kb([admin_back('admin_products')])); return true; }
        $next = ['random' => 'customer', 'customer' => 'choice', 'choice' => 'random'][admin_username_mode($p)];
        q('UPDATE products SET username_mode = ? WHERE id = ?', [$next, $pid]);
        $explain = [
            'random' => 'نام کاربری نمایندگی هنگام ساخت، خودکار و تصادفی ساخته می‌شود و از مشتری چیزی پرسیده نمی‌شود.',
            'customer' => 'مشتری پیش از پرداخت نام کاربری دلخواه نمایندگی را وارد می‌کند و آزاد بودن آن روی پنل بررسی می‌شود.',
            'choice' => 'مشتری پیش از پرداخت خودش انتخاب می‌کند: نام تصادفی سامانه یا نام دلخواه خودش.',
        ][$next];
        $show('✅ شیوه‌ی نام کاربری نمایندگی: <b>' . admin_username_mode_label($next) . '</b>' . "\n" . $explain
            . "\n" . 'برای تغییر دوباره، همین دکمه را در صفحه‌ی پلن بزنید.',
            kb([[btn('👤 تغییر شیوه‌ی نام کاربری', 'product_unamemode_' . $pid, '')],
                admin_back('product_view_' . $pid)]));
        return true;
    }

    if (preg_match('/^product_unametpl_(\d+)$/', $data, $mm) === 1) {
        $pid = (int) $mm[1];
        $p = product_by_id($pid);
        if (!$p) { $show('محصول پیدا نشد.', kb([admin_back('admin_products')])); return true; }
        $current = trim((string) ($p['username_template'] ?? ''));
        $default = reseller_username_default_template(
            (int) ($p['pg_enabled'] ?? 0) === 1 && (int) ($p['nx_enabled'] ?? 0) !== 1 ? 'pg' : 'nx');
        state_set($uid, 'input', 'edit_unametpl:' . $pid);
        admin_touch_state($uid);
        $show('<b>🧩 قالب نام تصادفی نمایندگی</b>' . "\n" . RULE . "\n"
            . 'قالب فعلی: ' . ($current !== '' ? '<code>' . h($current) . '</code>'
                : 'پیش‌فرض پنل (<code>' . h($default) . '</code>)') . "\n\n"
            . 'قالب تازه را بفرستید. جای‌نگهدارها:' . "\n"
            . '<code>{random}</code> بخش تصادفی یکتا' . "\n"
            . '<code>{order}</code> نشانه‌ی شماره سفارش' . "\n"
            . '<code>{user}</code> شناسه‌ی عددی مشتری' . "\n"
            . '<code>{product}</code> نام محصول' . "\n\n"
            . 'قالب باید دست‌کم یکی از <code>{random}</code> یا <code>{order}</code> را داشته باشد و نام ساخته‌شده از ۳۴ نویسه بیشتر نشود.'
            . "\n" . 'نمونه: <code>shop_{order}_{random}</code>' . "\n"
            . 'برای برگشت به قالب پیش‌فرض فعلی پنل، «پیش‌فرض» را بفرستید.',
            kb([[btn('✖️ انصراف', 'product_view_' . $pid, 'danger')], admin_back('product_view_' . $pid)]));
        return true;
    }

    if (preg_match('/^product_pgpanel_(\d+)$/', $data, $mm) === 1) {
        $pid = (int) $mm[1];
        $panels = pg_panels_all(true);
        if ($panels === []) {
            $show('هیچ پنل پاسارگارد فعالی وجود ندارد. ابتدا از «➕ افزودن پنل» یک پنل اضافه کنید.', kb([admin_back('product_view_' . $pid)]));
            return true;
        }
        $rows = [];
        foreach ($panels as $panel) {
            $rows[] = [btn('🛰 ' . (string) $panel['name'], 'product_pgsetpanel_' . $pid . '_' . (int) $panel['id'], '')];
        }
        $show('<b>🛰 انتخاب پنل پاسارگارد برای این پلن</b>' . "\n" . RULE . "\n" . 'پلن فقط از پنلی که اینجا انتخاب می‌کنید نمایندگی می‌سازد.',
            kb(array_merge($rows, [admin_back('product_view_' . $pid)])));
        return true;
    }

    if (preg_match('/^product_pgsetpanel_(\d+)_(\d+)$/', $data, $mm) === 1) {
        $pid = (int) $mm[1];
        $panelId = (int) $mm[2];
        $panel = pg_panel_by_id($panelId);
        if ($panel === null || (int) $panel['enabled'] !== 1) {
            $show('این پنل دیگر فعال یا موجود نیست.', kb([admin_back('product_view_' . $pid)]));
            return true;
        }
        $st = q('UPDATE products SET pg_panel_id = ? WHERE id = ?', [$panelId, $pid]);
        $show($st->rowCount() === 1 || product_by_id($pid) !== null
            ? '✅ پنل «' . h((string) $panel['name']) . '» به این پلن وصل شد.' : '⚠️ این پلن پیدا نشد.',
            kb([admin_back('product_view_' . $pid)]));
        return true;
    }

    if (preg_match('/^product_nxpanel_(\d+)$/', $data, $mm) === 1) {
        $pid = (int) $mm[1];
        $panels = nx_enabled_panels();
        if ($panels === []) {
            $show('هیچ پنل نکسورا / NX فعالی وجود ندارد. ابتدا از «➕ افزودن پنل» یک پنل اضافه کنید.', kb([admin_back('product_view_' . $pid)]));
            return true;
        }
        $rows = [];
        foreach ($panels as $panel) {
            $rows[] = [btn('🛰 ' . (string) $panel['name'], 'product_nxsetpanel_' . $pid . '_' . (int) $panel['id'], '')];
        }
        $show('<b>🛰 انتخاب پنل نکسورا / NX برای این پلن</b>' . "\n" . RULE . "\n" . 'پلن فقط از پنلی که اینجا انتخاب می‌کنید نمایندگی می‌سازد.',
            kb(array_merge($rows, [admin_back('product_view_' . $pid)])));
        return true;
    }

    if (preg_match('/^product_nxsetpanel_(\d+)_(\d+)$/', $data, $mm) === 1) {
        $pid = (int) $mm[1];
        $panelId = (int) $mm[2];
        $panel = nx_panel($panelId);
        if ($panel === null || (int) $panel['enabled'] !== 1) {
            $show('این پنل دیگر فعال یا موجود نیست.', kb([admin_back('product_view_' . $pid)]));
            return true;
        }
        $st = q('UPDATE products SET nx_panel_id = ? WHERE id = ?', [$panelId, $pid]);
        $show($st->rowCount() === 1 || product_by_id($pid) !== null
            ? '✅ پنل «' . h((string) $panel['name']) . '» به این پلن وصل شد.' : '⚠️ این پلن پیدا نشد.',
            kb([admin_back('product_view_' . $pid)]));
        return true;
    }

    if (preg_match('/^product_pname_(\d+)$/', $data, $mm) === 1) {
        state_set($uid, 'input', 'edit_pname:' . (int) $mm[1]);
        $show('نام جدید پلن را ارسال کنید (۲ تا ۱۲۰ نویسه). نمونه: پلن ۳۰ روزه ۲۰ گیگابایت',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], [admin_back('product_view_' . (int) $mm[1])]]));
        return true;
    }

    if (preg_match('/^product_pprice_(\d+)$/', $data, $mm) === 1) {
        state_set($uid, 'input', 'edit_pprice:' . (int) $mm[1]);
        $show('قیمت جدید را به تومان ارسال کنید. نمونه: ۳۵۰٬۰۰۰',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], [admin_back('product_view_' . (int) $mm[1])]]));
        return true;
    }

    if ($data === 'admin_report') {
        $show(report_text(), kb([
            [btn_url('👥 گروه گزارش باگ و مشکلات', 'https://t.me/SimorghBotGroup', '')],
            [btn_url('📣 کانال سیمرغ', 'https://t.me/SimorghFree', '')],
            admin_back('admin_home'),
        ]));
        return true;
    }

    if ($data === 'svc_search') {
        state_set($uid, 'input', 'svc_search');
        $show('<b>🔍 جست‌وجوی سرویس‌ها</b>' . "
" . RULE . "
" .
            'شناسه‌ی عددی کاربر را ارسال کنید تا سرویس‌های خریداری‌شده‌ی او نمایش داده شود.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_services')]));
        return true;
    }

    if ($data === 'users_search') {
        state_set($uid, 'input', 'user_search');
        $show('<b>🔍 جست‌وجوی کاربر</b>' . "\n" . RULE . "\n" .
            'شناسه‌ی عددی یا نام کاربری کاربر را ارسال کنید.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back_users($uid)]));
        return true;
    }

    if (preg_match('/^users_blocked_(\d+)$/', $data, $mm) === 1) {
        $totalBlocked = (int) scalar('SELECT COUNT(*) FROM users WHERE blocked = 1');
        $pages = max(1, (int) ceil($totalBlocked / USERS_PER_PAGE));
        $page = min(max(0, (int) $mm[1]), $pages - 1);
        $items = rows('SELECT user_id, first_name, username FROM users WHERE blocked = 1 ORDER BY user_id DESC LIMIT '
            . USERS_PER_PAGE . ' OFFSET ' . ($page * USERS_PER_PAGE));
        $rows = [];
        foreach ($items as $u) {
            $rows[] = [btn(mb_substr((string) ($u['first_name'] ?: 'بی‌نام'), 0, 30) . ' · ' . $u['user_id'], 'user_' . $u['user_id'], '')];
        }
        if ($items === []) {
            $rows[] = [btn('کاربر مسدودی وجود ندارد', 'admin_users', '')];
        }
        $nav = page_row('users_blocked_', $page, $pages);
        if ($nav !== []) {
            $rows[] = $nav;
        }
        $rows[] = admin_back_users($uid);
        $show('<b>🚫 کاربران مسدود</b>' . "\n" . RULE . "\n" . 'تعداد: ' . fa((string) $totalBlocked), kb($rows));
        return true;
    }

    if ($data === 'users_bulk') {
        if (admin_role($uid) === 'support') {
            $show('⚠️ این بخش برای سطح دسترسی شما فعال نیست.', kb([admin_back_users($uid)]));
            return true;
        }
        state_set($uid, 'input', 'bulk_amount');
        $show('<b>💳 تغییر موجودی همه‌ی کاربران</b>' . "\n" . RULE . "\n" .
            'مبلغ را به تومان ارسال کنید. عدد مثبت برای افزایش و عدد منفی برای کاهش. نمونه: ۵۰٬۰۰۰ یا ‎-۲۰٬۰۰۰.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back_users($uid)]));
        return true;
    }

    if (preg_match('/^bulk_yes_([a-f0-9]{16})$/', $data, $mm) === 1) {
        $pending = state_get($uid, 'bulk_pending');
        $parts = explode('|', $pending);
        if (admin_role($uid) === 'support' || count($parts) !== 2 || !admin_consume_token($uid, 'bulk_pending', $mm[1])) {
            $show('⚠️ این تأیید دیگر معتبر نیست. لطفاً دوباره شروع کنید.', kb([admin_back_users($uid)]));
            return true;
        }
        $amount = (int) $parts[1];
        if ($amount === 0 || abs($amount) > 1000000000) {
            $show('⚠️ مبلغ معتبر نیست.', kb([admin_back_users($uid)]));
            return true;
        }
        $st = q('UPDATE users SET balance = GREATEST(0, balance + ?) WHERE blocked = 0', [$amount]);
        $show('✅ <b>تغییر موجودی انجام شد</b>' . "\n" . RULE . "\n" .
            'مبلغ هر کاربر: ' . money($amount) . "\n" .
            'کاربران به‌روزشده: <b>' . fa((string) $st->rowCount()) . '</b>',
            kb([admin_back_users($uid)]));
        return true;
    }

    if (preg_match('/^bc_cancel_(\d+)$/', $data, $mm) === 1) {
        $job = one('SELECT * FROM broadcast_jobs WHERE id = ?', [(int) $mm[1]]);
        if ($job === null || $job['status'] !== 'running') {
            $show('این عملیات دیگر فعال نیست.', kb([admin_back('admin_home')]));
            return true;
        }
        $st = q("UPDATE broadcast_jobs SET status = 'cancelled' WHERE id = ? AND status = 'running'", [(int) $job['id']]);
        if ($st->rowCount() !== 1) {
            $show('این عملیات دیگر فعال نیست.', kb([admin_back('admin_home')]));
            return true;
        }
        if ((int) $job['progress_msg'] > 0) {
            delete_message((int) $job['admin_id'], (int) $job['progress_msg']);
        }
        send_text((int) $job['admin_id'], '<b>🚫 ارسال همگانی لغو شد</b>' . "\n" . RULE . "\n" .
            'موفق: <b>' . fa((string) $job['ok_count']) . '</b>' . "\n" .
            'ناموفق: <b>' . fa((string) $job['fail_count']) . '</b>' . "\n\n" .
            'پس از این، هیچ پیامی برای کاربران ارسال نخواهد شد.',
            kb([admin_back('admin_home')]));
        return true;
    }

    if ($data === 'bc_setup') {
        $key = setting_get('cron_key', '');
        if ($key === '') {
            $key = bin2hex(random_bytes(16));
            setting_set('cron_key', $key);
        }
        $url = rtrim((string) cfg('webapp_url', ''), '/') . '/cron.php?key=' . $key;
        $last = setting_get('cron_last', '');
        $show('<b>⏱ تنظیم زمان‌بندی ارسال همگانی</b>' . "\n" . RULE . "\n" .
            'ارسال همگانی از طریق یک کار زمان‌بندی‌شده روی هاست انجام می‌شود. این کار را یک بار تنظیم کنید:' . "\n\n" .
            '<b>۱.</b> در cPanel بخش Cron Jobs را باز کنید و زمان‌بندی را «هر دقیقه» (* * * * *) قرار دهید.' . "\n" .
            '<b>۲.</b> فرمان زیر را در فیلد فرمان وارد کنید:' . "\n" .
            '<code>wget -q -O /dev/null "' . h($url) . '"</code>' . "\n\n" .
            'آخرین اجرا: ' . ($last !== '' ? h($last) : 'هنوز اجرا نشده است'),
            kb([admin_back('admin_store')]));
        return true;
    }

    if ($data === 'admin_alabels') {
        $lines = ['<b>🧭 نام بخش‌های مدیریت</b>', RULE, 'برای تغییر نام، بخش موردنظر را انتخاب کنید.', ''];
        $rows = [];
        foreach (ADMIN_MENU_LABELS as $key => $default) {
            $rows[] = [btn(admin_label($key), 'alabel_' . $key, '')];
        }
        $rows[] = admin_back('admin_texts');
        $show(implode("\n", $lines), kb($rows));
        return true;
    }

    if (preg_match('/^alabel_([a-z]+)$/', $data, $mm) === 1 && isset(ADMIN_MENU_LABELS[$mm[1]])) {
        state_set($uid, 'input', 'alabel:' . $mm[1]);
        $show('<b>' . h(ADMIN_MENU_LABELS[$mm[1]]) . '</b>' . "\n" . RULE . "\n" .
            'نام جدید را ارسال کنید (۲ تا ۳۲ نویسه).' . "\n" .
            'برای بازگشت به نام پیش‌فرض، عبارت «پیش‌فرض» را ارسال کنید.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_alabels')]));
        return true;
    }

    if ($data === 'admin_plans') {
        $rows = [];
        foreach (plan_durations(false) as $pl) {
            $m = (int) $pl['months'];
            $rows[] = [btn(plan_title($m) . ((int) $pl['active'] === 1 ? ' · فعال' : ' · غیرفعال'), 'dur_def_' . $m, '')];
        }
        $rows[] = [btn('➕ افزودن دسته‌بندی', 'dur_add', '')];
        $rows[] = admin_back('admin_shop');
        $show('<b>📅 دسته‌بندی‌ها</b>' . "\n" . RULE . "\n" .
            'دسته‌بندی‌هایی که فعال باشند، در فروشگاه و مینی‌اپ نمایش داده می‌شوند.', kb($rows));
        return true;
    }

    if ($data === 'dur_add') {
        state_set($uid, 'input', 'dur_new_months');
        $show('<b>➕ افزودن دسته‌بندی</b>' . "\n" . RULE . "\n" .
            'تعداد ماه را ارسال کنید (عددی بین ۱ و ۳۶). نمونه: ۶',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_plans')]));
        return true;
    }

    if (preg_match('/^dur_def_(\d{1,2})$/', $data, $mm) === 1) {
        admin_dur_detail($chat, $old, (int) $mm[1]);
        return true;
    }

    if (preg_match('/^dur_rename_(\d{1,2})$/', $data, $mm) === 1) {
        state_set($uid, 'input', 'dur_name:' . (int) $mm[1]);
        $show('<b>✏️ تغییر نام دسته‌بندی</b>' . "\n" . RULE . "\n" .
            'نام جدید را ارسال کنید (۲ تا ۳۰ نویسه). برای بازگشت به نام پیش‌فرض، عبارت «پیش‌فرض» را ارسال کنید.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('dur_def_' . (int) $mm[1])]));
        return true;
    }

    if (preg_match('/^dur_toggle_(\d{1,2})$/', $data, $mm) === 1) {
        $months = (int) $mm[1];
        $p = plan_find($months);
        if ($p === null) {
            $show('⚠️ این دسته‌بندی پیدا نشد.', kb([admin_back('admin_plans')]));
            return true;
        }
        if ((int) $p['active'] === 1 && (int) scalar('SELECT COUNT(*) FROM plan_durations WHERE active = 1') <= 1) {
            $show('⚠️ حداقل یک دسته‌بندی باید فعال باقی بماند.', kb([admin_back('dur_def_' . $months)]));
            return true;
        }
        $st = q('UPDATE plan_durations SET active = 1 - active WHERE months = ?', [$months]);
        if ($st->rowCount() !== 1) {
            $show('⚠️ این دسته‌بندی پیدا نشد.', kb([admin_back('admin_plans')]));
            return true;
        }
        admin_dur_detail($chat, $old, $months);
        return true;
    }

    if (preg_match('/^dur_delete_(\d{1,2})$/', $data, $mm) === 1) {
        $months = (int) $mm[1];
        $count = (int) scalar('SELECT COUNT(*) FROM products WHERE plan = ?', [$months]);
        if ($count > 0) {
            $show('⚠️ این دسته‌بندی دارای ' . fa((string) $count) . ' پلن است و قابل حذف نیست.' . "\n" .
                'برای پنهان کردن آن، مدت را غیرفعال کنید.', kb([admin_back('dur_def_' . $months)]));
            return true;
        }
        $show('<b>🗑 حذف دسته‌بندی</b>' . "\n" . RULE . "\n" .
            'دسته‌بندی <b>' . h(plan_title($months)) . '</b> برای همیشه حذف می‌شود. آیا تأیید می‌کنید؟',
            kb([[btn('✅ بله، حذف شود', 'dur_delok_' . $months, '')], admin_back('dur_def_' . $months)]));
        return true;
    }

    if (preg_match('/^dur_delok_(\d{1,2})$/', $data, $mm) === 1) {
        $months = (int) $mm[1];
        $count = (int) scalar('SELECT COUNT(*) FROM products WHERE plan = ?', [$months]);
        if ($count > 0) {
            $show('⚠️ این دسته‌بندی دیگر قابل حذف نیست، زیرا پلن دارد.', kb([admin_back('admin_plans')]));
            return true;
        }
        $st = q('DELETE FROM plan_durations WHERE months = ?', [$months]);
        $show($st->rowCount() === 1 ? '✅ دسته‌بندی حذف شد.' : '⚠️ این دسته‌بندی پیدا نشد.', kb([admin_back('admin_plans')]));
        return true;
    }

    if ($data === 'admin_texts') {
        $rows = [];
        foreach (bot_text_parts() as $key => $part) {
            $rows[] = [btn($part['title'], 'txt_def_' . $key, '')];
        }
        $rows[] = [btn('🏪 نام فروشگاه', 'store_name', ''), btn('🔤 متن دکمه‌ها', 'admin_labels', '')];
        $rows[] = [btn('🧭 نام بخش‌های مدیریت', 'admin_alabels', ''), btn('❓ پرسش‌های متداول', 'admin_faqs', '')];
        $rows[] = admin_back('admin_store');
        $show('<b>✏️ متن‌های ربات</b>' . "\n" . RULE . "\n" .
            'متنی را که می‌خواهید تغییر دهید انتخاب کنید.', kb($rows));
        return true;
    }

    if (preg_match('/^txt_def_([a-z_]+)$/', $data, $mm) === 1 && isset(bot_text_parts()[$mm[1]])) {
        admin_text_detail($chat, $old, $mm[1]);
        return true;
    }

    if (preg_match('/^txt_edit_([a-z_]+)$/', $data, $mm) === 1 && isset(bot_text_parts()[$mm[1]])) {
        $part = bot_text_parts()[$mm[1]];
        state_set($uid, 'input', 'txt:' . $mm[1]);
        $show('<b>✏️ ویرایش: ' . h($part['title']) . '</b>' . "\n" . RULE . "\n" .
            h($part['hint']) . "\n\n" .
            'متن جدید را ارسال کنید. برای بازگشت به متن پیش‌فرض، عبارت «پیش‌فرض» را ارسال کنید.',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('txt_def_' . $mm[1])]));
        return true;
    }

    if (preg_match('/^txt_reset_([a-z_]+)$/', $data, $mm) === 1 && isset(bot_text_parts()[$mm[1]])) {
        setting_set(bot_text_parts()[$mm[1]]['setting'], '');
        $show('✅ متن به حالت پیش‌فرض بازگشت.', kb([admin_back('txt_def_' . $mm[1])]));
        return true;
    }

    if ($data === 'admin_backup') {
        $h = backup_interval();
        $last = (string) setting_get('backup_last', '');
        $label = $h > 0 ? 'هر ' . fa((string) $h) . ' ساعت' : 'خاموش';
        $show('<b>📦 پشتیبان‌گیری از پایگاه‌داده</b>' . "\n" . RULE . "\n" .
            'وضعیت: <b>' . $label . '</b>' . "\n" .
            'آخرین پشتیبان: ' . ($last !== '' ? h($last) : 'هنوز ساخته نشده') . "\n\n" .
            'فایل پشتیبان به بخش «پشتیبان‌گیری» گروه گزارش‌ها ارسال می‌شود. فقط ۱۰ فایل آخر نگه داشته می‌شود.',
            kb([
                [btn('⛔ خاموش', 'bkp_set_0', ''), btn('هر ۱ ساعت', 'bkp_set_1', '')],
                [btn('هر ۳ ساعت', 'bkp_set_3', ''), btn('هر ۵ ساعت', 'bkp_set_5', '')],
                [btn('هر ۱۰ ساعت', 'bkp_set_10', ''), btn('هر ۲۴ ساعت', 'bkp_set_24', '')],
                [btn('📦 ارسال پشتیبان همین حالا', 'bkp_now', '')],
                admin_back('admin_store'),
            ]));
        return true;
    }

    if (preg_match('/^bkp_set_(\d{1,2})$/', $data, $mm) === 1 && in_array((int) $mm[1], [0, 1, 3, 5, 10, 24], true)) {
        setting_set('backup_hours', $mm[1]);
        $show('✅ زمان‌بندی پشتیبان ذخیره شد.', kb([admin_back('admin_backup')]));
        return true;
    }

    if ($data === 'bkp_now') {
        if (report_chat() === '') {
            $show('⚠️ ابتدا گروه گزارش‌ها را تنظیم کنید.', kb([admin_back('admin_backup')]));
            return true;
        }
        $ok = backup_run();
        $show($ok ? '✅ فایل پشتیبان به گروه گزارش‌ها ارسال شد.' : '⚠️ ارسال پشتیبان انجام نشد؛ گزارش آن در بخش خطاها ثبت شد.',
            kb([admin_back('admin_backup')]));
        return true;
    }

    if ($data === 'admin_faqs' || preg_match('/^admin_faqs_(\d+)$/', $data, $mm) === 1) {
        $page = isset($mm[1]) ? (int) $mm[1] : 0;
        $totalFaqs = (int) scalar('SELECT COUNT(*) FROM faqs');
        $pages = max(1, (int) ceil($totalFaqs / 15));
        $page = min(max(0, $page), $pages - 1);
        $rows = [];
        foreach (rows('SELECT id, question, active FROM faqs ORDER BY id LIMIT 15 OFFSET ' . ($page * 15)) as $f) {
            $label = mb_substr((string) $f['question'], 0, 36) . ((int) $f['active'] === 1 ? '' : ' · پنهان');
            $rows[] = [btn($label, 'faqadm_def_' . (int) $f['id'], '')];
        }
        $nav = page_row('admin_faqs_', $page, $pages);
        if ($nav !== []) {
            $rows[] = $nav;
        }
        $rows[] = [btn('➕ افزودن پرسش', 'faqadm_add', '')];
        $rows[] = admin_back('admin_texts');
        $show('<b>❓ پرسش‌های متداول</b>' . "\n" . RULE . "\n" .
            'تعداد: <b>' . fa((string) $totalFaqs) . '</b>' . "\n" .
            'پرسش موردنظر را انتخاب کنید یا پرسش جدید اضافه کنید.', kb($rows));
        return true;
    }

    if ($data === 'faqadm_add') {
        setting_set('faqdraft:' . $uid, '');
        state_set($uid, 'input', 'faqadm_newq');
        $show('<b>➕ افزودن پرسش متداول</b>' . "\n" . RULE . "\n" .
            'پرسش را ارسال کنید (۳ تا ۱۵۰ نویسه).',
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('admin_faqs')]));
        return true;
    }

    if (preg_match('/^faqadm_def_(\d+)$/', $data, $mm) === 1) {
        admin_faq_detail($chat, $old, (int) $mm[1]);
        return true;
    }

    if (preg_match('/^faqadm_q_(\d+)$/', $data, $mm) === 1) {
        state_set($uid, 'input', 'faqadm_editq:' . (int) $mm[1]);
        $show('<b>✏️ ویرایش پرسش</b>' . "\n" . RULE . "\nپرسش جدید را ارسال کنید (۳ تا ۱۵۰ نویسه).",
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('faqadm_def_' . (int) $mm[1])]));
        return true;
    }

    if (preg_match('/^faqadm_a_(\d+)$/', $data, $mm) === 1) {
        state_set($uid, 'input', 'faqadm_edita:' . (int) $mm[1]);
        $show('<b>✏️ ویرایش پاسخ</b>' . "\n" . RULE . "\nپاسخ جدید را ارسال کنید (۲ تا ۳۰۰۰ نویسه). می‌توانید چند سطر بنویسید.",
            kb([[btn('✖️ انصراف', 'admin_cancel', '')], admin_back('faqadm_def_' . (int) $mm[1])]));
        return true;
    }

    if (preg_match('/^faqadm_t_(\d+)$/', $data, $mm) === 1) {
        $st = q('UPDATE faqs SET active = 1 - active WHERE id = ?', [(int) $mm[1]]);
        if ($st->rowCount() !== 1) {
            $show('⚠️ این پرسش پیدا نشد.', kb([admin_back('admin_faqs')]));
            return true;
        }
        admin_faq_detail($chat, $old, (int) $mm[1]);
        return true;
    }

    if (preg_match('/^faqadm_del_(\d+)$/', $data, $mm) === 1) {
        $f = one('SELECT question FROM faqs WHERE id = ?', [(int) $mm[1]]);
        if ($f === null) {
            $show('⚠️ این پرسش پیدا نشد.', kb([admin_back('admin_faqs')]));
            return true;
        }
        $show('<b>🗑 حذف پرسش متداول</b>' . "\n" . RULE . "\n" . 'پرسش «<b>' . h(mb_substr((string) $f['question'], 0, 80)) . '</b>» برای همیشه حذف می‌شود. آیا تأیید می‌کنید؟',
            kb([[btn('✅ بله، حذف شود', 'faqadm_delok_' . (int) $mm[1], '')], admin_back('faqadm_def_' . (int) $mm[1])]));
        return true;
    }

    if (preg_match('/^faqadm_delok_(\d+)$/', $data, $mm) === 1) {
        $st = q('DELETE FROM faqs WHERE id = ?', [(int) $mm[1]]);
        $show($st->rowCount() === 1 ? '✅ پرسش متداول حذف شد.' : '⚠️ این پرسش پیدا نشد.', kb([admin_back('admin_faqs')]));
        return true;
    }

    if ($data === 'reports_oldclean') {
        $show('<b>🗑 حذف تاپیک‌های قدیمی</b>' . "\n" . RULE . "\n" .
            'تاپیک‌های نسخه‌ی قبلی گروه (سفارش‌ها، پرداخت‌ها، کیف پول، تست‌ها، پشتیبانی و کاربران قدیمی) با همه‌ی پیام‌هایشان حذف می‌شوند. '
            . 'پنج تاپیک فعلی تغییری نمی‌کنند. آیا تأیید می‌کنید؟',
            kb([[btn('✅ بله، حذف شوند', 'reports_oldclean_ok', '')], admin_back('admin_reports')]));
        return true;
    }

    if ($data === 'reports_oldclean_ok') {
        if (report_chat() === '') {
            $show('⚠️ گروه گزارش‌ها تنظیم نشده است.', kb([admin_back('admin_reports')]));
            return true;
        }
        $r = delete_legacy_report_topics();
        $show('<b>✅ پاک‌سازی انجام شد</b>' . "\n" . RULE . "\n" .
            'حذف‌شده: <b>' . fa((string) $r['deleted']) . '</b>' . "\n" .
            'ناموفق: <b>' . fa((string) $r['failed']) . '</b>' .
            ($r['failed'] > 0 ? "\n\nتاپیک‌های ناموفق احتمالاً قبلاً حذف شده‌اند." : ''),
            kb([admin_back('admin_reports')]));
        return true;
    }

    if (str_starts_with($data, 'res_')) {
        return admin_res_callback($data, $uid, $chat, $old);
    }

    return false;
}
