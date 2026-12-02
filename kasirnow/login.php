<?php require 'config.php';
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $s = $pdo->prepare("SELECT * FROM users WHERE username=? AND aktif=1"); $s->execute([$_POST['username'] ?? '']);
  $u = $s->fetch();
  if ($u && password_verify($_POST['pin'] ?? '', $u['pin_hash'])) {
    session_regenerate_id(true);
    $_SESSION['user'] = ['id' => $u['id'], 'nama' => $u['nama'], 'role' => $u['role']];
    csrf(); audit('login'); header('Location: index.php'); exit;
  }
  $err = 'Username atau PIN salah';
}
head('Login'); ?>
<div class="wrap" style="max-width:340px"><div class="card"><h2>Login Kasir</h2>
<form method="post"><input name="username" placeholder="Username" required autofocus style="width:94%"><br>
<input name="pin" type="password" placeholder="PIN" required style="width:94%"><br>
<button style="width:98%">Masuk</button></form><p class="err"><?=h($err)?></p></div></div></body></html>
