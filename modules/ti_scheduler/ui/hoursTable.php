<?php
/**
 * modules/ti_scheduler/ui/hoursTable.php — tabela puli godzin jednej osoby (Moje godziny, link publiczny)
 * oraz przełącznik podziału roku (miesiące / kwartały / półrocza / rok). Dane: sc_report_period_free().
 */
require_once dirname(__DIR__) . '/logic/schedulerReports.php';

function sc_hours_fmt(int $m): string {
    return ($m < 0 ? '-' : '') . (rtrim(rtrim(number_format(abs($m) / 60, 1, ',', ''), '0'), ',') ?: '0');
}

/** Przełącznik podziału; $url(g) zwraca adres dla danego podziału. */
function sc_gran_switch_html(callable $url, string $g): string {
    $h = '<nav class="btn-group btn-group-sm" aria-label="Podział roku">';
    foreach (SC_GRAN as $k => $lbl)
        $h .= '<a class="btn ' . ($k === $g ? 'btn-primary' : 'btn-outline-secondary') . '" href="' . h($url($k)) . '"' . ($k === $g ? ' aria-current="page"' : '') . '>' . h($lbl) . '</a>';
    return $h . '</nav>';
}

function sc_hours_table_html(array $row, int $year): string {
    $f = 'sc_hours_fmt';
    $h = '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><caption class="visually-hidden">Dostępne, zaplanowane i wolne godziny w ' . $year . ' r.</caption>'
       . '<thead class="table-light"><tr><th scope="col">Okres</th><th scope="col" class="text-end">Dostępne</th><th scope="col" class="text-end">Zaplanowane</th><th scope="col" class="text-end">w tym konsultacje</th><th scope="col" class="text-end">Wolne</th></tr></thead><tbody>';
    foreach ($row['p'] as $x) {
        $neg = $x['has'] && $x['free'] < 0;
        $h .= '<tr><th scope="row" class="fw-normal">' . h($x['label']) . '</th><td class="text-end">' . ($x['has'] ? h($f($x['avail'])) . ' h' : '—') . '</td>'
            . '<td class="text-end">' . h($f($x['planned'])) . ' h</td><td class="text-end">' . h($f($x['cons'])) . ' h</td>'
            . '<td class="text-end ' . ($neg ? 'text-danger fw-bold' : 'fw-semibold') . '">' . ($x['has'] ? h($f($x['free'])) . ' h' . ($neg ? ' (ponad pulę)' : '') : '—') . '</td></tr>';
    }
    if (count($row['p']) > 1)
        $h .= '<tr class="fw-bold" style="border-top:2px solid #495057"><th scope="row">Rok razem</th><td class="text-end">' . h($f($row['avail'])) . ' h</td><td class="text-end">' . h($f($row['planned'])) . ' h</td>'
            . '<td class="text-end">' . h($f($row['cons'])) . ' h</td><td class="text-end ' . ($row['free'] < 0 ? 'text-danger' : '') . '">' . h($f($row['free'])) . ' h</td></tr>';
    return $h . '</tbody></table></div>';
}
