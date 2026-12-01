<?php

declare(strict_types=1);

require_once __DIR__ . '/admin_settings.php';

const KAMAR_STATUS = ['Tersedia', 'Terisi', 'Perbaikan'];
const KAMAR_PER_HALAMAN = 10;
const KAMAR_FOTO_MAKS = 2 * 1024 * 1024;

function kamar_str($nilai): string
{
    return is_string($nilai) ? trim($nilai) : '';
}

function kamar_rupiah($nilai): string
{
    return 'Rp ' . number_format((float)$nilai, 0, ',', '.');
}

function kamar_url(array $filter, array $ubah = []): string
{
    $q = array_merge([
        'q'      => $filter['q'] ?? '',
        'tipe'   => $filter['tipe'] ?? '',
        'status' => $filter['status'] ?? '',
        'sort'   => $filter['sort'] ?? 'nomor_asc',
        'page'   => $filter['page'] ?? 1,
        'arsip'  => !empty($filter['arsip']) ? 1 : '',
    ], $ubah);

    if (($q['sort'] ?? '') === 'nomor_asc') {
        $q['sort'] = '';
    }
    if ((int)($q['page'] ?? 1) <= 1) {
        $q['page'] = '';
    }

    $q = array_filter($q, static function ($v) {
        return $v !== '' && $v !== null;
    });

    return 'admin_kamar.php' . ($q ? '?' . http_build_query($q) : '');
}

function kamar_filter(array $get): array
{
    $sortOk = ['nomor_asc', 'harga_asc', 'harga_desc', 'kapasitas_desc', 'terbaru'];
    $sort   = kamar_str($get['sort'] ?? '');
    $status = kamar_str($get['status'] ?? '');

    return [
        'q'      => kamar_str($get['q'] ?? ''),
        'tipe'   => kamar_str($get['tipe'] ?? ''),
        'status' => in_array($status, KAMAR_STATUS, true) ? $status : '',
        'sort'   => in_array($sort, $sortOk, true) ? $sort : 'nomor_asc',
        'page'   => max(1, (int)kamar_str($get['page'] ?? '1')),
        'arsip'  => !empty($get['arsip']),
    ];
}

/** @return array{0: string[], 1: ?array} [daftarError, dataOffline] */
function kamar_validate_offline(array $in, int $kapasitas): array
{
    $errors   = [];
    $nama     = kamar_str($in['off_nama'] ?? '');
    $wa       = preg_replace('/[\s\-]/', '', kamar_str($in['off_whatsapp'] ?? ''));
    $tamuRaw  = kamar_str($in['off_tamu'] ?? '');
    $tamu     = $tamuRaw === '' ? 1 : filter_var($tamuRaw, FILTER_VALIDATE_INT);
    $masuk    = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', kamar_str($in['off_checkin'] ?? ''));
    $keluar   = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', kamar_str($in['off_checkout'] ?? ''));

    if (text_length($nama) > 100) {
        $errors[] = 'Nama tamu maksimal 100 karakter.';
    }
    if ($wa !== '' && !preg_match('/^\+?\d{9,15}$/', $wa)) {
        $errors[] = 'Nomor WhatsApp tamu tidak valid (9-15 digit), atau kosongkan saja.';
    }
    if ($tamu === false || $tamu < 1 || ($kapasitas > 0 && $tamu > $kapasitas)) {
        $errors[] = 'Jumlah tamu harus 1 sampai ' . max(1, $kapasitas) . ' orang.';
    }
    if (!$masuk) {
        $errors[] = 'Tanggal dan jam check-in wajib diisi.';
    }
    if (!$keluar) {
        $errors[] = 'Tanggal dan jam check-out wajib diisi.';
    }
    if ($masuk && $keluar && $keluar <= $masuk) {
        $errors[] = 'Waktu check-out harus setelah waktu check-in.';
    }
    if ($masuk && $keluar && ($keluar->getTimestamp() - $masuk->getTimestamp()) > 90 * 86400) {
        $errors[] = 'Rentang menginap maksimal 90 hari.';
    }
    if ($errors) {
        return [$errors, null];
    }

    if ($wa !== '') {
        $wa = ltrim($wa, '+');
        if (strpos($wa, '0') === 0) {
            $wa = '62' . substr($wa, 1);
        } elseif (strpos($wa, '62') !== 0) {
            $wa = '62' . $wa;
        }
    }

    return [[], [
        'nama'     => $nama !== '' ? $nama : 'Tamu Offline',
        'whatsapp' => $wa !== '' ? $wa : '-',
        'tamu'     => (int)$tamu,
        'checkin'  => $masuk,
        'checkout' => $keluar,
    ]];
}

