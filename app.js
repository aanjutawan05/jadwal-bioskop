/* aanjutawan tiket — static build v1.2
   Data comes from data.json (embedded snapshot, 6 Dec 2026).
   No login, no server. Orders are stored in this browser only (localStorage).
   Seats are typed manually by the customer (desired + backup seats);
   real seats are checked by the customer on TIX ID via the generic link.
   v1.2: confirmed orders are also POSTed (fire-and-forget) to api/order.php
   so the admin panel on Hostinger can list all buyers. If that POST fails,
   the WhatsApp order still works — the failure is only logged to console.
   v1.2: schedules auto-refresh on every visit via api/schedule.php
   (server fetches jadwalnonton.com, 1-hour cache; falls back to the
   snapshot in data.json when the source cannot be reached). Film strip
   always starts from today. Admin-added films (api/custom-films.php)
   are merged into the catalog and shown with an "admin" badge.
   Assets are loaded with ?v=1.2 so browsers never serve stale cached
   copies after an update. */
(function () {
  'use strict';

  var ASSET_V = '1.2';      // naikkan setiap kali app.js / styles.css / data.json berubah
  var DATA = null;
  var CUSTOM_SCHEDULES = []; // jadwal film tambahan dari admin (api/custom-films.php)
  var scheduleLive = { mode: 'snapshot', fetchedAtWib: '', date: '' }; // fresh | cache | snapshot
  var liveReqId = 0;
  var state = {
    city: 'Padang',
    chain: 'ALL',            // ALL | CGV | XXI
    cinemaId: 'basko-city-mall-xxi',
    date: '2026-12-06',
    query: '',
    booking: null,           // {filmTitle, catalogId, format, price, time, desiredText, backupText, step, name, phone, order}
    detailFilmId: null
  };

  var ORDERS_KEY = 'ajt_orders_v1';
  var TIX_URL = 'https://app.tix.id';
  var DOW = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
  var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

  function $(id) { return document.getElementById(id); }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function fmt(n) { return 'Rp' + Number(n).toLocaleString('id-ID'); }
  function norm(s) { return String(s || '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim(); }
  function filmById(id) { return DATA.films.find(function (f) { return f.id === id; }) || null; }
  function cinemaById(id) { return DATA.cinemas.find(function (c) { return c.id === id; }) || null; }
  function cinema() { return cinemaById(state.cinemaId); }
  /* Jadwal = snapshot data.json + jadwal live (api/schedule.php, sudah
     digabung ke DATA.schedules) + jadwal film tambahan admin. */
  function scheduleFor(cinemaId, date) {
    var base = DATA.schedules.find(function (s) { return s.cinemaId === cinemaId && s.showDate === date; }) || null;
    var custom = CUSTOM_SCHEDULES.filter(function (s) { return s.cinemaId === cinemaId && s.showDate === date; });
    if (!custom.length) return base;
    var merged = base ? JSON.parse(JSON.stringify(base)) : { cinemaId: cinemaId, showDate: date, sourceUrl: '', fetchedAt: '', movies: [] };
    custom.forEach(function (cs) {
      cs.movies.forEach(function (m) {
        var ex = null;
        merged.movies.forEach(function (x) { if (x.catalogId === m.catalogId) ex = x; });
        if (ex) { m.groups.forEach(function (g) { ex.groups.push(g); }); }
        else merged.movies.push(m);
      });
    });
    merged.custom = true;
    return merged;
  }
  function todayStr() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }
  function stripFrom(startStr) {
    var out = [], d = new Date(startStr + 'T00:00:00');
    for (var i = 0; i < 7; i++) {
      var x = new Date(d.getTime() + i * 86400000);
      out.push(x.getFullYear() + '-' + String(x.getMonth() + 1).padStart(2, '0') + '-' + String(x.getDate()).padStart(2, '0'));
    }
    return out;
  }
  /* ---------- jadwal live dari server (jadwalnonton.com, cache 1 jam) ----------
     Dipanggil saat halaman dibuka dan setiap ganti tanggal. Kalau server
     tidak bisa dijangkau / lambat, jadwal snapshot data.json tetap dipakai
     dan labelnya jujur menyebut itu jadwal tersimpan. Timeout 20 detik
     via Promise.race (tanpa AbortController). */
  function refreshLiveSchedule(date) {
    var myId = ++liveReqId;
    var p = fetch('api/schedule.php?date=' + encodeURIComponent(date))
      .then(function (r) { return r.json().catch(function () { return {}; }); });
    var timeout = new Promise(function (resolve) {
      setTimeout(function () { resolve({ ok: false, error: 'timeout (20 detik)' }); }, 20000);
    });
    Promise.race([p, timeout])
      .then(function (res) {
        if (myId !== liveReqId || !res || !res.ok || !Array.isArray(res.schedules)) return;
        DATA.schedules = DATA.schedules.filter(function (s) { return s.showDate !== date; });
        res.schedules.forEach(function (s) { DATA.schedules.push(s); });
        scheduleLive = {
          mode: res.stale ? 'cache' : (res.fromCache ? 'cache' : 'fresh'),
          fetchedAtWib: res.fetchedAtWib || '',
          date: date
        };
        renderSchedule();
        updateFooterSchedule();
      })
      .catch(function (e) { console.warn('Jadwal live gagal dimuat:', e); });
  }
  /* ---------- film tambahan dari admin ---------- */
  function loadCustomFilms() {
    var p = fetch('api/custom-films.php')
      .then(function (r) { return r.json().catch(function () { return {}; }); });
    var timeout = new Promise(function (resolve) {
      setTimeout(function () { resolve({ ok: false, error: 'timeout (8 detik)' }); }, 8000);
    });
    Promise.race([p, timeout])
      .then(function (res) {
        if (!res || !res.ok) return;
        (res.films || []).forEach(function (f) {
          if (!filmById(f.id)) {
            f.custom = true;
            DATA.films.push(f);
          }
        });
        CUSTOM_SCHEDULES = Array.isArray(res.schedules) ? res.schedules : [];
        renderRail();
        renderSchedule();
      })
      .catch(function (e) { console.warn('Film tambahan gagal dimuat:', e); });
  }
  function updateFooterSchedule() {
    var el = $('footerSchedule');
    if (!el) return;
    if (scheduleLive.mode === 'fresh') {
      el.textContent = '(diperbarui jam ' + scheduleLive.fetchedAtWib + ' WIB, otomatis saat halaman dibuka)';
    } else if (scheduleLive.mode === 'cache') {
      el.textContent = '(jadwal terakhir yang tersimpan, diperbarui jam ' + scheduleLive.fetchedAtWib + ' WIB)';
    }
  }

  /* ---------- manual seats: "C1, C2" -> ["C1", "C2"] (uppercased, deduped) ---------- */
  function parseSeats(text) {
    var seen = {}, out = [];
    String(text || '').split(/[,\s]+/).forEach(function (s) {
      s = s.trim().toUpperCase();
      if (s && !seen[s]) { seen[s] = true; out.push(s); }
    });
    return out;
  }
  function desiredSeats() {
    var b = state.booking;
    return b ? parseSeats(b.desiredText) : [];
  }
  function backupSeats() {
    var b = state.booking;
    return b ? parseSeats(b.backupText) : [];
  }

  /* ---------- generic TIX ID link (no cinema-specific seat counts) ---------- */
  function tixLinkHtml() {
    return '<div class="real-panel"><h4>🪑 Cek Kursi Asli</h4>' +
      '<p>Cek kursi asli langsung di TIX ID, lalu tulis kursi yang kamu mau di form pemesanan. Siapkan juga kursi cadangan kalau pilihan pertamamu sudah terisi.</p>' +
      '<a class="tix-btn" href="' + TIX_URL + '" target="_blank" rel="noopener">Cek Kursi Asli di TIX ID ↗</a></div>';
  }

  function loadOrders() {
    try { return JSON.parse(localStorage.getItem(ORDERS_KEY) || '[]'); } catch (e) { return []; }
  }
  function saveOrders(list) { localStorage.setItem(ORDERS_KEY, JSON.stringify(list)); }

  /* ---------- kirim pesanan ke server admin (fire-and-forget) ----------
     Tidak pernah memblokir pelanggan: kalau server gagal / lambat, pesanan
     tetap tersimpan di localStorage dan tetap terkirim lewat WhatsApp.
     Kegagalan hanya dicatat di console. Timeout 8 detik via Promise.race
     (tanpa AbortController, supaya tetap jalan di semua browser). */
  function postOrderToServer(order) {
    try {
      var body = JSON.stringify(order);
      var p = fetch('api/order.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: body,
        keepalive: true
      }).then(function (r) { return r.json().catch(function () { return {}; }); });
      var timeout = new Promise(function (resolve) {
        setTimeout(function () { resolve({ ok: false, error: 'timeout (8 detik)' }); }, 8000);
      });
      Promise.race([p, timeout])
        .then(function (res) {
          if (!res.ok) console.warn('Pesanan tidak tersimpan di server admin:', res.error || res);
        })
        .catch(function (e) {
          console.warn('Gagal kirim pesanan ke server admin:', e);
        });
    } catch (e) {
      console.warn('Gagal kirim pesanan ke server admin:', e);
    }
  }

  /* ---------- pricing: CGV discount, XXI unchanged ---------- */
  function calcPrice(chain, unitPrice, n) {
    var base = unitPrice * n, discount = 0, lines = [];
    if (chain === 'CGV' && n > 0) {
      var pairs = Math.floor(n / 2), rest = n % 2;
      if (pairs > 0) {
        var d = pairs * 2 * unitPrice * 0.30;
        discount += d;
        lines.push('Diskon CGV 30% x ' + pairs + ' pasang: -' + fmt(d));
      }
      if (rest > 0) {
        discount += 5000;
        lines.push('Diskon CGV tiket tunggal: -Rp5.000');
      }
    }
    return { base: base, discount: discount, total: base - discount, lines: lines };
  }

  /* ---------- render: header / pickers ---------- */
  function renderCity() {
    $('cityName').textContent = state.city;
    var sel = $('citySelect');
    sel.innerHTML = DATA.cities.map(function (c) {
      return '<option value="' + esc(c) + '"' + (c === state.city ? ' selected' : '') + '>' + esc(c) + '</option>';
    }).join('');
  }
  function renderChainTabs() {
    document.querySelectorAll('.chain-tab').forEach(function (b) {
      b.classList.toggle('active', b.getAttribute('data-chain') === state.chain);
    });
  }
  function renderCinemas() {
    var list = DATA.cinemas.filter(function (c) {
      return c.city === state.city && (state.chain === 'ALL' || c.chain === state.chain);
    });
    var box = $('cinemaChips'), note = $('cinemaNote');
    if (state.city !== 'Padang') {
      box.innerHTML = '';
      note.hidden = false;
      note.textContent = 'Jadwal untuk kota ' + state.city + ' belum ada di versi statis ini (snapshot hanya memuat Padang, 6 Des 2026). Lihat jadwal terbaru di jadwalnonton.com.';
      return;
    }
    note.hidden = false;
    note.textContent = 'CGV di Padang adalah CGV Raya Padang — bukan Transmart Padang (Transmart adalah XXI).';
    box.innerHTML = list.map(function (c) {
      return '<button type="button" class="cinema-chip' + (c.id === state.cinemaId ? ' active' : '') +
        '" data-cinema="' + c.id + '"><span class="chain-tag">' + c.chain + '</span>' + esc(c.name) + '</button>';
    }).join('');
    box.querySelectorAll('[data-cinema]').forEach(function (b) {
      b.addEventListener('click', function () { state.cinemaId = b.getAttribute('data-cinema'); renderAll(); });
    });
  }
  function renderDates() {
    var box = $('dateStrip');
    box.innerHTML = DATA.dateStrip.map(function (d) {
      var dt = new Date(d + 'T00:00:00');
      return '<button type="button" class="date-btn' + (d === state.date ? ' active' : '') + '" data-date="' + d + '">' +
        '<span class="dow">' + DOW[dt.getDay()] + '</span>' +
        '<span class="day">' + dt.getDate() + '</span>' +
        '<span class="mon">' + MON[dt.getMonth()] + '</span></button>';
    }).join('');
    box.querySelectorAll('[data-date]').forEach(function (b) {
      b.addEventListener('click', function () { state.date = b.getAttribute('data-date'); renderAll(); refreshLiveSchedule(state.date); });
    });
  }

  /* ---------- render: film rail ---------- */
  function renderRail() {
    var q = norm(state.query);
    var films = DATA.films.filter(function (f) {
      return !q || norm(f.title).indexOf(q) !== -1 || norm(f.genre).indexOf(q) !== -1;
    });
    var box = $('filmRail');
    if (!films.length) { box.innerHTML = '<p class="empty-box">Tidak ada film yang cocok dengan pencarian.</p>'; return; }
    box.innerHTML = films.map(function (f) {
      return '<button type="button" class="poster-card" data-film="' + f.id + '">' +
        '<img src="' + esc(f.poster) + '" alt="Poster ' + esc(f.title) + '" loading="lazy">' +
        '<span class="p-title">' + esc(f.title) + '</span>' +
        (f.custom ? '<span class="p-custom">Ditambahkan admin</span>' : '') +
        '<span class="p-meta">' + esc(f.genre) + ' · ' + f.durationMin + ' mnt' +
        (f.rating ? ' · ★ ' + f.rating : '') + '</span></button>';
    }).join('');
    box.querySelectorAll('[data-film]').forEach(function (b) {
      b.addEventListener('click', function () { showFilm(b.getAttribute('data-film')); });
    });
  }

  /* ---------- render: schedule ---------- */
  function renderSchedule() {
    var c = cinema();
    var title = $('scheduleTitle'), src = $('scheduleSource'), list = $('scheduleList');
    if (!c) {
      title.textContent = 'Jadwal';
      src.textContent = '';
      list.innerHTML = '<div class="empty-box">Pilih kota dan bioskop dulu.</div>';
      return;
    }
    var dt = new Date(state.date + 'T00:00:00');
    title.textContent = 'Jadwal di ' + c.name + ' — ' + DOW[dt.getDay()] + ', ' + dt.getDate() + ' ' + MON[dt.getMonth()] + ' ' + dt.getFullYear();
    var sched = scheduleFor(c.id, state.date);
    if (!sched) {
      src.textContent = 'Sumber jadwal: jadwalnonton.com';
      list.innerHTML = '<div class="empty-box">Jadwal tanggal ' + state.date + ' belum diunduh di versi statis ini. ' +
        'Snapshot ini hanya memuat jadwal nyata 6 Desember 2026. ' +
        'Jadwal terbaru: <a href="' + esc('https://jadwalnonton.com/bioskop/di-padang/' + c.id + '.html') + '" target="_blank" rel="noopener">jadwalnonton.com — ' + esc(c.name) + '</a>.</div>';
      return;
    }
    if (scheduleLive.mode === 'fresh' && scheduleLive.date === state.date) {
      src.textContent = 'Sumber jadwal: jadwalnonton.com · Jadwal diperbarui jam ' + scheduleLive.fetchedAtWib + ' WIB · ' + sched.movies.length + ' film di bioskop ini.';
    } else if (scheduleLive.mode === 'cache' && scheduleLive.date === state.date) {
      src.textContent = 'Sumber jadwal: jadwalnonton.com · Jadwal terakhir yang tersimpan (diperbarui jam ' + scheduleLive.fetchedAtWib + ' WIB) · ' + sched.movies.length + ' film di bioskop ini.';
    } else {
      src.textContent = 'Sumber jadwal: jadwalnonton.com · diambil ' + DATA.site.scheduleFetchedAt + ' · ' + sched.movies.length + ' film di bioskop ini.';
    }
    list.innerHTML = sched.movies.map(function (m) {
      var f = m.catalogId ? filmById(m.catalogId) : null;
      var html = '<article class="sched-film"><h3>' + esc(m.title) + '</h3>';
      html += '<p class="s-meta">' + (f ? esc(f.genre) + ' · ' + f.durationMin + ' mnt' + (f.rating ? ' · ★ ' + f.rating : '') + (f.ageRating ? ' · ' + esc(f.ageRating) : '') : 'Jadwal dari jadwalnonton.com') + '</p>';
      m.groups.forEach(function (g) {
        html += '<div class="fmt">' + esc(g.format) + ' · ' + fmt(g.price) + '</div><div class="times">' +
          g.times.map(function (t) {
            return '<button type="button" class="time-btn" data-title="' + esc(m.title) + '" data-catalog="' + (m.catalogId || '') +
              '" data-format="' + esc(g.format) + '" data-price="' + g.price + '" data-time="' + t + '">' + t +
              '<small>' + fmt(g.price) + '</small></button>';
          }).join('') + '</div>';
      });
      html += tixLinkHtml();
      html += '</article>';
      return html;
    }).join('');
    list.querySelectorAll('.time-btn').forEach(function (b) {
      b.addEventListener('click', function () {
        openBooking({
          filmTitle: b.getAttribute('data-title'),
          catalogId: b.getAttribute('data-catalog') || null,
          format: b.getAttribute('data-format'),
          price: Number(b.getAttribute('data-price')),
          time: b.getAttribute('data-time')
        });
      });
    });
  }

  /* ---------- film detail ---------- */
  function showFilm(id) {
    var f = filmById(id);
    if (!f) return;
    state.detailFilmId = id;
    var box = $('filmDetail');
    var c = cinema();
    var sched = c ? scheduleFor(c.id, state.date) : null;
    var html = '<div class="fd-top"><img src="' + esc(f.poster) + '" alt="Poster ' + esc(f.title) + '">' +
      '<div><h3>' + esc(f.title) + '</h3>' +
      (f.custom ? '<p class="real-note">Film ini ditambahkan oleh admin aanjutawan tiket.</p>' : '') +
      '<p class="fd-meta">' + esc(f.genre) + ' · ' + f.durationMin + ' menit' + (f.rating ? ' · ★ ' + f.rating : '') + (f.ageRating ? ' · ' + esc(f.ageRating) : '') + '<br>' +
      'Sutradara: ' + esc(f.director) + '<br>Pemeran: ' + esc(f.cast) + '<br>Rilis: ' + esc(f.releaseDate) + '</p></div></div>' +
      '<p>' + esc(f.synopsis) + '</p>';
    if (sched) {
      var m = sched.movies.find(function (x) { return x.catalogId === f.id; });
      if (m) {
        html += '<h4 style="margin:14px 0 6px">Jadwal di ' + esc(c.name) + ' — ' + state.date + '</h4>';
        m.groups.forEach(function (g) {
          html += '<div class="fmt">' + esc(g.format) + ' · ' + fmt(g.price) + '</div><div class="times">' +
            g.times.map(function (t) {
              return '<button type="button" class="time-btn" data-title="' + esc(m.title) + '" data-catalog="' + (m.catalogId || '') +
                '" data-format="' + esc(g.format) + '" data-price="' + g.price + '" data-time="' + t + '">' + t +
                '<small>' + fmt(g.price) + '</small></button>';
            }).join('') + '</div>';
        });
        html += tixLinkHtml();
      } else {
        html += '<p class="real-note">Film ini tidak tayang di ' + esc(c.name) + ' pada ' + state.date + ' (berdasarkan jadwal jadwalnonton.com).</p>';
      }
    }
    box.innerHTML = html + '<div class="nav-row"><button type="button" class="btn" id="fdClose">Tutup</button></div>';
    box.hidden = false;
    box.scrollIntoView({ behavior: 'smooth', block: 'start' });
    $('fdClose').addEventListener('click', function () { box.hidden = true; });
    box.querySelectorAll('.time-btn').forEach(function (b) {
      b.addEventListener('click', function () {
        openBooking({
          filmTitle: b.getAttribute('data-title'),
          catalogId: b.getAttribute('data-catalog') || null,
          format: b.getAttribute('data-format'),
          price: Number(b.getAttribute('data-price')),
          time: b.getAttribute('data-time')
        });
      });
    });
  }

  /* ---------- booking flow (manual seat entry) ---------- */
  function openBooking(sel) {
    state.booking = {
      filmTitle: sel.filmTitle, catalogId: sel.catalogId, format: sel.format,
      price: sel.price, time: sel.time, desiredText: '', backupText: '',
      step: 1, name: '', phone: '', order: null
    };
    $('bookingOverlay').hidden = false;
    renderSheet();
    updateCta();
  }
  function closeBooking() {
    state.booking = null;
    $('bookingOverlay').hidden = true;
    updateCta();
  }
  function syncSeatInputs() {
    var b = state.booking;
    if (!b) return;
    var d = $('bkDesired'), k = $('bkBackup');
    if (d) b.desiredText = d.value.trim();
    if (k) b.backupText = k.value.trim();
  }
  function renderSheet() {
    var b = state.booking;
    if (!b) return;
    var c = cinema();
    var body = $('sheetBody');
    var stepsHtml = '<div class="steps">' +
      ['1. Kursi', '2. Data Diri', '3. Ringkasan', '4. E-Ticket'].map(function (s, i) {
        return '<div class="step' + (b.step === i + 1 ? ' on' : '') + '">' + s + '</div>';
      }).join('') + '</div>';
    var head = '<h3>' + esc(b.filmTitle) + '</h3>' +
      '<p class="sub">' + esc(c.name) + ' · ' + esc(c.chain) + ' · ' + b.format + '<br>' +
      state.date + ' · jam ' + b.time + ' · ' + fmt(b.price) + ' / kursi</p>';
    var html = stepsHtml + head;

    if (b.step === 1) {
      html += tixLinkHtml();
      html += '<div class="field"><label for="bkDesired">Kursi yang diinginkan</label>' +
        '<input id="bkDesired" type="text" placeholder="Contoh: C1, C2" value="' + esc(b.desiredText) + '" autocomplete="off">' +
        '<p class="hint">Tulis kursi yang kamu mau, pisahkan dengan koma kalau lebih dari satu.</p></div>' +
        '<div class="field"><label for="bkBackup">Kursi cadangan</label>' +
        '<input id="bkBackup" type="text" placeholder="Contoh: D1, D2" value="' + esc(b.backupText) + '" autocomplete="off">' +
        '<p class="hint">Opsional, tapi disarankan — dipakai kalau kursi yang diinginkan sudah terisi.</p></div>' +
        '<p class="sub">Jumlah tiket dihitung dari kursi yang diinginkan. Cek dulu kursi asli di TIX ID lewat tombol di atas, lalu tulis kursinya di sini.</p>';
    } else if (b.step === 2) {
      html += '<div class="field"><label for="bkName">Nama pemesan</label>' +
        '<input id="bkName" type="text" placeholder="Nama lengkap" value="' + esc(b.name) + '"></div>' +
        '<div class="field"><label for="bkPhone">No. HP / WhatsApp</label>' +
        '<input id="bkPhone" type="tel" placeholder="08xxxxxxxxxx" value="' + esc(b.phone) + '"></div>' +
        '<p class="sub">Tidak perlu login. Nama dan nomor HP hanya dipakai untuk e-ticket pesanan ini.</p>';
    } else if (b.step === 3) {
      var want = desiredSeats(), back = backupSeats();
      var pr = calcPrice(c.chain, b.price, want.length);
      html += '<div class="summary-box">' +
        '<div>Film: <strong>' + esc(b.filmTitle) + '</strong></div>' +
        '<div>Bioskop: ' + esc(c.name) + ' (' + esc(c.chain) + ')</div>' +
        '<div>Tanggal &amp; jam: ' + state.date + ' · ' + b.time + ' · ' + esc(b.format) + '</div>' +
        '<div>Kursi yang diinginkan: <strong>' + esc(want.join(', ')) + '</strong> (' + want.length + ' kursi)</div>' +
        '<div>Kursi cadangan: <strong>' + (back.length ? esc(back.join(', ')) : '—') + '</strong></div>' +
        '<div>Nama: ' + esc(b.name) + ' · HP: ' + esc(b.phone) + '</div></div>' +
        '<div class="price-box">' +
        '<div>' + want.length + ' x ' + fmt(b.price) + ' = ' + fmt(pr.base) + '</div>' +
        pr.lines.map(function (l) { return '<div class="disc">' + esc(l) + '</div>'; }).join('') +
        '<div class="total">Total bayar: ' + fmt(pr.total) + '</div>' +
        (c.chain === 'CGV' ? '<div>Promo CGV: diskon 30% tiap 2 tiket, Rp5.000 untuk tiket tunggal. Contoh: 2 x Rp54.000 = Rp75.600; 3 tiket = Rp124.600.</div>' : '<div>Harga XXI tidak ada diskon.</div>') +
        '</div>' +
        '<p class="sub">Setelah konfirmasi, ringkasan pesanan dikirim ke WhatsApp admin. Pembayaran mengikuti instruksi admin.</p>';
    } else if (b.step === 4 && b.order) {
      var o = b.order;
      var oWant = o.desiredSeats || o.seats || [];
      var oBack = o.backupSeats || [];
      html += '<div class="eticket"><div>🎟️ E-TICKET</div>' +
        '<div class="code">' + esc(o.code) + '</div>' +
        '<p><strong>' + esc(o.filmTitle) + '</strong><br>' + esc(o.cinemaName) + '<br>' +
        o.showDate + ' · ' + o.showTime + ' · ' + esc(o.format) + '<br>' +
        'Kursi yang diinginkan: <strong>' + esc(oWant.join(', ')) + '</strong><br>' +
        'Kursi cadangan: <strong>' + esc(oBack.length ? oBack.join(', ') : '—') + '</strong><br>' +
        o.name + ' · ' + esc(o.phone) + '<br>Total: <strong>' + fmt(o.total) + '</strong></p>' +
        '<p>Tunjukkan kode ini ke admin / loket.</p></div>' +
        waBlock(o);
    }
    html += '<div class="nav-row">' +
      (b.step > 1 && b.step < 4 ? '<button type="button" class="btn" id="bkBack">Kembali</button>' : '') +
      (b.step < 3 ? '<button type="button" class="btn primary" id="bkNext" ' + (b.step === 1 && !desiredSeats().length ? 'disabled' : '') + '>Lanjut</button>' : '') +
      (b.step === 3 ? '<button type="button" class="btn primary" id="bkConfirm">Konfirmasi Pesanan</button>' : '') +
      (b.step === 4 ? '<button type="button" class="btn primary" id="bkDone">Selesai</button>' : '') +
      '</div>';
    body.innerHTML = html;

    var desiredInput = $('bkDesired'), backupInput = $('bkBackup');
    if (desiredInput) desiredInput.addEventListener('input', function () {
      b.desiredText = desiredInput.value;
      updateCta();
      var nx = $('bkNext');
      if (nx) nx.disabled = !parseSeats(b.desiredText).length;
    });
    if (backupInput) backupInput.addEventListener('input', function () {
      b.backupText = backupInput.value;
    });
    var next = $('bkNext');
    if (next) next.addEventListener('click', function () {
      if (b.step === 1) {
        syncSeatInputs();
        if (!desiredSeats().length) { alert('Isi kursi yang diinginkan dulu.'); return; }
      }
      if (b.step === 2) {
        b.name = $('bkName').value.trim();
        b.phone = $('bkPhone').value.trim();
        if (!b.name || !b.phone) { alert('Isi nama dan nomor HP dulu.'); return; }
      }
      b.step++; renderSheet(); updateCta();
    });
    var back = $('bkBack');
    if (back) back.addEventListener('click', function () {
      if (b.step === 2) { syncSeatInputs(); }
      b.step--; renderSheet(); updateCta();
    });
    var conf = $('bkConfirm');
    if (conf) conf.addEventListener('click', confirmOrder);
    var done = $('bkDone');
    if (done) done.addEventListener('click', closeBooking);
  }

  function waMessage(o) {
    var want = (o.desiredSeats || o.seats || []).join(', ');
    var back = (o.backupSeats || []).join(', ');
    var n = (o.desiredSeats || o.seats || []).length;
    return 'Halo admin aanjutawan tiket, saya mau pesan tiket:\n' +
      'Kode: ' + o.code + '\nFilm: ' + o.filmTitle + '\nBioskop: ' + o.cinemaName +
      '\nTanggal: ' + o.showDate + ' ' + o.showTime + ' (' + o.format + ')' +
      '\nKursi yang diinginkan: ' + want +
      '\nKursi cadangan: ' + (back || '-') +
      '\nJumlah kursi: ' + n +
      '\nNama: ' + o.name + '\nHP: ' + o.phone +
      '\nTotal: Rp' + o.total.toLocaleString('id-ID');
  }
  function waBlock(o) {
    var msg = encodeURIComponent(waMessage(o));
    if (DATA.whatsappAdmin) {
      return '<a class="wa-btn" href="https://wa.me/' + esc(DATA.whatsappAdmin) + '?text=' + msg + '" target="_blank" rel="noopener">Kirim Ringkasan ke WhatsApp Admin ↗</a>';
    }
    return '<p class="sub">Nomor WhatsApp admin belum diisi di data.json, jadi tombol di bawah menyalin ringkasan pesanan — tempel ke chat admin.</p>' +
      '<button type="button" class="copy-btn" id="copyWa">Salin Ringkasan Pesanan</button>';
  }
  function confirmOrder() {
    var b = state.booking, c = cinema();
    var want = desiredSeats(), back = backupSeats();
    var pr = calcPrice(c.chain, b.price, want.length);
    var code = 'AJT-' + Array.from({ length: 6 }, function () {
      return 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'[Math.floor(Math.random() * 31)];
    }).join('');
    var order = {
      code: code, filmTitle: b.filmTitle, cinemaId: c.id, cinemaName: c.name, chain: c.chain,
      showDate: state.date, showTime: b.time, format: b.format,
      seats: want.slice(), desiredSeats: want.slice(), backupSeats: back.slice(),
      name: b.name, phone: b.phone, total: pr.total, status: 'active', createdAt: new Date().toISOString()
    };
    var list = loadOrders();
    list.unshift(order);
    saveOrders(list);
    postOrderToServer(order);
    b.order = order;
    b.step = 4;
    renderSheet(); updateCta(); renderOrders(); renderSchedule();
    var copy = $('copyWa');
    if (copy) copy.addEventListener('click', function () {
      var txt = waMessage(order);
      if (navigator.clipboard) navigator.clipboard.writeText(txt).then(function () { copy.textContent = 'Tersalin ✓'; });
      else { prompt('Salin ringkasan pesanan:', txt); }
    });
  }

  /* ---------- floating CTA bar ---------- */
  function updateCta() {
    var bar = $('ctaBar'), b = state.booking;
    var want = desiredSeats();
    if (!b || b.step === 4 || !want.length) { bar.hidden = true; return; }
    var c = cinema();
    var pr = calcPrice(c.chain, b.price, want.length);
    bar.hidden = false;
    $('ctaSeats').textContent = want.length + ' kursi · ' + want.join(', ');
    $('ctaTotal').textContent = 'Total ' + fmt(pr.total) + (pr.discount ? ' (diskon ' + fmt(pr.discount) + ')' : '');
    $('ctaPrice').textContent = fmt(pr.total);
  }

  /* ---------- my tickets ---------- */
  function renderOrders() {
    var list = loadOrders();
    var active = list.filter(function (o) { return o.status === 'active'; });
    $('orderCount').textContent = active.length;
    var box = $('orderList');
    if (!list.length) { box.innerHTML = '<p class="sub">Belum ada pesanan di browser ini.</p>'; return; }
    box.innerHTML = list.map(function (o) {
      var want = o.desiredSeats || o.seats || [];
      var back = o.backupSeats || [];
      return '<div class="order-card"><span class="code">' + esc(o.code) + '</span> · ' + (o.status === 'active' ? 'Aktif' : 'Dibatalkan') +
        '<br><strong>' + esc(o.filmTitle) + '</strong><br>' + esc(o.cinemaName) + ' · ' + o.showDate + ' ' + o.showTime +
        '<br>Kursi yang diinginkan: ' + esc(want.join(', ')) +
        (back.length ? '<br>Kursi cadangan: ' + esc(back.join(', ')) : '') +
        '<br>Total: ' + fmt(o.total) + '<br>' + esc(o.name) + ' · ' + esc(o.phone) +
        (o.status === 'active' ? '<br><button type="button" data-cancel="' + esc(o.code) + '">Batalkan pesanan</button>' : '') + '</div>';
    }).join('');
    box.querySelectorAll('[data-cancel]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var l = loadOrders();
        l.forEach(function (o) { if (o.code === btn.getAttribute('data-cancel')) o.status = 'cancelled'; });
        saveOrders(l); renderOrders(); renderSchedule();
      });
    });
  }

  /* ---------- render all ---------- */
  function renderAll() {
    renderCity(); renderChainTabs(); renderCinemas(); renderDates(); renderRail(); renderSchedule(); renderOrders();
  }

  /* ---------- boot ---------- */
  fetch('data.json?v=' + ASSET_V)
    .then(function (r) { if (!r.ok) throw new Error('data.json tidak ditemukan'); return r.json(); })
    .then(function (json) {
      DATA = json;
      /* Strip tanggal selalu mulai dari hari ini (7 hari ke depan), jadi
         situs tidak pernah tertinggal di tanggal snapshot lama. */
      DATA.dateStrip = stripFrom(todayStr());
      state.date = todayStr();
      renderAll();
      loadCustomFilms();
      refreshLiveSchedule(state.date);
      $('cityBtn').addEventListener('click', function () {
        var p = $('cityPicker'); p.hidden = !p.hidden;
      });
      $('citySelect').addEventListener('change', function (e) {
        state.city = e.target.value;
        state.cinemaId = (DATA.cinemas.find(function (c) { return c.city === state.city; }) || {}).id || state.cinemaId;
        renderAll();
      });
      document.querySelectorAll('.chain-tab').forEach(function (b) {
        b.addEventListener('click', function () {
          state.chain = b.getAttribute('data-chain');
          var first = DATA.cinemas.find(function (c) { return c.city === state.city && (state.chain === 'ALL' || c.chain === state.chain); });
          if (first) state.cinemaId = first.id;
          renderAll();
        });
      });
      $('filmSearch').addEventListener('input', function (e) { state.query = e.target.value; renderRail(); });
      $('myTicketsBtn').addEventListener('click', function () {
        var s = $('myTickets'); s.hidden = !s.hidden;
        if (!s.hidden) { renderOrders(); s.scrollIntoView({ behavior: 'smooth' }); }
      });
      $('closeSheet').addEventListener('click', closeBooking);
      $('bookingOverlay').addEventListener('click', function (e) { if (e.target === $('bookingOverlay')) closeBooking(); });
      $('ctaBtn').addEventListener('click', function () {
        var b = state.booking;
        if (!b) return;
        if (b.step === 1) {
          syncSeatInputs();
          if (!desiredSeats().length) { alert('Isi kursi yang diinginkan dulu.'); return; }
          b.step = 2; renderSheet(); updateCta();
        } else if (b.step === 2) {
          b.name = ($('bkName') || {}).value ? $('bkName').value.trim() : '';
          b.phone = ($('bkPhone') || {}).value ? $('bkPhone').value.trim() : '';
          if (!b.name || !b.phone) { alert('Isi nama dan nomor HP dulu.'); return; }
          b.step = 3; renderSheet(); updateCta();
        } else if (b.step === 3) { confirmOrder(); }
      });
    })
    .catch(function (err) {
      document.body.innerHTML = '<main style="padding:24px"><h1>aanjutawan tiket</h1><p>Gagal memuat data.json (' + esc(err.message) + '). Buka situs ini lewat web server / hosting, bukan langsung file HTML.</p></main>';
    });
})();
