<?php
require 'config.php'; wajib_login();
$pesan = isset($_GET['ok']) ? 'Pengaturan berhasil disimpan.' : '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!hash_equals(csrf(), $_POST['csrf'] ?? '')) die('Token tidak valid');
  try {
    $aksi = $_POST['aksi'] ?? '';
    if ($aksi === 'tampilan') {
      $warna = $_POST['warna_tema'] ?? '#3157d5';
      if (!preg_match('/^#[0-9a-fA-F]{6}$/', $warna)) throw new Exception('Warna tema tidak valid.');
      $bg = upload_gambar('background', 'background');
      $simpan = function($k, $v) use ($pdo) {
        $q = $pdo->prepare('SELECT COUNT(*) FROM pengaturan WHERE kunci=?'); $q->execute([$k]);
        if ($q->fetchColumn()) $pdo->prepare('UPDATE pengaturan SET nilai=? WHERE kunci=?')->execute([$v, $k]);
        else $pdo->prepare('INSERT INTO pengaturan (kunci,nilai) VALUES (?,?)')->execute([$k, $v]);
      };
      $simpan('warna_tema', $warna);
      if ($bg) $simpan('background_url', $bg);
      audit('ubah_tampilan', null, ['warna'=>$warna, 'background'=>$bg]);
      header('Location: pengaturan.php?ok=1'); exit;
    } elseif ($aksi === 'profil') {
      $nama = trim($_POST['nama'] ?? '');
      if ($nama === '') throw new Exception('Nama tidak boleh kosong.');
      $foto = upload_gambar('foto', 'profil');
      if ($foto) $pdo->prepare('UPDATE users SET nama=?, foto=? WHERE id=?')->execute([$nama, $foto, user()['id']]);
      else $pdo->prepare('UPDATE users SET nama=? WHERE id=?')->execute([$nama, user()['id']]);
      $_SESSION['user']['nama'] = $nama;
      if ($foto) $_SESSION['user']['foto'] = $foto;
      audit('ubah_profil', null, ['nama'=>$nama]);
      header('Location: pengaturan.php?ok=1'); exit;
    }
  } catch (Throwable $e) { $pesan = 'Gagal: '.$e->getMessage(); }
}
$warna = setting('warna_tema') ?: '#3157d5';
$background = setting('background_url');
$foto = user()['foto'] ?? '';
$csrfValue = csrf();
head('Pengaturan KasirNow'); ?>
<div class="bar"><b><?=h(setting('nama_toko'))?> <small style="font-size:11px;font-weight:500;color:#b9c8ee">PENGATURAN</small></b><span><a href="index.php">Halaman kasir</a><?php if (izin('laporan')): ?><a href="admin.php">Admin</a><?php endif; ?><a href="logout.php">Keluar</a></span></div>
<div class="wrap">
  <p class="<?=strpos($pesan, 'Gagal') === 0 ? 'err' : 'ok'?>"><?=h($pesan)?></p>
  <div class="card">
    <h2>Pengaturan tampilan</h2><p>Atur warna utama dan background halaman aplikasi kasir.</p>
    <?php if ($background): ?><p>Background saat ini:</p><img src="<?=h($background)?>" alt="Background saat ini" style="width:100%;max-height:180px;object-fit:cover;border-radius:12px"><?php endif; ?>
    <form method="post" enctype="multipart/form-data" style="display:block">
      <input type="hidden" name="csrf" value="<?=h($csrfValue)?>"><input type="hidden" name="aksi" value="tampilan">
      <label for="warna_tema">Warna tema</label><input id="warna_tema" type="color" name="warna_tema" value="<?=h($warna)?>" style="width:90px;height:48px;padding:4px">
      <label for="background">Gambar background (opsional, JPG/PNG/WEBP maksimal 3 MB)</label><input id="background" type="file" name="background" accept="image/jpeg,image/png,image/webp">
      <button type="submit" style="background:var(--brand);color:white">Simpan tampilan</button>
    </form>
  </div>
  <div class="card">
    <h2>Profil pengguna</h2><p>Ubah nama dan foto profil akun yang sedang digunakan.</p>
    <?php if ($foto): ?><img src="<?=h($foto)?>" alt="Foto profil" class="avatar" style="width:90px;height:90px"><?php else: ?><div style="width:90px;height:90px;border-radius:50%;background:#e8edfa;display:grid;place-items:center;font-size:32px">👤</div><?php endif; ?>
    <form method="post" enctype="multipart/form-data" style="display:block">
      <input type="hidden" name="csrf" value="<?=h($csrfValue)?>"><input type="hidden" name="aksi" value="profil">
      <label for="nama">Nama pengguna</label><input id="nama" name="nama" value="<?=h(user()['nama'])?>" required>
      <label for="foto">Foto profil (JPG/PNG/WEBP maksimal 3 MB)</label><input id="foto" type="file" name="foto" accept="image/jpeg,image/png,image/webp">
      <button type="submit" style="background:var(--brand);color:white">Simpan profil</button>
    </form>
  </div>
</div></body></html>
