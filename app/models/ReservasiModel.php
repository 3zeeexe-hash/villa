<?php

declare(strict_types=1);

/**
 * Model Reservasi: query riwayat status reservasi.
 */

/** Riwayat perubahan status sebuah reservasi, dari yang terlama. */
function reservasi_riwayat_status(PDO $pdo, int $reservasiId): array
{
    $stmt = $pdo->prepare("
        SELECT status_lama, status_baru, created_at
        FROM log_status_reservasi
        WHERE reservasi_id = :id
        ORDER BY created_at ASC, id ASC
    ");
    $stmt->execute(['id' => $reservasiId]);
    return $stmt->fetchAll();
}

// ======== Sisi admin (asal: admin_reservasi.php) ========

/** Daftar reservasi untuk tabel admin. $arsip = true menampilkan yang sudah dihapus. */
function reservasi_list(PDO $pdo, bool $arsip): array
{
    $kondisiHapus = $arsip ? 'r.dihapus_pada IS NOT NULL' : 'r.dihapus_pada IS NULL';
    $urut         = $arsip ? 'r.dihapus_pada DESC, r.id DESC' : 'r.created_at DESC, r.id DESC';

    return $pdo->query("
        SELECT r.*, k.nomor_kamar, k.tipe_kamar, k.lantai,
               p.status_verifikasi AS status_verifikasi_terakhir,
               p.id AS pembayaran_id_terakhir,
               p.nominal AS nominal_terakhir,
               p.wa_dikirim_at AS wa_dikirim_terakhir,
               GREATEST(0, CEIL(EXTRACT(EPOCH FROM (r.batas_waktu_keep - LOCALTIMESTAMP))))::int AS sisa_keep,
               (
                   r.status_booking IN ('Kedaluwarsa', 'Dibatalkan')
                   OR (r.status_booking = 'Dibayar' AND r.waktu_checkout <= LOCALTIMESTAMP)
               ) AS boleh_dihapus
        FROM reservasi r
        LEFT JOIN kamar k ON k.id = r.kamar_id
        LEFT JOIN LATERAL (
            SELECT id, status_verifikasi, nominal, wa_dikirim_at
            FROM pembayaran
            WHERE reservasi_id = r.id
            ORDER BY created_at DESC, id DESC
            LIMIT 1
        ) p ON TRUE
        WHERE $kondisiHapus
        ORDER BY $urut
    ")->fetchAll();
}

function reservasi_arsip_count(PDO $pdo): int
{
    return (int)$pdo->query('SELECT COUNT(*) FROM reservasi WHERE dihapus_pada IS NOT NULL')->fetchColumn();
}

/** Hapus lunak satu reservasi. Mengembalikan kode booking. */
function reservasi_hapus(PDO $pdo, int $id): string
{
    $pdo->beginTransaction();
    try {
        $cari = $pdo->prepare('
            SELECT kode_booking, status_booking, waktu_checkout, (waktu_checkout <= LOCALTIMESTAMP) AS sudah_selesai
            FROM reservasi
            WHERE id = :id AND dihapus_pada IS NULL
            FOR UPDATE
        ');
        $cari->execute(['id' => $id]);
        $r = $cari->fetch();
        if (!$r) {
            throw new InvalidArgumentException('Reservasi tidak ditemukan atau sudah dihapus.');
        }

        $status = (string)$r['status_booking'];
        $boleh  = in_array($status, RESERVASI_STATUS_BOLEH_HAPUS, true)
            || ($status === 'Dibayar' && $r['sudah_selesai']);
        if (!$boleh) {
            throw new InvalidArgumentException(
                'Reservasi ' . $r['kode_booking'] . ' masih berstatus ' . $status
                . ' dan belum bisa dihapus. Hanya reservasi Kedaluwarsa, Dibatalkan, atau Dibayar yang masa menginapnya sudah lewat yang dapat dihapus.'
            );
        }

        $upd = $pdo->prepare('UPDATE reservasi SET dihapus_pada = CURRENT_TIMESTAMP WHERE id = :id');
        $upd->execute(['id' => $id]);
        $pdo->commit();

        return (string)$r['kode_booking'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Pulihkan reservasi dari daftar terhapus. Mengembalikan kode booking. */
function reservasi_pulihkan(PDO $pdo, int $id): string
{
    $cari = $pdo->prepare('SELECT kode_booking FROM reservasi WHERE id = :id AND dihapus_pada IS NOT NULL');
    $cari->execute(['id' => $id]);
    $kode = $cari->fetchColumn();
    if ($kode === false) {
        throw new InvalidArgumentException('Reservasi tidak ditemukan di daftar reservasi terhapus.');
    }

    $upd = $pdo->prepare('UPDATE reservasi SET dihapus_pada = NULL WHERE id = :id');
    $upd->execute(['id' => $id]);

    return (string)$kode;
}


// ======== Sisi tamu (asal: public_helpers.php) ========

function expire_keeps(PDO $pdo): void
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->query("
            SELECT r.id, r.status_booking
            FROM reservasi r
            WHERE r.status_booking IN ('Di-Keep', 'Menunggu Konfirmasi')
              AND r.batas_waktu_keep <= LOCALTIMESTAMP
              AND (
                  r.status_booking = 'Di-Keep'
                  OR EXISTS (
                      SELECT 1 FROM pembayaran p
                      WHERE p.reservasi_id = r.id
                        AND p.id = (
                            SELECT p2.id FROM pembayaran p2
                            WHERE p2.reservasi_id = r.id
                            ORDER BY p2.created_at DESC, p2.id DESC LIMIT 1
                        )
                        AND p.status_verifikasi = 'Ditolak'
                  )
              )
            ORDER BY r.id
            FOR UPDATE
        ");

        $expired = $stmt->fetchAll();

        if ($expired) {
            $update = $pdo->prepare("UPDATE reservasi SET status_booking = 'Kedaluwarsa' WHERE id = :id");
            $log = $pdo->prepare("
                INSERT INTO log_status_reservasi (reservasi_id, status_lama, status_baru)
                VALUES (:id, :old_status, 'Kedaluwarsa')
            ");

            foreach ($expired as $row) {
                $update->execute(['id' => $row['id']]);
                $log->execute(['id' => $row['id'], 'old_status' => $row['status_booking']]);
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function booking_by_id(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare("
        SELECT r.*, k.nomor_kamar, k.tipe_kamar, k.lantai, k.kapasitas AS kapasitas_kamar,
               k.foto_url, k.deskripsi,
               p.id AS pembayaran_id, p.bukti_file, p.nominal AS nominal_pembayaran,
               p.tanggal_pembayaran, p.status_verifikasi, p.created_at AS pembayaran_created_at,
               p.qris_id, q.gambar AS qris_gambar,
               rf.id AS refund_id, rf.status AS refund_status, rf.alasan AS refund_alasan,
               rf.diajukan_at AS refund_diajukan_at
        FROM reservasi r
        JOIN kamar k ON k.id = r.kamar_id
        LEFT JOIN LATERAL (
            SELECT * FROM pembayaran WHERE reservasi_id = r.id ORDER BY created_at DESC, id DESC LIMIT 1
        ) p ON TRUE
        LEFT JOIN qris_statis q ON q.id = p.qris_id
        LEFT JOIN LATERAL (
            SELECT * FROM refund WHERE reservasi_id = r.id ORDER BY diajukan_at DESC, id DESC LIMIT 1
        ) rf ON TRUE
        WHERE r.id = :id
    ");

    $stmt->execute(['id' => $id]);
    $booking = $stmt->fetch();

    return $booking ?: null;
}

function booking_by_whatsapp(PDO $pdo, string $phone): ?array
{
    $stmt = $pdo->prepare("
        SELECT id FROM reservasi
        WHERE whatsapp_pemesan = :phone
        ORDER BY id DESC
        LIMIT 1
    ");

    $stmt->execute(['phone' => $phone]);
    $id = $stmt->fetchColumn();

    return $id === false ? null : booking_by_id($pdo, (int)$id);
}

function create_booking(PDO $pdo): int
{
    verify_csrf();

    $roomId = filter_var($_POST['kamar_id'] ?? null, FILTER_VALIDATE_INT);
    $duration = filter_var($_POST['durasi_jam'] ?? null, FILTER_VALIDATE_INT);
    $guests = filter_var($_POST['jumlah_tamu'] ?? null, FILTER_VALIDATE_INT);
    $name = trim((string)($_POST['nama'] ?? ''));
    $phone = preg_replace('/[\s()+.-]/', '', (string)($_POST['whatsapp'] ?? ''));
    $note = trim((string)($_POST['catatan'] ?? ''));
    $checkin = booking_datetime((string)($_POST['checkin'] ?? ''));

    if (
        !$roomId || !$duration || !valid_duration_hours((int)$duration)
        || !$guests || $guests < 1
        || text_length($name) < 3 || text_length($name) > 100
        || !preg_match('/^\+?\d{9,15}$/', $phone)
        || text_length($note) > 250
        || !isset($_POST['setuju_kebijakan'])
    ) {
        throw new InvalidArgumentException('Periksa kembali nama, WhatsApp, jadwal, jumlah tamu, dan persetujuan kebijakan.');
    }

    $phone = ltrim($phone, '+');

    // Seragamkan ke format internasional: 0812... atau 812... menjadi 62812...
    if (substr($phone, 0, 1) === '0') {
        $phone = '62' . substr($phone, 1);
    } elseif (substr($phone, 0, 2) !== '62') {
        $phone = '62' . $phone;
    }

    if (strlen($phone) < 9 || strlen($phone) > 15) {
        throw new InvalidArgumentException('Nomor WhatsApp tidak valid.');
    }

    if (!$checkin || $checkin <= new DateTimeImmutable('now')) {
        throw new InvalidArgumentException('Waktu check-in harus valid dan berada di masa mendatang.');
    }

    $checkout = $checkin->modify('+' . $duration . ' hours');

    $pdo->beginTransaction();
    try {
        $roomStmt = $pdo->prepare("
            SELECT * FROM kamar WHERE id = :id AND status = 'Tersedia' AND dihapus_pada IS NULL FOR UPDATE
        ");
        $roomStmt->execute(['id' => $roomId]);
        $room = $roomStmt->fetch();

        if (!$room) {
            throw new InvalidArgumentException('Kamar ini sedang tidak tersedia untuk dipesan.');
        }

        if ($guests > (int)$room['kapasitas']) {
            throw new InvalidArgumentException('Jumlah tamu melebihi kapasitas kamar.');
        }

        $settings = get_public_settings($pdo);
        $keepMinutes = max(1, (int)$settings['batas_waktu_keep_menit']);
        $total = booking_total((float)$room['harga_per_malam'], (int)$duration, short_package_prices($pdo));
        $roomCode = preg_replace('/[^A-Za-z0-9]/', '', (string)$room['nomor_kamar']);

        $insert = $pdo->prepare("
            INSERT INTO reservasi
                (kode_booking, kamar_id, nama_pemesan, whatsapp_pemesan, jumlah_tamu, catatan,
                 waktu_checkin, durasi_jam, waktu_checkout, total_tagihan, status_booking,
                 batas_waktu_keep, setuju_kebijakan)
            VALUES
                (:kode, :kamar_id, :nama, :whatsapp, :jumlah_tamu, :catatan,
                 :checkin, :durasi, :checkout, :total, 'Di-Keep',
                 LOCALTIMESTAMP + make_interval(mins => :keep_minutes), TRUE)
            RETURNING id
        ");

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $code = sprintf(
                '%s-%s-K%s-%s',
                preg_replace('/[^A-Z0-9]/i', '', (string)$settings['kode_properti']),
                $checkin->format('Ymd'),
                $roomCode,
                strtoupper(bin2hex(random_bytes(2)))
            );

            try {
                $insert->execute([
                    'kode' => $code,
                    'kamar_id' => $roomId,
                    'nama' => $name,
                    'whatsapp' => $phone,
                    'jumlah_tamu' => $guests,
                    'catatan' => $note !== '' ? $note : null,
                    'checkin' => $checkin->format('Y-m-d H:i:s'),
                    'durasi' => $duration,
                    'checkout' => $checkout->format('Y-m-d H:i:s'),
                    'total' => $total,
                    'keep_minutes' => $keepMinutes,
                ]);
                break;
            } catch (PDOException $e) {
                if ($e->getCode() === '23505' && $attempt < 2) {
                    continue;
                }
                throw $e;
            }
        }

        $id = (int)$insert->fetchColumn();

        $log = $pdo->prepare("
            INSERT INTO log_status_reservasi (reservasi_id, status_lama, status_baru)
            VALUES (:id, NULL, 'Di-Keep')
        ");
        $log->execute(['id' => $id]);

        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($e instanceof PDOException && $e->getCode() === '23P01') {
            throw new DomainException('Jadwal kamar tersebut baru saja dipesan orang lain. Silakan pilih jadwal atau kamar lain.');
        }

        throw $e;
    }
}
