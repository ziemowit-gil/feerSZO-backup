<?php
declare(strict_types=1);

/**
 * modules/ti_bbb/logic/BbbJoinController.php — publiczne wejście kursanta na zajęcia BBB po linku grupy.
 * Kursant podaje imię i nazwisko; gdy prowadzący już otworzył pokój, trafia do BBB jako uczestnik (VIEWER),
 * a w przeciwnym razie widzi prośbę, by chwilę poczekać, i przycisk ponownej próby.
 * Kursant zalogowany w panelu kursanta (sesja k30_student) i zapisany do grupy wchodzi z userID „k30c-{client_id}”,
 * dzięki czemu obecność z BBB (TiBbbPresence) przypisuje się do niego bez zgadywania po nazwisku.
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

    /** Kursant zalogowany w panelu kursanta i zapisany do tej grupy: ['client_id','name'] albo null. Sesję kursanta tylko odczytuje. */
    private function student(int $courseId): ?array
    {
        $sid = (string)($_COOKIE['k30_student'] ?? '');
        if (!preg_match('/^[A-Za-z0-9,-]{20,128}$/', $sid)) return null;
        $prevName = session_name();
        $prevId = session_id();
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        session_name('k30_student');
        session_id($sid);
        @session_start(['read_and_close' => true]);
        $st = $_SESSION['k30_ti_student'] ?? null;
        session_name($prevName);
        if ($prevId !== '') { session_id($prevId); @session_start(); }
        if (!is_array($st) || empty($st['client_id']) || time() - (int)($st['ts'] ?? 0) > 7200) return null;
        $r = db_one("SELECT cl.id, cl.name FROM k30_ti_enrollments e JOIN k30_clients cl ON cl.id=e.client_id
                     WHERE e.course_id=? AND e.client_id=? AND e.status='active'", [$courseId, (int)$st['client_id']]);
        return $r ? ['client_id' => (int)$r['id'], 'name' => (string)$r['name']] : null;
    }

    public function form(string $key): string
    {
        $c = $this->course($key);
        if (!$c) { http_response_code(404); return $this->page('missing', ['key' => $key, 'course' => null]); }
        if (!TiBbb::enabled()) return $this->page('off', ['key' => $key, 'course' => $c]);
        $st = $this->student((int)$c['id']);
        return $this->page('form', ['key' => $key, 'course' => $c, 'name' => $st['name'] ?? '', 'error' => '', 'student' => $st]);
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
            $st = $this->student((int)$c['id']);
            return Router::redirect(TiBbb::joinRedirect($c, $name, false, $st ? 'k30c-' . $st['client_id'] : ''));
        } catch (\Throwable $e) {
            error_log('ti_bbb join: ' . $e->getMessage());
            return $this->page('error', ['key' => $key, 'course' => $c, 'name' => $name]);
        }
    }
}
