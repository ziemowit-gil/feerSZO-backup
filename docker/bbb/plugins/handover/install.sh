#!/usr/bin/env bash
# FeerHandover: wtyczka BBB 4.0.7 (SDK 1.0.0-beta.3) dla bbb.feer.org.pl. Tylko moderatorzy widzą:
#  - w górnym pasku „Prowadzi: X (blok n/m) · do zmiany mm:ss · mówi: Y”,
#  - przycisk „Przełącz prowadzącego” (prezenter A ↔ B albo następny blok planu: prowadzący, slajd startowy, minuty),
#  - w menu opcji „Prowadzący i plan bloków” (wybór A/B i plan).
# Prowadzący z pary, który nie prezentuje, dostaje automatycznie prawo pisania na tablicy.
# Stan współdzielony kanałem danych handover-state (tylko moderatorzy).
#
# Budowa na Macu i wgranie plików:  ./install.sh
# Pierwsze włączenie (raz, gdy nikt nie ma spotkania):  ./install.sh --config
#   dopisuje manifest do pluginManifests w /etc/bigbluebutton/bbb-web.properties (kopia .bak-handover) i restartuje bbb-web.
# Aktualizacja kodu nie wymaga restartu: nowa nazwa pliku JS w manifeście, klienci biorą go przy następnym wejściu.
# Cofnięcie: przywróć bbb-web.properties.bak-handover, restart bbb-web, usuń /var/www/bigbluebutton-default/assets/plugins/FeerHandover.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
W=$(mktemp -d)
CM=$(mktemp -d /tmp/fh.XXXX)
SSH=(ssh -o ControlMaster=auto -o ControlPath="$CM/c" -o ControlPersist=60)
trap 'ssh -o ControlPath="$CM/c" -O exit vps 2>/dev/null; rm -rf "$W" "$CM"' EXIT

rsync -a --exclude node_modules --exclude dist "$HERE/" "$W/src/"
cd "$W/src"
npm ci --ignore-scripts --no-audit --no-fund --loglevel=error
npm run build
tar czf "$W/dist.tgz" -C dist .
scp -q -o ControlMaster=auto -o ControlPath="$CM/c" "$W/dist.tgz" vps:handover-dist.tgz
"${SSH[@]}" vps 'D=/var/www/bigbluebutton-default/assets/plugins/FeerHandover; sudo rm -rf $D.new && sudo mkdir -p $D.new && sudo tar xzf ~/handover-dist.tgz -C $D.new && sudo chown -R root:root $D.new && sudo chmod -R a+rX $D.new && sudo rm -rf $D && sudo mv $D.new $D && rm ~/handover-dist.tgz'
echo "OK: https://bbb.feer.org.pl/plugins/FeerHandover/manifest.json"

if [ "${1:-}" = "--config" ]; then
  "${SSH[@]}" vps 'set -e
    P=/etc/bigbluebutton/bbb-web.properties
    if sudo grep -q FeerHandover $P; then echo "pluginManifests: już jest"; exit 0; fi
    S=$(sudo bbb-conf --secret | awk "/Secret:/{print \$2}"); C=$(echo -n "getMeetings$S" | sha256sum | cut -d" " -f1)
    if ! curl -s "https://bbb.feer.org.pl/bigbluebutton/api/getMeetings?checksum=$C" | grep -q noMeetings; then echo "Trwa spotkanie: nie restartuję"; exit 1; fi
    sudo cp $P $P.bak-handover
    sudo sed -i "s#^pluginManifests=\[\(.*\)\]#pluginManifests=[\1,{\"url\":\"https://bbb.feer.org.pl/plugins/FeerHandover/manifest.json\"}]#" $P
    sudo grep -n pluginManifests $P
    sudo systemctl restart bbb-web && echo "bbb-web zrestartowany"'
fi
