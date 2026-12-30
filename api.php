<?php
/**
 * 轻量 md 在线保存接口 + 网址访问统计，适配常见 PHP 服务器环境：
 *   - PHP 内置服务器：php -S 127.0.0.1:8000
 *   - Apache / Nginx + PHP-FPM / 各类虚拟主机
 *
 * 接口：
 *   GET  api.php?action=check           -> {"ok":true,"auth":true,"stats":true,"get":true}
 *   GET  api.php?action=get&file=nav    -> 返回 data/nav.md 纯文本（白名单；配合 .htaccess 禁止 data/ 直读）
 *   POST api.php?action=save            body: {"file":"nav","content":"...","password":"..."}
 *   GET  api.php?action=top             -> {"ok":true,"top":[{"url","name","count"}...],"statsFile":"..."}（读合计数据）
 *   POST api.php?action=hit             body: {"url":"...","name":"..."}（记录一次点击，无需密码）
 *                                       设置 $SERVER_ID 后，top 读取时由服务端自动合并 data/ 下其它服务器的统计库（30 分钟节流）；未设置则不合并
 *   GET/POST api.php?action=localstate  localhost / 127.0.0.1 / [::1] 共享本地状态（待办完成、本地覆盖等），
 *                                       按 $SERVER_ID 分库，不同服务器互不干扰；
 *                                       GET 返回 {"ok":true,"state":{k:{"v","ts"}}}，POST body {"k","v","ts"}
 *   POST api.php?action=hash            body: {"password":"..."} -> {"ok":true,"hash":"$2y$10$..."}（生成保存密码哈希）
 *   POST api.php?action=savewallpaper   body: {"url":"...","desc":"...","day":"YYYY-MM-DD"} -> {"ok":true,"path":"./image/..."}
 *                                       （下载必应每日壁纸到 image/ 目录，文件名含日期、说明文字与必应原文件名）
 *   GET  api.php?action=wallpapers      -> {"ok":true,"wallpapers":[{"name","path","desc","day","size","mtime"}...]}
 *                                       （列出 image/ 目录下所有壁纸，供照片墙展示）
 *   GET  api.php?action=authcheck       -> {"ok":true,"enabled":bool,"authorized":bool,"days":int}（查询访问门状态）
 *   POST api.php?action=authlogin       body: {"password":"..."} -> {"ok":true,"days":int}（校验访问密码，签发令牌 Cookie）
 *   POST api.php?action=authlogout      清除访问授权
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
$IMAGE_DIR = $BASE_DIR . DIRECTORY_SEPARATOR . 'image';
$ALLOWED  = ['holidays', 'proverb', 'nav', 'search', 'todolist'];

/**
 * 服务器标识：留空则自动取当前 HTTP_HOST，并把 localhost / 127.x.x.x / [::1] 统一归并为 localhost。
 * 多台不同计算机都使用 localhost 时，在每台机器的 api.php 中填写各自唯一的 $SERVER_ID（如 'home-pc'），
 * 统计库与本机回环共享状态即按 $SERVER_ID 分库，互不覆盖；合并统计时仍作为独立来源汇总。
 * 统计库文件名为 <SERVER_ID>_sxyh_visits.sqlite（未设置 $SERVER_ID 时为 sxyh_visits.sqlite），
 * 由外部同步软件在各服务器间分发，
 * 本机后端不主动拉取；合并时仅扫描 data/ 目录下合规的同名模式文件。
 */
