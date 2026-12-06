<?php
/* aanjutawan tiket — Panel Admin (HANYA untuk admin, bukan pelanggan)
   Login pakai akun biasa: email dan sandi.
   - Kunjungan pertama (belum ada akun): admin membuat akun sendiri dengan
     email + sandi. Sandi disimpan HANYA sebagai hash di data/config.php
     (file PHP, tidak pernah tersimpan atau tampil sebagai teks).
   - Kunjungan berikutnya: login cukup dengan email dan sandi itu, lalu
     session PHP aktif sampai logout.
   - Daftar semua pesanan (terbaru dulu) dari data/orders.json, lengkap
     dengan nama, nomor WhatsApp, detail pesanan, dan ubah status.
   - Tidak ada PIN, tidak ada token/kode setup sekali pakai.
   - JANGAN tautkan halaman ini dari index.html / situs pelanggan. */
session_start();

$DATA_DIR   = __DIR__ . '/data';
$CONFIG     = $DATA_DIR . '/config.php';
$STORE      = $DATA_DIR . '/orders.json';
$MAX_FAILS  = 5;
$LOCK_SECS  = 60;

function esc($s) {
    return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');
}
function waNumber($phone) {
    $d = preg_replace('/[^0-9]/', '', (string)$phone);
    if (strpos($d, '0') === 0) $d = '62' . substr($d, 1);
    return $d;
}
/* Akun admin: [email, hash] atau null kalau belum dibuat. */
function adminAccount() {
    global $CONFIG;
    if (!is_file($CONFIG)) return null;
    $ADMIN_EMAIL = null;
    $ADMIN_PASS_HASH = null;
    include $CONFIG;
    if (!is_string($ADMIN_EMAIL) || $ADMIN_EMAIL === '') return null;
    if (!is_string($ADMIN_PASS_HASH) || $ADMIN_PASS_HASH === '') return null;
    return [$ADMIN_EMAIL, $ADMIN_PASS_HASH];
}
function tooManyFails() {
    global $MAX_FAILS, $LOCK_SECS;
    $fails = (int)($_SESSION['ajt_fails'] ?? 0);
    $last  = (int)($_SESSION['ajt_last_fail'] ?? 0);
    return $fails >= $MAX_FAILS && (time() - $last) < $LOCK_SECS;
}
function noteFail() {
    $_SESSION['ajt_fails'] = (int)($_SESSION['ajt_fails'] ?? 0) + 1;
    $_SESSION['ajt_last_fail'] = time();
}
function clearFails() {
    unset($_SESSION['ajt_fails'], $_SESSION['ajt_last_fail']);
}

/* ---------- logout ---------- */
if (isset($_GET['logout'])) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    header('Location: admin.php');
    exit;
}

$account = adminAccount();
$error = '';
$info  = '';

