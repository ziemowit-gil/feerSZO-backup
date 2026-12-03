<?php
/**
 * includes/dav_connect_prompt.php — okienko po zalogowaniu: „Podepnij kalendarz z chmury w dPoczcie”.
 * Raz na sesję, tylko dla osób z kontem w chmurze, które jeszcze go nie podpięły. Logika: modules/cloudDav/lib/DavPrompt.php.
 */
require_once dirname(__DIR__) . '/modules/cloudDav/lib/DavPrompt.php';
if (!DavPrompt::shouldShow()) return;
$_dav_base = rtrim(APP_URL, '/') . '/kalendarz-kontakty';
?>
<dialog id="davPrompt" class="dav-prompt" aria-labelledby="davPromptH" aria-describedby="davPromptD">
  <h2 id="davPromptH" class="h5 mb-2"><i class="bi bi-calendar-week me-2" aria-hidden="true"></i>Podepnij kalendarz w dPoczcie</h2>
  <p id="davPromptD" class="mb-3">Twój kalendarz z chmury nie jest jeszcze podpięty w poczcie dPoczta. Po podpięciu spotkania z chmury zobaczysz w kalendarzu poczty, a to, co tam dodasz, trafi do chmury. Zajmie to około dwóch minut.</p>
  <div class="d-flex flex-wrap gap-2">
    <a class="btn btn-primary" href="<?= h($_dav_base) ?>" autofocus><i class="bi bi-link-45deg me-1" aria-hidden="true"></i>Podepnij kalendarz</a>
    <form method="dialog" class="m-0"><button class="btn btn-outline-secondary">Przypomnij później</button></form>
    <form method="post" action="<?= h($_dav_base . '/podpiete') ?>" class="m-0">
      <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="back" value="<?= h((string)($_SERVER['REQUEST_URI'] ?? '')) ?>">
      <button class="btn btn-link">Mam już podpięty, nie pokazuj więcej</button>
    </form>
  </div>
</dialog>
<style>
.dav-prompt { max-width:32rem; width:calc(100% - 2rem); border:0; padding:1.5rem; background:#fff; color:#1d1d1d; box-shadow:0 20px 50px rgba(0,0,0,.3); }
.dav-prompt::backdrop { background:rgba(0,0,0,.45); }
.dav-prompt .btn-link { color:#0b4fcc; }
</style>
<script>(function(){ var d=document.getElementById('davPrompt'); if (!d) return; if (d.showModal) d.showModal(); else d.setAttribute('open',''); })();</script>
