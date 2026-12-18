<?php
declare(strict_types=1);

/**
 * E-maile do kandydata / praktykanta o kolejnych etapach (zgłoszenie, zmiany statusu).
 * Wysyłka przez kolejkę SZO (mail_queue_add, context_type 'internship'); każda wysyłka trafia do historii praktyki.
 * Ustawienia (settings): praktyki_mail_stages = 0 wyłącza, praktyki_contact_email, praktyki_panel_url.
 */
final class InternshipMail
{
    /** etap => [temat, akapity]; {panel}, {kontakt}, {typ} podstawiane. */
    private const STAGES = [
        'zgloszenie' => ['Otrzymaliśmy Twoje zgłoszenie ({ref})', [
            'Dziękujemy za zgłoszenie na {typ} w Fundacji FEER. Nadaliśmy mu numer {ref}.',
            'Odpowiemy e-mailem w ciągu 7 dni roboczych. Jeśli zgłoszenie nas zainteresuje, zaprosimy Cię na krótką rozmowę.',
        ]],
        'rozmowa' => ['Zapraszamy na rozmowę ({ref})', [
            'Twoje zgłoszenie przeszło pierwszy etap. Chcemy zaprosić Cię na krótką rozmowę o praktyce.',
            'Osoba z Fundacji skontaktuje się z Tobą, żeby ustalić termin i formę rozmowy (na miejscu albo online). Jeśli potrzebujesz dostosowań, napisz o tym w odpowiedzi.',
        ]],
        'zaakceptowane' => ['Przyjmujemy Cię na praktykę ({ref})', [
            'Mamy dobrą wiadomość: przyjmujemy Cię na {typ} w Fundacji FEER.',
            'Kolejny krok to porozumienie z uczelnią, szkołą albo urzędem pracy (albo umowa). Przygotujemy dokumenty i prześlemy je do podpisu.',
        ]],
        'umowa' => ['Dokumenty do praktyki ({ref})', [
            'Przygotowujemy porozumienie lub umowę o praktykę. Po podpisaniu wszystkich dokumentów praktyka się rozpocznie.',
            'Przed rozpoczęciem będziemy potrzebować aktualnych badań lekarskich (jeśli są wymagane) i ubezpieczenia NNW.',
        ]],
        'w_trakcie' => ['Twoja praktyka się rozpoczęła ({ref})', [
            'Twoja praktyka ma status „W trakcie”. Od teraz możesz korzystać z panelu praktykanta: {panel}',
            'W panelu wpisujesz godziny w dzienniku praktyk, widzisz zadania od opiekuna i pobierasz dokumenty. Zaloguj się kontem FEER albo kodem dostępu, który prześle Ci opiekun.',
        ]],
        'zakonczone' => ['Praktyka zakończona — dziękujemy ({ref})', [
            'Twoja praktyka w Fundacji FEER została zakończona. Dziękujemy za Twoją pracę!',
            'Zaświadczenie i opinię przygotuje opiekun praktyki. Dostęp do panelu praktykanta wygaśnie w ciągu kilku dni, więc pobierz potrzebne dokumenty.',
        ]],
        'odrzucone' => ['Odpowiedź na zgłoszenie ({ref})', [
            'Dziękujemy za zainteresowanie praktyką w Fundacji FEER. Tym razem nie możemy zaproponować Ci miejsca.',
            'Twoje dane usuniemy po 6 miesiącach. Zachęcamy do ponownego zgłoszenia w przyszłości.',
        ]],
        'anulowane' => ['Praktyka anulowana ({ref})', [
            'Informujemy, że praktyka lub zgłoszenie zostały anulowane.',
            'Jeśli to pomyłka albo masz pytania, odpowiedz na tę wiadomość.',
        ]],
    ];

    public static function enabled(): bool
    {
        return org_setting('praktyki_mail_stages') !== '0';
    }

    public static function hasStage(string $stage): bool
    {
        return isset(self::STAGES[$stage]);
    }

