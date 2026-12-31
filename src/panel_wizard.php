<?php
/**
 * راهنمای مرحله‌ای «➕ افزودن پنل».
 *
 * NX: نام پنل، آدرس و توکن مدیر؛ سپس اتصال به‌صورت خودکار بررسی می‌شود.
 * پنل فقط پس از اتصال موفق ذخیره خواهد شد.
 * PasarGuard: آدرس، نام کاربری و رمز عبور؛ سپس اتصال به‌صورت خودکار بررسی می‌شود.
 */
declare(strict_types=1);

const WIZ_NX_NAME = 'نکسورا / NX';
const WIZ_PG_NAME = 'پاسارگارد (PasarGuard)';

function wiz_cancel_row(string $back = 'stock_add'): array
{
    return [btn('✖️ انصراف', $back, '')];
}

function wiz_head(string $panelType, int $step, int $total, string $title): string
{
    return '<b>➕ افزودن پنل ' . h($panelType) . '</b>' . "\n" .
        '━━━━━━━━━━━━━━' . "\n" .
        '📍 مرحله‌ی ' . $step . ' از ' . $total . ' — <b>' . h($title) . '</b>' . "\n\n";
}

/** متن و دکمه‌های هر مرحله‌ی افزودن پنل NX. */
function wiz_nx_prompt(int $step): array
{
    if ($step === 1) {
        return [
            'text' => wiz_head(WIZ_NX_NAME, 1, 3, 'نام پنل') .
                '✍️ نامی برای این پنل انتخاب و ارسال کنید.' . "\n" .
                '⚠️ این نام در فهرست «مدیریت پنل» و هنگام انتخاب پنل برای پلن‌ها نمایش داده می‌شود.' . "\n" .
                'نام باید بین ' . NX_NAME_MIN . ' تا ' . NX_NAME_MAX . ' نویسه باشد. نمونه: <code>نکسورا آلمان ۱</code>',
            'kb' => kb([wiz_cancel_row()]),
        ];
    }
    if ($step === 2) {
        return [
            'text' => wiz_head(WIZ_NX_NAME, 2, 3, 'آدرس پنل') .
                'آدرس پنل را با <b>HTTPS</b> ارسال کنید؛ دقیقاً همان آدرسی که در مرورگر باز می‌شود.' . "\n" .
                'اگر پنل مسیر مخفی دارد، آن را هم به آدرس اضافه کنید.' . "\n\n" .
                '📌 نمونه‌ها:' . "\n" .
                '• <code>https://nx.example.com:8443</code>' . "\n" .
                '• <code>https://nx.example.com:8443/secret-path</code>',
            'kb' => kb([wiz_cancel_row()]),
        ];
    }
    return [
        'text' => wiz_head(WIZ_NX_NAME, 3, 3, 'توکن مدیر پنل') .
            'توکن API حساب <b>مدیر اصلی</b> پنل را ارسال کنید.' . "\n" .
            '🔐 توکن به‌صورت رمزنگاری‌شده ذخیره و پیام حاوی آن بلافاصله از گفت‌وگو حذف می‌شود.' . "\n\n" .
            '📌 برای ساخت توکن، در پنل نکسورا / NX بخش «توکن‌های API» را باز کنید و توکنی با دسترسی مدیریت بسازید.',
        'kb' => kb([wiz_cancel_row()]),
    ];
}

function wiz_pg_prompt(int $step): array
{
    if ($step === 1) {
        return [
            'text' => wiz_head(WIZ_PG_NAME, 1, 4, 'نام پنل') .
                '✍️ نامی برای این پنل انتخاب و ارسال کنید.' . "\n" .
                '⚠️ این نام در فهرست «مدیریت پنل» و هنگام انتخاب پنل برای پلن‌ها نمایش داده می‌شود.' . "\n" .
                'نام باید بین ۲ تا ۸۰ نویسه و یکتا باشد. نمونه: <code>پاسارگارد آلمان ۱</code>',
            'kb' => kb([wiz_cancel_row()]),
        ];
    }
    if ($step === 2) {
        return [
            'text' => wiz_head(WIZ_PG_NAME, 2, 4, 'آدرس پنل') .
                'آدرس کامل پنل را با <b>HTTPS</b> ارسال کنید؛ مسیر داشبورد را به آدرس اضافه نکنید.' . "\n" .
                'اگر پنل مسیر مخفی دارد، آن را هم به آدرس اضافه کنید.' . "\n" .
                'نمونه: <code>https://panel.example.com:8443</code>',
            'kb' => kb([wiz_cancel_row()]),
        ];
    }
    return [
        'text' => wiz_head(WIZ_PG_NAME, 3, 4, 'نام کاربری مدیر اصلی') .
            'نام کاربری مدیر اصلی (Owner) پاسارگارد را ارسال کنید. پیام شما پس از ثبت حذف می‌شود.',
        'kb' => kb([wiz_cancel_row()]),
    ];
}

