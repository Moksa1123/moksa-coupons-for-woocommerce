<?php
/**
 * A percent coupon's maximum discount and tiers hold when WooCommerce calculates an order.
 *
 * Needs a throwaway WordPress with WooCommerce and this plugin, with the maximum discount and
 * tiered discount modules on:
 *   wp eval-file tests/integration/order-percent.php setup
 *   wp eval-file tests/integration/order-percent.php amounts|settings|deleted|orders|dates|changed
 *
 * The groups do not depend on each other. Exit status 1 when a case does not match.
 *
 * @package Moksafocou\Tests
 */

add_filter( 'pre_wp_mail', '__return_true' );
wc_load_cart();

$mfc_group   = $args[0] ?? '';
$mfc_fail    = 0;
$mfc_ran     = 0;
$mfc_same    = static function ( string $label, $got, $want ) use ( &$mfc_fail, &$mfc_ran ): void {
	++$mfc_ran;
	$ok = is_float( $want ) || is_int( $want ) ? abs( (float) $got - (float) $want ) < 0.00001 : $got === $want;
	if ( ! $ok ) {
		++$mfc_fail;
	}
	echo $ok ? 'ok   ' : 'FAIL ', $label, $ok ? '' : ' got ' . wp_json_encode( $got ) . ' want ' . wp_json_encode( $want ), PHP_EOL;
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
$mfc_coupon  = static function ( string $code, string $type, float $amount, array $meta = array() ): WC_Coupon {
	$coupon = new WC_Coupon( wc_get_coupon_id_by_code( $code ) ?: 0 );
	if ( ! $coupon->get_id() ) {
		$coupon->set_code( $code );
		$coupon->set_discount_type( $type );
		$coupon->set_amount( $amount );
		foreach ( $meta as $key => $value ) {
			$coupon->update_meta_data( $key, $value );
		}
		$coupon->save();
	}
	return $coupon;
};
$mfc_tiers   = static fn( array $rows, array $more = array() ): array => array(
	'_moksafocou_tiers_enabled' => 'yes',
	'_moksafocou_tiers'         => wp_json_encode( array_map( static fn( $r ) => array( 'threshold' => $r[0], 'kind' => $r[1], 'value' => $r[2] ), $rows ) ),
) + $more;
$mfc_cap     = static fn( float $cap ): array => array( '_moksafocou_discount_cap' => (string) $cap );

$mfc_a = $mfc_product( 'op-a', 1280 );
$mfc_b = $mfc_product( 'op-b', 500 );
$mfc_c = $mfc_product( 'op-c', 333 );
$mfc_coupon( 'op-plain', 'percent', 20 );
$mfc_coupon( 'op-100', 'fixed_cart', 100 );
$mfc_coupon( 'op-cap', 'percent', 20, $mfc_cap( 200 ) );
$mfc_coupon( 'op-cap-odd', 'percent', 20, $mfc_cap( 199.99 ) );
$mfc_coupon( 'op-tier', 'percent', 5, $mfc_tiers( array( array( 1000, 'percent', 5 ), array( 2000, 'percent', 10 ), array( 3000, 'percent', 15 ) ) ) );
$mfc_coupon( 'op-fixed', 'percent', 5, $mfc_tiers( array( array( 1000, 'fixed', 333 ) ) ) );
$mfc_coupon( 'op-scope', 'percent', 5, $mfc_tiers( array( array( 1000, 'percent', 10 ) ), array( '_moksafocou_tiers_target_mode' => 'products', '_moksafocou_tiers_target_products' => array( $mfc_b ) ) ) );
$mfc_coupon( 'op-both', 'percent', 5, $mfc_tiers( array( array( 1000, 'percent', 30 ) ), $mfc_cap( 150 ) ) );
$mfc_coupon( 'op-high', 'percent', 5, $mfc_tiers( array( array( 99999, 'percent', 30 ) ) ) );

$mfc_order = static function ( array $items, string ...$codes ): WC_Order {
	$order = wc_create_order();
	foreach ( $items as $product_id => $qty ) {
		$order->add_product( wc_get_product( $product_id ), $qty );
	}
	$order->calculate_totals();
	foreach ( $codes as $code ) {
		$result = $order->apply_coupon( $code );
		if ( is_wp_error( $result ) ) {
			echo $code, ': ', $result->get_error_message(), PHP_EOL;
		}
	}
	return wc_get_order( $order->get_id() );
};
$mfc_line  = static function ( WC_Order $order, string $code ): ?WC_Order_Item_Coupon {
	foreach ( $order->get_items( 'coupon' ) as $item ) {
		if ( $item->get_code() === $code ) {
			return $item;
		}
	}
	return null;
};

if ( 'amounts' === $mfc_group ) {
	WC()->cart->add_to_cart( $mfc_a, 2 );
	WC()->cart->apply_coupon( 'op-cap' );
	WC()->cart->calculate_totals();
	$mfc_same( 'cart keeps its maximum', WC()->cart->get_discount_total(), 200 );
	$mfc_same( 'order after a cart', $mfc_order( array( $mfc_a => 2 ), 'op-cap' )->get_discount_total(), 200 );
	$mfc_same( 'second order in the request', $mfc_order( array( $mfc_a => 2, $mfc_b => 3 ), 'op-cap' )->get_discount_total(), 200 );
	WC()->cart->calculate_totals();
	$mfc_same( 'cart after two orders', WC()->cart->get_discount_total(), 200 );
	WC()->cart->empty_cart();
	$mfc_same( 'below the maximum', $mfc_order( array( $mfc_b => 1 ), 'op-cap' )->get_discount_total(), 100 );
	$mfc_same( 'three prices, maximum met exactly', $mfc_order( array( $mfc_a => 1, $mfc_b => 1, $mfc_c => 7 ), 'op-cap' )->get_discount_total(), 200 );
	$mfc_same( 'tier by subtotal', $mfc_order( array( $mfc_a => 2 ), 'op-tier' )->get_discount_total(), 256 );
	$mfc_same( 'higher tier', $mfc_order( array( $mfc_a => 3 ), 'op-tier' )->get_discount_total(), 576 );
	$mfc_same( 'fixed tier over three lines', $mfc_order( array( $mfc_a => 1, $mfc_b => 1, $mfc_c => 1 ), 'op-fixed' )->get_discount_total(), 333 );
	$mfc_same( 'tier limited to one product', $mfc_order( array( $mfc_a => 1, $mfc_b => 2 ), 'op-scope' )->get_discount_total(), 100 );
	$mfc_same( 'tier and maximum', $mfc_order( array( $mfc_a => 1, $mfc_b => 1 ), 'op-both' )->get_discount_total(), 150 );
	$mfc_same( 'below every tier', $mfc_order( array( $mfc_a => 1 ), 'op-high' )->get_discount_total(), 0 );
	$mfc_same( 'coupon without either', $mfc_order( array( $mfc_a => 2 ), 'op-plain' )->get_discount_total(), 512 );

	// Every line gets what the cart gives it, so a recalculation moves nothing between lines.
	foreach ( array( 'op-cap', 'op-tier', 'op-scope', 'op-both' ) as $code ) {
		$items = array( $mfc_c => 3, $mfc_a => 1, $mfc_b => 2 );
		WC()->cart->empty_cart();
		foreach ( $items as $product_id => $qty ) {
			WC()->cart->add_to_cart( $product_id, $qty );
		}
		WC()->cart->apply_coupon( $code );
		WC()->cart->calculate_totals();
		$cart = array_values( array_map( static fn( $line ) => round( (float) $line['line_total'], 2 ), WC()->cart->get_cart() ) );
		$mfc_same( "$code: lines as in the cart", array_values( array_map( static fn( $line ) => round( (float) $line->get_total(), 2 ), $mfc_order( $items, $code )->get_items() ) ), $cart );
	}
	WC()->cart->empty_cart();

	// The worked-out percentage stays inside the calculation.
	$coupon  = new WC_Coupon( 'op-cap' );
	$order   = $mfc_order( array( $mfc_a => 2 ) );
	$order->apply_coupon( $coupon );
	$mfc_same( 'same coupon object still reads 20', (float) $coupon->get_amount(), 20 );
	$mfc_same( 'coupon object has no pending change', $coupon->get_changes(), array() );
	$mfc_same( 'stored coupon still 20', (float) get_post_meta( $coupon->get_id(), 'coupon_amount', true ), 20 );
	$info = json_decode( $mfc_line( wc_get_order( $order->get_id() ), 'op-cap' )->get_meta( 'coupon_info' ), true );
	$mfc_same( 'summary on the order still 20', (float) $info[3], 20 );
}

if ( 'dates' === $mfc_group ) {
	// The tier for small orders ended yesterday; since today it starts at 599.
	$day  = static fn( int $days ): string => wp_date( 'Y-m-d', time() + $days * DAY_IN_SECONDS );
	$rows = array(
		array( 'threshold' => 0, 'kind' => 'percent', 'value' => 15, 'until' => $day( -1 ) ),
		array( 'threshold' => 599, 'kind' => 'percent', 'value' => 15, 'from' => $day( 0 ) ),
		array( 'threshold' => 999, 'kind' => 'percent', 'value' => 18 ),
	);
	$code = 'op-dated-' . $day( 0 );
	$mfc_coupon( $code, 'percent', 5, array( '_moksafocou_tiers_enabled' => 'yes', '_moksafocou_tiers' => wp_json_encode( $rows ) ) );
	$mfc_same( 'order of today below 599', $mfc_order( array( $mfc_b => 1 ), $code )->get_discount_total(), 0 );
	$order = $mfc_order( array( $mfc_b => 1 ) );
	$order->set_date_created( time() - DAY_IN_SECONDS );
	$order->save();
	$order->apply_coupon( $code );
	$mfc_same( 'order of yesterday', wc_get_order( $order->get_id() )->get_discount_total(), 75 );
	$order = wc_get_order( $order->get_id() );
	$order->apply_coupon( 'op-100' );
	$mfc_same( 'another coupon added today', wc_get_order( $order->get_id() )->get_discount_total(), 175 );
	$order = wc_get_order( $order->get_id() );
	$order->remove_coupon( 'op-100' );
	$mfc_same( 'and removed again', wc_get_order( $order->get_id() )->get_discount_total(), 75 );
	$mfc_same( 'tier without dates', $mfc_order( array( $mfc_b => 2 ), $code )->get_discount_total(), 180 );
}

if ( 'changed' === $mfc_group ) {
	// While the coupon exists, an order is recalculated with the coupon as it is now.
	$code   = 'op-now-' . wp_rand();
	$coupon = $mfc_coupon( $code, 'percent', 20, $mfc_cap( 200 ) );
	$id     = $mfc_order( array( $mfc_a => 2 ), $code )->get_id();
	$mfc_same( 'maximum 200', wc_get_order( $id )->get_discount_total(), 200 );
	$coupon->update_meta_data( '_moksafocou_discount_cap', '300' );
	$coupon->save();
	$mfc_same( 'maximum raised to 300: the order is not touched', wc_get_order( $id )->get_discount_total(), 200 );
	wc_get_order( $id )->apply_coupon( 'op-100' );
	$mfc_same( 'another coupon added: 300 + 100', wc_get_order( $id )->get_discount_total(), 400 );
	wc_get_order( $id )->remove_coupon( 'op-100' );
	$mfc_same( 'and removed: 300', wc_get_order( $id )->get_discount_total(), 300 );

	$rows   = array(
		array( 'threshold' => 0, 'kind' => 'percent', 'value' => 15, 'until' => wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) ),
		array( 'threshold' => 2000, 'kind' => 'percent', 'value' => 10 ),
	);
	$code   = 'op-was-' . wp_rand();
	$coupon = $mfc_coupon( $code, 'percent', 5, array( '_moksafocou_tiers_enabled' => 'yes', '_moksafocou_tiers' => wp_json_encode( $rows ) ) );
	$order  = $mfc_order( array( $mfc_b => 2 ) );
	$order->set_date_created( time() - 2 * DAY_IN_SECONDS );
	$order->save();
	$order->apply_coupon( $code );
	$id = $order->get_id();
	$mfc_same( 'tier that has ended, order from before', wc_get_order( $id )->get_discount_total(), 150 );
	$coupon->update_meta_data( '_moksafocou_tiers', wp_json_encode( array( $rows[1] ) ) );
	$coupon->save();
	wc_get_order( $id )->apply_coupon( 'op-100' );
	$mfc_same( 'ended tier deleted from the coupon, another coupon added', wc_get_order( $id )->get_discount_total(), 100 );
	wc_get_order( $id )->remove_coupon( 'op-100' );
	$mfc_same( 'and removed', wc_get_order( $id )->get_discount_total(), 0 );
}

