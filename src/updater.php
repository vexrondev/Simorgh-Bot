<?php
/**
 * به‌روزرسانی ربات از داخل پنل مدیریت.
 * نسخه‌ی تازه فقط از مخزن رسمی GitHub دانلود می‌شود؛ پیش از هر تغییر از کد فعلی نسخه‌ی پشتیبان ساخته می‌شود،
 * فایل‌های تنظیمات و داده دست نمی‌خورند و در صورت خطا تغییرات برگردانده می‌شوند.
 */
declare(strict_types=1);

const UPD_REPO = 'vexrondev/Simorgh-Bot';
const UPD_MAX_BYTES = 30 * 1024 * 1024;
const UPD_KEEP_BACKUPS = 3;
const UPD_MAX_ENTRIES = 2000;
const UPD_MAX_FILE_BYTES = 20 * 1024 * 1024;
const UPD_MAX_TOTAL_BYTES = 100 * 1024 * 1024;

function upd_dir(): string
{
    return SB_ROOT . '/storage/update';
}

function upd_fail(string $message): array
{
    return ['ok' => false, 'message' => $message];
}

/** فقط مسیرهای امن داخل پوشه‌ی پروژه پذیرفته می‌شوند. */
function upd_safe_rel(string $name): ?string
{
    $name = str_replace('\\', '/', $name);
    if ($name === '' || $name[0] === '/' || str_contains($name, '../') || str_contains($name, "\0")) {
        return null;
    }
    return $name;
}

/** فایل‌هایی که هرگز بازنویسی یا حذف نمی‌شوند: تنظیمات، قفل نصب و محتوای پوشه‌ی storage. */
function upd_is_protected(string $rel): bool
{
    $base = basename($rel);
    return $rel === 'installed.lock'
        || $rel === 'install-key.txt'
        || str_starts_with($rel, 'storage/')
        || str_starts_with($rel, '.git/')
        || str_starts_with($base, 'config.php')
        || str_starts_with($base, '.env')
        || preg_match('/\.(sql|gz|zip|tar|tgz|log|bak|tmp|ini|env|swp|swo|orig|save|new|restore)$/i', $base) === 1
        || str_ends_with($base, '~');
}

/**
 * از همه‌ی فایل‌های موجود پروژه، با هر پسوندی، پشتیبان گرفته می‌شود تا بازگردانی کامل باشد؛
 * فقط فایل‌های محافظت‌شده (تنظیمات، اطلاعات محرمانه و محتوای storage) وارد ZIP نمی‌شوند.
 */
function upd_is_backupable(string $rel): bool
{
    return !upd_is_protected($rel);
}

/**
 * مقصد نوشتن باید واقعاً داخل پوشه‌ی پروژه باشد؛ اگر بخشی از مسیر پیوند نمادین (symlink)
 * به بیرون پروژه باشد، نوشتن از آن مسیر رد می‌شود تا فایلی بیرون از پروژه بازنویسی نشود.
 */
function upd_target_inside(string $rel): bool
{
    $root = realpath(SB_ROOT);
    if ($root === false) {
        return false;
    }
    $path = SB_ROOT;
    foreach (explode('/', $rel) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        $path .= '/' . $part;
        if (is_link($path)) {
            $real = realpath($path);
            if ($real === false || ($real !== $root && !str_starts_with($real, $root . DIRECTORY_SEPARATOR))) {
                return false;
            }
        }
    }
    $dir = realpath(dirname(SB_ROOT . '/' . $rel));
    return $dir === false || $dir === $root || str_starts_with($dir, $root . DIRECTORY_SEPARATOR);
}

/** پرچم تعمیرات حین جایگزینی فایل‌ها؛ webhook و cron تا برداشته شدن آن پاسخ 503 می‌دهند. */
function upd_maintenance_flag(): string
{
    return upd_dir() . '/maintenance.flag';
}

function upd_maintenance_on(): void
{
    @file_put_contents(upd_maintenance_flag(), (string) time(), LOCK_EX);
}

function upd_maintenance_off(): void
{
    @unlink(upd_maintenance_flag());
}

/** دانلود فقط از دامنه‌های رسمی GitHub و زیر دامنه‌های مجاز آن انجام می‌شود. */
function upd_host_allowed(string $host): bool
{
    $host = strtolower($host);
    return in_array($host, ['github.com', 'api.github.com', 'codeload.github.com', 'githubusercontent.com'], true)
        || str_ends_with($host, '.githubusercontent.com');
}

