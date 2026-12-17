<?php
/**
 * 轻量 md 在线保存接口 + 网址访问统计，适配常见 PHP 服务器环境：
 *   - PHP 内置服务器：php -S 127.0.0.1:8000
 *   - Apache / Nginx + PHP-FPM / 各类虚拟主机
 *
 * 接口：
 *   GET  api.php?action=check           -> {"ok":true,"auth":true,"stats":true}
 *   POST api.php?action=save            body: {"file":"nav","content":"...","password":"..."}
 *   GET  api.php?action=top             -> {"ok":true,"top":[{"url","name","count"}...]}
 *   POST api.php?action=hit             body: {"url":"...","name":"..."}（记录一次点击，无需密码）
 *   POST api.php?action=hash            body: {"password":"..."} -> {"ok":true,"hash":"$2y$10$..."}（生成保存密码哈希）
 *   POST api.php?action=savewallpaper   body: {"url":"...","desc":"...","day":"YYYY-MM-DD"} -> {"ok":true,"path":"./image/..."}
 *                                       （下载必应每日壁纸到 image/ 目录，文件名含日期、说明文字与必应原文件名）
 *   GET  api.php?action=wallpapers      -> {"ok":true,"wallpapers":[{"name","path","desc","day","size","mtime"}...]}
 *                                       （列出 image/ 目录下所有壁纸，供照片墙展示）
 * 兼容写法：api.php/check、api.php/save、api.php/hash、api.php/savewallpaper（PATH_INFO），
 *          以及被 rewrite 到本文件的 /api/check、/api/save、/api/hash 等。
 *
 * 安全：仅允许白名单文件名，写入 data/ 目录；临时文件 + 原子重命名，避免半截写入；
 *       保存必须匹配密码，防止未授权修改；统计仅记录合法网址，不含任何页面内容。
 *       密码以 bcrypt 哈希保存（password_hash），不可逆；可用同目录的 pwd.php 网页生成哈希。
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$BASE_DIR = __DIR__;
$DATA_DIR = $BASE_DIR . DIRECTORY_SEPARATOR . 'data';
$STATS_DB = $DATA_DIR . DIRECTORY_SEPARATOR . 'visits.sqlite';
$IMAGE_DIR = $BASE_DIR . DIRECTORY_SEPARATOR . 'image';
$ALLOWED  = ['holidays', 'proverb', 'nav', 'search'];

/**
 * 保存密码哈希（不可逆）。默认为空：未配置时禁止保存 md，前端只提供「下载 md」。
 * 启用在线保存：用页面底部 🔑 工具生成 bcrypt 哈希，粘贴到下方 $PASSWORD_HASH 后即可保存。
 * 为兼容旧版本，也接受明文配置：若此处不是哈希格式，则按明文精确比对（不推荐，建议改为哈希）。
 */
$PASSWORD_HASH = '';

/**
 * 校验密码：空配置一律拒绝（含空密码），必须先在 api.php 配置哈希/明文后才能保存。
 * 优先用 password_verify 比对 bcrypt 哈希；若配置仍为明文则退回 hash_equals。
 */
function passwordMatches(string $input, string $stored): bool
{
    if ($stored === '') {
        return false; // 未配置密码：任何输入都不允许保存
    }
    // 常见哈希前缀：$2y$ / $2a$ / $2b$（bcrypt）、$argon2i$ / $argon2id$（argon2）
    if (preg_match('/^\$2[aby]\$\d{2}\$/', $stored) || strpos($stored, '$argon2') === 0) {
        return password_verify($input, $stored);
    }
    return hash_equals($stored, $input); // 兼容旧明文配置
}

/**
 * 是否已配置保存密码（供 check 接口返回，前端据此决定「保存」还是「下载」）。
 */
function saveConfigured(): bool
{
    return $GLOBALS['PASSWORD_HASH'] !== '';
}