function wiz_pg_password_prompt(): array
{
    return [
        'text' => wiz_head(WIZ_PG_NAME, 4, 4, 'رمز عبور') .
            'رمز عبور مدیر اصلی را ارسال کنید. این پیام بلافاصله پس از ثبت از گفت‌وگو حذف می‌شود.',
        'kb' => kb([wiz_cancel_row()]),
    ];
}

/** آغاز افزودن پنل از بخش «افزودن پنل». */
function wiz_start(int $uid, string $kind): array
{
    clear_states($uid);
    if ($kind === 'nx') {
        state_set($uid, 'input', 'wiz_nx_name');
        return wiz_nx_prompt(1);
    }
    state_set($uid, 'input', 'wiz_pg_name');
    return wiz_pg_prompt(1);
}

/** وارد کردن دوباره‌ی توکن پس از خطای اتصال؛ نام و آدرس قبلی حفظ می‌شوند. */
function wiz_nx_retry_token(int $uid): array
{
    if (state_get($uid, 'wiz_nx_name') === '' || state_get($uid, 'wiz_nx_url') === '') {
        return wiz_start($uid, 'nx');
    }
    state_set($uid, 'input', 'wiz_nx_token');
    return wiz_nx_prompt(3);
}

function wiz_nx_success_text(string $name, string $url): string
{
    return '✅ <b>پنل «' . h($name) . '» متصل شد</b>' . "\n" .
        '━━━━━━━━━━━━━━' . "\n" .
        '🛰 نوع پنل: <b>' . h(WIZ_NX_NAME) . '</b>' . "\n" .
        '🌐 آدرس: <code>' . h($url) . '</code>' . "\n" .
        '📡 وضعیت: 🟢 فعال و آماده‌ی اتصال به پلن‌ها' . "\n\n" .
        '💡 برای شروع فروش، پلن موردنظر را از بخش فروشگاه به این پنل متصل کنید و تنظیمات نمایندگی آن را کامل کنید.';
}

function wiz_nx_fail_text(string $name, string $error): string
{
    return '❌ <b>اتصال به پنل «' . h($name) . '» انجام نشد</b>' . "\n" .
        '━━━━━━━━━━━━━━' . "\n" .
        '⚠️ دلیل خطا: ' . h($error) . "\n\n" .
        'این پنل ذخیره نشده است. آدرس و توکن را بررسی کنید و دوباره تلاش کنید.';
}

/** دریافت اطلاعات هر مرحله و رفتن به مرحله‌ی بعد. */
function wiz_handle_input(int $uid, int $chat, int $msgId, string $input, string $text): void
{
    switch ($input) {
        case 'wiz_nx_name':
            wiz_nx_take_name($uid, $chat, $text);
            return;
        case 'wiz_nx_url':
            wiz_nx_take_url($uid, $chat, $text);
            return;
        case 'wiz_nx_token':
            wiz_nx_take_token($uid, $chat, $msgId, $text);
            return;
        case 'wiz_pg_name':
            wiz_pg_take_name($uid, $chat, $text);
            return;
        case 'wiz_pg_url':
            wiz_pg_take_url($uid, $chat, $text);
            return;
        case 'wiz_pg_username':
            wiz_pg_take_username($uid, $chat, $msgId, $text);
            return;
        case 'wiz_pg_password':
            wiz_pg_take_password($uid, $chat, $msgId, $text);
            return;
    }
}

