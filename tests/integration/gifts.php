<?php
/**
 * Free gifts: out of stock, removed by the shopper, and next to offers that count items.
 *
 * Needs a throwaway WordPress with WooCommerce and this plugin, with free gifts, auto-apply, Buy X
 * Get Y and Nth-item on:
 *   wp eval-file tests/integration/gifts.php setup
 *   wp eval-file tests/integration/gifts.php run
 *
 * Exit status 1 when a case does not match.
 *
 * @package Moksafocou\Tests
 */

use Moksafocou\Coupon\CartNotes;
use Moksafocou\Modules\AutoApply\AutoApplyMeta;
use Moksafocou\Modules\Bogo\BogoMeta;
use Moksafocou\Modules\NthItem\NthItemMeta;

add_filter( 'pre_wp_mail', '__return_true' );
wc_load_cart();
$mfc_fail    = 0;
$mfc_same    = static function ( string $label, $got, $want ) use ( &$mfc_fail ): void {
	$ok        = is_numeric( $want ) ? abs( (float) $got - (float) $want ) < 0.005 : $got === $want;
	$mfc_fail += $ok ? 0 : 1;
	echo $ok ? 'ok   ' : 'FAIL ', $label, $ok ? '' : ' got ' . wp_json_encode( $got, JSON_UNESCAPED_UNICODE ) . ' want ' . wp_json_encode( $want, JSON_UNESCAPED_UNICODE ), PHP_EOL;
};
$mfc_product = static function ( string $sku, float $price ): int {
	$id = wc_get_product_id_by_sku( $sku );
	if ( $id ) {
		return $id;
	}
	$product = new WC_Product_Simple();
	$product->set_name( $sku );
	$product->set_sku( $sku );
	$product->set_regular_price( (string) $price );
	return $product->save();
};
$main        = $mfc_product( 'gf-main', 1280 );
$gift        = $mfc_product( 'gf-gift', 500 );
$mfc_stock   = static function ( ?int $qty, string $backorders = 'no' ) use ( $gift ): void {
	$product = wc_get_product( $gift );
	$product->set_manage_stock( null !== $qty );
	$product->set_backorders( $backorders );
	if ( null === $qty ) {
		$product->set_stock_status( 'instock' );
	} else {
		$product->set_stock_quantity( $qty );
	}
	$product->save();
};
$mfc_coupon  = static function ( string $code, string $type, float $amount, array $meta = array() ): int {
	$id = wc_get_coupon_id_by_code( $code );
	if ( $id ) {
		return $id;
	}
	$coupon = new WC_Coupon();
	$coupon->set_props( array( 'code' => $code, 'discount_type' => $type, 'amount' => $amount ) );
	foreach ( $meta as $key => $value ) {
		$coupon->update_meta_data( $key, $value );
	}
	return $coupon->save();
};
$mfc_gift    = static fn( int $qty ): array => array( '_moksafocou_gift_enabled' => 'yes', '_moksafocou_gift_product_id' => (string) $gift, '_moksafocou_gift_qty' => (string) $qty, '_moksafocou_gift_mode' => 'free' );
$mfc_coupon( 'gf-only', 'fixed_cart', 0, $mfc_gift( 1 ) );
$mfc_coupon( 'gf-two', 'fixed_cart', 0, $mfc_gift( 2 ) );
$mfc_coupon( 'gf-100', 'fixed_cart', 100, $mfc_gift( 1 ) );
$mfc_coupon( 'gf-pct', 'percent', 10, $mfc_gift( 1 ) );
$mfc_coupon( 'gf-ship', 'fixed_cart', 0, $mfc_gift( 1 ) + array( '_moksafocou_ship_mode' => 'free' ) );
$mfc_auto100 = $mfc_coupon( 'gf-auto100', 'fixed_cart', 100, $mfc_gift( 1 ) );
if ( ! wc_get_coupon_id_by_code( 'gf-nthgift' ) ) {
	NthItemMeta::write( $mfc_coupon( 'gf-nthgift', NthItemMeta::TYPE, 0, $mfc_gift( 1 ) ), NthItemMeta::sanitize( array( 'n' => 2, 'reward_mode' => 'free' ) ) );
}
if ( ! wc_get_coupon_id_by_code( 'gf-bogogift' ) ) {
	BogoMeta::write( $mfc_coupon( 'gf-bogogift', BogoMeta::TYPE, 0, $mfc_gift( 1 ) ), BogoMeta::sanitize( array( 'trigger_product_ids' => array( $main ), 'reward_product_ids' => array( $mfc_product( 'gf-reward', 300 ) ), 'reward_mode' => 'free', 'deal_mode' => 'once' ) ) );
}
$mfc_auto = $mfc_coupon( 'gf-auto', 'fixed_cart', 0, $mfc_gift( 1 ) );
if ( ! wc_get_coupon_id_by_code( 'gf-nth' ) ) {
	NthItemMeta::write( $mfc_coupon( 'gf-nth', NthItemMeta::TYPE, 0 ), NthItemMeta::sanitize( array( 'n' => 2, 'reward_mode' => 'free' ) ) );
	BogoMeta::write( $mfc_coupon( 'gf-bogo', BogoMeta::TYPE, 0 ), BogoMeta::sanitize( array( 'trigger_product_ids' => array( $main ), 'reward_product_ids' => array( $gift ), 'reward_mode' => 'free', 'deal_mode' => 'once' ) ) );
}
if ( 'setup' === ( $args[0] ?? '' ) ) {
	return;
}