function respond(int $status, array $obj): void
{
    http_response_code($status);
    echo json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/* ---- 基本防护：拒跨站 / 限流 / 网址白名单 ---- */

/**
 * 拒跨站：带 Origin 头时必须与 Host 同源；无 Origin 时用 Referer 兜底（同源或缺失才放行）。
 * 说明：同源页面 fetch 本接口会带 Origin/Referer；跨域站发起的请求通常带异源 Origin，
 * 这里直接拒绝。curl 等无头客户端不带来源头，仍可访问（保留命令行/本地脚本能力）。
 */
function sameOriginAllowed(): bool
{
    $host = strtolower((string)parse_url('http://' . (string)($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin !== '') {
        $oh = strtolower((string)parse_url($origin, PHP_URL_HOST));
        return $oh !== '' && $oh === $host;
    }
    $ref = trim((string)($_SERVER['HTTP_REFERER'] ?? ''));
    if ($ref !== '') {
        $rh = strtolower((string)parse_url($ref, PHP_URL_HOST));
        return $rh === '' || $rh === $host; // 相对 Referer 无 host，放行
    }
    return true; // 无任何来源头：放行（CLI / 同源直连）
}

/**
 * 轻量限流：基于 visits.sqlite 的 hits_log 表，按「IP + 行为」统计时间窗内次数。
 * 仅当 SQLite 可用时生效；不可用时降级为不限流（可用性优先）。
 * @return bool true=放行，false=超限
 */
function rateLimit(string $bucket, int $max, int $windowSec): bool
{
    $db = openStatsDb();
    if (!$db) {
        return true;
    }
    try {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $key = $bucket . '|' . $ip;
        $now = time();
        $db->exec('CREATE TABLE IF NOT EXISTS rate_log (key TEXT NOT NULL, ts INTEGER NOT NULL)');
        $db->exec('DELETE FROM rate_log WHERE ts < ' . ($now - $windowSec));
        $stmt = $db->prepare('SELECT COUNT(*) AS c FROM rate_log WHERE key = :k');
        $stmt->bindValue(':k', $key, SQLITE3_TEXT);
        $res = $stmt->execute();
        $row = $res ? $res->fetchArray(SQLITE3_ASSOC) : false;
        $count = $row ? (int)$row['c'] : 0;
        if ($count >= $max) {
            $db->close();
            return false;
        }
        $ins = $db->prepare('INSERT INTO rate_log(key,ts) VALUES(:k,:t)');
        $ins->bindValue(':k', $key, SQLITE3_TEXT);
        $ins->bindValue(':t', $now, SQLITE3_INTEGER);
        $ins->execute();
    } catch (Throwable $e) {
        $db->close();
        return true; // 出错放行，避免误伤正常请求
    }
    $db->close();
    return true;
}

/**
 * 网址白名单：hit 统计只接受出现在 data/nav.md 或 data/search.md 中的网址，防止统计污染。
 * 读取失败（文件缺失）时返回 false，即拒绝未知网址；白名单为空时拒绝一切。
 */
function hitUrlAllowed(string $url): bool
{
    $norm = function (string $u): string {
        $u = strtolower(trim($u));
        $u = preg_replace('#^[a-z]+://#', '', $u);          // 去协议
        $u = preg_replace('#^www\.#', '', $u);              // 去 www
        $u = rtrim($u, '/');                                // 去尾斜杠
        return $u;
    };
    $want = $norm($url);
    if ($want === '') {
        return false;
    }
    foreach (['nav', 'search'] as $name) {
        $path = $GLOBALS['DATA_DIR'] . DIRECTORY_SEPARATOR . $name . '.md';
        if (!is_file($path)) {
            continue;
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES);
        if (!is_array($lines)) {
            continue;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !preg_match('/^[-*]\s*/', $line)) {
                continue;
            }
            $body = trim(preg_replace('/^[-*]\s*/', '', $line));
            $fields = array_map('trim', explode('|', $body));
            // nav: 名称|网址|...  search: 名称|网址|...（网址在第 2 段）
            $candidate = $fields[1] ?? '';
            if ($candidate === '') {
                continue;
            }
            $candidate = preg_replace('/^<|>$/', '', $candidate); // 兼容 <https://...>
            if ($norm($candidate) === $want) {
                return true;
            }
        }
    }
    return false;
}

/**
 * 原子写入：同目录写临时文件 + rename 覆盖。
 *
 * Termux / Android FUSE 模拟存储实测（diag_fuse.php）：
 *   - 无锁的 file_put_contents（新建/覆盖）正常；
 *   - rename 到新文件、覆盖已存在文件均正常；
 *   - 唯一不支持的是 flock()/LOCK_EX（报 "Exclusive locks are not supported for this stream"）。
 * 因此这里不加锁：临时文件名含 pid + 随机串，本身不会并发冲突；
 * 原子性完全由 rename 保证，无需任何回退分支。
 *
 * @return array{ok:bool, error?:string}
 */
function writeFileSafe(string $target, string $content): array
{
    $tmp = $target . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));

    if (@file_put_contents($tmp, $content) !== strlen($content)) {
        @unlink($tmp);
        return ['ok' => false, 'error' => '写入临时文件失败，请检查目录权限或磁盘空间'];
    }
    if (!@rename($tmp, $target)) {
        @unlink($tmp);
        return ['ok' => false, 'error' => '原子替换失败，请检查目录权限'];
    }
    return ['ok' => true];
}

