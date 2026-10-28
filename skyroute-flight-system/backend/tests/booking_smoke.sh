#!/usr/bin/env bash
# Phase 5 smoke test: booking validation, seat locking under concurrency, idempotency, and release.
# Usage: BASE_URL=http://localhost:8000 ./tests/booking_smoke.sh
# Creates two test accounts. Requires seeded data and the demo date window (26 Oct to 1 Nov 2026).
set -u
BASE="${BASE_URL:-http://localhost:8000}/api"
ORIGIN="${TEST_ORIGIN:-http://localhost:5173}"
DATE="${SEARCH_DATE:-2026-10-27}"
PW='Sky-Route-2026x'
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
PASS=0; FAIL=0
check() { if [ "$2" = "$3" ]; then echo "[PASS] $1 (HTTP $3)"; PASS=$((PASS+1)); else echo "[FAIL] $1 expected $2 got $3"; FAIL=$((FAIL+1)); fi; }
ok()    { echo "[PASS] $1"; PASS=$((PASS+1)); }
bad()   { echo "[FAIL] $1"; FAIL=$((FAIL+1)); }

register() { # email jar
  curl -s -c "$2" -o "$TMP/reg.json" -H "Origin: $ORIGIN" -H 'Content-Type: application/json' \
    -d "{\"full_name\":\"Smoke Booker\",\"email\":\"$1\",\"mobile\":\"9876543210\",\"date_of_birth\":\"1990-05-01\",\"password\":\"$PW\",\"confirm_password\":\"$PW\",\"accept_terms\":true}" \
    "$BASE/auth/register"
  python3 -c "import json;print(json.load(open('$TMP/reg.json'))['data']['csrf_token'])"
}

A_JAR="$TMP/a.jar"; B_JAR="$TMP/b.jar"
A_CSRF=$(register "book-a$(date +%s)$RANDOM@example.com" "$A_JAR")
B_CSRF=$(register "book-b$(date +%s)$RANDOM@example.com" "$B_JAR")

