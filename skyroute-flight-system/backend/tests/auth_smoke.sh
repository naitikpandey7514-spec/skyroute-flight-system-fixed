#!/usr/bin/env bash
# End-to-end smoke test for Phase 3 authentication against a running API.
# Usage: BASE_URL=http://localhost:8000 ./tests/auth_smoke.sh
# Requires: curl, python3 (for JSON parsing). Creates one new passenger account per run.
set -u
BASE="${BASE_URL:-http://localhost:8000}/api"
ORIGIN="${TEST_ORIGIN:-http://localhost:5173}"
JAR="$(mktemp)"
trap 'rm -f "$JAR"' EXIT
PASS=0; FAIL=0

json() { python3 -c "import sys,json; d=json.load(sys.stdin); print(eval(sys.argv[1]))" "$1" 2>/dev/null; }
check() { # label, expected_status, actual_status
  if [ "$2" = "$3" ]; then echo "[PASS] $1 (HTTP $3)"; PASS=$((PASS+1));
  else echo "[FAIL] $1 expected HTTP $2 got $3"; FAIL=$((FAIL+1)); fi
}

EMAIL="smoke$(date +%s)$RANDOM@example.com"
PW='Sky-Route-2026x'

# 1. Weak password is rejected
code=$(curl -s -o /tmp/r1.json -w '%{http_code}' -H "Origin: $ORIGIN" -H 'Content-Type: application/json' \
  -d "{\"full_name\":\"Test User\",\"email\":\"$EMAIL\",\"mobile\":\"9876543210\",\"date_of_birth\":\"1990-05-01\",\"password\":\"short\",\"confirm_password\":\"short\",\"accept_terms\":true}" \
  "$BASE/auth/register")
check "Register rejects weak password" 422 "$code"

# 2. Under-18 is rejected
code=$(curl -s -o /dev/null -w '%{http_code}' -H "Origin: $ORIGIN" -H 'Content-Type: application/json' \
  -d "{\"full_name\":\"Young User\",\"email\":\"young$EMAIL\",\"mobile\":\"9876543210\",\"date_of_birth\":\"2015-01-01\",\"password\":\"$PW\",\"confirm_password\":\"$PW\",\"accept_terms\":true}" \
  "$BASE/auth/register")
check "Register rejects under-18 account holder" 422 "$code"

# 3. Valid registration creates a session
code=$(curl -s -c "$JAR" -o /tmp/r3.json -w '%{http_code}' -H "Origin: $ORIGIN" -H 'Content-Type: application/json' \
  -d "{\"full_name\":\"Smoke Tester\",\"email\":\"$EMAIL\",\"mobile\":\"+91 98765 43210\",\"date_of_birth\":\"1990-05-01\",\"password\":\"$PW\",\"confirm_password\":\"$PW\",\"accept_terms\":true}" \
  "$BASE/auth/register")
check "Register succeeds" 201 "$code"
CSRF=$(json "d['data']['csrf_token']" < /tmp/r3.json)

# 4. Duplicate email is rejected
code=$(curl -s -o /dev/null -w '%{http_code}' -H "Origin: $ORIGIN" -H 'Content-Type: application/json' \
  -d "{\"full_name\":\"Smoke Tester\",\"email\":\"$EMAIL\",\"mobile\":\"9876543210\",\"date_of_birth\":\"1990-05-01\",\"password\":\"$PW\",\"confirm_password\":\"$PW\",\"accept_terms\":true}" \
  "$BASE/auth/register")
check "Duplicate email rejected" 409 "$code"

# 5. /me works with the session cookie
code=$(curl -s -b "$JAR" -o /tmp/me.json -w '%{http_code}' -H "Origin: $ORIGIN" "$BASE/auth/me")
check "GET /me with session" 200 "$code"
ROLE=$(json "d['data']['user']['role']" < /tmp/me.json)
[ "$ROLE" = "passenger" ] && { echo "[PASS] New account role is passenger"; PASS=$((PASS+1)); } || { echo "[FAIL] Role was $ROLE"; FAIL=$((FAIL+1)); }

