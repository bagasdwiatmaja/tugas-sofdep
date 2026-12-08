-- Jalankan sekali di database db_kasir sebelum menggunakan fitur baru.
-- Kolom gambar menyimpan lokasi file foto produk.
ALTER TABLE produk ADD COLUMN gambar VARCHAR(255) NULL;

-- Kolom foto menyimpan lokasi foto profil setiap akun.
ALTER TABLE users ADD COLUMN foto VARCHAR(255) NULL;

-- Pengaturan tema dan background. Tabel pengaturan yang lama tetap digunakan.
INSERT INTO pengaturan (kunci, nilai) VALUES
('warna_tema', '#3157d5'),
('background_url', '')
ON DUPLICATE KEY UPDATE nilai = VALUES(nilai);