/* ---- 统计：SQLite ---- */
function statsReady(): bool
{
    if (!class_exists('SQLite3')) {
        return false;
    }
    $dir = is_dir($GLOBALS['DATA_DIR']) ? $GLOBALS['DATA_DIR'] : dirname($GLOBALS['DATA_DIR']);
    return is_writable($dir);
}

function openStatsDb(): ?SQLite3
{
    if (!class_exists('SQLite3')) {
        return null;
    }
    if (!is_dir($GLOBALS['DATA_DIR']) && !@mkdir($GLOBALS['DATA_DIR'], 0775, true) && !is_dir($GLOBALS['DATA_DIR'])) {
        return null;
    }
    try {
        $db = new SQLite3($GLOBALS['STATS_DB']);
        $db->busyTimeout(3000);
        $db->exec('CREATE TABLE IF NOT EXISTS visits ('
            . 'url TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT "", '
            . 'count INTEGER NOT NULL DEFAULT 0, last TEXT NOT NULL DEFAULT "")');
        return $db;
    } catch (Throwable $e) {
        return null;
    }
}

function readTop(int $limit = 50): array
{
    $db = openStatsDb();
    if (!$db) {
        return [];
    }
    $res = $db->query('SELECT url,name,count FROM visits WHERE count>0 '
        . 'ORDER BY count DESC, last DESC LIMIT ' . $limit);
    $out = [];
    if ($res) {
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $out[] = ['url' => $row['url'], 'name' => $row['name'], 'count' => (int)$row['count']];
        }
    }
    $db->close();
    return $out;
}

function recordHit(string $url, string $name): void
{
    $db = openStatsDb();
    if (!$db) {
        return;
    }
    $stmt = $db->prepare('INSERT INTO visits(url,name,count,last) VALUES(:u,:n,1,:t) '
        . 'ON CONFLICT(url) DO UPDATE SET count=count+1, name=excluded.name, last=excluded.last');
    $stmt->bindValue(':u', $url, SQLITE3_TEXT);
    $name = function_exists('mb_substr') ? mb_substr($name, 0, 200) : substr($name, 0, 200);
    $stmt->bindValue(':n', $name, SQLITE3_TEXT);
    $stmt->bindValue(':t', date('c'), SQLITE3_TEXT);
    $stmt->execute();
    $db->close();
}

/* ---- 壁纸每日一次写入标志（服务器当天日期为键） ---- */

/**
 * 取服务器当天已保存的壁纸路径；标志表不存在/SQLite 不可用时返回空串（降级到文件检查）。
 */
function wallpaperFlagGet(string $serverDay): string
{
    $db = openStatsDb();
    if (!$db) {
        return '';
    }
    try {
        $db->exec('CREATE TABLE IF NOT EXISTS wallpaper_daily (day TEXT PRIMARY KEY, path TEXT NOT NULL, saved_at TEXT NOT NULL)');
        $stmt = $db->prepare('SELECT path FROM wallpaper_daily WHERE day = :d');
        $stmt->bindValue(':d', $serverDay, SQLITE3_TEXT);
        $res = $stmt->execute();
        $row = $res ? $res->fetchArray(SQLITE3_ASSOC) : false;
        $path = $row && is_string($row['path']) ? $row['path'] : '';
    } catch (Throwable $e) {
        $path = '';
    }
    $db->close();
    return $path;
}

