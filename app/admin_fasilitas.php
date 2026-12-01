<?php

declare(strict_types=1);

require_once __DIR__ . '/admin_kamar.php';

const FASILITAS_KATEGORI = ['Fasilitas Kamar', 'Area Umum', 'Layanan Tambahan'];
const FASILITAS_STATUS   = ['Aktif', 'Nonaktif'];
const FASILITAS_PER_HALAMAN = 10;

const FASILITAS_IKON = [
    'bi-stars'             => 'Umum',
    'bi-wifi'              => 'Wi-Fi',
    'bi-tv'                => 'TV',
    'bi-droplet-half'      => 'Air panas',
    'bi-door-closed'       => 'Kamar mandi',
    'bi-cup-hot'           => 'Makan & minum',
    'bi-image'             => 'Pemandangan',
    'bi-car-front'         => 'Parkir / antar-jemput',
    'bi-tree'              => 'Taman',
    'bi-snow'              => 'Pendingin',
    'bi-wind'              => 'Kipas / angin',
    'bi-fire'              => 'Perapian / BBQ',
    'bi-shield-check'      => 'Keamanan',
    'bi-camera-video'      => 'CCTV',
    'bi-bell'              => 'Layanan',
    'bi-basket'            => 'Laundry',
    'bi-moon-stars'        => 'Ketenangan',
    'bi-music-note-beamed' => 'Karaoke / musik',
    'bi-controller'        => 'Permainan',
    'bi-bicycle'           => 'Sepeda',
    'bi-umbrella'          => 'Payung',
    'bi-heart'             => 'Spa / relaksasi',
    'bi-lightning-charge'  => 'Listrik',
    'bi-house-door'        => 'Ruang bersama',
    'bi-key'               => 'Akses / kunci',
];

function fasilitas_url(array $filter, array $ubah = []): string
{
    $q = array_merge([
        'q'        => $filter['q'] ?? '',
        'kategori' => $filter['kategori'] ?? '',
        'status'   => $filter['status'] ?? '',
        'sort'     => $filter['sort'] ?? 'nama_asc',
        'page'     => $filter['page'] ?? 1,
        'arsip'    => !empty($filter['arsip']) ? 1 : '',
    ], $ubah);

    if (($q['sort'] ?? '') === 'nama_asc') {
        $q['sort'] = '';
    }
    if ((int)($q['page'] ?? 1) <= 1) {
        $q['page'] = '';
    }

    $q = array_filter($q, static function ($v) {
        return $v !== '' && $v !== null;
    });

    return 'admin_fasilitas.php' . ($q ? '?' . http_build_query($q) : '');
}

function fasilitas_filter(array $get): array
{
    $sortOk   = ['nama_asc', 'kategori', 'terbaru'];
    $sort     = kamar_str($get['sort'] ?? '');
    $kategori = kamar_str($get['kategori'] ?? '');
    $status   = kamar_str($get['status'] ?? '');

    return [
        'q'        => kamar_str($get['q'] ?? ''),
        'kategori' => in_array($kategori, FASILITAS_KATEGORI, true) ? $kategori : '',
        'status'   => in_array($status, FASILITAS_STATUS, true) ? $status : '',
        'sort'     => in_array($sort, $sortOk, true) ? $sort : 'nama_asc',
        'page'     => max(1, (int)kamar_str($get['page'] ?? '1')),
        'arsip'    => !empty($get['arsip']),
    ];
}

function fasilitas_persen(int $bagian, int $total): int
{
    return $total > 0 ? (int)round($bagian / $total * 100) : 0;
}

/** Teks "Kamar 101, Kamar 102" dari daftar id kamar. */
function fasilitas_kamar_label(array $pilihan, array $ids): string
{
    $nama = [];
    foreach ($pilihan as $k) {
        if (in_array((int)$k['id'], $ids, true)) {
            $nama[] = 'Kamar ' . $k['nomor_kamar'];
        }
    }
    return implode(', ', $nama);
}

function fasilitas_kirim_laporan(PDO $pdo, string $format): void
{
    $data    = fasilitas_laporan_data($pdo);
    $stempel = date('Ymd-His');

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    if ($format !== 'csv' && class_exists('ZipArchive')) {
        $isi = kamar_xlsx_bangun([
            ['nama' => 'Daftar Fasilitas', 'rows' => $data['daftar'],
             'lebar' => [5, 34, 20, 30, 60, 12, 18], 'bekukan' => true],
            ['nama' => 'Ringkasan', 'rows' => $data['ringkasan'],
             'lebar' => [32, 24], 'bekukan' => false],
        ]);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="laporan-fasilitas-' . $stempel . '.xlsx"');
        header('Content-Length: ' . strlen($isi));
        header('Cache-Control: no-store');
        echo $isi;
        exit;
    }

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="laporan-fasilitas-' . $stempel . '.csv"');
    header('Cache-Control: no-store');
    echo "\xEF\xBB\xBF" . "sep=;\r\n";
    $out = fopen('php://output', 'w');
    foreach ($data['daftar'] as $baris) {
        $datar = [];
        foreach ($baris as $cell) {
            $datar[] = is_array($cell) ? $cell[0] : $cell;
        }
        fputcsv($out, $datar, ';', '"', '\\');
    }
    fclose($out);
    exit;
}