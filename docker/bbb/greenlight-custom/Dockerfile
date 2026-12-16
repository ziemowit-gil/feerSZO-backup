# Greenlight v3 FEER: własny kod dostępu, tryb Webinar. Budowa i wdrożenie: README.md obok.
ARG BASE=bigbluebutton/greenlight:v3
FROM ${BASE}

WORKDIR /usr/src/app
COPY AccessCodeRow.jsx app/javascript/components/rooms/room/room_settings/AccessCodeRow.jsx
COPY 20261216120000_feer_add_webinar_option.rb db/data/20261216120000_feer_add_webinar_option.rb
COPY patch-backend.rb /tmp/patch-backend.rb
RUN ruby /tmp/patch-backend.rb && yarn build