/**
 * 写入「服务器当天已保存」标志（INSERT OR IGNORE 保证并发下只记一次）。
 */
function wallpaperFlagSet(string $serverDay, string $path): void
{
    $db = openStatsDb();
    if (!$db) {
        return;
    }
    try {
        $db->exec('CREATE TABLE IF NOT EXISTS wallpaper_daily (day TEXT PRIMARY KEY, path TEXT NOT NULL, saved_at TEXT NOT NULL)');
        $stmt = $db->prepare('INSERT OR IGNORE INTO wallpaper_daily(day,path,saved_at) VALUES(:d,:p,:t)');
        $stmt->bindValue(':d', $serverDay, SQLITE3_TEXT);
        $stmt->bindValue(':p', $path, SQLITE3_TEXT);
        $stmt->bindValue(':t', date('c'), SQLITE3_TEXT);
        $stmt->execute();
    } catch (Throwable $e) {
        // 标志写入失败不影响图片本身已保存
    }
    $db->close();
}

/* ---- 必应壁纸下载：仅允许必应官方图片域名，防止 SSRF ---- */
function wallpaperHostAllowed(string $url): bool
{
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if ($host === '') {
        return false;
    }
    $suffixes = ['.bing.com', '.bing.net', '.microsoft.com', '.akamaihd.net', '.bingvisualsearch.com'];
    foreach ($suffixes as $sfx) {
        if (substr($host, -strlen($sfx)) === $sfx || $host === ltrim($sfx, '.')) {
            return true;
        }
    }
    return false;
}

/**
 * 从必应图片 URL 提取原始文件名，便于日后按必应 OHR 编号检索。
 * 例：https://www.bing.com/th?id=OHR.FicasBenghalensis_ZH-CN3012138144_1920x1080.jpg
 *     -> OHR.FicasBenghalensis_ZH-CN3012138144_1920x1080
 */
function originalWallpaperName(string $url): string
{
    $q = (string)parse_url($url, PHP_URL_QUERY);
    parse_str($q, $params);
    $id = isset($params['id']) ? (string)$params['id'] : '';
    if ($id === '') {
        // 兜底：取 URL 路径最后一段
        $path = (string)parse_url($url, PHP_URL_PATH);
        $id = basename($path);
    }
    $id = preg_replace('/\.(jpe?g|png|webp|bmp)$/i', '', $id);
    // 只保留安全字符，防止路径注入
    $id = preg_replace('/[^A-Za-z0-9._-]/', '', $id);
    return $id;
}

function cleanWallpaperDesc(string $desc, int $maxLen = 40): string
{
    // 去掉必应版权尾注（© 及之后）、控制字符与文件名非法字符，压缩空白
    $desc = preg_replace('/[\r\n\t]+/u', ' ', $desc);
    // 去掉结尾的版权段，如 " (© Vincent Grafhorst/Minden Pictures)" 或 " © xxx"
    $desc = preg_replace('/\s*[（(]\s*©[^）)]*[）)]\s*$/u', '', $desc);
    $desc = preg_replace('/\s*©.*$/u', '', $desc);
    $desc = preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]/u', '', $desc);
    $desc = preg_replace('/\s+/u', ' ', trim($desc));
    $desc = str_replace(['©', '®'], '', $desc);
    if (function_exists('mb_substr')) {
        $desc = mb_substr($desc, 0, $maxLen, 'UTF-8');
    } else {
        $desc = substr($desc, 0, $maxLen * 3);
    }
    return trim($desc, ' .');
}

