<?php
declare(strict_types=1);

/**
 * modules/ti_bbb/logic/BbbJoinController.php — publiczne wejście kursanta na zajęcia BBB po linku grupy.
 * Kursant podaje imię i nazwisko; gdy prowadzący już otworzył pokój, trafia do BBB jako uczestnik (VIEWER),
 * a w przeciwnym razie widzi prośbę, by chwilę poczekać, i przycisk ponownej próby.
 */
final class BbbJoinController
{
    private const VIEW = __DIR__ . '/../view/public/';

    private function page(string $state, array $data): string
    {
        return Router::view(self::VIEW . 'join.php', $data + ['state' => $state, 'org' => defined('ORG_NAME') ? ORG_NAME : 'TI']);
    }

    private function course(string $key): ?array
    {
        return TiBbb::courseByKey(strtolower($key));
    }

    public function form(string $key): string
    {
        $c = $this->course($key);
        if (!$c) { http_response_code(404); return $this->page('missing', ['key' => $key, 'course' => null]); }
        if (!TiBbb::enabled()) return $this->page('off', ['key' => $key, 'course' => $c]);
        return $this->page('form', ['key' => $key, 'course' => $c, 'name' => '', 'error' => '']);
    }

    public function join(string $key): ?string
    {
        $c = $this->course($key);
        if (!$c) { http_response_code(404); return $this->page('missing', ['key' => $key, 'course' => null]); }
        if (!TiBbb::enabled()) return $this->page('off', ['key' => $key, 'course' => $c]);
        if (trim((string)($_POST['www'] ?? '')) !== '') return $this->page('form', ['key' => $key, 'course' => $c, 'name' => '', 'error' => '']);
        $name = trim(preg_replace('/\s+/u', ' ', (string)($_POST['name'] ?? '')));
        if (mb_strlen($name) < 3 || mb_strlen($name) > 80) {
            return $this->page('form', ['key' => $key, 'course' => $c, 'name' => $name, 'error' => 'Wpisz imię i nazwisko (od 3 do 80 znaków).']);
        }
        try {
            $api = TiBbb::client();
            if (!$api->isRunning((string)$c['bbb_meeting_id'])) {
                return $this->page('wait', ['key' => $key, 'course' => $c, 'name' => $name]);
            }
            return Router::redirect(TiBbb::joinRedirect($c, $name, false));
        } catch (\Throwable $e) {
            error_log('ti_bbb join: ' . $e->getMessage());
            return $this->page('error', ['key' => $key, 'course' => $c, 'name' => $name]);
        }
    }
}