# 6. Profile update requires CSRF token
code=$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' -X PUT -H "Origin: $ORIGIN" -H 'Content-Type: application/json' \
  -d '{"full_name":"Smoke Tester","mobile":"9876543210"}' "$BASE/profile")
check "Profile update without CSRF is blocked" 403 "$code"

code=$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' -X PUT -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF" \
  -H 'Content-Type: application/json' -d '{"full_name":"Smoke Tester","mobile":"9876543210","preferred_cabin":"business"}' "$BASE/profile")
check "Profile update with CSRF succeeds" 200 "$code"

# 7. Cannot escalate role through the profile endpoint
code=$(curl -s -b "$JAR" -o /tmp/esc.json -w '%{http_code}' -X PUT -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF" \
  -H 'Content-Type: application/json' -d '{"full_name":"Smoke Tester","mobile":"9876543210","role":"admin"}' "$BASE/profile")
ROLE2=$(curl -s -b "$JAR" "$BASE/auth/me" | json "d['data']['user']['role']")
[ "$ROLE2" = "passenger" ] && { echo "[PASS] Role escalation attempt ignored"; PASS=$((PASS+1)); } || { echo "[FAIL] Role became $ROLE2"; FAIL=$((FAIL+1)); }

# 8. Wrong password and unknown email return the same response
c1=$(curl -s -o /tmp/w1.json -w '%{http_code}' -H "Origin: $ORIGIN" -H 'Content-Type: application/json' \
  -d "{\"email\":\"$EMAIL\",\"password\":\"Wrong-Pass-1234\"}" "$BASE/auth/login")
c2=$(curl -s -o /tmp/w2.json -w '%{http_code}' -H "Origin: $ORIGIN" -H 'Content-Type: application/json' \
  -d '{"email":"nobody-here@example.com","password":"Wrong-Pass-1234"}' "$BASE/auth/login")
M1=$(json "d['error']['message']" < /tmp/w1.json); M2=$(json "d['error']['message']" < /tmp/w2.json)
if [ "$c1" = "401" ] && [ "$c2" = "401" ] && [ "$M1" = "$M2" ]; then echo "[PASS] Invalid login gives identical response for wrong password and unknown email"; PASS=$((PASS+1));
else echo "[FAIL] Login error responses differ ($c1/$c2)"; FAIL=$((FAIL+1)); fi

# 9. Correct login
code=$(curl -s -c "$JAR" -o /tmp/login.json -w '%{http_code}' -H "Origin: $ORIGIN" -H 'Content-Type: application/json' \
  -d "{\"email\":\"$EMAIL\",\"password\":\"$PW\"}" "$BASE/auth/login")
check "Login with correct password" 200 "$code"
CSRF=$(json "d['data']['csrf_token']" < /tmp/login.json)

# 10. Logout invalidates the session
code=$(curl -s -b "$JAR" -c "$JAR" -o /dev/null -w '%{http_code}' -X POST -H "Origin: $ORIGIN" -H "X-CSRF-Token: $CSRF" "$BASE/auth/logout")
check "Logout" 200 "$code"
code=$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' -H "Origin: $ORIGIN" "$BASE/auth/me")
check "Session rejected after logout" 401 "$code"

# 11. Forgot password responds generically
code=$(curl -s -o /dev/null -w '%{http_code}' -H "Origin: $ORIGIN" -H 'Content-Type: application/json' \
  -d '{"email":"nobody-here@example.com"}' "$BASE/auth/forgot-password")
check "Forgot password returns generic success for unknown email" 200 "$code"

# 12. Cross-origin unsafe request is rejected
code=$(curl -s -o /dev/null -w '%{http_code}' -H "Origin: https://evil.example" -H 'Content-Type: application/json' \
  -d '{"email":"x@example.com","password":"x"}' "$BASE/auth/login")
check "Request from unknown origin is blocked" 403 "$code"

echo ""
echo "Passed: $PASS  Failed: $FAIL"
[ "$FAIL" -eq 0 ]
