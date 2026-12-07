# Refunds

Refund an XPay payment from the order the same way you would refund any Magento order.

## Refund from Magento

1. Open the order's **Invoices** tab, open the invoice, and click **Credit Memo**. The order's own
   **Credit Memo** button creates an offline refund that XPay never sees.
2. Set the amount to refund, the full total or part of it, and click **Refund**.
3. XPay confirms the refund and the module records it as the credit memo's online refund
   transaction. The refunded amount and currency are in the order's comments and on the credit
   memo.

Refunds are stated in your store's base currency, the currency the customer was charged in,
whatever currency the shopper browsed in. XPay converts what goes back to the card itself. A refund
made in your XPay dashboard is recorded on the order automatically, usually within a minute.

A partial refund can be repeated until the order is fully refunded. Retrying a refund that got no
answer (for example after a timeout) is safe: it reuses the same request rather than charging or
refunding twice.

## Refund from the XPay dashboard

A refund issued from your XPay dashboard is copied back to Magento automatically, as an offline
credit memo on the same order, usually within a minute. The credit memo is for the refund's amount
in your store's base currency, and carries the comment "XPay dashboard refund" and the refund's id.
Magento always emails it to the customer, whereas a credit memo you make in the admin is emailed
only when **Email Copy of Credit Memo** is ticked. To stop that email, switch off Credit Memo under
**Stores > Settings > Configuration > Sales > Sales Emails**. When the refund leaves nothing more
to refund, Magento closes the order.

Nothing further to do in Magento, unless the order cannot take a credit memo (it is cancelled, on
hold, in payment review or closed, or nothing paid is left to refund), the refund is more than was
paid, or the refund is in another currency than your store's base currency. Then the order gets a
comment naming the refund, no credit memo is made and the customer is not emailed, and you record
the refund in Magento yourself.

## ValU

ValU payments cannot currently be refunded through XPay. XPay refuses the refund, the credit memo
shows its message, and nothing is recorded on the order.

## If a refund does not go through

The credit memo page shows XPay's reason, and nothing is recorded on the order. Common cases:

- "XPay gateway is not configured: payment intent for this order": the order has no recorded XPay
  payment, so there is nothing for XPay to refund. The same sentence ends in "API key" when the
  module holds no key; connect your account again.
- "Could not reach XPay to confirm this refund": the refund may still have gone through. Check the
  payment in your XPay dashboard before trying again.
- "XPay cannot refund this payment in its current state": check the payment in your XPay dashboard.
- "XPay accepted this refund and is still processing it": do not submit it again. Record the refund
  in Magento once it completes in your XPay dashboard.
- "XPay accepted the request but did not complete the refund": check the payment in your XPay
  dashboard before trying again.
- "XPay completed this refund with a different amount or currency than requested": nothing is
  recorded in Magento so the order and XPay do not disagree. Check the payment in your XPay
  dashboard before doing anything else.
- Any other message is XPay's own, followed by a link to its documentation when XPay sent one.

See [troubleshooting.md](troubleshooting.md) for what to send to support if the message alone
does not explain it.
