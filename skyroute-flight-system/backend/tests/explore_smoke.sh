#!/usr/bin/env bash
# Phase 9 end-to-end test: flight status, route distances, nearby airports, destinations, planner, saved plans.
# Usage: BASE_URL=http://localhost:8000 SEARCH_DATE=2026-10-27 ./tests/explore_smoke.sh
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
FUTURE_START=$(python3 -c "import datetime as d;print((d.date.today()+d.timedelta(days=30)).isoformat())")
FUTURE_END=$(python3 -c "import datetime as d;print((d.date.today()+d.timedelta(days=32)).isoformat())")

# 1. Flight status
code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/flight-status/search?q=x")
check "Status search rejects a one-letter query" 422 "$code"
code=$(curl -s -o "$TMP/st.json" -w '%{http_code}' "$BASE/flight-status/search?q=X1%20101&date=$DATE")
check "Status search by flight number" 200 "$code"
FID=$(jget "$TMP/st.json" "d['data'][0]['id'] if d['data'] else ''")
if [ -n "$FID" ]; then
  code=$(curl -s -o "$TMP/fs.json" -w '%{http_code}' "$BASE/flights/$FID/status")
  check "Flight status detail" 200 "$code"
  python3 -c "import json,sys;x=json.load(open('$TMP/fs.json'))['data'];sys.exit(0 if x['data_source'] and x['status_label'] else 1)" && ok "Status includes data source and label" || bad "Status missing fields"
else
  bad "No demo flight found for X1 101 on $DATE"
fi
curl -s "$BASE/flight-status/search?q=DEL-BOM&date=$DATE" | python3 -c "import json,sys;sys.exit(0 if json.load(sys.stdin)['data'] else 1)" && ok "Route search DEL-BOM returns flights" || bad "Route search empty"

# 2. Route distances
curl -s "$BASE/routes/distance?from=DEL&to=BOM" > "$TMP/rd.json"
KM=$(jget "$TMP/rd.json" "d['data']['straight_line_km']")
python3 -c "import sys;sys.exit(0 if 1000 <= int('$KM') <= 1300 else 1)" && ok "DEL to BOM straight-line distance is about 1,150 km ($KM)" || bad "Unexpected distance $KM"
[ "$(jget "$TMP/rd.json" "d['data']['flight_distance']['available']")" = "False" ] && ok "Flown-route distance marked unavailable" || bad "Flown distance wrongly claimed"
code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/routes/distance?from=DEL&to=DEL")
check "Same airport rejected" 422 "$code"
code=$(curl -s -o "$TMP/cmp.json" -w '%{http_code}' "$BASE/routes/compare?from=DEL&to=DXB,BOM,BLR")
check "Compare several destinations" 200 "$code"
python3 -c "import json,sys;d=json.load(open('$TMP/cmp.json'))['data'];k=[x['straight_line_km'] for x in d];sys.exit(0 if k==sorted(k) and len(k)==3 else 1)" && ok "Comparison sorted nearest first" || bad "Comparison order wrong"
code=$(curl -s -o "$TMP/near.json" -w '%{http_code}' "$BASE/airports/DEL/nearby?radius=300")
check "Nearby airports" 200 "$code"

# 3. Destinations
curl -s "$BASE/destinations" > "$TMP/dl.json"
COUNT=$(jget "$TMP/dl.json" "len(d['data'])")
[ "${COUNT:-0}" -ge 15 ] && ok "Destination catalogue has $COUNT entries" || bad "Only $COUNT destinations"
code=$(curl -s -o "$TMP/goa.json" -w '%{http_code}' "$BASE/destinations/goa")
check "Destination detail" 200 "$code"
[ "$(jget "$TMP/goa.json" "len(d['data']['attractions'])")" -ge 3 ] && ok "Goa lists attractions" || bad "Goa attractions missing"
code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/destinations/atlantis")
check "Unknown destination returns 404" 404 "$code"

