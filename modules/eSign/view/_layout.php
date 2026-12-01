<?php
/**
 * modules/eSign/view/_layout.php — wspólna oprawa stron publicznych podpisu (bez menu SZO), na Bootstrapie 5.3.3
 * (ten sam co w includes/header.php). esignHead($title) / esignFoot() / esignTag($status).
 * Kolor marki FEER #1E6DFF jako --bs-primary; kontrast i fokus wg WCAG 2.1 AA.
 */
if (!function_exists('esignHead')) {
    function esignHead(string $title): void
    {
        $org = defined('ORG_NAME') ? ORG_NAME : 'Fundacja FEER';
        ?><!doctype html>
<html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title><?= h($title) ?> · Podpis dokumentu</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
:root{--bs-primary:#1E6DFF;--bs-primary-rgb:30,109,255;--bs-link-color:#0F4FD1;--bs-link-color-rgb:15,79,209}
.btn-primary{--bs-btn-bg:#1E6DFF;--bs-btn-border-color:#1E6DFF;--bs-btn-hover-bg:#0F4FD1;--bs-btn-hover-border-color:#0F4FD1;--bs-btn-active-bg:#0C42B0}
.btn-outline-primary{--bs-btn-color:#0F4FD1;--bs-btn-border-color:#1E6DFF;--bs-btn-hover-bg:#1E6DFF;--bs-btn-hover-border-color:#1E6DFF}
.bg-primary{background-color:#1E6DFF!important}
:focus-visible{outline:3px solid #14181f!important;outline-offset:2px}
.es-pdf{width:100%;height:70vh;min-height:420px}
.es-code{max-width:12rem;font-size:1.4rem;letter-spacing:.35em;text-align:center;font-variant-numeric:tabular-nums}
</style></head><body class="bg-body-tertiary">
<header class="bg-primary text-white py-2 px-3"><b><?= h($org) ?></b> <span class="opacity-75 small">· podpis dokumentu w formie dokumentowej</span></header>
<main id="main" class="container py-4" style="max-width:980px"><?php
    }
    function esignFoot(): void
    {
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
