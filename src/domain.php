<?php
/**
 * منطق مشترک ربات، پنل مدیریت، گزارش‌ها و API مینی‌اپ.
 * عملیات مالی حساس — کسر از کیف پول، تأیید شارژ، تکمیل و رد سفارش — در همین فایل و به‌صورت اتمیک انجام می‌شوند.
 */
declare(strict_types=1);

const REPORT_TOPICS = [
    'users' => 'گزارش‌های عمومی',
    'finance' => 'گزارش مالی',
    'errors' => 'گزارش خطا',
    'purchases' => 'گزارش خرید',
    'backup' => 'پشتیبان‌گیری',
];

const MAX_CHARGE_AMOUNT = 100000000; // سقف مبلغ هر شارژ کیف پول (تومان)
const MAX_PENDING_CHARGES = 5;
const MAX_PENDING_CARD_ORDERS = 5;
const MAX_OPEN_TICKETS = 5;

/** قفل نام‌دار MySQL؛ نمی‌گذارد یک کار حساس، مثل ارسال همگانی یا پشتیبان‌گیری، هم‌زمان دو بار اجرا شود. */
function db_lock_acquire(string $name, int $timeoutSeconds = 0): bool
{
    try {
        return (int) scalar('SELECT GET_LOCK(?, ?)', [$name, $timeoutSeconds]) === 1;
    } catch (Throwable $e) {
        error_log('[SimorghBot lock] ' . $e->getMessage());
        return false;
    }
}

function db_lock_release(string $name): void
{
    try {
        scalar('SELECT RELEASE_LOCK(?)', [$name]);
    } catch (Throwable $e) {
        error_log('[SimorghBot lock] ' . $e->getMessage());
    }
}

/**
 * ثبت هر آپدیت تلگرام فقط برای بار اول موفق است؛ تحویل دوباره‌ی آپدیت یا دو بار زدن یک دکمه، خرید، شارژ یا تیکت تکراری نمی‌سازد.
 */
function update_claim(int $updateId): bool
{
    if ($updateId <= 0) {
        return true;
    }
    try {
        $st = q('INSERT IGNORE INTO processed_updates (update_id, created_at) VALUES (?, ?)', [$updateId, now()]);
    } catch (PDOException $e) {
        // اگر مهاجرت هنوز انجام نشده باشد، جدول همین‌جا ساخته و ثبت دوباره تلاش می‌شود.
        q('CREATE TABLE IF NOT EXISTS processed_updates (
               update_id BIGINT PRIMARY KEY, created_at DATETIME NULL,
               INDEX idx_processed_created (created_at)
           ) ENGINE=InnoDB CHARACTER SET utf8mb4');
        $st = q('INSERT IGNORE INTO processed_updates (update_id, created_at) VALUES (?, ?)', [$updateId, now()]);
    }
    if ($updateId % 100 === 0) {
        q('DELETE FROM processed_updates WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)');
    }
    return $st->rowCount() === 1;
}

/* ------------------------------------------------------------------ کاربران و مدیران */

/** مبلغ پاداش دعوت، به تومان؛ از پنل مدیریت قابل تغییر است. */
function referral_reward(): int
{
    return max(0, (int) setting_get('referral_reward', '10000'));
}

function is_blocked(int $uid): bool
{
    $r = one('SELECT blocked FROM users WHERE user_id = ?', [$uid]);
    return $r !== null && (int) $r['blocked'] === 1;
}

/** نقش مدیر: full یعنی دسترسی کامل، finance امور مالی و سفارش‌ها و support پشتیبانی و کاربران. */
function admin_role(int $uid): string
{
    if ($uid === (int) cfg('admin_id')) {
        return 'full';
    }
    $r = one('SELECT role FROM admins WHERE user_id = ?', [$uid]);
    return $r === null ? 'none' : (string) $r['role'];
}

function admin_allowed(int $uid, string $data): bool
{
    $role = admin_role($uid);
    if (!in_array($role, ['full', 'finance', 'support'], true)) {
        return false;
    }
    if ($role === 'full' || $data === 'admin_panel' || $data === 'admin_home' || $data === 'admin_cancel' || $data === 'back_main') {
        return true;
    }
    // تغییر موجودی کاربر کار مالی است؛ فقط مدیر مالی و مدیر کامل به آن دسترسی دارند.
    if (str_starts_with($data, 'user_bal')) {
        return $role === 'finance';
    }
    $finance = ['admin_finance', 'fin_', 'zarin_', 'admin_pending', 'admin_stats', 'wallet_approve_',
        'wallet_reject_', 'order_reply_', 'order_reject_', 'order_view_', 'admin_orders'];
    $support = ['admin_support', 'admin_tickets', 'ticket_', 'admin_users', 'users_', 'user_', 'admin_test',
        'set_test_limit', 'test_reply_', 'test_reject_', 'umsg_'];
    $list = $role === 'finance' ? $finance : $support;
    foreach ($list as $prefix) {
        if (str_starts_with($data, $prefix)) {
            return true;
        }
    }
    return false;
}

function admin_ids(): array
{
    $ids = [(int) cfg('admin_id')];
    foreach (rows('SELECT user_id FROM admins') as $r) {
        $ids[] = (int) $r['user_id'];
    }
    return array_values(array_unique($ids));
}

/**
 * شناسه‌ی مدیرانی که اعلان یک بخش را می‌گیرند: مالی و سفارش برای مدیر اصلی،
 * دسترسی کامل و مالی؛ تیکت و تست برای مدیر اصلی، دسترسی کامل و پشتیبانی.
 */
function admin_ids_for(string $section): array
{
    $roles = $section === 'support' ? ['full', 'support'] : ['full', 'finance'];
    $ids = [(int) cfg('admin_id')];
    $marks = implode(',', array_fill(0, count($roles), '?'));
    foreach (rows('SELECT user_id FROM admins WHERE role IN (' . $marks . ')', $roles) as $r) {
        $ids[] = (int) $r['user_id'];
    }
    return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
}

/** ثبت عملیات مهم مدیر در audit log؛ رمز و توکن هرگز در آن نوشته نمی‌شود. */
function audit_log_write(int $adminId, string $action, string $target = '', string $details = ''): void
{
    try {
        q('INSERT INTO audit_log (admin_id, action, target, details, created_at) VALUES (?, ?, ?, ?, ?)',
            [$adminId, mb_substr($action, 0, 80), mb_substr($target, 0, 120),
                $details !== '' ? mb_substr(panel_error_sanitize($details), 0, 500) : null, now()]);
    } catch (Throwable $e) {
        error_log('[SimorghBot audit] ' . $e->getMessage());
    }
}

function is_admin(int $uid): bool
{
    return in_array($uid, admin_ids(), true);
}

function get_user(int $uid): ?array
{
    return one('SELECT * FROM users WHERE user_id = ?', [$uid]);
}

/** کاربر را ثبت می‌کند یا نام و نام کاربری او را به‌روز نگه می‌دارد. */
function upsert_user(int $uid, string $username, string $firstName): void
{
    q('INSERT INTO users (user_id, username, first_name, balance, test_count, joined_at)
       VALUES (?, ?, ?, 0, 0, ?)
       ON DUPLICATE KEY UPDATE username = VALUES(username), first_name = VALUES(first_name)',
        [$uid, $username, $firstName, now()]);
}

/** افزایش یا کاهش موجودی توسط مدیر؛ موجودی هیچ‌وقت منفی نمی‌شود. */
function adjust_balance(int $uid, int $delta): bool
{
    if ($delta === 0) {
        return get_user($uid) !== null;
    }
    // کسر ناقص انجام نمی‌شود؛ اگر موجودی کافی نباشد یا کاربر وجود نداشته باشد، عملیات ناموفق است.
    $st = q('UPDATE users SET balance = balance + ? WHERE user_id = ? AND balance + ? >= 0',
        [$delta, $uid, $delta]);
    return $st->rowCount() === 1;
}

function bot_username(): string
{
    // نام کاربری ربات همیشه با توکن فعلی تطبیق داده می‌شود؛ اگر توکن عوض شده باشد، دوباره از تلگرام گرفته می‌شود
    $tag = substr(hash('sha256', (string) cfg('bot_token')), 0, 16);
    if (setting_get('bot_username_tag', '') === $tag) {
        $cached = (string) setting_get('bot_username', '');
        if ($cached !== '') {
            return $cached;
        }
    }
    $r = tg('getMe');
    $name = (string) ($r['result']['username'] ?? '');
    if ($name !== '') {
        setting_set('bot_username', $name);
        setting_set('bot_username_tag', $tag);
    }
    return $name;
}

function referral_link(int $uid): string
{
    return 'https://t.me/' . bot_username() . '?start=ref_' . $uid;
}

/** ثبت دعوت برای کاربر تازه، فقط یک بار. پاداش پس از نخستین سفارش تکمیل‌شده‌ی او واریز می‌شود. */
function apply_referral(int $newUid, int $referrerId): void
{
    if ($referrerId === $newUid || get_user($referrerId) === null) {
        return;
    }
    try {
        q('INSERT INTO referrals (referrer_id, referred_user_id, reward, created_at) VALUES (?, ?, ?, ?)',
            [$referrerId, $newUid, referral_reward(), now()]);
    } catch (PDOException $e) {
        return; // قبلاً ثبت شده است
    }
    send_text($referrerId, '👥 <b>دعوت شما ثبت شد</b>' . "\n\n" .
        'به‌محض اینکه کاربر دعوت‌شده نخستین خریدش را کامل کند، پاداش دعوت به کیف پول شما اضافه می‌شود.');
    send_report('users', '👥 <b>دعوت تازه ثبت شد</b>' . "\nکاربر دعوت‌شده: <code>" . $newUid . '</code>' .
        "\nدعوت‌کننده: <code>" . $referrerId . '</code>');
}

/**
 * واریز پاداش دعوت پس از نخستین سفارش تکمیل‌شده‌ی کاربر دعوت‌شده.
 * اجرای چندباره‌ی آن پاداش را دوباره واریز نمی‌کند.
 */
function referral_credit_first_order(int $uid): void
{
    $pdo = db();
    $referral = null;
    $ownTx = !$pdo->inTransaction();
    try {
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        $referral = one('SELECT * FROM referrals WHERE referred_user_id = ? AND credited = 0 FOR UPDATE', [$uid]);
        if ($referral === null
            || one("SELECT id FROM orders WHERE user_id = ? AND status = 'completed' LIMIT 1", [$uid]) === null) {
            if ($ownTx) {
                $pdo->rollBack();
            }
            return;
        }
        $st = q('UPDATE referrals SET credited = 1, credited_at = ? WHERE id = ? AND credited = 0',
            [now(), (int) $referral['id']]);
        if ($st->rowCount() !== 1) {
            if ($ownTx) {
                $pdo->rollBack();
            }
            return;
        }
        q('UPDATE users SET balance = balance + ? WHERE user_id = ?',
            [(int) $referral['reward'], (int) $referral['referrer_id']]);
        if ($ownTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SimorghBot referral_credit] ' . $e->getMessage());
        return;
    }
    if (!$ownTx) {
        return; // اعلان پس از نهایی شدن تراکنش بیرونی ارسال می‌شود؛ واریز در همان تراکنش ثبت شده است.
    }
    $referrerId = (int) $referral['referrer_id'];
    $balance = (int) (get_user($referrerId)['balance'] ?? 0);
    send_text($referrerId, '🎁 <b>پاداش دعوت واریز شد</b>' . "\n\n" .
        'مبلغ <b>' . money((int) $referral['reward']) . ' تومان</b> بابت دعوت موفق به کیف پول شما اضافه شد.' . "\n" .
        'موجودی جدید: <b>' . money($balance) . ' تومان</b>');
    send_report('users', '🎁 <b>پاداش دعوت واریز شد</b>' . "\nکاربر دعوت‌شده: <code>" . $uid . '</code>' .
        "\nدعوت‌کننده: <code>" . $referrerId . '</code>');
}

/* ------------------------------------------------------------------ گزارش‌ها در گروه (سوپرگروه دارای تاپیک) */

function report_chat(): string
{
    return setting_get('report_chat_id', '');
}

/** شناسه‌ی تاپیک هر دسته‌ی گزارش؛ اگر تاپیک وجود نداشته باشد، ساخته می‌شود. */
function ensure_topic(string $category): ?int
{
    $chat = report_chat();
    if ($chat === '' || !isset(REPORT_TOPICS[$category])) {
        return null;
    }
    $existing = setting_get('report_topic2_' . $category, '');
    if ($existing !== '') {
        return (int) $existing;
    }
    // ساخت تاپیک زیر قفل انجام می‌شود تا دو گزارش هم‌زمان، دو تاپیک جدا نسازند.
    $lock = 'simorgh_topic_' . $category;
    if (!db_lock_acquire($lock, 5)) {
        $existing = setting_get('report_topic2_' . $category, '');
        return $existing !== '' ? (int) $existing : null;
    }
    try {
        $existing = setting_get('report_topic2_' . $category, '');
        if ($existing !== '') {
            return (int) $existing;
        }
        $r = tg('createForumTopic', ['chat_id' => $chat, 'name' => REPORT_TOPICS[$category]]);
        if (empty($r['ok'])) {
            return null;
        }
        $tid = (int) $r['result']['message_thread_id'];
        setting_set('report_topic2_' . $category, (string) $tid);
        return $tid;
    } finally {
        db_lock_release($lock);
    }
}

/** ارسال گزارش به تاپیک مربوطه؛ اگر تاپیک حذف شده باشد، دوباره ساخته می‌شود. */
function send_report(string $category, string $text, ?string $photoId = null, ?string $markup = null): void
{
    $chat = report_chat();
    if ($chat === '') {
        return;
    }
    $token = (string) cfg('bot_token');
    $last = ['ok' => false, 'description' => 'unknown'];
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $tid = ensure_topic($category);
        $params = ['chat_id' => $chat, 'parse_mode' => 'HTML',
                   'disable_web_page_preview' => 'true'];
        if ($tid !== null) {
            $params['message_thread_id'] = $tid;
        }
        if ($markup !== null) {
            $params['reply_markup'] = $markup;
        }
        if ($photoId !== null) {
            $params += ['photo' => $photoId, 'caption' => $text];
            $last = tg_raw($token, 'sendPhoto', $params);
        } else {
            $params += ['text' => $text];
            $last = tg_raw($token, 'sendMessage', $params);
        }
        if (!empty($last['ok'])) {
            return;
        }
        // تاپیک فقط وقتی حذف و از نو ساخته می‌شود که واقعاً پیدا نشود؛
        // خطاهای دیگر، مثل متن بلند یا حذف ربات از گروه، تاپیک را از بین نمی‌برند.
        $desc = strtolower((string) ($last['description'] ?? ''));
        $threadGone = str_contains($desc, 'thread not found')
            || str_contains($desc, 'message thread not found')
            || str_contains($desc, 'topic_deleted')
            || str_contains($desc, 'topic deleted');
        if (!$threadGone) {
            break;
        }
        setting_set('report_topic2_' . $category, '');
    }
    report_telegram_failure('sendMessage', (string) ($last['description'] ?? 'unknown'));
}

/** بررسی و ثبت گروه گزارش؛ گروه باید سوپرگروه باشد و تاپیک‌ها (Topics) در آن فعال باشند. */
function set_report_chat(string $chatId): array
{
    $r = tg('getChat', ['chat_id' => $chatId]);
    if (empty($r['ok'])) {
        return ['ok' => false, 'error' => 'گروه پیدا نشد. ربات را به گروه اضافه و مدیر کنید، سپس دوباره تلاش کنید.'];
    }
    $chat = $r['result'];
    if (($chat['type'] ?? '') !== 'supergroup' || empty($chat['is_forum'])) {
        return ['ok' => false, 'error' => 'گروه گزارش باید سوپرگروه باشد و قابلیت تاپیک (Topics) در آن فعال باشد.'];
    }
    setting_set('report_chat_id', $chatId);
    foreach (array_keys(REPORT_TOPICS) as $cat) {
        setting_set('report_topic2_' . $cat, '');
    }
    foreach (array_keys(REPORT_TOPICS) as $cat) {
        ensure_topic($cat);
    }
    return ['ok' => true, 'title' => (string) ($chat['title'] ?? $chatId)];
}

/* ------------------------------------------------------------------ خرید و سفارش */

function product_by_id(int $id): ?array
{
    return one('SELECT * FROM products WHERE id = ?', [$id]);
}

/* ------------------------------------------------------------------ کد تخفیف */

function discount_row(string $code): ?array
{
    $code = strtoupper(trim($code));
    return $code === '' ? null : one('SELECT * FROM discount_codes WHERE code = ?', [$code]);
}

/** وضعیت کد: active | disabled | expired | exhausted */
function discount_state(array $d): string
{
    if ((int) $d['active'] !== 1) {
        return 'disabled';
    }
    if ($d['expires_at'] !== null && strtotime((string) $d['expires_at']) <= time()) {
        return 'expired';
    }
    if ($d['max_uses'] !== null && (int) $d['used_count'] >= (int) $d['max_uses']) {
        return 'exhausted';
    }
    return 'active';
}

