<?php
// ===== KONFIGURASI & FUNGSI BERSAMA =====
session_start();
const DB_HOST = 'localhost', DB_NAME = 'db_kasir', DB_USER = 'root', DB_PASS = '';
try {
  $pdo = new PDO('mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset=utf8mb4', DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (PDOException $e) { die('Koneksi database gagal. Cek config.php'); }

function user() { return $_SESSION['user'] ?? null; }
function wajib_login() { if (!user()) { header('Location: login.php'); exit; } }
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
  if (basename($_SERVER['SCRIPT_NAME']) === 'api.php') json_out(['error' => 'Akses ditolak'], 403);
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

// Simpan gambar dengan pemeriksaan tipe file dan ukuran.
function upload_gambar($field, $folder = 'produk') {
  if (empty($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) return null;
  $f = $_FILES[$field];
  if ($f['error'] !== UPLOAD_ERR_OK) throw new Exception('Upload gambar gagal.');
  if ($f['size'] > 3 * 1024 * 1024) throw new Exception('Ukuran gambar maksimal 3 MB.');
  $info = @getimagesize($f['tmp_name']);
  if (!$info || !in_array($info['mime'], ['image/jpeg','image/png','image/webp'], true))
    throw new Exception('Format gambar harus JPG, PNG, atau WEBP.');
  $ext = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$info['mime']];
  $dir = __DIR__.'/uploads/'.$folder;
  if (!is_dir($dir) && !mkdir($dir, 0755, true)) throw new Exception('Folder upload tidak dapat dibuat.');
  $name = bin2hex(random_bytes(16)).'.'.$ext;
  if (!move_uploaded_file($f['tmp_name'], $dir.'/'.$name)) throw new Exception('Gagal menyimpan gambar.');
  return 'uploads/'.$folder.'/'.$name;
}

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

function head($judul) { $warna = setting('warna_tema') ?: '#3157d5'; $bg = setting('background_url'); ?><!doctype html><html lang="id"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><title><?=h($judul)?></title><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet"><style>
:root{--ink:#17243b;--muted:#718096;--line:#e6ebf2;--paper:#f4f7fb;--white:#fff;--brand:<?=h($warna)?>;--brand-dark:<?=h($warna)?>;--green:#14966b;--red:#d84b5b;--shadow:0 12px 32px rgba(31,48,82,.07)}
*{box-sizing:border-box}
body{font:14px 'DM Sans',system-ui,sans-serif;margin:0;background:<?= $bg ? "url('" . h($bg) . "') center/cover fixed" : 'var(--paper)' ?>;color:var(--ink);line-height:1.6}
a{color:var(--brand);text-decoration:none;font-weight:700}a:hover{color:var(--brand-dark)}
.bar{position:sticky;top:0;z-index:5;display:flex;align-items:center;justify-content:space-between;gap:16px;padding:17px clamp(18px,4vw,48px);background:linear-gradient(110deg,#17264a,#243d78);color:#fff;box-shadow:0 5px 22px #17264a20}
.avatar{width:34px;height:34px;border-radius:50%;object-fit:cover;vertical-align:middle;border:2px solid #ffffff66}.product-photo{width:54px;height:54px;object-fit:cover;border-radius:10px;vertical-align:middle;margin-right:9px;background:#eef2f8}.bar b{font-size:19px;font-weight:800;letter-spacing:-.5px}.bar span{display:flex;align-items:center;gap:12px;color:#dce5ff}.bar a{color:#e5ebff;padding:8px 12px;border-radius:9px}.bar a:hover{background:#ffffff18;color:#fff}
.wrap{max-width:1240px;margin:30px auto;padding:0 24px}
.grid{display:grid;grid-template-columns:minmax(280px,.9fr) minmax(400px,1.25fr);gap:22px;padding:26px clamp(16px,4vw,46px);max-width:1560px;margin:auto;align-items:start}
.card{background:var(--white);border:1px solid var(--line);border-radius:18px;padding:24px;margin-bottom:20px;box-shadow:var(--shadow)}
.card h2,.card h3{margin:0 0 15px;color:var(--ink);letter-spacing:-.5px}.card h2{font-size:25px}.card h3{font-size:19px}.card h4{font-size:14px;margin:24px 0 10px;color:#34415d}
p{color:var(--muted)}
input,select,button{font:inherit}
input,select{width:auto;max-width:100%;padding:12px 14px;margin:5px 3px;border:1px solid #dce3ed;border-radius:11px;background:#fff;color:var(--ink);outline:none;transition:.18s}
input:focus,select:focus{border-color:#7894f3;box-shadow:0 0 0 4px #3157d51a}
input::placeholder{color:#9aa5b8}
button{cursor:pointer;padding:11px 17px;margin:4px 2px;border:0;border-radius:10px;background:#edf1fb;color:#2946a5;font-weight:700;transition:.18s}
button:hover{filter:brightness(.97);transform:translateY(-1px);box-shadow:0 5px 12px #253c7614}button:active{transform:translateY(0)}
table{width:100%;border-collapse:separate;border-spacing:0;font-size:13px;overflow:hidden;border:1px solid var(--line);border-radius:12px}
td,th{border-bottom:1px solid var(--line);padding:13px 12px;text-align:left;vertical-align:middle}
th{font-size:11px;text-transform:uppercase;letter-spacing:.6px;color:#68758b;background:#f5f7fb;font-weight:800;white-space:nowrap}
tr:last-child td{border-bottom:0}tbody tr:hover{background:#f8faff}
.item{padding:15px 16px;border:1px solid var(--line);border-radius:12px;margin:9px 0;cursor:pointer;background:#fff;transition:.18s}
.item:hover{border-color:#9aafff;background:#f7f9ff;transform:translateY(-1px);box-shadow:0 5px 16px #3157d510}.item small{display:inline-block;color:var(--muted);margin-top:5px}
.big{font-size:20px;font-weight:800}#q{width:100%;font-size:15px;padding:15px 17px;margin:0 0 12px;background:#f9faff}
.qty{width:72px;padding:8px}.err{color:var(--red);font-weight:600}.ok{color:var(--green);font-weight:600}
.wrap>.card{margin-bottom:20px;overflow-x:auto}.wrap>p{margin:0 0 14px}
label{display:block;font-weight:700;color:#39465e;margin:12px 2px 5px}
form{margin-top:8px}
.wrap .card form{display:flex;flex-wrap:wrap;align-items:center;gap:7px}
.wrap .card form input,.wrap .card form select{flex:1 1 170px;min-width:120px;margin:3px}
.wrap .card form button{background:var(--brand);color:#fff;margin:3px}
.wrap .card>a{display:inline-flex;background:#edf2ff;padding:10px 14px;border-radius:10px}
.wrap .card table{min-width:560px}
.wrap .card table button{background:#fff0f1;color:#bd3546}
.wrap .card table input{margin:0}
.wrap .card>p{margin-top:-5px}
.wrap .card h4+table{margin-bottom:10px}
/* Login */
.wrap[style*="max-width:340px"]{max-width:460px!important;min-height:calc(100vh - 56px);display:flex;flex-direction:column;justify-content:center;padding:28px 20px}
.wrap[style*="max-width:340px"] .card{padding:38px;border-radius:24px;box-shadow:0 24px 80px rgba(28,47,96,.13)}
.wrap[style*="max-width:340px"] .card:before{content:'KASIRNOW';display:block;color:var(--brand);font-size:12px;letter-spacing:2.5px;font-weight:800;margin-bottom:16px}
.wrap[style*="max-width:340px"] h2{font-size:28px;margin-bottom:6px}
.wrap[style*="max-width:340px"] form{display:block;margin-top:24px}
.wrap[style*="max-width:340px"] label{margin:13px 0 4px}
.wrap[style*="max-width:340px"] input{width:100%!important;margin:6px 0;padding:14px}
.wrap[style*="max-width:340px"] button{width:100%!important;margin:15px 0 2px;padding:14px;background:var(--brand);color:#fff}
.wrap[style*="max-width:340px"] .err{min-height:20px}
/* Kasir */
.grid>.card{min-width:0}
.grid>.card:first-child:before{content:'CARI PRODUK';display:block;font-size:11px;font-weight:800;letter-spacing:1.2px;color:#7a879b;margin:0 0 12px}
.grid>.card:nth-child(2):before{content:'KERANJANG & PEMBAYARAN';display:block;font-size:11px;font-weight:800;letter-spacing:1.2px;color:#7a879b;margin:0 0 14px}
#cart{margin-bottom:15px}#cart td:first-child{font-weight:700}
#tot{background:linear-gradient(135deg,#f5f7ff,#f7fbff);border:1px solid #e2e9ff;border-radius:14px;padding:17px;line-height:2;color:#4d5a75}
#tot b{display:block;color:#1d2c51;font-size:23px;margin-top:7px;border-top:1px solid #e0e7ff;padding-top:10px}
#bayar{background:var(--green)!important;color:white!important;padding:16px!important;border-radius:12px!important;letter-spacing:.7px;font-size:15px}
#pas{background:#eaf7f1;color:#16764f}#pel{width:100%;margin:8px 0}#pin{width:100%;margin:8px 0}
#tunai,#transfer,#qris{width:calc(33.33% - 10px);min-width:100px}#hasil:empty{display:none}
@media(max-width:900px){.grid{grid-template-columns:1fr;padding:18px}.bar{padding:14px 18px}.wrap{padding:0 15px;margin:20px auto}.card{padding:18px}.bar span{gap:7px;font-size:12px}}
@media(max-width:520px){.bar{align-items:flex-start;flex-direction:column}.bar span{flex-wrap:wrap}.grid{padding:12px}.card{border-radius:14px;padding:15px}#tunai,#transfer,#qris{width:100%}.wrap[style*="max-width:340px"] .card{padding:26px}}
</style></head><body><?php }
