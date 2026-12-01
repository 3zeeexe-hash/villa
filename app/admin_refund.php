<?php

declare(strict_types=1);
require_once __DIR__ . '/admin_settings.php'; // admin_auth + public_helpers + flash

const REFUND_STATUS_FILTER = ['Diajukan', 'Disetujui', 'Ditolak'];
const REFUND_SORT          = ['terbaru', 'terlama', 'nominal_desc', 'nominal_asc'];

/** Status yang boleh dihapus dari daftar (hapus lunak, data tetap tersimpan dan bisa dipulihkan). */
const REFUND_STATUS_BOLEH_HAPUS = ['Diajukan', 'Disetujui', 'Ditolak', 'Selesai'];

/** Nomor tiket tampilan, contoh: RFD-0001. */
function refund_kode(int $id): string
{
    return 'RFD-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
}

/** Baca & bersihkan filter dari URL (q, status, sort, arsip). */
function refund_filter(array $get): array
{
    $status = (string)($get['status'] ?? '');
    $sort   = (string)($get['sort'] ?? 'terbaru');

    return [
        'q'      => trim((string)($get['q'] ?? '')),
        'status' => in_array($status, REFUND_STATUS_FILTER, true) ? $status : '',
        'sort'   => in_array($sort, REFUND_SORT, true) ? $sort : 'terbaru',
        'arsip'  => !empty($get['arsip']),
    ];
}

/** Bangun URL halaman refund dari filter; $ubah menimpa sebagian nilai. */
function refund_url(array $filter, array $ubah = []): string
{
    $q = array_merge([
        'q'      => $filter['q'] ?? '',
        'status' => $filter['status'] ?? '',
        'sort'   => $filter['sort'] ?? 'terbaru',
        'arsip'  => !empty($filter['arsip']) ? 1 : '',
    ], $ubah);

    if (($q['sort'] ?? '') === 'terbaru') {
        $q['sort'] = '';
    }
    $q = array_filter($q, static function ($v) {
        return $v !== '' && $v !== null;
    });

    return 'admin_refund.php' . ($q ? '?' . http_build_query($q) : '');
}

/** Ubah nomor WhatsApp lokal (08xx / +62 / 62) menjadi format wa.me (62xxx). Kosong bila tidak valid. */
function wa_nomor(string $raw): string
{
    $n = preg_replace('/\D+/', '', $raw);
    if ($n === '') {
        return '';
    }
    if (str_starts_with($n, '0')) {
        $n = '62' . substr($n, 1);
    } elseif (str_starts_with($n, '8')) {
        $n = '62' . $n;
    }
    return strlen($n) >= 10 ? $n : '';
}

/** Samarkan nomor rekening untuk pesan WhatsApp: hanya 4 digit terakhir yang terlihat. */
function rekening_samar(string $no): string
{
    $len = strlen($no);
    return $len <= 4 ? $no : str_repeat('*', $len - 4) . substr($no, -4);
}

/** Tautan WhatsApp berisi pesan pengiriman bukti transfer refund. Null bila nomor tamu tidak valid. */
function refund_wa_url(array $r): ?string
{
    $nomor = wa_nomor((string)($r['whatsapp_pemesan'] ?? ''));
    if ($nomor === '') {
        return null;
    }

    $pesan = "Halo " . $r['nama_pemesan'] . ",\n\n"
        . "Refund untuk booking " . $r['kode_booking'] . " (" . refund_kode((int)$r['id']) . ") sebesar "
        . rupiah($r['total_tagihan']) . " sudah kami transfer";
    if (!empty($r['bank_tujuan']) && !empty($r['no_rekening'])) {
        $pesan .= " ke " . $r['bank_tujuan'] . " " . rekening_samar((string)$r['no_rekening'])
            . (!empty($r['nama_pemilik_rekening']) ? " a.n. " . $r['nama_pemilik_rekening'] : '');
    }
    $pesan .= ".\n\nBerikut bukti transfernya. Mohon dicek ya, terima kasih.\n- " . villa_name();

    return 'https://wa.me/' . $nomor . '?text=' . rawurlencode($pesan);
}

function refund_badge(string $status): array
{
    return match ($status) {
        'Diajukan'  => ['bg-warning bg-opacity-10 text-brown border border-warning-subtle', 'bi-hourglass-split', 'Menunggu Tinjauan'],
        'Disetujui' => ['bg-success bg-opacity-10 text-success border border-success-subtle', 'bi-check-circle-fill', 'Disetujui'],
        'Selesai'   => ['bg-success bg-opacity-10 text-success border border-success-subtle', 'bi-check-all', 'Selesai Ditransfer'],
        default     => ['bg-danger bg-opacity-10 text-danger border border-danger-subtle', 'bi-x-circle-fill', 'Ditolak'],
    };
}

function rupiah($n): string
{
    return 'Rp ' . number_format((float)$n, 0, ',', '.');
}

refund_pastikan_kolom(db());