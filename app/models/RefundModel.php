<?php

declare(strict_types=1);

/**
 * Model Refund: pengajuan tamu dan peninjauan admin.
 * Semua query database untuk domain ini ada di file ini.
 */

// ======== Sisi admin (asal: admin_refund.php) ========

/** Daftar pengajuan refund sesuai filter. Filter 'arsip' = tampilkan yang sudah dihapus. */
function refund_admin_list(PDO $pdo, array $filter): array
{
    $arsip  = !empty($filter['arsip']);
    $where  = [$arsip ? 'rf.dihapus_pada IS NOT NULL' : 'rf.dihapus_pada IS NULL'];
    $params = [];

    $status = (string)($filter['status'] ?? '');
    if ($status === 'Disetujui') {
        $where[] = "rf.status IN ('Disetujui', 'Selesai')";
    } elseif ($status !== '') {
        $where[] = 'rf.status = :status';
        $params['status'] = $status;
    }

    $q = (string)($filter['q'] ?? '');
    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $where[] = '(r.kode_booking ILIKE :q1 OR r.nama_pemesan ILIKE :q2 OR r.whatsapp_pemesan ILIKE :q3)';
        $params['q1'] = $params['q2'] = $params['q3'] = $like;
    }

    $order = match ($filter['sort'] ?? 'terbaru') {
        'terlama'      => 'rf.diajukan_at ASC, rf.id ASC',
        'nominal_desc' => 'r.total_tagihan DESC, rf.id DESC',
        'nominal_asc'  => 'r.total_tagihan ASC, rf.id DESC',
        default        => $arsip
            ? 'rf.dihapus_pada DESC, rf.id DESC'
            : "(rf.status = 'Diajukan') DESC, rf.diajukan_at DESC, rf.id DESC",
    };

    $stmt = $pdo->prepare("
        SELECT rf.id, rf.alasan, rf.status, rf.diajukan_at, rf.diputuskan_at, rf.dihapus_pada,
               rf.bank_tujuan, rf.no_rekening, rf.nama_pemilik_rekening, rf.ditransfer_at,
               r.kode_booking, r.nama_pemesan, r.whatsapp_pemesan, r.total_tagihan,
               (rf.status IN ('Diajukan', 'Disetujui', 'Ditolak', 'Selesai')) AS boleh_dihapus
        FROM refund rf
        JOIN reservasi r ON r.id = rf.reservasi_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY $order
    ");
    $stmt->execute($params);

    return $stmt->fetchAll();
}