function kamar_foto_dir(): string
{
    return dirname(__DIR__) . '/public/uploads/kamar';
}

function kamar_simpan_foto(array $file): ?string
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException('Ukuran foto terlalu besar (maksimal 2 MB).');
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
        throw new InvalidArgumentException('Upload foto gagal. Silakan coba lagi.');
    }
    if ((int)$file['size'] > KAMAR_FOTO_MAKS) {
        throw new InvalidArgumentException('Ukuran foto terlalu besar (maksimal 2 MB).');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string)$file['tmp_name']);
    $ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if ($ext === null || @getimagesize((string)$file['tmp_name']) === false) {
        throw new InvalidArgumentException('Format foto harus JPG, PNG, atau WEBP.');
    }

    $dir = kamar_foto_dir();
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        throw new RuntimeException('Folder upload foto kamar tidak bisa dibuat.');
    }

    $nama = 'kamar-' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file((string)$file['tmp_name'], $dir . '/' . $nama)) {
        throw new RuntimeException('Gagal menyimpan foto kamar.');
    }

    return '/uploads/kamar/' . $nama;
}

function kamar_hapus_file(?string $url): void
{
    if ($url === null || strpos($url, '/uploads/kamar/') !== 0) {
        return;
    }
    $path = kamar_foto_dir() . '/' . basename($url);
    if (is_file($path)) {
        @unlink($path);
    }
}

const KAMAR_FOTO_MAKS_JUMLAH = 10;

/** Simpan banyak file sekaligus. Return: [['url' => ..., 'label' => ...], ...] */
function kamar_simpan_foto_banyak(array $files, array $labels): array
{
    $hasil = [];
    $n = is_array($files['name'] ?? null) ? count($files['name']) : 0;
    try {
        for ($i = 0; $i < $n; $i++) {
            $url = kamar_simpan_foto([
                'name'     => $files['name'][$i],
                'type'     => $files['type'][$i],
                'tmp_name' => $files['tmp_name'][$i],
                'error'    => $files['error'][$i],
                'size'     => $files['size'][$i],
            ]);
            if ($url !== null) {
                $hasil[] = ['url' => $url, 'label' => mb_substr(kamar_str($labels[$i] ?? ''), 0, 50)];
            }
        }
    } catch (Throwable $e) {
        foreach ($hasil as $f) {
            kamar_hapus_file($f['url']);
        }
        throw $e;
    }
    return $hasil;
}

function kamar_xlsx_kolom(int $i): string
{
    $huruf = '';
    $n = $i + 1;
    while ($n > 0) {
        $m = ($n - 1) % 26;
        $huruf = chr(65 + $m) . $huruf;
        $n = intdiv($n - 1, 26);
    }
    return $huruf;
}

