<?php
/**
 * modules/cron_dispatcher/logic/registry.php — rejestr agentów CRON.
 *
 * Przeniesiony 1:1 z cron/dispatcher.php, żeby panel admina
 * (admin/cron_dispatcher.php) mógł go czytać bez uruchamiania agentów.
 * To są wartości DOMYŚLNE — nadpisania z panelu (włącz/wyłącz, interwał, okno
 * godzinowe) leżą w tabeli cron_agent_overrides i nakłada je
 * cron_dispatcher_effective() (logic/cron_dispatcher.php).
 *
 * Nowego agenta dopisuj TUTAJ (nie w dispatcher.php).
 */

/**
 * Interwał dla sync_m365: normalnie co 15 min, ale gdy istnieje umowa
 * z aktywnym/właśnie upłynniętym okresem ochronnym po rozwiązaniu (patrz
 * includes/termination.php::decide_termination(), m365_deactivate_after),
 * skracamy do 5 min — żeby konto M365/SZO wyłączyło się szybko po
 * zakończeniu 4h okresu, a nie czekało do kolejnych 15 min.
 */
function _dispatcher_sync_m365_interval(): int {
    $normal = 900;   // 15 min
    $fast   = 300;    // 5 min
    $tables = ['umowy_wolontariat', 'umowy_zlecenie', 'umowy_dzielo'];
    foreach ($tables as $table) {
        try {
            $row = db_one(
                "SELECT 1 FROM {$table}
                 WHERE m365_konto = 1 AND m365_konto_aktywne = 1
                   AND m365_deactivate_after IS NOT NULL
                   AND m365_deactivate_after > datetime('now', '-1 hour')
                 LIMIT 1"
            );
            if ($row) return $fast;
        } catch (\Throwable $e) {
            // Kolumna/tabela może jeszcze nie istnieć (samonaprawa schematu
            // przy pierwszym użyciu modułu wniosków o rozwiązanie) — pomijamy.
        }
    }
    return $normal;
}

