<?php
/**
 * A coupon added to an order is judged on the order's customer and lines, whoever adds it.
 *
 * Needs a throwaway WordPress with WooCommerce and this plugin, the three condition modules on:
 *   wp eval-file tests/integration/order-conditions.php
 *
 * Exit status 1 when a case does not match.
 *
 * @package Moksafocou\Tests
 */

foreach ( array( 'conditions', 'advrules', 'stacking' ) as $module ) {
	if ( 'yes' !== get_option( "moksafocou_{$module}_enabled" ) ) {
		echo "Turn the module on first: wp option update moksafocou_{$module}_enabled yes\n";
		exit( 1 );
	}
}

$mfc_category = term_exists( 'oc-cat', 'product_cat' );
$mfc_category = (int) ( $mfc_category ? $mfc_category['term_id'] : wp_insert_term( 'oc-cat', 'product_cat' )['term_id'] );
$mfc_product  = static function ( string $sku, array $categories = array() ): int {
	$id      = wc_get_product_id_by_sku( $sku );
	$product = $id ? wc_get_product( $id ) : new WC_Product_Simple();
	$product->set_sku( $sku );
	$product->set_name( $sku );
	$product->set_regular_price( '100' );
	$product->set_category_ids( $categories );
	return (int) $product->save();
};
$mfc_a        = $mfc_product( 'oc-a', array( $mfc_category ) );
$mfc_b        = $mfc_product( 'oc-b' );

// A fresh set of shoppers each run, so their histories are exactly what is written below.
$mfc_run  = wp_generate_password( 6, false );
$mfc_user = static function ( string $login, string $role ) use ( $mfc_run ): int {
	$id = wp_create_user( $login . $mfc_run, wp_generate_password(), $login . $mfc_run . '@example.test' );
	( new WP_User( $id ) )->set_role( $role );
	return (int) $id;
};
$mfc_admin = $mfc_user( 'oc_admin', 'administrator' );
update_user_meta( $mfc_admin, 'oc_tier', 'gold' );

$mfc_order = static function ( int $customer, array $items, string $status = 'pending', string $country = 'TW', string $gateway = '' ): WC_Order {
	$order = wc_create_order( array( 'customer_id' => $customer ) );
	foreach ( $items as $id => $quantity ) {
		$order->add_product( wc_get_product( $id ), $quantity );
	}
	$order->set_billing_country( $country );
	$order->set_payment_method( $gateway );
	$order->calculate_totals();
	$order->set_status( $status );
	$order->save();
	return $order;
};

$mfc_new = $mfc_user( 'oc_new', 'customer' );
$mfc_old = $mfc_user( 'oc_old', 'customer' );
$mfc_sub = $mfc_user( 'oc_sub', 'subscriber' );
update_user_meta( $mfc_old, 'oc_tier', 'gold' );
$mfc_order( $mfc_old, array( $mfc_a => 1 ), 'completed' );

$mfc_coupon = static function ( string $code, array $meta ): string {
	$coupon = new WC_Coupon( wc_get_coupon_id_by_code( $code ) ?: 0 );
	$coupon->set_code( $code );
	$coupon->set_discount_type( 'fixed_cart' );
	$coupon->set_amount( 10 );
	foreach ( $meta as $key => $value ) {
		$coupon->update_meta_data( $key, $value );
	}
	$coupon->save();
	return $code;
};
$mfc_rule   = static function ( string $type, string $op, $value ): array {
	return array(
		'_moksafocou_rules_enabled' => 'yes',
		'_moksafocou_rules'         => wp_json_encode( array( 'groups' => array( array( 'rules' => array( compact( 'type', 'op', 'value' ) ) ) ) ) ),
	);
};
$mfc_customer = static fn( array $meta ): array => array( '_moksafocou_customer_enabled' => 'yes' ) + $meta;

