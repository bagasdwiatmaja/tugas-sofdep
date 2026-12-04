<?php
require 'config.php';
wajib_login();
wajib_izin('laporan');

// Ekspor CSV (bisa dibuka di Excel)
if (isset($_GET['export'])) {
    $rows = $pdo->query("
        SELECT t.no_struk, t.waktu, u.nama kasir,
               t.subtotal, t.diskon_total, t.pajak, t.total, t.status
        FROM transaksi t
        JOIN users u ON u.id = t.kasir_id
        ORDER BY t.id DESC
    ")->fetchAll();

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=penjualan_' . date('Ymd') . '.csv');

    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");

    if ($rows) {
        fputcsv($o, array_keys($rows[0]), ',', '"', '\\');
    }

    foreach ($rows as $r) {
        fputcsv($o, $r, ',', '"', '\\');
    }

    exit;
}

$pesan = !empty($_GET['ok']) ? 'Data berhasil disimpan.' : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(csrf(), $_POST['csrf'] ?? '')) {
        die('Token tidak valid');
    }

    try {
        $pdo->beginTransaction();

        switch ($_POST['act'] ?? '') {

            case 'produk':
                wajib_izin('produk');

                $pdo->prepare("
                    INSERT INTO produk (kategori_id, nama)
                    VALUES (?, ?)
                ")->execute([
                    $_POST['kategori'] ?: null,
                    $_POST['nama']
                ]);

                $pid = $pdo->lastInsertId();

                $pdo->prepare("
                    INSERT INTO varian
                    (produk_id, sku, barcode, nama_varian,
                     harga_pokok, harga_ecer, stok, stok_minimum)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $pid,
                    $_POST['sku'],
                    $_POST['barcode'] ?: null,
                    $_POST['nama_varian'] ?: 'Standar',
                    (float)$_POST['hpp'],
                    (float)$_POST['harga'],
                    (int)$_POST['stok'],
                    (int)$_POST['min']
                ]);

                audit('tambah_produk', null, $_POST['nama']);
                break;

            case 'varian':
                wajib_izin('stok');

                $id = (int)$_POST['id'];

                $lama = $pdo->query("
                    SELECT harga_pokok, harga_ecer, stok, stok_minimum
                    FROM varian WHERE id = $id
                ")->fetch();

                if (!$lama) {
                    throw new Exception('Varian tidak ditemukan.');
                }

                $baru = $lama;
                $baru['stok'] = (int)$_POST['stok'];
                $baru['stok_minimum'] = (int)$_POST['min'];

                if (izin('ubah_harga')) {
                    $baru['harga_ecer'] = (float)$_POST['harga'];
                    $baru['harga_pokok'] = (float)$_POST['hpp'];
                }

                $pdo->prepare("
                    UPDATE varian
                    SET harga_pokok = :harga_pokok,
                        harga_ecer = :harga_ecer,
                        stok = :stok,
                        stok_minimum = :stok_minimum
                    WHERE id = $id
                ")->execute($baru);

                audit('ubah_varian', $lama, $baru);
                break;

            case 'terima':
                wajib_izin('stok');

                $vid = (int)$_POST['varian'];
                $q = (int)$_POST['qty'];
                $hp = (float)$_POST['hpp'];

                if ($q < 1) {
                    throw new Exception('Qty minimal 1');
                }

                $pdo->prepare("
                    INSERT INTO pembelian
                    (supplier_id, user_id, tanggal, total)
                    VALUES (?, ?, CURDATE(), ?)
                ")->execute([
                    $_POST['supplier'] ?: null,
                    user()['id'],
                    $q * $hp
                ]);

                $pb = $pdo->lastInsertId();

                $pdo->prepare("
                    INSERT INTO pembelian_item
                    (pembelian_id, varian_id, qty, harga_pokok)
                    VALUES (?, ?, ?, ?)
                ")->execute([$pb, $vid, $q, $hp]);

                $c = $pdo->prepare("CALL sp_terima_barang(?, ?, ?)");
                $c->execute([$vid, $q, $hp]);
                $c->closeCursor();

                audit('terima_barang', null, [
                    'varian' => $vid,
                    'qty' => $q
                ]);
                break;

            case 'pelanggan':
                wajib_izin('pelanggan');

                $pdo->prepare("
                    INSERT INTO pelanggan (nama, hp, level_id)
                    VALUES (
                        ?,
                        ?,
                        (SELECT id FROM level_member ORDER BY min_poin LIMIT 1)
                    )
                ")->execute([
                    $_POST['nama'],
                    $_POST['hp'] ?: null
                ]);

                audit('tambah_pelanggan', null, $_POST['nama']);
                break;
        }

        $pdo->commit();
        header('Location: admin.php?ok=1');
        exit;

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $pesan = 'Gagal: ' . (
            $e instanceof PDOException
                ? ($e->errorInfo[2] ?? 'Kesalahan database')
                : $e->getMessage()
        );
    }
}

