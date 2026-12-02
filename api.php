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
 * 兼容写法：api.php/check、api.php/save、api.php/hash（PATH_INFO），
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
$ALLOWED  = ['holidays', 'proverb', 'nav', 'search'];

/**
 * 保存密码哈希（不可逆）。请用同目录的 pwd.php 网页生成新的哈希后替换下方字符串。
 * 默认值为密码 sxyh 的 bcrypt 哈希（$2y$10$...）。前端编辑框仍输入明文密码即可。
 * 为兼容旧版本，也接受明文配置：若此处不是哈希格式，则按明文精确比对（不推荐，建议改为哈希）。
 */
$PASSWORD_HASH = '$2y$10$ga7qGx5rNsqFSZQzS7UD2uQcrkkw0iQCJnone7gK2LGsiIPPtsshi';

/**
 * 校验密码：优先用 password_verify 比对 bcrypt 哈希；若配置仍为明文则退回 hash_equals。
 */
function passwordMatches(string $input, string $stored): bool
{
    // 常见哈希前缀：$2y$ / $2a$ / $2b$（bcrypt）、$argon2i$ / $argon2id$（argon2）
    if (preg_match('/^\$2[aby]\$\d{2}\$/', $stored) || strpos($stored, '$argon2') === 0) {
        return password_verify($input, $stored);
    }
    return hash_equals($stored, $input); // 兼容旧明文配置
}

function respond(int $status, array $obj): void
{
    http_response_code($status);
    echo json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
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

/* ---- 解析 action：query > PATH_INFO > REQUEST_URI 末段（兼容 rewrite） ---- */
$VALID = ['check', 'save', 'hit', 'top', 'hash'];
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
    // auth 标记：告知前端本接口支持密码校验；stats 标记：支持访问统计（用于显示选项）
    // php 版本：仅 PHP 运行时存在时返回，前端据此决定是否展示 PHP 版本徽章
    respond(200, ['ok' => true, 'auth' => true, 'stats' => statsReady(), 'hash' => true, 'php' => PHP_VERSION]);
}

if ($action === 'hash') {
    // 生成保存密码的 bcrypt 哈希，供网页端粘贴到 $PASSWORD_HASH 使用。
    // 该接口不泄露任何已有密码，仅对提交的字符串做单向哈希；无需鉴权。
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        respond(405, ['ok' => false, 'error' => '仅支持 POST']);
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

if ($action === 'top') {
    respond(200, ['ok' => true, 'top' => readTop()]);
}

if ($action === 'hit') {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        respond(405, ['ok' => false, 'error' => '仅支持 POST']);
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
    recordHit($url, $name);
    respond(200, ['ok' => true]);
}

if ($action !== 'save') {
    respond(404, ['ok' => false, 'error' => '未知操作']);
}

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    respond(405, ['ok' => false, 'error' => '仅支持 POST']);
}

$raw = file_get_contents('php://input');
$payload = json_decode($raw === false ? '' : $raw, true);
if (!is_array($payload)) {
    respond(400, ['ok' => false, 'error' => '无效的 JSON 请求体']);
}

/* ---- 密码校验：不匹配一律拒绝写入 ---- */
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
$tmp    = $target . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));

if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
    respond(500, ['ok' => false, 'error' => '写入临时文件失败，请检查 data/ 目录权限']);
}
if (!@rename($tmp, $target)) {
    @unlink($tmp);
    respond(500, ['ok' => false, 'error' => '替换 md 文件失败，请检查 data/ 目录权限']);
}

respond(200, [
    'ok'    => true,
    'file'  => $name . '.md',
    'bytes' => strlen($content),
]);
