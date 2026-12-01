<?php
declare(strict_types=1);

/**
 * modules/tiSzkWizard/logic/SzkWizardController.php — publiczny kreator umowy szkoleniowej SZK (bez logowania).
 * Uczestnik wpisuje swoje dane krok po kroku, a na końcu dostaje PDF. Danych NIE zapisujemy na serwerze (PESEL):
 * PDF powstaje w locie z danych formularza i od razu idzie do pobrania.
 */
require_once dirname(__DIR__) . '/lib/SzkWizardPdf.php';

final class SzkWizardController
{
    private const VIEW = __DIR__ . '/../view/';

    /** Pola uczestnika: klucz => [etykieta, krok, wymagane]. Wymagalność płatnika zależy od wariantu finansowania. */
    public const FIELDS = [
        'plec'            => ['Forma zwrotu w umowie', 'ty', true],
        'imie_nazwisko'   => ['Imię i nazwisko', 'ty', true],
        'adres'           => ['Adres zamieszkania', 'ty', true],
        'pesel'           => ['PESEL', 'ty', true],
        'email'           => ['E-mail', 'ty', true],
        'telefon'         => ['Telefon', 'ty', true],
        'finansowanie'    => ['Kto płaci za szkolenie', 'platnosc', true],
        'platnik'         => ['Instytucja, która dofinansowuje szkolenie', 'platnosc', false],
        'platnik_osoba'   => ['Imię i nazwisko płatnika', 'platnosc', false],
        'platnik_relacja' => ['Kim płatnik jest dla Ciebie', 'platnosc', false],
        'platnik_adres'   => ['Adres płatnika', 'platnosc', false],
        'platnik_email'   => ['E-mail płatnika', 'platnosc', false],
        'platnik_telefon' => ['Telefon płatnika', 'platnosc', false],
        'temat'           => ['Szkolenie, na które się zapisujesz', 'szkolenie', false],
    ];

    public function form(): string
    {
        $this->noIndex();
        return Router::view(self::VIEW . 'form.php', ['v' => ['plec' => 'K', 'finansowanie' => 'publiczne', 'platnik_relacja' => 'rodzic'], 'errors' => []]);
    }

    public function pdf(): ?string
    {
        $this->noIndex();
        $v = [];
        foreach (self::FIELDS as $k => $_) $v[$k] = trim(str_replace("\r", '', (string)($_POST[$k] ?? '')));
        $errors = self::validate($v);
        if ($errors) {
            http_response_code(422);
            return Router::view(self::VIEW . 'form.php', ['v' => $v, 'errors' => $errors]);
        }
        [$d] = TiTrainingContract::normalize($v);
        $pdf = SzkWizardPdf::build($d);
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($pdf));
        header('Content-Disposition: attachment; filename="' . SzkWizardPdf::filename($d) . '"');
        header('X-Content-Type-Options: nosniff');
        echo $pdf;
        return null;
    }

    /** Błędy przy polach: klucz => komunikat. */
    public static function validate(array $v): array
    {
        $e = [];
        $req = fn(string $k) => trim((string)($v[$k] ?? '')) === '';
        foreach (self::FIELDS as $k => [$label, , $required]) if ($required && $req($k)) $e[$k] = 'Wpisz: ' . mb_strtolower($label) . '.';
        if (!isset($e['plec']) && !in_array($v['plec'], ['K', 'M'], true)) $e['plec'] = 'Wybierz formę zwrotu.';
        if (!isset($e['imie_nazwisko']) && !preg_match('/\S+\s+\S+/u', $v['imie_nazwisko'])) $e['imie_nazwisko'] = 'Wpisz imię i nazwisko (dwa wyrazy).';
        if (!isset($e['pesel']) && !TiTrainingContract::peselOk(preg_replace('/\s+/', '', $v['pesel']))) $e['pesel'] = 'PESEL ma 11 cyfr — sprawdź, czy nie ma literówki.';
        if (!isset($e['email']) && !filter_var($v['email'], FILTER_VALIDATE_EMAIL)) $e['email'] = 'Wpisz adres e-mail w postaci nazwa@domena.pl.';
        if (!isset($e['telefon']) && strlen(preg_replace('/\D/', '', $v['telefon'])) < 9) $e['telefon'] = 'Numer telefonu ma co najmniej 9 cyfr.';
        if (!isset($e['finansowanie']) && !isset(TiTrainingContract::FUNDING[$v['finansowanie']])) $e['finansowanie'] = 'Wybierz, kto płaci za szkolenie.';
        if (($v['finansowanie'] ?? '') === 'osoba_trzecia') {
            if ($req('platnik_osoba')) $e['platnik_osoba'] = 'Wpisz imię i nazwisko osoby, która płaci.';
            if ($req('platnik_adres')) $e['platnik_adres'] = 'Wpisz adres płatnika.';
            if (!$req('platnik_email') && !filter_var($v['platnik_email'], FILTER_VALIDATE_EMAIL)) $e['platnik_email'] = 'Wpisz adres e-mail w postaci nazwa@domena.pl.';
        }
        foreach ($v as $k => $x) if (mb_strlen((string)$x) > 300) $e[$k] = 'Za długi tekst (maks. 300 znaków).';
        return $e;
    }

    private function noIndex(): void
    {
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: same-origin');
    }
}
