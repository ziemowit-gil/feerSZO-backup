#!/bin/zsh
# cli/test_dyd_portal_cgi.sh — test nowego widoku panelu prowadzącego („portal”) przez php-cgi, każde żądanie w transakcji
# z ROLLBACK (cli/test_dyd_portal_cgi.php jako auto_prepend_file). Uruchom z katalogu głównego SZO: zsh cli/test_dyd_portal_cgi.sh
cd "${0:A:h}/.."
P=$PWD/cli/test_dyd_portal_cgi.php
OUT=$(mktemp -d)
N=0; F=0
ok() { N=$((N+1)); if eval "$2"; then echo "OK   $1"; else F=$((F+1)); echo "FAIL $1"; fi }
# req <plik> <query> <wynik> [układ] [?menu=] [grupa testowa] [POST] [kierownik=1]
req() {
  local E="REDIRECT_STATUS=200 GATEWAY_INTERFACE=CGI/1.1 SCRIPT_FILENAME=$PWD/karty30/ti/dydaktyk/$1 SCRIPT_NAME=/karty30/ti/dydaktyk/$1 REQUEST_METHOD=GET QUERY_STRING=$2"
  env ${=E} DYD_T_LAYOUT=${4:-portal} DYD_T_MENU=$5 DYD_T_COURSE=$6 DYD_T_POST=$7 DYD_T_STAFF=$8 php-cgi -d auto_prepend_file=$P -d display_errors=1 > $OUT/$3 2>&1
}
has() { grep -qF -- "$2" $OUT/$1 }

# Start w widoku portal
req start.php '' start.html
ok "start: wygląd portalu (dyd_portal.css, bez Metro)" "has start.html 'dyd_portal.css' && ! has start.html 'ti_metro_dyd.css'"
ok "start: klasa body dyd-portal i menu boczne" "has start.html 'dyd-portal' && has start.html 'id=\"pu-menu\"' && has start.html 'class=\"pu-side\"'"
ok "start: bez skórki Metro (body bez ti-skin/dyd-usos)" "! grep -q '<body class=\"[^\"]*\\(ti-skin\\|dyd-usos\\)' $OUT/start.html"
ok "start: pasek z nazwą „Panel prowadzącego”" "has start.html 'Panel prowadzącego'"
ok "start: dzisiejsza lekcja z linkiem do zajęć zdalnych" "has start.html 'Dziś prowadzisz zajęcia' && has start.html 'https://meet.example.invalid/test'"
ok "start: kafelki „Na skróty” (obecność, oceny, zadania, materiały, wiadomości)" "has start.html 'Na skróty' && has start.html 'Lista obecności' && has start.html 'index.php?tab=oceny' && has start.html 'index.php?tab=zadania' && has start.html 'index.php?tab=materialy' && has start.html 'index.php?tab=wiadomosci'"
ok "start: najbliższe zajęcia i moje grupy" "has start.html 'Temat lekcji za tydzień' && has start.html 'Moje grupy'"
ok "start: ramka jak Portal beneficjenta (pasek pu-top, Ułatwienia dostępu, stopka)" "has start.html 'class=\"pu-top\"' && has start.html 'Ułatwienia dostępu' && has start.html 'class=\"pu-foot\"' && has start.html '.pu-lcard'"
ok "start: menu z własnymi stronami portalu (zajęcia, komunikaty)" "has start.html 'href=\"zajecia.php\"' && has start.html 'href=\"komunikaty.php\"'"
ok "start: pozycja Start bieżąca w menu" "grep -q 'href=\"start.php\" aria-current=\"page\"' $OUT/start.html"
ok "start: bez przełącznika wyglądu (widok klasyczny usunięty)" "! has start.html 'Wygląd panelu' && ! has start.html 'menu=top'"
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
ok "zakładka oceny: bieżąca pozycja menu" "grep -q 'href=\"index.php?[^\"]*tab=oceny[^\"]*\" aria-current=\"page\"' $OUT/tab-oceny.html"
req protokoly_moje.php '' prot.html
ok "strona samodzielna (Moje protokoły) w wyglądzie portalu" "has prot.html 'dyd_portal.css' && ! grep -qE 'Fatal error|Warning:' $OUT/prot.html"

# Własne strony portalu
for S in zajecia obecnosc oceny materialy komunikaty; do
  req $S.php '' p-$S.html portal '' 1
  ok "strona $S.php: wygląd portalu, bez błędów, ROLLBACK" "has p-$S.html 'class=\"pu-top\"' && has p-$S.html 'id=\"pu-h1\"' && ! grep -qE 'Fatal error|Warning:|Notice:|Parse error|Deprecated:' $OUT/p-$S.html && has p-$S.html 'rollback=tak'"
