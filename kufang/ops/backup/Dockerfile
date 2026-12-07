FROM postgres:18.7-bookworm@sha256:e742a2668255221388004f3a42b6150a2103f5054ab3a4a93ae9e4f01e551c35

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        pgbackrest=2.60.1-1.pgdg12+1 rclone=1.60.1+dfsg-2+b5 python3; \
    rm -rf /var/lib/apt/lists/*; \
    groupadd --gid 61001 kufang-repository; \
    useradd --uid 61001 --gid 61001 --no-create-home kufang-repository; \
    useradd --uid 61002 --gid 61001 --no-create-home kufang-retention; \
    install -d -o www-data -g www-data -m 0755 /var/lib/kufang/private

COPY ops/backup/ /opt/kufang-backup/
