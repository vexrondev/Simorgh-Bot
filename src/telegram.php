<?php
/**
 * ارتباط با API تلگرام (ارسال، ویرایش، حذف، کپی و پاسخ به دکمه‌ها).
 */
declare(strict_types=1);

/** فراخوانی یک متد API تلگرام با توکن دلخواه. */
function tg_raw(string $token, string $method, array $params = []): array
{
    // هر درخواست پیام، پیش از رسیدن به تلگرام، متن خالی را به یک نویسه‌ی نامرئی تبدیل می‌کند
    if (in_array($method, ['sendMessage', 'editMessageText'], true) && isset($params['text'])
        && is_blank_text((string) $params['text'])) {
        return skip_blank_send($method);
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('افزونهٔ cURL روی هاست فعال نیست.');
    }
    $data = ['ok' => false, 'description' => 'پاسخ تلگرام نامعتبر بود.'];
    // تلاش مجدد محدود برای 429 (با احترام به retry_after) و خطاهای گذرای شبکه/سرور.
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $ch = curl_init('https://api.telegram.org/bot' . $token . '/' . $method);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => array_filter($params, static fn($v) => $v !== null),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
        ]);
        $raw = curl_exec($ch);
        $curlError = curl_errno($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $data = is_array($decoded) ? $decoded : ['ok' => false, 'description' => 'پاسخ تلگرام نامعتبر بود.'];
        if (!empty($data['ok']) || $attempt === 2) {
            break;
        }
        $errorCode = (int) ($data['error_code'] ?? 0);
        if ($errorCode === 429 || $httpCode === 429) {
            $retryAfter = (int) ($data['parameters']['retry_after'] ?? 1);
            sleep(max(1, min($retryAfter, 10)));
            continue;
        }
        if ($curlError !== 0 || $httpCode >= 500 || !is_array($decoded)) {
            sleep($attempt + 1);
            continue;
        }
        break;
    }
    return $data;
}

function tg(string $method, array $params = []): array
{
    // تلگرام متن خالی را نمی‌پذیرد؛ هر متن خالی به یک نویسه‌ی نامرئی تبدیل می‌شود
    if (in_array($method, ['sendMessage', 'editMessageText'], true) && isset($params['text'])) {
        if (is_blank_text((string) $params['text'])) {
            return skip_blank_send($method);
        }
    }
    $r = tg_raw((string) cfg('bot_token'), $method, $params);
    if (empty($r['ok']) && isset($params['reply_markup']) && str_contains((string) ($r['description'] ?? ''), 'BUTTON')) {
        error_log('[SimorghBot] ' . $method . ' button rejected, sent without keyboard: ' . ($r['description'] ?? ''));
        unset($params['reply_markup']);
        $r = tg_raw((string) cfg('bot_token'), $method, $params);
    }
    if (empty($r['ok']) && $method !== 'getChatMember') {
        report_telegram_failure($method, (string) ($r['description'] ?? 'unknown'));
    }
    return $r;
}

/** خطای تلگرام را برای مدیر می‌فرستد؛ با یک حفاظ تا حلقه‌ی بی‌پایان ساخته نشود. */
/**
 * خطاهایی که نشانه‌ی مشکل ربات نیستند؛ مثلاً کاربری که گفتگو را حذف کرده یا ربات را مسدود کرده است.
 * این خطاها فقط در لاگ ثبت می‌شوند و به گروه گزارش‌ها یا مدیر فرستاده نمی‌شوند.
 */
function is_benign_telegram_error(string $description): bool
{
    foreach ([
        'chat not found', 'bot was blocked by the user', 'user is deactivated', 'chat_id is empty',
        'PEER_ID_INVALID', 'message is not modified', 'message to edit not found',
        'message to delete not found', "message can't be deleted", 'query is too old',
        'skipped: empty text', 'text must be non-empty',
    ] as $phrase) {
        if (stripos($description, $phrase) !== false) {
            return true;
        }
    }
    return false;
}

function report_telegram_failure(string $method, string $description): void
{
    static $sending = false;
    static $reported = [];
    error_log('[SimorghBot] ' . $method . ': ' . $description);
    if ($sending || is_benign_telegram_error($description)) {
        return;
    }
    // خطای یکسان حداکثر هر ۱۰ دقیقه یک بار گزارش می‌شود تا مدیر اسپم نشود.
    $throttleKey = 'tg_fail_' . substr(hash('sha256', $method . '|' . $description), 0, 16);
    if (isset($reported[$throttleKey])) {
        return;
    }
    $reported[$throttleKey] = true;
    try {
        if (is_installed() && (int) setting_get($throttleKey, '0') > time() - 600) {
            return;
        }
        if (is_installed()) {
            setting_set($throttleKey, (string) time());
        }
    } catch (Throwable $e) {
        // نبود پایگاه داده نباید گزارش خطا را متوقف کند.
    }
    if (report_chat() !== '') {
        $sending = true;
        try {
            report_error('telegram', $method . ': ' . $description);
        } finally {
            $sending = false;
        }
        return;
    }
    $sending = true;
    try {
        $admin = (int) cfg('admin_id');
        if ($admin > 0) {
            tg_raw((string) cfg('bot_token'), 'sendMessage', [
                'chat_id' => $admin,
                'text' => '⚠️ خطای تلگرام' . "\n" . $method . ': ' . mb_substr($description, 0, 300),
            ]);
        }
    } finally {
        $sending = false;
    }
}

