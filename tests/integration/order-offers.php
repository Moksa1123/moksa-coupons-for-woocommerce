<?php
/**
 * Buy X Get Y, Nth-item and Mix & Match offers stay on an order when its coupons are recalculated,
 * and the customer pays what the cart would charge.
 *
 * Needs a throwaway WordPress with WooCommerce and this plugin, with those three modules, free gifts
 * and the maximum discount module on:
 *   wp eval-file tests/integration/order-offers.php setup
 *   wp eval-file tests/integration/order-offers.php cart|cart2|rounding|refunds|cases|taxes|products
 *
 * The groups do not depend on each other. Exit status 1 when a case does not match.
 *
 * @package Moksafocou\Tests
 */

use Moksafocou\Modules\Bogo\BogoMeta;
use Moksafocou\Modules\MixMatch\MixMatchMeta;
use Moksafocou\Modules\NthItem\NthItemMeta;

add_filter( 'pre_wp_mail', '__return_true' );
require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
wc_load_cart();

$mfc_group   = $args[0] ?? '';
$mfc_fail    = 0;
$mfc_ran     = 0;
$mfc_same    = static function ( string $label, $got, $want ) use ( &$mfc_fail, &$mfc_ran ): void {
	++$mfc_ran;
	$ok = is_float( $want ) || is_int( $want ) ? abs( (float) $got - (float) $want ) < 0.005 : $got === $want;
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
$mfc_coupon  = static function ( string $code, string $type, float $amount, ?string $class = null, array $config = array(), array $meta = array() ): int {
	$id = wc_get_coupon_id_by_code( $code );
	if ( $id ) {
		return $id;
	}
	$coupon = new WC_Coupon();
	$coupon->set_code( $code );
	$coupon->set_discount_type( $type );
	$coupon->set_amount( $amount );
	foreach ( $meta as $key => $value ) {
		$coupon->update_meta_data( $key, $value );
	}
	$id = $coupon->save();
	if ( null !== $class ) {
		$class::write( $id, $class::sanitize( $config ) );
	}
	return $id;
};
$mfc_a = $mfc_product( 'oo-a', 1280 );
$mfc_b = $mfc_product( 'oo-b', 500 );
$mfc_c = $mfc_product( 'oo-c', 333.33 );
$mfc_d = $mfc_product( 'oo-d', 333 );
$mfc_nth  = array( 'n' => 2, 'reward_mode' => 'free' );
$mfc_bogo = array( 'trigger_product_ids' => array( $mfc_a ), 'reward_product_ids' => array( $mfc_b ), 'reward_mode' => 'free', 'deal_mode' => 'repeat' );
$mfc_mix  = array( 'qty' => 3, 'price_mode' => 'fixed_total', 'price_value' => 1000 );
$mfc_coupon( 'oo-100', 'fixed_cart', 100 );
$mfc_coupon( 'oo-20', 'percent', 20 );
$mfc_coupon( 'oo-20cap', 'percent', 20, null, array(), array( '_moksafocou_discount_cap' => '150' ) );
$mfc_coupon( 'oo-nth', NthItemMeta::TYPE, 0, NthItemMeta::class, $mfc_nth );
$mfc_coupon( 'oo-nth40', NthItemMeta::TYPE, 0, NthItemMeta::class, array( 'n' => 3, 'reward_mode' => 'percent', 'reward_value' => 40 ) );
$mfc_coupon( 'oo-bogo', BogoMeta::TYPE, 0, BogoMeta::class, $mfc_bogo );
$mfc_coupon( 'oo-mix', MixMatchMeta::TYPE, 0, MixMatchMeta::class, $mfc_mix );

$mfc_fill     = static function ( array $items, array $codes ): void {
	WC()->cart->empty_cart();
	wc_clear_notices();
	foreach ( $items as $product_id => $qty ) {
		WC()->cart->add_to_cart( $product_id, $qty );
	}
	foreach ( $codes as $code ) {
		if ( ! WC()->cart->apply_coupon( $code ) ) {
			echo $code, ': ', wp_json_encode( wc_get_notices( 'error' ), JSON_UNESCAPED_UNICODE ), PHP_EOL;
		}
	}
	WC()->cart->calculate_totals();
};
$mfc_cart     = static function ( array $items, string ...$codes ) use ( $mfc_fill ): float {
	$mfc_fill( $items, $codes );
	$total = (float) WC()->cart->get_total( 'edit' );
	WC()->cart->empty_cart();
	return $total;
};
$mfc_checkout = static function ( array $items, string ...$codes ) use ( $mfc_fill ): int {
	$mfc_fill( $items, $codes );
	$id = WC()->checkout()->create_order( array( 'billing_email' => 'buyer@example.test', 'payment_method' => 'cod' ) );
	do_action( 'woocommerce_checkout_order_processed', $id, array(), wc_get_order( $id ) );
	wc_get_order( $id )->update_status( 'on-hold' );
	WC()->cart->empty_cart();
	return $id;
};
$mfc_total    = static fn( int $id ): float => (float) wc_get_order( $id )->get_total();
$mfc_saving   = static function ( int $id, string $code ): float {
	foreach ( wc_get_order( $id )->get_items( 'coupon' ) as $item ) {
		if ( $item->get_code() === $code ) {
			return Moksafocou\Coupon\LineSaving::of( $item );
		}
	}
	return -1.0;
};
$mfc_manual   = static function ( array $items, string ...$codes ): int {
	$order = wc_create_order();
	foreach ( $items as $product_id => $qty ) {
		$order->add_product( wc_get_product( $product_id ), $qty );
	}
	$order->calculate_totals();
	foreach ( $codes as $code ) {
		$result = wc_get_order( $order->get_id() )->apply_coupon( $code );
		if ( is_wp_error( $result ) ) {
			echo $code, ': ', $result->get_error_message(), PHP_EOL;
		}
	}
	return $order->get_id();
};

$mfc_offers = array(
	'oo-nth'   => array( $mfc_a => 2, $mfc_b => 1 ),
	'oo-nth40' => array( $mfc_a => 4, $mfc_c => 2 ),
	'oo-bogo'  => array( $mfc_a => 2, $mfc_b => 3 ),
	'oo-mix'   => array( $mfc_a => 1, $mfc_b => 1, $mfc_c => 2 ),
);

if ( 'cart' === $mfc_group || 'cart2' === $mfc_group ) {
	foreach ( array_slice( $mfc_offers, 'cart' === $mfc_group ? 0 : 2, 2, true ) as $code => $items ) {
		$id     = $mfc_checkout( $items, $code );
		$paid   = $mfc_total( $id );
		$saving = $mfc_saving( $id, $code );
		$mfc_same( "$code: checkout", $paid, $mfc_cart( $items, $code ) );
		foreach ( array( 'oo-100', 'oo-20', 'oo-20cap' ) as $other ) {
			wc_get_order( $id )->apply_coupon( $other );
			$mfc_same( "$code: $other added", $mfc_total( $id ), $mfc_cart( $items, $code, $other ) );
			$mfc_same( "$code: saving on record", $mfc_saving( $id, $code ), $saving );
			wc_get_order( $id )->remove_coupon( $other );
			$mfc_same( "$code: $other removed", $mfc_total( $id ), $paid );
			$mfc_same( "$code: saving still on record", $mfc_saving( $id, $code ), $saving );
		}
		// Both at checkout, then the offer removed: only the other coupon is left.
		$id = $mfc_checkout( $items, $code, 'oo-20' );
		wc_get_order( $id )->remove_coupon( $code );
		$mfc_same( "$code: removed, 20% left", $mfc_total( $id ), $mfc_cart( $items, 'oo-20' ) );
		$mfc_same( "$code: nothing left on the order", array_filter( wc_get_order( $id )->get_meta_data(), static fn( $m ) => str_ends_with( $m->key, '_order_discounts' ) ), array() );
		$mfc_same( "$code: order made by staff", $mfc_total( $mfc_manual( $items, $code ) ), $paid );
		$mfc_same( "$code: made by staff, 20% first", $mfc_total( $mfc_manual( $items, 'oo-20', $code ) ), $mfc_cart( $items, $code, 'oo-20' ) );
	}
}

if ( 'rounding' === $mfc_group ) {
	$option = static function ( string $name, string $value ): Closure {
		$filter = static fn() => $value;
		add_filter( 'pre_option_' . $name, $filter );
		return static fn() => remove_filter( 'pre_option_' . $name, $filter );
	};
	$rate   = array( 1 => array( 'rate' => 5.0, 'label' => 'VAT', 'shipping' => 'yes', 'compound' => 'no' ) );
	add_filter( 'woocommerce_find_rates', static fn() => $rate );
	foreach ( array( '0', '2' ) as $decimals ) {
		foreach ( array( '', 'yes', 'no' ) as $inclusive ) { // '' = taxes off.
			$undo = array(
				$option( 'woocommerce_price_num_decimals', $decimals ),
				$option( 'woocommerce_calc_taxes', '' === $inclusive ? 'no' : 'yes' ),
				$option( 'woocommerce_prices_include_tax', 'yes' === $inclusive ? 'yes' : 'no' ),
			);
			$name = "decimals $decimals, " . ( '' === $inclusive ? 'no tax' : ( 'yes' === $inclusive ? 'prices with tax' : 'prices without tax' ) );
			$odd  = '0' === $decimals ? $mfc_d : $mfc_c; // Prices have no more decimals than the shop.
			foreach ( array( 'oo-nth40' => array( $mfc_a => 4, $odd => 2 ), 'oo-mix' => array( $mfc_a => 1, $mfc_b => 1, $odd => 2 ), 'oo-bogo' => array( $mfc_a => 1, $mfc_b => 3 ) ) as $code => $items ) {
				$id   = $mfc_checkout( $items, $code );
				$paid = $mfc_total( $id );
				wc_get_order( $id )->apply_coupon( 'oo-20' );
				$mfc_same( "$name: $code with 20%", $mfc_total( $id ), $mfc_cart( $items, $code, 'oo-20' ) );
				wc_get_order( $id )->remove_coupon( 'oo-20' );
				$mfc_same( "$name: $code back to checkout", $mfc_total( $id ), $paid );
			}
			foreach ( $undo as $restore ) {
				$restore();
			}
		}
	}
}

if ( 'taxes' === $mfc_group ) {
	// Two at 105 with 5% tax inside, the second one free. Full price 210.
	$price = $mfc_product( 'oo-tax', 105 );
	$items = array( $price => 2 );
	add_filter( 'pre_option_woocommerce_calc_taxes', static fn() => 'yes' );
	add_filter( 'pre_option_woocommerce_prices_include_tax', static fn() => 'yes' );
	add_filter( 'woocommerce_find_rates', static fn() => array( 1 => array( 'rate' => 5.0, 'label' => 'VAT', 'shipping' => 'yes', 'compound' => 'no' ) ) );
	$places = '0';
	add_filter(
		'pre_option_woocommerce_price_num_decimals',
		static function () use ( &$places ) {
			return $places;
		}
	);
	// The shape an order has when its subtotals still hold the tax of the saving.
	$grouped = static function ( int $id, string $code, bool $taxed_again ): void {
		$order = wc_get_order( $id );
		$rows  = $order->get_meta( '_moksafocou_nth_order_discounts' );
		$line  = current( $order->get_items() );
		$sub   = 200 - 100 + 105;
		$line->set_subtotal( (string) $sub );
		$taxes             = $line->get_taxes();
		$taxes['subtotal'] = array( 1 => $taxed_again ? $sub * 0.05 : 5 );
		$line->set_taxes( $taxes );
		$line->save();
		$order->update_meta_data( '_moksafocou_nth_order_discounts', array( array( 'cartkey' => $rows[0] ) ) );
		$order->save();
	};
	$left    = static fn( int $id ): int => count( array_filter( wc_get_order( $id )->get_meta_data(), static fn( $m ) => str_ends_with( $m->key, '_order_discounts' ) ) );
	foreach ( array( '0', '2' ) as $places ) {
		foreach ( array( 'new order', 'grouped record', 'grouped record, taxed again' ) as $kind ) {
			$make = static function ( string ...$codes ) use ( $mfc_checkout, $items, $kind, $grouped ): int {
				$id = $mfc_checkout( $items, ...$codes );
				if ( 'new order' !== $kind ) {
					$grouped( $id, $codes[0], 'grouped record' !== $kind );
				}
				return $id;
			};
			$name = "decimals $places, $kind";
			$id   = $make( 'oo-nth' );
			$mfc_same( "$name: paid", $mfc_total( $id ), 105 );
			if ( 'new order' === $kind ) {
				$line = current( wc_get_order( $id )->get_items() );
				$mfc_same( "$name: subtotal and its tax", array( round( (float) $line->get_subtotal(), 2 ), round( (float) $line->get_subtotal_tax(), 2 ) ), array( 200.0, 10.0 ) );
			}
			wc_get_order( $id )->remove_coupon( 'oo-nth' );
			$mfc_same( "$name: only coupon removed", array( $mfc_total( $id ), $left( $id ) ), array( 210.0, 0 ) );
			wc_get_order( $id )->apply_coupon( 'oo-nth' );
			$mfc_same( "$name: and applied again", $mfc_total( $id ), 105 );

			$id = $make( 'oo-nth', 'oo-20' );
			wc_get_order( $id )->remove_coupon( 'oo-nth' );
			$mfc_same( "$name: offer removed, 20% left", array( $mfc_total( $id ), $left( $id ) ), array( 168.0, 0 ) );

			$id = $make( 'oo-nth' );
			wc_get_order( $id )->apply_coupon( 'oo-20' );
			$mfc_same( "$name: 20% added", $mfc_total( $id ), 84 );
			wc_get_order( $id )->remove_coupon( 'oo-20' );
			$mfc_same( "$name: 20% removed", $mfc_total( $id ), 105 );

			// The Recalculate button.
			$id    = $make( 'oo-nth' );
			$order = wc_get_order( $id );
			$order->calculate_taxes();
			$order->calculate_totals( false );
			$mfc_same( "$name: recalculated", $mfc_total( $id ), 105 );
			wc_get_order( $id )->apply_coupon( 'oo-20' );
			wc_get_order( $id )->remove_coupon( 'oo-20' );
			$mfc_same( "$name: recalculated, 20% added and removed", $mfc_total( $id ), 105 );
			wc_get_order( $id )->remove_coupon( 'oo-nth' );
			$mfc_same( "$name: recalculated, all removed", $mfc_total( $id ), 210 );
		}
	}
	// A line that is free altogether.
	$mfc_coupon( 'oo-taxbogo', BogoMeta::TYPE, 0, BogoMeta::class, array( 'trigger_product_ids' => array( $price ), 'reward_product_ids' => array( $mfc_b ), 'reward_mode' => 'free', 'deal_mode' => 'repeat' ) );
	$id = $mfc_checkout( array( $price => 1, $mfc_b => 1 ), 'oo-taxbogo' );
	$mfc_same( 'free line: paid', $mfc_total( $id ), 105 );
	wc_get_order( $id )->remove_coupon( 'oo-taxbogo' );
	$mfc_same( 'free line: coupon removed', $mfc_total( $id ), 605 );
}

if ( 'products' === $mfc_group ) {
	// A product deleted after the sale: the savings on record stand.
	foreach ( array( 'the discounted one', 'the bought one' ) as $which ) {
		$buy  = $mfc_product( 'oo-del-buy-' . wp_rand(), 1280 );
		$get  = $mfc_product( 'oo-del-get-' . wp_rand(), 500 );
		$code = 'oo-del-' . wp_rand();
		$mfc_coupon( $code, BogoMeta::TYPE, 0, BogoMeta::class, array( 'trigger_product_ids' => array( $buy ), 'reward_product_ids' => array( $get ), 'reward_mode' => 'free', 'deal_mode' => 'repeat' ) );
		$id = $mfc_checkout( array( $buy => 1, $get => 1 ), $code );
		wc_get_product( 'the bought one' === $which ? $buy : $get )->delete( true );
		$mfc_same( "$which deleted: before", $mfc_total( $id ), 1280 );
		foreach ( array( 1, 2 ) as $round ) {
			wc_get_order( $id )->apply_coupon( 'oo-100' );
			$mfc_same( "$which deleted: 100 off added, round $round", array( $mfc_total( $id ), $mfc_saving( $id, $code ) ), array( 1180.0, 500.0 ) );
			wc_get_order( $id )->remove_coupon( 'oo-100' );
			$mfc_same( "$which deleted: and removed, round $round", array( $mfc_total( $id ), $mfc_saving( $id, $code ) ), array( 1280.0, 500.0 ) );
		}
		ob_start();
		Moksafocou\Admin\OrderCouponNotice::render( $id );
		$mfc_same( "$which deleted: staff are told", 1, substr_count( (string) ob_get_clean(), '<tr' ) );
		wc_get_order( $id )->remove_coupon( $code );
		$mfc_same( "$which deleted: offer removed", $mfc_total( $id ), 1780 );
	}
}

if ( 'refunds' === $mfc_group ) {
	$offers = $mfc_offers + array( 'oo-20cap' => array( $mfc_a => 2, $mfc_b => 1 ) );
	foreach ( $offers as $code => $items ) {
		$id    = $mfc_checkout( $items, $code );
		$paid  = $mfc_total( $id );
		$order = wc_get_order( $id );
		$line  = current( $order->get_items() );
		$unit  = floor( (float) $line->get_total() / $line->get_quantity() );
		wc_create_refund( array( 'order_id' => $id, 'amount' => $unit, 'line_items' => array( $line->get_id() => array( 'qty' => 1, 'refund_total' => $unit ) ) ) );
		wc_get_order( $id )->apply_coupon( 'oo-100' );
		$with = wc_get_order( $id );
		$mfc_same( "$code: added after a refund", (float) $with->get_total(), $mfc_cart( $items, $code, 'oo-100' ) );
		$mfc_same( "$code: left to refund", (float) $with->get_remaining_refund_amount(), (float) $with->get_total() - $unit );
		$with->remove_coupon( 'oo-100' );
		$back = wc_get_order( $id );
		$mfc_same( "$code: removed after a refund", (float) $back->get_total(), $paid );
		$mfc_same( "$code: refunded amount kept", (float) $back->get_total_refunded(), $unit );
		foreach ( $back->get_items() as $item_id => $item ) {
			$mfc_same( "$code: " . $item->get_name() . ' not refunded beyond its total', (float) $back->get_total_refunded_for_item( $item_id ) <= (float) $item->get_total() + 0.005, true );
		}
	}
	// A line refunded in full before the coupons are recalculated.
	$id    = $mfc_checkout( array( $mfc_a => 1, $mfc_b => 1 ), 'oo-20cap' );
	$order = wc_get_order( $id );
	foreach ( $order->get_items() as $item_id => $item ) {
		if ( $item->get_product_id() === $mfc_b ) {
			$full = (float) $item->get_total();
			wc_create_refund( array( 'order_id' => $id, 'amount' => $full, 'line_items' => array( $item_id => array( 'qty' => 1, 'refund_total' => $full ) ) ) );
		}
	}
	$totals = static fn(): array => array_values( array_map( static fn( $item ) => round( (float) $item->get_total(), 2 ), wc_get_order( $id )->get_items() ) );
	$before = $totals();
	wc_get_order( $id )->apply_coupon( 'oo-100' );
	$mfc_same( 'full line refund: nothing left below zero', (float) wc_get_order( $id )->get_remaining_refund_amount() >= 0, true );
	wc_get_order( $id )->remove_coupon( 'oo-100' );
	$mfc_same( 'full line refund: every line back to what checkout charged', $totals(), $before );
}

if ( 'cases' === $mfc_group ) {
	$items = array( $mfc_a => 2 );
	$id    = $mfc_manual( $items, 'oo-nth', 'oo-mix' );
	$mfc_same( 'second offer refused on an order', count( wc_get_order( $id )->get_items( 'coupon' ) ), 1 );
	$mfc_same( 'first offer kept', $mfc_total( $id ), 1280 );

	$mfc_coupon( 'oo-both', NthItemMeta::TYPE, 77, NthItemMeta::class, $mfc_nth );
	$id = $mfc_checkout( $items, 'oo-both' );
	$mfc_same( 'offer with an amount: the amount gives no discount', array( $mfc_total( $id ), $mfc_saving( $id, 'oo-both' ) ), array( 1280.0, 1280.0 ) );
	wc_get_order( $id )->apply_coupon( 'oo-100' );
	$mfc_same( 'offer with an amount: recalculated', array( $mfc_total( $id ), $mfc_saving( $id, 'oo-both' ) ), array( 1180.0, 1280.0 ) );

	foreach ( array( true, false ) as $recorded ) {
		$code   = 'oo-gone-' . wp_rand();
		$coupon = $mfc_coupon( $code, NthItemMeta::TYPE, 0, NthItemMeta::class, $mfc_nth );
		$id     = $mfc_checkout( $items, $code );
		if ( ! $recorded ) {
			$line = current( wc_get_order( $id )->get_items( 'coupon' ) );
			$line->delete_meta_data( '_moksafocou_offer_config' );
			$line->save();
		}
		( new WC_Coupon( $coupon ) )->delete( true );
		wc_get_order( $id )->apply_coupon( 'oo-100' );
		$mfc_same( $recorded ? 'deleted offer, on record' : 'deleted offer, no record: lost', $mfc_total( $id ), $recorded ? 1180 : 2460 );
	}

	// Saving, recalculating totals and status changes leave the order alone.
	$id    = $mfc_checkout( $items, 'oo-nth' );
	$order = wc_get_order( $id );
	$order->calculate_taxes();
	$order->calculate_totals( false );
	$order->update_status( 'processing' );
	$mfc_same( 'recalculate and status change', $mfc_total( $id ), 1280 );

	// A line amount typed in by staff goes back to the subtotal, as WooCommerce does for any coupon.
	foreach ( array( 'oo-nth' => 1180, 'oo-20' => 1948 ) as $code => $want ) {
		$id   = $mfc_checkout( $items, $code );
		$line = current( wc_get_order( $id )->get_items() );
		$line->set_total( '900' );
		$line->save();
		wc_get_order( $id )->apply_coupon( 'oo-100' );
		$mfc_same( "$code: typed-in amount reset", $mfc_total( $id ), $want );
	}

	// A free gift line is already free and stays so.
	$gift = $mfc_coupon( 'oo-gift', 'fixed_cart', 0, null, array(), array( '_moksafocou_gift_enabled' => 'yes', '_moksafocou_gift_product_id' => (string) $mfc_b, '_moksafocou_gift_qty' => '1', '_moksafocou_gift_mode' => 'free' ) );
	$id   = $mfc_checkout( $items, 'oo-nth', 'oo-gift' );
	$paid = $mfc_total( $id );
	$mfc_same( 'gift: in the order', count( wc_get_order( $id )->get_items() ), 2 );
	wc_get_order( $id )->apply_coupon( 'oo-100' );
	$mfc_same( 'gift: coupon added', $mfc_total( $id ), $paid - 100 );
	wc_get_order( $id )->remove_coupon( 'oo-100' );
	$mfc_same( 'gift: coupon removed', $mfc_total( $id ), $paid );

	// The same order as older versions wrote it, without the mark on the gift.
	$id = $mfc_checkout( $items, 'oo-nth', 'oo-gift' );
	foreach ( wc_get_order( $id )->get_items() as $line ) {
		$line->delete_meta_data( Moksafocou\Modules\FreeGift\GiftConfig::ORDER_META );
		$line->save();
	}
	wc_get_order( $id )->apply_coupon( 'oo-100' );
	$mfc_same( 'gift without a mark: coupon added', $mfc_total( $id ), $paid - 100 );

	// A product that costs nothing is bought like any other, so it counts in the cart and on the order.
	$mfc_free = $mfc_product( 'oo-free', 0 );
	$mfc_coupon( 'oo-nthonce', NthItemMeta::TYPE, 0, NthItemMeta::class, $mfc_nth + array( 'deal_mode' => 'once' ) );
	foreach ( array( 'oo-nthonce' => array( $mfc_a => 2, $mfc_free => 1 ), 'oo-mix' => array( $mfc_a => 2, $mfc_free => 1 ), 'oo-bogo' => array( $mfc_a => 1, $mfc_b => 1, $mfc_free => 1 ) ) as $code => $with_free ) {
		$id   = $mfc_checkout( $with_free, $code );
		$paid = $mfc_total( $id );
		$mfc_same( "$code with a free product: order as the cart", $paid, $mfc_cart( $with_free, $code ) );
		wc_get_order( $id )->apply_coupon( 'oo-100' );
		$mfc_same( "$code with a free product: coupon added", $mfc_total( $id ), $paid - 100 );
		wc_get_order( $id )->remove_coupon( 'oo-100' );
		$mfc_same( "$code with a free product: coupon removed", $mfc_total( $id ), $paid );
	}

	wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	$id      = $mfc_checkout( $items, 'oo-nth' );
	$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $id );
	$request->set_body_params( array( 'coupon_lines' => array( array( 'code' => 'oo-nth' ), array( 'code' => 'oo-100' ) ) ) );
	$body = (array) rest_do_request( $request )->get_data();
	$mfc_same( 'REST: written back with another coupon', (float) ( $body['total'] ?? -1 ), 1180 );
}

if ( 0 === $mfc_ran && 'setup' !== $mfc_group ) {
	echo 'no such group: ', $mfc_group, PHP_EOL;
	exit( 1 );
}
echo $mfc_fail ? "$mfc_fail failed" : 'all ok', PHP_EOL;
exit( $mfc_fail ? 1 : 0 );
