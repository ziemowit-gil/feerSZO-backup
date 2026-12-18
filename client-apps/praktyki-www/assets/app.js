/*
 * praktyki.feer.org.pl — cienki klient REST API SZO (modules/internships/api.php). Bez bazy, bez kroku budowania.
 * Trasy w #hash: /, /zgloszenie, /logowanie, /praktyka, /dziennik, /zadania, /dokumenty, /dostepnosc.
 * Logowanie: Logto (authorization code + PKCE, token dla zasobu API) albo osobisty token „ipk_…” od opiekuna.
 * Token tylko w sessionStorage (znika po zamknięciu karty). Dostępność: po zmianie widoku fokus na <h1> i nowy tytuł
 * karty, komunikaty w regionie aria-live, błędy formularzy w podsumowaniu (linki do pól) i przy polach (aria-describedby).
 */
(function () {
  'use strict';
  if (window.top !== window.self) { document.documentElement.hidden = true; window.top.location = window.self.location.href; return; }
  var C = window.PRK_CONFIG || {};
  var main = document.getElementById('main');
  var live = document.getElementById('live');
  var nav = document.getElementById('nav');
  var cache = {};

  // ── pomocnicze ────────────────────────────────────────────────────────────
  function h(v) {
    return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
  }
  function announce(msg) { live.textContent = ''; setTimeout(function () { live.textContent = msg; }, 50); }
  function fmtDate(d) {
    if (!d) return '—';
    var p = String(d).slice(0, 10).split('-');
    return p.length === 3 ? p[2] + '.' + p[1] + '.' + p[0] : d;
  }
  function fmtHours(n) { return (Math.round(Number(n || 0) * 100) / 100).toString().replace('.', ','); }
  function hoursWord(n) { n = Number(n); return n === 1 ? 'godzina' : (n % 1 === 0 && [2, 3, 4].indexOf(n % 10) >= 0 && [12, 13, 14].indexOf(n % 100) < 0 ? 'godziny' : 'godzin'); }
  function today() { var d = new Date(); d.setMinutes(d.getMinutes() - d.getTimezoneOffset()); return d.toISOString().slice(0, 10); }
  var MODES = { stacjonarnie: 'Stacjonarnie', zdalnie: 'Zdalnie', hybrydowo: 'Hybrydowo' };
  var TYPES = { praktyka_studencka: 'Praktyka studencka', praktyka_szkolna: 'Praktyka szkolna', staz_pup: 'Staż z urzędu pracy (PUP)', staz_projektowy: 'Staż w projekcie' };
  var LOG_STATUS = { zgloszony: ['czeka na zatwierdzenie', 'warn'], zatwierdzony: ['zatwierdzony', 'ok'], odrzucony: ['odrzucony', 'err'] };
  var SIG = { do_podpisu: 'do podpisu', podpisany: 'podpisany', odrzucony: 'odrzucony', nie_wymaga: 'nie wymaga podpisu' };

  // ── sesja ─────────────────────────────────────────────────────────────────
  var S = {
    get token() { return sessionStorage.getItem('prk_token') || ''; },
    get method() { return sessionStorage.getItem('prk_method') || ''; },
    set: function (t, m) { sessionStorage.setItem('prk_token', t); sessionStorage.setItem('prk_method', m); cache = {}; },
    clear: function () { sessionStorage.removeItem('prk_token'); sessionStorage.removeItem('prk_method'); cache = {}; }
  };

  // ── API ───────────────────────────────────────────────────────────────────
  function ApiError(status, body) {
    var e = (body && body.error) || {};
    this.status = status; this.code = e.code || 'error'; this.fields = e.fields || {};
    this.message = e.message || (status === 0 ? 'Brak połączenia z serwerem. Sprawdź internet i spróbuj ponownie.' : 'Wystąpił błąd (' + status + ').');
  }
  function api(path, opts) {
    opts = opts || {};
    var headers = { 'Accept': 'application/json' };
    if (opts.body && !opts.form) headers['Content-Type'] = 'application/json';
    if (opts.auth !== false && S.token) headers['Authorization'] = 'Bearer ' + S.token;
    return fetch(C.apiBase + path, { method: opts.method || 'GET', headers: headers, body: opts.form ? opts.body : (opts.body ? JSON.stringify(opts.body) : undefined), credentials: 'omit', cache: 'no-store' })
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (b) {
          if (r.ok) return b;
          if (r.status === 401 && opts.auth !== false) { S.clear(); renderNav(); }
          throw new ApiError(r.status, b);
        });
      }, function () { throw new ApiError(0, null); });
  }
  function cached(path) {
    if (cache.__tok !== S.token) cache = { __tok: S.token };
    if (!cache[path]) cache[path] = api(path).catch(function (e) { delete cache[path]; throw e; });
    return cache[path];
  }

  // ── Logto: authorization code + PKCE ──────────────────────────────────────
  function b64url(buf) {
    return btoa(String.fromCharCode.apply(null, new Uint8Array(buf))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }
  function rand(n) { var a = new Uint8Array(n); crypto.getRandomValues(a); return b64url(a); }
  function redirectUri() { return location.origin + location.pathname; }
  function logtoEnabled() { return !!(C.logto && C.logto.appId && window.crypto && crypto.subtle); }

  function logtoLogin() {
    var verifier = rand(48), state = rand(16);
    sessionStorage.setItem('prk_pkce', JSON.stringify({ v: verifier, s: state }));
    return crypto.subtle.digest('SHA-256', new TextEncoder().encode(verifier)).then(function (d) {
      var q = new URLSearchParams({
        client_id: C.logto.appId, redirect_uri: redirectUri(), response_type: 'code', scope: C.logto.scopes,
        resource: C.logto.resource, state: state, code_challenge: b64url(d), code_challenge_method: 'S256', ui_locales: 'pl'
      });
      location.assign(C.logto.endpoint + '/oidc/auth?' + q.toString());
    });
  }

  function logtoCallback() {
    var q = new URLSearchParams(location.search);
    if (!q.has('code') && !q.has('error')) return Promise.resolve(false);
    var saved = JSON.parse(sessionStorage.getItem('prk_pkce') || '{}');
    sessionStorage.removeItem('prk_pkce');
    history.replaceState(null, '', location.pathname + '#/praktyka');
    if (q.has('error')) return Promise.reject(new Error('Logowanie przerwane: ' + (q.get('error_description') || q.get('error'))));
    if (!saved.v || saved.s !== q.get('state')) return Promise.reject(new Error('Sesja logowania wygasła. Zaloguj się ponownie.'));
    var body = new URLSearchParams({ grant_type: 'authorization_code', code: q.get('code'), redirect_uri: redirectUri(), code_verifier: saved.v, client_id: C.logto.appId, resource: C.logto.resource });
    return fetch(C.logto.endpoint + '/oidc/token', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body, credentials: 'omit' })
      .then(function (r) { return r.json().then(function (j) { if (!r.ok || !j.access_token) throw new Error('Nie udało się zalogować (' + (j.error_description || j.error || r.status) + ').'); return j; }); })
      .then(function (j) { S.set(j.access_token, 'logto'); if (j.id_token) sessionStorage.setItem('prk_idt', j.id_token); return true; });
  }

  function logout() {
    var wasLogto = S.method === 'logto';
    var idt = sessionStorage.getItem('prk_idt');
    S.clear(); sessionStorage.removeItem('prk_idt');
    if (wasLogto && logtoEnabled()) {
      var q = new URLSearchParams({ client_id: C.logto.appId, post_logout_redirect_uri: redirectUri() });
      if (idt) q.set('id_token_hint', idt);
      location.assign(C.logto.endpoint + '/oidc/session/end?' + q.toString());
      return;
    }
    location.hash = '#/';
    announce('Wylogowano.');
  }

  // ── nawigacja i widoki ────────────────────────────────────────────────────
  function renderNav() {
    var r = route();
    var items = S.token
      ? [['/praktyka', 'Moja praktyka'], ['/dziennik', 'Dziennik'], ['/zadania', 'Zadania'], ['/dokumenty', 'Dokumenty']]
      : [['/', 'Start'], ['/zgloszenie', 'Zgłoś się'], ['/logowanie', 'Zaloguj się']];
    nav.innerHTML = '<ul>' + items.map(function (i) {
      return '<li><a href="#' + i[0] + '"' + (r === i[0] ? ' aria-current="page"' : '') + '>' + h(i[1]) + '</a></li>';
    }).join('') + (S.token ? '<li><button type="button" id="logout">Wyloguj</button></li>' : '') + '</ul>';
    var lo = document.getElementById('logout');
    if (lo) lo.addEventListener('click', logout);
  }

  function route() { return (location.hash.replace(/^#/, '') || '/').split('?')[0]; }

  /** Wstawia widok, ustawia tytuł karty i przenosi fokus na nagłówek (WCAG 2.4.2, 2.4.3). */
  function show(title, html, opts) {
    document.title = title + ' — Praktyki i staże FEER';
    main.innerHTML = html;
    main.querySelectorAll('[data-w]').forEach(function (el) { el.style.width = Math.max(0, Math.min(100, Number(el.dataset.w))) + '%'; });
    var h1 = main.querySelector('h1');
    if (h1 && !(opts && opts.noFocus)) { h1.setAttribute('tabindex', '-1'); h1.focus(); }
  }
  function loading(title) { show(title, '<h1>' + h(title) + '</h1><p role="status">Wczytywanie…</p>'); }
  function errorBox(e) {
    return '<div class="note note--err" role="alert"><h2>Nie udało się wczytać danych</h2><p>' + h(e.message) + '</p>' +
      (e.status === 401 ? '<p><a class="btn" href="#/logowanie">Zaloguj się ponownie</a></p>' : '') +
      (e.status === 403 ? '<p>Napisz do nas: <a href="mailto:' + h(C.contactEmail) + '">' + h(C.contactEmail) + '</a>.</p>' : '') + '</div>';
  }
  function needAuth() {
    if (S.token) return false;
    location.hash = '#/logowanie';
    return true;
  }

  var views = {
    '/': viewHome, '/zgloszenie': viewApply, '/logowanie': viewLogin, '/praktyka': viewInternship,
    '/dziennik': viewLogs, '/zadania': viewTasks, '/dokumenty': viewDocs, '/dostepnosc': viewA11y
  };

  function dispatch() {
    renderNav();
    var v = views[route()];
    if (!v) { show('Nie znaleziono strony', '<h1>Nie znaleziono strony</h1><p><a href="#/">Wróć na stronę główną</a></p>'); return; }
    v();
  }

  // ── Start ─────────────────────────────────────────────────────────────────
  function viewHome() {
    if (S.token) { location.hash = '#/praktyka'; return; }
    show('Praktyki i staże', '<p class="kicker">Fundacja FEER</p><h1>Praktyki i staże</h1>' +
      '<p class="lead">Przyjmujemy na praktyki studenckie i szkolne oraz staże z urzędów pracy i projektów. Zadbamy o dostosowanie stanowiska i zadań do Twoich potrzeb.</p>' +
      '<div class="grid">' +
      '<a class="tile tile--w c-blue" href="#/zgloszenie"><span class="ic" aria-hidden="true">✎</span><span><span class="lbl">Zgłoś się</span><span class="sub">Formularz zajmie ok. 5 minut</span></span></a>' +
      '<a class="tile tile--w c-green" href="#/logowanie"><span class="ic" aria-hidden="true">→</span><span><span class="lbl">Zaloguj się</span><span class="sub">Dla osób w trakcie praktyki</span></span></a>' +
      '</div>' +
      '<h2>Jak to działa</h2><ol><li>Wysyłasz zgłoszenie przez formularz.</li><li>Odpowiadamy e-mailem w ciągu 7 dni roboczych i zapraszamy na rozmowę.</li><li>Podpisujemy porozumienie z uczelnią, szkołą albo urzędem pracy.</li><li>W panelu wpisujesz godziny, widzisz zadania i pobierasz dokumenty.</li></ol>');
  }

  // ── Zgłoszenie ────────────────────────────────────────────────────────────
  var APPLY_FIELDS = ['first_name', 'last_name', 'email', 'phone', 'type', 'organization_name', 'field_of_study', 'start_date', 'end_date', 'required_hours', 'availability', 'motivation', 'accessibility_needs', 'consent_rodo'];

  function field(id, label, input, o) {
    o = o || {};
    var hint = o.hint ? '<span class="hint" id="h-' + id + '">' + h(o.hint) + '</span>' : '';
    return '<div class="field"><label for="f-' + id + '">' + h(label) + (o.req ? ' <span class="req" aria-hidden="true">*</span>' : '') + '</label>' + hint + input + '<div id="e-' + id + '"></div></div>';
  }
  function inp(id, type, o) {
    o = o || {};
    return '<input id="f-' + id + '" name="' + id + '" type="' + type + '"' + (o.req ? ' required aria-required="true"' : '') + (o.ac ? ' autocomplete="' + o.ac + '"' : '') +
      (o.hint ? ' aria-describedby="h-' + id + '"' : '') + (o.extra || '') + '>';
  }

  function viewApply() {
    var typeOpts = '<option value="">— wybierz —</option>' + Object.keys(TYPES).map(function (k) { return '<option value="' + k + '">' + h(TYPES[k]) + '</option>'; }).join('');
    show('Zgłoszenie na praktykę lub staż', '<p class="kicker">Rekrutacja</p><h1>Zgłoszenie na praktykę lub staż</h1>' +
      '<p class="lead">Pola oznaczone gwiazdką (<span class="req" aria-hidden="true">*</span><span class="sr">gwiazdką</span>) są wymagane.</p>' +
      '<div id="summary"></div>' +
      '<form id="apply" novalidate>' +
      '<fieldset><legend>Dane kontaktowe</legend><div class="cols">' +
        field('first_name', 'Imię', inp('first_name', 'text', { req: 1, ac: 'given-name' }), { req: 1 }) +
        field('last_name', 'Nazwisko', inp('last_name', 'text', { req: 1, ac: 'family-name' }), { req: 1 }) +
        field('email', 'E-mail', inp('email', 'email', { req: 1, ac: 'email', hint: 1 }), { req: 1, hint: 'Na ten adres wyślemy odpowiedź.' }) +
        field('phone', 'Telefon', inp('phone', 'tel', { ac: 'tel' })) +
      '</div></fieldset>' +
      '<fieldset><legend>Praktyka lub staż</legend>' +
        field('type', 'Rodzaj', '<select id="f-type" name="type" required aria-required="true">' + typeOpts + '</select>', { req: 1 }) +
        field('organization_name', 'Uczelnia, szkoła albo urząd pracy', inp('organization_name', 'text', { hint: 1, ac: 'off', extra: ' list="dl-org"' }) + '<datalist id="dl-org"></datalist>', { hint: 'Zacznij pisać i wybierz z listy. Jeśli Twojej szkoły nie ma, wpisz pełną nazwę. Wymagane przy praktyce studenckiej, szkolnej i stażu z urzędu pracy.' }) +
        field('field_of_study', 'Kierunek, specjalność lub zawód', inp('field_of_study', 'text')) +
        '<div class="cols">' +
        field('start_date', 'Proponowany początek', inp('start_date', 'date', { hint: 1 }), { hint: 'Format: dzień, miesiąc, rok.' }) +
        field('end_date', 'Proponowany koniec', inp('end_date', 'date')) +
        '</div>' +
        field('required_hours', 'Wymagana liczba godzin', inp('required_hours', 'number', { hint: 1, extra: ' min="0" max="2000" step="1" inputmode="numeric"' }), { hint: 'Jeśli uczelnia lub szkoła określa wymiar praktyki.' }) +
        field('availability', 'Kiedy możesz pracować?', '<textarea id="f-availability" name="availability" aria-describedby="h-availability"></textarea>', { hint: 'Np. dni tygodnia, godziny, praca zdalna.' }) +
        field('motivation', 'Dlaczego chcesz odbyć praktykę w Fundacji?', '<textarea id="f-motivation" name="motivation"></textarea>') +
      '</fieldset>' +
      '<fieldset><legend>Dostosowanie praktyki</legend>' +
        field('accessibility_needs', 'Czy potrzebujesz dostosowań?', '<textarea id="f-accessibility_needs" name="accessibility_needs" aria-describedby="h-accessibility_needs"></textarea>',
          { hint: 'Nieobowiązkowe. Np. czytnik ekranu, praca zdalna, przerwy, tłumacz PJM. Te informacje widzi tylko opiekun praktyki.' }) +
      '</fieldset>' +
      '<fieldset><legend>Zgoda</legend>' +
        '<div class="field"><div class="check"><input id="f-consent_rodo" name="consent_rodo" type="checkbox" value="1" required aria-required="true" aria-describedby="h-consent_rodo">' +
        '<label for="f-consent_rodo">Zgadzam się na przetwarzanie moich danych przez Fundację FEER w celu rekrutacji na praktykę lub staż. <span class="req" aria-hidden="true">*</span></label></div>' +
        '<span class="hint" id="h-consent_rodo">Dane przechowujemy do 6 miesięcy od decyzji. Szczegóły: <a href="' + h(C.rodoUrl) + '" target="_blank" rel="noopener">polityka prywatności (otwiera się w nowej karcie)</a>.</span><div id="e-consent_rodo"></div></div>' +
      '</fieldset>' +
      '<div class="hp" aria-hidden="true"><label for="f-website">Nie wypełniaj tego pola</label><input id="f-website" name="website" type="text" tabindex="-1" autocomplete="off"></div>' +
      '<div class="actions"><button class="btn" type="submit">Wyślij zgłoszenie</button></div>' +
      '</form>');
    document.getElementById('apply').addEventListener('submit', submitApply);
    var typeSel = document.getElementById('f-type');
    typeSel.addEventListener('change', function () { loadOrgs(typeSel.value); });
    loadOrgs('');
  }

  function loadOrgs(type) {
    api('/organizations' + (type ? (C.apiBase.indexOf('?') >= 0 ? '&' : '?') + 'type=' + encodeURIComponent(type) : ''), { auth: false }).then(function (r) {
      var dl = document.getElementById('dl-org');
      if (dl) dl.innerHTML = r.data.map(function (o) { return '<option value="' + h(o.name) + '">' + h(o.group + (o.city ? ' · ' + o.city : '')) + '</option>'; }).join('');
    }).catch(function () {});
  }

  function setErrors(form, fields, order) {
    form.querySelectorAll('[aria-invalid]').forEach(function (el) {
      el.removeAttribute('aria-invalid');
      var hid = el.dataset.hint || 'h-' + el.name;
      if (document.getElementById(hid)) el.setAttribute('aria-describedby', hid); else el.removeAttribute('aria-describedby');
    });
    form.querySelectorAll('[id^="e-"]').forEach(function (el) { el.innerHTML = ''; });
    var keys = order.filter(function (k) { return fields[k]; }).concat(Object.keys(fields).filter(function (k) { return order.indexOf(k) < 0; }));
    keys.forEach(function (k) {
      var el = form.querySelector('[name="' + k + '"]'), box = document.getElementById('e-' + k);
      if (box) box.innerHTML = '<p class="err" id="err-' + k + '">' + h(fields[k]) + '</p>';
      if (el) {
        el.setAttribute('aria-invalid', 'true');
        var hk = el.dataset.hint || 'h-' + k;
        el.setAttribute('aria-describedby', ((document.getElementById(hk) ? hk + ' ' : '') + 'err-' + k));
      }
    });
    return keys;
  }
  function summary(target, keys, fields) {
    var box = document.getElementById(target);
    if (!keys.length) { box.innerHTML = ''; return; }
    box.innerHTML = '<div class="note note--err" role="alert" tabindex="-1"><h2>Popraw ' + keys.length + (keys.length === 1 ? ' pole' : (keys.length < 5 ? ' pola' : ' pól')) + '</h2><ul>' +
      keys.map(function (k) { return '<li><a href="#f-' + k + '" data-focus="f-' + k + '">' + h(fields[k]) + '</a></li>'; }).join('') + '</ul></div>';
    box.querySelectorAll('[data-focus]').forEach(function (a) {
      a.addEventListener('click', function (e) { e.preventDefault(); var el = document.getElementById(a.dataset.focus); if (el) el.focus(); });
    });
    box.firstChild.focus();
  }
  function busy(btn, on, text) {
    if (on) { btn.dataset.label = btn.textContent; btn.textContent = text; btn.setAttribute('aria-disabled', 'true'); btn.disabled = true; }
    else { btn.textContent = btn.dataset.label || btn.textContent; btn.removeAttribute('aria-disabled'); btn.disabled = false; }
  }

  function validateApply(d) {
    var e = {};
    if (!d.first_name) e.first_name = 'Podaj imię.';
    if (!d.last_name) e.last_name = 'Podaj nazwisko.';
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(d.email)) e.email = 'Podaj adres e-mail w formacie nazwa@domena.pl.';
    if (!d.type) e.type = 'Wybierz rodzaj praktyki lub stażu.';
    if (['praktyka_studencka', 'praktyka_szkolna', 'staz_pup'].indexOf(d.type) >= 0 && !d.organization_name) e.organization_name = d.type === 'staz_pup' ? 'Podaj nazwę urzędu pracy.' : 'Podaj nazwę uczelni lub szkoły.';
    if (d.start_date && d.end_date && d.end_date < d.start_date) e.end_date = 'Koniec nie może być wcześniej niż początek.';
    if (!d.consent_rodo) e.consent_rodo = 'Zaznacz zgodę na przetwarzanie danych w procesie rekrutacji.';
    return e;
  }

  function submitApply(ev) {
    ev.preventDefault();
    var f = ev.target, d = {};
    APPLY_FIELDS.concat(['website']).forEach(function (k) {
      var el = f.elements[k];
      d[k] = el.type === 'checkbox' ? el.checked : el.value.trim();
    });
    var errs = validateApply(d);
    var keys = setErrors(f, errs, APPLY_FIELDS);
    summary('summary', keys, errs);
    if (keys.length) return;
    var btn = f.querySelector('button[type=submit]');
    busy(btn, true, 'Wysyłanie…');
    announce('Wysyłanie zgłoszenia.');
    api('/apply', { method: 'POST', body: d, auth: false }).then(function (r) {
      viewConfirm(r.data);
    }).catch(function (e) {
      busy(btn, false);
      if (e.status === 422) { var k = setErrors(f, e.fields, APPLY_FIELDS); summary('summary', k, e.fields); return; }
      document.getElementById('summary').innerHTML = '<div class="note note--err" role="alert" tabindex="-1"><h2>Nie wysłano zgłoszenia</h2><p>' + h(e.message) + '</p></div>';
      document.getElementById('summary').firstChild.focus();
    });
  }

  function viewConfirm(r) {
    var steps = r.application_form ? [
      ['Sprawdź pocztę', 'Na adres ' + r.email + ' wysłaliśmy potwierdzenie z numerem zgłoszenia i kodem dostępu do panelu. Sprawdź też folder „Spam”.'],
      ['Pobierz podanie', 'Zaloguj się kodem z e-maila i w zakładce „Dokumenty” pobierz podanie do Zarządu Fundacji FEER.'],
      ['Podpisz i wgraj skan', 'Wydrukuj podanie, podpisz je i wgraj w panelu skan albo czytelne zdjęcie (PDF, JPG lub PNG).'],
      ['Wyślij oryginał', 'W ciągu ' + r.original_days + ' dni od wgrania skanu wyślij oryginał pocztą na adres: ' + r.postal_address + '. Na kopercie dopisz numer ' + r.reference + '.'],
      ['Czekaj na odpowiedź', 'Odpowiemy e-mailem w ciągu 7 dni roboczych i zaprosimy na krótką rozmowę.']
    ] : [
      ['Sprawdź pocztę', 'Na adres ' + r.email + ' wysłaliśmy potwierdzenie z numerem zgłoszenia.'],
      ['Czekaj na odpowiedź', 'Odpowiemy e-mailem w ciągu 7 dni roboczych i zaprosimy na krótką rozmowę.']
    ];
    show('Zgłoszenie przyjęte ' + r.reference, '<section class="confirm" aria-labelledby="cf-h">' +
      '<p class="confirm__ok" aria-hidden="true">✓</p>' +
      '<h1 id="cf-h">Zgłoszenie przyjęte</h1>' +
      '<p class="confirm__lbl">Twój numer zgłoszenia</p><p class="confirm__num">' + h(r.reference) + '</p>' +
      '<p class="confirm__hint">Zapisz go: podawaj go w kontakcie z Fundacją i na kopercie z oryginałem podania.</p></section>' +
      '<h2>Co dalej?</h2><ol class="steps">' + steps.map(function (s) { return '<li><strong>' + h(s[0]) + '</strong><span>' + h(s[1]) + '</span></li>'; }).join('') + '</ol>' +
      '<div class="actions">' + (r.application_form ? '<a class="btn" href="#/logowanie">Zaloguj się do panelu</a>' : '') +
      '<button class="btn btn--ghost" type="button" id="cf-print">Wydrukuj tę stronę</button><a class="btn btn--ghost" href="#/">Strona główna</a></div>');
    document.getElementById('cf-print').addEventListener('click', function () { window.print(); });
    announce('Zgłoszenie przyjęte. Numer ' + r.reference + '.');
  }

  // ── Logowanie ─────────────────────────────────────────────────────────────
  function viewLogin() {
    if (S.token) { location.hash = '#/praktyka'; return; }
    var err = sessionStorage.getItem('prk_login_err');
    sessionStorage.removeItem('prk_login_err');
    show('Logowanie', '<p class="kicker">Panel praktykanta</p><h1>Zaloguj się</h1>' +
      (err ? '<div class="note note--err" role="alert"><p>' + h(err) + '</p></div>' : '') +
      '<div class="split"><div>' +
      (logtoEnabled() ? '<div class="box"><h2 class="mt0">Konto FEER</h2><p>Zaloguj się tym samym kontem, którego używasz w innych serwisach Fundacji.</p>' +
        '<button class="btn" type="button" id="sso">Zaloguj się przez FEER SSO</button></div>' : '') +
      '<form id="tokform" class="box" novalidate><h2 class="mt0">Kod dostępu od opiekuna</h2><div id="tsum"></div>' +
      field('token', 'Kod dostępu', inp('token', 'password', { req: 1, hint: 1, ac: 'off', extra: ' spellcheck="false" autocapitalize="off"' }), { req: 1, hint: 'Kod zaczyna się od „ipk_”. Otrzymasz go e-mailem od opiekuna praktyki.' }) +
      '<div class="check mb1"><input type="checkbox" id="showtok"><label for="showtok">Pokaż kod</label></div>' +
      '<button class="btn" type="submit">Zaloguj się kodem</button></form>' +
      '</div><aside class="box" aria-labelledby="help-h"><h2 id="help-h" class="mt0">Pomoc</h2><p>Nie masz dostępu? Napisz na <a href="mailto:' + h(C.contactEmail) + '">' + h(C.contactEmail) + '</a>.</p>' +
      '<p>Dostęp do panelu wygasa po zakończeniu praktyki.</p></aside></div>');
    var sso = document.getElementById('sso');
    if (sso) sso.addEventListener('click', function () { busy(sso, true, 'Przekierowanie…'); logtoLogin(); });
    document.getElementById('showtok').addEventListener('change', function (e) { document.getElementById('f-token').type = e.target.checked ? 'text' : 'password'; });
    document.getElementById('tokform').addEventListener('submit', function (ev) {
      ev.preventDefault();
      var f = ev.target, t = f.elements.token.value.trim();
      var errs = /^ipk_[0-9a-f]{48}$/.test(t) ? {} : { token: 'Kod powinien zaczynać się od „ipk_” i mieć 52 znaki. Sprawdź, czy skopiowano go w całości.' };
      var keys = setErrors(f, errs, ['token']);
      if (keys.length) { summary('tsum', keys, errs); return; }
      var btn = f.querySelector('button[type=submit]');
      busy(btn, true, 'Sprawdzanie…');
      S.set(t, 'token');
      api('/me').then(function (r) {
        cache['/me'] = Promise.resolve(r);
        announce('Zalogowano.');
        location.hash = '#/praktyka';
      }).catch(function (e) {
        S.clear(); busy(btn, false);
        var ee = { token: e.message };
        summary('tsum', setErrors(f, ee, ['token']), ee);
      });
    });
  }

  // ── Moja praktyka ─────────────────────────────────────────────────────────
  function viewInternship() {
    if (needAuth()) return;
    loading('Moja praktyka');
    cached('/me').then(function (r) {
      var d = r.data, hr = d.hours || {}, pct = hr.percent;
      var left = d.days_left;
      show('Moja praktyka', '<p class="kicker">' + h(d.type_label) + '</p><h1>Cześć, ' + h((d.person.name || '').split(' ')[0]) + '</h1>' +
        '<p class="lead">Status: <strong>' + h(d.status_label) + '</strong>' + (d.organization ? ' · ' + h(d.organization) : '') + '</p>' +
        '<div class="grid">' +
        '<a class="tile tile--w c-green" href="#/dziennik"><span class="ic" aria-hidden="true">⏱</span><span><span class="val">' + fmtHours(hr.approved) + (hr.required ? ' / ' + fmtHours(hr.required) : '') + '</span><span class="lbl">Zatwierdzone godziny</span>' + (hr.pending ? '<span class="sub">+ ' + fmtHours(hr.pending) + ' czeka na zatwierdzenie</span>' : '') + '</span></a>' +
        '<a class="tile c-teal" href="#/praktyka" aria-describedby="dates"><span class="ic" aria-hidden="true">📅</span><span><span class="val">' + (left == null ? '—' : Math.max(0, left)) + '</span><span class="lbl">Dni do końca</span></span></a>' +
        '<a class="tile c-blue" href="#/zadania"><span class="ic" aria-hidden="true">☑</span><span><span class="lbl">Zadania</span></span></a>' +
        '<a class="tile c-violet" href="#/dokumenty"><span class="ic" aria-hidden="true">🗎</span><span><span class="lbl">Dokumenty</span></span></a>' +
        '</div>' +
        (pct != null ? '<h2>Postęp godzin</h2><div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + pct + '" aria-label="Postęp godzin"><span data-w="' + pct + '"></span></div>' +
          '<p class="progress-lbl"><span>' + fmtHours(hr.approved) + ' z ' + fmtHours(hr.required) + ' ' + hoursWord(hr.required) + '</span><span>' + pct + '%</span></p>' : '') +
        '<h2>Szczegóły</h2><div class="box"><dl class="kv" id="dates">' +
        '<div><dt>Okres</dt><dd>' + fmtDate(d.start_date) + ' – ' + fmtDate(d.end_date) + '</dd></div>' +
        '<div><dt>Tryb pracy</dt><dd>' + h(MODES[d.work_mode] || d.work_mode) + '</dd></div>' +
        '<div><dt>Opiekun</dt><dd>' + (d.supervisor ? h(d.supervisor.name) + '<br><a href="mailto:' + h(d.supervisor.email) + '">' + h(d.supervisor.email) + '</a>' : 'zostanie wyznaczony') + '</dd></div>' +
        (d.project ? '<div><dt>Projekt</dt><dd>' + h(d.project) + '</dd></div>' : '') +
        '<div><dt>Badania lekarskie do</dt><dd>' + fmtDate(d.medical_exam_until) + '</dd></div>' +
        '<div><dt>Ubezpieczenie NNW do</dt><dd>' + fmtDate(d.insurance_until) + '</dd></div>' +
        '</dl></div>');
    }).catch(function (e) { show('Moja praktyka', '<h1>Moja praktyka</h1>' + errorBox(e)); });
  }

  // ── Dziennik ──────────────────────────────────────────────────────────────
  function viewLogs() {
    if (needAuth()) return;
    loading('Dziennik praktyk');
    Promise.all([cached('/me'), api('/me/logs'), cached('/me/tasks').catch(function () { return { data: [] }; })]).then(function (res) {
      var me = res[0].data, logs = res[1].data, tasks = res[2].data.filter(function (t) { return !t.done; });
      var canAdd = me.status === 'w_trakcie';
      var modeOpts = Object.keys(MODES).map(function (k) { return '<option value="' + k + '"' + (k === me.work_mode ? ' selected' : '') + '>' + h(MODES[k]) + '</option>'; }).join('');
      var taskOpts = '<option value="">— bez zadania —</option>' + tasks.map(function (t) { return '<option value="' + t.id + '">' + h(t.title) + '</option>'; }).join('');
      var minD = me.start_date || '', maxD = me.end_date && me.end_date < today() ? me.end_date : today();
      show('Dziennik praktyk', '<p class="kicker">Moja praktyka</p><h1>Dziennik praktyk</h1>' +
        '<p class="lead">Zatwierdzone: <strong>' + fmtHours(res[1].meta.approved_hours) + ' ' + hoursWord(res[1].meta.approved_hours) + '</strong>. Wpisy zatwierdza opiekun praktyki.</p>' +
        '<div class="split"><section aria-labelledby="list-h"><h2 id="list-h" class="mt0">Wpisy</h2>' +
        (logs.length ? '<ul class="rows">' + logs.map(function (l) {
          var st = LOG_STATUS[l.status] || [l.status, ''];
          return '<li class="row c-' + (st[1] === 'ok' ? 'green' : st[1] === 'err' ? 'dark' : 'orange') + '"><div class="row__bd">' +
            '<h3>' + fmtDate(l.log_date) + ' · ' + fmtHours(l.hours) + ' ' + hoursWord(l.hours) + ' <span class="badge badge--' + st[1] + '">' + h(st[0]) + '</span></h3>' +
            '<p class="desc">' + h(l.description) + '</p><p>' + h(MODES[l.work_mode] || l.work_mode) + (l.task_title ? ' · zadanie: ' + h(l.task_title) : '') + '</p>' +
            (l.review_note ? '<p><strong>Uwaga opiekuna:</strong> ' + h(l.review_note) + '</p>' : '') + '</div></li>';
        }).join('') + '</ul>' : '<p class="empty">Nie masz jeszcze wpisów.</p>') +
        '</section>' +
        (canAdd ? '<section aria-labelledby="add-h"><form id="logform" class="box" novalidate><h2 id="add-h" class="mt0">Dodaj wpis</h2><div id="lsum"></div>' +
          field('log_date', 'Data', inp('log_date', 'date', { req: 1, extra: ' value="' + maxD + '" max="' + maxD + '"' + (minD ? ' min="' + minD + '"' : '') }), { req: 1 }) +
          field('hours', 'Liczba godzin', inp('hours', 'text', { req: 1, hint: 1, ac: 'off', extra: ' inputmode="decimal" pattern="[0-9]+([.,][0-9]{1,2})?"' }), { req: 1, hint: 'Od 0,25 do 12 godzin dziennie, np. 1,5.' }) +
          field('work_mode', 'Tryb pracy', '<select id="f-work_mode" name="work_mode">' + modeOpts + '</select>') +
          (tasks.length ? field('task_id', 'Zadanie', '<select id="f-task_id" name="task_id">' + taskOpts + '</select>') : '') +
          field('description', 'Co zrobiłeś(-aś)?', '<textarea id="f-description" name="description" required aria-required="true" aria-describedby="h-description" minlength="10"></textarea>', { req: 1, hint: 'Co najmniej 10 znaków.' }) +
          '<button class="btn" type="submit">Zapisz wpis</button></form></section>'
          : '<aside class="note note--warn"><p>Godziny możesz wpisywać, gdy praktyka ma status „W trakcie”.</p></aside>') +
        '</div>');
      var lf = document.getElementById('logform');
      if (lf) lf.addEventListener('submit', submitLog);
    }).catch(function (e) { show('Dziennik praktyk', '<h1>Dziennik praktyk</h1>' + errorBox(e)); });
  }

  function submitLog(ev) {
    ev.preventDefault();
    var f = ev.target, order = ['log_date', 'hours', 'work_mode', 'task_id', 'description'];
    var d = { log_date: f.elements.log_date.value, hours: f.elements.hours.value.replace(',', '.'), work_mode: f.elements.work_mode.value,
      description: f.elements.description.value.trim(), task_id: f.elements.task_id ? (f.elements.task_id.value || null) : null };
    var e = {};
    if (!d.log_date) e.log_date = 'Podaj datę.';
    var n = Number(d.hours);
    if (!(n >= 0.25 && n <= 12)) e.hours = 'Podaj liczbę godzin od 0,25 do 12.';
    if (d.description.length < 10) e.description = 'Opisz wykonane prace (co najmniej 10 znaków).';
    var keys = setErrors(f, e, order);
    summary('lsum', keys, e);
    if (keys.length) return;
    d.hours = n;
    var btn = f.querySelector('button[type=submit]');
    busy(btn, true, 'Zapisywanie…');
    api('/me/logs', { method: 'POST', body: d }).then(function (r) {
      delete cache['/me'];
      announce(r.data.message);
      viewLogs();
    }).catch(function (err) {
      busy(btn, false);
      var fe = err.status === 422 ? err.fields : { description: err.message };
      summary('lsum', setErrors(f, fe, order), fe);
    });
  }

  // ── Zadania ───────────────────────────────────────────────────────────────
  function viewTasks() {
    if (needAuth()) return;
    loading('Zadania');
    cached('/me/tasks').then(function (r) {
      var open = r.data.filter(function (t) { return !t.done; }), done = r.data.filter(function (t) { return t.done; });
      var list = function (arr) {
        return '<ul class="rows">' + arr.map(function (t) {
          var late = !t.done && t.due_date && t.due_date < today();
          return '<li class="row c-' + (t.done ? 'green' : late ? 'orange' : 'blue') + '"><div class="row__bd"><h3>' + h(t.title) +
            (t.done ? ' <span class="badge badge--ok">zrobione</span>' : (late ? ' <span class="badge badge--warn">po terminie</span>' : '')) + '</h3>' +
            (t.description ? '<p class="desc">' + h(t.description) + '</p>' : '') +
            '<p>' + (t.due_date ? 'Termin: ' + fmtDate(t.due_date) : 'Bez terminu') + (t.column ? ' · ' + h(t.column) : '') + '</p></div></li>';
        }).join('') + '</ul>';
      };
      show('Zadania', '<p class="kicker">Moja praktyka</p><h1>Zadania</h1><p class="lead">Zadania przydziela opiekun praktyki. Czas pracy nad zadaniem wpisz w dzienniku.</p>' +
        '<h2>Do zrobienia (' + open.length + ')</h2>' + (open.length ? list(open) : '<p class="empty">Brak otwartych zadań.</p>') +
        (done.length ? '<h2>Zrobione (' + done.length + ')</h2>' + list(done) : ''));
    }).catch(function (e) { show('Zadania', '<h1>Zadania</h1>' + errorBox(e)); });
  }

  // ── Dokumenty ─────────────────────────────────────────────────────────────
  function viewDocs() {
    if (needAuth()) return;
    loading('Dokumenty');
    api('/me/documents').then(function (r) {
      show('Dokumenty', '<p class="kicker">Moja praktyka</p><h1>Dokumenty</h1><p class="lead">Pliki w formacie Word (DOCX). Każdy dokument ma kod weryfikacyjny i sumę kontrolną SHA-256.</p>' +
        (r.data.length ? '<ul class="rows">' + r.data.map(function (d) {
          return '<li class="row c-violet"><div class="row__bd"><h3>' + h(d.title) + '</h3>' +
            '<p>Wystawiono ' + fmtDate(d.created_at) + ' · ' + h(SIG[d.signature_status] || d.signature_status) + (d.registry_code ? ' · kod ' + h(d.registry_code) : '') + '</p>' +
            (d.scan_uploaded_at ? '<p><span class="badge badge--ok">skan wgrany ' + fmtDate(d.scan_uploaded_at) + '</span></p>' : '') +
            (d.original_received ? '<p><span class="badge badge--ok">oryginał otrzymany</span></p>' :
              (d.original_due ? '<p class="note note--warn">Wyślij oryginał pocztą do <strong>' + fmtDate(d.original_due) + '</strong> na adres: ' + h(r.meta && r.meta.postal_address || 'Fundacja FEER, ul. Zamknięta 10/1.5, 30-554 Kraków') + '.</p>' : '')) +
            '<p><button class="btn btn--sm" type="button" data-doc="' + d.id + '">Pobierz<span class="sr"> „' + h(d.title) + '” (DOCX)</span></button></p>' +
            (d.scan_upload ? '<form class="scan" data-scan="' + d.id + '" novalidate><div id="ssum-' + d.id + '"></div>' +
              '<div class="field"><label for="f-scan-' + d.id + '">' + (d.scan_uploaded_at ? 'Wgraj nowy skan' : 'Wgraj skan podpisanego dokumentu') + '<span class="sr"> „' + h(d.title) + '”</span></label>' +
              '<span class="hint" id="h-scan-' + d.id + '">PDF, JPG albo PNG, do 20 MB. Może to być czytelne zdjęcie telefonem.</span>' +
              '<input id="f-scan-' + d.id + '" name="scan" type="file" accept="application/pdf,image/jpeg,image/png" required aria-required="true" data-hint="h-scan-' + d.id + '" aria-describedby="h-scan-' + d.id + '"><div id="e-scan"></div></div>' +
              '<button class="btn btn--sm" type="submit">Wyślij skan</button></form>' : '') +
            '</div></li>';
        }).join('') + '</ul>' : '<p class="empty">Opiekun nie udostępnił jeszcze dokumentów.</p>'));
      main.querySelectorAll('[data-doc]').forEach(function (b) { b.addEventListener('click', function () { download(b); }); });
      main.querySelectorAll('[data-scan]').forEach(function (f) { f.addEventListener('submit', submitScan); });
    }).catch(function (e) { show('Dokumenty', '<h1>Dokumenty</h1>' + errorBox(e)); });
  }

  function submitScan(ev) {
    ev.preventDefault();
    var f = ev.target, id = f.dataset.scan, file = f.elements.scan.files[0], e = {};
    if (!file) e.scan = 'Wybierz plik ze skanem.';
    else if (file.size > 20 * 1024 * 1024) e.scan = 'Plik jest za duży (maks. 20 MB).';
    else if (['application/pdf', 'image/jpeg', 'image/png'].indexOf(file.type) < 0) e.scan = 'Dozwolone formaty: PDF, JPG, PNG.';
    var keys = setErrors(f, e, ['scan']);
    summary('ssum-' + id, keys, e);
    if (keys.length) return;
    var fd = new FormData(); fd.append('scan', file);
    var btn = f.querySelector('button[type=submit]');
    busy(btn, true, 'Wysyłanie…');
    api('/me/documents/' + id + '/scan', { method: 'POST', body: fd, form: true }).then(function (r) {
      show('Skan zapisany', '<section class="confirm" aria-labelledby="sc-h"><p class="confirm__ok" aria-hidden="true">✓</p><h1 id="sc-h">Skan zapisany</h1>' +
        '<p class="confirm__lbl">Wyślij oryginał pocztą do</p><p class="confirm__num">' + fmtDate(r.data.original_due) + '</p>' +
        '<p class="confirm__hint">Adres: <strong>' + h(r.data.postal_address) + '</strong>. Na kopercie dopisz numer <strong>' + h(r.data.reference) + '</strong>. Potwierdzenie wysłaliśmy też e-mailem.</p></section>' +
        '<div class="actions"><button class="btn" type="button" id="sc-back">Wróć do dokumentów</button></div>');
      document.getElementById('sc-back').addEventListener('click', viewDocs);
      announce('Skan zapisany. Oryginał wyślij do ' + fmtDate(r.data.original_due) + '.');
    }).catch(function (err) {
      busy(btn, false);
      var fe = err.status === 422 ? err.fields : { scan: err.message };
      summary('ssum-' + id, setErrors(f, fe, ['scan']), fe);
    });
  }

  /** Link do pliku jest ważny 10 minut — przy kliknięciu pobieramy świeży. */
  function download(btn) {
    busy(btn, true, 'Przygotowanie…');
    api('/me/documents').then(function (r) {
      var d = r.data.filter(function (x) { return String(x.id) === btn.dataset.doc; })[0];
      busy(btn, false);
      if (!d) { announce('Dokument nie jest już dostępny.'); return; }
      announce('Pobieranie pliku rozpoczęte.');
      location.assign(d.download_url);
    }).catch(function (e) { busy(btn, false); announce(e.message); });
  }

  // ── Deklaracja dostępności ────────────────────────────────────────────────
  function viewA11y() {
    show('Deklaracja dostępności', '<h1>Deklaracja dostępności</h1>' +
      '<p>Fundacja FEER chce, aby panel praktyk był dostępny zgodnie z ustawą o dostępności cyfrowej i standardem WCAG 2.2 na poziomie AA.</p>' +
      '<ul><li>Całą stronę obsłużysz z klawiatury; fokus jest zawsze widoczny.</li><li>Po zmianie widoku czytnik ekranu odczyta nowy nagłówek.</li>' +
      '<li>Błędy formularza są wymienione na górze (z linkami do pól) i przy każdym polu.</li><li>Strona działa w trybie ciemnym, wysokiego kontrastu i przy powiększeniu 400%.</li></ul>' +
      '<p>Jeśli coś nie działa, napisz na <a href="mailto:' + h(C.contactEmail) + '">' + h(C.contactEmail) + '</a>. Odpowiemy w ciągu 7 dni.</p>');
  }

  // ── start ─────────────────────────────────────────────────────────────────
  window.addEventListener('hashchange', dispatch);
  logtoCallback().then(function () { dispatch(); }, function (e) {
    sessionStorage.setItem('prk_login_err', e.message);
    location.hash = '#/logowanie';
    dispatch();
  });
})();