function send_text(int $chatId, string $text, ?string $markup = null, ?int $threadId = null): array
{
    // تلگرام متن خالی را نمی‌پذیرد؛ هر متن خالی با یک نویسه‌ی نامرئی جایگزین می‌شود.
    if (is_blank_text($text)) {
        return ['ok' => false, 'description' => 'skipped: empty text'];
    }
    // پیام‌های دکمه‌دار همیشه عرض ثابت دارند تا دکمه‌ها کوچک نشوند.
    if ($markup !== null && strpos($text, RULE) === false) {
        $text .= "\n" . RULE;
    }
    // متن بلندتر از سقف تلگرام (۴۰۹۶ نویسه) تکه‌تکه فرستاده می‌شود؛ دکمه‌ها روی تکه‌ی آخر می‌آیند.
    $chunks = tg_text_chunks($text);
    $result = ['ok' => false, 'description' => 'skipped: empty text'];
    foreach ($chunks as $i => $chunk) {
        $result = tg('sendMessage', [
            'chat_id' => $chatId,
            'text' => $chunk,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => 'true',
            'reply_markup' => $i === count($chunks) - 1 ? $markup : null,
            'message_thread_id' => $threadId,
        ]);
        if (empty($result['ok'])) {
            return $result;
        }
    }
    return $result;
}

/** متن HTML را به تکه‌های زیر سقف تلگرام می‌شکند و تگ‌های باز را در هر تکه می‌بندد و دوباره باز می‌کند. */
function tg_text_chunks(string $text, int $limit = 3900): array
{
    if (mb_strlen($text) <= $limit) {
        return [$text];
    }
    $chunks = [];
    $current = '';
    $lines = preg_split('/(?<=\n)/u', $text);
    foreach (is_array($lines) ? $lines : [$text] as $line) {
        while (mb_strlen($line) > $limit) {
            $cut = tg_safe_cut($line, $limit);
            if ($current !== '') {
                $chunks[] = $current;
                $current = '';
            }
            $chunks[] = mb_substr($line, 0, $cut);
            $line = mb_substr($line, $cut);
        }
        if ($current !== '' && mb_strlen($current) + mb_strlen($line) > $limit) {
            $chunks[] = $current;
            $current = '';
        }
        $current .= $line;
    }
    if ($current !== '') {
        $chunks[] = $current;
    }
    // بستن تگ‌های باز در پایان هر تکه و باز کردن دوباره در تکه‌ی بعد.
    $open = [];
    foreach ($chunks as $i => $chunk) {
        $prefix = implode('', $open);
        if (preg_match_all('/<(\/?)(b|strong|i|em|u|s|strike|del|code|pre|a|blockquote|span|tg-spoiler)(\s[^>]*)?>/i', $chunk, $tags, PREG_SET_ORDER)) {
            foreach ($tags as $tag) {
                if ($tag[1] === '/') {
                    for ($j = count($open) - 1; $j >= 0; $j--) {
                        if (preg_match('/^<' . preg_quote($tag[2], '/') . '(\s|>)/i', $open[$j]) === 1) {
                            array_splice($open, $j, 1);
                            break;
                        }
                    }
                } else {
                    $open[] = $tag[0];
                }
            }
        }
        $suffix = '';
        foreach (array_reverse($open) as $tag) {
            if (preg_match('/^<([a-z-]+)/i', $tag, $m) === 1) {
                $suffix .= '</' . $m[1] . '>';
            }
        }
        $chunks[$i] = $prefix . $chunk . $suffix;
    }
    return $chunks;
}

/** نقطه‌ی برش امن: وسط تگ یا موجودیت HTML بریده نمی‌شود. */
function tg_safe_cut(string $text, int $limit): int
{
    $cut = $limit;
    $head = mb_substr($text, 0, $cut);
    $lastOpen = mb_strrpos($head, '<');
    $lastClose = mb_strrpos($head, '>');
    if ($lastOpen !== false && ($lastClose === false || $lastOpen > $lastClose)) {
        $cut = $lastOpen;
    }
    $head = mb_substr($text, 0, $cut);
    $lastAmp = mb_strrpos($head, '&');
    $lastSemi = mb_strrpos($head, ';');
    if ($lastAmp !== false && ($lastSemi === false || $lastAmp > $lastSemi) && $cut - $lastAmp < 12) {
        $cut = $lastAmp;
    }
    if ($cut <= 0) {
        $cut = $limit;
    }
    return $cut;
}