$SERVER_ID = '';
/** 规范化主机名：剥离端口与 IPv6 方括号，localhost / 127.x.x.x / [::1] 等本机回环统一为 localhost */
function normalizeServerId(string $id): string
{
    $id = strtolower(trim($id));
    if (strpos($id, '[') === 0) {
        $end = strpos($id, ']');
        if ($end !== false) {
            $id = substr($id, 1, $end - 1);
        }
    } else {
        $id = explode(':', $id)[0];
    }
    $id = trim($id);
    if ($id === 'localhost' || $id === 'localhost.localdomain'
        || preg_match('/^127(\.\d{1,3}){3}$/', $id)
        || $id === '::1' || $id === '0:0:0:0:0:0:0:1'
        || $id === '0.0.0.0' || $id === '::') {
        return 'localhost';
    }
    return $id;
}
function serverId(): string
{
    $id = trim((string)($GLOBALS['SERVER_ID'] ?? ''));
    if ($id === '') {
        $id = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
    $id = normalizeServerId($id);
    $id = preg_replace('/[^a-z0-9.-]/i', '-', $id) ?: '';
    $id = trim($id, '.-');
    if ($id === '' || strlen($id) > 120) {
        $id = 'localhost';
    }
    return $id;
}
$SERVER_ID_EFF = serverId();
$STATS_DB = $DATA_DIR . DIRECTORY_SEPARATOR
    . (trim((string)($SERVER_ID ?? '')) === '' ? 'sxyh_visits.sqlite' : $SERVER_ID_EFF . '_sxyh_visits.sqlite');
const MERGE_INTERVAL_SEC = 1800; // 服务端合并节流：30 分钟

/**
 * 保存密码哈希（不可逆）。默认为空：未配置时禁止保存 md，前端只提供「下载 md」。
 * 启用在线保存：用页面底部 🔑 工具生成 bcrypt 哈希，粘贴到下方 $PASSWORD_HASH 后即可保存。
 * 为兼容旧版本，也接受明文配置：若此处不是哈希格式，则按明文精确比对（不推荐，建议改为哈希）。
 */
$PASSWORD_HASH = '';

/**
 * 访问密码（可选）：与 $PASSWORD_HASH 共用同一个密码，不单独设置。
 *   $ACCESS_ENABLED = false（默认）：不启用访问密码门，页面任何人可直接访问。
 *   $ACCESS_ENABLED = true ：HTTP 模式下打开页面需先输入访问密码（即保存密码），
 *                            验证通过后由后端签发带有效期的签名 Cookie。
 *   $ACCESS_DAYS：Cookie 有效期，1-30 天，到期需重新输入。
 * 说明：这是应用层访问控制；若要真正阻止他人读取静态 data/*.md、*.json、*.sqlite，
 *       请启用随附的 .htaccess（或等价的 Nginx 规则），数据改由 action=get 受控读取。
 */
$ACCESS_ENABLED = false;
$ACCESS_DAYS = 7;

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

/* ---- 访问密码门（可选，与保存密码共用 $PASSWORD_HASH） ---- */

/** 访问密码是否启用：需显式开启且已配置密码哈希。 */
function accessEnabled(): bool
{
    return !empty($GLOBALS['ACCESS_ENABLED']) && saveConfigured();
}

/** 访问状态写入的配置文件路径（存签名令牌与到期时间）。 */
function accessStateFile(): string
{
    return $GLOBALS['DATA_DIR'] . DIRECTORY_SEPARATOR . '.access_state.json';
}

/**
 * 读取访问授权状态。返回 ['token'=>string,'expire'=>int]。
 * token = HMAC-SHA256(密码哈希, 到期时间)，不含明文密码，无法反推密码。
 */
function accessState(): array
{
    $f = accessStateFile();
    if (!is_file($f)) {
        return ['token' => '', 'expire' => 0];
    }
    $j = json_decode((string)@file_get_contents($f), true);
    if (!is_array($j) || !isset($j['token'], $j['expire'])) {
        return ['token' => '', 'expire' => 0];
    }
    return ['token' => (string)$j['token'], 'expire' => (int)$j['expire']];
}

/** 当前浏览器是否持有有效访问授权（Cookie token 与服务端状态一致且未过期）。 */
function accessAuthorized(): bool
{
    $st = accessState();
    if ($st['token'] === '' || $st['expire'] < time()) {
        return false;
    }
    $cookie = isset($_COOKIE['sxyh_access']) ? (string)$_COOKIE['sxyh_access'] : '';
    return $cookie !== '' && hash_equals($st['token'], $cookie);
}

/** 访问状态是否有效天数（限制 1-30）。 */
function accessDays(): int
{
    $d = (int)($GLOBALS['ACCESS_DAYS'] ?? 7);
    return max(1, min(30, $d));
}

/* ---- 访问密码登录失败锁定：连续 3 次错误 → 锁定 5 分钟（按 IP） ----
 * 与通用 rateLimit 分开存放，避免相互清理。SQLite 不可用时降级为不锁定（可用性优先）。
 */
if (!function_exists('authFailTable')) {
    /** 确保失败计数字段存在，返回当前 IP 的 ['fails'=>int,'lock_until'=>int]。 */
    function authFailState(): array
    {
        $db = openStatsDb();
        if (!$db) {
            return ['fails' => 0, 'lock_until' => 0];
        }
        try {
            $db->exec('CREATE TABLE IF NOT EXISTS auth_fails ('
                . 'ip TEXT PRIMARY KEY, fails INTEGER NOT NULL DEFAULT 0, '
                . 'lock_until INTEGER NOT NULL DEFAULT 0)');
            $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
            $st = $db->prepare('SELECT fails, lock_until FROM auth_fails WHERE ip = :ip');
            $st->bindValue(':ip', $ip, SQLITE3_TEXT);
            $r = $st->execute()->fetchArray(SQLITE3_ASSOC);
            return $r
                ? ['fails' => (int)$r['fails'], 'lock_until' => (int)$r['lock_until']]
                : ['fails' => 0, 'lock_until' => 0];
        } catch (Throwable $e) {
            return ['fails' => 0, 'lock_until' => 0];
        } finally {
            $db->close();
        }
    }

    /** 锁定期内返回剩余秒数，否则 0。 */
    function authLockRemain(): int
    {
        $s = authFailState();
        return $s['lock_until'] > time() ? $s['lock_until'] - time() : 0;
    }

    /**
     * 记录一次密码错误。max 次后锁定 lockSec 秒。
     * @return array{locked:bool,remain:int,fails:int,left:int}
     */
    function authFailRecord(int $max = 3, int $lockSec = 300): array
    {
        $db = openStatsDb();
        if (!$db) {
            return ['locked' => false, 'remain' => 0, 'fails' => 0, 'left' => $max];
        }
        try {
            $db->exec('CREATE TABLE IF NOT EXISTS auth_fails ('
                . 'ip TEXT PRIMARY KEY, fails INTEGER NOT NULL DEFAULT 0, '
                . 'lock_until INTEGER NOT NULL DEFAULT 0)');
            $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
            $now = time();
            $st = $db->prepare('SELECT fails, lock_until FROM auth_fails WHERE ip = :ip');
            $st->bindValue(':ip', $ip, SQLITE3_TEXT);
            $r = $st->execute()->fetchArray(SQLITE3_ASSOC);
            $fails = $r ? (int)$r['fails'] : 0;
            $until = $r ? (int)$r['lock_until'] : 0;
            if ($until > 0 && $until <= $now) { // 锁已过期：从 0 重新计
                $fails = 0;
                $until = 0;
            }
            $fails++;
            $locked = $fails >= $max;
            if ($locked) {
                $until = $now + $lockSec;
            }
            $up = $db->prepare('INSERT OR REPLACE INTO auth_fails(ip,fails,lock_until) VALUES(:ip,:f,:u)');
            $up->bindValue(':ip', $ip, SQLITE3_TEXT);
            $up->bindValue(':f', $fails, SQLITE3_INTEGER);
            $up->bindValue(':u', $until, SQLITE3_INTEGER);
            $up->execute();
            return [
                'locked' => $locked,
                'remain' => $locked ? $lockSec : 0,
                'fails' => $fails,
                'left' => $locked ? 0 : max(0, $max - $fails),
            ];
        } catch (Throwable $e) {
            return ['locked' => false, 'remain' => 0, 'fails' => 0, 'left' => $max];
        } finally {
            $db->close();
        }
    }

    /** 登录成功：清空该 IP 的失败计数与锁定。 */
    function authFailClear(): void
    {
        $db = openStatsDb();
        if (!$db) {
            return;
        }
        try {
            $db->exec('CREATE TABLE IF NOT EXISTS auth_fails ('
                . 'ip TEXT PRIMARY KEY, fails INTEGER NOT NULL DEFAULT 0, '
                . 'lock_until INTEGER NOT NULL DEFAULT 0)');
            $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
            $st = $db->prepare('DELETE FROM auth_fails WHERE ip = :ip');
            $st->bindValue(':ip', $ip, SQLITE3_TEXT);
            $st->execute();
        } catch (Throwable $e) {
        } finally {
            $db->close();
        }
    }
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
 * 轻量限流：基于统计 SQLite 的 rate_log 表，按「IP + 行为」统计时间窗内次数。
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

/** meta 表键值读取 */
function metaGet(SQLite3 $db, string $key): string
{
    $stmt = $db->prepare('SELECT v FROM meta WHERE k=:k');
    $stmt->bindValue(':k', $key, SQLITE3_TEXT);
    $res = $stmt->execute();
    $row = $res ? $res->fetchArray(SQLITE3_ASSOC) : false;
    return $row && isset($row['v']) ? (string)$row['v'] : '';
}

/** 初始化统计表结构 */
function initStatsSchema(SQLite3 $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS visits_local (url TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT "", count INTEGER NOT NULL DEFAULT 0, last TEXT NOT NULL DEFAULT "")');
    $db->exec('CREATE TABLE IF NOT EXISTS visits_remote (server_id TEXT NOT NULL, url TEXT NOT NULL, name TEXT NOT NULL DEFAULT "", count INTEGER NOT NULL DEFAULT 0, last TEXT NOT NULL DEFAULT "", merged_at TEXT NOT NULL DEFAULT "", PRIMARY KEY(server_id,url))');
    $db->exec('CREATE TABLE IF NOT EXISTS visits_total (url TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT "", count INTEGER NOT NULL DEFAULT 0, last TEXT NOT NULL DEFAULT "")');
    $db->exec('CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL DEFAULT "")');
    $stmt = $db->prepare('INSERT OR IGNORE INTO meta(k,v) VALUES(:k,:v)');
    foreach (['app' => 'sxyh', 'schema_version' => '1', 'server_id' => $GLOBALS['SERVER_ID_EFF'], 'last_merge_at' => '0'] as $k => $v) {
        $stmt->bindValue(':k', $k, SQLITE3_TEXT);
        $stmt->bindValue(':v', $v, SQLITE3_TEXT);
        $stmt->execute();
    }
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
        initStatsSchema($db);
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
    $res = $db->query('SELECT url,name,count FROM visits_total WHERE count>0 '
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
    $name = function_exists('mb_substr') ? mb_substr($name, 0, 200) : substr($name, 0, 200);
    $t = date('c');
    $db->exec('BEGIN IMMEDIATE');
    try {
        // 本机计数与合计同事务更新，避免读取到不一致状态
        foreach (['visits_local', 'visits_total'] as $tbl) {
            $stmt = $db->prepare('INSERT INTO ' . $tbl . '(url,name,count,last) VALUES(:u,:n,1,:t) '
                . 'ON CONFLICT(url) DO UPDATE SET count=count+1, name=excluded.name, last=excluded.last');
            $stmt->bindValue(':u', $url, SQLITE3_TEXT);
            $stmt->bindValue(':n', $name, SQLITE3_TEXT);
            $stmt->bindValue(':t', $t, SQLITE3_TEXT);
            $stmt->execute();
        }
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
    }
    $db->close();
}

/**
 * 多服务器统计合并（仅设置 $SERVER_ID 时由 action=top 自动调用，外部软件同步其它服务器的
 * <SERVER_ID>_sxyh_visits.sqlite / sxyh_visits.sqlite 到 data/；
 * 未设置 $SERVER_ID 时为单机默认模式，不扫描、不合并其它统计库）。
 * 规则：
 *   1. 服务端强制 30 分钟节流（meta.last_merge_at 持久化，事务内二次校验，成功才更新）；
 *   2. 只按 data/ 目录下的文件名白名单筛选，外来库只读打开，校验大小上限、
 *      meta.app=sxyh / schema_version / server_id、PRAGMA quick_check、必需表；
 *   3. 仅以各来源的 visits_local 为权威数据，按 server_id 分区覆盖 visits_remote；
 *   4. visits_total 由 visits_local + visits_remote 全量重算，保证幂等、不重复计数；
 *   5. auth_fails / rate_log / wallpaper_daily 等本机运行态表绝不参与合并。
 */
function mergeStats(): array
{
    // 未设置 $SERVER_ID（单机默认模式）时不启用多服务器数据合并
    if (trim((string)($GLOBALS['SERVER_ID'] ?? '')) === '') {
        return ['ok' => false, 'status' => 403, 'disabled' => true];
    }
    $now = time();
    $db = openStatsDb();
    if (!$db) {
        return ['ok' => false, 'status' => 500, 'error' => '统计数据库不可用'];
    }
    // 快速只读节流检查，避免每次 top 都开启写事务
    $lastPre = (int)metaGet($db, 'last_merge_at');
    if ($now - $lastPre < MERGE_INTERVAL_SEC) {
        $db->close();
        return ['ok' => false, 'status' => 429, 'throttled' => true,
            'remain' => MERGE_INTERVAL_SEC - ($now - $lastPre), 'lastMergeAt' => $lastPre];
    }
    try {
        $db->exec('BEGIN IMMEDIATE');
        $last = (int)metaGet($db, 'last_merge_at');
        if ($now - $last < MERGE_INTERVAL_SEC) {
            $db->exec('COMMIT');
            return ['ok' => false, 'status' => 429, 'throttled' => true,
                'remain' => MERGE_INTERVAL_SEC - ($now - $last), 'lastMergeAt' => $last];
        }
        $selfBase = basename($GLOBALS['STATS_DB']);
        $files = glob($GLOBALS['DATA_DIR'] . DIRECTORY_SEPARATOR . '*_sxyh_visits.sqlite') ?: [];
        $defaultDb = $GLOBALS['DATA_DIR'] . DIRECTORY_SEPARATOR . 'sxyh_visits.sqlite';
        if (is_file($defaultDb)) {
            $files[] = $defaultDb;
        }
        sort($files, SORT_STRING);
        $sources = 0;
        $remoteRows = 0;
        $skipped = [];
        $groups = []; // 规范化 server_id => [url => [name,count,last]]，回环别名归入同一分区
        foreach ($files as $file) {
            $base = basename($file);
            if ($base === $selfBase
                || !preg_match('/^(?:([a-z0-9][a-z0-9.-]{0,119})_)?sxyh_visits\.sqlite$/i', $base, $m)) {
                continue;
            }
            $sid = isset($m[1]) && $m[1] !== '' ? normalizeServerId($m[1]) : 'localhost';
            if (!is_file($file) || !is_readable($file)) {
                continue;
            }
            if (filesize($file) > 20 * 1024 * 1024) {
                $skipped[] = $sid . ':too-large';
                continue;
            }
            try {
                $ext = new SQLite3($file, SQLITE3_OPEN_READONLY);
                $ext->busyTimeout(1000);
                if ($ext->querySingle('PRAGMA quick_check') !== 'ok'
                    || $ext->querySingle("SELECT type FROM sqlite_master WHERE name='meta'") !== 'table'
                    || $ext->querySingle("SELECT type FROM sqlite_master WHERE name='visits_local'") !== 'table') {
                    $skipped[] = $sid . ':invalid-schema';
                    $ext->close();
                    continue;
                }
                $extMeta = [];
                $mr = $ext->query('SELECT k,v FROM meta');
                while ($mr && ($row = $mr->fetchArray(SQLITE3_ASSOC))) {
                    $extMeta[(string)$row['k']] = (string)$row['v'];
                }
                $extSid = normalizeServerId((string)($extMeta['server_id'] ?? ''));
                if (($extMeta['app'] ?? '') !== 'sxyh' || ($extMeta['schema_version'] ?? '') !== '1'
                    || $extSid === '' || $extSid !== $sid) {
                    $skipped[] = $sid . ':not-sxyh';
                    $ext->close();
                    continue;
                }
                $rows = [];
                $qr = $ext->query('SELECT url,name,count,last FROM visits_local WHERE count>0 LIMIT 20000');
                while ($qr && ($row = $qr->fetchArray(SQLITE3_ASSOC))) {
                    $u = (string)$row['url'];
                    $c = (int)$row['count'];
                    if ($u === '' || strlen($u) > 1000 || $c <= 0) {
                        continue;
                    }
                    $rows[] = [$u, (string)$row['name'], $c, (string)$row['last']];
                }
                $ext->close();
            } catch (Throwable $e) {
                $skipped[] = $sid . ':unreadable';
                continue;
            }
            foreach ($rows as $r) {
                if (!isset($groups[$sid][$r[0]])) {
                    $groups[$sid][$r[0]] = ['name' => $r[1], 'count' => 0, 'last' => ''];
                }
                $groups[$sid][$r[0]]['count'] += $r[2];
                if ($r[3] >= $groups[$sid][$r[0]]['last']) {
                    $groups[$sid][$r[0]]['last'] = $r[3];
                    if ($r[1] !== '') {
                        $groups[$sid][$r[0]]['name'] = $r[1];
                    }
                }
            }
            $sources++;
            $remoteRows += count($rows);
        }
        // 清理规范化后同属某个 server_id 的旧分区（如旧版 127.0.0.1 分区），避免重复计数
        $oldSids = [];
        $sr = $db->query('SELECT DISTINCT server_id FROM visits_remote');
        while ($sr && ($row = $sr->fetchArray(SQLITE3_ASSOC))) {
            $oldSids[] = (string)$row['server_id'];
        }
        $del = $db->prepare('DELETE FROM visits_remote WHERE server_id=:s');
        $ins = $db->prepare('INSERT OR REPLACE INTO visits_remote(server_id,url,name,count,last,merged_at) '
            . 'VALUES(:s,:u,:n,:c,:l,:m)');
        $mergedAt = date('c', $now);
        foreach ($groups as $sid => $byUrl) {
            foreach ($oldSids as $oldSid) {
                if ($oldSid === $sid || normalizeServerId($oldSid) === $sid) {
                    $del->bindValue(':s', $oldSid, SQLITE3_TEXT);
                    $del->execute();
                }
            }
            foreach ($byUrl as $u => $it) {
                $ins->bindValue(':s', $sid, SQLITE3_TEXT);
                $ins->bindValue(':u', $u, SQLITE3_TEXT);
                $ins->bindValue(':n', $it['name'], SQLITE3_TEXT);
                $ins->bindValue(':c', $it['count'], SQLITE3_INTEGER);
                $ins->bindValue(':l', $it['last'], SQLITE3_TEXT);
                $ins->bindValue(':m', $mergedAt, SQLITE3_TEXT);
                $ins->execute();
            }
        }
        // 全量重算合计：本机 + 各来源分区按 url 汇总，幂等
        $agg = [];
        $collect = function (string $sql) use ($db, &$agg): void {
            $res = $db->query($sql);
            while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) {
                $u = (string)$row['url'];
                $c = (int)$row['count'];
                if ($u === '' || $c <= 0) {
                    continue;
                }
                $last = (string)$row['last'];
                if (!isset($agg[$u])) {
                    $agg[$u] = ['name' => (string)$row['name'], 'count' => 0, 'last' => ''];
                }
                $agg[$u]['count'] += $c;
                if ($last >= $agg[$u]['last']) {
                    $agg[$u]['last'] = $last;
                    if ((string)$row['name'] !== '') {
                        $agg[$u]['name'] = (string)$row['name'];
                    }
                }
            }
        };
        $collect('SELECT url,name,count,last FROM visits_local WHERE count>0');
        $collect('SELECT url,name,count,last FROM visits_remote WHERE count>0');
        $db->exec('DELETE FROM visits_total');
        $insTotal = $db->prepare('INSERT INTO visits_total(url,name,count,last) VALUES(:u,:n,:c,:l)');
        foreach ($agg as $u => $it) {
            $insTotal->bindValue(':u', $u, SQLITE3_TEXT);
            $insTotal->bindValue(':n', $it['name'], SQLITE3_TEXT);
            $insTotal->bindValue(':c', $it['count'], SQLITE3_INTEGER);
            $insTotal->bindValue(':l', $it['last'], SQLITE3_TEXT);
            $insTotal->execute();
        }
        $up = $db->prepare('INSERT OR REPLACE INTO meta(k,v) VALUES(:k,:v)');
        $up->bindValue(':k', 'last_merge_at', SQLITE3_TEXT);
        $up->bindValue(':v', (string)$now, SQLITE3_TEXT);
        $up->execute();
        $up->bindValue(':k', 'last_merge_summary', SQLITE3_TEXT);
        $up->bindValue(':v', json_encode(['sources' => $sources, 'remoteRows' => $remoteRows,
            'total' => count($agg), 'skipped' => $skipped], JSON_UNESCAPED_UNICODE), SQLITE3_TEXT);
        $up->execute();
        $db->exec('COMMIT');
        return ['ok' => true, 'status' => 200, 'sources' => $sources, 'remoteRows' => $remoteRows,
            'total' => count($agg), 'skipped' => $skipped, 'lastMergeAt' => $now];
    } catch (Throwable $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignore) {}
        return ['ok' => false, 'status' => 500, 'error' => '合并失败：数据库错误'];
    } finally {
        $db->close();
    }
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
$VALID = ['check', 'get', 'save', 'hit', 'top', 'localstate', 'hash', 'savewallpaper', 'wallpapers', 'authcheck', 'authlogin', 'authlogout'];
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
        'serverId' => $SERVER_ID_EFF,
        'saveConfigured' => saveConfigured(),
        'stats' => statsReady(),
        'hash' => true,
        'wallpaper' => true,
        'php' => PHP_VERSION,
        // 访问密码门：enabled=是否启用；authorized=当前是否已通过验证
        'accessEnabled' => accessEnabled(),
        'accessAuthorized' => accessEnabled() ? accessAuthorized() : true,
        'accessDays' => accessDays(),
        // get：支持受控只读接口（配合 Web 服务器层禁止 data/ 直读）
        'get' => true,
    ]);
}

