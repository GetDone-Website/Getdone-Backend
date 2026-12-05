<?php
namespace App\Services\Google;

use App\Models\GoogleAccount;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Klien HTTP tipis untuk OAuth dan Google Calendar REST API (tanpa paket tambahan).
 * Mengurus penyegaran token, percobaan ulang untuk kuota/gangguan sementara, dan penandaan "perlu hubungkan ulang".
 */
class GoogleClient
{
    public const REQUIRED_SCOPE = 'https://www.googleapis.com/auth/calendar.app.created';
    public const READ_SCOPE = 'https://www.googleapis.com/auth/calendar.events.readonly';
    public const SCOPES = ['openid', 'email', self::REQUIRED_SCOPE, self::READ_SCOPE];
    public const AUTH_SCOPES = ['openid', 'email', 'profile'];

    private const AUTH = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN = 'https://oauth2.googleapis.com/token';
    private const REVOKE = 'https://oauth2.googleapis.com/revoke';
    private const USERINFO = 'https://openidconnect.googleapis.com/v1/userinfo';
    private const API = 'https://www.googleapis.com/calendar/v3';

    public function configured(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    public function authUrl(string $state, ?array $scopes = null, string $prompt = 'consent'): string
    {
        $params = [
            'client_id' => config('services.google.client_id'),
            'redirect_uri' => config('services.google.redirect'),
            'response_type' => 'code',
            'scope' => implode(' ', $scopes ?? self::SCOPES),
            'include_granted_scopes' => 'true',
            'state' => $state,
        ];
        if ($scopes === null) {
            $params['access_type'] = 'offline'; // agar Google mengembalikan refresh token untuk sinkronisasi kalender
        }
        if ($prompt !== '') {
            $params['prompt'] = $prompt;
        }
        return self::AUTH . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string,mixed> */
    public function exchangeCode(string $code): array
    {
        $res = Http::asForm()->acceptJson()->timeout(15)->post(self::TOKEN, [
            'code' => $code,
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'redirect_uri' => config('services.google.redirect'),
            'grant_type' => 'authorization_code',
        ]);
        if (! $res->successful()) throw new GoogleApiException('Gagal menukar kode otorisasi Google.', $res->status(), $res->json('error'));
        return $res->json();
    }

    /** @return array<string,mixed> */
    public function userInfo(string $accessToken): array
    {
        $res = Http::withToken($accessToken)->acceptJson()->timeout(15)->get(self::USERINFO);
        if (! $res->successful()) throw new GoogleApiException('Gagal membaca profil Google.', $res->status());
        return $res->json();
    }

    public function revoke(string $token): void
    {
        try { Http::asForm()->timeout(10)->post(self::REVOKE, ['token' => $token]); } catch (\Throwable) { /* pencabutan hanya upaya terbaik */ }
    }

    /**
     * Panggilan Calendar API terautentikasi untuk sebuah akun.
     * @param bool $quick true = tanpa percobaan ulang dan timeout pendek (dipakai saat menyimpan tugas agar API GetDone tidak tertahan Google)
     */
    public function call(GoogleAccount $account, string $method, string $path, array $query = [], ?array $json = null, bool $quick = false): Response
    {
        try {
            if (! $account->token_expires_at || $account->token_expires_at->lte(now()->addSeconds(60))) $this->refresh($account);
            $response = $this->send($account, $method, $path, $query, $json, $quick);
            if ($response->status() === 401) {
                $this->refresh($account);
                $response = $this->send($account, $method, $path, $query, $json, $quick);
                if ($response->status() === 401) {
                    $this->markReauth($account, 'Google menolak token akses.');
                    throw new GoogleReauthRequired();
                }
            }
            return $response;
        } catch (DecryptException) {
            $this->markReauth($account, 'Izin Google perlu diperbarui.');
            throw new GoogleReauthRequired();
        }
    }

    /** Memastikan respons sukses; selain itu melempar GoogleApiException berisi alasan dari Google. */
    public function expect(Response $response, array $ok = [200, 201, 204]): Response
    {
        if (in_array($response->status(), $ok, true)) return $response;
        $reason = $response->json('error.errors.0.reason') ?? $response->json('error.status');
        $message = $response->json('error.message') ?: 'Permintaan ke Google Calendar gagal.';
        throw new GoogleApiException($message, $response->status(), is_string($reason) ? $reason : null);
    }

    private function send(GoogleAccount $account, string $method, string $path, array $query, ?array $json, bool $quick): Response
    {
        $request = Http::withToken($account->access_token)->acceptJson();
        if ($quick) {
            $request = $request->connectTimeout(3)->timeout(6);
        } else {
            $request = $request->connectTimeout(5)->timeout(20)->retry(3, (int) config('services.google.retry_ms', 500), function ($e) {
                if ($e instanceof ConnectionException) return true;
                if (! $e instanceof RequestException) return false;
                $status = $e->response->status();
                return in_array($status, [429, 500, 502, 503, 504], true)
                    || ($status === 403 && str_contains($e->response->body(), 'ateLimitExceeded'));
            }, throw: false);
        }
        $options = [];
        if ($query) $options['query'] = $query;
        if ($json !== null) $options['json'] = $json;
        try {
            return $request->send($method, self::API . $path, $options);
        } catch (ConnectionException $e) {
            throw new GoogleApiException('Tidak dapat menghubungi Google. Periksa koneksi internet.', 0, 'connection');
        }
    }

    /** Menukar refresh token dengan access token baru. */
    public function refresh(GoogleAccount $account): void
    {
        if (! $account->refresh_token) {
            $this->markReauth($account, 'Refresh token tidak tersedia.');
            throw new GoogleReauthRequired();
        }
        try {
            $res = Http::asForm()->acceptJson()->timeout(15)->post(self::TOKEN, [
                'client_id' => config('services.google.client_id'),
                'client_secret' => config('services.google.client_secret'),
                'refresh_token' => $account->refresh_token,
                'grant_type' => 'refresh_token',
            ]);
        } catch (ConnectionException $e) {
            throw new GoogleApiException('Tidak dapat menghubungi Google. Periksa koneksi internet.', 0, 'connection');
        }
        if ($res->successful() && $res->json('access_token')) {
            $account->forceFill([
                'access_token' => $res->json('access_token'),
                'token_expires_at' => now()->addSeconds((int) ($res->json('expires_in') ?: 3600)),
                'status' => 'connected',
                'last_error' => null,
            ])->save();
            return;
        }
        if (in_array($res->json('error'), ['invalid_grant', 'invalid_client', 'unauthorized_client'], true)) {
            $this->markReauth($account, 'Koneksi Google berakhir (token dicabut atau kedaluwarsa).');
            throw new GoogleReauthRequired();
        }
        throw new GoogleApiException('Gagal memperbarui token Google.', $res->status(), $res->json('error'));
    }

    public function markReauth(GoogleAccount $account, string $message): void
    {
        DB::table($account->getTable())
            ->where('id', $account->getKey())
            ->update(['status' => 'needs_reauth', 'last_error' => $message, 'updated_at' => now()]);
    }
}
