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
<meta name="viewport" content="width=device-width,initial-scale=1"><title><?=h($judul)?></title><style>
body{font:14px system-ui,sans-serif;margin:0;background:#f4f5f7}.bar{display:flex;justify-content:space-between;padding:10px 16px;background:#1f2937;color:#fff}
.bar a{color:#9cf;margin-left:10px}.grid{display:grid;grid-template-columns:1fr 1.4fr;gap:12px;padding:12px}
.card{background:#fff;border-radius:8px;padding:12px;margin-bottom:12px}input,select,button{padding:7px;margin:2px;font:inherit}
button{cursor:pointer}table{width:100%;border-collapse:collapse}td,th{border-bottom:1px solid #eee;padding:5px;text-align:left}
.item{padding:8px;border:1px solid #ddd;border-radius:6px;margin:4px 0;cursor:pointer}.big{font-size:20px}#q{width:95%;font-size:16px}
.wrap{max-width:1100px;margin:auto;padding:12px}.err{color:#b00}.ok{color:#080}.qty{width:60px}
@media(max-width:800px){.grid{grid-template-columns:1fr}}</style></head><body><?php }