/**
 * بررسی کد تخفیف برای مشتری؛ در صورت معتبر بودن خود کد و در غیر این صورت پیام خطا برمی‌گردد.
 */
function discount_validate(string $code, int $uid): array
{
    $d = discount_row($code);
    if ($d === null) {
        return ['error' => 'این کد تخفیف معتبر نیست؛ املای آن را بررسی کنید.'];
    }
    switch (discount_state($d)) {
        case 'disabled':
            return ['error' => 'این کد تخفیف غیرفعال شده است.'];
        case 'expired':
            return ['error' => 'مهلت استفاده از این کد تخفیف به پایان رسیده است.'];
        case 'exhausted':
            return ['error' => 'ظرفیت استفاده از این کد تخفیف تکمیل شده است.'];
    }
    $scopeError = discount_scope_error($d, $uid);
    if ($scopeError !== null) {
        return ['error' => $scopeError];
    }
    return ['discount' => $d];
}

/** آیا مشتری تا امروز سفارش پرداخت‌شده‌ای داشته است؟ */
function customer_has_orders(int $uid): bool
{
    // فقط سفارش پرداخت‌شده/تکمیل‌شده حساب می‌شود؛ سفارش رهاشده‌ی کارت‌به‌کارت
    // نباید کد «سفارش اول» را برای همیشه مسدود کند.
    return one("SELECT id FROM orders WHERE user_id = ?
                AND status IN ('completed', 'waiting_panel_details', 'nx_creating', 'pg_creating', 'nx_error', 'pg_error')
                LIMIT 1", [$uid]) !== null;
}

/** بررسی شرایط استفاده از کد برای کاربر؛ هنگام ثبت خرید نیز داخل تراکنش دوباره بررسی می‌شود. */
function discount_scope_error(array $d, int $uid): ?string
{
    $scope = (string) ($d['scope'] ?? 'all_once');
    if ($scope === 'first_order' && customer_has_orders($uid)) {
        return 'این کد تخفیف فقط برای اولین خرید شما معتبر است.';
    }
    if ($scope !== 'all'
        && one('SELECT id FROM discount_uses WHERE code_id = ? AND user_id = ?', [(int) $d['id'], $uid]) !== null) {
        return 'شما قبلاً از این کد تخفیف استفاده کرده‌اید.';
    }
    return null;
}

/**
 * ثبت یک بار استفاده از کد؛ باید داخل تراکنش انجام شود.
 * به‌روزرسانی شرطی نمی‌گذارد دو مشتری هم‌زمان آخرین ظرفیت کد را بگیرند.
 */
function claim_discount(array $d, int $uid, string $orderId): bool
{
    // شرایط کد، مثل یک بار برای هر کاربر یا فقط سفارش اول، همین‌جا دوباره بررسی می‌شود.
    if (discount_scope_error($d, $uid) !== null) {
        return false;
    }
    $st = q('UPDATE discount_codes SET used_count = used_count + 1
             WHERE id = ? AND active = 1 AND (max_uses IS NULL OR used_count < max_uses)
             AND (expires_at IS NULL OR expires_at > ?)', [(int) $d['id'], now()]);
    if ($st->rowCount() !== 1) {
        return false;
    }
    try {
        q('INSERT INTO discount_uses (code_id, user_id, order_id, created_at) VALUES (?, ?, ?, ?)',
            [(int) $d['id'], $uid, $orderId, now()]);
    } catch (PDOException $e) {
        q('UPDATE discount_codes SET used_count = used_count - 1 WHERE id = ?', [(int) $d['id']]);
        return false;
    }
    return true;
}

/** آزاد کردن ظرفیت کد تخفیف پس از رد یا لغو سفارش. */
function release_discount(string $orderId): void
{
    // فقط به تعداد استفاده‌هایی که واقعاً حذف شده‌اند از شمارنده کم می‌شود؛ اجرای دوباره اثر اضافه ندارد.
    $uses = rows('SELECT id, code_id FROM discount_uses WHERE order_id = ?', [$orderId]);
    foreach ($uses as $use) {
        $st = q('DELETE FROM discount_uses WHERE id = ?', [(int) $use['id']]);
        if ($st->rowCount() === 1) {
            q('UPDATE discount_codes SET used_count = GREATEST(0, used_count - 1) WHERE id = ?',
                [(int) $use['code_id']]);
        }
    }
}

/** محاسبه‌ی قیمت نهایی پس از تخفیف؛ همین مبلغ مبنای کسر از کیف پول و ثبت سفارش است. */
function price_with_discount(int $price, ?array $discount): array
{
    if ($discount === null) {
        return ['price' => $price, 'discount' => 0, 'code' => null, 'percent' => 0];
    }
    $percent = max(0, min(100, (int) $discount['percent']));
    $off = min(max(0, $price), (int) round(max(0, $price) * $percent / 100));
    return ['price' => max(0, $price - $off), 'discount' => $off,
        'code' => (string) $discount['code'], 'percent' => $percent];
}


/* ------------------------------------------------ نام کاربری نماینده */

/** نام‌های رزروشده‌ای که مشتری نمی‌تواند برای نمایندگی انتخاب کند. */
function reseller_username_reserved(): array
{
    return ['admin', 'administrator', 'root', 'owner', 'support', 'test', 'system', 'api',
        'panel', 'simorgh', 'simorghbot', 'nexora', 'pasarguard', 'manager', 'operator',
        'user', 'users', 'guest', 'demo', 'null', 'undefined', 'webmaster', 'moderator'];
}

/** اعتبارسنجی نام دلخواه؛ رشته‌ی خالی یعنی معتبر است. */
function reseller_username_validate(string $name): string
{
    $name = trim($name);
    $len = strlen($name);
    if ($len < 3 || $len > 34) {
        return 'نام کاربری باید بین ۳ تا ۳۴ نویسه باشد.';
    }
    if (preg_match('/^[A-Za-z][A-Za-z0-9_.\-]*$/', $name) !== 1) {
        return 'نام کاربری باید با حرف انگلیسی شروع شود و فقط حرف و عدد انگلیسی و _ و - و . داشته باشد.';
    }
    if (in_array(strtolower($name), reseller_username_reserved(), true)) {
        return 'این نام کاربری رزرو شده است؛ نام دیگری انتخاب کنید.';
    }
    return '';
}

/** قالب پیش‌فرض فعلی نام تصادفی هر پنل؛ اگر مدیر قالبی نذاشته همین حفظ می‌شود. */
function reseller_username_default_template(string $kind): string
{
    return $kind === 'pg' ? 'pg_{order}_{random}' : 'nx_{order}_{random}';
}

/** اعتبارسنجی قالب نام تصادفی؛ رشته‌ی خالی یعنی معتبر است. جای‌نگهدارها: {random} {order} {user} {product} */
function reseller_username_template_validate(string $tpl): string
{
    $tpl = trim($tpl);
    if ($tpl === '') {
        return '';
    }
    if (strlen($tpl) > 80) {
        return 'قالب نام کاربری نباید بیشتر از ۸۰ نویسه باشد.';
    }
    $stripped = str_replace(['{random}', '{order}', '{user}', '{product}'], '', $tpl);
    if (str_contains($stripped, '{') || str_contains($stripped, '}')) {
        return 'در قالب فقط این جای‌نگهدارها مجازند: {random} و {order} و {user} و {product}.';
    }
    if (!str_contains($tpl, '{random}') && !str_contains($tpl, '{order}')) {
        return 'قالب باید دست‌کم یکی از {random} یا {order} را داشته باشد تا نام‌ها تکراری نشوند.';
    }
    if (preg_match('/^[A-Za-z][A-Za-z0-9_.\-]*$/', $stripped === '' ? 'a' : $stripped) !== 1
        && preg_match('/^[A-Za-z0-9_.\-]+$/', $stripped) !== 1) {
        return 'بخش ثابت قالب فقط حرف و عدد انگلیسی و _ و - و . می‌تواند داشته باشد.';
    }
    // بدترین طول خروجی: random=8، order=8، user تا ۱۲ رقم، product تا ۱۲ نویسه.
    $worst = strlen(str_replace(
        ['{random}', '{order}', '{user}', '{product}'],
        [str_repeat('a', 8), str_repeat('a', 8), str_repeat('1', 12), str_repeat('a', 12)], $tpl));
    if ($worst > 34) {
        return 'قالب بیش از حد بلند است؛ نام ساخته‌شده نباید از ۳۴ نویسه بیشتر شود.';
    }
    if (preg_match('/^[A-Za-z]/', $tpl) !== 1 && !str_starts_with($tpl, '{product}')) {
        return 'قالب باید با حرف انگلیسی شروع شود.';
    }
    return '';
}

/** ساخت نام تصادفی از قالب؛ خروجی همیشه قواعد نام کاربری را رعایت می‌کند. */
function reseller_username_from_template(string $tpl, string $kind, string $orderId, int $uid, string $productName): string
{
    if (trim($tpl) === '' || reseller_username_template_validate($tpl) !== '') {
        $tpl = reseller_username_default_template($kind);
    }
    $product = strtolower(preg_replace('/[^A-Za-z0-9]+/', '', $productName) ?? '');
    $product = substr($product !== '' ? $product : 'panel', 0, 12);
    $name = str_replace(
        ['{random}', '{order}', '{user}', '{product}'],
        [bin2hex(random_bytes(4)),
         substr(preg_replace('/[^a-f0-9]/', '', hash('sha256', $orderId)) ?? '', 0, 8),
         (string) $uid, $product],
        trim($tpl));
    $name = substr(preg_replace('/[^A-Za-z0-9_.\-]/', '', $name) ?? '', 0, 34);
    if ($name === '' || preg_match('/^[A-Za-z]/', $name) !== 1) {
        $name = ($kind === 'pg' ? 'pg_' : 'nx_') . $name;
    }
    return substr($name, 0, 34);
}

/** محدودیت نرخ بررسی آزاد بودن نام برای هر کاربر: ۱۰ بار در ۱۰ دقیقه. */
function reseller_username_check_rate_ok(int $uid): bool
{
    $key = 'uname_rl_' . $uid;
    $now = time();
    $data = json_decode((string) setting_get($key, ''), true);
    $hits = is_array($data) ? array_values(array_filter($data, static fn($t) => is_numeric($t) && (int) $t > $now - 600)) : [];
    if (count($hits) >= 10) {
        return false;
    }
    $hits[] = $now;
    setting_set($key, json_encode($hits));
    return true;
}

/**
 * آزاد بودن نام روی پنل محصول بررسی می‌شود.
 * خروجی: ok، available (true/false/null یعنی بررسی نشد) و error فارسی.
 */
function reseller_username_available(array $product, string $name, int $uid, bool $rateLimit = true): array
{
    $err = reseller_username_validate($name);
    if ($err !== '') {
        return ['ok' => false, 'available' => false, 'error' => $err];
    }
    if ($rateLimit && !reseller_username_check_rate_ok($uid)) {
        return ['ok' => false, 'available' => null,
            'error' => 'بررسی نام کاربری بیش از حد انجام شده است؛ چند دقیقه دیگر دوباره تلاش کنید.'];
    }
    $snap = order_snapshot_from_product($product);
    return reseller_username_available_on_panel((string) $snap['kind'], (int) ($snap['panel_id'] ?? 0), $name);
}

/** آزاد بودن نام روی پنل مشخص (snapshot سفارش)؛ برای بررسی دوباره پیش از ساخت هم استفاده می‌شود. */
function reseller_username_available_on_panel(string $kind, int $panelId, string $name): array
{
    if ($kind === 'nx') {
        $panel = $panelId > 0 ? nx_panel($panelId) : null;
        if ($panel === null) {
            return ['ok' => false, 'available' => null, 'error' => 'پنل نکسورا / NX این محصول پیدا نشد.'];
        }
        $found = nx_find_admin($panel, $name);
        if (!$found['ok']) {
            return ['ok' => false, 'available' => null, 'error' => 'بررسی نام کاربری روی پنل انجام نشد؛ چند لحظه دیگر دوباره تلاش کنید.'];
        }
        return ['ok' => true, 'available' => $found['admin'] === null, 'error' => ''];
    }
    if ($kind === 'pg') {
        $panel = $panelId > 0 ? pg_panel_by_id($panelId) : pg_default_panel();
        if ($panel === null) {
            return ['ok' => false, 'available' => null, 'error' => 'پنل پاسارگارد این محصول پیدا نشد.'];
        }
        $auth = pg_token_for($panel);
        if (!$auth['ok']) {
            return ['ok' => false, 'available' => null, 'error' => 'بررسی نام کاربری روی پنل انجام نشد؛ چند لحظه دیگر دوباره تلاش کنید.'];
        }
        $found = pg_find_admin($panel, $auth['token'], $name);
        if ($found === false) {
            return ['ok' => false, 'available' => null, 'error' => 'بررسی نام کاربری روی پنل انجام نشد؛ چند لحظه دیگر دوباره تلاش کنید.'];
        }
        return ['ok' => true, 'available' => $found === null, 'error' => ''];
    }
    return ['ok' => true, 'available' => true, 'error' => ''];
}

/** متن پیام تحویل کامل نماینده؛ رمز فقط در نسخه‌ی ارسالی برای مشتری می‌آید. */
function reseller_delivery_text(string $kindLabel, string $productName, string $panelUrl, string $username,
    string $password, int $gb, int $maxUsers, int $days): string
{
    $start = date('Y/m/d');
    $end = date('Y/m/d', time() + $days * 86400);
    return "🎉 <b>نمایندگی {$kindLabel} شما آماده است</b>\n\n"
        . '📦 محصول: <b>' . h($productName) . "</b>\n"
        . '🌐 آدرس ورود پنل: <code>' . h($panelUrl) . "</code>\n"
        . '👤 نام کاربری: <code>' . h($username) . "</code>\n"
        . '🔑 رمز عبور: <code>' . h($password) . "</code>\n"
        . '💾 حجم سهمیه: <b>' . number_format($gb) . " گیگابایت</b>\n"
        . '👥 سقف کاربر: <b>' . number_format($maxUsers) . " نفر</b>\n"
        . "🗓 تاریخ شروع: <b>{$start}</b>\n"
        . "🗓 تاریخ پایان اعتبار: <b>{$end}</b> ({$days} روز)\n\n"
        . 'با این حساب می‌توانید کاربران زیرمجموعه‌ی نمایندگی خود را مدیریت کنید. اطلاعات ورود را در اختیار دیگران نگذارید.';
}

/**
 * شرایط تحویل محصول در لحظه‌ی ثبت سفارش؛ ویرایش بعدی محصول روی سفارش قبلی اثر نمی‌گذارد.
 * خروجی برای ستون‌های snap_* سفارش است و نام انتخابی مشتری فعلاً خالی می‌ماند.
 */
function order_snapshot_from_product(array $product): array
{
    if ((int) ($product['nx_enabled'] ?? 0) === 1) {
        return ['kind' => 'nx', 'panel_id' => (int) ($product['nx_panel_id'] ?? 0) ?: null,
            'data_gb' => (int) ($product['nx_data_gb'] ?? 0), 'days' => (int) ($product['nx_days'] ?? 0),
            'max_users' => (int) ($product['nx_max_users'] ?? 0),
            'username_mode' => (string) ($product['username_mode'] ?? 'random'),
            'username_template' => (string) ($product['username_template'] ?? '')];
    }
    if ((int) ($product['pg_enabled'] ?? 0) === 1) {
        return ['kind' => 'pg', 'panel_id' => (int) ($product['pg_panel_id'] ?? 0) ?: null,
            'data_gb' => (int) ($product['pg_data_gb'] ?? 0), 'days' => (int) ($product['pg_days'] ?? 0),
            'max_users' => (int) ($product['pg_max_users'] ?? 0),
            'username_mode' => (string) ($product['username_mode'] ?? 'random'),
            'username_template' => (string) ($product['username_template'] ?? '')];
    }
    return ['kind' => 'manual', 'panel_id' => null, 'data_gb' => null, 'days' => null,
        'max_users' => null, 'username_mode' => (string) ($product['username_mode'] ?? 'random'),
            'username_template' => (string) ($product['username_template'] ?? '')];
}

/** کد تخفیفی که کاربر برای خرید بعدی وارد کرده است، اگر وجود داشته باشد. */
function current_discount(int $uid): ?string
{
    $code = state_get($uid, 'discount');
    return $code === '' ? null : $code;
}

/**
 * آماده‌سازی خرید در یک تراکنش: قفل کردن ردیف کاربر، محصول و کد تخفیف به همین ترتیب،
 * خواندن دوباره‌ی قیمت و درصد تخفیف و بررسی فعال بودن پلن.
 */
function purchase_prepare_locked(int $uid, int $productId, ?string $code): array
{
    if (one('SELECT user_id FROM users WHERE user_id = ? FOR UPDATE', [$uid]) === null) {
        return ['error' => 'حساب کاربری پیدا نشد.'];
    }
    $product = one('SELECT * FROM products WHERE id = ? FOR UPDATE', [$productId]);
    if ($product === null || !plan_is_active((int) $product['plan'])) {
        return ['error' => 'این پلن در حال حاضر قابل خرید نیست.'];
    }
    // محصول متصل به پنل غیرفعال یا حذف‌شده فروخته نمی‌شود.
    if ((int) ($product['nx_enabled'] ?? 0) === 1) {
        $panel = (int) ($product['nx_panel_id'] ?? 0) > 0 ? nx_panel((int) $product['nx_panel_id']) : null;
        if ($panel === null || (int) $panel['enabled'] !== 1) {
            return ['error' => 'این پلن در حال حاضر قابل خرید نیست.'];
        }
    } elseif ((int) ($product['pg_enabled'] ?? 0) === 1) {
        $panel = (int) ($product['pg_panel_id'] ?? 0) > 0 ? pg_panel_by_id((int) $product['pg_panel_id']) : pg_default_panel();
        if ($panel === null || (int) $panel['enabled'] !== 1) {
            return ['error' => 'این پلن در حال حاضر قابل خرید نیست.'];
        }
    }
    $discount = null;
    if ($code !== null && trim($code) !== '') {
        $discount = one('SELECT * FROM discount_codes WHERE code = ? FOR UPDATE',
            [strtoupper(trim($code))]);
        if ($discount === null) {
            return ['error' => 'این کد تخفیف معتبر نیست؛ املای آن را بررسی کنید.'];
        }
        switch (discount_state($discount)) {
            case 'disabled':
                return ['error' => 'این کد تخفیف غیرفعال شده است.'];
            case 'expired':
                return ['error' => 'مهلت استفاده از این کد تخفیف به پایان رسیده است.'];
            case 'exhausted':
                return ['error' => 'ظرفیت استفاده از این کد تخفیف تکمیل شده است.'];
        }
        $scopeError = discount_scope_error($discount, $uid);
        if ($scopeError !== null) {
            return ['error' => $scopeError];
        }
    }
    return ['product' => $product, 'discount' => $discount,
        'pricing' => price_with_discount((int) $product['price'], $discount)];
}

/**
 * اعتبارسنجی تمدید نمایندگی پیش از ساخت سفارش.
 * $renew: ['kind' => 'nx'|'pg', 'reseller_id' => int] یا null برای خرید عادی.
 * نماینده باید مال همین کاربر باشد و نوع و پنل آن با snapshot محصول یکی باشد؛
 * محصول تمدید روی پنل دیگری یا از نوع دیگر، روی این نمایندگی اعمال نمی‌شود.
 * خروجی: error فارسی (خالی یعنی معتبر)، kind و reseller_id نرمال‌شده و ردیف نماینده.
 */
function renew_order_validate(int $uid, array $product, ?array $renew): array
{
    if ($renew === null) {
        return ['error' => '', 'kind' => null, 'reseller_id' => null, 'reseller' => null];
    }
    $kind = (string) ($renew['kind'] ?? '');
    $resellerId = (int) ($renew['reseller_id'] ?? 0);
    if (!in_array($kind, ['nx', 'pg'], true) || $resellerId <= 0) {
        return ['error' => 'نمایندگی موردنظر برای تمدید مشخص نیست؛ از بخش «پنل‌های من» دوباره شروع کنید.',
            'kind' => null, 'reseller_id' => null, 'reseller' => null];
    }
    if (!function_exists('reseller_get')) {
        return ['error' => 'تمدید نمایندگی فعلاً در دسترس نیست؛ کمی بعد دوباره تلاش کنید.',
            'kind' => null, 'reseller_id' => null, 'reseller' => null];
    }
    $reseller = reseller_get($kind, $resellerId);
    if (!is_array($reseller) || (int) ($reseller['user_id'] ?? 0) !== $uid) {
        return ['error' => 'این نمایندگی پیدا نشد؛ از بخش «پنل‌های من» نمایندگی خودتان را انتخاب کنید.',
            'kind' => null, 'reseller_id' => null, 'reseller' => null];
    }
    if ((string) ($reseller['status'] ?? '') === 'deleted') {
        return ['error' => 'این نمایندگی حذف شده است و امکان تمدید آن وجود ندارد.',
            'kind' => null, 'reseller_id' => null, 'reseller' => null];
    }
    if ((string) ($reseller['status'] ?? '') === 'creating') {
        return ['error' => 'ساخت این نمایندگی هنوز کامل نشده است؛ پس از کامل شدن ساخت، تمدید ممکن می‌شود.',
            'kind' => null, 'reseller_id' => null, 'reseller' => null];
    }
    $snap = order_snapshot_from_product($product);
    $label = $kind === 'nx' ? 'نکسورا / NX' : 'پاسارگارد';
    if ((string) $snap['kind'] !== $kind) {
        return ['error' => 'این محصول برای تمدید نمایندگی ' . $label . ' نیست؛ محصول هم‌نوع با نمایندگی‌تان را انتخاب کنید.',
            'kind' => null, 'reseller_id' => null, 'reseller' => null];
    }
    // پنل محصول و پنل نماینده باید یکی باشد. برای پاسارگارد، پنل خالی یعنی پنل پیش‌فرض.
    $snapPanel = (int) ($snap['panel_id'] ?? 0);
    $resellerPanel = (int) ($reseller['panel_id'] ?? 0);
    if ($kind === 'pg' && ($snapPanel <= 0 || $resellerPanel <= 0)) {
        $default = function_exists('pg_default_panel') ? pg_default_panel() : null;
        $defaultId = is_array($default) ? (int) ($default['id'] ?? 0) : 0;
        if ($snapPanel <= 0) {
            $snapPanel = $defaultId;
        }
        if ($resellerPanel <= 0) {
            $resellerPanel = $defaultId;
        }
    }
    if ($snapPanel <= 0 || $resellerPanel <= 0 || $snapPanel !== $resellerPanel) {
        return ['error' => 'این محصول روی پنل نمایندگی شما نیست و برای تمدید آن قابل استفاده نیست؛ محصول تمدید همین نمایندگی را انتخاب کنید.',
            'kind' => null, 'reseller_id' => null, 'reseller' => null];
    }
    return ['error' => '', 'kind' => $kind, 'reseller_id' => $resellerId, 'reseller' => $reseller];
}

/**
 * تحویل سفارش پرداخت‌شده از یک مسیر واحد: اول NX، بعد پاسارگارد و فقط اگر هیچ‌کدام
 * برای پلن فعال نیست موجودی دستی. خطای ساخت، سفارش را در nx_error/pg_error نگه
 * می‌دارد و به مدیران مالی اطلاع داده می‌شود تا تلاش دوباره ممکن باشد.
 * خروجی: delivered یعنی تحویل شد؛ manual یعنی تحویل دستی مدیر لازم است.
 */
function deliver_paid_order(string $orderId): array
{
    $order = one('SELECT o.*, p.nx_enabled, p.pg_enabled FROM orders o
                  LEFT JOIN products p ON p.id = o.product_id WHERE o.id = ?', [$orderId]);
    if ($order === null) {
        return ['ok' => false, 'delivered' => false, 'manual' => false, 'kind' => '', 'error' => 'این سفارش پیدا نشد.'];
    }
    if ((string) $order['status'] === 'completed') {
        return ['ok' => true, 'delivered' => true, 'manual' => false, 'kind' => '', 'error' => ''];
    }
    $snapKind = (string) ($order['snap_kind'] ?? '');
    // سفارش تمدید روی همان نماینده‌ی قبلی اعمال می‌شود و حساب تازه‌ای ساخته نمی‌شود؛
    // تأیید دستی محصول و تأیید رسید کارت‌به‌کارت هم از همین مسیر به اینجا می‌رسند.
    $renewKind = trim((string) ($order['renew_kind'] ?? ''));
    $isRenew = $renewKind !== '' || (int) ($order['renew_reseller_id'] ?? 0) > 0;
    $kind = in_array($renewKind, ['nx', 'pg'], true) ? $renewKind
        : (in_array($snapKind, ['nx', 'pg'], true) ? $snapKind
            : ($snapKind === 'manual' ? ''
                : ((int) ($order['nx_enabled'] ?? 0) === 1 ? 'nx'
                    : ((int) ($order['pg_enabled'] ?? 0) === 1 ? 'pg' : ''))));
    if ($isRenew && $kind === '') {
        // نوع تمدید نامعتبر است؛ سفارش نباید به تحویل دستی/موجودی بیفتد.
        $kind = 'nx';
    }
    if ($kind !== '') {
        try {
            if ($isRenew) {
                $result = function_exists('reseller_apply_renewal')
                    ? reseller_apply_renewal($order)
                    : ['ok' => false, 'error' => 'بخش تمدید نمایندگی در دسترس نیست؛ لطفاً دوباره تلاش کنید.'];
                if (!is_array($result)) {
                    $result = ['ok' => false, 'error' => 'تمدید نمایندگی انجام نشد.'];
                }
            } else {
                $result = $kind === 'nx' ? nx_create_reseller_for_order($orderId) : pg_create_reseller_for_order($orderId);
            }
        } catch (Throwable $e) {
            error_log('[SimorghBot deliver_paid_order] ' . $e->getMessage());
            $result = ['ok' => false, 'error' => $isRenew
                ? 'تمدید نمایندگی با خطای داخلی روبه‌رو شد؛ لطفاً دوباره تلاش کنید.'
                : 'ساخت نمایندگی با خطای داخلی روبه‌رو شد؛ لطفاً دوباره تلاش کنید.'];
        }
        if (!empty($result['ok'])) {
            return ['ok' => true, 'delivered' => true, 'manual' => false, 'kind' => $kind,
                'renew' => $isRenew, 'error' => ''];
        }
        $error = (string) ($result['error'] ?? ($isRenew ? 'تمدید نمایندگی انجام نشد.' : 'ساخت نمایندگی انجام نشد.'));
        // خطاهای پیش از شروع ساخت/تمدید (پنل غیرفعال، تنظیمات ناقص) وضعیت را عوض نکرده‌اند؛
        // سفارش باید در وضعیت خطا بماند تا در «در انتظار بررسی» دیده و دوباره تلاش شود.
        $taken = !$isRenew && !empty($result['username_taken']);
        $st = q("UPDATE orders SET status = ? WHERE id = ?
                 AND status IN ('waiting_admin', 'waiting_panel_details', 'nx_error', 'pg_error', 'username_taken')",
            [$taken ? 'username_taken' : $kind . '_error', $orderId]);
        if ($st->rowCount() === 1) {
            $label = $kind === 'nx' ? 'نکسورا / NX' : 'پاسارگارد';
            foreach (admin_ids_for('finance') as $aid) {
                if ($isRenew) {
                    send_text($aid, '⚠️ خطای تمدید نمایندگی ' . $label . "\n"
                        . 'شماره سفارش: <code>' . h($orderId) . '</code>' . "\n" . h($error) . "\n"
                        . 'سفارش در «در انتظار بررسی» باقی مانده است؛ پس از رفع مشکل، «تلاش دوباره تحویل» را بزنید تا تمدید روی همان نمایندگی اعمال شود.',
                        kb([[btn('🔁 تلاش دوباره تحویل', 'order_reply_' . $orderId, 'success')],
                            [btn('🖐 تحویل دستی', 'order_manual_' . $orderId, ''),
                             btn('💸 بازگشت وجه', 'order_reject_' . $orderId, 'danger')],
                            [btn('⏳ در انتظار بررسی', 'admin_pending', '')]]));
                } else {
                    send_text($aid, '⚠️ خطای ساخت نمایندگی ' . $label . "\n"
                        . 'شماره سفارش: <code>' . h($orderId) . '</code>' . "\n" . h($error) . "\n"
                        . 'سفارش در «در انتظار بررسی» باقی مانده است؛ پس از رفع مشکل، «تلاش دوباره تحویل» را بزنید.',
                        kb([[btn('🔁 تلاش دوباره تحویل', 'order_reply_' . $orderId, 'success'),
                             btn('✏️ تغییر نام کاربری', 'order_rename_' . $orderId, '')],
                            [btn('🖐 تحویل دستی', 'order_manual_' . $orderId, ''),
                             btn('💸 بازگشت وجه', 'order_reject_' . $orderId, 'danger')],
                            [btn('⏳ در انتظار بررسی', 'admin_pending', '')]]));
                }
            }
        }
        if ($taken) {
            send_text((int) $order['user_id'],
                '⚠️ نام کاربری انتخابی شما روی پنل گرفته شده است و نمایندگی با آن نام ساخته نشد.' . "\n"
                . 'پرداخت و سفارش شما حفظ شده است؛ لطفاً نام کاربری تازه‌ای بفرستید تا ساخت نمایندگی ادامه پیدا کند.',
                kb([[btn('✏️ انتخاب نام تازه', 'order_newname_' . $orderId, 'success')]]));
        }
        return ['ok' => false, 'delivered' => false, 'manual' => false, 'kind' => $kind,
            'renew' => $isRenew, 'username_taken' => $taken, 'error' => $error];
    }
    $stock = reserve_stock((int) $order['product_id'], (int) $order['user_id'], $orderId);
    if ($stock !== null && deliver_stock_order($orderId, $stock)) {
        return ['ok' => true, 'delivered' => true, 'manual' => false, 'kind' => 'stock', 'error' => ''];
    }
    return ['ok' => true, 'delivered' => false, 'manual' => true, 'kind' => 'stock', 'error' => ''];
}

/**
 * خرید با موجودی کیف پول و قیمت نهایی پس از تخفیف.
 * با $renew همین خرید، تمدید همان نمایندگی است و نام کاربری دلخواه لازم نیست و نادیده گرفته می‌شود.
 */
function buy_with_wallet(int $uid, int $productId, ?string $code = null, string $chosenUsername = '',
    ?array $renew = null): array
{
    $orderId = new_id('ORD');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $prepared = purchase_prepare_locked($uid, $productId, $code);
        if (isset($prepared['error'])) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => $prepared['error']];
        }
        $product = $prepared['product'];
        // اعتبارسنجی تمدید پیش از کسر موجودی و مصرف کد تخفیف انجام می‌شود.
        $renewCheck = renew_order_validate($uid, $product, $renew);
        if ($renewCheck['error'] !== '') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => $renewCheck['error']];
        }
        $discount = $prepared['discount'];
        $pricing = $prepared['pricing'];
        $price = $pricing['price'];
        if ($price > 0) {
            $st = $pdo->prepare('UPDATE users SET balance = balance - ? WHERE user_id = ? AND balance >= ?');
            $st->execute([$price, $uid, $price]);
            if ($st->rowCount() !== 1) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'موجودی کیف پول شما برای این خرید کافی نیست.'];
            }
        }
        if ($discount !== null && !claim_discount($discount, $uid, $orderId)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'این کد تخفیف دیگر قابل استفاده نیست.'];
        }
        $snap = order_snapshot_from_product($product);
        $ins = $pdo->prepare('INSERT INTO orders (id, user_id, product_id, amount, payment_method, status, created_at,
                              discount_code, discount_amount, snap_kind, snap_panel_id, snap_data_gb, snap_days,
                              snap_max_users, snap_username_mode, snap_username_template, chosen_username,
                              renew_kind, renew_reseller_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $ins->execute([$orderId, $uid, $productId, $price, 'wallet', 'waiting_panel_details', now(),
            $pricing['code'], $pricing['discount'], $snap['kind'], $snap['panel_id'], $snap['data_gb'],
            $snap['days'], $snap['max_users'], $snap['username_mode'], $snap['username_template'] ?? '',
            $renew === null && trim($chosenUsername) !== '' ? trim($chosenUsername) : null,
            $renewCheck['kind'], $renewCheck['reseller_id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SimorghBot buy_with_wallet] ' . $e->getMessage());
        return ['ok' => false, 'error' => 'خرید ثبت نشد. لطفاً چند لحظه دیگر دوباره تلاش کنید.'];
    }

    $product['price'] = $price;
    // سفارش و پرداخت ثبت شده‌اند؛ خطای تحویل/اطلاع‌رسانی نباید خرید را ناموفق نشان دهد.
    try {
        // محصول دارای تأیید دستی بعد از پرداخت قطعی هم در صف مدیر می‌ماند.
        if ((int) ($product['manual_approve'] ?? 0) === 1
            && ((int) ($product['nx_enabled'] ?? 0) === 1 || (int) ($product['pg_enabled'] ?? 0) === 1)) {
            notify_order_to_admins($orderId, $uid, $product, 'پرداخت از کیف پول؛ نیازمند تأیید مدیر');
            return ['ok' => true, 'order_id' => $orderId, 'product' => $product, 'amount' => $price, 'delivered' => false, 'renew' => $renew !== null];
        }
        $delivery = deliver_paid_order($orderId);
        if ($delivery['delivered']) {
            return ['ok' => true, 'order_id' => $orderId, 'product' => $product, 'amount' => $price, 'delivered' => true, 'renew' => $renew !== null];
        }
        // خطای NX/پاسارگارد داخل deliver_paid_order به مدیران اطلاع داده شده است؛
        // فقط تحویل دستیِ بدون موجودی به اطلاع سفارش تازه نیاز دارد.
        if ($delivery['manual']) {
            notify_order_to_admins($orderId, $uid, $product, 'پرداخت از کیف پول');
        }
    } catch (Throwable $e) {
        error_log('[SimorghBot buy_with_wallet] پس از ثبت سفارش: ' . $e->getMessage());
    }
    return ['ok' => true, 'order_id' => $orderId, 'product' => $product, 'amount' => $price, 'delivered' => false, 'renew' => $renew !== null];
}

/**
 * ثبت سفارش کارت‌به‌کارت با قیمت نهایی پس از تخفیف.
 * با $renew سفارش، تمدید همان نمایندگی است؛ پس از تأیید رسید مدیر، تحویل از
 * deliver_paid_order روی همان نماینده اعمال می‌شود و نام کاربری دلخواه لازم نیست.
 */
function create_card_order(int $uid, int $productId, ?string $code = null, string $chosenUsername = '',
    ?array $renew = null): ?string
{
    if (!payment_card_ready()) {
        return null; // بدون کارت ثبت‌شده، سفارش کارت‌به‌کارت ساخته نمی‌شود.
    }
    $orderId = new_id('ORD');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $prepared = purchase_prepare_locked($uid, $productId, $code);
        if (isset($prepared['error'])) {
            $pdo->rollBack();
            return null;
        }
        // اعتبارسنجی تمدید پیش از مصرف کد تخفیف و ساخت سفارش انجام می‌شود.
        $renewCheck = renew_order_validate($uid, $prepared['product'], $renew);
        if ($renewCheck['error'] !== '') {
            $pdo->rollBack();
            return null;
        }
        $pending = (int) scalar(
            "SELECT COUNT(*) FROM orders WHERE user_id = ? AND status = 'waiting_receipt'", [$uid]);
        if ($pending >= MAX_PENDING_CARD_ORDERS) {
            $pdo->rollBack();
            return null;
        }
        $discount = $prepared['discount'];
        $pricing = $prepared['pricing'];
        if ($discount !== null && !claim_discount($discount, $uid, $orderId)) {
            $pdo->rollBack();
            return null;
        }
        $snap = order_snapshot_from_product($prepared['product']);
        $pdo->prepare('INSERT INTO orders (id, user_id, product_id, amount, payment_method, status, created_at,
                       discount_code, discount_amount, snap_kind, snap_panel_id, snap_data_gb, snap_days,
                       snap_max_users, snap_username_mode, snap_username_template, chosen_username,
                       renew_kind, renew_reseller_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$orderId, $uid, $productId, $pricing['price'], 'card', 'waiting_receipt', now(),
                $pricing['code'], $pricing['discount'], $snap['kind'], $snap['panel_id'], $snap['data_gb'],
                $snap['days'], $snap['max_users'], $snap['username_mode'], $snap['username_template'] ?? '',
                $renew === null && trim($chosenUsername) !== '' ? trim($chosenUsername) : null,
                $renewCheck['kind'], $renewCheck['reseller_id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SimorghBot create_card_order] ' . $e->getMessage());
        return null;
    }
    return $orderId;
}

/**
 * لغو سفارش کارت‌به‌کارتِ در انتظار رسید توسط مشتری؛ ظرفیت کد تخفیف و پنل رزروشده همان‌جا آزاد می‌شوند.
 */
function cancel_pending_order(string $orderId, int $uid): bool
{
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $order = one('SELECT * FROM orders WHERE id = ? AND user_id = ? FOR UPDATE', [$orderId, $uid]);
        if ($order === null || $order['status'] !== 'waiting_receipt') {
            $pdo->rollBack();
            return false;
        }
        $st = q("UPDATE orders SET status = 'cancelled' WHERE id = ? AND status = 'waiting_receipt'", [$orderId]);
        if ($st->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }
        release_discount($orderId);
        q("UPDATE panel_stock SET status = 'available', user_id = NULL, order_id = NULL, sold_at = NULL
           WHERE order_id = ? AND status = 'sold'", [$orderId]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SimorghBot cancel_pending_order] ' . $e->getMessage());
        return false;
    }
}

/** بررسی می‌کند این تصویر رسید قبلاً برای شارژ یا سفارش دیگری ثبت نشده باشد. */
function receipt_unique_used(?string $fileUniqueId, string $exceptTable, string $exceptId): bool
{
    if ($fileUniqueId === null || $fileUniqueId === '') {
        return false;
    }
    foreach (['wallet_charges', 'orders'] as $table) {
        $sql = 'SELECT id FROM `' . $table . '` WHERE receipt_unique_id = ?';
        $params = [$fileUniqueId];
        if ($table === $exceptTable) {
            $sql .= ' AND id <> ?';
            $params[] = $exceptId;
        }
        if (one($sql . ' LIMIT 1', $params) !== null) {
            return true;
        }
    }
    return false;
}

/**
 * هش محتوای تصویر رسید (sha256) از فایل تلگرام؛ رسید مینی‌اپ با هر بار آپلود
 * شناسه‌ی تازه می‌گیرد، پس تکراری بودن فقط با محتوای خود تصویر معلوم می‌شود.
 * اگر دانلود ممکن نباشد، رشته‌ی خالی برمی‌گردد و بررسی شناسه‌ی یکتا همچنان برقرار است.
 */
function receipt_content_hash(string $fileId): string
{
    if ($fileId === '' || !function_exists('tg_download')) {
        return '';
    }
    try {
        $info = tg('getFile', ['file_id' => $fileId]);
        $path = (string) ($info['result']['file_path'] ?? '');
        if (empty($info['ok']) || $path === '') {
            return '';
        }
        $raw = tg_download('https://api.telegram.org/file/bot' . (string) cfg('bot_token') . '/' . $path);
        return is_string($raw) && $raw !== '' ? hash('sha256', $raw) : '';
    } catch (Throwable $e) {
        error_log('[SimorghBot receipt hash] ' . $e->getMessage());
        return '';
    }
}

/** آیا ستون receipt_hash در جدول هست؟ نتیجه در طول درخواست نگه داشته می‌شود. */
function receipt_hash_column(string $table): bool
{
    static $cache = [];
    if (!isset($cache[$table])) {
        try {
            $cache[$table] = one('SHOW COLUMNS FROM `' . $table . '` LIKE ?', ['receipt_hash']) !== null;
        } catch (Throwable $e) {
            $cache[$table] = false;
        }
    }
    return $cache[$table];
}

/**
 * ثبت هش رسید برای یک شارژ/سفارش؛ اگر همین تصویر قبلاً برای مورد دیگری ثبت شده
 * باشد false برمی‌گردد. بدون ستون receipt_hash، هش در settings با کلید خود هش
 * ثبت می‌شود تا نیازی به تغییر اسکیما نباشد.
 */
function receipt_hash_claim(string $hash, string $table, string $id): bool
{
    if ($hash === '') {
        return true;
    }
    $owner = $table . ':' . $id;
    if (!db_lock_acquire('receipt_hash_' . substr($hash, 0, 32), 5)) {
        return false;
    }
    try {
        foreach (['wallet_charges', 'orders'] as $t) {
            if (!receipt_hash_column($t)) {
                continue;
            }
            $row = one('SELECT id FROM `' . $t . '` WHERE receipt_hash = ? LIMIT 1', [$hash]);
            if ($row !== null && !($t === $table && (string) $row['id'] === $id)) {
                return false;
            }
        }
        $key = 'receipt_hash:' . $hash;
        $existing = setting_get($key, '');
        if ($existing !== '' && $existing !== $owner) {
            return false;
        }
        setting_set($key, $owner);
        if (receipt_hash_column($table)) {
            q('UPDATE `' . $table . '` SET receipt_hash = ? WHERE id = ?', [$hash, $id]);
        }
        return true;
    } finally {
        db_lock_release('receipt_hash_' . substr($hash, 0, 32));
    }
}

/** آزاد کردن هش ثبت‌شده وقتی اتصال رسید به شارژ/سفارش انجام نشد. */
function receipt_hash_release(string $hash, string $table, string $id): void
{
    if ($hash === '') {
        return;
    }
    $key = 'receipt_hash:' . $hash;
    if (setting_get($key, '') === $table . ':' . $id) {
        q('DELETE FROM settings WHERE k = ?', [$key]);
    }
    if (receipt_hash_column($table)) {
        q('UPDATE `' . $table . '` SET receipt_hash = NULL WHERE id = ? AND receipt_hash = ?', [$id, $hash]);
    }
}

function attach_order_receipt(string $orderId, int $uid, string $fileId, ?string $fileUniqueId = null): bool
{
    if (receipt_unique_used($fileUniqueId, 'orders', $orderId)) {
        return false;
    }
    $hash = receipt_content_hash($fileId);
    if (!receipt_hash_claim($hash, 'orders', $orderId)) {
        return false; // همین تصویر رسید قبلاً ثبت شده است.
    }
    try {
        $st = q("UPDATE orders SET receipt_file_id = ?, receipt_unique_id = ?, status = 'waiting_admin'
                 WHERE id = ? AND user_id = ? AND status = 'waiting_receipt'",
            [$fileId, $fileUniqueId !== '' ? $fileUniqueId : null, $orderId, $uid]);
    } catch (PDOException $e) {
        receipt_hash_release($hash, 'orders', $orderId);
        return false; // رسید تکراری است و دوباره ثبت نمی‌شود.
    }
    if ($st->rowCount() !== 1) {
        receipt_hash_release($hash, 'orders', $orderId);
        return false;
    }
    $order = one('SELECT * FROM orders WHERE id = ?', [$orderId]);
    $product = product_by_id((int) $order['product_id']) ?? ['name' => 'محصول'];
    $product['price'] = (int) $order['amount'];
    notify_order_to_admins($orderId, $uid, $product, 'کارت‌به‌کارت؛ رسید ارسال شده', $fileId);
    return true;
}

function notify_order_to_admins(string $orderId, int $uid, array $product, string $source, ?string $photoId = null): void
{
    $order = one('SELECT chosen_username, renew_kind, renew_reseller_id FROM orders WHERE id = ?', [$orderId]);
    $chosen = trim((string) ($order['chosen_username'] ?? ''));
    $renewKind = trim((string) ($order['renew_kind'] ?? ''));
    $renewLine = '';
    if (in_array($renewKind, ['nx', 'pg'], true) && (int) ($order['renew_reseller_id'] ?? 0) > 0) {
        $renewLine = "\n" . 'نوع سفارش: <b>تمدید نمایندگی '
            . ($renewKind === 'nx' ? 'نکسورا / NX' : 'پاسارگارد') . '</b>';
        if (function_exists('reseller_get')) {
            $reseller = reseller_get($renewKind, (int) $order['renew_reseller_id']);
            if (is_array($reseller) && trim((string) ($reseller['username'] ?? '')) !== '') {
                $renewLine .= "\n" . 'نام کاربری نماینده: <code>'
                    . h(trim((string) $reseller['username'])) . '</code>';
            }
        }
    }
    $text = '<b>سفارش تازه (' . h($source) . ')</b>' . "\n\n" .
        'شماره سفارش: <code>' . h($orderId) . '</code>' . "\n" .
        'شناسه‌ی کاربر: <code>' . $uid . '</code>' . "\n" .
        'محصول: ' . h($product['name'] ?? '') . "\n" .
        'مبلغ: ' . money($product['price'] ?? 0) . ' تومان'
        . $renewLine
        . ($chosen !== ''
            ? "\n" . 'نام کاربری انتخابی مشتری: <code>' . h($chosen) . '</code>'
            : '');
    $markup = kb([[
        btn('ارسال مشخصات پنل', 'order_reply_' . $orderId, 'success'),
        btn('رد سفارش', 'order_reject_' . $orderId, 'danger'),
    ], [btn('✏️ تغییر نام کاربری', 'order_rename_' . $orderId, '')], [admin_user_button($uid)]]);
    foreach (admin_ids_for('finance') as $aid) {
        if ($photoId !== null) {
            send_photo($aid, $photoId, $text, $markup);
        } else {
            send_text($aid, $text, $markup);
        }
    }
    send_report($photoId !== null ? 'finance' : 'purchases', $text, $photoId);
}

/** تکمیل سفارش و تحویل مشخصات پنل توسط مدیر. */
function complete_order(string $orderId, int $adminChat, int $adminMsgId, string $details, ?string $receipt = null): bool
{
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $order = one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
        if ($order === null) {
            $pdo->rollBack();
            return false;
        }

        // فقط سفارش پرداخت‌شده و در انتظار تحویل کامل می‌شود؛ سفارش بدون رسید هرگز تحویل نمی‌گیرد.
        $st = q(
            "UPDATE orders SET status = 'completed', panel_details = ?
             WHERE id = ? AND status IN ('waiting_admin', 'waiting_panel_details', 'nx_error', 'pg_error')",
            [$details, $orderId]
        );
        if ($st->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }

        $product = product_by_id((int) $order['product_id']);
        q('INSERT INTO panels (user_id, title, details, status, order_id, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [(int) $order['user_id'], $product['name'] ?? 'پنل', $details, 'active', $orderId, now()]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SimorghBot complete_order] ' . $e->getMessage());
        return false;
    }

    if ($receipt !== null) {
        send_text((int) $order['user_id'], $receipt);
    } elseif ($adminMsgId > 0) {
        $copied = copy_message((int) $order['user_id'], $adminChat, $adminMsgId);
        if (empty($copied['ok'])) {
            // کپی پیام مدیر نرسید؛ مشخصات ذخیره‌شده مستقیم ارسال می‌شود تا خریدار بی‌اطلاع نماند.
            send_text((int) $order['user_id'], '<code>' . h($details) . '</code>');
        }
        send_text((int) $order['user_id'], '<b>سرویس شما آماده شد.</b>' . "\n" .
            'مشخصات سرویس در بخش «پنل‌های من» ثبت شده است.');
    } else {
        send_text((int) $order['user_id'], '<code>' . h($details) . '</code>');
        send_text((int) $order['user_id'], '<b>سرویس شما آماده شد.</b>' . "\n" .
            'مشخصات سرویس در بخش «پنل‌های من» ثبت شده است.');
    }
    send_purchase_report($orderId, '✅ سفارش تکمیل شد', '✅');
    referral_credit_first_order((int) $order['user_id']);
    return true;
}

