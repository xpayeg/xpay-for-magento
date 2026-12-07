/**
 * Feedback for the connection panel's buttons while their request runs. A button that starts a
 * Connect is disabled and reads "Connecting…" while the page goes to XPay; the Reconfigure webhook
 * button is disabled while its request runs, and keeps its text.
 *
 * The click itself is posted by Magento's own post module, which listens on the document and
 * skips a button that is already disabled when the click reaches the document. The change is
 * therefore made after this click has been handled, never inside it. The Disconnect button is
 * left alone: it asks for a confirmation first, and a button disabled by the click would stay
 * disabled when the merchant cancels.
 */
define( [
	'mage/translate'
], function ( $t ) {
	'use strict';

	var CONNECT_BUTTON = 'button[data-xpayeg-connect]';
	var RECONFIGURE_BUTTON = 'button[data-xpayeg-reconfigure]';

	/**
	 * @param {Object} config Unused.
	 * @param {HTMLElement} element The connection panel.
	 */
	return function ( config, element ) {
		element.addEventListener( 'click', function ( event ) {
			var connect = event.target.closest( CONNECT_BUTTON );
			var reconfigure;

			if ( connect ) {
				setTimeout( function () {
					connect.disabled = true;
					connect.textContent = $t( 'Connecting…' );
				}, 0 );
				return;
			}

			reconfigure = event.target.closest( RECONFIGURE_BUTTON );

			if ( reconfigure ) {
				setTimeout( function () {
					reconfigure.disabled = true;
				}, 0 );
			}
		} );
	};
} );
