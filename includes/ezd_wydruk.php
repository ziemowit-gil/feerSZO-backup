<?php
/**
 * includes/ezd_wydruk.php — „Wydruk dokumentu elektronicznego” w EZD.
 *
 * Do dokumentu elektronicznego (np. decyzji ze stud-cloude podpisanej elektronicznie) SZO generuje sam PDF z metryką:
 * znak sprawy, pismo, nazwa i rozmiar pliku, SHA-256, data wpływu, kto przekazał, informacja o podpisie i adnotacja,
 * że to wydruk dokumentu elektronicznego (oryginał w EZD). Plik trafia do tej samej koszulki i pisma (ezd_zalaczniki).
 * Wywołanie: api/v1/ezd_upload.php z polem wydruk=1 (oraz opcjonalnie podpis=opis podpisu) albo ezd_wydruk_create().
 */

function ezd_wydruk_create(int $zalacznik_id, int $user_id, string $podpis = ''): ?int
{
    $z = db_one("SELECT z.*, s.znak_sprawy, s.title AS sprawa_title FROM ezd_zalaczniki z JOIN ezd_sprawy s ON s.id = z.sprawa_id WHERE z.id = ?", [$zalacznik_id]);
    if (!$z) return null;
    $path = UPLOAD_DIR . 'ezd/' . (int)$z['sprawa_id'] . '/' . $z['filename'];
    $sha = is_file($path) ? hash_file('sha256', $path) : '';
    $p = $z['pismo_id'] ? db_one("SELECT id, title, kierunek, odbiorca, nadawca, data_pisma FROM ezd_pisma WHERE id = ?", [(int)$z['pismo_id']]) : null;
    $who = db_one("SELECT COALESCE(NULLIF(TRIM(first_name||' '||last_name),''), name) AS n FROM users WHERE id = ?", [$user_id])['n'] ?? '';
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $rows = [
        'Znak sprawy' => $z['znak_sprawy'], 'Sprawa' => $z['sprawa_title'],
        'Pismo' => $p ? ('nr ' . $p['id'] . ': ' . $p['title'] . ' (' . $p['kierunek'] . ')') : '—',
        'Odbiorca / nadawca' => $p ? trim(($p['odbiorca'] ?? '') . ' / ' . ($p['nadawca'] ?? ''), ' /') : '—',
        'Data pisma' => $p['data_pisma'] ?? '—',
        'Nazwa pliku' => $z['original_name'], 'Rozmiar' => number_format((int)$z['file_size'], 0, ',', ' ') . ' B',
        'Suma kontrolna SHA-256' => $sha ?: 'brak pliku', 'Data wpływu do EZD' => $z['created_at'] ?? date('Y-m-d H:i:s'),
        'Przekazał' => $who ?: ('użytkownik ' . $user_id), 'Podpis elektroniczny' => $podpis !== '' ? $podpis : 'zgodnie z danymi w pliku',
    ];
    $html = '<h1 style="font-size:16pt;margin:0 0 4mm;">Wydruk dokumentu elektronicznego</h1>'
        . '<p style="font-size:10pt;margin:0 0 6mm;">Ten wydruk dotyczy dokumentu elektronicznego zarejestrowanego w systemie EZD Fundacji Edukacji Empatii Rozwoju „FEER”. '
        . 'Oryginałem jest plik elektroniczny przechowywany w EZD. Zgodność z oryginałem potwierdza suma kontrolna SHA-256 pliku.</p>'
        . '<table style="width:100%;border-collapse:collapse;font-size:9.5pt;">';
    foreach ($rows as $k => $v) {
        $html .= '<tr><th style="text-align:left;width:38%;border:0.2mm solid #999;padding:2mm;background:#f0f0f0;">' . $h($k) . '</th>'
            . '<td style="border:0.2mm solid #999;padding:2mm;word-break:break-all;">' . $h($v) . '</td></tr>';
    }
    $html .= '</table><p style="font-size:8.5pt;margin-top:8mm;">Wygenerowano automatycznie w SZO ' . $h(date('d.m.Y H:i')) . '. Wydruk nie wymaga podpisu.</p>';

    $tmp = sys_get_temp_dir() . '/mpdf_wydruk';
    if (!is_dir($tmp)) @mkdir($tmp, 0700, true);
    $mpdf = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 20, 'margin_right' => 20, 'margin_top' => 18, 'margin_bottom' => 18, 'default_font' => 'dejavusans', 'tempDir' => $tmp]);
    $mpdf->SetTitle('Wydruk dokumentu elektronicznego: ' . $z['original_name']);
    $mpdf->WriteHTML($html);
    $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

    $dir = UPLOAD_DIR . 'ezd/' . (int)$z['sprawa_id'] . '/';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $fname = 'wydruk_' . (int)$zalacznik_id . '_' . time() . '.pdf';
    file_put_contents($dir . $fname, $pdf);
    db()->prepare("INSERT INTO ezd_zalaczniki (sprawa_id,pismo_id,filename,original_name,mime_type,file_size,uploaded_by) VALUES (?,?,?,?,?,?,?)")
        ->execute([(int)$z['sprawa_id'], $z['pismo_id'] ?: null, $fname, 'Wydruk dokumentu elektronicznego - ' . pathinfo((string)$z['original_name'], PATHINFO_FILENAME) . '.pdf',
            'application/pdf', strlen($pdf), $user_id]);
    $id = (int)db()->lastInsertId();
    if (function_exists('ezd_log')) ezd_log(null, (int)$z['sprawa_id'], $z['pismo_id'] ? (int)$z['pismo_id'] : null, null, $user_id, 'wydruk', 'Wydruk dokumentu elektronicznego do załącznika #' . $zalacznik_id);
    if (function_exists('ezd_store_push')) ezd_store_push($id);
    return $id;
}