/** @return array<string,array{file:string,interval:int|string,schedule?:array{0:int,1:int},args?:string}> */
function cron_dispatcher_registry(): array
{
    $cronDir = dirname(__DIR__, 3) . '/cron';

    // ── Rejestr agentów ───────────────────────────────────────────────────────
    // interval: minimalna przerwa między uruchomieniami (sekundy)
    // schedule: opcjonalne ograniczenie godzinowe [H_start, H_end] — tylko w tym zakresie
    $AGENTS = [
        'mail_queue' => [
            'file'     => $cronDir . '/mail_queue.php',
            'interval' => 300,          // co 5 min
        ],
        'sms_deferred' => [
            'file'     => $cronDir . '/sms_deferred.php',
            'interval' => 300,          // co 5 min — SMS-y odłożone w ciszy nocnej (22–7) wychodzą od 7:00
            'schedule' => [7, 22],
        ],
        'ti_bbb_presence' => [
            'file'     => $cronDir . '/ti_bbb_presence.php',
            'interval' => 60,           // co minutę — kto jest w pokojach BBB grup TI (podpowiedź listy obecności)
        ],
        'ti_bbb_logto_roles' => [
            'file'     => $cronDir . '/ti_bbb_logto_roles.php',
            'interval' => 3600,         // co godzinę — rola bbb-prowadzacy w Logto dla prowadzących TI (Greenlight)
        ],
        'sms_sendly_watch' => [
            'file'     => $cronDir . '/sms_sendly_watch.php',
            'interval' => 120,          // co 2 min — SMS-y Sendly bez potwierdzenia doręczenia → ponownie przez innego operatora
        ],
        'ext_agent' => [
            'file'     => $cronDir . '/ext_agent.php',
            'interval' => 120,          // co 2 min — kolejka stempli i sprzątanie
        ],
        'pp_bank_autopost' => [
            'file'     => $cronDir . '/pp_bank_autopost.php',
            'interval' => 86400,        // raz dziennie — księgowanie wpłat na numery wirtualne na koniec dnia
            'schedule' => [20, 22],     // od 20:00
        ],
        'pp_notice_send' => [
            'file'     => $cronDir . '/pp_notice_send.php',
            'interval' => 600,          // co 10 min — wysyła zatwierdzone powiadomienia o numerze rachunku po terminie (08:00)
            'schedule' => [8, 20],      // tylko w ciągu dnia
        ],
        'tasks_reminder' => [
            'file'     => $cronDir . '/tasks_due_reminder.php',
            'interval' => 86400,        // raz dziennie
            'schedule' => [7, 9],       // między 7:00 a 9:00
        ],
        'crm_janitor' => [
            'file'     => $cronDir . '/crm_janitor.php',
            'interval' => 86400,        // raz na dobę
            'schedule' => [2, 4],       // w nocy — przechodzi całą kartotekę
        ],
        'crm_activities_reminder' => [
            'file'     => $cronDir . '/crm_activities_reminder.php',
            'interval' => 86400,        // raz dziennie
            'schedule' => [7, 9],       // między 7:00 a 9:00 — zanim ktoś zacznie dzwonić
        ],
        'tasks_mail_reply' => [
            'file'     => $cronDir . '/tasks_mail_reply.php',
            'interval' => 300,          // co 5 min — odpowiedzi e-mailem → komentarze (tylko gdy włączone)
        ],
        'tasks_due_soon' => [
            'file'     => $cronDir . '/tasks_due_soon.php',
            'interval' => 900,          // co 15 min — przypomnienie ~1 h przed godziną terminu
        ],
        'tasks_digest' => [
            'file'     => $cronDir . '/tasks_digest.php',
            'interval' => 86400,        // raz dziennie — podsumowanie zamiast pojedynczych maili
            'schedule' => [16, 18],     // po południu, pod koniec dnia pracy
        ],
        'tasks_recurring' => [
            'file'     => $cronDir . '/tasks_recurring.php',
            'interval' => 86400,
            'schedule' => [6, 8],
        ],
        'tasks_mail_intake' => [
            'file'     => $cronDir . '/tasks_mail_intake.php',
            'interval' => 300,          // co 5 min — skrzynki obszarów: e-maile → zadania (tasks/lib/tasksMail.php)
        ],
        'crm_mail_sweep' => [
            'file'     => $cronDir . '/crm_mail_sweep.php',
            'interval' => 300,          // co 5 min — Skrzynka CRM: „poza biurem” (odpinanie), autoodpowiedzi z godzinami pracy, powiadomienia obserwatorów
        ],
        'helpdesk_mail_intake' => [
            'file'     => $cronDir . '/helpdesk_mail_intake.php',
            'interval' => 300,          // co 5 min — skrzynki Helpdesku: e-maile → zgłoszenia (modules/helpdeskMail)
        ],
        'helpdesk_rules' => [
            'file'     => $cronDir . '/helpdesk_rules.php',
            'interval' => 3600,         // co godzinę — reguły czasowe Helpdesku (modules/helpdeskRules)
        ],
        'helpdesk_autoescalate' => [
            'file'     => $cronDir . '/helpdesk_autoescalate.php',
            'interval' => 3600,         // co godzinę — automatyczne podbicia po przekroczeniu SLA (modules/helpdeskEscalation)
        ],
        'crm_categories' => [
            'file'     => $cronDir . '/crm_categories.php',
            'interval' => 21600,        // co 6 godzin — kategorie kontaktów CRM wyliczane z umów, darowizn, faktur (includes/crmCategories.php)
        ],
        'tasks_sla' => [
            'file'     => $cronDir . '/tasks_sla.php',
            'interval' => 3600,         // co godzinę — eskalacje SLA zadań (tasks/lib/tasksSla.php)
        ],
        'tasks_archive' => [
            'file'     => $cronDir . '/tasks_archive.php',
            'interval' => 86400,        // raz dziennie
            'schedule' => [3, 5],       // między 3:00 a 5:00
        ],
        'ti_harmonogram_cleanup' => [
            'file'     => $cronDir . '/ti_harmonogram_cleanup.php',
            'interval' => 86400,        // raz dziennie — kasuje stare pliki harmonogramów z maili TI (>30 dni, nieużywane w kolejce)
            'schedule' => [3, 5],       // w nocy
        ],
        'tasks_nozbe_sync' => [
            'file'     => $cronDir . '/tasks_nozbe_sync.php',
            'interval' => 900,          // co 15 min — per-user push do Nozbe, patrz includes/task_nozbe.php
        ],
        'tasks_todoist_sync' => [
            'file'     => $cronDir . '/tasks_todoist_sync.php',
            'interval' => 900,          // co 15 min — Zadania ↔ Todoist per użytkownik, patrz includes/task_todoist.php
        ],
        'tasks_notification_worker' => [
            'file'     => $cronDir . '/tasks_notification_worker.php',
            'interval' => 120,          // co 2 minuty — przetwarza kolejkę powiadomień
        ],
        'sync_m365' => [
            'file'     => $cronDir . '/sync_m365.php',
            'interval' => '_dispatcher_sync_m365_interval', // 15 min normalnie, 5 min po terminacjach (patrz wyżej)
        ],
        'kdok_cleanup' => [
            'file'     => $cronDir . '/kdok_cleanup.php',
            'interval' => 604800,       // raz w tygodniu
            'schedule' => [2, 4],       // między 2:00 a 4:00
        ],
        'contract_auto_complete' => [
            'file'     => $cronDir . '/contract_auto_complete.php',
            'interval' => 86400,        // raz dziennie
            'schedule' => [4, 6],       // między 4:00 a 6:00
        ],
        'campaign_send' => [
            'file'     => $cronDir . '/campaign_send.php',
            'interval' => 60,           // co minutę
        ],
        'bulk_email' => [
            'file'     => $cronDir . '/bulk_email_process.php',
            'interval' => 60,           // co minutę
        ],
        'contract_expiry' => [
            'file'     => $cronDir . '/contract_expiry_reminder.php',
            'interval' => 86400,
            'schedule' => [8, 10],
        ],
        'pelnomocnictwa_expiry' => [
            'file'     => $cronDir . '/pelnomocnictwa_expiry_reminder.php',
            'interval' => 86400,        // raz dziennie
            'schedule' => [8, 10],      // między 8:00 a 10:00
        ],
        'gdpr_clauses_review' => [
            'file'     => $cronDir . '/gdpr_clauses_review.php',
            'interval' => 86400,        // raz dziennie (przypomnienie raz na termin przeglądu)
            'schedule' => [8, 10],      // między 8:00 a 10:00
        ],
        'backup_monitor' => [
            'file'     => $cronDir . '/backup_monitor.php',
            'interval' => 86400,        // raz dziennie
            'schedule' => [7, 9],       // rano — RPO + weryfikacja integralności kopii
        ],
        'termination_milestone_reminder' => [
            'file'     => $cronDir . '/termination_milestone_reminder.php',
            'interval' => 86400,        // raz dziennie
            'schedule' => [8, 10],      // między 8:00 a 10:00
        ],
        'szkolenia_notifier' => [
            'file'     => $cronDir . '/agents/szkolenia_notifier.php',
            'interval' => 86400,        // sprawdza codziennie, wysyła raz w miesiącu (po 25. dniu)
            'schedule' => [9, 11],      // między 9:00 a 11:00
        ],
        'volunteer_account_reminder' => [
            'file'     => $cronDir . '/volunteer_account_reminder.php',
            'interval' => 86400,        // raz dziennie
            'schedule' => [8, 10],      // między 8:00 a 10:00
        ],
        'guardian_consent_renewal' => [
            'file'     => $cronDir . '/guardian_consent_renewal.php',
            'interval' => 86400,        // raz dziennie
            'schedule' => [7, 9],       // między 7:00 a 9:00
        ],
        'minor_volunteer_periodic_verification' => [
            'file'     => $cronDir . '/minor_volunteer_periodic_verification.php',
            'interval' => 86400,        // raz dziennie (cykl 90-dniowy sprawdzany wewnątrz)
            'schedule' => [8, 10],      // między 8:00 a 10:00
        ],
        'never_logged_in_reminder' => [
            'file'     => $cronDir . '/agents/never_logged_in_reminder.php',
            'interval' => 86400,        // raz dziennie
            'schedule' => [9, 11],      // między 9:00 a 11:00
        ],
        'zus_reminder' => [
            'file'     => $cronDir . '/zus_reminder.php',
            'interval' => 86400,        // raz dziennie
            'schedule' => [8, 10],      // między 8:00 a 10:00
        ],
        'ezd_reminder' => [
            'file'     => $cronDir . '/ezd_deadline_reminder.php',
            'interval' => 86400,        // raz dziennie
            'schedule' => [7, 9],       // między 7:00 a 9:00
        ],
        'postivo_status_sync' => [
            'file'     => $cronDir . '/postivo_status_sync.php',
            'interval' => 10800,        // co 3 godziny — Postivo przetwarza asynchronicznie
        ],
        'postivo_dispatch_batch' => [
            'file'     => $cronDir . '/postivo_dispatch_batch.php',
            'interval' => 86400,        // raz dziennie — zbiorcza wysyłka wpisów RPW-W
            'schedule' => [16, 17],     // zakolejkowanych w ciągu dnia (status "Przetwarzanie - Postivo")
        ],
        'process_m365_queue' => [
            'file'     => $cronDir . '/process_m365_queue.php',
            'interval' => 300,          // co 5 min
        ],
        'sync_m365_reverse' => [
            'file'     => $cronDir . '/sync_m365_reverse.php',
            'interval' => 3600,         // co godzinę
            'schedule' => [1, 23],
        ],
        'sync_ldap' => [
            'file'     => $cronDir . '/sync_ldap.php',
            'interval' => 3600,         // co godzinę
            'schedule' => [1, 23],
        ],
        'k30_m365_expire' => [
            'file'     => $cronDir . '/k30_m365_expire.php',
            'interval' => 86400,        // raz dziennie
            'schedule' => [2, 5],       // między 2:00 a 5:00
        ],
        'k30_ti_billing_autoissue' => [
            'file'     => $cronDir . '/k30_ti_billing_autoissue.php',
            'interval' => 86400,        // raz dziennie (skrypt działa tylko w pierwszy dzień miesiąca, za miesiąc poprzedni)
            'schedule' => [21, 23],     // wieczorem pierwszego dnia miesiąca
        ],
        'edok_monthly_archive' => [
            'file'     => $cronDir . '/edok_monthly_archive.php',
            'interval' => 86400,        // raz dziennie (skrypt działa tylko w pierwszy dzień miesiąca, za miesiąc poprzedni — Uchwała 5/2026 §7)
            'schedule' => [21, 23],     // wieczorem pierwszego dnia miesiąca
        ],
        'edok_digest' => [
            'file'     => $cronDir . '/agents/edokDigest.php',
            'interval' => 82800,        // raz dziennie (23 h bez dryfu) — poranne podsumowanie EODoK na adresy z edok_digest_emails
            'schedule' => [7, 8],
        ],
        'edok_ksef_auto' => [
            'file'     => $cronDir . '/agents/edokKsefAuto.php',
            'interval' => 10800,        // co 3 godziny — faktury z KSeF (sprzedaż i zakupy, 30 dni) do EODoK, duplikaty do poczekalni, ponowne dopasowanie wyciągów
            'schedule' => [6, 22],
        ],
        'edok_queue_mail' => [
            'file'     => $cronDir . '/edok_queue_mail.php',
            'interval' => 300,          // co 5 min — załączniki z e-maili do Kolejki do opisu EODoK
            'schedule' => [6, 23],
        ],
        'ti_lesson_reminders' => [
            'file'     => $cronDir . '/ti_lesson_reminders.php',
            'interval' => 86400,        // raz dziennie — SMS o zajęciach zaplanowanych na jutro
            'schedule' => [8, 10],
        ],
        'ti_week_digest' => [
            'file'     => $cronDir . '/ti_week_digest.php',
            'interval' => 82800,        // 23 h: start o 7:00 bez dryfu; skrypt sam wysyła tylko w poniedziałki
            'schedule' => [7, 8],       // okno 7:00–8:00 (po ciszy nocnej SMS) — poniedziałkowe „Zajęcia w tym tygodniu” (e-mail + SMS); wyłączone, póki nie włączy kierownik
        ],
        'ti_payment_reminders' => [
            'file'     => $cronDir . '/ti_payment_reminders.php',
            'interval' => 82800,        // 23 h: start o 7:00 bez dryfu (przy 86400 przesuwałby się o minutę dziennie — dyspozytor tyka co minutę)
            'schedule' => [7, 8],       // okno 7:00–8:00 — przypomnienia o braku wpłaty za zajęcia TI (e-mail + SMS); wyłączone, póki ich nie włączy kierownik
        ],
        'ti_transfers' => [
            'file'     => $cronDir . '/ti_transfers.php',
            'interval' => 82800,        // 23 h: start o 6:00 bez dryfu
            'schedule' => [6, 7],       // okno 6:00–7:00 — zaplanowane przeniesienia uczestników między grupami (data startu = dziś)
        ],
        'ti_hours_alerts' => [
            'file'     => $cronDir . '/ti_hours_alerts.php',
            'interval' => 82800,        // 23 h: start o 7:00 bez dryfu
            'schedule' => [7, 8],       // okno 7:00–8:00 — przypomnienia o kończącej się puli godzin (e-mail); wyłączone, póki nie włączy kierownik
        ],
        'ti_license_billing' => [
            'file'     => $cronDir . '/ti_license_billing.php',
            'interval' => 82800,        // 23 h: start o 7:00 bez dryfu (jak ti_payment_reminders)
            'schedule' => [7, 8],       // okno 7:00–8:00 — przypomnienia o miesięcznym rozliczeniu licencji TI (dzień przed terminem)
        ],
        'ti_lesson_control' => [
            'file'     => $cronDir . '/ti_lesson_control.php',
            'interval' => 3600,         // co godzinę — Kontrola Lekcji i Wpisów: statusy wpisów (PRAWIDŁOWY / BRAK_WPISU / NIEPEŁNY / OPÓŹNIONY)
            'schedule' => [6, 23],      // + przypomnienia prowadzącym (raz dziennie) i raport kierownika (raz na okres) — oba wyłączone, póki nie włączy kierownik
        ],
        'ti_student_folder_expiry' => [
            'file'     => $cronDir . '/ti_student_folder_expiry.php',
            'interval' => 82800,        // 23 h, start o 7:00 bez dryfu
            'schedule' => [7, 8],       // przypomnienia o kończącej się ważności dokumentów w teczkach kursantów; wyłączone, póki ich nie włączy kierownik
        ],
        'ti_product_reminders' => [
            'file'     => $cronDir . '/ti_product_reminders.php',
            'interval' => 82800,        // 23 h: start o 8:00 bez dryfu
            'schedule' => [8, 9],       // okno 8:00–9:00 — przypomnienia o wygasających domenach i hostingu kursantów TI (e-mail + zestawienie dla admina)
        ],
        'esign_reminders' => [
            'file'     => $cronDir . '/agents/esignReminders.php',
            'interval' => 82800,        // 23 h: start o 9:00 bez dryfu
            'schedule' => [9, 10],      // okno 9:00–10:00 — przypomnienia o niepodpisanych dokumentach (/podpis) i ostrzeżenie nadawcy przed terminem
        ],
        'ti_auto_rm' => [
            'file'     => $cronDir . '/agents/tiAutoRm.php',
            'interval' => 82800,        // 23 h: start o 6:00 bez dryfu
            'schedule' => [6, 7],       // okno 6:00–7:00 — RM za poprzedni miesiąc dla uczestników, którzy o to poprosili (od 5. dnia miesiąca)
        ],
        'zlecenie_okres_rozliczenia' => [
            'file'     => $cronDir . '/agents/zlecenieOkresRozliczenia.php',
            'interval' => 82800,        // 23 h: start o 6:00 bez dryfu
            'schedule' => [6, 7],       // okno 6:00–7:00 — zlecenia > 1 mies.: status „okres do rozliczenia” + przypomnienia o zamknięciu miesiąca (dni 1, 8, 15)
        ],
        'us_przelewy_reminders' => [
            'file'     => $cronDir . '/agents/usPrzelewyReminders.php',
            'interval' => 82800,        // 23 h: start o 7:00 bez dryfu
            'schedule' => [7, 8],       // okno 7:00–8:00 — terminy zobowiązań podatkowych (Przelewy do US); wyłączone, póki w module nie ma adresów e-mail
        ],
        'ti_licencje_reminders' => [
            'file'     => $cronDir . '/agents/tiLicenseReminders.php',
            'interval' => 82800,        // 23 h: start o 7:00 bez dryfu
            'schedule' => [7, 8],       // okno 7:00–8:00 — terminy 7 dni w sprawach licencji AM5/AM7 (oświadczenia, podpis AM7, alert dla biura); wyłączone, póki nie włączy kierownik
        ],
        'claude_billing' => [
            'file'     => $cronDir . '/agents/claudeBilling.php',
            'interval' => 3600,         // co godzinę w oknie 6–22: naliczenia (kurs PKO BP, faktura w Fakturowni), wpłaty z Fakturowni, przypomnienia, wstrzymania
            'schedule' => [6, 22],
        ],
        'ti_licencje_packages' => [
            'file'     => $cronDir . '/agents/tiLicensePackages.php',
            'interval' => 120,          // co 2 min — pakiety poprawionych druków AM po zatwierdzonych korektach AMSK (5 min od zatwierdzenia), ZIP z hasłem do osoby i kierownika
        ],
        'noclegi_instructions' => [
            'file'     => $cronDir . '/agents/noclegiInstructions.php',
            'interval' => 21600,        // co 6 h — instrukcja zameldowania z kodami N dni przed przyjazdem (e-mail przez kolejkę); wyłączone ustawieniem nocl_mail_instruction = 0
            'schedule' => [7, 13, 19],
        ],
        'ti_lodging_changes' => [
            'file'     => $cronDir . '/agents/tiLodgingChanges.php',
            'interval' => 43200,        // co 12 h — zmiana terminów szkoleń z zaznaczonym noclegiem kadry (e-mail do biura); wyłączone, póki nie ustawiono adresu
            'schedule' => [7, 20],
        ],
        'ti_exam_notify' => [
            'file'     => $cronDir . '/agents/ti_exam_notify.php',
            'interval' => 3600,         // co godzinę — powiadomienia o otwarciu egzaminu i o zamknięciu w ciągu 24 h (e-mail + SMS), każde raz; wyłączone, póki nie włączy kierownik
            'schedule' => [8, 20],      // tylko w ciągu dnia
        ],
        'backup' => [
            'file'     => $cronDir . '/agents/backup.php',
            'interval' => 14400,        // co 4h — backup przyrostowy (lokalny)
        ],
        'sp_backup_incremental' => [
            'file'     => $cronDir . '/agents/sp_backup_incremental.php',
            'interval' => 21600,        // co 6h — backup przyrostowy na SharePoint
        ],
        'sp_backup_full' => [
            'file'     => $cronDir . '/agents/sp_backup_full.php',
            'interval' => 86400,        // raz dziennie — pełny backup systemu na SharePoint
            'schedule' => [1, 3],       // w nocy
        ],
        'backup_remote' => [
            'file'     => $cronDir . '/agents/backup_remote.php',
            'interval' => 3600,         // co godzinę — nowe kopie lokalne na serwer zdalny SFTP/rsync (obok SharePointa, niezależnie); pierwsza wysyłka = pełna; wyłączone, póki admin nie włączy w Kopiach zapasowych
        ],
        'dhosting_copy' => [
            'file'     => $cronDir . '/agents/dhosting_copy.php',
            'interval' => 300,          // co 5 min — kopiowanie poczty M365 → dhosting (migrator), porcja ~4 min; niedostępność = ponowienie zadania za 6 h; bez zadań pomija
        ],
        'sso_cloud_files' => [
            'file'     => $cronDir . '/agents/sso_cloud_files.php',
            'interval' => 300,          // co 5 min — kopiowanie plików OneDrive → chmura Nextcloud/ownCloud (modules/sso_logto), porcja ~4 min; niedostępność = ponowienie za 6 h; bez zadań pomija
        ],
        'cloud_pim' => [
            'file'     => $cronDir . '/agents/cloud_pim.php',
            'interval' => 300,          // co 5 min — kalendarze i kontakty Microsoft 365 → kopia (zaszyfrowane .ics/.vcf) → chmura Nextcloud (modules/cloudDav/logic/PimImport.php), porcja ~4 min; bez zadań pomija
        ],
        'crm_cloud_sync' => [
            'file'     => $cronDir . '/agents/crmCloudSync.php',
            'interval' => 900,          // co 15 min — kontakty CRM (książka „Kontakty CRM”) i wydarzenia CRM osoby (kalendarz „CRM”) → chmura Nextcloud (modules/crmCloud), bez zmian pomija; wyłącznik crm_cloud_sync_enabled
        ],
        'sso_cloud_teams' => [
            'file'     => $cronDir . '/agents/sso_cloud_teams.php',
            'interval' => 120,          // co 2 min — zespoły i obszary robocze z Zadań → grupy „szo-zespol-{id}” / „szo-obszar-{id}” w chmurze (modules/sso_logto/logic/CloudTeamsSync.php); bez zmian same odczyty; bez chmury pomija
        ],
        'ws_cloud_shares' => [
            'file'     => $cronDir . '/agents/ws_cloud_shares.php',
            'interval' => 3600,         // co 1 h — folder obszaru Zadań w chmurze udostępniony członkom obszaru (modules/wsCloud); bez chmury pomija
        ],
        'ezd_store_sync' => [
            'file'     => $cronDir . '/agents/ezd_store_sync.php',
            'interval' => 600,          // co 10 min — zaległe kopie dokumentów EZD na FTP i do chmury (modules/ezdStorage): po awarii celu i pliki sprzed włączenia; porcja do 200 plików / ~4 min; bez celów pomija
        ],
        'dhosting_suspend' => [
            'file'     => $cronDir . '/agents/dhosting_suspend.php',
            'interval' => 3600,         // co godzinę — skrzynki pocztowe zawieszane 2 dni po wygaśnięciu umowy (bez powiadomienia); dhosting_contract_suspend=0 wyłącza
        ],
        'rodo_authorizations' => [
            'file'     => $cronDir . '/agents/rodoAuthorizations.php',
            'interval' => 3600,         // co godzinę — upoważnienia RODO (wygaszanie, cofanie po dezaktywacji konta) i historia zgód
        ],
        'rodo_retention' => [
            'file'     => $cronDir . '/agents/rodoRetention.php',
            'interval' => 86400,        // raz na dobę — retencja RODO (tylko reguły z „auto”, gdy włączony wyłącznik w Obsłudze RODO → Retencja)
            'schedule' => [2, 5],       // w nocy
        ],
        'warden' => [
            'file'     => $cronDir . '/agents/warden.php',
            'interval' => 86400,        // raz na dobę — AccountWarden („Mietek”): ostrzeżenia i blokada kont bez logowania (Logto + SZO); wyłącznik w panelu /modules/warden/router.php
            'schedule' => [9, 12],      // w godzinach pracy, żeby e-maile i SMS-y nie szły w nocy
        ],
        'internships' => [
            'file'     => $cronDir . '/agents/internships.php',
            'interval' => 86400,        // raz na dobę — Praktyki i Staże: alerty terminów (Mietek), wyłączenie panelu WWW po zakończeniu, retencja RODO odrzuconych (Gosposia)
            'schedule' => [9, 12],      // w godzinach pracy — alerty e-mail
        ],
        'login_sentry' => [
            'file'     => dirname(__DIR__, 3) . '/bin/login_sentry.php',
            'interval' => 21600,        // co 6 h — LoginSentry („Staszek”): ocena IP logowań SZO + Logto, przy podejrzanym zawieszenie konta i e-mail do administratora; tryb off/preview/live w panelu /modules/login_sentry/router.php
        ],
        'backup_remote_full' => [
            'file'     => $cronDir . '/agents/backup_remote_full.php',
            'interval' => 86400,        // raz dziennie — pełna kopia na serwer zdalny, gdy minął ustawiony okres (doba / 7 dni) + retencja na serwerze
            'schedule' => [3, 5],       // w nocy, po pełnym backupie SharePoint
        ],
        'sync_crm_volunteers' => [
            'file'     => $cronDir . '/sync_crm_volunteers.php',
            'interval' => 86400,        // raz dziennie
            'schedule' => [3, 5],       // między 3:00 a 5:00
        ],
        'outlook_calendar_sync' => [
            'file'     => $cronDir . '/outlook_calendar_sync.php',
            'interval' => 3600,         // co godzinę
            'schedule' => [6, 23],      // w godzinach pracy
        ],
        'sync_users_to_test' => [
            'file'     => $cronDir . '/sync_users_to_test.php',
            'interval' => 3600,         // co godzinę
        ],
        'crm_inbox_watch' => [
            'file'     => $cronDir . '/crm_inbox_watch.php',
            'interval' => 600,          // co 10 min
            'schedule' => [6, 23],      // w godzinach pracy
        ],
        'poczta_dispatch' => [
            'file'     => $cronDir . '/poczta_dispatch.php',
            'interval' => 600,          // co 10 min — generuje zadania skanowania skrzynek
            'schedule' => [6, 23],      // w godzinach pracy
        ],
        'poczta_worker' => [
            'file'     => $cronDir . '/poczta_worker.php',
            'interval' => 60,           // co minutę — konsumuje kolejkę RabbitMQ „poczta_skanowanie"
            'schedule' => [6, 23],
        ],
        'crm_office_push' => [
            'file'     => $cronDir . '/crm_office_push.php',
            'interval' => 1800,         // co 30 min — dosyła kontakty do książki adresowej Outlooka
            'schedule' => [6, 22],
        ],
        'crm_office_mail' => [
            'file'     => $cronDir . '/crm_office_mail.php',
            'interval' => 600,          // co 10 minut — dociąga korespondencję do kartotek
            'schedule' => [6, 22],
            'args'     => '--limit=25',
        ],
        'crm_offers' => [
            'file'     => $cronDir . '/crm_offers_agent.php',
            'interval' => 86400,        // raz dziennie — wygaszanie ofert, follow-up, brak potwierdzeń
            'schedule' => [7, 9],       // między 7:00 a 9:00
        ],
        'crm_assign_owners' => [
            'file'     => $cronDir . '/crm_assign_owners.php',
            'interval' => 86400,        // raz dziennie — opiekunowie dla nowych kartotek
            'schedule' => [5, 7],
            'args'     => '--apply',
        ],
        'crm_sync_partners' => [
            'file'     => $cronDir . '/crm_sync_partners.php',
            'interval' => 86400,        // raz dziennie — grupa „Współpracownicy" wg typów umów
            'schedule' => [3, 5],
            'args'     => '--apply',
        ],
        'crm_volunteers_expired' => [
            'file'     => $cronDir . '/crm_volunteers_expired.php',
            'interval' => 604800,       // raz w tygodniu — porządkuje grupę wolontariuszy
            'schedule' => [4, 6],
            'args'     => '--apply',
        ],
        'crm_retention' => [
            'file'     => $cronDir . '/crm_retention.php',
            'interval' => 604800,       // raz w tygodniu — przegląd retencji danych osobowych
            'schedule' => [5, 7],       // agent tylko OZNACZA, anonimizuje człowiek
        ],
        'crm_weekly_tidy' => [
            'file'     => $cronDir . '/crm_weekly_tidy.php',
            'interval' => 601200,       // raz w tygodniu (6 d 23 h — z zapasem na dryf harmonogramu)
            'schedule' => [3, 5],       // w nocy — przelicza całą kartotekę i pyta model o niejednoznaczne adresy
        ],
        'crm_email_kinds' => [
            'file'     => $cronDir . '/crm_email_kinds.php',
            'interval' => 86400,        // raz dziennie — nowe adresy z importów i skrzynki
            'schedule' => [4, 6],
            'args'     => '--limit=300',
        ],
        'crm_consents_expiring' => [
            'file'     => $cronDir . '/crm_consents_expiring.php',
            'interval' => 604800,       // raz w tygodniu — zgody z ograniczoną ważnością
            'schedule' => [6, 8],
        ],
        'crm_cases_contract_close' => [
            'file'     => $cronDir . '/crm_cases_contract_close.php',
            'interval' => 3600,         // co godzinę — zamyka sprawy umów zakończonych (zmiana statusu mogła nastąpić z różnych miejsc)
        ],
        'crm_flows' => [
            'file'     => $cronDir . '/crm_flows.php',
            'interval' => 300,          // co 5 minut — przepływy CRM (kreator Flow) wznawiane po kroku „Odczekaj”
        ],
        'crm_cases_due' => [
            'file'     => $cronDir . '/crm_cases_due.php',
            'interval' => 86400,        // raz dziennie — terminy spraw i naruszenia SLA
            'schedule' => [7, 9],       // między 7:00 a 9:00
        ],
        'crm_inbox_autoabandon' => [
            'file'     => $cronDir . '/crm_inbox_autoabandon.php',
            'interval' => 86400,        // raz dziennie — porzuca wiadomości bez akcji starsze niż 3 mies.
            'schedule' => [3, 5],       // między 3:00 a 5:00
        ],
        'sprawdz_konto_log_cleanup' => [
            'file'     => $cronDir . '/sprawdz_konto_log_cleanup.php',
            'interval' => 86400,        // raz dziennie — retencja logów (90 dni)
            'schedule' => [3, 5],       // między 3:00 a 5:00
        ],
        'ezd_mail_ingest' => [
            'file'     => $cronDir . '/ezd_mail_ingest.php',
            'interval' => 300,          // co 5 min — match [EZD:ZNAK] i Inbox Ogólny
            'schedule' => [6, 23],      // w godzinach pracy (M365 Graph jest tu ograniczony)
        ],
        'betterfly_sync' => [
            'file'     => $cronDir . '/betterfly_sync.php',
            'interval' => 10800,        // co 3 godziny — statusy płatności faktur Betterfly + dokończenie zatwierdzeń
            'schedule' => [6, 23],      // w godzinach pracy
        ],
        'betterfly_purchase_import' => [
            'file'     => $cronDir . '/betterfly_purchase_import.php',
            'interval' => 3600,         // co godzinę — nowe faktury zakupu do obiegu EODoK (jeśli włączone)
            'schedule' => [6, 23],      // w godzinach pracy
        ],
        'it_control_logs' => [
            'file'     => $cronDir . '/agents/itControl.php',
            'interval' => 3600,         // co godzinę — Kontrola Dzienników (logi PHP/CRON, logowania, 2FA, API, poczta, skoki błędów) + alert krytyczny
            'args'     => '--suite=logs',
        ],
        'it_control_ops' => [
            'file'     => $cronDir . '/agents/itControl.php',
            'interval' => 3600,         // co godzinę — Kontrola ogólna IT (baza, dysk, kolejka, backup, certyfikaty, CRON, 2FA adminów) + alert krytyczny
            'args'     => '--suite=ops',
        ],
        'it_control_report' => [
            'file'     => $cronDir . '/agents/itControl.php',
            'interval' => 3600,         // co godzinę sprawdza, czy raport dzienny/tygodniowy jest należny (ustawienia modułu); domyślnie wysyłka WYŁĄCZONA
            'args'     => '--report',
        ],
        'redmine_sync' => [
            'file'     => $cronDir . '/redmine_sync.php',
            'interval' => 600,          // co 10 min — notatki i statusy z Redmine → Helpdesk
            'schedule' => [6, 23],      // w godzinach pracy
        ],
    ];

    // Agenci aktywni tylko w środowisku Docker
    if (file_exists('/.dockerenv')) {
        $AGENTS['gdpr_statement_reminder'] = [
            'file'     => $cronDir . '/gdpr_statement_reminder.php',
            'interval' => 86400,        // raz dziennie
            'schedule' => [8, 10],      // między 8:00 a 10:00
        ];
    }
    return $AGENTS;
}
