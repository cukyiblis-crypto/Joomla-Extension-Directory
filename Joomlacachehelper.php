<?php
declare(strict_types=1);

/* ============================================================
   MODERN SINGLE-FILE PHP FILE MANAGER
   - Unrestricted navigation (can browse entire filesystem)
   - Starts at PWD (script's own directory)
   - Anti-delete security: soft-delete + protected files + typed confirm
   ============================================================ */

// ==================== CONFIG ====================
const FM_PASSWORD        = '@Cuanbanget04';   // plain OR bcrypt hash
const FM_ROOT            = __DIR__;          // PWD — starting dir + trash lives here

// '/'  = unrestricted (browse entire filesystem)
// Or list specific roots: [__DIR__, '/home/user', '/var/www']
const FM_ALLOWED_ROOTS   = ['/'];

const FM_TRASH           = '.trash';
const FM_MAX_UPLOAD      = 104857600;        // 100 MB
const FM_SESSION_TIMEOUT = 3600;             // 1 hour
const FM_EDIT_MAX_BYTES  = 5242880;          // 5 MB

define('FM_PROTECTED', ['.user.ini', '.env', FM_TRASH]);

const FM_BLOCKED_UPLOAD = ['php3','php4','php5','php7','phar','phps','exe','sh',
    'bat','cmd','com','cgi','pl','py','jsp','asp','aspx','msi','dll','so','vbs','scr'];
const FM_BLOCKED_EDIT   = ['phar','exe','sh','bat','cmd','com','cgi','pl','py'];

// ==================== BOOT ====================
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

