#!/usr/bin/env bash
# Utwardzenie świeżego VPS (Ubuntu) przed instalacją BigBlueButton 3.0.
# Użycie (na serwerze, jako root):
#   sudo bash bbb-harden.sh -s bbb.feer.org.pl -e admin@feer.org.pl [-u ubuntu] [-a 1.2.3.4,5.6.7.8] [-y]
#   -s  FQDN serwera BBB (rekord A musi wskazywać na ten serwer)
#   -e  e-mail do Let's Encrypt (tylko do podpowiedzi polecenia bbb-install)
#   -u  użytkownik SSH, który zostaje (domyślnie: ubuntu)
#   -a  lista IP/podsieci, z których wolno SSH (domyślnie: z każdego, z limitem)
#   -y  bez pytania o potwierdzenie
#   -f  pomiń kontrolę wersji Ubuntu (BBB 3.0 wymaga 22.04)
set -euo pipefail

FQDN="" EMAIL="" SSH_USER="ubuntu" SSH_ALLOW="" ASSUME_YES=0 FORCE_OS=0
while getopts "s:e:u:a:yfh" o; do
  case "$o" in
    s) FQDN="$OPTARG" ;;
    e) EMAIL="$OPTARG" ;;
    u) SSH_USER="$OPTARG" ;;
    a) SSH_ALLOW="$OPTARG" ;;
    y) ASSUME_YES=1 ;;
    f) FORCE_OS=1 ;;
    *) sed -n '2,11p' "$0"; exit 1 ;;
  esac
done