/** رد سفارش؛ اگر پرداخت از کیف پول بوده باشد، مبلغ به موجودی کاربر برمی‌گردد. */
function reject_order(string $orderId): bool
{
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $order = one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
        if ($order === null) {
            $pdo->rollBack();
            return false;
        }

        $st = q(
            "UPDATE orders SET status = 'rejected' WHERE id = ?
             AND status NOT IN ('rejected', 'completed', 'cancelled', 'nx_creating', 'pg_creating')",
            [$orderId]
        );
        if ($st->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }

        if ($order['payment_method'] === 'wallet') {
            q('UPDATE users SET balance = balance + ? WHERE user_id = ?',
                [(int) $order['amount'], (int) $order['user_id']]);
        }
        release_discount($orderId);
        // پنل رزروشده‌ی این سفارش به موجودی فروش برمی‌گردد تا بی‌دلیل «فروخته‌شده» نماند.
        q("UPDATE panel_stock SET status = 'available', user_id = NULL, order_id = NULL, sold_at = NULL
           WHERE order_id = ? AND status = 'sold'", [$orderId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SimorghBot reject_order] ' . $e->getMessage());
        return false;
    }

    send_text((int) $order['user_id'], '<b>❌ سفارش شما تأیید نشد</b>' . "\n" . RULE . "\n" .
        'شماره سفارش: <code>' . h($orderId) . '</code>' .
        ($order['payment_method'] === 'wallet' ? "\nمبلغ پرداختی به کیف پول شما برگشت داده شد." : ''));
    // اگر نماینده‌ای برای این سفارش روی پنل ساخته شده باشد، تعلیق می‌شود تا بعد از بازگشت وجه فعال نماند.
    try {
        if (function_exists('nx_suspend_reseller_for_order')) {
            nx_suspend_reseller_for_order($orderId);
        }
        if (function_exists('pg_suspend_reseller_for_order')) {
            pg_suspend_reseller_for_order($orderId);
        }
    } catch (Throwable $e) {
        error_log('[SimorghBot reject_order suspend] ' . $e->getMessage());
    }
    send_purchase_report($orderId, '❌ سفارش رد شد', '❌');
    return true;
}

