# Troubleshooting XPay for Magento

## Start with the log

1. Go to **Stores > Settings > Configuration > Sales > Payment Methods** and open **XPay**.
2. Set **Diagnostic logging** to Yes and save.
3. Reproduce the problem.
4. On your server, open the newest `var/log/xpayeg-YYYY-MM-DD.log`.

Each line holds a timestamp, the channel and level, an event name such as `order_sync.paid`, and the details. Search by the order's ID, which is the number after `order_id/` in the order page's address in the admin panel (`.../order_id/42/...`), or by an ID from the order's **Payment Information** box, which shows the session, payment intent and customer ids XPay recorded for it, and how many payment attempts were made. XPay keys, secrets, card details, and personal data are redacted before the log is written. Only the 30 newest daily files are kept.

## XPay does not appear at checkout

Check that:

- The XPay section shows your account as connected.
- The method (**XPay card**, **XPay Apple Pay**, **XPay ValU**, or **XPay Fawry**) has **Enabled** set to Yes in its own group.
- Your XPay account offers that method for your store's base currency. ValU and Fawry need an EGP base currency. Click **Refresh account details** after XPay enables a new method for you.

If XPay rejects the stored keys, connect again with **Connect test account** or **Connect live account**.

## Apple Pay does not appear or cannot start

Apple Pay must be available on your XPay account. Before you can turn it on in the **XPay Apple Pay** group, the group must show both setup steps as done:

- **XPay dashboard setup:** add your Apple Merchant ID and both certificates in your XPay dashboard. Keep certificates in XPay, not Magento.
- **Domain verification file:** register your store's exact HTTPS domain with Apple, then upload the file Apple gives you in the **XPay Apple Pay** group. The module serves it at `/.well-known/apple-developer-merchantid-domain-association.txt`.

**Save Config** to check the setup again. If the file shows as not found after uploading it, your web server, a firewall, or a security module may be blocking the `.well-known` path, or Magento may be installed in a subfolder. Apple needs the file at the root of your domain.

Follow the full guide at https://docs.xpay.app/en/plugins/magento#apple-pay

Availability also depends on the shopper's browser, device, and wallet setup. Contact XPay support if setup is complete but Apple Pay still fails.

## Connect or Go live is refused

The message on the page names the cause.

- Connecting needs your site served over HTTPS. Serve the admin panel over HTTPS; the Connect buttons stay disabled until you do.
- A message that this key is missing a permission: connect again with **Connect test account** or **Connect live account** to get a key with everything the module needs. The module needs a key that can create checkout sessions and write refunds; a key without the webhook permission still connects, and the notice says the webhook was not set up.
- A notice that the webhook could not be set up: click **Reconfigure webhook**.

## The payment fields do not load

A JavaScript optimizer, consent tool, browser extension, or strict Content Security Policy may be blocking XPay.

- Exclude the module's checkout scripts, the files under `XPayEG_Payment/js/`, from script delay, bundling, or optimization.
- Allow `https://checkout.xpay.app` for scripts, frames, and connections. Allow `https://vault.xpay.app`, `https://secure-egypt.paytabs.com`, and `https://api.xpay.app` for frames, and `https://api.xpay.app` for connections.
- Allow `https://applepay.cdn-apple.com` for scripts, frames, and fonts. XPay's script loads Apple's Apple Pay script from there when the customer selects an XPay payment method.
- Treat XPay payment fields as strictly necessary in the site's consent tool.
- Test once in a private browser window with extensions disabled.

Do not cache the Magento checkout page or the pages under `/xpayeg/`.

## The customer paid but the order is still pending

The webhook normally confirms the payment. Open the XPay section and check the webhook line.

- If it is missing or unhealthy, click **Reconfigure webhook**. It can run once a minute.
- Make sure the store is using HTTPS.
- Check that a firewall or security module is not blocking `/xpayeg/webhook/index`.
- A `401` delivery usually means the stored signing secret does not match; reconfigure the webhook.
- A `404` means this store found no order for that delivery. XPay retries it automatically.

If the shopper reaches the normal confirmation page, the module also checks the payment server-side.

## A Fawry order stays "Awaiting XPay payment"

A Fawry payment gives the shopper a reference to pay at a Fawry outlet. The order stays in this status until XPay reports the reference paid or expired. Nothing to do on your side. Do not ship before it changes.

## A refund fails

Read the message on the credit memo page, and check the log for the reason.

- ValU refunds are not supported by XPay.
- The connected account must still have permission to create refunds. If XPay says it does not, connect again with **Connect test account** or **Connect live account**.

If needed, issue the refund in the XPay dashboard. Dashboard refunds are synchronized back to Magento by webhook. See [refunds.md](refunds.md) for the common cases.

## Arabic checkout shows English payment fields

The module follows the language of the store view. Under **Stores > Settings > Configuration > General > General > Locale Options**, set **Locale** to one of the Arabic locales Magento offers (Algeria, Egypt, Kuwait, Morocco or Saudi Arabia); the module ships its Arabic text for all five. Then clear the cache under **System > Tools > Cache Management**. A payment method's title at checkout is the **Title** set in its group, which you can change for each store view: enter the Arabic title there.

## What to send to support

Send:

- The order number and the IDs shown in the order's **Payment Information** box.
- What the shopper did and what they saw.
- The approximate time and timezone.
- The `var/log/xpayeg-YYYY-MM-DD.log` file for that day.
- A screenshot of the XPay section's webhook line, and of failed webhook deliveries when the order is stuck pending.

Never send API keys, webhook secrets, or card details.
