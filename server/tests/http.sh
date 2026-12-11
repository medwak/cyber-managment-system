#!/bin/bash
# End-to-end check through the real web pages. Needs: CYBER_CONFIG set, test database installed (owner boss/bosspassword).
# Usage: bash tests/http.sh   (wipes the test data!)
cd "$(dirname "$0")/.."
PORT=8099; B=http://127.0.0.1:$PORT; J=$(mktemp); fail=0
php -S 127.0.0.1:$PORT -t public public/index.php >/tmp/cyber-http.log 2>&1 & SRV=$!
trap 'kill $SRV 2>/dev/null; rm -f $J' EXIT
sleep 1
php -r 'require "src/db.php"; db()->exec("TRUNCATE audit_log, commands, vouchers, payouts, payments, sale_items, sessions, shifts, computers RESTART IDENTITY CASCADE");'
ck() { if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1 (got '$2' want '$3')"; fail=1; fi; }
has() { if echo "$2" | grep -q "$3"; then echo "ok   $1"; else echo "FAIL $1 (missing '$3')"; fail=1; fi; }
token() { curl -s -b $J -c $J "$B/$1" | grep -o 'name="csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//'; }
post() { local t; t=$(token "${1}"); shift; curl -s -b $J -c $J -L -o /dev/null -w '%{http_code}' --data-urlencode "csrf=$t" "$@" "$B/${PAGE:-}"; }
page() { curl -s -b $J -c $J "$B/$1"; }

ck "login page loads" "$(curl -s -o /dev/null -w '%{http_code}' $B/)" 200
ck "form without CSRF token refused" "$(curl -s -o /dev/null -w '%{http_code}' -d action=login -d username=boss -d password=bosspassword $B/)" 403
t=$(token ""); out=$(curl -s -b $J -c $J -L --data-urlencode "csrf=$t" -d action=login -d username=boss -d password=wrong $B/)
has "wrong password rejected" "$out" "Wrong username or password"
t=$(token ""); curl -s -b $J -c $J -L -o /dev/null --data-urlencode "csrf=$t" -d action=login -d username=boss -d password=bosspassword $B/
has "owner logged in" "$(page '')" "Log out"

# every action below goes through a real form post
act() { local t; t=$(token ""); curl -s -b $J -c $J -L --data-urlencode "csrf=$t" "$@" $B/ | grep -o 'class="flash [a-z]*">[^<]*' | sed 's/class="flash //;s/">/: /'; }
has "add computer" "$(act -d action=add_computer -d name='PC 1' -d mac=AA:BB:CC:DD:EE:01 -d ip=10.0.20.11)" "ok: Computer added"
act -d action=add_computer -d name='PC 2' -d mac=AA:BB:CC:DD:EE:02 -d ip=10.0.20.12 >/dev/null
has "bad IP refused" "$(act -d action=add_computer -d name=X -d mac=AA:BB:CC:DD:EE:09 -d ip=nonsense)" "error"
has "duplicate computer refused" "$(act -d action=add_computer -d name='PC 1' -d mac=AA:BB:CC:DD:EE:07 -d ip=10.0.20.99)" "error"
has "selling without a shift refused" "$(act -d action=sell_time -d computer_id=1 -d rate_id=3 -d method=cash)" "Open your shift"
has "open shift" "$(act -d action=open_shift -d float=200)" "ok: Shift opened"
has "sell an hour" "$(act -d action=sell_time -d computer_id=1 -d rate_id=3 -d minutes= -d method=cash)" "ok: Time added"
has "floor shows time left" "$(page '')" "0:59:5\|1:00:00"
has "computer page loads" "$(page '?p=computer&id=1')" "Pause"
has "pause" "$(act -d action=pause -d session_id=1)" "ok: Done"
has "resume" "$(act -d action=resume -d session_id=1)" "ok: Done"
has "start postpaid on PC 2" "$(act -d action=start_postpaid -d computer_id=2 -d rate_id=1)" "ok: Session started"
has "add a print job to PC 2 bill" "$(act -d action=add_item -d session_id=2 -d service_id=1 -d quantity=3)" "ok: Added"
has "bill page shows print" "$(page '?p=bill&id=2')" "Print B/W"
has "overpaying refused" "$(act -d action=pay -d session_id=2 -d amount=9999 -d method=cash)" "more than the balance"
has "stop PC 2" "$(act -d action=stop -d session_id=2)" "ok: Done"
has "pay PC 2 bill" "$(act -d action=pay -d session_id=2 -d amount=35 -d method=cash)" "ok: Payment recorded"
has "sell voucher" "$(act -d action=sell_voucher -d rate_id=2 -d method=cash)" "Voucher code"
has "walk-in print sale" "$(act -d action=walkin -d service_id=2 -d quantity=2 -d method=cash)" "Sale recorded: KSh 60"
has "payout needs a reason" "$(act -d action=payout -d amount=5 -d reason=)" "error"
has "reports load" "$(page '?p=reports')" "Money received"
has "settings load" "$(page '?p=settings')" "Enrolled\|Code:"
has "close shift reports difference" "$(act -d action=close_shift -d counted=100)" "Difference"

# attendants cannot reach owner pages or actions
act -d action=save_user -d username=amina -d password=longpassword1 -d role=attendant >/dev/null
curl -s -b $J -c $J -o /dev/null --data-urlencode "csrf=$(token '')" -d action=logout $B/
t=$(token ""); curl -s -b $J -c $J -L -o /dev/null --data-urlencode "csrf=$t" -d action=login -d username=amina -d password=longpassword1 $B/
has "attendant has no Settings link" "$(page '' | grep -c 'p=settings' | sed 's/^0$/none/')" "none"
has "attendant sent away from settings" "$(page '?p=settings')" "Floor\|PC 1"
has "attendant cannot grant free time" "$(act -d action=free_time -d computer_id=2 -d rate_id=1 -d minutes=60 -d reason=x)" "Only the owner"
has "attendant cannot add prices" "$(act -d action=add_rate -d name=X -d kind=per_minute -d per_minute=1)" "Only the owner"

# agent API
code=$(php -r 'require "src/db.php"; echo one("SELECT enrol_code FROM computers WHERE id=1")["enrol_code"];')
ck "enrol with wrong code" "$(curl -s -o /dev/null -w '%{http_code}' -d '{"code":"WRONG"}' $B/api/agent/register)" 403
tok=$(curl -s -d "{\"code\":\"$code\"}" $B/api/agent/register | php -r 'echo json_decode(stream_get_contents(STDIN))->token;')
ck "token issued (64 hex)" "${#tok}" 64
ck "code cannot be reused" "$(curl -s -o /dev/null -w '%{http_code}' -d "{\"code\":\"$code\"}" $B/api/agent/register)" 403
ck "no token refused" "$(curl -s -o /dev/null -w '%{http_code}' -d '{}' $B/api/agent/heartbeat)" 401
hb=$(curl -s -H "X-Device-Token: $tok" -d '{"boot_id":"b1"}' $B/api/agent/heartbeat)
has "heartbeat returns state" "$hb" '"pc":"PC 1"'
has "paid PC is unlocked" "$hb" '"locked":false'
has "voucher login refuses junk" "$(curl -s -H "X-Device-Token: $tok" -d '{"voucher":"ZZZZZZZZ"}' $B/api/agent/login)" "invalid or already used"
has "topup refused while M-Pesa is off" "$(curl -s -H "X-Device-Token: $tok" -d '{"rate_id":2,"phone":"0712345678"}' $B/api/agent/topup)" "not switched on"
ck "M-Pesa callback closed while off" "$(curl -s -o /dev/null -w '%{http_code}' -d '{}' $B/api/mpesa/callback/anything)" 404
has "security headers set" "$(curl -sI $B/ | tr -d '\r')" "X-Frame-Options: DENY"
echo; [ $fail = 0 ] && echo "HTTP: all passed" || { echo "HTTP: FAILURES"; tail -5 /tmp/cyber-http.log; }
exit $fail