$cart      = WC()->cart;
$mfc_shop  = static function ( int $qty, string ...$codes ) use ( $cart, $main ): void {
	$cart->empty_cart();
	wc_clear_notices();
	$cart->add_to_cart( $main, $qty );
	foreach ( $codes as $code ) {
		$cart->apply_coupon( $code );
	}
	$cart->calculate_totals();
};
$mfc_gifts = static function () use ( $cart ): int {
	$n = 0;
	foreach ( $cart->get_cart() as $item ) {
		$n += empty( $item['moksafocou_gift'] ) ? 0 : (int) $item['quantity'];
	}
	return $n;
};
$mfc_notes = static fn(): array => array_column( CartNotes::data()['notes'], 'code' );
$mfc_state = static fn(): array => array( (float) $cart->get_total( 'edit' ), $mfc_gifts(), implode( ',', $cart->get_applied_coupons() ), $mfc_notes() );

// What the classic checkout does when the shopper places an order.
$mfc_place = static function (): void {
	do_action( 'woocommerce_check_cart_items' );
	$errors = new WP_Error();
	do_action( 'woocommerce_after_checkout_validation', array(), $errors );
	foreach ( $errors->get_error_messages() as $message ) {
		wc_add_notice( $message, 'error' );
	}
};

$mfc_stock( null );
$mfc_shop( 2, 'gf-100' );
$mfc_same( 'in stock', $mfc_state(), array( 2460.0, 1, 'gf-100', array() ) );
$cart->calculate_totals();
$mfc_same( 'calculated again: still one gift', $mfc_state(), array( 2460.0, 1, 'gf-100', array() ) );
$mfc_same( 'gift cannot be removed in the block cart', count( CartNotes::data()['locked'] ), 1 );
$cart->remove_cart_item( CartNotes::data()['locked'][0] );
$mfc_same( 'removed anyway: put back', $mfc_state(), array( 2460.0, 1, 'gf-100', array() ) );
$cart->remove_coupon( 'gf-100' );
$cart->calculate_totals();
$mfc_same( 'coupon removed: gift leaves', $mfc_state(), array( 2560.0, 0, '', array() ) );

