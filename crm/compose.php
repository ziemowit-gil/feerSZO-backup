<?php
/**
 * crm/compose.php — Kreator korespondencji (2026-12-03).
 *
 * Krok po kroku: 1. Odbiorcy (kontakty, grupa, status) → 2. Kanał i szablon → 3. Treść z polami
 * personalizacji i podglądem dla wybranego odbiorcy → 4. Załączniki (e-mail) → 5. Sprawdzenie i wysyłka.
 * Wysyłkę robi sprawdzona logika crm/communicate.php (formularz trafia tam POST-em: te same uprawnienia,
 * nadawca, kolejka powyżej 10 odbiorców, historia na karcie kontaktu).
 * Pomocnicze zapytania: ?ajax=group&id= (członkowie grupy), ?ajax=preview (POST: podgląd treści).
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/crm.php';
require_login();
require_module_enabled('crm_enabled', 'Moduł CRM');
require_once dirname(__DIR__) . '/includes/crm_perms.php';
crm_require('inbox', 'write');
if (!can_write('crm_mailing') && !is_admin()) {
    flash_set('danger', 'Brak uprawnień do wysyłania wiadomości.');
    header('Location: ' . APP_URL . '/crm/index.php');
    exit;
}
crm_migrate();
require_once dirname(__DIR__) . '/includes/crm_sender.php';

/** Odbiorca w formacie dla kreatora (adres i telefon wg resolvera osób kontaktowych). */
function compose_row(array $r): array {
    $to = crm_contact_recipient((int)$r['id'], null, $r);
    return ['id' => (int)$r['id'], 'name' => (string)$r['imie_nazwisko'], 'org' => (string)($r['organizacja'] ?? ''),
        'email' => (string)($to['email'] ?? ''), 'tel' => (string)($to['telefon'] ?? ($r['telefon'] ?? ''))];
}

