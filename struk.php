<?php require 'config.php'; wajib_login();
$id = (int)($_GET['id'] ?? 0);
$s = $pdo->prepare("SELECT t.*,u.nama kasir,p.nama pelanggan FROM transaksi t JOIN users u ON u.id=t.kasir_id LEFT JOIN pelanggan p ON p.id=t.pelanggan_id WHERE t.id=?");
$s->execute([$id]); $t = $s->fetch(); if (!$t) die('Struk tidak ditemukan');
$i = $pdo->prepare("SELECT * FROM transaksi_item WHERE transaksi_id=?"); $i->execute([$id]);
$p = $pdo->prepare("SELECT * FROM pembayaran WHERE transaksi_id=?"); $p->execute([$id]);
?><!doctype html><meta charset="utf-8"><title><?=h($t['no_struk'])?></title>
<style>body{font:13px/1.6 "Courier New",monospace;width:300px;margin:16px auto;color:#000}hr{border:0;border-top:1px dashed #000;margin:8px 0}.r{float:right}@media print{body{margin:0}}</style>
<body onload="window.print()"><center><b><?=h(setting('nama_toko'))?></b><br><?=h($t['no_struk'])?><br><?=h($t['waktu'])?><br>Kasir: <?=h($t['kasir'])?>
<?php if ($t['pelanggan']) echo '<br>Member: '.h($t['pelanggan']); ?><?php if ($t['status'] === 'VOID') echo '<br><b>*** VOID ***</b>'; ?></center><hr>
<?php foreach ($i as $r): ?><?=h($r['nama_produk'])?><br><?=$r['qty']?> x <?=number_format($r['harga_satuan'], 0, ',', '.')?><span class="r"><?=number_format($r['total'], 0, ',', '.')?></span><br><?php endforeach; ?><hr>
Subtotal<span class="r"><?=number_format($t['subtotal'], 0, ',', '.')?></span><br>
Diskon<span class="r">-<?=number_format($t['diskon_total'], 0, ',', '.')?></span><br>
PPN<span class="r"><?=number_format($t['pajak'], 0, ',', '.')?></span><br>
Pembulatan<span class="r"><?=number_format($t['pembulatan'], 0, ',', '.')?></span><br>
<b>TOTAL<span class="r"><?=number_format($t['total'], 0, ',', '.')?></span></b><hr>
<?php foreach ($p as $r): ?><?=$r['metode']?><span class="r"><?=number_format($r['uang_diterima'] ?? $r['jumlah'], 0, ',', '.')?></span><br>
<?php if ($r['kembalian'] > 0): ?>Kembali<span class="r"><?=number_format($r['kembalian'], 0, ',', '.')?></span><br><?php endif; endforeach; ?>
<?php if ($t['poin_didapat']) echo '<hr>Poin didapat: '.$t['poin_didapat']; ?><center><hr>Terima kasih</center></body>
