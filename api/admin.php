<?php
/* aanjutawan tiket — API admin (hanya untuk admin yang sudah login)
   Aksi: list (baca semua pesanan) dan setStatus (ubah status pesanan).
   Membutuhkan session admin dari admin.php + token CSRF. */
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$STORE = __DIR__ . '/../data/orders.json';
$ALLOWED_STATUS = ['baru', 'dikonfirmasi', 'sudah bayar', 'dibatalkan'];

function fail($msg, $code = 400) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}
if (empty($_SESSION['ajt_admin']) || $_SESSION['ajt_admin'] !== true) {
    fail('Belum login admin', 401);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method harus POST', 405);

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) fail('Body harus JSON');

/* CSRF: token dibuat di admin.php saat login, dikirim lewat header */
$csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (empty($_SESSION['ajt_csrf']) || !hash_equals((string)$_SESSION['ajt_csrf'], (string)$csrf)) {
    fail('Token keamanan tidak valid', 403);
}

$action = $in['action'] ?? '';
if ($action === 'list') {
    $list = [];
    if (is_file($STORE)) {
        $decoded = json_decode(file_get_contents($STORE), true);
        if (is_array($decoded)) $list = $decoded;
    }
    echo json_encode(['ok' => true, 'orders' => $list, 'count' => count($list)], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'setStatus') {
    $code   = trim(strip_tags((string)($in['code'] ?? '')));
    $status = trim((string)($in['status'] ?? ''));
    if (!preg_match('/^AJT-[A-Z0-9]{6}$/', $code)) fail('Kode booking tidak valid');
    if (!in_array($status, $ALLOWED_STATUS, true)) fail('Status tidak dikenal');

    $fp = fopen($STORE, 'c+');
    if (!$fp) fail('Gagal membuka penyimpanan pesanan', 500);
    if (!flock($fp, LOCK_EX)) { fclose($fp); fail('Penyimpanan sedang sibuk, coba lagi', 503); }

    $size = filesize($STORE);
    $list = [];
    if ($size > 0) {
        rewind($fp);
        $decoded = json_decode(fread($fp, $size), true);
        if (is_array($decoded)) $list = $decoded;
    }
    $found = false;
    foreach ($list as &$o) {
        if (isset($o['code']) && $o['code'] === $code) {
            $o['status'] = $status;
            $o['updatedAt'] = gmdate('Y-m-d\TH:i:s\Z');
            $found = true;
            break;
        }
    }
    unset($o);
    if (!$found) {
        flock($fp, LOCK_UN);
        fclose($fp);
        fail('Pesanan tidak ditemukan', 404);
    }
    rewind($fp);
    ftruncate($fp, 0);
    fwrite($fp, json_encode($list, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    echo json_encode(['ok' => true, 'code' => $code, 'status' => $status], JSON_UNESCAPED_UNICODE);
    exit;
}

fail('Aksi tidak dikenal');
