<?php
namespace Tests\Support;

use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Google palsu yang menyimpan status (kalender, acara, versi) agar logika sinkronisasi dapat diuji tanpa jaringan. */
class FakeGoogle
{
    public array $events = [];     // calendarId => [eventId => event]
    public array $primary = [];    // eventId => event (kalender utama pengguna)
    public array $log = [];        // "METHOD host/path"
    public array $changes = [];    // versi => [calendarId, eventId]
    public int $seq = 0;
    public int $version = 0;
    public int $tokens = 0;
    public bool $calendarGone = false;
    public bool $refreshFails = false;
    public bool $expireSyncToken = false;
    public bool $failEvents = false;
    public bool $apiDisabled = false;
    public int $rateLimitOnce = 0;
    public ?string $refreshToken = 'refresh-1';
    public string $sub = 'google-sub-1';
    public string $email = 'mhs@gmail.com';
    public string $scope = 'openid email https://www.googleapis.com/auth/calendar.app.created https://www.googleapis.com/auth/calendar.events.readonly';

    public function install(): self
    {
        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => $this->handle($r));
        return $this;
    }

    public function count(string $needle): int
    {
        return count(array_filter($this->log, fn ($l) => str_contains($l, $needle)));
    }

    public function mark(): int { return count($this->log); }
    public function since(int $mark): array { return array_slice($this->log, $mark); }

    // ---- simulasi edit di sisi Google
    public function editInGoogle(string $cal, string $id, array $changes): void
    {
        $this->events[$cal][$id] = $this->stamp(array_replace_recursive($this->events[$cal][$id], $changes), $cal);
    }
    public function deleteInGoogle(string $cal, string $id): void
    {
        $this->events[$cal][$id] = $this->stamp(['id' => $id, 'status' => 'cancelled'], $cal);
    }
    public function createInGoogle(string $cal, array $event): string
    {
        $id = 'evt' . (++$this->seq);
        $this->events[$cal][$id] = $this->stamp($event + ['id' => $id, 'status' => 'confirmed'], $cal);
        return $id;
    }

    private function stamp(array $event, string $cal): array
    {
        $this->version++;
        $event['etag'] = '"v' . $this->version . '"';
        $event['updated'] = Carbon::now()->utc()->format('Y-m-d\TH:i:s.v\Z');
        $this->changes[$this->version] = [$cal, $event['id']];
        return $event;
    }

    private function json(array $body, int $status = 200)
    {
        return Http::response($body, $status);
    }

    private function handle(Request $r)
    {
        $host = parse_url($r->url(), PHP_URL_HOST);
        $path = parse_url($r->url(), PHP_URL_PATH);
        $this->log[] = $r->method() . ' ' . $host . $path;
        if ($host === 'oauth2.googleapis.com' && $path === '/token') return $this->token($r->data());
        if ($host === 'oauth2.googleapis.com' && $path === '/revoke') return Http::response('', 200);
        if ($host === 'openidconnect.googleapis.com') return $this->json(['sub' => $this->sub, 'email' => $this->email]);
        if ($host === 'www.googleapis.com' && str_starts_with($path, '/calendar/v3')) return $this->calendar($r, substr($path, strlen('/calendar/v3')));
        return $this->json(['error' => 'stray request ' . $r->url()], 599);
    }

    private function token(array $data)
    {
        if (($data['grant_type'] ?? '') === 'refresh_token') {
            if ($this->refreshFails) return $this->json(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400);
            return $this->json(['access_token' => 'access-r' . (++$this->tokens), 'expires_in' => 3600, 'token_type' => 'Bearer']);
        }
        $body = ['access_token' => 'access-' . (++$this->tokens), 'expires_in' => 3600, 'token_type' => 'Bearer', 'scope' => $this->scope];
        if ($this->refreshToken) $body['refresh_token'] = $this->refreshToken;
        return $this->json($body);
    }

    private function calendar(Request $r, string $sub)
    {
        $m = $r->method();
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        if ($this->apiDisabled) return $this->json(['error' => ['code' => 403, 'message' => 'Google Calendar API has not been used in project 1 before or it is disabled.', 'errors' => [['reason' => 'accessNotConfigured']]]], 403);

        if ($sub === '/calendars' && $m === 'POST') {
            $this->events['cal-1'] ??= [];
            return $this->json(['id' => 'cal-1', 'summary' => $r->data()['summary'] ?? '']);
        }
        if (preg_match('#^/calendars/([^/]+)$#', $sub, $mm)) {
            if ($m === 'GET') return $this->calendarGone ? $this->json(['error' => ['code' => 404, 'message' => 'Not Found']], 404) : $this->json(['id' => urldecode($mm[1])]);
            if ($m === 'DELETE') { unset($this->events[urldecode($mm[1])]); return Http::response('', 204); }
        }
        if (! preg_match('#^/calendars/([^/]+)/events(?:/([^/]+))?$#', $sub, $mm)) return $this->json(['error' => ['code' => 404]], 404);
        $cal = urldecode($mm[1]);
        $id = isset($mm[2]) ? urldecode($mm[2]) : null;

        if ($this->rateLimitOnce > 0 && $cal !== 'primary') {
            $this->rateLimitOnce--;
            return $this->json(['error' => ['code' => 429, 'message' => 'Rate limit exceeded', 'errors' => [['reason' => 'rateLimitExceeded']]]], 429);
        }
        if ($this->failEvents && $cal !== 'primary') return $this->json(['error' => ['code' => 500, 'message' => 'Backend Error']], 500);

        if ($cal === 'primary') {
            if ($id === null) return $this->json(['items' => array_values($this->primary)]);
            return isset($this->primary[$id]) ? $this->json($this->primary[$id]) : $this->json(['error' => ['code' => 404]], 404);
        }
        $store = $this->events[$cal] ?? [];
        if ($id === null && $m === 'POST') {
            $new = $r->data();
            $eid = 'evt' . (++$this->seq);
            $this->events[$cal][$eid] = $this->stamp($new + ['id' => $eid, 'status' => 'confirmed'], $cal);
            return $this->json($this->events[$cal][$eid]);
        }
        if ($id === null && $m === 'GET') {
            if (! empty($q['syncToken'])) {
                if ($this->expireSyncToken) { $this->expireSyncToken = false; return $this->json(['error' => ['code' => 410, 'message' => 'Sync token is no longer valid']], 410);
                }
                $since = (int) substr($q['syncToken'], 4);
                $ids = [];
                foreach ($this->changes as $ver => [$c, $eid]) if ($ver > $since && $c === $cal) $ids[$eid] = true;
                $items = array_values(array_intersect_key($store, $ids));
            } else {
                $items = array_values($store);
            }
            return $this->json(['items' => $items, 'nextSyncToken' => 'tok-' . $this->version]);
        }
        if ($m === 'PATCH') {
            if (! isset($store[$id]) || ($store[$id]['status'] ?? '') === 'cancelled') return $this->json(['error' => ['code' => 404]], 404);
            $this->events[$cal][$id] = $this->stamp(array_replace_recursive($store[$id], $r->data()), $cal);
            return $this->json($this->events[$cal][$id]);
        }
        if ($m === 'DELETE') {
            if (! isset($store[$id]) || ($store[$id]['status'] ?? '') === 'cancelled') return $this->json(['error' => ['code' => 410]], 410);
            $this->events[$cal][$id] = $this->stamp(['id' => $id, 'status' => 'cancelled'], $cal);
            return Http::response('', 204);
        }
        return $this->json(['error' => ['code' => 405]], 405);
    }
}
