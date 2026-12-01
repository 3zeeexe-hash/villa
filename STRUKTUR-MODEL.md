# Struktur Model (app/models/)

Semua query SQL ada di folder `app/models/`. File lain memanggil fungsi di sini.


## app/models/AuthModel.php  (3 fungsi)

- `login_sisa_kunci()`
- `login_catat_gagal()`
- `admin_login()`

## app/models/DashboardModel.php  (6 fungsi)

- `dash_unit_status()`
- `dash_data()`
- `dash_notification_data()`
- `dash_proses_bukti()`
- `dash_konfirmasi_wa_url()`
- `dash_batalkan_keep()`

## app/models/FasilitasModel.php  (16 fungsi)

- `fasilitas_master_legacy()`
- `getFasilitasKamar()`
- `fasilitas_publik()`
- `fasilitas_list()`
- `fasilitas_stats()`
- `fasilitas_arsip_count()`
- `fasilitas_pastikan_tabel_kamar()`
- `fasilitas_kamar_pilihan()`
- `fasilitas_kamar_map()`
- `fasilitas_sinkron_kamar()`
- `fasilitas_validate()`
- `fasilitas_tambah()`
- `fasilitas_ubah()`
- `fasilitas_hapus()`
- `fasilitas_pulihkan()`
- `fasilitas_laporan_data()`

## app/models/KamarModel.php  (21 fungsi)

- `kamar_by_id()`
- `kamar_tersedia_by_id()`
- `kamar_galeri()`
- `kamar_tersedia_pada()`
- `kamar_jadwal_terpesan()`
- `kamar_katalog()`
- `kamar_base_sql()`
- `kamar_list()`
- `kamar_stats()`
- `kamar_tipe_list()`
- `kamar_arsip_count()`
- `kamar_validate()`
- `kamar_buat_reservasi_offline()`
- `kamar_foto_list()`
- `kamar_foto_map()`
- `kamar_foto_sinkron()`
- `kamar_tambah()`
- `kamar_ubah()`
- `kamar_hapus()`
- `kamar_pulihkan()`
- `kamar_laporan_data()`

## app/models/PembayaranModel.php  (5 fungsi)

- `pembayaran_bukti_file()`
- `qris_aktif_gambar()`
- `pembayaran_untuk_wa()`
- `pembayaran_tandai_wa_terkirim()`
- `store_payment_proof()`

## app/models/PengaturanModel.php  (5 fungsi)

- `save_settings()`
- `get_active_qris()`
- `upload_qris()`
- `short_package_prices()`
- `get_public_settings()`

## app/models/RefundModel.php  (10 fungsi)

- `refund_admin_list()`
- `refund_stats()`
- `refund_admin_detail()`
- `refund_putuskan()`
- `refund_tandai_selesai()`
- `refund_hapus()`
- `refund_pulihkan()`
- `refund_pastikan_kolom()`
- `refund_pastikan_kolom_rekening()`
- `submit_refund()`

## app/models/ReservasiModel.php  (9 fungsi)

- `reservasi_riwayat_status()`
- `reservasi_list()`
- `reservasi_arsip_count()`
- `reservasi_hapus()`
- `reservasi_pulihkan()`
- `expire_keeps()`
- `booking_by_id()`
- `booking_by_whatsapp()`
- `create_booking()`
