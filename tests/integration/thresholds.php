<?php
/**
 * Spending limits look at the cart at full price, whatever a Buy X Get Y, Nth-item or Mix & Match
 * coupon takes off it.
 *
 * Needs a throwaway WordPress with WooCommerce and this plugin, with those three modules, coupon
 * conditions and discount tiers on:
 *   wp eval-file tests/integration/thresholds.php setup
 *   wp eval-file tests/integration/thresholds.php limits|taxes|table
 *
 * "table" only prints what a shopper pays, to compare two versions. Exit status 1 on a mismatch.
 *
 * @package Moksafocou\Tests
 */

use Moksafocou\Modules\Bogo\BogoMeta;
use Moksafocou\Modules\MixMatch\MixMatchMeta;
use Moksafocou\Modules\NthItem\NthItemMeta;

add_filter( 'pre_wp_mail', '__return_true' );
wc_load_cart();
$mfc_group   = $args[0] ?? '';
$mfc_fail    = 0;
$mfc_same    = static function ( string $label, $got, $want ) use ( &$mfc_fail ): void {
	$ok        = is_numeric( $want ) ? abs( (float) $got - (float) $want ) < 0.005 : $got === $want;
	$mfc_fail += $ok ? 0 : 1;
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
$a = $mfc_product( 'th-480', 480 );
$b = $mfc_product( 'th-400', 400 );
$c = $mfc_product( 'th-600', 600 );

$mfc_coupon = static function ( string $code, string $type, float $amount, array $props = array(), ?string $class = null, array $config = array(), array $meta = array() ): void {
	if ( wc_get_coupon_id_by_code( $code ) ) {
		return;
	}
	$coupon = new WC_Coupon();
	$coupon->set_props( array( 'code' => $code, 'discount_type' => $type, 'amount' => $amount ) + $props );
	foreach ( $meta as $key => $value ) {
		$coupon->update_meta_data( $key, $value );
	}
	$id = $coupon->save();
	if ( null !== $class ) {
		$class::write( $id, $class::sanitize( $config ) );
	}
};
$nth  = array( 'n' => 2, 'reward_mode' => 'free' );
$bogo = array( 'trigger_product_ids' => array( $c ), 'reward_product_ids' => array( $b ), 'reward_mode' => 'free', 'deal_mode' => 'repeat' );
$mix  = array( 'qty' => 3, 'price_mode' => 'fixed_total', 'price_value' => 1000 );
$own  = static fn( string $min, string $tax = '' ): array => array( '_moksafocou_cart_enabled' => 'yes', '_moksafocou_min_subtotal' => $min, '_moksafocou_min_subtotal_incl_tax' => $tax );
$mfc_coupon( 'th-nth', NthItemMeta::TYPE, 0, array(), NthItemMeta::class, $nth );
$mfc_coupon( 'th-nth900', NthItemMeta::TYPE, 0, array( 'minimum_amount' => '900' ), NthItemMeta::class, $nth );
$mfc_coupon( 'th-nth960', NthItemMeta::TYPE, 0, array( 'minimum_amount' => '960', 'maximum_amount' => '960' ), NthItemMeta::class, $nth );
$mfc_coupon( 'th-nth961', NthItemMeta::TYPE, 0, array( 'minimum_amount' => '961' ), NthItemMeta::class, $nth );
$mfc_coupon( 'th-nthown', NthItemMeta::TYPE, 0, array(), NthItemMeta::class, $nth, $own( '900' ) );
$mfc_coupon( 'th-bogo900', BogoMeta::TYPE, 0, array( 'minimum_amount' => '900' ), BogoMeta::class, $bogo );
$mfc_coupon( 'th-mix1100', MixMatchMeta::TYPE, 0, array( 'minimum_amount' => '1100' ), MixMatchMeta::class, $mix );
$mfc_coupon( 'th-100min900', 'fixed_cart', 100, array( 'minimum_amount' => '900' ) );
$mfc_coupon( 'th-100own900', 'fixed_cart', 100, array(), null, array(), $own( '900' ) );
$mfc_coupon( 'th-100max500', 'fixed_cart', 100, array( 'maximum_amount' => '500' ) );
$mfc_coupon( 'th-tier', 'percent', 1, array(), null, array(), array( '_moksafocou_tiers_enabled' => 'yes', '_moksafocou_tiers' => wp_json_encode( array( array( 'threshold' => 400, 'kind' => 'percent', 'value' => 5 ), array( 'threshold' => 900, 'kind' => 'percent', 'value' => 10 ) ) ) ) );
if ( 'setup' === $mfc_group ) {
	return;
}

// Applies the coupons, then does what opening the cart page does. Returns [ total, codes left ].
$mfc_shop = static function ( array $items, string ...$codes ): array {
	$cart = WC()->cart;
	$cart->empty_cart();
	wc_clear_notices();
	foreach ( $items as $id => $qty ) {
		$cart->add_to_cart( $id, $qty );
	}
	foreach ( $codes as $code ) {
		$cart->apply_coupon( $code );
		$cart->calculate_totals();
	}
	$cart->check_cart_coupons();
	$cart->calculate_totals();
	return array( (float) $cart->get_total( 'edit' ), implode( ',', $cart->get_applied_coupons() ) );
};

if ( 'table' === $mfc_group ) {
	foreach ( array(
		array( array( $a => 2 ), 'th-nth900' ),
		array( array( $a => 2 ), 'th-nthown' ),
		array( array( $c => 1, $b => 1 ), 'th-bogo900' ),
		array( array( $b => 3 ), 'th-mix1100' ),
		array( array( $a => 2 ), 'th-nth', 'th-100min900' ),
		array( array( $a => 2 ), 'th-nth', 'th-100own900' ),
		array( array( $a => 2 ), 'th-nth', 'th-100max500' ),
		array( array( $a => 2 ), 'th-nth', 'th-tier' ),
	) as $case ) {
		$items = array_shift( $case );
		list( $total, $left ) = $mfc_shop( $items, ...$case );
		echo implode( '+', $case ), ' => ', $total, ' [', $left, ']', PHP_EOL;
	}
}

if ( 'limits' === $mfc_group ) {
	$mfc_same( 'Nth item keeps its own minimum', $mfc_shop( array( $a => 2 ), 'th-nth900' ), array( 480.0, 'th-nth900' ) );
	$mfc_same( 'equal to minimum and maximum', $mfc_shop( array( $a => 2 ), 'th-nth960' ), array( 480.0, 'th-nth960' ) );
	$mfc_same( 'one below the minimum is refused', $mfc_shop( array( $a => 2 ), 'th-nth961' ), array( 960.0, '' ) );
	$mfc_same( 'minimum subtotal condition', $mfc_shop( array( $a => 2 ), 'th-nthown' ), array( 480.0, 'th-nthown' ) );
	$mfc_same( 'Buy X Get Y', $mfc_shop( array( $c => 1, $b => 1 ), 'th-bogo900' ), array( 600.0, 'th-bogo900' ) );
	$mfc_same( 'Mix & Match', $mfc_shop( array( $b => 3 ), 'th-mix1100' ), array( 1000.0, 'th-mix1100' ) );
	foreach ( array( 'th-100min900', 'th-100own900' ) as $code ) {
		$mfc_same( "$code after the offer", $mfc_shop( array( $a => 2 ), 'th-nth', $code ), array( 380.0, "th-nth,$code" ) );
		$mfc_same( "$code before the offer", $mfc_shop( array( $a => 2 ), $code, 'th-nth' ), array( 380.0, "$code,th-nth" ) );
		$mfc_same( "$code still refused below the minimum", $mfc_shop( array( $a => 1 ), 'th-nth', $code )[1], 'th-nth' );
	}
	$mfc_same( 'maximum spend looks at the full price', $mfc_shop( array( $a => 2 ), 'th-nth', 'th-100max500' ), array( 480.0, 'th-nth' ) );
	$mfc_same( 'tier by full price', $mfc_shop( array( $a => 2 ), 'th-nth', 'th-tier' ), array( 432.0, 'th-nth,th-tier' ) );
	WC()->cart->calculate_totals();
	$mfc_same( 'tier: calculated again', WC()->cart->get_total( 'edit' ), 432 );
	// Another plugin lowers the price for members while the cart is calculated: 2 x 400 is below the second tier.
	$mfc_member = static function ( $cart ): void {
		foreach ( $cart->get_cart() as $item ) {
			$item['data']->set_price( 400 );
		}
	};
	add_action( 'woocommerce_before_calculate_totals', $mfc_member, 15 );
	WC()->cart->empty_cart();
	WC()->cart->add_to_cart( $a, 2 );
	WC()->cart->set_applied_coupons( array( 'th-tier' ) );
	foreach ( WC()->cart->get_cart() as $item ) {
		$item['data']->set_price( 480 ); // As a new request loads it.
	}
	WC()->cart->calculate_totals();
	$first = (float) WC()->cart->get_total( 'edit' );
	WC()->cart->calculate_totals();
	$mfc_same( 'tier by the member price, first and later calculations alike', array( $first, (float) WC()->cart->get_total( 'edit' ) ), array( 760.0, 760.0 ) );
	remove_action( 'woocommerce_before_calculate_totals', $mfc_member, 15 );
	$mfc_shop( array( $a => 2 ), 'th-nth', 'th-tier' );
	$order = wc_get_order( WC()->checkout()->create_order( array( 'billing_email' => 'buyer@example.test', 'payment_method' => 'cod' ) ) );
	$order->apply_coupon( 'th-100min900' );
	$order->remove_coupon( 'th-100min900' );
	$mfc_same( 'tier: the same on the order', wc_get_order( $order->get_id() )->get_total(), 432 );

	// A coupon below its minimum leaves, and takes its prices with it.
	$mfc_shop( array( $a => 2 ), 'th-nth900' );
	WC()->cart->set_quantity( array_key_first( WC()->cart->get_cart() ), 1 );
	WC()->cart->check_cart_coupons();
	WC()->cart->calculate_totals();
	$mfc_same( 'one item left: coupon gone, full price', array( (float) WC()->cart->get_total( 'edit' ), WC()->cart->get_applied_coupons() ), array( 480.0, array() ) );
	$mfc_shop( array( $a => 2 ), 'th-nth' );
	WC()->cart->remove_coupon( 'th-nth' );
	WC()->cart->calculate_totals();
	$mfc_same( 'offer removed: full price', WC()->cart->get_total( 'edit' ), 960 );
	$mfc_same( 'offer removed: no saving kept', WC()->session->get( 'moksafocou_offer_saving' ), null );
	// An order's own limits are not touched by the cart.
	$mfc_shop( array( $a => 2 ), 'th-nth' );
	$order = wc_create_order();
	$order->add_product( wc_get_product( $a ), 1 );
	$order->calculate_totals();
	$mfc_same( 'order below the minimum is refused', is_wp_error( $order->apply_coupon( 'th-100min900' ) ), true );
	$mfc_same( 'order below the maximum is accepted', $order->apply_coupon( 'th-100max500' ), true );
	WC()->cart->apply_coupon( 'th-100min900' );
	$mfc_same( 'the cart again', in_array( 'th-100min900', WC()->cart->get_applied_coupons(), true ), true );
}

if ( 'taxes' === $mfc_group ) {
	$set = static function ( string $name, string $value ): Closure {
		$filter = static fn() => $value;
		add_filter( 'pre_option_' . $name, $filter );
		return static fn() => remove_filter( 'pre_option_' . $name, $filter );
	};
	add_filter( 'woocommerce_find_rates', static fn() => array( 1 => array( 'rate' => 5.0, 'label' => 'VAT', 'shipping' => 'yes', 'compound' => 'no' ) ) );
	foreach ( array( '0', '2' ) as $decimals ) {
		foreach ( array( 'yes', 'no' ) as $entered ) {
			foreach ( array( 'incl', 'excl' ) as $shown ) {
				$undo    = array( $set( 'woocommerce_price_num_decimals', $decimals ), $set( 'woocommerce_calc_taxes', 'yes' ), $set( 'woocommerce_prices_include_tax', $entered ), $set( 'woocommerce_tax_display_cart', $shown ) );
				$subject = new Moksafocou\Coupon\CartSubject();
				foreach ( array( array( $a => 2 ), array( $a => 3, $b => 2 ) ) as $items ) {
					$mfc_shop( $items );
					$want = array( round( (float) WC()->cart->get_subtotal(), 2 ), round( (float) WC()->cart->get_subtotal() + (float) WC()->cart->get_subtotal_tax(), 2 ) );
					$mfc_shop( $items, 'th-nth' );
					$got = array( round( $subject->subtotal(), 2 ), round( $subject->subtotal() + $subject->subtotal_tax(), 2 ) );
					$mfc_same( "decimals $decimals, entered with tax $entered, shown $shown, " . count( $items ) . ' lines: full price', $got, $want );
				}
				foreach ( $undo as $restore ) {
					$restore();
				}
			}
		}
	}
}
WC()->cart->empty_cart();
echo $mfc_fail ? "$mfc_fail failed" : 'all ok', PHP_EOL;
exit( $mfc_fail ? 1 : 0 );
