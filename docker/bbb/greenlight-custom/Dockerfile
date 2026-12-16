# Greenlight v3 z własnym kodem dostępu (FEER). Budowa i wdrożenie: README.md obok.
ARG BASE=bigbluebutton/greenlight:v3
FROM ${BASE}

WORKDIR /usr/src/app
COPY AccessCodeRow.jsx app/javascript/components/rooms/room/room_settings/AccessCodeRow.jsx
COPY patch-backend.rb /tmp/patch-backend.rb
RUN ruby /tmp/patch-backend.rb && yarn build
