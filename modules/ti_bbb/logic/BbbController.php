<?php
declare(strict_types=1);

/**
 * modules/ti_bbb/logic/BbbController.php — BigBlueButton w panelu dydaktyka:
 *   • ustawienia serwera (adres + sekret API) i test połączenia — kadra zarządzająca;
 *   • wejście prowadzącego do pokoju grupy jako moderator;
 *   • konwersja Zoom ↔ BBB jednej lekcji albo całej grupy: podgląd zmian i adresatów, potwierdzenie, maile.
 */
final class BbbController
{
    private const VIEW = __DIR__ . '/../view/';

    private function actor(): array
    {
        $me = dyd_require();
        return ['id' => (int)$me['user_id'], 'name' => (string)($me['name'] ?? '')];
    }

    private function view(string $file, array $data): string
    {
        return Router::view(self::VIEW . $file, $data + ['actor' => $this->actor()]);
    }

    private function deny(): string
    {
        http_response_code(403);
        return 'Brak dostępu do tej grupy.';
    }

    // ── Ustawienia ───────────────────────────────────────────────────────────

    public function settings(): string
    {
        TiBbb::migrate();
        return $this->view('settings.php', ['s' => TiBbb::settings()]);
    }

    public function save(): ?string
    {
        try {
            TiBbb::saveSettings(!empty($_POST['enabled']), (string)($_POST['url'] ?? ''), (string)($_POST['secret'] ?? ''), (string)($_POST['greenlight'] ?? ''));
            flash_set('success', 'Ustawienia BigBlueButton zapisane.');
        } catch (InvalidArgumentException $e) {
            flash_set('danger', $e->getMessage());
        }
        return Router::redirect(route('bbb.settings'));
    }

    public function test(): ?string
    {
        try {
            $r = TiBbb::client()->test();
            flash_set($r['ok'] ? 'success' : 'danger', $r['msg']);
        } catch (\Throwable $e) {
            flash_set('danger', $e->getMessage());
        }
        return Router::redirect(route('bbb.settings'));
    }

    // ── Wejście prowadzącego ─────────────────────────────────────────────────

    public function moderator(string $key): ?string
    {
        $a = $this->actor();
        $c = TiBbb::courseByKey(strtolower($key));
        if (!$c) { http_response_code(404); return 'Nie znaleziono pokoju BBB tej grupy.'; }
        if (!dyd_owns_course($a['id'], (int)$c['id'])) return $this->deny();
        if (!TiBbb::enabled()) { flash_set('warning', 'BigBlueButton nie jest włączony.'); return Router::redirect('index.php?tab=lekcje'); }
        try {
            return Router::redirect(TiBbb::joinRedirect($c, $a['name'] ?: 'Prowadzący', true, 'dyd-' . $a['id']));
        } catch (\Throwable $e) {
            flash_set('danger', 'Nie udało się otworzyć pokoju BBB: ' . $e->getMessage());
            return Router::redirect('kurs.php?id=' . (int)$c['id']);
        }
    }

    // ── Konwersja ────────────────────────────────────────────────────────────

    private function target(array $course, string $fallbackFrom = ''): string
    {
        $t = (string)($_REQUEST['na'] ?? '');
        if (isset(TiBbb::PLATFORM[$t])) return $t;
        $cur = $fallbackFrom !== '' ? $fallbackFrom : (string)($course['online_platform'] ?? 'zoom');
        return $cur === 'bbb' ? 'zoom' : 'bbb';
    }

    private function preview(array $plan, string $back, string $formAction): string
    {
        $sids = array_map(fn($ch) => (int)$ch['s']['id'], $plan['changes']);
        $rcpts = TiBbb::recipients((int)$plan['course']['id'], $sids);
        $sample = $plan;
        if ($sample['newLink'] === '' && $plan['target'] === 'bbb') $sample['newLink'] = TiBbb::joinLink(str_repeat('0', 24));
        $samples = [];
        foreach (['kursant', 'opiekun', 'prowadzacy'] as $role) {
            foreach ($rcpts as $r) if ($r['role'] === $role) { $samples[$role] = TiBbb::mail($sample, $r, $this->actor()['name']); break; }
        }
        return $this->view('convert.php', ['plan' => $plan, 'rcpts' => $rcpts, 'samples' => $samples, 'back' => $back, 'formAction' => $formAction]);
    }

