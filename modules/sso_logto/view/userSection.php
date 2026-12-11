<?php
/**
 * modules/sso_logto/view/userSection.php — sekcja #sso „Logowanie jednokrotne” w Tożsamości (tozsamosc/index.php).
 * Zmienne z index.php: $db_user, $has_m365, $sec_title.
 *
 * Panel samoobsługi konta Logto (2026-12-11): konto, hasło, weryfikacja dwuetapowa, zalogowane urządzenia, zaufane
 * urządzenia i aplikacje z dostępem — przez Management API (logic/SsoSelfService.php, POST /sso/moje), bez odsyłania
 * do Account Center. Tylko klucz dostępu (WebAuthn) dodaje się na stronie logowania, bo wymaga przeglądarki.
 * Zakładanie konta i zmiana hasła: POST /sso/konto i /sso/haslo. Hasło do poczty jest osobne.
 */
require_once dirname(__DIR__) . '/logic/SsoAccounts.php';
require_once dirname(__DIR__) . '/logic/SsoSelfService.php';
require_once dirname(__DIR__, 3) . '/includes/qr.php';   // qr_data_uri: kod QR sekretu bez wysyłania na zewnątrz

$ssoEmail  = strtolower((string)($db_user['email'] ?? ''));
$ssoAcc    = $ssoEmail !== '' ? SsoAccounts::get($ssoEmail) : null;
$ssoReady  = SsoConfig::logtoConfigured();
$ssoHas    = $ssoAcc && !empty($ssoAcc['logto_id']);
$ssoHasCld = $ssoAcc && !empty($ssoAcc['cloud_uid']);
$ssoHost   = (string)parse_url(SsoConfig::logtoUrl(), PHP_URL_HOST);
$ssoCloudName = SsoConfig::cloudLabel();
$ssoCloudSelf = SsoConfig::cloudSelf() && SsoConfig::cloudConfigured();
$ssoDate   = fn(?string $d) => $d ? date('d.m.Y, H:i', strtotime($d)) : 'jeszcze nie';
$ssoBase   = rtrim(APP_URL, '/');
$ssoPost   = $ssoBase . '/sso/moje';
$ssoCsrf   = h(csrf_token());

$ssoData = null;
if ($ssoReady && $ssoHas) {
    try { $ssoData = SsoSelfService::load((string)$ssoAcc['logto_id']); } catch (\Throwable $e) { $ssoData = ['errors' => ['all' => $e->getMessage()]]; }
}
$ssoCodes = $_SESSION['sso_self_codes'] ?? null;   // kody zapasowe: pokazujemy raz
unset($_SESSION['sso_self_codes']);
$ssoTotp = SsoSelfService::pendingTotp();

