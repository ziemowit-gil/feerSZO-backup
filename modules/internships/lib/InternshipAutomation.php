<?php
/**
 * modules/internships/lib/InternshipAutomation.php — automaty modułu „Praktyki i Staże” (agent cron/agents/internships.php).
 *
 * Mietek (terminy, jak AccountWarden): alert 14 i 3 dni przed end_date (praktykant + opiekun), wygasające badania i ubezpieczenie
 * (opiekun, 14 dni przed), wyłączenie dostępu do panelu WWW po end_date + karencja (unieważnienie tokenów, odebranie roli
 * „praktykant” w Logto, gdy skonfigurowano praktyki_logto_role_id). Każdy alert raz na datę (alert_flags).
 * Gosposia (RODO): odrzuceni / anulowani po retention_until — czyszczenie pól praktyki, usunięcie plików, anonimizacja kartoteki CRM
 * przez crm_privacy_execute (szanuje blokady prawne), wpis do niezmienialnego rejestru RODO (AuditLogger) i audit_log.
 * Tryb retencji: ustawienie praktyki_retention_mode = preview (domyślnie: tylko raport) | live.
 */
declare(strict_types=1);

require_once __DIR__ . '/InternshipService.php';
require_once __DIR__ . '/InternshipDocs.php';
require_once dirname(__DIR__, 3) . '/includes/mail_queue.php';
require_once dirname(__DIR__, 2) . '/sso_logto/lib/SsoConfig.php';

final class InternshipAutomation
{
    /** @return array<string,int> liczniki do logu crona */
    public static function run(): array
    {
        internshipsMigrate();
        return self::deadlines() + self::closeAccess() + self::retention();
    }

    // ── Mietek: terminy ───────────────────────────────────────────────────────