function downloadWallpaper(string $url): string
{
    // 大小上限：默认 12MB，可用 PHP 常量 SXYH_WALLPAPER_MAX 覆盖；防止超大文件耗尽磁盘/带宽。
    $maxBytes = defined('SXYH_WALLPAPER_MAX') ? (int)constant('SXYH_WALLPAPER_MAX') : 12 * 1024 * 1024;
    $minBytes = 1024;
    // 优先 curl，其次 allow_url_fopen
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            $buf = '';
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; BingWallpaperSaver/1.0)',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buf, $maxBytes) {
                    $len = strlen($chunk);
                    if (strlen($buf) + $len > $maxBytes) {
                        return -1; // 中止传输：超出大小上限
                    }
                    $buf .= $chunk;
                    return $len;
                },
            ]);
            $ok = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errNo = curl_errno($ch);
            $effectiveUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
            curl_close($ch);
            // SSRF：重定向后再次校验最终域名，防止必应开放重定向跳到内网/任意主机。
            if ($effectiveUrl !== '' && !wallpaperHostAllowed($effectiveUrl)) {
                return '';
            }
            // 写入回调返回 -1 时 curl_exec 为 false（CURLE_WRITE_ERROR 23）；用 $buf 长度判定是否因超限中止。
            if (strlen($buf) > $maxBytes) {
                return '';
            }
            if ($ok !== false && $code >= 200 && $code < 300 && strlen($buf) > $minBytes) {
                return $buf;
            }
            if ($errNo === 23 && strlen($buf) > $minBytes) {
                return $buf; // 通用流程写满上限的边界情况，仍按已收内容处理
            }
            return '';
        }
    }
    if (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => [
            'timeout' => 25,
            'header' => "User-Agent: Mozilla/5.0 (compatible; BingWallpaperSaver/1.0)\r\n",
        ]]);
        // 只读取 maxBytes+1 字节，超出即判定为过大
        $data = @file_get_contents($url, false, $ctx, 0, $maxBytes + 1);
        if (is_string($data) && strlen($data) > $minBytes && strlen($data) <= $maxBytes) {
            return $data;
        }
    }
    return '';
}

/**
 * 校验下载内容是否为常见图片类型（魔数），防止把非图片当壁纸写入。
 */
function wallpaperBytesAreImage(string $bytes): bool
{
    if (strlen($bytes) < 16) {
        return false;
    }
    $head = substr($bytes, 0, 16);
    if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) return true;        // JPEG
    if (strncmp($head, "\x89PNG\r\n\x1A\n", 8) === 0) return true;   // PNG
    if (substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP') return true; // WebP
    if (substr($head, 0, 6) === 'GIF87a' || substr($head, 0, 6) === 'GIF89a') return true; // GIF
    if (substr($head, 0, 3) === 'BM') return true;                    // BMP
    return false;
}

/* ---- 解析 action：query > PATH_INFO > REQUEST_URI 末段（兼容 rewrite） ---- */
$VALID = ['check', 'save', 'hit', 'top', 'hash', 'savewallpaper', 'wallpapers'];
$action = isset($_GET['action']) ? (string)$_GET['action'] : '';
if ($action === '' && isset($_SERVER['PATH_INFO'])) {
    $p = trim((string)$_SERVER['PATH_INFO'], '/');
    if (in_array($p, $VALID, true)) {
        $action = $p;
    }
}
if ($action === '') {
    $uriPath = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?');
    $base = basename((string)$uriPath);
    if (in_array($base, $VALID, true)) {
        $action = $base;
    }
}

if ($action === 'check') {
    // auth 标记：告知前端本接口支持密码校验；saveConfigured：是否已配置密码（决定保存/下载）。
    // stats 标记：支持访问统计；hash：支持生成哈希；wallpaper：支持壁纸保存。
    // php 版本：仅 PHP 运行时存在时返回，前端据此决定是否展示 PHP 版本徽章。
    respond(200, [
        'ok' => true,
        'auth' => true,
        'saveConfigured' => saveConfigured(),
        'stats' => statsReady(),
        'hash' => true,
        'wallpaper' => true,
        'php' => PHP_VERSION,
    ]);
}