log()  { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m[!] %s\033[0m\n' "$*"; }
die()  { printf '\033[1;31m[x] %s\033[0m\n' "$*" >&2; exit 1; }

[[ $EUID -eq 0 ]] || die "Uruchom jako root (sudo)."
[[ -n "$FQDN" ]] || die "Podaj FQDN: -s bbb.twojadomena.pl"
[[ "$FQDN" =~ ^[a-z0-9.-]+\.[a-z]{2,}$ ]] || die "Niepoprawny FQDN: $FQDN"
id "$SSH_USER" &>/dev/null || die "Brak użytkownika $SSH_USER."

log "Kontrola wstępna"
. /etc/os-release
echo "System: $PRETTY_NAME"
if [[ "${VERSION_CODENAME:-}" != "jammy" ]]; then
  [[ $FORCE_OS -eq 1 ]] && warn "BBB 3.0 wspiera tylko Ubuntu 22.04 (jammy), a jest $VERSION_CODENAME. Kontynuuję (-f)." \
    || die "BBB 3.0 wymaga Ubuntu 22.04 (jammy), a jest $VERSION_CODENAME. Przeinstaluj VPS na 22.04 albo użyj -f."
fi
[[ "$(uname -m)" == "x86_64" ]] || die "BBB wymaga x86_64."

CPUS=$(nproc); MEM_GB=$(( $(awk '/MemTotal/{print $2}' /proc/meminfo) / 1024 / 1024 ))
DISK_GB=$(df -BG --output=avail / | tail -1 | tr -dc 0-9)
echo "CPU: $CPUS, RAM: ${MEM_GB} GB, wolne na /: ${DISK_GB} GB"
(( CPUS >= 4 ))     || warn "BBB zaleca min. 8 rdzeni (absolutne minimum 4)."
(( MEM_GB >= 15 ))  || warn "BBB zaleca 16 GB RAM."
(( DISK_GB >= 50 )) || warn "BBB zaleca min. 50 GB wolnego miejsca (nagrania zajmują dużo)."

AUTH_KEYS="$(getent passwd "$SSH_USER" | cut -d: -f6)/.ssh/authorized_keys"
[[ -s "$AUTH_KEYS" ]] || die "$AUTH_KEYS jest pusty. Bez klucza wyłączenie haseł odetnie dostęp."

PUBLIC_IP=$(curl -4 -fsS --max-time 5 https://ifconfig.me || hostname -I | awk '{print $1}')
DNS_IP=$(getent ahostsv4 "$FQDN" | awk 'NR==1{print $1}' || true)
echo "Publiczny IP: $PUBLIC_IP, $FQDN -> ${DNS_IP:-brak rekordu}"
[[ "$DNS_IP" == "$PUBLIC_IP" ]] || warn "DNS $FQDN nie wskazuje na ten serwer. bbb-install nie dostanie certyfikatu, dopóki tego nie poprawisz (w Cloudflare: tylko DNS, szara chmurka)."

if [[ $ASSUME_YES -ne 1 ]]; then
  echo
  echo "Skrypt: zaktualizuje system, ustawi hostname, wyłączy logowanie hasłem i roota przez SSH,"
  echo "zostawi SSH tylko dla '$SSH_USER', włączy UFW, fail2ban, automatyczne poprawki bezpieczeństwa."
  warn "Nie zamykaj obecnej sesji SSH, dopóki nie sprawdzisz logowania w nowym oknie."
  read -r -p "Kontynuować? [t/N] " a; [[ "$a" =~ ^[tTyY]$ ]] || exit 0
fi

export DEBIAN_FRONTEND=noninteractive
log "Aktualizacja systemu i pakiety"
apt-get update -q
apt-get -y -q -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold full-upgrade
apt-get -y -q install ufw fail2ban unattended-upgrades apt-listchanges needrestart \
  curl ca-certificates gnupg locales

log "Hostname, locale, czas"
hostnamectl set-hostname "$FQDN"
sed -i '/# bbb-harden$/d' /etc/hosts
echo "127.0.1.1 $FQDN ${FQDN%%.*} # bbb-harden" >> /etc/hosts
locale-gen en_US.UTF-8 >/dev/null
update-locale LANG=en_US.UTF-8
timedatectl set-ntp true

log "SSH"
cat > /etc/ssh/sshd_config.d/00-bbb-harden.conf <<EOF
PermitRootLogin no
PasswordAuthentication no
KbdInteractiveAuthentication no
ChallengeResponseAuthentication no
PubkeyAuthentication yes
AuthenticationMethods publickey
PermitEmptyPasswords no
AllowUsers $SSH_USER
MaxAuthTries 3
MaxSessions 4
LoginGraceTime 30
X11Forwarding no
AllowAgentForwarding no
AllowTcpForwarding no
ClientAliveInterval 300
ClientAliveCountMax 2
EOF
sshd -t || die "Błędna konfiguracja SSH, nic nie zrestartowano."
systemctl restart ssh

log "Firewall (UFW)"
ufw --force reset >/dev/null
ufw default deny incoming
ufw default allow outgoing
if [[ -n "$SSH_ALLOW" ]]; then
  IFS=',' read -ra ips <<< "$SSH_ALLOW"
  for ip in "${ips[@]}"; do ufw allow from "$ip" to any port 22 proto tcp comment 'SSH admin'; done
else
  ufw limit 22/tcp comment 'SSH'
fi
ufw allow 80/tcp  comment 'BBB HTTP (Lets Encrypt)'
ufw allow 443/tcp comment 'BBB HTTPS'
ufw allow 16384:32768/udp comment 'BBB WebRTC media'
ufw --force enable
ufw status verbose

log "fail2ban"
cat > /etc/fail2ban/jail.d/bbb-harden.local <<'EOF'
[DEFAULT]
bantime  = 1h
findtime = 10m
maxretry = 5
backend  = systemd
banaction = ufw

[sshd]
enabled = true
EOF
systemctl enable --now fail2ban
systemctl restart fail2ban

log "Automatyczne poprawki bezpieczeństwa (tylko repo Ubuntu, bez pakietów BBB)"
cat > /etc/apt/apt.conf.d/20auto-upgrades <<'EOF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
APT::Periodic::AutocleanInterval "7";
EOF
cat > /etc/apt/apt.conf.d/52bbb-harden-unattended <<'EOF'
Unattended-Upgrade::Origins-Pattern {
  "origin=Ubuntu,archive=${distro_codename}-security,label=Ubuntu";
};
Unattended-Upgrade::Package-Blacklist { "bbb-"; "bigbluebutton"; "freeswitch"; "nginx"; "docker"; "containerd"; "mongodb"; "nodejs"; };
Unattended-Upgrade::Remove-Unused-Kernel-Packages "true";
Unattended-Upgrade::Automatic-Reboot "false";
EOF
systemctl enable --now unattended-upgrades

log "Jądro (sysctl)"
cat > /etc/sysctl.d/90-bbb-harden.conf <<'EOF'
net.ipv4.conf.all.rp_filter = 1
net.ipv4.conf.default.rp_filter = 1
net.ipv4.conf.all.accept_redirects = 0
net.ipv4.conf.default.accept_redirects = 0
net.ipv6.conf.all.accept_redirects = 0
net.ipv6.conf.default.accept_redirects = 0
net.ipv4.conf.all.send_redirects = 0
net.ipv4.conf.all.accept_source_route = 0
net.ipv6.conf.all.accept_source_route = 0
net.ipv4.conf.all.log_martians = 1
net.ipv4.icmp_echo_ignore_broadcasts = 1
net.ipv4.tcp_syncookies = 1
kernel.kptr_restrict = 2
kernel.dmesg_restrict = 1
kernel.yama.ptrace_scope = 1
fs.protected_hardlinks = 1
fs.protected_symlinks = 1
fs.suid_dumpable = 0
EOF
sysctl --system >/dev/null

log "Gotowe"
cat <<EOF
Sprawdź teraz w NOWYM oknie, zanim zamkniesz to:  ssh $SSH_USER@$PUBLIC_IP

Następnie instalacja BBB 3.0 (bez -w, firewall jest już ustawiony):
  wget -qO- https://raw.githubusercontent.com/bigbluebutton/bbb-install/v3.0.x-release/bbb-install.sh \\
    | bash -s -- -v jammy-300 -s $FQDN -e ${EMAIL:-admin@twojadomena.pl}
Dodaj -g, jeśli ma być Greenlight. Sekret API po instalacji:  sudo bbb-conf --secret
EOF
[[ -f /var/run/reboot-required ]] && warn "Wymagany restart po aktualizacji jądra: sudo reboot"
exit 0
