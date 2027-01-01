#!/bin/sh
# Starts a storage for TestRealStorage in a container, on 127.0.0.1, and prints what LENS_TEST_S3 has to be.
# "docker stop lens-test-garage" ends it, and nothing of it stays.
set -eu
port="${1:-58180}"
name=lens-test-garage

settings=$(mktemp)
trap 'rm -f "$settings"' EXIT
cat > "$settings" <<END
metadata_dir = "/meta"
data_dir = "/data"
db_engine = "sqlite"
replication_factor = 1
rpc_bind_addr = "127.0.0.1:3901"
rpc_secret = "$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')"
[s3_api]
s3_region = "garage"
api_bind_addr = "0.0.0.0:3900"
END
docker create --rm --name "$name" --cpus=2 --memory=1g -p "127.0.0.1:$port:3900" dxflrs/garage:v2.1.0 >&2
docker cp "$settings" "$name:/etc/garage.toml" >&2
docker start "$name" >&2

garage() { docker exec "$name" /garage "$@" 2> /dev/null; }
tries=0
until garage status > /dev/null; do
    tries=$((tries + 1))
    [ "$tries" -lt 60 ] || { docker logs "$name" >&2; exit 1; }
    sleep 0.5
done
garage layout assign -z here -c 2G "$(garage node id -q | cut -c1-16)" >&2
garage layout apply --version 1 >&2
garage bucket create copies >&2
key=$(garage key create test)
garage bucket allow --read --write copies --key test >&2
echo "http://127.0.0.1:$port garage copies" \
    "$(echo "$key" | awk '/^Key ID/ { print $3 }')" "$(echo "$key" | awk '/^Secret key/ { print $3 }')"
