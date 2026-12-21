#!/usr/bin/env bash
# WhatsApp scenarios against the running rig and the mock SpringEdge API in tests/wa-mock (nothing real is sent).
cd "$(dirname "$0")"
SITE=http://localhost:${WP_PORT:-8089}
MOCK=http://localhost:4011
WAM=http://localhost:4012/v1
PASS=0; FAIL=0
wp() { docker compose run --rm -T cli wp "$@" 2>&1 | grep -v -E '^ Container'; }
check() { if [ "$2" = 0 ]; then echo "PASS  $1"; PASS=$((PASS+1)); else echo "FAIL  $1  $3"; FAIL=$((FAIL+1)); fi; }
ok() { [ "$1" = "$2" ] && echo 0 || echo 1; }
has() { grep -q -- "$2" <<<"$1"; }
jsnonce() { grep -o "$2 = {[^}]*}" "$1" | grep -o '"nonce":"[a-z0-9]*"' | head -1 | cut -d'"' -f4; }
sms_sends() { curl -s "$MOCK/__log" | grep -c '"path":"/api/web/send"'; }
wa() { curl -s "$WAM/$1" ${2:+-d "$2"}; }
wa_sends() { wa __mock/stats | sed -E 's/.*"sends":([0-9]+).*/\1/'; }
wa_last() { wa __mock/stats; }
asrun() { wp action-scheduler run >/dev/null; }
order() { # phone -> order id (processing, not yet run)
  wp eval '$o=wc_create_order(); $o->set_billing_first_name("Asha"); $o->set_billing_last_name("Rao"); $o->set_billing_phone("'"$1"'"); $o->set_total(1180); $o->save(); echo $o->get_id();' | tr -d '\r\n '
}
J=$(mktemp -d); trap 'rm -rf "$J"' EXIT

echo "== setup"
docker compose up -d wamock >/dev/null 2>&1; sleep 1
wp option update springedge_sms_service_url http://mock:4011 >/dev/null
wp option update springedge_sms_api_key test-key >/dev/null
wp option update springedge_sms_sender_id SPREDG >/dev/null
wp option update springedge_sms_wa_phone_number_id PNID-MOCK >/dev/null
wp option update springedge_sms_wa_waba_id WABA-MOCK >/dev/null
wp option update springedge_sms_wa_base_url http://wamock:8787/v1 >/dev/null
for k in processing on_hold completed cancelled refunded failed shipped admin_new_order; do
  wp option delete springedge_sms_${k}_enabled springedge_sms_${k}_channel springedge_sms_${k}_wa_template springedge_sms_${k}_wa_values springedge_sms_${k}_wa_header springedge_sms_${k}_wa_button >/dev/null
done
wp transient delete springedge_sms_wa_templates >/dev/null
wp db query "TRUNCATE wp_springedge_sms_log" >/dev/null
curl -s "$MOCK/__reset" >/dev/null; wa __mock/reset '{}' >/dev/null

echo "== W1 settings screens"
curl -s -c $J/admin -o /dev/null -d 'log=admin&pwd=admin&wp-submit=Log+In&redirect_to=/wp-admin/' -b 'wordpress_test_cookie=WP%20Cookie%20check' $SITE/wp-login.php
P=$(curl -s -b $J/admin "$SITE/wp-admin/admin.php?page=wc-settings&tab=springedge_sms&section=whatsapp")
has "$P" 'springedge_sms_wa_phone_number_id'; check "WhatsApp tab has Phone number ID" $?
has "$P" 'springedge-sms-wa-test'; check "WhatsApp tab has Test connection button" $?
P=$(curl -s -b $J/admin "$SITE/wp-admin/admin.php?page=wc-settings&tab=springedge_sms&section=orders")
has "$P" 'springedge_sms_processing_channel'; check "Order SMS tab has 'Send by' per event" $?
has "$P" 'springedge_sms_processing_wa_values'; check "Order SMS tab has WhatsApp values per event" $?
R=$(wp option get springedge_sms_processing_channel 2>&1); ! has "$R" 'whatsapp'; check "channel is SMS until changed (no option saved)" $?