if ($action === 'hash') {
    // 生成保存密码的 bcrypt 哈希，供网页端粘贴到 $PASSWORD_HASH 使用。
    // 该接口不泄露任何已有密码，仅对提交的字符串做单向哈希；无需鉴权，但限流防 CPU 耗尽。
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        respond(405, ['ok' => false, 'error' => '仅支持 POST']);
    }
    if (!sameOriginAllowed()) {
        respond(403, ['ok' => false, 'error' => '拒绝跨站请求']);
    }
    if (!rateLimit('hash', 20, 60)) {
        respond(429, ['ok' => false, 'error' => '请求过于频繁，请稍后再试']);
    }
    $raw = file_get_contents('php://input');
    $payload = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($payload)) {
        respond(400, ['ok' => false, 'error' => '无效的 JSON 请求体']);
    }
    $pwd = isset($payload['password']) ? (string)$payload['password'] : '';
    if ($pwd === '') {
        respond(400, ['ok' => false, 'error' => '密码不能为空']);
    }
    if (strlen($pwd) > 1024) {
        respond(400, ['ok' => false, 'error' => '密码过长']);
    }
    respond(200, ['ok' => true, 'hash' => password_hash($pwd, PASSWORD_DEFAULT)]);
}

if ($action === 'savewallpaper') {
    // 下载必应每日壁纸到 image/ 目录；无需密码，但限流 + 拒跨站 + 域名白名单 + 日期范围 + 每日一次 + 大小限制。
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        respond(405, ['ok' => false, 'error' => '仅支持 POST']);
    }
    if (!sameOriginAllowed()) {
        respond(403, ['ok' => false, 'error' => '拒绝跨站请求']);
    }
    if (!rateLimit('savewallpaper', 12, 60)) {
        respond(429, ['ok' => false, 'error' => '请求过于频繁，请稍后再试']);
    }
    $raw = file_get_contents('php://input');
    $payload = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($payload)) {
        respond(400, ['ok' => false, 'error' => '无效的 JSON 请求体']);
    }
    $url = isset($payload['url']) ? trim((string)$payload['url']) : '';
    $day = isset($payload['day']) ? (string)$payload['day'] : '';
    $desc = isset($payload['desc']) ? (string)$payload['desc'] : '';
    if (!preg_match('/^https?:\/\//i', $url) || strlen($url) > 2000 || !wallpaperHostAllowed($url)) {
        respond(400, ['ok' => false, 'error' => '只允许必应官方图片地址']);
    }
    // 日期范围校验：请求日期与服务器日期相同或相差 1 天（时区差）才采信，否则回落服务器当天。
    $serverDay = date('Y-m-d');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day, $dm) && checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1])) {
        try {
            $sd = new DateTimeImmutable($serverDay . ' 00:00:00');
            $cd = new DateTimeImmutable($day . ' 00:00:00');
            if (abs((int)$cd->diff($sd)->format('%r%a')) > 1) {
                $day = $serverDay;
            }
        } catch (Throwable $e) {
            $day = $serverDay;
        }
    } else {
        $day = $serverDay;
    }
    if (!is_dir($IMAGE_DIR) && !@mkdir($IMAGE_DIR, 0775, true) && !is_dir($IMAGE_DIR)) {
        respond(500, ['ok' => false, 'error' => '无法创建 image 目录，请检查目录权限']);
    }

    // 幂等第一步：SQLite 写入标志（按服务器当天日期），命中且文件有效则直接返回。
    $flagPath = wallpaperFlagGet($serverDay);
    if ($flagPath !== '') {
        $flagFile = $IMAGE_DIR . DIRECTORY_SEPARATOR . basename($flagPath);
        if (is_file($flagFile) && filesize($flagFile) > 1024) {
            respond(200, ['ok' => true, 'path' => './image/' . basename($flagPath), 'cached' => true, 'by' => 'flag']);
        }
    }
    // 幂等第二步：同日期文件前缀扫描（兼容无 SQLite / 旧数据），命中则补写标志并返回。
    $existing = glob($IMAGE_DIR . DIRECTORY_SEPARATOR . $day . '_*');
    if ($existing === false) $existing = [];
    foreach ($existing as $f) {
        if (preg_match('/\.(jpe?g|png|webp|bmp)$/i', $f) && is_file($f) && filesize($f) > 1024) {
            wallpaperFlagSet($serverDay, './image/' . basename($f));
            respond(200, ['ok' => true, 'path' => './image/' . basename($f), 'cached' => true]);
        }
    }

    $clean = cleanWallpaperDesc($desc);
    $orig = originalWallpaperName($url);
    // 文件名：日期_说明_必应原文件名，兼顾可读性与按 OHR 编号检索
    $parts = [$day];
    if ($clean !== '') $parts[] = $clean;
    if ($orig !== '') $parts[] = $orig;
    $baseName = implode('_', $parts);
    // 推断扩展名：优先从 URL 路径判断，再用必应 id 文件名判断，默认 jpg
    $pathPart = (string)parse_url($url, PHP_URL_PATH);
    $ext = 'jpg';
    if (preg_match('/\.(jpe?g|png|webp|bmp)$/i', $pathPart, $m)) {
        $ext = strtolower($m[1]);
    } elseif (preg_match('/\.(jpe?g|png|webp|bmp)$/i', $url, $m)) {
        $ext = strtolower($m[1]);
    }
    if ($ext === 'jpeg') $ext = 'jpg';
    // 控制文件名总长（文件系统单文件名通常上限 255 字节），优先保留原文件名
    $maxBase = 200; // 留余量给扩展名
    if (function_exists('mb_strlen') && mb_strlen($baseName, 'UTF-8') > $maxBase) {
        $keep = $day . ($orig !== '' ? '_' . $orig : '');
        if (function_exists('mb_substr')) {
            $allowDesc = $maxBase - mb_strlen($keep, 'UTF-8') - 1;
            $baseName = $day . '_' . mb_substr($clean, 0, max(0, $allowDesc)) . ($orig !== '' ? '_' . $orig : '');
        } else {
            $baseName = $keep;
        }
    }
    $fileName = $baseName . '.' . $ext;
    $target = $IMAGE_DIR . DIRECTORY_SEPARATOR . $fileName;

    $bytes = downloadWallpaper($url);
    if ($bytes === '' || !wallpaperBytesAreImage($bytes)) {
        respond(502, ['ok' => false, 'error' => '壁纸下载失败或内容不是有效图片']);
    }
    $w = writeFileSafe($target, $bytes);
    if (!$w['ok']) {
        respond(500, ['ok' => false, 'error' => '保存图片失败：' . $w['error']]);
    }
    wallpaperFlagSet($serverDay, './image/' . $fileName);
    respond(200, ['ok' => true, 'path' => './image/' . $fileName, 'bytes' => strlen($bytes)]);
}