foreach ( array(
	'role'      => array( '_moksafocou_role_enabled' => 'yes', '_moksafocou_role_type' => 'allowed', '_moksafocou_roles' => array( 'customer' ) ),
	'subtotal'  => array( '_moksafocou_min_subtotal' => '150' ),
	'qty'       => array( '_moksafocou_min_qty' => 2 ),
	'first'     => $mfc_customer( array( '_moksafocou_customer_first_only' => 'yes' ) ),
	'spent'     => $mfc_customer( array( '_moksafocou_customer_min_spent' => '50' ) ),
	'need'      => array( '_moksafocou_req_products' => array( $mfc_a ) ),
	'needcat'   => array( '_moksafocou_req_categories' => array( $mfc_category ) ),
	'excl'      => array( '_moksafocou_excl_products' => array( $mfc_b ) ),
	'region'    => array( '_moksafocou_shipregion_enabled' => 'yes', '_moksafocou_shipregion_mode' => 'allow', '_moksafocou_shipregion_countries' => array( 'TW' ) ),
	'payment'   => array( '_moksafocou_payment_enabled' => 'yes', '_moksafocou_payment_mode' => 'allow', '_moksafocou_payment_methods' => array( 'bacs' ) ),
	'rrole'     => $mfc_rule( 'user_role', 'in', array( 'customer' ) ),
	'rsubtotal' => $mfc_rule( 'subtotal', 'gte', '150' ),
	'rcountry'  => $mfc_rule( 'shipping_country', 'in', array( 'TW' ) ),
	'rordered'  => $mfc_rule( 'ordered_product', 'in', array( $mfc_a ) ),
	'rcount'    => $mfc_rule( 'order_count', 'lte', '0' ),
	'rrecent'   => $mfc_rule( 'hours_since_last_order', 'lte', '1' ),
	'rmeta'     => $mfc_rule( 'custom_user_meta', 'eq', array( 'key' => 'oc_tier', 'value' => 'gold' ) ),
	'rpayment'  => $mfc_rule( 'payment_method', 'in', array( 'bacs' ) ),
) as $code => $meta ) {
	$mfc_coupon( 'oc-' . $code, $meta );
}

$mfc_failed = 0;
$mfc_check  = static function ( string $label, bool $expected, $result ) use ( &$mfc_failed ): void {
	$added       = ! is_wp_error( $result );
	$ok          = $added === $expected;
	$mfc_failed += $ok ? 0 : 1;
	printf( "%s %-52s %s\n", $ok ? 'ok  ' : 'FAIL', $label, $added ? 'added' : 'refused: ' . html_entity_decode( wp_strip_all_tags( $result->get_error_message() ) ) );
};

$one  = array( $mfc_a => 1 );
$two  = array( $mfc_a => 2 );
$only = array( $mfc_b => 1 );

// label, coupon, customer, items, expected; then optional order status, country, gateway.
$mfc_cases = array(
	array( 'customer role, staff adds it', 'role', $mfc_new, $one, true ),
	array( 'customer role, subscriber order', 'role', $mfc_sub, $one, false ),
	array( 'customer role, guest order', 'role', 0, $one, false ),
	array( 'minimum subtotal reached', 'subtotal', $mfc_new, $two, true ),
	array( 'minimum subtotal not reached', 'subtotal', $mfc_new, $one, false ),
	array( 'minimum count reached', 'qty', $mfc_new, $two, true ),
	array( 'minimum count not reached', 'qty', $mfc_new, $one, false ),
	array( 'first order, new customer', 'first', $mfc_new, $one, true ),
	array( 'first order, customer with history', 'first', $mfc_old, $one, false ),
	array( 'first order, the paid order being edited', 'first', $mfc_user( 'oc_p1', 'customer' ), $one, true, 'processing' ),
	array( 'spent enough', 'spent', $mfc_old, $one, true ),
	array( 'spent nothing', 'spent', $mfc_new, $one, false ),
	array( 'spent: the edited paid order does not count', 'spent', $mfc_user( 'oc_p2', 'customer' ), $one, false, 'processing' ),
	array( 'required product present', 'need', $mfc_new, $one, true ),
	array( 'required product missing', 'need', $mfc_new, $only, false ),
	array( 'required category present', 'needcat', $mfc_new, $one, true ),
	array( 'required category missing', 'needcat', $mfc_new, $only, false ),
	array( 'excluded product absent', 'excl', $mfc_new, $one, true ),
	array( 'excluded product present', 'excl', $mfc_new, $only, false ),
	array( 'region allowed (billing address)', 'region', $mfc_new, $one, true ),
	array( 'region not allowed', 'region', $mfc_new, $one, false, 'pending', 'JP' ),
	array( 'gateway not chosen yet', 'payment', $mfc_new, $one, true ),
	array( 'gateway allowed', 'payment', $mfc_new, $one, true, 'pending', 'TW', 'bacs' ),
	array( 'gateway not allowed', 'payment', $mfc_new, $one, false, 'pending', 'TW', 'cod' ),
	array( 'rule: role, customer order', 'rrole', $mfc_new, $one, true ),
	array( 'rule: role, subscriber order', 'rrole', $mfc_sub, $one, false ),
	array( 'rule: subtotal reached', 'rsubtotal', $mfc_new, $two, true ),
	array( 'rule: subtotal not reached', 'rsubtotal', $mfc_new, $one, false ),
	array( 'rule: country', 'rcountry', $mfc_new, $one, true ),
	array( 'rule: other country', 'rcountry', $mfc_new, $one, false, 'pending', 'JP' ),
	array( 'rule: bought the product before', 'rordered', $mfc_old, $one, true ),
	array( 'rule: never bought it', 'rordered', $mfc_new, $one, false ),
	array( 'rule: the edited order is not history', 'rordered', $mfc_user( 'oc_p3', 'customer' ), $one, false, 'processing' ),
	array( 'rule: order count without the edited order', 'rcount', $mfc_user( 'oc_p4', 'customer' ), $one, true, 'processing' ),
	array( 'rule: ordered within the hour', 'rrecent', $mfc_old, $one, true ),
	array( 'rule: the edited order is not the last order', 'rrecent', $mfc_user( 'oc_p5', 'customer' ), $one, false, 'processing' ),
	array( 'rule: customer field', 'rmeta', $mfc_old, $one, true ),
	array( 'rule: staff have the field, customer has not', 'rmeta', $mfc_new, $one, false ),
	array( 'rule: gateway not chosen yet', 'rpayment', $mfc_new, $one, true ),
	array( 'rule: gateway not allowed', 'rpayment', $mfc_new, $one, false, 'pending', 'TW', 'cod' ),
);