// A coupon with a gift cannot be used while the gift is out of stock, whatever else it gives.
$mfc_errors = static fn(): int => count( wc_get_notices( 'error' ) );
$mfc_reward = $mfc_product( 'gf-reward', 300 );
foreach ( array( 'gf-only' => 2560, 'gf-100' => 2460, 'gf-pct' => 2304, 'gf-ship' => 2560, 'gf-nthgift' => 1280, 'gf-bogogift' => 2560 ) as $code => $with ) {
	$full = 'gf-bogogift' === $code ? 2860.0 : 2560.0;
	$fill = static function ( string ...$codes ) use ( $mfc_shop, $cart, $code, $mfc_reward ): void {
		$mfc_shop( 2 );
		if ( 'gf-bogogift' === $code ) {
			$cart->add_to_cart( $mfc_reward, 1 );
		}
		foreach ( $codes as $c ) {
			$cart->apply_coupon( $c );
		}
		$cart->calculate_totals();
	};
	$mfc_stock( 0 );
	$fill( $code );
	$mfc_same( "$code, out of stock: refused", $mfc_state(), array( $full, 0, '', array() ) );
	$mfc_same( "$code, out of stock: says why", $mfc_errors(), 1 );
	$mfc_stock( 1 );
	$fill( $code );
	$mfc_same( "$code, last one", $mfc_state(), array( (float) $with, 1, $code, array() ) );
	$cart->calculate_totals();
	$mfc_same( "$code, the last one is the gift itself", $mfc_state(), array( (float) $with, 1, $code, array() ) );
	$used = ( new WC_Coupon( $code ) )->get_usage_count();
	$mfc_stock( 0 );
	$mfc_place();
	$mfc_same( "$code, ran out at checkout: coupon and gift leave", $mfc_state(), array( $full, 0, '', array( $code ) ) );
	$mfc_same( "$code, ran out at checkout: stopped once", $mfc_errors(), 1 );
	wc_clear_notices();
	$mfc_place();
	$mfc_same( "$code, second try goes through", $mfc_errors(), 0 );
	$mfc_same( "$code: not used up", ( new WC_Coupon( $code ) )->get_usage_count(), $used );
	$mfc_stock( 1 );
	$cart->calculate_totals();
	$mfc_same( "$code, back in stock: not put back by itself", $mfc_state(), array( $full, 0, '', array( $code ) ) );
	$cart->apply_coupon( $code );
	$cart->calculate_totals();
	$mfc_same( "$code, applied again", $mfc_state(), array( (float) $with, 1, $code, array() ) );
	// It runs out while the shopper is elsewhere: the order is still stopped once.
	$mfc_stock( 0 );
	wc_clear_notices();
	$cart->calculate_totals();
	do_action( 'woocommerce_check_cart_items' ); // Only looks at the cart: the order is still to be stopped.
	$mfc_same( "$code, ran out earlier: told next to the totals", array( $mfc_state(), $mfc_errors() ), array( array( $full, 0, '', array( $code ) ), 0 ) );
	$mfc_place();
	$mfc_same( "$code, ran out earlier: stopped before the order", $mfc_errors(), 1 );
	$cart->empty_cart();
	$mfc_same( "$code, cart emptied: nothing left to tell", $mfc_notes(), array() );
}

// Classic checkout in two tabs: the second one still shows the old total.
$mfc_field = static function (): string {
	ob_start();
	Moksafocou\Modules\FreeGift\GiftHandler::shown_field();
	return preg_match( '/value="([^"]*)"/', (string) ob_get_clean(), $found ) ? $found[1] : '';
};
$mfc_send  = static function ( string $shown, ?string $page = null ) use ( $mfc_place, $mfc_errors ): int {
	$_POST = array( 'woocommerce-process-checkout-nonce' => wp_create_nonce( 'woocommerce-process_checkout' ), 'moksafocou_gift_shown' => $shown, 'moksafocou_gift_page' => $page ?? bin2hex( random_bytes( 8 ) ) );
	wc_clear_notices();
	$mfc_place();
	$_POST = array();
	return $mfc_errors();
};
$mfc_stock( 1 );
$mfc_shop( 2, 'gf-100' );
$mfc_old = $mfc_field();
$mfc_same( 'two tabs, in stock: not stopped', $mfc_send( $mfc_old ), 0 );
$mfc_stock( 0 );
$mfc_same( 'two tabs, first: stopped', $mfc_send( $mfc_old ), 1 );
$mfc_new = $mfc_field();
$mfc_same( 'two tabs, second with the old total: stopped', $mfc_send( $mfc_old ), 1 );
$mfc_same( 'two tabs, updated: goes through', $mfc_send( $mfc_new ), 0 );
$mfc_same( 'two tabs, the old page is stopped every time', $mfc_send( $mfc_old ), 1 );
$mfc_same( 'classic checkout without the field: told already', $mfc_send( 'not a state' ), 0 );
$mfc_stock( 1 );
$cart->apply_coupon( 'gf-100' );
$cart->calculate_totals();
$mfc_same( 'two tabs, applied again: not stopped', $mfc_send( $mfc_new ), 0 );