/** Angka untuk kartu ringkasan (hanya pengajuan yang belum dihapus, kecuali 'terhapus'). */
function refund_stats(PDO $pdo): array
{
    $row = $pdo->query("
        SELECT
            COUNT(*) FILTER (WHERE dihapus_pada IS NULL AND status = 'Diajukan')                AS menunggu,
            COUNT(*) FILTER (WHERE dihapus_pada IS NULL AND status IN ('Disetujui', 'Selesai')) AS disetujui,
            COUNT(*) FILTER (WHERE dihapus_pada IS NULL AND status = 'Ditolak')                 AS ditolak,
            COUNT(*) FILTER (WHERE dihapus_pada IS NOT NULL)                                    AS terhapus
        FROM refund
    ")->fetch();

    return [
        'menunggu'  => (int)$row['menunggu'],
        'disetujui' => (int)$row['disetujui'],
        'ditolak'   => (int)$row['ditolak'],
        'terhapus'  => (int)$row['terhapus'],
    ];
}

/** Detail satu pengajuan refund beserta data reservasi, kamar, dan pembayaran. */
function refund_admin_detail(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare("
        SELECT rf.id, rf.reservasi_id, rf.alasan, rf.status, rf.catatan_admin,
               rf.diajukan_at, rf.diputuskan_at, rf.dihapus_pada,
               rf.bank_tujuan, rf.no_rekening, rf.nama_pemilik_rekening, rf.ditransfer_at,
               r.kode_booking, r.nama_pemesan, r.whatsapp_pemesan, r.jumlah_tamu,
               r.waktu_checkin, r.waktu_checkout, r.durasi_jam, r.total_tagihan,
               r.status_booking,
               k.nomor_kamar, k.tipe_kamar,
               p.nominal AS nominal_pembayaran, p.tanggal_pembayaran, p.bukti_file
        FROM refund rf
        JOIN reservasi r ON r.id = rf.reservasi_id
        JOIN kamar k ON k.id = r.kamar_id
        LEFT JOIN LATERAL (
            SELECT * FROM pembayaran WHERE reservasi_id = r.id ORDER BY created_at DESC, id DESC LIMIT 1
        ) p ON TRUE
        WHERE rf.id = :id
    ");
    $stmt->execute(['id' => $id]);
    return $stmt->fetch() ?: null;
}

/**
 * Putuskan pengajuan refund.
 * - setuju: refund 'Disetujui', reservasi 'Dibatalkan'
 * - tolak : refund 'Ditolak',   reservasi kembali 'Dibayar' (tamu boleh mengajukan ulang)
 */
function refund_putuskan(PDO $pdo, int $refundId, string $aksi, string $catatan, int $adminId): void
{
    if (!in_array($aksi, ['setuju', 'tolak'], true)) {
        throw new InvalidArgumentException('Aksi tidak dikenal.');
    }
    $catatan = trim($catatan);
    if ($aksi === 'tolak' && text_length($catatan) < 5) {
        throw new InvalidArgumentException('Alasan penolakan wajib diisi (minimal 5 karakter).');
    }
    if (text_length($catatan) > 1000) {
        throw new InvalidArgumentException('Catatan maksimal 1.000 karakter.');
    }

    $statusRefund  = $aksi === 'setuju' ? 'Disetujui' : 'Ditolak';
    $statusBooking = $aksi === 'setuju' ? 'Dibatalkan' : 'Dibayar';

    $pdo->beginTransaction();
    try {
        $cek = $pdo->prepare('SELECT reservasi_id, status FROM refund WHERE id = :id AND dihapus_pada IS NULL FOR UPDATE');
        $cek->execute(['id' => $refundId]);
        $rf = $cek->fetch();
        if (!$rf) {
            throw new DomainException('Pengajuan refund tidak ditemukan.');
        }
        if ($rf['status'] !== 'Diajukan') {
            throw new DomainException('Pengajuan ini sudah diputuskan sebelumnya.');
        }

        $pdo->prepare('
            UPDATE refund
               SET status = :s, catatan_admin = :c, diputuskan_at = NOW()
             WHERE id = :id
        ')->execute(['s' => $statusRefund, 'c' => $catatan !== '' ? $catatan : null, 'id' => $refundId]);

        $pdo->prepare('UPDATE reservasi SET status_booking = :s WHERE id = :id')
            ->execute(['s' => $statusBooking, 'id' => $rf['reservasi_id']]);

        $pdo->prepare("
            INSERT INTO log_status_reservasi (reservasi_id, status_lama, status_baru, diubah_oleh)
            VALUES (:id, 'Refund Diajukan', :baru, :admin)
        ")->execute(['id' => $rf['reservasi_id'], 'baru' => $statusBooking, 'admin' => $adminId]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Tandai refund yang sudah disetujui sebagai sudah ditransfer ke tamu (status Selesai). */
function refund_tandai_selesai(PDO $pdo, int $refundId, int $adminId): string
{
    $pdo->beginTransaction();
    try {
        $cek = $pdo->prepare('SELECT reservasi_id, status FROM refund WHERE id = :id AND dihapus_pada IS NULL FOR UPDATE');
        $cek->execute(['id' => $refundId]);
        $rf = $cek->fetch();
        if (!$rf) {
            throw new DomainException('Pengajuan refund tidak ditemukan.');
        }
        if ($rf['status'] !== 'Disetujui') {
            throw new DomainException('Hanya refund berstatus Disetujui yang bisa ditandai sudah ditransfer.');
        }

        $pdo->prepare("UPDATE refund SET status = 'Selesai', ditransfer_at = NOW() WHERE id = :id")
            ->execute(['id' => $refundId]);
        $pdo->commit();

        return refund_kode($refundId);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Hapus lunak satu pengajuan (hanya yang sudah diputuskan). Mengembalikan kode tiket, mis. RFD-0001. */
function refund_hapus(PDO $pdo, int $id): string
{
    $pdo->beginTransaction();
    try {
        $cari = $pdo->prepare('SELECT status FROM refund WHERE id = :id AND dihapus_pada IS NULL FOR UPDATE');
        $cari->execute(['id' => $id]);
        $status = $cari->fetchColumn();
        if ($status === false) {
            throw new InvalidArgumentException('Pengajuan refund tidak ditemukan atau sudah dihapus.');
        }

        $kode = refund_kode($id);
        if (!in_array((string)$status, REFUND_STATUS_BOLEH_HAPUS, true)) {
            throw new InvalidArgumentException('Pengajuan ' . $kode . ' berstatus tidak dikenal sehingga belum bisa dihapus.');
        }

        $pdo->prepare('UPDATE refund SET dihapus_pada = CURRENT_TIMESTAMP WHERE id = :id')
            ->execute(['id' => $id]);
        $pdo->commit();

        return $kode;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Pulihkan pengajuan dari daftar terhapus. Mengembalikan kode tiket. */
function refund_pulihkan(PDO $pdo, int $id): string
{
    $cari = $pdo->prepare('SELECT 1 FROM refund WHERE id = :id AND dihapus_pada IS NOT NULL');
    $cari->execute(['id' => $id]);
    if ($cari->fetchColumn() === false) {
        throw new InvalidArgumentException('Pengajuan refund tidak ditemukan di daftar pengajuan terhapus.');
    }

    $pdo->prepare('UPDATE refund SET dihapus_pada = NULL WHERE id = :id')
        ->execute(['id' => $id]);

    return refund_kode($id);
}

/**
 * Pastikan kolom hapus lunak ada di tabel refund. Aman dijalankan berulang:
 * hanya mengubah tabel bila kolomnya belum ada.
 */
function refund_pastikan_kolom(PDO $pdo): void
{
    refund_pastikan_kolom_rekening($pdo);

    static $sudah = false;
    if ($sudah) {
        return;
    }
    $sudah = true;

    try {
        $ada = $pdo->query("
            SELECT 1 FROM information_schema.columns
            WHERE table_schema = current_schema() AND table_name = 'refund' AND column_name = 'dihapus_pada'
        ")->fetchColumn();
        if ($ada === false) {
            $pdo->exec('ALTER TABLE refund ADD COLUMN dihapus_pada TIMESTAMP');
            $pdo->exec('CREATE INDEX IF NOT EXISTS refund_dihapus_pada_idx ON refund (dihapus_pada)');
        }
    } catch (Throwable $e) {
        error_log('[refund] Gagal menyiapkan kolom dihapus_pada: ' . $e->getMessage());
    }
}


// ======== Sisi tamu (asal: public_helpers.php) ========

/** Tambahkan kolom rekening tujuan refund bila belum ada. Aman dijalankan berulang. */
function refund_pastikan_kolom_rekening(PDO $pdo): void
{
    static $sudah = false;
    if ($sudah) {
        return;
    }
    $sudah = true;

    try {
        $ada = $pdo->query("
            SELECT 1 FROM information_schema.columns
            WHERE table_schema = current_schema() AND table_name = 'refund' AND column_name = 'no_rekening'
        ")->fetchColumn();
        if ($ada === false) {
            $pdo->exec('ALTER TABLE refund
                ADD COLUMN bank_tujuan           VARCHAR(60),
                ADD COLUMN no_rekening           VARCHAR(30),
                ADD COLUMN nama_pemilik_rekening VARCHAR(100),
                ADD COLUMN ditransfer_at         TIMESTAMP');
        }
    } catch (Throwable $e) {
        error_log('[refund] Gagal menyiapkan kolom rekening: ' . $e->getMessage());
    }
}

function submit_refund(PDO $pdo, array $booking): void
{
    verify_csrf();
    refund_pastikan_kolom_rekening($pdo);

    $reason = trim((string)($_POST['alasan'] ?? ''));
    if (text_length($reason) < 5 || text_length($reason) > 2000) {
        throw new InvalidArgumentException('Alasan refund harus berisi 5 sampai 2.000 karakter.');
    }

    $bank = trim((string)($_POST['bank_tujuan'] ?? ''));
    if (!in_array($bank, refund_bank_options(), true)) {
        throw new InvalidArgumentException('Pilih bank atau dompet digital tujuan refund.');
    }
    if ($bank === 'Lainnya') {
        $bankLain = trim((string)($_POST['bank_lain'] ?? ''));
        if (text_length($bankLain) < 2 || text_length($bankLain) > 50) {
            throw new InvalidArgumentException('Tuliskan nama bank tujuan (2 sampai 50 karakter).');
        }
        $bank = $bankLain;
    }

    $noRek = preg_replace('/[\s.-]/', '', (string)($_POST['no_rekening'] ?? ''));
    if (!preg_match('/^[0-9]{5,20}$/', (string)$noRek)) {
        throw new InvalidArgumentException('Nomor rekening hanya boleh berisi angka (5 sampai 20 digit).');
    }

    $namaRek = trim((string)preg_replace('/\s+/', ' ', (string)($_POST['nama_pemilik_rekening'] ?? '')));
    if (text_length($namaRek) < 3 || text_length($namaRek) > 100) {
        throw new InvalidArgumentException('Nama pemilik rekening harus berisi 3 sampai 100 karakter.');
    }

    if ($booking['status_booking'] !== 'Dibayar' || $booking['status_verifikasi'] !== 'Terverifikasi') {
        throw new DomainException('Refund hanya dapat diajukan untuk reservasi yang sudah dibayar dan terverifikasi.');
    }

    if (!empty($booking['refund_id']) && !in_array($booking['refund_status'], ['Ditolak'], true)) {
        throw new DomainException('Pengajuan refund untuk reservasi ini sudah tercatat.');
    }

    $settings = get_public_settings($pdo);
    $deadline = refund_deadline($booking, $settings);

    if (new DateTimeImmutable('now') > $deadline) {
        throw new DomainException('Batas pengajuan refund telah lewat.');
    }

    $pdo->beginTransaction();
    try {
        $statusStmt = $pdo->prepare('SELECT status_booking FROM reservasi WHERE id = :id FOR UPDATE');
        $statusStmt->execute(['id' => $booking['id']]);
        $currentStatus = $statusStmt->fetchColumn();

        $latestRefund = $pdo->prepare("
            SELECT status FROM refund WHERE reservasi_id = :id ORDER BY diajukan_at DESC, id DESC LIMIT 1
        ");
        $latestRefund->execute(['id' => $booking['id']]);
        $currentRefundStatus = $latestRefund->fetchColumn();

        if ($currentStatus !== 'Dibayar' || !in_array($currentRefundStatus, [false, 'Ditolak'], true)) {
            throw new DomainException('Reservasi tidak lagi memenuhi syarat untuk pengajuan refund.');
        }

        if (new DateTimeImmutable('now') > $deadline) {
            throw new DomainException('Batas pengajuan refund telah lewat.');
        }

        $insert = $pdo->prepare("
            INSERT INTO refund (reservasi_id, alasan, bank_tujuan, no_rekening, nama_pemilik_rekening)
            VALUES (:id, :alasan, :bank, :norek, :nama)
        ");
        $insert->execute([
            'id' => $booking['id'], 'alasan' => $reason,
            'bank' => $bank, 'norek' => $noRek, 'nama' => $namaRek,
        ]);

        $update = $pdo->prepare("UPDATE reservasi SET status_booking = 'Refund Diajukan' WHERE id = :id");
        $update->execute(['id' => $booking['id']]);

        $log = $pdo->prepare("
            INSERT INTO log_status_reservasi (reservasi_id, status_lama, status_baru)
            VALUES (:id, 'Dibayar', 'Refund Diajukan')
        ");
        $log->execute(['id' => $booking['id']]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