foreach ( $mfc_cases as $case ) {
	list( $label, $code, $customer, $items, $expected ) = $case;
	wp_set_current_user( $mfc_admin );
	$order  = $mfc_order( $customer, $items, $case[5] ?? 'pending', $case[6] ?? 'TW', $case[7] ?? '' );
	$result = $order->apply_coupon( 'oc-' . $code );
	$mfc_check( $label, $expected, $result );
}

// Over REST, by an administrator, for each kind of customer.
wp_set_current_user( $mfc_admin );
foreach ( array( 'REST create: customer role' => array( $mfc_new, 201 ), 'REST create: subscriber' => array( $mfc_sub, 400 ) ) as $label => list( $customer, $expected ) ) {
	$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_body( wp_json_encode( array( 'customer_id' => $customer, 'line_items' => array( array( 'product_id' => $mfc_a, 'quantity' => 1 ) ), 'coupon_lines' => array( array( 'code' => 'oc-role' ) ) ) ) );
	$status      = rest_do_request( $request )->get_status();
	$mfc_failed += $status === $expected ? 0 : 1;
	printf( "%s %-52s %d\n", $status === $expected ? 'ok  ' : 'FAIL', $label, $status );
}

// Coupons that may not be combined, judged on what the order already holds.
$mfc_coupon( 'oc-alone', array( '_moksafocou_stack_exclude' => 'yes' ) );
$mfc_coupon( 'oc-plain', array() );
wp_set_current_user( $mfc_admin );
$mfc_check( 'stacking: alone on an empty order', true, $mfc_order( $mfc_new, $one )->apply_coupon( 'oc-alone' ) );
$order = $mfc_order( $mfc_new, $two );
$order->apply_coupon( 'oc-plain' );
$mfc_check( 'stacking: exclusive coupon added after another', false, $order->apply_coupon( 'oc-alone' ) );
$order = $mfc_order( $mfc_new, $two );
$order->apply_coupon( 'oc-alone' );
$mfc_check( 'stacking: another added after the exclusive one', false, $order->apply_coupon( 'oc-plain' ) );

