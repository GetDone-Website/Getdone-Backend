<?php
namespace App\Services\Google;

/** Kegagalan panggilan ke Google (jaringan, kuota, API belum diaktifkan, dll). */
class GoogleApiException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 0, public readonly ?string $reason = null)
    {
        parent::__construct($message);
    }
}
