#!/usr/bin/env bash
# Phase 4 smoke test: flight search validation, filters, sorting, and details.
# Usage: BASE_URL=http://localhost:8000 ./tests/flight_search_smoke.sh
# Requires seeded data (php bin/migrate.php --seed). Dates must fall in the demo window (26 Oct to 1 Nov 2026).
set -u
BASE="${BASE_URL:-http://localhost:8000}/api"
DATE="${SEARCH_DATE:-2026-10-27}"
PASS=0; FAIL=0

check() { if [ "$2" = "$3" ]; then echo "[PASS] $1 (HTTP $3)"; PASS=$((PASS+1)); else echo "[FAIL] $1 expected $2 got $3"; FAIL=$((FAIL+1)); fi; }
field() { python3 -c "import sys,json; d=json.load(sys.stdin); print($1)" 2>/dev/null; }

code=$(curl -s -o /tmp/s1.json -w '%{http_code}' "$BASE/flights/search?from=DEL&to=DEL&date=$DATE")
check "Same origin and destination rejected" 422 "$code"

code=$(curl -s -o /tmp/s2.json -w '%{http_code}' "$BASE/flights/search?from=DEL&to=BOM&date=2020-01-01")
check "Past departure date rejected" 422 "$code"

code=$(curl -s -o /tmp/s3.json -w '%{http_code}' "$BASE/flights/search?from=DEL&to=ZZZ&date=$DATE")
check "Unknown airport rejected" 422 "$code"

code=$(curl -s -o /tmp/s4.json -w '%{http_code}' "$BASE/flights/search?from=DEL&to=BOM&date=$DATE&adults=1&infants=2")
check "More infants than adults rejected" 422 "$code"

code=$(curl -s -o /tmp/s5.json -w '%{http_code}' "$BASE/flights/search?from=DEL&to=BOM&date=$DATE&sort=malicious")
check "Unsupported sort value rejected" 422 "$code"

code=$(curl -s -o /tmp/s6.json -w '%{http_code}' "$BASE/flights/search?from=DEL&to=BOM&date=$DATE&cabin=economy")
check "Valid one-way search" 200 "$code"
TOTAL=$(field "d['meta']['total']" < /tmp/s6.json)
[ "${TOTAL:-0}" -ge 1 ] && { echo "[PASS] Search returns at least one flight ($TOTAL)"; PASS=$((PASS+1)); } || { echo "[FAIL] No flights returned"; FAIL=$((FAIL+1)); }
DEMO=$(field "d['meta']['demo']" < /tmp/s6.json)
[ "$DEMO" = "True" ] && { echo "[PASS] Results are labelled demo"; PASS=$((PASS+1)); } || { echo "[FAIL] Demo flag missing"; FAIL=$((FAIL+1)); }

# Sorting by fare must be ascending
SORTED=$(curl -s "$BASE/flights/search?from=DEL&to=BOM&date=$DATE&sort=fare" | field "all(a['fare']['per_adult_total']<=b['fare']['per_adult_total'] for a,b in zip(d['data'],d['data'][1:]))")
[ "$SORTED" = "True" ] && { echo "[PASS] Sort by fare is ascending"; PASS=$((PASS+1)); } || { echo "[FAIL] Fare sort incorrect"; FAIL=$((FAIL+1)); }

# Non-stop filter returns only non-stop flights
NS=$(curl -s "$BASE/flights/search?from=DEL&to=LHR&date=$DATE&stops=nonstop" | field "len(d['data'])")
[ "$NS" = "0" ] && { echo "[PASS] Non-stop filter excludes the 1-stop DEL-LHR flight"; PASS=$((PASS+1)); } || { echo "[FAIL] Non-stop filter returned $NS flights"; FAIL=$((FAIL+1)); }

# Price range filter
PR=$(curl -s "$BASE/flights/search?from=DEL&to=BOM&date=$DATE&max_price=1" | field "len(d['data'])")
[ "$PR" = "0" ] && { echo "[PASS] Price ceiling of Rs 1 returns no flights"; PASS=$((PASS+1)); } || { echo "[FAIL] Price filter failed"; FAIL=$((FAIL+1)); }

# Flight details and fare breakdown
FID=$(field "d['data'][0]['id']" < /tmp/s6.json)
code=$(curl -s -o /tmp/d1.json -w '%{http_code}' "$BASE/flights/$FID?cabin=economy&adults=2&children=1&infants=1")
check "Flight details" 200 "$code"
TOT=$(field "d['fare_breakdown']['total']" < /tmp/d1.json)
ADULT=$(field "d['cabins'][0]['fare']['per_adult_total']" < /tmp/d1.json)
EXPECT=$(python3 -c "import json; d=json.load(open('/tmp/d1.json')); c=[x for x in d['cabins'] if x['cabin_class']=='economy'][0]['fare']; b=round(c['base']*100); t=round(c['taxes']*100); inf=round(b*0.10); print(f\"{(2*(b+t)+(b+t)+inf)/100:.2f}\")")
[ "$(python3 -c "print(f'{float(\"$TOT\"):.2f}')")" = "$EXPECT" ] && { echo "[PASS] Fare total matches server breakdown ($EXPECT)"; PASS=$((PASS+1)); } || { echo "[FAIL] Breakdown total $TOT vs expected $EXPECT"; FAIL=$((FAIL+1)); }

code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/flights/$FID?cabin=first&adults=1")
[ "$code" = "200" ] || [ "$code" = "422" ] && { echo "[PASS] Unavailable cabin handled (HTTP $code)"; PASS=$((PASS+1)); } || { echo "[FAIL] Cabin check returned $code"; FAIL=$((FAIL+1)); }

code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/flights/999999")
check "Unknown flight returns 404" 404 "$code"

code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/flights/abc")
check "Non-numeric flight id rejected" 422 "$code"

echo ""; echo "Passed: $PASS  Failed: $FAIL"
[ "$FAIL" -eq 0 ]