if ( 'settings' === $mfc_group ) {
	$mfc_option = static function ( string $name, string $value ): Closure {
		$filter = static fn() => $value;
		add_filter( 'pre_option_' . $name, $filter );
		return static fn() => remove_filter( 'pre_option_' . $name, $filter );
	};
	add_filter(
		'woocommerce_find_rates',
		static fn() => array( 1 => array( 'rate' => 5.0, 'label' => 'VAT', 'shipping' => 'yes', 'compound' => 'no' ) )
	);
	// What the customer pays less. WooCommerce rounds the discount and its tax separately, so with whole
	// currency units their sum can be one off for its own fixed coupons too; the order total is not.
	$mfc_paid_less = static fn( array $items, WC_Order $order ): float => round( (float) $mfc_order( $items )->get_total() - (float) $order->get_total(), 2 );
	foreach ( array( '0', '2' ) as $decimals ) {
		foreach ( array( '', 'yes', 'no' ) as $inclusive ) { // '' = taxes off.
			$undo = array(
				$mfc_option( 'woocommerce_price_num_decimals', $decimals ),
				$mfc_option( 'woocommerce_calc_taxes', '' === $inclusive ? 'no' : 'yes' ),
				$mfc_option( 'woocommerce_prices_include_tax', 'yes' === $inclusive ? 'yes' : 'no' ),
			);
			$name  = "decimals $decimals, " . ( '' === $inclusive ? 'no tax' : ( 'yes' === $inclusive ? 'prices with tax' : 'prices without tax' ) );
			$items = array( $mfc_a => 1, $mfc_b => 1, $mfc_c => 7 );
			$order = $mfc_order( $items, 'op-cap' );
			// Without tax in the prices the maximum is before tax, as in the cart.
			$mfc_same( "$name: maximum", 'yes' === $inclusive ? $mfc_paid_less( $items, $order ) : (float) $order->get_discount_total(), 200 );
			$order = $mfc_order( $items, 'op-fixed' );
			$mfc_same( "$name: fixed tier", 'yes' === $inclusive ? $mfc_paid_less( $items, $order ) : (float) $order->get_discount_total(), 333 );
			if ( '2' === $decimals ) {
				$order = $mfc_order( $items, 'op-cap-odd' );
				$mfc_same( "$name: maximum 199.99", 'yes' === $inclusive ? $mfc_paid_less( $items, $order ) : (float) $order->get_discount_total(), 199.99 );
			}
			foreach ( $undo as $restore ) {
				$restore();
			}
		}
	}

	$undo  = $mfc_option( 'woocommerce_calc_discounts_sequentially', 'yes' );
	$order = $mfc_order( array( $mfc_a => 1, $mfc_c => 1 ), 'op-100', 'op-cap' );
	$mfc_same( 'one after another: total', $order->get_discount_total(), 300 );
	$undo();

	foreach ( array( 'op-one' => $mfc_cap( 200 ), 'op-one-plain' => array() ) as $code => $meta ) {
		$coupon = $mfc_coupon( $code, 'percent', 50, $meta );
		$coupon->set_limit_usage_to_x_items( 1 );
		$coupon->save();
	}
	$mfc_same( 'limited to one item', $mfc_order( array( $mfc_a => 3 ), 'op-one' )->get_discount_total(), 200 );
	$items = array( $mfc_c => 3 );
	$mfc_same( 'limited to one item, below the maximum', $mfc_order( $items, 'op-one' )->get_discount_total(), (float) $mfc_order( $items, 'op-one-plain' )->get_discount_total() );
}

