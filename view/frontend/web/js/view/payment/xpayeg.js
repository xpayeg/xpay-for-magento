/**
 * Registers one renderer entry per XPay method code, the same static-push shape core's own
 * Magento_OfflinePayments/js/view/payment/offline-payments.js uses. The payment list view
 * instantiates a renderer only for a method the server actually reported as available, so
 * pushing all four unconditionally is safe: an unavailable method's entry is simply never used.
 */
define( [
	'uiComponent',
	'Magento_Checkout/js/model/payment/renderer-list'
], function ( Component, rendererList ) {
	'use strict';

	rendererList.push(
		{
			type: 'xpayeg_card',
			component: 'XPayEG_Payment/js/view/payment/method-renderer/xpayeg-element'
		},
		{
			type: 'xpayeg_valu',
			component: 'XPayEG_Payment/js/view/payment/method-renderer/xpayeg-element'
		},
		{
			type: 'xpayeg_fawry',
			component: 'XPayEG_Payment/js/view/payment/method-renderer/xpayeg-element'
		},
		{
			type: 'xpayeg_apple_pay',
			component: 'XPayEG_Payment/js/view/payment/method-renderer/xpayeg-element'
		}
	);

	return Component.extend( {} );
} );
