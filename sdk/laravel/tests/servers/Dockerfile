FROM debian:13-slim
RUN apt-get update -qq && apt-get install -y -qq --no-install-recommends systemd supervisor sudo libfcgi-bin \
    php8.4-cli php8.4-fpm php8.4-sqlite3 php8.4-mbstring php8.4-xml php8.4-curl > /dev/null
CMD ["/lib/systemd/systemd"]
