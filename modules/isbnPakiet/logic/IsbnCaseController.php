<?php
declare(strict_types=1);

/**
 * modules/isbnPakiet/logic/IsbnCaseController.php — Rejestr wniosków ISBN: panel Fundacji (/isbn/rejestr, rola admin)
 * i prywatna strona wnioskodawcy (/isbn/wniosek/{token}, „Moje wnioski” /isbn/moje dla zalogowanych).
 * Statusy, historia i wiadomości: lib/IsbnCase.php.
 */
require_once dirname(__DIR__) . '/lib/IsbnCase.php';
require_once __DIR__ . '/IsbnController.php';
require_once dirname(__DIR__) . '/lib/IsbnUpz.php';
require_once dirname(__DIR__) . '/lib/IsbnNotatka.php';
require_once dirname(__DIR__) . '/lib/IsbnDokumentacja.php';

final class IsbnCaseController
{
    private const VIEW = __DIR__ . '/../view/';

    // ── Fundacja ─────────────────────────────────────────────────────────────

    public function index(): string
    {
        $status = (string)($_GET['status'] ?? '');
        $q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 100));
        return Router::view(self::VIEW . 'rejestr.php', ['rows' => IsbnCase::all($status, $q), 'counts' => IsbnCase::counts(), 'status' => $status, 'q' => $q]);
    }

    public function show(int $id): string
    {
        $w = IsbnCase::get($id);
        if (!$w) { http_response_code(404); return Router::view(self::VIEW . 'rejestr.php', ['rows' => [], 'counts' => IsbnCase::counts(), 'status' => '', 'q' => '', 'flash' => ['danger', 'Nie ma takiego wniosku.']]); }
        IsbnCase::markRead($id);
        $flash = $_SESSION['isbn_flash'] ?? null; unset($_SESSION['isbn_flash']);
        $justClosed = (int)($_SESSION['isbn_note'] ?? 0) === $id; unset($_SESSION['isbn_note']);
        return Router::view(self::VIEW . 'rejestrWniosek.php', ['justClosed' => $justClosed, 'w' => $w, 'history' => IsbnCase::history($id), 'messages' => IsbnCase::messages($id), 'flash' => $flash]);
    }

    public function upz(int $id): ?string
    {
        $w = IsbnCase::get($id);
        if (!$w) { http_response_code(404); return 'Nie ma takiego wniosku.'; }
        return IsbnUpz::send($w);
    }

    /** Notatka do akt po zakończeniu sprawy (PDF do druku). */
    public function notatka(int $id): ?string
    {
        $w = IsbnCase::get($id);
        if (!$w) { http_response_code(404); return 'Nie ma takiego wniosku.'; }
        return IsbnNotatka::send($w);
    }

    public function status(int $id): ?string
    {
        try {
            $to = (string)($_POST['status'] ?? '');
            $uid = (int)(current_user()['id'] ?? 0);
            $uwaga = (string)($_POST['uwaga'] ?? '');
            $msg = 'Zmieniono status. Wnioskodawca dostał powiadomienie e-mailem.';
            if ($to === IsbnDokumentacja::STATUS) {   // najpierw skany do EZD i udostępnienie; błąd → status bez zmian
                $w = IsbnCase::get($id) ?? throw new \RuntimeException('Nie ma takiego wniosku.');
                $s = IsbnDokumentacja::share($w, IsbnDokumentacja::files($_FILES['skany'] ?? null), (string)($_POST['telefon'] ?? ''), (int)($_POST['waznosc'] ?? 0), $uwaga, $uid);
                $uwaga = trim('Udostępniono wnioskodawcy skany za zgodność z oryginałem: ' . $s['files'] . ' (link do ' . $s['until'] . ', kod SMS). ' . trim($uwaga));
                $msg = 'Zmieniono status. Skany (' . $s['files'] . ') są w koszulce EZD, a wnioskodawca ' . ($s['mail'] ? 'dostał' : 'NIE dostał (błąd poczty, wyślij ponownie w EZD)') . ' e-mail z dostępem do nich.';
            }
            IsbnCase::setStatus($id, $to, $uwaga, (string)($_POST['isbn'] ?? ''), $uid);
            $_SESSION['isbn_flash'] = ['success', $msg];
            if (in_array($to, IsbnNotatka::REMIND, true)) $_SESSION['isbn_note'] = $id;   // po zakończeniu: przypomnienie o wydruku notatki
        } catch (\Throwable $e) { $_SESSION['isbn_flash'] = ['danger', $e->getMessage()]; }
        header('Location: ' . route('isbn.case', ['id' => $id]) . '#status', true, 303);
        return null;
    }

    public function message(int $id): ?string
    {
        try {
            IsbnCase::addMessage($id, 'fundacja', (string)($_POST['tresc'] ?? ''), (int)(current_user()['id'] ?? 0));
            $_SESSION['isbn_flash'] = ['success', 'Wysłano wiadomość. Wnioskodawca dostał powiadomienie e-mailem.'];
        } catch (\Throwable $e) { $_SESSION['isbn_flash'] = ['danger', $e->getMessage()]; }
        header('Location: ' . route('isbn.case', ['id' => $id]) . '#wiadomosci', true, 303);
        return null;
    }

    // ── Wnioskodawca ─────────────────────────────────────────────────────────

    public function applicant(string $token): string
    {
        $this->noIndex();
        $w = IsbnCase::byToken($token);
        if (!$w) { http_response_code(404); return Router::view(self::VIEW . 'wniosek.php', ['w' => null]); }
        $flash = $_SESSION['isbn_flash'] ?? null; unset($_SESSION['isbn_flash']);
        return Router::view(self::VIEW . 'wniosek.php', ['w' => $w, 'history' => IsbnCase::history((int)$w['id']), 'messages' => IsbnCase::messages((int)$w['id']), 'flash' => $flash]);
    }

    public function applicantUpz(string $token): ?string
    {
        $w = IsbnCase::byToken($token);
        if (!$w) { http_response_code(404); return 'Nie znaleziono wniosku.'; }
        return IsbnUpz::send($w);
    }

    public function applicantMessage(string $token): ?string
    {
        $this->noIndex();
        $w = IsbnCase::byToken($token);
        if (!$w) { http_response_code(404); return Router::view(self::VIEW . 'wniosek.php', ['w' => null]); }
        if (trim((string)($_POST['www'] ?? '')) !== '') { header('Location: ' . IsbnCase::applicantUrl($w), true, 303); return null; }   // pułapka na boty
        try {
            IsbnCase::addMessage((int)$w['id'], 'wnioskodawca', (string)($_POST['tresc'] ?? ''), (int)(current_user()['id'] ?? 0) ?: null);
            $_SESSION['isbn_flash'] = ['success', 'Wysłano. Fundacja odpowie tutaj, a powiadomienie przyjdzie na Twój e-mail.'];
        } catch (\Throwable $e) { $_SESSION['isbn_flash'] = ['danger', $e->getMessage()]; }
        header('Location: ' . IsbnCase::applicantUrl($w) . '#wiadomosci', true, 303);
        return null;
    }

    public function mine(): string
    {
        $this->noIndex();
        $u = current_user() ?? [];
        return Router::view(self::VIEW . 'moje.php', ['rows' => IsbnCase::forUser((int)($u['id'] ?? 0), (string)($u['email'] ?? '')), 'u' => $u]);
    }

    private function noIndex(): void
    {
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: same-origin');
    }
}
