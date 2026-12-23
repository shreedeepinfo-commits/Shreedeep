#!/usr/bin/env bash
# Add or change the Razorpay keys on the server and switch on card billing for new sign-ups.
# Run as root in a terminal: ssh -t root@SERVER bash /var/www/shreedeep/deploy/set-razorpay.sh
# Use rzp_test_ keys first; run it again with rzp_live_ keys when the test is done.
set -euo pipefail
APP_DIR="${APP_DIR:-/var/www/shreedeep}"
cd "$APP_DIR"
[ -f .env ] || { echo "Missing $APP_DIR/.env"; exit 1; }

read -rp "Razorpay Key ID (rzp_test_... or rzp_live_...): " KEY_ID
[[ "$KEY_ID" =~ ^rzp_(test|live)_[A-Za-z0-9]+$ ]] || { echo "This does not look like a Razorpay Key ID. Nothing was changed."; exit 1; }
read -rsp "Razorpay Key Secret (hidden while you paste): " KEY_SECRET; echo
[[ "$KEY_SECRET" =~ ^[A-Za-z0-9]+$ ]] || { echo "This does not look like a Razorpay Key Secret. Nothing was changed."; exit 1; }

# The keys go to curl on stdin, so they never show up in the process list.
CODE=$(printf 'user = "%s:%s"\n' "$KEY_ID" "$KEY_SECRET" | curl -s -o /dev/null -w '%{http_code}' -K - 'https://api.razorpay.com/v1/subscriptions?count=1' || true)
case "$CODE" in
    200) ;;
    401) echo "Razorpay says these keys are wrong. Nothing was changed."; exit 1 ;;
    *) echo "Razorpay answered $CODE for Subscriptions. Check that Subscriptions is enabled on your account. Nothing was changed."; exit 1 ;;
esac

WEBHOOK_SECRET=$(sed -n 's/^RAZORPAY_WEBHOOK_SECRET=//p' .env | tail -1 | tr -d '"')
[ -n "$WEBHOOK_SECRET" ] || WEBHOOK_SECRET=$(openssl rand -hex 24)

TMP=$(mktemp "$APP_DIR/.env.XXXXXX")
trap 'rm -f "$TMP"' EXIT
grep -vE '^(RAZORPAY_KEY_ID|RAZORPAY_KEY_SECRET|RAZORPAY_WEBHOOK_SECRET|BILLING_CARD_TRIAL)=' .env > "$TMP" || true
printf '\nRAZORPAY_KEY_ID=%s\nRAZORPAY_KEY_SECRET=%s\nRAZORPAY_WEBHOOK_SECRET=%s\nBILLING_CARD_TRIAL=true\n' "$KEY_ID" "$KEY_SECRET" "$WEBHOOK_SECRET" >> "$TMP"
chmod --reference=.env "$TMP" && chown --reference=.env "$TMP"
mv "$TMP" .env

php artisan config:cache >/dev/null
systemctl reload php8.3-fpm
php artisan horizon:terminate >/dev/null 2>&1 || true

URL=$(sed -n 's/^APP_URL=//p' .env | tail -1 | tr -d '"')
cat <<TXT

Done. Card billing is on for new sign-ups.

Last step, in the Razorpay Dashboard (same mode, test or live): Account & Settings > Webhooks > Add
  URL:    ${URL%/}/webhooks/razorpay
  Secret: $WEBHOOK_SECRET
  Events: payment.captured, payment.failed, order.paid, subscription.authenticated, subscription.charged,
          subscription.pending, subscription.halted, subscription.cancelled, subscription.completed
TXT