// Fungsi untuk menampilkan tabel data
function tbl($rows) {
    if (!$rows) {
        return '<p class="empty-data">Belum ada data.</p>';
    }

    $o = '<div class="table-wrap"><table class="data-table"><thead><tr>';

    foreach (array_keys($rows[0]) as $k) {
        $o .= '<th>' . h($k) . '</th>';
    }

    $o .= '</tr></thead><tbody>';

    foreach ($rows as $r) {
        $o .= '<tr>';

        foreach ($r as $v) {
            $value = $v;

            if (is_numeric($v) && strpos((string)$v, '.') !== false) {
                $value = number_format($v, 0, ',', '.');
            }

            $o .= '<td>' . h($value) . '</td>';
        }

        $o .= '</tr>';
    }

    return $o . '</tbody></table></div>';
}

// Mengambil data
$kat = $pdo->query("SELECT * FROM kategori")->fetchAll();
$sup = $pdo->query("SELECT * FROM supplier")->fetchAll();

$var = $pdo->query("
    SELECT v.*, p.nama produk
    FROM varian v
    JOIN produk p ON p.id = v.produk_id
    ORDER BY p.nama, v.nama_varian
")->fetchAll();

$csrf = '<input type="hidden" name="csrf" value="' . h(csrf()) . '">';

head('Admin');
?>

<style>
/* ===== ADMIN DASHBOARD ===== */

.admin-page {
    max-width: 1400px;
    margin: 0 auto;
    padding: 20px;
    color: #263247;
}

.admin-topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    flex-wrap: wrap;
    padding: 20px 24px;
    margin-bottom: 22px;
    background: #172554;
    color: white;
    border-radius: 15px;
}

.admin-brand {
    font-size: 19px;
    font-weight: 800;
}

.admin-brand small {
    display: block;
    font-size: 12px;
    font-weight: 400;
    opacity: .75;
    margin-top: 5px;
}

.admin-nav {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.admin-nav a {
    color: white;
    text-decoration: none;
    padding: 9px 15px;
    border-radius: 8px;
    background: rgba(255,255,255,.12);
    font-size: 13px;
    font-weight: 600;
}

.admin-nav a:hover {
    background: rgba(255,255,255,.23);
}

.admin-heading {
    margin: 0 0 5px;
    font-size: 25px;
    font-weight: 800;
    color: #172554;
}

.admin-subtitle {
    color: #718096;
    font-size: 14px;
    margin-bottom: 22px;
}

.admin-card {
    background: #fff;
    border: 1px solid #e5eaf2;
    border-radius: 14px;
    padding: 22px;
    margin-bottom: 20px;
    box-shadow: 0 4px 15px rgba(15, 23, 42, .035);
}

.admin-card h3 {
    margin: 0 0 17px;
    color: #172554;
    font-size: 18px;
    font-weight: 800;
}

.admin-card h4 {
    margin: 24px 0 12px;
    color: #334155;
    font-size: 15px;
}

.admin-card h4:first-of-type {
    margin-top: 20px;
}

.admin-card p {
    color: #64748b;
}

.admin-export {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 11px 16px;
    background: #e8f1ff;
    color: #1d4ed8;
    text-decoration: none;
    border-radius: 9px;
    font-weight: 700;
    font-size: 13px;
}

.admin-export:hover {
    background: #d8e7ff;
}

.admin-alert {
    padding: 13px 16px;
    border-radius: 9px;
    margin-bottom: 18px;
    font-size: 14px;
    font-weight: 600;
}

.admin-alert.ok {
    background: #dcfce7;
    color: #166534;
}

.admin-alert.err {
    background: #fee2e2;
    color: #991b1b;
}

.admin-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
}

.admin-form {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
}

