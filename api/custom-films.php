<?php
/* aanjutawan tiket — API film tambahan dari admin
   GET  api/custom-films.php        -> daftar film tambahan + jadwalnya (publik, dibaca app.js)
   POST api/custom-films.php        -> tambah / hapus film (HANYA admin yang sudah login
                                       di admin.php + token CSRF, sama seperti api/admin.php)

   Film tambahan disimpan di data/custom-films.json (dilindungi data/.htaccess
   seperti orders.json — tidak bisa diakses langsung lewat web).
   Format penyimpanan: { "films": [...], "schedules": [...] }
   - films: objek film dengan bentuk yang sama seperti data.json (id, title,
     poster, genre, durationMin, rating, ageRating, director, cast,
     releaseDate, synopsis) + penanda custom:true dan addedAt.
   - schedules: entri jadwal per bioskop+tanggal dengan movies yang
     catalogId-nya = id film tambahan. */
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$DATA_DIR  = __DIR__ . '/../data';
$STORE     = $DATA_DIR . '/custom-films.json';
$DATA_JSON = __DIR__ . '/../data.json';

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
function cleanUrl($v, $max = 500) {
    $v = trim((string)$v);
    if ($v === '') return '';
    if (strlen($v) > $max) $v = substr($v, 0, $max);
    if (!preg_match('#^https?://#i', $v)) return '';
    if (!filter_var($v, FILTER_VALIDATE_URL)) return '';
    return $v;
}
function cleanTimes($v) {
    if (!is_array($v)) {
        $v = array_map('trim', explode(',', (string)$v));
    }
    $out = [];
    foreach ($v as $t) {
        $t = trim((string)$t);
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $t, $m)) continue;
        $h = (int)$m[1]; $min = (int)$m[2];
        if ($h > 23 || $min > 59) continue;
        $t = sprintf('%02d:%02d', $h, $min);
        if (!in_array($t, $out, true)) $out[] = $t;
    }
    sort($out);
    return array_slice($out, 0, 20);
}
function loadStore() {
    global $STORE;
    if (!is_file($STORE)) return ['films' => [], 'schedules' => []];
    $d = json_decode(@file_get_contents($STORE), true);
    if (!is_array($d)) return ['films' => [], 'schedules' => []];
    return [
        'films' => isset($d['films']) && is_array($d['films']) ? $d['films'] : [],
        'schedules' => isset($d['schedules']) && is_array($d['schedules']) ? $d['schedules'] : [],
    ];
}
function saveStore($data) {
    global $STORE, $DATA_DIR;
    if (!is_dir($DATA_DIR) && !mkdir($DATA_DIR, 0755, true)) return false;
    $fp = fopen($STORE, 'c+');
    if (!$fp) return false;
    if (!flock($fp, LOCK_EX)) { fclose($fp); return false; }
    rewind($fp);
    ftruncate($fp, 0);
    $ok = fwrite($fp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) !== false;
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    @chmod($STORE, 0600);
    return $ok;
}

/* ---------- GET: baca publik ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $store = loadStore();
    echo json_encode(['ok' => true, 'films' => $store['films'], 'schedules' => $store['schedules']], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method harus GET atau POST', 405);

/* ---------- POST: hanya admin ---------- */
if (empty($_SESSION['ajt_admin']) || $_SESSION['ajt_admin'] !== true) {
    fail('Belum login admin', 401);
}
$csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (empty($_SESSION['ajt_csrf']) || !hash_equals((string)$_SESSION['ajt_csrf'], (string)$csrf)) {
    fail('Token keamanan tidak valid', 403);
}
$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) fail('Body harus JSON');
$action = $in['action'] ?? '';

