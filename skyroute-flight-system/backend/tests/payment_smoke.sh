#!/usr/bin/env bash
# Phase 6 end-to-end test: demo payments, idempotency, scenarios, confirmation, PDFs, verification, notifications.
# Usage: BASE_URL=http://localhost:8000 ./tests/payment_smoke.sh
# Requires seeded data, APP_KEY (32+ characters) set on the server, and the demo date window (26 Oct to 1 Nov 2026).
set -u
BASE="${BASE_URL:-http://localhost:8000}/api"
ORIGIN="${TEST_ORIGIN:-http://localhost:5173}"
DATE="${SEARCH_DATE:-2026-10-27}"
PW='Sky-Route-2026x'
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
JAR="$TMP/jar"; PASS=0; FAIL=0
check() { if [ "$2" = "$3" ]; then echo "[PASS] $1 (HTTP $3)"; PASS=$((PASS+1)); else echo "[FAIL] $1 expected $2 got $3"; FAIL=$((FAIL+1)); fi; }
ok()    { echo "[PASS] $1"; PASS=$((PASS+1)); }
bad()   { echo "[FAIL] $1"; FAIL=$((FAIL+1)); }
jget()  { python3 -c "import json,sys;d=json.load(open('$1'));print(eval(\"$2\"))" 2>/dev/null; }
key()   { echo "pay-$1-$(date +%s%N)-$RANDOM"; }

EMAIL="pay$(date +%s)$RANDOM@example.com"
curl -s -c "$JAR" -o "$TMP/reg.json" -H "Origin: $ORIGIN" -H 'Content-Type: application/json' \
  -d "{\"full_name\":\"Payment Tester\",\"email\":\"$EMAIL\",\"mobile\":\"9876543210\",\"date_of_birth\":\"1990-05-01\",\"password\":\"$PW\",\"confirm_password\":\"$PW\",\"accept_terms\":true}" "$BASE/auth/register"