    public static function deadlines(): array
    {
        $out = ['alert_end' => 0, 'alert_docs' => 0];
        $today = date('Y-m-d');
        foreach ([14, 3] as $days) {
            $date = date('Y-m-d', strtotime("+{$days} days"));
            foreach (db_all("SELECT id FROM internships WHERE status = 'w_trakcie' AND end_date = ?", [$date]) as $r) {
                $i = InternshipService::find((int)$r['id']);
                if (!$i || !self::flag($i, "end{$days}:{$i['end_date']}")) continue;
                $left = (float)$i['required_hours'] - (float)$i['completed_hours'];
                $txt = "Praktyka kończy się za {$days} dni ({$i['end_date']}). Zatwierdzone godziny: {$i['completed_hours']} z {$i['required_hours']}."
                     . ($left > 0 ? " Brakuje {$left} godz." : '');
                self::mail((string)$i['person_email'], (string)$i['person_name'], "Twoja praktyka kończy się za {$days} dni",
                    $txt . ' Uzupełnij dziennik praktyk w panelu praktyki.feer.org.pl.', (int)$i['id']);
                self::mail((string)$i['supervisor_email'], (string)$i['supervisor_name'], "Praktyka {$i['person_name']} kończy się za {$days} dni",
                    $txt . ' Zatwierdź wpisy w dzienniku i przygotuj zaświadczenie oraz opinię.', (int)$i['id']);
                self::notify($i, "Koniec praktyki za {$days} dni", $txt);
                $out['alert_end']++;
            }
        }
        $soon = date('Y-m-d', strtotime('+14 days'));
        foreach (db_all("SELECT id FROM internships WHERE status IN ('umowa','w_trakcie')
                          AND ((medical_exam_until IS NOT NULL AND medical_exam_until <= ?) OR (insurance_until IS NOT NULL AND insurance_until <= ?))", [$soon, $soon]) as $r) {
            $i = InternshipService::find((int)$r['id']);
            if (!$i) continue;
            foreach (['medical_exam_until' => 'Badania lekarskie', 'insurance_until' => 'Ubezpieczenie NNW'] as $col => $label) {
                if (!$i[$col] || $i[$col] > $soon || !self::flag($i, "{$col}:{$i[$col]}")) continue;
                $txt = $label . ($i[$col] < $today ? ' wygasło ' : ' wygasa ') . $i[$col] . " — {$i['person_name']}. Bez ważnego dokumentu praktykant nie powinien wykonywać zadań.";
                self::mail((string)$i['supervisor_email'], (string)$i['supervisor_name'], $label . ': ' . $i['person_name'], $txt, (int)$i['id']);
                self::notify($i, $label . ' do odnowienia', $txt);
                $out['alert_docs']++;
            }
        }
        $out['alert_original'] = 0;
        foreach (db_all("SELECT d.id, d.internship_id, d.title, d.original_due FROM internship_documents d JOIN internships i ON i.id = d.internship_id
                          WHERE d.original_due IS NOT NULL AND d.original_due < ? AND d.original_received_at IS NULL AND i.anonymized_at IS NULL", [$today]) as $d) {
            $i = InternshipService::find((int)$d['internship_id']);
            if (!$i || !self::flag($i, "orig{$d['id']}:{$d['original_due']}")) continue;
            $txt = internshipNumber((int)$i['id']) . " — {$i['person_name']}: nie dotarł oryginał dokumentu „{$d['title']}” (termin {$d['original_due']}).";
            InternshipService::notifyCoordinators('Brak oryginału dokumentu praktyki', $txt, (int)$i['id']);
            self::mail((string)$i['person_email'], (string)$i['person_name'], 'Przypomnienie: oryginał podania ' . internshipNumber((int)$i['id']),
                "Nie otrzymaliśmy jeszcze oryginału dokumentu „{$d['title']}”. Wyślij go pocztą na adres: " . INTERNSHIP_POSTAL_ADDRESS
                . ', dopisując na kopercie numer ' . internshipNumber((int)$i['id']) . '. Jeśli już wysłano, zignoruj tę wiadomość.', (int)$i['id']);
            $out['alert_original']++;
        }
        return $out;
    }

    /** Wyłączenie panelu WWW po zakończeniu (end_date + karencja na uzupełnienie dziennika) albo po zmianie statusu. */
    public static function closeAccess(): array
    {
        $grace = max(0, (int)SsoConfig::get('praktyki_access_grace_days', '7'));
        $limit = date('Y-m-d', strtotime("-{$grace} days"));
        $n = 0;
        foreach (db_all("SELECT id, logto_user_id FROM internships WHERE portal_access = 1
                          AND (status IN ('zakonczone','odrzucone','anulowane') OR (end_date IS NOT NULL AND end_date < ?))", [$limit]) as $r) {
            $id = (int)$r['id'];
            db()->prepare("UPDATE internships SET portal_access = 0 WHERE id = ?")->execute([$id]);
            InternshipService::revokeTokens($id);
            $roleId = SsoConfig::get('praktyki_logto_role_id');
            if ($roleId !== '' && $r['logto_user_id'] && SsoConfig::logtoConfigured()) {
                $other = db_one("SELECT 1 AS x FROM internships WHERE logto_user_id = ? AND id <> ? AND portal_access = 1", [$r['logto_user_id'], $id]);
                if (!$other) {
                    try {
                        SsoConfig::logto()->request('DELETE', '/api/users/' . rawurlencode((string)$r['logto_user_id']) . '/roles/' . rawurlencode($roleId));
                    } catch (\Throwable $e) {
                        error_log('internships: Logto role remove #' . $id . ': ' . $e->getMessage());
                    }
                }
            }
            InternshipService::event($id, 'dostep', 'Mietek: wyłączono dostęp do panelu WWW (koniec praktyki + ' . $grace . ' dni)');
            audit_log('internships.access.off', ['internship_id' => $id]);
            $n++;
        }
        return ['access_off' => $n];
    }

    // ── Gosposia: retencja RODO ───────────────────────────────────────────────

    public static function retention(): array
    {
        $live = SsoConfig::get('praktyki_retention_mode', 'preview') === 'live';
        $rows = db_all("SELECT * FROM internships WHERE anonymized_at IS NULL AND status IN ('odrzucone','anulowane')
                         AND retention_until IS NOT NULL AND retention_until < date('now')");
        if (!$live) return ['retention_preview' => count($rows)];
        $n = 0;
        foreach ($rows as $i) {
            $id = (int)$i['id'];
            foreach (InternshipService::documents($id) as $d) {
                if ($p = InternshipDocs::absolutePath($d)) @unlink($p);
            }
            db()->prepare("UPDATE internship_documents SET file_path = NULL, title = 'Dokument usunięty (retencja)' WHERE internship_id = ?")->execute([$id]);
            db()->prepare("UPDATE internship_logs SET description = '[usunięto — retencja]' WHERE internship_id = ?")->execute([$id]);
            db()->prepare("UPDATE internships SET accessibility_needs = NULL, motivation = NULL, availability = NULL, field_of_study = NULL,
                               consent_ip = NULL, logto_user_id = NULL, portal_access = 0, anonymized_at = datetime('now') WHERE id = ?")->execute([$id]);
            db()->prepare("DELETE FROM internship_access_tokens WHERE internship_id = ?")->execute([$id]);

            // Kartotekę CRM anonimizujemy tylko, gdy nie łączy jej z Fundacją nic poza tym zgłoszeniem.
            $crm = 'pozostawiona (inne powiązania)';
            $cid = (int)$i['crm_contact_id'];
            $other = db_one("SELECT 1 AS x FROM internships WHERE crm_contact_id = ? AND id <> ? AND anonymized_at IS NULL", [$cid, $id]);
            $c = db_one("SELECT source, person_id FROM crm_contacts WHERE id = ?", [$cid]);
            if (!$other && $c && (string)$c['source'] === 'webform:praktyki' && empty($c['person_id'])) {
                require_once dirname(__DIR__, 3) . '/includes/crm_privacy.php';
                $res = crm_privacy_execute([$cid], 'anonymize', 'Retencja: zgłoszenie na praktykę/staż #' . $id . ' (' . $i['status'] . ')', 'Gosposia (praktyki)');
                $crm = $res['ok'] ? ($res['blocked'] ? 'zablokowana (blokada prawna)' : 'zanonimizowana') : 'błąd: ' . $res['error'];
            }
            self::rodoLog($id, $cid, $crm);
            InternshipService::event($id, 'retencja', 'Gosposia: anonimizacja po ' . $i['retention_until'] . '; CRM: ' . $crm);
            $n++;
        }
        return ['retention_done' => $n];
    }

    private static function rodoLog(int $id, int $contactId, string $crm): void
    {
        try {
            require_once dirname(__DIR__, 2) . '/rodo_register/lib/AuditLogger.php';
            \AuditLogger::log('retention', 'internships', $id, 'accessibility_needs,motivation,availability,field_of_study,consent_ip,documents', null,
                ['crm_contact_id' => $contactId, 'crm' => $crm, 'agent' => 'Gosposia (praktyki)']);
        } catch (\Throwable $e) {
            error_log('internships rodo log: ' . $e->getMessage());
        }
        audit_log('internships.retention', ['internship_id' => $id, 'crm' => $crm]);
    }

    // ── pomocnicze ────────────────────────────────────────────────────────────

    /** Zapisuje flagę alertu; false = alert już wysłany. */
    private static function flag(array $i, string $key): bool
    {
        $f = json_decode((string)$i['alert_flags'], true) ?: [];
        if (isset($f[$key])) return false;
        $f[$key] = date('Y-m-d H:i');
        db()->prepare("UPDATE internships SET alert_flags = ? WHERE id = ?")->execute([json_encode($f), (int)$i['id']]);
        return true;
    }

    private static function mail(string $to, string $name, string $subject, string $text, int $id): void
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return;
        $html = '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')) . '</p><p>Fundacja FEER — Praktyki i Staże</p>';
        mail_queue_add($to, $name, $subject, $html, $text, 'internship', $id);
    }

    private static function notify(array $i, string $title, string $body): void
    {
        if (empty($i['supervisor_id'])) return;
        try {
            require_once dirname(__DIR__, 3) . '/includes/notifications.php';
            notif_create((int)$i['supervisor_id'], 'internship', $title, $body, rtrim(APP_URL, '/') . '/modules/internships/router.php?_route=/' . (int)$i['id']);
        } catch (\Throwable $e) {}
    }
}
