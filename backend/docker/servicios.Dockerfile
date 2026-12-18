# Servicios de terceros con las correcciones de seguridad que sus imágenes oficiales aún no traen: los mismos
# programas y versiones, compilados con Go y librerías al día. Oracle: deploy/oracle/Dockerfile.
# Al subir una versión, quite las librerías que esa versión ya traiga corregidas.
FROM golang:1.27.5-alpine AS go
RUN apk add --no-cache git
ENV CGO_ENABLED=0

FROM go AS caddy_bin
WORKDIR /s
RUN go mod init inventario/caddy \
 && printf 'package main\n\nimport (\n\tcaddycmd "github.com/caddyserver/caddy/v2/cmd"\n\t_ "github.com/caddyserver/caddy/v2/modules/standard"\n)\n\nfunc main() { caddycmd.Main() }\n' > main.go \
 && go get github.com/caddyserver/caddy/v2@v2.11.9 golang.org/x/net@v0.64.0 github.com/klauspost/compress@v1.20.2 \
 && go mod tidy && go build -trimpath -ldflags "-s -w" -o /caddy . \
 && apk add --no-cache libcap && setcap cap_net_bind_service=+ep /caddy

FROM go AS rclone_bin
RUN git clone -q --depth 1 -b v1.76.1 https://github.com/rclone/rclone /s
WORKDIR /s
RUN go get golang.org/x/net@v0.64.0 && go mod tidy \
 && go build -trimpath -ldflags "-s -w -X github.com/rclone/rclone/fs.Version=v1.76.1" -o /rclone .

FROM go AS compose_bin
RUN git clone -q --depth 1 -b v5.8.1 https://github.com/docker/compose /s
WORKDIR /s
RUN go get golang.org/x/net@v0.64.0 && go mod tidy \
 && go build -trimpath -ldflags "-s -w -X github.com/docker/compose/v5/internal.Version=v5.8.1" -o /docker-compose ./cmd

FROM caddy:2.11.9-alpine AS caddy
COPY --from=caddy_bin /caddy /usr/bin/caddy
RUN apk upgrade --no-cache && caddy version

FROM redis:8.12-alpine AS redis
RUN apk upgrade --no-cache

FROM rclone/rclone:1.76.1 AS rclone
COPY --from=rclone_bin /rclone /usr/local/bin/rclone
# ssh-keyscan y ssh-keygen: fijan la identidad del servidor SFTP al probarlo (deploy/backup/replicar.sh).
RUN apk upgrade --no-cache && apk add --no-cache openssh-client-common openssh-keygen && rclone version

# Agente de alta disponibilidad: cliente de Docker con Compose, sin buildx (no construye imágenes).
FROM docker:29.10.2-cli AS agente
COPY --from=compose_bin /docker-compose /usr/local/libexec/docker/cli-plugins/docker-compose
RUN apk upgrade --no-cache && rm -f /usr/local/libexec/docker/cli-plugins/docker-buildx && docker compose version