function wiz_nx_take_name(int $uid, int $chat, string $text): void
{
    $name = nx_clean_name($text);
    if (!nx_name_valid($name)) {
        state_set($uid, 'input', 'wiz_nx_name');
        send_text($chat, '⚠️ نام پنل باید بین ' . NX_NAME_MIN . ' تا ' . NX_NAME_MAX . ' نویسه باشد.', kb([wiz_cancel_row()]));
        return;
    }
    if (nx_name_taken($name)) {
        state_set($uid, 'input', 'wiz_nx_name');
        send_text($chat, '⚠️ پنلی با نام «' . h($name) . '» قبلاً ثبت شده است. نام دیگری انتخاب کنید.', kb([wiz_cancel_row()]));
        return;
    }
    state_set($uid, 'wiz_nx_name', $name);
    state_set($uid, 'input', 'wiz_nx_url');
    $p = wiz_nx_prompt(2);
    send_text($chat, $p['text'], $p['kb']);
}

function wiz_nx_take_url(int $uid, int $chat, string $text): void
{
    $url = nx_normalize_url($text);
    if ($url === '' || mb_strlen($url) > 200) {
        state_set($uid, 'input', 'wiz_nx_url');
        send_text($chat, '⚠️ آدرس معتبر نیست. آدرس باید با <b>HTTPS</b> شروع شود و پارامتر یا بخش # نداشته باشد.' . "\n" .
            'نمونه: <code>https://nx.example.com:8443</code>', kb([wiz_cancel_row()]));
        return;
    }
    state_set($uid, 'wiz_nx_url', $url);
    state_set($uid, 'input', 'wiz_nx_token');
    $p = wiz_nx_prompt(3);
    send_text($chat, $p['text'], $p['kb']);
}

function wiz_nx_take_token(int $uid, int $chat, int $msgId, string $text): void
{
    // پیام حاوی توکن پیش از هر بررسی حذف می‌شود تا در گفت‌وگو نماند.
    delete_message($chat, $msgId);
    if (mb_strlen($text) < 16 || mb_strlen($text) > 512 || preg_match('/\s/u', $text) === 1) {
        state_set($uid, 'input', 'wiz_nx_token');
        send_text($chat, '⚠️ توکن معتبر نیست. آن را بدون فاصله و دقیقاً همان‌طور که از پنل کپی کرده‌اید ارسال کنید.', kb([wiz_cancel_row()]));
        return;
    }
    state_set($uid, 'input', '');
    wiz_nx_run_test($uid, $chat, $text);
}

/** بررسی اتصال؛ پنل فقط در صورت موفقیت ذخیره می‌شود. */
function wiz_nx_run_test(int $uid, int $chat, string $token): void
{
    $name = state_get($uid, 'wiz_nx_name');
    $url = state_get($uid, 'wiz_nx_url');
    if ($name === '' || $url === '') {
        state_set($uid, 'input', 'wiz_nx_name');
        $p = wiz_nx_prompt(1);
        send_text($chat, '⚠️ اطلاعات مرحله‌های قبلی پیدا نشد؛ لطفاً افزودن پنل را از ابتدا آغاز کنید.' . "\n\n" . $p['text'], $p['kb']);
        return;
    }
    send_text($chat, wiz_head(WIZ_NX_NAME, 3, 3, 'بررسی اتصال') . '⏳ در حال بررسی اتصال به پنل؛ لطفاً چند لحظه صبر کنید…');

    $r = nx_test_connection($url, $token);
    if (!$r['ok']) {
        // توکن ناموفق نگه داشته نمی‌شود؛ نام و آدرس برای تلاش بعدی حفظ می‌شوند.
        state_set($uid, 'input', '');
        send_text($chat, wiz_nx_fail_text($name, $r['error']), kb([
            [btn('🔁 وارد کردن دوباره‌ی توکن', 'nx_wiz_token', 'success')],
            [btn('✏️ شروع دوباره', 'nx_wizard', '')],
            [btn('🏠 منوی اصلی مدیریت', 'admin_home', '')],
        ]));
        return;
    }

    if (nx_name_taken($name)) {
        clear_states($uid);
        send_text($chat, '⚠️ در همین فاصله پنلی با نام «' . h($name) . '» ثبت شده است. این پنل ذخیره نشد؛ با نام دیگری دوباره آغاز کنید.',
            kb([[btn('➕ افزودن پنل', 'nx_wizard', 'success')]]));
        return;
    }
    try {
        $id = nx_add_panel($name, $url, $token);
    } catch (Throwable $e) {
        clear_states($uid);
        send_text($chat, '⚠️ ذخیره‌ی پنل انجام نشد: ' . h($e->getMessage()),
            kb([[btn('➕ افزودن پنل', 'nx_wizard', 'success')]]));
        return;
    }
    clear_states($uid);
    send_text($chat, wiz_nx_success_text($name, $url), kb([
        [btn('🛠 مدیریت این پنل', 'nxp_view_' . $id, 'success')],
        [btn('🛠 مدیریت پنل‌ها', 'admin_panels', '')],
        [btn('🏠 منوی اصلی مدیریت', 'admin_home', '')],
    ]));
}

