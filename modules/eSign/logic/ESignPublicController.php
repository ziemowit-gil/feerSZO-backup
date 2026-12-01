<?php
declare(strict_types=1);

/**
 * modules/eSign/logic/ESignPublicController.php — strona podpisującego z linku (bez logowania) i publiczna weryfikacja.
 * Komunikaty po POST trzymamy w sesji (wzorzec PRG), żeby odświeżenie strony nie wysyłało kodu drugi raz.
 */
final class ESignPublicController
{
    private const VIEW = __DIR__ . '/../view/';
    private const K_FLASH = 'esignFlash';

    public function show(string $token): string
    {
        $this->noIndex();
        $x = ESign::byToken($token);
        if (!$x) return $this->gone();
        ESign::markOpened($x['signer']);
        $x = ESign::byToken($token);
        return Router::view(self::VIEW . 'sign.php', [
            'token'   => $token,
            'env'     => $x['envelope'],
            'me'      => $x['signer'],
            'signers' => ESign::signers((int)$x['envelope']['id']),
            'turn'    => ESign::isTurn($x['envelope'], $x['signer']),
            'flash'   => $this->take(),
            'otpSent' => !empty($x['signer']['otp_hash']) && (int)$x['signer']['otp_expires'] > time(),
            'correct' => (require_once __DIR__ . '/ESignCorrections.php') ? ESignCorrections::for($x['envelope']) : null,
        ]);
    }

    public function pdf(string $token): ?string
    {
        $this->noIndex();
        $x = ESign::byToken($token);
        if (!$x) { http_response_code(404); return 'Link jest nieważny.'; }
        $e = $x['envelope'];
        $final = $e['status'] === 'podpisana' && !empty($e['final_path']);
        $rel = $final ? $e['final_path'] : $e['original_path'];
        $this->sendPdf(ESign::path((string)$rel), ESign::fileName((string)$e['title']) . ($final ? '_podpisany' : '') . '.pdf', isset($_GET['pobierz']));
        return null;
    }

    public function otp(string $token): ?string
    {
        $x = ESign::byToken($token);
        if (!$x) return $this->gone();
        try {
            $where = ESign::sendOtp($x['envelope'], $x['signer'], ($_POST['kanal'] ?? '') === 'email');
            $this->flash('success', 'Wysłaliśmy kod: ' . $where . '. Wpisz go poniżej.');
        } catch (\Throwable $e) {
            $this->flash('danger', $e->getMessage());
        }
        return $this->back($token, '#kod');
    }

    public function sign(string $token): ?string
    {
        $x = ESign::byToken($token);
        if (!$x) return $this->gone();
        try {
            $done = ESign::sign($x['envelope'], $x['signer'], (string)($_POST['code'] ?? ''), !empty($_POST['read']), !empty($_POST['forma_ack']));
            $this->flash('success', $done
                ? 'Dziękujemy. Dokument podpisały już wszystkie osoby — podpisany plik wysłaliśmy e-mailem i możesz go pobrać poniżej.'
                : 'Dziękujemy, Twój podpis został złożony. Gdy podpiszą pozostałe osoby, dostaniesz e-mailem podpisany dokument.');
        } catch (\Throwable $e) {
            $this->flash('danger', $e->getMessage());
            return $this->back($token, '#kod');
        }
        return $this->back($token);
    }

    public function decline(string $token): ?string
    {
        $x = ESign::byToken($token);
        if (!$x) return $this->gone();
        try {
            ESign::decline($x['envelope'], $x['signer'], (string)($_POST['reason'] ?? ''));
            $this->flash('info', 'Odrzuciłeś(-aś) dokument. Nadawca dostał informację z Twoim uzasadnieniem.');
        } catch (\Throwable $e) {
            $this->flash('danger', $e->getMessage());
            return $this->back($token, '#odrzuc');
        }
        return $this->back($token);
    }

    public function verify(): string
    {
        $this->noIndex();
        $code = trim((string)($_GET['kod'] ?? ''));
        $env = $code !== '' ? ESign::byCode($code) : null;
        $hashCheck = null; $hashWhich = '';
        if ($env && isset($_GET['sha256']) && trim((string)$_GET['sha256']) !== '') {
            $h = strtolower(preg_replace('/\s+/', '', (string)$_GET['sha256']));
            $hashWhich = $h === (string)$env['final_sha256'] && $h !== '' ? 'final' : ($h === (string)$env['original_sha256'] ? 'original' : '');
            $hashCheck = $hashWhich !== '';
        }
        return Router::view(self::VIEW . 'verify.php', [
            'code' => $code, 'env' => $env, 'signers' => $env ? ESign::signers((int)$env['id']) : [], 'hashCheck' => $hashCheck, 'hashWhich' => $hashWhich,
            'chainOk' => $env ? ESign::chainOk((int)$env['id']) : null,
        ]);
    }

    // ── pomocnicze ──

    private function gone(): string
    {
        http_response_code(404);
        return Router::view(self::VIEW . 'gone.php');
    }

    private function back(string $token, string $hash = ''): ?string
    {
        header('Location: ' . ESign::signUrl($token) . $hash, true, 303);
        return null;
    }

    private function flash(string $type, string $msg): void { auth_start(); $_SESSION[self::K_FLASH] = ['type' => $type, 'msg' => $msg]; }

    private function take(): ?array
    {
        auth_start();
        $f = $_SESSION[self::K_FLASH] ?? null;
        unset($_SESSION[self::K_FLASH]);
        return $f;
    }

    private function noIndex(): void
    {
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');   // token w adresie nie wycieka do innych stron
        header('Cache-Control: no-store, private');
    }

    public static function sendPdfFile(string $file, string $name, bool $download): void
    {
        if (!is_file($file)) { http_response_code(404); echo 'Brak pliku.'; return; }
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/pdf');
        header('Content-Length: ' . filesize($file));
        header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $name . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, private');
        readfile($file);
    }

    private function sendPdf(string $file, string $name, bool $download): void { self::sendPdfFile($file, $name, $download); }
}
