// Shows OhnPay in the Checkout block. The payment itself starts on the server
// (Gateway::process_payment), which answers with the page to go to.
( function () {
	const { registerPaymentMethod } = window.wc.wcBlocksRegistry;
	const { getSetting } = window.wc.wcSettings;
	const { createElement } = window.wp.element;
	const { decodeEntities } = window.wp.htmlEntities;

	const settings = getSetting( 'ohnpay_data', {} );
	const title = decodeEntities( settings.title || 'OhnPay' );
	const content = createElement( 'div', null, decodeEntities( settings.description || '' ) );

	registerPaymentMethod( {
		name: 'ohnpay',
		label: createElement( 'span', null, title ),
		ariaLabel: title,
		content,
		edit: content,
		canMakePayment: () => true,
		supports: {
			features: settings.supports || [ 'products' ],
		},
	} );
} )();