.admin-form input,
.admin-form select,
.stock-field input {
    width: 100%;
    min-width: 0;
    box-sizing: border-box;
    padding: 11px 12px;
    border: 1px solid #dce3ed;
    border-radius: 8px;
    background: #fff;
    color: #263247;
    font-size: 13px;
    outline: none;
}

.admin-form input:focus,
.admin-form select:focus,
.stock-field input:focus {
    border-color: #3b82f6;
    box-shadow: 0 0 0 3px rgba(59,130,246,.1);
}

.admin-form button,
.admin-save,
.admin-void {
    border: none;
    cursor: pointer;
    padding: 11px 17px;
    border-radius: 8px;
    font-weight: 700;
    font-size: 13px;
}

.admin-form button,
.admin-save {
    background: #2563eb;
    color: white;
}

.admin-form button:hover,
.admin-save:hover {
    background: #1d4ed8;
}

.admin-form .full {
    grid-column: 1 / -1;
}

.table-wrap {
    width: 100%;
    overflow-x: auto;
}

.data-table {
    width: 100%;
    border-collapse: collapse;
    min-width: 500px;
    font-size: 13px;
}

.data-table th {
    background: #f1f5f9;
    color: #475569;
    text-align: left;
    font-size: 12px;
    text-transform: uppercase;
    letter-spacing: .3px;
    padding: 13px 12px;
    white-space: nowrap;
}

.data-table td {
    padding: 13px 12px;
    border-bottom: 1px solid #edf0f5;
    color: #475569;
}

.data-table tr:hover td {
    background: #f8fafc;
}

.data-table a {
    color: #2563eb;
    font-weight: 700;
    text-decoration: none;
}

.empty-data {
    padding: 15px;
    background: #f8fafc;
    border-radius: 8px;
    color: #94a3b8;
}

.status-label {
    display: inline-block;
    padding: 5px 9px;
    border-radius: 20px;
    background: #dcfce7;
    color: #166534;
    font-size: 11px;
    font-weight: 800;
}

.status-void {
    background: #fee2e2;
    color: #991b1b;
}

.admin-void {
    background: #fee2e2;
    color: #b91c1c;
    padding: 7px 11px;
}

.admin-void:hover {
    background: #fecaca;
}

.stock-list {
    display: grid;
    gap: 12px;
}

.stock-item {
    display: grid;
    grid-template-columns: minmax(150px, 1.5fr) repeat(4, minmax(75px, .7fr)) auto;
    align-items: end;
    gap: 12px;
    padding: 15px;
    border: 1px solid #e5eaf2;
    border-radius: 10px;
    background: #fff;
}

.stock-product {
    font-weight: 800;
    color: #263247;
    align-self: center;
}

.stock-product small {
    display: block;
    margin-top: 5px;
    color: #94a3b8;
    font-weight: 400;
}

.stock-field label {
    display: block;
    margin-bottom: 6px;
    font-size: 11px;
    font-weight: 700;
    color: #64748b;
}

.stock-field input {
    padding: 9px;
}

.admin-footer {
    text-align: center;
    color: #94a3b8;
    font-size: 12px;
    padding: 15px 0;
}

@media(max-width: 900px) {
    .stock-item {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }

    .stock-product {
        grid-column: 1 / -1;
    }
}

