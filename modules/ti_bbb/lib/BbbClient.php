<?php
declare(strict_types=1);

/**
 * modules/ti_bbb/lib/BbbClient.php — klient API BigBlueButton (create, join, getMeetingInfo).
 *
 * Każde wywołanie: {serwer}/bigbluebutton/api/{akcja}?{query}&checksum=sha256(akcja + query + sekret).
 * Adres serwera i sekret są w ustawieniach panelu dydaktyka (settings: ti_bbb_url, ti_bbb_secret).
 */
final class BbbClient
{
    private string $base;

    public function __construct(string $serverUrl, private string $secret, private int $timeout = 10)
    {
        $this->base = self::normalizeUrl($serverUrl);
    }

    /** https://bbb.example.org → https://bbb.example.org/bigbluebutton/api/ (akceptuje też adres z /bigbluebutton/ i /api). */
    public static function normalizeUrl(string $url): string
    {
        $url = rtrim(trim($url), '/');
        if ($url === '') return '';
        if (str_ends_with($url, '/bigbluebutton/api')) return $url . '/';
        if (str_ends_with($url, '/bigbluebutton')) return $url . '/api/';
        return $url . '/bigbluebutton/api/';
    }

    public function isConfigured(): bool
    {
        return $this->base !== '' && $this->secret !== '';
    }

    /** Podpisany adres wywołania API. */
    public function url(string $call, array $params = []): string
    {
        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $checksum = hash('sha256', $call . $query . $this->secret);
        return $this->base . $call . '?' . ($query !== '' ? $query . '&' : '') . 'checksum=' . $checksum;
    }

    /**
     * Tworzy pokój (wywołanie idempotentne: dla istniejącego meetingID BBB zwraca SUCCESS i ostrzeżenie duplicateWarning).
     * $opts: name, attendeePW, moderatorPW, welcome, logoutURL, record, duration, maxParticipants.
     */
    public function create(string $meetingId, array $opts): array
    {
        $params = ['meetingID' => $meetingId] + array_filter($opts, fn($v) => $v !== null && $v !== '');
        foreach ($params as $k => $v) if (is_bool($v)) $params[$k] = $v ? 'true' : 'false';
        return $this->call('create', $params);
    }

    /** Adres dołączenia (przekierowanie przeglądarki). Rola MODERATOR|VIEWER, hasło dla starszych serwerów (< 2.4). */
    public function joinUrl(string $meetingId, string $fullName, bool $moderator, string $password = '', string $userId = '', array $extra = []): string
    {
        $params = [
            'fullName'  => mb_substr($fullName, 0, 100),
            'meetingID' => $meetingId,
            'role'      => $moderator ? 'MODERATOR' : 'VIEWER',
            'redirect'  => 'true',
        ];
        if ($password !== '') $params['password'] = $password;
        if ($userId !== '')   $params['userID'] = $userId;
        return $this->url('join', $params + $extra);
    }

    /** Stan pokoju; ['returncode' => 'FAILED', 'messageKey' => 'notFound'] gdy pokój nie istnieje. */
    public function getMeetingInfo(string $meetingId): array
    {
        return $this->call('getMeetingInfo', ['meetingID' => $meetingId]);
    }

    public function isRunning(string $meetingId): bool
    {
        $r = $this->getMeetingInfo($meetingId);
        return ($r['returncode'] ?? '') === 'SUCCESS' && ($r['running'] ?? '') === 'true';
    }

    /** Test połączenia i sekretu: getMeetings wymaga poprawnej sumy kontrolnej (zły sekret = checksumError). */
    public function test(): array
    {
        $r = $this->call('getMeetings', []);
        if (($r['returncode'] ?? '') === 'SUCCESS') return ['ok' => true, 'msg' => 'Połączenie z BigBlueButton działa, sekret jest poprawny.'];
        return ['ok' => false, 'msg' => 'Serwer odpowiedział błędem: ' . ($r['messageKey'] ?? '') . ' ' . ($r['message'] ?? '')];
    }

    /**
     * Trwające spotkania z uczestnikami (getMeetings):
     * [['meetingID'=>…, 'running'=>bool, 'attendees'=>[['userID'=>…, 'fullName'=>…, 'role'=>'MODERATOR'|'VIEWER'], …]], …].
     */
    public function meetings(): array
    {
        if (!$this->isConfigured()) throw new RuntimeException('BigBlueButton nie jest skonfigurowany (adres serwera i sekret API).');
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($this->httpGet($this->url('getMeetings')), 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_use_internal_errors($prev);
        if ($xml === false || (string)$xml->returncode !== 'SUCCESS') throw new RuntimeException('getMeetings: ' . ($xml ? (string)$xml->messageKey : 'nieczytelna odpowiedź'));
        $out = [];
        foreach ($xml->meetings->meeting ?? [] as $m) {
            $att = [];
            foreach ($m->attendees->attendee ?? [] as $a) {
                $att[] = ['userID' => trim((string)$a->userID), 'fullName' => trim((string)$a->fullName), 'role' => (string)$a->role];
            }
            $out[] = ['meetingID' => (string)$m->meetingID, 'running' => (string)$m->running === 'true', 'attendees' => $att];
        }
        return $out;
    }

    /** Wywołanie API → płaska tablica pól odpowiedzi XML (returncode, meetingID, running, messageKey, message…). */
    public function call(string $call, array $params): array
    {
        if (!$this->isConfigured()) throw new RuntimeException('BigBlueButton nie jest skonfigurowany (adres serwera i sekret API).');
        $body = $this->httpGet($this->url($call, $params));
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_use_internal_errors($prev);
        if ($xml === false) throw new RuntimeException('BigBlueButton zwrócił nieczytelną odpowiedź (to nie XML API — sprawdź adres serwera).');
        $out = [];
        foreach ($xml->children() as $k => $v) {
            if ($v->count() === 0) $out[(string)$k] = trim((string)$v);
        }
        return $out;
    }

    private function httpGet(string $url): string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $this->timeout, CURLOPT_CONNECTTIMEOUT => 5,
                                    CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'SZO-TI-BBB/1.0']);
            $body = curl_exec($ch);
            $err  = curl_error($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($body === false) throw new RuntimeException('Brak połączenia z serwerem BigBlueButton: ' . $err);
            if ($code >= 400) throw new RuntimeException('Serwer BigBlueButton odpowiedział kodem HTTP ' . $code . '.');
            return (string)$body;
        }
        $ctx = stream_context_create(['http' => ['timeout' => $this->timeout, 'ignore_errors' => true, 'user_agent' => 'SZO-TI-BBB/1.0']]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) throw new RuntimeException('Brak połączenia z serwerem BigBlueButton.');
        return $body;
    }
}