/* ---------- buat akun (hanya kalau belum ada) ---------- */
if ($account === null && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form'] ?? '') === 'setup') {
    $email  = strtolower(trim((string)($_POST['email'] ?? '')));
    $pass   = (string)($_POST['password'] ?? '');
    $pass2  = (string)($_POST['password2'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Masukkan alamat email yang valid.';
    } elseif (strlen($pass) < 8) {
        $error = 'Sandi minimal 8 karakter.';
    } elseif ($pass !== $pass2) {
        $error = 'Konfirmasi sandi tidak sama. Coba lagi.';
    } else {
        if (!is_dir($DATA_DIR) && !mkdir($DATA_DIR, 0755, true)) {
            $error = 'Gagal menyiapkan folder data.';
        } else {
            $php = "<?php\n/* Akun admin aanjutawan tiket — JANGAN dibagikan atau dihapus. */\n/* Sandi hanya disimpan sebagai hash, tidak pernah sebagai teks. */\n\$ADMIN_EMAIL = '" . str_replace("'", "\\'", $email) . "';\n\$ADMIN_PASS_HASH = '" . password_hash($pass, PASSWORD_DEFAULT) . "';\n";
            $tmp = $DATA_DIR . '/config.tmp.' . getmypid();
            if (file_put_contents($tmp, $php, LOCK_EX) !== false && rename($tmp, $CONFIG)) {
                @chmod($CONFIG, 0600);
                $account = adminAccount();
                $info = 'Akun admin berhasil dibuat. Selanjutnya login dengan email dan sandi ini.';
            } else {
                $error = 'Gagal menyimpan akun. Coba lagi.';
            }
        }
    }
}

/* ---------- login ---------- */
if ($account !== null && empty($_SESSION['ajt_admin']) && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form'] ?? '') === 'login') {
    if (tooManyFails()) {
        $error = 'Terlalu banyak percobaan gagal. Tunggu 1 menit lalu coba lagi.';
    } else {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $pass  = (string)($_POST['password'] ?? '');
        [$storedEmail, $storedHash] = $account;
        if (hash_equals($storedEmail, $email) && password_verify($pass, $storedHash)) {
            session_regenerate_id(true);
            $_SESSION['ajt_admin'] = true;
            $_SESSION['ajt_csrf'] = bin2hex(random_bytes(16));
            clearFails();
            header('Location: admin.php');
            exit;
        }
        noteFail();
        $error = 'Email atau sandi salah. Coba lagi.';
    }
}

$loggedIn = !empty($_SESSION['ajt_admin']) && $_SESSION['ajt_admin'] === true;

/* ---------- baca pesanan (hanya kalau login) ---------- */
$orders = [];
if ($loggedIn && is_file($STORE)) {
    $decoded = json_decode(file_get_contents($STORE), true);
    if (is_array($decoded)) $orders = $decoded;
}
$counts = ['total' => count($orders), 'baru' => 0, 'dikonfirmasi' => 0, 'sudah bayar' => 0, 'dibatalkan' => 0];
foreach ($orders as $o) {
    $s = $o['status'] ?? 'baru';
    if (isset($counts[$s])) $counts[$s]++;
}
$csrf = $loggedIn ? (string)($_SESSION['ajt_csrf'] ?? '') : '';

/* ---------- film tambahan admin ---------- */
$customFilms = [];
$customSched = [];
$cinemaOptions = [];
$cinemaNameById = [];
if ($loggedIn) {
    $cf = $DATA_DIR . '/custom-films.json';
    if (is_file($cf)) {
        $d = json_decode(file_get_contents($cf), true);
        if (is_array($d)) {
            $customFilms = isset($d['films']) && is_array($d['films']) ? $d['films'] : [];
            $customSched = isset($d['schedules']) && is_array($d['schedules']) ? $d['schedules'] : [];
        }
    }
    $dj = json_decode(@file_get_contents(__DIR__ . '/data.json'), true);
    if (is_array($dj)) foreach (($dj['cinemas'] ?? []) as $c) $cinemaOptions[] = $c;
    if (!$cinemaOptions) {
        $cinemaOptions = [
            ['id' => 'cgv-raya-padang', 'name' => 'CGV Raya Padang'],
            ['id' => 'basko-city-mall-xxi', 'name' => 'Basko City Mall XXI'],
            ['id' => 'plaza-andalas-xxi', 'name' => 'Plaza Andalas XXI'],
            ['id' => 'transmart-padang-xxi', 'name' => 'Transmart Padang XXI'],
        ];
    }
    foreach ($cinemaOptions as $c) $cinemaNameById[$c['id']] = $c['name'];
}
function filmShowtimes($id, $schedules, $cinemaNameById) {
    $out = [];
    foreach ($schedules as $s) {
        foreach (($s['movies'] ?? []) as $m) {
            if ((string)($m['catalogId'] ?? '') !== (string)$id) continue;
            foreach (($m['groups'] ?? []) as $g) {
                $out[] = ($cinemaNameById[$s['cinemaId']] ?? $s['cinemaId']) . ' · ' . ($s['showDate'] ?? '') . ' · ' . ($g['format'] ?? '') . ' · Rp' . number_format((int)($g['price'] ?? 0), 0, ',', '.') . ' · ' . implode(', ', (array)($g['times'] ?? []));
            }
        }
    }
    return $out;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title>Panel Admin — aanjutawan tiket</title>
<meta name="robots" content="noindex, nofollow">
<style>
[hidden]{display:none !important}
:root{--navy:#0a1e46;--navy-2:#0d2a5e;--blue:#1b7ae0;--blue-dark:#125fb8;--ink:#12203a;--muted:#66748c;--line:#e2e8f2;--bg:#f2f5fa;--card:#fff;--green:#1e9e62;--red:#d33;--amber:#b7791f}
*{box-sizing:border-box}
body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;background:var(--bg);color:var(--ink)}
a{color:var(--blue)}
header{background:linear-gradient(135deg,var(--navy),var(--navy-2));color:#fff;padding:16px}
header .in{max-width:960px;margin:0 auto;display:flex;align-items:center;justify-content:space-between;gap:12px}
header strong{font-size:18px}
header small{display:block;color:#bcd6ff;font-size:12px}
.logout{background:rgba(255,255,255,.14);border:1px solid rgba(255,255,255,.4);color:#fff;border-radius:999px;padding:8px 14px;font-size:13px;text-decoration:none}
main{max-width:960px;margin:0 auto;padding:16px}
.card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:18px;margin-top:14px}
.card h2{margin:0 0 6px;font-size:17px}
.card p{font-size:14px;line-height:1.6;color:var(--muted);margin:6px 0}
.field{margin-bottom:12px}
.field label{display:block;font-size:13px;font-weight:700;margin-bottom:5px}
.field input,.field select,.field textarea{width:100%;padding:12px;border:1px solid var(--line);border-radius:10px;font-size:15px;font-family:inherit}
.field .hint{font-size:12px;color:var(--muted);margin:4px 0 0;line-height:1.5}
.tabs{display:flex;gap:8px;margin-top:14px}
.tab{flex:1;padding:12px;border:1px solid var(--line);background:#fff;border-radius:12px;font-size:14px;font-weight:800;cursor:pointer;color:var(--ink)}
.tab.active{background:var(--navy);border-color:var(--navy);color:#fff}
.btn{width:100%;padding:14px;border:none;border-radius:12px;background:var(--blue);color:#fff;font-size:15px;font-weight:800;cursor:pointer}
.err{background:#fdecec;border:1px solid #f0b4b4;color:#a11;border-radius:10px;padding:10px 12px;font-size:14px;margin-bottom:12px}
.ok{background:#e9f7ef;border:1px solid #a8dcc0;color:#146c43;border-radius:10px;padding:10px 12px;font-size:14px;margin-bottom:12px}
.stats{display:flex;gap:8px;flex-wrap:wrap;margin-top:14px}
.stat{flex:1;min-width:90px;background:#fff;border:1px solid var(--line);border-radius:12px;padding:10px 12px;text-align:center}
.stat b{display:block;font-size:20px}
.stat span{font-size:12px;color:var(--muted)}
.filters{display:flex;gap:8px;flex-wrap:wrap;margin-top:14px}
.filters input,.filters select{flex:1;min-width:140px;padding:11px;border:1px solid var(--line);border-radius:10px;font-size:14px;font-family:inherit}
.order{background:#fff;border:1px solid var(--line);border-radius:14px;padding:14px;margin-top:10px;font-size:14px;line-height:1.65}
.order .top{display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;align-items:center}
.order .code{font-weight:800;color:var(--navy);font-size:15px}
.pill{display:inline-block;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:800}
.pill.baru{background:#fff3cd;color:#7a5b00}
.pill.dikonfirmasi{background:#dbeafe;color:#125fb8}
.pill.sudah-bayar{background:#dcfce7;color:#146c43}
.pill.dibatalkan{background:#fee2e2;color:#a11}
.order .wa{display:inline-block;margin-top:6px;background:#25d366;color:#fff;text-decoration:none;font-weight:700;padding:8px 12px;border-radius:10px;font-size:13px}
.actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}
.actions button{flex:1;min-width:110px;padding:10px;border-radius:10px;border:1px solid var(--line);background:#fff;font-size:13px;font-weight:700;cursor:pointer}
.actions button.confirm{border-color:var(--blue);color:var(--blue-dark)}
.actions button.paid{border-color:var(--green);color:var(--green)}
.actions button.cancel{border-color:#f0b4b4;color:var(--red)}
.actions button:disabled{opacity:.45;cursor:not-allowed}
.empty{background:#fff;border:1px dashed var(--line);border-radius:14px;padding:18px;margin-top:12px;font-size:14px;color:var(--muted)}
.note{font-size:12px;color:var(--muted);line-height:1.6;margin-top:16px}
</style>
</head>
<body>
<header><div class="in">
  <div><strong>🎬 Panel Admin — aanjutawan tiket</strong><small>Hanya untuk admin · jangan bagikan tautan ini</small></div>
  <?php if ($loggedIn): ?><a class="logout" href="admin.php?logout=1">Keluar</a><?php endif; ?>
</div></header>
<main>

<?php if (!$loggedIn && $account === null): ?>
  <div class="card">
    <h2>Buat Akun Admin (sekali saja)</h2>
    <p>Ini kunjungan pertama ke panel admin. Buat akun admin dengan <strong>email dan sandi</strong> — sandi minimal 8 karakter dan hanya disimpan sebagai hash di server, tidak pernah tersimpan sebagai teks. Setelah akun dibuat, login berikutnya cukup dengan email dan sandi ini.</p>
    <?php if ($error): ?><div class="err"><?= esc($error) ?></div><?php endif; ?>
    <?php if ($info): ?><div class="ok"><?= esc($info) ?></div><?php endif; ?>
    <form method="post" action="admin.php">
      <input type="hidden" name="form" value="setup">
      <div class="field"><label for="email">Email admin</label>
        <input id="email" name="email" type="email" placeholder="nama@email.com" autocomplete="username" required></div>
      <div class="field"><label for="password">Sandi (minimal 8 karakter)</label>
        <input id="password" name="password" type="password" autocomplete="new-password" required></div>
      <div class="field"><label for="password2">Ulangi sandi</label>
        <input id="password2" name="password2" type="password" autocomplete="new-password" required></div>
      <button class="btn" type="submit">Buat Akun Admin</button>
    </form>
  </div>

<?php elseif (!$loggedIn): ?>
  <div class="card">
    <h2>Masuk Panel Admin</h2>
    <p>Login dengan email dan sandi akun admin untuk melihat semua pesanan pelanggan.</p>
    <?php if ($error): ?><div class="err"><?= esc($error) ?></div><?php endif; ?>
    <?php if ($info): ?><div class="ok"><?= esc($info) ?></div><?php endif; ?>
    <form method="post" action="admin.php">
      <input type="hidden" name="form" value="login">
      <div class="field"><label for="email">Email</label>
        <input id="email" name="email" type="email" placeholder="nama@email.com" autocomplete="username" required autofocus></div>
      <div class="field"><label for="password">Sandi</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required></div>
      <button class="btn" type="submit">Masuk</button>
    </form>
    <p class="note">Lupa sandi? Hapus file <code>data/config.php</code> lewat File Manager Hostinger, lalu buka lagi halaman ini untuk membuat akun admin baru.</p>
  </div>

<?php else: ?>
  <div class="tabs">
    <button type="button" class="tab active" data-view="ordersView">📋 Pesanan</button>
    <button type="button" class="tab" data-view="filmsView">🎬 Tambah Film</button>
  </div>

  <div id="ordersView">
  <div class="stats">
    <div class="stat"><b><?= $counts['total'] ?></b><span>Total pesanan</span></div>
    <div class="stat"><b><?= $counts['baru'] ?></b><span>Baru</span></div>
    <div class="stat"><b><?= $counts['dikonfirmasi'] ?></b><span>Dikonfirmasi</span></div>
    <div class="stat"><b><?= $counts['sudah bayar'] ?></b><span>Sudah bayar</span></div>
    <div class="stat"><b><?= $counts['dibatalkan'] ?></b><span>Dibatalkan</span></div>
  </div>

  <div class="filters">
    <input id="q" type="search" placeholder="Cari nama, HP, film, atau kode booking…" aria-label="Cari pesanan">
    <input id="fDate" type="date" aria-label="Filter tanggal tayang">
    <select id="fStatus" aria-label="Filter status">
      <option value="">Semua status</option>
      <option value="baru">Baru</option>
      <option value="dikonfirmasi">Dikonfirmasi</option>
      <option value="sudah bayar">Sudah bayar</option>
      <option value="dibatalkan">Dibatalkan</option>
    </select>
  </div>

  <div id="orderList">
  <?php if (!$orders): ?>
    <div class="empty">Belum ada pesanan yang masuk ke panel admin. Pesanan baru dari situs akan muncul di sini setelah pelanggan konfirmasi.</div>
  <?php endif; ?>
  <?php foreach ($orders as $o):
    $status = $o['status'] ?? 'baru';
    $pillCls = str_replace(' ', '-', $status);
    $want = implode(', ', (array)($o['desiredSeats'] ?? $o['seats'] ?? []));
    $back = implode(', ', (array)($o['backupSeats'] ?? []));
    $wa = waNumber($o['phone'] ?? '');
    $created = $o['createdAt'] ?? '';
    $createdLocal = $created !== '' ? date('d M Y H:i', strtotime($created) + 7 * 3600) . ' WIB' : '—';
    $hay = strtolower(($o['name'] ?? '') . ' ' . ($o['phone'] ?? '') . ' ' . ($o['filmTitle'] ?? '') . ' ' . ($o['code'] ?? ''));
  ?>
    <article class="order" data-hay="<?= esc($hay) ?>" data-date="<?= esc($o['showDate'] ?? '') ?>" data-status="<?= esc($status) ?>">
      <div class="top"><span class="code"><?= esc($o['code'] ?? '') ?></span>
        <span class="pill <?= esc($pillCls) ?>" data-pill><?= esc($status) ?></span></div>
      <div><strong><?= esc($o['name'] ?? '') ?></strong> · HP: <?= esc($o['phone'] ?? '') ?>
        <?php if ($wa !== ''): ?> <a class="wa" href="https://wa.me/<?= esc($wa) ?>" target="_blank" rel="noopener">Chat WhatsApp ↗</a><?php endif; ?></div>
      <div><strong><?= esc($o['filmTitle'] ?? '') ?></strong> — <?= esc($o['cinemaName'] ?? '') ?></div>
      <div><?= esc($o['showDate'] ?? '') ?> · <?= esc($o['showTime'] ?? '') ?> · <?= esc($o['format'] ?? '') ?></div>
      <div>Kursi yang diinginkan: <strong><?= esc($want) ?></strong> (<?= (int)($o['seatCount'] ?? count((array)($o['desiredSeats'] ?? []))) ?> kursi)</div>
      <div>Kursi cadangan: <strong><?= $back !== '' ? esc($back) : '—' ?></strong></div>
      <div>Total: <strong>Rp<?= number_format((int)($o['total'] ?? 0), 0, ',', '.') ?></strong> · Dipesan: <?= esc($createdLocal) ?></div>
      <div class="actions">
        <button type="button" class="confirm" data-code="<?= esc($o['code'] ?? '') ?>" data-status="dikonfirmasi">✓ Dikonfirmasi</button>
        <button type="button" class="paid" data-code="<?= esc($o['code'] ?? '') ?>" data-status="sudah bayar">✓ Sudah Bayar</button>
        <button type="button" class="cancel" data-code="<?= esc($o['code'] ?? '') ?>" data-status="dibatalkan">✕ Dibatalkan</button>
      </div>
    </article>
  <?php endforeach; ?>
  </div>
  <p class="note">Pesanan diurutkan dari yang terbaru. Status tersimpan di server — pelanggan tidak melihat panel ini. Kalau ada pesanan yang masuk lewat WhatsApp tapi tidak muncul di sini, itu pesanan dari versi situs lama (sebelum panel admin dipasang) atau dari browser yang gagal menghubungi server saat konfirmasi.</p>
  </div><!-- /ordersView -->

  <div id="filmsView" hidden>
    <div class="card">
      <h2>Tambah Film Baru</h2>
      <p>Film yang ditambahkan di sini langsung tampil di website yang sedang live (rail "Sedang Tayang" dan detail film) tanpa perlu upload manual. Film ditandai "Ditambahkan admin" supaya penonton tahu itu film tambahan.</p>
      <div id="filmMsg"></div>
      <form id="addFilmForm">
        <div class="field"><label for="fTitle">Judul film *</label>
          <input id="fTitle" type="text" placeholder="Contoh: Avatar: Fire and Ash" required></div>
        <div class="field"><label for="fCode">Kode film *</label>
          <input id="fCode" type="text" placeholder="Contoh: AVATAR-3" required>
          <p class="hint">Kode unik, huruf/angka/dash saja. Dipakai sebagai identitas film — tidak boleh sama dengan kode film yang sudah ada.</p></div>
        <div class="field"><label for="fPoster">URL poster</label>
          <input id="fPoster" type="url" placeholder="https://..."></div>
        <div class="field"><label for="fSynopsis">Sinopsis singkat</label>
          <textarea id="fSynopsis" rows="3" placeholder="Cerita film secara singkat…"></textarea></div>
        <div class="field"><label for="fGenre">Genre</label>
          <input id="fGenre" type="text" placeholder="Contoh: Aksi"></div>
        <div class="field"><label for="fDuration">Durasi (menit) *</label>
          <input id="fDuration" type="number" min="1" max="600" placeholder="120" required></div>
        <h3 style="margin:16px 0 6px;font-size:15px">Jam tayang awal (opsional)</h3>
        <p style="font-size:13px;color:var(--muted);margin:0 0 10px">Kalau diisi, film langsung punya jadwal tayang di bioskop itu. Kalau dikosongkan, film hanya tampil di katalog — jadwal bisa ditambah belakangan lewat jadwal otomatis / edit manual.</p>
        <div class="field"><label for="fCinema">Bioskop</label>
          <select id="fCinema">
            <?php foreach ($cinemaOptions as $c): ?><option value="<?= esc($c['id']) ?>"><?= esc($c['name']) ?></option><?php endforeach; ?>
          </select></div>
        <div class="field"><label for="fDate">Tanggal tayang</label>
          <input id="fDate" type="date" value="<?= esc(date('Y-m-d', time() + 7 * 3600)) ?>"></div>
        <div class="field"><label for="fFormat">Format</label>
          <input id="fFormat" type="text" placeholder="Contoh: Reguler 2D"></div>
        <div class="field"><label for="fPrice">Harga tiket (Rp)</label>
          <input id="fPrice" type="number" min="0" placeholder="65000"></div>
        <div class="field"><label for="fTimes">Jam tayang</label>
          <input id="fTimes" type="text" placeholder="Contoh: 13:30, 16:25">
          <p class="hint">Pisahkan dengan koma. Kosongkan semua kolom jam tayang kalau film belum ada jadwalnya.</p></div>
        <button class="btn" type="submit">Simpan Film</button>
      </form>
    </div>

    <div class="card">
      <h2>Film Tambahan (<?= count($customFilms) ?>)</h2>
      <?php if (!$customFilms): ?>
        <p class="note">Belum ada film tambahan. Film yang kamu tambah akan muncul di sini dan langsung tampil di website.</p>
      <?php endif; ?>
      <?php foreach ($customFilms as $cf):
        $sts = filmShowtimes($cf['id'], $customSched, $cinemaNameById);
      ?>
        <div class="order">
          <div class="top"><span class="code"><?= esc($cf['title']) ?></span><span class="pill baru"><?= esc($cf['id']) ?></span></div>
          <div><?= esc($cf['genre'] ?? '') ?> · <?= (int)($cf['durationMin'] ?? 0) ?> menit</div>
          <?php if (!empty($cf['poster'])): ?><div><a href="<?= esc($cf['poster']) ?>" target="_blank" rel="noopener">Lihat poster ↗</a></div><?php endif; ?>
          <?php if ($sts): ?><div>Tayang: <?= esc(implode(' | ', $sts)) ?></div><?php endif; ?>
          <div class="actions"><button type="button" class="cancel" data-delfilm="<?= esc($cf['id']) ?>">✕ Hapus Film</button></div>
        </div>
      <?php endforeach; ?>
    </div>
  </div><!-- /filmsView -->
<?php endif; ?>

</main>
<script>
(function () {
  var CSRF = <?= json_encode($csrf) ?>;
  var q = document.getElementById('q');
  var fDate = document.getElementById('fDate');
  var fStatus = document.getElementById('fStatus');
  function applyFilters() {
    if (!q) return;
    var needle = q.value.trim().toLowerCase();
    var d = fDate.value, s = fStatus.value;
    document.querySelectorAll('#orderList .order').forEach(function (el) {
      var ok = true;
      if (needle && el.getAttribute('data-hay').indexOf(needle) === -1) ok = false;
      if (d && el.getAttribute('data-date') !== d) ok = false;
      if (s && el.getAttribute('data-status') !== s) ok = false;
      el.style.display = ok ? '' : 'none';
    });
  }
  if (q) {
    q.addEventListener('input', applyFilters);
    fDate.addEventListener('change', applyFilters);
    fStatus.addEventListener('change', applyFilters);
  }
  document.querySelectorAll('#orderList .actions button').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var code = btn.getAttribute('data-code');
      var status = btn.getAttribute('data-status');
      if (status === 'dibatalkan' && !confirm('Batalkan pesanan ' + code + '?')) return;
      btn.disabled = true;
      fetch('api/admin.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
        body: JSON.stringify({ action: 'setStatus', code: code, status: status })
      }).then(function (r) { return r.json(); }).then(function (res) {
        if (!res.ok) { alert(res.error || 'Gagal mengubah status.'); btn.disabled = false; return; }
        var card = btn.closest('.order');
        card.setAttribute('data-status', status);
        var pill = card.querySelector('[data-pill]');
        pill.textContent = status;
        pill.className = 'pill ' + status.replace(/ /g, '-');
        applyFilters();
      }).catch(function () {
        alert('Gagal menghubungi server. Coba lagi.');
        btn.disabled = false;
      });
    });
  });
  /* Tabs Pesanan / Tambah Film */
  document.querySelectorAll('.tab').forEach(function (tab) {
    tab.addEventListener('click', function () {
      document.querySelectorAll('.tab').forEach(function (t) { t.classList.toggle('active', t === tab); });
      document.getElementById('ordersView').hidden = tab.getAttribute('data-view') !== 'ordersView';
      document.getElementById('filmsView').hidden = tab.getAttribute('data-view') !== 'filmsView';
    });
  });
  /* Form tambah film */
  var addForm = document.getElementById('addFilmForm');
  if (addForm) {
    addForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var msg = document.getElementById('filmMsg');
      var film = {
        id: document.getElementById('fCode').value.trim(),
        title: document.getElementById('fTitle').value.trim(),
        poster: document.getElementById('fPoster').value.trim(),
        synopsis: document.getElementById('fSynopsis').value.trim(),
        genre: document.getElementById('fGenre').value.trim(),
        durationMin: parseInt(document.getElementById('fDuration').value, 10) || 0
      };
      var cinemaId = document.getElementById('fCinema').value;
      var showDate = document.getElementById('fDate').value;
      var format = document.getElementById('fFormat').value.trim();
      var price = parseInt(document.getElementById('fPrice').value, 10) || 0;
      var times = document.getElementById('fTimes').value;
      var body = { action: 'add', film: film };
      if (cinemaId && showDate && format && price > 0 && times.trim() !== '') {
        body.showtime = { cinemaId: cinemaId, showDate: showDate, format: format, price: price, times: times };
      }
      msg.innerHTML = '';
      fetch('api/custom-films.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
        body: JSON.stringify(body)
      }).then(function (r) { return r.json(); }).then(function (res) {
        if (!res.ok) { msg.innerHTML = '<div class="err">' + (res.error || 'Gagal menyimpan film.') + '</div>'; return; }
        msg.innerHTML = '<div class="ok">Film "' + film.title.replace(/</g, '&lt;') + '" tersimpan dan langsung tampil di website.</div>';
        addForm.reset();
        setTimeout(function () { location.reload(); }, 900);
      }).catch(function () {
        msg.innerHTML = '<div class="err">Gagal menghubungi server. Coba lagi.</div>';
      });
    });
  }
  /* Hapus film tambahan */
  document.querySelectorAll('[data-delfilm]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var id = btn.getAttribute('data-delfilm');
      if (!confirm('Hapus film tambahan "' + id + '" dari website?')) return;
      btn.disabled = true;
      fetch('api/custom-films.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
        body: JSON.stringify({ action: 'delete', id: id })
      }).then(function (r) { return r.json(); }).then(function (res) {
        if (!res.ok) { alert(res.error || 'Gagal menghapus film.'); btn.disabled = false; return; }
        location.reload();
      }).catch(function () { alert('Gagal menghubungi server. Coba lagi.'); btn.disabled = false; });
    });
  });
})();
</script>
</body>
</html>