done
ok "zajecia: dzisiejsza lekcja z „Dołącz” i „Obecność”" "has p-zajecia.html 'Temat dzisiejszej lekcji testowej' && has p-zajecia.html 'https://meet.example.invalid/test' && has p-zajecia.html 'obecnosc.php?course='"
ok "zajecia: przełącznik Nadchodzące/Odbyte z aria-current" "grep -q 'w=nadchodzace[^\"]*\" aria-current=\"page\"' $OUT/p-zajecia.html"
ok "obecnosc: lista z kursantem testowym i formularz do index.php" "has p-obecnosc.html 'Kursant Testowy Portalu' && has p-obecnosc.html 'value=\"save_attendance\"' && has p-obecnosc.html 'name=\"_ret\"'"
ok "oceny: formularz oceny z kursantem testowym" "has p-oceny.html 'Wystaw ocenę' && has p-oceny.html 'Kursant Testowy Portalu' && has p-oceny.html 'value=\"grade_save\"'"
ok "materialy: formularz dodania materiału" "has p-materialy.html 'Dodaj materiał' && has p-materialy.html 'value=\"save_material\"'"
ok "komunikaty: bez kont kursantów nie ma formularza wysyłki" "has p-komunikaty.html 'nie ma kursantów z kontem' && has p-komunikaty.html 'Wysłane komunikaty'"

# Zapis z własnych stron przez index.php (te same handlery) i powrót przez _ret
req index.php '' post-att.html portal '' '' '_op=save_attendance&course_id={CID}&session_id={SID}&attended[]={CLIENT}&_tab=lekcje&_ret=obecnosc.php?course={CID}%26lesson={SID}'
ok "POST obecność: zapis w bazie i powrót na obecnosc.php" "has post-att.html 'att=1' && grep -qi '^Location: obecnosc.php?course=' $OUT/post-att.html && has post-att.html 'rollback=tak'"
req index.php '' post-gr.html portal '' '' '_op=grade_save&course_id={CID}&client_id={CLIENT}&category=inne&value_text=5&weight=1&_ret=oceny.php?course={CID}'
ok "POST ocena: zapis w bazie i powrót na oceny.php" "has post-gr.html 'grades=1' && grep -qi '^Location: oceny.php?course=' $OUT/post-gr.html && has post-gr.html 'rollback=tak'"
req index.php '' post-bad.html portal '' '' '_op=grade_save&course_id={CID}&client_id={CLIENT}&category=inne&value_text=5&_ret=https://zly.example/'
ok "POST z obcym _ret: zwykły powrót do panelu" "! grep -qi '^Location: https://zly' $OUT/post-bad.html && grep -qi '^Location: index.php' $OUT/post-bad.html"

# Widok klasyczny usunięty: zapisany wybór „top” i ?menu=top nic nie zmieniają
req index.php 'tab=lekcje' old.html top '' 1
ok "zapisany widok klasyczny → i tak portal, bez Metro" "has old.html 'dyd_portal.css' && ! has old.html 'ti_metro_dyd.css'"
req start.php '' oldstart.html top
ok "start.php przy zapisanym widoku klasycznym → strona Start" "has oldstart.html 'Na skróty' && ! grep -qi '^Location:' $OUT/oldstart.html"
req index.php 'tab=pulpit' sw.html portal top
ok "?menu=top nie przełącza na widok klasyczny" "has sw.html 'dyd_portal.css'"

# Uporządkuj zaległości: tylko kierownik; podgląd, a POST zamyka stare protokoły
req porzadkuj.php '' porz_dyd.html portal '' '' '' ''
ok "porządkowanie: prowadzący bez dostępu" "has porz_dyd.html 'tylko dla kierownika'"
req porzadkuj.php '' porz.html portal '' '' '' 1
ok "porządkowanie: podgląd dla kierownika" "has porz.html 'Co się stanie' && has porz.html 'Uporządkuj zaległości' && ! grep -qE 'Fatal error|Warning:' $OUT/porz.html"
req porzadkuj.php '' porz_post.html portal '' '' 'confirm=1' 1
ok "porządkowanie: POST bez błędów, przekierowanie na pulpit" "grep -q 'Location: index.php?tab=pulpit' $OUT/porz_post.html && ! grep -qE 'Fatal error|Warning:' $OUT/porz_post.html"

req mojeZgloszenia.php '' mz.html
ok "moje zgłoszenia: nowy wygląd (pu-card, bez ti_skin), bez błędów" "has mz.html 'class=\"pu-card\"' && has mz.html 'Zgłoś niedostępność' && ! has mz.html 'ti_skin.css' && ! grep -qE 'Fatal error|Warning:' $OUT/mz.html"

req komunikaty.php '' kom_k.html portal '' '' '' 1
ok "komunikaty: kierownik ma wiadomość do wszystkich prowadzących" "has kom_k.html 'Wiadomość do wszystkich prowadzących' && ! grep -qE 'Fatal error|Warning:' $OUT/kom_k.html"
req komunikaty.php '' kom_d.html
ok "komunikaty: prowadzący nie widzi wysyłki do prowadzących" "! has kom_d.html 'Wiadomość do wszystkich prowadzących'"
req komunikaty.php '' kom_post.html portal '' '' '_target=instructors&subject=Test&body=Tresc&confirm=1' 1
ok "komunikaty: wysyłka do prowadzących bez błędów" "grep -q 'Location: komunikaty.php' $OUT/kom_post.html && ! grep -qE 'Fatal error|Warning:' $OUT/kom_post.html"

echo "WYNIK: $((N-F))/$N OK$( ((F)) && echo ", błędów: $F")"
[ -n "$KEEP" ] && echo $OUT || rm -rf $OUT
