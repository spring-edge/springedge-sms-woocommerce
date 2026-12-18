#!/usr/bin/env bash
# Scripted scenarios against the running rig (after ./setup.sh). Prints PASS/FAIL per check.
cd "$(dirname "$0")"
SITE=http://localhost:${WP_PORT:-8089}
MOCK=http://localhost:4011
PASS=0; FAIL=0
wp() { docker compose run --rm -T cli wp "$@" 2>&1 | grep -v -E '^ Container'; }
mock() { curl -s "$MOCK/$1"; }
check() { # name, condition-exit-code
  if [ "$2" = 0 ]; then echo "PASS  $1"; PASS=$((PASS+1)); else echo "FAIL  $1"; FAIL=$((FAIL+1)); fi
}
has() { grep -q -- "$2" <<<"$1"; }
# wp() pipes through grep, so its exit status is useless: test for the login in the user list instead.
ensure_user() { wp user list --field=user_login | grep -qx "$1" || wp user create "$1" "$1@example.test" --role="$2" --user_pass="$3" >/dev/null; }
sends() { mock __log | grep -c '"path":"/api/web/send"'; }
last_send() { mock __log | grep '"path":"/api/web/send"' | tail -1; }
asrun() { wp action-scheduler run >/dev/null; }
lastotp() { mock __log | grep '"path":"/api/web/send"' | tail -1 | sed -E 's/.*"message":"([0-9]{6}) is your OTP.*/\1/'; }
J=$(mktemp -d); trap 'rm -rf "$J"' EXIT

echo "== setup"
wp option update springedge_sms_service_url http://mock:4011 >/dev/null
wp option update springedge_sms_api_key test-key >/dev/null
wp option update springedge_sms_sender_id SPREDG >/dev/null
wp option update springedge_sms_admin_phone 9000000001 >/dev/null
for k in processing on_hold completed cancelled refunded failed shipped admin_new_order; do wp option delete springedge_sms_${k}_enabled >/dev/null; done
wp option update springedge_test_otp_ttl 0 >/dev/null; wp option update springedge_test_otp_cooldown 0 >/dev/null
wp option update springedge_sms_otp_cod_enabled yes >/dev/null
wp option update springedge_sms_otp_login_enabled yes >/dev/null  # stale option from 0.2.0 must do nothing
wp db query "TRUNCATE wp_springedge_sms_log" >/dev/null
mock __reset >/dev/null

echo "== T0 admin login, settings tabs render"
curl -s -c $J/admin -o /dev/null -d 'log=admin&pwd=admin&wp-submit=Log+In&redirect_to=/wp-admin/' -b 'wordpress_test_cookie=WP%20Cookie%20check' $SITE/wp-login.php
for sec in "" "&section=orders" "&section=otp" "&section=log"; do
  curl -s -b $J/admin "$SITE/wp-admin/admin.php?page=wc-settings&tab=springedge_sms$sec" > $J/page.html
  case "$sec" in
    "") has "$(cat $J/page.html)" "Get a free test account" ; check "connection tab shows signup link" $?
        has "$(cat $J/page.html)" "springedge.com/signup" ; check "signup link target is /signup" $?
        has "$(cat $J/page.html)" "springedge-sms-test" ; check "connection tab has Send test SMS button" $?
        ! has "$(cat $J/page.html)" "Service URL" ; check "no required Service URL field any more" $?
        has "$(cat $J/page.html)" "springedge-sms-load-headers" ; check "connection tab has Load headers button" $?
        has "$(cat $J/page.html)" "Advanced: address override" ; check "address override is an optional advanced field" $? ;;
    *orders) has "$(cat $J/page.html)" "Order shipped" ; check "orders tab lists shipped event" $?
             has "$(cat $J/page.html)" "springedge_sms_processing_message" ; check "orders tab has message field" $?
             has "$(cat $J/page.html)" "springedge-sms-picker" ; check "orders tab has the template picker" $?
             has "$(cat $J/page.html)" "springedge-sms-load-templates" ; check "orders tab has Load templates button" $? ;;
    *otp) has "$(cat $J/page.html)" "springedge_sms_otp_cod_enabled" ; check "otp tab renders" $?
          has "$(cat $J/page.html)" 'name="springedge_sms_otp_template"' ; check "otp tab has the template picker" $? ;;
    *log) has "$(cat $J/page.html)" "springedge-sms-log" ; check "log tab renders" $?
          has "$(cat $J/page.html)" "springedge-sms-refresh-status" ; check "log tab has Refresh status button" $? ;;
  esac
done

echo "== T0b fixed base URL"
wp option delete springedge_sms_service_url >/dev/null
R=$(wp eval 'echo Springedge_Sms_Api::base_url();'); echo "base: $R"; [ "$R" = "https://web.springedge.com" ]; check "empty override uses https://web.springedge.com" $?
R=$(wp eval '$r=Springedge_Sms_Api::balance(); echo $r["error"];'); echo "$R"; has "$R" 'web.springedge.com'; check "default call targets web.springedge.com (blocked by the test env, never real)" $?
wp option update springedge_sms_service_url http://mock:4011 >/dev/null

