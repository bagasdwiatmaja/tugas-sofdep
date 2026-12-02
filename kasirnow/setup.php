<?php // Jalankan SEKALI di browser: mengisi PIN awal (123456) untuk user contoh. LALU HAPUS FILE INI.
require 'config.php';
$n = $pdo->prepare("UPDATE users SET pin_hash=? WHERE pin_hash='GANTI_DENGAN_HASH'");
$n->execute([password_hash('123456', PASSWORD_DEFAULT)]);
echo $n->rowCount().' user diperbarui. PIN awal: 123456 (username: owner / admin / kasir1). HAPUS setup.php sekarang, lalu ganti PIN.';
