<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Akun Google yang tertaut ke pengguna. Hanya diisi dari kode server (tidak pernah dari input request). */
class GoogleAccount extends Model
{
    use HasUuids;
    protected $table = 'getdone_google_accounts';
    protected $guarded = [];
    protected $hidden = ['access_token', 'refresh_token', 'sync_token'];
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'sync_course_schedules' => 'boolean',
        ];
    }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function needsReauth(): bool { return $this->status === 'needs_reauth'; }
    public function hasScope(string $scope): bool { return in_array($scope, preg_split('/\s+/', (string) $this->scopes, -1, PREG_SPLIT_NO_EMPTY), true); }
}