// A checkout whose order review is never drawn again keeps sending its first state.
$mfc_tab_a = str_repeat( 'a', 16 );
$mfc_tab_b = str_repeat( 'b', 16 );
$mfc_stock( 1 );
$mfc_shop( 2, 'gf-100' );
$mfc_old = $mfc_field();
$mfc_same( 'page never updated, in stock: not stopped', $mfc_send( $mfc_old, $mfc_tab_a ), 0 );
$mfc_stock( 0 );
$mfc_same( 'page never updated: stopped and told', $mfc_send( $mfc_old, $mfc_tab_a ), 1 );
$mfc_same( 'page never updated: then goes through', $mfc_send( $mfc_old, $mfc_tab_a ), 0 );
$mfc_same( 'another page with the old total: stopped', $mfc_send( $mfc_old, $mfc_tab_b ), 1 );
$mfc_same( 'another page: then goes through', $mfc_send( $mfc_old, $mfc_tab_b ), 0 );
$mfc_stock( 1 );
$cart->apply_coupon( 'gf-100' );
$cart->calculate_totals();
$mfc_stock( 0 );
$mfc_same( 'page never updated, coupon left once more: stopped again', $mfc_send( $mfc_old, $mfc_tab_a ), 1 );
$mfc_same( 'page never updated, once more: then goes through', $mfc_send( $mfc_old, $mfc_tab_a ), 0 );
foreach ( array( 'without a name' => '', 'with an odd name' => 'x' ) as $label => $name ) {
	$mfc_stock( 1 );
	$cart->apply_coupon( 'gf-100' );
	$cart->calculate_totals();
	$mfc_stock( 0 );
	$mfc_same( "page $label: stopped once", array( $mfc_send( $mfc_old, $name ), $mfc_send( $mfc_old, $name ) ), array( 1, 0 ) );
}

// Only the coupon with the gift leaves.
$mfc_coupon( 'gf-other', 'fixed_cart', 100 );
$mfc_stock( 1 );
$mfc_shop( 2, 'gf-pct', 'gf-other' );
$mfc_stock( 0 );
$cart->calculate_totals();
$mfc_same( 'another coupon stays', $mfc_state(), array( 2460.0, 0, 'gf-other', array( 'gf-pct' ) ) );

// The cart refuses the gift for another reason: the same, and it is tried again once the cart changes.
$mfc_stock( null );
$mfc_refuse = static fn( $ok, $product_id ) => $product_id === $gift ? false : $ok;
add_filter( 'woocommerce_add_to_cart_validation', $mfc_refuse, 10, 2 );
$mfc_throw = static function ( $data ) use ( $gift ) {
	if ( (int) $data['product_id'] === $gift ) {
		throw new Exception( 'no' );
	}
	return $data;
};
add_filter( 'woocommerce_add_cart_item', $mfc_throw );
$mfc_shop( 2, 'gf-100' );
$mfc_same( 'gift refused by the cart: coupon leaves', $mfc_state(), array( 2560.0, 0, '', array( 'gf-100' ) ) );
wc_clear_notices();
$mfc_same( 'gift refused by the cart: not tried again', array( $cart->apply_coupon( 'gf-100' ), $mfc_gifts() ), array( false, 0 ) );
remove_filter( 'woocommerce_add_cart_item', $mfc_throw );
remove_filter( 'woocommerce_add_to_cart_validation', $mfc_refuse, 10 );
$mfc_shop( 1, 'gf-100' );
$mfc_same( 'gift accepted again', $mfc_state(), array( 1180.0, 1, 'gf-100', array() ) );

// An order already placed keeps its coupon when the gift runs out.
$mfc_stock( 1 );
$mfc_shop( 2, 'gf-100' );
$order = WC()->checkout()->create_order( array( 'billing_email' => 'buyer@example.test', 'payment_method' => 'cod' ) );
$cart->empty_cart();
$mfc_stock( 0 );
wc_get_order( $order )->apply_coupon( 'gf-other' );
$mfc_same( 'order, gift out of stock: another coupon added', array( wc_get_order( $order )->get_total(), count( wc_get_order( $order )->get_items() ), count( wc_get_order( $order )->get_coupon_codes() ) ), array( '2360', 2, 2 ) );
wc_get_order( $order )->remove_coupon( 'gf-other' );
$mfc_same( 'order, gift out of stock: and removed', array( (float) wc_get_order( $order )->get_total(), wc_get_order( $order )->get_coupon_codes() ), array( 2460.0, array( 'gf-100' ) ) );
wc_get_order( $order )->update_status( 'cancelled' ); // Lets go of the item it holds.

