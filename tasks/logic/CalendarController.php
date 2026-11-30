<?php
/**
 * tasks/logic/CalendarController.php — Kalendarz zadań (miesiąc / lista) i kanał iCal.
 */
require_once dirname(__DIR__) . '/lib/tasksCalendar.php';

final class CalendarController
{
    public function index(): ?string
    {
        $uid = (int)current_user()['id'];
        $view = ($_GET['view'] ?? 'month') === 'agenda' ? 'agenda' : 'month';
        $m = preg_match('/^(\d{4})-(\d{2})$/', (string)($_GET['m'] ?? ''), $mm) ? $mm : null;
        $year = $m ? (int)$m[1] : (int)date('Y');
        $month = $m ? max(1, min(12, (int)$m[2])) : (int)date('n');
        $f = ['ws' => (int)($_GET['ws'] ?? 0), 'mine' => !empty($_GET['mine']), 'done' => !empty($_GET['done'])];

        $weeks = tasksCalendarMonthGrid($year, $month);
        $from = $weeks[0][0];
        $to = end($weeks)[6];
        if ($view === 'agenda') {
            $from = sprintf('%04d-%02d-01', $year, $month);
            $to = date('Y-m-t', strtotime($from));
        }
        $items = tasksCalendarItems($uid, $from, $to, $f);
        $workspaces = tasksPlusWorkspaces($uid);
        $token = tasksCalendarToken($uid);
        $icalUrl = $token ? route('cal.feed', ['token' => $token . '.ics']) : null;
        $nc = ['available' => tasksCalendarNcAvailable(), 'account' => tasksCalendarCloudUid($uid) !== '', 'subscribed' => $token ? tasksCalendarNcUid($uid) !== '' : false];

        $body = Router::view(dirname(__DIR__) . '/view/calendar.php',
            compact('view', 'year', 'month', 'f', 'weeks', 'items', 'workspaces', 'icalUrl', 'nc'));
        return tasksPlusPage('Kalendarz zadań', $body, $f['ws'], tasksCalendarMonthName($month) . ' ' . $year);
    }

    /** Kalendarz „Zadania SZO” w Nextcloudzie jednym przyciskiem (link iCal powstaje, gdy go nie ma). */
    public function ncSubscribe(): ?string
    {
        $uid = (int)current_user()['id'];
        $token = tasksCalendarToken($uid, true);
        try {
            tasksCalendarNcSync($uid, route('cal.feed', ['token' => $token . '.ics']));
            flash_set('success', 'Kalendarz „Zadania SZO” jest w Twoim kalendarzu w chmurze. Nextcloud odświeża go co godzinę.');
        } catch (\Throwable $e) {
            error_log('[tasks] subskrypcja w chmurze: ' . $e->getMessage());
            flash_set('danger', 'Nie udało się dodać kalendarza w chmurze: ' . $e->getMessage());
        }
        return Router::redirect(route('cal.index') . '#ical');
    }

    public function regenerate(): ?string
    {
        $uid = (int)current_user()['id'];
        $ncUid = tasksCalendarNcUid($uid);
        $token = tasksCalendarRegenerate($uid);
        if ($ncUid !== '') {
            try { tasksCalendarNcSync($uid, route('cal.feed', ['token' => $token . '.ics']), $ncUid); }
            catch (\Throwable $e) { error_log('[tasks] nowy link w chmurze: ' . $e->getMessage()); flash_set('warning', 'Nowy link działa, ale nie udało się go podmienić w chmurze: ' . $e->getMessage()); return Router::redirect(route('cal.index') . '#ical'); }
        }
        flash_set('success', 'Wygenerowano nowy prywatny link do kalendarza. Poprzedni link przestał działać.' . ($ncUid !== '' ? ' Kalendarz w chmurze używa już nowego linku.' : ''));
        return Router::redirect(route('cal.index') . '#ical');
    }

    public function revoke(): ?string
    {
        $uid = (int)current_user()['id'];
        $ncUid = tasksCalendarNcUid($uid);
        if ($ncUid !== '') {
            try { tasksCalendarNcSync($uid, null, $ncUid); } catch (\Throwable $e) { error_log('[tasks] usunięcie subskrypcji: ' . $e->getMessage()); }
        }
        tasksCalendarRevoke($uid);
        flash_set('success', 'Link do kalendarza został wyłączony.');
        return Router::redirect(route('cal.index') . '#ical');
    }

    /** Publiczny kanał iCal — autoryzacja tokenem w adresie. */
    public function feed(string $token): ?string
    {
        if (!module_enabled('tasks_enabled')) { http_response_code(404); return 'Nie znaleziono.'; }
        $u = tasksCalendarUserByToken(preg_replace('/\.ics$/', '', $token));
        if (!$u) { http_response_code(404); return 'Nie znaleziono kalendarza.'; }
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: inline; filename="zadania.ics"');
        header('Cache-Control: private, max-age=900');
        header('X-Robots-Tag: noindex');
        echo tasksCalendarIcs((int)$u['id'], (string)$u['name']);
        return null;
    }
}
