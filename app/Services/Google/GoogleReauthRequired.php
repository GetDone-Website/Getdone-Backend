<?php
namespace App\Services\Google;

/** Token Google tidak berlaku lagi (dicabut/kedaluwarsa, mis. batas 7 hari mode Testing): pengguna harus menghubungkan ulang. */
class GoogleReauthRequired extends \RuntimeException
{
    public function __construct(string $message = 'Koneksi Google berakhir. Hubungkan ulang akun Google di halaman Profil.')
    {
        parent::__construct($message);
    }
}
