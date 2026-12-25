<?php
/**
 * What the coupon conditions answer for a cart and the logged-in shopper.
 *
 * Needs a throwaway WordPress with WooCommerce and this plugin, the three condition modules on:
 *   wp eval-file tests/integration/cart-conditions.php
 *
 * Exit status 1 when an answer differs.
 *
 * @package Moksafocou\Tests
 */

foreach ( array( 'conditions', 'advrules', 'stacking' ) as $module ) {
	if ( 'yes' !== get_option( "moksafocou_{$module}_enabled" ) ) {
		echo "Turn the module on first: wp option update moksafocou_{$module}_enabled yes\n";
		exit( 1 );
	}
}

$mfc_category = term_exists( 'cc-cat', 'product_cat' );
$mfc_category = (int) ( $mfc_category ? $mfc_category['term_id'] : wp_insert_term( 'cc-cat', 'product_cat' )['term_id'] );
$mfc_product  = static function ( string $sku, array $categories = array() ): int {
	$id      = wc_get_product_id_by_sku( $sku );
	$product = $id ? wc_get_product( $id ) : new WC_Product_Simple();
	$product->set_sku( $sku );
	$product->set_name( $sku );
	$product->set_regular_price( '100' );
	$product->set_category_ids( $categories );
	return (int) $product->save();
};
$mfc_a        = $mfc_product( 'cc-a', array( $mfc_category ) );
$mfc_b        = $mfc_product( 'cc-b' );

// A shopper per history: none yet, one paid order for product A, and a role that is not "customer".
$mfc_user = static function ( string $login, string $role ): int {
	$id = username_exists( $login ) ?: wp_create_user( $login, wp_generate_password(), $login . '@example.test' );
	( new WP_User( $id ) )->set_role( $role );
	return (int) $id;
};
$mfc_new  = $mfc_user( 'cc_new', 'customer' );
$mfc_old  = $mfc_user( 'cc_old', 'customer' );
$mfc_sub  = $mfc_user( 'cc_sub', 'subscriber' );
update_user_meta( $mfc_old, 'cc_tier', 'gold' );
if ( ! wc_get_orders( array( 'customer_id' => $mfc_old, 'limit' => 1 ) ) ) {
	$order = wc_create_order( array( 'customer_id' => $mfc_old ) );
	$order->add_product( wc_get_product( $mfc_a ), 1 );
	$order->calculate_totals();
	$order->set_status( 'completed' );
	$order->save();
}

$mfc_coupon = static function ( string $code, array $meta ): WC_Coupon {
	$coupon = new WC_Coupon( wc_get_coupon_id_by_code( $code ) ?: 0 );
	$coupon->set_code( $code );
	$coupon->set_discount_type( 'fixed_cart' );
	$coupon->set_amount( 10 );
	foreach ( $meta as $key => $value ) {
		$coupon->update_meta_data( $key, $value );
	}
	$coupon->save();
	return $coupon;
};
$mfc_rule   = static function ( string $type, string $op, $value ): array {
	return array(
		'_moksafocou_rules_enabled' => 'yes',
		'_moksafocou_rules'         => wp_json_encode( array( 'groups' => array( array( 'rules' => array( compact( 'type', 'op', 'value' ) ) ) ) ) ),
	);
};
$mfc_customer = static fn( array $meta ): array => array( '_moksafocou_customer_enabled' => 'yes' ) + $meta;

$mfc_coupons = array(
	'role'        => array( '_moksafocou_role_enabled' => 'yes', '_moksafocou_role_type' => 'allowed', '_moksafocou_roles' => array( 'customer' ) ),
	'subtotal'    => array( '_moksafocou_min_subtotal' => '150' ),
	'qty'         => array( '_moksafocou_min_qty' => 2 ),
	'first'       => $mfc_customer( array( '_moksafocou_customer_first_only' => 'yes' ) ),
	'spent'       => $mfc_customer( array( '_moksafocou_customer_min_spent' => '50' ) ),
	'need'        => array( '_moksafocou_req_products' => array( $mfc_a ) ),
	'needcat'     => array( '_moksafocou_req_categories' => array( $mfc_category ) ),
	'excl'        => array( '_moksafocou_excl_products' => array( $mfc_b ) ),
	'region'      => array( '_moksafocou_shipregion_enabled' => 'yes', '_moksafocou_shipregion_mode' => 'allow', '_moksafocou_shipregion_countries' => array( 'TW' ) ),
	'rrole'       => $mfc_rule( 'user_role', 'in', array( 'customer' ) ),
	'rsubtotal'   => $mfc_rule( 'subtotal', 'gte', '150' ),
	'rcountry'    => $mfc_rule( 'shipping_country', 'in', array( 'TW' ) ),
	'rordered'    => $mfc_rule( 'ordered_product', 'in', array( $mfc_a ) ),
	'rmeta'       => $mfc_rule( 'custom_user_meta', 'eq', array( 'key' => 'cc_tier', 'value' => 'gold' ) ),
	'alone'       => array( '_moksafocou_stack_exclude' => 'yes' ),
	'other'       => array(),
);
$mfc_objects = array();
foreach ( $mfc_coupons as $code => $meta ) {
	$mfc_objects[ $code ] = $mfc_coupon( 'cc-' . $code, $meta );
}

