# Greenlight v3: własny kod dostępu i tryb Webinar (bbb.feer.org.pl)

Właściciel sali może w Ustawieniach sali wpisać własne słowo jako kod dostępu (dla uczestników i dla moderatorów) zamiast losowego. Zostają przyciski „Generuj”, „Wygeneruj nowy kod” i „Usuń kod”.

- Kod: 4–32 znaki, litery (z polskimi), cyfry, `-`, `_`, bez spacji. Sprawdza przeglądarka i serwer (zły kod = 400).
- Przy wejściu na salę wielkość liter i spacje na brzegach nie mają znaczenia (`casecmp?`).
- Pliki: `AccessCodeRow.jsx` (podmieniany cały komponent), `patch-backend.rb` (łata `room_settings_controller.rb` i `meetings_controller.rb`; przerywa build, gdy upstream zmienił ten kod).

## Tryb Webinar

Przełącznik w Ustawieniach sali „Tryb Webinar”. Przy starcie spotkania Greenlight dokłada do `create` blokady uczestników: `lockSettingsDisableMic`, `lockSettingsDisableCam`, `lockSettingsLockOnJoin` (uczestnicy tylko słuchają, bez kamery; czat, ankiety i podnoszenie ręki działają). Moderatorów blokady nie dotyczą. Prowadzący może odblokować wybraną osobę z listy uczestników (albo zmienić blokady w „Zablokuj uczestników”) i potem zablokować ją z powrotem. Gdy w sali włączone jest „Wszyscy dołączają jako moderatorzy”, tryb Webinar nic nie blokuje.

- Opcja `glWebinar` (prefiks `gl`, więc Greenlight nie wysyła jej sam do BBB) powstaje w migracji danych `20261216120000_feer_add_webinar_option.rb` (uruchamia ją `rails db:migrate:with_data` przy starcie kontenera; dopisuje opcję wszystkim istniejącym salom z wartością `false`).
- Zmiana działa od następnego uruchomienia spotkania w sali.
- Cofnięcie samego trybu: w kontenerze `bundle exec rails runner 'require Rails.root.join("db/data/20261216120000_feer_add_webinar_option.rb"); FeerAddWebinarOption.new.down'`, potem obraz bez tej łatki.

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
