<?php
/* aanjutawan tiket — API jadwal terbaru (server-side)
   GET api/schedule.php?date=YYYY-MM-DD[&refresh=1]

   Mengambil jadwal terbaru dari jadwalnonton.com untuk bioskop-bioskop
   yang ada di data.json (CGV Raya Padang, Basko City Mall XXI,
   Plaza Andalas XXI, Transmart Padang XXI), lalu mengembalikannya sebagai
   JSON dengan format yang sama seperti data.json agar app.js bisa
   langsung memakainya.

   Cache server (data/schedule-cache.json, TTL 1 jam per tanggal):
   - cache masih segar  -> kembalikan cache (fromCache=true), tanpa fetch.
   - cache kadaluarsa   -> fetch ulang, simpan cache baru.
   - fetch gagal total  -> kembalikan cache lama (stale=true) atau snapshot
                          data.json; TIDAK PERNAH error kosong.
   File cache dilindungi data/.htaccess seperti orders.json (tidak bisa
   diakses langsung lewat web). Tidak ada login / API key di sini. */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

date_default_timezone_set('Asia/Jakarta');

$ROOT_DIR  = __DIR__ . '/..';
$DATA_JSON = $ROOT_DIR . '/data.json';
$CACHE     = __DIR__ . '/../data/schedule-cache.json';
$TTL       = 3600;          // 1 jam per tanggal
$PER_PAGE_TIMEOUT = 8;      // detik per halaman bioskop
$GLOBAL_BUDGET   = 20;      // detik total untuk semua bioskop
$UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

function out($arr, $code = 200) {
    http_response_code($code);
    echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    exit;
}
function normTitle($s) {
    $s = strtolower((string)$s);
    $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}
function cleanPrice($s) {
    $d = preg_replace('/[^0-9]/', '', (string)$s);
    return $d === '' ? 0 : (int)$d;
}
function cleanTime($s) {
    $s = trim((string)$s);
    if (!preg_match('/^(\d{1,2}):(\d{2})$/', $s, $m)) return null;
    $h = (int)$m[1]; $min = (int)$m[2];
    if ($h > 23 || $min > 59) return null;
    return sprintf('%02d:%02d', $h, $min);
}

/* ---------- tanggal yang diminta ---------- */
$date = (string)($_GET['date'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $date = date('Y-m-d');
} else {
    $ts = strtotime($date);
    if ($ts === false) $date = date('Y-m-d');
}
$forceRefresh = isset($_GET['refresh']) && $_GET['refresh'] !== '0' && $_GET['refresh'] !== '';

/* ---------- baca data.json (daftar bioskop + film + snapshot) ---------- */
$base = json_decode(@file_get_contents($DATA_JSON), true);
if (!is_array($base)) {
    out(['ok' => false, 'error' => 'data.json tidak bisa dibaca', 'date' => $date, 'schedules' => []], 500);
}
$cinemas = $base['cinemas'] ?? [];
$films   = $base['films'] ?? [];
$filmByNorm = [];
foreach ($films as $f) {
    if (!empty($f['title'])) $filmByNorm[normTitle($f['title'])] = $f['id'];
}
/* Cari catalogId untuk judul dari jadwalnonton: cocok persis dulu, kalau
   tidak ada coba cocok sebagai frasa di dalam judul katalog (mis.
   "YOUR NAME" ada di dalam "Kimi no Na wa (Your Name)"). */
function matchCatalogId($title, $filmByNorm) {
    $norm = normTitle($title);
    if (isset($filmByNorm[$norm])) return $filmByNorm[$norm];
    if (strlen($norm) < 4) return null;
    foreach ($filmByNorm as $filmNorm => $id) {
        if (preg_match('/\b' . preg_quote($norm, '/') . '\b/', $filmNorm)) return $id;
    }
    return null;
}
/* sourceUrl jadwalnonton per bioskop, dari entri jadwal snapshot */
$sourceUrl = [];
foreach (($base['schedules'] ?? []) as $s) {
    if (!empty($s['cinemaId']) && !empty($s['sourceUrl'])) {
        $sourceUrl[$s['cinemaId']] = $s['sourceUrl'];
    }
}
$snapshotForDate = [];
foreach (($base['schedules'] ?? []) as $s) {
    if (($s['showDate'] ?? '') === $date) $snapshotForDate[] = $s;
}

/* ---------- cache ---------- */
function readCache() {
    global $CACHE;
    if (!is_file($CACHE)) return ['dates' => []];
    $d = json_decode(@file_get_contents($CACHE), true);
    return is_array($d) && isset($d['dates']) && is_array($d['dates']) ? $d : ['dates' => []];
}
function writeCache($cache) {
    global $CACHE;
    $dir = dirname($CACHE);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) return false;
    // buang entri lebih tua dari 48 jam supaya file tidak membengkak
    $cut = time() - 48 * 3600;
    foreach ($cache['dates'] as $d => $entry) {
        if (empty($entry['timestamp']) || $entry['timestamp'] < $cut) unset($cache['dates'][$d]);
    }
    $tmp = $CACHE . '.tmp.' . getmypid();
    if (file_put_contents($tmp, json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX) === false) return false;
    if (!rename($tmp, $CACHE)) return false;
    @chmod($CACHE, 0600);
    return true;
}