$mfc_shop( 2, 'gf-only' );
$mfc_same( 'gift only: refused', $mfc_state(), array( 2560.0, 0, '', array() ) );
$mfc_same( 'gift only: says why', count( wc_get_notices( 'error' ) ), 1 );
$mfc_stock( 1 );
$mfc_shop( 2, 'gf-two' );
$mfc_same( 'one left of two: refused', $mfc_state(), array( 2560.0, 0, '', array() ) );
$mfc_shop( 2, 'gf-only' );
$mfc_same( 'gift only, last one', $mfc_state(), array( 2560.0, 1, 'gf-only', array() ) );
$cart->add_to_cart( $gift, 1 );
$mfc_same( 'the last one is the gift: cannot buy it too', count( $cart->get_cart() ), 2 );
$mfc_stock( 0 );
wc_clear_notices();
$mfc_place();
$cart->calculate_totals();
$mfc_same( 'gift only, ran out: coupon leaves', $mfc_state(), array( 2560.0, 0, '', array( 'gf-only' ) ) );
$mfc_same( 'gift only, ran out: said once', count( wc_get_notices( 'error' ) ), 1 );
$mfc_stock( 0, 'notify' );
$mfc_shop( 2, 'gf-only' );
$mfc_same( 'backorders allowed', $mfc_state(), array( 2560.0, 1, 'gf-only', array() ) );

// Automatic coupons, with and without a discount of their own.
foreach ( array( 'gf-auto' => array( $mfc_auto, 2560.0 ), 'gf-auto100' => array( $mfc_auto100, 2460.0 ) ) as $code => list( $id, $with ) ) {
	AutoApplyMeta::write( $id, true );
	$mfc_ids = static fn(): array => array( $id );
	add_filter( 'moksafocou_autoapply_coupons', $mfc_ids );
	$mfc_stock( 0 );
	$mfc_shop( 2 );
	$mfc_same( "$code, out of stock", $mfc_state(), array( 2560.0, 0, '', array( $code ) ) );
	$mfc_same( "$code, out of stock: no notices", $mfc_errors(), 0 );
	$mfc_stock( 5 );
	$cart->calculate_totals();
	$mfc_same( "$code, back in stock", $mfc_state(), array( $with, 1, $code, array() ) );
	$mfc_stock( 0 );
	$cart->calculate_totals();
	$mfc_same( "$code, ran out: taken back", array( $mfc_state(), $mfc_errors() ), array( array( 2560.0, 0, '', array( $code ) ), 0 ) );
	$mfc_place();
	$mfc_same( "$code, ran out: stopped before the order", $mfc_errors(), 1 );
	wc_clear_notices();
	$mfc_place();
	$mfc_same( "$code, second try goes through", $mfc_errors(), 0 );
	$mfc_stock( 5 );
	$cart->calculate_totals();
	$mfc_same( "$code, back in stock again", $mfc_state(), array( $with, 1, $code, array() ) );
	remove_filter( 'moksafocou_autoapply_coupons', $mfc_ids );
	AutoApplyMeta::write( $id, false );
}

// Offers that count items.
$mfc_stock( null );
foreach ( array( array( 'gf-nth', 'gf-only' ), array( 'gf-only', 'gf-nth' ) ) as $codes ) {
	$mfc_shop( 2, ...$codes );
	$cart->calculate_totals();
	$mfc_same( implode( ' + ', $codes ) . ': the gift is not the second item', array( (float) $cart->get_total( 'edit' ), $mfc_gifts() ), array( 1280.0, 1 ) );
	$mfc_shop( 1, ...$codes );
	$mfc_same( implode( ' + ', $codes ) . ', one item: nothing free', $cart->get_total( 'edit' ), 1280 );
}
$mfc_shop( 2, 'gf-nth', 'gf-only' );
$order = wc_get_order( WC()->checkout()->create_order( array( 'billing_email' => 'buyer@example.test', 'payment_method' => 'cod' ) ) );
$order->apply_coupon( 'gf-other' );
$mfc_same( 'the same on the order', wc_get_order( $order->get_id() )->get_total(), 1180 );

