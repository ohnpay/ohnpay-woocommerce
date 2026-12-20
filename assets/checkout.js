// Opens OhnPay's checkout on the order's payment page (PaymentPage), as a modal
// or inline. Whatever keeps it from opening, the customer goes to OhnPay's own
// page. What the checkout reports only says when to look: the server reads the
// result from OhnPay when the browser opens the return URL.
( function () {
	const SHOW_RESULT_MS = 2000; // Long enough to see that the payment went through.

	const root = document.querySelector( '.ohnpay-checkout' );
	if ( ! root ) {
		return;
	}

	const { mode, paymentUrl, returnUrl, locale } = root.dataset;
	const frame = root.querySelector( '.ohnpay-checkout-frame' );
	const button = root.querySelector( '.ohnpay-checkout-open' );

	const goToOhnPay = () => window.location.assign( paymentUrl );
	const goToOrder = () => window.location.assign( returnUrl );

	function open() {
		let status = null;
		button.hidden = true;

		const options = {
			paymentUrl,
			mode,
			onStatus( event ) {
				status = event.status;
				// In REVIEW the checkout itself tells the customer to wait.
				if ( [ 'PAID', 'EXPIRED', 'CANCELLED' ].includes( status ) ) {
					window.setTimeout( goToOrder, SHOW_RESULT_MS );
				}
			},
			onClose() {
				if ( status === null || status === 'PENDING' ) {
					button.hidden = false;
				} else {
					goToOrder();
				}
			},
			// Such as a site that may not embed the checkout.
			onError: goToOhnPay,
		};
		if ( mode === 'inline' ) {
			options.container = frame;
			frame.hidden = false;
		}

		try {
			window.OhnPay( { locale } ).checkout( options );
		} catch ( error ) {
			goToOhnPay();
		}
	}

	button.addEventListener( 'click', open );
	open();
} )();
