#!/usr/bin/env bash
# rtt-monitor (github.com/BrentBaccala/bbb-plugin-rtt-monitor, MIT, commit 45e8ecd) dla BBB 4.0 na bbb.feer.org.pl.
# Oryginał wymaga SDK 0.0.93 (BBB 3.0); BBB 4.0.7 ma html5PluginSdkVersion=1.0.0-beta.3, więc feer-sdk1-pl.patch podbija SDK
# i tłumaczy napisy na polski. Budowa na Macu, wgranie na serwer:  ./install.sh  (wymaga ssh vps, node/npm).
# Konfiguracja serwera (robiona raz, kopie *.bak-rtt):
#   /etc/bigbluebutton/bbb-web.properties: pluginManifests=[{"url":"https://bbb.feer.org.pl/plugins/RttMonitor/manifest.json"}]
#   /etc/bigbluebutton/bbb-html5.yml: public.stats.lastEntriesCap: 64  (historia ~10 min)
#   potem restart bbb-web i bbb-apps-akka, gdy nikt nie jest na spotkaniu.
# Cofnięcie: usuń linię pluginManifests i katalog /var/www/bigbluebutton-default/assets/plugins/RttMonitor, restart bbb-web.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
W=$(mktemp -d)
git clone -q https://github.com/BrentBaccala/bbb-plugin-rtt-monitor "$W/src"
cd "$W/src" && git checkout -q 45e8ecd && git apply "$HERE/feer-sdk1-pl.patch"
git -c user.name=feer -c user.email=it@feer.org.pl commit -qam "feer: SDK 1.0.0-beta.3 + pl"
npm install --ignore-scripts --no-audit --no-fund --loglevel=error && npm run build
tar czf "$W/dist.tgz" -C dist .
scp -q "$W/dist.tgz" vps:rtt-dist.tgz
ssh vps 'D=/var/www/bigbluebutton-default/assets/plugins/RttMonitor; sudo mkdir -p $D && sudo rm -rf $D/* && sudo tar xzf ~/rtt-dist.tgz -C $D && sudo chown -R root:root $D && sudo chmod -R a+rX $D && rm ~/rtt-dist.tgz'
rm -rf "$W"; echo "OK: https://bbb.feer.org.pl/plugins/RttMonitor/manifest.json"
