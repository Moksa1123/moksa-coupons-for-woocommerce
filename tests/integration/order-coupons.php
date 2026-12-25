<?php
/**
 * Coupons an order already holds stay on it when the order is written back over REST.
 *
 * Needs a throwaway WordPress with WooCommerce and this plugin:
 *   wp eval-file tests/integration/order-coupons.php          (everything but the two-request case)
 *   wp eval-file tests/integration/order-coupons.php remove   (prints an order id)
 *   wp eval-file tests/integration/order-coupons.php readd <order id>
 *
 * Exit status 1 when a case does not match.
 *
 * @package Moksafocou\Tests
 */

use Automattic\WooCommerce\Utilities\OrderUtil;

// The membership rule an add-on would supply: coupons starting with "vip" need the user flag.
add_filter(
	'moksafocou_coupon_allowed_for_user',
	static function ( $allowed, $coupon, $user_id ) {
		return 0 === strpos( $coupon->get_code(), 'vip' ) ? (bool) get_user_meta( $user_id, 'it_vip', true ) : $allowed;
	},
	10,
	3
);

$mfc_user   = static function ( string $login, string $role, bool $vip ): int {
	$id = username_exists( $login ) ?: wp_create_user( $login, wp_generate_password(), $login . '@example.test' );
	( new WP_User( $id ) )->set_role( $role );
	update_user_meta( $id, 'it_vip', $vip ? '1' : '' );
	return (int) $id;
};
$mfc_coupon = static function ( string $code, array $meta = array() ): void {
	$coupon = new WC_Coupon( wc_get_coupon_id_by_code( $code ) ?: 0 );
	$coupon->set_code( $code );
	$coupon->set_discount_type( 'fixed_cart' );
	$coupon->set_amount( 10 );
	foreach ( $meta as $key => $value ) {
		$coupon->update_meta_data( $key, $value );
	}
	$coupon->save();
};

// One coupon per check, each with an ineligible twin to add as the new coupon.
$mfc_role  = array(
	'_moksafocou_role_enabled' => 'yes',
	'_moksafocou_role_type'    => 'allowed',
	'_moksafocou_roles'        => array( 'customer' ),
);
$mfc_rules = array(
	'_moksafocou_rules_enabled' => 'yes',
	'_moksafocou_rules'         => wp_json_encode( array( 'groups' => array( array( 'rules' => array( array( 'type' => 'user_role', 'op' => 'in', 'value' => array( 'customer' ) ) ) ) ) ) ),
);
$mfc_alone = array( '_moksafocou_stack_exclude' => 'yes' );
foreach ( array( '', 'new' ) as $suffix ) {
	$mfc_coupon( 'vip' . $suffix );
	$mfc_coupon( 'role' . $suffix, $mfc_role );
	$mfc_coupon( 'rule' . $suffix, $mfc_rules );
	$mfc_coupon( 'alone' . $suffix, $mfc_alone );
}
$mfc_coupon( 'plain' );
$mfc_bogo = wc_get_coupon_id_by_code( 'bogo' );

$mfc_admin   = $mfc_user( 'it_admin', 'administrator', false );
$mfc_product = wc_get_product_id_by_sku( 'it-item' );
if ( ! $mfc_product ) {
	$product = new WC_Product_Simple();
	$product->set_sku( 'it-item' );
	$product->set_name( 'Integration item' );
	$product->set_regular_price( '100' );
	$mfc_product = $product->save();
}

$mfc_order = static function ( int $customer, array $codes ) use ( $mfc_product ): int {
	wp_set_current_user( $customer );
	$order = wc_create_order( array( 'customer_id' => $customer ) );
	$order->add_product( wc_get_product( $mfc_product ), 1 );
	$order->calculate_totals();
	foreach ( $codes as $code ) {
		$applied = $order->apply_coupon( $code );
		if ( is_wp_error( $applied ) ) {
			throw new RuntimeException( $code . ': ' . $applied->get_error_message() );
		}
	}
	$order->set_status( 'processing' );
	$order->save();
	return $order->get_id();
};
$mfc_rest  = static function ( string $method, string $route, array $body ): int {
	$request = new WP_REST_Request( $method, $route );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_body( wp_json_encode( $body ) );
	return rest_do_request( $request )->get_status();
};
$mfc_lines = static function ( array $codes ): array {
	return array( 'coupon_lines' => array_map( static fn( $code ) => array( 'code' => $code ), $codes ) );
};
$mfc_state = static function ( int $id ): string {
	wp_cache_flush();
	$order = wc_get_order( $id );
	$codes = $order->get_coupon_codes();
	sort( $codes );
	return sprintf( '[%s] discount %s total %s', implode( ',', $codes ), wc_format_decimal( $order->get_discount_total(), 2 ), wc_format_decimal( $order->get_total(), 2 ) );
};

