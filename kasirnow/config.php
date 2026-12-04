<?php
// ===== KONFIGURASI & FUNGSI BERSAMA =====
session_start();

const DB_HOST = 'localhost', DB_NAME = 'db_kasir', DB_USER = 'root', DB_PASS = '';

try {
  $pdo = new PDO(
    'mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]
  );
} catch (PDOException $e) {
  die('Koneksi database gagal. Cek config.php');
}

function user() {
  return $_SESSION['user'] ?? null;
}

function wajib_login() {
  if (!user()) {
    header('Location: login.php');
    exit;
  }
}

function h($s) {
  return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function rp($n) {
  return 'Rp '.number_format((float)$n, 0, ',', '.');
}

function json_out($d, $c = 200) {
  http_response_code($c);
  echo json_encode($d);
  exit;
}

// ===== HAK AKSES PER ROLE =====
function izin($aksi) {
  $kasir = ['transaksi', 'cari'];
  $admin = array_merge($kasir, ['produk', 'stok', 'pelanggan', 'laporan', 'beri_diskon']);
  $owner = array_merge($admin, ['ubah_harga', 'void', 'user', 'laba']);

  $m = [
    'KASIR' => $kasir,
    'ADMIN' => $admin,
    'OWNER' => $owner
  ];

  return in_array($aksi, $m[user()['role'] ?? ''] ?? [], true);
}

function wajib_izin($aksi) {
  if (izin($aksi)) return;

  audit('DITOLAK: '.$aksi);

  if (basename($_SERVER['SCRIPT_NAME']) === 'api.php') {
    json_out(['error' => 'Akses ditolak'], 403);
  }

  http_response_code(403);
  die('Akses ditolak');
}

// ===== OTORISASI PIN SUPERVISOR =====
function cek_supervisor($pin, $roles = ['ADMIN', 'OWNER']) {
  global $pdo;

  if ($pin === '' || $pin === null) return false;

  foreach ($pdo->query("SELECT id,pin_hash,role FROM users WHERE aktif=1") as $u) {
    if (
      in_array($u['role'], $roles, true) &&
      password_verify($pin, $u['pin_hash'])
    ) {
      return $u['id'];
    }
  }

  return false;
}

// ===== PENGATURAN TOKO =====
function setting($k) {
  global $pdo;
  static $s = null;

  if ($s === null) {
    $s = $pdo->query("SELECT kunci,nilai FROM pengaturan")
             ->fetchAll(PDO::FETCH_KEY_PAIR);
  }

  return $s[$k] ?? '';
}

// ===== AUDIT LOG =====
function audit($aksi, $lama = null, $baru = null) {
  global $pdo;

  $pdo->prepare(
    "INSERT INTO log_audit (user_id,aksi,data_lama,data_baru) VALUES (?,?,?,?)"
  )->execute([
    user()['id'] ?? null,
    $aksi,
    $lama === null ? null : json_encode($lama),
    $baru === null ? null : json_encode($baru)
  ]);
}

// ===== CSRF TOKEN =====
function csrf() {
  return $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
}

/**
 * Hitung keranjang.
 * Dipakai oleh preview DAN checkout.
 * Urutan: harga (grosir/member) -> diskon transaksi -> PPN -> pembulatan.
 */
function hitung(PDO $pdo, array $items, $pid, $dt, $dn, $lock = false) {
  $lv = 0;

  if ($pid) {
    $q = $pdo->prepare(
      "SELECT COALESCE(l.diskon_persen,0)
       FROM pelanggan p
       LEFT JOIN level_member l ON l.id=p.level_id
       WHERE p.id=?"
    );

    $q->execute([(int)$pid]);
    $lv = (float)$q->fetchColumn();
  }

  $st = $pdo->prepare(
    "SELECT v.*, p.nama AS produk
     FROM varian v
     JOIN produk p ON p.id=v.produk_id
     WHERE v.id=? AND v.aktif=1 AND p.aktif=1"
     .($lock ? " FOR UPDATE" : "")
  );

  $g = $pdo->prepare(
    "SELECT harga FROM harga_grosir
     WHERE varian_id=? AND min_qty<=?
     ORDER BY min_qty DESC LIMIT 1"
  );

  $lines = [];
  $sub = 0;

  foreach ($items as $it) {
    $qty = max(1, (int)$it['qty']);

    $st->execute([(int)$it['varian_id']]);
    $v = $st->fetch();

    if (!$v) {
      throw new Exception('Produk tidak ditemukan / nonaktif');
    }

    $g->execute([$v['id'], $qty]);
    $gr = $g->fetchColumn();

    $harga = $gr !== false
      ? (float)$gr
      : (float)$v['harga_ecer'];

    if ($lv > 0) {
      $harga = round($harga * (1 - $lv / 100));
    }

    $tot = $harga * $qty;
    $sub += $tot;

    $lines[] = [
      'varian_id' => (int)$v['id'],
      'nama' => $v['produk'].' '.$v['nama_varian'],
      'qty' => $qty,
      'harga' => $harga,
      'harga_pokok' => (float)$v['harga_pokok'],
      'total' => $tot
    ];
  }

  $pot = $dt === 'PERSEN'
    ? $sub * min(max($dn, 0), 100) / 100
    : ($dt === 'NOMINAL'
      ? min(max($dn, 0), $sub)
      : 0);

  $pot = round($pot);
  $dpp = $sub - $pot;
  $rate = (float)setting('tarif_ppn') / 100;

  if (setting('harga_termasuk_pajak') === '1') {
    $pajak = round($dpp - $dpp / (1 + $rate));
    $sebelum = $dpp;
  } else {
    $pajak = round($dpp * $rate);
    $sebelum = $dpp + $pajak;
  }

  $b = max(1, (int)setting('pembulatan'));
  $total = round($sebelum / $b) * $b;

  return [
    'lines' => $lines,
    'subtotal' => $sub,
    'diskon' => $pot,
    'pajak' => $pajak,
    'pembulatan' => $total - $sebelum,
    'total' => $total
  ];
}

// ===== TAMPILAN INTERFACE MODERN =====
function head($judul) { ?>

<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">

<title><?=h($judul)?></title>

<style>

/* ===== GLOBAL ===== */
* {
  box-sizing: border-box;
}

body {
  font-family: 'Segoe UI', Arial, sans-serif;
  margin: 0;
  background: #f1f5f9;
  color: #1e293b;
  font-size: 14px;
}

/* ===== HEADER ===== */
.bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 18px 28px;
  background: #172554;
  color: white;
  box-shadow: 0 3px 12px rgba(0,0,0,.12);
}

.bar b {
  font-size: 21px;
  letter-spacing: .5px;
}

.bar span {
  display: flex;
  align-items: center;
  gap: 18px;
}

.bar a {
  color: #bfdbfe;
  text-decoration: none;
  font-weight: 600;
  transition: .2s;
}

.bar a:hover {
  color: white;
}

/* ===== LAYOUT ===== */
.grid {
  display: grid;
  grid-template-columns: 1fr 1.4fr;
  gap: 20px;
  max-width: 1400px;
  margin: auto;
  padding: 24px;
}

/* ===== CARD ===== */
.card {
  background: white;
  border-radius: 14px;
  padding: 22px;
  margin-bottom: 15px;
  box-shadow: 0 4px 15px rgba(15,23,42,.06);
  border: 1px solid #e2e8f0;
}

/* ===== INPUT DAN SELECT ===== */
input,
select {
  padding: 11px 13px;
  margin: 5px 2px;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  font: inherit;
  background: white;
  color: #334155;
  outline: none;
}

input:focus,
select:focus {
  border-color: #3b82f6;
  box-shadow: 0 0 0 3px rgba(59,130,246,.12);
}

#q {
  width: 100%;
  font-size: 15px;
  padding: 15px;
  background: #f8fafc;
}