function user_orders(int $uid, int $limit = 15): array
{
    return rows('SELECT o.*, p.name AS product_name FROM orders o
                 LEFT JOIN products p ON p.id = o.product_id
                 WHERE o.user_id = ? ORDER BY o.created_at DESC LIMIT ' . (int) $limit, [$uid]);
}

function active_panels(int $uid): array
{
    return rows("SELECT * FROM panels WHERE user_id = ? AND status = 'active' ORDER BY id DESC", [$uid]);
}

function payment_info(): array
{
    return ['card' => setting_get('payment_card', 'ثبت نشده'), 'owner' => setting_get('payment_owner', 'ثبت نشده')];
}

/** کارت پرداخت وقتی ثبت‌شده است که شماره‌ی ۱۶ رقمی و نام صاحب کارت هر دو موجود باشند. */
function payment_card_ready(): bool
{
    $card = preg_replace('/\D/', '', setting_get('payment_card', ''));
    $owner = trim(setting_get('payment_owner', ''));
    return strlen((string) $card) === 16 && $owner !== '' && $owner !== 'ثبت نشده';
}

/* ------------------------------------------------------------------ کیف پول */

/** ثبت درخواست شارژ کیف پول، در انتظار ارسال رسید. */
function create_charge(int $uid, int $amount): string
{
    if ($amount < 1000 || $amount > MAX_CHARGE_AMOUNT) {
        throw new InvalidArgumentException('مبلغ شارژ باید بین ۱٬۰۰۰ تا ' . money(MAX_CHARGE_AMOUNT) . ' تومان باشد.');
    }
    // بدون کارت ثبت‌شده و بدون درگاه آنلاین، راهی برای پرداخت شارژ نیست.
    if (!payment_card_ready() && !(function_exists('zarinpal_ready') && zarinpal_ready())) {
        throw new RuntimeException('پرداخت کارت‌به‌کارت فعلاً فعال نیست؛ شماره‌ی کارت پرداخت ثبت نشده است. لطفاً کمی بعد دوباره تلاش کنید یا با پشتیبانی در تماس باشید.');
    }
    $pending = (int) scalar(
        "SELECT COUNT(*) FROM wallet_charges WHERE user_id = ? AND status IN ('waiting', 'waiting_admin')", [$uid]);
    if ($pending >= MAX_PENDING_CHARGES) {
        throw new RuntimeException('چند درخواست شارژ در انتظار دارید. ابتدا همان‌ها را تکمیل یا لغو کنید، سپس درخواست تازه ثبت کنید.');
    }
    $cid = new_id('CHG');
    q("INSERT INTO wallet_charges (id, user_id, amount, status, created_at) VALUES (?, ?, ?, 'waiting', ?)",
        [$cid, $uid, $amount, now()]);
    try {
        send_report('finance', report_card('💳', 'درخواست شارژ کیف پول', [report_user_line($uid), 'مبلغ: <b>' . money($amount) . '</b> تومان', 'شماره درخواست شارژ: <code>' . h($cid) . '</code>']), null, report_markup($uid));
    } catch (Throwable $e) {
        error_log('[SimorghBot create_charge] گزارش: ' . $e->getMessage());
    }
    return $cid;
}

function attach_charge_receipt(string $cid, int $uid, string $fileId, ?string $fileUniqueId = null): bool
{
    if (receipt_unique_used($fileUniqueId, 'wallet_charges', $cid)) {
        return false;
    }
    $hash = receipt_content_hash($fileId);
    if (!receipt_hash_claim($hash, 'wallet_charges', $cid)) {
        return false; // همین تصویر رسید قبلاً ثبت شده است.
    }
    try {
        $st = q("UPDATE wallet_charges SET receipt_file_id = ?, receipt_unique_id = ?, receipt_at = ?, status = 'waiting_admin'
                 WHERE id = ? AND user_id = ? AND status = 'waiting'",
            [$fileId, $fileUniqueId !== '' ? $fileUniqueId : null, now(), $cid, $uid]);
    } catch (PDOException $e) {
        receipt_hash_release($hash, 'wallet_charges', $cid);
        return false; // رسید تکراری است و دوباره ثبت نمی‌شود.
    }
    if ($st->rowCount() < 1) {
        receipt_hash_release($hash, 'wallet_charges', $cid);
        return false;
    }
    $c = one('SELECT * FROM wallet_charges WHERE id = ?', [$cid]);
    $caption = '<b>رسید شارژ کیف پول</b>' . "\n\n" .
        'شناسه‌ی کاربر: <code>' . $uid . '</code>' . "\n" .
        'مبلغ: <b>' . money($c['amount']) . ' تومان</b>' . "\n" .
        'شماره درخواست شارژ: <code>' . h($cid) . '</code>';
    $markup = kb([[btn('تأیید شارژ', 'wallet_approve_' . $cid, 'success'), btn('❌ رد پرداخت', 'wallet_reject_' . $cid, 'danger')], [admin_action_button('➕ افزودن دستی موجودی', 'bp', $uid), admin_action_button('🚫 مسدود کردن کاربر', 'bk', $uid)], [admin_user_button($uid)]]);
    foreach (admin_ids_for('finance') as $aid) {
        send_photo($aid, $fileId, $caption, $markup);
    }
    // اگر تأیید خودکار فعال باشد، بررسی زمان‌بندی‌شده در پس‌زمینه آغاز می‌شود؛ نیازی به پیام تازه‌ی کاربر نیست.
    if (auto_confirm_waiting()) {
        auto_confirm_kick();
    }
    // در گزارش مالی فقط مشخصات کاربر و تراکنش می‌آید و تصویر رسید دوباره ارسال نمی‌شود.
    $u = get_user($uid);
    $name = ($u !== null && (string) $u['first_name'] !== '') ? h((string) $u['first_name']) : 'ثبت نشده';
    send_report('finance', report_card('🧾', 'درخواست شارژ کیف پول', [
        'نام: <b>' . $name . '</b>',
        report_user_line($uid),
        'مبلغ: <b>' . money($c['amount']) . ' تومان</b>',
        'شماره درخواست شارژ: <code>' . h($cid) . '</code>',
        'وضعیت: در انتظار بررسی',
    ]));
    return true;
}

/** تأیید شارژ فقط یک بار انجام می‌شود، حتی اگر دو مدیر هم‌زمان آن را تأیید کنند. */
function approve_charge(string $cid): bool
{
    // تغییر وضعیت و افزایش موجودی در یک تراکنش انجام می‌شود تا تأیید هم‌زمان دو مدیر، موجودی را دوبار اضافه نکند.
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $st = q("UPDATE wallet_charges SET status = 'approved'
                 WHERE id = ? AND status = 'waiting_admin' AND receipt_file_id IS NOT NULL", [$cid]);
        if ($st->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }
        $c = one('SELECT * FROM wallet_charges WHERE id = ?', [$cid]);
        if ($c === null) {
            $pdo->rollBack();
            return false;
        }
        q('UPDATE users SET balance = balance + ? WHERE user_id = ?', [(int) $c['amount'], (int) $c['user_id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[SimorghBot approve_charge] ' . $e->getMessage());
        return false;
    }
    charge_settle_customer($cid);
    $balance = (int) (get_user((int) $c['user_id'])['balance'] ?? 0);
    send_text((int) $c['user_id'], '<b>✅ شارژ کیف پول شما انجام شد</b>' . "\n" . RULE . "\n" .
        'مبلغ افزوده‌شده: <b>' . money($c['amount']) . ' تومان</b>' . "\n" .
        'موجودی جدید: <b>' . money($balance) . ' تومان</b>');
    send_report('finance', '<b>شارژ کیف پول تأیید شد</b>' . "\n<code>" . h($cid) . '</code>');
    return true;
}

/**
 * ثبت شارژ آنلاین پس از تأیید زرین‌پال؛ وضعیت پرداخت، درخواست شارژ و افزایش موجودی در یک تراکنش ثبت می‌شوند.
 */
function approve_online_charge(string $cid, string $authority, string $refId): bool
{
    $pdo = db();
    try {
        $pdo->beginTransaction();

        $payment = one(
            "SELECT * FROM gateway_payments WHERE authority = ? AND charge_id = ? FOR UPDATE",
            [$authority, $cid]
        );
        if ($payment === null || !in_array($payment['status'], ['verifying', 'paid'], true)) {
            $pdo->rollBack();
            return false;
        }

        // پرداختی که قبلاً نهایی شده است نباید دوباره به موجودی اضافه شود.
        if ($payment['status'] === 'paid') {
            $pdo->rollBack();
            return one("SELECT id FROM wallet_charges WHERE id = ? AND status = 'approved'", [$cid]) !== null;
        }

        $charge = one("SELECT * FROM wallet_charges WHERE id = ? FOR UPDATE", [$cid]);
        $creditable = $charge !== null
            && (int) $charge['user_id'] === (int) $payment['user_id']
            && (int) $charge['amount'] === (int) $payment['amount']
            && in_array($charge['status'], ['waiting', 'waiting_admin', 'cancelled'], true);
        // اگر کد پیگیری روی پرداخت دیگری هم ثبت شده باشد، این پرداخت به‌صورت خودکار اعتبار نمی‌گیرد.
        if ($creditable && $refId !== ''
            && one('SELECT authority FROM gateway_payments WHERE ref_id = ? AND authority <> ? LIMIT 1',
                [$refId, $authority]) !== null) {
            $creditable = false;
        }
        if (!$creditable) {
            // پرداخت در درگاه تأیید شده اما واریز خودکار آن ممکن نیست؛ مثلاً درخواست شارژ قبلاً تأیید یا رد شده
            // یا این پرداخت دوم همان درخواست است. چنین پرداختی بی‌صدا رها نمی‌شود و برای بررسی دستی به مدیران اطلاع داده می‌شود.
            $st = q("UPDATE gateway_payments SET status = 'manual_review'
                     WHERE authority = ? AND status = 'verifying'", [$authority]);
            $pdo->commit();
            if ($st->rowCount() === 1) {
                $text = '<b>⚠️ پرداخت آنلاین نیازمند بررسی دستی است</b>' . "\n"
                    . 'شماره درخواست شارژ: <code>' . h($cid) . '</code>' . "\n"
                    . 'مبلغ: <b>' . money((int) $payment['amount']) . ' تومان</b>' . "\n"
                    . 'کد پیگیری: <code>' . h($refId) . '</code>' . "\n"
                    . 'پرداخت در زرین‌پال تأیید شده، اما مبلغ به کیف پول کاربر اضافه نشده است. لطفاً آن را بررسی کنید و در صورت نیاز، مبلغ را به کاربر برگردانید یا موجودی او را شارژ کنید.';
                foreach (admin_ids_for('finance') as $aid) {
                    send_text($aid, $text);
                }
                send_report('finance', $text);
            }
            return false;
        }

        $chargeUpdate = q(
            "UPDATE wallet_charges SET status = 'approved' WHERE id = ? AND status IN ('waiting', 'waiting_admin', 'cancelled')",
            [$cid]
        );
        if ($chargeUpdate->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }

        $paymentUpdate = q(
            "UPDATE gateway_payments SET status = 'paid', ref_id = ? WHERE authority = ? AND status = 'verifying'",
            [$refId, $authority]
        );
        if ($paymentUpdate->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }

        q('UPDATE users SET balance = balance + ? WHERE user_id = ?', [
            (int) $charge['amount'],
            (int) $charge['user_id'],
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SimorghBot approve_online_charge] ' . $e->getMessage());
        return false;
    }

    charge_settle_customer($cid);
    $user = get_user((int) $charge['user_id']);
    $balance = (int) ($user['balance'] ?? 0);
    send_text((int) $charge['user_id'],
        '<b>✅ پرداخت آنلاین شما تأیید شد</b>' . "\n" . RULE . "\n"
        . 'مبلغ افزوده‌شده: <b>' . money($charge['amount']) . ' تومان</b>' . "\n"
        . 'موجودی جدید: <b>' . money($balance) . ' تومان</b>' . "\n"
        . 'کد پیگیری: <code>' . h($refId) . '</code>');
    send_report('finance', '<b>شارژ آنلاین کیف پول تأیید شد</b>' . "\n"
        . 'شماره درخواست شارژ: <code>' . h($cid) . '</code>' . "\n"
        . 'کد پیگیری: <code>' . h($refId) . '</code>');
    return true;
}

function reject_charge(string $cid): bool
{
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $charge = one('SELECT * FROM wallet_charges WHERE id = ? FOR UPDATE', [$cid]);
        if ($charge === null || !in_array($charge['status'], ['waiting', 'waiting_admin'], true)) {
            $pdo->rollBack();
            return false;
        }
        // تا وقتی پرداخت آنلاین این درخواست در جریان است، رد کردن آن مجاز نیست؛
        // در غیر این صورت ممکن است پول از کاربر کسر شود اما موجودی او شارژ نشود.
        if (one("SELECT authority FROM gateway_payments
                 WHERE charge_id = ? AND status IN ('pending', 'verifying') LIMIT 1", [$cid]) !== null) {
            $pdo->rollBack();
            return false;
        }
        $st = q("UPDATE wallet_charges SET status = 'rejected'
                 WHERE id = ? AND status IN ('waiting', 'waiting_admin')", [$cid]);
        if ($st->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SimorghBot reject_charge] ' . $e->getMessage());
        return false;
    }
    charge_settle_customer($cid);
    $c = one('SELECT user_id FROM wallet_charges WHERE id = ?', [$cid]);
    send_text((int) $c['user_id'], '<b>❌ درخواست شارژ کیف پول شما تأیید نشد</b>' . "\n" . RULE . "\n" . 'اگر رسید را درست ارسال کرده‌اید یا پرسشی دارید، از بخش پشتیبانی پیام بدهید.');
    send_report('finance', '<b>درخواست شارژ رد شد</b>' . "\n<code>" . h($cid) . '</code>');
    return true;
}

/* ------------------------------------------------------------------ تست رایگان */

function test_limit(): int
{
    return (int) setting_get('test_limit', '1');
}

/** ثبت درخواست تست رایگان و برگرداندن نتیجه یا دلیل ناموفق بودن آن. */
function create_test_request(int $uid): array
{
    if (!test_enabled()) {
        return ['ok' => false, 'error' => 'تست رایگان در حال حاضر فعال نیست.'];
    }
    $tid = new_id('TST');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // قفل ردیف کاربر نمی‌گذارد درخواست‌های هم‌زمان ربات و مینی‌اپ سقف تست را دور بزنند.
        $user = one('SELECT * FROM users WHERE user_id = ? FOR UPDATE', [$uid]);
        if ($user === null) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'حساب کاربری پیدا نشد.'];
        }
        if ((int) $user['test_count'] >= test_limit()) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'سهمیه‌ی تست رایگان شما تمام شده است.'];
        }
        if ((int) scalar("SELECT COUNT(*) FROM test_requests WHERE user_id = ? AND status = 'waiting'", [$uid]) > 0) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'درخواست تست قبلی شما هنوز در دست بررسی است؛ لطفاً منتظر پاسخ آن بمانید.'];
        }
        q("INSERT INTO test_requests (id, user_id, status, created_at) VALUES (?, ?, 'waiting', ?)", [$tid, $uid, now()]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SimorghBot create_test_request] ' . $e->getMessage());
        return ['ok' => false, 'error' => 'درخواست تست ثبت نشد. لطفاً کمی بعد دوباره تلاش کنید.'];
    }
    $text = '<b>درخواست تست رایگان</b>' . "\n\n" .
        report_user_line($uid) . "\n" .
        'شماره درخواست: <code>' . h($tid) . '</code>';
    $markup = kb([[btn('ارسال تست', 'test_reply_' . $tid, 'success'), btn('رد درخواست', 'test_reject_' . $tid, 'danger')]]);
    foreach (admin_ids_for('support') as $aid) {
        send_text($aid, $text, $markup);
    }
    send_report('users', $text);
    return ['ok' => true, 'id' => $tid];
}

