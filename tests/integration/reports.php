<?php
/**
 * Coupon reports count what special-price coupons saved, once.
 *
 * Needs a throwaway WordPress with WooCommerce and this plugin, with the Buy X Get Y, Nth-item,
 * Mix & Match and report modules on:
 *   wp eval-file tests/integration/reports.php
 *
 * Exit status 1 when a case does not match.
 *
 * @package Moksafocou\Tests
 */

use Moksafocou\Modules\Bogo\BogoMeta;
use Moksafocou\Modules\MixMatch\MixMatchMeta;
use Moksafocou\Modules\NthItem\NthItemMeta;
use Moksafocou\Modules\Reports\ReportService;
use Moksafocou\Support\CouponIndex;

if ( 'setup' === ( $args[0] ?? '' ) ) {
	return;
}
add_filter( 'pre_wp_mail', '__return_true' );
wc_load_cart();

$mfc_run     = strtolower( 'rt' . wp_generate_password( 6, false ) );
$mfc_product = static function ( string $name, string $price ): int {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_regular_price( $price );
	return $product->save();
};
$mfc_a = $mfc_product( $mfc_run . '-a', '1280' );
$mfc_b = $mfc_product( $mfc_run . '-b', '500' );
$mfc_coupon = static function ( string $suffix, string $type, float $amount ) use ( $mfc_run ): int {
	$coupon = new WC_Coupon();
	$coupon->set_code( "$mfc_run-$suffix" );
	$coupon->set_discount_type( $type );
	$coupon->set_amount( $amount );
	$coupon->update_meta_data( '_moksafocou_campaign', $mfc_run );
	return $coupon->save();
};
BogoMeta::write( $mfc_coupon( 'bogo', BogoMeta::TYPE, 0 ), BogoMeta::sanitize( array( 'trigger_product_ids' => array( $mfc_a ), 'reward_product_ids' => array( $mfc_b ), 'reward_mode' => 'free' ) ) );
NthItemMeta::write( $mfc_coupon( 'nth', NthItemMeta::TYPE, 0 ), NthItemMeta::sanitize( array( 'n' => 2, 'reward_mode' => 'free', 'product_ids' => array( $mfc_a ) ) ) );
MixMatchMeta::write( $mfc_coupon( 'mix', MixMatchMeta::TYPE, 0 ), MixMatchMeta::sanitize( array( 'qty' => 2, 'price_value' => 2000, 'product_ids' => array( $mfc_a ) ) ) );
$mfc_coupon( 'pct', 'percent', 10 );

$mfc_before = ReportService::overview( 30 )['total_discount'];
$mfc_want   = array(
	'bogo' => array( array( $mfc_a => 1, $mfc_b => 1 ), 500.0 ),
	'nth'  => array( array( $mfc_a => 2 ), 1280.0 ),
	'mix'  => array( array( $mfc_a => 2 ), 560.0 ),
	'pct'  => array( array( $mfc_a => 1 ), 128.0 ),
);
foreach ( $mfc_want as $suffix => list( $items, $saving ) ) {
	WC()->cart->empty_cart();
	foreach ( $items as $product_id => $qty ) {
		WC()->cart->add_to_cart( $product_id, $qty );
	}
	WC()->cart->apply_coupon( "$mfc_run-$suffix" );
	WC()->cart->calculate_totals();
	$id = WC()->checkout()->create_order( array( 'billing_email' => 'buyer@example.test', 'payment_method' => 'cod' ) );
	do_action( 'woocommerce_checkout_order_processed', $id, array(), wc_get_order( $id ) );
	wc_get_order( $id )->update_status( 'processing' );
}
WC()->cart->empty_cart();
ReportService::flush();
// The coupon index is brought up to date at the end of a request.
CouponIndex::start_rebuild();
for ( $step = 0; $step < 50 && ! CouponIndex::ready(); $step++ ) {
	CouponIndex::step();
}
CouponIndex::flush();

$mfc_fail = 0;
$mfc_same = static function ( string $label, $got, float $want ) use ( &$mfc_fail ): void {
	$ok = abs( (float) $got - $want ) < 0.005;
	$mfc_fail += $ok ? 0 : 1;
	echo $ok ? 'ok   ' : 'FAIL ', $label, $ok ? '' : " got $got want $want", PHP_EOL;
};
$mfc_rows = array_column( ReportService::compute( true ), null, 'code' );
foreach ( $mfc_want as $suffix => list( , $saving ) ) {
	$mfc_same( "per coupon: $suffix", $mfc_rows[ "$mfc_run-$suffix" ]['discount'] ?? -1, $saving );
}
$mfc_same( 'overview', ReportService::overview( 30 )['total_discount'] - $mfc_before, 2468 );
$mfc_campaigns = array_column( ReportService::by_campaign(), null, 'campaign' );
$mfc_same( 'by campaign', $mfc_campaigns[ $mfc_run ]['discount'] ?? -1, 2468 );

echo $mfc_fail ? "$mfc_fail failed" : 'all ok', PHP_EOL;
exit( $mfc_fail ? 1 : 0 );
