<?php
/**
 * بخش کاربر: منوها، خرید، کیف پول، تست رایگان، پنل‌ها، حساب، زیرمجموعه‌گیری و پشتیبانی.
 * هر صفحه با ارسال پیام جدید جایگزین صفحه‌ی قبلی می‌شود.
 */
declare(strict_types=1);

/** حالت‌های ورودی کاربر را پاک می‌کند تا با ناوبری به بخش دیگر، پیام بعدی اشتباه مصرف نشود. */
function clear_input_states(int $uid): void
{
    foreach (['discount_for', 'wallet_amount', 'wallet_receipt', 'receipt_order', 'support', 'ureply',
              'buy_username', 'order_newname'] as $name) {
        state_set($uid, $name, '');
    }
}

/** زیرمجموعه‌گیری فقط بعد از رد شدن از دروازه‌ها ثبت می‌شود؛ پاداش با اولین خرید داده می‌شود. */
function maybe_apply_pending_referral(int $uid): void
{
    $referrer = (int) setting_get('pending_ref_' . $uid, '0');
    if ($referrer > 0) {
        setting_set('pending_ref_' . $uid, '');
        apply_referral($uid, $referrer);
    }
}

/** نقطه‌ی ورود همه‌ی به‌روزرسانی‌های تلگرام. */
function handle_update(array $update): void
{
    // ربات فقط در گفتگوی خصوصی با کاربران پاسخ می‌دهد؛ پیام‌های گروه‌ها (از جمله گروه گزارش‌ها) نادیده گرفته می‌شوند
    $chatType = (string) ($update['message']['chat']['type'] ?? ($update['callback_query']['message']['chat']['type'] ?? 'private'));
    if ($chatType !== 'private') {
        return;
    }
    $GLOBALS['sb_callback_id'] = (string) ($update['callback_query']['id'] ?? '');
    // حالت تعمیر: وقتی ربات غیرفعال است، کاربران عادی فقط پیام تعمیر را می‌بینند؛ مدیران همیشه دسترسی دارند.
    $fromId = (int) ($update['message']['from']['id'] ?? ($update['callback_query']['from']['id'] ?? 0));
    if ($fromId > 0 && !is_admin($fromId) && !feature_on('bot_enabled')) {
        $chatId = (int) ($update['message']['chat']['id'] ?? ($update['callback_query']['message']['chat']['id'] ?? 0));
        if (isset($update['callback_query'])) {
            answer_callback('ربات موقتاً در دسترس نیست.', true);
        }
        if ($chatId > 0) {
            send_text($chatId, bot_text('maintenance'));
        }
        return;
    }
    // تأیید خودکار فقط از مسیر زمان‌بندی‌شده (cron) اجرا می‌شود؛
    // پیام یا کلیک کاربر نباید باعث تأیید رسید مالی شود.
    try {
        if (isset($update['callback_query'])) {
            handle_callback($update['callback_query']);
        } elseif (isset($update['message'])) {
            handle_message($update['message']);
        }
    } catch (Throwable $e) {
        error_log('[SimorghBot] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        $who = (int) ($update['message']['from']['id'] ?? ($update['callback_query']['from']['id'] ?? 0));
        $what = (string) ($update['message']['text'] ?? ($update['callback_query']['data'] ?? ''));
        try {
            report_error('bot', $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')', $who, $what);
        } catch (Throwable $ignored) {
        }
        $chatId = (int) ($update['message']['chat']['id'] ?? ($update['callback_query']['message']['chat']['id'] ?? 0));
        if ($chatId > 0) {
            try {
                send_text($chatId, 'مشکلی پیش آمد؛ دوباره تلاش کنید.');
            } catch (Throwable $ignored) {
            }
        }
    }
}

function force_join_screen(int $chat, ?int $old): void
{
    $rows = [];
    foreach (rows('SELECT channel, title FROM force_join ORDER BY id') as $r) {
        $channel = trim((string) $r['channel']);
        $name = ltrim(str_replace('https://t.me/', '', $channel), '@/');
        $isInvite = str_starts_with($channel, 'https://t.me/+') || str_starts_with($channel, 'https://t.me/joinchat/');
        $isUsername = preg_match('/^[A-Za-z][A-Za-z0-9_]{3,}$/', $name) === 1;
        $label = (string) $r['title'] !== '' ? (string) $r['title']
            : ($isUsername ? '@' . $name : 'کانال');
        if ($isInvite) {
            $rows[] = [btn_url('📢 ' . $label, $channel, 'primary')];
        } elseif ($isUsername) {
            $rows[] = [btn_url('📢 ' . $label, 'https://t.me/' . $name, 'primary')];
        } else {
            // کانال خصوصی با شناسه‌ی عددی: لینک دعوت از خود تلگرام گرفته می‌شود
            // تا کاربر راهی برای عضو شدن داشته باشد.
            $invite = '';
            if (preg_match('/^-\d+$/', $channel) === 1) {
                $chatInfo = tg('getChat', ['chat_id' => (int) $channel]);
                $invite = (string) ($chatInfo['result']['invite_link'] ?? '');
            }
            $rows[] = $invite !== ''
                ? [btn_url('📢 ' . $label, $invite, 'primary')]
                : [btn('📢 ' . $label, 'noop', 'primary')];
        }
    }
    $rows[] = [btn('✅ بررسی عضویت', 'check_join', 'success')];
    screen($chat, $old, bot_text('force_intro'), kb($rows, false));
}

/** منوی اصلی بدون پیام خوش‌آمد (برای دکمه‌ی بازگشت). */
function show_menu(int $chat, int $uid, ?int $old = null): void
{
    if (menu_style() === 'keyboard') {
        send_text($chat, '<b>منوی اصلی</b>' . "\n" . 'از منو انتخاب کنید.', reply_menu_markup($uid));
        setting_set('keyboard_active_' . $uid, '1');
        if ($old !== null && $old > 0) {
            delete_message($chat, $old);
        }
        return;
    }
    if (setting_get('keyboard_active_' . $uid, '0') === '1') {
        hide_reply_keyboard($chat);
        setting_set('keyboard_active_' . $uid, '0');
    }
    screen($chat, $old, '<b>منوی اصلی</b>' . "\n" . 'از منو انتخاب کنید.', main_menu_markup($uid));
}

/**
 * توکن یک‌بارمصرف دکمه‌های خرید همین صفحه‌ی تأیید؛ کلیک دوم روی همان دکمه
 * (یا دکمه‌ی صفحه‌ی قبلی) خرید دوم نمی‌سازد.
 */
function buy_nonce_new(int $uid, int $productId): string
{
    $nonce = bin2hex(random_bytes(8));
    state_set($uid, 'buy_nonce', $nonce . '|' . $productId);
    return $nonce;
}

/** مصرف اتمیک توکن خرید؛ فقط نخستین کلیک معتبر است. */
function buy_nonce_consume(int $uid, int $productId, string $nonce): bool
{
    if ($nonce === '') {
        return false;
    }
    $st = q("UPDATE settings SET v = '' WHERE k = ? AND v = ?",
        ['st:' . $uid . ':buy_nonce', $nonce . '|' . $productId]);
    return $st->rowCount() === 1;
}

/** شیوه‌ی نام کاربری نمایندگی محصول: random (تصادفی)، customer (دلخواه مشتری) یا choice (انتخاب مشتری). */
function bot_username_mode(array $product): string
{
    $mode = (string) ($product['username_mode'] ?? 'random');
    return in_array($mode, ['random', 'customer', 'choice'], true) ? $mode : 'random';
}

/** آیا پیش از پرداخت باید نام کاربری از مشتری گرفته شود؟ فقط نمایندگی نکسورا / NX و پاسارگارد. */
function bot_needs_username(array $product): bool
{
    return ((int) ($product['nx_enabled'] ?? 0) === 1 || (int) ($product['pg_enabled'] ?? 0) === 1)
        && bot_username_mode($product) !== 'random';
}

/**
 * نام انتخاب‌شده برای همین صفحه‌ی تأیید خرید؛ به توکن خرید و محصول گره خورده است تا
 * انتخاب قدیمی یا صفحه‌ی قبلی وارد خرید دیگری نشود. null یعنی هنوز انتخابی نشده است،
 * رشته‌ی خالی یعنی مشتری نام تصادفی را انتخاب کرده است.
 */
function bot_chosen_username(int $uid, int $productId, string $nonce): ?string
{
    $parts = explode('|', state_get($uid, 'buy_chosen'), 3);
    if (count($parts) !== 3 || $nonce === '' || !hash_equals($parts[0], $nonce)
        || (int) $parts[1] !== $productId) {
        return null;
    }
    return $parts[2];
}

/** دکمه‌های انصراف و بازگشت مرحله‌ی انتخاب نام کاربری. */
function bot_username_nav_rows(int $productId): array
{
    return [[btn('✖️ انصراف', 'buy_panel', 'danger')], back_row('buy_' . $productId)];
}

/** پرسش «نام تصادفی یا نام دلخواه» برای محصولی که انتخاب نام را به مشتری سپرده است. */
function show_username_choice(int $chat, int $uid, string $method, int $productId, string $nonce, ?int $old): void
{
    $product = product_by_id($productId);
    $kind = $product !== null && (int) ($product['nx_enabled'] ?? 0) === 1 ? 'نکسورا / NX' : 'پاسارگارد';
    screen($chat, $old, '<b>نام کاربری نمایندگی ' . $kind . '</b>' . "\n" . RULE . "\n"
        . 'نام کاربری ورود به پنل نمایندگی را چطور می‌خواهید؟' . "\n"
        . 'با «نام دلخواه» خودتان نام را انتخاب می‌کنید؛ با «نام تصادفی» سامانه یک نام یکتا برایتان می‌سازد.',
        kb(array_merge([
            [btn('✏️ نام دلخواه', 'buy_uname_custom_' . $method . '_' . $productId . '_' . $nonce, 'success')],
            [btn('🎲 نام تصادفی', 'buy_uname_random_' . $method . '_' . $productId . '_' . $nonce, '')],
        ], bot_username_nav_rows($productId))));
}

/** گرفتن نام دلخواه از مشتری؛ خطای اعتبارسنجی یا گرفته بودن نام با همین صفحه دوباره پرسیده می‌شود. */
function show_username_prompt(int $chat, int $uid, string $method, int $productId, string $nonce,
    ?int $old, string $error = ''): void
{
    state_set($uid, 'buy_username', $method . '|' . $productId . '|' . $nonce);
    $product = product_by_id($productId);
    $kind = $product !== null && (int) ($product['nx_enabled'] ?? 0) === 1 ? 'نکسورا / NX' : 'پاسارگارد';
    $text = '<b>نام کاربری دلخواه نمایندگی ' . $kind . '</b>' . "\n" . RULE . "\n";
    if ($error !== '') {
        $text .= '⚠️ ' . h($error) . "\n\n";
    }
    $text .= 'نام کاربری ورود به پنل نمایندگی را بفرستید.' . "\n"
        . 'نام باید ۳ تا ۳۴ نویسه، با حرف انگلیسی شروع شود و فقط حرف و عدد انگلیسی و _ و - و . داشته باشد.'
        . "\n" . 'نمونه: <code>my_shop1</code>';
    screen($chat, $old, $text, kb(bot_username_nav_rows($productId)));
}

/**
 * اگر محصول نام کاربری می‌خواهد و برای این توکن خرید هنوز انتخابی نشده است، مرحله‌ی
 * نام را نشان می‌دهد و true برمی‌گرداند؛ توکن خرید در این مرحله مصرف نمی‌شود تا
 * کلیک دوم روی دکمه‌ی پرداخت خرید دوم نسازد.
 */
function bot_username_step(int $chat, int $uid, string $method, array $product, string $nonce, ?int $old): bool
{
    if (!bot_needs_username($product)
        || state_get($uid, 'buy_nonce') !== $nonce . '|' . (int) $product['id']
        || bot_chosen_username($uid, (int) $product['id'], $nonce) !== null) {
        return false;
    }
    if (bot_username_mode($product) === 'choice') {
        show_username_choice($chat, $uid, $method, (int) $product['id'], $nonce, $old);
    } else {
        show_username_prompt($chat, $uid, $method, (int) $product['id'], $nonce, $old);
    }
    return true;
}

/** صفحه‌ی تأیید خرید: قیمت، کد تخفیف (اگر باشد) و روش پرداخت. */
function show_product_confirm(int $chat, int $uid, int $productId, ?int $old = null, array $unameCtx = []): void
{
    $p = product_by_id($productId);
    if ($p === null || !plan_is_active((int) $p['plan'])) {
        screen($chat, $old, 'این پلن فعلاً در دسترس نیست.', kb([back_row('buy_panel')]));
        return;
    }
    $user = get_user($uid);
    $code = current_discount($uid);
    $discount = null;
    $note = '';
    if ($code !== null) {
        $checked = discount_validate($code, $uid);
        if (isset($checked['error'])) {
            state_set($uid, 'discount', '');
            $note = $checked['error'];
        } else {
            $discount = $checked['discount'];
        }
    }
    $pricing = price_with_discount((int) $p['price'], $discount);
    $lines = ['<b>تأیید خرید</b>', RULE,
        'پلن: <b>' . h((string) $p['name']) . '</b>',
        'قیمت: ' . money($p['price']) . ' تومان'];
    if ($discount !== null) {
        $lines[] = 'کد تخفیف <code>' . h($discount['code']) . '</code> (' . fa((string) $discount['percent']) . '٪): '
            . money($pricing['discount']) . ' تومان';
    }
    if ($note !== '') {
        $lines[] = '<i>' . h($note) . '</i>';
    }
    $lines[] = '<b>مبلغ قابل پرداخت: ' . money($pricing['price']) . ' تومان</b>';
    $lines[] = 'موجودی کیف پول: ' . money($user['balance'] ?? 0) . ' تومان';
    // بازگشت از مرحله‌ی نام کاربری با همان توکن خرید انجام می‌شود تا انتخاب نام معتبر بماند.
    $nonce = (string) ($unameCtx['nonce'] ?? '');
    if ($nonce === '' || state_get($uid, 'buy_nonce') !== $nonce . '|' . $productId) {
        $nonce = buy_nonce_new($uid, $productId);
        $unameCtx = [];
    }
    if (bot_needs_username($p)) {
        $chosen = bot_chosen_username($uid, $productId, $nonce);
        if ($chosen === null) {
            $lines[] = bot_username_mode($p) === 'choice'
                ? 'نام کاربری نمایندگی: پس از انتخاب روش پرداخت، نام تصادفی یا نام دلخواه را انتخاب می‌کنید.'
                : 'نام کاربری نمایندگی: پس از انتخاب روش پرداخت، نام دلخواهتان را وارد می‌کنید.';
        } elseif ($chosen === '') {
            $lines[] = 'نام کاربری نمایندگی: <b>تصادفی</b> (سامانه می‌سازد)';
        } else {
            $lines[] = 'نام کاربری نمایندگی: <code>' . h($chosen) . '</code>';
        }
    }
    $rows = [
        [btn('پرداخت از کیف پول', 'wallet_buy_' . $productId . '_' . $nonce, color_of('buy'))],
        [btn('پرداخت کارت‌به‌کارت', 'card_buy_' . $productId . '_' . $nonce, color_of('buy'))],
    ];
    if (bot_needs_username($p) && bot_chosen_username($uid, $productId, $nonce) !== null) {
        $rows[] = [btn('✏️ تغییر نام کاربری', 'buy_uname_ask_wallet_' . $productId . '_' . $nonce, '')];
    }
    $rows[] = $discount === null
        ? [btn('کد تخفیف دارم', 'disc_enter_' . $productId . '_' . $nonce, '')]
        : [btn('حذف کد تخفیف', 'disc_clear_' . $productId . '_' . $nonce, '')];
    $rows[] = back_row('plan_' . (int) $p['plan']);
    screen($chat, $old, implode("\n", $lines), kb($rows));
}

/** برچسب فارسی نوع نمایندگی؛ «نکسورا / NX» و «پاسارگارد». */
function bot_reseller_kind_label(string $kind): string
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
function bot_reseller_status_label(array $row): string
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

/** حجم بایتی را به گیگابایت خوانا تبدیل می‌کند. */
function bot_gb_text($bytes): string
{
    $gb = max(0, (int) $bytes) / 1073741824;
    $text = $gb >= 100 ? number_format($gb, 0) : rtrim(rtrim(number_format($gb, 2), '0'), '.');
    return fa($text === '' ? '0' : $text) . ' گیگابایت';
}

/** تاریخ پایان اعتبار و روزهای باقی‌مانده/گذشته از انقضا. */
function bot_expiry_text($expiresAt): string
{
    $expires = trim((string) $expiresAt);
    $ts = $expires !== '' ? strtotime($expires) : false;
    if ($ts === false) {
        return 'ثبت نشده است';
    }
    $date = date('Y/m/d', $ts);
    $diff = $ts - time();
    if ($diff >= 0) {
        return $date . ' (' . fa((string) (int) ceil($diff / 86400)) . ' روز باقی مانده است)';
    }
    return $date . ' (' . fa((string) (int) ceil(abs($diff) / 86400)) . ' روز از انقضا گذشته است)';
}

/** آدرس ورود پنل نماینده از ردیف نماینده یا پنل متصل آن. */
function bot_reseller_panel_url(string $kind, array $row): string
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

/**
 * نماینده‌ی متناظر یک پنل «پنل‌های من»؛ null یعنی پنل دستی است.
 * مالکیت نماینده هم بررسی می‌شود تا اطلاعات نماینده‌ی کاربر دیگر نشان داده نشود.
 */
function bot_panel_reseller(array $panel, int $uid): ?array
{
    $orderId = trim((string) ($panel['order_id'] ?? ''));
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

/** مشخصات محصول تمدید: حجم، مدت و سقف کاربر از snapshot همان محصول. */
function bot_renew_product_specs(array $product, string $kind): array
{
    $snap = order_snapshot_from_product($product);
    if ((string) $snap['kind'] === $kind) {
        return ['data_gb' => (int) $snap['data_gb'], 'days' => (int) $snap['days'],
            'max_users' => (int) $snap['max_users']];
    }
    $prefix = $kind === 'nx' ? 'nx_' : 'pg_';
    return [
        'data_gb' => (int) ($product['data_gb'] ?? $product[$prefix . 'data_gb'] ?? 0),
        'days' => (int) ($product['days'] ?? $product[$prefix . 'days'] ?? 0),
        'max_users' => (int) ($product['max_users'] ?? $product[$prefix . 'max_users'] ?? 0),
    ];
}

/** محصولات فعال تمدید همین نوع و پنل؛ فهرست خالی یعنی محصول تمدیدی تعریف نشده است. */
function bot_renew_products(string $kind, array $row): array
{
    if (!function_exists('reseller_renew_products')) {
        return [];
    }
    $panelId = (int) ($row['panel_id'] ?? 0);
    if ($kind === 'pg' && $panelId <= 0 && function_exists('pg_default_panel')) {
        $default = pg_default_panel();
        $panelId = is_array($default) ? (int) ($default['id'] ?? 0) : 0;
    }
    $products = reseller_renew_products($kind, $panelId);
    return is_array($products) ? array_values(array_filter($products, 'is_array')) : [];
}

/** خط‌های اطلاعات نمایندگی برای صفحه‌ی جزئیات پنل. */
function bot_reseller_detail_lines(string $kind, array $row, int $uid): array
{
    $limit = max(0, (int) ($row['data_limit'] ?? 0));
    $used = max(0, (int) ($row['used_traffic'] ?? 0));
    $lines = [
        'نوع نمایندگی: <b>' . h(bot_reseller_kind_label($kind)) . '</b>',
        'وضعیت: <b>' . h(bot_reseller_status_label($row)) . '</b>',
        'سهمیه‌ی حجم: <b>' . ($limit > 0 ? bot_gb_text($limit) : 'ثبت نشده است') . '</b>',
        'حجم مصرف‌شده: <b>' . bot_gb_text($used) . '</b>',
        'حجم باقی‌مانده: <b>' . ($limit > 0 ? bot_gb_text(max(0, $limit - $used)) : 'ثبت نشده است') . '</b>',
        'سقف کاربر: <b>' . fa((string) max(0, (int) ($row['max_users'] ?? 0))) . ' نفر</b>',
        'تاریخ پایان اعتبار: <b>' . bot_expiry_text($row['expires_at'] ?? '') . '</b>',
    ];
    $synced = trim((string) ($row['synced_at'] ?? ''));
    if ($synced !== '') {
        $lines[] = 'حجم مصرفی بر اساس آخرین همگام‌سازی (' . h($synced) . ') است.';
    }
    $panelUrl = bot_reseller_panel_url($kind, $row);
    if ($panelUrl !== '') {
        $lines[] = 'آدرس ورود پنل: <code>' . h($panelUrl) . '</code>';
    }
    $username = trim((string) ($row['username'] ?? ''));
    if ($username !== '') {
        $lines[] = 'نام کاربری: <code>' . h($username) . '</code>';
    }
    if (!empty($row['order_id']) && function_exists('reseller_credentials_for_order')) {
        try {
            $creds = reseller_credentials_for_order((string) $row['order_id']);
            if (is_array($creds) && trim((string) ($creds['password'] ?? '')) !== '') {
                $lines[] = 'رمز عبور: <code>' . h(trim((string) $creds['password'])) . '</code>';
            }
        } catch (Throwable $ignored) {
        }
    }
    return $lines;
}

/** فهرست محصولات تمدید همین نماینده. */
function show_renew_products(int $chat, int $uid, int $panelId, ?int $old): void
{
    $panel = one('SELECT * FROM panels WHERE id = ? AND user_id = ?', [$panelId, $uid]);
    $reseller = $panel !== null ? bot_panel_reseller($panel, $uid) : null;
    if ($panel === null || $reseller === null) {
        screen($chat, $old, 'این پنل پیدا نشد.', kb([back_row('my_panels')]));
        return;
    }
    $kind = $reseller['kind'];
    $row = $reseller['row'];
    $products = bot_renew_products($kind, $row);
    $head = '<b>تمدید نمایندگی ' . h(bot_reseller_kind_label($kind)) . '</b>' . "\n" . RULE . "\n"
        . 'نام کاربری نماینده: <code>' . h((string) ($row['username'] ?? '')) . '</code>' . "\n"
        . 'وضعیت: <b>' . h(bot_reseller_status_label($row)) . '</b>' . "\n"
        . 'تاریخ پایان اعتبار: <b>' . bot_expiry_text($row['expires_at'] ?? '') . '</b>' . "\n\n";
    if (in_array((string) ($row['status'] ?? ''), ['deleted', 'creating'], true)) {
        screen($chat, $old, $head . ((string) $row['status'] === 'deleted'
            ? 'این نمایندگی حذف شده است و امکان تمدید آن وجود ندارد.'
            : 'ساخت این نمایندگی هنوز کامل نشده است؛ پس از کامل شدن ساخت، تمدید ممکن می‌شود.'),
            kb([back_row('panel_get_' . $panelId)]));
        return;
    }
    if ($products === []) {
        screen($chat, $old, $head
            . 'برای این نمایندگی فعلاً محصول تمدیدی تعریف نشده است؛ تمدید از ربات ممکن نیست. '
            . 'برای تمدید با پشتیبانی در تماس باشید.',
            kb([[btn('💬 پشتیبانی', 'support_center', '')], back_row('panel_get_' . $panelId)]));
        return;
    }
    $rows = [];
    foreach ($products as $product) {
        $specs = bot_renew_product_specs($product, $kind);
        $rows[] = [btn((string) ($product['name'] ?? 'محصول تمدید')
            . ' | +' . fa((string) $specs['data_gb']) . ' گیگابایت'
            . ' | +' . fa((string) $specs['days']) . ' روز'
            . ' | ' . money($product['price'] ?? 0) . ' تومان',
            'renew_pick_' . $panelId . '_' . (int) $product['id'], color_of('buy'))];
    }
    $rows[] = back_row('panel_get_' . $panelId);
    screen($chat, $old, $head . 'محصول تمدید را انتخاب کنید. حجم و مدت هر محصول جدا از هم به همین نمایندگی اضافه می‌شود.',
        kb($rows));
}

/** صفحه‌ی تأیید خرید تمدید با توضیح جدا و شفاف افزایش حجم و تمدید زمان. */
function show_renew_confirm(int $chat, int $uid, int $panelId, int $productId, ?int $old): void
{
    $panel = one('SELECT * FROM panels WHERE id = ? AND user_id = ?', [$panelId, $uid]);
    $reseller = $panel !== null ? bot_panel_reseller($panel, $uid) : null;
    $product = product_by_id($productId);
    if ($panel === null || $reseller === null || $product === null) {
        screen($chat, $old, 'این تمدید دیگر در دسترس نیست؛ از بخش «پنل‌های من» دوباره شروع کنید.',
            kb([back_row('my_panels')]));
        return;
    }
    $kind = $reseller['kind'];
    $row = $reseller['row'];
    $renew = ['kind' => $kind, 'reseller_id' => (int) $row['id']];
    $check = renew_order_validate($uid, $product, $renew);
    $inList = false;
    foreach (bot_renew_products($kind, $row) as $candidate) {
        if ((int) ($candidate['id'] ?? 0) === $productId) {
            $inList = true;
            break;
        }
    }
    if ($check['error'] !== '' || !$inList || !plan_is_active((int) $product['plan'])) {
        screen($chat, $old, $check['error'] !== '' ? h($check['error'])
            : 'این محصول دیگر برای تمدید این نمایندگی در دسترس نیست؛ محصول دیگری انتخاب کنید.',
            kb([back_row('renew_list_' . $panelId)]));
        return;
    }
    $specs = bot_renew_product_specs($product, $kind);
    $user = get_user($uid);
    $limit = max(0, (int) ($row['data_limit'] ?? 0));
    $nonce = buy_nonce_new($uid, $productId);
    $lines = [
        '<b>تأیید تمدید نمایندگی ' . h(bot_reseller_kind_label($kind)) . '</b>', RULE,
        'نام کاربری نماینده: <code>' . h((string) ($row['username'] ?? '')) . '</code>',
        'محصول تمدید: <b>' . h((string) $product['name']) . '</b>',
        '',
        '💾 <b>افزایش حجم:</b> ' . fa((string) $specs['data_gb']) . ' گیگابایت به سهمیه‌ی فعلی نمایندگی اضافه می‌شود'
            . ($limit > 0 ? ' (سهمیه از ' . bot_gb_text($limit) . ' به '
                . bot_gb_text($limit + $specs['data_gb'] * 1073741824) . ' می‌رسد)' : '') . '.',
        '🗓 <b>تمدید زمان:</b> ' . fa((string) $specs['days']) . ' روز به اعتبار نمایندگی اضافه می‌شود؛ '
            . 'این تمدید زمان جدا از افزایش حجم است و اگر اعتبار نمایندگی تمام شده باشد، از امروز حساب می‌شود.',
        '',
        'حساب تازه‌ای ساخته نمی‌شود و نام کاربری و رمز عبور نمایندگی همان قبلی می‌ماند.',
        '',
        '<b>مبلغ قابل پرداخت: ' . money($product['price']) . ' تومان</b>',
        'موجودی کیف پول: ' . money($user['balance'] ?? 0) . ' تومان',
    ];
    $rows = [
        [btn('پرداخت از کیف پول', 'renew_wallet_' . $panelId . '_' . $productId . '_' . $nonce, color_of('buy'))],
        [btn('پرداخت کارت‌به‌کارت', 'renew_card_' . $panelId . '_' . $productId . '_' . $nonce, color_of('buy'))],
        back_row('renew_list_' . $panelId),
    ];
    screen($chat, $old, implode("\n", $lines), kb($rows));
}

function show_home(int $chat, int $uid, string $name, ?int $old = null): void
{
    if (menu_style() === 'keyboard') {
        send_text($chat, home_text($name), reply_menu_markup($uid));
        setting_set('keyboard_active_' . $uid, '1');
        if ($old !== null && $old > 0) {
            delete_message($chat, $old);
        }
        return;
    }
    if (setting_get('keyboard_active_' . $uid, '0') === '1') {
        hide_reply_keyboard($chat);
        setting_set('keyboard_active_' . $uid, '0');
    }
    screen($chat, $old, home_text($name), main_menu_markup($uid));
}

function handle_message(array $m): void
{
    $uid = (int) $m['from']['id'];
    $chat = (int) $m['chat']['id'];
    $text = trim((string) ($m['text'] ?? ''));
    $name = (string) ($m['from']['first_name'] ?? '');
    $isNew = get_user($uid) === null;
    upsert_user($uid, (string) ($m['from']['username'] ?? ''), $name);
    if ($isNew && preg_match('/^\/start/', $text) === 1) {
        new_user_card($uid);
    }
    if (!is_admin($uid) && is_blocked($uid)) {
        send_text($chat, 'حساب شما مسدود شده است. اگر فکر می‌کنید اشتباهی شده، با پشتیبانی در تماس باشید.');
        return;
    }

    if (preg_match('/^\/start\s+(bp|bk)_(\d+)$/', $text, $ma) === 1 && is_admin($uid)) {
        dispatch_callback(($ma[1] === 'bp' ? 'user_balplus_' : 'user_block_') . (int) $ma[2], $uid, '', $chat, 0);
        return;
    }
    if (preg_match('/^\/start\s+u_(\d+)$/', $text, $mu) === 1 && is_admin($uid)) {
        setting_set('from_link:' . $uid, '1');
        dispatch_callback('user_' . (int) $mu[1], $uid, '', $chat, 0);
        return;
    }
    if (preg_match('/^\/start(?:\s+ref_(\d+))?$/', $text, $mm)) {
        clear_states($uid);
        if ($isNew && isset($mm[1])) {
            // دعوت‌کننده نگه داشته می‌شود و فقط بعد از رد شدن از دروازه‌ها ثبت می‌شود.
            setting_set('pending_ref_' . $uid, (string) (int) $mm[1]);
        }
        if (!user_gate($uid, $chat, null)) {
        // نمایش صفحه‌ی لازم داخل user_gate انجام شد
            return;
        }
        maybe_apply_pending_referral($uid);
        show_home($chat, $uid, $name);
        return;
    }

    if (isset($m['contact'])) {
        handle_contact($m, $uid, $chat, $name);
        return;
    }
    if ($text === '/cancel') {
        clear_states($uid);
        show_home($chat, $uid, $name);
        return;
    }
    // احراز شماره: تا وقتی شماره‌ی ایرانی ثبت نشده، کاربر ادامه نمی‌دهد.
    if (!is_admin($uid) && phone_gate_on() && !user_has_phone($uid)) {
        phone_request_screen($chat);
        return;
    }

    if (is_admin($uid) && admin_message_flow($m, $uid, $chat, $text)) {
        return;
    }
    // همان دروازه‌های بقیه‌ی مسیرها قبل از مصرف پیام حالت‌دار هم اجرا می‌شوند.
    if (!is_admin($uid)) {
        if (feature_on('rules_enabled') && (string) setting_get('rules_ok_' . $uid, '') !== '1') {
            rules_screen($chat, null);
            return;
        }
        if (!member_cached($uid)) {
            force_join_screen($chat, null);
            return;
        }
    }
    if (user_message_flow($m, $uid, $chat, $text)) {
        return;
    }
    // دکمه‌ی کیبورد پایین صفحه: متن پیام با برچسب دکمه برابر است
    $cb = menu_label_callback($uid, $text);
    if ($cb !== null) {
        if ($cb !== '') {
            dispatch_callback($cb, $uid, $name, $chat, 0);
        }
        return;
    }
    if (is_admin($uid)) {
        send_text($chat, '<b>این دستور را نشناختم</b>' . "\n" . RULE . "\n"
            . 'یکی از بخش‌های پنل مدیریت را انتخاب کنید.');
        dispatch_callback('admin_home', $uid, $name, $chat, 0);
        return;
    }
    show_menu($chat, $uid, null);
}

/** پیام‌هایی که در مراحل مختلف (مبلغ، رسید، تیکت) فرستاده می‌شوند. */
function user_message_flow(array $m, int $uid, int $chat, string $text): bool
{
    $hasPhoto = isset($m['photo']) && is_array($m['photo']) && $m['photo'] !== [];
    $photo = $hasPhoto ? end($m['photo']) : [];
    $photoId = $hasPhoto ? (string) ($photo['file_id'] ?? '') : '';
    $photoUniqueId = $hasPhoto ? (string) ($photo['file_unique_id'] ?? '') : '';

    // نام دلخواه نمایندگی پیش از پرداخت؛ نام نامعتبر یا گرفته‌شده دوباره پرسیده می‌شود.
    $buyUsername = state_get($uid, 'buy_username');
    if ($buyUsername !== '') {
        $parts = explode('|', $buyUsername, 3);
        $method = in_array($parts[0] ?? '', ['wallet', 'card'], true) ? $parts[0] : 'wallet';
        $productId = (int) ($parts[1] ?? 0);
        $nonce = (string) ($parts[2] ?? '');
        $product = $productId > 0 ? product_by_id($productId) : null;
        if ($product === null || !plan_is_active((int) $product['plan'])
            || state_get($uid, 'buy_nonce') !== $nonce . '|' . $productId) {
            state_set($uid, 'buy_username', '');
            send_text($chat, 'این خرید دیگر معتبر نیست؛ لطفاً از بخش خرید دوباره شروع کنید.',
                kb([back_row('buy_panel')]));
            return true;
        }
        if (!bot_needs_username($product)) {
            state_set($uid, 'buy_username', '');
            show_product_confirm($chat, $uid, $productId, null, ['nonce' => $nonce]);
            return true;
        }
        $nameError = $text === '' ? 'نام کاربری را به‌صورت متن بفرستید.' : reseller_username_validate($text);
        if ($nameError !== '') {
            show_username_prompt($chat, $uid, $method, $productId, $nonce, null, $nameError);
            return true;
        }
        $available = reseller_username_available($product, $text, $uid);
        if (($available['available'] ?? null) !== true) {
            $error = ($available['available'] ?? null) === false
                ? 'نام کاربری «' . $text . '» روی پنل گرفته شده است؛ نام دیگری انتخاب کنید.'
                : (string) ($available['error'] ?? 'بررسی نام کاربری روی پنل انجام نشد؛ چند لحظه دیگر دوباره تلاش کنید.');
            show_username_prompt($chat, $uid, $method, $productId, $nonce, null, $error);
            return true;
        }
        state_set($uid, 'buy_username', '');
        state_set($uid, 'buy_chosen', $nonce . '|' . $productId . '|' . $text);
        show_product_confirm($chat, $uid, $productId, null, ['nonce' => $nonce]);
        return true;
    }

    // نام تازه برای سفارشی که نام انتخابی‌اش روی پنل گرفته شده بود.
    $newNameOrder = state_get($uid, 'order_newname');
    if ($newNameOrder !== '') {
        $order = one('SELECT * FROM orders WHERE id = ? AND user_id = ?', [$newNameOrder, $uid]);
        if ($order === null || (string) $order['status'] !== 'username_taken') {
            state_set($uid, 'order_newname', '');
            send_text($chat, 'این سفارش دیگر منتظر نام تازه نیست؛ وضعیت آن را در «سفارش‌های من» ببینید.',
                kb([[btn('سفارش‌های من', 'my_orders', '')], back_row()]));
            return true;
        }
        $promptRows = [[btn('✖️ انصراف', 'cancel_action', 'danger')], back_row('my_orders')];
        $nameError = $text === '' ? 'نام کاربری را به‌صورت متن بفرستید.' : reseller_username_validate($text);
        if ($nameError !== '') {
            send_text($chat, '⚠️ ' . h($nameError) . "\nنام کاربری تازه‌ی نمایندگی را بفرستید.", kb($promptRows));
            return true;
        }
        if (!reseller_username_check_rate_ok($uid)) {
            send_text($chat, '⚠️ بررسی نام کاربری بیش از حد انجام شده است؛ چند دقیقه دیگر دوباره تلاش کنید.',
                kb($promptRows));
            return true;
        }
        // آزاد بودن روی همان پنلی بررسی می‌شود که سفارش هنگام خرید به آن وصل شده بود.
        $kind = (string) ($order['snap_kind'] ?? '');
        $panelId = (int) ($order['snap_panel_id'] ?? 0);
        if (!in_array($kind, ['nx', 'pg'], true)) {
            $product = product_by_id((int) $order['product_id']);
            $kind = $product !== null && (int) ($product['nx_enabled'] ?? 0) === 1 ? 'nx' : 'pg';
            $panelId = $product !== null
                ? (int) ($kind === 'nx' ? ($product['nx_panel_id'] ?? 0) : ($product['pg_panel_id'] ?? 0)) : 0;
        }
        $available = reseller_username_available_on_panel($kind, $panelId, $text);
        if (($available['available'] ?? null) !== true) {
            $error = ($available['available'] ?? null) === false
                ? 'نام کاربری «' . $text . '» روی پنل گرفته شده است؛ نام دیگری انتخاب کنید.'
                : (string) ($available['error'] ?? 'بررسی نام کاربری روی پنل انجام نشد؛ چند لحظه دیگر دوباره تلاش کنید.');
            send_text($chat, '⚠️ ' . h($error) . "\nنام کاربری تازه‌ی نمایندگی را بفرستید.", kb($promptRows));
            return true;
        }
        $pdo = db();
        try {
            $pdo->beginTransaction();
            $st = q("UPDATE orders SET chosen_username = ?, status = 'waiting_panel_details'
                     WHERE id = ? AND user_id = ? AND status = 'username_taken'",
                [$text, $newNameOrder, $uid]);
            if ($st->rowCount() !== 1) {
                $pdo->rollBack();
                state_set($uid, 'order_newname', '');
                send_text($chat, 'این سفارش دیگر منتظر نام تازه نیست؛ وضعیت آن را در «سفارش‌های من» ببینید.',
                    kb([[btn('سفارش‌های من', 'my_orders', '')], back_row()]));
                return true;
            }
            // رکورد خطادار نماینده هم نام تازه را می‌گیرد تا تلاش بعدی با همان نام ساخته شود.
            q("UPDATE nx_resellers SET username = ?, panel_admin_id = NULL
               WHERE order_id = ? AND status <> 'delivered'", [$text, $newNameOrder]);
            q("UPDATE pg_resellers SET username = ?, panel_admin_id = NULL
               WHERE order_id = ? AND status <> 'delivered'", [$text, $newNameOrder]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SimorghBot order_newname] ' . $e->getMessage());
            send_text($chat, '⚠️ این نام کاربری قابل ثبت نیست؛ نام دیگری انتخاب کنید.', kb($promptRows));
            return true;
        }
        state_set($uid, 'order_newname', '');
        $delivery = deliver_paid_order($newNameOrder);
        if (!empty($delivery['delivered'])) {
            send_text($chat, '✅ نام کاربری «' . h($text) . '» ثبت شد و نمایندگی شما آماده شد؛ مشخصات آن برایتان ارسال شد.',
                kb([[btn('سفارش‌های من', 'my_orders', '')], back_row()]));
        } elseif (!empty($delivery['username_taken'])) {
            // پیام انتخاب نام تازه را خود تحویل فرستاده است.
            send_text($chat, 'نام کاربری تازه هم روی پنل گرفته شده است؛ لطفاً با دکمه‌ی «انتخاب نام تازه» نام دیگری بفرستید.');
        } elseif (!empty($delivery['manual'])) {
            send_text($chat, '✅ نام کاربری «' . h($text) . '» ثبت شد؛ مشخصات نمایندگی پس از آماده‌سازی برایتان ارسال می‌شود.',
                kb([[btn('سفارش‌های من', 'my_orders', '')], back_row()]));
        } else {
            send_text($chat, 'نام کاربری «' . h($text) . '» ثبت شد، اما ساخت نمایندگی کامل نشد و سفارش شما در صف بررسی مدیر مانده است.'
                . "\n" . h((string) ($delivery['error'] ?? '')),
                kb([[btn('سفارش‌های من', 'my_orders', '')], back_row()]));
        }
        return true;
    }

    $pendingProduct = state_get($uid, 'discount_for');
    if ($pendingProduct !== '') {
        if ($text === '') {
            send_text($chat, 'کد تخفیف را بفرستید، یا انصراف را بزنید.',
                kb([[btn('انصراف', 'buy_' . (int) $pendingProduct, 'danger')]]));
            return true;
        }
        $code = strtoupper(trim($text));
        $checked = discount_validate($code, $uid);
        if (isset($checked['error'])) {
            send_text($chat, h($checked['error']) . "\nکد دیگری وارد کنید، یا انصراف را بزنید.",
                kb([[btn('انصراف', 'buy_' . (int) $pendingProduct, 'danger')]]));
            return true;
        }
        state_set($uid, 'discount_for', '');
        state_set($uid, 'discount', $code);
        // توکن خرید و نام انتخاب‌شده با ورود کد تخفیف حفظ می‌شوند.
        $discNonce = explode('|', $pendingProduct, 2)[1] ?? '';
        show_product_confirm($chat, $uid, (int) $pendingProduct, null, ['nonce' => $discNonce]);
        return true;
    }

    // پاسخ کاربر به پیامی که مدیر با اجازه‌ی پاسخ فرستاده است
    $replyTo = state_get($uid, 'ureply');
    if ($replyTo !== '') {
        state_set($uid, 'ureply', '');
        $aid = (int) $replyTo;
        if (!is_admin($aid)) {
            send_text($chat, 'امکان پاسخ به این پیام نیست.', back_markup());
            return true;
        }
        $copied = copy_message($aid, $chat, (int) ($m['message_id'] ?? 0));
        if (empty($copied['ok'])) {
            send_text($chat, 'پیامتان ارسال نشد؛ لطفاً دوباره تلاش کنید.', back_markup());
            return true;
        }
        send_text($aid, 'پیام از کاربر <code>' . $uid . '</code>', kb([[btn('پاسخ به کاربر', 'user_msg_' . $uid, '')]]));
        send_text($chat, 'پیامتان برای مدیر ارسال شد.', back_markup());
        return true;
    }

    if (state_get($uid, 'wallet_amount') === 'waiting') {
        $amountText = str_replace([',', '٬', ' '], '', normalize_digits($text));
        $amount = preg_match('/^\d{1,9}$/', $amountText) === 1 ? (int) $amountText : 0;
        if ($amount < 1000 || $amount > 100000000) {
            send_text($chat, 'مبلغ معتبر نیست؛ باید بین ۱٬۰۰۰ تا ۱۰۰٬۰۰۰٬۰۰۰ تومان باشد.',
                cancel_markup());
            return true;
        }
        try {
            $cid = create_charge($uid, $amount);
        } catch (Throwable $e) {
            send_text($chat, '⚠️ ' . h($e->getMessage()), cancel_markup());
            return true;
        }
        state_set($uid, 'wallet_amount', '');
        state_set($uid, 'wallet_receipt', $cid);
        $payUrl = zarinpal_start($uid, $amount, $cid);
        $p = payment_info();
        $payRows = [];
        if ($payUrl !== null) {
            $payRows[] = [btn_url('پرداخت آنلاین', $payUrl, '')];
        }
        $cardText = payment_card_ready()
            ? 'کارت مقصد:' . "\n<code>" . h($p['card']) . '</code>' . "\n\n" .
              'به نام: <b>' . h($p['owner']) . '</b>' . "\n\n" .
              'پس از پرداخت، تصویر رسید را همین‌جا بفرستید.'
            : 'پرداخت را با دکمه‌ی پرداخت آنلاین انجام دهید؛ کارت‌به‌کارت فعلاً فعال نیست.';
        send_text($chat, '<b>افزایش موجودی</b>' . "\n\n" .
            'مبلغ: <b>' . money($amount) . ' تومان</b>' . "\n\n" . $cardText,
            kb(array_merge($payRows, [[btn('لغو درخواست', 'wallet_cancel_' . $cid, '')], back_row('wallet')])));
        return true;
    }

    $cid = state_get($uid, 'wallet_receipt');
    if ($cid !== '') {
        if (!$hasPhoto) {
            send_text($chat, 'تصویر رسید را همین‌جا بفرستید.', cancel_markup('wallet_cancel_' . $cid));
            return true;
        }
        if (attach_charge_receipt($cid, $uid, $photoId, $photoUniqueId)) {
            state_set($uid, 'wallet_receipt', '');
            send_text($chat, '<b>رسید دریافت شد</b>' . "\n" .
            'پس از تأیید مدیر، موجودی کیف پولتان افزایش پیدا می‌کند.', back_markup());
        } else {
            send_text($chat, 'این رسید ثبت نشد؛ شاید قبلاً فرستاده شده یا درخواست منقضی شده است. رسید دیگری بفرستید، یا درخواست را لغو کنید.',
                cancel_markup('wallet_cancel_' . $cid));
        }
        return true;
    }

    $orderId = state_get($uid, 'receipt_order');
    if ($orderId !== '') {
        if (!$hasPhoto) {
            send_text($chat, 'تصویر رسید پرداخت را همین‌جا بفرستید.', cancel_markup('cancel_order_' . $orderId));
            return true;
        }
        if (attach_order_receipt($orderId, $uid, $photoId, $photoUniqueId)) {
            state_set($uid, 'receipt_order', '');
            send_text($chat, '<b>رسید دریافت شد</b>' . "\n" .
            'پس از تأیید مدیر، مشخصات پنل برایتان ارسال می‌شود.', back_markup('my_orders'));
        } else {
            send_text($chat, 'این رسید ثبت نشد؛ شاید قبلاً فرستاده شده یا سفارش دیگر در انتظار رسید نیست. رسید دیگری بفرستید، یا سفارش را لغو کنید.',
                cancel_markup('cancel_order_' . $orderId));
        }
        return true;
    }

    if (state_get($uid, 'support') === '1') {
        if ($text === '' && !$hasPhoto) {
            send_text($chat, 'پیامتان را به‌صورت متن یا عکس بفرستید.', cancel_markup());
            return true;
        }
        $content = $text !== '' ? $text : '(تصویر)';
        try {
            $tid = open_ticket($uid, $content, $hasPhoto ? $photoId : null);
        } catch (Throwable $e) {
            send_text($chat, '⚠️ ' . h($e->getMessage()), cancel_markup());
            return true;
        }
        state_set($uid, 'support', '');
        send_text($chat, '<b>تیکت #' . $tid . ' ثبت شد.</b>' . "\n" .
            'پاسخ پشتیبانی همین‌جا برایتان ارسال می‌شود.', back_markup('support_center'));
        return true;
    }

    return false;
}

function handle_callback(array $cq): void
{
    $uid = (int) $cq['from']['id'];
    $cbId = (string) $cq['id'];
    $data = (string) ($cq['data'] ?? '');
    $chat = (int) ($cq['message']['chat']['id'] ?? $uid);
    $old = (int) ($cq['message']['message_id'] ?? 0);
    $name = (string) ($cq['from']['first_name'] ?? '');
    upsert_user($uid, (string) ($cq['from']['username'] ?? ''), $name);
    // پاسخ عادی به دکمه در پایان داده می‌شود؛ اگر پیام هشداری (پنجره‌ی وسط صفحه) ارسال شده باشد، همان پاسخ کافی است
    $GLOBALS['sb_answered'] = false;
    try {
        if (!is_admin($uid) && is_blocked($uid)) {
            screen($chat, $old > 0 ? $old : null, 'حساب شما مسدود شده است.', null);
            return;
        }
        dispatch_callback($data, $uid, $name, $chat, $old);
    } finally {
        if (empty($GLOBALS['sb_answered'])) {
            answer_cb($cbId);
        }
    }
}

/** مسیر واحد برای دکمه‌های زیر پیام و کیبورد پایین صفحه. */
function dispatch_callback(string $data, int $uid, string $name, int $chat, int $old): void
{
    if ($data === 'noop') {
        return;
    }
    if ($data === 'rules_accept') {
        setting_set('rules_ok_' . $uid, '1');
        if (user_gate($uid, $chat, $old)) {
            maybe_apply_pending_referral($uid);
            $doneText = trim(bot_text('rules_done'));
            if ($doneText !== '') {
                screen($chat, $old > 0 ? $old : null, $doneText,
                    kb([[btn('🏠 منوی اصلی', 'menu_open', 'success')]]));
            } else {
                show_home($chat, $uid, $name, $old);
            }
        }
        return;
    }
    if ($data === 'menu_open') {
        if (user_gate($uid, $chat, $old)) {
            show_home($chat, $uid, $name, $old);
        }
        return;
    }
    if ($data === 'check_join') {
        if (feature_on('rules_enabled') && (string) setting_get('rules_ok_' . $uid, '') !== '1') {
            rules_screen($chat, $old);
            return;
        }
        if (is_member($uid)) {
            setting_set('member_ok_' . $uid, (string) time());
            if (user_gate($uid, $chat, $old)) {
                maybe_apply_pending_referral($uid);
                show_home($chat, $uid, $name, $old);
            }
            return;
        }
        answer_callback(bot_text('not_member'), true);
        force_join_screen($chat, $old);
        return;
    }
    if (!user_gate($uid, $chat, $old)) {
        return;
    }
    if (admin_is_action($data)) {
        if (!is_admin($uid)) {
            screen($chat, $old > 0 ? $old : null, 'دسترسی به این بخش ندارید.', back_markup());
            return;
        }
        try {
            if (admin_callback($data, $uid, $chat, $old)) {
                return;
            }
            // دکمه‌ی قدیمی یا ناشناخته‌ی مدیریت نباید مدیر را به منوی کاربر ببرد.
            screen($chat, $old > 0 ? $old : null,
                '⚠️ این دکمه قدیمی است و دیگر کار نمی‌کند. لطفاً از پنل مدیریت دوباره شروع کنید.',
                kb([[admin_back('admin_home')]]));
            return;
        } catch (Throwable $e) {
            error_log('[SimorghBot admin] ' . $data . ': ' . $e->getMessage());
            screen($chat, $old > 0 ? $old : null,
                'مشکلی پیش آمد: ' . h(mb_substr($e->getMessage(), 0, 200)) . "\nدوباره تلاش کنید.",
                kb([[admin_back('admin_panel')]]));
            return;
        }
    }
    customer_callback($data, $uid, $name, $chat, $old);
}

function customer_callback(string $data, int $uid, string $name, int $chat, int $old): void
{
    $user = get_user($uid);

    if ($data === 'noop') {
        return;
    }

    if ($data === 'back_main') {
        clear_states($uid);
        show_menu($chat, $uid, $old);
        return;
    }

    if ($data === 'check_join') {
        clear_states($uid);
        show_home($chat, $uid, $name, $old);
        return;
    }

    if (preg_match('/^ureply_(\d+)$/', $data, $mm) === 1) {
        if (!is_admin((int) $mm[1])) {
            screen($chat, $old, 'امکان پاسخ به این پیام نیست.', back_markup());
            return;
        }
        clear_input_states($uid);
        state_set($uid, 'ureply', $mm[1]);
        screen($chat, $old, 'پیام یا تصویرتان را بفرستید؛ برای مدیر ارسال می‌شود.', cancel_markup());
        return;
    }

    if ($data === 'cancel_action') {
        clear_states($uid);
        show_home($chat, $uid, $name, $old);
        return;
    }

    // ناوبری به بخش دیگر، حالت ورودی قبلی (رسید، مبلغ، تیکت و…) را باطل می‌کند.
    $isNavigation = in_array($data, ['buy_panel', 'wallet', 'my_panels', 'account', 'my_orders',
            'referral', 'support_center', 'my_tickets', 'faq', 'miniapp_login'], true)
        || preg_match('/^(buy_panel_p\d+|plan_\d+(_p\d+)?|buy_\d+|my_panels_p\d+|faq_p\d+|panel_get_\d+|faq_view_\d+|renew_list_\d+|renew_pick_\d+_\d+)$/', $data) === 1;
    if ($isNavigation) {
        clear_input_states($uid);
    }

    if (preg_match('/^buy_panel(?:_p(\d+))?$/', $data, $mm) === 1) {
        $plans = plan_durations(true);
        if ($plans === []) {
            screen($chat, $old, 'فعلاً دسته‌بندی فعالی نیست.', kb([back_row()]));
            return;
        }
        [$pageItems, $page, $pages] = paginate($plans, (int) ($mm[1] ?? 0), 8);
        $rows = [];
        foreach ($pageItems as $pl) {
            $rows[] = [btn(plan_title((int) $pl['months']), 'plan_' . (int) $pl['months'], color_of('buy'))];
        }
        if ($pages > 1) {
            $rows[] = page_row('buy_panel_p', $page, $pages);
        }
        $rows[] = back_row();
        screen($chat, $old, bot_text('buy_intro'), kb($rows));
        return;
    }

    if (preg_match('/^plan_(\d{1,2})(?:_p(\d+))?$/', $data, $mm) === 1) {
        $plan = (int) $mm[1];
        if (!plan_is_active($plan)) {
            screen($chat, $old, 'این بازه دیگر فعال نیست.', kb([back_row('buy_panel')]));
            return;
        }
        $items = rows('SELECT * FROM products WHERE plan = ? ORDER BY price, id', [$plan]);
        if ($items === []) {
            screen($chat, $old, 'فعلاً برای ' . plan_title($plan) . ' پلنی تعریف نشده است.',
                kb([back_row('buy_panel')]));
            return;
        }
        [$pageItems, $page, $pages] = paginate($items, (int) ($mm[2] ?? 0), 8);
        $rows = [];
        foreach ($pageItems as $p) {
            $rows[] = [btn((string) $p['name'] . ' | ' . money($p['price']) . ' تومان', 'buy_' . $p['id'], color_of('buy'))];
        }
        if ($pages > 1) {
            $rows[] = page_row('plan_' . $plan . '_p', $page, $pages);
        }
        $rows[] = back_row('buy_panel');
        screen($chat, $old, '<b>پلن‌های ' . plan_title($plan) . '</b>' . "\n\nپلن موردنظرتان را انتخاب کنید.", kb($rows));
        return;
    }

    if (preg_match('/^buy_(\d+)$/', $data, $mm) === 1) {
        show_product_confirm($chat, $uid, (int) $mm[1], $old);
        return;
    }

    if (preg_match('/^disc_enter_(\d+)(?:_([a-f0-9]{16}))?$/', $data, $mm) === 1) {
        clear_input_states($uid);
        state_set($uid, 'discount_for', $mm[1] . '|' . ($mm[2] ?? ''));
        screen($chat, $old, '<b>کد تخفیف</b>' . "\n" . RULE . "\n" .
            'کد تخفیف را بفرستید.', kb([[btn('انصراف', 'buy_' . (int) $mm[1], 'danger')]]));
        return;
    }

    if (preg_match('/^disc_clear_(\d+)(?:_([a-f0-9]{16}))?$/', $data, $mm) === 1) {
        clear_input_states($uid);
        state_set($uid, 'discount', '');
        show_product_confirm($chat, $uid, (int) $mm[1], $old, ['nonce' => (string) ($mm[2] ?? '')]);
        return;
    }

    // انتخاب نام کاربری پیش از پرداخت؛ توکن خرید تا کلیک نهایی پرداخت مصرف نمی‌شود.
    if (preg_match('/^buy_uname_(ask|random|custom)_(wallet|card)_(\d+)_([a-f0-9]{16})$/', $data, $mm) === 1) {
        $productId = (int) $mm[3];
        $nonce = $mm[4];
        $product = product_by_id($productId);
        if ($product === null || !plan_is_active((int) $product['plan'])
            || state_get($uid, 'buy_nonce') !== $nonce . '|' . $productId) {
            screen($chat, $old, 'این دکمه دیگر معتبر نیست؛ لطفاً خرید را دوباره شروع کنید.',
                kb([back_row('buy_panel')]));
            return;
        }
        if (!bot_needs_username($product)) {
            show_product_confirm($chat, $uid, $productId, $old, ['nonce' => $nonce]);
            return;
        }
        if ($mm[1] === 'random') {
            state_set($uid, 'buy_username', '');
            state_set($uid, 'buy_chosen', $nonce . '|' . $productId . '|');
            show_product_confirm($chat, $uid, $productId, $old, ['nonce' => $nonce]);
            return;
        }
        if ($mm[1] === 'custom' || bot_username_mode($product) === 'customer') {
            show_username_prompt($chat, $uid, $mm[2], $productId, $nonce, $old);
            return;
        }
        state_set($uid, 'buy_chosen', '');
        show_username_choice($chat, $uid, $mm[2], $productId, $nonce, $old);
        return;
    }

    // نام تازه برای سفارشی که نام انتخابی‌اش روی پنل گرفته شده است.
    if (preg_match('/^order_newname_(.+)$/', $data, $mm) === 1) {
        $order = one('SELECT * FROM orders WHERE id = ? AND user_id = ?', [(string) $mm[1], $uid]);
        if ($order === null || (string) $order['status'] !== 'username_taken') {
            screen($chat, $old, 'این سفارش دیگر منتظر نام تازه نیست؛ وضعیت آن را در «سفارش‌های من» ببینید.',
                kb([[btn('سفارش‌های من', 'my_orders', '')], back_row()]));
            return;
        }
        clear_input_states($uid);
        state_set($uid, 'order_newname', (string) $order['id']);
        $current = trim((string) ($order['chosen_username'] ?? ''));
        screen($chat, $old, '<b>انتخاب نام کاربری تازه</b>' . "\n" . RULE . "\n"
            . ($current !== '' ? 'نام قبلی <code>' . h($current) . '</code> روی پنل گرفته شده بود.' . "\n" : '')
            . 'پرداخت و سفارش شما حفظ شده است. نام کاربری تازه‌ی نمایندگی را بفرستید.' . "\n"
            . 'نام باید ۳ تا ۳۴ نویسه، با حرف انگلیسی شروع شود و فقط حرف و عدد انگلیسی و _ و - و . داشته باشد.'
            . "\n" . 'نمونه: <code>my_shop1</code>',
            kb([[btn('✖️ انصراف', 'cancel_action', 'danger')], back_row('my_orders')]));
        return;
    }

    if (preg_match('/^wallet_buy_(\d+)(?:_([a-f0-9]{16}))?$/', $data, $mm) === 1) {
        $product = product_by_id((int) $mm[1]);
        if ($product === null || !plan_is_active((int) $product['plan'])) {
            screen($chat, $old, 'این پلن فعلاً در دسترس نیست.', kb([back_row('buy_panel')]));
            return;
        }
        // مرحله‌ی نام کاربری پیش از مصرف توکن خرید است؛ کلیک دوم خرید دوم نمی‌سازد.
        if (bot_username_step($chat, $uid, 'wallet', $product, (string) ($mm[2] ?? ''), $old)) {
            return;
        }
        $chosen = bot_needs_username($product)
            ? (string) bot_chosen_username($uid, (int) $mm[1], (string) ($mm[2] ?? '')) : '';
        if (!buy_nonce_consume($uid, (int) $mm[1], (string) ($mm[2] ?? ''))) {
            screen($chat, $old, 'این دکمه دیگر معتبر نیست؛ اگر خریدی ثبت شده باشد در «سفارش‌های من» دیده می‌شود.',
                kb([[btn('سفارش‌های من', 'my_orders', '')], back_row('buy_panel')]));
            return;
        }
        state_set($uid, 'buy_chosen', '');
        state_set($uid, 'buy_username', '');
        $code = current_discount($uid);
        $result = buy_with_wallet($uid, (int) $mm[1], $code, $chosen);
        if (!$result['ok']) {
            screen($chat, $old, '' . h($result['error']), kb([[btn('تأیید خرید', 'buy_' . (int) $mm[1], '')], back_row('wallet')]));
            return;
        }
        clear_input_states($uid);
        state_set($uid, 'discount', '');
        if (function_exists('referral_credit_first_order')) {
            referral_credit_first_order($uid);
        }
        screen($chat, $old, '<b>پرداخت انجام شد</b>' . "\n" . RULE . "\n" .
            'مبلغ پرداختی: ' . money($result['amount']) . ' تومان' . "\n" .
            'شماره سفارش: <code>' . h($result['order_id']) . '</code>' . "\n" .
            ($chosen !== '' ? 'نام کاربری نمایندگی: <code>' . h($chosen) . '</code>' . "\n" : '') .
            ($result['delivered'] ? 'مشخصات پنل برایتان ارسال شد.' : 'مشخصات پنل به‌زودی برایتان ارسال می‌شود.'), kb([
            [btn('سفارش‌های من', 'my_orders', '')], back_row(),
        ]));
        return;
    }

    if (preg_match('/^card_buy_(\d+)(?:_([a-f0-9]{16}))?$/', $data, $mm) === 1) {
        if (!payment_card_ready()) {
            screen($chat, $old, 'پرداخت کارت‌به‌کارت فعلاً فعال نیست؛ شماره‌ی کارت پرداخت ثبت نشده است. می‌توانید از کیف پول پرداخت کنید یا کمی بعد دوباره تلاش کنید.',
                kb([[btn('تأیید خرید', 'buy_' . (int) $mm[1], '')], back_row('buy_panel')]));
            return;
        }
        $product = product_by_id((int) $mm[1]);
        if ($product === null || !plan_is_active((int) $product['plan'])) {
            screen($chat, $old, 'این پلن فعلاً در دسترس نیست.', kb([back_row('buy_panel')]));
            return;
        }
        $code = current_discount($uid);
        if ($code !== null) {
            $checked = discount_validate($code, $uid);
            if (isset($checked['error'])) {
                state_set($uid, 'discount', '');
                screen($chat, $old, h($checked['error']), kb([[btn('تأیید خرید', 'buy_' . (int) $mm[1], '')]]));
                return;
            }
        }
        // مرحله‌ی نام کاربری پیش از مصرف توکن خرید است؛ کلیک دوم سفارش دوم نمی‌سازد.
        if (bot_username_step($chat, $uid, 'card', $product, (string) ($mm[2] ?? ''), $old)) {
            return;
        }
        $chosen = bot_needs_username($product)
            ? (string) bot_chosen_username($uid, (int) $mm[1], (string) ($mm[2] ?? '')) : '';
        if (!buy_nonce_consume($uid, (int) $mm[1], (string) ($mm[2] ?? ''))) {
            screen($chat, $old, 'این دکمه دیگر معتبر نیست؛ اگر سفارشی ثبت شده باشد در «سفارش‌های من» دیده می‌شود.',
                kb([[btn('سفارش‌های من', 'my_orders', '')], back_row('buy_panel')]));
            return;
        }
        state_set($uid, 'buy_chosen', '');
        state_set($uid, 'buy_username', '');
        $orderId = create_card_order($uid, (int) $mm[1], $code, $chosen);
        if ($orderId === null) {
            screen($chat, $old, 'سفارش ثبت نشد؛ پلن یا کد تخفیف دیگر معتبر نیست.', kb([back_row('buy_panel')]));
            return;
        }
        clear_input_states($uid);
        state_set($uid, 'discount', '');
        state_set($uid, 'receipt_order', $orderId);
        $order = one('SELECT amount FROM orders WHERE id = ?', [$orderId]);
        $p = payment_info();
        screen($chat, $old, '<b>پرداخت کارت‌به‌کارت</b>' . "\n" . RULE . "\n" .
            'مبلغ قابل پرداخت: <b>' . money($order['amount']) . ' تومان</b>' . "\n" .
            'شماره کارت:' . "\n<code>" . h($p['card']) . '</code>' . "\n" .
            'به نام: <b>' . h($p['owner']) . '</b>' . "\n" .
            ($chosen !== '' ? 'نام کاربری نمایندگی: <code>' . h($chosen) . '</code>' . "\n" : '') .
            'پس از پرداخت، تصویر رسید را همین‌جا بفرستید.',
            kb([[btn('لغو سفارش', 'cancel_order_' . $orderId, 'danger')], back_row('buy_panel')]));
        return;
    }

    if (preg_match('/^cancel_order_(.+)$/', $data, $mm) === 1) {
        // لغو اتمیک همراه آزادسازی کد تخفیف و موجودی رزروشده.
        $cancelled = function_exists('cancel_pending_order')
            ? cancel_pending_order((string) $mm[1], $uid)
            : q("UPDATE orders SET status = 'cancelled' WHERE id = ? AND user_id = ? AND status = 'waiting_receipt'",
                [$mm[1], $uid])->rowCount() > 0;
        if (state_get($uid, 'receipt_order') === (string) $mm[1]) {
            state_set($uid, 'receipt_order', '');
        }
        screen($chat, $old, $cancelled ? 'سفارش لغو شد.' : 'این سفارش دیگر لغو نمی‌شود.',
            kb([back_row()]));
        return;
    }

    if ($data === 'wallet') {
        $rows = [[btn('افزایش موجودی', 'wallet_add', color_of('wallet'))]];
        $pendingText = '';
        foreach (rows("SELECT id, amount FROM wallet_charges
                       WHERE user_id = ? AND status = 'waiting' ORDER BY created_at DESC LIMIT 5", [$uid]) as $c) {
            $pendingText .= "\n" . 'شارژ ' . money($c['amount']) . ' تومان در انتظار رسید است.';
            $rows[] = [btn('🧾 ارسال رسید شارژ ' . money($c['amount']) . ' تومان', 'resume_charge_' . $c['id'], 'success'),
                btn('لغو', 'wallet_cancel_' . $c['id'], 'danger')];
        }
        $rows[] = back_row();
        screen($chat, $old, '<b>کیف پول</b>' . "\n━━━━━━━━━━━━━━━━━━━━\n\n" .
            'موجودی فعلی: <b>' . money($user['balance']) . ' تومان</b>' . "\n\n" .
            'با موجودی کیف پول می‌توانید پلن‌ها را سریع‌تر بخرید.' . $pendingText,
            kb($rows));
        return;
    }

    if (preg_match('/^resume_charge_(.+)$/', $data, $mm) === 1) {
        $charge = one("SELECT * FROM wallet_charges WHERE id = ? AND user_id = ? AND status = 'waiting'",
            [(string) $mm[1], $uid]);
        if ($charge === null) {
            screen($chat, $old, 'این درخواست شارژ دیگر در انتظار رسید نیست.', kb([back_row('wallet')]));
            return;
        }
        if (!payment_card_ready()) {
            screen($chat, $old, 'پرداخت کارت‌به‌کارت فعلاً فعال نیست؛ شماره‌ی کارت پرداخت ثبت نشده است.',
                kb([back_row('wallet')]));
            return;
        }
        clear_input_states($uid);
        state_set($uid, 'wallet_receipt', (string) $charge['id']);
        $p = payment_info();
        screen($chat, $old, '<b>افزایش موجودی</b>' . "\n\n" .
            'مبلغ: <b>' . money($charge['amount']) . ' تومان</b>' . "\n\n" .
            'کارت مقصد:' . "\n<code>" . h($p['card']) . '</code>' . "\n\n" .
            'به نام: <b>' . h($p['owner']) . '</b>' . "\n\n" .
            'پس از پرداخت، تصویر رسید را همین‌جا بفرستید.',
            kb([[btn('لغو درخواست', 'wallet_cancel_' . $charge['id'], 'danger')], back_row('wallet')]));
        return;
    }

    if (preg_match('/^resume_order_(.+)$/', $data, $mm) === 1) {
        $order = one("SELECT * FROM orders WHERE id = ? AND user_id = ? AND status = 'waiting_receipt'",
            [(string) $mm[1], $uid]);
        if ($order === null) {
            screen($chat, $old, 'این سفارش دیگر در انتظار رسید نیست.', kb([back_row('my_orders')]));
            return;
        }
        if (!payment_card_ready()) {
            screen($chat, $old, 'پرداخت کارت‌به‌کارت فعلاً فعال نیست؛ شماره‌ی کارت پرداخت ثبت نشده است.',
                kb([back_row('my_orders')]));
            return;
        }
        clear_input_states($uid);
        state_set($uid, 'receipt_order', (string) $order['id']);
        $p = payment_info();
        screen($chat, $old, '<b>پرداخت کارت‌به‌کارت</b>' . "\n" . RULE . "\n" .
            'مبلغ قابل پرداخت: <b>' . money($order['amount']) . ' تومان</b>' . "\n" .
            'شماره کارت:' . "\n<code>" . h($p['card']) . '</code>' . "\n" .
            'به نام: <b>' . h($p['owner']) . '</b>' . "\n" .
            'پس از پرداخت، تصویر رسید را همین‌جا بفرستید.',
            kb([[btn('لغو سفارش', 'cancel_order_' . $order['id'], 'danger')], back_row('my_orders')]));
        return;
    }

    if ($data === 'wallet_add') {
        clear_states($uid);
        state_set($uid, 'wallet_amount', 'waiting');
        screen($chat, $old, '<b>افزایش موجودی</b>' . "\n\n" .
            'مبلغ شارژ را به تومان بفرستید؛ مثلاً <code>100000</code>', kb([[btn('انصراف', 'cancel_action', 'danger')], back_row('wallet')]));
        return;
    }

    if (preg_match('/^wallet_cancel_(.+)$/', $data, $mm) === 1) {
        $st = q("UPDATE wallet_charges SET status = 'cancelled' WHERE id = ? AND user_id = ? AND status = 'waiting'",
            [$mm[1], $uid]);
        if (state_get($uid, 'wallet_receipt') === (string) $mm[1]) {
            state_set($uid, 'wallet_receipt', '');
        }
        $text = $st->rowCount() > 0
            ? 'درخواست افزایش موجودی لغو شد.'
            : 'این درخواست قبلاً بررسی شده و لغو نمی‌شود.';
        screen($chat, $old, $text, kb([back_row('wallet')]));
        return;
    }

    if (preg_match('/^my_panels(?:_p(\d+))?$/', $data, $mm) === 1) {
        $panels = active_panels($uid);
        if ($panels === []) {
            screen($chat, $old, '<b>هنوز پنلی ندارید</b>' . "\n" .
                'برای خرید، از منوی اصلی «خرید پنل» را انتخاب کنید.', kb([back_row()]));
            return;
        }
        [$pageItems, $page, $pages] = paginate($panels, (int) ($mm[1] ?? 0), 8);
        $rows = [];
        foreach ($pageItems as $i => $p) {
            $rows[] = [btn('پنل شمارهٔ ' . fa((string) ($page * 8 + $i + 1)) . ' — ' . $p['title'], 'panel_get_' . $p['id'], color_of('panels'))];
        }
        if ($pages > 1) {
            $rows[] = page_row('my_panels_p', $page, $pages);
        }
        $rows[] = back_row();
        screen($chat, $old, '<b>پنل‌های من</b>' . "\n" . RULE . "\nتعداد پنل فعال: " . fa((string) count($panels)), kb($rows));
        return;
    }

    if (preg_match('/^panel_get_(\d+)$/', $data, $mm) === 1) {
        $p = one('SELECT * FROM panels WHERE id = ? AND user_id = ?', [(int) $mm[1], $uid]);
        if ($p === null) {
            screen($chat, $old, 'این پنل پیدا نشد.', kb([back_row('my_panels')]));
            return;
        }
        // پنل نمایندگی: وضعیت، سهمیه، مصرف، باقی‌مانده، انقضا و مشخصات ورود تازه نشان داده می‌شود.
        $reseller = bot_panel_reseller($p, $uid);
        if ($reseller !== null) {
            $lines = array_merge(
                ['<b>' . h($p['title']) . '</b>', RULE],
                bot_reseller_detail_lines($reseller['kind'], $reseller['row'], $uid));
            screen($chat, $old, implode("\n", $lines), kb([
                [btn('🔁 تمدید همین نماینده', 'renew_list_' . (int) $p['id'], color_of('buy'))],
                back_row('my_panels'),
            ]));
            return;
        }
        // پنل دستی مثل قبل با همان مشخصات ذخیره‌شده نمایش داده می‌شود.
        // متن ذخیره‌شده‌ی نمایندگی HTML تلگرام دارد؛ برای نمایش تمیز، تگ‌ها و خط‌های پوشانده حذف می‌شوند.
        $details = implode("\n", array_filter(
            array_map(static fn(string $ln): string => trim(strip_tags($ln)),
                preg_split('/\R/u', (string) $p['details']) ?: []),
            static fn(string $ln): bool => $ln !== '' && !str_contains($ln, '••')));
        // مشخصات ذخیره‌شده ممکن است پوشانده شده باشد؛ اطلاعات ورود نمایندگی از منبع رمزنگاری‌شده اضافه می‌شود.
        if (!empty($p['order_id']) && function_exists('reseller_credentials_for_order')) {
            try {
                $creds = reseller_credentials_for_order((string) $p['order_id']);
                if (is_array($creds)) {
                    $lines = [];
                    $labels = ['username' => 'نام کاربری', 'user' => 'نام کاربری',
                        'password' => 'رمز عبور', 'url' => 'آدرس پنل'];
                    foreach ($creds as $key => $value) {
                        if (is_scalar($value) && (string) $value !== '') {
                            $label = is_string($key) ? ($labels[$key] ?? $key) : '';
                            $lines[] = ($label !== '' ? $label . ': ' : '') . (string) $value;
                        }
                    }
                    $creds = implode("\n", $lines);
                }
                if (is_string($creds) && trim($creds) !== '' && !str_contains($details, trim($creds))) {
                    $details = trim($details . "\n" . trim($creds));
                }
            } catch (Throwable $ignored) {
            }
        }
        screen($chat, $old, '<b>' . h($p['title']) . '</b>' . "\n\n" . panel_details_html($details),
            kb([back_row('my_panels')]));
        return;
    }

    if (preg_match('/^renew_list_(\d+)$/', $data, $mm) === 1) {
        show_renew_products($chat, $uid, (int) $mm[1], $old);
        return;
    }

    if (preg_match('/^renew_pick_(\d+)_(\d+)$/', $data, $mm) === 1) {
        show_renew_confirm($chat, $uid, (int) $mm[1], (int) $mm[2], $old);
        return;
    }

    // پرداخت تمدید با همان توکن یک‌بارمصرف خرید؛ کلیک دوم تمدید دوم نمی‌سازد.
    if (preg_match('/^renew_(wallet|card)_(\d+)_(\d+)_([a-f0-9]{16})$/', $data, $mm) === 1) {
        $method = $mm[1];
        $panelId = (int) $mm[2];
        $productId = (int) $mm[3];
        $nonce = $mm[4];
        $panel = one('SELECT * FROM panels WHERE id = ? AND user_id = ?', [$panelId, $uid]);
        $reseller = $panel !== null ? bot_panel_reseller($panel, $uid) : null;
        $product = product_by_id($productId);
        if ($panel === null || $reseller === null || $product === null
            || !plan_is_active((int) $product['plan'])) {
            screen($chat, $old, 'این تمدید دیگر در دسترس نیست؛ از بخش «پنل‌های من» دوباره شروع کنید.',
                kb([back_row('my_panels')]));
            return;
        }
        $renew = ['kind' => $reseller['kind'], 'reseller_id' => (int) $reseller['row']['id']];
        $check = renew_order_validate($uid, $product, $renew);
        $inList = false;
        foreach (bot_renew_products($reseller['kind'], $reseller['row']) as $candidate) {
            if ((int) ($candidate['id'] ?? 0) === $productId) {
                $inList = true;
                break;
            }
        }
        if ($check['error'] !== '' || !$inList) {
            screen($chat, $old, $check['error'] !== '' ? h($check['error'])
                : 'این محصول دیگر برای تمدید این نمایندگی در دسترس نیست؛ محصول دیگری انتخاب کنید.',
                kb([back_row('renew_list_' . $panelId)]));
            return;
        }
        if ($method === 'card' && !payment_card_ready()) {
            screen($chat, $old, 'پرداخت کارت‌به‌کارت فعلاً فعال نیست؛ شماره‌ی کارت پرداخت ثبت نشده است. می‌توانید از کیف پول پرداخت کنید یا کمی بعد دوباره تلاش کنید.',
                kb([back_row('renew_list_' . $panelId)]));
            return;
        }
        if (!buy_nonce_consume($uid, $productId, $nonce)) {
            screen($chat, $old, 'این دکمه دیگر معتبر نیست؛ اگر تمدیدی ثبت شده باشد در «سفارش‌های من» دیده می‌شود.',
                kb([[btn('سفارش‌های من', 'my_orders', '')], back_row('my_panels')]));
            return;
        }
        clear_input_states($uid);
        if ($method === 'wallet') {
            $result = buy_with_wallet($uid, $productId, null, '', $renew);
            if (!$result['ok']) {
                screen($chat, $old, h($result['error']), kb([
                    [btn('انتخاب محصول تمدید', 'renew_list_' . $panelId, '')],
                    [btn('افزایش موجودی', 'wallet_add', '')],
                    back_row('panel_get_' . $panelId),
                ]));
                return;
            }
            if (function_exists('referral_credit_first_order')) {
                referral_credit_first_order($uid);
            }
            screen($chat, $old, '<b>پرداخت تمدید انجام شد</b>' . "\n" . RULE . "\n"
                . 'مبلغ پرداختی: ' . money($result['amount']) . ' تومان' . "\n"
                . 'شماره سفارش: <code>' . h($result['order_id']) . '</code>' . "\n"
                . 'نام کاربری نماینده: <code>' . h((string) ($reseller['row']['username'] ?? '')) . '</code>' . "\n"
                . ($result['delivered']
                    ? 'تمدید روی همین نمایندگی اعمال شد؛ مشخصات تازه در «پنل‌های من» دیده می‌شود.'
                    : 'تمدید در حال انجام است؛ نتیجه پس از اعمال روی نمایندگی در ربات اطلاع داده می‌شود.'),
                kb([[btn('پنل‌های من', 'my_panels', '')], [btn('سفارش‌های من', 'my_orders', '')], back_row()]));
            return;
        }
        $orderId = create_card_order($uid, $productId, null, '', $renew);
        if ($orderId === null) {
            screen($chat, $old, 'سفارش تمدید ثبت نشد؛ محصول تمدید دیگر معتبر نیست یا چند سفارش کارت‌به‌کارت در انتظار رسید دارید.',
                kb([back_row('renew_list_' . $panelId)]));
            return;
        }
        state_set($uid, 'receipt_order', $orderId);
        $order = one('SELECT amount FROM orders WHERE id = ?', [$orderId]);
        $p = payment_info();
        screen($chat, $old, '<b>پرداخت کارت‌به‌کارت تمدید</b>' . "\n" . RULE . "\n"
            . 'نام کاربری نماینده: <code>' . h((string) ($reseller['row']['username'] ?? '')) . '</code>' . "\n"
            . 'مبلغ قابل پرداخت: <b>' . money($order['amount']) . ' تومان</b>' . "\n"
            . 'شماره کارت:' . "\n<code>" . h($p['card']) . '</code>' . "\n"
            . 'به نام: <b>' . h($p['owner']) . '</b>' . "\n"
            . 'پس از پرداخت، تصویر رسید را همین‌جا بفرستید؛ تمدید پس از تأیید رسید روی همین نمایندگی اعمال می‌شود.',
            kb([[btn('لغو سفارش', 'cancel_order_' . $orderId, 'danger')], back_row('renew_list_' . $panelId)]));
        return;
    }

    if ($data === 'account') {
        $orders = (int) scalar('SELECT COUNT(*) FROM orders WHERE user_id = ?', [$uid]);
        $panels = count(active_panels($uid));
        $refs = (int) scalar('SELECT COUNT(*) FROM referrals WHERE referrer_id = ?', [$uid]);
        screen($chat, $old, '<b>حساب کاربری</b>' . "\n━━━━━━━━━━━━━━━━━━━━\n\n" .
            'شناسه کاربری: <code>' . $uid . '</code>' . "\n" .
            'نام: ' . h($user['first_name']) . "\n" .
            'موجودی: <b>' . money($user['balance']) . ' تومان</b>' . "\n" .
            'پنل‌های فعال: <b>' . fa((string) $panels) . '</b>' . "\n" .
            'سفارش‌ها: <b>' . fa((string) $orders) . '</b>' . "\n" .
            'دعوت‌های موفق: <b>' . fa((string) $refs) . '</b>' . "\n" .
            'تست رایگان مانده: <b>' . fa((string) max(0, test_limit() - (int) $user['test_count'])) . '</b>',
            kb([[btn('سفارش‌های من', 'my_orders', color_of('account'))], back_row()]));
        return;
    }

    if ($data === 'my_orders') {
        $labels = ['completed' => 'تکمیل‌شده', 'waiting_receipt' => 'منتظر رسید',
            'waiting_admin' => 'در انتظار بررسی', 'waiting_panel_details' => 'در حال آماده‌سازی',
            'nx_error' => 'در حال آماده‌سازی', 'pg_error' => 'در حال آماده‌سازی',
            'username_taken' => 'منتظر انتخاب نام کاربری تازه',
            'nx_creating' => 'در حال آماده‌سازی', 'pg_creating' => 'در حال آماده‌سازی',
            'rejected' => 'ردشده', 'cancelled' => 'لغوشده'];
        $lines = ['<b>سفارش‌های من</b>', '━━━━━━━━━━━━━━━━━━━━'];
        $rows = [];
        foreach (user_orders($uid) as $o) {
            $lines[] = '' . h($o['product_name'] ?? 'محصول') . ' | ' . money($o['amount']) . ' تومان';
            $lines[] = '' . ($labels[$o['status']] ?? h($o['status'])) . ' | ' . h($o['created_at']);
            if (trim((string) ($o['chosen_username'] ?? '')) !== '') {
                $lines[] = 'نام کاربری نمایندگی: <code>' . h(trim((string) $o['chosen_username'])) . '</code>';
            }
            $lines[] = '──────────────';
            if ((string) $o['status'] === 'waiting_receipt') {
                $rows[] = [btn('🧾 ارسال رسید ' . h((string) ($o['product_name'] ?? 'سفارش')), 'resume_order_' . $o['id'], 'success'),
                    btn('لغو سفارش', 'cancel_order_' . $o['id'], 'danger')];
            }
            if ((string) $o['status'] === 'username_taken') {
                $rows[] = [btn('✏️ انتخاب نام تازه', 'order_newname_' . $o['id'], 'success')];
            }
        }
        if (count($lines) === 2) {
            $lines[] = 'هنوز سفارشی ندارید.';
        }
        $rows[] = back_row('account');
        screen($chat, $old, implode("\n", $lines), kb($rows));
        return;
    }

    if ($data === 'referral') {
        $link = referral_link($uid);
        screen($chat, $old, '<b>دعوت دوستان</b>' . "\n\n" .
            'پاداش هر دعوت موفق: <b>' . money(referral_reward()) . ' تومان</b>' . "\n\n" .
            'لینک دعوت شما:' . "\n<code>" . h($link) . '</code>', kb([
            [btn_url('اشتراک‌گذاری لینک', 'https://t.me/share/url?url=' . rawurlencode($link) .
                '&text=' . rawurlencode('به ' . store_name() . ' بپیوندید.'), color_of('referral'))],
            back_row(),
        ]));
        return;
    }

    if ($data === 'free_test') {
        clear_input_states($uid);
        $r = create_test_request($uid);
        if (!$r['ok']) {
            screen($chat, $old, '' . $r['error'], kb([back_row()]));
            return;
        }
        screen($chat, $old, '<b>درخواست تست رایگان ثبت شد</b>' . "\n" .
            'نتیجهٔ بررسی همین‌جا اعلام می‌شود.', kb([back_row()]));
        return;
    }

    if ($data === 'miniapp_login') {
        $url = miniapp_url($uid);
        if ($url === '') {
            screen($chat, $old, 'مینی‌اپ فعلاً فعال نیست.', kb([back_row()]));
            return;
        }
        screen($chat, $old, '<b>🔐 ورود به مینی‌اپ</b>' . "\n" . RULE . "\n" .
            'دکمهٔ زیر را بزنید؛ لینک ورود ۱۵ دقیقه معتبر است.',
            kb([[btn_url('ورود به مینی‌اپ', $url, 'primary')], back_row()]));
        return;
    }

    if ($data === 'support_center') {
        screen($chat, $old, bot_text('support_intro'), kb([
            [btn('پرسش‌های متداول', 'faq', color_of('support')), btn('ثبت تیکت', 'new_ticket', 'success')],
            [btn('تیکت‌های من', 'my_tickets', color_of('support'))],
            back_row(),
        ]));
        return;
    }

    if ($data === 'new_ticket') {
        clear_states($uid);
        state_set($uid, 'support', '1');
        screen($chat, $old, '<b>ثبت تیکت جدید</b>' . "\n\nمشکل یا پیامتان را به‌صورت متن یا عکس بفرستید.",
            kb([[btn('انصراف', 'cancel_action', 'danger')], back_row('support_center')]));
        return;
    }

    if ($data === 'my_tickets') {
        $st = ['open' => 'باز', 'answered' => 'پاسخ‌داده‌شده', 'closed' => 'بسته'];
        $lines = ['<b>تیکت‌های من</b>', '━━━━━━━━━━━━━━━━━━━━'];
        foreach (rows('SELECT * FROM tickets WHERE user_id = ? ORDER BY id DESC LIMIT 10', [$uid]) as $t) {
            $lines[] = '#' . $t['id'] . ' • ' . ($st[$t['status']] ?? h($t['status'])) . ' • ' . h($t['created_at']);
        }
        if (count($lines) === 2) {
            $lines[] = 'هنوز تیکتی ثبت نکرده‌اید.';
        }
        screen($chat, $old, implode("\n", $lines), kb([back_row('support_center')]));
        return;
    }

    if (preg_match('/^faq(?:_p(\d+))?$/', $data, $mm) === 1) {
        $faqs = rows('SELECT id, question FROM faqs WHERE active = 1 ORDER BY id');
        [$pageItems, $page, $pages] = paginate($faqs, (int) ($mm[1] ?? 0), 8);
        $rows = [];
        foreach ($pageItems as $f) {
            $rows[] = [btn(mb_substr((string) $f['question'], 0, 45), 'faq_view_' . $f['id'], color_of('support'))];
        }
        if ($rows === []) {
            $rows[] = [btn('—', 'noop', 'primary')];
        }
        if ($pages > 1) {
            $rows[] = page_row('faq_p', $page, $pages);
        }
        $rows[] = back_row('support_center');
        screen($chat, $old, '<b>پرسش‌های متداول</b>' . "\n\nپرسش موردنظرتان را انتخاب کنید.", kb($rows));
        return;
    }

    if (preg_match('/^faq_view_(\d+)$/', $data, $mm) === 1) {
        $f = one('SELECT * FROM faqs WHERE id = ? AND active = 1', [(int) $mm[1]]);
        if ($f !== null) {
            screen($chat, $old, '<b>' . h($f['question']) . '</b>' . "\n\n" . h($f['answer']), kb([back_row('faq')]));
        } else {
            screen($chat, $old, 'این پرسش دیگر در دسترس نیست.', kb([back_row('faq')]));
        }
        return;
    }

    // دکمه‌ی ناشناخته: به منوی اصلی برگرد
    show_home($chat, $uid, $name, $old);
}

/** نمایش متن قوانین با دکمه‌ی پذیرش؛ تا وقتی پذیرفته نشده، کاربر ادامه نمی‌دهد. */
function rules_screen(int $chat, ?int $old): void
{
    screen($chat, $old, bot_text('rules'), kb([[btn('✅ قوانین را می‌پذیرم', 'rules_accept', 'success')]]));
}

/** عضویت کاربر در کانال‌ها؛ نتیجه‌ی مثبت ۱۰ دقیقه معتبر است تا ربات کند نشود. */
function member_cached(int $uid): bool
{
    $ok = (int) setting_get('member_ok_' . $uid, '0');
    if ($ok > time() - 600) {
        return true;
    }
    if (!is_member($uid)) {
        return false;
    }
    setting_set('member_ok_' . $uid, (string) time());
    return true;
}

/**
 * دروازه‌ی ورود: کاربر باید قوانین را بپذیرد و در همه‌ی کانال‌ها عضو باشد.
 * اگر نه، همان صفحه‌ی لازم نمایش داده می‌شود و false برمی‌گردد. مدیران همیشه آزادند.
 */
function user_gate(int $uid, int $chat, ?int $old): bool
{
    if (is_admin($uid)) {
        return true;
    }
    if (feature_on('rules_enabled') && (string) setting_get('rules_ok_' . $uid, '') !== '1') {
        rules_screen($chat, $old);
        return false;
    }
    if (phone_gate_on() && !user_has_phone($uid)) {
        phone_request_screen($chat);
        return false;
    }
    if (!member_cached($uid)) {
        force_join_screen($chat, $old);
        return false;
    }
    return true;
}

/** نمایش پیام کوتاه روی صفحه (پنجره‌ی هشدار) برای دکمه‌ی فشرده‌شده. */
function answer_callback(string $text, bool $alert = false): void
{
    $id = (string) ($GLOBALS['sb_callback_id'] ?? '');
    if ($id === '') {
        return;
    }
    $GLOBALS['sb_answered'] = true;
    tg('answerCallbackQuery', [
        'callback_query_id' => $id,
        'text' => mb_substr(trim(strip_tags($text)), 0, 190),
        'show_alert' => $alert ? 'true' : 'false',
    ]);
}

/* ------------------------------------------------------------ احراز شماره تلفن */

/** کیبورد دکمه‌ی «اشتراک‌گذاری شماره تلفن». */
function phone_keyboard(): string
{
    return json_encode(['keyboard' => [[['text' => '📱 ارسال شماره تلفن', 'request_contact' => true]]],
        'resize_keyboard' => true, 'one_time_keyboard' => true, 'input_field_placeholder' => 'برای ارسال شماره، دکمهٔ زیر را بزنید'],
        JSON_UNESCAPED_UNICODE);
}

/** صفحه‌ی درخواست شماره؛ متن بر اساس حالت (فقط ایرانی یا همه‌ی شماره‌ها) تنظیم می‌شود. */
function phone_request_screen(int $chat): void
{
    $rule = phone_mode() === 'iran'
        ? 'فقط شمارهٔ موبایل <b>ایران</b> پذیرفته می‌شود؛ شماره باید با <code>09</code> شروع شود.'
        : 'شماره‌تان را با دکمهٔ زیر ارسال کنید.';
    send_text($chat, '<b>📱 تأیید شماره تلفن</b>' . "\n" .
        'برای ادامه، شماره‌تان را تأیید کنید.' . "\n" . $rule, phone_keyboard());
}

/** دریافت شماره‌ی کاربر؛ فقط شماره‌ی خودش و مطابق حالت فعال پذیرفته می‌شود. */
function handle_contact(array $m, int $uid, int $chat, string $name): void
{
    $contact = (array) $m['contact'];
    if ((int) ($contact['user_id'] ?? 0) !== $uid) {
        send_text($chat, '⚠️ فقط شمارهٔ <b>خودتان</b> را با دکمهٔ زیر ارسال کنید.', phone_keyboard());
        return;
    }
    $raw = (string) ($contact['phone_number'] ?? '');
    if (phone_mode() === 'iran') {
        $phone = normalize_iran_phone($raw);
        if ($phone === null) {
            send_text($chat, '⚠️ فقط شمارهٔ موبایل <b>ایران</b> پذیرفته می‌شود؛ شماره باید با <code>09</code> شروع شود.', phone_keyboard());
            return;
        }
    } else {
        $phone = normalize_any_phone($raw);
        if ($phone === null) {
            send_text($chat, '⚠️ شماره معتبر نیست؛ دوباره با دکمهٔ زیر ارسال کنید.', phone_keyboard());
            return;
        }
    }
    q('UPDATE users SET phone = ? WHERE user_id = ?', [$phone, $uid]);
    send_text($chat, '✅ <b>شماره‌تان تأیید شد</b>' . "\n" . 'حالا می‌توانید از ربات استفاده کنید.',
        json_encode(['remove_keyboard' => true]));
    if (user_gate($uid, $chat, null)) {
        maybe_apply_pending_referral($uid);
        show_home($chat, $uid, $name);
    }
}
