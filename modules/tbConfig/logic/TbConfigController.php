<?php
declare(strict_types=1);

/**
 * Konfigurator Thunderbirda (/thunderbird). Kod konfiguracji = "FEERTB1." + base64url(JSON) z adresem dPoczty, imieniem
 * i nazwiskiem, stopką (stopkaRenderHtml) i, po potwierdzeniu w chmurze, loginem i hasłem aplikacji. Dodatek
 * „FEER: Poczta i chmura” wkleja go i ustawia wszystko sam. Hasło aplikacji jest tylko w sesji (CloudDavController::RESULT_TTL).
 */
final class TbConfigController
{
    private const VIEW = __DIR__ . '/../view/';
    public const ADDON = __DIR__ . '/../public/feer-poczta-chmura.xpi';
    public const PREFIX = 'FEERTB1.';

    public function index(): ?string
    {
        $dav = new CloudDavController();
        $ctx = $dav->context();
        $result = $this->cloudResult($dav);
        $person = $this->person($ctx['userId']);
        $signature = $this->signatureHtml($person);
        $cfg = [
            'v'         => 1,
            'email'     => $ctx['email'],
            'name'      => $person['name'],
            'mail'      => ['imap' => 'imap.dpoczta.pl', 'smtp' => 'smtp.dpoczta.pl'],
            'signature' => $signature,
        ];
        if ($result) {
            $cfg['cloud'] = ['server' => $ctx['cloudUrl'], 'login' => (string)$result['login'], 'password' => (string)$result['pass']];
        }
        return Router::view(self::VIEW . 'index.php', $ctx + [
            'person'    => $person,
            'signature' => $signature,
            'result'    => $result,
            'code'      => self::PREFIX . rtrim(strtr(base64_encode((string)json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), '+/', '-_'), '='),
            'left'      => $result ? max(1, (int)ceil(((int)$result['at'] + CloudDavController::RESULT_TTL - time()) / 60)) : 0,
            'hasAddon'  => is_file(self::ADDON),
        ]);
    }

    public function addon(): ?string
    {
        if (!is_file(self::ADDON)) {
            http_response_code(404);
            return 'Brak pliku dodatku.';
        }
        header('Content-Type: application/x-xpinstall');
        header('Content-Disposition: attachment; filename="feer-poczta-chmura.xpi"');
        header('Content-Length: ' . filesize(self::ADDON));
        readfile(self::ADDON);
        return null;
    }

    public function signature(): ?string
    {
        $ctx = (new CloudDavController())->context();
        $html = $this->signatureHtml($this->person($ctx['userId']));
        header('Content-Type: text/html; charset=utf-8');
        header('Content-Disposition: attachment; filename="stopka.html"');
        return "<!DOCTYPE html>\n<html lang=\"pl\"><head><meta charset=\"utf-8\"></head><body>" . $html . "</body></html>\n";
    }

    public function forget(): ?string
    {
        $st = (array)($_SESSION[CloudDavController::SESSION_KEY] ?? []);
        unset($st['result'], $st['pending'], $st['purpose']);
        $_SESSION[CloudDavController::SESSION_KEY] = $st;
        return Router::redirect(rtrim(APP_URL, '/') . '/thunderbird');
    }

    /** Hasło aplikacji z Login Flow, tylko gdy połączenie było dla Thunderbirda. */
    private function cloudResult(CloudDavController $dav): ?array
    {
        $st = $dav->state();
        return (($st['purpose'] ?? '') === 'thunderbird' && !empty($st['result'])) ? $st['result'] : null;
    }

    /** @return array{name:string, title:string, phone:string, email:string} */
    private function person(int $userId): array
    {
        stopkaMigrate();
        $u = db_one("SELECT * FROM users WHERE id=?", [$userId]) ?: ['id' => $userId];
        $p = stopkaProfile($u);
        return [
            'name'  => trim($p['first_name'] . ' ' . $p['last_name']),
            'title' => $p['job_title'],
            'phone' => $p['phone'],
            'email' => $p['email'],
        ];
    }

    private function signatureHtml(array $person): string
    {
        $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return stopkaRenderHtml(stopkaSettings(), array_map($e, $person));
    }
}
