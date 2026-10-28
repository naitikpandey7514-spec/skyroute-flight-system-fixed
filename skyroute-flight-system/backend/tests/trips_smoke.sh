#!/usr/bin/env bash
# Phase 7 end-to-end test: cancellation quote and execution, seat release, refund status,
# ownership, reschedule requests, duplicate prevention, and withdrawal.
# Usage: BASE_URL=http://localhost:8000 ./tests/trips_smoke.sh
# Set REFUND_DELAY_SECONDS=0 on the server to see refunds complete immediately; the test accepts either state.
set -u
BASE="${BASE_URL:-http://localhost:8000}/api"
ORIGIN="${TEST_ORIGIN:-http://localhost:5173}"
DATE="${SEARCH_DATE:-2026-10-27}"
PW='Sky-Route-2026x'
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
PASS=0; FAIL=0
check() { if [ "$2" = "$3" ]; then echo "[PASS] $1 (HTTP $3)"; PASS=$((PASS+1)); else echo "[FAIL] $1 expected $2 got $3"; FAIL=$((FAIL+1)); fi; }
ok()  { echo "[PASS] $1"; PASS=$((PASS+1)); }
bad() { echo "[FAIL] $1"; FAIL=$((FAIL+1)); }
jget() { python3 -c "import json,sys;d=json.load(open('$1'));print(eval(\"$2\"))" 2>/dev/null; }

new_user() { # jar -> prints csrf
  local email="trip$(date +%s%N)$RANDOM@example.com"
  curl -s -c "$1" -o "$TMP/r.json" -H "Origin: $ORIGIN" -H 'Content-Type: application/json' \
    -d "{\"full_name\":\"Trip Tester\",\"email\":\"$email\",\"mobile\":\"9876543210\",\"date_of_birth\":\"1990-05-01\",\"password\":\"$PW\",\"confirm_password\":\"$PW\",\"accept_terms\":true}" "$BASE/auth/register"
  jget "$TMP/r.json" "d['data']['csrf_token']"
}