echo "== T1 test SMS + balance (admin AJAX)"
curl -s -b $J/admin "$SITE/wp-admin/admin.php?page=wc-settings&tab=springedge_sms" > $J/page.html
jsnonce() { grep -o "$2 = {[^}]*}" "$1" | grep -o '"nonce":"[a-z0-9]*"' | head -1 | cut -d'"' -f4; }
NONCE=$(jsnonce $J/page.html springedgeSmsAdmin)
R=$(curl -s -b $J/admin -d "action=springedge_sms_balance&nonce=$NONCE" $SITE/wp-admin/admin-ajax.php)
echo "balance response: $R"; has "$R" '"balance":"1000"'; check "balance shown from mock (Credits)" $?
R=$(curl -s -b $J/admin -d "action=springedge_sms_test_sms&nonce=$NONCE&phone=9876543210&message=Hello+test" $SITE/wp-admin/admin-ajax.php)
echo "test sms response: $R"; has "$R" '"success":true'; check "test SMS accepted" $?
L=$(last_send); echo "mock saw: $L"
has "$L" '"to":"919876543210"'; check "phone normalised with country code 91" $?
has "$L" '"sender":"SPREDG"'; check "sender sent" $?
has "$L" '"path":"/api/web/send"'; check "send endpoint is /api/web/send" $?
has "$L" '"method":"POST"'; check "send is a form POST" $?
has "$L" '"format":"json"'; check "format=json sent" $?
has "$L" 'callbackurl'; check "callbackurl sent" $?
! has "$L" 'entityid' && ! has "$L" 'templateid'; check "no entityid/templateid params" $?
! has "$L" '"unicode"'; check "plain text: no unicode param" $?
R=$(curl -s -b $J/admin -d "action=springedge_sms_test_sms&nonce=bad&phone=9876543210" $SITE/wp-admin/admin-ajax.php); has "$R" '^-1\|-1'; check "bad nonce rejected" $?
ensure_user sub subscriber sub
curl -s -c $J/sub -o /dev/null -d 'log=sub&pwd=sub&wp-submit=Log+In' -b 'wordpress_test_cookie=WP%20Cookie%20check' $SITE/wp-login.php
R=$(curl -s -b $J/sub -d "action=springedge_sms_test_sms&nonce=$NONCE&phone=9876543210" $SITE/wp-admin/admin-ajax.php); echo "subscriber: $R"
! has "$R" '"success":true'; check "subscriber cannot send test SMS" $?
R=$(curl -s -b $J/admin -d "action=springedge_sms_balance&nonce=$NONCE" $SITE/wp-admin/admin-ajax.php); mock __log | grep -q '"path":"/api/status/credit".*"method":"POST"\|"method":"POST".*"path":"/api/status/credit"'; check "balance is a POST to /api/status/credit" $?
wp option update springedge_sms_api_key wrong-key >/dev/null
R=$(curl -s -b $J/admin -d "action=springedge_sms_test_sms&nonce=$NONCE&phone=9876543210" $SITE/wp-admin/admin-ajax.php); echo "bad key: $R"
has "$R" 'Invalid API Key'; check "API error (HTTP 200 JSON error object) surfaced to admin" $?
wp option update springedge_sms_api_key test-key >/dev/null
R=$(curl -s -b $J/admin -d "action=springedge_sms_test_sms&nonce=$NONCE&phone=9876543210" $SITE/wp-admin/admin-ajax.php); echo "after bad key: $R"
has "$R" 'Sending is paused'; check "account-level error pauses sending" $?
wp eval 'Springedge_Sms_Api::resume();'
R=$(curl -s -b $J/admin -d "action=springedge_sms_test_sms&nonce=$NONCE&phone=9876543210" $SITE/wp-admin/admin-ajax.php); has "$R" '"success":true'; check "sending resumes after the pause is lifted" $?

