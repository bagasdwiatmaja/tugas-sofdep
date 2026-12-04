<?php
require 'config.php';

$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $s = $pdo->prepare(
    "SELECT * FROM users WHERE username=? AND aktif=1"
  );

  $s->execute([$_POST['username'] ?? '']);
  $u = $s->fetch();

  if ($u && password_verify($_POST['pin'] ?? '', $u['pin_hash'])) {
    session_regenerate_id(true);

    $_SESSION['user'] = [
      'id' => $u['id'],
      'nama' => $u['nama'],
      'role' => $u['role']
    ];

    csrf();
    audit('login');

    header('Location: index.php');
    exit;
  }

  $err = 'Username atau PIN salah';
}

head('Login');
?>

<style>
.login-page {
  min-height: 100vh;
  display: flex;
  justify-content: center;
  align-items: center;
  padding: 20px;
  background: linear-gradient(135deg, #172554, #2563eb);
}

.login-card {
  width: 100%;
  max-width: 390px;
  background: white;
  padding: 38px 32px;
  border-radius: 18px;
  box-shadow: 0 15px 40px rgba(0,0,0,.2);
}

.login-logo {
  width: 65px;
  height: 65px;
  display: flex;
  align-items: center;
  justify-content: center;
  margin: 0 auto 18px;
  background: #dbeafe;
  color: #1d4ed8;
  border-radius: 18px;
  font-size: 30px;
  font-weight: bold;
}

.login-card h2 {
  text-align: center;
  font-size: 25px;
  color: #172554;
  margin: 0 0 8px;
}

.login-subtitle {
  text-align: center;
  color: #64748b;
  margin-bottom: 28px;
}

.login-card label {
  display: block;
  font-weight: 600;
  color: #334155;
  margin: 15px 0 6px;
}

.login-card input {
  width: 100%;
  padding: 13px;
  margin: 0;
  border: 1px solid #cbd5e1;
  border-radius: 9px;
}

.login-card button {
  width: 100%;
  margin-top: 23px;
  padding: 14px;
  background: #2563eb;
  color: white;
  border-radius: 9px;
  font-size: 15px;
  font-weight: bold;
}

.login-card button:hover {
  background: #1d4ed8;
}

.login-error {
  color: #dc2626;
  background: #fee2e2;
  border-radius: 8px;
  padding: 10px;
  font-size: 13px;
  margin-top: 15px;
  text-align: center;
}

.login-footer {
  text-align: center;
  color: #94a3b8;
  font-size: 12px;
  margin-top: 25px;
}

</style>

<div class="login-page">
  <div class="login-card">

    <div class="login-logo">K</div>

    <h2>Selamat Datang</h2>

    <p class="login-subtitle">
      Silakan masuk ke sistem kasir
    </p>

    <form method="post">

      <label>Username</label>

      <input
        name="username"
        placeholder="Masukkan username"
        required
        autofocus
        autocomplete="username"
      >

      <label>PIN</label>

      <input
        name="pin"
        type="password"
        placeholder="Masukkan PIN"
        required
        autocomplete="current-password"
      >

      <button type="submit">
        Masuk ke Dashboard
      </button>

    </form>

    <?php if ($err): ?>
      <div class="login-error">
        <?=h($err)?>
      </div>
    <?php endif; ?>

    <div class="login-footer">
      KASIRNOW &copy; <?=date('Y')?>
      <br>Sistem Kasir Digital
    </div>

  </div>
</div>

</body>
</html>