echo "== W2 connection and templates (nothing sent)"
R=$(wp eval '$c=Springedge_Sms_WhatsApp::client()->testConnection(); echo json_encode($c);'); echo "$R"
has "$R" '"ok":true' && has "$R" '"phoneNumberFound":true'; check "test connection finds the number" $?
R=$(wp eval '$r=Springedge_Sms_WhatsApp::templates(true); echo count($r["templates"]);'); check "5 approved templates loaded" $(ok "$R" 5) "$R"
check "testing sent nothing" $(ok "$(wa_sends)" 0)
A=$(curl -s -b $J/admin -o /dev/null -w '%{redirect_url}' "$SITE/wp-admin/admin-post.php?action=springedge_sms_wa_test")
! has "$A" 'springedge_sms_wa=1'; check "admin test link without nonce is refused" $?
NONCE_URL=$(curl -s -b $J/admin "$SITE/wp-admin/admin.php?page=wc-settings&tab=springedge_sms&section=whatsapp" | grep -o 'admin-post.php?action=springedge_sms_wa_test[^"]*' | head -1 | sed 's/&#038;/\&/g; s/&amp;/\&/g')
L=$(curl -s -b $J/admin -o /dev/null -w '%{redirect_url}' "$SITE/wp-admin/$NONCE_URL"); has "$L" 'section=whatsapp'; check "admin test link with nonce runs and returns to the tab" $?
N=$(curl -s -b $J/admin "$SITE/wp-admin/${L#*/wp-admin/}"); has "$N" 'WhatsApp connected'; check "notice shows 'WhatsApp connected'" $?

echo "== W3 order processing on WhatsApp only"
wp option update springedge_sms_processing_enabled yes >/dev/null
wp option update springedge_sms_processing_channel whatsapp >/dev/null
wp option update springedge_sms_processing_wa_template 'order_update|en' >/dev/null
wp option update springedge_sms_processing_wa_values $'{customer_name}\n#{order_id}' >/dev/null
ID=$(order "098765 43210"); wp eval '$o=wc_get_order('"$ID"'); $o->set_status("processing"); $o->save();' >/dev/null; asrun
check "one WhatsApp sent" $(ok "$(wa_sends)" 1)
check "no SMS sent" $(ok "$(sms_sends)" 0)
L=$(wa_last); has "$L" '"to":"919876543210"'; check "number cleaned to 919876543210" $? "$L"
has "$L" '"name":"order_update"' && has "$L" "\"text\":\"Asha Rao\"" && has "$L" "\"text\":\"#$ID\""; check "template filled from placeholders" $? "$L"
has "$L" "\"biz_opaque_callback_data\":\"wc-order-$ID-processing\""; check "order reference sent" $?
N=$(wp eval 'foreach(wc_get_order_notes(array("order_id"=>'"$ID"')) as $n) echo $n->content,"|";'); has "$N" 'WhatsApp (processing) sent to 91'; check "order note: WhatsApp sent" $? "$N"
R=$(wp db query "SELECT event,status,LEFT(message_id,10) FROM wp_springedge_sms_log ORDER BY id DESC LIMIT 1" --skip-column-names | tr '\t' ' '); has "$R" 'wa_processing accepted wamid.MOCK'; check "log row: wa_processing, accepted, wamid" $? "$R"
wp eval '$o=wc_get_order('"$ID"'); $o->set_status("on-hold"); $o->save(); $o->set_status("processing"); $o->save();' >/dev/null; asrun
check "same event again: not sent twice" $(ok "$(wa_sends)" 1)
wp eval '$o=wc_get_order('"$ID"'); Springedge_Sms_WhatsApp::send_for_order($o,"processing","919876543210");' >/dev/null
check "forced resend uses the same Idempotency-Key: SpringEdge sends nothing new" $(ok "$(wa_sends)" 1)

