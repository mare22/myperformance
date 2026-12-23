#!/usr/bin/env bash
# sign-in.sh <address> <email> <password file> <cookie jar>
# Signs in the way the browser does: the CSRF cookie, the password (the file's first line, never
# printed), then a request that needs the session. Leaves the session in the cookie jar.
set -euo pipefail
base="$1" email="$2" password_file="$3" jar="$4"

rm -f "$jar"
curl -fsS -o /dev/null -c "$jar" -H "Referer: $base/" "$base/sanctum/csrf-cookie"
xsrf="$(awk '$6 == "XSRF-TOKEN" { print $7 }' "$jar")"
xsrf="$(python3 -c 'import sys, urllib.parse; print(urllib.parse.unquote(sys.argv[1]))' "$xsrf")"
[ -n "$xsrf" ]
head -n 1 "$password_file" | jq -R --arg email "$email" '{email: $email, password: .}' \
  | curl -fsS -o /dev/null -w 'login -> %{http_code}\n' -b "$jar" -c "$jar" \
      -H "Referer: $base/" -H "X-XSRF-TOKEN: $xsrf" \
      -H 'Accept: application/json' -H 'Content-Type: application/json' \
      --data @- "$base/api/v1/login"
curl -fsS -b "$jar" -H "Referer: $base/" -H 'Accept: application/json' "$base/api/v1/user" \
  | jq -e --arg email "$email" '.data.email == $email' > /dev/null
echo "signed in as $email"
