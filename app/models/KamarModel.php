<?php

declare(strict_types=1);

/**
 * Model Kamar: semua query yang berkaitan dengan kamar (sisi tamu).
 */

/** Kamar (belum dihapus) berdasarkan id, atau null bila tidak ada. */
function kamar_by_id(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM kamar WHERE id = :id AND dihapus_pada IS NULL');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Kamar berstatus Tersedia (belum dihapus) berdasarkan id, atau null. */
function kamar_tersedia_by_id(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM kamar WHERE id = :id AND status = 'Tersedia' AND dihapus_pada IS NULL");
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Foto galeri sebuah kamar, terurut. */
function kamar_galeri(PDO $pdo, int $kamarId): array
{
    $stmt = $pdo->prepare('SELECT url, label FROM kamar_foto WHERE kamar_id = :id ORDER BY urutan, id');
    $stmt->execute(['id' => $kamarId]);
    return $stmt->fetchAll();
}

/** True bila tidak ada reservasi aktif yang bertabrakan dengan rentang waktu. */
function kamar_tersedia_pada(PDO $pdo, int $kamarId, DateTimeInterface $checkin, DateTimeInterface $checkout): bool
{
    $stmt = $pdo->prepare("
        SELECT NOT EXISTS (
            SELECT 1 FROM reservasi
            WHERE kamar_id = :room_id
              AND status_booking IN ('Di-Keep', 'Menunggu Konfirmasi', 'Dibayar')
              AND tsrange(waktu_checkin, waktu_checkout) && tsrange(:checkin::timestamp, :checkout::timestamp)
        )
    ");
    $stmt->execute([
        'room_id'  => $kamarId,
        'checkin'  => $checkin->format('Y-m-d H:i:s'),
        'checkout' => $checkout->format('Y-m-d H:i:s'),
    ]);
    return filter_var($stmt->fetchColumn(), FILTER_VALIDATE_BOOLEAN);
}

/** Jadwal terpesan yang akan datang / sedang berjalan untuk sebuah kamar. */
function kamar_jadwal_terpesan(PDO $pdo, int $kamarId, int $limit = 5): array
{
    $stmt = $pdo->prepare("
        SELECT waktu_checkin, waktu_checkout
        FROM reservasi
        WHERE kamar_id = :id
          AND status_booking IN ('Di-Keep', 'Menunggu Konfirmasi', 'Dibayar')
          AND waktu_checkout > LOCALTIMESTAMP
        ORDER BY waktu_checkin
        LIMIT " . max(1, $limit) . "
    ");
    $stmt->execute(['id' => $kamarId]);
    return $stmt->fetchAll();
}

/**
 * Katalog kamar beserta reservasi aktif/terdekat.
 * $filter: kapasitas (int), checkin (string), checkout (string), sort (string).
 */
function kamar_katalog(PDO $pdo, array $filter): array
{
    $kapasitas = (int)($filter['kapasitas'] ?? 0);
    $checkin   = trim((string)($filter['checkin'] ?? ''));
    $checkout  = trim((string)($filter['checkout'] ?? ''));
    $sort      = (string)($filter['sort'] ?? 'kapasitas_desc');

    $orderSql = 'k.kapasitas DESC, k.harga_per_malam ASC';
    if ($sort === 'lantai_asc') {
        $orderSql = 'k.lantai ASC, k.nomor_kamar ASC';
    }

    $params = [];
    $whereClauses = ['k.dihapus_pada IS NULL'];
    if ($kapasitas > 0) {
        $whereClauses[] = 'k.kapasitas >= :kapasitas';
        $params['kapasitas'] = $kapasitas;
    }
    $whereSql = 'WHERE ' . implode(' AND ', $whereClauses);

    if ($checkin !== '' && $checkout !== '') {
        $sql = "
            SELECT
                k.*,
                res.status_booking AS active_status,
                res.waktu_checkout AS active_checkout,
                res.waktu_checkin AS active_checkin,
                res.batas_waktu_keep AS active_keep
            FROM kamar k
            LEFT JOIN LATERAL (
                SELECT r.status_booking, r.waktu_checkin, r.waktu_checkout, r.batas_waktu_keep
                FROM reservasi r
                WHERE r.kamar_id = k.id
                  AND r.status_booking IN ('Di-Keep', 'Menunggu Konfirmasi', 'Dibayar')
                  AND tsrange(r.waktu_checkin, r.waktu_checkout) && tsrange(:cari_checkin::timestamp, :cari_checkout::timestamp)
                ORDER BY r.created_at DESC
                LIMIT 1
            ) res ON TRUE
            $whereSql
            ORDER BY $orderSql
        ";
        $params['cari_checkin']  = date('Y-m-d H:i:s', strtotime($checkin));
        $params['cari_checkout'] = date('Y-m-d H:i:s', strtotime($checkout));
    } else {
        // Tanpa rentang pencarian: ambil reservasi yang sedang berjalan atau terdekat.
        $sql = "
            SELECT
                k.*,
                res.status_booking AS active_status,
                res.waktu_checkout AS active_checkout,
                res.waktu_checkin AS active_checkin,
                res.active_now,
                res.batas_waktu_keep AS active_keep
            FROM kamar k
            LEFT JOIN LATERAL (
                SELECT r.status_booking, r.waktu_checkin, r.waktu_checkout, r.batas_waktu_keep,
                       (r.waktu_checkin <= LOCALTIMESTAMP) AS active_now
                FROM reservasi r
                WHERE r.kamar_id = k.id
                  AND r.status_booking IN ('Di-Keep', 'Menunggu Konfirmasi', 'Dibayar')
                  AND r.waktu_checkout > LOCALTIMESTAMP
                ORDER BY (r.waktu_checkin <= LOCALTIMESTAMP) DESC, r.waktu_checkin ASC
                LIMIT 1
            ) res ON TRUE
            $whereSql
            ORDER BY $orderSql
        ";
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

// ======== Sisi admin (asal: admin_kamar.php) ========

function kamar_base_sql(bool $arsip = false): string
{
    $kondisiHapus = $arsip ? 'k.dihapus_pada IS NOT NULL' : 'k.dihapus_pada IS NULL';

    return "
        SELECT k.*,
               CASE
                   WHEN k.status = 'Perbaikan' THEN 'Perbaikan'
                   WHEN aktif.kamar_id IS NOT NULL THEN 'Terisi'
                   WHEN mendatang.kamar_id IS NOT NULL THEN 'Dipesan'
                   ELSE COALESCE(k.status, 'Tersedia')
               END AS status_efektif
        FROM kamar k
        LEFT JOIN LATERAL (
            SELECT r.kamar_id
            FROM reservasi r
            WHERE r.kamar_id = k.id
              AND r.status_booking IN ('Di-Keep', 'Menunggu Konfirmasi', 'Dibayar')
              AND tsrange(r.waktu_checkin, r.waktu_checkout) @> LOCALTIMESTAMP
            LIMIT 1
        ) aktif ON TRUE
        LEFT JOIN LATERAL (
            SELECT r.kamar_id
            FROM reservasi r
            WHERE r.kamar_id = k.id
              AND r.status_booking IN ('Di-Keep', 'Menunggu Konfirmasi', 'Dibayar')
              AND r.waktu_checkin > LOCALTIMESTAMP
            LIMIT 1
        ) mendatang ON TRUE
        WHERE $kondisiHapus
    ";
}

/** @return array{0: array, 1: int, 2: int, 3: int} [baris, total, halaman, jumlahHalaman] */
function kamar_list(PDO $pdo, array $f): array
{
    $where  = [];
    $params = [];

    if ($f['q'] !== '') {
        $like = '%' . addcslashes($f['q'], '%_\\') . '%';
        $where[] = '(x.nomor_kamar ILIKE :q1 OR x.tipe_kamar ILIKE :q2)';
        $params['q1'] = $like;
        $params['q2'] = $like;
    }
    if ($f['tipe'] !== '') {
        $where[] = 'x.tipe_kamar = :tipe';
        $params['tipe'] = $f['tipe'];
    }
    if ($f['status'] !== '') {
        if ($f['status'] === 'Terisi') {
            // "Terisi" mencakup kamar yang sedang dihuni dan yang sudah dipesan untuk tanggal mendatang.
            $where[] = "x.status_efektif IN ('Terisi', 'Dipesan')";
        } else {
            $where[] = 'x.status_efektif = :status';
            $params['status'] = $f['status'];
        }
    }

    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $from     = '(' . kamar_base_sql($f['arsip']) . ') x';

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM $from $whereSql");
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();

    $jumlahHalaman = max(1, (int)ceil($total / KAMAR_PER_HALAMAN));
    $halaman       = min($f['page'], $jumlahHalaman);

    $urutan = [
        'nomor_asc'      => 'x.nomor_kamar ASC',
        'harga_asc'      => 'x.harga_per_malam ASC, x.nomor_kamar ASC',
        'harga_desc'     => 'x.harga_per_malam DESC, x.nomor_kamar ASC',
        'kapasitas_desc' => 'x.kapasitas DESC, x.nomor_kamar ASC',
        'terbaru'        => 'x.created_at DESC, x.id DESC',
    ][$f['sort']];

    $offset = ($halaman - 1) * KAMAR_PER_HALAMAN;
    $stmt = $pdo->prepare(
        "SELECT x.* FROM $from $whereSql ORDER BY $urutan LIMIT " . KAMAR_PER_HALAMAN . " OFFSET $offset"
    );
    $stmt->execute($params);

    return [$stmt->fetchAll(), $total, $halaman, $jumlahHalaman];
}

function kamar_stats(PDO $pdo): array
{
    $rows = $pdo->query(
        'SELECT x.nomor_kamar, x.catatan_perbaikan, x.status_efektif FROM (' . kamar_base_sql(false) . ') x ORDER BY x.nomor_kamar'
    )->fetchAll();

    $stats = ['total' => count($rows), 'Tersedia' => 0, 'Terisi' => 0, 'Perbaikan' => 0, 'catatan_perbaikan' => []];
    foreach ($rows as $r) {
        $s = (string)$r['status_efektif'];
        if ($s === 'Dipesan') {
            $s = 'Terisi';
        }
        if (isset($stats[$s])) {
            $stats[$s]++;
        }
        if ($s === 'Perbaikan') {
            $catatan = trim((string)($r['catatan_perbaikan'] ?? ''));
            $stats['catatan_perbaikan'][] = 'Kamar ' . $r['nomor_kamar'] . ($catatan !== '' ? ' ' . $catatan : ' dalam perbaikan');
        }
    }

    return $stats;
}

function kamar_tipe_list(PDO $pdo): array
{
    return $pdo->query(
        'SELECT DISTINCT tipe_kamar FROM kamar WHERE dihapus_pada IS NULL ORDER BY tipe_kamar'
    )->fetchAll(PDO::FETCH_COLUMN);
}

function kamar_arsip_count(PDO $pdo): int
{
    return (int)$pdo->query('SELECT COUNT(*) FROM kamar WHERE dihapus_pada IS NOT NULL')->fetchColumn();
}

/** @return array{0: string[], 1: array} [daftarError, dataBersih] */
function kamar_validate(PDO $pdo, array $in, int $editId = 0): array
{
    $errors = [];

    $nomor     = kamar_str($in['nomor_kamar'] ?? '');
    $tipe      = kamar_str($in['tipe_kamar'] ?? '');
    $status    = kamar_str($in['status'] ?? 'Tersedia');
    $deskripsi = kamar_str($in['deskripsi'] ?? '');
    $catatan   = kamar_str($in['catatan_perbaikan'] ?? '');
    $lantai    = filter_var(kamar_str($in['lantai'] ?? ''), FILTER_VALIDATE_INT);
    $kapasitas = filter_var(kamar_str($in['kapasitas'] ?? ''), FILTER_VALIDATE_INT);
    $harga     = filter_var(kamar_str($in['harga_per_malam'] ?? ''), FILTER_VALIDATE_INT);

    if ($nomor === '' || text_length($nomor) > 10 || !preg_match('/^[A-Za-z0-9\-]+$/', $nomor)) {
        $errors[] = 'Nomor kamar wajib diisi (maksimal 10 karakter, hanya huruf, angka, dan tanda minus).';
    } else {
        $cek = $pdo->prepare('SELECT id, dihapus_pada FROM kamar WHERE nomor_kamar = :n AND id <> :id');
        $cek->execute(['n' => $nomor, 'id' => $editId]);
        $ada = $cek->fetch();
        if ($ada) {
            $errors[] = $ada['dihapus_pada'] !== null
                ? 'Nomor kamar ' . $nomor . ' dipakai kamar yang sudah dihapus. Pulihkan kamar itu dari daftar kamar terhapus, atau pakai nomor lain.'
                : 'Nomor kamar ' . $nomor . ' sudah dipakai kamar lain.';
        }
    }
    if ($tipe === '' || text_length($tipe) > 50) {
        $errors[] = 'Tipe kamar wajib diisi (maksimal 50 karakter).';
    }
    if ($lantai === false || $lantai < 1 || $lantai > 20) {
        $errors[] = 'Lantai harus berupa angka 1-20.';
    }
    if ($kapasitas === false || $kapasitas < 1 || $kapasitas > 50) {
        $errors[] = 'Kapasitas harus berupa angka 1-50 tamu.';
    }
    if ($harga === false || $harga < 0 || $harga > 100000000) {
        $errors[] = 'Harga per malam harus berupa angka bulat tanpa titik, antara 0 dan 100.000.000.';
    }
    // "Dipesan" = tamu offline. Bukan nilai kolom kamar.status: disimpan sebagai reservasi.
    $statusForm = $status;
    $offline    = null;
    if ($status === 'Dipesan') {
        [$errOff, $offline] = kamar_validate_offline($in, is_int($kapasitas) ? $kapasitas : 0);
        $errors = array_merge($errors, $errOff);
        $status = 'Tersedia';
    } elseif (!in_array($status, KAMAR_STATUS, true)) {
        $errors[] = 'Status kamar tidak valid.';
        $status = 'Tersedia';
        $statusForm = 'Tersedia';
    }
    if (text_length($deskripsi) > 2000) {
        $errors[] = 'Deskripsi maksimal 2000 karakter.';
    }
    if (text_length($catatan) > 150) {
        $errors[] = 'Catatan perbaikan maksimal 150 karakter.';
    }

    $clean = [
        'nomor_kamar'       => $nomor,
        'tipe_kamar'        => $tipe,
        'lantai'            => $lantai === false ? kamar_str($in['lantai'] ?? '') : $lantai,
        'kapasitas'         => $kapasitas === false ? kamar_str($in['kapasitas'] ?? '') : $kapasitas,
        'harga_per_malam'   => $harga === false ? kamar_str($in['harga_per_malam'] ?? '') : $harga,
        'status'            => $status,
        'status_form'       => $statusForm,
        'deskripsi'         => $deskripsi,
        'catatan_perbaikan' => $status === 'Perbaikan' ? $catatan : '',
        'offline'           => $offline,
        'off_nama'          => kamar_str($in['off_nama'] ?? ''),
        'off_whatsapp'      => kamar_str($in['off_whatsapp'] ?? ''),
        'off_tamu'          => kamar_str($in['off_tamu'] ?? ''),
        'off_checkin'       => kamar_str($in['off_checkin'] ?? ''),
        'off_checkout'      => kamar_str($in['off_checkout'] ?? ''),
    ];

    return [$errors, $clean];
}

/** Catat tamu offline sebagai reservasi "Dibayar" agar tampil sebagai "Dipesan" di beranda & admin. */
function kamar_buat_reservasi_offline(PDO $pdo, int $kamarId, array $o): int
{
    $kamar = $pdo->prepare('SELECT nomor_kamar, harga_per_malam FROM kamar WHERE id = :id AND dihapus_pada IS NULL FOR UPDATE');
    $kamar->execute(['id' => $kamarId]);
    $k = $kamar->fetch();
    if (!$k) {
        throw new InvalidArgumentException('Kamar tidak ditemukan atau sudah dihapus.');
    }

    $detik  = $o['checkout']->getTimestamp() - $o['checkin']->getTimestamp();
    $durasi = max(1, (int)ceil($detik / 3600));
    $tarif  = (float)$k['harga_per_malam'];
    if ($durasi >= 24) {
        $total = ceil($durasi / 24) * $tarif;
    } else {
        $paket = short_package_prices($pdo);
        $total = $paket[$durasi] ?? $tarif;
    }

    $insert = $pdo->prepare("
        INSERT INTO reservasi
            (kode_booking, kamar_id, nama_pemesan, whatsapp_pemesan, jumlah_tamu, catatan,
             waktu_checkin, durasi_jam, waktu_checkout, total_tagihan, status_booking,
             batas_waktu_keep, setuju_kebijakan)
        VALUES
            (:kode, :kamar, :nama, :wa, :tamu, 'Pesanan offline (dicatat admin)',
             :masuk, :durasi, :keluar, :total, 'Dibayar',
             LOCALTIMESTAMP, TRUE)
        RETURNING id
    ");

    $nomor = preg_replace('/[^A-Za-z0-9]/', '', (string)$k['nomor_kamar']);
    $id = 0;
    try {
        for ($i = 0; $i < 3; $i++) {
            try {
                $insert->execute([
                    'kode'   => sprintf('OFF-%s-K%s-%s', $o['checkin']->format('Ymd'), $nomor, strtoupper(bin2hex(random_bytes(2)))),
                    'kamar'  => $kamarId,
                    'nama'   => $o['nama'],
                    'wa'     => $o['whatsapp'],
                    'tamu'   => $o['tamu'],
                    'masuk'  => $o['checkin']->format('Y-m-d H:i:s'),
                    'durasi' => $durasi,
                    'keluar' => $o['checkout']->format('Y-m-d H:i:s'),
                    'total'  => $total,
                ]);
                $id = (int)$insert->fetchColumn();
                break;
            } catch (PDOException $e) {
                if ($e->getCode() === '23505' && $i < 2) {
                    continue;
                }
                throw $e;
            }
        }
    } catch (PDOException $e) {
        if ($e->getCode() === '23P01') {
            throw new InvalidArgumentException('Jadwal itu bentrok dengan reservasi lain di kamar ini. Pilih tanggal/jam yang lain.');
        }
        throw $e;
    }

    $pdo->prepare("
        INSERT INTO log_status_reservasi (reservasi_id, status_lama, status_baru, diubah_oleh)
        VALUES (:id, NULL, 'Dibayar', :admin)
    ")->execute(['id' => $id, 'admin' => $_SESSION['admin_id'] ?? null]);

    return $id;
}

function kamar_foto_list(PDO $pdo, int $kamarId): array
{
    $stmt = $pdo->prepare('SELECT id, url, label, urutan FROM kamar_foto WHERE kamar_id = :id ORDER BY urutan, id');
    $stmt->execute(['id' => $kamarId]);
    return $stmt->fetchAll();
}

function kamar_foto_map(PDO $pdo, array $kamarIds): array
{
    $peta = [];
    $kamarIds = array_values(array_filter(array_map('intval', $kamarIds)));
    if (!$kamarIds) {
        return $peta;
    }
    $in = implode(',', $kamarIds);
    foreach ($pdo->query("SELECT id, kamar_id, url, label FROM kamar_foto WHERE kamar_id IN ($in) ORDER BY urutan, id") as $r) {
        $peta[(int)$r['kamar_id']][] = $r;
    }
    return $peta;
}

function kamar_foto_sinkron(PDO $pdo, int $kamarId, array $baru, array $in): array
{
    $ada       = kamar_foto_list($pdo, $kamarId);
    $hapusIds  = array_map('intval', (array)($in['hapus_foto_id'] ?? []));
    $labelLama = (array)($in['label_lama'] ?? []);
    $sampulId  = (int)($in['sampul'] ?? 0);

    $sisa = 0;
    foreach ($ada as $f) {
        if (!in_array((int)$f['id'], $hapusIds, true)) {
            $sisa++;
        }
    }
    if ($sisa + count($baru) > KAMAR_FOTO_MAKS_JUMLAH) {
        throw new InvalidArgumentException('Maksimal ' . KAMAR_FOTO_MAKS_JUMLAH . ' foto per kamar.');
    }

    $lepas = [];
    $upd = $pdo->prepare('UPDATE kamar_foto SET label = :l WHERE id = :id AND kamar_id = :k');
    $del = $pdo->prepare('DELETE FROM kamar_foto WHERE id = :id AND kamar_id = :k');
    foreach ($ada as $f) {
        $id = (int)$f['id'];
        if (in_array($id, $hapusIds, true)) {
            $del->execute(['id' => $id, 'k' => $kamarId]);
            $lepas[] = (string)$f['url'];
        } else {
            $label = mb_substr(kamar_str($labelLama[$id] ?? ''), 0, 50);
            $upd->execute(['l' => $label !== '' ? $label : null, 'id' => $id, 'k' => $kamarId]);
        }
    }

    $urutan = (int)$pdo->query('SELECT COALESCE(MAX(urutan), -1) FROM kamar_foto WHERE kamar_id = ' . $kamarId)->fetchColumn();
    $ins = $pdo->prepare('INSERT INTO kamar_foto (kamar_id, url, label, urutan) VALUES (:k, :u, :l, :o)');
    foreach ($baru as $f) {
        $urutan++;
        $ins->execute(['k' => $kamarId, 'u' => $f['url'], 'l' => $f['label'] !== '' ? $f['label'] : null, 'o' => $urutan]);
    }

    if ($sampulId > 0) {
        $cek = $pdo->prepare('SELECT 1 FROM kamar_foto WHERE id = :id AND kamar_id = :k');
        $cek->execute(['id' => $sampulId, 'k' => $kamarId]);
        if ($cek->fetchColumn()) {
            $pdo->prepare('UPDATE kamar_foto SET urutan = urutan + 1 WHERE kamar_id = :k')->execute(['k' => $kamarId]);
            $pdo->prepare('UPDATE kamar_foto SET urutan = 0 WHERE id = :id')->execute(['id' => $sampulId]);
        }
    }

    $pdo->prepare(
        'UPDATE kamar SET foto_url = (SELECT url FROM kamar_foto WHERE kamar_id = :k ORDER BY urutan, id LIMIT 1) WHERE id = :k2'
    )->execute(['k' => $kamarId, 'k2' => $kamarId]);

    return $lepas;
}

function kamar_tambah(PDO $pdo, array $d, ?string $foto): void
{
    $stmt = $pdo->prepare('
        INSERT INTO kamar
            (nomor_kamar, tipe_kamar, lantai, kapasitas, harga_per_malam, status,
             deskripsi, foto_url, catatan_perbaikan, kondisi_diperbarui_at)
        VALUES
            (:nomor, :tipe, :lantai, :kapasitas, :harga, :status,
             :deskripsi, :foto, :catatan, CURRENT_TIMESTAMP)
    ');
    $stmt->execute([
        'nomor'     => $d['nomor_kamar'],
        'tipe'      => $d['tipe_kamar'],
        'lantai'    => $d['lantai'],
        'kapasitas' => $d['kapasitas'],
        'harga'     => $d['harga_per_malam'],
        'status'    => $d['status'],
        'deskripsi' => $d['deskripsi'] !== '' ? $d['deskripsi'] : null,
        'foto'      => $foto,
        'catatan'   => $d['catatan_perbaikan'] !== '' ? $d['catatan_perbaikan'] : null,
    ]);
}

function kamar_ubah(PDO $pdo, int $id, array $d, ?string $fotoBaru, bool $hapusFoto): void
{
    $lama = $pdo->prepare('SELECT foto_url FROM kamar WHERE id = :id AND dihapus_pada IS NULL');
    $lama->execute(['id' => $id]);
    $row = $lama->fetch();
    if (!$row) {
        throw new InvalidArgumentException('Kamar tidak ditemukan atau sudah dihapus.');
    }

    $fotoLama  = $row['foto_url'];
    $fotoFinal = $fotoLama;
    if ($fotoBaru !== null) {
        $fotoFinal = $fotoBaru;
    } elseif ($hapusFoto) {
        $fotoFinal = null;
    }

    $stmt = $pdo->prepare('
        UPDATE kamar SET
            nomor_kamar = :nomor, tipe_kamar = :tipe, lantai = :lantai, kapasitas = :kapasitas,
            harga_per_malam = :harga, status = :status, deskripsi = :deskripsi,
            foto_url = :foto, catatan_perbaikan = :catatan,
            kondisi_diperbarui_at = CURRENT_TIMESTAMP
        WHERE id = :id AND dihapus_pada IS NULL
    ');
    $stmt->execute([
        'nomor'     => $d['nomor_kamar'],
        'tipe'      => $d['tipe_kamar'],
        'lantai'    => $d['lantai'],
        'kapasitas' => $d['kapasitas'],
        'harga'     => $d['harga_per_malam'],
        'status'    => $d['status'],
        'deskripsi' => $d['deskripsi'] !== '' ? $d['deskripsi'] : null,
        'foto'      => $fotoFinal,
        'catatan'   => $d['catatan_perbaikan'] !== '' ? $d['catatan_perbaikan'] : null,
        'id'        => $id,
    ]);

    if ($fotoFinal !== $fotoLama) {
        kamar_hapus_file($fotoLama);
    }
}

function kamar_hapus(PDO $pdo, int $id): string
{
    $cari = $pdo->prepare('SELECT nomor_kamar FROM kamar WHERE id = :id AND dihapus_pada IS NULL');
    $cari->execute(['id' => $id]);
    $nomor = $cari->fetchColumn();
    if ($nomor === false) {
        throw new InvalidArgumentException('Kamar tidak ditemukan atau sudah dihapus.');
    }

    $aktif = $pdo->prepare("
        SELECT COUNT(*) FROM reservasi
        WHERE kamar_id = :id
          AND status_booking IN ('Di-Keep', 'Menunggu Konfirmasi', 'Dibayar')
          AND waktu_checkout > LOCALTIMESTAMP
    ");
    $aktif->execute(['id' => $id]);
    if ((int)$aktif->fetchColumn() > 0) {
        throw new InvalidArgumentException(
            'Kamar ' . $nomor . ' masih punya reservasi aktif atau mendatang, jadi belum bisa dihapus. Selesaikan atau batalkan reservasinya dulu.'
        );
    }

    $stmt = $pdo->prepare('UPDATE kamar SET dihapus_pada = CURRENT_TIMESTAMP WHERE id = :id');
    $stmt->execute(['id' => $id]);

    return (string)$nomor;
}

function kamar_pulihkan(PDO $pdo, int $id): string
{
    $cari = $pdo->prepare('SELECT nomor_kamar FROM kamar WHERE id = :id AND dihapus_pada IS NOT NULL');
    $cari->execute(['id' => $id]);
    $nomor = $cari->fetchColumn();
    if ($nomor === false) {
        throw new InvalidArgumentException('Kamar tidak ditemukan di daftar kamar terhapus.');
    }

    $stmt = $pdo->prepare('UPDATE kamar SET dihapus_pada = NULL, kondisi_diperbarui_at = CURRENT_TIMESTAMP WHERE id = :id');
    $stmt->execute(['id' => $id]);

    return (string)$nomor;
}

function kamar_laporan_data(PDO $pdo): array
{
    $rows = $pdo->query(
        'SELECT x.* FROM (' . kamar_base_sql(false) . ') x ORDER BY x.nomor_kamar'
    )->fetchAll();

    $kepala = ['No', 'Nomor Kamar', 'Tipe Kamar', 'Lantai', 'Kapasitas (tamu)', 'Harga per Malam',
               'Status', 'Fasilitas', 'Catatan Perbaikan', 'Deskripsi', 'Diperbarui'];

    $daftar = [];
    $daftar[] = array_map(static function ($t) {
        return [$t, 1];
    }, $kepala);

    $no = 0;
    $hitung = ['Tersedia' => 0, 'Terisi' => 0, 'Perbaikan' => 0];
    foreach ($rows as $r) {
        $no++;
        $status = (string)$r['status_efektif'];
        $kunci  = $status === 'Dipesan' ? 'Terisi' : $status;
        if (isset($hitung[$kunci])) {
            $hitung[$kunci]++;
        }
        $fasilitas = implode(', ', array_column(getFasilitasKamar((string)($r['deskripsi'] ?? ''), (int)($r['id'] ?? 0)), 'label'));
        $waktu = !empty($r['kondisi_diperbarui_at']) ? strtotime((string)$r['kondisi_diperbarui_at']) : false;
        $daftar[] = [
            $no,
            (string)$r['nomor_kamar'],
            (string)$r['tipe_kamar'],
            (int)$r['lantai'],
            (int)$r['kapasitas'],
            [(int)$r['harga_per_malam'], 2],
            $status,
            $fasilitas,
            (string)($r['catatan_perbaikan'] ?? ''),
            [(string)($r['deskripsi'] ?? ''), 4],
            $waktu ? date('d/m/Y H:i', $waktu) : '',
        ];
    }

    $ringkasan = [
        [['Laporan Kamar - ' . villa_name(), 3]],
        [],
        ['Dibuat pada', date('d/m/Y H:i')],
        ['Total kamar', $no],
        ['Tersedia', $hitung['Tersedia']],
        ['Terisi', $hitung['Terisi']],
        ['Dalam perbaikan', $hitung['Perbaikan']],
        ['Kamar terhapus (arsip)', kamar_arsip_count($pdo)],
    ];

    return ['daftar' => $daftar, 'ringkasan' => $ringkasan, 'jumlah' => $no];
}