    /** false = brak potwierdzenia (wróć do podglądu); true = wykonano albo błąd — przekierowanie na $back już ustawione. */
    private function applyAndNotify(int $courseId, string $target, int $sessionId, string $back): bool
    {
        $a = $this->actor();
        if (empty($_POST['confirm'])) {
            flash_set('danger', 'Zaznacz potwierdzenie zmiany platformy.');
            return false;
        }
        try {
            $plan = TiBbb::apply($courseId, $target, $sessionId, $a['id'], $a['name']);
        } catch (DomainException | InvalidArgumentException $e) {
            flash_set('danger', $e->getMessage());
            Router::redirect($back);
            return true;
        }
        $n = count($plan['changes']);
        $sent = !empty($_POST['notify']) ? TiBbb::notify($plan, $a['name']) : 0;
        flash_set('success', 'Platforma zmieniona na ' . TiBbb::platformLabel($target) . ': ' . $n . ' ' . ($n === 1 ? 'zajęcia' : 'zajęć')
            . ($plan['skipped'] ? ', pominięte: ' . count($plan['skipped']) : '')
            . (!empty($_POST['notify']) ? '. Wysłane powiadomienia: ' . $sent . '.' : '. Bez powiadomień.'));
        Router::redirect($back);
        return true;
    }

    public function groupPreview(string $id): string
    {
        $a = $this->actor();
        $cid = (int)$id;
        if (!dyd_owns_course($a['id'], $cid)) return $this->deny();
        $c = TiBbb::course($cid);
        if (!$c) { http_response_code(404); return 'Nie znaleziono grupy.'; }
        $plan = TiBbb::plan($cid, $this->target($c));
        return $this->preview($plan, 'kurs.php?id=' . $cid, route('bbb.group', ['id' => $cid]));
    }

    public function groupApply(string $id): ?string
    {
        $a = $this->actor();
        $cid = (int)$id;
        if (!dyd_owns_course($a['id'], $cid)) return $this->deny();
        $c = TiBbb::course($cid);
        if (!$c) { http_response_code(404); return 'Nie znaleziono grupy.'; }
        $back = 'kurs.php?id=' . $cid;
        if ($this->applyAndNotify($cid, $this->target($c), 0, $back)) return null;
        return Router::redirect(route('bbb.group', ['id' => $cid]) . '&na=' . rawurlencode($this->target($c)));
    }

    private function lesson(int $sid): ?array
    {
        return db_one("SELECT * FROM k30_ti_sessions WHERE id=?", [$sid]);
    }

    public function lessonPreview(string $id): string
    {
        $a = $this->actor();
        $sid = (int)$id;
        if (!dyd_owns_session($a['id'], $sid)) return $this->deny();
        $s = $this->lesson($sid);
        if (!$s) { http_response_code(404); return 'Nie znaleziono lekcji.'; }
        $c = TiBbb::course((int)$s['course_id']);
        $plan = TiBbb::plan((int)$s['course_id'], $this->target($c, TiBbb::lessonPlatform($s, $c)), $sid);
        return $this->preview($plan, 'index.php?course=' . (int)$s['course_id'] . '&tab=lekcje', route('bbb.lesson', ['id' => $sid]));
    }

    public function lessonApply(string $id): ?string
    {
        $a = $this->actor();
        $sid = (int)$id;
        if (!dyd_owns_session($a['id'], $sid)) return $this->deny();
        $s = $this->lesson($sid);
        if (!$s) { http_response_code(404); return 'Nie znaleziono lekcji.'; }
        $c = TiBbb::course((int)$s['course_id']);
        $target = $this->target($c, TiBbb::lessonPlatform($s, $c));
        if ($this->applyAndNotify((int)$s['course_id'], $target, $sid, 'index.php?course=' . (int)$s['course_id'] . '&tab=lekcje')) return null;
        return Router::redirect(route('bbb.lesson', ['id' => $sid]) . '&na=' . rawurlencode($target));
    }
}
