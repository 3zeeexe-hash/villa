<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/models/FasilitasModel.php';
require_once __DIR__ . '/models/KamarModel.php';
require_once __DIR__ . '/models/ReservasiModel.php';
require_once __DIR__ . '/models/PembayaranModel.php';
require_once __DIR__ . '/models/PengaturanModel.php';
require_once __DIR__ . '/models/RefundModel.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.gc_maxlifetime', (string)(14 * 86400));
    session_set_cookie_params([
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
    ]);
    session_start();
}

const DURATION_PACKAGES  = [3, 6, 12, 24];
const MAX_BOOKING_NIGHTS = 30;

function valid_duration_hours(int $hours): bool
{
    if (in_array($hours, DURATION_PACKAGES, true)) {
        return true;
    }
    return $hours > 24 && $hours % 24 === 0 && $hours <= MAX_BOOKING_NIGHTS * 24;
}

function booking_total(float $nightRate, int $hours, array $shortPrices): float
{
    if ($hours >= 24) {
        return intdiv($hours, 24) * $nightRate;
    }
    if (!isset($shortPrices[$hours])) {
        throw new DomainException('Harga untuk durasi ini belum diatur. Silakan hubungi pengelola.');
    }
    return $shortPrices[$hours];
}

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function text_length(string $value): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }
    $length = preg_match_all('/./us', $value);
    return $length === false ? PHP_INT_MAX : $length;
}

/**
 * Foto sampul kamar: foto_url di database, atau foto pertama di public/uploads/kamar/<nomor_kamar>/.
 * Mengembalikan jalur relatif terhadap folder public, atau '' bila belum ada foto.
 */
function room_cover_url(array $room): string
{
    $public = dirname(__DIR__) . '/public';
    $foto   = (string)($room['foto_url'] ?? '');
    if ($foto !== '' && is_file($public . $foto)) {
        return ltrim($foto, '/');
    }

    $folder = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($room['nomor_kamar'] ?? ''));
    $dir    = $public . '/uploads/kamar/' . $folder;

    if ($folder !== '' && is_dir($dir)) {
        $files = scandir($dir) ?: [];
        natcasesort($files);

        foreach ($files as $f) {
            if (preg_match('/\.(jpe?g|png|webp)$/i', $f)) {
                return 'uploads/kamar/' . $folder . '/' . rawurlencode($f);
            }
        }
    }

    return '';
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verify_csrf(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        http_response_code(400);
        exit('Permintaan tidak valid. Muat ulang halaman, lalu coba kembali.');
    }
}

function public_error(string $message): void
{
    $_SESSION['public_error'] = $message;
}

function take_public_error(): ?string
{
    $message = $_SESSION['public_error'] ?? null;
    unset($_SESSION['public_error']);
    return is_string($message) ? $message : null;
}

function redirect_to(string $url): void
{
    header('Location: ' . $url, true, 303);
    exit;
}

/**
 * Pengaturan villa untuk tampilan (di-cache per permintaan).
 * Dipakai header, footer, beranda, dll agar nama/kontak selalu mengikuti Pengaturan Sistem.
 */
function site_settings(): array
{
    static $cache = null;

    if ($cache === null) {
        try {
            $cache = get_public_settings(db());
        } catch (Throwable $e) {
            $cache = ['nama_properti' => 'Villa D-R Jionsi', 'batas_refund_hari_sebelum' => 1];
        }
    }
    return $cache;
}

function profile_photo_url(): string
{
    $projectDir = dirname(__DIR__);
    $fallback = 'uploads/kamar/kamar-3705b736221bcd06.jpg';
    $metadataPath = $projectDir . '/storage/profil-villa.json';

    if (is_file($metadataPath)) {
        $metadata = json_decode((string)file_get_contents($metadataPath), true);
        $filename = is_array($metadata) ? (string)($metadata['file'] ?? '') : '';
        if (preg_match('/^profil-[a-f0-9]{16}\.(jpg|png|webp)$/', $filename)) {
            $candidate = 'uploads/profil-villa/' . $filename;
            if (is_file($projectDir . '/public/' . $candidate)) {
                return $candidate;
            }
        }
    }

    if (is_file($projectDir . '/public/' . $fallback)) {
        return $fallback;
    }

    return 'assets/img/logo dr-jionsi.jpeg';
}

const HERO_MIN_PHOTOS = 4;
const HERO_MAX_PHOTOS = 6;

