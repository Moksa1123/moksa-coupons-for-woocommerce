/**
 * Coupon remarks in the block cart and checkout, and no remove link on gift items.
 *
 * Everything arrives finished from the server (cart extensions 'moksafocou-notes', see
 * CartNotes.php); this only places it. The checkout sends back which remarks were on the page, so an
 * order is not placed at a higher total that the shopper has not seen.
 */
( function () {
	'use strict';

	var wp = window.wp || {};
	var checkout = ( window.wc || {} ).blocksCheckout;
	if ( ! checkout || ! wp.element || ! wp.plugins ) {
		return;
	}
	var el = wp.element.createElement;

	function read( extensions, field ) {
		var data = extensions && extensions[ 'moksafocou-notes' ];
		return data && Array.isArray( data[ field ] ) ? data[ field ] : [];
	}

	if ( 'function' === typeof checkout.registerCheckoutFilters ) {
		checkout.registerCheckoutFilters( 'moksafocou-notes', {
			showRemoveItemLink: function ( show, extensions, args ) {
				var locked = read( args && args.cart && args.cart.extensions, 'locked' );
				var key = args && args.cartItem && args.cartItem.key;
				return locked.indexOf( key ) === -1 ? show : false;
			}
		} );
	}

	function tell( shown ) {
		var store = wp.data && wp.data.dispatch( 'wc/store/checkout' );
		if ( store && 'function' === typeof store.setExtensionData ) {
			store.setExtensionData( 'moksafocou-notes', { shown: shown } );
		}
	}

	function Notes( props ) {
		var data = props && props.extensions && props.extensions[ 'moksafocou-notes' ];
		var shown = data && 'string' === typeof data.shown ? data.shown : '';
		// Runs once the remarks and the totals of the same cart are on the page.
		wp.element.useEffect( function () {
			tell( shown );
			return function () {
				tell( '' );
			};
		}, [ shown ] );
		return read( props && props.extensions, 'notes' ).map( function ( note ) {
			return el( 'div', { key: note.code, className: 'moksafocou-cart-note' }, note.text );
		} );
	}

	if ( checkout.ExperimentalOrderMeta ) {
		wp.plugins.registerPlugin( 'moksafocou-cart-notes', {
			scope: 'woocommerce-checkout',
			render: function () {
				return el( checkout.ExperimentalOrderMeta, null, el( Notes ) );
			}
		} );
	}
}() );
