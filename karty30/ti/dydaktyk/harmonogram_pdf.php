<?php
/**
 * karty30/ti/dydaktyk/harmonogram_pdf.php — Plan zajęć grupy do wydruku (PDF)
 * dla kursanta/rodzica — siatka tygodniowa jak w dzienniku elektronicznym
 * (dzień tygodnia × godzina). GET: course_id (wymagane).
 * Dostęp: zalogowany dydaktyk posiadający ten kurs (własny lub staff).
 */
require_once __DIR__ . '/auth.php';
require_once dirname(dirname(dirname(__DIR__))) . '/modules/ti_pdf/logic/exportName.php';
require_once dirname(dirname(dirname(__DIR__))) . '/includes/ti_print_log.php';

karty30_migrate();
$me  = dyd_require();
$uid = (int)$me['user_id'];

$course_id = (int)($_GET['course_id'] ?? 0);
if (!$course_id || !dyd_owns_course($uid, $course_id)) {
    http_response_code(403); exit('Brak uprawnień do tego kursu.');
}

$WP = ti_course_weekly_slots($course_id);
$course = $WP['course'];
if (!$course) { http_response_code(404); exit('Nie znaleziono grupy.'); }
$rows_time = $WP['rows_time'];
$grid      = $WP['grid'];
$DOW_COLS  = $WP['dow_cols'];
$org = defined('ORG_NAME') ? ORG_NAME : '';

$_contact = array_filter([$course['instructor_email'] ?? '', $course['instructor_phone'] ?? '']);
$_meta = [];
$_meta[] = 'Stan na dzień: ' . date('d.m.Y', strtotime($WP['as_of'])) . ($WP['source'] === 'recent' ? ' (brak nadchodzących terminów — plan wg ostatnich zajęć)' : '');
if ($WP['first_lesson'] !== '') $_meta[] = 'Zajęcia od: ' . date('d.m.Y', strtotime($WP['first_lesson']));
if ($_contact) $_meta[] = 'Kontakt: ' . implode(' · ', $_contact);

require_once dirname(dirname(dirname(__DIR__))) . '/includes/fpdf/fpdf.php';
require_once dirname(dirname(dirname(__DIR__))) . '/modules/ti_pdf/logic/TiPdf.php';   // DejaVu z polskimi znakami + stopka
$pl = fn(string $s): string => TiPdf::pl($s);
require_once dirname(dirname(dirname(__DIR__))) . '/modules/ti_pdf/logic/lessonList.php';
$LL = ti_course_lesson_list($course_id);

