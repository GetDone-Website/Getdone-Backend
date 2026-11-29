<?php
namespace App\Services\Google;

/** HTTP 410 dari Google: syncToken sudah tidak valid, perlu sinkronisasi penuh ulang. */
class GoogleSyncTokenExpired extends \RuntimeException {}
