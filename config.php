<?php
// ===== KONFIGURASI & FUNGSI BERSAMA =====
session_start();
const DB_HOST = 'localhost', DB_NAME = 'db_kasir', DB_USER = 'root', DB_PASS = '';
try {
  $pdo = new PDO('mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset=utf8mb4', DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (PDOException $e) { die('Koneksi database gagal. Cek config.php'); }

function user() { return $_SESSION['user'] ?? null; }
function wajib_login() { if (!user()) { header('Location: login.html'); exit; } }
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function rp($n) { return 'Rp '.number_format((float)$n, 0, ',', '.'); }
function json_out($d, $c = 200) { http_response_code($c); echo json_encode($d); exit; }

// Hak akses per role
function izin($aksi) {
  $kasir = ['transaksi', 'cari'];
  $admin = array_merge($kasir, ['produk', 'stok', 'pelanggan', 'laporan', 'beri_diskon']);
  $owner = array_merge($admin, ['ubah_harga', 'void', 'user', 'laba']);
  $m = ['KASIR' => $kasir, 'ADMIN' => $admin, 'OWNER' => $owner];
  return in_array($aksi, $m[user()['role'] ?? ''] ?? [], true);
}
function wajib_izin($aksi) {
  if (izin($aksi)) return;
  audit('DITOLAK: '.$aksi);
  if (in_array(basename($_SERVER['SCRIPT_NAME']), ['api.php', 'api.html'], true)) json_out(['error' => 'Akses ditolak'], 403);
  http_response_code(403); die('Akses ditolak');
}

// Otorisasi PIN supervisor (ADMIN/OWNER). Mengembalikan id user atau false
function cek_supervisor($pin, $roles = ['ADMIN', 'OWNER']) {
  global $pdo;
  if ($pin === '' || $pin === null) return false;
  foreach ($pdo->query("SELECT id,pin_hash,role FROM users WHERE aktif=1") as $u)
    if (in_array($u['role'], $roles, true) && password_verify($pin, $u['pin_hash'])) return $u['id'];
  return false;
}

function setting($k) {
  global $pdo; static $s = null;
  if ($s === null) $s = $pdo->query("SELECT kunci,nilai FROM pengaturan")->fetchAll(PDO::FETCH_KEY_PAIR);
  return $s[$k] ?? '';
}
function audit($aksi, $lama = null, $baru = null) {
  global $pdo;
  $pdo->prepare("INSERT INTO log_audit (user_id,aksi,data_lama,data_baru) VALUES (?,?,?,?)")
      ->execute([user()['id'] ?? null, $aksi, $lama === null ? null : json_encode($lama), $baru === null ? null : json_encode($baru)]);
}
function csrf() { return $_SESSION['csrf'] ??= bin2hex(random_bytes(16)); }

/**
 * Hitung keranjang. Dipakai oleh preview DAN checkout, jadi hasilnya selalu sama.
 * Urutan: harga (grosir/member) -> diskon transaksi -> PPN -> pembulatan.
 */
function hitung(PDO $pdo, array $items, $pid, $dt, $dn, $lock = false) {
  $lv = 0;
  if ($pid) {
    $q = $pdo->prepare("SELECT COALESCE(l.diskon_persen,0) FROM pelanggan p LEFT JOIN level_member l ON l.id=p.level_id WHERE p.id=?");
    $q->execute([(int)$pid]); $lv = (float)$q->fetchColumn();
  }
  $st = $pdo->prepare("SELECT v.*, p.nama AS produk FROM varian v JOIN produk p ON p.id=v.produk_id
                       WHERE v.id=? AND v.aktif=1 AND p.aktif=1".($lock ? " FOR UPDATE" : ""));
  $g = $pdo->prepare("SELECT harga FROM harga_grosir WHERE varian_id=? AND min_qty<=? ORDER BY min_qty DESC LIMIT 1");
  $lines = []; $sub = 0;
  foreach ($items as $it) {
    $qty = max(1, (int)$it['qty']);
    $st->execute([(int)$it['varian_id']]); $v = $st->fetch();
    if (!$v) throw new Exception('Produk tidak ditemukan / nonaktif');
    $g->execute([$v['id'], $qty]); $gr = $g->fetchColumn();
    $harga = $gr !== false ? (float)$gr : (float)$v['harga_ecer'];
    if ($lv > 0) $harga = round($harga * (1 - $lv / 100));
    $tot = $harga * $qty; $sub += $tot;
    $lines[] = ['varian_id' => (int)$v['id'], 'nama' => $v['produk'].' '.$v['nama_varian'], 'qty' => $qty,
                'harga' => $harga, 'harga_pokok' => (float)$v['harga_pokok'], 'total' => $tot];
  }
  $pot = $dt === 'PERSEN' ? $sub * min(max($dn, 0), 100) / 100 : ($dt === 'NOMINAL' ? min(max($dn, 0), $sub) : 0);
  $pot = round($pot); $dpp = $sub - $pot; $rate = (float)setting('tarif_ppn') / 100;
  if (setting('harga_termasuk_pajak') === '1') { $pajak = round($dpp - $dpp / (1 + $rate)); $sebelum = $dpp; }
  else { $pajak = round($dpp * $rate); $sebelum = $dpp + $pajak; }
  $b = max(1, (int)setting('pembulatan')); $total = round($sebelum / $b) * $b;
  return ['lines' => $lines, 'subtotal' => $sub, 'diskon' => $pot, 'pajak' => $pajak,
          'pembulatan' => $total - $sebelum, 'total' => $total];
}

function head($judul) { ?><!doctype html><html lang="id"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><title><?=h($judul)?></title><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet"><style>
:root{--ink:#111827;--mute:#6b7280;--line:#e5e7eb;--bg:#f3f5f8;--brand:#2547e8;--brand-d:#1d38c0;--brand-l:#eef2ff;--ok:#0f9d6b;--ok-d:#0b7f56;--bad:#dc2f45;--r:14px}
*{box-sizing:border-box}
body{font:14px/1.55 'Plus Jakarta Sans',system-ui,sans-serif;margin:0;background:var(--bg);color:var(--ink);font-variant-numeric:tabular-nums}
a{color:var(--brand);text-decoration:none;font-weight:600}a:hover{color:var(--brand-d)}
.bar{position:sticky;top:0;z-index:5;display:flex;align-items:center;justify-content:space-between;gap:16px;padding:12px clamp(16px,3vw,32px);background:#fff;border-bottom:1px solid var(--line)}
.bar b{display:flex;align-items:center;gap:10px;font-size:17px;font-weight:800;letter-spacing:-.3px}
.bar b:before{content:'K';display:grid;place-items:center;width:30px;height:30px;border-radius:9px;background:var(--brand);color:#fff;font-size:15px}
.bar small{font-weight:500;color:var(--mute);font-size:12px;letter-spacing:0}
.bar span{display:flex;align-items:center;gap:6px;color:var(--mute);font-size:13px}
.bar a{padding:8px 13px;border-radius:9px;color:var(--ink);background:#f3f4f6}.bar a:hover{background:var(--brand-l);color:var(--brand)}
.wrap{max-width:1100px;margin:24px auto;padding:0 20px}
.grid{display:grid;grid-template-columns:minmax(300px,1fr) minmax(420px,1.3fr);gap:20px;padding:20px clamp(14px,3vw,32px);max-width:1500px;margin:auto;align-items:start}
.card{background:#fff;border:1px solid var(--line);border-radius:var(--r);padding:22px;margin-bottom:18px}
.grid>.card{margin:0;min-width:0}.wrap>.card{overflow-x:auto}
.card h2{font-size:24px;margin:0 0 6px;letter-spacing:-.4px}.card h3{font-size:17px;margin:0 0 4px;letter-spacing:-.2px}.card h4{font-size:14px;margin:22px 0 8px}
p{color:var(--mute);margin:0 0 12px}.card>p{margin-top:0}
input,select,button{font:inherit}
input,select{width:auto;max-width:100%;padding:11px 13px;margin:4px 3px;border:1px solid #d1d5db;border-radius:10px;background:#fff;color:var(--ink);transition:border-color .15s,box-shadow .15s}
input:focus,select:focus,button:focus-visible{outline:none;border-color:var(--brand);box-shadow:0 0 0 3px #2547e826}
input::placeholder{color:#9ca3af}
button{cursor:pointer;padding:10px 16px;margin:4px 2px;border:0;border-radius:10px;background:var(--brand-l);color:var(--brand);font-weight:700;transition:background .15s}
button:hover{background:#dfe6ff}
label{display:block;font-weight:600;color:#374151;margin:14px 0 4px;font-size:13px}.hint{font-weight:400;color:var(--mute)}
table{width:100%;border-collapse:separate;border-spacing:0;font-size:13px;border:1px solid var(--line);border-radius:12px;overflow:hidden}
td,th{border-bottom:1px solid var(--line);padding:11px 12px;text-align:left;vertical-align:middle}
th{font-size:12px;text-transform:capitalize;color:var(--mute);background:#f9fafb;font-weight:700;white-space:nowrap}
tr:last-child td{border-bottom:0}tbody tr:hover td{background:#fafbff}
.item{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:13px 15px;border:1px solid var(--line);border-radius:12px;margin:8px 0;cursor:pointer;background:#fff;transition:border-color .15s,background .15s}
.item:hover{border-color:var(--brand);background:var(--brand-l)}.item small{display:block;color:var(--mute)}.item .pr{font-weight:800;white-space:nowrap}
.empty{color:var(--mute);text-align:center;padding:22px 12px!important}
.big{font-size:20px;font-weight:800}#q{width:100%;font-size:15px;padding:14px 16px;margin:0 0 10px}
.qty{width:72px;padding:8px}.err{color:var(--bad);font-weight:600}.ok{color:var(--ok);font-weight:600}
.wrap .card form{display:flex;flex-wrap:wrap;align-items:center;gap:6px}
.wrap .card form input,.wrap .card form select{flex:1 1 170px;min-width:120px;margin:3px}
.wrap .card form button{background:var(--brand);color:#fff}.wrap .card form button:hover{background:var(--brand-d)}
.wrap .card>a{display:inline-flex;background:var(--brand-l);padding:10px 14px;border-radius:10px}
.wrap .card table{min-width:560px}.wrap .card table button{background:#fef2f3;color:var(--bad)}.wrap .card table input{margin:0}
.wrap .card h4+table{margin-bottom:8px}
/* Login */
.wrap[style*="max-width:340px"]{max-width:420px!important;min-height:calc(100vh - 48px);display:flex;flex-direction:column;justify-content:center}
.wrap[style*="max-width:340px"] .card{padding:34px;border-radius:20px;box-shadow:0 20px 60px rgba(17,24,39,.08)}
.wrap[style*="max-width:340px"] .card:before{content:'KasirNow';display:block;color:var(--brand);font-size:18px;font-weight:800;margin-bottom:18px}
.wrap[style*="max-width:340px"] form{display:block;margin-top:20px}
.wrap[style*="max-width:340px"] input{width:100%!important;margin:4px 0;padding:13px}
.wrap[style*="max-width:340px"] button{width:100%!important;margin:16px 0 2px;padding:14px;background:var(--brand);color:#fff}
.wrap[style*="max-width:340px"] button:hover{background:var(--brand-d)}.wrap[style*="max-width:340px"] .err{min-height:20px;margin:10px 0 0}
/* Kasir */
#cart{margin-bottom:6px}#cart td:first-child{font-weight:600}
.row{display:flex;gap:10px;align-items:flex-end}.row .f{flex:1}.row .f.s{flex:0 0 110px}
.row select,.row input,#pin{width:100%;margin:0}
#tot{margin:16px 0 4px;padding:16px 18px;border-radius:12px;background:#111827;color:#cbd5e1}
#tot .r{display:flex;justify-content:space-between;padding:2px 0}
#tot .tt{margin-top:8px;padding-top:10px;border-top:1px solid #374151;color:#fff;align-items:baseline}#tot .tt b{font-size:26px;font-weight:800}
.pay{display:grid;grid-template-columns:repeat(3,1fr);gap:10px}.pay label{margin-top:0}.pay input{width:100%;margin:0}
#pas{width:100%;margin:6px 0 0;padding:8px;font-size:12px}
#bayar{display:block;width:100%;margin:16px 0 0;padding:17px;border-radius:12px;background:var(--ok);color:#fff;font-size:16px}#bayar:hover{background:var(--ok-d)}
@media(max-width:900px){.grid{grid-template-columns:1fr;padding:14px}.wrap{padding:0 14px;margin:16px auto}.card{padding:18px}}
@media(max-width:520px){.bar{flex-wrap:wrap}.pay{grid-template-columns:1fr}.row{flex-wrap:wrap}.row .f.s{flex:1 1 100%}.wrap[style*="max-width:340px"] .card{padding:24px}}
@media(prefers-reduced-motion:reduce){*{transition:none!important}}
</style></head><body><?php }