echo "== T2 order status SMS"
wp option update springedge_sms_processing_enabled yes >/dev/null
wp option update springedge_sms_shipped_enabled yes >/dev/null
wp option update springedge_sms_admin_new_order_enabled yes >/dev/null
wp option update springedge_sms_completed_enabled yes >/dev/null
wp option update springedge_sms_completed_message 'नमस्ते {customer_name}, order #{order_id} {order_status}. {site_name}' >/dev/null
wp option update springedge_sms_cancelled_enabled yes >/dev/null
wp option update springedge_sms_cancelled_message 'FAILME {order_id}' >/dev/null
asrun; mock __reset >/dev/null
OUT=$(wp eval '
  $o = wc_create_order(); $o->set_billing_first_name("Asha"); $o->set_billing_last_name("Rao"); $o->set_billing_phone("98765 43210");
  $o->set_payment_method("bacs"); $o->set_total(1299); $o->update_meta_data("_tracking_url","https://track.example/abc"); $o->save();
  do_action("woocommerce_checkout_order_processed", $o->get_id(), array(), $o);
  $o->set_status("processing"); $o->save();
  echo "ORDER=".$o->get_id()."\n";
  echo "pending AS actions: ".count(as_get_scheduled_actions(array("group"=>"springedge-sms","status"=>"pending"),"ids"))."\n";')
echo "$OUT"; ID=$(grep ORDER= <<<"$OUT" | cut -d= -f2)
echo "sends before queue run (must be 0, checkout not blocked): $(sends)"; check "no inline send at order time" $([ "$(sends)" = 0 ] && echo 0 || echo 1)
asrun; echo "sends after queue run: $(sends)"; check "2 SMS sent (customer processing + admin alert)" $([ "$(sends)" = 2 ] && echo 0 || echo 1)
mock __log | grep '"path":"/api/web/send"' | cut -c1-400
mock __log | grep '"path":"/api/web/send"' | grep -q '"to":"919000000001"'; check "admin alert went to admin phone" $?
mock __log | grep '"path":"/api/web/send"' | grep -q 'is now Processing. Total INR 1299.00'; check "placeholders substituted (name/id/status/total)" $?
wp eval '$o=wc_get_order('"$ID"'); $o->set_status("on-hold"); $o->save(); $o->set_status("processing"); $o->save();'; asrun
check "re-entering processing does not double send" $([ "$(sends)" = 2 ] && echo 0 || echo 1)
wp eval '$o=wc_get_order('"$ID"'); $o->set_status("completed"); $o->save();'; asrun
L=$(last_send); has "$L" '"unicode":"1"'; check "Devanagari message sent with unicode=1" $?
wp eval '$o=wc_get_order('"$ID"'); $o->set_status("shipped"); $o->save();' >/dev/null 2>&1
wp eval 'register_post_status("wc-shipped",array("label"=>"Shipped")); $o=wc_get_order('"$ID"'); do_action("woocommerce_order_status_changed",$o->get_id(),"completed","shipped",$o);'; asrun
L=$(last_send); has "$L" 'track.example/abc'; check "shipped SMS carries {tracking_url}" $?
wp eval '$o=wc_get_order('"$ID"'); $o->set_status("cancelled"); $o->save();'; asrun
N=$(wp eval 'foreach(wc_get_order_notes(array("order_id"=>'"$ID"')) as $n) echo $n->content."\n"; echo "META=".wc_get_order('"$ID"')->get_meta("_springedge_sms_sent_cancelled");')
echo "$N"; has "$N" 'SMS (cancelled).*failed'; check "failed send recorded in order note" $?
has "$N" 'META=$'; check "failed send releases the sent flag (no stuck state)" $?
echo "-- log table"; wp db query "SELECT id,phone,event,order_id,status,message_id FROM wp_springedge_sms_log ORDER BY id" 
wp db query "SELECT COUNT(*) AS c FROM wp_springedge_sms_log WHERE response LIKE '%FAILME%'" | grep -q . ; 

echo "== T3 COD OTP at classic checkout"
wp option update springedge_sms_processing_enabled no >/dev/null; wp option update springedge_sms_admin_new_order_enabled no >/dev/null
CK=$J/shop
. .fixtures.env
checkout_page() { curl -s -b $CK -c $CK "$SITE/?page_id=$CLASSIC_PAGE_ID" ; }
curl -s -b $CK -c $CK -o /dev/null "$SITE/?add-to-cart=$PRODUCT_ID"
checkout_page > $J/co.html
ONONCE=$(jsnonce $J/co.html springedgeSmsOtp)
PNONCE=$(grep -o 'name="woocommerce-process-checkout-nonce" value="[a-z0-9]*"' $J/co.html | head -1 | sed -E 's/.*value="([a-z0-9]+)"/\1/')
has "$(cat $J/co.html)" 'id="springedge-sms-cod"'; check "COD OTP box rendered on classic checkout" $?
has "$(cat $J/co.html)" 'springedgeSmsOtp'; check "OTP script localised on checkout" $?
place() { # phone
  curl -s -b $CK -c $CK "$SITE/?wc-ajax=checkout" \
   --data-urlencode "billing_first_name=Asha" --data-urlencode "billing_last_name=Rao" --data-urlencode "billing_country=IN" \
   --data-urlencode "billing_address_1=1 Road" --data-urlencode "billing_city=Delhi" --data-urlencode "billing_state=DL" \
   --data-urlencode "billing_postcode=110001" --data-urlencode "billing_phone=$1" --data-urlencode "billing_email=asha@example.test" \
   --data-urlencode "payment_method=cod" --data-urlencode "terms=1" --data-urlencode "woocommerce-process-checkout-nonce=$PNONCE" --data-urlencode "_wp_http_referer=/"
}
otpsend() { curl -s -b $CK -c $CK -d "action=springedge_sms_otp_send&context=cod&nonce=$ONONCE&phone=$1" $SITE/wp-admin/admin-ajax.php; }
otpverify() { curl -s -b $CK -c $CK -d "action=springedge_sms_otp_verify&context=cod&nonce=$ONONCE&phone=$1&code=$2" $SITE/wp-admin/admin-ajax.php; }
PH="98765 43210"
R=$(place "$PH"); echo "place COD without verifying: $(echo "$R" | cut -c1-200)"
has "$R" 'verify your phone'; check "COD order blocked until OTP verified" $?
mock __reset >/dev/null
R=$(otpsend "$PH"); echo "send: $R"; has "$R" '"success":true'; check "OTP sent" $?
OTP=$(lastotp); echo "otp in mock log: $OTP"; echo "$OTP" | grep -qE '^[0-9]{6}$'; check "OTP is 6 digits" $?
H=$(wp eval 'echo json_encode(get_transient("springedge_sms_otp_".md5("cod|919876543210")));'); echo "stored transient: $H"
! has "$H" "$OTP"; check "OTP not stored in clear text (hash only)" $?
R=$(otpsend "$PH"); echo "immediate resend: $R"; has "$R" 'wait'; check "30s resend cooldown enforced" $?
check "no second SMS during cooldown" $([ "$(sends)" = 1 ] && echo 0 || echo 1)
BAD=$([ "$OTP" = 000000 ] && echo 111111 || echo 000000)
R=$(otpverify "$PH" $BAD); echo "wrong code: $R"; has "$R" 'Wrong code'; check "wrong code rejected" $?
R=$(place "$PH"); has "$R" 'verify your phone'; check "order still blocked after wrong code" $?
R=$(otpverify "$PH" $OTP); echo "right code: $R"; has "$R" '"success":true'; check "correct code verifies" $?
R=$(place "$PH"); echo "place after verify: $(echo "$R" | cut -c1-200)"; has "$R" '"result":"success"'; check "COD order placed after verification" $?
curl -s -b $CK -c $CK -o /dev/null "$SITE/?add-to-cart=$PRODUCT_ID"; checkout_page > $J/co2.html
PNONCE=$(grep -o 'name="woocommerce-process-checkout-nonce" value="[a-z0-9]*"' $J/co2.html | head -1 | sed -E 's/.*value="([a-z0-9]+)"/\1/')
R=$(place "$PH"); echo "second order, same phone, no new OTP: $(echo "$R" | cut -c1-160)"; has "$R" 'verify your phone'; check "verification cleared after order (not reusable)" $?
echo "-- different phone than verified"
curl -s -b $CK -c $CK -o /dev/null "$SITE/?add-to-cart=$PRODUCT_ID"
wp option update springedge_test_otp_cooldown 1 >/dev/null
wp db query "DELETE FROM wp_options WHERE option_name LIKE '%springedge_sms_cd_%'" >/dev/null  # drop the 30s cooldown left by the cooldown test
otpsend "$PH" >/dev/null; sleep 2; OTP=$(lastotp); otpverify "$PH" $OTP >/dev/null
R=$(place "9111111111"); has "$R" 'verify your phone'; check "verifying one phone does not unlock another" $?
echo "-- max attempts"
sleep 2; R=$(otpsend "$PH"); echo "send for lockout test: $R"; OTP=$(lastotp); BAD=$([ "$OTP" = 000000 ] && echo 111111 || echo 000000)
otpverify "$PH" $BAD >/dev/null; otpverify "$PH" $BAD >/dev/null; R=$(otpverify "$PH" $BAD); echo "3rd wrong: $R"
has "$R" 'Too many wrong'; check "locked after 3 wrong attempts" $?
R=$(otpverify "$PH" $OTP); echo "correct after lock: $R"; ! has "$R" '"success":true'; check "correct code refused after lockout" $?
echo "-- expiry"
wp option update springedge_test_otp_ttl 2 >/dev/null; sleep 2
otpsend "$PH" >/dev/null; OTP=$(lastotp); sleep 4
R=$(otpverify "$PH" $OTP); echo "after expiry: $R"; has "$R" 'expired'; check "expired code rejected" $?
wp option update springedge_test_otp_ttl 0 >/dev/null
echo "-- rate limit (per phone, 5/hour)"
wp db query "DELETE FROM wp_options WHERE option_name LIKE '_transient%springedge_sms_%'" >/dev/null
wp option update springedge_test_otp_cooldown 1 >/dev/null
C=0; for i in 1 2 3 4 5 6 7; do R=$(otpsend "9222222222"); has "$R" '"success":true' && C=$((C+1)); sleep 1.2; done
echo "accepted: $C of 7"; check "per-phone hourly limit stops send #6 (accepted=5)" $([ "$C" = 5 ] && echo 0 || echo 1)
R=$(otpsend "12"); has "$R" 'valid phone'; check "invalid phone rejected" $?
R=$(curl -s -b $CK -d "action=springedge_sms_otp_send&context=cod&nonce=bad&phone=$PH" $SITE/wp-admin/admin-ajax.php); has "$R" '-1'; check "bad nonce rejected on OTP send" $?

echo "== T4 OTP login removed (0.2.1)"
wp db query "DELETE FROM wp_options WHERE option_name LIKE '_transient%springedge_sms_%'" >/dev/null
ensure_user cust customer cust
wp user meta update cust billing_phone "+91 98111 22333" >/dev/null
LK=$J/login
curl -s -c $LK "$SITE/?page_id=$(wp option get woocommerce_myaccount_page_id)" > $J/acct.html
! has "$(cat $J/acct.html)" 'springedge-sms-login'; check "no OTP login box on My Account" $?
! has "$(cat $J/acct.html)" 'springedgeSmsOtp'; check "OTP script not loaded on My Account" $?
mock __reset >/dev/null
R=$(curl -s -b $CK -c $CK -d "action=springedge_sms_otp_send&context=login&nonce=$ONONCE&phone=9811122333" $SITE/wp-admin/admin-ajax.php); echo "login send: $R"
has "$R" 'OTP is not enabled'; check "login context refused on send" $?
check "no SMS sent for login context" $([ "$(sends)" = 0 ] && echo 0 || echo 1)
R=$(curl -s -D $J/hdr -b $CK -c $CK -d "action=springedge_sms_otp_verify&context=login&nonce=$ONONCE&phone=9811122333&code=123456" $SITE/wp-admin/admin-ajax.php); echo "login verify: $R"
has "$R" 'OTP is not enabled'; check "login context refused on verify" $?
! grep -qi 'wordpress_logged_in' $J/hdr; check "no auth cookie issued" $?
curl -s -b $J/admin "$SITE/wp-admin/admin.php?page=wc-settings&tab=springedge_sms&section=otp" > $J/otp.html
! has "$(cat $J/otp.html)" 'springedge_sms_otp_login_enabled'; check "settings page has no OTP login option" $?
! grep -rq 'wp_set_auth_cookie\|wp_set_current_user' ../springedge-sms; check "plugin code never logs a user in" $?

echo "== T5 delivery webhook"
wp db query "TRUNCATE wp_springedge_sms_log" >/dev/null; mock __reset >/dev/null
curl -s -b $J/admin -d "action=springedge_sms_test_sms&nonce=$NONCE&phone=9876543210&message=Webhook+test" $SITE/wp-admin/admin-ajax.php >/dev/null
CB=$(mock __log | grep '"path":"/api/web/send"' | tail -1 | sed -E 's/.*"callbackurl":"([^"]+)".*/\1/' | sed 's#\\/#/#g'); LBL=$(mock __log | grep '"path":"/api/web/send"' | tail -1 | sed -E 's/.*"label":"([0-9]+)".*/\1/')
echo "callbackurl from mock log: $CB  label=$LBL"
wp db query "SELECT id,status,message_id FROM wp_springedge_sms_log" 
HOOK="$SITE/?rest_route=/springedge-sms/v1/dlr/${CB##*/}"
R=$(curl -s -o /dev/null -w '%{http_code}' "$HOOK&label=$LBL&recipient=919876543210&status=DELIVRD"); echo "GET webhook: HTTP $R"
check "webhook accepts GET with secret" $([ "$R" = 200 ] && echo 0 || echo 1)
wp db query "SELECT id,status FROM wp_springedge_sms_log"
check "log status updated to DELIVRD" $([ "$(wp db query "SELECT status FROM wp_springedge_sms_log WHERE id=$LBL" --skip-column-names | tr -d '\r\n ')" = DELIVRD ] && echo 0 || echo 1)
R=$(curl -s -o /dev/null -w '%{http_code}' "$SITE/?rest_route=/springedge-sms/v1/dlr/wrongsecret&label=$LBL&status=FAILED"); echo "wrong secret: HTTP $R"
check "wrong secret rejected (403)" $([ "$R" = 403 ] && echo 0 || echo 1)
check "wrong secret did not change log" $([ "$(wp db query "SELECT status FROM wp_springedge_sms_log WHERE id=$LBL" --skip-column-names | tr -d '\r\n ')" = DELIVRD ] && echo 0 || echo 1)
R=$(curl -s -o /dev/null -w '%{http_code}' -X POST -d "label=$LBL&recipient=919876543210&status=UNDELIV" "$HOOK"); echo "POST webhook: HTTP $R"
check "webhook accepts POST and updates status" $([ "$R" = 200 ] && [ "$(wp db query "SELECT status FROM wp_springedge_sms_log WHERE id=$LBL" --skip-column-names | tr -d '\r\n ')" = UNDELIV ] && echo 0 || echo 1)
R=$(curl -s -o /dev/null -w '%{http_code}' "$HOOK&label=99999&status=DELIVRD"); check "unknown label returns 404" $([ "$R" = 404 ] && echo 0 || echo 1)
R=$(curl -s -o /dev/null -w '%{http_code}' "$HOOK&label=$LBL&recipient=919000000000&status=FAILED"); check "recipient mismatch rejected (404)" $([ "$R" = 404 ] && echo 0 || echo 1)
curl -s -b $J/admin "$SITE/wp-admin/admin.php?page=wc-settings&tab=springedge_sms&section=log" | grep -q 'UNDELIV'; check "log page shows updated status" $?

echo "-- status AWAITED-DLR and messageid callback"
mock __reset >/dev/null; wp db query "TRUNCATE wp_springedge_sms_log" >/dev/null
curl -s -b $J/admin -d "action=springedge_sms_test_sms&nonce=$NONCE&phone=9876543210&message=Awaiting+test" $SITE/wp-admin/admin-ajax.php >/dev/null
LBL=$(wp db query "SELECT id FROM wp_springedge_sms_log ORDER BY id DESC LIMIT 1" --skip-column-names | tr -d '\r\n ')
MID=$(wp db query "SELECT message_id FROM wp_springedge_sms_log WHERE id=$LBL" --skip-column-names | tr -d '\r\n ')
echo "label=$LBL messageid=$MID"
check "send reply messageid stored in the log" $([ -n "$MID" ] && echo 0 || echo 1)
check "fresh log row is AWAITED-DLR" $([ "$(wp db query "SELECT status FROM wp_springedge_sms_log WHERE id=$LBL" --skip-column-names | tr -d '\r\n ')" = AWAITED-DLR ] && echo 0 || echo 1)
R=$(curl -s -o /dev/null -w '%{http_code}' "$HOOK&messageid=$MID&recipient=919876543210&status=EXPIRED-DLR")
check "callback with messageid only finds the row" $([ "$R" = 200 ] && [ "$(wp db query "SELECT status FROM wp_springedge_sms_log WHERE id=$LBL" --skip-column-names | tr -d '\r\n ')" = EXPIRED-DLR ] && echo 0 || echo 1)
NEWID=$(wp eval 'echo Springedge_Sms_Log::insert("919876543210","test",0);')
R=$(curl -s -o /dev/null -w '%{http_code}' "$HOOK&label=$NEWID&messageid=77-1&recipient=919876543210&status=DELIVRD")
check "callback stores messageid when the row has none" $([ "$R" = 200 ] && [ "$(wp db query "SELECT message_id FROM wp_springedge_sms_log WHERE id=$NEWID" --skip-column-names | tr -d '\r\n ')" = 77-1 ] && echo 0 || echo 1)
R=$(curl -s -o /dev/null -w '%{http_code}' "$HOOK&recipient=919876543210&status=DELIVRD"); check "callback without label or messageid is 400" $([ "$R" = 400 ] && echo 0 || echo 1)

echo "== T6 log pagination + retention cleanup"
wp eval 'global $wpdb; for($i=0;$i<45;$i++){ Springedge_Sms_Log::insert("919800000000","test",0);} echo "rows: ".$wpdb->get_var("SELECT COUNT(*) FROM ".Springedge_Sms_Log::table());'
curl -s -b $J/admin "$SITE/wp-admin/admin.php?page=wc-settings&tab=springedge_sms&section=log&paged=3" > $J/log3.html
grep -q 'page-numbers' $J/log3.html; check "pagination links rendered" $?
C=$(grep -c '<td><strong>' $J/log3.html); echo "rows on page 3: $C"; check "page 3 has remaining 7 rows (47 total, 20/page)" $([ "$C" = 7 ] && echo 0 || echo 1)
wp db query "UPDATE wp_springedge_sms_log SET created_at = DATE_SUB(NOW(), INTERVAL 40 DAY) WHERE id <= 20" >/dev/null
wp eval 'echo "deleted (retention ".Springedge_Sms_Settings::retention_days()." days): ".Springedge_Sms_Log::cleanup();'
wp cron event list --fields=hook | grep -q springedge_sms_cleanup; check "daily cleanup cron is scheduled" $?
wp option update springedge_sms_log_retention 0 >/dev/null
wp db query "UPDATE wp_springedge_sms_log SET created_at = DATE_SUB(NOW(), INTERVAL 400 DAY) WHERE id = 30" >/dev/null
wp eval 'echo "retention 0 deleted: ".Springedge_Sms_Log::cleanup();' ; wp option update springedge_sms_log_retention 30 >/dev/null

echo "== T7 no external calls without config"
wp option update springedge_sms_api_key "" >/dev/null; mock __reset >/dev/null
wp eval 'var_export(Springedge_Sms_Api::send(array("to"=>"919876543210","message"=>"x")));'; echo
check "no request reached the mock with empty key" $([ "$(mock __log | wc -l)" = 0 ] && echo 0 || echo 1)
wp option update springedge_sms_api_key test-key >/dev/null
wp eval 'var_dump(Springedge_Sms_Api::needs_unicode("Total INR 499.00 @ shop {ok}"), Springedge_Sms_Api::needs_unicode("Total ₹499"), Springedge_Sms_Api::needs_unicode("café ü"));'

echo "== T9 error handling and rate limits"
wp db query "TRUNCATE wp_springedge_sms_log" >/dev/null; mock __reset >/dev/null; wp eval 'Springedge_Sms_Api::resume();'
snd() { wp eval '$r=Springedge_Sms_Api::send(array("to"=>"919876543210","message"=>"'"$1"'"'"${2:-}"')); echo $r["ok"]."|".$r["scope"]."|".$r["retry_after"]."|".$r["error"];'; }
R=$(snd "NOFUNDS hi"); echo "$R"; has "$R" '|account|'; check "Insufficent Funds (plain string, HTTP 200) is account-level" $?
has "$R" 'Insufficient funds'; check "Insufficent Funds mapped to a readable message" $?
N=$(sends); R=$(snd "hello"); has "$R" 'Sending is paused'; check "after an account error sends stop without calling the API" $([ "$(sends)" = "$N" ] && echo 0 || echo 1)
wp eval 'Springedge_Sms_Api::resume();'
R=$(snd "FAILME hi"); echo "$R"; has "$R" '|message|'; check "Invalid Template Match (JSON error object) fails one message only" $?
R=$(snd "after template error"); has "$R" '^1|'; check "per-message error does not stop later sends" $?
R=$(snd "BADNUM hi"); has "$R" '|message|.*mobile'; check "Invalid Mobile Numbers is per-message" $?
R=$(snd "PROMOTIME hi"); echo "$R"; has "$R" '|message|.*9 AM'; check "Promo Time Exceeded. (HTTP 403) is per-message" $?
R=$(snd "ok" ',"sender"=>"NOPE"'); echo "$R"; has "$R" '|account|.*Sender'; check "Invalid Sender ID is account-level" $?
wp eval 'Springedge_Sms_Api::resume();'
mock __reset >/dev/null
OUT=$(wp eval '$r=Springedge_Sms_Sender::send_now("919876543210","RATELIMIT hi","test"); echo $r["ok"]."|".$r["error"]."|".$r["log_id"];'); echo "$OUT"
LID=${OUT##*|}
has "$OUT" '429'; check "HTTP 429 reported as rate limited" $?
has "$OUT" '30 seconds'; check "Retry-After (30) shown to the admin" $?
check "429 send was not retried (one request only)" $([ "$(sends)" = 1 ] && echo 0 || echo 1)
RESP=$(wp db query "SELECT CONCAT(status,'|',response) FROM wp_springedge_sms_log WHERE id=$LID" --skip-column-names); echo "$RESP"
has "$RESP" 'failed|Rate limited'; check "429 recorded in the log as failed with the retry time" $?
R=$(snd "next"); has "$R" 'Sending is paused'; check "sending stays paused for the Retry-After period" $?
check "no further request reached the API while paused" $([ "$(sends)" = 1 ] && echo 0 || echo 1)
wp eval 'Springedge_Sms_Api::resume();'
mock "__credit?n=0" >/dev/null
R=$(wp eval '$r=Springedge_Sms_Api::balance(); echo $r["ok"]."|".$r["error"];'); echo "$R"
has "$R" 'Invalid credentials or inactive account'; check "zero balance (Invalid Credentials or Inactive Account) explained" $?
R=$(snd "x"); has "$R" '|account|'; check "send with no credits fails at account level" $?
wp eval 'Springedge_Sms_Api::resume();'; mock "__credit?n=1000" >/dev/null
R=$(wp eval '$r=Springedge_Sms_Api::balance(); echo $r["balance"];'); check "balance reads lowercase credits key" $([ "$R" = 1000 ] || [ "$R" -gt 990 ] && echo 0 || echo 1)
wp eval 'var_dump(Springedge_Sms_Api::classify_error("Promo Time Exceeded.")["scope"], Springedge_Sms_Api::classify_error("Insufficient Funds")["scope"], Springedge_Sms_Api::classify_error("Something new")["scope"]);' | tr -d '\r\n' | grep -q 'string(7) "message"string(7) "account"string(7) "unknown"'; check "error table: trailing dot, both spellings, unknown" $?

echo "== T10 headers, templates, picker"
wp db query "DELETE FROM wp_options WHERE option_name LIKE '%springedge_sms_c_%'" >/dev/null; mock __reset >/dev/null
curl -s -b $J/admin "$SITE/wp-admin/admin.php?page=wc-settings&tab=springedge_sms" > $J/page.html; NONCE=$(jsnonce $J/page.html springedgeSmsAdmin)
ajax() { curl -s -b $J/admin -d "action=$1&nonce=$NONCE$2" $SITE/wp-admin/admin-ajax.php; }
gets() { mock __log | grep -c "\"path\":\"/api/web/$1\""; }
R=$(ajax springedge_sms_headers); echo "$R" | cut -c1-300
has "$R" '"name":"SEDEMO"' && has "$R" '"type":"Transactional"' && has "$R" '"templates":5'; check "Load headers shows name, type and template count" $?
has "$R" '"name":"624262"' && has "$R" '"type":"Promotional"'; check "promotional header listed" $?
R=$(ajax springedge_sms_headers); check "second load within 10 s served from the transient (1 API call)" $([ "$(gets get_headers)" = 1 ] && echo 0 || echo 1)
curl -s -b $J/admin "$SITE/wp-admin/admin.php?page=wc-settings&tab=springedge_sms" | grep -q 'value="SEDEMO"'; check "cached headers fill the sender dropdown on page load" $?
R=$(ajax springedge_sms_templates "&sender=SEDEMO"); echo "$R" | cut -c1-200
has "$R" 'Hello {#var#}, This is a {#var#} message from spring edge.'; check "get_templates returns the {#var#} templates" $?
R=$(ajax springedge_sms_templates "&sender=NOPE"); has "$R" 'Invalid Sender ID'; check "unknown sender header shows the API error" $?
wp eval 'Springedge_Sms_Api::resume();'
sleep 11; mock "__ratelimit?path=web/get_headers&n=1" >/dev/null
R=$(ajax springedge_sms_headers); echo "$R"; has "$R" '17 seconds'; check "429 on get_headers reports Retry-After" $?
R=$(ajax springedge_sms_templates "&sender=SPREDG"); has "$R" 'is your OTP'; check "templates for the saved sender cached" $?
wp eval 'var_export(array(
  Springedge_Sms_Template::matches("Hello {#var#}, This is a {#var#} message.", "Hello {customer_name}, This is a test message."),
  Springedge_Sms_Template::matches("Hello {#var#}, This is a {#var#} message.", "Hello Asha, this is a test message."),
  Springedge_Sms_Template::matches("Code {#var#} now", "Code 1234 now and more"),
  Springedge_Sms_Template::matches("Code {#var#}\nnow", "Code {otp} now"),
  Springedge_Sms_Template::slot_count("a {#var#} b {#var#}"),
  Springedge_Sms_Template::compose("a {#var#} b {#var#}", array("X","{y}"))));' | tr -d '\r\n ' > $J/tm