function kamar_xml(string $teks): string
{
    $teks = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $teks) ?? '';
    return htmlspecialchars($teks, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function kamar_xlsx_sheet(array $rows, array $lebar, bool $bekukanBaris1): string
{
    $xml  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
    if ($bekukanBaris1) {
        $xml .= '<sheetViews><sheetView workbookViewId="0">'
              . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
              . '<selection pane="bottomLeft"/></sheetView></sheetViews>';
    }
    $xml .= '<cols>';
    foreach ($lebar as $i => $w) {
        $n = $i + 1;
        $xml .= '<col min="' . $n . '" max="' . $n . '" width="' . $w . '" customWidth="1"/>';
    }
    $xml .= '</cols><sheetData>';

    $kolomTerjauh = 0;
    foreach ($rows as $r => $sel) {
        $xml .= '<row r="' . ($r + 1) . '">';
        foreach ($sel as $c => $cell) {
            $nilai = $cell;
            $gaya  = 0;
            if (is_array($cell)) {
                $nilai = $cell[0];
                $gaya  = (int)$cell[1];
            }
            $kolomTerjauh = max($kolomTerjauh, $c + 1);
            $ref   = kamar_xlsx_kolom((int)$c) . ($r + 1);
            $atrS  = $gaya > 0 ? ' s="' . $gaya . '"' : '';
            if ($nilai === null || $nilai === '') {
                if ($gaya > 0) {
                    $xml .= '<c r="' . $ref . '"' . $atrS . '/>';
                }
            } elseif (is_int($nilai) || is_float($nilai)) {
                $xml .= '<c r="' . $ref . '"' . $atrS . '><v>' . $nilai . '</v></c>';
            } else {
                $xml .= '<c r="' . $ref . '"' . $atrS . ' t="inlineStr"><is><t xml:space="preserve">'
                      . kamar_xml((string)$nilai) . '</t></is></c>';
            }
        }
        $xml .= '</row>';
    }
    $xml .= '</sheetData>';

    if ($bekukanBaris1 && count($rows) > 1 && $kolomTerjauh > 0) {
        $xml .= '<autoFilter ref="A1:' . kamar_xlsx_kolom($kolomTerjauh - 1) . count($rows) . '"/>';
    }
    $xml .= '</worksheet>';

    return $xml;
}

/**
 * @param array<int, array{nama: string, rows: array, lebar: array, bekukan: bool}> $sheets
 */
function kamar_xlsx_bangun(array $sheets): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'kamar');
    if ($tmp === false) {
        throw new RuntimeException('Tidak bisa membuat berkas sementara.');
    }

    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($tmp);
        throw new RuntimeException('Tidak bisa membuat berkas Excel.');
    }

    $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $ns   = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $nsR  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $nsRel = 'http://schemas.openxmlformats.org/package/2006/relationships';

    $tipe = $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
          . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
          . '<Default Extension="xml" ContentType="application/xml"/>'
          . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
          . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    $sheetXml = '';
    $wbRel = '';
    foreach ($sheets as $i => $s) {
        $n = $i + 1;
        $tipe .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $sheetXml .= '<sheet name="' . kamar_xml($s['nama']) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $wbRel .= '<Relationship Id="rId' . $n . '" Type="' . $nsR . '/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        $zip->addFromString('xl/worksheets/sheet' . $n . '.xml', kamar_xlsx_sheet($s['rows'], $s['lebar'], $s['bekukan']));
    }
    $tipe .= '</Types>';
    $wbRel .= '<Relationship Id="rId' . (count($sheets) + 1) . '" Type="' . $nsR . '/styles" Target="styles.xml"/>';

    $styles = $head . '<styleSheet xmlns="' . $ns . '">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="&quot;Rp&quot; #,##0"/></numFmts>'
        . '<fonts count="3">'
        . '<font><sz val="11"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="3">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFA0522D"/><bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="5">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="2" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
        . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>';

    $zip->addFromString('[Content_Types].xml', $tipe);
    $zip->addFromString('_rels/.rels', $head . '<Relationships xmlns="' . $nsRel . '">'
        . '<Relationship Id="rId1" Type="' . $nsR . '/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', $head . '<workbook xmlns="' . $ns . '" xmlns:r="' . $nsR . '"><sheets>'
        . $sheetXml . '</sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', $head . '<Relationships xmlns="' . $nsRel . '">' . $wbRel . '</Relationships>');
    $zip->addFromString('xl/styles.xml', $styles);

    if (!$zip->close()) {
        @unlink($tmp);
        throw new RuntimeException('Gagal menyelesaikan berkas Excel.');
    }

    $isi = file_get_contents($tmp);
    @unlink($tmp);
    if ($isi === false) {
        throw new RuntimeException('Gagal membaca berkas Excel.');
    }

    return $isi;
}

function kamar_kirim_laporan(PDO $pdo, string $format): void
{
    $data    = kamar_laporan_data($pdo);
    $stempel = date('Ymd-His');

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    if ($format !== 'csv' && class_exists('ZipArchive')) {
        $isi = kamar_xlsx_bangun([
            ['nama' => 'Daftar Kamar', 'rows' => $data['daftar'],
             'lebar' => [5, 14, 26, 8, 16, 18, 14, 34, 28, 60, 18], 'bekukan' => true],
            ['nama' => 'Ringkasan', 'rows' => $data['ringkasan'],
             'lebar' => [30, 24], 'bekukan' => false],
        ]);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="laporan-kamar-' . $stempel . '.xlsx"');
        header('Content-Length: ' . strlen($isi));
        header('Cache-Control: no-store');
        echo $isi;
        exit;
    }

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="laporan-kamar-' . $stempel . '.csv"');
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