$ajax = (string)($_GET['ajax'] ?? '');
if ($ajax === 'group') {
    header('Content-Type: application/json; charset=utf-8');
    $out = [];
    foreach (db_all("SELECT c.* FROM crm_group_members gm JOIN crm_contacts c ON c.id=gm.contact_id
                     WHERE gm.group_id=? AND c.crm_active=1 ORDER BY c.imie_nazwisko LIMIT 2000", [(int)($_GET['id'] ?? 0)]) as $r) {
        if (crm_can_access_contact((int)$r['id'])) $out[] = compose_row($r);
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE); exit;
}
if ($ajax === 'preview') {
    header('Content-Type: application/json; charset=utf-8');
    csrf_check();
    $cid = (int)($_POST['contact_id'] ?? 0);
    $c = $cid && crm_can_access_contact($cid) ? db_one("SELECT * FROM crm_contacts WHERE id=?", [$cid]) : null;
    if (!$c) { echo json_encode(['error' => 'Brak odbiorcy do podglądu.']); exit; }
    $body = (string)($_POST['body'] ?? '');
    $rb = CrmManager::renderTemplate($body, $c);
    $html = strip_tags($rb) !== $rb ? $rb : nl2br(h($rb));
    preg_match_all('/\{[a-z_]+\}/', $rb . ' ' . CrmManager::renderTemplate((string)($_POST['subject'] ?? ''), $c), $left);
    echo json_encode(['subject' => CrmManager::renderTemplate((string)($_POST['subject'] ?? ''), $c), 'html' => $html,
        'unknown' => array_values(array_unique($left[0]))], JSON_UNESCAPED_UNICODE); exit;
}

$templates = db_all("SELECT id, name, channel, subject, body FROM crm_templates WHERE is_active=1 ORDER BY channel, name");
$groups    = CrmManager::getGroups();
$statuses  = crm_statuses();
$_cu       = current_user();
$senders   = crm_sender_accounts($_cu);
$sender_df = crm_sender_default($senders);
$sms_ok    = false;
try { require_once dirname(__DIR__) . '/includes/sms.php'; $sms_ok = sms_channel_ready(); } catch (\Throwable $e) {}

// Odbiorcy z adresu (?contact_id=, ?group_id=) — start z gotową listą
$pre = [];
if ($pc = (int)($_GET['contact_id'] ?? 0)) {
    if (crm_can_access_contact($pc) && ($r = db_one("SELECT * FROM crm_contacts WHERE id=?", [$pc]))) $pre[] = compose_row($r);
}
if ($pg = (int)($_GET['group_id'] ?? 0)) {
    foreach (db_all("SELECT c.* FROM crm_group_members gm JOIN crm_contacts c ON c.id=gm.contact_id WHERE gm.group_id=? AND c.crm_active=1 ORDER BY c.imie_nazwisko", [$pg]) as $r)
        if (crm_can_access_contact((int)$r['id'])) $pre[] = compose_row($r);
}
$fields = ['{zwrot}' => 'Zwrot grzecznościowy', '{imie}' => 'Imię', '{imie_nazwisko}' => 'Imię i nazwisko / nazwa', '{organizacja}' => 'Organizacja',
    '{stanowisko}' => 'Stanowisko', '{email}' => 'E-mail', '{telefon}' => 'Telefon', '{gmina}' => 'Gmina', '{data}' => 'Dzisiejsza data',
    '{nadawca_imie}' => 'Moje imię', '{nadawca_nazwisko}' => 'Moje nazwisko'];

$PAGE_TITLE = 'CRM — Kreator korespondencji';
include __DIR__ . '/includes/header_crm.php';
?>
<nav aria-label="Ścieżka nawigacji" class="mb-2">
  <ol class="breadcrumb mb-0" style="font-size:.82rem">
    <li class="breadcrumb-item"><a href="<?= APP_URL ?>/crm/index.php">CRM</a></li>
    <li class="breadcrumb-item active" aria-current="page">Kreator korespondencji</li>
  </ol>
</nav>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
  <h1 class="h4 mb-0 me-auto"><i class="bi bi-magic me-2" aria-hidden="true"></i>Kreator korespondencji</h1>
  <a href="<?= APP_URL ?>/crm/communicate.php" class="btn btn-crm-outline btn-sm">Klasyczny formularz</a>
</div>

<ol class="cw-steps" id="cwSteps" aria-label="Kroki kreatora">
  <?php foreach (['Odbiorcy', 'Kanał i szablon', 'Treść', 'Załączniki', 'Sprawdź i wyślij'] as $i => $l): ?>
  <li><button type="button" data-go="<?= $i ?>" disabled><span class="cw-n" aria-hidden="true"><span class="cw-num"><?= $i + 1 ?></span><i class="bi bi-check-lg cw-ok"></i></span><span class="cw-l"><span class="visually-hidden">Krok <?= $i + 1 ?>: </span><?= $l ?><span class="visually-hidden cw-done-sr"> (zrobione)</span></span></button></li>
  <?php endforeach; ?>
</ol>

<form method="post" action="<?= APP_URL ?>/crm/communicate.php" enctype="multipart/form-data" id="cwForm" novalidate>
  <?= csrf_field() ?>
  <input type="hidden" name="do_send" value="1" id="cwDoSend"><input type="hidden" name="_from" value="compose">
  <input type="hidden" name="template_name" id="cwTplName">
  <div id="cwRecipInputs"></div>
  <p class="visually-hidden" aria-live="polite" id="cwLive"></p>
  <div class="alert alert-danger py-2 small" id="cwErr" role="alert" hidden></div>

  <!-- 1. Odbiorcy -->
  <section class="cw-step card" data-step="0" aria-labelledby="cwH0"><div class="card-body">
    <h2 class="h5" id="cwH0" tabindex="-1">1. Do kogo piszesz?</h2>
    <div class="row g-3">
      <div class="col-md-5">
        <label class="form-label" for="cwSearch">Dodaj kontakt</label>
        <div class="position-relative">
          <input type="search" class="form-control" id="cwSearch" autocomplete="off" placeholder="Nazwisko, firma, e-mail…"
                 role="combobox" aria-expanded="false" aria-controls="cwSearchList" aria-autocomplete="list">
          <ul class="list-group cw-drop" id="cwSearchList" role="listbox" aria-label="Znalezione kontakty" hidden></ul>
        </div>
        <label class="form-label mt-3" for="cwGroup">albo cała grupa</label>
        <div class="input-group">
          <select class="form-select" id="cwGroup"><option value="">— wybierz grupę —</option>
            <?php foreach ($groups as $g): ?><option value="<?= (int)$g['id'] ?>"><?= h($g['name']) ?><?= isset($g['member_count']) ? ' (' . (int)$g['member_count'] . ')' : '' ?></option><?php endforeach; ?>
          </select>
          <button type="button" class="btn btn-crm-outline" id="cwAddGroup">Dodaj</button>
        </div>
        <label class="form-label mt-3" for="cwStatus">albo wszyscy o statusie</label>
        <div class="input-group">
          <select class="form-select" id="cwStatus"><option value="">— wybierz status —</option>
            <?php foreach ($statuses as $sk => $sv): ?><option value="<?= h($sk) ?>"><?= h($sv['label']) ?></option><?php endforeach; ?>
          </select>
          <button type="button" class="btn btn-crm-outline" id="cwAddStatus">Dodaj</button>
        </div>
      </div>
      <div class="col-md-7">
        <div class="d-flex align-items-center mb-1">
          <h3 class="h6 mb-0 me-auto">Wybrani odbiorcy: <span id="cwCount">0</span></h3>
          <button type="button" class="btn btn-link btn-sm" id="cwClear">Wyczyść</button>
        </div>
        <ul class="list-unstyled cw-recips" id="cwRecips" aria-label="Wybrani odbiorcy"></ul>
        <p class="small text-body-secondary mb-0" id="cwRecipEmpty">Nikogo jeszcze nie wybrano.</p>
      </div>
    </div>
  </div></section>

  <!-- 2. Kanał i szablon -->
  <section class="cw-step card" data-step="1" aria-labelledby="cwH1" hidden><div class="card-body">
    <h2 class="h5" id="cwH1" tabindex="-1">2. Jak i od czego zaczynasz?</h2>
    <fieldset class="mb-3"><legend class="form-label">Kanał</legend>
      <div class="cw-cards">
        <label class="cw-card"><input type="radio" name="channel" value="email" checked><i class="bi bi-envelope" aria-hidden="true"></i><span><strong>E-mail</strong><small>temat, treść, załączniki</small></span></label>
        <label class="cw-card"><input type="radio" name="channel" value="sms"<?= $sms_ok ? '' : ' disabled' ?>><i class="bi bi-phone" aria-hidden="true"></i><span><strong>SMS</strong><small><?= $sms_ok ? 'krótka wiadomość na komórkę' : 'bramka SMS nie jest skonfigurowana' ?></small></span></label>
        <label class="cw-card"><input type="radio" name="channel" value="telefon"><i class="bi bi-telephone" aria-hidden="true"></i><span><strong>Notatka z rozmowy</strong><small>tylko zapis w historii</small></span></label>
      </div>
    </fieldset>
    <label class="form-label" for="cwTpl">Szablon</label>
    <select class="form-select" id="cwTpl" aria-describedby="cwTplHelp"><option value="">Pusta wiadomość</option>
      <?php foreach ($templates as $t): ?><option value="<?= (int)$t['id'] ?>" data-ch="<?= h($t['channel']) ?>"><?= h($t['name']) ?></option><?php endforeach; ?>
    </select>
    <div class="form-text" id="cwTplHelp">Lista pokazuje szablony wybranego kanału. Treść szablonu możesz zmienić w następnym kroku.</div>
    <script type="application/json" id="cwTplData"><?= json_encode(array_column($templates, null, 'id'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
  </div></section>

  <!-- 3. Treść -->
  <section class="cw-step card" data-step="2" aria-labelledby="cwH2" hidden><div class="card-body">
    <h2 class="h5" id="cwH2" tabindex="-1">3. Treść</h2>
    <div class="row g-3">
      <div class="col-lg-7">
        <div class="mb-2" id="cwSubjWrap"><label class="form-label" for="cwSubject">Temat</label>
          <input type="text" class="form-control" name="subject" id="cwSubject" maxlength="250"></div>
        <label class="form-label" for="cwBody">Treść</label>
        <textarea class="form-control" name="body" id="cwBody" rows="12" aria-describedby="cwBodyHelp"></textarea>
        <div class="form-text" id="cwBodyHelp"><span id="cwSmsCount" hidden></span> Pola w nawiasach klamrowych zostaną zastąpione danymi każdego odbiorcy.</div>
        <div class="mt-2" role="group" aria-label="Wstaw pole personalizacji">
          <?php foreach ($fields as $f => $l): ?><button type="button" class="btn btn-sm btn-light border me-1 mb-1" data-field="<?= h($f) ?>"><?= h($l) ?></button><?php endforeach; ?>
        </div>
      </div>
      <div class="col-lg-5">
        <div class="d-flex align-items-center gap-2 mb-1">
          <h3 class="h6 mb-0 me-auto">Podgląd</h3>
          <label class="visually-hidden" for="cwPrevWho">Podgląd dla odbiorcy</label>
          <select class="form-select form-select-sm w-auto" id="cwPrevWho"></select>
        </div>
        <div class="cw-preview" id="cwPreview" aria-live="polite"><p class="text-body-secondary small mb-0">Wpisz treść, aby zobaczyć podgląd.</p></div>
      </div>
    </div>
  </div></section>

  <!-- 4. Załączniki -->
  <section class="cw-step card" data-step="3" aria-labelledby="cwH3" hidden><div class="card-body">
    <h2 class="h5" id="cwH3" tabindex="-1">4. Załączniki</h2>
    <p class="small text-body-secondary" id="cwAttNo" hidden>Załączniki można dodać tylko do e-maila. Ten krok możesz pominąć.</p>
    <div id="cwAttYes">
      <label class="form-label" for="cwFiles">Pliki z komputera (opcjonalnie)</label>
      <input type="file" class="form-control" name="crm_attachments[]" id="cwFiles" multiple>
      <ul class="small mt-2 mb-0" id="cwFileList"></ul>
    </div>
  </div></section>

  <!-- 5. Sprawdź i wyślij -->
  <section class="cw-step card" data-step="4" aria-labelledby="cwH4" hidden><div class="card-body">
    <h2 class="h5" id="cwH4" tabindex="-1">5. Sprawdź i wyślij</h2>
    <dl class="row small mb-3" id="cwSummary"></dl>
    <div class="alert alert-warning small py-2" id="cwMissing" hidden></div>
    <?php if ($senders): ?>
    <div class="mb-3" id="cwSenderWrap"><label class="form-label" for="cwSendAs">Konto nadawcy</label>
      <select class="form-select" name="send_as" id="cwSendAs">
        <?php foreach ($senders as $a): ?><option value="<?= h($a['key']) ?>"<?= $a['key'] === $sender_df ? ' selected' : '' ?>><?= h($a['label']) ?></option><?php endforeach; ?>
      </select></div>
    <?php endif; ?>
    <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="cwOnlyLog">
      <label class="form-check-label" for="cwOnlyLog">Nie wysyłaj — tylko zapisz w historii kontaktów</label></div>
    <p class="small text-body-secondary" id="cwQueueInfo" hidden>Przy 10 i więcej odbiorcach wiadomości trafią do kolejki i wyjdą w ciągu kilku minut.</p>
  </div></section>

  <div class="d-flex gap-2 mt-3">
    <button type="button" class="btn btn-crm-outline" id="cwPrev" hidden><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Wstecz</button>
    <button type="button" class="btn btn-crm-primary ms-auto" id="cwNext">Dalej<i class="bi bi-arrow-right ms-1" aria-hidden="true"></i></button>
    <button type="submit" class="btn btn-success ms-auto" id="cwSend" hidden><i class="bi bi-send me-1" aria-hidden="true"></i><span>Wyślij</span></button>
  </div>
</form>

<style>
/* Pasek etapów jak w Dynamics 365 (przepływ procesu biznesowego): kółka na wspólnej linii, bieżący etap wypełniony,
   zakończone z ptaszkiem i niebieską linią. Kontrast tekstu ≥ 4,5:1, fokus widoczny. */
#cwSteps.cw-steps { list-style:none; margin:0 0 1rem; padding:.55rem .75rem; display:flex; background:#fff; border:1px solid #E1DFDD; border-radius:6px; box-shadow:0 1px 2px rgba(0,0,0,.06); overflow-x:auto; }
#cwSteps.cw-steps li { flex:1 1 0; min-width:9.5rem; position:relative; display:flex; align-items:center; }
#cwSteps.cw-steps li:not(:last-child)::after { content:""; position:absolute; left:2.1rem; right:0; top:50%; height:2px; background:#C8C6C4; z-index:0; }
#cwSteps.cw-steps li:has(.is-done)::after { background:#1E6DFF; }
#cwSteps.cw-steps button { position:relative; z-index:1; display:flex; align-items:center; gap:.5rem; border:0 !important; border-radius:999px !important; background:#fff !important; box-shadow:none !important;
  padding:.2rem .7rem .2rem .2rem; font-size:.86rem; color:#323130; white-space:nowrap; opacity:1; }
#cwSteps.cw-steps button:disabled { color:#605E5C; cursor:default; }
#cwSteps.cw-steps button:not(:disabled):hover .cw-l { text-decoration:underline; }
#cwSteps.cw-steps button:focus-visible { outline:2px solid #1E6DFF; outline-offset:2px; }
#cwSteps .cw-n { width:1.7rem; height:1.7rem; flex:0 0 auto; border-radius:50%; border:2px solid #8A8886; background:#fff; color:#323130; display:inline-flex; align-items:center; justify-content:center; font-weight:700; font-size:.8rem; }
#cwSteps .cw-ok, #cwSteps .cw-done-sr { display:none; }
#cwSteps [aria-current="step"] .cw-n { background:#1E6DFF; border-color:#1E6DFF; color:#fff; box-shadow:0 0 0 3px #D6E4FF; }
#cwSteps [aria-current="step"] { font-weight:600; color:#0B3FA8 !important; background:#EEF4FF !important; }
#cwSteps .is-done .cw-n { background:#fff; border-color:#1E6DFF; color:#1E6DFF; }
#cwSteps .is-done .cw-num { display:none; }
#cwSteps .is-done .cw-ok, #cwSteps .is-done .cw-done-sr { display:inline; }
.cw-step { border:1px solid #E5E7EB; border-radius:12px; }
.cw-drop { position:absolute; z-index:1050; left:0; right:0; top:calc(100% + 2px); max-height:300px; overflow:auto; box-shadow:0 10px 30px rgba(0,0,0,.12); }
.cw-drop .list-group-item { cursor:pointer; font-size:.85rem; }
.cw-drop .list-group-item.is-on, .cw-drop .list-group-item:hover { background:#EFF6FF; }
.cw-recips { max-height:340px; overflow:auto; border:1px solid #E5E7EB; border-radius:8px; margin:0; }
.cw-recips li { display:flex; align-items:center; gap:.5rem; padding:.35rem .6rem; border-bottom:1px solid #F3F4F6; font-size:.85rem; }
.cw-recips li:last-child { border-bottom:0; }
.cw-recips .cw-miss { color:#B42318; font-size:.75rem; }
.cw-cards { display:flex; flex-wrap:wrap; gap:.5rem; }
.cw-card { display:flex; align-items:center; gap:.6rem; border:1px solid #D1D5DB; border-radius:10px; padding:.6rem .9rem; cursor:pointer; min-width:14rem; }
.cw-card:has(input:checked) { border-color:#1E6DFF; background:#EFF6FF; }
.cw-card:has(input:disabled) { opacity:.6; cursor:not-allowed; }
.cw-card i { font-size:1.3rem; color:#1E6DFF; }
.cw-card small { display:block; color:#4B5563; }
.cw-preview { border:1px solid #E5E7EB; border-radius:8px; padding:.8rem; min-height:12rem; background:#FAFAFA; font-size:.88rem; overflow:auto; max-height:420px; }
.cw-preview .cw-psubj { font-weight:700; border-bottom:1px solid #E5E7EB; padding-bottom:.4rem; margin-bottom:.5rem; }
</style>

<script>
(function () {
  var API = <?= json_encode(APP_URL . '/crm', JSON_UNESCAPED_SLASHES) ?>, CSRF = <?= json_encode(csrf_token()) ?>;
  var TPL = JSON.parse(document.getElementById('cwTplData').textContent || '{}');
  var sel = new Map(), step = 0, last = 0;
  var $ = function (id) { return document.getElementById(id); };
  var steps = [].slice.call(document.querySelectorAll('.cw-step')), nav = [].slice.call(document.querySelectorAll('#cwSteps button'));
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  function say(t) { $('cwLive').textContent = ''; setTimeout(function () { $('cwLive').textContent = t; }, 30); }
  function ch() { return (document.querySelector('input[name=channel]:checked') || {}).value || 'email'; }
  function missing(r) { var c = ch(); return c === 'email' ? !r.email : (c === 'sms' ? !r.tel : false); }
  function err(t) { var e = $('cwErr'); e.textContent = t || ''; e.hidden = !t; if (t) e.focus && say(t); }

  // ── Odbiorcy ───────────────────────────────────────────────
  function add(r) { if (!sel.has(r.id)) sel.set(r.id, r); }
  function paint() {
    var ul = $('cwRecips'), html = '';
    sel.forEach(function (r) {
      html += '<li><span class="me-auto">' + esc(r.name) + (r.org ? ' <span class="text-body-secondary">· ' + esc(r.org) + '</span>' : '') + '<br><span class="small text-body-secondary">' + esc(r.email || '') + (r.email && r.tel ? ' · ' : '') + esc(r.tel || '') + '</span>'
        + (missing(r) ? ' <span class="cw-miss">— brak ' + (ch() === 'sms' ? 'telefonu' : 'e-maila') + '</span>' : '') + '</span>'
        + '<button type="button" class="btn btn-sm btn-link text-danger" data-rm="' + r.id + '" aria-label="Usuń ' + esc(r.name) + '"><i class="bi bi-x-lg" aria-hidden="true"></i></button></li>';
    });
    ul.innerHTML = html; $('cwCount').textContent = sel.size; $('cwRecipEmpty').hidden = sel.size > 0;
    var who = $('cwPrevWho'), cur = who.value; who.innerHTML = '';
    var n = 0; sel.forEach(function (r) { if (n++ < 200) who.add(new Option(r.name, r.id)); });
    if (cur && sel.has(+cur)) who.value = cur;
  }
  $('cwRecips').addEventListener('click', function (e) { var b = e.target.closest('[data-rm]'); if (!b) return; sel.delete(+b.dataset.rm); paint(); say('Usunięto odbiorcę. Wybranych: ' + sel.size); });
  $('cwClear').addEventListener('click', function () { sel.clear(); paint(); say('Wyczyszczono listę odbiorców.'); });
  <?php foreach ($pre as $r): ?>add(<?= json_encode($r, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>);<?php endforeach; ?>

  var sInp = $('cwSearch'), sList = $('cwSearchList'), sRows = [], sOn = -1, sT;
  function sClose() { sList.hidden = true; sInp.setAttribute('aria-expanded', 'false'); sOn = -1; }
  function sPaint() {
    sList.innerHTML = sRows.map(function (r, i) { return '<li class="list-group-item' + (i === sOn ? ' is-on' : '') + '" role="option" id="cwo' + i + '" aria-selected="' + (i === sOn) + '" data-i="' + i + '">' + esc(r.name) + (r.org ? ' <span class="text-body-secondary">· ' + esc(r.org) + '</span>' : '') + '<br><span class="small text-body-secondary">' + esc(r.email || r.tel || '') + '</span></li>'; }).join('') || '<li class="list-group-item text-body-secondary">Brak wyników</li>';
    sList.hidden = false; sInp.setAttribute('aria-expanded', 'true');
    if (sOn >= 0) sInp.setAttribute('aria-activedescendant', 'cwo' + sOn); else sInp.removeAttribute('aria-activedescendant');
  }
  function sPick(i) { var r = sRows[i]; if (!r) return; add(r); paint(); sInp.value = ''; sClose(); say('Dodano: ' + r.name + '. Wybranych: ' + sel.size); }
  sInp.addEventListener('input', function () {
    clearTimeout(sT); var q = sInp.value.trim(); if (q.length < 2) { sClose(); return; }
    sT = setTimeout(function () {
      fetch(API + '/api/contacts_search.php?q=' + encodeURIComponent(q) + '&limit=20&exclude=' + [].slice.call(sel.keys()).slice(0, 200).join(','))
        .then(function (r) { return r.json(); }).then(function (rows) {
          sRows = (rows || []).map(function (c) { return {id: +c.id, name: c.name, org: c.organizacja || '', email: c.to_email || c.email || '', tel: c.to_telefon || c.telefon || ''}; });
          sOn = -1; sPaint();
        }).catch(function () {});
    }, 220);
  });
  sInp.addEventListener('keydown', function (e) {
    if (sList.hidden) return;
    if (e.key === 'ArrowDown') { e.preventDefault(); sOn = Math.min(sRows.length - 1, sOn + 1); sPaint(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); sOn = Math.max(0, sOn - 1); sPaint(); }
    else if (e.key === 'Enter') { e.preventDefault(); sPick(sOn < 0 ? 0 : sOn); }
    else if (e.key === 'Escape') sClose();
  });
  sList.addEventListener('mousedown', function (e) { var li = e.target.closest('[data-i]'); if (li) { e.preventDefault(); sPick(+li.dataset.i); } });
  sInp.addEventListener('blur', function () { setTimeout(sClose, 150); });

  function bulk(url, label) {
    fetch(url).then(function (r) { return r.json(); }).then(function (rows) {
      var b = sel.size;
      (rows || []).forEach(function (c) { add({id: +c.id, name: c.name, org: c.org || c.organizacja || '', email: c.to_email || c.email || '', tel: c.tel || c.to_telefon || c.telefon || ''}); });
      paint(); say(label + ': dodano ' + (sel.size - b) + '. Wybranych: ' + sel.size);
    }).catch(function () { err('Nie udało się pobrać odbiorców.'); });
  }
  $('cwAddGroup').addEventListener('click', function () { var g = $('cwGroup').value; if (g) bulk(API + '/compose.php?ajax=group&id=' + g, 'Grupa'); });
  $('cwAddStatus').addEventListener('click', function () { var s = $('cwStatus').value; if (s) bulk(API + '/api/contacts_search.php?status=' + encodeURIComponent(s) + '&limit=1000', 'Status'); });

  // ── Kanał i szablon ────────────────────────────────────────
  function filterTpl() {
    var c = ch(), t = $('cwTpl');
    [].forEach.call(t.options, function (o) { if (o.value) { o.hidden = o.dataset.ch !== c; o.disabled = o.hidden; } });
    if (t.selectedOptions[0] && t.selectedOptions[0].disabled) t.value = '';
  }
  document.querySelectorAll('input[name=channel]').forEach(function (r) { r.addEventListener('change', function () { filterTpl(); paint(); }); });
  $('cwTpl').addEventListener('change', function () {
    var t = TPL[this.value];
    if (t) {
      if (($('cwBody').value.trim() || $('cwSubject').value.trim()) && !confirm('Zastąpić obecną treść treścią szablonu?')) return;
      $('cwSubject').value = t.subject || ''; $('cwBody').value = t.body || ''; $('cwTplName').value = t.name;
    } else $('cwTplName').value = '';
  });

  // ── Treść ─────────────────────────────────────────────────
  var lastFocus = $('cwBody');
  [$('cwBody'), $('cwSubject')].forEach(function (el) { el.addEventListener('focus', function () { lastFocus = el; }); });
  document.querySelectorAll('[data-field]').forEach(function (b) {
    b.addEventListener('click', function () {
      var el = lastFocus, v = b.dataset.field, s = el.selectionStart ?? el.value.length, e2 = el.selectionEnd ?? s;
      el.value = el.value.slice(0, s) + v + el.value.slice(e2); el.focus(); el.selectionStart = el.selectionEnd = s + v.length; schedule();
    });
  });
  var pT;
  function schedule() { clearTimeout(pT); pT = setTimeout(preview, 350); smsCount(); }
  function smsCount() {
    var on = ch() === 'sms', n = $('cwBody').value.length, c = $('cwSmsCount'); c.hidden = !on;
    if (on) c.textContent = n + ' znaków (~' + Math.max(1, Math.ceil(n / 153)) + ' SMS).';
  }
  function preview() {
    var who = $('cwPrevWho').value, body = $('cwBody').value;
    if (!who || !body.trim()) { $('cwPreview').innerHTML = '<p class="text-body-secondary small mb-0">' + (who ? 'Wpisz treść, aby zobaczyć podgląd.' : 'Wybierz odbiorców, aby zobaczyć podgląd.') + '</p>'; return; }
    var fd = new FormData(); fd.append('_csrf', CSRF); fd.append('contact_id', who); fd.append('subject', $('cwSubject').value); fd.append('body', body);
    fetch(API + '/compose.php?ajax=preview', {method: 'POST', body: fd}).then(function (r) { return r.json(); }).then(function (d) {
      if (d.error) { $('cwPreview').textContent = d.error; return; }
      $('cwPreview').innerHTML = (ch() === 'email' ? '<div class="cw-psubj">' + esc(d.subject || '(bez tematu)') + '</div>' : '') + '<div>' + d.html + '</div>'
        + (d.unknown && d.unknown.length ? '<p class="small text-danger mt-2 mb-0">Nieznane pola (zostaną wysłane dosłownie): ' + esc(d.unknown.join(', ')) + '</p>' : '');
    }).catch(function () {});
  }
  ['input'].forEach(function (ev) { $('cwBody').addEventListener(ev, schedule); $('cwSubject').addEventListener(ev, schedule); });
  $('cwPrevWho').addEventListener('change', preview);

  // ── Załączniki ────────────────────────────────────────────
  $('cwFiles').addEventListener('change', function () {
    $('cwFileList').innerHTML = [].map.call(this.files, function (f) { return '<li>' + esc(f.name) + ' (' + Math.ceil(f.size / 1024) + ' KB)</li>'; }).join('');
  });

  // ── Nawigacja ─────────────────────────────────────────────
  function check(i) {
    if (i === 0 && !sel.size) return 'Wybierz co najmniej jednego odbiorcę.';
    if (i === 2) {
      if (!$('cwBody').value.trim()) return 'Wpisz treść wiadomości.';
      if (ch() === 'email' && !$('cwSubject').value.trim()) return 'Wpisz temat e-maila.';
    }
    return '';
  }
  function summary() {
    var c = ch(), miss = 0, names = [];
    sel.forEach(function (r) { if (missing(r)) { miss++; if (names.length < 5) names.push(r.name); } });
    var files = $('cwFiles').files.length, tpl = $('cwTplName').value;
    var rows = [['Odbiorcy', sel.size + (miss ? ' (w tym ' + miss + ' bez ' + (c === 'sms' ? 'telefonu' : 'adresu') + ')' : '')],
      ['Kanał', {email: 'E-mail', sms: 'SMS', telefon: 'Notatka z rozmowy'}[c]], ['Szablon', tpl || 'bez szablonu']];
    if (c === 'email') rows.push(['Temat', $('cwSubject').value], ['Załączniki', files ? files + ' plik(i)' : 'brak']);
    $('cwSummary').innerHTML = rows.map(function (r) { return '<dt class="col-sm-3">' + esc(r[0]) + '</dt><dd class="col-sm-9">' + esc(r[1]) + '</dd>'; }).join('');
    $('cwMissing').hidden = !miss;
    $('cwMissing').textContent = miss ? 'Do ' + miss + ' odbiorców nic nie dojdzie (' + names.join(', ') + (miss > names.length ? '…' : '') + ') — zostanie tylko wpis w historii. Możesz ich usunąć w kroku 1.' : '';
    $('cwQueueInfo').hidden = sel.size < 10 || c !== 'email';
    var w = $('cwSenderWrap'); if (w) w.hidden = c !== 'email';
    $('cwOnlyLog').closest('.form-check').hidden = c === 'telefon';
    $('cwSend').querySelector('span').textContent = c === 'telefon' || $('cwOnlyLog').checked ? 'Zapisz w historii' : 'Wyślij do ' + (sel.size - miss);
  }
  $('cwOnlyLog').addEventListener('change', summary);
  function show(i) {
    step = i; last = Math.max(last, i);
    steps.forEach(function (s, k) { s.hidden = k !== i; });
    nav.forEach(function (b, k) {
      b.disabled = k > last; b.classList.toggle('is-done', k < i);
      if (k === i) b.setAttribute('aria-current', 'step'); else b.removeAttribute('aria-current');
    });
    $('cwPrev').hidden = i === 0; $('cwNext').hidden = i === steps.length - 1; $('cwSend').hidden = i !== steps.length - 1;
    var email = ch() === 'email';
    $('cwSubjWrap').hidden = !email; $('cwAttNo').hidden = email; $('cwAttYes').hidden = !email;
    if (i === 2) { preview(); smsCount(); }
    if (i === 4) summary();
    err(''); var h = steps[i].querySelector('h2'); h && h.focus();
  }
  $('cwNext').addEventListener('click', function () { var e = check(step); if (e) { err(e); return; } show(step + 1); });
  $('cwPrev').addEventListener('click', function () { show(step - 1); });
  nav.forEach(function (b, k) { b.addEventListener('click', function () { if (k > step) { for (var j = step; j < k; j++) { var e = check(j); if (e) { show(j); err(e); return; } } } show(k); }); });

  $('cwForm').addEventListener('submit', function (e) {
    for (var j = 0; j < steps.length; j++) { var m = check(j); if (m) { e.preventDefault(); show(j); err(m); return; } }
    var box = $('cwRecipInputs'); box.innerHTML = '';
    sel.forEach(function (r) { var i = document.createElement('input'); i.type = 'hidden'; i.name = 'recipient_ids[]'; i.value = r.id; box.appendChild(i); });
    $('cwDoSend').value = (ch() === 'telefon' || $('cwOnlyLog').checked) ? '' : '1';
    if ($('cwDoSend').value && !confirm('Wysłać wiadomość do ' + sel.size + ' odbiorców?')) { e.preventDefault(); return; }
    $('cwSend').disabled = true;
  });

  filterTpl(); paint(); show(0);
})();
</script>
<?php include __DIR__ . '/includes/footer_crm.php'; ?>
