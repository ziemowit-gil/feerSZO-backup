<?php
/**
 * modules/isbnPakiet/view/_messages.php — wątek prywatnych wiadomości wniosku + formularz odpowiedzi.
 * Zmienne: $messages, $me ('fundacja' | 'wnioskodawca'), $action (adres POST), $w (wniosek), $closed (bool — bez odpowiedzi).
 */
$fmt = fn($d) => $d ? date('d.m.Y H:i', (int)strtotime((string)$d)) : '';
?>
<section class="card mb-3" id="wiadomosci" aria-labelledby="wiad-h"><div class="card-body">
  <h2 class="h5" id="wiad-h"><i class="bi bi-chat-dots" aria-hidden="true"></i> Wiadomości</h2>
  <?php if (!$messages): ?>
    <p class="text-body-secondary small"><?= $me === 'fundacja' ? 'Brak wiadomości. Napisz do wnioskodawcy, jeśli czegoś brakuje.' : 'Brak wiadomości. Jeśli masz pytanie, napisz je poniżej.' ?></p>
  <?php else: ?>
    <ol class="list-unstyled d-flex flex-column gap-2 mb-3" aria-label="Wątek wiadomości">
      <?php foreach ($messages as $m): $mine = $m['od'] === $me; ?>
        <li class="isbn-msg border rounded p-2 <?= $mine ? 'me' : 'them' ?>">
          <div class="small text-body-secondary mb-1"><b><?= $m['od'] === 'fundacja' ? 'Fundacja FEER' . ($me === 'fundacja' && $m['user_name'] ? ' (' . h($m['user_name']) . ')' : '') : h($w['autor'] ?: 'Wnioskodawca') ?></b>
            · <time datetime="<?= h((string)$m['created_at']) ?>"><?= h($fmt($m['created_at'])) ?></time>
            <?php if ($me === 'fundacja' && $m['od'] === 'wnioskodawca' && !$m['read_at']): ?><span class="badge text-bg-warning ms-1">nowa</span><?php endif; ?></div>
          <div style="white-space:pre-wrap"><?= h($m['tresc']) ?></div>
        </li>
      <?php endforeach; ?>
    </ol>
  <?php endif; ?>
  <?php if (empty($closed)): ?>
    <form method="post" action="<?= h($action) ?>">
      <?= Router::csrfField() ?>
      <label class="form-label fw-semibold" for="msg-tresc"><?= $me === 'fundacja' ? 'Wiadomość do wnioskodawcy' : 'Napisz do Fundacji' ?></label>
      <textarea class="form-control mb-2" id="msg-tresc" name="tresc" rows="4" maxlength="5000" required aria-describedby="msg-h"></textarea>
      <div class="form-text mb-2" id="msg-h"><?= $me === 'fundacja' ? 'Wnioskodawca dostanie powiadomienie e-mailem z linkiem do wniosku.' : 'Fundacja dostanie powiadomienie, a odpowiedź pojawi się tutaj i przyjdzie na Twój e-mail.' ?></div>
      <?php if ($me !== 'fundacja'): ?><div class="d-none" aria-hidden="true"><label for="msg-www">Nie wypełniaj</label><input id="msg-www" name="www" tabindex="-1" autocomplete="off"></div><?php endif; ?>
      <button type="submit" class="btn btn-primary"><i class="bi bi-send" aria-hidden="true"></i> Wyślij</button>
    </form>
  <?php else: ?>
    <p class="small text-body-secondary mb-0">Sprawa jest zamknięta. Jeśli chcesz coś dodać, napisz na <?= h(IsbnController::TO) ?> i podaj numer wniosku.</p>
  <?php endif; ?>
</div></section>