/* ------------------------------------------------------------------ پشتیبانی */

function open_ticket(int $uid, string $message, ?string $photoId = null): int
{
    $open = (int) scalar("SELECT COUNT(*) FROM tickets WHERE user_id = ? AND status IN ('open', 'answered')", [$uid]);
    if ($open >= MAX_OPEN_TICKETS) {
        throw new RuntimeException('چند تیکت باز دارید. لطفاً ابتدا منتظر پاسخ همان‌ها بمانید، سپس تیکت تازه ثبت کنید.');
    }
    q("INSERT INTO tickets (user_id, message, status, created_at, updated_at) VALUES (?, ?, 'open', ?, ?)",
        [$uid, $message, now(), now()]);
    $tid = (int) db()->lastInsertId();
    // توضیح عکس در تلگرام حداکثر ۱۰۲۴ نویسه است؛ متن‌های بلندتر برای ارسال کوتاه می‌شوند.
    $limit = $photoId !== null ? 600 : 3000;
    $body = mb_strlen($message) > $limit ? mb_substr($message, 0, $limit) . '…' : $message;
    $text = '<b>🎫 تیکت جدید #' . $tid . '</b>' . "\n" .
        ticket_user_block($uid) . "\n\n" . h($body);
    $markup = kb([[btn('پاسخ', 'ticket_reply_' . $tid, 'success'), btn('بستن', 'ticket_close_' . $tid, 'danger')]]);
    try {
        foreach (admin_ids_for('support') as $aid) {
            if ($photoId !== null) {
                send_photo($aid, $photoId, $text, $markup);
            } else {
                send_text($aid, $text, $markup);
            }
        }
        send_report('users', $text, $photoId);
    } catch (Throwable $e) {
        // تیکت ثبت شده است؛ خطای اطلاع‌رسانی نباید آن را ناموفق نشان دهد.
        error_log('[SimorghBot open_ticket] اطلاع‌رسانی: ' . $e->getMessage());
    }
    return $tid;
}

/* ------------------------------------------------------------ موجودی پنل‌های آماده‌ی فروش */

/**
 * یک پنل آماده از همین پلن را برای سفارش رزرو می‌کند.
 * به‌روزرسانی شرطی نمی‌گذارد دو خرید هم‌زمان یک پنل را بگیرند.
 */