/** کیبورد پایین صفحه را پنهان می‌کند (با یک پیام کوتاه که بلافاصله حذف می‌شود). */
function hide_reply_keyboard(int $chatId): void
{
    $r = tg('sendMessage', [
        'chat_id' => $chatId,
        'text' => ".",
        'reply_markup' => json_encode(['remove_keyboard' => true]),
    ]);
    if (!empty($r['ok'])) {
        delete_message($chatId, (int) $r['result']['message_id']);
    }
}

function send_photo(int $chatId, string $fileId, string $caption, ?string $markup = null, ?int $threadId = null): array
{
    return tg('sendPhoto', [
        'chat_id' => $chatId,
        'photo' => $fileId,
        'caption' => $caption,
        'parse_mode' => 'HTML',
        'reply_markup' => $markup,
        'message_thread_id' => $threadId,
    ]);
}

function copy_message(int $toChat, int $fromChat, int $messageId, ?string $markup = null): array
{
    return tg('copyMessage', [
        'chat_id' => $toChat,
        'from_chat_id' => $fromChat,
        'message_id' => $messageId,
        'reply_markup' => $markup,
    ]);
}

function delete_message(int $chatId, int $messageId): bool
{
    // پیامی که قبلاً حذف شده یا ارسال نشده، خطا نیست؛ نتیجه برای بررسی حذف پیام‌های حساس برگردانده می‌شود.
    if ($messageId <= 0) {
        return false;
    }
    $r = tg_raw((string) cfg('bot_token'), 'deleteMessage', ['chat_id' => $chatId, 'message_id' => $messageId]);
    return !empty($r['ok']);
}

function answer_cb(string $callbackId, string $text = ''): void
{
    tg('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => $text]);
}

/** آیا کاربر در همه‌ی کانال‌های عضویت اجباری است؟ */
function is_member(int $uid): bool
{
    foreach (rows('SELECT channel FROM force_join ORDER BY id') as $row) {
        $chat = trim((string) $row['channel']);
        // لینک دعوت (t.me/+… یا t.me/joinchat/…) شناسه‌ی کانال نیست و عضویت با آن
        // قابل بررسی نیست؛ چنین ردیفی نباید کاربر را برای همیشه قفل کند.
        if (preg_match('#^(https?://)?t\.me/(\+|joinchat/)#', $chat) === 1) {
            continue;
        }
        if (strpos($chat, 'https://t.me/') === 0) {
            $chat = '@' . trim(substr($chat, strlen('https://t.me/')), '/');
        }
        if ($chat !== '' && $chat[0] !== '@' && !ctype_digit(ltrim($chat, '-'))) {
            $chat = '@' . $chat;
        }
        $r = tg('getChatMember', ['chat_id' => $chat, 'user_id' => $uid]);
        $status = (string) ($r['result']['status'] ?? '');
        $member = in_array($status, ['creator', 'administrator', 'member'], true)
            || ($status === 'restricted' && !empty($r['result']['is_member']));
        if (empty($r['ok']) || !$member) {
            return false;
        }
    }
    return true;
}

/** دانلود یک فایل باینری (مثلاً عکس پروفایل). در صورت خطا null برمی‌گرداند. */
function tg_download(string $url): ?string
{
    if (!function_exists('curl_init')) {
        return null;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => true]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return is_string($raw) && $code === 200 && $raw !== '' ? $raw : null;
}

/** متنی که تلگرام خالی می‌داند: فقط فاصله، فاصله‌ی ناشکسته، نویسه‌های نامرئی یا تگ‌های بی‌متن. */
function is_blank_text(string $text): bool
{
    $plain = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $plain = (string) preg_replace('/[\s\x{00A0}\x{200B}-\x{200F}\x{2028}-\x{202F}\x{2060}\x{FEFF}]+/u', '', $plain);
    return $plain === '';
}

/**
 * پیام خالی هرگز فرستاده نمی‌شود (تلگرام نویسه‌های نامرئی را هم خالی می‌داند).
 * منبع آن در لاگ ثبت می‌شود تا اگر جایی متن خالی ساخته شد، پیدا شود.
 */
function skip_blank_send(string $method): array
{
    $frames = array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 5), 1, 3);
    $from = implode(' < ', array_map(static fn(array $f): string => (string) ($f['function'] ?? '?'), $frames));
    error_log('[SimorghBot] empty ' . $method . ' skipped; called from: ' . $from);
    return ['ok' => false, 'description' => 'skipped: empty text'];
}
