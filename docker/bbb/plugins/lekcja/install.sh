#!/usr/bin/env bash
# FeerLekcja: wtyczka BBB 4.0.7 (SDK 1.0.0-beta.3) dla sal grup TI tworzonych przez SZO.
#  - „Materiały lekcji” (wszyscy): materiały grupy z SZO, pliki przez podpisane linki; prezenter może wczytać plik jako prezentację,
#  - „Szybki test” (moderatorzy): pytania zamknięte z testów SZO jako quiz BBB, wyniki zapisywane w SZO jako podejście do testu.
# Dane: SZO przekazuje przy /create meta_feerszoroom i meta_feerszostaff (modules/ti_bbb/lib/TiBbbPlugin.php),
# serwer BBB pobiera je sam (remoteDataSources). Sala spoza SZO (Greenlight) dostaje adres domyślny, a wtyczka się chowa.
#
# Budowa na Macu i wgranie plików:  ./install.sh
# Pierwsze włączenie (raz, gdy nikt nie ma spotkania):  ./install.sh --config
#   dopisuje manifest do pluginManifests w /etc/bigbluebutton/bbb-web.properties (kopia .bak-lekcja) i restartuje bbb-web.
# Cofnięcie: przywróć bbb-web.properties.bak-lekcja, restart bbb-web, usuń /var/www/bigbluebutton-default/assets/plugins/FeerLekcja.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
W=$(mktemp -d)
CM=$(mktemp -d /tmp/fl.XXXX)
SSH=(ssh -o ControlMaster=auto -o ControlPath="$CM/c" -o ControlPersist=60)
trap 'ssh -o ControlPath="$CM/c" -O exit vps 2>/dev/null; rm -rf "$W" "$CM"' EXIT

rsync -a --exclude node_modules --exclude dist "$HERE/" "$W/src/"
cd "$W/src"
npm ci --ignore-scripts --no-audit --no-fund --loglevel=error
npm run build
tar czf "$W/dist.tgz" -C dist .
scp -q -o ControlMaster=auto -o ControlPath="$CM/c" "$W/dist.tgz" vps:lekcja-dist.tgz
"${SSH[@]}" vps 'D=/var/www/bigbluebutton-default/assets/plugins/FeerLekcja; sudo rm -rf $D.new && sudo mkdir -p $D.new && sudo tar xzf ~/lekcja-dist.tgz -C $D.new && sudo chown -R root:root $D.new && sudo chmod -R a+rX $D.new && sudo rm -rf $D && sudo mv $D.new $D && rm ~/lekcja-dist.tgz'
echo "OK: https://bbb.feer.org.pl/plugins/FeerLekcja/manifest.json"

if [ "${1:-}" = "--config" ]; then
  "${SSH[@]}" vps 'set -e
    P=/etc/bigbluebutton/bbb-web.properties
    if sudo grep -q FeerLekcja $P; then echo "pluginManifests: już jest"; exit 0; fi
    S=$(sudo bbb-conf --secret | awk "/Secret:/{print \$2}"); C=$(echo -n "getMeetings$S" | sha256sum | cut -d" " -f1)
    if ! curl -s "https://bbb.feer.org.pl/bigbluebutton/api/getMeetings?checksum=$C" | grep -q noMeetings; then echo "Trwa spotkanie: nie restartuję"; exit 1; fi
    sudo cp $P $P.bak-lekcja
    sudo sed -i "s#^pluginManifests=\[\(.*\)\]#pluginManifests=[\1,{\"url\":\"https://bbb.feer.org.pl/plugins/FeerLekcja/manifest.json\"}]#" $P
    sudo grep -n pluginManifests $P
    sudo systemctl restart bbb-web && echo "bbb-web zrestartowany"'
fi
