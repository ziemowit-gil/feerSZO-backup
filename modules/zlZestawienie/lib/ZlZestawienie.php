<?php
/**
 * Roczne zestawienie należności i wypłat umowy zlecenia (z salda rozliczeń), wysyłane kierownikowi
 * (opiekunowi umowy) do podpisu przez /podpis. Miesiące roku od startu salda w systemie, z grudniem.
 */
require_once dirname(__DIR__, 3) . '/includes/zlecenie_rachunki.php';
require_once dirname(__DIR__, 3) . '/includes/supervisors.php';
require_once dirname(__DIR__, 2) . '/eSign/logic/ESign.php';

final class ZlZestawienie
{
    public const SOURCE = 'zl_zestawienie_roczne';

    /** Miesiące salda z danego roku (najstarszy pierwszy) i sumy. */
    public static function rows(array $contract, int $year): array
    {
        $led  = zl_rozl_ledger($contract);
        $rows = array_values(array_filter(array_reverse($led['miesiace']), fn($m) => substr($m['ym'], 0, 4) === (string)$year));
        $sum  = ['godziny' => 0.0, 'naleznosc' => 0.0, 'wyplata' => 0.0];
        foreach ($rows as $m) {
            if (!empty($m['poza_systemem'])) continue;
            $sum['godziny'] += $m['godziny_rozl']; $sum['naleznosc'] += $m['naleznosc']; $sum['wyplata'] += $m['wyplata'];
        }
        $sys = array_values(array_filter($rows, fn($m) => empty($m['poza_systemem'])));
        $sum = array_map(fn($v) => round($v, 2), $sum);
        $sum['saldo'] = $sys ? end($sys)['pozostalo'] : 0.0;
        return ['miesiace' => $rows, 'suma' => $sum];
    }

