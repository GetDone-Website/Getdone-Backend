<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class GoogleEventLink extends Model
{
    use HasUuids;
    protected $table = 'getdone_google_event_links';
    protected $guarded = [];
    protected function casts(): array { return ['google_updated_at' => 'datetime', 'synced_at' => 'datetime']; }
}