$mfc_put  = static function ( int $id, array $codes ): string {
	$request = new WP_REST_Request( 'PUT', "/wc/v3/orders/$id" );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_body( wp_json_encode( array( 'coupon_lines' => array_map( static fn( $code ) => array( 'code' => $code ), $codes ) ) ) );
	$status = rest_do_request( $request )->get_status();
	wp_cache_flush();
	$held = wc_get_order( $id )->get_coupon_codes();
	sort( $held );
	return $status . ' ' . implode( ',', $held );
};
$mfc_same = static function ( string $label, string $expected, string $actual ) use ( &$mfc_failed ): void {
	$mfc_failed += $expected === $actual ? 0 : 1;
	printf( "%s %-52s %s\n", $expected === $actual ? 'ok  ' : 'FAIL', $label, $actual );
};
// An order that already holds two coupons which have since been made exclusive keeps both.
$mfc_coupon( 'oc-later', array( '_moksafocou_stack_exclude' => 'no' ) );
$order = $mfc_order( $mfc_new, $two );
$order->apply_coupon( 'oc-plain' );
$order->apply_coupon( 'oc-later' );
$order->save();
$mfc_coupon( 'oc-later', array( '_moksafocou_stack_exclude' => 'yes' ) );
$mfc_same( 'stacking: both held coupons survive an update', '200 oc-later,oc-plain', $mfc_put( $order->get_id(), array( 'oc-plain', 'oc-later' ) ) );
$order = $mfc_order( $mfc_new, $two );
$order->apply_coupon( 'oc-plain' );
$order->save();
$mfc_same( 'stacking: update adding an exclusive one is refused', '400 oc-plain', $mfc_put( $order->get_id(), array( 'oc-plain', 'oc-alone' ) ) );
$mfc_same( 'stacking: the same with the new one listed first', '400 oc-plain', $mfc_put( $order->get_id(), array( 'oc-alone', 'oc-plain' ) ) );
$mfc_same( 'stacking: exchange for an exclusive one in one update', '400 oc-plain', $mfc_put( $order->get_id(), array( 'oc-alone' ) ) );

// The block checkout judges coupons on the cart, so an order object never reaches these checks there.
$mfc_seen = array();
add_filter(
	'woocommerce_coupon_is_valid',
	static function ( $valid, $coupon, $discounts ) use ( &$mfc_seen ) {
		$mfc_seen[ get_class( $discounts->get_object() ) ] = true;
		return $valid;
	},
	1,
	3
);
add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes' ) );
WC()->payment_gateways()->init();
wp_set_current_user( $mfc_new );
wc_load_cart();
WC()->customer = new WC_Customer( $mfc_new, true );
WC()->cart->empty_cart();
// Virtual, so that the throwaway site needs no shipping method.
$mfc_virtual = wc_get_product( $mfc_product( 'oc-v' ) );
$mfc_virtual->set_virtual( true );
WC()->cart->add_to_cart( $mfc_virtual->save(), 1 );
WC()->cart->apply_coupon( 'oc-role' );
$mfc_address = array( 'first_name' => 'A', 'last_name' => 'B', 'address_1' => 'x', 'city' => 'Taipei', 'state' => 'TPE', 'postcode' => '100', 'country' => 'TW', 'email' => 'oc@example.test', 'phone' => '0900000000' );
// Fields another plugin requires, such as those of an invoice.
$mfc_fields = array_intersect_key(
	array( 'moksafowo/invoice-type' => 'b2c_carrier', 'moksafowo/invoice-carrier-type' => 'mobile', 'moksafowo/invoice-mobile-barcode' => '/ABC1234' ),
	Automattic\WooCommerce\Blocks\Package::container()->get( Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class )->get_additional_fields()
);
$request     = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
$request->set_header( 'content-type', 'application/json' );
$request->set_body( wp_json_encode( array( 'billing_address' => $mfc_address, 'shipping_address' => array_diff_key( $mfc_address, array( 'email' => 1 ) ), 'payment_method' => 'cod', 'additional_fields' => (object) $mfc_fields ) ) );
$response    = rest_do_request( $request );
$status      = $response->get_status();
$seen        = implode( ',', array_keys( $mfc_seen ) );
$ok          = 200 === $status && 'WC_Cart' === $seen;
$mfc_failed += $ok ? 0 : 1;
printf( "%s %-52s HTTP %d, judged on %s%s\n", $ok ? 'ok  ' : 'FAIL', 'block checkout with a coupon', $status, $seen, $ok ? '' : ' ' . wp_json_encode( $response->get_data() ) );

printf( "%d case(s) differ\n", $mfc_failed );
exit( $mfc_failed ? 1 : 0 );