/** Ukryte pola formularza samoobsługi. */
$ssoHidden = function (string $op, string $ref = '') use ($ssoCsrf): string {
    return '<input type="hidden" name="_csrf" value="' . $ssoCsrf . '"><input type="hidden" name="op" value="' . h($op) . '">'
        . ($ref !== '' ? '<input type="hidden" name="ref" value="' . h($ref) . '">' : '');
};
$ssoErr = function (string $k) use (&$ssoData): void {
    if (!empty($ssoData['errors'][$k])) echo '<p class="ma-muted small mb-0" role="status">Nie udało się wczytać: ' . h($ssoData['errors'][$k]) . '</p>';
};
?>
<section id="sso" class="ma-sec" aria-labelledby="sso-h" x-show="tab === 'sso'" x-cloak>
  <?php $sec_title('sso', 'Logowanie jednokrotne', 'Jedno konto i jedno hasło do chmury plików i aplikacji Fundacji. Logujesz się nim na stronie ' . $ssoHost . '.'); ?>

  <?php if (!$ssoReady): ?>
  <div class="ma-card"><p class="mb-0">Logowanie jednokrotne nie jest jeszcze uruchomione w organizacji.</p></div>

  <?php elseif (!$ssoHas): ?>
  <div class="ma-card">
    <?php if (SsoConfig::selfEnabled()): ?>
    <p>Nie masz jeszcze konta. Login to Twój adres <strong><?= h($ssoEmail) ?></strong>, a hasło wymyślasz sam(a).<?= $ssoCloudSelf ? ' Razem z nim powstanie konto w chmurze plików (' . h($ssoCloudName) . ') z tym samym hasłem.' : '' ?></p>
    <form method="post" action="<?= h($ssoBase . '/sso/konto') ?>" style="max-width:28rem" x-data="{p1:'',p2:''}">
      <input type="hidden" name="_csrf" value="<?= $ssoCsrf ?>">
      <div class="mb-2">
        <label for="ssoP1" class="form-label fw-semibold">Hasło</label>
        <input type="password" id="ssoP1" name="password" class="form-control" required minlength="10" maxlength="128" autocomplete="new-password" aria-describedby="ssoP1h" x-model="p1">
        <div id="ssoP1h" class="form-text">Co najmniej 10 znaków. Nie używaj hasła do SZO ani do poczty.</div>
      </div>
      <div class="mb-3">
        <label for="ssoP2" class="form-label fw-semibold">Powtórz hasło</label>
        <input type="password" id="ssoP2" name="password2" class="form-control" required minlength="10" maxlength="128" autocomplete="new-password" x-model="p2" aria-describedby="ssoP2h">
        <div id="ssoP2h" class="form-text" aria-live="polite"><span x-show="p2.length > 0 && p1 !== p2">Hasła się różnią.</span></div>
      </div>
      <button type="submit" class="tz-btn"><i class="bi bi-person-plus" aria-hidden="true"></i><?= $ssoCloudSelf ? 'Utwórz konta' : 'Utwórz konto' ?></button>
    </form>
    <?php else: ?>
    <p class="mb-0">Nie masz jeszcze konta. Zakłada je administrator, więc <a href="<?= h($ssoBase) ?>/helpdesk/index.php">napisz do helpdesku</a>.</p>
    <?php endif; ?>
  </div>

  <?php else:
    $ssoU = (array)($ssoData['user'] ?? []);
    $ssoMfa = (array)($ssoData['mfa'] ?? []);
    $ssoHasTotp = in_array('Totp', array_column($ssoMfa, 'type'), true);
    $ssoApps = [];   // clientId → nazwa aplikacji (z dostępów)
    foreach ((array)($ssoData['grants'] ?? []) as $g) $ssoApps[(string)($g['payload']['clientId'] ?? '')] = (string)($g['application']['name'] ?? '');
  ?>
  <?php if (!empty($ssoData['errors']['all'])): ?>
  <div class="ma-bar ma-bar--warn" role="alert"><i class="bi bi-exclamation-triangle-fill ma-bar-ic" aria-hidden="true"></i><div class="ma-bar-tx">Nie udało się połączyć z logowaniem jednokrotnym: <?= h($ssoData['errors']['all']) ?></div></div>
  <?php endif; ?>

  <!-- ── Konto ── -->
  <h2 class="ma-h2">Konto</h2>
  <div class="ma-card">
    <dl class="ma-rows">
      <div class="ma-row"><dt>Login</dt><dd><strong><?= h($ssoEmail) ?></strong> albo <code><?= h((string)($ssoU['username'] ?? $ssoAcc['logto_username'])) ?></code></dd></div>
      <div class="ma-row"><dt>Imię i nazwisko w aplikacjach</dt><dd>
        <form method="post" action="<?= h($ssoPost) ?>" class="d-flex flex-wrap gap-2 align-items-center" style="max-width:30rem">
          <?= $ssoHidden('name') ?>
          <label for="ssoName" class="visually-hidden">Imię i nazwisko</label>
          <input type="text" id="ssoName" name="name" class="form-control" style="flex:1 1 14rem" maxlength="128" required autocomplete="name" value="<?= h((string)($ssoU['name'] ?? '')) ?>">
          <button type="submit" class="tz-btn tz-btn--ghost tz-btn--sm">Zapisz</button>
        </form>
      </dd></div>
      <div class="ma-row"><dt>Hasło ustawione</dt><dd><?= h($ssoDate($ssoAcc['logto_pwd_at'] ?? null)) ?></dd></div>
      <div class="ma-row"><dt>Ostatnie logowanie</dt><dd><?= h(!empty($ssoU['lastSignInAt']) ? SsoSelfService::date($ssoU['lastSignInAt']) : $ssoDate($ssoAcc['last_sign_in_at'] ?? null)) ?></dd></div>
      <div class="ma-row"><dt>Chmura plików</dt><dd>
        <?php if ($ssoHasCld): ?>
          <?= h($ssoCloudName) ?>, login <strong><?= h((string)$ssoAcc['cloud_uid']) ?></strong>, to samo hasło
          <?php if (SsoConfig::cloudUrl() !== ''): ?> · <a href="<?= h(SsoConfig::cloudUrl()) ?>" target="_blank" rel="noopener">Otwórz<span class="visually-hidden"> chmurę (nowa karta)</span></a><?php endif; ?>
        <?php else: ?>nie masz konta w chmurze<?php endif; ?>
      </dd></div>
    </dl>
  </div>

  <!-- ── Hasło ── -->
  <?php $ssoAddCloud = !$ssoHasCld && $ssoCloudSelf && SsoConfig::selfEnabled(); ?>
  <h2 class="ma-h2"><?= $ssoAddCloud ? 'Hasło i chmura plików' : 'Hasło' ?></h2>
  <div class="ma-card">
    <?php if (!empty($ssoAcc['logto_pwd_reset_at']) && $ssoHasCld): ?>
      <p class="small" role="note"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Hasło zmieniłeś(-aś) na stronie logowania (<?= h($ssoDate($ssoAcc['logto_pwd_reset_at'])) ?>), a w chmurze plików działa jeszcze stare. Ustaw hasło tutaj, a znów będzie jedno.</p>
    <?php endif; ?>
    <?php if ($ssoAddCloud): ?><p class="small">Konta w chmurze (<?= h($ssoCloudName) ?>) jeszcze nie masz. Ustaw nowe hasło, a założymy je od razu z tym samym hasłem.</p><?php endif; ?>
    <form method="post" action="<?= h($ssoBase . ($ssoAddCloud ? '/sso/konto' : '/sso/haslo')) ?>" style="max-width:28rem" x-data="{p1:'',p2:''}">
      <input type="hidden" name="_csrf" value="<?= $ssoCsrf ?>">
      <div class="mb-2">
        <label for="ssoN1" class="form-label fw-semibold">Nowe hasło</label>
        <input type="password" id="ssoN1" name="password" class="form-control" required minlength="10" maxlength="128" autocomplete="new-password" aria-describedby="ssoN1h" x-model="p1">
        <div id="ssoN1h" class="form-text">Co najmniej 10 znaków.<?= $ssoHasCld ? ' Zmieni się też w chmurze plików.' : '' ?> Hasła do poczty i do SZO są osobne i zostają bez zmian.</div>
      </div>
      <div class="mb-3">
        <label for="ssoN2" class="form-label fw-semibold">Powtórz nowe hasło</label>
        <input type="password" id="ssoN2" name="password2" class="form-control" required minlength="10" maxlength="128" autocomplete="new-password" x-model="p2" aria-describedby="ssoN2h">
        <div id="ssoN2h" class="form-text" aria-live="polite"><span x-show="p2.length > 0 && p1 !== p2">Hasła się różnią.</span></div>
      </div>
      <button type="submit" class="tz-btn tz-btn--ghost"><i class="bi <?= $ssoAddCloud ? 'bi-cloud-plus' : 'bi-key' ?>" aria-hidden="true"></i><?= $ssoAddCloud ? 'Załóż konto w chmurze' : 'Zmień hasło' ?></button>
    </form>
  </div>

  <!-- ── Weryfikacja dwuetapowa ── -->
  <h2 class="ma-h2" id="sso-mfa-h">Weryfikacja dwuetapowa</h2>
  <div class="ma-card">
    <p class="ma-muted">Po haśle strona logowania poprosi o drugi składnik. Ktoś, kto pozna hasło, i tak się nie zaloguje.</p>
    <?php $ssoErr('mfa'); ?>

    <?php if (is_array($ssoCodes) && $ssoCodes): ?>
    <div class="ma-bar ma-bar--warn mb-3" role="alert" aria-labelledby="ssoCodesH"><i class="bi bi-exclamation-triangle-fill ma-bar-ic" aria-hidden="true"></i><div class="ma-bar-tx">
      <p class="fw-bold mb-1" id="ssoCodesH">Twoje kody zapasowe</p>
      <p class="small mb-2">Każdy kod działa raz, gdy nie masz przy sobie telefonu. Zapisz je teraz albo wydrukuj. Więcej ich nie pokażemy.</p>
      <ul class="list-unstyled font-monospace mb-0" style="columns:2;max-width:20rem"><?php foreach ($ssoCodes as $c): ?><li><?= h($c) ?></li><?php endforeach; ?></ul>
    </div></div>
    <?php endif; ?>

    <?php if ($ssoMfa): ?>
    <dl class="ma-rows mb-3">
      <?php foreach ($ssoMfa as $i => $m): $mt = (string)($m['type'] ?? ''); ?>
      <div class="ma-row"><dt><?= h(SsoSelfService::MFA_LABELS[$mt] ?? $mt) ?><?= !empty($m['name']) ? ' (' . h((string)$m['name']) . ')' : '' ?></dt><dd>
        <span class="small">Dodano <?= h(SsoSelfService::date($m['createdAt'] ?? null)) ?><?= !empty($m['lastUsedAt']) ? ', użyto ' . h(SsoSelfService::date($m['lastUsedAt'])) : '' ?><?= isset($m['remainCodes']) ? ', zostało kodów: ' . (int)$m['remainCodes'] : '' ?></span>
        <details class="mt-1">
          <summary class="ma-link" style="min-height:0">Usuń<span class="visually-hidden"> metodę: <?= h(SsoSelfService::MFA_LABELS[$mt] ?? $mt) ?></span></summary>
          <form method="post" action="<?= h($ssoPost) ?>" class="mt-2">
            <?= $ssoHidden('mfa_delete', (string)$m['id']) ?>
            <p class="small mb-2">Po usunięciu ta metoda przestanie działać przy logowaniu.</p>
            <button type="submit" class="tz-btn tz-btn--danger tz-btn--sm">Tak, usuń metodę</button>
          </form>
        </details>
      </dd></div>
      <?php endforeach; ?>
    </dl>
    <?php elseif (empty($ssoData['errors']['mfa'])): ?>
    <p><strong>Nie masz jeszcze drugiego składnika.</strong> Dodaj aplikację uwierzytelniającą, na przykład Microsoft Authenticator albo Google Authenticator.</p>
    <?php endif; ?>

    <?php if ($ssoTotp !== null): $ssoUri = SsoSelfService::totpUri($ssoTotp, $ssoEmail); $ssoQr = function_exists('qr_data_uri') ? qr_data_uri($ssoUri, 200) : null; ?>
    <div class="ma-card mb-3" style="box-shadow:none;border:1px solid var(--tz-line)">
      <h3 class="h6">Dodaj aplikację uwierzytelniającą</h3>
      <ol class="small">
        <li>Otwórz aplikację w telefonie i dodaj konto przez zeskanowanie kodu QR.</li>
        <li>Wpisz 6 cyfr, które pokaże aplikacja.</li>
      </ol>
      <?php if ($ssoQr): ?><img src="<?= h($ssoQr) ?>" width="200" height="200" alt="Kod QR do dodania konta FEER SSO w aplikacji uwierzytelniającej"><?php endif; ?>
      <p class="small">Nie możesz zeskanować? Wpisz ręcznie klucz: <code class="user-select-all"><?= h(trim(chunk_split($ssoTotp, 4, ' '))) ?></code></p>
      <form method="post" action="<?= h($ssoPost) ?>" class="d-flex flex-wrap gap-2 align-items-end" style="max-width:30rem">
        <?= $ssoHidden('totp_confirm') ?>
        <div><label for="ssoTotpCode" class="form-label fw-semibold">Kod z aplikacji</label>
          <input type="text" id="ssoTotpCode" name="code" class="form-control" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" autocomplete="one-time-code" required style="max-width:10rem"></div>
        <button type="submit" class="tz-btn">Potwierdź</button>
      </form>
      <form method="post" action="<?= h($ssoPost) ?>" class="mt-2"><?= $ssoHidden('totp_cancel') ?><button type="submit" class="tz-btn tz-btn--subtle tz-btn--sm">Anuluj</button></form>
    </div>
    <?php endif; ?>

    <div class="d-flex flex-wrap gap-2 align-items-start">
      <?php if (!$ssoHasTotp && $ssoTotp === null): ?>
      <form method="post" action="<?= h($ssoPost) ?>"><?= $ssoHidden('totp_start') ?><button type="submit" class="tz-btn"><i class="bi bi-phone" aria-hidden="true"></i>Dodaj aplikację uwierzytelniającą</button></form>
      <?php endif; ?>
      <details>
        <summary class="tz-btn tz-btn--ghost" style="list-style:none"><i class="bi bi-list-ol" aria-hidden="true"></i>Nowe kody zapasowe</summary>
        <form method="post" action="<?= h($ssoPost) ?>" class="mt-2">
          <?= $ssoHidden('backup') ?>
          <p class="small mb-2">Stare kody zapasowe przestaną działać.</p>
          <button type="submit" class="tz-btn tz-btn--sm">Utwórz kody</button>
        </form>
      </details>
    </div>
    <?php $ssoAcUrl = rtrim(SsoConfig::logtoUrl(), '/') . '/account/security'; ?>
    <div class="mt-3" x-data="ssoPasskey(<?= h(json_encode(['url' => $ssoPost, 'csrf' => csrf_token()])) ?>)">
      <h3 class="h6">Klucz dostępu</h3>
      <p class="small mb-2">Logujesz się odciskiem palca, Face ID, kodem PIN komputera albo kluczem USB. Taki klucz działa też jako drugi składnik.</p>
      <template x-if="!supported">
        <p class="small mb-0" role="status">Ta przeglądarka nie obsługuje kluczy dostępu. Otwórz tę stronę w Chrome, Edge albo Safari.</p>
      </template>
      <form x-show="supported && step === 1" x-cloak @submit.prevent="sendCode" class="d-flex flex-wrap gap-2 align-items-end" style="max-width:36rem">
        <div style="flex:1 1 12rem"><label for="ssoPkName" class="form-label small">Nazwa klucza</label>
          <input type="text" id="ssoPkName" class="form-control" maxlength="64" x-model="name" placeholder="np. Laptop służbowy" autocomplete="off"></div>
        <button type="submit" class="tz-btn" :disabled="busy"><i class="bi bi-fingerprint" aria-hidden="true"></i>Dodaj klucz dostępu</button>
      </form>
      <form x-show="supported && step === 2" x-cloak @submit.prevent="add" class="d-flex flex-wrap gap-2 align-items-end" style="max-width:36rem">
        <div><label for="ssoPkCode" class="form-label small">Kod z e-maila wysłanego na <span x-text="email"></span></label>
          <input type="text" id="ssoPkCode" x-ref="code" class="form-control" required x-model="code" inputmode="numeric" maxlength="8" autocomplete="one-time-code" style="max-width:10rem" :aria-invalid="err ? 'true' : null" aria-describedby="ssoPkMsg"></div>
        <button type="submit" class="tz-btn" :disabled="busy"><span x-text="busy ? 'Czekam na klucz…' : 'Dalej'"></span></button>
        <button type="button" class="tz-btn tz-btn--subtle tz-btn--sm" @click="reset()">Anuluj</button>
      </form>
      <p id="ssoPkMsg" class="small mt-2 mb-0" :class="err && 'text-danger'" aria-live="polite" x-text="msg"></p>
      <p class="small mb-0" x-show="fallback" x-cloak>Możesz też dodać klucz na <a href="<?= h($ssoAcUrl) ?>" target="_blank" rel="noopener">stronie logowania jednokrotnego<span class="visually-hidden"> (nowa karta)</span></a>.</p>
    </div>
    <script>
    document.addEventListener('alpine:init', function () {
      Alpine.data('ssoPasskey', function (cfg) {
        var b64 = function (s) { s = s.replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) s += '='; return Uint8Array.from(atob(s), function (c) { return c.charCodeAt(0); }).buffer; };
        var enc = function (buf) { var s = '', a = new Uint8Array(buf); for (var i = 0; i < a.length; i++) s += String.fromCharCode(a[i]); return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); };
        var post = function (data) {
          var fd = new FormData(); fd.append('_csrf', cfg.csrf);
          Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
          return fetch(cfg.url, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
        };
        return {
          supported: !!(window.PublicKeyCredential && navigator.credentials && navigator.credentials.create),
          name: '', code: '', email: '', step: 1, busy: false, msg: '', err: false, fallback: false,
          fail: function (m) { this.busy = false; this.err = true; this.msg = m; this.fallback = true; },
          reset: function () { post({ op: 'pk_cancel' }).catch(function () {}); this.step = 1; this.code = ''; this.msg = ''; this.err = false; this.busy = false; },
          sendCode: function () {
            var self = this;
            self.busy = true; self.err = false; self.fallback = false; self.msg = 'Wysyłam kod…';
            post({ op: 'pk_code' }).then(function (j) {
              if (!j.ok) return self.fail(j.error);
              self.busy = false; self.email = j.email; self.step = 2;
              self.msg = 'Wysłaliśmy kod na ' + j.email + '. Wpisz go i kliknij Dalej.';
              self.$nextTick(function () { self.$refs.code.focus(); });
            }).catch(function () { self.fail('Nie udało się wysłać kodu. Spróbuj ponownie.'); });
          },
          add: function () {
            var self = this;
            self.busy = true; self.err = false; self.fallback = false; self.msg = 'Sprawdzam kod…';
            post({ op: 'pk_start', code: self.code }).then(function (j) {
              if (!j.ok) throw { user: j.error };
              var o = j.options;
              o.challenge = b64(o.challenge);
              o.user.id = b64(o.user.id);
              (o.excludeCredentials || []).forEach(function (c) { c.id = b64(c.id); });
              self.msg = 'Potwierdź klucz w okienku przeglądarki.';
              return navigator.credentials.create({ publicKey: o });
            }).then(function (c) {
              var r = c.response;
              var cred = { id: c.id, rawId: enc(c.rawId), type: c.type, authenticatorAttachment: c.authenticatorAttachment || undefined,
                clientExtensionResults: c.getClientExtensionResults ? c.getClientExtensionResults() : {},
                response: { clientDataJSON: enc(r.clientDataJSON), attestationObject: enc(r.attestationObject),
                            transports: r.getTransports ? r.getTransports() : [] } };
              self.msg = 'Zapisuję klucz…';
              return post({ op: 'pk_finish', name: self.name, credential: JSON.stringify(cred) });
            }).then(function (j) {
              if (!j.ok) throw { user: j.error, restart: true };
              location.hash = 'sso'; location.reload();
            }).catch(function (e) {
              if (e && e.user && !e.restart && self.step === 2 && /kod/i.test(e.user) && !/od nowa/i.test(e.user)) { self.busy = false; self.err = true; self.msg = e.user; return; }   // zły kod: można poprawić
              post({ op: 'pk_cancel' }).catch(function () {});
              self.step = 1; self.code = '';
              if (e && e.user) return self.fail(e.user);
              if (e && e.name === 'NotAllowedError') return self.fail('Anulowano albo minął czas na potwierdzenie klucza. Spróbuj ponownie.');
              if (e && e.name === 'InvalidStateError') return self.fail('Ten klucz jest już dodany do Twojego konta.');
              if (e && e.name === 'SecurityError') return self.fail('Przeglądarka nie pozwoliła dodać klucza z tej strony.');
              self.fail('Nie udało się dodać klucza. Spróbuj ponownie.');
            });
          }
        };
      });
    });
    </script>
  </div>

  <!-- ── Zalogowane urządzenia ── -->
  <h2 class="ma-h2">Gdzie jesteś zalogowany(-a)</h2>
  <div class="ma-card">
    <?php $ssoErr('sessions'); ?>
    <?php $ssoSess = (array)($ssoData['sessions'] ?? []); ?>
    <?php if (!$ssoSess && empty($ssoData['errors']['sessions'])): ?>
    <p class="mb-0">Nie jesteś teraz zalogowany(-a) na stronie logowania jednokrotnego.</p>
    <?php else: ?>
    <p class="ma-muted">Nie znasz któregoś logowania? Wyloguj je i zmień hasło.</p>
    <dl class="ma-rows">
      <?php foreach ($ssoSess as $s): $sp = (array)($s['payload'] ?? []);
        $sApps = array_filter(array_map(fn($c) => $ssoApps[$c] ?? '', array_keys((array)($sp['authorizations'] ?? [])))); ?>
      <div class="ma-row"><dt>Logowanie <?= h(SsoSelfService::date($sp['loginTs'] ?? null)) ?></dt><dd class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
        <span class="small"><?= $sApps ? 'Aplikacje: ' . h(implode(', ', $sApps)) . '. ' : '' ?>Wygasa <?= h(SsoSelfService::date($s['expiresAt'] ?? ($sp['exp'] ?? null))) ?></span>
        <form method="post" action="<?= h($ssoPost) ?>"><?= $ssoHidden('session_delete', (string)($sp['uid'] ?? '')) ?><button type="submit" class="tz-btn tz-btn--ghost tz-btn--sm">Wyloguj<span class="visually-hidden"> logowanie z <?= h(SsoSelfService::date($sp['loginTs'] ?? null)) ?></span></button></form>
      </dd></div>
      <?php endforeach; ?>
    </dl>
    <?php endif; ?>

    <?php $ssoTr = (array)($ssoData['trusted'] ?? []); if ($ssoTr): ?>
    <h3 class="h6 mt-3">Zaufane urządzenia</h3>
    <p class="ma-muted small">Na tych urządzeniach nie pytamy o drugi składnik.</p>
    <dl class="ma-rows">
      <?php foreach ($ssoTr as $t): $tl = SsoSelfService::uaLabel($t['userAgent'] ?? null) . (!empty($t['city']) ? ', ' . $t['city'] : ''); ?>
      <div class="ma-row"><dt><?= h($tl) ?></dt><dd class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
        <span class="small">Ostatnio <?= h(SsoSelfService::date($t['lastUsedAt'] ?? null)) ?></span>
        <form method="post" action="<?= h($ssoPost) ?>"><?= $ssoHidden('trusted_delete', (string)$t['id']) ?><button type="submit" class="tz-btn tz-btn--ghost tz-btn--sm">Usuń<span class="visually-hidden"> zaufane urządzenie <?= h($tl) ?></span></button></form>
      </dd></div>
      <?php endforeach; ?>
    </dl>
    <?php endif; ?>
  </div>

  <!-- ── Aplikacje z dostępem ── -->
  <?php $ssoGr = (array)($ssoData['grants'] ?? []); if ($ssoGr || !empty($ssoData['errors']['grants'])): ?>
  <h2 class="ma-h2">Aplikacje z dostępem do konta</h2>
  <div class="ma-card">
    <?php $ssoErr('grants'); ?>
    <dl class="ma-rows">
      <?php foreach ($ssoGr as $g): $gn = (string)($g['application']['name'] ?? 'Aplikacja'); ?>
      <div class="ma-row"><dt><?= h($gn) ?></dt><dd class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
        <span class="small">Dostęp do <?= h(SsoSelfService::date($g['expiresAt'] ?? null)) ?></span>
        <form method="post" action="<?= h($ssoPost) ?>"><?= $ssoHidden('grant_delete', (string)$g['id']) ?><button type="submit" class="tz-btn tz-btn--ghost tz-btn--sm">Odbierz dostęp<span class="visually-hidden"> aplikacji <?= h($gn) ?></span></button></form>
      </dd></div>
      <?php endforeach; ?>
    </dl>
  </div>
  <?php endif; ?>

  <?php endif; ?>

  <details class="ma-why mt-3">
    <summary>Ile mam haseł w organizacji?</summary>
    <p>Trzy, każde osobne. Logowanie jednokrotne i chmura plików mają jedno wspólne hasło (zmieniasz je tutaj albo na stronie <a href="<?= h($ssoBase) ?>/nowehaslo">Nowe hasło</a>). Poczta ma własne hasło, celowo inne. Hasło do SZO<?= $has_m365 ? ' i Microsoft 365' : '' ?> zmieniasz w <a href="#bezpieczenstwo" @click.prevent="go('bezpieczenstwo', 'haslo')">Zabezpieczeniach</a>. Nikt z Fundacji nie poprosi Cię o żadne z nich.</p>
  </details>
</section>
