#!/bin/zsh
# cli/test_dyd_portal_cgi.sh — test nowego widoku panelu prowadzącego („portal”) przez php-cgi, każde żądanie w transakcji
# z ROLLBACK (cli/test_dyd_portal_cgi.php jako auto_prepend_file). Uruchom z katalogu głównego SZO: zsh cli/test_dyd_portal_cgi.sh
cd "${0:A:h}/.."
P=$PWD/cli/test_dyd_portal_cgi.php
OUT=$(mktemp -d)
N=0; F=0
ok() { N=$((N+1)); if eval "$2"; then echo "OK   $1"; else F=$((F+1)); echo "FAIL $1"; fi }
# req <plik> <query> <wynik> [układ] [?menu=]
req() {
  local E="REDIRECT_STATUS=200 GATEWAY_INTERFACE=CGI/1.1 SCRIPT_FILENAME=$PWD/karty30/ti/dydaktyk/$1 SCRIPT_NAME=/karty30/ti/dydaktyk/$1 REQUEST_METHOD=GET QUERY_STRING=$2"
  env ${=E} DYD_T_LAYOUT=${4:-portal} DYD_T_MENU=$5 DYD_T_COURSE=$6 php-cgi -d auto_prepend_file=$P -d display_errors=1 > $OUT/$3 2>&1
}
has() { grep -qF -- "$2" $OUT/$1 }

# Start w widoku portal
req start.php '' start.html
ok "start: wygląd portalu (dyd_portal.css, bez Metro)" "has start.html 'dyd_portal.css' && ! has start.html 'ti_metro_dyd.css'"
ok "start: klasa body dyd-portal i menu boczne" "has start.html 'dyd-portal' && has start.html 'id=\"dydSide\"'"
ok "start: pasek z nazwą „Panel prowadzącego”" "has start.html 'Panel prowadzącego'"
ok "start: dzisiejsza lekcja z linkiem do zajęć zdalnych" "has start.html 'Dziś prowadzisz zajęcia' && has start.html 'https://meet.example.invalid/test'"
ok "start: kafelki „Na skróty” (obecność, oceny, zadania, materiały, wiadomości)" "has start.html 'Na skróty' && has start.html 'Lista obecności' && has start.html 'index.php?tab=oceny' && has start.html 'index.php?tab=zadania' && has start.html 'index.php?tab=materialy' && has start.html 'index.php?tab=wiadomosci'"
ok "start: najbliższe zajęcia i moje grupy" "has start.html 'Temat lekcji za tydzień' && has start.html 'Moje grupy'"
ok "start: pozycja „Start — na skróty” bieżąca w menu" "grep -q 'href=\"start.php\" class=\"active\" aria-current=\"page\"' $OUT/start.html"
ok "start: przełącznik wyglądu w menu użytkownika" "has start.html 'Wygląd panelu' && has start.html 'menu=top' && has start.html 'menu=portal'"
ok "start: bez błędów PHP" "! grep -qE 'Fatal error|Warning:|Parse error' $OUT/start.html"
ok "start: ROLLBACK po żądaniu" "has start.html 'rollback=tak'"

# Wejście do panelu bez parametrów → Start
req index.php '' index.html
ok "index.php bez parametrów → start.php" "grep -qi '^Location: start.php' $OUT/index.html"

# Zakładki starego panelu 1:1 w nowym wyglądzie
for T in lekcje oceny zadania materialy nieobecnosci uczestnicy plan wiadomosci komunikaty program dostepnosc pulpit pomoc; do
  req index.php "tab=$T" tab-$T.html portal '' 1
  ok "zakładka $T: ta sama treść w wyglądzie portalu, bez błędów" "has tab-$T.html 'dyd_portal.css' && has tab-$T.html '<main id=\"main\"' && ! grep -qE 'Fatal error|Warning:|Parse error' $OUT/tab-$T.html && has tab-$T.html 'rollback=tak'"
done
ok "zakładka lekcje: lekcje grupy testowej (ta sama treść co w starym panelu)" "has tab-lekcje.html 'Temat dzisiejszej lekcji testowej'"
ok "zakładka oceny: bieżąca pozycja menu" "grep -q 'class=\"active\" aria-current=\"page\"' $OUT/tab-oceny.html"
req protokoly_moje.php '' prot.html
ok "strona samodzielna (Moje protokoły) w wyglądzie portalu" "has prot.html 'dyd_portal.css' && ! grep -qE 'Fatal error|Warning:' $OUT/prot.html"

# Stary panel bez zmian
req index.php 'tab=lekcje' old.html top
ok "widok klasyczny: bez arkusza portalu, z Metro" "! has old.html 'dyd_portal.css' && has old.html 'ti_metro_dyd.css'"
req start.php '' oldstart.html top
ok "widok klasyczny: start.php → Pulpit" "grep -qi '^Location: index.php?tab=pulpit' $OUT/oldstart.html"
req index.php 'tab=pulpit' sw.html top portal
ok "przełącznik ?menu=portal zapisuje wybór i włącza nowy widok" "has sw.html 'pref=portal' && has sw.html 'dyd_portal.css'"
req index.php 'tab=pulpit' sw2.html portal top
ok "przełącznik ?menu=top wraca do widoku klasycznego" "has sw2.html 'pref=top' && ! has sw2.html 'dyd_portal.css'"

echo "WYNIK: $((N-F))/$N OK${F:+, błędów: $F}"
rm -rf $OUT
