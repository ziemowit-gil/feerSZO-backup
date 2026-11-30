<?php
/**
 * docker/biurko/profileNotice.php — ramka „Uzupełnij swój profil” (index.php, struktura.php).
 * $prof = szo_data($me)['profile'] (nc_pulpit ?profile=1: complete, missing, edit_url — jak wymóg profilu na pulpicie SZO).
 */
if (!isset($prof) || !is_array($prof) || ($prof['complete'] ?? true) !== false) return;
$miss = array_map('strval', (array)($prof['missing'] ?? []));
?>
<section class="panel notice" aria-labelledby="h-prof">
  <h2 id="h-prof">Uzupełnij swój profil</h2>
  <p>W katalogu współpracowników brakuje <?= $miss ? 'pól: ' . h(implode(', ', $miss)) : 'części danych' ?>. Twoja wizytówka pokazuje się innym w strukturze organizacyjnej, więc dobrze, żeby była pełna.</p>
  <a class="btn" href="<?= h((string)($prof['edit_url'] ?? SZO_URL . '/directory/profile_edit.php')) ?>">Uzupełnij profil w SZO</a>
</section>
