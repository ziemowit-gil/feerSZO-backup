<?php
declare(strict_types=1);

/**
 * modules/dostep/logic/DostepController.php — ekrany /dostep („Odzyskaj dostęp”, polecenie 2026-12-01).
 *
 * GET  /dostep          — krok wg stanu: dane → kod → diagnoza konta i naprawa → gotowe (logowanie przez FEER SSO);
 * POST /dostep/wejscie  — dane osoby (adres + prywatny e-mail/PESEL), od razu wysyłka kodu;
 * POST /dostep/kod      — op=check (kod) | op=resend | op=restart;
 * POST /dostep/napraw   — odblokowanie / założenie konta / nowe hasło (DostepAccount::repair);
 * POST /dostep/zgloszenie — prośba do Helpdesku, gdy samoobsługa nie wystarcza;
 * POST /dostep/zakoncz  — koniec;
 * GET  /dostep/link/{token} — link jednorazowy z CLI dla osoby bez SMS-a i prywatnego e-maila (logic/DostepLink.php).
 * PRG: komunikaty i błędy pól przez sesję; hasła nigdy nie wracają do widoku.
 */
require_once __DIR__ . '/DostepAccount.php';
require_once __DIR__ . '/DostepLink.php';

final class DostepController
{
    private const VIEW = __DIR__ . '/../view/';
    private const K_FLASH = 'dsFlash';
    private const K_FIELD = 'dsField';
    private const K_FORM = 'dsForm';
    private const K_DONE = 'dsDone';

    public function index(): string
    {
        $st = DostepAuth::state();
        $done = $_SESSION[self::K_DONE] ?? null;
        if ($done && (int)($done['until'] ?? 0) < time()) { unset($_SESSION[self::K_DONE]); $done = null; }
        $diag = null;
        if ($st['step'] === 'ready' && $st['p'] && !$done) {
            try { $diag = DostepAccount::diagnose($st['p']); }
            catch (\Throwable $e) { error_log('[dostep] diagnoza: ' . $e->getMessage()); $diag = null; }
        }
        return Router::view(self::VIEW . 'index.php', [
            'st'      => $st,
            'p'       => $st['p'],
            'diag'    => $diag,
            'code'    => DostepAuth::codeInfo(),
            'channel' => $st['step'] === 'ready' ? DostepAuth::confirmedBy() : '',
            'flash'   => $this->take(self::K_FLASH),
            'field'   => $this->take(self::K_FIELD),
            'form'    => $this->take(self::K_FORM) ?? [],
            'done'    => $done,
            'loggedIn' => (bool)current_user(),
        ]);
    }

    public function identPost(): ?string
    {
        $back = route('ds.index');
        $_SESSION[self::K_FORM] = ['address' => mb_substr(trim((string)($_POST['address'] ?? '')), 0, 190)];
        try {
            unset($_SESSION[self::K_DONE]);
            DostepAuth::start((string)($_POST['ident'] ?? ''), (string)($_POST['address'] ?? ''));
        } catch (DostepFieldError $e) {
            return $this->fail($back, $e->getMessage(), $e->field);
        } catch (\RuntimeException $e) {
            return $this->fail($back, $e->getMessage());
        }
        return Router::redirect($back . '#krok');
    }

    public function codePost(): ?string
    {
        $back = route('ds.index');
        $op = (string)($_POST['op'] ?? 'check');
        try {
            if ($op === 'restart') { DostepAuth::end(); return Router::redirect($back); }
            if ($op === 'resend') { DostepAuth::sendCode(); return $this->flash($back . '#krok', 'info', 'Wysłaliśmy nowy kod. Poprzedni już nie działa.'); }
            DostepAuth::checkCode((string)($_POST['code'] ?? ''));
        } catch (DostepFieldError $e) {
            return $this->fail($back . '#krok', $e->getMessage(), $e->field);
        } catch (\RuntimeException $e) {
            return $this->fail($back, $e->getMessage());
        }
        return Router::redirect($back . '#krok');
    }

    public function repairPost(): ?string
    {
        $back = route('ds.index');
        $st = DostepAuth::state();
        if ($st['step'] !== 'ready') return $this->fail($back, 'Sesja wygasła. Zacznij od początku i wpisz swoje dane.');
        if (!$st['p']) return $this->fail($back . '#krok', 'Nie znaleźliśmy konta dla podanych danych. Sprawdź je albo napisz do Helpdesku IT.');
        $pw1 = (string)($_POST['pw1'] ?? '');
        $pw2 = (string)($_POST['pw2'] ?? '');
        try {
            $res = DostepAccount::repair($st['p'], $pw1, $pw2);
        } catch (\RuntimeException $e) {
            $m = $e->getMessage();
            $field = str_contains($m, 'w obu polach') ? 'pw2' : (($pw1 !== '' || str_contains($m, 'Wpisz nowe hasło')) && !str_starts_with($m, 'Konto jest już') ? 'pw1' : '');
            return $this->fail($back . '#krok', $m, $field);
        }
        $_SESSION[self::K_DONE] = ['msg' => $res['msg'], 'login' => $res['login'], 'until' => time() + 900];
        DostepAuth::end();   // po naprawie sesja odzyskiwania się kończy — dalej zwykłe logowanie
        return Router::redirect($back . '#krok');
    }

    public function helpdeskPost(): ?string
    {
        $back = route('ds.index');
        $st = DostepAuth::state();
        if ($st['step'] !== 'ready' || !$st['p']) return $this->fail($back, 'Sesja wygasła. Zacznij od początku i wpisz swoje dane.');
        try {
            DostepAccount::askHelpdesk($st['p'], (string)($_POST['note'] ?? ''));
        } catch (\RuntimeException $e) {
            return $this->fail($back . '#krok', $e->getMessage());
        }
        return $this->flash($back . '#krok', 'success', 'Wysłaliśmy zgłoszenie do Helpdesku IT. Odpowiedź przyjdzie e-mailem.');
    }

    /** GET /dostep/link/{token} — link jednorazowy z CLI (cli/dostep_link.php): od razu krok „Konto”. */
    public function linkGet($token): ?string   // bez typu: Router zamienia same cyfry na int
    {
        $back = route('ds.index');
        unset($_SESSION[self::K_DONE]);
        try { DostepLink::open((string)$token); }
        catch (\RuntimeException $e) { DostepAuth::end(); return $this->flash($back, 'danger', $e->getMessage()); }
        return Router::redirect($back . '#krok');
    }

    public function endPost(): ?string
    {
        DostepAuth::end();
        unset($_SESSION[self::K_DONE]);
        return $this->flash(route('ds.index'), 'success', 'Zakończono. Aby wrócić, wpisz dane jeszcze raz.');
    }

    private function fail(string $back, string $msg, string $field = ''): ?string
    {
        if ($field !== '') { $_SESSION[self::K_FIELD] = ['field' => $field, 'msg' => $msg]; return Router::redirect($back); }
        return $this->flash($back, 'danger', $msg);
    }

    private function flash(string $back, string $type, string $msg): ?string
    {
        $_SESSION[self::K_FLASH] = ['type' => $type, 'msg' => $msg];
        return Router::redirect($back);
    }

    private function take(string $key): mixed
    {
        $v = $_SESSION[$key] ?? null;
        unset($_SESSION[$key]);
        return $v;
    }
}
