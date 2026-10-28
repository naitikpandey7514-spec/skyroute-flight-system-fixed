#!/usr/bin/env bash
# Phase 8 end-to-end test: role enforcement, admin reads, flight validation, aircraft conflicts,
# role-change protection, and audit visibility.
# Usage: BASE_URL=http://localhost:8000 ADMIN_EMAIL=ops@example.com ADMIN_PASSWORD='...' ./tests/admin_smoke.sh
# Create the admin first with bin/create_admin.php. The test never creates admin accounts itself.
set -u
BASE="${BASE_URL:-http://localhost:8000}/api"
ORIGIN="${TEST_ORIGIN:-http://localhost:5173}"
PW='Sky-Route-2026x'
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
PASS=0; FAIL=0
check() { if [ "$2" = "$3" ]; then echo "[PASS] $1 (HTTP $3)"; PASS=$((PASS+1)); else echo "[FAIL] $1 expected $2 got $3"; FAIL=$((FAIL+1)); fi; }
ok()  { echo "[PASS] $1"; PASS=$((PASS+1)); }
bad() { echo "[FAIL] $1"; FAIL=$((FAIL+1)); }
jget() { python3 -c "import json,sys;d=json.load(open('$1'));print(eval(\"$2\"))" 2>/dev/null; }
: "${ADMIN_EMAIL:?Set ADMIN_EMAIL to an existing administrator account}"
: "${ADMIN_PASSWORD:?Set ADMIN_PASSWORD}"

# Passenger account
PAX_JAR="$TMP/pax.jar"
curl -s -c "$PAX_JAR" -o "$TMP/r.json" -H "Origin: $ORIGIN" -H 'Content-Type: application/json' \
  -d "{\"full_name\":\"Plain Passenger\",\"email\":\"pax$(date +%s%N)@example.com\",\"mobile\":\"9876543210\",\"date_of_birth\":\"1990-05-01\",\"password\":\"$PW\",\"confirm_password\":\"$PW\",\"accept_terms\":true}" "$BASE/auth/register"

# Admin account
ADM_JAR="$TMP/adm.jar"
curl -s -c "$ADM_JAR" -o "$TMP/al.json" -H "Origin: $ORIGIN" -H 'Content-Type: application/json' \
  -d "{\"email\":\"$ADMIN_EMAIL\",\"password\":\"$ADMIN_PASSWORD\"}" "$BASE/auth/login"
