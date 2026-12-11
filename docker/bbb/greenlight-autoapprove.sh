#!/usr/bin/env bash
# Zatwierdza w Greenlight konta prowadzących TI (rejestracja „approval” + logowanie Logto).
# Pyta SZO (api/internal/ti_bbb_greenlight.php), które konta czekające na zatwierdzenie należą do prowadzących,
# i tylko te ustawia jako aktywne. Pozostałe dalej czekają na admina w Greenlight.
#
# Instalacja na serwerze BBB (root):
#   install -m 700 greenlight-autoapprove.sh /usr/local/sbin/greenlight-autoapprove
#   /etc/greenlight-autoapprove.conf (chmod 600):  SZO_URL=https://…/api/internal/ti_bbb_greenlight.php  SZO_KEY=<cli/tiBbbGreenlightKey.php --new>
#   echo '*/2 * * * * root /usr/local/sbin/greenlight-autoapprove >> /var/log/greenlight-autoapprove.log 2>&1' > /etc/cron.d/greenlight-autoapprove
set -euo pipefail
CONF=/etc/greenlight-autoapprove.conf
[[ -r $CONF ]] || { echo "Brak $CONF"; exit 1; }
. "$CONF"
: "${SZO_URL:?}" "${SZO_KEY:?}"
DB=greenlight-v3-production
psql() { docker exec -i postgres psql -U postgres -d "$DB" -v ON_ERROR_STOP=1 -At "$@"; }

pending=$(psql -c "SELECT lower(email) FROM users WHERE status=1 AND external_id IS NOT NULL AND email<>''" || true)
[[ -z "$pending" ]] && exit 0

body=$(printf '%s\n' "$pending" | python3 -c 'import sys,json; print(json.dumps({"emails":[l.strip() for l in sys.stdin if l.strip()]}))')
resp=$(curl -fsS --max-time 20 -H "X-Internal-Key: $SZO_KEY" -H 'Content-Type: application/json' --data "$body" "$SZO_URL") || { echo "$(date '+%F %T') SZO niedostępne"; exit 1; }
allowed=$(printf '%s' "$resp" | python3 -c 'import sys,json; d=json.load(sys.stdin); [print(e) for e in d.get("allowed",[]) if d.get("ok")]')
[[ -z "$allowed" ]] && exit 0

while IFS= read -r email; do
  [[ "$email" =~ ^[^\'[:space:]]+@[^\'[:space:]]+$ ]] || continue
  n=$(psql -c "UPDATE users SET status=0, updated_at=now() WHERE status=1 AND external_id IS NOT NULL AND lower(email)='${email}' RETURNING id" | grep -c . || true)
  [[ "$n" -gt 0 ]] && echo "$(date '+%F %T') zatwierdzono prowadzącego: $email"
done <<< "$allowed"