session_set_cookie_params([
    'lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

if (!empty($_SESSION['auth']) && (time() - ($_SESSION['last'] ?? 0)) > FM_SESSION_TIMEOUT) {
    $_SESSION = []; session_destroy(); session_start();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
if (!empty($_SESSION['auth'])) $_SESSION['last'] = time();

// ==================== HELPERS ====================
function jsonOut(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data); exit;
}

function protectedNames(): array {
    static $n = null;
    if ($n === null) { $n = FM_PROTECTED; $n[] = basename(__FILE__); }
    return $n;
}

function primaryRoot(): string {
    $r = realpath(FM_ROOT);
    return $r !== false ? rtrim($r, DIRECTORY_SEPARATOR) : rtrim(FM_ROOT, DIRECTORY_SEPARATOR);
}

function allowedRoots(): array {
    static $roots = null;
    if ($roots !== null) return $roots;
    $roots = [];
    foreach (FM_ALLOWED_ROOTS as $r) {
        // Special: '/' or '\' means UNRESTRICTED (cross-platform)
        if ($r === '/' || $r === '\\') { $roots[] = '*'; continue; }
        $real = @realpath($r);
        if ($real !== false) $roots[] = rtrim($real, DIRECTORY_SEPARATOR);
    }
    return $roots;
}

function isInsideAnyRoot(string $abs): bool {
    if ($abs === '') return false;
    $real = @realpath($abs);
    if ($real === false) {
        $parent = @realpath(dirname($abs));
        if ($parent === false) return false;
        $real = rtrim($parent, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($abs);
    }
    $real = rtrim($real, DIRECTORY_SEPARATOR);
    if ($real === '') $real = DIRECTORY_SEPARATOR;
    foreach (allowedRoots() as $root) {
        if ($root === '*') return true;
        $root = rtrim($root, DIRECTORY_SEPARATOR);
        if ($root === '') $root = DIRECTORY_SEPARATOR;
        if ($real === $root) return true;
        if ($root === DIRECTORY_SEPARATOR) return true;
        if (strpos($real, $root . DIRECTORY_SEPARATOR) === 0) return true;
    }
    return false;
}

function isProtectedAbs(string $abs): bool {
    foreach (explode(DIRECTORY_SEPARATOR, $abs) as $seg) {
        if ($seg === '') continue;
        if (in_array($seg, protectedNames(), true)) return true;
    }
    return false;
}

function isOurTrashAbs(string $abs): bool {
    $trashRoot = primaryRoot() . DIRECTORY_SEPARATOR . FM_TRASH;
    $abs = rtrim($abs, DIRECTORY_SEPARATOR);
    return $abs === $trashRoot || strpos($abs, $trashRoot . DIRECTORY_SEPARATOR) === 0;
}

function extOf(string $n): string { return strtolower(pathinfo($n, PATHINFO_EXTENSION)); }

function isValidName(string $name): bool {
    if ($name === '' || $name === '.' || $name === '..') return false;
    if (strpbrk($name, "/\\\0") !== false) return false;
    if (in_array($name, protectedNames(), true)) return false;
    return true;
}

function requireAuth(): void {
    if (empty($_SESSION['auth'])) jsonOut(['error' => 'Unauthorized'], 401);
}

function requireCsrf(): void {
    $t = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($t) || !hash_equals($_SESSION['csrf'] ?? '', $t))
        jsonOut(['error' => 'Invalid CSRF token'], 403);
}

function ensureTrashDir(): string {
    $t = primaryRoot() . DIRECTORY_SEPARATOR . FM_TRASH;
    if (!is_dir($t)) @mkdir($t, 0755, true);
    $ht = $t . DIRECTORY_SEPARATOR . '.htaccess';
    if (!file_exists($ht)) @file_put_contents($ht, "Require all denied\nDeny from all\n");
    return $t;
}

function rrmdir(string $dir): bool {
    if (is_link($dir) || is_file($dir)) return @unlink($dir);
    if (!is_dir($dir)) return false;
    foreach (@scandir($dir) ?: [] as $it) {
        if ($it === '.' || $it === '..') continue;
        rrmdir($dir . DIRECTORY_SEPARATOR . $it);
    }
    return @rmdir($dir);
}

function checkPassword(string $input): bool {
    $s = FM_PASSWORD;
    if ($s !== '' && $s[0] === '$') return password_verify($input, $s);
    return hash_equals($s, $input);
}

function resolvePath(string $input, string $clientCwd, bool $mustBeDir = false): ?string {
    $input = trim($input);
    if ($input === '') return null;
    if (strpos($input, "\0") !== false) return null;

    $isAbs = ($input[0] === '/' || $input[0] === '\\' || preg_match('#^[A-Za-z]:[/\\\\]#', $input));
    if ($isAbs) {
        $target = $input;
    } else {
        $base = $clientCwd !== '' ? $clientCwd : primaryRoot();
        $target = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $input;
    }

    $real = @realpath($target);
    if ($real === false) return null;
    if (!isInsideAnyRoot($real)) return null;
    if (isOurTrashAbs($real)) return null;
    if ($mustBeDir && !is_dir($real)) return null;
    return $real;
}

function addToZip(ZipArchive $zip, string $dir, string $prefix): void {
    foreach (@scandir($dir) ?: [] as $it) {
        if ($it === '.' || $it === '..') continue;
        $p = $dir . DIRECTORY_SEPARATOR . $it;
        if (isOurTrashAbs($p)) continue;
        $r = $prefix . '/' . $it;
        if (is_dir($p) && !is_link($p)) { $zip->addEmptyDir($r); addToZip($zip, $p, $r); }
        else { $zip->addFile($p, $r); }
    }
}

// ==================== ROUTER ====================
$action = $_GET['action'] ?? '';
if ($action !== '') { handleAction($action); exit; }

function handleAction(string $action): void {
    switch ($action) {

        case 'login':
            $pass = (string)($_POST['password'] ?? '');
            if (checkPassword($pass)) {
                session_regenerate_id(true);
                $_SESSION['auth'] = true; $_SESSION['last'] = time();
                jsonOut(['ok' => true]);
            }
            usleep(400000);
            jsonOut(['error' => 'Invalid password'], 401);

        case 'logout':
            $_SESSION = []; session_destroy(); jsonOut(['ok' => true]);

        case 'me':
            jsonOut([
                'auth' => !empty($_SESSION['auth']),
                'csrf' => $_SESSION['csrf'] ?? '',
                'root' => primaryRoot(),
                'roots' => allowedRoots(),
            ]);

        case 'list':
            requireAuth();
            $input = (string)($_GET['path'] ?? '');
            $clientCwd = (string)($_GET['cwd'] ?? '');

            if ($input === '' && $clientCwd === '') {
                $cwd = primaryRoot(); // start at PWD
            } elseif ($input === '') {
                $cwd = resolvePath($clientCwd, '', true);
                if ($cwd === null) jsonOut(['error' => 'Cannot access that path — it may not exist or PHP lacks permission'], 404);
            } else {
                $cwd = resolvePath($input, $clientCwd, true);
                if ($cwd === null) jsonOut(['error' => 'Cannot access that path — it may not exist or PHP lacks permission'], 404);
            }

            if (!is_dir($cwd)) jsonOut(['error' => 'Not a directory'], 400);
            if (!is_readable($cwd)) jsonOut(['error' => 'Permission denied (not readable)'], 403);

            $showHidden = !empty($_GET['hidden']);
            $items = [];
            foreach (@scandir($cwd) ?: [] as $f) {
                if ($f === '.' || $f === '..') continue;
                $abs = $cwd . DIRECTORY_SEPARATOR . $f;
                if (isOurTrashAbs($abs)) continue;
                if (!$showHidden && $f[0] === '.') continue;
                $isDir = @is_dir($abs) && !@is_link($abs);
                $items[] = [
                    'name'      => $f,
                    'path'      => $abs,
                    'dir'       => $isDir,
                    'size'      => $isDir ? null : (@is_file($abs) ? @filesize($abs) : null),
                    'mtime'     => @filemtime($abs) ?: 0,
                    'protected' => isProtectedAbs($abs),
                ];
            }
            usort($items, fn($a, $b) => $a['dir'] !== $b['dir'] ? ($a['dir'] ? -1 : 1) : strcasecmp($a['name'], $b['name']));

            $parent = dirname($cwd);
            $parentOk = $parent !== $cwd && @is_dir($parent) && isInsideAnyRoot($parent) && !isOurTrashAbs($parent);

            jsonOut([
                'ok' => true,
                'cwd' => $cwd,
                'parent' => $parentOk ? $parent : null,
                'items' => $items,
                'roots' => allowedRoots(),
            ]);

        case 'upload':
            requireAuth(); requireCsrf();
            $cwd = resolvePath((string)($_POST['cwd'] ?? ''), '', true);
            if ($cwd === null) jsonOut(['error' => 'Invalid directory'], 400);
            if (empty($_FILES['files'])) jsonOut(['error' => 'No files uploaded'], 400);

            $F = $_FILES['files'];
            $names = is_array($F['name']) ? $F['name'] : [$F['name']];
            $results = [];
            foreach ($names as $i => $origName) {
                $name = basename((string)$origName);
                $err  = is_array($F['error']) ? $F['error'][$i] : $F['error'];
                $tmp  = is_array($F['tmp_name']) ? $F['tmp_name'][$i] : $F['tmp_name'];
                $size = is_array($F['size']) ? $F['size'][$i] : $F['size'];

                if ($err !== UPLOAD_ERR_OK)     { $results[] = ['name'=>$name,'ok'=>false,'msg'=>'Upload error #'.$err]; continue; }
                if (!isValidName($name))        { $results[] = ['name'=>$name,'ok'=>false,'msg'=>'Invalid name']; continue; }
                if ($size > FM_MAX_UPLOAD)      { $results[] = ['name'=>$name,'ok'=>false,'msg'=>'Too large']; continue; }
                if (in_array(extOf($name), FM_BLOCKED_UPLOAD, true)) { $results[] = ['name'=>$name,'ok'=>false,'msg'=>'Extension blocked']; continue; }

                $target = $cwd . DIRECTORY_SEPARATOR . $name;
                if (!isInsideAnyRoot($target) || isOurTrashAbs($target)) { $results[] = ['name'=>$name,'ok'=>false,'msg'=>'Invalid target']; continue; }
                if (file_exists($target))       { $results[] = ['name'=>$name,'ok'=>false,'msg'=>'Already exists']; continue; }
                if (!is_uploaded_file($tmp))    { $results[] = ['name'=>$name,'ok'=>false,'msg'=>'Invalid upload']; continue; }

                if (@move_uploaded_file($tmp, $target)) $results[] = ['name'=>$name,'ok'=>true];
                else $results[] = ['name'=>$name,'ok'=>false,'msg'=>'Move failed'];
            }
            jsonOut(['ok' => true, 'results' => $results]);

        case 'mkdir':
            requireAuth(); requireCsrf();
            $cwd = resolvePath((string)($_POST['cwd'] ?? ''), '', true);
            if ($cwd === null) jsonOut(['error' => 'Invalid directory'], 400);
            $name = trim((string)($_POST['name'] ?? ''));
            if (!isValidName($name)) jsonOut(['error' => 'Invalid name'], 400);
            $target = $cwd . DIRECTORY_SEPARATOR . $name;
            if (!isInsideAnyRoot($target)) jsonOut(['error' => 'Invalid target'], 400);
            if (file_exists($target)) jsonOut(['error' => 'Already exists'], 409);
            if (!@mkdir($target, 0755)) jsonOut(['error' => 'Create failed'], 500);
            jsonOut(['ok' => true]);

        case 'rename':
            requireAuth(); requireCsrf();
            $src = resolvePath((string)($_POST['path'] ?? ''), '', false);
            if ($src === null) jsonOut(['error' => 'Invalid path'], 400);
            if (isProtectedAbs($src)) jsonOut(['error' => 'Protected — cannot rename'], 403);
            if (isOurTrashAbs($src)) jsonOut(['error' => 'Access denied'], 403);
            $newName = trim((string)($_POST['name'] ?? ''));
            if (!isValidName($newName)) jsonOut(['error' => 'Invalid name'], 400);
            $target = dirname($src) . DIRECTORY_SEPARATOR . $newName;
            if (!isInsideAnyRoot($target)) jsonOut(['error' => 'Invalid target'], 400);
            if (file_exists($target)) jsonOut(['error' => 'Already exists'], 409);
            if (!@rename($src, $target)) jsonOut(['error' => 'Rename failed'], 500);
            jsonOut(['ok' => true]);

        case 'delete': // SOFT DELETE → trash
            requireAuth(); requireCsrf();
            $src = resolvePath((string)($_POST['path'] ?? ''), '', false);
            if ($src === null) jsonOut(['error' => 'Invalid path'], 400);
            if ($src === primaryRoot()) jsonOut(['error' => 'Cannot delete primary root'], 403);
            if (isProtectedAbs($src)) jsonOut(['error' => 'Protected — cannot delete'], 403);
            if (isOurTrashAbs($src))  jsonOut(['error' => 'Access denied'], 403);

            $trash = ensureTrashDir();
            $id = date('Ymd_His') . '_' . bin2hex(random_bytes(3));
            $itemDir = $trash . DIRECTORY_SEPARATOR . $id;
            if (!@mkdir($itemDir, 0755)) jsonOut(['error' => 'Trash create failed'], 500);

            $name = basename($src);
            $isDir = is_dir($src) && !is_link($src);
            $size = $isDir ? null : @filesize($src);
            $dest = $itemDir . DIRECTORY_SEPARATOR . $name;

            if (!@rename($src, $dest)) jsonOut(['error' => 'Move to trash failed (permission?)'], 500);
            file_put_contents($itemDir . DIRECTORY_SEPARATOR . 'meta.json', json_encode([
                'id' => $id, 'name' => $name, 'original' => $src,
                'type' => $isDir ? 'dir' : 'file', 'size' => $size,
                'deleted_at' => date('Y-m-d H:i:s'),
            ]));
            jsonOut(['ok' => true, 'id' => $id]);

        case 'trash':
            requireAuth();
            $trash = ensureTrashDir();
            $items = [];
            foreach (@scandir($trash) ?: [] as $f) {
                if ($f === '.' || $f === '..' || $f[0] === '.') continue;
                $metaFile = $trash . DIRECTORY_SEPARATOR . $f . DIRECTORY_SEPARATOR . 'meta.json';
                if (!is_file($metaFile)) continue;
                $m = json_decode((string)@file_get_contents($metaFile), true);
                if (is_array($m) && isset($m['id'])) $items[] = $m;
            }
            usort($items, fn($a, $b) => strcmp((string)($b['deleted_at'] ?? ''), (string)($a['deleted_at'] ?? '')));
            jsonOut(['ok' => true, 'items' => $items]);

        case 'restore':
            requireAuth(); requireCsrf();
            $id = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($_POST['id'] ?? ''));
            if (!$id) jsonOut(['error' => 'Invalid id'], 400);
            $trash = ensureTrashDir();
            $itemDir = $trash . DIRECTORY_SEPARATOR . $id;
            $metaFile = $itemDir . DIRECTORY_SEPARATOR . 'meta.json';
            if (!is_dir($itemDir) || !is_file($metaFile)) jsonOut(['error' => 'Not found'], 404);
            $meta = json_decode((string)@file_get_contents($metaFile), true);
            if (!is_array($meta)) jsonOut(['error' => 'Corrupt metadata'], 500);

            $name = (string)($meta['name'] ?? '');
            $src = $itemDir . DIRECTORY_SEPARATOR . $name;
            if ($name === '' || !file_exists($src)) jsonOut(['error' => 'Trash file missing'], 404);

            $orig = (string)($meta['original'] ?? '');
            $parentDir = $orig !== '' ? dirname($orig) : '';
            $canRestore = $parentDir !== '' && is_dir($parentDir) && isInsideAnyRoot($parentDir) && !isOurTrashAbs($parentDir);
            $restoreDir = $canRestore ? $parentDir : primaryRoot();

            $dest = $restoreDir . DIRECTORY_SEPARATOR . $name;
            $i = 1;
            while (file_exists($dest)) {
                $pi = pathinfo($name);
                $base = $pi['filename'] ?? $name;
                $ext = isset($pi['extension']) ? '.' . $pi['extension'] : '';
                $dest = $restoreDir . DIRECTORY_SEPARATOR . $base . " (restored $i)" . $ext;
                $i++;
            }
            if (!@rename($src, $dest)) jsonOut(['error' => 'Restore failed'], 500);
            @unlink($metaFile);
            @rmdir($itemDir);
            jsonOut(['ok' => true]);

        case 'purge':
            requireAuth(); requireCsrf();
            $id = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($_POST['id'] ?? ''));
            if (!$id) jsonOut(['error' => 'Invalid id'], 400);
            if (($_POST['confirm'] ?? '') !== 'DELETE') jsonOut(['error' => 'Type DELETE to confirm'], 400);
            $trash = ensureTrashDir();
            $itemDir = $trash . DIRECTORY_SEPARATOR . $id;
            if (!is_dir($itemDir)) jsonOut(['error' => 'Not found'], 404);
            if (!rrmdir($itemDir)) jsonOut(['error' => 'Purge failed'], 500);
            jsonOut(['ok' => true]);

        case 'edit_get':
            requireAuth();
            $path = resolvePath((string)($_GET['path'] ?? ''), '', false);
            if ($path === null || !is_file($path)) jsonOut(['error' => 'Not found'], 404);
            if (isProtectedAbs($path)) jsonOut(['error' => 'Protected'], 403);
            if (isOurTrashAbs($path))  jsonOut(['error' => 'Access denied'], 403);
            if (in_array(extOf($path), FM_BLOCKED_EDIT, true)) jsonOut(['error' => 'This file cannot be edited'], 403);
            if (@filesize($path) > FM_EDIT_MAX_BYTES) jsonOut(['error' => 'File too large'], 400);
            $content = @file_get_contents($path);
            if ($content === false) jsonOut(['error' => 'Read failed (permission?)'], 500);
            if (strpos($content, "\0") !== false) jsonOut(['error' => 'Binary file'], 400);
            jsonOut(['ok' => true, 'content' => $content, 'path' => $path]);

        case 'edit_save':
            requireAuth(); requireCsrf();
            $path = resolvePath((string)($_POST['path'] ?? ''), '', false);
            if ($path === null) jsonOut(['error' => 'Invalid path'], 400);
            if (isProtectedAbs($path)) jsonOut(['error' => 'Protected'], 403);
            if (isOurTrashAbs($path))  jsonOut(['error' => 'Access denied'], 403);
            if (in_array(extOf($path), FM_BLOCKED_EDIT, true)) jsonOut(['error' => 'This file cannot be edited'], 403);
            $content = (string)($_POST['content'] ?? '');
            if (@file_put_contents($path, $content, LOCK_EX) === false) jsonOut(['error' => 'Write failed (permission?)'], 500);
            jsonOut(['ok' => true]);

        case 'download':
            requireAuth();
            $path = resolvePath((string)($_GET['path'] ?? ''), '', false);
            if ($path === null || !is_file($path)) { http_response_code(404); exit('Not found'); }
            if (isOurTrashAbs($path)) { http_response_code(403); exit('Denied'); }
            if (!is_readable($path)) { http_response_code(403); exit('Permission denied'); }
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . str_replace('"', '', basename($path)) . '"');
            header('Content-Length: ' . filesize($path));
            header('Cache-Control: no-store');
            readfile($path);
            exit;

        case 'view':
            requireAuth();
            $path = resolvePath((string)($_GET['path'] ?? ''), '', false);
            if ($path === null || !is_file($path)) { http_response_code(404); exit('Not found'); }
            if (isOurTrashAbs($path)) { http_response_code(403); exit('Denied'); }
            $mimes = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png',
                'gif'=>'image/gif','webp'=>'image/webp','bmp'=>'image/bmp','ico'=>'image/x-icon'];
            $ext = extOf($path);
            if (!isset($mimes[$ext])) { http_response_code(400); exit('Preview not supported'); }
            header('Content-Type: ' . $mimes[$ext]);
            header('Content-Length: ' . filesize($path));
            header('Cache-Control: no-store');
            readfile($path);
            exit;

        case 'zip':
            requireAuth();
            if (!class_exists('ZipArchive')) jsonOut(['error' => 'Zip not available'], 501);
            $path = resolvePath((string)($_GET['path'] ?? ''), '', false);
            if ($path === null || !is_dir($path)) { http_response_code(404); exit('Not found'); }
            if (isOurTrashAbs($path)) { http_response_code(403); exit('Denied'); }
            $tmp = tempnam(sys_get_temp_dir(), 'fmzip_');
            if ($tmp === false) { http_response_code(500); exit('Temp fail'); }
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { @unlink($tmp); http_response_code(500); exit('Zip fail'); }
            $rootName = basename($path) ?: 'root';
            addToZip($zip, $path, $rootName);
            $zip->close();
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $rootName . '.zip"');
            header('Content-Length: ' . filesize($tmp));
            readfile($tmp);
            @unlink($tmp);
            exit;

        default:
            jsonOut(['error' => 'Unknown action'], 404);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>File Manager</title>
