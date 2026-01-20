<?php
session_start();

// Cek login dan keranjang
if (
    !isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true ||
    !isset($_SESSION['cart']) || empty($_SESSION['cart'])
) {
    header("Location: ../pages/transaksi.php");
    exit;
}

require_once '../includes/koneksi.php';

// Matikan auto-commit untuk memastikan transaksi ACID
$koneksi->autocommit(FALSE);
$status = '';
$transaksi_berhasil = true;

try {
    if (isset($_POST['action']) && $_POST['action'] === 'finalize_transaction') {

        // Ambil data input
        $total_harga   = (float)$_POST['total_harga'];
        $jumlah_bayar  = (float)$_POST['jumlah_bayar'];
        $pelanggan_id  = (int)$_POST['pelanggan_id'];
        $user_id       = (int)$_SESSION['userid'];
        $tanggal_penjualan = date("Y-m-d");

        // Validasi jumlah bayar
        if ($jumlah_bayar < $total_harga) {
            throw new Exception("Jumlah bayar tidak mencukupi total harga.");
        }

        // Insert ke tabel penjualan
        $pelanggan_id_final = ($pelanggan_id === 0) ? NULL : $pelanggan_id;
        $sql_penjualan = "INSERT INTO penjualan (TanggalPenjualan, TotalHarga, PelangganID, UserID)
                          VALUES (?, ?, ?, ?)";
        $stmt_penjualan = $koneksi->prepare($sql_penjualan);

        // Karena PelangganID bisa NULL, perlu binding yang aman
        if ($pelanggan_id_final === NULL) {
            $stmt_penjualan->bind_param("sdii", $tanggal_penjualan, $total_harga, $pelanggan_id_final, $user_id);
        } else {
            $stmt_penjualan->bind_param("sdii", $tanggal_penjualan, $total_harga, $pelanggan_id_final, $user_id);
        }

        if (!$stmt_penjualan->execute()) {
            throw new Exception("Gagal menyimpan data penjualan utama. Error: " . $stmt_penjualan->error);
        }

        $penjualan_id = $koneksi->insert_id;
        $stmt_penjualan->close();

        // Loop isi keranjang
        foreach ($_SESSION['cart'] as $item) {
            $produk_id = (int)$item['id'];
            $jumlah    = (int)$item['jumlah'];
            $harga     = (float)$item['harga'];
            $nama_produk = htmlspecialchars($item['nama']);
            $subtotal  = $harga * $jumlah;

            // Insert ke detail penjualan
            $sql_detail = "INSERT INTO detailpenjualan (PenjualanID, ProdukID, JumlahProduk, Subtotal)
                           VALUES (?, ?, ?, ?)";
            $stmt_detail = $koneksi->prepare($sql_detail);
            $stmt_detail->bind_param("iiid", $penjualan_id, $produk_id, $jumlah, $subtotal);

            if (!$stmt_detail->execute()) {
                throw new Exception("Gagal menyimpan detail produk '{$nama_produk}'. Error: " . $stmt_detail->error);
            }
            $stmt_detail->close();

            // Update stok produk
            $sql_update_stok = "UPDATE produk 
                                SET Stok = Stok - ? 
                                WHERE ProdukID = ? AND Stok >= ?";
            $stmt_stok = $koneksi->prepare($sql_update_stok);
            $stmt_stok->bind_param("iii", $jumlah, $produk_id, $jumlah);

            if (!$stmt_stok->execute() || $koneksi->affected_rows === 0) {
                throw new Exception("Stok produk '{$nama_produk}' tidak cukup atau gagal diperbarui.");
            }
            $stmt_stok->close();
        }

        // Commit transaksi jika semua sukses
        $koneksi->commit();

        $kembalian = $jumlah_bayar - $total_harga;
        $status = "✅ Transaksi berhasil diproses! Kembalian: Rp " . number_format($kembalian, 0, ',', '.');

        // Bersihkan keranjang
        $_SESSION['cart'] = [];
    } else {
        $status = "❌ Error: Aksi tidak valid.";
        $transaksi_berhasil = false;
    }
} catch (Exception $e) {
    // Rollback jika ada error
    $koneksi->rollback();
    $status = "❌ Error: Transaksi gagal! " . $e->getMessage();
    $transaksi_berhasil = false;
} finally {
    // Kembalikan auto-commit dan tutup koneksi
    $koneksi->autocommit(TRUE);
    $koneksi->close();

    // Simpan status dan redirect
    $_SESSION['transaksi_status'] = $status;
    header("Location: ../pages/transaksi.php");
    exit;
}
?>