echo "== W4 WhatsApp, then SMS if refused"
wp option update springedge_sms_completed_enabled yes >/dev/null
wp option update springedge_sms_completed_channel whatsapp_sms >/dev/null
wp option update springedge_sms_completed_wa_template 'order_update|en' >/dev/null
wp option update springedge_sms_completed_wa_values $'{customer_name}\n{order_id}' >/dev/null
ID=$(order "9999999999"); wp eval '$o=wc_get_order('"$ID"'); $o->set_status("completed"); $o->save();' >/dev/null; asrun
check "number not on WhatsApp: SMS sent instead" $(ok "$(sms_sends)" 1)
N=$(wp eval 'foreach(wc_get_order_notes(array("order_id"=>'"$ID"')) as $n) echo $n->content,"|";')
has "$N" 'WhatsApp (completed)' && has "$N" '131026' && has "$N" 'SMS (completed) sent'; check "notes: WhatsApp refused (131026), SMS sent" $? "$N"
R=$(wp eval 'echo wc_get_order('"$ID"')->get_meta("_springedge_sms_sent_completed");'); [ -n "$R" ] && [ "$R" != unknown ]; check "sent flag set" $?

echo "== W5 no clear answer: no SMS, never resent"
B=$(sms_sends)
wa __mock/fail-next '{"status":503,"body":{"error":{"code":131000,"message":"No answer from WhatsApp"}}}' >/dev/null
ID=$(order "9876543210"); wp eval '$o=wc_get_order('"$ID"'); $o->set_status("completed"); $o->save();' >/dev/null; asrun
check "503: no SMS fallback (it may have been delivered)" $(ok "$(sms_sends)" "$B")
R=$(wp eval 'echo wc_get_order('"$ID"')->get_meta("_springedge_sms_sent_completed");'); check "sent flag 'unknown' so it is never retried" $(ok "$R" unknown) "$R"
N=$(wp eval 'foreach(wc_get_order_notes(array("order_id"=>'"$ID"')) as $n) echo $n->content,"|";'); has "$N" 'no clear answer'; check "note explains it may have been sent" $?

echo "== W6 both channels"
wp option update springedge_sms_cancelled_enabled yes >/dev/null
wp option update springedge_sms_cancelled_channel both >/dev/null
wp option update springedge_sms_cancelled_wa_template 'order_update|en' >/dev/null
wp option update springedge_sms_cancelled_wa_values $'{customer_name}\n{order_id}' >/dev/null
B=$(sms_sends); W=$(wa_sends)
ID=$(order "9876543210"); wp eval '$o=wc_get_order('"$ID"'); $o->set_status("cancelled"); $o->save();' >/dev/null; asrun
check "both: one WhatsApp" $(ok "$(wa_sends)" $((W+1)))
check "both: one SMS" $(ok "$(sms_sends)" $((B+1)))

echo "== W7 missing template: WhatsApp-only fails cleanly, flag released"
wp option update springedge_sms_refunded_enabled yes >/dev/null
wp option update springedge_sms_refunded_channel whatsapp >/dev/null
W=$(wa_sends); B=$(sms_sends)
ID=$(order "9876543210"); wp eval '$o=wc_get_order('"$ID"'); $o->set_status("refunded"); $o->save();' >/dev/null; asrun
check "nothing sent" $([ "$(wa_sends)" = "$W" ] && [ "$(sms_sends)" = "$B" ] && echo 0 || echo 1)
N=$(wp eval 'foreach(wc_get_order_notes(array("order_id"=>'"$ID"')) as $n) echo $n->content,"|";'); has "$N" 'No approved WhatsApp template'; check "note says no template chosen" $?
R=$(wp eval 'echo wc_get_order('"$ID"')->get_meta("_springedge_sms_sent_refunded");'); check "flag released for a later try" $(ok "$R" "")

echo "== W8 document header from a link"
wp option update springedge_sms_on_hold_enabled yes >/dev/null
wp option update springedge_sms_on_hold_channel whatsapp >/dev/null
wp option update springedge_sms_on_hold_wa_template 'invoice_ready|en' >/dev/null
wp option update springedge_sms_on_hold_wa_values '{customer_name}' >/dev/null
wp option update springedge_sms_on_hold_wa_header 'https://shop.example/invoices/{order_id}.pdf' >/dev/null
ID=$(order "9876543210"); wp eval '$o=wc_get_order('"$ID"'); $o->set_status("on-hold"); $o->save();' >/dev/null; asrun
L=$(wa_last); has "$L" "\"link\":\"https://shop.example/invoices/$ID.pdf\""; check "PDF header link filled with the order id" $? "$L"

