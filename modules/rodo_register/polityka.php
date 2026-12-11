<?php
/**
 * modules/rodo_register/polityka.php — akceptacja obowiązującej wersji polityki bezpieczeństwa (bramka po logowaniu).
 * Strona samodzielna (bez header.php — inaczej pętla przekierowań).
 */
require_once dirname(__DIR__, 2) . '/config.php';
require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once __DIR__ . '/lib/SecurityPolicy.php';

auth_start();
$user = current_user();
if (!$user) { header('Location: ' . APP_URL . '/auth/login.php'); exit; }
$user = db_one("SELECT * FROM users WHERE id = ?", [(int)$user['id']]) ?: $user;

$next = (string)($_GET['next'] ?? $_POST['next'] ?? '/');
if ($next === '' || $next[0] !== '/' || str_starts_with($next, '//') || str_contains($next, SecurityPolicy::URL)) $next = '/';
$p = SecurityPolicy::current();
$pend = SecurityPolicy::pendingFor($user);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $pend) {
    csrf_check();
    if ((int)($_POST['policy_id'] ?? 0) !== (int)$pend['id']) $error = 'W międzyczasie opublikowano nową wersję polityki. Przeczytaj ją i zaakceptuj jeszcze raz.';
    elseif (empty($_POST['akceptuje'])) $error = 'Zaznacz, że zapoznałeś(-aś) się z polityką i ją akceptujesz.';
    else { SecurityPolicy::accept($pend, $user); header('Location: ' . $next); exit; }
}
if (!$pend && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['podglad'])) { header('Location: ' . $next); exit; }
$show = $pend ?: $p;
$acc = $show ? SecurityPolicy::accepted((int)$show['id'], (int)$user['id']) : null;
$org = defined('ORG_NAME') ? ORG_NAME : '';
?><!doctype html>
<html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Polityka bezpieczeństwa — <?= h($org) ?></title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<style>.pol-text{white-space:pre-wrap;max-height:60vh;overflow:auto;border:1px solid #ccc;border-radius:.5rem;padding:1rem;background:#fff}
:focus-visible{outline:3px solid #111;outline-offset:2px}</style>
</head><body class="bg-light">
<a class="visually-hidden-focusable" href="#main">Przejdź do treści</a>
<main id="main" class="container py-4" style="max-width:52rem">
  <p class="text-muted mb-1"><?= h($org) ?></p>
  <?php if (!$show): ?>
    <h1 class="h3">Polityka bezpieczeństwa</h1><p>Nie opublikowano jeszcze polityki.</p>
  <?php else: ?>
  <h1 class="h3"><?= h($show['tytul']) ?></h1>
  <p class="mb-3">Wersja <strong><?= h($show['wersja']) ?></strong> z dnia <?= h(substr((string)$show['opublikowano_at'], 0, 10)) ?>.
    <?= $pend ? 'Przed dalszą pracą w systemie przeczytaj ją i potwierdź.' : '' ?></p>
  <?php if ($error !== ''): ?><div class="alert alert-danger" role="alert" id="pol-err"><?= h($error) ?></div><?php endif; ?>
  <div class="pol-text mb-3" tabindex="0" role="region" aria-label="Treść polityki bezpieczeństwa"><?= h($show['tresc']) ?></div>
  <?php if ($pend): ?>
  <form method="post" action="<?= h(APP_URL . SecurityPolicy::URL) ?>"><?= csrf_field() ?>
    <input type="hidden" name="policy_id" value="<?= (int)$pend['id'] ?>"><input type="hidden" name="next" value="<?= h($next) ?>">
    <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="pol-ok" name="akceptuje" value="1" required aria-required="true"<?= $error !== '' ? ' aria-invalid="true" aria-describedby="pol-err"' : '' ?>>
      <label class="form-check-label" for="pol-ok">Zapoznałem(-am) się z polityką bezpieczeństwa (wersja <?= h($pend['wersja']) ?>) i zobowiązuję się jej przestrzegać.</label></div>
    <button class="btn btn-primary btn-lg" type="submit">Akceptuję i przechodzę dalej</button>
    <p class="small text-muted mt-2 mb-0">Zapisujemy datę, adres IP i przeglądarkę akceptacji.</p>
  </form>
  <?php elseif ($acc): ?><p class="text-success"><i class="bi bi-check-circle" aria-hidden="true"></i> Zaakceptowano <?= h($acc['accepted_at']) ?>.</p><?php endif; ?>
  <?php endif; ?>
</main></body></html>
