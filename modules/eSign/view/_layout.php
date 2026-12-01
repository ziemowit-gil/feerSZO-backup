<?php
/**
 * modules/eSign/view/_layout.php — wspólna oprawa stron publicznych podpisu (bez menu SZO), na Bootstrapie 5.3.3
 * (ten sam co w includes/header.php). esignHead($title) / esignFoot() / esignTag($status).
 * Kolor marki FEER #1E6DFF jako --bs-primary; kontrast i fokus wg WCAG 2.1 AA.
 */
if (!function_exists('esignHead')) {
    function esignHead(string $title, bool $wide = false): void
    {
        $org = defined('ORG_NAME') ? ORG_NAME : 'Fundacja FEER';
        ?><!doctype html>
<html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title><?= h($title) ?> · Podpis dokumentu</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
:root{--bs-primary:#1E6DFF;--bs-primary-rgb:30,109,255;--bs-link-color:#0F4FD1;--bs-link-color-rgb:15,79,209;--bs-body-color:#1b1f24;--bs-body-bg:#f3f4f6;
  --bs-border-color:#cfd4dc;--bs-border-radius:2px;--bs-border-radius-sm:2px;--bs-border-radius-lg:2px;--bs-body-font-size:.95rem;
  --bs-font-sans-serif:"Segoe UI",system-ui,-apple-system,Roboto,"Helvetica Neue",Arial,sans-serif}
body{letter-spacing:.005em}
.btn{border-radius:2px;font-weight:600;letter-spacing:.01em}
.btn-primary{--bs-btn-bg:#0F4FD1;--bs-btn-border-color:#0F4FD1;--bs-btn-hover-bg:#0B3FA8;--bs-btn-hover-border-color:#0B3FA8;--bs-btn-active-bg:#093487}
.btn-outline-primary{--bs-btn-color:#0F4FD1;--bs-btn-border-color:#0F4FD1;--bs-btn-hover-bg:#0F4FD1;--bs-btn-hover-border-color:#0F4FD1}
.btn-outline-secondary{--bs-btn-color:#343a40;--bs-btn-border-color:#9aa1ab;--bs-btn-hover-bg:#e9ecef;--bs-btn-hover-color:#1b1f24;--bs-btn-hover-border-color:#6c757d}
.btn-lg{font-size:1rem;padding:.7rem 1rem}
.card{border-radius:2px;border-color:#cfd4dc;background:#fff}.shadow-sm{box-shadow:none!important}
.card.border-primary{border-color:#cfd4dc!important;border-top:3px solid #0F4FD1!important}
.es-side h2,.es-label{font-size:.72rem!important;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:#4a5260;margin-bottom:.75rem}
.badge{border-radius:2px;font-weight:600;letter-spacing:.02em}
.text-bg-primary{background:#e8eefb!important;color:#0B3FA8!important;border:1px solid #b9c9ee}.text-bg-info{background:#eef2f7!important;color:#33475b!important;border:1px solid #cdd6e0}
.text-bg-success{background:#e7f3ec!important;color:#0f5132!important;border:1px solid #b7dcc6}.text-bg-danger{background:#fbeaea!important;color:#842029!important;border:1px solid #efc2c5}
.text-bg-secondary{background:#f1f2f4!important;color:#41464b!important;border:1px solid #d3d6da}
.alert{border-radius:2px;border-left-width:4px}
.form-control,.form-select{border-radius:2px;border-color:#8f97a3}
.list-group-item{border-color:#e3e6ea}
:focus-visible{outline:3px solid #14181f!important;outline-offset:2px}
.es-top{background:#fff;border-top:3px solid #1E6DFF;border-bottom:1px solid #cfd4dc}
.es-top .org{font-weight:700;letter-spacing:.06em;text-transform:uppercase;font-size:.8rem;color:#1b1f24}
.es-top .sub{color:#4a5260;font-size:.8rem}
.es-pdf{width:100%;height:70vh;min-height:420px}
.es-doc{height:calc(100vh - 9rem);min-height:520px}
@media (min-width:992px){.es-side{position:sticky;top:1rem;max-height:calc(100vh - 2rem);overflow:auto}}
.es-steps{counter-reset:s;list-style:none;padding:0;margin:0}.es-steps li{display:flex;gap:.6rem;align-items:flex-start;padding:.35rem 0}
.es-steps .n{flex:none;width:1.5rem;height:1.5rem;border-radius:2px;display:inline-flex;align-items:center;justify-content:center;font-size:.8rem;font-weight:700;background:#e9ecef;color:#333}
.es-steps .on .n{background:#0F4FD1;color:#fff}.es-steps .ok .n{background:#198754;color:#fff}
.es-done{border-top:3px solid #198754!important}.es-done-ico{font-size:2.6rem;color:#198754}
.es-code{max-width:12rem;font-size:1.4rem;letter-spacing:.35em;text-align:center;font-variant-numeric:tabular-nums}
</style></head><body>
<header class="es-top py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2"><span><span class="org"><?= h($org) ?></span> <span class="sub ms-2">Podpis dokumentu w formie dokumentowej</span></span><span class="sub"><i class="bi bi-shield-lock" aria-hidden="true"></i> Połączenie szyfrowane · podpis kodem jednorazowym</span></header>
<main id="main" class="container<?= $wide ? '-fluid' : '' ?> py-4" style="max-width:<?= $wide ? '1440px' : '980px' ?>"><?php
    }
    function esignFoot(): void
    {
        include_once __DIR__ . '/_busy.php';   // okienko z kółkiem na czas łączenia z serwerem
        ?></main>
<footer class="container pb-4 small text-body-secondary" style="max-width:980px">Podpis w formie dokumentowej (art. 77<sup>2</sup> Kodeksu cywilnego) potwierdzasz jednorazowym kodem. System zapisuje czas, adres IP i skrót dokumentu, a po podpisaniu przez wszystkie osoby opatruje plik pieczęcią systemową.</footer>
</body></html><?php
    }
    function esignTag(string $st): string
    {
        $cls = ['podpisal' => 'text-bg-success', 'odrzucil' => 'text-bg-danger', 'zaproszony' => 'text-bg-primary', 'otworzyl' => 'text-bg-info'][$st] ?? 'text-bg-secondary';
        return '<span class="badge ' . $cls . '">' . h(ESign::SIGNER_STATUSES[$st] ?? $st) . '</span>';
    }
}
