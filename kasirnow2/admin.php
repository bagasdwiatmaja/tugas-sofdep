<?php require 'config.php'; wajib_login(); wajib_izin('laporan');

// Ekspor CSV (bisa dibuka di Excel)
if (isset($_GET['export'])) {
  $rows = $pdo->query("SELECT t.no_struk,t.waktu,u.nama kasir,t.subtotal,t.diskon_total,t.pajak,t.total,t.status
                       FROM transaksi t JOIN users u ON u.id=t.kasir_id ORDER BY t.id DESC")->fetchAll();
  header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename=penjualan_'.date('Ymd').'.csv');
  $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
  if ($rows) fputcsv($o, array_keys($rows[0]), ',', '"', '\\');
  foreach ($rows as $r) fputcsv($o, $r, ',', '"', '\\');
  exit;
}

$pesan = $_GET['ok'] ?? '' ? 'Tersimpan.' : '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!hash_equals(csrf(), $_POST['csrf'] ?? '')) die('Token tidak valid');
  try {
    $pdo->beginTransaction();
    switch ($_POST['act'] ?? '') {
      case 'produk':
        wajib_izin('produk');
        $gambar = upload_gambar('gambar', 'produk');
        $pdo->prepare("INSERT INTO produk (kategori_id,nama,gambar) VALUES (?,?,?)")->execute([$_POST['kategori'] ?: null, $_POST['nama'], $gambar]);
        $pid = $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO varian (produk_id,sku,barcode,nama_varian,harga_pokok,harga_ecer,stok,stok_minimum) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$pid, $_POST['sku'], $_POST['barcode'] ?: null, $_POST['nama_varian'] ?: 'Standar', (float)$_POST['hpp'], (float)$_POST['harga'], (int)$_POST['stok'], (int)$_POST['min']]);
        audit('tambah_produk', null, $_POST['nama']); break;

      case 'varian':   // stok/minimum: ADMIN+; harga: hanya OWNER
        wajib_izin('stok'); $id = (int)$_POST['id'];
        $lama = $pdo->query("SELECT harga_pokok,harga_ecer,stok,stok_minimum FROM varian WHERE id=$id")->fetch();
        $baru = $lama; $baru['stok'] = (int)$_POST['stok']; $baru['stok_minimum'] = (int)$_POST['min'];
        if (izin('ubah_harga')) { $baru['harga_ecer'] = (float)$_POST['harga']; $baru['harga_pokok'] = (float)$_POST['hpp']; }
        $pdo->prepare("UPDATE varian SET harga_pokok=:harga_pokok,harga_ecer=:harga_ecer,stok=:stok,stok_minimum=:stok_minimum WHERE id=$id")->execute($baru);
        audit('ubah_varian', $lama, $baru); break;

      case 'terima':   // kulakan dari supplier
        wajib_izin('stok'); $vid = (int)$_POST['varian']; $q = (int)$_POST['qty']; $hp = (float)$_POST['hpp'];
        if ($q < 1) throw new Exception('Qty minimal 1');
        $pdo->prepare("INSERT INTO pembelian (supplier_id,user_id,tanggal,total) VALUES (?,?,CURDATE(),?)")->execute([$_POST['supplier'] ?: null, user()['id'], $q * $hp]);
        $pb = $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO pembelian_item (pembelian_id,varian_id,qty,harga_pokok) VALUES (?,?,?,?)")->execute([$pb, $vid, $q, $hp]);
        $c = $pdo->prepare("CALL sp_terima_barang(?,?,?)"); $c->execute([$vid, $q, $hp]); $c->closeCursor();
        audit('terima_barang', null, ['varian' => $vid, 'qty' => $q]); break;

      case 'pelanggan':
        wajib_izin('pelanggan');
        $pdo->prepare("INSERT INTO pelanggan (nama,hp,level_id) VALUES (?,?,(SELECT id FROM level_member ORDER BY min_poin LIMIT 1))")->execute([$_POST['nama'], $_POST['hp'] ?: null]);
        audit('tambah_pelanggan', null, $_POST['nama']); break;
    }
    $pdo->commit(); header('Location: admin.php?ok=1'); exit;
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $pesan = 'Gagal: '.($e instanceof PDOException ? ($e->errorInfo[2] ?? 'kesalahan database') : $e->getMessage());
  }
}