$cache = readCache();
$entry = $cache['dates'][$date] ?? null;
if (!$forceRefresh && $entry && !empty($entry['timestamp']) && (time() - (int)$entry['timestamp']) < $TTL
    && !empty($entry['schedules']) && is_array($entry['schedules'])) {
    out([
        'ok' => true, 'date' => $date,
        'fetchedAt' => $entry['fetchedAt'] ?? '',
        'fetchedAtWib' => $entry['fetchedAtWib'] ?? '',
        'fromCache' => true, 'stale' => false, 'partial' => false,
        'failedCinemas' => [],
        'schedules' => $entry['schedules'],
        'source' => 'jadwalnonton.com',
    ]);
}

/* ---------- ambil halaman jadwalnonton ---------- */
function fetchPage($url, $timeout) {
    global $UA;
    $headers = "User-Agent: $UA\r\nAccept: text/html,application/xhtml+xml\r\nAccept-Language: id-ID,id;q=0.9\r\n";
    $opts = [
        'http' => [
            'method' => 'GET',
            'header' => $headers,
            'timeout' => $timeout,
            'follow_location' => 1,
            'max_redirects' => 3,
            'ignore_errors' => true,
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ];
    /* Di lingkungan yang memakai proxy egress (mis. sandbox dev), pakai
       proxy dari environment — di Hostinger variabel ini tidak ada, jadi
       fetch langsung seperti biasa. Host lokal / yang tercantum di
       NO_PROXY tidak pernah lewat proxy. Tidak ada kredensial yang
       ditulis di kode ini; proxy dibaca dari environment saat jalan saja. */
    $proxy = getenv('https_proxy') ?: getenv('http_proxy') ?: '';
    $targetHost = strtolower(parse_url($url, PHP_URL_HOST) ?? '');
    $noProxy = getenv('no_proxy') ?: getenv('NO_PROXY') ?: 'localhost,127.0.0.1,::1';
    $bypass = false;
    foreach (explode(',', $noProxy) as $np) {
        $np = strtolower(trim(trim($np), '[]'));
        if ($np !== '' && ($targetHost === $np || substr($targetHost, -strlen('.' . $np)) === '.' . $np)) { $bypass = true; break; }
    }
    if (!$bypass && $proxy !== '') {
        $p = parse_url($proxy);
        if (!empty($p['host']) && !empty($p['port'])) {
            $opts['http']['proxy'] = 'tcp://' . $p['host'] . ':' . $p['port'];
            $opts['http']['request_fulluri'] = true;
            if (!empty($p['user'])) {
                $opts['http']['header'] .= 'Proxy-Authorization: Basic ' . base64_encode($p['user'] . ':' . ($p['pass'] ?? '')) . "\r\n";
            }
        }
    }
    $ca = getenv('SSL_CERT_FILE') ?: '';
    if ($ca !== '' && is_file($ca)) $opts['ssl']['cafile'] = $ca;
    $ctx = stream_context_create($opts);
    $html = @file_get_contents($url, false, $ctx);
    if ($html === false || strlen($html) < 1000) return false;
    return $html;
}

/* ---------- parser halaman bioskop jadwalnonton ----------
   Sengaja ditulis dengan regex murni (tanpa DOMDocument) supaya jalan di
   semua build PHP, termasuk yang tanpa ekstensi php-xml.
   Struktur halaman (terverifikasi dari HTML asli):
   <div class="sched_desc">
     <h2><a>3726 MDPL</a><span class="rating">13+</span></h2>
     <p>Adventure, Drama, Romance - 94 Menit</p>
     <p class="mtom10">Jadwal film ... hari ini</p>
     <span class="showgroup">Reguler 2D</span>
     <span class="htm">... Tiket Rp 65.000</span>
     <ul class="usch"><li class="active">12:20</li>...</ul>
     ... (bisa ada beberapa showgroup per film)
   </div> */
function parseCinemaPage($html, $cinemaId, $date, $sourceUrl, $filmByNorm) {
    $movies = [];
    /* tiap film diawali <h2><a ...>Judul</a> */
    if (!preg_match_all('/<h2>\s*<a[^>]*>([^<]+)<\/a>/i', $html, $titles, PREG_OFFSET_CAPTURE)) {
        return null;
    }
    $count = count($titles[1]);
    for ($i = 0; $i < $count; $i++) {
        $title = trim(html_entity_decode($titles[1][$i][0], ENT_QUOTES, 'UTF-8'));
        if ($title === '') continue;
        $start = $titles[1][$i][1];
        $end = ($i + 1 < $count) ? $titles[1][$i + 1][1] : strlen($html);
        $seg = substr($html, $start, $end - $start);
        $groups = [];
        /* tiap grup tayang: showgroup + harga + daftar jam */
        if (preg_match_all(
            '/<span class="showgroup"[^>]*>([^<]+)<\/span>\s*<span class="htm">.*?Tiket Rp\s*([\d\.]+)<\/span>\s*<ul[^>]*class="usch"[^>]*>(.*?)<\/ul>/is',
            $seg, $gm, PREG_SET_ORDER
        )) {
            foreach ($gm as $g) {
                $format = trim(html_entity_decode($g[1], ENT_QUOTES, 'UTF-8'));
                $price = cleanPrice($g[2]);
                $times = [];
                if (preg_match_all('/<li[^>]*>(\d{1,2}:\d{2})<\/li>/', $g[3], $tm)) {
                    foreach ($tm[1] as $t) {
                        $t = cleanTime($t);
                        if ($t !== null && !in_array($t, $times, true)) $times[] = $t;
                    }
                }
                sort($times);
                if ($format !== '' && $price > 0 && count($times) > 0) {
                    $groups[] = ['format' => $format, 'price' => $price, 'times' => $times];
                }
            }
        }
        if (count($groups) === 0) continue;
        $movies[] = [
            'title' => $title,
            'catalogId' => matchCatalogId($title, $filmByNorm),
            'groups' => $groups,
        ];
    }
    if (count($movies) === 0) return null;
    return [
        'cinemaId' => $cinemaId,
        'showDate' => $date,
        'sourceUrl' => $sourceUrl,
        'fetchedAt' => gmdate('Y-m-d\TH:i:s\Z'),
        'movies' => $movies,
    ];
}

/* ---------- fetch semua bioskop (berurutan, dengan anggaran waktu) ---------- */
$ymd = str_replace('-', '', $date);
$fresh = [];
$failed = [];
$started = time();
foreach ($cinemas as $c) {
    $cid = $c['id'] ?? '';
    if ($cid === '' || empty($sourceUrl[$cid])) { $failed[] = $cid; continue; }
    if ((time() - $started) >= $GLOBAL_BUDGET) { $failed[] = $cid; continue; }
    $url = $sourceUrl[$cid] . '?date=' . $ymd;
    $html = fetchPage($url, $PER_PAGE_TIMEOUT);
    if ($html === false) { $failed[] = $cid; continue; }
    $parsed = parseCinemaPage($html, $cid, $date, $sourceUrl[$cid], $filmByNorm);
    if ($parsed === null) { $failed[] = $cid; continue; }
    $fresh[] = $parsed;
}

$nowWib = date('H:i');
$nowIso = gmdate('Y-m-d\TH:i:s\Z');

/* ---------- sukses (minimal 1 bioskop) ---------- */
if (count($fresh) > 0) {
    $schedules = $fresh;
    // bioskop yang gagal fetch: pakai snapshot tanggal itu kalau ada
    $snapByCinema = [];
    foreach ($snapshotForDate as $s) $snapByCinema[$s['cinemaId']] = $s;
    foreach ($failed as $cid) {
        if (isset($snapByCinema[$cid])) $schedules[] = $snapByCinema[$cid];
    }
    // urutan tetap seperti data.json
    $order = array_column($cinemas, 'id');
    usort($schedules, function ($a, $b) use ($order) {
        $ia = array_search($a['cinemaId'], $order, true);
        $ib = array_search($b['cinemaId'], $order, true);
        return ($ia === false ? 99 : $ia) <=> ($ib === false ? 99 : $ib);
    });
    $cache['dates'][$date] = [
        'timestamp' => time(),
        'fetchedAt' => $nowIso,
        'fetchedAtWib' => $nowWib,
        'schedules' => $schedules,
    ];
    writeCache($cache);
    out([
        'ok' => true, 'date' => $date,
        'fetchedAt' => $nowIso, 'fetchedAtWib' => $nowWib,
        'fromCache' => false, 'stale' => false,
        'partial' => count($failed) > 0,
        'failedCinemas' => array_values(array_filter($failed)),
        'schedules' => $schedules,
        'source' => 'jadwalnonton.com',
    ]);
}

/* ---------- fetch gagal total: cache lama, lalu snapshot ---------- */
if ($entry && !empty($entry['schedules']) && is_array($entry['schedules'])) {
    out([
        'ok' => true, 'date' => $date,
        'fetchedAt' => $entry['fetchedAt'] ?? '',
        'fetchedAtWib' => $entry['fetchedAtWib'] ?? '',
        'fromCache' => true, 'stale' => true, 'partial' => false,
        'failedCinemas' => array_values(array_filter($failed)),
        'schedules' => $entry['schedules'],
        'source' => 'jadwalnonton.com',
    ]);
}
if (count($snapshotForDate) > 0) {
    out([
        'ok' => true, 'date' => $date,
        'fetchedAt' => $snapshotForDate[0]['fetchedAt'] ?? '',
        'fetchedAtWib' => '',
        'fromCache' => false, 'stale' => true, 'partial' => false,
        'failedCinemas' => array_values(array_filter($failed)),
        'schedules' => $snapshotForDate,
        'source' => 'snapshot',
    ]);
}
out(['ok' => false, 'error' => 'Jadwal tidak bisa diambil dari jadwalnonton.com dan belum ada cache/snapshot untuk tanggal ini', 'date' => $date, 'schedules' => []], 502);
