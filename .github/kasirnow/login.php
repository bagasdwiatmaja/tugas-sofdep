<?php require 'config.php';
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $s = $pdo->prepare("SELECT * FROM users WHERE username=? AND aktif=1"); $s->execute([$_POST['username'] ?? '']);
  $u = $s->fetch();
  if ($u && password_verify($_POST['pin'] ?? '', $u['pin_hash'])) {
    session_regenerate_id(true);
    $_SESSION['user'] = ['id' => $u['id'], 'nama' => $u['nama'], 'role' => $u['role'], 'foto' => $u['foto'] ?? ''];
    csrf(); audit('login'); header('Location: index.php'); exit;
  }
  $err = 'Username atau PIN salah';
}
head('Masuk ke KasirNow'); ?>
<div class="wrap" style="max-width:340px"><div class="card"><h2>Selamat datang</h2><p style="color:#718096;margin:0">Masuk untuk mulai menggunakan sistem kasir.</p>
<form method="post"><label for="username">Username</label><input id="username" name="username" placeholder="Masukkan username" required autofocus>
<label for="pin">PIN</label><input id="pin" name="pin" type="password" placeholder="Masukkan PIN" required>
<button type="submit">Masuk ke aplikasi</button></form><p class="err"><?=h($err)?></p></div></div></body></html>
