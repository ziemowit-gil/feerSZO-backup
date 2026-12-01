<?php
/** modules/isbnPakiet/view/_publicHead.php — nagłówek stron publicznych ISBN (wniosek, moje wnioski). Zmienna: $pageTitle. */
?><!doctype html>
<html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title><?= h($pageTitle ?? 'Wniosek o ISBN') ?> · Fundacja FEER</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
.btn-primary{--bs-btn-bg:#0F4FD1;--bs-btn-border-color:#0F4FD1;--bs-btn-hover-bg:#0B3FA8;--bs-btn-hover-border-color:#0B3FA8;--bs-btn-active-bg:#093487}
.btn-outline-primary{--bs-btn-color:#0F4FD1;--bs-btn-border-color:#0F4FD1;--bs-btn-hover-bg:#0F4FD1;--bs-btn-hover-border-color:#0F4FD1}
.bg-primary,.text-bg-primary{background-color:#0F4FD1!important}a{color:#0F4FD1}
:focus-visible{outline:3px solid #14181f!important;outline-offset:2px}
.isbn-msg{max-width:85%}.isbn-msg.me{margin-left:auto;background:#e8effc}.isbn-msg.them{background:#fff}
.isbn-steps{counter-reset:s;list-style:none;padding:0;display:flex;flex-wrap:wrap;gap:.5rem}
.isbn-steps li{padding:.35rem .75rem;border-radius:999px;border:1px solid #ced4da;font-size:.875rem;background:#fff}
.isbn-steps li.on{background:#0F4FD1;color:#fff;border-color:#0F4FD1;font-weight:600}.isbn-steps li.done::before{content:"\2713\00a0"}
.isbn-steps li.bad{background:#b02a37;color:#fff;border-color:#b02a37;font-weight:600}
</style></head><body class="bg-body-tertiary">
<header class="bg-primary text-white py-2 px-3 d-flex justify-content-between"><span><b>Fundacja FEER</b> <span class="opacity-75 small">· wniosek o nadanie ISBN</span></span>
  <a class="text-white small" href="<?= h(route('isbn.form')) ?>">Nowy wniosek</a></header>
<main id="main" class="container py-4" style="max-width:860px">