function reserve_stock(int $productId, int $uid, string $orderId): ?array
{
    $existing = one("SELECT * FROM panel_stock WHERE order_id = ? AND status = 'sold' ORDER BY id LIMIT 1",
        [$orderId]);
    if ($existing !== null) {
        return $existing;
    }
    try {
        // رزرو اتمیک یک پنل آزاد؛ در خریدهای هم‌زمان هم تا وقتی موجودی هست، رزرو انجام می‌شود.
        $st = q("UPDATE panel_stock SET status = 'sold', user_id = ?, order_id = ?, sold_at = ?
                 WHERE product_id = ? AND status = 'available' ORDER BY id LIMIT 1",
            [$uid, $orderId, now(), $productId]);
    } catch (PDOException $e) {
        // اگر همین سفارش قبلاً پنلی رزرو کرده باشد، همان پنل برگردانده می‌شود.
        return one("SELECT * FROM panel_stock WHERE order_id = ? AND status = 'sold' ORDER BY id LIMIT 1",
            [$orderId]);
    }
    if ($st->rowCount() !== 1) {
        return null;
    }
    return one("SELECT * FROM panel_stock WHERE order_id = ? AND status = 'sold' ORDER BY id LIMIT 1",
        [$orderId]);
}

/** آزاد کردن پنل رزروشده پس از ناموفق بودن تحویل؛ فقط همان ردیف فروخته‌شده و سفارش مربوطه. */
function release_stock(int $stockId, ?string $orderId = null): void
{
    if ($orderId !== null) {
        q("UPDATE panel_stock SET status = 'available', user_id = NULL, order_id = NULL, sold_at = NULL
           WHERE id = ? AND status = 'sold' AND order_id = ?", [$stockId, $orderId]);
        return;
    }
    q("UPDATE panel_stock SET status = 'available', user_id = NULL, order_id = NULL, sold_at = NULL
       WHERE id = ? AND status = 'sold'", [$stockId]);
}

/** تحویل خودکار پنل آماده و ارسال رسید خرید برای مشتری. */
function deliver_stock_order(string $orderId, array $stock): bool
{
    $order = one('SELECT * FROM orders WHERE id = ?', [$orderId]);
    if ($order === null) {
        release_stock((int) $stock['id'], $orderId);
        return false;
    }
    if ($order['status'] === 'completed') {
        return true; // این سفارش قبلاً تحویل شده است؛ پنل تحویل‌شده دوباره آزاد نمی‌شود.
    }
    $product = product_by_id((int) $order['product_id']);
    $productName = (string) ($product['name'] ?? 'پلن');
    $details = 'آدرس پنل: ' . $stock['address'] . "\n" .
        'نام کاربری: ' . $stock['name'] . "\n" .
        'رمز عبور: ' . $stock['password'];
    $receipt = '<b>رسید خرید</b>' . "\n" . RULE . "\n" .
        'نام پلن: <b>' . h($productName) . '</b>' . "\n" .
        'شماره سفارش: <code>' . h($orderId) . '</code>' . "\n" .
        'تاریخ خرید: ' . h(now()) . "\n\n" .
        '<b>مشخصات پنل</b>' . "\n\n" .
        panel_details_html($details) . "\n\n" .
        'مشخصات سرویس در بخش «پنل‌های من» هم ثبت شده است.';
    if (!complete_order($orderId, 0, 0, $details, $receipt)) {
        $fresh = one('SELECT status FROM orders WHERE id = ?', [$orderId]);
        if (($fresh['status'] ?? '') !== 'completed') {
            release_stock((int) $stock['id'], $orderId);
        }
        return false;
    }
    return true;
}

/* ------------------------------------------------------------ ارسال همگانی */

/** شناسه‌ی عددی خود ربات، برگرفته از توکن؛ برای خود ربات پیام ارسال نمی‌شود. */
function bot_user_id(): int
{
    return (int) explode(':', (string) cfg('bot_token'))[0];
}

function broadcast_markup(string $type): ?string
{
    return match ($type) {
        'buy' => kb([[btn('خرید پنل', 'buy_panel', '')]]),
        'referral' => kb([[btn('دعوت دوستان', 'referral', '')]]),
        'wallet' => kb([[btn('کیف پول', 'wallet', '')]]),
        default => null,
    };
}

/** متن نمایش پیشرفت ارسال همگانی. */
function broadcast_progress(array $job, int $processed): void
{
    $total = (int) $job['total'];
    $text = '<b>📤 ارسال همگانی در حال انجام است</b>' . "\n" . RULE . "\n" .
        'ارسال‌شده: <b>' . fa((string) $processed) . '</b> از <b>' . fa((string) $total) . '</b>' . "\n" .
        'باقی‌مانده: <b>' . fa((string) max(0, $total - $processed)) . '</b>' . "\n" .
        'موفق: ' . fa((string) $job['ok_count']) . ' پیام | ناموفق: ' . fa((string) $job['fail_count']);
    tg_raw((string) cfg('bot_token'), 'editMessageText', [
        'chat_id' => (int) $job['admin_id'], 'message_id' => (int) $job['progress_msg'],
        'text' => $text, 'parse_mode' => 'HTML',
        'reply_markup' => kb([[btn('لغو عملیات', 'bc_cancel_' . (int) $job['id'], '')]]),
    ]);
}

/** پایان ارسال همگانی: پیام پیشرفت حذف و نتیجه برای مدیر فرستاده می‌شود. */
function broadcast_finish(array $job): void
{
    $st = q("UPDATE broadcast_jobs SET status = 'done' WHERE id = ? AND status = 'running'", [(int) $job['id']]);
    if ($st->rowCount() !== 1) {
        return; // عملیات لغو شده یا قبلاً تمام شده است؛ پیام موفقیت ارسال نمی‌شود.
    }
    if ((int) $job['progress_msg'] > 0) {
        delete_message((int) $job['admin_id'], (int) $job['progress_msg']);
    }
    send_text((int) $job['admin_id'], '<b>✅ ارسال همگانی کامل شد</b>' . "\n" . RULE . "\n" .
        'ارسال موفق: <b>' . fa((string) $job['ok_count']) . '</b>' . "\n" .
        'ناموفق: <b>' . fa((string) $job['fail_count']) . '</b>',
        kb([admin_back('admin_home')]));
}

/**
 * ارسال یک دسته از پیام‌های همگانی؛ اگر کاری برای انجام بوده باشد true برمی‌گردد.
 */
function broadcast_tick(int $batch): bool
{
    // در هر لحظه فقط یک پردازش، کرون یا حلقه‌ی مدیر، پیام می‌فرستد تا ارسال تکراری رخ ندهد.
    if (!db_lock_acquire('simorgh_broadcast', 0)) {
        return false;
    }
    try {
        return broadcast_tick_inner($batch);
    } finally {
        db_lock_release('simorgh_broadcast');
    }
}

function broadcast_tick_inner(int $batch): bool
{
    $job = one("SELECT * FROM broadcast_jobs WHERE status = 'running' ORDER BY id LIMIT 1");
    if ($job === null) {
        return false;
    }
    $last = (int) $job['last_user'];
    $users = rows('SELECT user_id FROM users WHERE blocked = 0 AND user_id > ? AND user_id <> ? ORDER BY user_id LIMIT '
        . (int) $batch, [$last, bot_user_id()]);
    if ($users === []) {
        broadcast_finish($job);
        return true;
    }
    $markup = broadcast_markup((string) $job['markup_type']);
    $ok = (int) $job['ok_count'];
    $fail = (int) $job['fail_count'];
    foreach ($users as $u) {
        if ((string) scalar('SELECT status FROM broadcast_jobs WHERE id = ?', [(int) $job['id']]) !== 'running') {
            break; // لغو شده؛ ادامه‌ی این دسته ارسال نمی‌شود.
        }
        $target = (int) $u['user_id'];
        $r = copy_message($target, (int) $job['from_chat'], (int) $job['msg_id'], $markup);
        if (!empty($r['ok'])) {
            $ok++;
        } else {
            $fail++;
        }
        $last = $target;
        usleep(35000);
    }
    q('UPDATE broadcast_jobs SET last_user = ?, ok_count = ?, fail_count = ? WHERE id = ? AND last_user = ?',
        [$last, $ok, $fail, (int) $job['id'], (int) $job['last_user']]);
    $job['ok_count'] = $ok;
    $job['fail_count'] = $fail;
    if ((string) scalar('SELECT status FROM broadcast_jobs WHERE id = ?', [(int) $job['id']]) === 'running') {
        broadcast_progress($job, $ok + $fail);
    }
    return true;
}

/* ------------------------------------------------------------ دسته‌بندی‌های خرید */

/** در نخستین اجرا، سه دسته‌بندی پیش‌فرض ثبت می‌شود. */
function plan_seed(): void
{
    if (setting_get('plan_durations_seeded', '') !== '1'
        && (int) scalar('SELECT COUNT(*) FROM plan_durations') === 0) {
        foreach ([1 => 'یک ماهه', 2 => 'دو ماهه', 3 => 'سه ماهه'] as $months => $label) {
            q('INSERT IGNORE INTO plan_durations (months, label, active, created_at) VALUES (?, ?, 1, ?)',
                [$months, $label, now()]);
        }
        setting_set('plan_durations_seeded', '1');
    }
}

function plan_durations(bool $activeOnly = true): array
{
    plan_seed();
    return rows('SELECT * FROM plan_durations' . ($activeOnly ? ' WHERE active = 1' : '') . ' ORDER BY months');
}

function plan_find(int $months): ?array
{
    plan_seed();
    return one('SELECT * FROM plan_durations WHERE months = ?', [$months]);
}

function plan_is_active(int $months): bool
{
    $p = plan_find($months);
    return $p !== null && (int) $p['active'] === 1;
}

/** نام نمایشی دسته‌بندی: نام انتخابی مدیر یا نام پیش‌فرض بر اساس تعداد ماه. */
function plan_title(int $months): string
{
    $p = plan_find($months);
    $label = trim((string) ($p['label'] ?? ''));
    return $label !== '' ? $label : fa((string) $months) . ' ماهه';
}

/** فهرست دسته‌بندی‌های فعال برای راهنمای ورود اطلاعات مدیر. */
function plan_list_text(): string
{
    $nums = array_map(static fn(array $p): string => fa((string) (int) $p['months']), plan_durations(true));
    return $nums === [] ? '—' : implode('، ', $nums);
}

/* ------------------------------------------------------------ متن‌های قابل ویرایش ربات */

/** متن‌هایی که مدیر می‌تواند از پنل مدیریت تغییر دهد. */
function bot_text_parts(): array
{
    return [
        'welcome' => ['title' => 'متن خوش‌آمد', 'hint' => 'برای نمایش نام کاربر از {name} و برای نام فروشگاه از {store} استفاده کنید.',
            'setting' => 'welcome_text', 'default' => ''],
        'buy_intro' => ['title' => 'متن صفحه‌ی خرید پنل', 'hint' => 'پیش از انتخاب دسته‌بندی سرویس نمایش داده می‌شود.',
            'setting' => 'txt_buy_intro', 'default' => "<b>🛒 خرید پنل</b>\n━━━━━━━━━━━━━━━━━━━━\n\nدسته‌بندی موردنظرتان را انتخاب کنید:"],
        'maintenance' => ['title' => 'متن حالت تعمیرات', 'hint' => 'وقتی ربات موقتاً غیرفعال باشد، این پیام به کاربران نمایش داده می‌شود.', 'setting' => 'txt_maintenance', 'default' => "<b>🛠 ربات موقتاً در دسترس نیست</b>\n━━━━━━━━━━━━━━━━━━━━\n\nدر حال انجام تعمیرات هستیم. لطفاً کمی بعد دوباره سر بزنید."],
        'rules' => ['title' => 'متن قوانین ربات', 'hint' => 'در نخستین ورود نمایش داده می‌شود و ادامه‌ی استفاده از ربات نیازمند پذیرش آن است.',
            'setting' => 'txt_rules', 'default' => "<b>📜 قوانین استفاده از ربات</b>\n━━━━━━━━━━━━━━━━━━━━\n\n۱. استفاده از خدمات فقط برای مصارف قانونی مجاز است.\n۲. خرید و پرداخت را فقط از مسیرهای رسمی همین ربات انجام دهید.\n۳. حفظ اطلاعات ورود و رمز عبور بر عهده‌ی خود کاربر است.\n\nبرای ادامه، قوانین را بپذیرید."],
        'rules_done' => ['title' => 'متن پس از پذیرش قوانین', 'hint' => 'پس از پذیرش قوانین نمایش داده می‌شود و کاربر را به منوی اصلی می‌برد.',
            'setting' => 'txt_rules_done', 'default' => "<b>✅ قوانین تأیید شد</b>\n━━━━━━━━━━━━━━━━━━━━\n\nحالا می‌توانید از خدمات ربات استفاده کنید. برای رفتن به منوی اصلی، دکمه‌ی زیر را بزنید."],
        'not_member' => ['title' => 'هشدار عدم عضویت', 'hint' => 'وقتی کاربر هنوز عضو کانال‌ها نشده باشد و دکمه‌ی بررسی عضویت را بزند، این هشدار را می‌بیند.',
            'setting' => 'txt_not_member', 'default' => "❌ <b>عضویت شما هنوز کامل نشده است.</b>\nلطفاً در کانال‌های بالا عضو شوید و بعد دوباره دکمه‌ی بررسی عضویت را بزنید."],
        'force_intro' => ['title' => 'متن عضویت در کانال‌ها', 'hint' => 'پیش از استفاده از ربات، عضویت در کانال‌های زیر لازم است.',
            'setting' => 'txt_force_intro', 'default' => "<b>📢 عضویت در کانال‌ها</b>\n━━━━━━━━━━━━━━━━━━━━\n\nبرای استفاده از ربات، لطفاً ابتدا در کانال‌های زیر عضو شوید.\nبعد از عضویت، دکمه‌ی «بررسی عضویت» را بزنید."],
        'support_intro' => ['title' => 'متن مرکز پشتیبانی', 'hint' => 'در ابتدای بخش پشتیبانی نمایش داده می‌شود.',
            'setting' => 'txt_support_intro', 'default' => "<b>مرکز پشتیبانی</b>\n━━━━━━━━━━━━━━━━━━━━\n\nپاسخ پرسش‌های رایج را در «پرسش‌های متداول» ببینید.\nاگر پاسخ را پیدا نکردید، یک تیکت ثبت کنید تا موضوع شما بررسی شود."],
    ];
}

/** متن فعلی ربات: متن ذخیره‌شده توسط مدیر یا متن پیش‌فرض. */
function bot_text(string $key): string
{
    $parts = bot_text_parts();
    if (!isset($parts[$key])) {
        return '';
    }
    $custom = trim((string) setting_get($parts[$key]['setting'], ''));
    return $custom !== '' ? $custom : $parts[$key]['default'];
}

/** فقط برچسب‌های مجاز تلگرام پذیرفته می‌شوند و همه‌ی برچسب‌ها باید بسته شده باشند. */
function bot_text_is_valid(string $text): bool
{
    foreach (['b', 'i', 'u', 'code', 'blockquote'] as $tag) {
        if (substr_count($text, '<' . $tag . '>') !== substr_count($text, '</' . $tag . '>')) {
            return false;
        }
    }
    return preg_match('/<(?!\/?(b|i|u|code|blockquote)>)/', $text) !== 1;
}

/* ------------------------------------------------------------ کارت‌های گزارش */

/** قالب یکدست کارت گزارش: عنوان، خط جداکننده و ردیف‌های اطلاعات. */
function report_card(string $icon, string $title, array $lines): string
{
    return '<b>' . $icon . ' ' . h($title) . '</b>' . "\n" . RULE . "\n" .
        implode("\n", $lines) . "\n\n" .
        '<i>' . h(now()) . '</i>';
}

/** لینک شناسه‌ی عددی کاربر؛ در تلگرام قابل لمس است و پروفایل او را باز می‌کند. */
function user_id_link(int $uid): string
{
    return '<a href="tg://user?id=' . $uid . '">' . $uid . '</a>';
}

/** مشخصات کاربر برای تیکت‌ها و گزارش‌ها: نام، نام کاربری و شناسه‌ی عددی. */
function ticket_user_block(int $uid): string
{
    $u = get_user($uid);
    $name = ($u !== null && (string) $u['first_name'] !== '') ? h((string) $u['first_name']) : 'ثبت نشده';
    $username = ($u !== null && (string) $u['username'] !== '')
        ? '<a href="https://t.me/' . h((string) $u['username']) . '">@' . h((string) $u['username']) . '</a>'
        : 'ثبت نشده';
    return '👤 نام: <b>' . $name . '</b>' . "\n" .
        '🔗 نام کاربری: ' . $username . "\n" .
        '🆔 شناسه: ' . user_id_link($uid);
}

/** مشخصات کاربر در کارت‌های گزارش. */
function report_user_line(int $uid): string
{
    $u = get_user($uid);
    $name = ($u !== null && (string) $u['first_name'] !== '') ? h((string) $u['first_name']) : '';
    $username = ($u !== null && (string) $u['username'] !== '')
        ? '<a href="https://t.me/' . h((string) $u['username']) . '">@' . h((string) $u['username']) . '</a>'
        : 'ثبت نشده';
    return ($name !== '' ? 'نام: <b>' . $name . '</b>' . "\n" : '') .
        'نام کاربری: ' . $username . "\n" .
        'شناسه‌ی عددی: ' . user_id_link($uid);
}

/** دکمه‌ی زیر کارت برای باز کردن پروفایل کاربر در ربات. */
function report_markup(?int $uid): ?string
{
    $bot = bot_username();
    if ($uid === null || $uid <= 0 || $bot === '') {
        return null;
    }
    return kb([[btn_url('👤 مدیریت کاربر', 'https://t.me/' . $bot . '?start=u_' . $uid, 'primary')]]);
}

function admin_role_label(string $role): string
{
    return ['full' => 'کامل', 'finance' => 'مالی', 'support' => 'پشتیبانی', 'none' => 'بدون دسترسی'][$role] ?? $role;
}

/** ثبت گزارش سفارش در بخش خریدها. */
function send_purchase_report(string $orderId, string $status, string $icon): void
{
    $o = one('SELECT o.*, p.name AS pname FROM orders o LEFT JOIN products p ON p.id = o.product_id WHERE o.id = ?', [$orderId]);
    if ($o === null) {
        return;
    }
    $uid = (int) $o['user_id'];
    send_report('purchases', report_card($icon, $status, [
        report_user_line($uid),
        'شماره سفارش: <code>' . h($orderId) . '</code>',
        'نام پلن: <b>' . h((string) ($o['pname'] ?? '—')) . '</b>',
        'مبلغ: <b>' . money((int) $o['amount']) . '</b> تومان',
    ]), null, report_markup($uid));
}

/**
 * ثبت خطا در بخش گزارش خطا برای پیگیری مدیر؛ متن خطا به کاربر نمایش داده نمی‌شود.
 */
function report_error(string $where, string $message, int $uid = 0, string $action = ''): void
{
    // خطاهای خیلی کوتاه یا خالی فقط در لاگ ثبت می‌شوند و کارت گزارش نمی‌سازند.
    if (mb_strlen(trim(strip_tags($message))) < 6) {
        error_log('[SimorghBot] report skipped: ' . $message);
        return;
    }
    try {
        $lines = ['بخش: <b>' . h($where) . '</b>', 'پیام خطا: <code>' . h(mb_substr($message, 0, 800)) . '</code>'];
        if ($uid > 0) {
            $lines[] = report_user_line($uid);
        }
        if ($action !== '') {
            $lines[] = 'عملیات: <code>' . h(mb_substr($action, 0, 120)) . '</code>';
        }
        send_report('errors', report_card('⚠️', 'خطای سیستمی', $lines), null, report_markup($uid > 0 ? $uid : null));
    } catch (Throwable $e) {
        error_log('[SimorghBot] report_error: ' . $e->getMessage());
    }
}

/** کارت کاربر تازه؛ فقط در نخستین ورود کاربر به ربات ارسال می‌شود. */
function new_user_card(int $uid): void
{
    send_report('users', report_card('👤', 'کاربر تازه وارد ربات شد', [
        report_user_line($uid),
        'زمان ورود: <b>' . h(now()) . '</b>',
    ]), null, report_markup($uid));
}

/* ------------------------------------------------------------ پشتیبان‌گیری */

function backup_interval(): int
{
    return max(0, (int) setting_get('backup_hours', '0'));
}

/** نام پایگاه‌داده برای نام فایل پشتیبان، فقط با حروف، عدد و خط تیره. */
function backup_db_label(): string
{
    $name = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string) cfg('db_name', 'database'));
    return ($name === null || $name === '') ? 'database' : $name;
}