# Find a flight and an available economy seat
curl -s "$BASE/flights/search?from=DEL&to=BOM&date=$DATE&cabin=economy" > "$TMP/search.json"
FLIGHT=$(python3 -c "import json;print(json.load(open('$TMP/search.json'))['data'][0]['id'])")
curl -s "$BASE/flights/$FLIGHT/seats?cabin=economy" > "$TMP/map.json"
SEAT=$(python3 -c "
import json
m=json.load(open('$TMP/map.json'))
for r in m['rows']:
    for c in r['cells']:
        if c and c['status']=='available' and c['seat_type']!='middle':
            print(c['seat_number']); raise SystemExit
")
[ -n "$SEAT" ] && ok "Found available seat $SEAT on flight $FLIGHT" || { bad "No available seat found"; exit 1; }

body() { # seat, name
  cat << JSON
{"legs":[{"flight_id":$FLIGHT,"cabin":"economy","leg":"outbound"}],
 "contact":{"email":"contact@example.com","mobile":"9876543210"},
 "passengers":[{"full_name":"$2","date_of_birth":"1988-03-14"}],
 "seats":[{"flight_id":$FLIGHT,"passenger_index":0,"seat_number":"$1"}]}
JSON
}

# 1. Validation: child without passport fails on an international leg is not tested here; check domestic rules
code=$(curl -s -o "$TMP/v1.json" -w '%{http_code}' -b "$A_JAR" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $A_CSRF" \
  -H 'Content-Type: application/json' -d '{"legs":[],"contact":{},"passengers":[],"seats":[]}' "$BASE/bookings/quote")
check "Quote rejects empty booking" 422 "$code"

# 2. Quote does not reserve seats
code=$(curl -s -o "$TMP/q.json" -w '%{http_code}' -b "$A_JAR" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $A_CSRF" \
  -H 'Content-Type: application/json' -d "$(body "$SEAT" 'Ann Quote')" "$BASE/bookings/quote")
check "Quote succeeds" 200 "$code"
curl -s "$BASE/flights/$FLIGHT/seats?cabin=economy" | python3 -c "
import json,sys
m=json.load(sys.stdin)
seat=[c for r in m['rows'] for c in r['cells'] if c and c['seat_number']=='$SEAT'][0]
print(seat['status'])" > "$TMP/st.txt"
[ "$(cat "$TMP/st.txt")" = "available" ] && ok "Quote did not hold the seat" || bad "Quote unexpectedly held the seat"

# 3. Race: two users book the same seat at the same moment
KEY_A="smoke-a-$(date +%s%N)"; KEY_B="smoke-b-$(date +%s%N)"
body "$SEAT" 'Ann Race' > "$TMP/ba.json"; body "$SEAT" 'Ben Race' > "$TMP/bb.json"
curl -s -o "$TMP/ra.json" -w '%{http_code}' -b "$A_JAR" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $A_CSRF" \
  -H 'Content-Type: application/json' -H "Idempotency-Key: $KEY_A" --data @"$TMP/ba.json" "$BASE/bookings" > "$TMP/ca.txt" &
curl -s -o "$TMP/rb.json" -w '%{http_code}' -b "$B_JAR" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $B_CSRF" \
  -H 'Content-Type: application/json' -H "Idempotency-Key: $KEY_B" --data @"$TMP/bb.json" "$BASE/bookings" > "$TMP/cb.txt" &
wait
CA=$(cat "$TMP/ca.txt"); CB=$(cat "$TMP/cb.txt")
WINNERS=0; LOSERS=0
for c in "$CA" "$CB"; do
  if [ "$c" = "201" ]; then WINNERS=$((WINNERS+1)); fi
  if [ "$c" = "409" ]; then LOSERS=$((LOSERS+1)); fi
done
if [ "$WINNERS" = "1" ] && [ "$LOSERS" = "1" ]; then ok "Concurrent booking of one seat: exactly one succeeded ($CA, $CB)"
else bad "Concurrent booking result was $CA and $CB (expected one 201 and one 409)"; fi

WINNER_JAR=$A_JAR; WINNER_CSRF=$A_CSRF; WINNER_KEY=$KEY_A; WINNER_BODY="$TMP/ba.json"
[ "$CA" != "201" ] && { WINNER_JAR=$B_JAR; WINNER_CSRF=$B_CSRF; WINNER_KEY=$KEY_B; WINNER_BODY="$TMP/bb.json"; }
LOSER_CODE=$(cat "$TMP/rb.json" | python3 -c "import json,sys;d=json.load(sys.stdin);print(d.get('error',{}).get('code',''))" 2>/dev/null)
[ "$CA" != "201" ] && LOSER_CODE=$(python3 -c "import json;d=json.load(open('$TMP/ra.json'));print(d.get('error',{}).get('code',''))" 2>/dev/null)
[ "$LOSER_CODE" = "seat_unavailable" ] && ok "Loser receives seat_unavailable" || bad "Loser error code was '$LOSER_CODE'"

# 4. Idempotency: replaying the winner's key returns the same booking
code=$(curl -s -o "$TMP/replay.json" -w '%{http_code}' -b "$WINNER_JAR" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $WINNER_CSRF" \
  -H 'Content-Type: application/json' -H "Idempotency-Key: $WINNER_KEY" --data @"$WINNER_BODY" "$BASE/bookings")
check "Replay with same key and body returns 200" 200 "$code"

code=$(curl -s -o /dev/null -w '%{http_code}' -b "$WINNER_JAR" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $WINNER_CSRF" \
  -H 'Content-Type: application/json' -H "Idempotency-Key: $WINNER_KEY" \
  -d '{"legs":[{"flight_id":'"$FLIGHT"',"cabin":"economy","leg":"outbound"}],"contact":{"email":"x@example.com","mobile":"9876543210"},"passengers":[{"full_name":"Someone Else","date_of_birth":"1980-01-01"}],"seats":[{"flight_id":'"$FLIGHT"',"passenger_index":0,"seat_number":"'"$SEAT"'"}]}' \
  "$BASE/bookings")
check "Same key with different payload is rejected" 409 "$code"

# 5. Ownership: user B cannot view user A's booking
BOOKING_ID=$(python3 -c "import json;print(json.load(open('$TMP/replay.json'))['data']['id'])" 2>/dev/null)
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$B_JAR" -H "Origin: $ORIGIN" "$BASE/bookings/$BOOKING_ID")
[ "$WINNER_JAR" = "$A_JAR" ] && check "Other user cannot view booking" 404 "$code" || check "Other user cannot view booking" 404 "$code"

# 6. Booking is PENDING_PAYMENT with a hold
STATUS=$(python3 -c "import json;print(json.load(open('$TMP/replay.json'))['data']['status'])" 2>/dev/null)
[ "$STATUS" = "PENDING_PAYMENT" ] && ok "Booking status is PENDING_PAYMENT" || bad "Status was '$STATUS'"

# 7. Release frees the seat
code=$(curl -s -o /dev/null -w '%{http_code}' -X POST -b "$WINNER_JAR" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $WINNER_CSRF" "$BASE/bookings/$BOOKING_ID/release")
check "Release pending booking" 200 "$code"
curl -s "$BASE/flights/$FLIGHT/seats?cabin=economy" | python3 -c "
import json,sys
m=json.load(sys.stdin)
seat=[c for r in m['rows'] for c in r['cells'] if c and c['seat_number']=='$SEAT'][0]
print(seat['status'])" > "$TMP/st2.txt"
[ "$(cat "$TMP/st2.txt")" = "available" ] && ok "Seat is available again after release" || bad "Seat status after release: $(cat "$TMP/st2.txt")"

echo ""; echo "Passed: $PASS  Failed: $FAIL"
[ "$FAIL" -eq 0 ]