<style>
:root{
  --bg:#0b0d12; --panel:#11141b; --panel2:#171b24; --border:#242938; --border2:#2e3444;
  --text:#e8ebf2; --muted:#8b92a7; --accent:#4f8cff; --accent-h:#6aa2ff;
  --danger:#ff5b5b; --success:#2ecc71; --warning:#f5a623;
  --radius:10px; --shadow:0 8px 32px rgba(0,0,0,.45);
}
*{box-sizing:border-box;margin:0;padding:0}
html,body{height:100%}
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',system-ui,sans-serif;
     background:var(--bg);color:var(--text);font-size:14px;overflow:hidden}
::-webkit-scrollbar{width:10px;height:10px}
::-webkit-scrollbar-thumb{background:#2a3042;border-radius:6px}
::-webkit-scrollbar-thumb:hover{background:#3a4258}

.app{display:flex;flex-direction:column;height:100vh}
.topbar{display:flex;align-items:center;gap:12px;padding:0 20px;height:60px;
        background:var(--panel);border-bottom:1px solid var(--border);flex-shrink:0}
.logo{font-weight:700;font-size:15px;display:flex;align-items:center;gap:8px;letter-spacing:.3px}
.logo .dot{width:8px;height:8px;border-radius:50%;background:var(--accent);
           box-shadow:0 0 12px var(--accent)}
.crumbs{flex:1;display:flex;align-items:center;gap:2px;overflow-x:auto;font-size:13px;white-space:nowrap}
.crumb{padding:4px 8px;border-radius:6px;cursor:pointer;color:var(--muted);white-space:nowrap}
.crumb:hover{background:var(--panel2);color:var(--text)}
.crumb.active{color:var(--text);font-weight:600}
.sep{color:var(--muted);opacity:.4}
.toolbar{display:flex;align-items:center;gap:8px;padding:10px 20px;flex-wrap:wrap;
         background:var(--panel);border-bottom:1px solid var(--border);flex-shrink:0}
.main{flex:1;overflow-y:auto;padding:16px 20px 40px}
.main.drag-over{background:rgba(79,140,255,.05);outline:2px dashed var(--accent);outline-offset:-8px}

.btn{display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:8px;
     border:1px solid transparent;background:transparent;color:var(--text);
     font-size:13px;font-weight:500;cursor:pointer;transition:.15s;font-family:inherit;
     text-decoration:none;white-space:nowrap}
.btn:hover{background:var(--panel2)}
.btn.primary{background:var(--accent);color:#fff}
.btn.primary:hover{background:var(--accent-h)}
.btn.danger{background:rgba(255,91,91,.15);color:var(--danger);border-color:rgba(255,91,91,.3)}
.btn.danger:hover{background:rgba(255,91,91,.25)}
.btn.ghost{border-color:var(--border2)}
.btn.ghost:hover{background:var(--panel2)}
.btn.sm{padding:5px 10px;font-size:12px}

input[type=text],input[type=password],textarea{font-family:inherit;font-size:14px;
  padding:10px 12px;background:var(--bg);border:1px solid var(--border2);border-radius:8px;
  color:var(--text);width:100%;outline:none;transition:.15s}
input:focus,textarea:focus{border-color:var(--accent);box-shadow:0 0 0 3px rgba(79,140,255,.15)}
input[type=checkbox]{width:auto!important;padding:0!important;margin:0;accent-color:var(--accent)}
.go-input{padding:7px 12px!important;font-size:13px!important;font-family:ui-monospace,monospace!important}

.list-head,.row{display:grid;grid-template-columns:1fr 90px 160px auto;gap:12px;
                 align-items:center;padding:10px 14px}
.list-head{font-size:11px;text-transform:uppercase;letter-spacing:.6px;
           color:var(--muted);border-bottom:1px solid var(--border);font-weight:600}
.row{border-radius:8px;cursor:pointer;transition:background .12s}
.row:hover{background:var(--panel2)}
.row .name{display:flex;align-items:center;gap:10px;min-width:0}
.row .fname{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.row .icon{font-size:18px;width:22px;text-align:center;flex-shrink:0}
.row .size,.row .date{color:var(--muted);font-size:12.5px;
                       overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.row .actions{display:flex;gap:3px;justify-content:flex-end;opacity:0;transition:opacity .12s}
.row:hover .actions{opacity:1}
.row.parent-row{background:rgba(79,140,255,.04);border:1px dashed rgba(79,140,255,.15);margin-bottom:4px}
.badge{font-size:10px;padding:2px 6px;border-radius:4px;background:rgba(245,166,35,.12);
       color:var(--warning);border:1px solid rgba(245,166,35,.3);white-space:nowrap}

.empty{text-align:center;padding:60px 20px;color:var(--muted);font-size:14px}

.modal{display:none;position:fixed;inset:0;background:rgba(0,0,0,.65);
       backdrop-filter:blur(4px);z-index:100;align-items:center;justify-content:center;padding:20px}
.modal.open{display:flex}
.modal-card{background:var(--panel);border:1px solid var(--border);border-radius:14px;
            padding:24px;width:100%;max-width:480px;box-shadow:var(--shadow)}
.modal-card.wide{max-width:900px}
.modal-card h3{font-size:16px;margin-bottom:14px;word-break:break-all}
.modal-msg{color:var(--muted);margin-bottom:14px;line-height:1.5;font-size:13.5px}
.modal-actions{display:flex;gap:8px;justify-content:flex-end;margin-top:20px}
#editor{width:100%;min-height:420px;font-family:ui-monospace,'SF Mono',Menlo,monospace;
        font-size:13px;line-height:1.6;resize:vertical}

.toasts{position:fixed;bottom:20px;right:20px;display:flex;flex-direction:column;gap:8px;z-index:200}
.toast{padding:12px 16px;background:var(--panel);border:1px solid var(--border2);
       border-radius:8px;box-shadow:var(--shadow);font-size:13px;max-width:340px;
       animation:slideIn .2s}
.toast.error{border-color:rgba(255,91,91,.45);color:#ffb0b0}
.toast.success{border-color:rgba(46,204,113,.45);color:#a8f0c8}
@keyframes slideIn{from{transform:translateX(20px);opacity:0}to{transform:none;opacity:1}}

.login-wrap{display:flex;align-items:center;justify-content:center;min-height:100vh;padding:20px}
.login-card{background:var(--panel);border:1px solid var(--border);border-radius:16px;
            padding:40px 32px;width:100%;max-width:380px;box-shadow:var(--shadow)}
.login-card h1{font-size:22px;margin-bottom:6px}
.login-card p{color:var(--muted);font-size:13px;margin-bottom:22px}

@media(max-width:700px){
  .list-head,.row{grid-template-columns:1fr auto}
  .row .size,.row .date,.list-head .size-h,.list-head .date-h{display:none}
  .row .actions{opacity:1}
  .crumbs{display:none}
}
</style>
</head>
<body>

<div id="loginScreen" class="login-wrap" style="display:none">
  <div class="login-card">
    <div class="logo" style="margin-bottom:22px"><span class="dot"></span> File Manager</div>
    <h1>Welcome back</h1>
    <p>Enter your password to continue.</p>
    <input type="password" id="passInput" placeholder="Password" autocomplete="current-password" autofocus>
    <button class="btn primary" id="loginBtn" style="width:100%;margin-top:14px;justify-content:center">Sign in</button>
    <p id="loginErr" style="color:var(--danger);margin-top:12px;font-size:13px;min-height:18px"></p>
  </div>
</div>

<div id="app" class="app" style="display:none">
  <div class="topbar">
    <div class="logo"><span class="dot"></span> File Manager</div>
    <div class="crumbs" id="crumbs"></div>
    <button class="btn ghost" id="logoutBtn">Logout</button>
  </div>
  <div class="toolbar">
    <button class="btn ghost" id="upBtn" title="Go to parent">↑ Up</button>
    <button class="btn primary" id="uploadBtn">⬆ Upload</button>
    <input type="file" id="fileInput" multiple style="display:none">
    <button class="btn ghost" id="newFolderBtn">＋ New Folder</button>
    <button class="btn ghost" id="refreshBtn">↻ Refresh</button>
    <label class="btn ghost" style="cursor:pointer">
      <input type="checkbox" id="hiddenToggle" style="margin-right:6px"> Hidden
    </label>
    <input type="text" id="goToInput" class="go-input" placeholder="Go to path…  (Enter)"
           style="width:280px" autocomplete="off" spellcheck="false">
    <div style="flex:1"></div>
    <input type="text" id="searchInput" placeholder="Search…" style="width:180px">
    <button class="btn ghost" id="trashBtn">🗑 Trash</button>
  </div>
  <div class="main" id="main"></div>
</div>

<div id="modal" class="modal"></div>
<div id="toasts" class="toasts"></div>

<script>
const AUTHED = <?= !empty($_SESSION['auth']) ? 'true' : 'false' ?>;
const CSRF   = <?= json_encode($_SESSION['csrf'] ?? '') ?>;
const PWD    = <?= json_encode(primaryRoot()) ?>;

const $ = s => document.querySelector(s);
const state = { cwd:'', items:[], parent:null, mode:'files', hidden:false, search:'', trashItems:[] };

function escapeHtml(s){return String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}

function toast(msg, type='info'){
  const t=document.createElement('div');
  t.className='toast '+type; t.textContent=msg;
  $('#toasts').appendChild(t);
  setTimeout(()=>{t.style.opacity='0';t.style.transition='opacity .3s';
    setTimeout(()=>t.remove(),300);},3500);
}

async function api(action, data={}, method='POST'){
  const url=new URL(location.href);
  url.searchParams.set('action',action);
  const opts={method,headers:{}};
  if(method==='POST'){
    let fd;
    if(data instanceof FormData) fd=data;
    else{fd=new FormData(); for(const k in data) fd.append(k, data[k]??'');}
    fd.append('csrf',CSRF);
    opts.body=fd;
  }else{
    for(const k in data){
      let v=data[k];
      if(v===undefined||v===null||v===false) continue;
      if(v===true) v='1';
      url.searchParams.set(k,String(v));
    }
  }
  const res=await fetch(url.toString(),opts);
  if(res.status===401){ showLogin(); throw new Error('Session expired — please log in.'); }
  let json;
  try{json=await res.json();}catch{throw new Error('Invalid server response');}
  if(!res.ok||json.error) throw new Error(json.error||('HTTP '+res.status));
  return json;
}

function showLogin(){ $('#loginScreen').style.display='flex'; $('#app').style.display='none';
  setTimeout(()=>$('#passInput')?.focus(),50); }
function showApp(){ $('#loginScreen').style.display='none'; $('#app').style.display='flex'; }

/* ---------- LOAD ---------- */
async function load(path){
  state.search=''; $('#searchInput').value='';
  try{
    const r=await api('list',{path: path||'', cwd: state.cwd||''},'GET');
    state.cwd = r.cwd;
    state.items = r.items;
    state.parent = r.parent;
    state.mode='files';
    render();
  }catch(e){ toast(e.message,'error'); }
}
async function loadTrash(){
  try{
    const r=await api('trash',{},'GET');
    state.mode='trash'; state.trashItems=r.items; render();
  }catch(e){ toast(e.message,'error'); }
}

/* ---------- RENDER ---------- */
function render(){
  renderCrumbs();
  if(state.mode==='trash') renderTrash();
  else renderFiles();
  $('#upBtn').disabled = !state.parent || state.mode==='trash';
}

function renderCrumbs(){
  const c=$('#crumbs');
  if(state.mode==='trash'){ c.innerHTML='<span class="crumb active">🗑 Trash</span>'; return; }
  const cwd = state.cwd || '/';
  const parts = cwd.split('/').filter(Boolean);
  let html = `<span class="crumb" data-path="/" title="/">🏠 /</span>`;
  let acc = '';
  parts.forEach((p,i)=>{
    acc += '/' + p;
    const active = i===parts.length-1 ? 'active' : '';
    html += `<span class="sep">›</span><span class="crumb ${active}" data-path="${escapeHtml(acc)}">${escapeHtml(p)}</span>`;
  });
  c.innerHTML = html;
  c.querySelectorAll('.crumb').forEach(el=>el.onclick=()=>load(el.dataset.path));
}

function iconFor(it){
  if(it.dir) return '📁';
  const ext=(it.name.split('.').pop()||'').toLowerCase();
  const m={jpg:'🖼️',jpeg:'🖼️',png:'🖼️',gif:'🖼️',webp:'🖼️',bmp:'🖼️',ico:'🖼️',
    mp4:'🎬',mkv:'🎬',avi:'🎬',mov:'🎬',webm:'🎬',
    mp3:'🎵',wav:'🎵',flac:'🎵',ogg:'🎵',m4a:'🎵',
    zip:'🗜️',rar:'🗜️','7z':'🗜️',tar:'🗜️',gz:'🗜️',
    pdf:'📕',doc:'📘',docx:'📘',xls:'📗',xlsx:'📗',ppt:'📙',pptx:'📙',
    txt:'📄',md:'📝',json:'⚙️',xml:'⚙️',html:'🌐',css:'🎨',js:'📜',php:'🐘',sql:'🗄️'};
  return m[ext]||'📄';
}
function fmtSize(b){
  if(b==null) return '—';
  const u=['B','KB','MB','GB','TB']; let i=0;
  while(b>=1024&&i<4){b/=1024;i++;}
  return (b<10&&i>0?b.toFixed(2):Math.round(b))+' '+u[i];
}
function fmtDate(t){
  if(!t) return '—';
  const d=new Date(t*1000);
  return d.toLocaleDateString(undefined,{year:'numeric',month:'short',day:'2-digit'})
    +' '+d.toLocaleTimeString(undefined,{hour:'2-digit',minute:'2-digit'});
}

function renderFiles(){
  const m=$('#main');
  let items=[...state.items];
  if(state.search){
    const q=state.search.toLowerCase();
    items=items.filter(it=>it.name.toLowerCase().includes(q));
  }
  const parentHtml = state.parent
    ? `<div class="row parent-row" data-parent="${escapeHtml(state.parent)}">
         <div class="name"><span class="icon">⬆️</span><span class="fname">.. (parent)</span></div>
         <div class="size">—</div><div class="date">—</div><div class="actions"></div>
       </div>`
    : '';
  if(!items.length && !state.parent){
    m.innerHTML=`<div class="empty">${state.search?'No matches.':'This folder is empty.'}</div>`;
    return;
  }
  m.innerHTML=`
    <div class="list-head">
      <div class="name">Name</div>
      <div class="size-h">Size</div>
      <div class="date-h">Modified</div>
      <div></div>
    </div>
    ${parentHtml}
    ${items.map(rowHtml).join('')}
  `;
  const p = m.querySelector('.parent-row');
  if(p) p.onclick = ()=>load(p.dataset.parent);
  m.querySelectorAll('.row:not(.parent-row)').forEach(bindRow);
}

function rowHtml(it){
  return `
    <div class="row" data-path="${escapeHtml(it.path)}" data-dir="${it.dir?'1':'0'}" data-name="${escapeHtml(it.name)}">
      <div class="name">
        <span class="icon">${iconFor(it)}</span>
        <span class="fname">${escapeHtml(it.name)}</span>
        ${it.protected?'<span class="badge">🔒 Protected</span>':''}
      </div>
      <div class="size">${it.dir?'—':fmtSize(it.size)}</div>
      <div class="date">${fmtDate(it.mtime)}</div>
      <div class="actions">
        ${it.dir
          ? `<button class="btn sm ghost" data-act="zip" title="Download ZIP">🗜️</button>`
          : `<button class="btn sm ghost" data-act="download" title="Download">⬇</button>`}
        ${!it.dir?`<button class="btn sm ghost" data-act="edit" title="Edit">✏️</button>`:''}
        ${!it.protected?`<button class="btn sm ghost" data-act="rename" title="Rename">🏷️</button>`:''}
        ${!it.protected?`<button class="btn sm ghost" data-act="delete" title="Move to trash">🗑️</button>`:''}
      </div>
    </div>`;
}

function bindRow(row){
  const path=row.dataset.path, dir=row.dataset.dir==='1', name=row.dataset.name;
  row.querySelectorAll('[data-act]').forEach(btn=>{
    btn.onclick=async e=>{
      e.stopPropagation();
      const act=btn.dataset.act;
      try{
        if(act==='download') downloadFile(path);
        else if(act==='zip') downloadZip(path);
        else if(act==='edit') openEditor(path);
        else if(act==='rename') await doRename(path,name);
        else if(act==='delete') await doDelete(path,name);
      }catch(err){ toast(err.message,'error'); }
    };
  });
  row.onclick=()=>{ dir?load(path):openPreview(path); };
}

function downloadFile(p){
  const u=new URL(location.href); u.searchParams.set('action','download');
  u.searchParams.set('path',p); window.location.href=u.toString();
}
function downloadZip(p){
  const u=new URL(location.href); u.searchParams.set('action','zip');
  u.searchParams.set('path',p); window.location.href=u.toString();
}

/* ---------- DIALOGS ---------- */
function confirmDialog(title,message,confirmText='Confirm',danger=false){
  return new Promise(resolve=>{
    const m=$('#modal');
    m.innerHTML=`<div class="modal-card">
      <h3>${title}</h3>
      <p class="modal-msg">${message}</p>
      <div class="modal-actions">
        <button class="btn ghost" data-act="cancel">Cancel</button>
        <button class="btn ${danger?'danger':'primary'}" data-act="ok">${escapeHtml(confirmText)}</button>
      </div>
    </div>`;
    m.classList.add('open');
    const close=v=>{m.classList.remove('open');m.onclick=null;resolve(v);};
    m.onclick=e=>{
      if(e.target===m||e.target.dataset.act==='cancel') close(false);
      else if(e.target.dataset.act==='ok') close(true);
    };
  });
}

function promptDialog(title,message,defaultValue=''){
  return new Promise(resolve=>{
    const m=$('#modal');
    m.innerHTML=`<div class="modal-card">
      <h3>${title}</h3>
      <p class="modal-msg">${message}</p>
      <input type="text" id="promptInput" value="${escapeHtml(defaultValue)}">
      <div class="modal-actions">
        <button class="btn ghost" data-act="cancel">Cancel</button>
        <button class="btn primary" data-act="ok">OK</button>
      </div>
    </div>`;
    m.classList.add('open');
    const input=$('#promptInput'); input.focus(); input.select();
    const close=v=>{m.classList.remove('open');m.onclick=null;resolve(v);};
    m.onclick=e=>{
      if(e.target===m||e.target.dataset.act==='cancel') close(null);
      else if(e.target.dataset.act==='ok') close(input.value.trim());
    };
    input.onkeydown=e=>{
      if(e.key==='Enter') close(input.value.trim());
      if(e.key==='Escape') close(null);
    };
  });
}

function purgeDialog(){
  return new Promise(resolve=>{
    const m=$('#modal');
    m.innerHTML=`<div class="modal-card">
      <h3>⚠️ Delete forever?</h3>
      <p class="modal-msg" style="color:var(--danger)">This action cannot be undone.</p>
      <p class="modal-msg">Type <b>DELETE</b> to confirm:</p>
      <input type="text" id="purgeInput" placeholder="DELETE" autocomplete="off">
      <div class="modal-actions">
        <button class="btn ghost" data-act="cancel">Cancel</button>
        <button class="btn danger" data-act="ok" disabled>Delete forever</button>
      </div>
    </div>`;
    m.classList.add('open');
    const input=$('#purgeInput'), btn=m.querySelector('[data-act="ok"]');
    input.focus(); input.oninput=()=>{btn.disabled=input.value!=='DELETE';};
    const close=v=>{m.classList.remove('open');m.onclick=null;resolve(v);};
    m.onclick=e=>{
      if(e.target===m||e.target.dataset.act==='cancel') close(false);
      else if(e.target.dataset.act==='ok'&&!btn.disabled) close(true);
    };
    input.onkeydown=e=>{
      if(e.key==='Enter'&&input.value==='DELETE') close(true);
      if(e.key==='Escape') close(false);
    };
  });
}

/* ---------- ACTIONS ---------- */
async function doRename(path,name){
  const nn=await promptDialog('Rename',`New name for "${escapeHtml(name)}"`,name);
  if(!nn||nn===name) return;
  await api('rename',{path,name:nn});
  toast('Renamed','success'); load(state.cwd);
}
async function doDelete(path,name){
  const ok=await confirmDialog('Move to trash?',
    `"${escapeHtml(name)}" will be moved to trash.<br>You can restore it later.`,
    'Move to trash',true);
  if(!ok) return;
  await api('delete',{path});
  toast('Moved to trash','success'); load(state.cwd);
}

async function openEditor(path){
  let data;
  try{ data=await api('edit_get',{path},'GET'); }
  catch(e){ toast(e.message,'error'); return; }
  const m=$('#modal');
  m.innerHTML=`<div class="modal-card wide">
    <h3>Editing: ${escapeHtml(path)}</h3>
    <textarea id="editor" spellcheck="false"></textarea>
    <div class="modal-actions">
      <button class="btn ghost" data-act="cancel">Cancel</button>
      <button class="btn primary" data-act="save">Save (Ctrl+S)</button>
    </div>
  </div>`;
  m.classList.add('open');
  const ta=$('#editor'); ta.value=data.content; ta.focus();
  const close=()=>{m.classList.remove('open');m.onclick=null;document.onkeydown=null;};
  m.onclick=async e=>{
    if(e.target===m||e.target.dataset.act==='cancel') close();
    else if(e.target.dataset.act==='save'){
      try{ await api('edit_save',{path,content:ta.value});
        toast('Saved','success'); close(); load(state.cwd);
      }catch(err){ toast(err.message,'error'); }
    }
  };
  document.onkeydown=e=>{
    if((e.ctrlKey||e.metaKey)&&e.key==='s'){
      e.preventDefault(); m.querySelector('[data-act="save"]')?.click();
    }
  };
}

function openPreview(path){
  const name=path.split('/').pop();
  const ext=(name.split('.').pop()||'').toLowerCase();
  const imgs=['jpg','jpeg','png','gif','webp','bmp','ico'];
  const texts=['txt','md','json','xml','html','css','js','php','sql','log','csv','yml','yaml','ini','conf'];
  const u=new URL(location.href);
  u.searchParams.set('action','view'); u.searchParams.set('path',path);
  const d=new URL(location.href);
  d.searchParams.set('action','download'); d.searchParams.set('path',path);

  let preview='';
  if(imgs.includes(ext)){
    preview=`<div style="text-align:center;margin:16px 0">
      <img src="${u.toString()}" style="max-width:100%;max-height:60vh;border-radius:8px;border:1px solid var(--border)" alt="">
    </div>`;
  }else if(texts.includes(ext)){
    preview=`<div class="modal-msg">Text file. Click <b>Edit</b> or <b>Download</b>.</div>`;
  }else{
    preview=`<div class="modal-msg">No inline preview for this type.</div>`;
  }

  const m=$('#modal');
  m.innerHTML=`<div class="modal-card">
    <h3>${escapeHtml(name)}</h3>
    ${preview}
    <div class="modal-actions">
      <button class="btn ghost" data-act="cancel">Close</button>
      ${texts.includes(ext)?'<button class="btn ghost" data-act="edit">Edit</button>':''}
      <a class="btn primary" href="${d.toString()}">Download</a>
    </div>
  </div>`;
  m.classList.add('open');
  m.onclick=e=>{
    if(e.target===m||e.target.dataset.act==='cancel'){m.classList.remove('open');m.onclick=null;}
    else if(e.target.dataset.act==='edit'){m.classList.remove('open');m.onclick=null;openEditor(path);}
  };
}

function renderTrash(){
  const m=$('#main');
  const items=state.trashItems||[];
  if(!items.length){ m.innerHTML='<div class="empty">Trash is empty.</div>'; return; }
  m.innerHTML=`
    <div class="list-head">
      <div class="name">Item</div>
      <div class="size-h">Original path</div>
      <div class="date-h">Deleted</div>
      <div></div>
    </div>
    ${items.map(it=>`
      <div class="row" data-id="${escapeHtml(it.id)}">
        <div class="name">
          <span class="icon">${it.type==='dir'?'📁':'📄'}</span>
          <span class="fname">${escapeHtml(it.name)}</span>
        </div>
        <div class="size" title="${escapeHtml(it.original||'')}">${escapeHtml(it.original||'')}</div>
        <div class="date">${escapeHtml(it.deleted_at||'')}</div>
        <div class="actions" style="opacity:1">
          <button class="btn sm ghost" data-act="restore">↩ Restore</button>
          <button class="btn sm danger" data-act="purge">✖ Forever</button>
        </div>
      </div>`).join('')}
  `;
  m.querySelectorAll('.row').forEach(row=>{
    const id=row.dataset.id;
    row.querySelector('[data-act="restore"]').onclick=async()=>{
      try{ await api('restore',{id}); toast('Restored','success'); loadTrash(); }
      catch(e){ toast(e.message,'error'); }
    };
    row.querySelector('[data-act="purge"]').onclick=async()=>{
      if(!await purgeDialog()) return;
      try{ await api('purge',{id,confirm:'DELETE'}); toast('Permanently deleted','success'); loadTrash(); }
      catch(e){ toast(e.message,'error'); }
    };
  });
}

/* ---------- SETUP ---------- */
function setupUpload(){
  const fi=$('#fileInput');
  $('#uploadBtn').onclick=()=>fi.click();
  fi.onchange=async()=>{
    if(!fi.files.length) return;
    const fd=new FormData();
    for(const f of fi.files) fd.append('files[]',f,f.name);
    fd.append('cwd',state.cwd);
    try{
      const r=await api('upload',fd);
      const ok=r.results.filter(x=>x.ok).length;
      const fail=r.results.length-ok;
      toast(`Uploaded ${ok}${fail?`, failed ${fail}`:''}`,fail?'error':'success');
      load(state.cwd);
    }catch(e){ toast(e.message,'error'); }
    fi.value='';
  };
}

function setupDragDrop(){
  const main=$('#main');
  ['dragover','dragenter'].forEach(ev=>main.addEventListener(ev,e=>{e.preventDefault();main.classList.add('drag-over');}));
  ['dragleave','drop'].forEach(ev=>main.addEventListener(ev,e=>{e.preventDefault();main.classList.remove('drag-over');}));
  main.addEventListener('drop',async e=>{
    if(state.mode!=='files') return;
    const files=e.dataTransfer.files;
    if(!files.length) return;
    const fd=new FormData();
    for(const f of files) fd.append('files[]',f,f.name);
    fd.append('cwd',state.cwd);
    try{
      const r=await api('upload',fd);
      toast(`Uploaded ${r.results.filter(x=>x.ok).length} file(s)`,'success');
      load(state.cwd);
    }catch(err){ toast(err.message,'error'); }
  });
}

async function doLogin(){
  const pass=$('#passInput').value;
  if(!pass) return;
  try{
    await api('login',{password:pass});
    showApp(); load('');  // '' → server returns PWD
  }catch(e){
    $('#loginErr').textContent=e.message;
    $('#passInput').value='';
  }
}

/* ---------- WIRE UP ---------- */
$('#loginBtn').onclick=doLogin;
$('#passInput').onkeydown=e=>{if(e.key==='Enter') doLogin();};
$('#logoutBtn').onclick=async()=>{ try{await api('logout');}catch{} location.reload(); };
$('#newFolderBtn').onclick=async()=>{
  const name=await promptDialog('New Folder','Enter folder name:','New Folder');
  if(!name) return;
  try{ await api('mkdir',{cwd:state.cwd,name}); toast('Folder created','success'); load(state.cwd); }
  catch(e){ toast(e.message,'error'); }
};
$('#refreshBtn').onclick=()=>{ state.mode==='trash'?loadTrash():load(state.cwd); };
$('#hiddenToggle').onchange=e=>{ state.hidden=e.target.checked; load(state.cwd); };
$('#searchInput').oninput=e=>{ state.search=e.target.value; if(state.mode==='files') renderFiles(); };
$('#trashBtn').onclick=loadTrash;
$('#upBtn').onclick=()=>{ if(state.parent) load(state.parent); };

const goTo = $('#goToInput');
goTo.onkeydown=async e=>{
  if(e.key!=='Enter') return;
  const v=goTo.value.trim();
  if(!v) return;
  await load(v);
  goTo.value='';
};
goTo.onfocus=()=>goTo.select();

setupUpload();
setupDragDrop();

/* ---------- BOOT ---------- */
(async function boot(){
  if(AUTHED){ showApp(); load(''); }  // '' → server returns PWD
  else showLogin();
})();
</script>
</body>
</html>