/**
 * ساخت نسخه‌ی پشتیبان فشرده از همه‌ی جدول‌ها و ردیف‌های پایگاه‌داده.
 */
function backup_create(): array
{
    $dir = SB_ROOT . '/storage/backups';
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $file = $dir . '/' . backup_db_label() . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.sql.gz';
    $gz = gzopen($file, 'wb9');
    if ($gz === false) {
        throw new RuntimeException('فایل پشتیبان ساخته نشد.');
    }
    $pdo = db();
    $tables = 0;
    $rows = 0;
    $write = static function (string $chunk) use ($gz): void {
        if (gzwrite($gz, $chunk) === false) {
            throw new RuntimeException('نوشتن نسخه‌ی پشتیبان کامل نشد.');
        }
    };
    // همه‌ی جدول‌ها از یک لحظه‌ی ثابت خوانده می‌شوند تا نسخه‌ی پشتیبان یکدست باشد.
    $snapshot = false;
    try {
        if (!$pdo->inTransaction()) {
            $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            $snapshot = true;
        }
        $write("-- SimorghBot backup " . now() . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $tables++;
            $create = $pdo->query('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_NUM)[1];
            $write("\nDROP TABLE IF EXISTS `" . $table . "`;\n" . $create . ";\n");
            $stmt = $pdo->query('SELECT * FROM `' . $table . '`');
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                $rows++;
                $values = array_map(static fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($row));
                $write('INSERT INTO `' . $table . '` (`' . implode('`,`', array_keys($row)) . '`) VALUES (' . implode(',', $values) . ");\n");
            }
            $stmt->closeCursor();
        }
        $write("SET FOREIGN_KEY_CHECKS=1;\n");
        if ($snapshot) {
            $pdo->exec('COMMIT');
            $snapshot = false;
        }
    } catch (Throwable $e) {
        if ($snapshot) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable $ignored) {
            }
        }
        gzclose($gz);
        @unlink($file);
        throw $e;
    }
    if (!gzclose($gz)) {
        @unlink($file);
        throw new RuntimeException('بستن فایل پشتیبان انجام نشد.');
    }
    return ['file' => $file, 'tables' => $tables, 'rows' => $rows];
}

/** ارسال نسخه‌ی پشتیبان به بخش پشتیبان‌گیری در گروه گزارش‌ها. */
function backup_send(string $file, string $caption): bool
{
    $chat = report_chat();
    if ($chat === '') {
        return false;
    }
    $params = ['chat_id' => $chat, 'document' => new CURLFile($file, 'application/gzip', basename($file)),
        'caption' => $caption, 'parse_mode' => 'HTML'];
    $tid = ensure_topic('backup');
    if ($tid !== null) {
        $params['message_thread_id'] = $tid;
    }
    $r = tg_raw((string) cfg('bot_token'), 'sendDocument', $params);
    return !empty($r['ok']);
}

/** ساخت و ارسال نسخه‌ی پشتیبان و نگه داشتن ۱۰ نسخه‌ی آخر. */
function backup_run(): bool
{
    if (!db_lock_acquire('simorgh_backup', 0)) {
        return false; // پشتیبان‌گیری دیگری در حال انجام است.
    }
    try {
        return backup_run_locked();
    } finally {
        db_lock_release('simorgh_backup');
    }
}

function backup_run_locked(): bool
{
    $dump = backup_create();
    $file = $dump['file'];
    $size = (int) filesize($file);
    $sizeText = $size >= 1048576
        ? number_format($size / 1048576, 2, '.', '') . ' مگابایت'
        : number_format($size / 1024, 1, '.', '') . ' کیلوبایت';
    $caption = '<b>📦 پشتیبان پایگاه‌داده: ' . h(backup_db_label()) . '</b>' . "\n" . RULE . "\n" .
        'تاریخ خرید: ' . h(now()) . "\n" .
        'جدول‌ها: ' . $dump['tables'] . "\n" .
        'ردیف‌ها: ' . $dump['rows'] . "\n" .
        'حجم فایل: ' . $sizeText;
    $ok = $size > 49 * 1048576 ? false : backup_send($file, $caption);
    if ($ok) {
        // اگر ارسال ناموفق باشد، زمان پشتیبان‌گیری موفق ثبت نمی‌شود تا نوبت بعدی به تعویق نیفتد.
        setting_set('backup_last', now());
    }
    $files = glob(SB_ROOT . '/storage/backups/*.sql.gz') ?: [];
    usort($files, static fn(string $a, string $b): int => filemtime($a) <=> filemtime($b));
    foreach (array_slice($files, 0, max(0, count($files) - 10)) as $old) {
        @unlink($old);
    }
    if (!$ok) {
        report_error('backup', $size > 49 * 1048576 ? 'حجم فایل پشتیبان از سقف ارسال تلگرام بیشتر است.' : 'ارسال فایل پشتیبان ناموفق بود.');
    }
    return $ok;
}

/** پشتیبان‌گیری خودکار بر اساس فاصله‌ی زمانی تنظیم‌شده توسط مدیر. */
function backup_maybe_run(): void
{
    $hours = backup_interval();
    if ($hours <= 0) {
        return;
    }
    $last = (string) setting_get('backup_last', '');
    if ($last !== '' && strtotime($last) > time() - $hours * 3600) {
        return;
    }
    backup_run();
}

/* ------------------------------------------------------------ حذف تاپیک‌های قدیمی گزارش */

/** تاپیک‌های نسخه‌های قبلی؛ فقط برای حذف نگه داشته شده‌اند و دوباره ساخته نمی‌شوند. */
const REPORT_TOPICS_LEGACY = ['orders', 'payments', 'wallet', 'tests', 'support', 'users'];

/** حذف تاپیک‌های قدیمی گروه؛ تاپیک‌های فعلی حذف نمی‌شوند. */
function delete_legacy_report_topics(): array
{
    $chat = report_chat();
    $result = ['deleted' => 0, 'failed' => 0];
    if ($chat === '') {
        return $result;
    }
    $current = [];
    foreach (array_keys(REPORT_TOPICS) as $cat) {
        $id = (string) setting_get('report_topic2_' . $cat, '');
        if ($id !== '') {
            $current[$id] = true;
        }
    }
    foreach (REPORT_TOPICS_LEGACY as $cat) {
        $id = (string) setting_get('report_topic_' . $cat, '');
        if ($id === '' || isset($current[$id])) {
            setting_set('report_topic_' . $cat, '');
            continue;
        }
        $r = tg('deleteForumTopic', ['chat_id' => $chat, 'message_thread_id' => (int) $id]);
        if (!empty($r['ok'])) {
            $result['deleted']++;
        } else {
            $result['failed']++;
        }
        setting_set('report_topic_' . $cat, '');
    }
    return $result;
}

/* ------------------------------------------------------------ ورود امن به مینی‌اپ */

/** شماره‌ی دوره‌ی نشست‌های کاربر؛ با ابطال نشست‌ها افزایش پیدا می‌کند. */
function auth_session_epoch(int $uid): int
{
    return max(0, (int) setting_get('sess_epoch:' . $uid, '0'));
}

/** ابطال همه‌ی نشست‌های مینی‌اپ کاربر؛ توکن‌های قبلی دیگر پذیرفته نمی‌شوند. */
function auth_revoke_sessions(int $uid): void
{
    q("INSERT INTO settings (k, v) VALUES (?, '1')
       ON DUPLICATE KEY UPDATE v = CAST(v AS UNSIGNED) + 1", ['sess_epoch:' . $uid]);
}

/** امضای توکن با کلید محرمانه‌ی ربات؛ توکن بدون امضای معتبر پذیرفته نمی‌شود. */
function auth_sign(string $purpose, int $uid, int $exp): string
{
    $body = $purpose . '.' . $uid . '.' . $exp;
    if ($purpose === 'session') {
        $body .= '.' . auth_session_epoch($uid);
    }
    return rtrim(strtr(base64_encode($body), '+/', '-_'), '=') . '.' . hash_hmac('sha256', $body, (string) cfg('bot_token'));
}

/** بررسی امضا، نوع و تاریخ انقضای توکن؛ شناسه‌ی کاربر یا null برمی‌گردد. */
function auth_verify(string $purpose, string $token): ?int
{
    $parts = explode('.', $token);
    if (count($parts) !== 2) {
        return null;
    }
    $body = base64_decode(strtr($parts[0], '-_', '+/'), true);
    if ($body === false) {
        return null;
    }
    if (!hash_equals(hash_hmac('sha256', $body, (string) cfg('bot_token')), $parts[1])) {
        return null;
    }
    $fields = explode('.', $body);
    if ($fields[0] !== $purpose || (int) ($fields[2] ?? 0) < time() || (int) ($fields[1] ?? 0) <= 0) {
        return null;
    }
    if ($purpose === 'session') {
        // توکن‌های قدیمی بدون شماره‌ی دوره فقط تا نخستین ابطال نشست معتبرند.
        $tokenEpoch = count($fields) === 4 ? (int) $fields[3] : 0;
        if (count($fields) > 4 || $tokenEpoch !== auth_session_epoch((int) $fields[1])) {
            return null;
        }
    } elseif (count($fields) !== 3) {
        return null;
    }
    return (int) $fields[1];
}

/**
 * بررسی و مصرف توکن ورود در یک مرحله؛ استفاده‌ی دوم از همان لینک پذیرفته نمی‌شود.
 */
function auth_consume_login(string $token): ?int
{
    $uid = auth_verify('login', $token);
    if ($uid === null) {
        return null;
    }
    $key = 'login_used:' . hash('sha256', $token);
    $st = q('INSERT IGNORE INTO settings (k, v) VALUES (?, ?)', [$key, (string) time()]);
    if ($st->rowCount() !== 1) {
        return null;
    }
    q("DELETE FROM settings WHERE k LIKE 'login\\\\_used:%' AND CAST(v AS UNSIGNED) < ?",
        [time() - 8 * 86400]);
    return $uid;
}

/**
 * دکمه‌ی مدیریت کاربر در کارت‌های مدیر؛ پروفایل در پیام تازه باز می‌شود تا کارت اصلی، مثل رسید یا سفارش، حذف نشود.
 */
function admin_user_button(int $uid): array
{
    $bot = bot_username();
    return $bot !== ''
        ? btn_url('👤 مدیریت کاربر', 'https://t.me/' . $bot . '?start=u_' . $uid, 'primary')
        : btn('👤 مدیریت کاربر', 'user_' . $uid, '');
}

/** نتیجه روی همان پیام کارت نمایش داده می‌شود و کارت حذف یا جابه‌جا نمی‌شود. */
function card_set_status(int $chat, int $msgId, string $status, int $uid): void
{
    if ($msgId <= 0) {
        return;
    }
    tg_raw((string) cfg('bot_token'), 'editMessageReplyMarkup', [
        'chat_id' => $chat,
        'message_id' => $msgId,
        'reply_markup' => kb([[btn($status, 'noop', '')], [admin_user_button($uid)]]),
    ]);
}

/** دکمه‌ی عملیات کاربر؛ در پیام تازه باز می‌شود تا کارت اصلی حذف نشود. */
function admin_action_button(string $label, string $code, int $uid): array
{
    $bot = bot_username();
    return $bot !== ''
        ? btn_url($label, 'https://t.me/' . $bot . '?start=' . $code . '_' . $uid, 'primary')
        : btn($label, $code === 'bp' ? 'user_balplus_' . $uid : 'user_block_' . $uid, '');
}

/* ------------------------------------------------------------ ادامه‌ی خودکار ارسال همگانی */

/** کلید امنیتی اجرای کارهای زمان‌بندی‌شده؛ در نخستین نیاز ساخته می‌شود. */
function cron_key(): string
{
    $key = (string) setting_get('cron_key', '');
    if ($key !== '') {
        return $key;
    }
    // ساخت کلید به‌صورت اتمیک انجام می‌شود تا در درخواست‌های هم‌زمان فقط یک کلید ساخته شود.
    $candidate = bin2hex(random_bytes(16));
    q('INSERT IGNORE INTO settings (k, v) VALUES (?, ?)', ['cron_key', $candidate]);
    q("UPDATE settings SET v = ? WHERE k = 'cron_key' AND (v = '' OR v IS NULL)", [$candidate]);
    return (string) setting_get('cron_key', $candidate);
}

/** اگر ارسال همگانی هنوز تمام نشده باشد، ادامه‌ی آن را بی‌درنگ و بدون انتظار برای پاسخ آغاز می‌کند. */
function broadcast_chain(): void
{
    $base = rtrim((string) cfg('webapp_url', ''), '/');
    if ($base === '' || !function_exists('curl_init')) {
        return;
    }
    $ch = curl_init($base . '/cron.php?key=' . cron_key());
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT_MS => 1500,
        CURLOPT_CONNECTTIMEOUT_MS => 1500,
        CURLOPT_NOSIGNAL => 1,
    ]);
    @curl_exec($ch);
    curl_close($ch);
}

/** آیا هنوز ارسال همگانی ناتمامی در صف هست؟ */
function broadcast_pending(): bool
{
    return one("SELECT id FROM broadcast_jobs WHERE status = 'running' LIMIT 1") !== null;
}

