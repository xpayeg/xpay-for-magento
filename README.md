# XPay for Magento

Accept card, Apple Pay, ValU, and Fawry payments with XPay on your Magento checkout.

XPay provides the secure payment fields, so card details never pass through your Magento server. The module supports guest and customer checkout, Arabic, test and live accounts, and refunds from the credit memo. It runs on Magento Open Source and Adobe Commerce.

## Features

- Card, Apple Pay, ValU, and Fawry, each shown when your XPay account offers it for your store's base currency.
- Apple Pay with a guided setup: the module serves Apple's domain verification file for you and shows when setup is complete.
- One-click connection through XPay. No API key is pasted or shown.
- Automatic, signed webhook setup for reliable order updates.
- Secure payment fields on the Magento checkout.
- Test and live accounts: connect a test account first, then go live.
- Full and partial refunds from the credit memo where the payment method supports them.
- Arabic and English support.
- Redacted diagnostic logs in `var/log`.

## Requirements

- Magento Open Source or Adobe Commerce, version 2.4.6 to 2.4.9
- PHP 8.1 to 8.5, whichever your Magento version supports
- Magento's own checkout (the Luma and Blank themes); other checkouts and headless storefronts are not supported
- HTTPS on the storefront and the admin panel
- An [XPay merchant account](https://xpay.app/)

## Install and connect

1. Install the module and update Magento:

   ```bash
   composer require xpayeg/module-payment
   bin/magento module:enable XPayEG_Payment
   bin/magento setup:upgrade
   bin/magento setup:di:compile
   bin/magento setup:static-content:deploy
   ```

2. Go to **Stores > Settings > Configuration > Sales > Payment Methods** and open **XPay**.
3. Click **Connect with XPay**.
4. Sign in to XPay, choose your business, and approve the connection.
5. Return to Magento and choose which payment methods to show.

You return to Magento connected to your test account, with the webhook configured automatically. No key is pasted or shown.

## Test a payment

1. Stay connected to your test account.
2. Open the **XPay card**, **XPay ValU**, and **XPay Fawry** groups and choose which methods to show with **Enabled**.
3. Add a product to the cart and complete checkout with an XPay test payment method.
4. Confirm that the order becomes **Processing** or **Complete** in Magento.

The test payment details are available in your XPay dashboard.

## Go live

1. Click **Go live** in the XPay section.
2. Approve your live account on XPay.
3. Place a small real order and confirm that the order status updates correctly.

Going live replaces the test account's keys and webhook. A live account that is not yet activated for live payments still connects, and its **Payments** line reads **Awaiting activation**; payments stay off until XPay activates it. **Switch to a test account** returns you to a test account at any time.

## Settings

- **Account status:** appears once an account is connected. It shows whether the account is a test or a live account, the merchant name and ID when XPay sent them, the **Account**, **Payments**, and **Webhook** state, and the last webhook event.
- **Connection:** the link to your XPay dashboard and the buttons that connect, switch, refresh, reconfigure the webhook, and disconnect the account.
- **Theme:** uses automatic, light, or dark payment fields.
- **Diagnostic logging:** writes redacted payment events to `var/log`.
- **Payment methods:** a note above the payment method groups that sends you to your XPay dashboard to manage the methods your account offers.
- **Enabled:** in each method's group, shows or hides that method at checkout.
- **Title:** the name shoppers see for that method.
- **Sort Order:** the position of that method among the payment methods at checkout.
- **Minimum Order Total** and **Maximum Order Total:** the cart totals between which that method is offered.
- **XPay Apple Pay:** the group for Apple Pay, listed only when your XPay account offers it. **Enabled** can be set to Yes only after **XPay dashboard setup** and **Domain verification file** both show as done.
- **XPay dashboard setup:** shows whether your Apple Merchant ID and both certificates are added in your XPay dashboard.
- **Domain verification file:** shows whether Apple's file is reachable at your store's address.
- **Upload the file:** uploads the file Apple gives you for your domain. The module serves it, and the label changes to **Replace the uploaded file** once one is stored.

Payment methods are enabled for the merchant account in XPay first. The module then lets the store choose which available methods to offer.

## Refunds

Open the order's **Invoices** tab, open the invoice, click **Credit Memo**, and use its **Refund** button, for the full amount or part of it. Full and partial refunds are supported where the payment method allows them. ValU refunds are not currently supported by XPay. A refund made in the XPay dashboard appears on the order as an offline credit memo.

## External services

This module connects to XPay's services and cannot process payments without them.

- **api.xpay.app**: the store creates payment sessions and refunds here. It sends the order amount, currency, order number, and the customer's name, email, phone number, billing address, and shipping address. It also sends the customer's XPay customer ID when there is one, and the store's address with the order's internal ID, so XPay can match the payment to the order. The connection flow also sends the store name, URL, and icon so the merchant can identify the store before approving access.
- **checkout.xpay.app**: XPay's secure payment fields and script load from here in the customer's browser. The customer enters payment details directly into these fields. The customer's name, email, phone number, and payment information are sent to XPay to process the payment.
- **vault.xpay.app** and **secure-egypt.paytabs.com**: during a 3-D Secure challenge, or when the customer pays with ValU, the customer's browser also opens XPay's challenge page or ValU's payment provider page, where the customer completes the payment.
- **applepay.cdn-apple.com**: when the customer selects an XPay payment method, XPay's script loads Apple's Apple Pay script from here in the customer's browser. Apple's script may also load the font of its Apple Pay button from here and, in a browser that has no Apple Pay of its own, show its payment window from here.

XPay's [Terms of Service](https://xpay.app/legal-terms) and [Privacy Policy](https://xpay.app/legal-privacy) apply.

## Frequently asked questions

### Do I need HTTPS?

Yes. The connection, payment fields, and webhooks require HTTPS.

### Where do I enter API keys?

Nowhere. Click **Connect with XPay** and approve access on XPay. The module saves the required credentials without displaying them.

### How do I choose payment methods?

Enable them for the merchant account in XPay, then use the **Enabled** setting in each method's group to choose which available methods this store shows, and **Sort Order** for their order. A method shows at checkout only when your XPay account offers it for your store's base currency.

### How do I set up Apple Pay?

Apple Pay must be available on your XPay account. Add your Apple Merchant ID and certificates in your XPay dashboard, then upload Apple's domain verification file in the **XPay Apple Pay** group under **Stores > Settings > Configuration > Sales > Payment Methods**. You can turn Apple Pay on once both steps show as done. Availability also depends on the shopper's device and browser. Full guide: https://docs.xpay.app/en/plugins/magento#apple-pay

### How do I test payments?

Stay connected to your test account and use the test payment details provided in your XPay dashboard. A test account does not move real money.

### How do I configure webhooks?

The module configures them automatically when you connect. If the webhook status becomes unhealthy, click **Reconfigure webhook** in the XPay section.

### How do I troubleshoot a payment?

Set **Diagnostic logging** to Yes in the XPay section, reproduce the issue, then open the newest `var/log/xpayeg-YYYY-MM-DD.log` on your server. Secrets and personal data are redacted before the log is written, and only the 30 newest daily files are kept.

### Can I issue refunds from Magento?

Yes, when the payment method supports refunds. ValU refunds are not currently supported by XPay.

## Troubleshooting

Turn on **Diagnostic logging**, reproduce the issue, then open the newest `var/log/xpayeg-YYYY-MM-DD.log` on your server.

See the [troubleshooting guide](docs/troubleshooting.md) for common fixes. Logs are redacted before they are written and are never sent automatically.

## Support

- Module bugs and feature requests: open an issue in the public repository at github.com/xpayeg/xpay-for-magento.
- Account access, settlements, and payment-method availability: contact XPay support through your merchant dashboard.

Please read [CONTRIBUTING.md](docs/CONTRIBUTING.md) before reporting a bug. Report security issues privately as described in [SECURITY.md](docs/SECURITY.md).

## License

XPay for Magento is licensed under the [Open Software License 3.0](LICENSE).