echo "== W8b button values: one per line, in button order (0.3.1)"
wp option update springedge_sms_on_hold_wa_template 'festive_offer|en' >/dev/null
wp option update springedge_sms_on_hold_wa_values '{customer_name}' >/dev/null
wp option update springedge_sms_on_hold_wa_header 'https://shop.example/o.jpg' >/dev/null
wp option update springedge_sms_on_hold_wa_button $'offers/{order_id}\nSAVE20' >/dev/null
ID=$(order "9876543210"); wp eval '$o=wc_get_order('"$ID"'); $o->set_status("on-hold"); $o->save();' >/dev/null; asrun
L=$(wa_last); has "$L" "\"text\":\"offers/$ID\"" && has "$L" '"coupon_code":"SAVE20"'; check "link and coupon buttons each get their own value" $? "$L"
wp option update springedge_sms_on_hold_wa_button 'SAME' >/dev/null
ID=$(order "9876543210"); wp eval '$o=wc_get_order('"$ID"'); $o->set_status("on-hold"); $o->save();' >/dev/null; asrun
L=$(wa_last); has "$L" '"text":"SAME"' && has "$L" '"coupon_code":"SAME"'; check "one line fills every value button, as in 0.3.0" $? "$L"
W=$(wa_sends); wp option update springedge_sms_on_hold_wa_button $'a\nb\nc' >/dev/null
ID=$(order "9876543210"); wp eval '$o=wc_get_order('"$ID"'); $o->set_status("on-hold"); $o->save();' >/dev/null; asrun
N=$(wp eval 'foreach(wc_get_order_notes(array("order_id"=>'"$ID"')) as $n) echo $n->content,"|";')
check "too many button values: refused, nothing sent" $([ "$(wa_sends)" = "$W" ] && has "$N" '2 button(s) that take a value, but 3' && echo 0 || echo 1) "$N"
wp option delete springedge_sms_on_hold_wa_button >/dev/null

echo "== W9 delivery log refresh includes WhatsApp"
curl -s -b $J/admin "$SITE/wp-admin/admin.php?page=wc-settings&tab=springedge_sms&section=log" > $J/log.html
NONCE=$(jsnonce $J/log.html springedgeSmsAdmin)
R=$(curl -s -b $J/admin -d "action=springedge_sms_refresh_status&nonce=$NONCE" $SITE/wp-admin/admin-ajax.php); echo "$R"
has "$R" '"success":true'; check "refresh ran" $?
R=$(wp db query "SELECT COUNT(*) FROM wp_springedge_sms_log WHERE event LIKE 'wa\\_%' AND status='delivered'" --skip-column-names | tr -d '\r\n '); [ "$R" -ge 3 ]; check "WhatsApp rows now delivered ($R)" $?

echo "== W10 SMS-only events unchanged"
wp option delete springedge_sms_failed_channel >/dev/null; wp option update springedge_sms_failed_enabled yes >/dev/null
W=$(wa_sends); B=$(sms_sends)
ID=$(order "9876543210"); wp eval '$o=wc_get_order('"$ID"'); $o->set_status("failed"); $o->save();' >/dev/null; asrun
check "event without a channel: one SMS, no WhatsApp" $([ "$(wa_sends)" = "$W" ] && [ "$(sms_sends)" = "$((B+1))" ] && echo 0 || echo 1)

echo "== W11 key without WhatsApp"
wp option update springedge_sms_api_key sms-only-key >/dev/null
R=$(wp eval 'try { Springedge_Sms_WhatsApp::client()->testConnection(); echo "no error"; } catch (Exception $e) { echo $e->getErrorCode(); }'); check "SMS-only key: error 190 shown" $(ok "$R" 190) "$R"
wp option update springedge_sms_api_key test-key >/dev/null

echo "== W12 cleanup"
for k in processing on_hold completed cancelled refunded failed; do wp option delete springedge_sms_${k}_enabled springedge_sms_${k}_channel springedge_sms_${k}_wa_template springedge_sms_${k}_wa_values springedge_sms_${k}_wa_header >/dev/null; done
echo; echo "TOTAL: $PASS passed, $FAIL failed"
[ "$FAIL" = 0 ]
