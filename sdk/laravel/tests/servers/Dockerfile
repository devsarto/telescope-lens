FROM debian:13-slim
RUN apt-get update -qq && apt-get install -y -qq --no-install-recommends systemd supervisor sudo libfcgi-bin \
    php8.4-cli php8.4-fpm php8.4-sqlite3 php8.4-mbstring php8.4-xml php8.4-curl > /dev/null
# The container is privileged, so /dev/tty1 is the real screen of the host: a login prompt on it ends the desktop session.
RUN systemctl mask getty.target getty-static.service getty@.service autovt@.service serial-getty@.service console-getty.service
CMD ["/lib/systemd/systemd"]