[ "$(cat $J/tm)" = "array(0=>true,1=>false,2=>false,3=>true,4=>2,5=>'aXb{y}',)" ] || [ "$(cat $J/tm)" = "array(0=>true,1=>false,2=>false,3=>true,4=>2,5=>'a X b {y}',)" ]; check "template structure matcher (slots match, fixed text must, whitespace collapsed)" $?
cat $J/tm; echo
form() { curl -s -b $J/admin "$SITE/wp-admin/admin.php?page=wc-settings&tab=springedge_sms&section=$1" > $J/f.html; WPN=$(grep -o 'name="_wpnonce" value="[a-z0-9]*"' $J/f.html | head -1 | sed -E 's/.*value="([a-z0-9]+)"/\1/'); }
save() { # section, then extra curl args
  local sec=$1; shift
  curl -s -b $J/admin -o $J/save.html "$SITE/wp-admin/admin.php?page=wc-settings&tab=springedge_sms&section=$sec" \
    --data-urlencode "_wpnonce=$WPN" --data-urlencode "save=Save changes" "$@"
}
TPL1='Hi {#var#}, your order #{#var#} is now {#var#}. Total {#var#}. - {#var#}'
form orders; has "$(cat $J/f.html)" 'is your OTP'; check "orders picker lists cached approved templates" $?
save orders --data-urlencode "springedge_sms_processing_enabled=1" --data-urlencode "springedge_sms_processing_mode=template" \
  --data-urlencode "springedge_sms_processing_template=$TPL1" \
  --data-urlencode "springedge_sms_processing_slots[]={customer_name}" --data-urlencode "springedge_sms_processing_slots[]={order_id}" \
  --data-urlencode "springedge_sms_processing_slots[]={order_status}" --data-urlencode "springedge_sms_processing_slots[]={order_total}" \
  --data-urlencode "springedge_sms_processing_slots[]={site_name}" --data-urlencode "springedge_sms_processing_message=ignored"
