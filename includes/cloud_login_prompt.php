<?php
/**
 * includes/cloud_login_prompt.php — okienko „Zaloguj się do chmury” (raz na sesję), gdy konto w chmurze nie łączy się z SZO:
 * pierwsze logowanie, hasło zmienione po ostatnim logowaniu albo konto niedostępne. Podpowiada też podpięcie poczty dPoczta.
 * Logika: modules/cloudDav/lib/CloudLoginPrompt.php.
 */
require_once dirname(__DIR__) . '/modules/cloudDav/lib/CloudLoginPrompt.php';
require_once dirname(__DIR__) . '/modules/cloudDav/lib/DavPrompt.php';
$_clp = CloudLoginPrompt::check();
if (!$_clp) return;
$_SESSION[DavPrompt::SESSION_FLAG] = 1;   // jedno okienko naraz: podpowiedź o poczcie jest tutaj
$_clp_text = [
    'first'    => 'Nie widzimy jeszcze Twojego logowania do chmury FEER. Zaloguj się raz, a pliki, kalendarz i kontakty zaczną działać razem z SZO.',
    'password' => 'Po zmianie hasła chmura FEER nie widziała Cię jeszcze z nowym hasłem. Zaloguj się nim raz, a SZO znów połączy się z Twoimi plikami i kalendarzem.',
    'missing'  => 'SZO nie może teraz połączyć się z Twoim kontem w chmurze FEER. Zaloguj się do chmury. Jeśli to się nie uda, napisz do Pomocy IT.',
][$_clp['reason']] ?? '';
$_clp_dav = rtrim(APP_URL, '/') . '/kalendarz-kontakty';
?>
<dialog id="cloudLoginPrompt" class="dav-prompt" aria-labelledby="clpH" aria-describedby="clpD">
  <h2 id="clpH" class="h5 mb-2"><i class="bi bi-cloud-arrow-up me-2" aria-hidden="true"></i>Zaloguj się do chmury</h2>
  <p id="clpD" class="mb-2"><?= h($_clp_text) ?></p>
  <p class="mb-1">Twój login w chmurze: <strong><?= h($_clp['uid']) ?></strong>. Hasło jest to samo co do konta FEER (logowanie jednokrotne).</p>
  <p class="mb-3">Przy okazji podepnij pocztę: kalendarz i kontakty z chmury mogą być też w dPoczcie.</p>
  <div class="d-flex flex-wrap gap-2">
    <a class="btn btn-primary" href="<?= h($_clp['cloudUrl']) ?>/login" target="_blank" rel="noopener" autofocus><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Zaloguj się do chmury<span class="visually-hidden"> (otwiera się w nowej karcie)</span></a>
    <a class="btn btn-outline-primary" href="<?= h($_clp_dav) ?>"><i class="bi bi-envelope-at me-1" aria-hidden="true"></i>Podepnij pocztę</a>
    <form method="dialog" class="m-0"><button class="btn btn-outline-secondary">Później</button></form>
  </div>
</dialog>
<style>
.dav-prompt { max-width:32rem; width:calc(100% - 2rem); border:0; padding:1.5rem; background:#fff; color:#1d1d1d; box-shadow:0 20px 50px rgba(0,0,0,.3); }
.dav-prompt::backdrop { background:rgba(0,0,0,.45); }
</style>
<script>(function(){ var d=document.getElementById('cloudLoginPrompt'); if (!d) return; if (d.showModal) d.showModal(); else d.setAttribute('open',''); })();</script>