/** پیام پرداخت کارت‌به‌کارت و راهنمای ارسال رسید برای درخواست شارژ. */
function charge_instructions(int $uid, int $amount, string $cid): void
{
    $p = payment_info();
    $cardText = payment_card_ready()
        ? 'شماره کارت برای واریز:' . "\n" . '<code>' . h((string) $p['card']) . '</code>' . "\n" .
          'صاحب کارت: <b>' . h((string) $p['owner']) . '</b>' . "\n\n" .
          'پس از واریز، تصویر رسید را همین‌جا ارسال کنید تا بررسی شود.'
        : 'پرداخت را از درگاه آنلاین انجام دهید؛ کارت‌به‌کارت فعلاً فعال نیست.';
    send_text($uid, '<b>💳 افزایش موجودی</b>' . "\n" . RULE . "\n" .
        'مبلغ: <b>' . money($amount) . ' تومان</b>' . "\n" .
        'شماره درخواست شارژ: <code>' . h($cid) . '</code>' . "\n\n" . $cardText,
        kb([[btn('لغو درخواست', 'wallet_cancel_' . $cid, 'danger')]]));
    state_set($uid, 'wallet_receipt', $cid);
}

/* ------------------------------------------------------------ پاک‌سازی درخواست‌های رهاشده */

/**
 * پاک‌سازی دوره‌ای با Cron؛ اجرای چندباره‌ی آن بی‌خطر است.
 * سفارش کارت‌به‌کارت بدون رسید پس از ۴۸ ساعت لغو می‌شود و کد تخفیف و پنل رزروشده‌اش آزاد می‌شوند.
 * درخواست شارژ بدون رسید و پرداخت درگاهِ در انتظار نیز پس از ۴۸ ساعت منقضی می‌شوند.
 * پنل رزروشده‌ی سفارش‌های لغو یا ردشده به موجودی فروش برمی‌گردد.
 */
function expire_stale_pending(): void
{
    $cut = date('Y-m-d H:i:s', time() - 48 * 3600);
    foreach (rows("SELECT id, user_id FROM orders
                    WHERE status = 'waiting_receipt' AND created_at IS NOT NULL AND created_at <= ?
                    ORDER BY created_at LIMIT 50", [$cut]) as $order) {
        if (cancel_pending_order((string) $order['id'], (int) $order['user_id'])) {
            send_text((int) $order['user_id'], '<b>سفارش شما لغو شد</b>' . "\n"
                . 'دلیل: رسید پرداخت در مهلت مقرر ارسال نشد.' . "\n"
                . 'شماره سفارش: <code>' . h((string) $order['id']) . '</code>' . "\n"
                . 'اگر هنوز قصد خرید دارید، می‌توانید سفارش تازه‌ای ثبت کنید.');
        }
    }
    q("UPDATE gateway_payments SET status = 'cancelled'
       WHERE status = 'pending' AND created_at IS NOT NULL AND created_at <= ?", [$cut]);
    q("UPDATE wallet_charges SET status = 'cancelled'
       WHERE status = 'waiting' AND created_at IS NOT NULL AND created_at <= ?", [$cut]);
    q("UPDATE panel_stock ps JOIN orders o ON o.id = ps.order_id
       SET ps.status = 'available', ps.user_id = NULL, ps.order_id = NULL, ps.sold_at = NULL
       WHERE ps.status = 'sold' AND o.status IN ('cancelled', 'rejected')");
}

/* ------------------------------------------------------------ تأیید خودکار رسید شارژ */

function fin_auto_text(): string
{
    $min = (int) setting_get('auto_confirm_min', '0');
    $state = $min > 0
        ? 'روشن است؛ رسید شارژ تا سقف <b>' . money(auto_confirm_max()) . ' تومان</b> و فقط برای کاربری که پیش از این شارژ تأییدشده داشته باشد، اگر <b>' . fa((string) $min) . ' دقیقه</b> بدون بررسی بماند، به‌صورت خودکار تأیید می‌شود.'
        : 'خاموش است؛ همه‌ی رسیدها باید دستی بررسی و تأیید شوند.';
    $url = rtrim((string) cfg('webapp_url', ''), '/') . '/cron.php?key=' . cron_key();
    $setup = $min > 0
        ? "\n\n<b>تنظیم Cron:</b> در cPanel وارد بخش Cron Jobs شوید، یک کار با زمان‌بندی «هر دقیقه» بسازید و دستور زیر را در آن قرار دهید:\n" .
          '<code>curl -s "' . h($url) . '" &gt; /dev/null</code>' . "\n" .
          'این آدرس حاوی کلید امنیتی است؛ آن را در اختیار دیگران نگذارید.'
        : '';
    return '<b>⏱ تأیید خودکار رسید شارژ</b>' . "\n" . RULE . "\n" . $state . "\n\n" .
        'مدت انتظار را انتخاب کنید یا عدد دلخواه وارد کنید. سقف مبلغ تأیید خودکار هم از همین صفحه تنظیم می‌شود.' . $setup;
}

function fin_auto_markup(): string
{
    return kb([
        [btn('⛔ خاموش', 'fin_auto_set_0', ''), btn('۵ دقیقه', 'fin_auto_set_5', '')],
        [btn('۱۰ دقیقه', 'fin_auto_set_10', ''), btn('۲۰ دقیقه', 'fin_auto_set_20', '')],
        [btn('۳۰ دقیقه', 'fin_auto_set_30', ''), btn('۶۰ دقیقه', 'fin_auto_set_60', '')],
        [btn('✏️ عدد دلخواه', 'fin_auto_custom', ''), btn('💰 سقف مبلغ', 'fin_auto_max', '')],
        admin_back('admin_finance'),
    ]);
}

/** سقف مبلغ تأیید خودکار به تومان؛ مقدار پیش‌فرض ۱٬۰۰۰٬۰۰۰ تومان است. */
function auto_confirm_max(): int
{
    $raw = setting_get('auto_confirm_max', '');
    return $raw === '' ? 1000000 : max(0, (int) $raw);
}

/**
 * رسیدهایی را که از زمان ارسالشان مدت تعیین‌شده گذشته است تأیید می‌کند.
 * این بررسی با Cron انجام می‌شود و به پیام تازه‌ی کاربر وابسته نیست.
 */
function auto_confirm_pass(bool $force = false): int
{
    $min = (int) setting_get('auto_confirm_min', '0');
    if ($min <= 0 || (!$force && (int) setting_get('autoconf_last', '0') > time() - 60)) {
        return 0;
    }
    if (!db_lock_acquire('auto_confirm', 0)) {
        return 0; // اجرای هم‌زمان دیگری در جریان است؛ سقف روزانه دوبار شمرده نمی‌شود.
    }
    try {
        setting_set('autoconf_last', (string) time());
        $done = 0;
        $cap = auto_confirm_max();
        // مجموع تأیید خودکار امروز هم از همان سقف تنظیم‌شده بیشتر نمی‌شود.
        $dayKey = 'auto_confirm_day_' . date('Y-m-d');
        $usedToday = max(0, (int) setting_get($dayKey, '0'));
        $cut = date('Y-m-d H:i:s', time() - $min * 60);
        // فقط مبلغ‌های زیر سقف و کاربرانی که دست‌کم یک شارژ تأییدشده داشته‌اند مشمول تأیید خودکارند.
        foreach (rows("SELECT c.id, c.amount FROM wallet_charges c
                        WHERE c.status = 'waiting_admin' AND c.receipt_at IS NOT NULL AND c.receipt_at <= ?
                        AND c.amount <= ?
                        AND EXISTS (SELECT 1 FROM wallet_charges p
                                    WHERE p.user_id = c.user_id AND p.status = 'approved' AND p.id <> c.id)
                        ORDER BY c.receipt_at LIMIT 50", [$cut, $cap]) as $r) {
            $amount = (int) $r['amount'];
            if ($usedToday + $amount > $cap) {
                continue; // این رسید برای بررسی دستی مدیر می‌ماند.
            }
            if (approve_charge((string) $r['id'])) {
                $usedToday += $amount;
                setting_set($dayKey, (string) $usedToday);
                $done++;
            }
        }
        return $done;
    } catch (Throwable $e) {
        error_log('[SimorghBot auto_confirm] ' . $e->getMessage());
        return 0;
    } finally {
        db_lock_release('auto_confirm');
    }
}

/**
 * پس از تأیید یا رد درخواست شارژ، وضعیت «در انتظار رسید» کاربر پاک می‌شود
 * تا درخواست بررسی‌شده دوباره لغو نشود.
 */
function charge_settle_customer(string $cid): void
{
    $c = one('SELECT user_id FROM wallet_charges WHERE id = ?', [$cid]);
    if ($c !== null && state_get((int) $c['user_id'], 'wallet_receipt') === $cid) {
        state_set((int) $c['user_id'], 'wallet_receipt', '');
    }
}

/** آیا تأیید خودکار روشن است و رسیدی در انتظار آن مانده است؟ */
function auto_confirm_waiting(): bool
{
    if ((int) setting_get('auto_confirm_min', '0') <= 0) {
        return false;
    }
    return one("SELECT id FROM wallet_charges WHERE status = 'waiting_admin' AND receipt_at IS NOT NULL LIMIT 1") !== null;
}

/** بررسی تأیید خودکار را در پس‌زمینه آغاز می‌کند و منتظر پاسخ آن نمی‌ماند. */
function auto_confirm_kick(): void
{
    $base = rtrim((string) cfg('webapp_url', ''), '/');
    if ($base === '' || !function_exists('curl_init')) {
        return;
    }
    $ch = curl_init($base . '/cron.php?key=' . cron_key() . '&auto=1');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT_MS => 1500,
        CURLOPT_CONNECTTIMEOUT_MS => 1500,
        CURLOPT_NOSIGNAL => 1,
    ]);
    @curl_exec($ch);
    curl_close($ch);
}

/* ------------------------------------------------------------ وضعیت سیستم و عیب‌یابی */

/** نمایش زمان سپری‌شده به فارسی؛ برای مقدار خالی «هرگز» نشان داده می‌شود. */
function ago_text(string $datetime): string
{
    if ($datetime === '') {
        return 'هرگز';
    }
    $t = strtotime($datetime);
    if ($t === false) {
        return h($datetime);
    }
    $diff = max(0, time() - $t);
    if ($diff < 60) {
        return 'کمتر از یک دقیقه پیش';
    }
    if ($diff < 3600) {
        return fa((string) intdiv($diff, 60)) . ' دقیقه پیش';
    }
    if ($diff < 86400) {
        return fa((string) intdiv($diff, 3600)) . ' ساعت پیش';
    }
    return fa((string) intdiv($diff, 86400)) . ' روز پیش';
}

/** گزارش وضعیت سرور، Cron و تأیید خودکار برای عیب‌یابی هاست. */
function system_status_text(): string
{
    $min = (int) setting_get('auto_confirm_min', '0');
    $cronAt = (string) setting_get('cron_last', '');
    $cronTs = $cronAt !== '' ? strtotime($cronAt) : false;
    $cronFresh = $cronTs !== false && time() - $cronTs <= 180;
    $stat = one("SELECT COUNT(*) AS n, MIN(receipt_at) AS oldest FROM wallet_charges WHERE status = 'waiting_admin' AND receipt_at IS NOT NULL");
    $pending = (int) ($stat['n'] ?? 0);
    $oldest = (string) ($stat['oldest'] ?? '');
    $oldestTs = $oldest !== '' ? strtotime($oldest) : false;

    $lines = ['<b>🩺 وضعیت سیستم</b>', RULE];
    $lines[] = 'PHP: <code>' . h(PHP_VERSION) . '</code>';
    $lines[] = 'افزونه‌ی cURL: ' . (function_exists('curl_init') ? '✅ فعال' : '❌ غیرفعال');
    $lines[] = 'آدرس سایت: <code>' . h((string) cfg('webapp_url', 'ثبت نشده')) . '</code>';
    $lines[] = 'اجرای Cron: ' . ($cronFresh ? '✅ فعال' : '❌ اجرا نمی‌شود') . ' — آخرین اجرا: ' . ago_text($cronAt);
    $lines[] = 'آخرین بررسی رسیدها: ' . ago_text((string) setting_get('auto_run_last', ''));
    $lines[] = 'تأیید خودکار: ' . ($min > 0 ? 'روشن (' . fa((string) $min) . ' دقیقه)' : 'خاموش');
    $lines[] = 'رسیدهای در انتظار بررسی: <b>' . fa((string) $pending) . '</b>'
        . ($oldest !== '' ? ' — قدیمی‌ترین: ' . ago_text($oldest) : '');

    $overdue = $min > 0 && $oldestTs !== false && time() - $oldestTs > ($min + 2) * 60;
    if ($overdue) {
        $lines[] = '';
        $lines[] = '⚠️ رسیدی از موعد تأیید خودکار گذشته اما هنوز تأیید نشده است؛ به نظر می‌رسد Cron یا اجرای پس‌زمینه روی هاست درست کار نمی‌کند. '
            . 'با دکمه‌ی «بررسی همین حالا» می‌توانید رسیدهای موعدرسیده را همین حالا بررسی کنید.';
    } elseif ($min > 0 && !$cronFresh) {
        $lines[] = '';
        $lines[] = 'ℹ️ برای تأیید سر وقت رسیدها، Cron را در cPanel روی اجرای هر دقیقه تنظیم کنید؛ دستور آن در بخش «امور مالی ← تأیید خودکار رسید» آمده است.';
    }
    return implode("\n", $lines);
}

/** بررسی اینکه سایت می‌تواند به خودش درخواست بفرستد؛ این قابلیت برای اجرای پس‌زمینه‌ی تأیید خودکار لازم است. */
function self_ping(): array
{
    $base = rtrim((string) cfg('webapp_url', ''), '/');
    if ($base === '') {
        return ['ok' => false, 'status' => 0, 'ms' => 0, 'error' => 'آدرس سایت در تنظیمات ربات ثبت نشده است؛ مقدار webapp_url را در config.php بررسی کنید.'];
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'status' => 0, 'ms' => 0, 'error' => 'افزونه‌ی cURL روی هاست فعال نیست؛ آن را از بخش Select PHP Version در cPanel فعال کنید.'];
    }
    $key = cron_key();
    $t0 = microtime(true);
    $ch = curl_init($base . '/cron.php?key=' . $key . '&ping=1');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = str_replace($key, '***', curl_error($ch));
    curl_close($ch);
    $ms = (int) round((microtime(true) - $t0) * 1000);
    if ($body === false) {
        return ['ok' => false, 'status' => 0, 'ms' => $ms,
            'error' => 'سایت نتوانست به خودش درخواست بفرستد' . ($err !== '' ? ': ' . $err : '.')];
    }
    $ok = $status === 200 && trim((string) $body) === 'pong';
    return ['ok' => $ok, 'status' => $status, 'ms' => $ms, 'error' => $ok ? '' : 'پاسخ غیرمنتظره (HTTP ' . $status . ').'];
}

/* ------------------------------------------------------------ قابلیت‌های ربات */

/** وضعیت هر قابلیت؛ به‌صورت پیش‌فرض ربات و قوانین روشن و احراز شماره خاموش است. */
function feature_on(string $key): bool
{
    return setting_get($key, '1') === '1';
}

/**
 * شماره‌ی ایرانی را به قالب 09xxxxxxxxx برمی‌گرداند؛ شماره‌ی نامعتبر یا غیرایرانی null است.
 * ارقام فارسی و عربی و پیش‌شماره‌های +98، 0098 و 98 پذیرفته می‌شوند.
 */
function normalize_iran_phone(string $raw): ?string
{
    $map = ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];
    $s = strtr(trim($raw), $map);
    $s = preg_replace('/[\s\-\(\)]/u', '', $s) ?? '';
    if (str_starts_with($s, '+98')) {
        $s = '0' . substr($s, 3);
    } elseif (str_starts_with($s, '0098')) {
        $s = '0' . substr($s, 4);
    } elseif (preg_match('/^98(9\d{9})$/', $s, $mm) === 1) {
        $s = '0' . $mm[1];
    }
    return preg_match('/^09\d{9}$/', $s) === 1 ? $s : null;
}

/** حالت احراز شماره: off خاموش، iran فقط شماره‌های ایرانی و all همه‌ی شماره‌ها؛ تنظیم قدیمیِ «روشن» به iran تبدیل می‌شود. */
function phone_mode(): string
{
    $mode = setting_get('phone_mode', '');
    if (in_array($mode, ['off', 'iran', 'all'], true)) {
        return $mode;
    }
    return setting_get('phone_required', '0') === '1' ? 'iran' : 'off';
}

function phone_gate_on(): bool
{
    return phone_mode() !== 'off';
}

/**
 * شماره‌ی بین‌المللی معتبر، با ۷ تا ۱۵ رقم، را به قالب استاندارد برمی‌گرداند؛ در غیر این صورت null است.
 */
function normalize_any_phone(string $raw): ?string
{
    $map = ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];
    $s = strtr(trim($raw), $map);
    $s = preg_replace('/[\s\-\(\)]/u', '', $s) ?? '';
    if (str_starts_with($s, '00')) {
        $s = substr($s, 2);
    }
    $s = ltrim($s, '+');
    if (preg_match('/^\d{7,15}$/', $s) !== 1) {
        return null;
    }
    return '+' . $s;
}

/** بررسی می‌کند کاربر شماره‌ی تلفن ثبت‌شده دارد یا نه. */
function user_has_phone(int $uid): bool
{
    $u = get_user($uid);
    return $u !== null && trim((string) ($u['phone'] ?? '')) !== '';
}
