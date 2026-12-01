<?php
declare(strict_types=1);

// public_helpers sudah memuat db(), session_start(), csrf, h(), redirect_to()
require_once __DIR__ . '/public_helpers.php';
require_once __DIR__ . '/models/AuthModel.php';

const LOGIN_MAKS_GAGAL   = 3;     
const LOGIN_KUNCI_MENIT  = 5;    
const SESI_IDLE_DETIK    = 1800;  
const SESI_INGAT_HARI    = 14;    

function login_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

function require_admin(): void
{
    if (empty($_SESSION['admin_id'])) {
        redirect_to('login.php');
    }

    $sekarang = time();
    $idle = $sekarang - (int)($_SESSION['admin_aktif'] ?? $sekarang);
    if (empty($_SESSION['admin_ingat']) && $idle > SESI_IDLE_DETIK) {
        $_SESSION = [];
        session_destroy();
        redirect_to('login.php?sesi=habis');
    }
    $_SESSION['admin_aktif'] = $sekarang;
}