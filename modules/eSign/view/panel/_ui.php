<?php
/**
 * modules/eSign/view/panel/_ui.php — wspólny wygląd panelu podpisu (lista, szczegóły, wysyłka): stonowany jak strony podpisu,
 * znaczniki stanu, pasek postępu podpisów, inicjały osób, oś zdarzeń, kroki formularza. Wzorce serwisów e-podpisu, bez ich marki.
 * esUiStatus($status), esUiSigner($status), esUiInitials($name), esUiProgress($ok, $n), esUiDue($expires, $status).
 */
if (!function_exists('esUiStatus')) {
    function esUiStatus(string $st): string
    {
        $map = ['w_toku' => ['es-st-go', 'bi-hourglass-split'], 'podpisana' => ['es-st-ok', 'bi-check2-circle'], 'odrzucona' => ['es-st-no', 'bi-x-circle'],
                'anulowana' => ['es-st-off', 'bi-slash-circle'], 'wygasla' => ['es-st-warn', 'bi-clock-history']];
        [$c, $i] = $map[$st] ?? ['es-st-off', 'bi-circle'];
        return '<span class="es-st ' . $c . '"><i class="bi ' . $i . '" aria-hidden="true"></i> ' . h(ESign::STATUSES[$st] ?? $st) . '</span>';
    }
    function esUiSigner(string $st): string
    {
        $map = ['podpisal' => ['es-st-ok', 'bi-check2'], 'odrzucil' => ['es-st-no', 'bi-x'], 'zaproszony' => ['es-st-go', 'bi-envelope'],
                'otworzyl' => ['es-st-go', 'bi-eye'], 'czeka' => ['es-st-off', 'bi-pause']];
        [$c, $i] = $map[$st] ?? ['es-st-off', 'bi-circle'];
        return '<span class="es-st ' . $c . '"><i class="bi ' . $i . '" aria-hidden="true"></i> ' . h(ESign::SIGNER_STATUSES[$st] ?? $st) . '</span>';
    }
    function esUiInitials(string $name): string
    {
        $p = preg_split('/\s+/u', trim($name)) ?: [];
        $i = mb_strtoupper(mb_substr($p[0] ?? '?', 0, 1) . (count($p) > 1 ? mb_substr((string)end($p), 0, 1) : ''));
        return '<span class="es-av" aria-hidden="true">' . h($i) . '</span>';
    }
    function esUiProgress(int $ok, int $n): string
    {
        $pct = $n > 0 ? (int)round($ok * 100 / $n) : 0;
        return '<div class="es-prog" role="progressbar" aria-valuemin="0" aria-valuemax="' . $n . '" aria-valuenow="' . $ok . '" aria-label="Podpisy: ' . $ok . ' z ' . $n . '">'
             . '<span style="width:' . $pct . '%"></span></div><span class="small text-body-secondary">' . $ok . ' z ' . $n . ' podpisów</span>';
    }
    function esUiDue(?string $expires, string $status): string
    {
        if ($status !== 'w_toku' || !$expires) return '';
        $days = (int)floor((strtotime($expires) - time()) / 86400);
        if ($days < 0) return '<span class="text-danger small">po terminie</span>';
        return '<span class="small ' . ($days <= 2 ? 'text-danger' : 'text-body-secondary') . '">' . ($days === 0 ? 'termin dziś' : 'zostało ' . $days . ' ' . ($days === 1 ? 'dzień' : 'dni')) . '</span>';
    }
}
?>
<style>
.es-ui{--es-acc:#1E6DFF;--es-acc-d:#0F4FD1;--es-line:#d6dbe2;--es-mut:#4a5260}
.es-ui .card{border-radius:2px;border-color:var(--es-line);box-shadow:none}
.es-ui .btn{border-radius:2px;font-weight:600}
.es-ui .es-label{font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:var(--es-mut)}
.es-ui .es-st{display:inline-flex;align-items:center;gap:.3rem;font-size:.78rem;font-weight:600;padding:.12rem .45rem;border:1px solid;border-radius:2px;white-space:nowrap}
.es-st-go{color:#0B3FA8;background:#eef3fd;border-color:#bccdf0}.es-st-ok{color:#0f5132;background:#ecf6f0;border-color:#b8dcc7}
.es-st-no{color:#842029;background:#fcefef;border-color:#efc4c7}.es-st-warn{color:#6b4a00;background:#fff6e0;border-color:#f0d58c}.es-st-off{color:#41464b;background:#f3f4f6;border-color:#d3d6da}
.es-ui .es-prog{height:.4rem;background:#e7eaee;border-radius:2px;overflow:hidden;min-width:6rem;margin-bottom:.15rem}.es-ui .es-prog span{display:block;height:100%;background:var(--es-acc)}
.es-ui .es-av{display:inline-flex;align-items:center;justify-content:center;width:2rem;height:2rem;border-radius:50%;background:#e8eefb;color:#0B3FA8;font-weight:700;font-size:.8rem;flex:none}
.es-ui .es-tabs .nav-link{color:#343a40;border-radius:0;padding:.5rem .8rem}.es-ui .es-tabs .nav-link.active{color:var(--es-acc-d);border-bottom:3px solid var(--es-acc);font-weight:600;background:none}
.es-ui .es-tabs .nav-link .cnt{color:var(--es-mut);font-weight:400}
.es-ui .es-row{border-bottom:1px solid var(--es-line)}.es-ui .es-row:hover{background:#f8f9fb}
.es-ui .es-tl{list-style:none;padding:0;margin:0;position:relative}.es-ui .es-tl li{position:relative;padding:0 0 .9rem 1.6rem}
.es-ui .es-tl li::before{content:"";position:absolute;left:.42rem;top:1.2rem;bottom:0;border-left:2px solid #e3e6ea}.es-ui .es-tl li:last-child::before{display:none}
.es-ui .es-tl .dot{position:absolute;left:0;top:.15rem;width:1rem;height:1rem;border-radius:50%;background:#fff;border:2px solid #9aa1ab}
.es-ui .es-tl .dot.ok{border-color:#198754;background:#198754}.es-ui .es-tl .dot.go{border-color:var(--es-acc)}.es-ui .es-tl .dot.no{border-color:#dc3545;background:#dc3545}
.es-ui .es-steps-h{display:flex;flex-wrap:wrap;gap:.25rem;list-style:none;padding:0;margin:0 0 1rem;counter-reset:s}
.es-ui .es-steps-h li{flex:1 1 9rem}.es-ui .es-steps-h a{display:block;padding:.55rem .7rem;border-top:3px solid #d6dbe2;color:#4a5260;text-decoration:none;font-size:.88rem}
.es-ui .es-steps-h a.on{border-top-color:var(--es-acc);color:#1b1f24;font-weight:600}.es-ui .es-steps-h a.ok{border-top-color:#198754;color:#1b1f24}
.es-ui .es-steps-h .n{font-weight:700;margin-right:.35rem}
.es-js .es-step:not(.es-on){display:none}
.es-ui :focus-visible{outline:3px solid #14181f;outline-offset:2px}
</style>