if ($action === 'wallpapers') {
    // 列出 image/ 目录下所有图片，供前端照片墙展示。只读，无需密码。
    $out = [];
    if (is_dir($IMAGE_DIR)) {
        $files = glob($IMAGE_DIR . DIRECTORY_SEPARATOR . '*.{jpg,jpeg,png,webp,bmp}', GLOB_BRACE);
        if ($files === false) $files = [];
        foreach ($files as $f) {
            if (!is_file($f)) continue;
            $name = basename($f);
            // 名称规范化：路径安全（避免目录穿越），URL 编码交给前端
            $day = '';
            $desc = '';
            if (preg_match('/^(\d{4}-\d{2}-\d{2})_(.*)$/', $name, $m)) {
                $day = $m[1];
                $desc = preg_replace('/\.(jpe?g|png|webp|bmp)$/i', '', $m[2]);
                $desc = preg_replace('/\s*_OHR\..*$/', '', $desc); // 去掉必应原文件名段
                $desc = preg_replace('/_/', ' ', $desc);
            }
            $out[] = [
                'name' => $name,
                'path' => './image/' . $name,
                'desc' => $desc,
                'day' => $day,
                'size' => filesize($f),
                'mtime' => filemtime($f),
            ];
        }
        // 按日期倒序、同日按修改时间倒序
        usort($out, function ($a, $b) {
            if ($a['day'] !== $b['day']) return strcmp($b['day'], $a['day']);
            return $b['mtime'] <=> $a['mtime'];
        });
    }
    respond(200, ['ok' => true, 'wallpapers' => $out]);
}

if ($action === 'top') {
    respond(200, ['ok' => true, 'top' => readTop()]);
}