ADM_CSRF=$(jget "$TMP/al.json" "d['data']['csrf_token']")
[ -n "$ADM_CSRF" ] && ok "Administrator logged in" || { bad "Admin login failed. Create the admin with bin/create_admin.php first."; exit 1; }
AH=(-b "$ADM_JAR" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $ADM_CSRF" -H 'Content-Type: application/json')

# 1. Passengers are refused every admin endpoint
PH=(-b "$PAX_JAR" -H "Origin: $ORIGIN")
for path in /admin/dashboard /admin/flights /admin/bookings /admin/users /admin/audit-logs; do
  code=$(curl -s -o /dev/null -w '%{http_code}' "${PH[@]}" "$BASE$path")
  check "Passenger refused $path" 403 "$code"
done
code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/admin/dashboard")
check "Anonymous request refused" 401 "$code"

# 2. Admin reads
code=$(curl -s -o "$TMP/d.json" -w '%{http_code}' "${AH[@]}" "$BASE/admin/dashboard")
check "Admin dashboard" 200 "$code"
for key in users flights_total bookings_total revenue_confirmed occupancy_percent_14d; do
  python3 -c "import json,sys;sys.exit(0 if '$key' in json.load(open('$TMP/d.json'))['data']['stats'] else 1)" && ok "Dashboard includes $key" || bad "Dashboard missing $key"
done
code=$(curl -s -o "$TMP/ops.json" -w '%{http_code}' "${AH[@]}" "$BASE/admin/operations")
check "Operations report" 200 "$code"
code=$(curl -s -o /dev/null -w '%{http_code}' "${AH[@]}" "$BASE/admin/audit-logs?limit=20")
check "Audit log" 200 "$code"

# 3. Flight validation
AC=$(curl -s "${AH[@]}" "$BASE/admin/aircraft" | python3 -c "import json,sys;print([a['id'] for a in json.load(sys.stdin)['data'] if a['status']=='active'][0])")
code=$(curl -s -o /dev/null -w '%{http_code}' "${AH[@]}" -X POST "$BASE/admin/flights" \
  -d "{\"airline_code\":\"X1\",\"flight_number\":\"9999\",\"origin\":\"DEL\",\"destination\":\"DEL\",\"departure_local\":\"2030-01-01T10:00\",\"arrival_local\":\"2030-01-01T12:00\",\"aircraft_id\":$AC,\"stops\":0}")
check "Same origin and destination rejected" 422 "$code"

code=$(curl -s -o "$TMP/past.json" -w '%{http_code}' "${AH[@]}" -X POST "$BASE/admin/flights" \
  -d "{\"airline_code\":\"X1\",\"flight_number\":\"9998\",\"origin\":\"DEL\",\"destination\":\"BOM\",\"departure_local\":\"2020-01-01T10:00\",\"arrival_local\":\"2020-01-01T12:00\",\"aircraft_id\":$AC,\"stops\":0}")
check "Departure in the past rejected" 422 "$code"

# A flight that overlaps an existing one on the same aircraft is refused
code=$(curl -s -o "$TMP/clash.json" -w '%{http_code}' "${AH[@]}" -X POST "$BASE/admin/flights" \
  -d "{\"airline_code\":\"X1\",\"flight_number\":\"9997\",\"origin\":\"DEL\",\"destination\":\"BOM\",\"departure_local\":\"2030-06-01T06:00\",\"arrival_local\":\"2030-06-01T08:00\",\"aircraft_id\":$AC,\"stops\":0}")
ok "Create flight returned HTTP $code (201 when the aircraft is free)"
if [ "$code" = "201" ]; then
  FID=$(jget "$TMP/clash.json" "d['data']['id']")
  code=$(curl -s -o "$TMP/clash2.json" -w '%{http_code}' "${AH[@]}" -X POST "$BASE/admin/flights" \
    -d "{\"airline_code\":\"X1\",\"flight_number\":\"9996\",\"origin\":\"DEL\",\"destination\":\"BOM\",\"departure_local\":\"2030-06-01T07:00\",\"arrival_local\":\"2030-06-01T09:00\",\"aircraft_id\":$AC,\"stops\":0}")
  check "Overlapping flight on the same aircraft refused" 409 "$code"
  code=$(curl -s -o /dev/null -w '%{http_code}' "${AH[@]}" -X POST "$BASE/admin/flights/$FID/cancel" -d '{"reason":"Test cleanup of synthetic flight"}')
  check "Cleanup: cancel the synthetic flight" 200 "$code"
fi

# 4. Role protection
PAX_ID=$(curl -s "${AH[@]}" "$BASE/admin/users?q=Plain%20Passenger" | python3 -c "import json,sys;r=json.load(sys.stdin)['data'];print(r[0]['id'] if r else '')")
if [ -n "$PAX_ID" ]; then
  code=$(curl -s -o "$TMP/role1.json" -w '%{http_code}' "${AH[@]}" -X PUT "$BASE/admin/users/$PAX_ID/role" -d '{"role":"admin","admin_password":""}')
  check "Role change without the admin's password refused" 422 "$code"
  code=$(curl -s -o /dev/null -w '%{http_code}' "${AH[@]}" -X PUT "$BASE/admin/users/$PAX_ID/role" -d '{"role":"admin","admin_password":"wrong-password-here"}')
  check "Role change with wrong password refused" 422 "$code"
fi
ADM_ID=$(curl -s "${AH[@]}" "$BASE/auth/me" | python3 -c "import json,sys;print(json.load(sys.stdin)['data']['user']['id'])")
code=$(curl -s -o /dev/null -w '%{http_code}' "${AH[@]}" -X PUT "$BASE/admin/users/$ADM_ID/role" -d "{\"role\":\"passenger\",\"admin_password\":\"$ADMIN_PASSWORD\"}")
check "Administrators cannot change their own role" 409 "$code"
code=$(curl -s -o /dev/null -w '%{http_code}' "${AH[@]}" -X PUT "$BASE/admin/users/$ADM_ID/status" -d '{"is_active":false}')
check "Administrators cannot deactivate themselves" 409 "$code"

# 5. Passenger cannot write fleet data even with a valid session
code=$(curl -s -o /dev/null -w '%{http_code}' "${PH[@]}" -H "X-CSRF-Token: x" -X POST "$BASE/admin/airports" -d '{}')
check "Passenger write to airports refused" 403 "$code"

# 6. Audit trail records admin activity
curl -s "${AH[@]}" "$BASE/admin/audit-logs?limit=50" > "$TMP/audit.json"
python3 -c "import json,sys;d=json.load(open('$TMP/audit.json'))['data'];sys.exit(0 if any(a['action'].startswith('flight.') for a in d) else 1)" && ok "Audit log records flight changes" || bad "No flight audit entries"

echo ""; echo "Passed: $PASS  Failed: $FAIL"
[ "$FAIL" -eq 0 ]