/**
 * get：受控只读数据源接口（配合 .htaccess 禁止远程直接访问 data/ 目录）。
 *
 * 为什么需要它：Web 服务器层禁止 data/*.md 后，前端 fetch('data/xxx.md') 会被 403，
 * 但 PHP 通过文件系统函数读取不受 HTTP 访问规则影响，因此由本接口作为唯一读取通道。
 * 与 save 共用 $ALLOWED 白名单，只返回纯文本，从不写入、不接受路径中的目录成分。
 * 本接口在下方「统一 401 拦截」之前处理，因此在此显式做同样的访问门校验，
 * 避免有人绕过前端访问门直接读到数据文件。
 */
if ($action === 'get') {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
        respond(405, ['ok' => false, 'error' => '仅支持 GET']);
    }
    if (accessEnabled() && !accessAuthorized()) {
        respond(401, ['ok' => false, 'needAuth' => true, 'error' => '需要访问密码']);
    }
    if (!rateLimit('get', 120, 60)) {
        respond(429, ['ok' => false, 'error' => '请求过于频繁，请稍后再试']);
    }
    $name = isset($_GET['file']) ? (string)$_GET['file'] : '';
    if (!in_array($name, $ALLOWED, true)) {
        respond(400, ['ok' => false, 'error' => '不允许读取该文件']);
    }
    $path = $DATA_DIR . DIRECTORY_SEPARATOR . $name . '.md';
    $real = realpath($path);
    $dataReal = realpath($DATA_DIR);
    if ($real === false || $dataReal === false || dirname($real) !== $dataReal || !is_file($real)) {
        respond(404, ['ok' => false, 'error' => '数据文件不存在']);
    }
    $content = (string)@file_get_contents($real);
    // 覆盖文件开头统一的 application/json 头；no-store / nosniff 已全局设置。
    // 声明本接口允许读取的文件集合：前端据此只请求受支持的文件，
    // 避免旧版 api.php（白名单缺 todolist）收到 400 而在控制台报错。
    header('X-Navpage-Files: ' . implode(',', $ALLOWED));
    header('Content-Type: text/plain; charset=utf-8');
    http_response_code(200);
    echo $content;
    exit;
}