/* ---------------------------------------------------------- PasarGuard
 * اطلاعات تازه فقط در وضعیت همین مدیر و به‌صورت رمزنگاری‌شده نگه داشته می‌شود
 * و فقط پس از بررسی موفق اتصال، یکجا جایگزین تنظیمات فعلی خواهد شد؛
 * رها کردن مراحل، اتصال فعلی را خراب نمی‌کند و رمز قبلی به هاست تازه ارسال نمی‌شود.
 */

function wiz_pg_take_name(int $uid, int $chat, string $text): void
{
    $name = nx_clean_name($text);
    if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
        state_set($uid, 'input', 'wiz_pg_name');
        send_text($chat, '⚠️ نام پنل باید بین ۲ تا ۸۰ نویسه باشد.', kb([wiz_cancel_row()]));
        return;
    }
    if (pg_name_taken($name)) {
        state_set($uid, 'input', 'wiz_pg_name');
        send_text($chat, '⚠️ پنل پاسارگاردی با نام «' . h($name) . '» قبلاً ثبت شده است. نام دیگری انتخاب کنید.', kb([wiz_cancel_row()]));
        return;
    }
    state_set($uid, 'wiz_pg_name', $name);
    state_set($uid, 'input', 'wiz_pg_url');
    $p = wiz_pg_prompt(2);
    send_text($chat, $p['text'], $p['kb']);
}

function wiz_pg_take_url(int $uid, int $chat, string $text): void
{
    $url = pg_normalize_url($text);
    if ($url === '' || mb_strlen($url) > 200) {
        state_set($uid, 'input', 'wiz_pg_url');
        send_text($chat, '⚠️ آدرس معتبر نیست. آدرس باید با <b>HTTPS</b> شروع شود؛ نمونه: <code>https://panel.example.com:8443</code>',
            kb([wiz_cancel_row()]));
        return;
    }
    state_set($uid, 'wiz_pg_url', $url);
    state_set($uid, 'input', 'wiz_pg_username');
    $p = wiz_pg_prompt(3);
    send_text($chat, $p['text'], $p['kb']);
}

function wiz_pg_take_username(int $uid, int $chat, int $msgId, string $text): void
{
    delete_message($chat, $msgId);
    if (mb_strlen($text) < 2 || mb_strlen($text) > 64 || preg_match('/\s/u', $text) === 1) {
        state_set($uid, 'input', 'wiz_pg_username');
        send_text($chat, '⚠️ نام کاربری معتبر نیست؛ نباید فاصله داشته باشد و باید دقیقاً همان نام کاربری مدیر اصلی پنل باشد.', kb([wiz_cancel_row()]));
        return;
    }
    try {
        state_set($uid, 'wiz_pg_username', pg_secret_encrypt($text));
    } catch (Throwable $e) {
        clear_states($uid);
        send_text($chat, '⚠️ ' . h($e->getMessage()), kb([wiz_cancel_row()]));
        return;
    }
    state_set($uid, 'input', 'wiz_pg_password');
    $p = wiz_pg_password_prompt();
    send_text($chat, $p['text'], $p['kb']);
}

function wiz_pg_take_password(int $uid, int $chat, int $msgId, string $text): void
{
    // پیام حاوی رمز عبور پیش از هر بررسی حذف می‌شود تا در گفت‌وگو نماند.
    delete_message($chat, $msgId);
    if (mb_strlen($text) < 8 || mb_strlen($text) > 256) {
        state_set($uid, 'input', 'wiz_pg_password');
        send_text($chat, '⚠️ رمز عبور باید بین ۸ تا ۲۵۶ نویسه باشد.', kb([wiz_cancel_row()]));
        return;
    }
    try {
        state_set($uid, 'wiz_pg_password', pg_secret_encrypt($text));
    } catch (Throwable $e) {
        clear_states($uid);
        send_text($chat, '⚠️ ' . h($e->getMessage()), kb([wiz_cancel_row()]));
        return;
    }
    state_set($uid, 'input', '');
    wiz_pg_run_test($chat, $uid);
}

