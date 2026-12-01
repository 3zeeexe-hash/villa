<?php

declare(strict_types=1);

/**
 * Model Pengaturan: pengaturan situs, harga paket, dan QRIS.
 * Semua query database untuk domain ini ada di file ini.
 */

// ======== Sisi admin (asal: admin_settings.php) ========

function save_settings(PDO $pdo, array $d): void
{
    $stmt = $pdo->prepare('
        UPDATE pengaturan_villa SET
            nama_properti             = :nama,
            whatsapp_utama            = :wa,
            email_operasional         = :email,
            alamat_lengkap            = :alamat,
            batas_waktu_keep_menit    = :keep,
            batas_refund_hari_sebelum = :refund,
            updated_at                = CURRENT_TIMESTAMP
        WHERE id = 1
    ');
    $stmt->execute([
        'nama'   => $d['nama_properti'],
        'wa'     => $d['whatsapp_utama'],
        'email'  => $d['email_operasional'] === '' ? null : $d['email_operasional'],
        'alamat' => $d['alamat_lengkap'] === '' ? null : $d['alamat_lengkap'],
        'keep'   => $d['batas_waktu_keep_menit'],
        'refund' => $d['batas_refund_hari_sebelum'],
    ]);
}

function get_active_qris(PDO $pdo): ?array
{
    $row = $pdo->query('SELECT id, gambar, created_at FROM qris_statis WHERE aktif = TRUE LIMIT 1')->fetch();
    return $row ?: null;
}

function upload_qris(PDO $pdo, array $file, int $adminId): void
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) {
        throw new InvalidArgumentException('Pilih gambar QRIS terlebih dahulu.');
    }
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException('Ukuran gambar terlalu besar (maksimal 2 MB).');
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Upload gagal. Silakan coba lagi.');
    }
    if ((int)$file['size'] > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('Ukuran gambar terlalu besar (maksimal 2 MB).');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if ($ext === null) {
        throw new InvalidArgumentException('Format gambar harus JPG, PNG, atau WEBP.');
    }

    $dir = dirname(__DIR__) . '/public/uploads/qris';
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        throw new RuntimeException('Folder upload QRIS tidak bisa dibuat.');
    }

    $name = 'qris-' . bin2hex(random_bytes(8)) . '.' . $ext;
    $path = $dir . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $path)) {
        throw new RuntimeException('Gagal menyimpan file QRIS.');
    }

    try {
        $pdo->beginTransaction();
        $pdo->exec('UPDATE qris_statis SET aktif = FALSE WHERE aktif = TRUE');
        $stmt = $pdo->prepare('
            INSERT INTO qris_statis (gambar, aktif, diunggah_oleh)
            VALUES (:gambar, TRUE, :admin)
        ');
        $stmt->execute(['gambar' => '/uploads/qris/' . $name, 'admin' => $adminId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        @unlink($path); 
        throw $e;
    }
}


// ======== Sisi tamu (asal: public_helpers.php) ========

function short_package_prices(PDO $pdo): array
{
    $rows = $pdo->query('SELECT durasi_jam, harga FROM harga_paket_jam')->fetchAll(PDO::FETCH_KEY_PAIR);
    return array_map('floatval', $rows);
}

function get_public_settings(PDO $pdo): array
{
    $stmt = $pdo->query('SELECT * FROM pengaturan_villa WHERE id = 1');
    $settings = $stmt->fetch();

    return $settings ?: [
        'nama_properti' => 'Villa D-R Jionsi',
        'kode_properti' => 'DRJ',
        'batas_waktu_keep_menit' => 15,
        'batas_refund_hari_sebelum' => 1,
        'whatsapp_utama' => '',
    ];
}