/* ---------- tambah film ---------- */
if ($action === 'add') {
    $f = $in['film'] ?? [];
    if (!is_array($f)) fail('Data film tidak valid');

    $id = trim((string)($f['id'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9\-_]{1,60}$/', $id)) {
        fail('Kode film tidak valid. Pakai huruf/angka/dash saja, contoh: AVATAR-3');
    }
    $title     = clean($f['title'] ?? '', 200);
    $poster    = cleanUrl($f['poster'] ?? '');
    $synopsis  = clean($f['synopsis'] ?? '', 1000);
    $genre     = clean($f['genre'] ?? '', 80);
    $director  = clean($f['director'] ?? '', 120);
    $cast      = clean($f['cast'] ?? '', 300);
    $ageRating = clean($f['ageRating'] ?? '', 10);
    $releaseDate = clean($f['releaseDate'] ?? '', 10);
    $durationMin = (int)($f['durationMin'] ?? 0);
    if ($title === '') fail('Judul film wajib diisi');
    if ($durationMin < 1 || $durationMin > 600) fail('Durasi harus 1–600 menit');
    if ($releaseDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $releaseDate)) fail('Tanggal rilis tidak valid (YYYY-MM-DD)');
    $rating = $f['rating'] ?? 0;
    $rating = is_numeric($rating) ? max(0, min(10, (float)$rating)) : 0;

    /* kode film tidak boleh bentrok dengan film katalog data.json */
    $base = json_decode(@file_get_contents($DATA_JSON), true);
    $baseFilms = is_array($base) ? ($base['films'] ?? []) : [];
    foreach ($baseFilms as $bf) {
        if ((string)($bf['id'] ?? '') === $id) fail('Kode film sudah dipakai film katalog (' . $bf['title'] . '). Pakai kode lain.');
    }

    /* jam tayang awal (opsional) */
    $showtime = $in['showtime'] ?? null;
    $st = null;
    if (is_array($showtime) && !empty($showtime)) {
        $cinemaId = clean($showtime['cinemaId'] ?? '', 80);
        $showDate = clean($showtime['showDate'] ?? '', 10);
        $format   = clean($showtime['format'] ?? '', 60);
        $price    = (int)($showtime['price'] ?? 0);
        $times    = cleanTimes($showtime['times'] ?? []);
        $cinemaIds = [];
        if (is_array($base)) foreach (($base['cinemas'] ?? []) as $c) $cinemaIds[] = $c['id'] ?? '';
        if ($cinemaId === '' || !in_array($cinemaId, $cinemaIds, true)) fail('Bioskop jam tayang tidak dikenal');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $showDate)) fail('Tanggal tayang tidak valid (YYYY-MM-DD)');
        if ($format === '') fail('Format tayang wajib diisi kalau jam tayang diisi');
        if ($price < 1000 || $price > 1000000) fail('Harga tiket tidak valid');
        if (count($times) === 0) fail('Isi minimal satu jam tayang (contoh: 13:30, 16:25)');
        $st = ['cinemaId' => $cinemaId, 'showDate' => $showDate, 'format' => $format, 'price' => $price, 'times' => $times];
    }

    $store = loadStore();
    foreach ($store['films'] as $existing) {
        if ((string)($existing['id'] ?? '') === $id) fail('Kode film sudah dipakai film tambahan lain. Pakai kode lain.');
    }

    $film = [
        'id' => $id, 'title' => $title, 'poster' => $poster,
        'genre' => $genre, 'durationMin' => $durationMin,
        'rating' => $rating, 'ageRating' => $ageRating,
        'director' => $director, 'cast' => $cast,
        'releaseDate' => $releaseDate, 'synopsis' => $synopsis,
        'custom' => true, 'addedAt' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    $store['films'][] = $film;

    if ($st !== null) {
        $movie = ['title' => $title, 'catalogId' => $id, 'groups' => [
            ['format' => $st['format'], 'price' => $st['price'], 'times' => $st['times']],
        ]];
        $found = false;
        foreach ($store['schedules'] as &$entry) {
            if ($entry['cinemaId'] === $st['cinemaId'] && $entry['showDate'] === $st['showDate']) {
                $entry['movies'][] = $movie;
                $found = true;
                break;
            }
        }
        unset($entry);
        if (!$found) {
            $store['schedules'][] = [
                'cinemaId' => $st['cinemaId'], 'showDate' => $st['showDate'],
                'sourceUrl' => '', 'fetchedAt' => gmdate('Y-m-d\TH:i:s\Z'),
                'custom' => true, 'movies' => [$movie],
            ];
        }
    }

    if (!saveStore($store)) fail('Gagal menyimpan film tambahan', 500);
    echo json_encode(['ok' => true, 'film' => $film], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- hapus film ---------- */
if ($action === 'delete') {
    $id = trim((string)($in['id'] ?? ''));
    if ($id === '') fail('Kode film wajib diisi');
    $store = loadStore();
    $found = false;
    $store['films'] = array_values(array_filter($store['films'], function ($f) use ($id, &$found) {
        if ((string)($f['id'] ?? '') === $id) { $found = true; return false; }
        return true;
    }));
    if (!$found) fail('Film tambahan tidak ditemukan', 404);
    // hapus juga jadwal film itu
    foreach ($store['schedules'] as $i => $entry) {
        $entry['movies'] = array_values(array_filter($entry['movies'], function ($m) use ($id) {
            return (string)($m['catalogId'] ?? '') !== $id;
        }));
        if (count($entry['movies']) === 0) {
            unset($store['schedules'][$i]);
        } else {
            $store['schedules'][$i] = $entry;
        }
    }
    $store['schedules'] = array_values($store['schedules']);
    if (!saveStore($store)) fail('Gagal menghapus film tambahan', 500);
    echo json_encode(['ok' => true, 'id' => $id], JSON_UNESCAPED_UNICODE);
    exit;
}

fail('Aksi tidak dikenal');
