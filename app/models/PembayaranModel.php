<?php

declare(strict_types=1);

/**
 * Model Pembayaran: query bukti pembayaran, QRIS aktif, dan penanda WhatsApp.
 */

/** Path berkas bukti pembayaran, atau string kosong bila tidak ada. */
function pembayaran_bukti_file(PDO $pdo, int $pembayaranId): string
{
    $stmt = $pdo->prepare('SELECT bukti_file FROM pembayaran WHERE id = :id');
    $stmt->execute(['id' => $pembayaranId]);
    $v = $stmt->fetchColumn();
    return $v === false || $v === null ? '' : (string)$v;
}

/** Path gambar QRIS statis yang aktif, atau string kosong. */
function qris_aktif_gambar(PDO $pdo): string
{
    $v = $pdo->query('SELECT gambar FROM qris_statis WHERE aktif = TRUE LIMIT 1')->fetchColumn();
    return $v === false || $v === null ? '' : (string)$v;
}

/** Data pembayaran + reservasi + kamar untuk pesan WhatsApp, atau null. */
function pembayaran_untuk_wa(PDO $pdo, int $pembayaranId): ?array
{
    $stmt = $pdo->prepare('
        SELECT p.id, p.status_verifikasi, p.wa_dikirim_at,
               r.kode_booking, r.nama_pemesan, r.whatsapp_pemesan, r.status_booking,
               r.waktu_checkin, r.waktu_checkout, r.batas_waktu_keep,
               k.nomor_kamar, k.tipe_kamar
        FROM pembayaran p
        JOIN reservasi r ON r.id = p.reservasi_id
        JOIN kamar k ON k.id = r.kamar_id
        WHERE p.id = :id
    ');
    $stmt->execute(['id' => $pembayaranId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Tandai WA terkirim secara atomik. True hanya bila baris ini yang berhasil menandai. */
function pembayaran_tandai_wa_terkirim(PDO $pdo, int $pembayaranId): bool
{
    $stmt = $pdo->prepare('UPDATE pembayaran SET wa_dikirim_at = CURRENT_TIMESTAMP WHERE id = :id AND wa_dikirim_at IS NULL');
    $stmt->execute(['id' => $pembayaranId]);
    return $stmt->rowCount() === 1;
}

// ======== Sisi tamu (asal: public_helpers.php) ========

function store_payment_proof(PDO $pdo, array $booking): void
{
    verify_csrf();

    if (strtotime((string)$booking['batas_waktu_keep']) <= time()) {
        expire_keeps($pdo);
        throw new DomainException('Waktu keep sudah berakhir. Kamar telah dilepas kembali ke katalog.');
    }

    $file = $_FILES['bukti_transfer'] ?? null;

    if (!$file || !isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        if ($file && in_array($file['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new InvalidArgumentException('Ukuran bukti pembayaran maksimal 2 MB.');
        }
        throw new InvalidArgumentException('Pilih bukti pembayaran yang valid untuk diunggah.');
    }

    if ((int)$file['size'] < 1 || (int)$file['size'] > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('Ukuran bukti pembayaran maksimal 2 MB.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    if (!isset($types[$mime]) || @getimagesize($file['tmp_name']) === false) {
        throw new InvalidArgumentException('Bukti pembayaran harus berupa gambar JPG, PNG, atau WEBP.');
    }

    $lastPayment = $pdo->prepare("
        SELECT status_verifikasi FROM pembayaran
        WHERE reservasi_id = :id ORDER BY created_at DESC, id DESC LIMIT 1
    ");
    $lastPayment->execute(['id' => $booking['id']]);
    $lastStatus = $lastPayment->fetchColumn();

    if ($lastStatus !== false && $lastStatus !== 'Ditolak') {
        throw new DomainException('Bukti pembayaran Anda sedang diproses atau sudah terverifikasi.');
    }

    if (
        $booking['status_booking'] !== 'Di-Keep'
        && !($booking['status_booking'] === 'Menunggu Konfirmasi' && $lastStatus === 'Ditolak')
    ) {
        throw new DomainException('Masa pemesanan sudah berakhir atau pembayaran sedang menunggu verifikasi.');
    }

    $directory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'bukti-pembayaran';

    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Folder penyimpanan bukti pembayaran tidak dapat dibuat.');
    }

    $filename = bin2hex(random_bytes(24)) . '.' . $types[$mime];
    $destination = $directory . DIRECTORY_SEPARATOR . $filename;

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        throw new RuntimeException('Bukti pembayaran gagal disimpan.');
    }

    try {
        $pdo->beginTransaction();

        $reservationLock = $pdo->prepare('SELECT status_booking FROM reservasi WHERE id = :id FOR UPDATE');
        $reservationLock->execute(['id' => $booking['id']]);
        $lockedBookingStatus = $reservationLock->fetchColumn();

        $lastPayment->execute(['id' => $booking['id']]);
        $lockedPaymentStatus = $lastPayment->fetchColumn();

        if (
            strtotime((string)$booking['batas_waktu_keep']) <= time()
            || !($lockedBookingStatus === 'Di-Keep'
                || ($lockedBookingStatus === 'Menunggu Konfirmasi' && $lockedPaymentStatus === 'Ditolak'))
            || ($lockedPaymentStatus !== false && $lockedPaymentStatus !== 'Ditolak')
        ) {
            throw new DomainException('Reservasi tidak lagi dapat menerima bukti pembayaran.');
        }

        $qrisStmt = $pdo->query('SELECT id FROM qris_statis WHERE aktif = TRUE LIMIT 1');
        $qrisId = $qrisStmt->fetchColumn();

        $payment = $pdo->prepare("
            INSERT INTO pembayaran (reservasi_id, qris_id, nominal, tanggal_pembayaran, bukti_file)
            VALUES (:reservasi_id, :qris_id, :nominal, CURRENT_DATE, :bukti_file)
        ");

        $payment->execute([
            'reservasi_id' => $booking['id'],
            'qris_id' => $qrisId === false ? null : $qrisId,
            'nominal' => $booking['total_tagihan'],
            'bukti_file' => 'storage/bukti-pembayaran/' . $filename,
        ]);

        if ($lockedPaymentStatus === 'Ditolak') {
            $oldStatus = 'Menunggu Konfirmasi';
            $log = $pdo->prepare("
                INSERT INTO log_status_reservasi (reservasi_id, status_lama, status_baru)
                VALUES (:id, :old_status, :new_status)
            ");
            $log->execute([
                'id' => $booking['id'],
                'old_status' => $oldStatus,
                'new_status' => $oldStatus,
            ]);
        } else {
            $pdo->prepare("
                UPDATE reservasi SET status_booking = 'Menunggu Konfirmasi' WHERE id = :id
            ")->execute(['id' => $booking['id']]);

            $pdo->prepare("
                INSERT INTO log_status_reservasi (reservasi_id, status_lama, status_baru)
                VALUES (:id, 'Di-Keep', 'Menunggu Konfirmasi')
            ")->execute(['id' => $booking['id']]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if (is_file($destination)) {
            unlink($destination);
        }

        throw $e;
    }
}
