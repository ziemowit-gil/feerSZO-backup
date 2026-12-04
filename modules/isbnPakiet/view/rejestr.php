<?php
/**
 * modules/isbnPakiet/view/rejestr.php — Rejestr wniosków o wsparcie działalności wydawniczej (Fundacja).
 * Zmienne: $rows, $counts (status => liczba), $status (filtr), $q (szukaj), $flash (opcjonalnie).
 */
$PAGE_TITLE = 'Rejestr wniosków o wsparcie działalności wydawniczej';
include dirname(__DIR__, 3) . '/includes/header.php';
$fmt = fn($d) => $d ? date('d.m.Y', (int)strtotime((string)$d)) : '';
$flash = $flash ?? null;
?>
<div class="container-fluid py-3" style="max-width:1200px">
  <h1 class="h3 mb-1"><i class="bi bi-book" aria-hidden="true"></i> Rejestr wniosków o wsparcie działalności wydawniczej</h1>
  <p class="text-secondary mb-3">Wnioski o ISBN z kreatora <a href="<?= h(route('isbn.form')) ?>" target="_blank" rel="noopener">/isbn</a>. Kliknij numer, żeby zmienić status albo napisać do wnioskodawcy.</p>
  <?php if ($flash): ?><div class="alert alert-<?= h($flash[0]) ?>" role="alert"><?= h($flash[1]) ?></div><?php endif; ?>

  <nav aria-label="Filtr statusu" class="mb-3">
    <ul class="nav nav-pills flex-wrap gap-1">
      <li class="nav-item"><a class="nav-link border<?= $status === '' ? ' active' : '' ?>" href="<?= h(route('isbn.reg')) ?>"<?= $status === '' ? ' aria-current="page"' : '' ?>>Wszystkie <span class="badge text-bg-light"><?= array_sum($counts) ?></span></a></li>
      <?php foreach (IsbnCase::STATUSES as $k => $_): ?>
        <li class="nav-item"><a class="nav-link border<?= $status === $k ? ' active' : '' ?>" href="<?= h(route('isbn.reg') . '?status=' . $k) ?>"<?= $status === $k ? ' aria-current="page"' : '' ?>><?= h(IsbnCase::label($k)) ?> <span class="badge text-bg-light"><?= (int)($counts[$k] ?? 0) ?></span></a></li>
      <?php endforeach; ?>
    </ul>
  </nav>

  <form method="get" action="<?= h(route('isbn.reg')) ?>" class="d-flex gap-2 mb-3" role="search" style="max-width:520px">
    <?php if ($status !== ''): ?><input type="hidden" name="status" value="<?= h($status) ?>"><?php endif; ?>
    <label class="visually-hidden" for="isbn-q">Szukaj</label>
    <input class="form-control" id="isbn-q" name="q" value="<?= h($q) ?>" placeholder="Numer, KRO, autor, tytuł, e-mail, znak EZD">
    <button class="btn btn-outline-primary" type="submit">Szukaj</button>
  </form>

  <?php if (!$rows): ?>
    <p class="text-secondary">Brak wniosków<?= $status !== '' || $q !== '' ? ' dla tego filtra' : '' ?>.</p>
  <?php else: ?>
    <div class="table-responsive">
      <table class="table table-hover align-middle">
        <caption class="visually-hidden">Wnioski o ISBN</caption>
        <thead><tr><th scope="col">Nr w rejestrze</th><th scope="col">KRO</th><th scope="col">EZD</th><th scope="col">Autor</th><th scope="col">Tytuł</th><th scope="col">Złożono</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Notatka do akt</span></th></tr></thead>
        <tbody>
          <?php foreach ($rows as $w): ?>
            <tr>
              <th scope="row"><a class="font-monospace" href="<?= h(route('isbn.case', ['id' => (int)$w['id']])) ?>"><?= h($w['nr']) ?></a>
                <?php if ((int)$w['nieprzeczytane'] > 0): ?><span class="badge text-bg-warning ms-1"><i class="bi bi-chat-dots" aria-hidden="true"></i> <?= (int)$w['nieprzeczytane'] ?><span class="visually-hidden"> nowe wiadomości</span></span><?php endif; ?></th>
              <td class="font-monospace small"><?= h($w['kro']) ?></td>
              <td class="font-monospace small"><?= $w['ezd_sprawa_id'] ? '<a href="' . h(rtrim(APP_URL, '/') . '/ezd/sprawy/view.php?id=' . (int)$w['ezd_sprawa_id']) . '">' . h($w['ezd_znak']) . '</a>' : '—' ?></td>
              <td><?= h($w['autor']) ?></td>
              <td><?= h($w['tytul']) ?></td>
              <td><?= h($fmt($w['created_at'])) ?></td>
              <td><?= IsbnCase::badge((string)$w['status']) ?></td>
              <td class="text-end"><?php if (IsbnNotatka::available($w)): ?><a class="btn btn-outline-primary btn-sm text-nowrap" href="<?= h(route('isbn.case.note', ['id' => (int)$w['id']])) ?>" target="_blank" rel="noopener"><i class="bi bi-printer" aria-hidden="true"></i> Notatka<span class="visually-hidden"> do akt wniosku <?= h($w['nr']) ?> (PDF, nowa karta)</span></a><?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>
<?php include dirname(__DIR__, 3) . '/includes/footer.php'; ?>
