/**
 * One XPay method's row on Magento's checkout: extends the core default renderer
 * (Magento_Checkout/js/view/payment/default) with `redirectAfterPlaceOrder` false and takes over
 * `placeOrder()` to check the element's fields before anything is created, then place Magento's
 * order, then confirm the payment against the session the store's server creates once the order
 * exists.
 *
 * THE ORDER A PAY CLICK TAKES
 *
 *   element.check() (nothing created)
 *     -> the order is placed through core's own place-order request
 *       -> afterPlaceOrder(): POST the session endpoint, then confirm against its clientSecret
 *
 * The Pay button is locked through core's place-order state from the first accepted click, and the
 * page is blocked by the full-screen loader once the check has passed. Both are given back only on
 * a path that provably charged nothing; a success, a paid or undecided verdict and the hand-over to
 * the return page keep them. A further click while the lock is held does nothing. A wallet check
 * also collects the shopper's approval; every path that gives the lock back before the confirmation
 * starts lets that approval go too, by mounting the fields again at the displayed amount, and none
 * does once the confirmation has started.
 *
 * A click never places a second order: once this row holds a placed order and its session, a
 * further click checks the fields again and confirms against the SAME session instead of running
 * Magento's place-order request a second time.
 *
 * Mounting happens through Magento's own `afterRender` binding on the template's mount point,
 * inside a Knockout `if` on `mountRequested`. That turns true the first time this row is
 * selected, or at once when it is selected already, and never turns false: the fields are
 * created once, when the shopper first picks the method, and kept, with whatever was typed,
 * while another method is picked and this one again.
 */