@media(max-width: 650px) {
    .admin-page {
        padding: 12px;
    }

    .admin-topbar {
        padding: 17px;
    }

    .admin-heading {
        font-size: 21px;
    }

    .admin-card {
        padding: 16px;
    }

    .admin-grid {
        grid-template-columns: 1fr;
    }

    .admin-form {
        grid-template-columns: 1fr;
    }

    .admin-form .full {
        grid-column: auto;
    }

    .stock-item {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .stock-product {
        grid-column: 1 / -1;
    }

    .admin-nav {
        width: 100%;
    }

    .admin-nav a {
        flex: 1;
        text-align: center;
    }
}
</style>

<div class="admin-page">

    <header class="admin-topbar">
        <div class="admin-brand">
            <?= h(setting('nama_toko')) ?>
            <small>ADMINISTRATOR PANEL</small>
        </div>

        <nav class="admin-nav">
            <a href="index.php">Kasir</a>
            <a href="admin.php">Dashboard</a>
            <a href="logout.php">Keluar</a>
        </nav>
    </header>

    <h1 class="admin-heading">Dashboard Admin</h1>
    <div class="admin-subtitle">
        Kelola penjualan, produk, stok, dan pelanggan toko.
    </div>

    <?php if ($pesan): ?>
        <div class="admin-alert <?= strpos($pesan, 'Gagal') === 0 ? 'err' : 'ok' ?>">
            <?= h($pesan) ?>
        </div>
    <?php endif; ?>

    <!-- LAPORAN -->
    <section class="admin-card">
        <h3>📊 Laporan Penjualan</h3>

        <a class="admin-export" href="?export=1">
            ⬇ Ekspor Penjualan CSV / Excel
        </a>

        <h4>Penjualan 7 Hari Terakhir</h4>
        <?= tbl($pdo->query("
            SELECT *
            FROM v_penjualan_harian
            ORDER BY tanggal DESC
            LIMIT 7
        ")->fetchAll()) ?>

        <?php if (izin('laba')): ?>
            <h4>Laba Kotor Harian</h4>
            <?= tbl($pdo->query("
                SELECT *
                FROM v_laba_kotor_harian
                ORDER BY tanggal DESC
                LIMIT 7
            ")->fetchAll()) ?>
        <?php endif; ?>

        <h4>10 Produk Terlaris</h4>
        <?= tbl($pdo->query("
            SELECT nama_produk, total_terjual, total_pendapatan
            FROM v_produk_terlaris
            LIMIT 10
        ")->fetchAll()) ?>

        <h4>Stok Menipis</h4>
        <?= tbl($pdo->query("
            SELECT produk, nama_varian, sku, stok, stok_minimum
            FROM v_stok_menipis
        ")->fetchAll()) ?>
    </section>

    <!-- TRANSAKSI -->
    <section class="admin-card">
        <h3>🧾 Transaksi Terbaru</h3>

        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>No. Struk</th>
                        <th>Waktu</th>
                        <th>Total</th>
                        <th>Status</th>
                        <th>Aksi</th>
                    </tr>
                </thead>

                <tbody>
                <?php foreach ($pdo->query("
                    SELECT id, no_struk, waktu, total, status
                    FROM transaksi
                    ORDER BY id DESC
                    LIMIT 20
                ") as $t): ?>

                    <tr>
                        <td>
                            <a href="struk.php?id=<?= (int)$t['id'] ?>" target="_blank">
                                <?= h($t['no_struk']) ?>
                            </a>
                        </td>

                        <td><?= h($t['waktu']) ?></td>
                        <td><?= rp($t['total']) ?></td>

                        <td>
                            <span class="status-label <?= $t['status'] === 'VOID' ? 'status-void' : '' ?>">
                                <?= h($t['status']) ?>
                            </span>
                        </td>

                        <td>
                            <?php if ($t['status'] !== 'VOID'): ?>
                                <button
                                    type="button"
                                    class="admin-void"
                                    onclick="voidTrx(<?= (int)$t['id'] ?>)">
                                    Void
                                </button>
                            <?php else: ?>
                                <span>-</span>
                            <?php endif; ?>
                        </td>
                    </tr>

                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- TAMBAH PRODUK DAN TERIMA BARANG -->
    <div class="admin-grid">

        <?php if (izin('produk')): ?>
        <section class="admin-card">
            <h3>📦 Tambah Produk</h3>

            <form method="post" class="admin-form">
                <?= $csrf ?>
                <input type="hidden" name="act" value="produk">

                <input name="nama" placeholder="Nama produk" required>

                <select name="kategori">
                    <option value="">Pilih kategori</option>
                    <?php foreach ($kat as $k): ?>
                        <option value="<?= (int)$k['id'] ?>">
                            <?= h($k['nama']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <input name="nama_varian" placeholder="Nama varian (M / Merah)">
                <input name="sku" placeholder="SKU" required>
                <input name="barcode" placeholder="Barcode">

                <input name="hpp" type="number" min="0" placeholder="Harga pokok" required>
                <input name="harga" type="number" min="0" placeholder="Harga ecer" required>

                <input name="stok" type="number" min="0" placeholder="Stok awal" value="0">
                <input name="min" type="number" min="0" placeholder="Stok minimum" value="0">

                <button class="full" type="submit">Simpan Produk</button>
            </form>
        </section>
        <?php endif; ?>

        <?php if (izin('stok')): ?>
        <section class="admin-card">
            <h3>🚚 Terima Barang Supplier</h3>

            <form method="post" class="admin-form">
                <?= $csrf ?>
                <input type="hidden" name="act" value="terima">

                <select name="supplier">
                    <option value="">Pilih supplier</option>
                    <?php foreach ($sup as $s): ?>
                        <option value="<?= (int)$s['id'] ?>">
                            <?= h($s['nama']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="varian" required>
                    <option value="">Pilih produk</option>
                    <?php foreach ($var as $v): ?>
                        <option value="<?= (int)$v['id'] ?>">
                            <?= h($v['produk'] . ' - ' . $v['nama_varian']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <input name="qty" type="number" min="1" placeholder="Jumlah barang" required>
                <input name="hpp" type="number" min="0" placeholder="Harga pokok per unit" required>

                <button class="full" type="submit">Terima Barang</button>
            </form>
        </section>
        <?php endif; ?>

    </div>

    <!-- KELOLA STOK -->
    <?php if (izin('stok')): ?>
    <section class="admin-card">
        <h3>📋 Kelola Stok & Harga</h3>

        <p>
            <?= izin('ubah_harga')
                ? 'Ubah jumlah stok, stok minimum, dan harga produk.'
                : 'Ubah jumlah stok dan stok minimum. Harga hanya dapat diubah oleh Owner.' ?>
        </p>

        <div class="stock-list">

            <?php foreach ($var as $v): ?>
                <form method="post" class="stock-item">
                    <?= $csrf ?>

                    <input type="hidden" name="act" value="varian">
                    <input type="hidden" name="id" value="<?= (int)$v['id'] ?>">

                    <div class="stock-product">
                        <?= h($v['produk'] . ' - ' . $v['nama_varian']) ?>
                        <small>SKU: <?= h($v['sku']) ?></small>
                    </div>

                    <div class="stock-field">
                        <label>Stok</label>
                        <input name="stok" type="number" min="0"
                            value="<?= (int)$v['stok'] ?>" required>
                    </div>

                    <div class="stock-field">
                        <label>Stok Minimum</label>
                        <input name="min" type="number" min="0"
                            value="<?= (int)$v['stok_minimum'] ?>" required>
                    </div>

                    <div class="stock-field">
                        <label>HPP</label>
                        <input name="hpp" type="number" min="0"
                            value="<?= (float)$v['harga_pokok'] ?>"
                            <?= izin('ubah_harga') ? '' : 'disabled' ?>>
                    </div>

                    <div class="stock-field">
                        <label>Harga Jual</label>
                        <input name="harga" type="number" min="0"
                            value="<?= (float)$v['harga_ecer'] ?>"
                            <?= izin('ubah_harga') ? '' : 'disabled' ?>>
                    </div>

                    <button class="admin-save" type="submit">Simpan</button>
                </form>
            <?php endforeach; ?>

            <?php if (!$var): ?>
                <p class="empty-data">Belum ada produk.</p>
            <?php endif; ?>

        </div>
    </section>
    <?php endif; ?>

    <!-- TAMBAH PELANGGAN -->
    <?php if (izin('pelanggan')): ?>
    <section class="admin-card">
        <h3>👤 Tambah Pelanggan / Member</h3>

        <form method="post" class="admin-form">
            <?= $csrf ?>
            <input type="hidden" name="act" value="pelanggan">

            <input name="nama" placeholder="Nama pelanggan" required>
            <input name="hp" placeholder="Nomor HP">

            <button class="full" type="submit">Simpan Pelanggan</button>
        </form>
    </section>
    <?php endif; ?>

    <footer class="admin-footer">
        <?= h(setting('nama_toko')) ?> · Admin Dashboard
    </footer>

</div>

<script>
async function voidTrx(id) {
    const alasan = prompt('Masukkan alasan void (wajib):');

    if (!alasan || !alasan.trim()) {
        return;
    }

    const pin = <?= izin('void') ? "''" : "prompt('Masukkan PIN Owner:')" ?>;

    if (pin === null) {
        return;
    }

    const r = await fetch('api.php?a=void', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF': '<?= h(csrf()) ?>'
        },
        body: JSON.stringify({
            id: id,
            alasan: alasan,
            supervisor_pin: pin
        })
    });

    const d = await r.json();

    if (d.error) {
        alert(d.error);
    } else {
        alert('Transaksi berhasil dibatalkan.');
        location.reload();
    }
}
</script>

</body>
</html>
