#!/usr/bin/env bash
# Uzupełnia polskie tłumaczenie klienta BBB (pl_PL.json) napisami z pl_PL.override.json (601 kluczy brakujących w BBB 4.0.7).
# Po aktualizacji BBB uruchom ponownie (pakiet bbb-html5 nadpisuje locales). Kopia: pl_PL.json.bak-feer.
# Uruchomienie z Maca:  ./apply.sh   (ssh vps). Nie wymaga restartu, klienci biorą plik przy następnym wejściu.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
scp -q "$HERE/pl_PL.override.json" vps:pl-override.json
ssh vps 'set -e; D=/usr/share/bigbluebutton/html5-client/locales
  [ -f $D/pl_PL.json.bak-feer ] || sudo cp $D/pl_PL.json $D/pl_PL.json.bak-feer
  sudo python3 - "$D" ~/pl-override.json <<PY
import json,sys,os
d,ov=sys.argv[1],sys.argv[2]
pl=json.load(open(os.path.join(d,"pl_PL.json.bak-feer"))); pl.update(json.load(open(ov)))
json.dump(pl,open(os.path.join(d,"pl_PL.json"),"w"),ensure_ascii=False,indent=2)
print("kluczy:",len(pl))
PY
  sudo gzip -kf9 $D/pl_PL.json; sudo chmod a+r $D/pl_PL.json $D/pl_PL.json.gz; rm ~/pl-override.json'
