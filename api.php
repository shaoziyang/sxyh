<?php
/**
 * 轻量 md 在线保存接口（替代 server.py），适配常见 PHP 服务器环境：
 *   - PHP 内置服务器：php -S 127.0.0.1:8000
 *   - Apache / Nginx + PHP-FPM / 各类虚拟主机
 *
 * 接口：
 *   GET  api.php?action=check           -> {"ok":true}（不需密码，仅探测能力）
 *   POST api.php?action=save            body: {"file":"nav","content":"...","password":"..."}
 * 兼容写法：api.php/check、api.php/save（PATH_INFO），
 *          以及被 rewrite 到本文件的 /api/check、/api/save。
 *
 * 安全：仅允许白名单文件名，写入 data/ 目录；临时文件 + 原子重命名，避免半截写入；
 *       保存必须匹配密码，防止未授权修改。
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$BASE_DIR = __DIR__;
$DATA_DIR = $BASE_DIR . DIRECTORY_SEPARATOR . 'data';
$ALLOWED  = ['holidays', 'proverb', 'nav', 'search'];

/** 保存密码：修改此处即可更换（前端编辑框需同步输入）。 */
$SAVE_PASSWORD = 'sxyh';

function respond(int $status, array $obj): void
{
    http_response_code($status);
    echo json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/* ---- 解析 action：query > PATH_INFO > REQUEST_URI 末段（兼容 rewrite） ---- */
$action = isset($_GET['action']) ? (string)$_GET['action'] : '';
if ($action === '' && isset($_SERVER['PATH_INFO'])) {
    $p = trim((string)$_SERVER['PATH_INFO'], '/');
    if ($p === 'check' || $p === 'save') {
        $action = $p;
    }
}
if ($action === '') {
    $uriPath = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?');
    $base = basename((string)$uriPath);
    if ($base === 'check' || $base === 'save') {
        $action = $base;
    }
}

if ($action === 'check') {
    // auth 标记：告知前端本接口支持密码校验，避免被无密码的旧端点绕过
    respond(200, ['ok' => true, 'auth' => true]);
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
if (!hash_equals($SAVE_PASSWORD, $password)) {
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
