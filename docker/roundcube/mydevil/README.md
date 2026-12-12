# Roundcube na MyDevil: poczta.feer.org.pl

Własny webmail Fundacji od 2026-11-26. Roundcube 1.7.7 na koncie `feer` (s89.mydevil.net),
PHP 8.4, baza MySQL `m1045_roundcube` (mysql89, login `m1045_roundcube`).
Ten katalog to kopia plików z serwera (bez sekretów). Stara wersja dockerowa z logowaniem
Microsoft 365 jest piętro wyżej i nigdzie nie działa.

## Skrzynki

| Login | Serwer IMAP | SMTP |
|---|---|---|
| `jan.kowalski` albo `jan.kowalski@feer.org.pl` | ssl://imap.dpoczta.pl:993 (dhosting) | tls://smtp.dpoczta.pl:587 |
| `x@stud.feer.org.pl` (poczta kursanta) | ssl://titan.sdata.net.pl:993 (sdata) | ssl://titan.sdata.net.pl:465 |

Serwer wybiera plugin `feer_login` po domenie loginu (lista „Serwer” jest usunięta z formularza),
inne domeny (np. @edu) dostają odmowę. Nowa domena: dopisać ją w `feer_login_domains`,
host w `imap_host`, SMTP w `smtp_host` i domenę w `mail_domain` (config.inc.php).

## Układ na serwerze

```
~/roundcube/
  roundcubemail-1.7.7/      paczka (complete), app -> roundcubemail-1.7.7
  config/                   config.inc.php, carddav.config.inc.php (symlinki z app/)
  plugins-feer/             feer_login, feer_theme (symlinki z app/plugins/)
  secrets/                  db-password, des-key, my.cnf (NIE wypisywać)
  bin/backup.sh             mysqldump, 14 dni, do backup/
  logs/                     errors.log, cron.log; tmp/
  dist/                     pobrane paczki
~/domains/poczta.feer.org.pl/public_html -> ~/roundcube/app/public_html
~/domains/poczta.feer.org.pl/.htaccess   PHP 8.4
```

Ustawienia strony: `php_openbasedir` poszerzony o `~/domains/poczta.feer.org.pl` i `~/roundcube`
(domyślnie tylko public_html, wtedy index.php nie widzi `../program`), `sslonly on`,
certyfikat Let's Encrypt z `devil ssl www add 212.91.26.67 le le poczta.feer.org.pl`.
DNS: rekord A `poczta` → 212.91.26.67 w feer-dns.

Cron (blok `# roundcube-poczta`): 3:40 `bin/cleandb.sh`, 3:50 `bin/backup.sh`.

## Kontakty z chmury (CardDAV)