function upd_url_allowed(string $url): bool
{
    $parts = parse_url($url);
    return is_array($parts)
        && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
        && !isset($parts['user']) && !isset($parts['pass'])
        && (!isset($parts['port']) || (int) $parts['port'] === 443)
        && !empty($parts['host'])
        && upd_host_allowed((string) $parts['host']);
}

/**
 * درخواست HTTPS فقط به میزبان‌های رسمی GitHub ارسال می‌شود.
 * تغییر مسیرها یک‌به‌یک بررسی می‌شوند تا هر مقصد پیش از درخواست تأیید شود
 * و حجم دانلود همان هنگام دریافت محدود باشد.
 */
function upd_http(string $url, bool $json, ?string $saveTo = null): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'افزونه‌ی cURL روی هاست فعال نیست؛ آن را از بخش Select PHP Version در cPanel فعال کنید.'];
    }
    $fh = null;
    if ($saveTo !== null) {
        $fh = @fopen($saveTo, 'xb'); // ساخت انحصاری فایل؛ فایل یا پیوند از پیش موجود باز نمی‌شود
        if ($fh === false) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'فایل موقت به‌روزرسانی ساخته نشد.'];
        }
    }
    $headers = ['User-Agent: SimorghBot-Updater'];
    if ($json) {
        $headers[] = 'Accept: application/vnd.github+json';
    }
    $maxBytes = $saveTo !== null ? UPD_MAX_BYTES : 2 * 1024 * 1024;
    try {
        for ($hop = 0; $hop <= 5; $hop++) {
            if (!upd_url_allowed($url)) {
                return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'مسیر دانلود متعلق به مخزن رسمی نیست؛ به‌روزرسانی برای امنیت متوقف شد.'];
            }
            $body = '';
            $written = 0;
            $tooBig = false;
            $writeFailed = false;
            $location = '';
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 180,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$location): int {
                    if (stripos($line, 'Location:') === 0) {
                        $location = trim(substr($line, strlen('Location:')));
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, &$written, &$tooBig, &$writeFailed, $fh, $maxBytes): int {
                    $len = strlen($chunk);
                    if ($written + $len > $maxBytes) {
                        $tooBig = true;
                        return 0;
                    }
                    if ($fh !== null) {
                        if (fwrite($fh, $chunk) !== $len) {
                            $writeFailed = true;
                            return 0;
                        }
                    } else {
                        $body .= $chunk;
                    }
                    $written += $len;
                    return $len;
                },
            ]);
            $execOk = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($tooBig) {
                return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'حجم فایل دانلودشده بیش از حد مجاز است؛ به‌روزرسانی متوقف شد.'];
            }
            if ($writeFailed) {
                return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'نوشتن فایل موقت کامل نشد.'];
            }
            if ($execOk === false) {
                return ['ok' => false, 'status' => $status, 'body' => '', 'error' => $err !== '' ? $err : 'اتصال به GitHub برقرار نشد.'];
            }
            if (in_array($status, [301, 302, 303, 307, 308], true) && $location !== '') {
                // مقصد نسبی بر اساس آدرس فعلی ساخته و در مرحله‌ی بعد دوباره بررسی می‌شود.
                if (str_starts_with($location, '/')) {
                    $parts = parse_url($url);
                    $location = 'https://' . $parts['host'] . $location;
                }
                $url = $location;
                if ($fh !== null && (!rewind($fh) || !ftruncate($fh, 0))) {
                    return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'فایل موقت دانلود آماده نشد.'];
                }
                continue;
            }
            $ok = $status >= 200 && $status < 300;
            return [
                'ok' => $ok,
                'status' => $status,
                'body' => $body,
                'error' => $ok ? '' : 'پاسخ GitHub قابل خواندن نبود (HTTP ' . $status . ').',
            ];
        }
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'تعداد تغییر مسیرهای دانلود بیش از حد مجاز بود؛ به‌روزرسانی متوقف شد.'];
    } finally {
        if ($fh !== null) {
            fclose($fh);
        }
    }
}

/**
 * چک‌سام SHA-256 متناظر با همان فایل ZIP از توضیحات Release خوانده می‌شود:
 * خطی که نام فایل و چک‌سام را با هم دارد مقدم است؛ اگر چند چک‌سام متفاوت باشد و
 * هیچ‌کدام به این فایل وصل نباشد، حدس زده نمی‌شود و نصب رد خواهد شد.
 */