/**
 * authcheck：查询访问密码门状态（是否启用 / 当前是否已验证）。
 * 该接口本身无需鉴权，否则前端无法判断是否该弹登录框。
 */
if ($action === 'authcheck') {
    respond(200, [
        'ok' => true,
        'enabled' => accessEnabled(),
        'authorized' => accessEnabled() ? accessAuthorized() : true,
        'days' => accessDays(),
        'locked' => accessEnabled() && authLockRemain() > 0,
        'remain' => accessEnabled() ? authLockRemain() : 0,
    ]);
}

/**
 * authlogin：校验访问密码（与保存密码相同），通过则签发访问令牌 Cookie。
 * 令牌为 HMAC(密码哈希, 到期时间)，服务端状态写入 data/.access_state.json，
 * 这样管理员改密码哈希后旧令牌自动失效，且 Cookie 不含任何密码明文。
 */
if ($action === 'authlogin') {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        respond(405, ['ok' => false, 'error' => '仅支持 POST']);
    }
    if (!sameOriginAllowed()) {
        respond(403, ['ok' => false, 'error' => '拒绝跨站请求']);
    }
    if (!accessEnabled()) {
        respond(400, ['ok' => false, 'error' => '未启用访问密码']);
    }
    // 三次错误锁定 5 分钟：锁定期内一律拒绝（即使密码正确），返回剩余秒数供前端倒计时。
    $remain = authLockRemain();
    if ($remain > 0) {
        respond(429, ['ok' => false, 'locked' => true, 'remain' => $remain, 'error' => '密码错误次数过多，请 ' . $remain . ' 秒后重试']);
    }
    $raw = file_get_contents('php://input');
    $payload = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($payload)) {
        respond(400, ['ok' => false, 'error' => '无效的 JSON 请求体']);
    }
    $password = isset($payload['password']) ? (string)$payload['password'] : '';
    if (!passwordMatches($password, $PASSWORD_HASH)) {
        $f = authFailRecord(3, 300);
        if ($f['locked']) {
            respond(429, ['ok' => false, 'locked' => true, 'remain' => $f['remain'], 'left' => 0, 'error' => '密码错误次数过多，已锁定 5 分钟']);
        }
        respond(403, ['ok' => false, 'left' => $f['left'], 'error' => '密码错误，还可尝试 ' . $f['left'] . ' 次']);
    }
    authFailClear(); // 密码正确：清零失败计数
    $days = accessDays();
    $expire = time() + $days * 86400;
    $token = hash_hmac('sha256', (string)$expire, $PASSWORD_HASH);
    if (!is_dir($DATA_DIR) && !@mkdir($DATA_DIR, 0775, true) && !is_dir($DATA_DIR)) {
        respond(500, ['ok' => false, 'error' => '无法创建 data 目录']);
    }
    $w = writeFileSafe(accessStateFile(), json_encode(['token' => $token, 'expire' => $expire]));
    if (!$w['ok']) {
        respond(500, ['ok' => false, 'error' => '保存访问状态失败：' . $w['error']]);
    }
    $secure = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off');
    setcookie('sxyh_access', $token, [
        'expires' => $expire,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => $secure,
    ]);
    respond(200, ['ok' => true, 'days' => $days]);
}