Wtyczka `carddav` 5.1.5 (mstilkerich/rcmcarddav, paczka z zależnościami) w `app/plugins/carddav`.
Preset „Chmura FEER” (`https://atlas.feer.org.pl/remote.php/dav/`, adres zablokowany). Hasło do chmury
jest inne niż do poczty, więc login i hasło (najlepiej hasło aplikacji z
https://szo.feer.org.pl/kalendarz-kontakty) użytkownik wpisuje sam: Ustawienia → Kontakty CardDAV.
Tabele wtyczki tworzą się same przy pierwszym logowaniu.

## Stopka z SZO

Plugin `feer_signature` przy każdym logowaniu pobiera stopkę z
`https://szo.feer.org.pl/api/internal/rc_signature.php?email=…` (ta sama co w module Stopka e-mail:
dane organizacji, wygląd, stanowisko i telefon) i wstawia ją jako podpis HTML tożsamości o adresie
zalogowanego. Nadpisuje tylko pusty podpis albo poprzednią stopkę z SZO (skrót w preferencji
`feer_signature_hash`), więc własny podpis użytkownika zostaje. Adresy nieznane SZO (np. @stud) bez zmian.
Klucz: ustawienie SZO `roundcube_signature_key` = `secrets/szo-key`. Nowy klucz: wygenerować, zapisać
w obu miejscach. `htmleditor = 1`, żeby stopka z logo nie zamieniała się w tekst.

## Wtyczki

Własne (`plugins/`, na serwerze `~/roundcube/plugins-feer`): feer_login, feer_theme, feer_signature, feer_accounts.

`feer_thunderbird` (2026-12-12): Ustawienia → „Thunderbird” (tylko imap.dpoczta.pl, `feer_thunderbird_hosts`): dodatek
`feer-poczta-chmura.xpi` (źródła ~/webev-projects/feer-poczta-chmura, po zmianie skopiować xpi do katalogu wtyczki),
kod `FEERTB1.` z adresem, nazwą i stopką z tożsamości oraz osobnym hasłem aplikacji chmury z Login Flow (tylko w sesji,
30 min). Stary adres SZO /thunderbird przekierowuje tutaj.

`feer_accounts` (2026-11-26): kilka skrzynek i przełączanie bez wylogowania — Ustawienia → „Moje skrzynki” i ikona
„Skrzynki” w lewym pasku. Dodatkowe skrzynki w preferencjach skrzynki głównej (hasło przez rcmail->encrypt, des_key),
w sesji grupa `feer_acc` przenoszona przy przełączeniu. Przełączenie: test IMAP, potem jak index.php (kill_session →
login → regenerate_id → set_auth_cookie → log_login → login_after). Wdrożenie: `plugins-feer/feer_accounts` + symlink
`app/plugins/feer_accounts` + wpis w `$config['plugins']` za feer_login.
Z paczki: carddav 5.1.5 (rozpakowana ręcznie). Composerem w `app/` (2026-11-26, composer.json/lock
w app): kolab/calendar 3.6.1 (+libcalendaring, libkolab), bennet0496/nextcloud_attachments 2.1,
johndoh/contextmenu 3.3.1, weird-birds/thunderbird_labels 1.6, texxasrulez/persistent_login 1.0.3
(porzucona przez autora; tryb tokenów). Wbudowane: managesieve, identity_select, archive, zipdownload,
markasjunk, newmail_notifier, attachment_reminder, emoticons, hide_blockquote, identicon,
show_additional_headers. Konfiguracje wtyczek: `plugin-config/` = `~/roundcube/config/plugins/*.inc.php`
(dowiązane jako `app/plugins/X/config.inc.php`).

- Kalendarz: sterownik `database` (w bazie Roundcube). CalDAV do chmury odpada, bo sterownik loguje się
  hasłem poczty, a hasło chmury jest inne.
- nextcloud_attachments: od razu Login Flow chmury (jednorazowa zgoda), pliki w „Załączniki z poczty/RRRR/MM”.
- managesieve: `tls://%h:4190` — działa na dPoczcie (Dovecot Pigeonhole), sdata nie ma ManageSieve.
- Zamiast wtyczek threading_as_default i automatic_addressbook: `default_list_mode = threads`
  i wbudowane „Zebrani odbiorcy/nadawcy”.
- `composer audit`: pear/http_request2 < 2.7 (CVE-2025-43717, XSS), przypięty przez libkolab (~2.5);
  `vendor/` jest poza katalogiem strony, więc nie jest wystawiony.
- Znak wodny pustego podglądu: `app/skins/elastic/watermark.html` → `plugins-feer/feer_theme/watermark.html`
  (oryginał `watermark.html.orig`). Przeglądarki trzymają ten plik 30 dni.

## Chmura: połączenie i „Zapisz w chmurze” (feer_cloud_save)

- Połączenie: Nextcloud Login Flow v2 (w chmurze logowanie kontem FEER przez Logto, nie hasłem
  poczty). Wynik w preferencji `nextcloud_login` (loginName, appPassword) — tej samej, której używa
  nextcloud_attachments. Po zalogowaniu (tylko `feer_cloud_prompt_hosts`, raz na sesję) okienko:
  Połącz / Przypomnij za tydzień / Nie pokazuj więcej (`feer_cloud_prompt`). Urządzenie w chmurze:
  „Poczta FEER (poczta.feer.org.pl)” — tam też się je usuwa.
- Menu załącznika ▾: „Zapisz w chmurze” / „Zapisz wszystkie w chmurze” → WebDAV do
  `Załączniki z poczty/Odebrane/RRRR-MM/`, zajęta nazwa → „ (2)”. Bez połączenia — okienko połączenia.
- Polskie tłumaczenie nextcloud_attachments: `l10n/nextcloud_attachments/pl_PL.inc` =
  `~/roundcube/l10n/…` dowiązane do `app/plugins/nextcloud_attachments/l10n/pl_PL.inc`.
- UWAGA: nextcloud_attachments trzyma hasło aplikacji chmury jawnym tekstem w preferencjach (baza).

## Kalendarz i kontakty z chmury (feer_cloud_dav)

Po połączeniu z chmurą (Login Flow, konto FEER/Logto) kalendarz przechodzi na `caldav`
(atlas.feer.org.pl, hasło aplikacji w adresie — kolab_dav_client czyta user:pass z URL-a), bez połączenia
`database`. `calendar_driver` NIE może być w configu wtyczki calendar (jej load_config nadpisałby
ustawienie). Kontakty: preset carddav „Chmura FEER” liczony z tego samego połączenia
(`carddav.config.inc.php`), odświeżany raz na sesję i zaraz po połączeniu. Ustawienie własnych wtyczek:
`feer_cloud_server` (nie `nextcloud_attachment_server`, które w task=calendar nie jest ładowane).

## Książka „Fundacja FEER” (feer_directory)

Osoby jak w /katalog SZO (`api/internal/rc_directory.php`, telefon tylko publiczny), tylko do odczytu,
też w autouzupełnianiu; tylko skrzynki `feer_directory_hosts`. Kopia: `tmp/feer_directory.json` (1 h).
Wymaga wdrożenia SZO z endpointem. LDAP (ldap-prod.feer.org.pl) nie istnieje — nie używać.

## Zabezpieczenia

- 2FA: twofactor_gauthenticator (GitHub alexandregz, commit b6afa8f44b, nie ma na Packagist) w
  `~/roundcube/plugins-ext/`, dobrowolne, sekret szyfrowany des_key, „zaufaj na 30 dni”; zachęta po
  logowaniu (feer_cloud_save, „Przypomnij za tydzień”, bez „nigdy”).
- S/MIME: takenek/mimeshield 1.0.3 (composer). Klucz główny `secrets/mimeshield.key` (0400) —
  KOPIA OSOBNO od kopii bazy. Tabele `mimeshield_*` założone ręcznie (`SQL/mysql.initial.sql`).
  Zaufane CA: `config/smime-roots.pem` = repo `ca/smime-roots.pem` — 83 główne CA z zaufaniem do
  poczty (`CKA_TRUST_EMAIL_PROTECTION = TRUSTED_DELEGATOR`) z Mozilla NSS `certdata.txt`, bez wygasłych
  i bez „email distrust-after” (m.in. Certum, SZAFIR, Actalis, Sectigo, DigiCert, GlobalSign, HARICA).
  Odświeżanie (raz na kwartał): pobrać
  https://hg.mozilla.org/mozilla-central/raw-file/tip/security/nss/lib/ckfw/builtins/certdata.txt,
  `python3 -I tools/smime_roots.py certdata.txt ca/smime-roots.pem`, wgrać do `~/roundcube/config/`.
  Pośrednie: `config/smime-intermediates.pem` = `ca/smime-intermediates.pem` (Certum SMIME G1 R36 CA 2,
  wystawca certyfikatów S/MIME FEER, łańcuch do Certum Trusted Network CA 2).
  OpenSSL w PHP 3.0.20 < 3.0.23 (CVE-2026-35189) — zależy od łatki MyDevil (`diag` ostrzega).
- Foldery specjalne stałe (`dont_override`), archiwum dPoczty = `Archives`.
- `ip_check = true`: zmiana IP kończy sesję („Błąd sesji bądź sesja wygasła”).
- Link „Odzyskaj dostęp” → szo.feer.org.pl/nowehaslo (`feer_login_recovery_url`).

## Composer — PUŁAPKA

Instalator wtyczek (roundcube/plugin-installer) przepisuje `$config['plugins']` w
`app/config/config.inc.php` (= nasz config przez dowiązanie) i gubi się na komentarzach z nawiasami —
2026-11-26 dał HTTP 500 na ~2 min. Przed `composer require|install`: `mv config/config.inc.php
config/config.inc.php.link; cp ~/roundcube/config/config.inc.php config/`, po: przywrócić dowiązanie,
wtyczkę dopisać ręcznie, tabele z `SQL/mysql.initial.sql` wtyczki.

## Urząd certyfikacji FEER (feer_cert)

`FEER Root CA` (RSA 4096, do 2036-11-26, SHA-256 5B:79:87:97:0C:53:95:4D:29:D8:E2:54:97:D2:7E:E1:7F:86:D3:9B:B2:73:58:68:AB:4D:69:EF:38:06:A2:6E)
→ `FEER S/MIME CA 1` (RSA 4096, do 2031-11-26, pathlen 0, emailProtection). Pliki w
`secrets/feer-ca/` (tworzy `tools/feer_ca_init.php`, nie nadpisuje): `root.key` zaszyfrowany hasłem z
`root.pass` — OBA WYNIEŚĆ OFFLINE (root potrzebny tylko do odnowienia CA 1), `issuing.key` 0400 używa wtyczka.
Publiczne: repo `ca/feer-root-ca.crt`, `ca/feer-smime-ca1.crt`; w mimeshield root w `mimeshield_ca_bundle`,
CA 1 w `smime-intermediates.pem`. Do pobrania dla odbiorców: https://szo.feer.org.pl/assets/ca/feer-root-ca.crt
(artykuł /uslugi-it/uslugi/moja-poczta/certyfikat-feer); static.php Roundcube nie wydaje `.crt`.

Wtyczka: Ustawienia → Certyfikat FEER (tylko `feer_cert_hosts`): klucz RSA 3072 + certyfikat na adres
skrzynki (397 dni, SAN e-mail), od razu `mimeshield services()->keys()->import()`, opcjonalnie .p12 do
pobrania (hasło nie jest zapisywane). Rejestr `feer_cert_issued`, limit `feer_cert_max_per_30d`.
Brak CRL/unieważniania — do zrobienia, gdyby było potrzebne (kolumna `revoked_at` jest).

## Podpis kwalifikowany (feer_qsign)

Opcja „Podpisz certyfikatem kwalifikowanym” w oknie pisania (w karcie S/MIME, obok przełączników
mimeshield). Klucz nie trafia na serwer: podpis składa PEM-HEART Signature (rSign CenCert) na komputerze
użytkownika przez agenta SzoCert (`client-apps/szocert`, `szocert podpis`, 127.0.0.1:52118).
Wynik to S/MIME `multipart/signed` z podpisem CAdES (RSA-SHA512 ze znacznikiem czasu CenCert).

Opcje podpisu są w wyskakującym oknie „Podpis cyfrowy” (przycisk z kłódką na pasku narzędzi okna
pisania, feer_smime_ui): podpis i szyfrowanie S/MIME (mimeshield) oraz podpis kwalifikowany. Pola
siedzą w ukrytym `#feer-smime-holder` w formularzu, okno je pożycza. Agent dostaje zapytanie dopiero
po zaznaczeniu opcji (wtedy Chrome pyta o sieć lokalną). `feer_qsign_users` może zawęzić dostęp.

Przebieg wysyłki:
1. Wyślij → `message_ready` (feer_qsign jest PO mimeshield) buduje kanoniczną część MIME klasami
   mimeshield (`EntityBuilder::prepareOriginal/innerEntity`: CRLF, QP, „=46rom”), zapisuje ją w
   `tmp/feer_qsign/<user_id>/<token>.eml` i przerywa wysyłkę poleceniem JS.
2. JS: akcja `plugin.feer_qsign-entity` → agent (`/qsign/sign`, okno potwierdzenia, PEM-HEART) →
   odpytywanie `/qsign/job` → akcja `plugin.feer_qsign-store`: `openssl_cms_verify` (detached, binary)
   na ZAPISANYCH bajtach, jeden podpisujący, SHA-256/384/512, certyfikat ważny i z qcStatements
   (`feer_qsign_require_qualified`).
3. Ponowne Wyślij z tokenem → `EntityBuilder::clearSigned` + `SmimeMessage` (te same bajty do SMTP i
   Wysłanych), `DotGuard` przed SMTP. Token wygasa po 2 h. Każde ręczne Wyślij zaczyna od nowa.

PAdES załączników: w tym samym oknie przycisk „Podpisz załączniki PDF (PAdES)”. Działa od razu, przed
wysyłką: akcje `plugin.feer_qsign-pdfs/-pdf/-pdfstore` (załączniki z `uploads`, grupa = compose id),
agent `kind: pades`, w PEM-HEART format PAdES. Serwer sprawdza ostatni podpis (cały plik w `/ByteRange`,
`openssl_cms_verify`, certyfikat kwalifikowany), nadpisuje plik załącznika (`path`, filesystem_attachments)
i zapisuje `feer_pades` w metadanych (znaczek „✓ podpisany PAdES” na liście). Gdy PEM-HEART zapisze PDF
nieprzyrostowo, użytkownik dostaje ostrzeżenie (log `feer_qsign`). Działa razem z S/MIME.

Z mimeshield: zaznaczenie jednej opcji odznacza drugą (JS), serwer odmawia, gdy przyjdą obie.
Szyfrowanie z podpisem kwalifikowanym nie jest obsługiwane. Szkice zapisują się bez podpisu.

Certyfikat rSign nie ma adresu e-mail, a jego KU to tylko nonRepudiation: Thunderbird i Outlook
pokazują podpis jako poprawny, ale z ostrzeżeniem o adresie nadawcy. Mimeshield w podglądzie oznaczy
go jako niezaufany, dopóki CenCert/NCCert nie ma w `smime-roots.pem`.

Użytkownik raz: `szocert podpis install` (kopia programu i LaunchAgent). W PEM-HEART przy każdym
podpisie: plik `wiadomosc.eml`, format CAdES, podpis zewnętrzny, zapis w tym samym folderze.
Cofnięcie: usunąć `feer_qsign` z `plugins` i dowiązanie `app/plugins/feer_qsign`.

## S/MIME w podglądzie i oknie pisania (feer_smime_ui)

Podgląd wiadomości: zamiast plakietki mimeshield z opisem i dużej ramki nad treścią jest sama kłódka
przy nagłówkach. Zielona zamknięta (z ✓) oznacza podpis prawidłowy, certyfikat zaufany, adres zgodny
i poprawne odszyfrowanie (`VerificationResult::level() === 'ok'`). Czerwona otwarta (z !) to każdy
inny stan: zły podpis, niezaufany urząd, niezgodny adres, błąd odszyfrowania, wiadomość zaszyfrowana
bez podpisu albo podpisana tylko w części. Bez S/MIME nie ma nic. Kliknięcie kłódki pokazuje
szczegóły mimeshield. Wyłączone sprawdzanie unieważnień (`mimeshield_revocation = 'off'`) nie
czerwieni kłódki, informacja o nim zostaje w szczegółach. Wtyczka czyta wewnętrzne API mimeshield
1.0.3 (`services()->incoming()->statuses()`): po aktualizacji mimeshield sprawdzić podgląd
podpisanej wiadomości. Wyjątek = brak kłódki i widoczna zwykła plakietka mimeshield.

Okno pisania: standardowy układ Elastic, opcje S/MIME (i podpis kwalifikowany feer_qsign) w wyskakującym oknie pod przyciskiem „Podpis cyfrowy” na pasku narzędzi; przycisk zielony, gdy coś jest włączone.
Przy certyfikacie w porządku widać tylko jego nazwę; wystawca i data ważności pokazują się, gdy
certyfikat wygasa w ciągu 30 dni. Wcześniejszy układ „jak w Outlooku” (`feer_compose`) jest
wyłączony (nie ma go w `plugins`; kod został w repo). Cofnięcie: dopisać `feer_compose` do
`plugins`, usunąć `feer_smime_ui`.

## Wygląd

`feer_theme` = nakładka CSS na skin Elastic (barwy SZO, karta logowania z logo, tryb ciemny).
Arkusz dołączany jako `feer_theme.css` BEZ `?v=`: Roundcube 1.7 sprawdza `is_file()` na tej nazwie
i z dopiskiem po cichu go pomija; wersję `?s=mtime` dopisuje sam.
Lewa szyna jest zwijana (`feer_theme.js`): przycisk „Zwiń menu” na dole, po zwinięciu same ikony
z podpowiedziami; stan w `localStorage` przeglądarki (`feer_menu_collapsed`), nie na telefonie.

## Aktualizacja

1. `bin/backup.sh`
2. pobrać `roundcubemail-X-complete.tar.gz` do `dist/`, sprawdzić sha256 z GitHuba, rozpakować do `~/roundcube`
3. w nowym katalogu: symlinki `config/config.inc.php`, `plugins/carddav` (rozpakować nową carddav),
   `plugins/feer_login`, `plugins/feer_theme`, `plugins/feer_signature`, konfiguracje wtyczek z
   `config/plugins/*.inc.php`, `skins/elastic/watermark.html` → `plugins/feer_theme/watermark.html`;
   wtyczki composerowe: skopiować composer.json/lock i `composer install`; usunąć `logs`, `temp`
4. `php84 bin/update.sh` w nowym katalogu, potem `ln -sfn roundcubemail-X app`
5. obejrzeć logowanie, listę, okno pisania, Ustawienia (Elastic bywa zmieniany)

Cofnięcie: `ln -sfn roundcubemail-1.7.7 app` i przywrócenie bazy
(`gunzip -c backup/plik.sql.gz | mysql --defaults-extra-file=secrets/my.cnf m1045_roundcube`).

Usunięcie całości: blok crona, `devil www del poczta.feer.org.pl --remove`,
`devil ssl www del 212.91.26.67 poczta.feer.org.pl`, `devil mysql db del m1045_roundcube`,
`devil mysql user del m1045_roundcube`, `rm -rf ~/roundcube`, rekord DNS.