    public static function pdf(array $contract, int $year, string $kierownik): string
    {
        require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
        $tmp = UPLOAD_DIR . 'mpdf_tmp';
        if (!is_dir($tmp)) @mkdir($tmp, 0755, true);
        $d = self::rows($contract, $year);
        $f = fn($v) => number_format((float)$v, 2, ',', ' ');
        $tr = '';
        foreach ($d['miesiace'] as $m) {
            $poza = !empty($m['poza_systemem']);
            $tr .= '<tr' . ($poza ? ' style="color:#555"' : '') . '><td>' . h($m['label']) . ($poza ? ' *' : '') . ($m['status'] === 'zamkniety' ? '' : ' (otwarty)') . '</td>'
                 . '<td class="n">' . $f($m['godziny_rozl']) . '</td><td class="n">' . $f($m['naleznosc']) . '</td><td class="n">' . $f($m['wyplata']) . '</td><td class="n">' . $f($m['pozostalo']) . '</td></tr>';
        }
        if ($tr === '') $tr = '<tr><td colspan="5">Brak miesięcy rozliczeń w tym roku.</td></tr>';
        $s = $d['suma'];
        $nr = trim((string)($contract['numer_umowy'] ?: $contract['nr_system'] ?: ('#' . $contract['id'])));
        $html = '<style>body{font-size:10.5pt;line-height:1.35} h1{font-size:14pt;text-align:center;margin:4mm 0 1mm} table{width:100%;border-collapse:collapse;margin-top:4mm}'
              . 'th,td{border:0.3mm solid #999;padding:1.6mm 2mm} th{background:#eef2ff;text-align:left} td.n,th.n{text-align:right} tfoot td{font-weight:bold;background:#f5f5f5}</style>'
              . '<p style="text-align:right">Kraków, dnia ' . date('d.m.Y') . ' r.</p>'
              . '<h1>ZESTAWIENIE NALEŻNOŚCI I WYPŁAT ZA ROK ' . $year . '</h1>'
              . '<p style="text-align:center">umowa zlecenia nr <b>' . h($nr) . '</b>, zleceniobiorca: <b>' . h((string)$contract['imie_nazwisko']) . '</b></p>'
              . '<table><thead><tr><th>Miesiąc</th><th class="n">Godziny rozliczone</th><th class="n">Należność (zł)</th><th class="n">Wypłata (zł)</th><th class="n">Saldo po miesiącu (zł)</th></tr></thead>'
              . '<tbody>' . $tr . '</tbody><tfoot><tr><td>Razem ' . $year . '</td><td class="n">' . $f($s['godziny']) . '</td><td class="n">' . $f($s['naleznosc']) . '</td><td class="n">' . $f($s['wyplata']) . '</td><td class="n">' . $f($s['saldo']) . '</td></tr></tfoot></table>'
              . '<p style="font-size:9pt;margin-top:3mm">Należność wynika z godzin rozliczonych w ewidencji i stawki umowy, wypłata z rachunków. Saldo dodatnie oznacza kwotę do wypłaty, ujemne nadpłatę.'
              . (array_filter($d['miesiace'], fn($m) => !empty($m['poza_systemem'])) ? ' Miesiące oznaczone * były rozliczane częściowo poza systemem i nie wchodzą do sum.' : '') . '</p>'
              . '<p style="margin-top:14mm">Zestawienie sprawdził i zatwierdził:</p>'
              . '<p style="margin-top:8mm;text-align:right">' . h($kierownik) . '<br><span style="font-size:9pt">kierownik, podpis w formie dokumentowej na karcie podpisów na końcu dokumentu</span></p>';
        $m = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'default_font' => 'dejavusans', 'tempDir' => $tmp,
                             'margin_left' => 18, 'margin_right' => 18, 'margin_top' => 16, 'margin_bottom' => 18]);
        $m->SetTitle('Zestawienie ' . $year . ' — ' . $contract['imie_nazwisko']);
        $m->WriteHTML($html);
        return $m->Output('', 'S');
    }

    /** Ostatnia koperta zestawienia za rok (albo null). */
    public static function envelope(int $contractId, int $year): ?array
    {
        foreach (ESign::forSource(self::SOURCE, $contractId) as $e) {
            if (str_contains((string)$e['title'], (string)$year) && $e['status'] !== 'anulowana') return $e;
        }
        return null;
    }

    /** Tworzy PDF i wysyła kierownikowi (opiekunowi umowy) do podpisu. Zwraca id koperty. */
    public static function send(array $contract, int $year, array $by): int
    {
        $sup = supervisor_get('zlecenie', (int)$contract['id']);
        if (!$sup || !filter_var((string)$sup['user_email'], FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Umowa nie ma kierownika (opiekuna) z adresem e-mail. Ustaw opiekuna umowy.');
        }
        if (($e = self::envelope((int)$contract['id'], $year)) && in_array($e['status'], ['w_toku', 'podpisana', 'zakonczona'], true)) {
            throw new RuntimeException('Zestawienie za ' . $year . ' już zostało wysłane do podpisu (koperta ' . $e['public_code'] . ').');
        }
        $pdf = self::pdf($contract, $year, (string)$sup['user_name']);
        $id = ESign::create([
            'title' => 'Zestawienie należności i wypłat ' . $year . ' — ' . $contract['imie_nazwisko'],
            'message' => 'Prosimy o sprawdzenie i podpisanie rocznego zestawienia należności i wypłat z umowy zlecenia.',
            'source_type' => self::SOURCE, 'source_id' => (int)$contract['id'], 'expires_days' => 14,
            'original_name' => 'zestawienie_' . $year . '_umowa_' . (int)$contract['id'] . '.pdf',
        ], $pdf, [['name' => (string)$sup['user_name'], 'email' => (string)$sup['user_email'], 'auth' => 'email', 'ord' => 1,
                   'role_label' => 'Kierownik', 'user_id' => (int)$sup['user_id']]], $by);
        zl_ew_log((int)$contract['id'], 'zestawienie_roczne', 'Wysłano kierownikowi (' . $sup['user_name'] . ') do podpisu zestawienie należności i wypłat za ' . $year . '.', (int)($by['id'] ?? 0));
        return $id;
    }
}