function tbl($rows) {
  if (!$rows) return '<p>Belum ada data.</p>';
  $o = '<table><tr>'; foreach (array_keys($rows[0]) as $k) $o .= '<th>'.h($k).'</th>'; $o .= '</tr>';
  foreach ($rows as $r) { $o .= '<tr>'; foreach ($r as $v) $o .= '<td>'.h(is_numeric($v) && strpos((string)$v, '.') !== false ? number_format($v, 0, ',', '.') : $v).'</td>'; $o .= '</tr>'; }
  return $o.'</table>';
}
$kat = $pdo->query("SELECT * FROM kategori")->fetchAll();
$sup = $pdo->query("SELECT * FROM supplier")->fetchAll();
$var = $pdo->query("SELECT v.*,p.nama produk FROM varian v JOIN produk p ON p.id=v.produk_id ORDER BY p.nama,v.nama_varian")->fetchAll();
$csrf = '<input type="hidden" name="csrf" value="'.csrf().'">';
head('Admin'); ?>
<div class="bar"><b><?=h(setting('nama_toko'))?> <small style="font-size:11px;font-weight:500;color:#b9c8ee">PENGELOLAAN TOKO</small></b><span><a href="index.php">Halaman kasir</a><a href="pengaturan.php">Pengaturan & Profil</a><a href="logout.php">Keluar</a></span></div>
<div class="wrap">
<p class="<?=strpos($pesan, 'Gagal') === 0 ? 'err' : 'ok'?>"><?=h($pesan)?></p>

<div class="card"><h3>Ringkasan dan laporan</h3><p style="color:#718096;margin-top:-8px">Pantau penjualan, laba, produk terlaris, dan stok yang perlu ditambah.</p>
 <a href="?export=1">⬇ Ekspor penjualan (CSV/Excel)</a>
 <h4>Penjualan 7 hari terakhir</h4><?=tbl($pdo->query("SELECT * FROM v_penjualan_harian ORDER BY tanggal DESC LIMIT 7")->fetchAll())?>
 <?php if (izin('laba')): ?><h4>Laba kotor harian</h4><?=tbl($pdo->query("SELECT * FROM v_laba_kotor_harian ORDER BY tanggal DESC LIMIT 7")->fetchAll())?><?php endif; ?>
 <h4>10 Produk terlaris</h4><?=tbl($pdo->query("SELECT nama_produk,total_terjual,total_pendapatan FROM v_produk_terlaris LIMIT 10")->fetchAll())?>
 <h4>Stok menipis</h4><?=tbl($pdo->query("SELECT produk,nama_varian,sku,stok,stok_minimum FROM v_stok_menipis")->fetchAll())?>
</div>

<div class="card"><h3>Riwayat transaksi terbaru</h3><p style="color:#718096;margin-top:-8px">Klik nomor struk untuk melihat atau mencetak bukti transaksi.</p><table><tr><th>No</th><th>Waktu</th><th>Total</th><th>Status</th><th></th></tr>
<?php foreach ($pdo->query("SELECT id,no_struk,waktu,total,status FROM transaksi ORDER BY id DESC LIMIT 20") as $t): ?>
<tr><td><a href="struk.php?id=<?=$t['id']?>" target="_blank"><?=h($t['no_struk'])?></a></td><td><?=h($t['waktu'])?></td><td><?=rp($t['total'])?></td><td><?=$t['status']?></td>
<td><?php if ($t['status'] !== 'VOID'): ?><button onclick="voidTrx(<?=$t['id']?>)">Void</button><?php endif; ?></td></tr><?php endforeach; ?></table></div>