/** authlogout：清除访问授权（删除服务端状态 + 过期 Cookie）。 */
if ($action === 'authlogout') {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        respond(405, ['ok' => false, 'error' => '仅支持 POST']);
    }
    $f = accessStateFile();
    if (is_file($f)) {
        @unlink($f);
    }
    setcookie('sxyh_access', '', [
        'expires' => time() - 3600,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    respond(200, ['ok' => true]);
}

/* ---- 访问密码门：启用后，数据接口在未授权时一律拒绝 ----
 * 放行的公开接口：check / authcheck / authlogin / authlogout（均在上方已 respond 并 exit）。
 * 其余接口（get/hash/hit/top/savewallpaper/wallpapers/save）需通过访问验证。
 */
if (accessEnabled() && !accessAuthorized()) {
    respond(401, ['ok' => false, 'needAuth' => true, 'error' => '需要访问密码']);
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
    // 仅设置 $SERVER_ID 时由后端自动合并其它服务器统计库（服务端 30 分钟节流，前端无感知）
    if (trim((string)($SERVER_ID ?? '')) !== '') {
        mergeStats();
    }
    respond(200, ['ok' => true, 'top' => readTop(), 'statsFile' => basename($GLOBALS['STATS_DB'])]);
}

/* ---- 本机回环地址共享本地状态（待办完成、节日/壁纸等本地覆盖） ---- */

/** 仅对 localhost / 127.x.x.x / [::1] 等回环主机启用；数据写入当前 serverId 的库，不同本地设备互不干扰 */
function localStateAllowed(): bool
{
    return normalizeServerId((string)($_SERVER['HTTP_HOST'] ?? '')) === 'localhost';
}

/** 允许跨回环地址共享的 localStorage 键白名单 */
function localStateKeys(): array
{
    return ['navPageSettings', 'navPageNavLocal', 'navPageSearchLocal', 'navPageMottoLocal',
        'navPageHolidaysLocal', 'navPageTodoLocal', 'navPageHttpData', 'navPageLocalVisits',
        'navPageNote', 'navPageTodoDone', 'navPageFaviconCache', 'navPageTopBaseline'];
}

if ($action === 'localstate') {
    if (!localStateAllowed()) {
        respond(403, ['ok' => false, 'error' => '仅本机回环地址启用共享状态']);
    }
    if (!sameOriginAllowed() || !rateLimit('localstate', 600, 60)) {
        respond(429, ['ok' => false, 'error' => '请求过于频繁，请稍后再试']);
    }
    $db = openStatsDb();
    if (!$db) {
        respond(200, ['ok' => true, 'shared' => false, 'state' => []]);
    }
    $db->exec('CREATE TABLE IF NOT EXISTS local_state (k TEXT PRIMARY KEY, v TEXT, ts INTEGER NOT NULL DEFAULT 0)');
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        $state = [];
        $res = $db->query('SELECT k,v,ts FROM local_state');
        while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) {
            if (in_array((string)$row['k'], localStateKeys(), true)) {
                $state[(string)$row['k']] = ['v' => $row['v'] === null ? null : (string)$row['v'],
                    'ts' => (int)$row['ts']];
            }
        }
        $db->close();
        respond(200, ['ok' => true, 'shared' => true, 'state' => $state]);
    }
    $body = json_decode((string)file_get_contents('php://input'), true);
    $k = is_array($body) ? (string)($body['k'] ?? '') : '';
    $v = is_array($body) ? ($body['v'] ?? null) : null;
    $ts = is_array($body) && isset($body['ts']) && is_numeric($body['ts']) ? (int)$body['ts'] : 0;
    $nowMs = (int)round(microtime(true) * 1000);
    if (!in_array($k, localStateKeys(), true) || $ts <= 0 || $ts > $nowMs + 60000
        || ($v !== null && (!is_string($v) || strlen($v) > 524288))) {
        $db->close();
        respond(400, ['ok' => false, 'error' => '参数不合法']);
    }
    $stmt = $db->prepare('INSERT INTO local_state(k,v,ts) VALUES(:k,:v,:t) '
        . 'ON CONFLICT(k) DO UPDATE SET v=excluded.v, ts=excluded.ts WHERE excluded.ts >= local_state.ts');
    $stmt->bindValue(':k', $k, SQLITE3_TEXT);
    if ($v === null) {
        $stmt->bindValue(':v', null, SQLITE3_NULL);
    } else {
        $stmt->bindValue(':v', $v, SQLITE3_TEXT);
    }
    $stmt->bindValue(':t', $ts, SQLITE3_INTEGER);
    $stmt->execute();
    $db->close();
    respond(200, ['ok' => true, 'ts' => $ts]);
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