CSRF=$(jget "$TMP/reg.json" "d['data']['csrf_token']")
H=(-b "$JAR" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF" -H 'Content-Type: application/json')

# Build a booking to pay for
curl -s "$BASE/flights/search?from=DEL&to=BOM&date=$DATE&cabin=economy" > "$TMP/s.json"
FLIGHT=$(jget "$TMP/s.json" "d['data'][0]['id']")
curl -s "$BASE/flights/$FLIGHT/seats?cabin=economy" > "$TMP/m.json"
SEAT=$(jget "$TMP/m.json" "[c['seat_number'] for r in d['rows'] for c in r['cells'] if c and c['status']=='available' and c['seat_type']!='middle'][0]")
cat > "$TMP/book.json" << JSON
{"legs":[{"flight_id":$FLIGHT,"cabin":"economy","leg":"outbound"}],
 "contact":{"email":"$EMAIL","mobile":"9876543210"},
 "passengers":[{"full_name":"Asha Verma","date_of_birth":"1985-07-09"},{"full_name":"Rohan Verma","date_of_birth":"2016-02-02"}],
 "seats":[{"flight_id":$FLIGHT,"passenger_index":0,"seat_number":"$SEAT"}]}
JSON
# Second passenger is a child who also needs a seat; pick a second available seat
SEAT2=$(jget "$TMP/m.json" "[c['seat_number'] for r in d['rows'] for c in r['cells'] if c and c['status']=='available' and c['seat_type']!='middle' and c['seat_number']!='$SEAT'][0]")
python3 - "$TMP/book.json" "$FLIGHT" "$SEAT2" << 'PY'
import json,sys
p=sys.argv[1]; d=json.load(open(p))
d['seats'].append({"flight_id":int(sys.argv[2]),"passenger_index":1,"seat_number":sys.argv[3]})
json.dump(d,open(p,'w'))
PY
curl -s "${H[@]}" -H "Idempotency-Key: $(key book)" --data @"$TMP/book.json" "$BASE/bookings" -o "$TMP/b.json"
BID=$(jget "$TMP/b.json" "d['data']['id']")
[ -n "$BID" ] && ok "Booking created ($BID)" || { bad "Booking creation failed"; cat "$TMP/b.json"; exit 1; }

# 1. Validation
code=$(curl -s -o "$TMP/v.json" -w '%{http_code}' "${H[@]}" -H "Idempotency-Key: $(key v1)" \
  -d "{\"booking_id\":$BID,\"method\":\"debit_card\",\"details\":{\"card_name\":\"Asha Verma\",\"card_number\":\"4111111111111112\",\"card_expiry\":\"12/30\"}}" "$BASE/payments")
check "Invalid card number (Luhn) rejected" 422 "$code"

code=$(curl -s -o /dev/null -w '%{http_code}' "${H[@]}" -H "Idempotency-Key: $(key v2)" \
  -d "{\"booking_id\":$BID,\"method\":\"upi\",\"details\":{\"vpa\":\"not-a-upi\"}}" "$BASE/payments")
check "Invalid UPI ID rejected" 422 "$code"

# 2. Create a UPI payment, then replay the same key
K1=$(key upi)
code=$(curl -s -o "$TMP/p1.json" -w '%{http_code}' "${H[@]}" -H "Idempotency-Key: $K1" \
  -d "{\"booking_id\":$BID,\"method\":\"upi\",\"details\":{\"vpa\":\"asha.verma@demobank\"}}" "$BASE/payments")
check "Create UPI payment" 201 "$code"
P1=$(jget "$TMP/p1.json" "d['data']['id']")
MASK=$(jget "$TMP/p1.json" "d['data']['masked_instrument']")
[ "$MASK" = "a***@demobank" ] && ok "UPI ID is masked in storage response" || bad "Mask was '$MASK'"

code=$(curl -s -o /dev/null -w '%{http_code}' "${H[@]}" -H "Idempotency-Key: $K1" \
  -d "{\"booking_id\":$BID,\"method\":\"upi\",\"details\":{\"vpa\":\"asha.verma@demobank\"}}" "$BASE/payments")
check "Replay of the same payment request returns 200" 200 "$code"

# 3. Failed scenario does not confirm the booking
code=$(curl -s -o "$TMP/f.json" -w '%{http_code}' "${H[@]}" -H "Idempotency-Key: $(key proc1)" \
  -d "{\"payment_id\":$P1,\"scenario\":\"failed\"}" "$BASE/payments/demo-process")
check "Process failed scenario" 200 "$code"
[ "$(jget "$TMP/f.json" "d['payment']['status']")" = "failed" ] && ok "Payment status is failed" || bad "Status not failed"
curl -s "${H[@]}" "$BASE/bookings/$BID" -o "$TMP/bk.json"
[ "$(jget "$TMP/bk.json" "d['data']['status']")" = "PENDING_PAYMENT" ] && ok "Failed payment leaves booking awaiting payment" || bad "Booking changed after failed payment"

# 4. Cancelled scenario
P2=$(curl -s "${H[@]}" -H "Idempotency-Key: $(key p2)" -d "{\"booking_id\":$BID,\"method\":\"net_banking\",\"details\":{\"bank\":\"demo_bank_b\"}}" "$BASE/payments" | jget "/dev/stdin" "d['data']['id']" 2>/dev/null)
curl -s "${H[@]}" -H "Idempotency-Key: $(key proc2)" -d "{\"payment_id\":$P2,\"scenario\":\"cancelled\"}" "$BASE/payments/demo-process" > "$TMP/c.json"
[ "$(jget "$TMP/c.json" "d['data']['payment']['status']")" = "cancelled" ] && ok "Cancelled scenario recorded" || bad "Cancel scenario failed"

# 5. Successful scenario confirms, books seats, issues tickets
P3=$(curl -s "${H[@]}" -H "Idempotency-Key: $(key p3)" -d "{\"booking_id\":$BID,\"method\":\"wallet\",\"details\":{\"wallet\":\"demo_wallet_a\"}}" "$BASE/payments" | jget "/dev/stdin" "d['data']['id']" 2>/dev/null)
curl -s "${H[@]}" -H "Idempotency-Key: $(key proc3)" -d "{\"payment_id\":$P3,\"scenario\":\"success\"}" "$BASE/payments/demo-process" > "$TMP/s3.json"
[ "$(jget "$TMP/s3.json" "d['data']['payment']['status']")" = "succeeded" ] && ok "Successful scenario succeeds" || bad "Success scenario failed"
curl -s "${H[@]}" "$BASE/bookings/$BID" -o "$TMP/bk2.json"
[ "$(jget "$TMP/bk2.json" "d['data']['status']")" = "CONFIRMED" ] && ok "Booking is CONFIRMED" || bad "Booking not confirmed"
TICKET=$(jget "$TMP/bk2.json" "d['data']['passengers'][0]['ticket_number']")
[[ "$TICKET" == DEMO* ]] && ok "Ticket number issued and marked DEMO ($TICKET)" || bad "No demo ticket number"

# 6. Idempotent processing and no second confirmation
curl -s "${H[@]}" -H "Idempotency-Key: $(key proc3b)" -d "{\"payment_id\":$P3,\"scenario\":\"failed\"}" "$BASE/payments/demo-process" > "$TMP/s3b.json"
[ "$(jget "$TMP/s3b.json" "d['data']['payment']['status']")" = "succeeded" ] && ok "Processing a succeeded payment again does not change it" || bad "Terminal state was changed"
code=$(curl -s -o /dev/null -w '%{http_code}' "${H[@]}" -H "Idempotency-Key: $(key again)" \
  -d "{\"booking_id\":$BID,\"method\":\"upi\",\"details\":{\"vpa\":\"asha.verma@demobank\"}}" "$BASE/payments")
check "Second payment for a paid booking is rejected" 409 "$code"

# 7. Seat status after payment: booked
curl -s "$BASE/flights/$FLIGHT/seats?cabin=economy" > "$TMP/m2.json"
STATE=$(jget "$TMP/m2.json" "[c['status'] for r in d['rows'] for c in r['cells'] if c and c['seat_number']=='$SEAT'][0]")
[ "$STATE" = "booked" ] && ok "Seat $SEAT shows as booked" || bad "Seat state after payment: $STATE"

# 8. PDFs are real PDFs
curl -s -b "$JAR" -H "Origin: $ORIGIN" -D "$TMP/th.txt" -o "$TMP/ticket.pdf" "$BASE/bookings/$BID/ticket"
grep -qi 'content-type: application/pdf' "$TMP/th.txt" && ok "E-ticket served as application/pdf" || bad "E-ticket content type wrong"
head -c 5 "$TMP/ticket.pdf" | grep -q '%PDF-' && ok "E-ticket begins with %PDF-" || bad "E-ticket is not a PDF"
tail -c 6 "$TMP/ticket.pdf" | grep -q '%%EOF' && ok "E-ticket ends with %%EOF" || bad "E-ticket missing EOF"
curl -s -b "$JAR" -H "Origin: $ORIGIN" -o "$TMP/receipt.pdf" "$BASE/bookings/$BID/receipt"
head -c 5 "$TMP/receipt.pdf" | grep -q '%PDF-' && ok "Receipt is a PDF" || bad "Receipt is not a PDF"
python3 - "$TMP/ticket.pdf" << 'PY' && ok "PDF cross-reference table matches object offsets" || bad "PDF xref offsets are wrong"
import re,sys
data=open(sys.argv[1],'rb').read()
sx=int(re.search(rb'startxref\s+(\d+)',data).group(1))
assert data[sx:sx+4]==b'xref', 'startxref does not point at xref'
entries=re.findall(rb'(\d{10}) 00000 n',data[sx:])
for i,e in enumerate(entries[:20], start=1):
    off=int(e)
    assert re.match(rb'%d 0 obj'%i, data[off:off+len(str(i))+7]), f'object {i} offset wrong'
PY
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" -H "Origin: $ORIGIN" "$BASE/bookings/999999/ticket")
check "Ticket for unknown booking returns 404" 404 "$code"

# 9. Public verification
CODE=$(jget "$TMP/bk2.json" "d['data']['verification']['code']")
REF=$(jget "$TMP/bk2.json" "d['data']['reference']")
curl -s "$BASE/verify/$REF/$CODE" -o "$TMP/v1.json"
[ "$(jget "$TMP/v1.json" "d['data']['valid']")" = "True" ] && ok "Valid code verifies the booking" || bad "Valid code failed to verify"
curl -s "$BASE/verify/$REF/000000000000000000000000" -o "$TMP/v2.json"
[ "$(jget "$TMP/v2.json" "d['data']['valid']")" = "False" ] && ok "Wrong code does not verify" || bad "Wrong code verified"
curl -s "$BASE/verify/$REF/$CODE" | grep -q 'Asha V' && ok "Verification shows masked name only" || bad "Name masking check"
curl -s "$BASE/verify/$REF/$CODE" | grep -q '1985-07-09' && bad "Verification leaked date of birth" || ok "Verification does not expose date of birth"

# 10. Notifications
curl -s -b "$JAR" -H "Origin: $ORIGIN" "$BASE/notifications" > "$TMP/n.json"
python3 -c "import json,sys;d=json.load(open('$TMP/n.json'))['data'];sys.exit(0 if any(n['type']=='booking_confirmed' for n in d) else 1)" && ok "Confirmation notification created" || bad "No confirmation notification"

echo ""; echo "Passed: $PASS  Failed: $FAIL"
[ "$FAIL" -eq 0 ]
