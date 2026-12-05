<?php
namespace App\Http\Controllers\Api;

use App\Models\GoogleAccount;
use App\Models\User;
use App\Services\Google\GoogleApiException;
use App\Services\Google\GoogleCalendarSync;
use App\Services\Google\GoogleClient;
use App\Services\Google\GoogleReauthRequired;
use Carbon\Carbon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Menghubungkan akun Google (hanya dari halaman Profil), sinkronisasi, impor, dan putus koneksi. */
class GoogleController extends ApiController
{
    private const STATE_TTL = 600;

    public function __construct(private GoogleClient $client, private GoogleCalendarSync $sync) {}

    private function fail(string $message, int $status, string $code): JsonResponse
    {
        return response()->json(['success' => false, 'code' => $code, 'message' => $message], $status);
    }

    private function account(Request $request): ?GoogleAccount { return $request->user()->googleAccount; }

    /** Menjalankan aksi Google dan memetakan galat umum ke respons yang jelas bagi UI. */
    private function guard(callable $action): JsonResponse
    {
        try { return $action(); }
        catch (GoogleReauthRequired $e) { return $this->fail($e->getMessage(), 409, 'google_reauth'); }
        catch (GoogleApiException $e) {
            $msg = $e->reason === 'accessNotConfigured'
                ? 'Google Calendar API belum diaktifkan di proyek Google Cloud Anda.'
                : ($e->reason === 'connection' ? $e->getMessage() : 'Google Calendar sedang bermasalah. Coba lagi sebentar.');
            return $this->fail($msg, 502, $e->reason === 'accessNotConfigured' ? 'google_api_disabled' : 'google_error');
        }
    }

    public function status(Request $request)
    {
        $a = $this->account($request);
        if ($a && ! $a->needsReauth()) {
            try {
                $a->access_token;
                $a->refresh_token;
            } catch (DecryptException) {
                $this->client->markReauth($a, 'Izin Google perlu diperbarui.');
                $a->setAttribute('status', 'needs_reauth');
            }
        }

        return $this->ok([
            'configured' => $this->client->configured(),
            'connected' => (bool) $a,
            'needs_reauth' => $a?->needsReauth() ?? false,
            'email' => $a?->google_email,
            'schedule_sync_enabled' => (bool) $a?->sync_course_schedules,
            'calendar_ready' => (bool) $a?->calendar_id,
            'can_import' => $a?->hasScope(GoogleClient::READ_SCOPE) ?? false,
            'last_synced_at' => $a?->last_synced_at?->toIso8601String(),
            'last_error' => $a?->last_error,
            'redirect_uri' => config('services.google.redirect'),
        ]);
    }

    /** URL otorisasi Google. `state` terenkripsi, berkedaluwarsa 10 menit, dan terikat ke pengguna yang login (mencegah salah-tautan/CSRF). */
    public function authUrl(Request $request)
    {
        if (! $this->client->configured()) {
            return $this->fail('Google belum dikonfigurasi di server (isi GOOGLE_CLIENT_ID dan GOOGLE_CLIENT_SECRET di .env).', 409, 'google_not_configured');
        }
        $state = Crypt::encryptString(json_encode(['u' => $request->user()->id, 'exp' => time() + self::STATE_TTL, 'n' => Str::random(16)]));
        return $this->ok(['url' => $this->client->authUrl($state)]);
    }

    /** URL otorisasi Google untuk Login / Register publik (tanpa harus login dulu). */
    public function authRedirect(Request $request): RedirectResponse|JsonResponse
    {
        if (! $this->client->configured()) {
            if ($request->expectsJson()) {
                return $this->fail('Google belum dikonfigurasi di server (isi GOOGLE_CLIENT_ID dan GOOGLE_CLIENT_SECRET di .env).', 409, 'google_not_configured');
            }
            return redirect()->away(config('services.google.frontend_url') . '/login?google_error=not_configured');
        }
        $state = Crypt::encryptString(json_encode([
            'mode' => 'auth',
            'exp' => time() + self::STATE_TTL,
            'n' => Str::random(16),
        ]));
        return redirect()->away($this->client->authUrl($state, GoogleClient::AUTH_SCOPES, 'select_account'));
    }

