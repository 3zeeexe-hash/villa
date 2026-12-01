<?php
require_once __DIR__ . '/../app/public_helpers.php';

$pdo = db();
expire_keeps($pdo);
$roomId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$room = kamar_by_id($pdo, (int)($roomId ?: 0));
$availabilityCheck = ($_GET['availability'] ?? '') === '1';
if (!$room) {
    if ($availabilityCheck) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['available' => false]);
        exit;
    }
    http_response_code(404);
    $room = null;
    $pageTitle = 'Kamar tidak ditemukan';
    require_once __DIR__ . '/../app/views/layouts/header.php';
    echo '<main class="container py-5"><div class="alert alert-warning">Kamar tidak ditemukan.</div><a href="beranda.php">Kembali ke katalog</a></main>';
    require_once __DIR__ . '/../app/views/layouts/footer.php';
    exit;
}

if ($availabilityCheck) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    $checkin = booking_datetime(trim((string)($_GET['checkin'] ?? '')));
    $duration = filter_var($_GET['durasi'] ?? null, FILTER_VALIDATE_INT);
    $available = false;

    if (
        $room['status'] === 'Tersedia'
        && $checkin
        && $checkin > new DateTimeImmutable('now')
        && $duration
        && valid_duration_hours((int)$duration)
    ) {
        $checkout = $checkin->modify('+' . (int)$duration . ' hours');
        $available = kamar_tersedia_pada($pdo, (int)$room['id'], $checkin, $checkout);
    }

    echo json_encode(['available' => $available]);
    exit;
}

$room['galeri'] = kamar_galeri($pdo, (int)$room['id']);

$checkinInput = trim((string)($_GET['checkin'] ?? ''));
$checkin = booking_datetime($checkinInput);
$duration = filter_input(INPUT_GET, 'durasi', FILTER_VALIDATE_INT) ?: 24;
$duration = valid_duration_hours((int)$duration) ? (int)$duration : 24;
$checkout = $checkin ? $checkin->modify('+' . $duration . ' hours') : null;
$available = $room['status'] === 'Tersedia';
if ($available && $checkin && $checkout) {
    $available = kamar_tersedia_pada($pdo, (int)$room['id'], $checkin, $checkout);
}
$jadwalTerpesan = kamar_jadwal_terpesan($pdo, (int)$room['id']);
$packagePrices = short_package_prices($pdo);
$settings = get_public_settings($pdo);
$pageTitle = 'Kamar ' . $room['nomor_kamar'] . ' - ' . $room['tipe_kamar'];
require_once __DIR__ . '/../app/views/layouts/header.php';
require __DIR__ . '/../app/views/kamar/detail.php';
require_once __DIR__ . '/../app/views/layouts/footer.php';