function upd_sha_from_text(string $text, string $assetName = ''): ?string
{
    if ($assetName !== '') {
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (str_contains($line, $assetName)
                && preg_match('/sha256\W{0,5}([a-f0-9]{64})/i', $line, $m) === 1) {
                return strtolower($m[1]);
            }
        }
    }
    preg_match_all('/sha256\W{0,5}([a-f0-9]{64})/i', $text, $all);
    $unique = array_values(array_unique(array_map('strtolower', $all[1] ?? [])));
    return count($unique) === 1 ? $unique[0] : null;
}

/** مشخصات آخرین Release رسمی را دریافت می‌کند. */
function upd_latest(): array
{
    $r = upd_http('https://api.github.com/repos/' . UPD_REPO . '/releases/latest', true);
    if ($r['status'] === 404) {
        return ['ok' => false, 'error' => 'هنوز Releaseای در مخزن رسمی منتشر نشده است.'];
    }
    if (!$r['ok']) {
        return ['ok' => false, 'error' => $r['error']];
    }
    $data = json_decode($r['body'], true);
    if (!is_array($data) || !is_string($data['tag_name'] ?? null) || $data['tag_name'] === '') {
        return ['ok' => false, 'error' => 'اطلاعات Release قابل خواندن نیست؛ چند دقیقه دیگر دوباره بررسی کنید.'];
    }
    $version = ltrim((string) $data['tag_name'], 'vV');
    // فقط فایل دقیق همین نسخه پذیرفته می‌شود؛ ZIP نسخه‌ی دیگر یا فایل هم‌نامِ اضافی انتخاب نمی‌شود.
    $wantedAsset = 'SimorghBot-' . $version . '.zip';
    $zipUrl = '';
    foreach (is_array($data['assets'] ?? null) ? $data['assets'] : [] as $asset) {
        if (!is_array($asset)) {
            continue;
        }
        $name = is_string($asset['name'] ?? null) ? $asset['name'] : '';
        if ($name === $wantedAsset) {
            $zipUrl = is_string($asset['browser_download_url'] ?? null) ? $asset['browser_download_url'] : '';
            break;
        }
    }
    if ($zipUrl === '') {
        return ['ok' => false, 'error' => 'فایل ' . $wantedAsset . ' در این Release پیدا نشد.'];
    }
    $notes = is_string($data['body'] ?? null) ? $data['body'] : '';
    return [
        'ok' => true,
        'version' => $version,
        'notes' => $notes,
        'url' => $zipUrl,
        'sha256' => upd_sha_from_text($notes, $wantedAsset),
    ];
}

/** بررسی وجود نسخه‌ی تازه؛ این بررسی هیچ فایلی را نصب نمی‌کند. */
function upd_check(): array
{
    $latest = upd_latest();
    if (!$latest['ok']) {
        return ['ok' => false, 'error' => $latest['error']];
    }
    return $latest + ['available' => version_compare($latest['version'], SB_VERSION, '>')];
}

/** بازگرداندن فایل‌های قبلی از نسخه‌ی پشتیبان و حذف فایل‌هایی که نسخه‌ی تازه اضافه کرده بود. */
function upd_rollback(string $backup, array $created, string $reason): array
{
    $failures = [];
    foreach ($created as $rel) {
        if (upd_safe_rel($rel) === null || upd_is_protected($rel)) {
            continue;
        }
        $target = SB_ROOT . '/' . $rel;
        if (is_file($target) && !@unlink($target)) {
            $failures[] = $rel;
        }
    }
    $b = new ZipArchive();
    if ($b->open($backup) !== true) {
        return upd_fail($reason . ' نسخه‌ی پشتیبان باز نشد و بازگردانی انجام نشد؛ ممکن است فایل‌های فعلی ناقص باشند. لطفاً از نسخه‌ی پشتیبان دستی خود استفاده کنید.');
    }
    for ($i = 0; $i < $b->numFiles; $i++) {
        $name = (string) $b->getNameIndex($i);
        if (str_ends_with($name, '/') || upd_safe_rel($name) === null || upd_is_protected($name)) {
            continue;
        }
        $stat = $b->statIndex($i);
        $expected = is_array($stat) ? (int) ($stat['size'] ?? -1) : -1;
        if (!upd_target_inside($name)) {
            $failures[] = $name;
            continue;
        }
        $target = SB_ROOT . '/' . $name;
        $stream = $b->getStream($name);
        if ($stream === false) {
            $failures[] = $name;
            continue;
        }
        if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true) && !is_dir(dirname($target))) {
            fclose($stream);
            $failures[] = $name;
            continue;
        }
        $tmp = $target . '.restore-' . bin2hex(random_bytes(6));
        $out = @fopen($tmp, 'xb');
        if ($out === false) {
            fclose($stream);
            $failures[] = $name;
            continue;
        }
        $copied = stream_copy_to_stream($stream, $out);
        fclose($stream);
        $closed = fclose($out);
        if ($copied === false || ($expected >= 0 && $copied !== $expected) || !$closed || !@rename($tmp, $target)) {
            @unlink($tmp);
            $failures[] = $name;
        }
    }
    $b->close();
    if ($failures !== []) {
        return upd_fail($reason . ' بازگردانی کامل انجام نشد (' . count($failures) . ' فایل؛ '
            . implode('، ', array_slice($failures, 0, 5)) . ')؛ ممکن است فایل‌های دو نسخه با هم مخلوط شده باشند. لطفاً از نسخه‌ی پشتیبان دستی خود استفاده کنید.');
    }
    return upd_fail($reason . ' تغییرات برگردانده شد و نسخه‌ی قبلی دوباره فعال است.');
}