if ( 'deleted' === $mfc_group ) {
	foreach ( array( 'maximum' => $mfc_cap( 200 ), 'tiers' => $mfc_tiers( array( array( 2000, 'percent', 10 ) ) ) ) as $name => $meta ) {
		$want   = 'maximum' === $name ? 200 : 256;
		$code   = 'op-gone-' . $name . '-' . wp_rand();
		$coupon = $mfc_coupon( $code, 'percent', 20, $meta );
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $mfc_a, 2 );
		WC()->cart->apply_coupon( $code );
		WC()->cart->calculate_totals();
		$paid = WC()->checkout()->create_order( array( 'billing_email' => 'buyer@example.test', 'payment_method' => 'cod' ) );
		WC()->cart->empty_cart();
		$made = $mfc_order( array( $mfc_a => 2 ), $code )->get_id();
		$old  = $mfc_order( array( $mfc_a => 2 ), $code )->get_id();
		$line = $mfc_line( wc_get_order( $old ), $code );
		$line->delete_meta_data( '_moksafocou_percent_rules' );
		$line->save();
		$coupon->delete( true );

		foreach ( array( 'checkout' => $paid, 'made by staff' => $made ) as $kind => $id ) {
			wc_get_order( $id )->apply_coupon( 'op-100' );
			$mfc_same( "deleted, $name, $kind: another coupon added", wc_get_order( $id )->get_discount_total(), $want + 100 );
			wc_get_order( $id )->remove_coupon( 'op-100' );
			$mfc_same( "deleted, $name, $kind: and removed", wc_get_order( $id )->get_discount_total(), $want );
		}
		wc_get_order( $old )->apply_coupon( 'op-100' );
		$mfc_same( "deleted, $name, no record: full percentage", wc_get_order( $old )->get_discount_total(), 612 );
	}
}

