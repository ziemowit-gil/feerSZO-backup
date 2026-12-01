<?php
declare(strict_types=1);

/**
 * modules/eSign/logic/ESignCorrectController.php — „Koryguj” w trakcie podpisywania: formularz korekty dla podpisującego
 * (z linku, /podpis/{token}/koryguj) i dla Fundacji (panel, /podpis/panel/{id}/koryguj). Walidacja i zapis u dostawcy
 * (ESignCorrections), błędy przy polach, po zapisie nowy PDF i zaproszenia od nowa.
 */
require_once __DIR__ . '/ESignCorrections.php';

final class ESignCorrectController
{
    private const VIEW = __DIR__ . '/../view/';

    // ── podpisujący (bez logowania) ──
    // Osoba, która już podpisała, nie koryguje: korekta tworzy nową wersję i unieważnia podpisy, więc ponownie otwierałaby proces.
    // Korygować może osoba, na którą przyszła kolej i która jeszcze nie podpisała, albo Fundacja w panelu.

    public function publicForm(string $token, array $in = [], array $errors = [], string $error = ''): string
    {
        header('X-Robots-Tag: noindex, nofollow'); header('Referrer-Policy: no-referrer'); header('Cache-Control: no-store, private');
        $x = ESign::byToken($token);
        $c = $x ? ESignCorrections::for($x['envelope']) : null;
        if (!$x || !$c || in_array($x['signer']['status'], ['czeka', 'odrzucil', 'podpisal'], true)) { http_response_code(404); return Router::view(self::VIEW . 'gone.php'); }
        $values = $c['class']::values($x['envelope']);
        return Router::view(self::VIEW . 'correct.php', ['mode' => 'public', 'env' => $x['envelope'], 'c' => $c, 'fields' => $c['class']::fields($values),
            'v' => $in ?: $values, 'errors' => $errors, 'error' => $error, 'action' => route('esign.correct', ['token' => $token]), 'back' => ESign::signUrl($token),
            'signed' => (bool)array_filter(ESign::signers((int)$x['envelope']['id']), fn($s) => $s['status'] === 'podpisal')]);
    }

    public function publicSave(string $token): ?string
    {
        $x = ESign::byToken($token);
        $c = $x ? ESignCorrections::for($x['envelope']) : null;
        if (!$x || !$c || in_array($x['signer']['status'], ['czeka', 'odrzucil', 'podpisal'], true)) { http_response_code(404); return Router::view(self::VIEW . 'gone.php'); }
        $s = $x['signer'];
        $who = ['name' => (string)$s['name'], 'rola' => 'podpisujący' . ($s['role_label'] !== '' ? ': ' . $s['role_label'] : ''), 'signer_id' => (int)$s['id'], 'user_id' => (int)($s['user_id'] ?? 0)];
        try {
            [$link] = $c['class']::apply($x['envelope'], $_POST['v'] ?? [], $who);
        } catch (\InvalidArgumentException $e) {
            return $this->publicForm($token, $_POST['v'] ?? [], json_decode($e->getMessage(), true) ?: [], '');
        } catch (\Throwable $e) {
            return $this->publicForm($token, $_POST['v'] ?? [], [], $e->getMessage());
        }
        auth_start();
        $_SESSION['esignFlash'] = ['type' => 'success', 'msg' => 'Dane poprawione. Dokument ma nową wersję: wcześniejsze podpisy straciły ważność, a osoby podpisujące dostały nowe zaproszenia. Przeczytaj dokument jeszcze raz przed podpisem.'];
        if ($link !== '') { header('Location: ' . $link, true, 303); return null; }
        return Router::view(self::VIEW . 'correctDone.php', ['env' => ESign::envelope((int)$x['envelope']['id'])]);
    }

    // ── Fundacja (panel) ──

    public function panelForm(int $id, array $in = [], array $errors = [], string $error = ''): string
    {
        $e = ESign::envelope($id);
        $c = $e ? ESignCorrections::for($e) : null;
        if (!$c) { $_SESSION['esignPanelFlash'] = ['type' => 'warning', 'msg' => 'Tego dokumentu nie można teraz korygować.']; header('Location: ' . route('esign.show', ['id' => $id]), true, 303); return ''; }
        $values = $c['class']::values($e);
        return Router::view(self::VIEW . 'correct.php', ['mode' => 'panel', 'env' => $e, 'c' => $c, 'fields' => $c['class']::fields($values),
            'v' => $in ?: $values, 'errors' => $errors, 'error' => $error, 'action' => route('esign.panelCorrect', ['id' => $id]), 'back' => route('esign.show', ['id' => $id]),
            'signed' => (bool)array_filter(ESign::signers($id), fn($s) => $s['status'] === 'podpisal')]);
    }

    public function panelSave(int $id): ?string
    {
        $e = ESign::envelope($id);
        $c = $e ? ESignCorrections::for($e) : null;
        if (!$c) return $this->panelForm($id);
        $u = current_user() ?? [];
        try {
            $c['class']::apply($e, $_POST['v'] ?? [], ['name' => (string)($u['name'] ?? ''), 'rola' => 'Fundacja', 'user_id' => (int)($u['id'] ?? 0)]);
        } catch (\InvalidArgumentException $ex) {
            return $this->panelForm($id, $_POST['v'] ?? [], json_decode($ex->getMessage(), true) ?: []);
        } catch (\Throwable $ex) {
            return $this->panelForm($id, $_POST['v'] ?? [], [], $ex->getMessage());
        }
        $_SESSION['esignPanelFlash'] = ['type' => 'success', 'msg' => 'Dane poprawione. Powstała nowa wersja dokumentu, wcześniejsze podpisy straciły ważność, zaproszenia wysłane od nowa.'];
        header('Location: ' . route('esign.show', ['id' => $id]), true, 303);
        return null;
    }
}
