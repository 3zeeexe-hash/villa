<?php

declare(strict_types=1);
require_once __DIR__ . '/admin_settings.php';
require_once __DIR__ . '/models/DashboardModel.php'; 

const HARI_ID  = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
const BULAN_ID = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli',
                  'Agustus', 'September', 'Oktober', 'November', 'Desember'];

function tanggal_id(DateTimeInterface $dt): string
{
    return HARI_ID[(int)$dt->format('N') - 1] . ', ' . (int)$dt->format('j') . ' '
        . BULAN_ID[(int)$dt->format('n') - 1] . ' ' . $dt->format('Y');
}

function sapaan_waktu(int $jam): string
{
    if ($jam < 11) {
        return 'pagi';
    }
    if ($jam < 15) {
        return 'siang';
    }
    return $jam < 18 ? 'sore' : 'malam';
}

function rupiah($angka): string
{
    return 'Rp ' . number_format((float)$angka, 0, ',', '.');
}

function nama_singkat(string $nama): string
{
    $bagian = preg_split('/\s+/', trim($nama)) ?: [];
    if (count($bagian) < 2) {
        return trim($nama);
    }
    $akhir = end($bagian);
    return $bagian[0] . ' ' . mb_strtoupper(mb_substr($akhir, 0, 1, 'UTF-8'), 'UTF-8') . '.';
}

function waktu_lalu(int $menit): string
{
    if ($menit < 1) {
        return 'baru saja';
    }
    if ($menit < 60) {
        return $menit . ' menit lalu';
    }
    if ($menit < 1440) {
        return intdiv($menit, 60) . ' jam lalu';
    }
    return intdiv($menit, 1440) . ' hari lalu';
}

function chip_unit(array $nomor, int $maks = 3): string
{
    if (!$nomor) {
        return '<span class="stat-note">Tidak ada</span>';
    }
    $html = '';
    foreach (array_slice($nomor, 0, $maks) as $n) {
        $html .= '<span class="unit-chip">' . h($n) . '</span>';
    }
    $sisa = array_slice($nomor, $maks);
    if ($sisa) {
        $html .= '<span class="unit-chip unit-chip-more" title="Unit ' . h(implode(', ', $sisa)) . '">+'
            . count($sisa) . ' lainnya</span>';
    }
    return $html;
}