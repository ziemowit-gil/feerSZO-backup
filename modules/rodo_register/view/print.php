<?php
/**
 * Wydruk raportu RODO — samodzielna strona A4 (bez menu SZO).
 * Zmienne: $typ, $tytul, $org, $kto, $kiedy, $rows.
 */
$pdf = $pdf ?? false;   // true = wersja dla mPDF (bez przycisków i skryptów)
$cel = $cel ?? 'wew';   // ezd = dokument do EZD (z kodami), wew = do użytku wewnętrznego
require_once dirname(__DIR__) . '/logic/rodoColumns.php';
$kol = $kol ?? rodoSelectedCols($typ);   // wybrane kolumny (pusta lista = raport bez wyboru kolumn)
$wide = rodoReportWide($typ, $kol);
$tak = fn($v) => $v ? 'tak' : 'nie';
$th = fn(array $c) => '<tr>' . implode('', array_map(fn($x) => '<th scope="col">' . h($x) . '</th>', $c)) . '</tr>';
?><!doctype html>
<html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($tytul) ?></title>
<?php if ($pdf): /* mPDF: bez @page / @media / flex — marginesy i orientację ustawia kontroler */ ?>
<style>
  body { font-family: dejavusans, sans-serif; font-size: 9pt; color: #111; }
  h1 { font-size: 14pt; margin: 0 0 2pt; } h2 { font-size: 11pt; margin: 10pt 0 3pt; } .meta { color: #444; font-size: 8pt; margin-bottom: 8pt; }
  table { width: 100%; border-collapse: collapse; } th, td { border: 0.4pt solid #555; padding: 2pt 3pt; vertical-align: top; text-align: left; font-size: 7.5pt; }
  th { background-color: #e9e9e9; } .group td { background-color: #f3f3f3; font-weight: bold; }
  table.sign { margin-top: 28pt; border: 0; } table.sign td { border: 0; border-top: 0.5pt solid #000; width: 35%; font-size: 8pt; } table.sign td.gap { border-top: 0; width: 10%; }
</style>
<?php else: ?>
<style>
  @page { size: A4 <?= $wide ? 'landscape' : 'portrait' ?>; margin: 12mm; }
  body { font: 10pt/1.35 Arial, Helvetica, sans-serif; color: #111; margin: 0; padding: 16px; background: #fff; }
  h1 { font-size: 14pt; margin: 0 0 2px; } h2 { font-size: 11pt; margin: 14px 0 4px; } .meta { color: #444; font-size: 9pt; margin-bottom: 10px; }
  table { width: 100%; border-collapse: collapse; } th, td { border: 1px solid #555; padding: 3px 5px; vertical-align: top; text-align: left; font-size: 8.5pt; }
  th { background: #e9e9e9; } tr { page-break-inside: avoid; } thead { display: table-header-group; }
  .group td { background: #f3f3f3; font-weight: bold; } .sign { width: 100%; margin-top: 36px; font-size: 9pt; border: 0; } .sign td { border: 0; border-top: 1px solid #000; padding-top: 3px; width: 35%; } .sign td.gap { border-top: 0; width: 10%; }
  .bar { margin-bottom: 12px; } .bar button { font-size: 11pt; padding: 6px 14px; cursor: pointer; }
  @media print { .bar { display: none; } body { padding: 0; } }
</style>
<?php endif; ?></head><body>
<?php if (!$pdf): ?><div class="bar"><button type="button" onclick="window.print()">Drukuj</button> <a href="<?= h(route('rodo.report.pdf', ['typ' => $typ, 'cel' => $cel] + ($params ?? rodoColsParam($typ, $kol)))) ?>" style="margin-left:8px;font-size:11pt">Pobierz PDF</a><?php if ($kol): ?> <a href="<?= h(route('rodo.report', ['typ' => $typ] + array_diff_key($params ?? [], ['kol' => 1]))) ?>" style="margin-left:8px;font-size:11pt">Zmień kolumny</a><?php endif; ?></div><?php endif; ?>
<h1><?= h($tytul) ?></h1>
<div class="meta"><?= h($org) ?> · stan na <?= h($kiedy) ?><?= $kto !== '' ? ' · wygenerował(a): ' . h($kto) : '' ?><?= $cel === 'wew' ? ' · do użytku wewnętrznego' : '' ?></div>
<?php if (($filtry_opis ?? '') !== ''): ?><div class="meta">Zakres: <?= h($filtry_opis) ?></div><?php endif; ?>

<?php if ($typ === 'dostep'): ?>
<h2>1. Role w systemie i moduły, do których dają dostęp</h2>
<table><thead><?= $th(['Rola', 'Opis', 'Aktywnych kont', 'Moduły (poziom dostępu)', 'Zbiory danych objęte dostępem']) ?></thead><tbody>
<?php foreach ($access['roles'] as $r): $zb = []; foreach ($r['modules'] as $m => $_) array_push($zb, ...(RODO_MODULE_ZBIORY[$m] ?? [])); $zb = array_unique($zb); sort($zb); ?>
<tr><td><strong><?= h($r['display']) ?></strong><br><small><?= h($r['name']) ?></small></td><td><?= h($r['opis']) ?></td><td><?= (int)$r['users'] ?></td>
<td><?php if ($r['is_admin']): ?>wszystkie moduły i ustawienia<?php else: foreach ($r['modules'] as $m => $lvl): ?><?= h($m) ?>: <?= h($lvl) ?><br><?php endforeach; if (!$r['modules']) echo '—'; endif; ?></td>
<td><?= $r['is_admin'] ? 'wszystkie zbiory' : h(implode('; ', $zb) ?: '—') ?></td></tr>
<?php endforeach; ?></tbody></table>

<h2>2. Zbiory danych i kto może je przetwarzać</h2>
<table><thead><?= $th(['Zbiór', 'Role z dostępem (moduł: poziom)', 'Osoby (z roli lub uprawnień indywidualnych) — bez administratorów']) ?></thead><tbody>
<?php foreach ($access['by_zbior'] as $z => $b): ?><tr><td><strong><?= h($z) ?></strong></td>
<td><?php foreach ($b['roles'] as $rn => $lvl): ?><?= h($rn) ?><?= $lvl !== 'pełny dostęp' ? ' — ' . h($lvl) : ' — pełny dostęp' ?><br><?php endforeach; if (!$b['roles']) echo '—'; ?></td>
<td><?= h(implode(', ', $b['users']) ?: '—') ?></td></tr><?php endforeach; ?></tbody></table>

<h2>3. Ewidencja osób upoważnionych do przetwarzania</h2>
<table><thead><?= $th(['Lp.', 'Osoba', 'Rola', 'Konto', 'Uprawnienia indywidualne', 'Role i flagi cząstkowe', 'Zbiory (łącznie)']) ?></thead><tbody>
<?php foreach ($access['users'] as $i => $u): ?><tr><td><?= $i + 1 ?></td><td><?= h($u['label']) ?></td><td><?= h($u['role']) ?></td><td><?= $u['active'] ? 'aktywne' : 'nieaktywne' ?></td>
<td><?= h(implode('; ', $u['direct']) ?: '—') ?></td><td><?= h(implode('; ', $u['special']) ?: '—') ?></td>
<td><?= !empty($u['all']) ? 'wszystkie zbiory' : h(implode('; ', $u['zbiory']) ?: '—') ?></td></tr><?php endforeach; ?>
<?php if (!$access['users']): ?><tr><td colspan="7">Brak kont.</td></tr><?php endif; ?></tbody></table>
<p class="meta">Mapowanie moduł → zbiór jest orientacyjne (stała RODO_MODULE_ZBIORY w modules/rodo_register/logic/rodoRegister.php) — zweryfikuj je z IOD. Dostęp do pojedynczych umów (contract_access), skrzynek pocztowych i spraw EZD może być węższy lub szerszy niż wynika z roli.</p>

<?php else:
    $defs = RODO_REPORT_COLS[$typ];
    $lp   = in_array($typ, ['czynnosci', 'zbiory', 'podmioty', 'lokalizacje', 'ryzyko', 'toms'], true);
    $span = count($kol) + ($lp ? 1 : 0);
    $cell = function (string $k, array $r) use ($typ): string {
        $v = nl2br(h(rodoColText($typ, $k, $r)));
        return (in_array($k, ['zbior', 'nazwa'], true) || ($k === 'lokalizacja' && $typ === 'lokalizacje')) ? '<strong>' . $v . '</strong>' : $v;
    };
    $cur = null; ?>
<table><thead><?= $th(array_merge($lp ? ['Lp.'] : [], array_map(fn($k) => $defs[$k][0], $kol))) ?></thead><tbody>
<?php foreach ($rows as $i => $r): ?>
<?php if ($typ === 'zbiory' && $cur !== $r['forma']): $cur = $r['forma']; ?><tr class="group"><td colspan="<?= $span ?>">Forma zbioru: <?= h(RODO_FORMY[$cur] ?? $cur) ?></td></tr><?php endif; ?>
<tr><?= $lp ? '<td>' . ($i + 1) . '</td>' : '' ?><?php foreach ($kol as $k): ?><td><?= $cell($k, $r) ?></td><?php endforeach; ?></tr>
<?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="<?= $span ?>"><?= $typ === 'naruszenia' ? 'Brak zarejestrowanych naruszeń.' : ($typ === 'wnioski' ? 'Brak wniosków.' : 'Brak wpisów.') ?></td></tr><?php endif; ?>
</tbody></table>
<?php if ($typ === 'wnioski'): ?><p class="meta">Raport nie zawiera danych wnioskodawców.</p><?php endif; ?>
<?php endif; ?>

<table class="sign"><tr><td>Sporządził(a)</td><td class="gap"></td><td>Zatwierdził(a) — data i podpis</td></tr></table>
</body></html>