try {
    // Kody w stopce (rejestr dokumentów: QR + Code128 + kod) — ten sam ref co harmonogram_docx.php; błąd kodów nie blokuje PDF
    require_once dirname(dirname(dirname(__DIR__))) . '/includes/ti_terms.php';
    $_codes = ti_pdf_print_codes('ti_harmonogram_grupy', (string)$course_id, 'Plan zajęć grupy #' . $course_id, 'karty30/ti/dydaktyk/kurs.php?id=' . $course_id);
    $pdf = ti_pdf_tipdf_new($_codes, 'L', 'A4');
    $pdf->SetAutoPageBreak(true, $_codes ? 30 : 15);   // z kodami margines dolny mieści je nad stopką
    $pdf->SetMargins(12, 12, 12);
    $pdf->AddPage();
    $W = $pdf->GetPageWidth() - 24;

    $pdf->SetFillColor(15, 80, 150); $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont('Helvetica', 'B', 14);
    $pdf->Cell($W, 10, $pl('Plan zajęć — ' . $course['name']), 0, 1, 'L', true);
    $pdf->SetTextColor(0, 0, 0); $pdf->SetFont('Helvetica', '', 8.5);
    $sub = ($org ? $org . '   ·   ' : '') . 'Prowadzący: ' . ($course['instructor_name'] ?: '—');
    $pdf->Cell($W, 5, $pl($sub), 0, 1);
    if ($_meta) {
        $pdf->SetFont('Helvetica', 'B', 8.5);
        $pdf->Cell($W, 5, $pl(implode('   ·   ', $_meta)), 0, 1);
    }
    $pdf->Ln(4);

    if (!$rows_time) {
        $pdf->SetFont('Helvetica', '', 10);
        $pdf->Cell($W, 8, $pl('Brak zaplanowanych terminów — harmonogram nie został jeszcze ustalony.'), 0, 1);
    } else {
        $timeW = 26;
        $dayW  = ($W - $timeW) / 7;
        $rowH  = 14;

        $pdf->SetFillColor(224, 232, 244); $pdf->SetDrawColor(190, 205, 225);
        $pdf->SetFont('Helvetica', 'B', 9);
        $pdf->Cell($timeW, 8, $pl('Godzina'), 1, 0, 'C', true);
        foreach ($DOW_COLS as $dlabel) $pdf->Cell($dayW, 8, $pl($dlabel), 1, 0, 'C', true);
        $pdf->Ln();

        foreach ($rows_time as $tk => $t) {
            $label = substr((string)$t['from'], 0, 5) . '–' . substr((string)$t['to'], 0, 5);
            $y0 = $pdf->GetY();
            if ($y0 > $pdf->GetPageHeight() - 30) { $pdf->AddPage(); $y0 = $pdf->GetY(); }
            $pdf->SetFont('Helvetica', 'B', 9); $pdf->SetFillColor(245, 248, 255);
            $pdf->Cell($timeW, $rowH, $pl($label), 1, 0, 'C', true);
            foreach (array_keys($DOW_COLS) as $dow) {
                $slot = $grid[$tk][$dow] ?? null;
                $x = $pdf->GetX(); $y = $pdf->GetY();
                if ($slot) {
                    $lm = (string)($slot['lesson_method'] ?? '');
                    $lm_label = match ($lm) {
                        'stacjonarna' => 'stacjonarnie',
                        'zdalna_zoom' => 'zdalnie (Zoom)',
                        'zdalna_bbb'  => 'zdalnie (BigBlueButton)',
                        'zdalna_inne' => 'zdalnie',
                        'asynchroniczna' => 'asynchronicznie',
                        default => '',
                    };
                    $pdf->SetFillColor(220, 238, 220);
                    $pdf->Rect($x, $y, $dayW, $rowH, 'F');
                    $pdf->SetXY($x, $y + 2);
                    $pdf->SetFont('Helvetica', 'B', 8);
                    $pdf->MultiCell($dayW, 4, $pl(mb_strimwidth($course['name'], 0, 26, '…')), 0, 'C');
                    if ($lm_label !== '') {
                        $pdf->SetXY($x, $y + $rowH - 5);
                        $pdf->SetFont('Helvetica', '', 6.5); $pdf->SetTextColor(80, 80, 80);
                        $pdf->Cell($dayW, 4, $pl($lm_label), 0, 0, 'C');
                        $pdf->SetTextColor(0, 0, 0);
                    }
                    $pdf->Rect($x, $y, $dayW, $rowH);
                    $pdf->SetXY($x + $dayW, $y);
                } else {
                    $pdf->SetFillColor(255, 255, 255);
                    $pdf->Cell($dayW, $rowH, '', 1, 0, 'C', true);
                }
            }
            $pdf->Ln();
        }

        $pdf->Ln(3);
        $pdf->SetFont('Helvetica', '', 7.5); $pdf->SetTextColor(110, 110, 110);
        $pdf->MultiCell($W, 4, $pl(
            'Plan wyznaczony na podstawie ostatnio zaplanowanych/odbytych terminów — może ulec zmianie. '
          . 'Aktualny harmonogram i ewentualne odwołania zawsze widoczne w panelu kursanta.'), 0, 'L');
    }

    // Lista konkretnych lekcji — odbyte, zaplanowane i odwołane
    if ($LL) {
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', 'B', 12); $pdf->SetTextColor(15, 80, 150);
        $pdf->Cell($W, 8, $pl('Lista zajęć — ' . $course['name']), 0, 1);
        $pdf->SetTextColor(0, 0, 0);
        $cw = [10, 26, 12, 30, 34, $W - 10 - 26 - 12 - 30 - 34 - 38, 38];
        $head = ['Lp.', 'Data', 'Dzień', 'Godziny', 'Forma', 'Temat', 'Status'];
        $hdr = function () use ($pdf, $cw, $head, $pl) {
            $pdf->SetFillColor(224, 232, 244); $pdf->SetDrawColor(190, 205, 225); $pdf->SetFont('Helvetica', 'B', 8.5);
            foreach ($head as $i => $t) $pdf->Cell($cw[$i], 7, $pl($t), 1, 0, 'C', true);
            $pdf->Ln();
        };
        $hdr();
        foreach ($LL as $r) {
            if ($pdf->GetY() > $pdf->GetPageHeight() - 22) { $pdf->AddPage(); $hdr(); }
            $up = $r['upcoming']; $cx = $r['status'] === 'cancelled';
            $pdf->SetFont('Helvetica', $up ? 'B' : '', 8.5);
            $pdf->SetFillColor($up ? 255 : 255, $up ? 249 : 255, $up ? 225 : 255);
            if ($cx) $pdf->SetTextColor(160, 30, 30);
            $vals = [(string)$r['n'], $r['date'], $r['dow'], $r['time'], $r['method'], mb_strimwidth($r['topic'], 0, 70, '…'), $r['status_label']];
            foreach ($vals as $i => $v) $pdf->Cell($cw[$i], 6.5, $pl($v), 1, 0, in_array($i, [5], true) ? 'L' : 'C', $up);
            $pdf->Ln();
            $pdf->SetTextColor(0, 0, 0);
        }
        $pdf->Ln(2);
        $pdf->SetFont('Helvetica', '', 7.5); $pdf->SetTextColor(110, 110, 110);
        $pdf->Cell($W, 4, $pl('Pogrubione, podświetlone wiersze to zajęcia zaplanowane (nadchodzące). Terminy mogą ulec zmianie.'), 0, 1);
    }

    $pdf->SetAutoPageBreak(false);
    $pdf->SetY(-15);
    $pdf->SetFont('Helvetica', '', 7); $pdf->SetTextColor(130, 130, 130);
    $pdf->Cell($W, 4, $pl('Wygenerowano: ' . date('d.m.Y H:i') . ' przez ' . ($me['name'] ?? '')), 0, 0, 'L');

    $fname = ti_export_filename($course_id, 'plan_zajec', 'pdf');
    ti_print_log_add('harmonogram_pdf', 'Plan zajęć (dla ucznia/rodzica) — ' . $course['name'], $course_id, 0, [], $me);
    $pdfData = $pdf->Output('S');
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $fname . '"');
    header('Content-Length: ' . strlen($pdfData));
    echo $pdfData;
    exit;
} catch (\Throwable $e) {
    error_log('[harmonogram_pdf] ' . $e->getMessage());
    if (!headers_sent()) { http_response_code(500); header('Content-Type: text/plain; charset=UTF-8'); }
    echo 'Błąd generowania PDF: ' . $e->getMessage();
    exit;
}