    /** Wysyła e-mail etapu; $note = dodatkowa wiadomość od koordynatora (opcjonalnie). Zwraca id z kolejki albo 0. */
    public static function send(array $i, string $stage, string $note = '', ?int $uid = null): int
    {
        if (!self::enabled() || !isset(self::STAGES[$stage]) || !empty($i['anonymized_at'])) return 0;
        $to = trim((string)($i['person_email'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return 0;
        require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';

        [$subject, $paras] = self::STAGES[$stage];
        $contact = org_setting('praktyki_contact_email') ?: 'praktyki@feer.pl';
        $panel = org_setting('praktyki_panel_url') ?: 'https://praktyki.feer.org.pl/';
        $vars = [
            '{ref}' => 'PR-' . str_pad((string)$i['id'], 5, '0', STR_PAD_LEFT),
            '{typ}' => mb_strtolower(INTERNSHIP_TYPES[$i['type']] ?? 'praktykę'),
            '{panel}' => $panel, '{kontakt}' => $contact,
        ];
        $subject = strtr($subject, $vars);
        $first = trim(explode(' ', (string)($i['person_name'] ?? ''))[0] ?? '');

        $p = static fn(string $t): string => '<p style="margin:0 0 14px">' . $t . '</p>';
        $link = static fn(string $href, ?string $text = null): string => '<a href="' . h($href) . '" style="color:#1458d6">' . h($text ?? $href) . '</a>';
        $html = $p(h($first !== '' ? "Cześć {$first}," : 'Dzień dobry,'));
        foreach ($paras as $t) {
            $t = h(strtr($t, ['{panel}' => "\x01"] + $vars));
            $html .= $p(str_replace("\x01", $link($panel), $t));
        }
        if ($note !== '') {
            $html .= '<div style="margin:0 0 14px;padding:12px 14px;border-left:4px solid #1E6DFF;background:#f1f5ff">'
                . '<p style="margin:0 0 6px;font-weight:600">Wiadomość od koordynatora</p><p style="margin:0">' . nl2br(h($note)) . '</p></div>';
        }
        if (!empty($i['supervisor_name']) && in_array($stage, ['zaakceptowane', 'umowa', 'w_trakcie'], true)) {
            $html .= $p('Twój opiekun praktyki: ' . h($i['supervisor_name']) . (!empty($i['supervisor_email']) ? ', ' . $link('mailto:' . $i['supervisor_email'], $i['supervisor_email']) : '') . '.');
        }
        if (!empty($i['start_date']) && in_array($stage, ['zaakceptowane', 'umowa', 'w_trakcie'], true)) {
            $html .= $p('Termin praktyki: ' . h(self::date($i['start_date'])) . (!empty($i['end_date']) ? ' – ' . h(self::date($i['end_date'])) : '') . '.');
        }
        $html .= $p('Pytania? Napisz na ' . $link('mailto:' . $contact, $contact) . '.');
        $html .= '<p style="margin:18px 0 0">Pozdrawiamy<br>Zespół praktyk i staży<br>Fundacja FEER</p>';

        $doc = '<!DOCTYPE html><html lang="pl"><head><meta charset="utf-8"><title>' . h($subject) . '</title></head>'
            . '<body style="margin:0;padding:24px;background:#ffffff;color:#1b1f24;font:16px/1.55 Arial,Helvetica,sans-serif">'
            . '<div style="max-width:600px;margin:0 auto"><p style="margin:0 0 18px;font-weight:700;color:#1458d6;letter-spacing:.04em;text-transform:uppercase;font-size:13px">Praktyki i staże · Fundacja FEER</p>'
            . $html . '</div></body></html>';

        $qid = mail_queue_add($to, (string)($i['person_name'] ?? ''), $subject, $doc, '', 'internship', (int)$i['id']);
        if ($qid) InternshipService::event((int)$i['id'], 'mail', 'E-mail „' . $subject . '” do ' . $to, $uid);
        return $qid;
    }

    private static function date(string $d): string
    {
        $t = strtotime($d);
        return $t ? date('d.m.Y', $t) : $d;
    }
}