<div class="card"><h3>Tambah produk baru</h3><p style="color:#718096;margin-top:-8px">Masukkan informasi barang yang akan dijual.</p><form method="post" enctype="multipart/form-data"><?=$csrf?><input type="hidden" name="act" value="produk">
 <input name="nama" placeholder="Nama produk" required><label>Foto produk (JPG/PNG/WEBP, maks. 3 MB)</label><input type="file" name="gambar" accept="image/jpeg,image/png,image/webp"><select name="kategori"><option value="">- kategori -</option><?php foreach ($kat as $k): ?><option value="<?=$k['id']?>"><?=h($k['nama'])?></option><?php endforeach; ?></select>
 <input name="nama_varian" placeholder="Varian (M / Merah)"><input name="sku" placeholder="SKU" required><input name="barcode" placeholder="Barcode">
 <input name="hpp" type="number" placeholder="Harga pokok" required><input name="harga" type="number" placeholder="Harga ecer" required>
 <input name="stok" type="number" placeholder="Stok awal" value="0"><input name="min" type="number" placeholder="Stok min" value="0"><button>Simpan</button></form></div>

<div class="card"><h3>Tambah stok dari supplier</h3><p style="color:#718096;margin-top:-8px">Catat barang masuk agar jumlah stok selalu diperbarui.</p><form method="post"><?=$csrf?><input type="hidden" name="act" value="terima">
 <select name="supplier"><option value="">- supplier -</option><?php foreach ($sup as $s): ?><option value="<?=$s['id']?>"><?=h($s['nama'])?></option><?php endforeach; ?></select>
 <select name="varian"><?php foreach ($var as $v): ?><option value="<?=$v['id']?>"><?=h($v['produk'].' '.$v['nama_varian'])?></option><?php endforeach; ?></select>
 <input name="qty" type="number" min="1" placeholder="Qty" required><input name="hpp" type="number" placeholder="Harga pokok/unit" required><button>Terima</button></form></div>

<div class="card"><h3>Kelola stok dan harga <?=izin('ubah_harga') ? '' : '(harga hanya bisa diubah Owner)'?></h3><table>
<tr><th>Produk</th><th>SKU</th><th>Stok</th><th>Min</th><th>HPP</th><th>Harga</th><th></th></tr>
<?php foreach ($var as $v): ?><form method="post"><?=$csrf?><input type="hidden" name="act" value="varian"><input type="hidden" name="id" value="<?=$v['id']?>">
<tr><td><?=h($v['produk'].' '.$v['nama_varian'])?></td><td><?=h($v['sku'])?></td>
<td><input class="qty" name="stok" type="number" value="<?=$v['stok']?>"></td><td><input class="qty" name="min" type="number" value="<?=$v['stok_minimum']?>"></td>
<td><input name="hpp" type="number" value="<?=(float)$v['harga_pokok']?>" style="width:90px" <?=izin('ubah_harga') ? '' : 'disabled'?>></td>
<td><input name="harga" type="number" value="<?=(float)$v['harga_ecer']?>" style="width:90px" <?=izin('ubah_harga') ? '' : 'disabled'?>></td><td><button>Simpan</button></td></tr></form><?php endforeach; ?></table></div>

<div class="card"><h3>Tambah pelanggan / member</h3><form method="post"><?=$csrf?><input type="hidden" name="act" value="pelanggan">
 <input name="nama" placeholder="Nama" required><input name="hp" placeholder="No. HP"><button>Simpan</button></form></div>
</div>
<script>
async function voidTrx(id){
  const alasan=prompt('Alasan void (wajib):'); if(!alasan) return;
  const pin=<?=izin('void') ? "''" : "prompt('PIN Owner:')"?>;
  const r=await fetch('api.php?a=void',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF':'<?=csrf()?>'},body:JSON.stringify({id,alasan,supervisor_pin:pin})});
  const d=await r.json(); if(d.error) alert(d.error); else location.reload();
}
</script></body></html>