$one  = array( $mfc_a => 1 );
$two  = array( $mfc_a => 2 );
$only = array( $mfc_b => 1 );

// coupon, shopper, cart, country, already in the cart, expected.
$mfc_cases = array(
	array( 'role', $mfc_new, $one, 'TW', '', true ),
	array( 'role', $mfc_sub, $one, 'TW', '', false ),
	array( 'role', 0, $one, 'TW', '', false ),
	array( 'subtotal', $mfc_new, $two, 'TW', '', true ),
	array( 'subtotal', $mfc_new, $one, 'TW', '', false ),
	array( 'qty', $mfc_new, $two, 'TW', '', true ),
	array( 'qty', $mfc_new, $one, 'TW', '', false ),
	array( 'first', $mfc_new, $one, 'TW', '', true ),
	array( 'first', $mfc_old, $one, 'TW', '', false ),
	array( 'first', 0, $one, 'TW', '', true ),
	array( 'spent', $mfc_old, $one, 'TW', '', true ),
	array( 'spent', $mfc_new, $one, 'TW', '', false ),
	array( 'need', $mfc_new, $one, 'TW', '', true ),
	array( 'need', $mfc_new, $only, 'TW', '', false ),
	array( 'needcat', $mfc_new, $one, 'TW', '', true ),
	array( 'needcat', $mfc_new, $only, 'TW', '', false ),
	array( 'excl', $mfc_new, $one, 'TW', '', true ),
	array( 'excl', $mfc_new, $only, 'TW', '', false ),
	array( 'region', $mfc_new, $one, 'TW', '', true ),
	array( 'region', $mfc_new, $one, 'JP', '', false ),
	array( 'region', $mfc_new, $one, '', '', true ),
	array( 'rrole', $mfc_new, $one, 'TW', '', true ),
	array( 'rrole', $mfc_sub, $one, 'TW', '', false ),
	array( 'rsubtotal', $mfc_new, $two, 'TW', '', true ),
	array( 'rsubtotal', $mfc_new, $one, 'TW', '', false ),
	array( 'rcountry', $mfc_new, $one, 'TW', '', true ),
	array( 'rcountry', $mfc_new, $one, 'JP', '', false ),
	array( 'rordered', $mfc_old, $one, 'TW', '', true ),
	array( 'rordered', $mfc_new, $one, 'TW', '', false ),
	array( 'rmeta', $mfc_old, $one, 'TW', '', true ),
	array( 'rmeta', $mfc_new, $one, 'TW', '', false ),
	array( 'alone', $mfc_new, $one, 'TW', '', true ),
	array( 'alone', $mfc_new, $one, 'TW', 'cc-other', false ),
	array( 'other', $mfc_new, $one, 'TW', 'cc-alone', false ),
);

wc_load_cart();
$mfc_failed = 0;
foreach ( $mfc_cases as list( $code, $user, $items, $country, $held, $expected ) ) {
	wp_set_current_user( $user );
	WC()->customer = new WC_Customer( $user, true );
	WC()->customer->set_shipping_country( $country );
	WC()->cart->empty_cart( false );
	foreach ( $items as $id => $quantity ) {
		WC()->cart->add_to_cart( $id, $quantity );
	}
	WC()->cart->set_applied_coupons( '' === $held ? array() : array( $held ) );
	WC()->cart->calculate_totals();
	WC()->cart->set_applied_coupons( '' === $held ? array() : array( $held ) );
	$result = ( new WC_Discounts( WC()->cart ) )->is_coupon_valid( $mfc_objects[ $code ] );
	$valid  = true === $result;
	$ok     = $valid === $expected;
	$mfc_failed += $ok ? 0 : 1;
	printf( "%s %-10s user %-4d items %-2d country %-2s held %-9s %s\n", $ok ? 'ok  ' : 'FAIL', $code, $user, array_sum( $items ), $country, $held, $valid ? 'accepted' : 'refused: ' . html_entity_decode( wp_strip_all_tags( $result->get_error_message() ) ) );
}
WC()->cart->empty_cart( false );

printf( "%d cases, %d differ\n", count( $mfc_cases ), $mfc_failed );
exit( $mfc_failed ? 1 : 0 );