function home_hero_photo_urls(): array
{
    $projectDir = dirname(__DIR__);
    $metadataPath = $projectDir . '/storage/hero-beranda.json';

    if (is_file($metadataPath)) {
        $metadata = json_decode((string)file_get_contents($metadataPath), true);
        $filenames = is_array($metadata) ? ($metadata['files'] ?? [$metadata['file'] ?? '']) : [];
        $photos = [];
        foreach ((array)$filenames as $filename) {
            if (is_string($filename) && preg_match('/^hero-[a-f0-9]{16}\.(jpg|png|webp)$/', $filename)) {
                $candidate = 'uploads/hero-beranda/' . $filename;
                if (is_file($projectDir . '/public/' . $candidate)) {
                    $photos[] = $candidate;
                }
            }
        }
        if ($photos) {
            return array_slice($photos, 0, HERO_MAX_PHOTOS);
        }
    }

    return [profile_photo_url()];
}

/** True bila foto hero memang diunggah admin (bukan cadangan foto profil). */
function hero_photos_configured(): bool
{
    $metadataPath = dirname(__DIR__) . '/storage/hero-beranda.json';
    if (!is_file($metadataPath)) {
        return false;
    }
    $metadata = json_decode((string)file_get_contents($metadataPath), true);
    $filenames = is_array($metadata) ? ($metadata['files'] ?? [$metadata['file'] ?? '']) : [];
    foreach ((array)$filenames as $filename) {
        if (is_string($filename) && preg_match('/^hero-[a-f0-9]{16}\.(jpg|png|webp)$/', $filename)
            && is_file(dirname(__DIR__) . '/public/uploads/hero-beranda/' . $filename)) {
            return true;
        }
    }
    return false;
}

function home_hero_photo_url(): string
{
    return home_hero_photo_urls()[0];
}

function villa_name(): string
{
    $nama = trim((string)(site_settings()['nama_properti'] ?? ''));
    return $nama !== '' ? $nama : 'Villa D-R Jionsi';
}

/** Nama singkat untuk navbar/sidebar: "Villa D-R Jionsi" -> "D-R Jionsi". */
function villa_brand(): string
{
    $short = trim(preg_replace('/^villa\s+/i', '', villa_name()));
    return $short !== '' ? $short : villa_name();
}

function villa_setting(string $key, string $fallback = ''): string
{
    $v = trim((string)(site_settings()[$key] ?? ''));
    return $v !== '' ? $v : $fallback;
}

function current_public_booking(PDO $pdo): ?array
{
    $id = (int)($_SESSION['public_booking_id'] ?? 0);
    return $id > 0 ? booking_by_id($pdo, $id) : null;
}

function set_public_booking(int $id): void
{
    session_regenerate_id(true);
    $_SESSION['public_booking_id'] = $id;
    $_SESSION['authorized_booking_id'] = $id;
}

function require_public_booking(PDO $pdo): array
{
    $booking = current_public_booking($pdo);

    if (!$booking) {
        public_error('Sesi reservasi tidak ditemukan. Silakan mulai pemesanan dari katalog kamar.');
        redirect_to('beranda.php');
    }

    return $booking;
}

function booking_datetime(string $value): ?DateTimeImmutable
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
    $errors = DateTimeImmutable::getLastErrors();

    if (
        !$date ||
        ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) ||
        $date->format('Y-m-d\TH:i') !== $value
    ) {
        return null;
    }

    return $date;
}

function refund_deadline(array $booking, array $settings): DateTimeImmutable
{
    $days = max(0, (int)$settings['batas_refund_hari_sebelum']);
    $deadline = (new DateTimeImmutable((string)$booking['created_at']))->modify('+' . $days . ' days');
    $checkin  = new DateTimeImmutable((string)$booking['waktu_checkin']);

    return $deadline < $checkin ? $deadline : $checkin;
}

/** Daftar bank dan dompet digital yang bisa dipilih tamu sebagai tujuan refund. */
function refund_bank_options(): array
{
    return [
        'BCA', 'BRI', 'BNI', 'Mandiri', 'BSI', 'CIMB Niaga', 'Permata', 'Danamon', 'BTN',
        'SeaBank', 'Bank Jago', 'Jenius (BTPN)', 'DANA', 'OVO', 'GoPay', 'ShopeePay', 'Lainnya',
    ];
}