M=$(wp option get springedge_sms_processing_message); echo "saved: $M"
[ "$M" = "Hi {customer_name}, your order #{order_id} is now {order_status}. Total {order_total}. - {site_name}" ]; check "template mode composes the message from the slots" $?
[ "$(wp option get springedge_sms_processing_mode)" = template ]; check "mode and template saved" $?
wp option get springedge_sms_processing_slots --format=json | grep -q '"{order_id}"'; check "slot mapping saved" $?
form orders; W=$(grep -c 'springedge-sms-tpl-warning' $J/f.html); check "no mismatch warning when the saved message matches its template (empty messages are not flagged)" $([ "$W" = 0 ] && echo 0 || echo 1)
save orders --data-urlencode "springedge_sms_processing_mode=template" --data-urlencode "springedge_sms_processing_template=$TPL1" \
  --data-urlencode "springedge_sms_processing_slots[]={customer_name}" --data-urlencode "springedge_sms_processing_slots[]=" \
  --data-urlencode "springedge_sms_processing_slots[]={order_status}" --data-urlencode "springedge_sms_processing_slots[]={order_total}" \
  --data-urlencode "springedge_sms_processing_slots[]={site_name}" --data-urlencode "springedge_sms_processing_message=x"
[ "$(wp option get springedge_sms_processing_message)" = "$M" ]; check "empty slot is rejected and the old message kept" $?
save orders --data-urlencode "springedge_sms_processing_enabled=1" --data-urlencode "springedge_sms_processing_mode=manual" \
  --data-urlencode "springedge_sms_processing_message=Your parcel is on its way"