if ($action === 'hit') {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        respond(405, ['ok' => false, 'error' => '仅支持 POST']);
    }
    if (!sameOriginAllowed()) {
        respond(403, ['ok' => false, 'error' => '拒绝跨站请求']);
    }
    if (!rateLimit('hit', 60, 60)) {
        respond(429, ['ok' => false, 'error' => '请求过于频繁，请稍后再试']);
    }
    $raw = file_get_contents('php://input');
    $payload = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($payload)) {
        respond(400, ['ok' => false, 'error' => '无效的 JSON 请求体']);
    }
    $url  = isset($payload['url']) ? trim((string)$payload['url']) : '';
    $name = isset($payload['name']) ? (string)$payload['name'] : '';
    if ($url === '' || strlen($url) > 1000 || strpos($url, '/') === false || preg_match('/^\s*(javascript|data|vbscript)\s*:/i', $url)) {
        respond(400, ['ok' => false, 'error' => '无效的网址']);
    }
    // 网址白名单：仅统计出现在 nav.md / search.md 的网址，防止统计被任意网址污染。
    if (!hitUrlAllowed($url)) {
        respond(200, ['ok' => true, 'ignored' => true]); // 静默忽略，不打断用户点击体验
    }
    recordHit($url, $name);
    respond(200, ['ok' => true]);
}

if ($action !== 'save') {
    respond(404, ['ok' => false, 'error' => '未知操作']);
}

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    respond(405, ['ok' => false, 'error' => '仅支持 POST']);
}
if (!sameOriginAllowed()) {
    respond(403, ['ok' => false, 'error' => '拒绝跨站请求']);
}
if (!rateLimit('save', 20, 60)) {
    respond(429, ['ok' => false, 'error' => '请求过于频繁，请稍后再试']);
}

$raw = file_get_contents('php://input');
$payload = json_decode($raw === false ? '' : $raw, true);
if (!is_array($payload)) {
    respond(400, ['ok' => false, 'error' => '无效的 JSON 请求体']);
}

/* ---- 密码校验：未配置或 mismatch 一律拒绝写入 ---- */
if (!saveConfigured()) {
    respond(403, ['ok' => false, 'error' => '尚未配置保存密码：请用页面底部 🔑 生成哈希并写入 api.php 的 $PASSWORD_HASH']);
}
$password = isset($payload['password']) ? (string)$payload['password'] : '';
if (!passwordMatches($password, $PASSWORD_HASH)) {
    respond(403, ['ok' => false, 'error' => '密码错误，无权限修改文件']);
}

$name    = isset($payload['file']) ? (string)$payload['file'] : '';
$content = $payload['content'] ?? null;

if (!in_array($name, $ALLOWED, true)) {
    respond(400, ['ok' => false, 'error' => '不允许编辑该文件: ' . $name]);
}
if (!is_string($content)) {
    respond(400, ['ok' => false, 'error' => 'content 必须是字符串']);
}

if (!is_dir($DATA_DIR) && !@mkdir($DATA_DIR, 0775, true) && !is_dir($DATA_DIR)) {
    respond(500, ['ok' => false, 'error' => '无法创建 data 目录，请检查目录权限']);
}

$target = $DATA_DIR . DIRECTORY_SEPARATOR . $name . '.md';

// 诊断信息：Termux / Android 下 apache 常以 www-data 运行，对 termux 用户的 data/ 无写权限。
// 这些细节随错误一并返回，便于定位。
$diag = function (string $msg) use ($DATA_DIR): array {
    return [
        'ok'    => false,
        'error' => $msg,
        'detail' => implode('; ', [
            'data目录=' . $DATA_DIR,
            '目录存在=' . (is_dir($DATA_DIR) ? 'yes' : 'no'),
            '目录可写=' . (is_writable($DATA_DIR) ? 'yes' : 'no'),
            '运行用户=' . (function_exists('posix_geteuid') ? posix_geteuid() : (function_exists('getmyuid') ? getmyuid() : '?')),
            'PHP=' . PHP_VERSION,
        ]),
    ];
};

// 原子写入：同目录临时文件 + rename，不加锁（FUSE 不支持 flock）
$w = writeFileSafe($target, $content);
if (!$w['ok']) {
    respond(500, $diag('写入 md 失败：' . $w['error']));
}

respond(200, [
    'ok'    => true,
    'file'  => $name . '.md',
    'bytes' => strlen($content),
]);