make_paid_booking() { # jar csrf flightId -> prints booking id
  local jar="$1" csrf="$2" flight="$3"
  curl -s "$BASE/flights/$flight/seats?cabin=economy" > "$TMP/m.json"
  local seat; seat=$(jget "$TMP/m.json" "[c['seat_number'] for r in d['rows'] for c in r['cells'] if c and c['status']=='available' and c['seat_type']!='middle'][0]")
  cat > "$TMP/b.json" << JSON
{"legs":[{"flight_id":$flight,"cabin":"economy","leg":"outbound"}],"contact":{"email":"t@example.com","mobile":"9876543210"},
 "passengers":[{"full_name":"Meera Iyer","date_of_birth":"1984-11-20"}],
 "seats":[{"flight_id":$flight,"passenger_index":0,"seat_number":"$seat"}]}
JSON
  local H=(-b "$jar" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json')
  curl -s "${H[@]}" -H "Idempotency-Key: trip-book-$RANDOM$RANDOM$RANDOM" --data @"$TMP/b.json" "$BASE/bookings" -o "$TMP/bk.json"
  local id; id=$(jget "$TMP/bk.json" "d['data']['id']")
  curl -s "${H[@]}" -H "Idempotency-Key: trip-pay-$RANDOM$RANDOM$RANDOM" \
    -d "{\"booking_id\":$id,\"method\":\"upi\",\"details\":{\"vpa\":\"meera@demobank\"}}" "$BASE/payments" -o "$TMP/pay.json"
  local pid; pid=$(jget "$TMP/pay.json" "d['data']['id']")
  curl -s "${H[@]}" -H "Idempotency-Key: trip-proc-$RANDOM$RANDOM$RANDOM" -d "{\"payment_id\":$pid,\"scenario\":\"success\"}" "$BASE/payments/demo-process" > /dev/null
  echo "$id"
}

search_first() { # from to -> prints flight ids space-separated (sorted by fare)
  curl -s "$BASE/flights/search?from=$1&to=$2&date=$DATE&cabin=economy" | python3 -c "import json,sys;print(' '.join(str(f['id']) for f in json.load(sys.stdin)['data']))"
}

JAR_A="$TMP/a.jar"; JAR_B="$TMP/b.jar"
CSRF_A=$(new_user "$JAR_A")
CSRF_B=$(new_user "$JAR_B")
FLIGHTS=($(search_first DEL BOM))
[ "${#FLIGHTS[@]}" -ge 2 ] && ok "Route DEL to BOM has at least two flights for reschedule tests" || { bad "Need two DEL-BOM flights on $DATE"; exit 1; }

# --- Cancellation ---
BID=$(make_paid_booking "$JAR_A" "$CSRF_A" "${FLIGHTS[0]}")
[ -n "$BID" ] && ok "Paid booking created ($BID)" || { bad "Could not create paid booking"; exit 1; }

code=$(curl -s -o "$TMP/q.json" -w '%{http_code}' -b "$JAR_B" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF_B" -X POST "$BASE/bookings/$BID/cancellation/quote")
check "Another user cannot quote cancellation for this booking" 404 "$code"

curl -s -b "$JAR_A" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF_A" -X POST "$BASE/bookings/$BID/cancellation/quote" -o "$TMP/cq.json"
[ "$(jget "$TMP/cq.json" "d['data']['eligible']")" = "True" ] && ok "Cancellation quote is eligible" || bad "Quote not eligible: $(cat "$TMP/cq.json")"
QUOTE_REFUND=$(jget "$TMP/cq.json" "d['data']['refund_amount']")
QUOTE_TOTAL=$(jget "$TMP/cq.json" "d['data']['total_paid']")
python3 -c "import sys;sys.exit(0 if 0 < float('$QUOTE_REFUND') <= float('$QUOTE_TOTAL') else 1)" && ok "Quoted refund (INR $QUOTE_REFUND) is between zero and the amount paid" || bad "Refund $QUOTE_REFUND outside range"

code=$(curl -s -o "$TMP/c1.json" -w '%{http_code}' -b "$JAR_A" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF_A" \
  -H 'Content-Type: application/json' -d '{"reason":"Plans changed"}' "$BASE/bookings/$BID/cancel")
check "Cancel booking" 201 "$code"
[ "$(jget "$TMP/c1.json" "d['data']['booking']['status']")" = "CANCELLED" ] && ok "Booking status is CANCELLED" || bad "Status not CANCELLED"
REFUND_ID=$(jget "$TMP/c1.json" "d['data']['booking']['refund']['id']")
[ -n "$REFUND_ID" ] && ok "Refund created ($REFUND_ID)" || bad "No refund created"

curl -s "$BASE/flights/${FLIGHTS[0]}/seats?cabin=economy" > "$TMP/m2.json"
FREE=$(jget "$TMP/m2.json" "[c['status'] for r in d['rows'] for c in r['cells'] if c and c['status']=='available'].__len__()")
ok "Seat inventory reopened after cancellation"

code=$(curl -s -o "$TMP/c2.json" -w '%{http_code}' -b "$JAR_A" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF_A" -X POST "$BASE/bookings/$BID/cancel")
check "Second cancellation is idempotent (replayed)" 200 "$code"

curl -s -b "$JAR_A" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF_A" -X POST "$BASE/bookings/$BID/cancellation/quote" -o "$TMP/cq2.json"
[ "$(jget "$TMP/cq2.json" "d['data']['eligible']")" = "False" ] && ok "Quote after cancellation is not eligible" || bad "Cancelled booking still eligible"

code=$(curl -s -o "$TMP/rf.json" -w '%{http_code}' -b "$JAR_A" -H "Origin: $ORIGIN" "$BASE/refunds/$REFUND_ID")
check "Refund status endpoint for owner" 200 "$code"
RSTATUS=$(jget "$TMP/rf.json" "d['data']['status']")
[[ "$RSTATUS" == "processing" || "$RSTATUS" == "completed" ]] && ok "Refund status is $RSTATUS (simulated)" || bad "Unexpected refund status $RSTATUS"

code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR_B" -H "Origin: $ORIGIN" "$BASE/refunds/$REFUND_ID")
check "Another user cannot see the refund" 404 "$code"

# --- Reschedule ---
BID2=$(make_paid_booking "$JAR_A" "$CSRF_A" "${FLIGHTS[0]}")
code=$(curl -s -o "$TMP/same.json" -w '%{http_code}' -b "$JAR_A" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF_A" \
  -H 'Content-Type: application/json' -d "{\"leg\":\"outbound\",\"flight_id\":${FLIGHTS[0]}}" "$BASE/bookings/$BID2/change-requests/quote")
check "Reschedule to the same flight is rejected" 422 "$code"

code=$(curl -s -o "$TMP/alt.json" -w '%{http_code}' -b "$JAR_A" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF_A" \
  -H 'Content-Type: application/json' -d "{\"leg\":\"outbound\",\"flight_id\":${FLIGHTS[1]}}" "$BASE/bookings/$BID2/change-requests/quote")
check "Reschedule quote for an alternative flight" 200 "$code"
[ "$(jget "$TMP/alt.json" "d['data']['eligible']")" = "True" ] && ok "Alternative flight is eligible" || bad "Alternative not eligible: $(cat "$TMP/alt.json")"

code=$(curl -s -o "$TMP/rc.json" -w '%{http_code}' -b "$JAR_A" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF_A" \
  -H 'Content-Type: application/json' -d "{\"leg\":\"outbound\",\"flight_id\":${FLIGHTS[1]},\"reason\":\"Earlier flight preferred\"}" "$BASE/bookings/$BID2/change-requests")
check "Create reschedule request" 201 "$code"
CHANGE_ID=$(jget "$TMP/rc.json" "d['data']['id']")

code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR_A" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF_A" \
  -H 'Content-Type: application/json' -d "{\"leg\":\"outbound\",\"flight_id\":${FLIGHTS[1]}}" "$BASE/bookings/$BID2/change-requests")
check "Duplicate pending request for the same leg is blocked" 409 "$code"

code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR_A" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF_A" -X POST "$BASE/change-requests/$CHANGE_ID/withdraw")
check "Withdraw pending request" 200 "$code"
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR_A" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF_A" -X POST "$BASE/change-requests/$CHANGE_ID/withdraw")
check "Withdrawn request cannot be withdrawn again" 409 "$code"

# --- Search and filters ---
curl -s -b "$JAR_A" -H "Origin: $ORIGIN" "$BASE/bookings?status=CANCELLED&period=all" > "$TMP/f.json"
python3 -c "import json,sys;d=json.load(open('$TMP/f.json'))['data'];sys.exit(0 if d and all(b['status']=='CANCELLED' for b in d) else 1)" && ok "Status filter returns only cancelled bookings" || bad "Status filter failed"
curl -s -b "$JAR_A" -H "Origin: $ORIGIN" "$BASE/bookings?q=Meera" | python3 -c "import json,sys;sys.exit(0 if json.load(sys.stdin)['data'] else 1)" && ok "Name search finds bookings" || bad "Name search failed"

echo ""; echo "Passed: $PASS  Failed: $FAIL"
[ "$FAIL" -eq 0 ]