[ "$(wp option get springedge_sms_processing_message)" = "Your parcel is on its way" ]; check "manual text still works as a fallback" $?
grep -q 'does not match any approved template' $J/save.html; check "manual text that matches no cached template warns the admin" $?
form orders; grep -q 'will be rejected by Spring Edge' $J/f.html; check "orders page flags a saved message that no longer matches" $?
wp option update springedge_sms_processing_message 'Hi {customer_name}, your order #{order_id} is now {order_status}. Total {order_total}. - {site_name}' >/dev/null
wp option update springedge_sms_processing_enabled yes >/dev/null
mock __reset >/dev/null
wp eval '$o=wc_create_order(); $o->set_billing_first_name("Asha"); $o->set_billing_phone("9876543210"); $o->set_total(50); $o->save(); $o->set_status("processing"); $o->save();' >/dev/null; asrun
L=$(last_send); has "$L" 'is now Processing. Total INR 50.00. - SmsTest'; check "template-composed message is sent with placeholders substituted" $?
form otp
save otp --data-urlencode "springedge_sms_otp_mode=template" --data-urlencode "springedge_sms_otp_template={#var#} is your OTP for {#var#}. Do not share it with anyone." \
  --data-urlencode "springedge_sms_otp_slots[]={otp}" --data-urlencode "springedge_sms_otp_slots[]={site_name}" --data-urlencode "springedge_sms_otp_message=x"
