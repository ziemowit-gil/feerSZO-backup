<?php
/** Pomocnicze widoków „Praktyki i Staże”: kolory statusów (paleta METRO, biały tekst ≥ 4,5:1) i etykieta statusu. */
if (!function_exists('prkStatusColor')) {
    function prkStatusColor(string $s): string
    {
        return panelMetroColor(['nowe' => 'blue', 'rozmowa' => 'violet', 'zaakceptowane' => 'teal', 'umowa' => 'indigo', 'w_trakcie' => 'green',
            'zakonczone' => 'dark', 'odrzucone' => 'red', 'anulowane' => 'grey'][$s] ?? 'grey');
    }
    function prkStatus(string $s): string
    {
        return '<span class="prk-status" style="--c:' . h(prkStatusColor($s)) . '">' . h(INTERNSHIP_STATUSES[$s] ?? $s) . '</span>';
    }
    function prkDate(?string $d): string { return $d ? date('d.m.Y', strtotime($d)) : '—'; }
    function prkHours(float $h): string { return rtrim(rtrim(number_format($h, 2, ',', ' '), '0'), ','); }
}