/** نصب نسخه‌ی تازه، فقط پس از ساخت پشتیبان و بررسی کامل فایل‌ها. */
function upd_apply(): array
{
    @set_time_limit(300);
    $dir = upd_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return upd_fail('پوشه‌ی موقت به‌روزرسانی ساخته نشد؛ قابل نوشتن بودن پوشه‌ی ربات را بررسی کنید.');
    }
    $lock = @fopen($dir . '/lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return upd_fail('به‌روزرسانی دیگری در حال انجام است؛ لطفاً تا پایان آن صبر کنید.');
    }
    try {
        return upd_run($dir);
    } finally {
        upd_maintenance_off();
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function upd_run(string $dir): array
{
    if (!extension_loaded('zip')) {
        return upd_fail('افزونه‌ی zip روی هاست فعال نیست؛ از cPanel بخش Select PHP Version آن را فعال کنید.');
    }
    $latest = upd_latest();
    if (!$latest['ok']) {
        return upd_fail($latest['error']);
    }
    if (version_compare($latest['version'], SB_VERSION, '<')) {
        return upd_fail('نسخه‌ی منتشرشده از نسخه‌ی فعلی قدیمی‌تر است و نصب نمی‌شود.');
    }
    // نصب دوباره‌ی همان نسخه مجاز است تا اصلاحیه‌های هم‌نسخه هم قابل تحویل باشند.

    // چک‌سام الزامی است و Release بدون SHA-256 نصب نمی‌شود.
    if (($latest['sha256'] ?? null) === null) {
        return upd_fail('در توضیحات این Release چک‌سام SHA-256 وجود ندارد؛ برای امنیت، نصب انجام نشد.');
    }

    // ۱) دانلود و بررسی فایل
    $zipPath = $dir . '/new-' . bin2hex(random_bytes(8)) . '.zip';
    $download = upd_http($latest['url'], false, $zipPath);
    if (!$download['ok']) {
        @unlink($zipPath);
        return upd_fail('دانلود نسخه‌ی تازه انجام نشد: ' . $download['error']);
    }
    $size = is_file($zipPath) ? (int) filesize($zipPath) : 0;
    if ($size === 0 || $size > UPD_MAX_BYTES) {
        @unlink($zipPath);
        return upd_fail('فایل دانلودشده معتبر نیست؛ به‌روزرسانی انجام نشد.');
    }
    if (!hash_equals((string) $latest['sha256'], strtolower((string) hash_file('sha256', $zipPath)))) {
        @unlink($zipPath);
        return upd_fail('چک‌سام SHA-256 فایل با مقدار اعلام‌شده در Release یکی نیست؛ نصب برای امنیت متوقف شد.');
    }

    $z = new ZipArchive();
    if ($z->open($zipPath) !== true) {
        @unlink($zipPath);
        return upd_fail('فایل ZIP نسخه‌ی تازه باز نشد؛ به‌روزرسانی انجام نشد.');
    }
    if ($z->numFiles > UPD_MAX_ENTRIES) {
        $z->close();
        @unlink($zipPath);
        return upd_fail('تعداد فایل‌های داخل ZIP بیش از حد مجاز است؛ نصب متوقف شد.');
    }
    $prefix = null;
    $totalBytes = 0;
    $seen = [];
    for ($i = 0; $i < $z->numFiles; $i++) {
        $name = (string) $z->getNameIndex($i);
        if (upd_safe_rel($name) === null) {
            $z->close();
            @unlink($zipPath);
            return upd_fail('داخل فایل ZIP مسیر نامعتبر وجود دارد؛ نصب متوقف شد.');
        }
        $norm = str_replace('\\', '/', $name);
        if (isset($seen[$norm])) {
            $z->close();
            @unlink($zipPath);
            return upd_fail('داخل فایل ZIP فایل تکراری وجود دارد؛ نصب متوقف شد.');
        }
        $seen[$norm] = true;
        $stat = $z->statIndex($i);
        $entrySize = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
        if (!str_ends_with($norm, '/') && ($entrySize < 0 || $entrySize > UPD_MAX_FILE_BYTES)) {
            $z->close();
            @unlink($zipPath);
            return upd_fail('حجم یکی از فایل‌های داخل ZIP بیش از حد مجاز است؛ نصب متوقف شد.');
        }
        $totalBytes += max(0, $entrySize);
        if ($totalBytes > UPD_MAX_TOTAL_BYTES) {
            $z->close();
            @unlink($zipPath);
            return upd_fail('حجم کلی فایل‌های ZIP پس از استخراج بیش از حد مجاز است؛ نصب متوقف شد.');
        }
        if (str_ends_with($norm, 'src/bootstrap.php')) {
            $prefix = substr($norm, 0, -strlen('src/bootstrap.php'));
        }
    }
    if ($prefix === null) {
        $z->close();
        @unlink($zipPath);
        return upd_fail('ساختار فایل ZIP با قالب مورد انتظار SimorghBot همخوانی ندارد؛ نصب انجام نشد.');
    }
    // فایل بیرون از پوشه‌ی اصلی بسته نادیده گرفته نمی‌شود؛ بسته‌ی ناسازگار نصب نخواهد شد.
    foreach (array_keys($seen) as $norm) {
        if ($prefix !== '' && !str_starts_with($norm, $prefix) && rtrim($norm, '/') !== rtrim($prefix, '/')) {
            $z->close();
            @unlink($zipPath);
            return upd_fail('ساختار فایل ZIP با قالب مورد انتظار SimorghBot همخوانی ندارد؛ نصب انجام نشد.');
        }
    }
    $boot = (string) $z->getFromName($prefix . 'src/bootstrap.php');
    if (preg_match("/define\\('SB_VERSION', '([^']+)'\\)/", $boot, $m) !== 1 || $m[1] !== $latest['version']) {
        $z->close();
        @unlink($zipPath);
        return upd_fail('نسخه‌ی داخل فایل ZIP با نسخه‌ی اعلام‌شده در Release یکی نیست؛ نصب انجام نشد.');
    }

    // ۲) پشتیبان‌گیری از کد فعلی؛ فقط فایل‌های شناخته‌شده‌ی کد و دارایی، بدون تنظیمات و اطلاعات محرمانه
    $backup = $dir . '/backup-' . SB_VERSION . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.zip';
    $b = new ZipArchive();
    if ($b->open($backup, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        $z->close();
        @unlink($zipPath);
        return upd_fail('نسخه‌ی پشتیبان ساخته نشد؛ برای امنیت، نصب انجام نشد.');
    }
    $added = 0;
    $backupFailed = false;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SB_ROOT, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->isLink()) {
            continue;
        }
        $rel = str_replace('\\', '/', substr($file->getPathname(), strlen(SB_ROOT) + 1));
        if (!upd_is_backupable($rel)) {
            continue;
        }
        if (!$b->addFile($file->getPathname(), $rel)) {
            $backupFailed = true;
            break;
        }
        $added++;
    }
    if ($backupFailed || $added === 0 || !$b->close()) {
        $z->close();
        @unlink($zipPath);
        @unlink($backup);
        return upd_fail('نسخه‌ی پشتیبان کامل ساخته نشد؛ نصب انجام نشد.');
    }
    // نسخه‌ی پشتیبان پیش از هر تغییر باز و بررسی می‌شود تا بازگردانی به فایل خراب وابسته نباشد.
    $verify = new ZipArchive();
    $verified = $verify->open($backup) === true && $verify->numFiles === $added;
    if ($verified) {
        $verify->close();
    }
    if (!$verified) {
        $z->close();
        @unlink($zipPath);
        @unlink($backup);
        return upd_fail('سلامت نسخه‌ی پشتیبان تأیید نشد؛ نصب انجام نشد.');
    }

    // ۳) جایگزینی فایل‌ها یک‌به‌یک؛ اگر یکی ناموفق باشد، همه‌ی تغییرات برگردانده می‌شوند.
    // از اینجا تا پایان کار، webhook و cron با پاسخ 503 نگه داشته می‌شوند تا آپدیت نیمه‌کاره پردازش نشود.
    upd_maintenance_on();
    $created = [];
    for ($i = 0; $i < $z->numFiles; $i++) {
        $name = (string) $z->getNameIndex($i);
        $norm = str_replace('\\', '/', $name);
        if (!str_starts_with($norm, $prefix) || str_ends_with($norm, '/')) {
            continue;
        }
        $rel = substr($norm, strlen($prefix));
        if ($rel === '' || upd_is_protected($rel)) {
            continue;
        }
        if (!upd_target_inside($rel)) {
            $z->close();
            @unlink($zipPath);
            return upd_rollback($backup, $created, 'مسیر ' . $rel . ' به بیرون از پوشه‌ی پروژه اشاره می‌کند و برای امنیت نوشته نشد.');
        }
        $target = SB_ROOT . '/' . $rel;
        $existed = is_file($target) || is_link($target);
        if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true) && !is_dir(dirname($target))) {
            $z->close();
            @unlink($zipPath);
            return upd_rollback($backup, $created, 'ساخت پوشه‌ی ' . $rel . ' انجام نشد.');
        }
        $stat = $z->statIndex($i);
        $expected = is_array($stat) ? (int) ($stat['size'] ?? -1) : -1;
        $stream = $z->getStream($name);
        $tmp = $target . '.new-' . bin2hex(random_bytes(6));
        $out = $stream !== false ? @fopen($tmp, 'xb') : false;
        if ($stream === false || $out === false) {
            if ($stream !== false) {
                fclose($stream);
            }
            $z->close();
            @unlink($zipPath);
            return upd_rollback($backup, $created, 'نوشتن فایل ' . $rel . ' انجام نشد.');
        }
        $copied = stream_copy_to_stream($stream, $out);
        fclose($stream);
        $closed = fclose($out);
        if ($copied === false || ($expected >= 0 && $copied !== $expected) || !$closed) {
            @unlink($tmp);
            $z->close();
            @unlink($zipPath);
            return upd_rollback($backup, $created, 'نوشتن کامل فایل ' . $rel . ' انجام نشد.');
        }
        if (!@rename($tmp, $target)) {
            @unlink($tmp);
            $z->close();
            @unlink($zipPath);
            return upd_rollback($backup, $created, 'جایگزینی فایل ' . $rel . ' انجام نشد.');
        }
        if (!$existed) {
            $created[] = $rel;
        }
    }
    $z->close();
    @unlink($zipPath);

    // ۴) اسکیما همین حالا اجرا می‌شود تا خرابی پایگاه‌داده پیش از پایان به‌روزرسانی دیده شود؛
    // شکست آن یعنی بازگردانی فایل‌ها و گزارش روشن، نه نصب نیمه‌کاره‌ی بی‌صدا.
    // (مهاجرت نسخه‌ی اسکیمای فایل‌های تازه، اگر بالاتر باشد، در نخستین درخواست بعدی زیر قفل اجرا می‌شود.)
    try {
        install_schema(db());
    } catch (Throwable $e) {
        error_log('[SimorghBot updater] schema: ' . $e->getMessage());
        return upd_rollback($backup, $created, 'فایل‌های نسخه‌ی تازه جایگزین شدند اما به‌روزرسانی پایگاه‌داده انجام نشد.');
    }

    // ۵) نگه داشتن فقط چند نسخه‌ی پشتیبان آخر
    $backups = glob($dir . '/backup-*.zip') ?: [];
    usort($backups, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));
    foreach (array_slice($backups, UPD_KEEP_BACKUPS) as $old) {
        @unlink($old);
    }

    try {
        setting_set('update_last', now());
        setting_set('update_from', SB_VERSION);
        setting_set('update_to', $latest['version']);
    } catch (Throwable $e) {
        error_log('[SimorghBot updater] ' . $e->getMessage());
    }
    return [
        'ok' => true,
        'message' => 'نسخه‌ی ' . $latest['version'] . ' با موفقیت نصب شد و پایگاه‌داده نیز بررسی و به‌روز شد.',
    ];
}
