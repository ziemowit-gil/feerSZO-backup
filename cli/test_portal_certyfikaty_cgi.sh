#!/bin/zsh
# cli/test_portal_certyfikaty_cgi.sh — sekcja „Certyfikaty i zaświadczenia” Portalu beneficjenta przez php-cgi, każde żądanie
# w transakcji z ROLLBACK (cli/test_portal_certyfikaty_cgi.php). Uruchom: zsh cli/test_portal_certyfikaty_cgi.sh
cd "${0:A:h}/.."
P=$PWD/cli/test_portal_certyfikaty_cgi.php
OUT=$(mktemp -d); N=0; F=0
ok() { N=$((N+1)); if eval "$2"; then echo "OK   $1"; else F=$((F+1)); echo "FAIL $1"; fi }
req() {  # req <plik> <query> <wynik> [T_SECTIONS] [T_D]
  local E="REDIRECT_STATUS=200 GATEWAY_INTERFACE=CGI/1.1 SCRIPT_FILENAME=$PWD/uczestnik/$1 SCRIPT_NAME=/uczestnik/$1 REQUEST_METHOD=GET QUERY_STRING=$2"
  env ${=E} T_SECTIONS=$4 T_D=$5 php-cgi -d auto_prepend_file=$P -d display_errors=1 > $OUT/$3 2>&1
}
has() { grep -qF -- "$2" $OUT/$1 }
noerr() { ! grep -qE 'Fatal error|Warning:|Parse error|Deprecated:' $OUT/$1 }

req certyfikaty.php '' list.html
ok "lista: tytuł sekcji i wstęp" "has list.html '<h1 class=\"pu-h1\" id=\"pu-h1\" tabindex=\"-1\">Certyfikaty i zaświadczenia</h1>'"
ok "lista: wydane zaświadczenie z numerem i szczegółami" "has list.html 'Zaświadczenia od Fundacji' && has list.html 'ZAWOL/TEST/1' && has list.html 'certyfikaty.php?d='"
ok "lista: wniosek w przygotowaniu i odrzucony z powodem" "has list.html 'W przygotowaniu' && has list.html 'Odrzucony' && has list.html 'Brak umowy w tym okresie'"
ok "lista: przycisk „Poproś o zaświadczenie”" "has list.html 'Poproś o zaświadczenie'"
ok "menu: pozycja bieżąca w grupie Twój udział" "has list.html 'certyfikaty.php\" aria-current=\"page\"'"
ok "lista: bez błędów PHP, ROLLBACK" "noerr list.html && has list.html 'rollback=tak'"
req certyfikaty.php '' det.html '' 1
ok "szczegóły: treść, kod weryfikacji, drukuj" "has det.html 'Zaświadcza się, że Celina Testowa' && has det.html 'ABCDE12345' && has det.html 'weryfikuj/?kod=ABCDE12345' && has det.html 'Drukuj' && noerr det.html"
req certyfikaty.php 'cert=999999' nofile.html
ok "plik cudzego / nieistniejącego zaświadczenia → 404" "grep -qi '^Status: 404' $OUT/nofile.html"
req dokumenty.php 'karta=zaswiadczenia' red.html
ok "Dokumenty → karta Zaświadczenia przekierowuje do nowej sekcji" "grep -qi '^Location: certyfikaty.php' $OUT/red.html"
req index.php '' start.html
ok "Start: kafelek „Certyfikaty i zaświadczenia”" "has start.html 'href=\"certyfikaty.php\"' && noerr start.html"
req certyfikaty.php '' off.html '["zgody","dane","dokumenty","_v2","_v3","_v4","_v5"]'
ok "sekcja wyłączona w ustawieniach → przekierowanie na Start" "grep -qi '^Location: index.php' $OUT/off.html"
req certyfikaty.php '' old.html '["zgody","dane","dokumenty","_v2","_v3","_v4"]'
ok "starsze ustawienia (bez znacznika _v5) → sekcja włączona" "has old.html 'ZAWOL/TEST/1'"
echo "WYNIK: $((N-F))/$N OK${F:+, błędów: $F}"
rm -rf $OUT