define( [
	'jquery',
	'ko',
	'Magento_Checkout/js/view/payment/default',
	'Magento_Checkout/js/model/quote',
	'Magento_Checkout/js/model/payment/additional-validators',
	'uiLayout',
	'Magento_Checkout/js/model/full-screen-loader',
	'Magento_Checkout/js/action/redirect-on-success',
	'XPayEG_Payment/js/model/xpay-elements'
], function ( $, ko, Component, quote, additionalValidators, layout, fullScreenLoader, redirectOnSuccessAction, XPayEGElements ) {
	'use strict';

	// A notice stays until the next Pay or until the fields report ready, so the row's messages
	// component gets the largest delay a browser timer accepts (a larger one fires at once).
	var MESSAGE_STAYS_MS = 2147483647;

	return Component.extend( {
		defaults: {
			template: 'XPayEG_Payment/payment/xpayeg-element',
			redirectAfterPlaceOrder: false
		},

		/** @type {?Object} The mounted XPayEGElements handle for this row. */
		elementsHandle: null,

		/** @type {?Object} This row's own subscription to the quote's totals, created in initObservable(). */
		totalsSubscription: null,

		/** @type {?Function} Knockout observable: true once this row has been selected. */
		mountRequested: null,

		/** @type {?Object} This row's own subscription to the selected method, created in initObservable(). */
		selectionSubscription: null,

		/** Holds a placed order and its session, so a click confirms rather than places again. */
		hasPlacedOrder: false,

		/** @type {string} The clientSecret the Session endpoint most recently handed back. */
		clientSecret: '',

		/** @type {number} The placed order's base grand total in minor units, from the last session answer. */
		orderAmount: 0,

		/** @type {string} The placed order's base currency, from the last session answer. */
		orderCurrency: '',

		initObservable: function () {
			this._super();
			this.totalsSubscription = quote.totals.subscribe( this.onTotalsChanged, this );
			this.mountRequested = ko.observable( this.isChecked() === this.getCode() );
			this.selectionSubscription = this.isChecked.subscribe( this.onSelectionChanged, this );
			return this;
		},

		/**
		 * The row asks for its fields the first time it is selected and never takes the request
		 * back, so the template renders the mount point once.
		 *
		 * @param {?string} code The selected method's code.
		 */
		onSelectionChanged: function ( code ) {
			if ( code === this.getCode() ) {
				this.mountRequested( true );
			}
		},

		/**
		 * Core's own messages component for this row, kept on screen until the next Pay or ready.
		 *
		 * @return {Object} Chainable.
		 */
		createMessagesComponent: function () {
			layout( [ {
				parent: this.name,
				name: this.name + '.messages',
				displayArea: 'messages',
				component: 'Magento_Ui/js/view/messages',
				config: {
					messageContainer: this.messageContainer,
					hideTimeout: MESSAGE_STAYS_MS
				}
			} ] );

			return this;
		},

		/**
		 * Magento calls this, then destroy(), on a row it removes when it replaces the payment
		 * method list; the default renderer releases only its own billing-address listener, so
		 * the totals and selection subscriptions and the mounted fields are released here.
		 */
		disposeSubscriptions: function () {
			this._super();
			this.totalsSubscription.dispose();
			this.selectionSubscription.dispose();
			if ( this.elementsHandle ) {
				this.elementsHandle.destroy();
				this.elementsHandle = null;
			}
		},

		/**
		 * This row's own server config, read from `window.checkoutConfig.payment.<code>`,
		 * populated by XPayEG\Payment\Model\Ui\ConfigProvider.
		 *
		 * @return {Object}
		 */
		methodConfig: function () {
			return ( window.checkoutConfig.payment || {} )[ this.getCode() ] || {};
		},

		/**
		 * Minor units for a decimal amount, at the base currency's own precision -- read from the
		 * quote's own base price format rather than assumed, so a three-decimal currency is not
		 * silently short by a factor of ten -- by the rule the server converts the order total
		 * with, so the fields show what the session charges.
		 *
		 * @param {number} amount Decimal amount.
		 * @return {number}
		 */
		toMinorUnits: function ( amount ) {
			return XPayEGElements.toMinorUnits( amount, quote.getBasePriceFormat().precision );
		},

		/**
		 * The amount the shopper is charged, in decimal units: the totals payload's top-level
		 * `base_grand_total`. Magento states this amount to the shopper as "You will be charged
		 * for", and it includes tax at every supported version, while the top-level `grand_total`
		 * leaves tax out on older releases. Zero when the payload carries none: the mount then
		 * reports the row unavailable rather than showing a wrong amount.
		 *
		 * @return {number}
		 */
		chargedAmount: function () {
			var totals = quote.totals() || {};
			return totals.base_grand_total || 0;
		},

		/**
		 * Mount this row's XPay fields, called once by the template's afterRender binding with the
		 * real mount-point node.
		 *
		 * @param {Object} node The mount point.
		 */
		mountElement: function ( node ) {
			var config = this.methodConfig();
			var totals = quote.totals() || {};
			var self = this;

			this.elementsHandle = XPayEGElements.mount( {
				node: node,
				amount: this.toMinorUnits( this.chargedAmount() ),
				currency: totals.base_currency_code || '',
				paymentMethodTypes: config.paymentMethodTypes,
				walletTypes: config.walletTypes,
				// This row already draws the method's own logo and title (the template's radio
				// and label), so the fields render the form alone.
				layout: 'tabs',
				publishableKey: config.publishableKey,
				sdkUrl: config.sdkUrl,
				colorMode: config.colorMode,
				locale: config.locale,
				i18n: config.i18n || {},
				onReady: function () {
					self.showMessage( '' );
				},
				onError: function ( message ) {
					self.showMessage( message || ( config.i18n && config.i18n.unavailable ) || '' );
				},
				onUnavailable: function () {
					self.showMessage( ( config.i18n && config.i18n.unavailable ) || '' );
				}
			} );
		},

		/**
		 * Keeps the displayed amount in step with the quote's own totals whenever they change
		 * and this row has not already placed its order. The library itself refuses to change
		 * the amount while a payment is in flight, and once the order is placed the total cannot
		 * move again regardless -- a placed order's grand total never changes.
		 */
		onTotalsChanged: function () {
			if ( ! this.elementsHandle || this.hasPlacedOrder ) {
				return;
			}
			var totals = quote.totals() || {};
			this.elementsHandle.setAmount( this.toMinorUnits( this.chargedAmount() ), totals.base_currency_code || '' );
		},

		/**
		 * Replaces what the row's message region shows. An empty message clears it.
		 *
		 * @param {string} message
		 */
		showMessage: function ( message ) {
			this.messageContainer.clear();
			if ( message ) {
				this.messageContainer.addErrorMessage( { message: message } );
			}
		},

		/** Gives the Pay button back. */
		unlock: function () {
			this.isPlaceOrderActionAllowed( true );
		},

		/**
		 * The browser's own leave-page prompt, shown while a payment is in flight. It is asked for
		 * with preventDefault, and returnValue is set as well for the browsers that do not act on
		 * preventDefault alone.
		 *
		 * @param {Event} event
		 */
		warnBeforeLeaving: function ( event ) {
			event.preventDefault();
			event.returnValue = true;
		},

		/** Gives the Pay button and the page back after the loader was started. */
		release: function () {
			window.removeEventListener( 'beforeunload', this.warnBeforeLeaving );
			fullScreenLoader.stopLoader();
			this.unlock();
		},

		/**
		 * Lets go of the approval a wallet check collected, when no confirmation will use it. The
		 * fields decide whether there is one: a card check holds nothing, so a card row is never
		 * remounted.
		 */
		releaseApproval: function () {
			if ( this.elementsHandle ) {
				this.elementsHandle.cancelPreparation();
			}
		},

		/** Gives the Pay button and the page back on a path that ended before the confirmation began. */
		releaseBeforeConfirm: function () {
			this.releaseApproval();
			this.release();
		},

		/**
		 * Take over place order.
		 *
		 * @param {Object} data  The default renderer's own getData() result.
		 * @param {Event}  [event] The click event, when called from the template's button.
		 * @return {boolean}
		 */
		placeOrder: function ( data, event ) {
			var self = this;
			var attempt = this.elementsHandle;
			var i18n = this.methodConfig().i18n || {};

			if ( event ) {
				event.preventDefault();
			}

			// The same gate core's own place order uses: a payment in flight, or no billing
			// address yet, ignores the click.
			if ( true !== this.isPlaceOrderActionAllowed() ) {
				return false;
			}

			if ( ! attempt ) {
				this.showMessage( i18n.notReady || '' );
				return false;
			}

			if ( ! this.validate() || ! additionalValidators.validate() ) {
				return false;
			}

			// Held until the page navigates, or until a path that provably charged nothing gives
			// it back. Core's own flow re-enables it as soon as the place-order request ends,
			// which is why this renderer does not hand the click to it.
			this.isPlaceOrderActionAllowed( false );
			this.showMessage( '' );

			attempt.check().then( function ( problem ) {
				if ( problem ) {
					self.unlock();
					self.showMessage( problem );
					return;
				}
				if ( self.elementsHandle !== attempt || self.isChecked() !== self.getCode() ) {
					// The shopper moved on while an approval was pending: nothing is placed, and an
					// approval already collected is let go.
					attempt.cancelPreparation();
					self.unlock();
					return;
				}
				self.startPayment();
			} );

			return true;
		},

		/**
		 * The check passed: block the page and warn before it is left, then place the order if
		 * this row holds none yet, then fetch the session and confirm.
		 */
		startPayment: function () {
			var self = this;

			fullScreenLoader.startLoader();
			window.addEventListener( 'beforeunload', this.warnBeforeLeaving );

			if ( this.hasPlacedOrder ) {
				this.confirmPlacedOrder();
				return;
			}

			this.getPlaceOrderDeferredObject()
				.done( function () {
					self.afterPlaceOrder();
				} )
				.fail( function () {
					// The request already put core's message in this row's container.
					self.releaseBeforeConfirm();
				} );
		},

		/**
		 * The order now exists: ask the store's own server for this order's session, then
		 * confirm against it.
		 */
		afterPlaceOrder: function () {
			this.hasPlacedOrder = true;
			this.confirmPlacedOrder();
		},

		/**
		 * Ask the session endpoint for this placed order's session, then confirm against it --
		 * run right after Magento's own place-order request, and again on every later click
		 * while this row still holds a placed order but no session. The session endpoint is safe
		 * to call any number of times for the same order -- a stored, still-open session is
		 * reused, never recreated -- so a click that lands after an earlier session request
		 * failed -- an unreachable platform or a refused session -- retries it here rather than
		 * leaving the shopper stuck with nothing to confirm against.
		 */
		confirmPlacedOrder: function () {
			var self = this;
			var i18n = this.methodConfig().i18n || {};

			if ( this.clientSecret ) {
				this.confirmSession();
				return;
			}

			// Two-argument then: only a failed session request is read as "no session". A failure
			// after the confirm has begun must never unlock the button.
			this.postSession().then(
				function ( response ) {
					if ( response && response.paid ) {
						// Already paid: nothing will be confirmed, so an approval collected for it
						// goes before the page is sent on.
						self.releaseApproval();
						self.navigateToReturnUrl();
						return null;
					}
					self.clientSecret = ( response && response.clientSecret ) || '';
					self.orderAmount = ( response && response.amount ) || 0;
					self.orderCurrency = ( response && response.currency ) || '';
					return self.confirmSession();
				},
				function () {
					self.showMessage( i18n.notStarted || '' );
					self.releaseBeforeConfirm();
				}
			);
		},

		/**
		 * @return {jQuery.Deferred}
		 */
		postSession: function () {
			return $.ajax( {
				url: this.methodConfig().sessionUrl,
				type: 'POST',
				dataType: 'json',
				data: {}
			} );
		},

		/**
		 * Confirm this row's session, then decide what the shopper sees next.
		 *
		 * @return {Promise}
		 */
		confirmSession: function () {
			var self = this;
			var i18n = this.methodConfig().i18n || {};

			if ( ! this.clientSecret || ! this.elementsHandle ) {
				this.showMessage( i18n.notStarted || '' );
				this.releaseBeforeConfirm();
				return Promise.resolve();
			}

			// Nothing gathered here about the shopper: the order's own billing address, already
			// richer than anything this page could re-collect, was sent when the session was
			// created.
			return this.elementsHandle.confirm( this.clientSecret, {} ).then( function ( outcome ) {
				return self.handleConfirmOutcome( outcome );
			} );
		},

		/**
		 * @param {Object} outcome Result of XPayEGElements confirm().
		 * @return {?Promise}
		 */
		handleConfirmOutcome: function ( outcome ) {
			var self = this;
			var i18n = this.methodConfig().i18n || {};

			if ( outcome && 'amount_reconfirmation_required' === outcome.code ) {
				// The library refused because the charge would not match the displayed amount;
				// nothing was charged and nothing is retried. The cart is gone, so the real total
				// is the one the session answer stated for the placed order.
				if ( this.orderAmount > 0 && this.elementsHandle ) {
					this.elementsHandle.setAmount( this.orderAmount, this.orderCurrency );
				}
				this.release();
				this.showMessage( XPayEGElements.refusalMessage( i18n, outcome.code ) );
				return null;
			}

			if ( XPayEGElements.confirmed( outcome ) ) {
				this.navigateToReturnUrl();
				return null;
			}

			return XPayEGElements.settleVerdict( function () {
				return self.askOutcome();
			} ).then( XPayEGElements.outcomeKind ).then( function ( kind ) {
				if ( 'failed' !== kind ) {
					// Paid, or undecided: the money may be moving, so the shopper goes to the
					// return page with the lock and the loader held.
					self.navigateToReturnUrl();
					return;
				}
				// XPay is certain nothing moved: the same order and session are still there.
				self.release();
				self.showMessage( ( outcome && outcome.message ) || i18n.notCompleted || '' );
			} );
		},

		/**
		 * Ask the outcome endpoint for this order's verdict.
		 *
		 * @return {Promise<string>}
		 */
		askOutcome: function () {
			return $.ajax( {
				url: this.methodConfig().outcomeUrl,
				type: 'POST',
				dataType: 'json',
				data: {}
			} ).then( function ( response ) {
				return ( response && response.verdict ) || 'unknown';
			} ).catch( function () {
				return 'unknown';
			} );
		},

		navigateToReturnUrl: function () {
			// The redirect is the page's own, not the shopper leaving.
			window.removeEventListener( 'beforeunload', this.warnBeforeLeaving );
			redirectOnSuccessAction.execute();
		}
	} );
} );
