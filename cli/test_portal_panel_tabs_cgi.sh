#!/bin/zsh
# cli/test_portal_panel_tabs_cgi.sh — menu portalu a tryb uproszczony panelu kursanta, przez php-cgi z ROLLBACK
# (cli/test_portal_panel_tabs_cgi.php). Wymaga danych z: php cli/seedPortalTest.php create. Uruchom: zsh cli/test_portal_panel_tabs_cgi.sh
cd "${0:A:h}/.."
P=$PWD/cli/test_portal_panel_tabs_cgi.php
OUT=$(mktemp -d); N=0; F=0
ok() { N=$((N+1)); if eval "$2"; then echo "OK   $1"; else F=$((F+1)); echo "FAIL $1"; fi }
req() {  # req <plik> <query> <wynik> <T_MODE>
  local E="REDIRECT_STATUS=200 GATEWAY_INTERFACE=CGI/1.1 SCRIPT_FILENAME=$PWD/uczestnik/$1 SCRIPT_NAME=/uczestnik/$1 REQUEST_METHOD=GET QUERY_STRING=$2"
  env ${=E} T_MODE=$4 php-cgi -d auto_prepend_file=$P -d display_errors=1 > $OUT/$3 2>&1
}
has() { grep -qF -- "$2" $OUT/$1 }
noerr() { ! grep -qE 'Fatal error|Warning:|Parse error|Deprecated:' $OUT/$1 }

req index.php '' s1.html 1
if has s1.html 'BRAK_DANYCH'; then echo "Brak konta testowego: php cli/seedPortalTest.php create"; rm -rf $OUT; exit 1; fi
ok "uproszczony: menu bez Testów, Ustawień konta i Zgłoś problem" "! has s1.html 'panel.php?tab=egzaminy' && ! has s1.html 'panel.php?tab=ustawienia' && ! has s1.html 'panel.php?tab=problem'"
ok "uproszczony: Regulaminy zostają (panel je otwiera)" "has s1.html 'panel.php?tab=regulaminy'"
ok "uproszczony: bez błędów PHP, ROLLBACK" "noerr s1.html && has s1.html 'rollback=tak'"
req panel.php 'tab=ustawienia' s2.html 1
ok "uproszczony: wejście wprost w Ustawienia → Mój kurs" "grep -qi '^Location: kursant.php' $OUT/s2.html"
req panel.php 'tab=regulaminy' s3.html 1
ok "uproszczony: Regulaminy otwierają się w ramce portalu (nie Lekcje)" "has s3.html 'pu-panel-embed' && ! has s3.html 'Nadchodzące lekcje' && ! grep -qi '^Location:' $OUT/s3.html && noerr s3.html"
req index.php '' f1.html 0
ok "pełny panel: wszystkie cztery zakładki w menu" "has f1.html 'panel.php?tab=egzaminy' && has f1.html 'panel.php?tab=ustawienia' && has f1.html 'panel.php?tab=regulaminy' && has f1.html 'panel.php?tab=problem' && noerr f1.html"
req panel.php 'tab=ustawienia' f2.html 0
ok "pełny panel: Ustawienia konta kursanta bez przekierowania" "! grep -qi '^Location:' $OUT/f2.html && noerr f2.html && has f2.html 'rollback=tak'"
echo "WYNIK: $((N-F))/$N OK${F:+, błędów: $F}"
rm -rf $OUT