[ "$(wp option get springedge_sms_otp_message)" = "{otp} is your OTP for {site_name}. Do not share it with anyone." ]; check "OTP message composed from a template" $?
wp option delete springedge_sms_otp_mode springedge_sms_otp_template springedge_sms_otp_slots springedge_sms_otp_message >/dev/null
wp option update springedge_sms_processing_enabled no >/dev/null

echo "== T11 refresh status for AWAITED-DLR rows"
wp db query "TRUNCATE wp_springedge_sms_log" >/dev/null; mock __reset >/dev/null
for i in 1 2 3; do curl -s -b $J/admin -d "action=springedge_sms_test_sms&nonce=$NONCE&phone=98765432$i$i&message=Refresh+$i" $SITE/wp-admin/admin-ajax.php >/dev/null; done
wp eval 'Springedge_Sms_Log::insert("919800000001","test",0);' >/dev/null  # queued row without a message id
M1=$(wp db query "SELECT message_id FROM wp_springedge_sms_log WHERE status='AWAITED-DLR' ORDER BY id LIMIT 1" --skip-column-names | tr -d '\r\n ')
M2=$(wp db query "SELECT message_id FROM wp_springedge_sms_log WHERE status='AWAITED-DLR' ORDER BY id LIMIT 1 OFFSET 1" --skip-column-names | tr -d '\r\n ')
mock "__status?id=$M1&status=DELIVRD" >/dev/null; mock "__status?id=$M2&status=DNDNUMB" >/dev/null
R=$(ajax springedge_sms_refresh_status); echo "$R"
has "$R" '"checked":3' && has "$R" '"updated":2'; check "refresh checked 3 AWAITED-DLR rows, updated 2" $?
check "row 1 now DELIVRD" $([ "$(wp db query "SELECT status FROM wp_springedge_sms_log WHERE message_id='$M1'" --skip-column-names | tr -d '\r\n ')" = DELIVRD ] && echo 0 || echo 1)
check "row 2 now DNDNUMB" $([ "$(wp db query "SELECT status FROM wp_springedge_sms_log WHERE message_id='$M2'" --skip-column-names | tr -d '\r\n ')" = DNDNUMB ] && echo 0 || echo 1)
check "third row still AWAITED-DLR" $([ "$(wp db query "SELECT COUNT(*) FROM wp_springedge_sms_log WHERE status='AWAITED-DLR'" --skip-column-names | tr -d '\r\n ')" = 1 ] && echo 0 || echo 1)
mock __log | grep '"path":"/api/status/message"' | head -1 | grep -q '"messageid":"'; check "status/message called with messageid (POST form)" $?
check "only AWAITED-DLR rows with an id were queried (3 calls)" $([ "$(mock __log | grep -c '"path":"/api/status/message"')" = 3 ] && echo 0 || echo 1)
R=$(ajax springedge_sms_refresh_status); has "$R" '"checked":1' && has "$R" '"updated":0'; check "second refresh only asks about the one still waiting" $?
R=$(curl -s -b $J/sub -d "action=springedge_sms_refresh_status&nonce=$NONCE" $SITE/wp-admin/admin-ajax.php); ! has "$R" '"success":true'; check "subscriber cannot refresh statuses" $?

echo "== T8 uninstall.php removes options, table, transients"
wp eval 'define("WP_UNINSTALL_PLUGIN","springedge-sms/springedge-sms.php"); set_transient("springedge_sms_otp_x",1,60); include WP_PLUGIN_DIR."/springedge-sms/uninstall.php";'
check "log table dropped" $([ -z "$(wp db query "SHOW TABLES LIKE 'wp_springedge_sms_log'" --skip-column-names)" ] && echo 0 || echo 1)
check "options removed" $([ "$(wp db query "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE 'springedge\\_sms\\_%' OR option_name LIKE '%transient%springedge%'" --skip-column-names | tr -d '\r\n ')" = 0 ] && echo 0 || echo 1)
echo "-- restore the rig"
wp plugin deactivate springedge-sms >/dev/null; wp plugin activate springedge-sms >/dev/null
wp option update springedge_sms_service_url http://mock:4011 >/dev/null; wp option update springedge_sms_api_key test-key >/dev/null; wp option update springedge_sms_sender_id SPREDG >/dev/null

echo; echo "TOTAL: $PASS passed, $FAIL failed"
[ "$FAIL" = 0 ]