    /** Tujuan pengalihan dari Google. Rute publik: identitas/mode berasal dari `state` terenkripsi. */
    public function callback(Request $request): RedirectResponse
    {
        $back = fn (string $result, ?string $reason = null) => redirect()->away(
            config('services.google.frontend_url') . '/profile?' . http_build_query(array_filter(['google' => $result, 'reason' => $reason]))
        );
        $authBack = fn (array $params) => redirect()->away(
            config('services.google.frontend_url') . '/auth/google/callback#' . http_build_query($params)
        );

        try { $payload = json_decode(Crypt::decryptString((string) $request->query('state')), true); }
        catch (DecryptException) { return $back('error', 'invalid_state'); }
        if (! is_array($payload) || ($payload['exp'] ?? 0) < time()) return $back('error', 'invalid_state');

        if (($payload['mode'] ?? '') === 'auth') {
            if ($request->query('error')) {
                return $authBack(['error' => $request->query('error') === 'access_denied' ? 'denied' : 'google_error']);
            }
            $code = (string) $request->query('code');
            if ($code === '') return $authBack(['error' => 'google_error']);

            try {
                $tokens = $this->client->exchangeCode($code);
                $info = $this->client->userInfo($tokens['access_token']);
                $sub = (string) ($info['sub'] ?? '');
                $email = mb_strtolower(trim((string) ($info['email'] ?? '')));
                if ($sub === '' || $email === '') return $authBack(['error' => 'google_error']);

                $user = User::where('email', $email)->first()
                    ?? GoogleAccount::where('google_sub', $sub)->first()?->user;

                $isNewUser = false;
                if ($user) {
                    if (empty($user->avatar_url) && ! empty($info['picture'])) {
                        $user->forceFill(['avatar_url' => (string) $info['picture']])->save();
                    }
                } else {
                    $isNewUser = true;
                    $user = User::create([
                        'full_name' => trim((string) ($info['name'] ?? '')) ?: 'Mahasiswa GetDone',
                        'email' => $email,
                        'avatar_url' => ! empty($info['picture']) ? (string) $info['picture'] : null,
                        'password' => Str::random(32),
                    ]);
                }

                $needsOnboarding = empty($user->nim) || empty($user->onboarding_data);
                $token = $user->createToken('getdone-web')->plainTextToken;
                return $authBack([
                    'token' => $token,
                    'is_new_user' => $isNewUser ? '1' : '0',
                    'needs_onboarding' => $needsOnboarding ? '1' : '0',
                ]);
            } catch (GoogleApiException) {
                return $authBack(['error' => 'google_error']);
            }
        }

        if ($request->query('error')) return $back('error', $request->query('error') === 'access_denied' ? 'denied' : 'google_error');
        $user = User::find($payload['u'] ?? null);
        if (! $user) return $back('error', 'invalid_state');
        $code = (string) $request->query('code');
        if ($code === '') return $back('error', 'google_error');

        try {
            $tokens = $this->client->exchangeCode($code);
            $granted = preg_split('/\s+/', (string) ($tokens['scope'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
            if (! in_array(GoogleClient::REQUIRED_SCOPE, $granted, true)) return $back('error', 'scope_missing');
            $info = $this->client->userInfo($tokens['access_token']);
            $sub = (string) ($info['sub'] ?? '');
            if ($sub === '') return $back('error', 'google_error');
            if (GoogleAccount::where('google_sub', $sub)->where('user_id', '!=', $user->id)->exists()) return $back('error', 'already_linked');

            $existing = GoogleAccount::where('user_id', $user->id)->first();
            $existingRefresh = null;
            $invalidStoredToken = false;
            if ($existing) {
                try {
                    $existingRefresh = $existing->refresh_token;
                } catch (DecryptException) {
                    $invalidStoredToken = true;
                }
                try {
                    $existing->access_token;
                } catch (DecryptException) {
                    $invalidStoredToken = true;
                }
            }
            $refresh = $tokens['refresh_token'] ?? $existingRefresh;
            if (! $refresh) return $back('error', 'no_refresh');

            $accountData = [
                'google_sub' => $sub,
                'google_email' => $info['email'] ?? null,
                'access_token' => $tokens['access_token'],
                'refresh_token' => $refresh,
                'token_expires_at' => now()->addSeconds((int) ($tokens['expires_in'] ?? 3600)),
                'scopes' => implode(' ', $granted),
                'status' => 'connected',
                'last_error' => null,
            ];

            if ($existing && $invalidStoredToken) {
                DB::table($existing->getTable())->where('id', $existing->getKey())->update([
                    ...$accountData,
                    'access_token' => Crypt::encryptString($tokens['access_token']),
                    'refresh_token' => Crypt::encryptString($refresh),
                    'updated_at' => now(),
                ]);
                $account = GoogleAccount::findOrFail($existing->getKey());
            } else {
                $account = GoogleAccount::updateOrCreate(['user_id' => $user->id], $accountData);
            }
            $this->sync->ensureCalendar($account);
        } catch (GoogleApiException $e) {
            return $back('error', $e->reason === 'accessNotConfigured' ? 'api_disabled' : 'google_error');
        } catch (GoogleReauthRequired) {
            return $back('error', 'google_error');
        }
        return $back('connected');
    }

    /** Simpan pilihan sinkronisasi jadwal secara terpisah dari koneksi kalender dan sinkronisasi tugas. */
    public function updateCourseScheduleSync(Request $request)
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $a = $this->account($request);
        if (! $a) return $this->fail('Hubungkan Google Calendar terlebih dahulu.', 409, 'google_not_connected');
        if ($a->needsReauth()) return $this->fail('Koneksi Google berakhir. Hubungkan ulang akun Google.', 409, 'google_reauth');

        $a->forceFill(['sync_course_schedules' => (bool) $data['enabled']])->save();
        return $this->ok([
            'schedule_sync_enabled' => (bool) $a->sync_course_schedules,
        ], $a->sync_course_schedules ? 'Sinkronisasi jadwal diaktifkan.' : 'Sinkronisasi jadwal dijeda.');
    }

    /** Dorong satu batch jadwal; frontend mengulang selama masih ada jadwal tertunda. */
    public function syncCourseSchedules(Request $request)
    {
        $a = $this->account($request);
        if (! $a) return $this->fail('Hubungkan Google Calendar terlebih dahulu.', 409, 'google_not_connected');
        if ($a->needsReauth()) return $this->fail('Koneksi Google berakhir. Hubungkan ulang akun Google.', 409, 'google_reauth');
        if (! $a->sync_course_schedules) return $this->fail('Sinkronisasi jadwal kuliah belum diaktifkan.', 409, 'schedule_sync_disabled');

        return $this->guard(fn () => $this->ok($this->sync->syncCourseSchedules($a), 'Sinkronisasi jadwal kuliah selesai.'));
    }

    /** Satu putaran sinkronisasi (tarik perubahan lalu dorong tugas tertunda). Frontend mengulang selama `remaining` > 0. */
    public function syncNow(Request $request)
    {
        $a = $this->account($request);
        if (! $a) return $this->fail('Akun Google belum terhubung.', 409, 'google_not_connected');
        if ($a->needsReauth()) return $this->fail('Koneksi Google berakhir. Hubungkan ulang akun Google di halaman Profil.', 409, 'google_reauth');
        return $this->guard(fn () => $this->ok($this->sync->sync($a), 'Sinkronisasi selesai.'));
    }

    public function events(Request $request)
    {
        $a = $this->account($request);
        if (! $a) return $this->fail('Akun Google belum terhubung.', 409, 'google_not_connected');
        if ($a->needsReauth()) return $this->fail('Koneksi Google berakhir. Hubungkan ulang akun Google di halaman Profil.', 409, 'google_reauth');
        if (! $a->hasScope(GoogleClient::READ_SCOPE)) return $this->fail('Izin membaca acara Google belum diberikan. Hubungkan ulang dan centang semua izin.', 403, 'google_scope_missing');
        $data = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after:from']]);
        $from = Carbon::parse($data['from']); $to = Carbon::parse($data['to']);
        if ($from->diffInDays($to) > 62) return $this->fail('Rentang tanggal maksimal 62 hari.', 422, 'range_too_long');
        return $this->guard(fn () => $this->ok($this->sync->listPrimaryEvents($a, $from, $to)));
    }

    public function import(Request $request)
    {
        $a = $this->account($request);
        if (! $a) return $this->fail('Akun Google belum terhubung.', 409, 'google_not_connected');
        if ($a->needsReauth()) return $this->fail('Koneksi Google berakhir. Hubungkan ulang akun Google di halaman Profil.', 409, 'google_reauth');
        if (! $a->hasScope(GoogleClient::READ_SCOPE)) return $this->fail('Izin membaca acara Google belum diberikan. Hubungkan ulang dan centang semua izin.', 403, 'google_scope_missing');
        $data = $request->validate([
            'event_ids' => ['required', 'array', 'min:1', 'max:' . GoogleCalendarSync::IMPORT_MAX],
            'event_ids.*' => ['required', 'string', 'max:1024', 'regex:/^[A-Za-z0-9_\-]+$/'],
        ]);
        return $this->guard(function () use ($a, $data) {
            $result = $this->sync->importEvents($a, $data['event_ids']);
            return $this->ok(['created' => $result['created'], 'skipped' => $result['skipped']], count($result['created']) . ' tugas diimpor.', 201);
        });
    }

    public function disconnect(Request $request)
    {
        $a = $this->account($request);
        if ($a) $this->sync->disconnect($a, $request->boolean('remove_events'));
        return $this->ok(null, 'Koneksi Google diputus.');
    }
}
