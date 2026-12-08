<?php require 'config.php'; header('Content-Type: application/json');
if (!user()) json_out(['error' => 'Belum login'], 401);
$in = json_decode(file_get_contents('php://input'), true) ?? [];
$a = $_GET['a'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals(csrf(), $_SERVER['HTTP_X_CSRF'] ?? '')) json_out(['error' => 'Token tidak valid'], 403);

try {
  switch ($a) {

  case 'cari':   // barcode (angka >= 8 digit) atau nama/SKU
    wajib_izin('cari');
    $q = trim($_GET['q'] ?? '');
    $sql = "SELECT v.id,p.nama AS produk,p.gambar,v.nama_varian,v.sku,v.harga_ecer,v.stok FROM varian v
            JOIN produk p ON p.id=v.produk_id WHERE v.aktif=1 AND p.aktif=1 AND ";
    if (ctype_digit($q) && strlen($q) >= 8) { $s = $pdo->prepare($sql."v.barcode=?"); $s->execute([$q]); }
    else { $s = $pdo->prepare($sql."(p.nama LIKE ? OR v.sku LIKE ? OR v.nama_varian LIKE ?) LIMIT 20"); $s->execute(["%$q%", "%$q%", "%$q%"]); }
    json_out($s->fetchAll());

  case 'hitung':
    wajib_izin('transaksi');
    json_out(hitung($pdo, $in['items'] ?? [], $in['pelanggan_id'] ?? null, $in['diskon_tipe'] ?? null, (float)($in['diskon_nilai'] ?? 0)));

  case 'checkout':
    wajib_izin('transaksi');
    $dt = $in['diskon_tipe'] ?? null; $dn = (float)($in['diskon_nilai'] ?? 0);
    if (!$dt || $dn <= 0) { $dt = null; $dn = 0; }
    if ($dt && !izin('beri_diskon') && !cek_supervisor($in['supervisor_pin'] ?? '')) throw new Exception('Diskon butuh PIN supervisor yang benar');
    if (empty($in['items'])) throw new Exception('Keranjang kosong');
    $pid = $in['pelanggan_id'] ?: null;

    $pdo->beginTransaction();
    $r = hitung($pdo, $in['items'], $pid, $dt, $dn, true);   // kunci baris varian (FOR UPDATE)

    // Validasi pembayaran (split payment)
    $bayar = 0; $tunai = 0; $nontunai = [];
    foreach ($in['pembayaran'] ?? [] as $p) {
      $j = (float)$p['jumlah']; if ($j <= 0) continue;
      if (!in_array($p['metode'], ['TUNAI', 'TRANSFER', 'QRIS'], true)) throw new Exception('Metode bayar tidak valid');
      $bayar += $j;
      if ($p['metode'] === 'TUNAI') $tunai += $j; else $nontunai[] = [$p['metode'], $j, $p['ref'] ?? null];
    }
    if ($bayar < $r['total']) throw new Exception('Pembayaran kurang '.rp($r['total'] - $bayar));
    if ($bayar - $r['total'] > $tunai) throw new Exception('Kelebihan bayar non-tunai tidak bisa dikembalikan');
    $kembali = $bayar - $r['total'];                         // kembalian hanya dari tunai

    $pdo->prepare("INSERT INTO transaksi (no_struk,kasir_id,pelanggan_id,subtotal,diskon_tipe,diskon_nilai,diskon_total,pajak,pembulatan,total,status)
                   VALUES (?,?,?,?,?,?,?,?,?,?,'LUNAS')")
        ->execute(['TMP'.uniqid(), user()['id'], $pid, $r['subtotal'], $dt, $dn, $r['diskon'], $r['pajak'], $r['pembulatan'], $r['total']]);
    $tid = $pdo->lastInsertId();
    $no = 'INV-'.date('Ymd').'-'.str_pad($tid, 5, '0', STR_PAD_LEFT);

    $ins = $pdo->prepare("INSERT INTO transaksi_item (transaksi_id,varian_id,nama_produk,qty,harga_satuan,harga_pokok,diskon_item,total) VALUES (?,?,?,?,?,?,0,?)");
    $kur = $pdo->prepare("CALL sp_kurangi_stok(?,?,?)");
    foreach ($r['lines'] as $l) {
      $kur->execute([$l['varian_id'], $l['qty'], (int)setting('izinkan_stok_minus')]); $kur->closeCursor();
      $ins->execute([$tid, $l['varian_id'], $l['nama'], $l['qty'], $l['harga'], $l['harga_pokok'], $l['total']]);
    }

    $pay = $pdo->prepare("INSERT INTO pembayaran (transaksi_id,metode,jumlah,uang_diterima,kembalian,ref_gateway,status) VALUES (?,?,?,?,?,?,'LUNAS')");
    if ($tunai > 0) $pay->execute([$tid, 'TUNAI', $tunai - $kembali, $tunai, $kembali, null]);
    // TRANSFER/QRIS: di sini dianggap sudah dikonfirmasi manual oleh kasir.
    // Untuk Midtrans/Xendit: buat tagihan dgn status MENUNGGU, lalu ubah jadi LUNAS lewat webhook (cek ref_gateway unik + verifikasi signature).
    foreach ($nontunai as [$m, $j, $ref]) $pay->execute([$tid, $m, $j, null, 0, $ref ?: null]);

    $poin = 0;
    if ($pid) {
      $poin = (int)floor($r['total'] / max(1, (int)setting('rupiah_per_poin')));
      $pdo->prepare("UPDATE pelanggan SET poin=poin+? WHERE id=?")->execute([$poin, $pid]);
      $pdo->prepare("UPDATE pelanggan SET level_id=(SELECT id FROM level_member WHERE min_poin<=? ORDER BY min_poin DESC LIMIT 1) WHERE id=?")
          ->execute([$pdo->query("SELECT poin FROM pelanggan WHERE id=".(int)$pid)->fetchColumn(), $pid]);
    }
    $pdo->prepare("UPDATE transaksi SET no_struk=?, poin_didapat=? WHERE id=?")->execute([$no, $poin, $tid]);
    audit('transaksi', null, ['no_struk' => $no, 'total' => $r['total']]);
    $pdo->commit();
    json_out(['id' => (int)$tid, 'no_struk' => $no, 'total' => $r['total'], 'kembalian' => $kembali]);

  case 'void':
    wajib_izin('transaksi');
    $alasan = trim($in['alasan'] ?? ''); if ($alasan === '') throw new Exception('Alasan wajib diisi');
    $oleh = izin('void') ? user()['id'] : cek_supervisor($in['supervisor_pin'] ?? '', ['OWNER']);
    if (!$oleh) throw new Exception('Void butuh PIN Owner');
    $pdo->beginTransaction();
    $s = $pdo->prepare("SELECT * FROM transaksi WHERE id=? FOR UPDATE"); $s->execute([(int)$in['id']]); $t = $s->fetch();
    if (!$t) throw new Exception('Transaksi tidak ditemukan');
    if ($t['status'] === 'VOID') throw new Exception('Transaksi sudah di-void');
    $it = $pdo->prepare("SELECT varian_id,qty FROM transaksi_item WHERE transaksi_id=?"); $it->execute([$t['id']]);
    foreach ($it->fetchAll() as $i) $pdo->prepare("UPDATE varian SET stok=stok+? WHERE id=?")->execute([$i['qty'], $i['varian_id']]);
    if ($t['pelanggan_id']) $pdo->prepare("UPDATE pelanggan SET poin=GREATEST(0,poin-?) WHERE id=?")->execute([$t['poin_didapat'], $t['pelanggan_id']]);
    $pdo->prepare("UPDATE transaksi SET status='VOID',alasan_void=?,void_oleh=? WHERE id=?")->execute([$alasan, $oleh, $t['id']]);
    audit('void', ['status' => $t['status']], ['no_struk' => $t['no_struk'], 'alasan' => $alasan]);
    $pdo->commit();   // transaksi TIDAK dihapus, hanya diubah statusnya
    json_out(['ok' => true]);

  default: json_out(['error' => 'Aksi tidak dikenal'], 404);
  }
} catch (Throwable $e) {
  if ($pdo->inTransaction()) $pdo->rollBack();
  json_out(['error' => $e instanceof PDOException ? ($e->errorInfo[2] ?? 'Kesalahan database') : $e->getMessage()], 400);
}