/* ===== BUTTON ===== */
button {
  cursor: pointer;
  padding: 10px 16px;
  border: none;
  border-radius: 8px;
  font: inherit;
  font-weight: 600;
  background: #e2e8f0;
  color: #334155;
  transition: .2s;
}

button:hover {
  filter: brightness(.94);
  transform: translateY(-1px);
}

#pas {
  background: #dbeafe;
  color: #1d4ed8;
}

/* ===== TOMBOL BAYAR ===== */
#bayar {
  background: #16a34a !important;
  color: white !important;
  border: none !important;
  padding: 15px;
  border-radius: 10px;
  font-size: 18px;
  font-weight: bold;
  margin-top: 15px;
  box-shadow: 0 4px 10px rgba(22,163,74,.2);
}

#bayar:hover {
  background: #15803d !important;
}

/* ===== TABLE ===== */
table {
  width: 100%;
  border-collapse: collapse;
  margin-bottom: 15px;
}

th {
  background: #f1f5f9;
  color: #475569;
  font-weight: 700;
  padding: 13px 10px;
}

td {
  border-bottom: 1px solid #e2e8f0;
  padding: 12px 10px;
  text-align: left;
}

/* ===== TOMBOL HAPUS ITEM ===== */
td button {
  background: #fee2e2;
  color: #dc2626;
  padding: 6px 10px;
}

/* ===== QUANTITY ===== */
.qty {
  width: 65px;
  text-align: center;
}

/* ===== HASIL PENCARIAN ===== */
.item {
  padding: 14px;
  border: 1px solid #e2e8f0;
  border-radius: 9px;
  margin: 8px 0;
  cursor: pointer;
  background: #fff;
  transition: .2s;
}

.item:hover {
  background: #eff6ff;
  border-color: #60a5fa;
  transform: translateX(3px);
}

/* ===== TOTAL PEMBAYARAN ===== */
#tot {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 16px;
  line-height: 2;
  margin: 15px 0 !important;
}

.big {
  font-size: 22px;
  color: #15803d;
}

/* ===== TAMBAHAN ===== */
.wrap {
  max-width: 1100px;
  margin: auto;
  padding: 20px;
}

.err {
  color: #dc2626;
}

.ok {
  color: #16a34a;
}

/* ===== RESPONSIVE ===== */
@media(max-width:800px) {

  .grid {
    grid-template-columns: 1fr;
    padding: 12px;
  }

  .bar {
    padding: 15px;
    flex-wrap: wrap;
    gap: 12px;
  }

  .bar span {
    gap: 12px;
  }

  .card {
    padding: 15px;
    overflow-x: auto;
  }

  table {
    min-width: 450px;
  }

  input,
  select {
    max-width: 100%;
  }

}

</style>
</head>

<body>

<?php }