$mfc_failed = 0;
$mfc_check  = static function ( string $label, string $expected, string $actual ) use ( &$mfc_failed ): void {
	$ok = $expected === $actual;
	$mfc_failed += $ok ? 0 : 1;
	printf( "%s %-62s %s%s\n", $ok ? 'ok  ' : 'FAIL', $label, $actual, $ok ? '' : '  (expected ' . $expected . ')' );
};
$mfc_kept   = static fn( array $codes ): string => sprintf( '[%s] discount %s total %s', implode( ',', $codes ), wc_format_decimal( 10 * count( $codes ), 2 ), wc_format_decimal( 100 - 10 * count( $codes ), 2 ) );

// What happens after the order was placed, so that the coupon would not be granted today.
$mfc_changes = array(
	'vip'   => static function ( int $customer ): void {
		update_user_meta( $customer, 'it_vip', '' );
	},
	'role'  => static function ( int $customer ): void {
		( new WP_User( $customer ) )->set_role( 'subscriber' );
	},
	'rule'  => static function ( int $customer ): void {
		( new WP_User( $customer ) )->set_role( 'subscriber' );
	},
	'alone' => static function (): void {},
);

foreach ( array( 'conditions', 'advrules', 'stacking' ) as $module ) {
	if ( 'yes' !== get_option( "moksafocou_{$module}_enabled" ) ) {
		echo "Turn the module on first: wp option update moksafocou_{$module}_enabled yes\n";
		exit( 1 );
	}
}

$mfc_mode = $args[0] ?? '';
if ( 'remove' === $mfc_mode ) {
	$id = $mfc_order( $mfc_user( 'it_readd', 'customer', true ), array( 'vip' ) );
	update_user_meta( get_user_by( 'login', 'it_readd' )->ID, 'it_vip', '' );
	wp_set_current_user( $mfc_admin );
	$order = wc_get_order( $id );
	$order->remove_coupon( 'vip' );
	$order->save();
	echo $id;
	return;
}
if ( 'readd' === $mfc_mode ) {
	wp_set_current_user( $mfc_admin );
	$id     = (int) $args[1];
	$result = wc_get_order( $id )->apply_coupon( 'vip' );
	$mfc_check( 'removed earlier, added again in another request: checked', 'refused [] discount 0.00 total 100.00', ( is_wp_error( $result ) ? 'refused ' : 'applied ' ) . $mfc_state( $id ) );
	exit( $mfc_failed ? 1 : 0 );
}

printf( "order storage: %s\n", OrderUtil::custom_orders_table_usage_is_enabled() ? 'HPOS' : 'posts' );

$mfc_n = 0;
foreach ( $mfc_changes as $code => $change ) {
	// The API key belongs to an ordinary administrator.
	$id = $mfc_order( $mfc_user( 'it_' . $code . '_' . ( ++$mfc_n ), 'customer', true ), array( $code ) );
	$change( (int) wc_get_order( $id )->get_customer_id() );
	wp_set_current_user( $mfc_admin );
	$status = $mfc_rest( 'PUT', "/wc/v3/orders/$id", $mfc_lines( array( $code ) ) );
	$mfc_check( "$code: update sends the coupon back", '200 ' . $mfc_kept( array( $code ) ), $status . ' ' . $mfc_state( $id ) );
	$status = $mfc_rest( 'PUT', "/wc/v3/orders/$id", $mfc_lines( array( $code, $code . 'new' ) ) );
	$mfc_check( "$code: held coupon plus an ineligible new one is refused", '400 ' . $mfc_kept( array( $code ) ), $status . ' ' . $mfc_state( $id ) );
	$status = $mfc_rest( 'POST', '/wc/v3/orders', array( 'customer_id' => (int) wc_get_order( $id )->get_customer_id(), 'line_items' => array( array( 'product_id' => $mfc_product, 'quantity' => 1 ) ) ) + $mfc_lines( 'alone' === $code ? array( 'plain', 'alonenew' ) : array( $code . 'new' ) ) );
	$mfc_check( "$code: a new order is checked", '400', (string) $status );
}

// Two orders in one batch request.
$first  = $mfc_order( $mfc_user( 'it_batch_a', 'customer', true ), array( 'vip' ) );
$second = $mfc_order( $mfc_user( 'it_batch_b', 'customer', true ), array( 'plain' ) );
foreach ( array( $first, $second ) as $id ) {
	update_user_meta( (int) wc_get_order( $id )->get_customer_id(), 'it_vip', '' );
}
wp_set_current_user( $mfc_admin );
$mfc_rest(
	'POST',
	'/wc/v3/orders/batch',
	array(
		'update' => array(
			array( 'id' => $first ) + $mfc_lines( array( 'vip' ) ),
			array( 'id' => $second ) + $mfc_lines( array( 'plain', 'vip' ) ),
		),
	)
);
$mfc_check( 'batch: the first order keeps its coupon', $mfc_kept( array( 'vip' ) ), $mfc_state( $first ) );
$mfc_check( 'batch: the second order may not borrow it', $mfc_kept( array( 'plain' ) ), $mfc_state( $second ) );

echo $mfc_failed ? "$mfc_failed case(s) failed\n" : "all cases passed\n";
exit( $mfc_failed ? 1 : 0 );