// The block checkout: its background requests check the cart too, and must not use up the stop.
add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
$mfc_rest = static function ( string $method, string $route, array $body = array() ): array {
	$request = new WP_REST_Request( $method, "/wc/store/v1/$route" );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( $body ) );
	$response = rest_do_request( $request );
	return array( $response->get_status(), wp_json_encode( $response->get_data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
};
$mfc_address = array( 'first_name' => 'A', 'last_name' => 'B', 'address_1' => 'R', 'city' => 'C', 'state' => 'S', 'postcode' => '100', 'country' => 'TW', 'phone' => '0912345678' );
$mfc_body    = array( 'billing_address' => $mfc_address + array( 'email' => 'buyer@example.test' ), 'shipping_address' => $mfc_address, 'payment_method' => 'cod' );
// A form field that depends on the cart: WooCommerce checks the cart once more within the same order.
woocommerce_register_additional_checkout_field(
	array(
		'id'       => 'mfc/extra',
		'label'    => 'Extra',
		'location' => 'order',
		'type'     => 'text',
		'required' => array( 'type' => 'object', 'properties' => array( 'cart' => array( 'properties' => array( 'items_count' => array( 'minimum' => 1 ) ) ) ) ),
	)
);
$mfc_body['additional_fields'] = array( 'mfc/extra' => 'x' );
$mfc_fields = Automattic\WooCommerce\Blocks\Package::container()->get( Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class )->get_additional_fields();
foreach ( array( 'moksafowo/invoice-type' => 'b2c_carrier', 'moksafowo/invoice-carrier-type' => 'mobile', 'moksafowo/invoice-mobile-barcode' => '/ABC1234' ) as $field => $value ) {
	if ( isset( $mfc_fields[ $field ] ) ) {
		$mfc_body['additional_fields'][ $field ] = $value;
	}
}
$mfc_bad = array( 'additional_fields' => array_diff_key( $mfc_body['additional_fields'], array( 'mfc/extra' => 1 ) ) ) + $mfc_body;
// And another plugin that checks it a third time and sends a request of its own.
$mfc_early = static function ( $response, $handler, $request ) {
	if ( 'POST' === $request->get_method() && str_ends_with( $request->get_route(), '/checkout' ) ) {
		( new Automattic\WooCommerce\StoreApi\Utilities\CartController() )->get_cart_errors();
		rest_do_request( new WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
	}
	return $response;
};
foreach ( array( 'nothing in between' => array(), 'cart read' => array( 'GET', 'cart' ), 'address changed' => array( 'POST', 'cart/update-customer', array( 'billing_address' => $mfc_address ) ), 'cart checked three times' => array( 'GET', 'cart' ) ) as $label => $between ) {
	WC()->session->set( 'store_api_draft_order', null ); // Another shopper: not a repeat of the last order.
	WC()->session->set( 'order_awaiting_payment', null );
	$mfc_stock( 1 );
	$mfc_shop( 2, 'gf-100' );
	$mfc_stock( 0 );
	if ( $between ) {
		$mfc_same( "block checkout, $label: answered", $mfc_rest( ...$between )[0], 200 );
	}
	wc_clear_notices();
	if ( 'cart checked three times' === $label ) {
		add_filter( 'rest_request_before_callbacks', $mfc_early, 20, 3 );
		$refused = $mfc_rest( 'POST', 'checkout', $mfc_bad );
		$mfc_same( "block checkout, $label: a mistake in the form does not use up the stop", str_starts_with( (string) ( json_decode( $refused[1], true )['code'] ?? '' ), 'rest_' ), true );
	}
	$first = $mfc_rest( 'POST', 'checkout', $mfc_body );
	$mfc_same( "block checkout, $label: stopped", array( $first[0] >= 400, str_contains( $first[1], 'gf-100' ) ), array( true, true ) );
	wc_clear_notices();
	$second = $mfc_rest( 'POST', 'checkout', $mfc_body );
	$placed = wc_get_order( json_decode( $second[1], true )['order_id'] ?? 0 );
	$mfc_same( "block checkout, $label: second try goes through", array( $second[0], $placed ? (float) $placed->get_total() : 0 ), array( 200, 2560.0 ) );
	remove_filter( 'rest_request_before_callbacks', $mfc_early, 20 );
	if ( 200 !== $second[0] ) {
		echo substr( $second[1], 0, 300 ), PHP_EOL;
	}
}
// Stopped once per coupon: changing the form in between does not stop it again, another gift that runs out does.
$mfc_gift2 = $mfc_product( 'gf-gift-2', 200 );
$mfc_coupon( 'gf-50', 'fixed_cart', 50, array( '_moksafocou_gift_product_id' => (string) $mfc_gift2 ) + $mfc_gift( 1 ) );
$mfc_stock2 = static function ( string $status ) use ( $mfc_gift2 ): void {
	$product = wc_get_product( $mfc_gift2 );
	$product->set_manage_stock( false );
	$product->set_stock_status( $status );
	$product->save();
};
$mfc_tries = static function () use ( $mfc_rest, &$mfc_body ): array {
	wc_clear_notices();
	$answer = $mfc_rest( 'POST', 'checkout', $mfc_body );
	$placed = 200 === $answer[0] ? wc_get_order( json_decode( $answer[1], true )['order_id'] ) : null;
	$text   = $placed ? '' : (string) ( json_decode( $answer[1], true )['message'] ?? '' );
	return array( null !== $placed, str_contains( $text, 'gf-100' ), str_contains( $text, 'gf-50' ), $placed ? (float) $placed->get_total() : 0.0 );
};
foreach ( array( 'form changed after the stop' => false, 'another gift runs out after the stop' => true ) as $label => $more ) {
	WC()->session->set( 'store_api_draft_order', null );
	WC()->session->set( 'order_awaiting_payment', null );
	$mfc_stock( 1 );
	$mfc_stock2( 'instock' );
	$mfc_shop( 2, 'gf-100', 'gf-50' );
	$mfc_same( "$label: both gifts", $mfc_state(), array( 2410.0, 2, 'gf-100,gf-50', array() ) );
	$mfc_stock( 0 );
	$mfc_same( "$label: stopped", array_slice( $mfc_tries(), 0, 3 ), array( false, true, false ) );
	$mfc_rest( 'POST', 'cart/update-customer', array( 'billing_address' => array( 'city' => 'D' ) + $mfc_address ) );
	$mfc_rest( 'PUT', 'checkout', array( 'payment_method' => 'cod' ) );
	if ( $more ) {
		$mfc_stock2( 'outofstock' );
		$mfc_rest( 'GET', 'cart' );
		$mfc_same( "$label: stopped again", array_slice( $mfc_tries(), 0, 3 ), array( false, false, true ) );
	}
	$mfc_same( "$label: then goes through", $mfc_tries(), array( true, false, false, $more ? 2560.0 : 2510.0 ) );
}

// The page says what it shows. It is the only thing that counts, however often the cart is checked.
$mfc_page = static function () use ( $mfc_rest ): array {
	$seen = json_decode( $mfc_rest( 'GET', 'cart' )[1], true );
	$note = $seen['extensions']['moksafocou-notes'];
	return array( $note['shown'], (float) $seen['totals']['total_price'] / 10 ** $seen['totals']['currency_minor_unit'], array_column( $note['notes'], 'code' ) );
};
$mfc_with = static function ( $shown, ?array $body = null ) use ( &$mfc_body, $mfc_tries ): array {
	$keep     = $mfc_body;
	$mfc_body = array( 'extensions' => array( 'moksafocou-notes' => array( 'shown' => $shown ) ) ) + ( $body ?? $keep );
	$tried    = $mfc_tries();
	$mfc_body = $keep;
	return $tried;
};
$mfc_new_shopper = static function () use ( $mfc_stock, $mfc_stock2, $mfc_shop ): void {
	WC()->session->set( 'store_api_draft_order', null );
	WC()->session->set( 'order_awaiting_payment', null );
	$mfc_stock( 1 );
	$mfc_stock2( 'instock' );
	$mfc_shop( 2, 'gf-100', 'gf-50' );
};
$mfc_stopped = array( false, true, false, 0.0 );
foreach ( array( 'cart checked as WooCommerce does' => false, 'and once more by a plugin' => true ) as $label => $more ) {
	if ( $more ) {
		add_filter( 'rest_request_before_callbacks', $mfc_early, 20, 3 );
	}
	$mfc_new_shopper();
	$old = $mfc_page();
	$mfc_same( "page, $label: before", $old, array( '-', 2410.0, array() ) );
	$mfc_stock( 0 );
	$mfc_same( "page, $label: a mistake in the form", array_slice( $mfc_with( $old[0], $mfc_bad ), 0, 2 ), array( false, false ) );
	$mfc_same( "page, $label: old total, stopped", $mfc_with( $old[0] ), $mfc_stopped );
	$now = $mfc_page();
	$mfc_same( "page, $label: remark and total arrive together", array_slice( $now, 1 ), array( 2510.0, array( 'gf-100' ) ) );
	$mfc_same( "page, $label: another tab with the old total, stopped", $mfc_with( $old[0] ), $mfc_stopped );
	$mfc_stock2( 'outofstock' );
	$mfc_same( "page, $label: another gift runs out, stopped", $mfc_with( $now[0] ), array( false, false, true, 0.0 ) );
	$mfc_same( "page, $label: updated, goes through", $mfc_with( $mfc_page()[0] ), array( true, false, false, 2560.0 ) );
	$mfc_new_shopper();
	$mfc_stock( 0 );
	$mfc_same( "page, $label: updated in the background, goes through at once", $mfc_with( $mfc_page()[0] ), array( true, false, false, 2510.0 ) );
	remove_filter( 'rest_request_before_callbacks', $mfc_early, 20 );
}
$mfc_new_shopper();
$mfc_stock( 0 );
$now = $mfc_page();
$mfc_stock( 1 );
$cart->apply_coupon( 'gf-100' );
$cart->calculate_totals();
$mfc_same( 'page, coupon back at a lower total: goes through', $mfc_with( $now[0] ), array( true, false, false, 2410.0 ) );
foreach ( array( 'text' => 'zz', 'empty' => '', 'null' => null, 'number' => 7, 'list' => array( '-' ) ) as $label => $odd ) {
	$mfc_new_shopper();
	$mfc_stock( 0 );
	$mfc_same( "page sends odd $label: as if it sent nothing", array( $mfc_with( $odd ), $mfc_with( $odd ) ), array( $mfc_stopped, array( true, false, false, 2510.0 ) ) );
}

// Taken out by the shopper, not by us: nothing to tell.
WC()->session->set( 'store_api_draft_order', null );
WC()->session->set( 'order_awaiting_payment', null );
$mfc_stock( 1 );
$mfc_shop( 2, 'gf-100' );
$mfc_same( 'block cart: the shopper removes the coupon', $mfc_rest( 'POST', 'cart/remove-coupon', array( 'code' => 'gf-100' ) )[0], 200 );
$mfc_stock( 0 );
$mfc_rest( 'GET', 'cart' );
$mfc_same( 'block checkout, coupon removed by the shopper: not stopped', $mfc_rest( 'POST', 'checkout', $mfc_body )[0], 200 );
// The classic cart asks in its own order.
$mfc_stock( 1 );
$mfc_shop( 2, 'gf-100' );
$mfc_stock( 0 );
$cart->check_cart_coupons();
$cart->calculate_totals();
wc_clear_notices();
$mfc_place();
$mfc_same( 'classic checkout, WooCommerce removed the coupon: stopped', $mfc_errors(), 1 );
$mfc_stock( null );

// The private note on a placed order says what such a coupon did.
$mfc_shop( 2, 'gf-nthgift' );
$order = wc_get_order( WC()->checkout()->create_order( array( 'billing_email' => 'buyer@example.test', 'payment_method' => 'cod' ) ) );
do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
$mfc_text = implode( "\n", array_column( array_map( static fn( $note ) => array( 'text' => $note->content ), wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ), 'text' ) );
$mfc_same( 'order note: the saving, once', substr_count( $mfc_text, '1,280' ), 1 );
$mfc_same( 'order note: the gift', substr_count( $mfc_text, 'gf-gift' ), 1 );
echo $mfc_text, PHP_EOL;

// Buy X Get Y with the free item out of stock.
$mfc_stock( 0 );
$mfc_shop( 1, 'gf-bogo' );
$mfc_same( 'Buy X Get Y, out of stock', $mfc_state(), array( 1280.0, 0, 'gf-bogo', array( 'gf-bogo' ) ) );
$mfc_out = CartNotes::data()['notes'][0]['text'];
$mfc_stock( null );
$cart->calculate_totals();
$mfc_same( 'Buy X Get Y, in stock: asks to add it', $mfc_out !== CartNotes::data()['notes'][0]['text'], true );
$cart->add_to_cart( $gift, 1 );
$cart->calculate_totals();
$mfc_same( 'Buy X Get Y, added', $mfc_state(), array( 1280.0, 0, 'gf-bogo', array() ) );

$cart->empty_cart();
echo $mfc_fail ? "$mfc_fail failed" : 'all ok', PHP_EOL;
exit( $mfc_fail ? 1 : 0 );