function wiz_pg_run_test(int $chat, int $uid = 0): void
{
    $url = $uid > 0 ? state_get($uid, 'wiz_pg_url') : '';
    $username = $uid > 0 ? pg_secret_decrypt(state_get($uid, 'wiz_pg_username')) : '';
    $password = $uid > 0 ? pg_secret_decrypt(state_get($uid, 'wiz_pg_password')) : '';
    if ($url === '' || $username === '' || $password === '') {
        if ($uid > 0) {
            clear_states($uid);
        }
        send_text($chat, '⚠️ اطلاعات مرحله‌های قبلی پیدا نشد؛ لطفاً افزودن پنل را از ابتدا آغاز کنید.', kb([
            [btn('🔁 تلاش دوباره', 'pg_wizard', 'success')],
            [btn('🏠 منوی اصلی مدیریت', 'admin_home', '')],
        ]));
        return;
    }
    $name = state_get($uid, 'wiz_pg_name');
    if ($name === '') {
        $name = 'پاسارگارد';
    }
    send_text($chat, wiz_head(WIZ_PG_NAME, 4, 4, 'بررسی اتصال') . '⏳ در حال بررسی اتصال به پنل؛ لطفاً چند لحظه صبر کنید…');
    $r = pg_test_with($url, $username, $password);
    if ($r['ok']) {
        if (pg_name_taken($name)) {
            clear_states($uid);
            send_text($chat, '⚠️ در همین فاصله پنلی با نام «' . h($name) . '» ثبت شده است. این پنل ذخیره نشد؛ با نام دیگری دوباره آغاز کنید.', kb([
                [btn('➕ افزودن پنل', 'pg_wizard', 'success')],
            ]));
            return;
        }
        try {
            $panelId = pg_add_panel($name, $url, $username, $password);
            audit_log_write($uid, 'pg_panel_add', 'pg_panel:' . $panelId, $name);
        } catch (Throwable $e) {
            error_log('[SimorghBot wiz_pg] ' . $e->getMessage());
            clear_states($uid);
            send_text($chat, '⚠️ اتصال برقرار شد، اما ذخیره‌ی اطلاعات انجام نشد.', kb([
                [btn('🔁 تلاش دوباره', 'pg_wizard', 'success')],
                [btn('🏠 منوی اصلی مدیریت', 'admin_home', '')],
            ]));
            return;
        }
        clear_states($uid);
        send_text($chat, '✅ <b>پنل «' . h($name) . '» متصل شد</b>' . "\n" . RULE . "\n" .
            '🛰 نوع پنل: <b>پاسارگارد (PasarGuard)</b>' . "\n" .
            '🌐 آدرس: <code>' . h($url) . '</code>' . "\n" .
            '📡 وضعیت: 🟢 فعال و آماده‌ی اتصال به پلن‌ها', kb([
            [btn('🛠 مدیریت این پنل', 'pgp_view_' . $panelId, 'success')],
            [btn('🛠 مدیریت پنل‌ها', 'admin_panels', '')],
            [btn('🏠 منوی اصلی مدیریت', 'admin_home', '')],
        ]));
        return;
    }
    // در صورت ناموفق بودن اتصال، تنظیمات فعلی بدون تغییر می‌ماند و اطلاعات تازه پاک می‌شود.
    clear_states($uid);
    $error = panel_error_sanitize((string) ($r['error'] ?? 'پاسخ پنل قابل خواندن نبود.'), [$password]);
    send_text($chat, '❌ <b>اتصال به پاسارگارد انجام نشد</b>' . "\n" . '⚠️ دلیل خطا: ' . h($error)
        . "\n" . 'این پنل ذخیره نشد.', kb([
        [btn('🔁 تلاش دوباره', 'pg_wizard', 'success')],
        [btn('🏠 منوی اصلی مدیریت', 'admin_home', '')],
    ]));
}
