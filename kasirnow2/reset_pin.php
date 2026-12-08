<?php
require 'config.php';

// Ganti sesuai akun yang ingin diperbaiki
$username = 'owner';
$pin_baru = '123456';

// Ubah PIN menjadi hash
$hash = password_hash($pin_baru, PASSWORD_DEFAULT);

// Simpan ke database
$stmt = $pdo->prepare(
    "UPDATE users SET pin_hash = ? WHERE username = ?"
);

$stmt->execute([$hash, $username]);

if ($stmt->rowCount() > 0) {
    echo "PIN berhasil diperbarui!";
} else {
    echo "Username tidak ditemukan atau tidak ada perubahan.";
}
?>