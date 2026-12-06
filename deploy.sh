#!/bin/sh
# Publishes index.html and submit.php to the Coolify app that serves caremint.org.
# Coolify builds the app from a Dockerfile it is handed over its API, so both files
# travel inside that Dockerfile as a base64 tar.gz.
#
# Usage: ./deploy.sh
#
# Nothing sensitive lives in this script. It reads two files that stay outside the repo:
#   $CREDENTIALS   key = value lines: coolify_api, coolify_app, resend_api_key, mail_from,
#                  mail_to, recaptcha_secret_key
#   $COOLIFY_FILE  first line: coolify = <api token>
set -eu

HERE=$(cd "$(dirname "$0")" && pwd)
COOLIFY_FILE=${COOLIFY_FILE:-$HOME/coolify-pharmint.txt}
CREDENTIALS=${CREDENTIALS:-$HOME/caremint-credentials.txt}

setting() { sed -n -E "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*(.*[^[:space:]])[[:space:]]*$/\\1/p" "$CREDENTIALS" | head -1; }
API=$(setting coolify_api)
APP=$(setting coolify_app)
[ -n "$API" ] && [ -n "$APP" ] || { echo "coolify_api and coolify_app must be set in $CREDENTIALS" >&2; exit 1; }

TOKEN=$(sed -n '1p' "$COOLIFY_FILE" | sed -E 's/^[^=]*=[[:space:]]*//; s/[[:space:]]+$//')
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
umask 077

api() { # METHOD PATH [json-file]
  if [ -n "${3:-}" ]; then
    curl -sS -X "$1" -H "Authorization: Bearer $TOKEN" -H 'content-type: application/json' -H 'accept: application/json' --data-binary @"$3" "$API$2"
  else
    curl -sS -X "$1" -H "Authorization: Bearer $TOKEN" -H 'accept: application/json' "$API$2"
  fi
}

python3 -I - "$HERE" "$CREDENTIALS" "$WORK" <<'EOF'
import base64, io, json, re, sys, tarfile, textwrap

here, credentials, work = sys.argv[1:4]

# Compressed because Coolify passes the Dockerfile as one command argument (128 KB limit),
# and wrapped because a single long line fails in the Dockerfile parser.
def plain(info):
    info.uid = info.gid = 0
    info.uname = info.gname = ""
    info.mode = 0o644
    return info

archive = io.BytesIO()
with tarfile.open(fileobj=archive, mode="w:gz") as tar:
    for name in ("index.html", "submit.php"):
        tar.add(f"{here}/{name}", arcname=name, filter=plain)
payload = "\n".join(textwrap.wrap(base64.b64encode(archive.getvalue()).decode(), 76))
dockerfile = f"FROM php:8.3-apache\nRUN base64 -d <<'B64' | tar -xz -C /var/www/html\n{payload}\nB64\nEXPOSE 80\n"
json.dump({"dockerfile": base64.b64encode(dockerfile.encode()).decode()}, open(f"{work}/app.json", "w"))

cred = {}
for line in open(credentials, encoding="utf-8"):
    m = re.match(r"\s*(\w+)\s*=\s*(.+?)\s*$", line)
    if m and not line.lstrip().startswith("#"):
        cred[m.group(1)] = m.group(2)
env = {
    "RESEND_API_KEY": cred["resend_api_key"],
    "MAIL_FROM": cred["mail_from"],
    "MAIL_TO": cred["mail_to"],
    "RECAPTCHA_SECRET": cred["recaptcha_secret_key"],
}
json.dump({"data": [{"key": k, "value": v, "is_preview": False, "is_literal": True} for k, v in env.items()]}, open(f"{work}/env.json", "w"))
EOF

echo "settings:   $(api PATCH "/applications/$APP/envs/bulk" "$WORK/env.json" | python3 -I -c 'import sys,json; d=json.load(sys.stdin); print(sorted(e["key"] for e in d) if isinstance(d,list) else d)')"
echo "dockerfile: $(api PATCH "/applications/$APP" "$WORK/app.json" | cut -c1-120)"
DEPLOYMENT=$(api POST "/deploy?uuid=$APP" | python3 -I -c 'import sys,json; print(json.load(sys.stdin)["deployments"][0]["deployment_uuid"])')
echo "deployment: $DEPLOYMENT"

STATUS=queued
for _ in $(seq 1 60); do
  STATUS=$(api GET "/deployments/$DEPLOYMENT" | python3 -I -c 'import sys,json; print(json.load(sys.stdin).get("status"))')
  case "$STATUS" in finished|failed|cancelled-by-user) break ;; esac
  sleep 5
done
echo "status:     $STATUS"
[ "$STATUS" = finished ] || exit 1

for host in caremint.org www.caremint.org; do
  for _ in 1 2 3 4 5 6; do
    if curl -sS -m 20 "https://$host/" | cmp -s - "$HERE/index.html"; then echo "live:       https://$host/ matches index.html"; continue 2; fi
    sleep 5
  done
  echo "live:       https://$host/ does NOT match index.html"; exit 1
done
