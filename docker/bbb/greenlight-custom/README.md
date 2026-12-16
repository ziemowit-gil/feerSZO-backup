# Greenlight v3: własny kod dostępu (bbb.feer.org.pl)

Właściciel sali może w Ustawieniach sali wpisać własne słowo jako kod dostępu (dla uczestników i dla moderatorów) zamiast losowego. Zostają przyciski „Generuj”, „Wygeneruj nowy kod” i „Usuń kod”.

- Kod: 4–32 znaki, litery (z polskimi), cyfry, `-`, `_`, bez spacji. Sprawdza przeglądarka i serwer (zły kod = 400).
- Przy wejściu na salę wielkość liter i spacje na brzegach nie mają znaczenia (`casecmp?`).
- Pliki: `AccessCodeRow.jsx` (podmieniany cały komponent), `patch-backend.rb` (łata `room_settings_controller.rb` i `meetings_controller.rb`; przerywa build, gdy upstream zmienił ten kod).

## Wdrożenie na VPS (`ssh vps`)

```bash
rsync -a docker/bbb/greenlight-custom/ vps:greenlight-custom/
ssh vps 'cd ~/greenlight-custom && sudo docker pull bigbluebutton/greenlight:v3 && sudo docker build -t feer/greenlight:v3-custom .'
```

W `/root/greenlight-v3/docker-compose.yml` usługa `greenlight-v3` ma `image: feer/greenlight:v3-custom` (kopia `docker-compose.yml.przed-custom`), potem:

```bash
sudo docker compose -f /root/greenlight-v3/docker-compose.yml up -d greenlight-v3
```

Aktualizacja Greenlighta = ponowny `docker pull` + `docker build` + `up -d` (samo `docker compose pull` już nie wystarczy).

## Cofnięcie

Przywrócić `docker-compose.yml.przed-custom` (obraz `bigbluebutton/greenlight:v3`) i `up -d greenlight-v3`. Kody ustawione ręcznie zostają w bazie i dalej działają (porównanie wraca do dokładnego).
