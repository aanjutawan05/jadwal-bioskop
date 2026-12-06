<?php
/* aanjutawan tiket — API terima pesanan (server-side store)
   Dipanggil oleh app.js (fire-and-forget) saat pelanggan konfirmasi pesanan.
   Pesanan disimpan di data/orders.json (di luar akses web langsung, dilindungi
   data/.htaccess). Tidak ada login/pembayaran di sini. */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$DATA_DIR  = __DIR__ . '/../data';
$STORE     = $DATA_DIR . '/orders.json';

function fail($msg, $code = 400) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}
function clean($v, $max = 200) {
    $v = is_string($v) ? trim(strip_tags($v)) : '';
    if (strlen($v) > $max) $v = substr($v, 0, $max);
    return $v;
}
function cleanSeats($v) {
    if (!is_array($v)) return [];
    $out = [];
    foreach ($v as $s) {
        $s = strtoupper(trim(preg_replace('/[^A-Za-z0-9]/', '', (string)$s)));
        if ($s !== '' && !in_array($s, $out, true)) $out[] = $s;
    }
    return array_slice($out, 0, 20);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method harus POST', 405);

$raw = file_get_contents('php://input');
$in  = json_decode($raw, true);
if (!is_array($in)) fail('Body harus JSON');

/* ---------- validasi ---------- */
$code        = clean($in['code'] ?? '', 20);
$filmTitle   = clean($in['filmTitle'] ?? '', 200);
$cinemaName  = clean($in['cinemaName'] ?? '', 120);
$cinemaId    = clean($in['cinemaId'] ?? '', 80);
$chain       = clean($in['chain'] ?? '', 10);
$showDate    = clean($in['showDate'] ?? '', 10);
$showTime    = clean($in['showTime'] ?? '', 10);
$format      = clean($in['format'] ?? '', 60);
$name        = clean($in['name'] ?? '', 120);
$phoneRaw    = clean($in['phone'] ?? '', 30);
$total       = $in['total'] ?? null;
$desired     = cleanSeats($in['desiredSeats'] ?? $in['seats'] ?? []);
$backup      = cleanSeats($in['backupSeats'] ?? []);

if (!preg_match('/^AJT-[A-Z0-9]{6}$/', $code))        fail('Kode booking tidak valid');
if ($filmTitle === '')                               fail('Film wajib diisi');
if ($cinemaName === '')                              fail('Bioskop wajib diisi');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $showDate)) fail('Tanggal tidak valid');
if (!preg_match('/^\d{2}:\d{2}$/', $showTime))       fail('Jam tidak valid');
if ($format === '')                                  fail('Format wajib diisi');
if ($name === '')                                    fail('Nama wajib diisi');
$phone = preg_replace('/[^0-9+]/', '', $phoneRaw);
if (strlen($phone) < 9 || strlen($phone) > 16)       fail('Nomor HP/WhatsApp tidak valid');
if (!is_numeric($total) || (int)$total < 0)          fail('Total tidak valid');
if (count($desired) < 1)                             fail('Kursi yang diinginkan wajib diisi');

$order = [
    'code'         => $code,
    'filmTitle'    => $filmTitle,
    'cinemaId'     => $cinemaId,
    'cinemaName'   => $cinemaName,
    'chain'        => $chain,
    'showDate'     => $showDate,
    'showTime'     => $showTime,
    'format'       => $format,
    'desiredSeats' => $desired,
    'backupSeats'  => $backup,
    'seatCount'    => count($desired),
    'total'        => (int)$total,
    'name'         => $name,
    'phone'        => $phone,
    'status'       => 'baru',
    'createdAt'    => gmdate('Y-m-d\TH:i:s\Z'),
    'source'       => 'website',
];

/* ---------- simpan dengan file locking (aman dari tabrakan) ---------- */
if (!is_dir($DATA_DIR) && !mkdir($DATA_DIR, 0755, true)) fail('Gagal menyiapkan folder data', 500);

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

/* Idempotent: kode yang sama (retry dari browser) tidak diduplikasi */
foreach ($list as $existing) {
    if (isset($existing['code']) && $existing['code'] === $code) {
        flock($fp, LOCK_UN);
        fclose($fp);
        echo json_encode(['ok' => true, 'code' => $code, 'duplicate' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

array_unshift($list, $order);
rewind($fp);
ftruncate($fp, 0);
fwrite($fp, json_encode($list, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
fflush($fp);
flock($fp, LOCK_UN);
fclose($fp);
@chmod($STORE, 0600);

echo json_encode(['ok' => true, 'code' => $code], JSON_UNESCAPED_UNICODE);