if ( 'orders' === $mfc_group ) {
	// Orders written back over REST.
	wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	$rest = static function ( string $method, string $route, array $body ): array {
		$request = new WP_REST_Request( $method, $route );
		$request->set_body_params( $body );
		return (array) rest_do_request( $request )->get_data();
	};
	$made = $rest( 'POST', '/wc/v3/orders', array( 'line_items' => array( array( 'product_id' => $mfc_a, 'quantity' => 2 ) ), 'coupon_lines' => array( array( 'code' => 'op-cap' ) ) ) );
	$mfc_same( 'REST: created', (float) ( $made['discount_total'] ?? -1 ), 200 );
	$body = $rest( 'PUT', '/wc/v3/orders/' . $made['id'], array( 'coupon_lines' => array( array( 'code' => 'op-cap' ), array( 'code' => 'op-100' ) ) ) );
	$mfc_same( 'REST: another coupon added', (float) ( $body['discount_total'] ?? -1 ), 300 );
	$body = $rest( 'PUT', '/wc/v3/orders/' . $made['id'], array( 'coupon_lines' => array( array( 'code' => 'op-tier' ) ) ) );
	$mfc_same( 'REST: swapped for tiers', (float) ( $body['discount_total'] ?? -1 ), 256 );

	// A partial refund, then coupons added and removed: the discount is the order's, the refund stays.
	foreach ( array( 'op-cap' => 200, 'op-tier' => 256, 'op-plain' => 512 ) as $code => $discount ) {
		$order = $mfc_order( array( $mfc_a => 2 ), $code );
		$order->set_status( 'on-hold' );
		$order->save();
		$line   = current( $order->get_items() );
		$unit   = (float) $line->get_total() / 2;
		$refund = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => $unit, 'line_items' => array( $line->get_id() => array( 'qty' => 1, 'refund_total' => $unit ) ) ) );
		$mfc_same( "$code: refund made", is_wp_error( $refund ) ? $refund->get_error_message() : (float) $refund->get_amount(), $unit );
		wc_get_order( $order->get_id() )->apply_coupon( 'op-100' );
		$after = wc_get_order( $order->get_id() );
		$mfc_same( "$code: added after a refund", $after->get_discount_total(), $discount + 100 );
		$mfc_same( "$code: left to refund", (float) $after->get_remaining_refund_amount(), 2560 - $discount - 100 - $unit );
		$after->remove_coupon( 'op-100' );
		$after = wc_get_order( $order->get_id() );
		$mfc_same( "$code: removed after a refund", $after->get_discount_total(), $discount );
		$mfc_same( "$code: refunded amount kept", (float) $after->get_total_refunded(), $unit );
	}
}

if ( 0 === $mfc_ran && 'setup' !== $mfc_group ) {
	echo 'no such group: ', $mfc_group, PHP_EOL;
	exit( 1 );
}
echo $mfc_fail ? "$mfc_fail failed" : 'all ok', PHP_EOL;
exit( $mfc_fail ? 1 : 0 );
