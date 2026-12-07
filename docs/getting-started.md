# Getting started with XPay for Magento

## Install

```bash
composer require xpayeg/module-payment
bin/magento module:enable XPayEG_Payment
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy
```

## Connect your account

1. In the admin panel, go to **Stores > Settings > Configuration > Sales > Payment Methods**.
2. Open the **XPay** section.
3. Click **Connect with XPay**. You are sent to XPay's own sign-in and consent page; nothing is typed into Magento. Sign in, choose your business, and approve the connection.

You return to Magento connected to your test account, with the webhook configured automatically. The section shows your merchant name, whether it is a **Test account** or a **Live account**, and the **Account**, **Payments**, and **Webhook** lines, so you can see whether XPay can reach your store. No API key or secret ever appears on this screen, because there is nowhere to type one.

## Which payment methods appear

Card, Apple Pay, ValU, and Fawry each show up as their own payment method at checkout. A method's group is listed only when your connected account can charge that method in at least one currency; before the account has been read, the card, ValU, and Fawry groups are listed and Apple Pay's is not. Each group opens with the method's one-sentence description, the same text shoppers see at checkout. A method appears at checkout only when it is on and your connected XPay account offers it for your store's base currency. Shoppers who browse in another currency see prices converted at your store's own rate, and pay the base amount Magento shows as "You will be charged for". That converted price is an estimate, so keep its rate current: set Scheduled Import Settings to a daily frequency in **Stores > Settings > Configuration > General > Currency Setup**, or type the rate yourself in Stores > Currency > Currency Rates. Card, ValU, and Fawry are on by default once you connect; switch one off with **Enabled** in its own group: **XPay card**, **XPay ValU**, or **XPay Fawry**. Apple Pay stays off until its setup is complete. If your account adds a method later, click **Refresh account details** to pick it up without reconnecting.

Under **XPay**, **Theme** sets how the payment fields look: **Automatic** matches your checkout theme, or choose **Light** or **Dark**. Everything else about their appearance comes from the branding in your XPay dashboard.

## Test a payment

While connected to a test account, place an order as a guest or a customer and pay with one of XPay's test payment details, which are available in your XPay dashboard. The order is created immediately in **Pending Payment**. Once XPay confirms the payment, the module moves it to **Processing**, attaches the invoice, and sends the order confirmation email.

A Fawry payment works differently: the shopper receives a payment reference to pay later. The order shows **Awaiting XPay payment** until XPay reports the reference paid, then it completes on its own.

## Go live

When you are ready to take real payments:

1. Click **Go live** in the XPay section.
2. Approve your live account on XPay.
3. Place a small real order and confirm that the order status updates correctly.

Going live replaces the test account's keys and webhook. A live account that is not yet activated for live payments still connects, and its **Payments** line reads **Awaiting activation**; payments stay off until XPay activates it. **Switch to a test account** returns you to a test account at any time, so you can keep testing meanwhile. **Disconnect** removes the connection entirely: no XPay method shows at checkout until you connect again.

## Next

- Refunds, full or partial: [refunds.md](refunds.md), also at https://github.com/xpayeg/xpay-for-magento/blob/main/docs/refunds.md
- Where to look when something does not work: [troubleshooting.md](troubleshooting.md), also at https://github.com/xpayeg/xpay-for-magento/blob/main/docs/troubleshooting.md