# 4. Planner validation and preview
code=$(curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' -H "Origin: $ORIGIN" -d '{"destination":"goa","start_date":"2020-01-01","end_date":"2020-01-03","travellers":1,"budget_band":"mid","interests":[]}' "$BASE/trip-plans/preview")
check "Planner rejects past start date" 422 "$code"
code=$(curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' -H "Origin: $ORIGIN" -d "{\"destination\":\"goa\",\"start_date\":\"$FUTURE_START\",\"end_date\":\"$FUTURE_START\",\"travellers\":1,\"budget_band\":\"mid\",\"interests\":[\"nonsense\"]}" "$BASE/trip-plans/preview")
check "Planner rejects unknown interest" 422 "$code"
code=$(curl -s -o "$TMP/prev.json" -w '%{http_code}' -H 'Content-Type: application/json' -H "Origin: $ORIGIN" -d "{\"destination\":\"goa\",\"start_date\":\"$FUTURE_START\",\"end_date\":\"$FUTURE_END\",\"travellers\":2,\"budget_band\":\"mid\",\"interests\":[\"beaches\",\"heritage\"]}" "$BASE/trip-plans/preview")
check "Planner preview" 200 "$code"
[ "$(jget "$TMP/prev.json" "len(d['data']['itinerary'])")" = "3" ] && ok "Three-day itinerary generated" || bad "Itinerary length wrong"
python3 -c "import json,sys;e=json.load(open('$TMP/prev.json'))['data']['estimate'];sys.exit(0 if e['total']['max']>=e['total']['min']>0 else 1)" && ok "Budget estimate range is consistent" || bad "Estimate invalid"

# 5. Saved plans need login
code=$(curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' -H "Origin: $ORIGIN" -d "{\"destination\":\"goa\",\"start_date\":\"$FUTURE_START\",\"end_date\":\"$FUTURE_END\",\"travellers\":2,\"budget_band\":\"mid\",\"interests\":[]}" "$BASE/trip-plans")
check "Saving a plan requires login" 401 "$code"

JAR="$TMP/j"
curl -s -c "$JAR" -o "$TMP/r.json" -H "Origin: $ORIGIN" -H 'Content-Type: application/json' \
  -d "{\"full_name\":\"Plan Tester\",\"email\":\"plan$(date +%s%N)@example.com\",\"mobile\":\"9876543210\",\"date_of_birth\":\"1990-05-01\",\"password\":\"$PW\",\"confirm_password\":\"$PW\",\"accept_terms\":true}" "$BASE/auth/register"
CSRF=$(jget "$TMP/r.json" "d['data']['csrf_token']")
code=$(curl -s -o "$TMP/save.json" -w '%{http_code}' -b "$JAR" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF" -H 'Content-Type: application/json' -d "{\"destination\":\"jaipur\",\"start_date\":\"$FUTURE_START\",\"end_date\":\"$FUTURE_END\",\"travellers\":2,\"budget_band\":\"budget\",\"interests\":[\"heritage\"],\"title\":\"Pink City test\"}" "$BASE/trip-plans")
check "Save plan when signed in" 201 "$code"
PID=$(jget "$TMP/save.json" "d['data']['id']")
curl -s -b "$JAR" "$BASE/trip-plans" | python3 -c "import json,sys;d=json.load(sys.stdin)['data'];sys.exit(0 if any(p['title']=='Pink City test' for p in d) else 1)" && ok "Saved plan appears in list" || bad "Saved plan missing"
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF" -X DELETE "$BASE/trip-plans/$PID")
check "Delete own plan" 200 "$code"
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" "$BASE/trip-plans/$PID")
check "Deleted plan no longer found" 404 "$code"

# 6. Admin destination creation is staff-only
code=$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF" -H 'Content-Type: application/json' -X POST "$BASE/admin/destinations" -d '{}')
check "Passenger cannot publish destinations" 403 "$code"

echo ""; echo "Passed: $PASS  Failed: $FAIL"
[ "$FAIL" -eq 0 ]
