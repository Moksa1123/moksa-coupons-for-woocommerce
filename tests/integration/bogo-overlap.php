<?php
/**
 * Buy X Get Y coupons with items on both sides, and the count shown before deactivation.
 *
 * Needs a throwaway WordPress with WooCommerce and this plugin, with Buy X Get Y on:
 *   wp eval-file tests/integration/bogo-overlap.php run
 *
 * Exit status 1 when a case does not match.
 *
 * @package Moksafocou\Tests
 */

use Moksafocou\Admin\DeactivationNotice;
use Moksafocou\Coupon\Meta\Keys;
use Moksafocou\Modules\Bogo\BogoMeta;
use Moksafocou\Modules\Bogo\BogoOps;
use Moksafocou\Modules\Bogo\Overlap;

if ( 'run' !== ( $args[0] ?? '' ) ) {
	return;
}
wc_load_cart();
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) )[0] );
$mfc_fail = 0;
$mfc_same = static function ( string $label, $got, $want ) use ( &$mfc_fail ): void {
	$ok        = $got === $want;
	$mfc_fail += $ok ? 0 : 1;
	echo $ok ? 'ok   ' : 'FAIL ', $label, $ok ? '' : ' got ' . wp_json_encode( $got, JSON_UNESCAPED_UNICODE ) . ' want ' . wp_json_encode( $want, JSON_UNESCAPED_UNICODE ), PHP_EOL;
};
$mfc_term = static function ( string $name, int $parent = 0 ): int {
	$found = term_exists( $name, 'product_cat' );
	$found = $found ? $found : wp_insert_term( $name, 'product_cat', array( 'parent' => $parent ) );
	return (int) $found['term_id'];
};
$mfc_item = static function ( string $sku, array $cats ): int {
	$id      = wc_get_product_id_by_sku( $sku );
	$product = $id ? wc_get_product( $id ) : new WC_Product_Simple();
	$product->set_props( array( 'name' => $sku, 'sku' => $sku, 'regular_price' => '100', 'category_ids' => $cats, 'stock_status' => 'instock' ) );
	return $product->save();
};
$top   = $mfc_term( 'bo-top' );
$child = $mfc_term( 'bo-child', $top );
$other = $mfc_term( 'bo-other' );
$both  = $mfc_item( 'bo-both', array( $child, $other ) );
$buy   = $mfc_item( 'bo-buy', array( $top ) );
$give  = $mfc_item( 'bo-give', array( $other ) );

$variable = new WC_Product_Variable();
$variable->set_name( 'bo-var' );
$parent_id = $variable->save();
$variation = new WC_Product_Variation();
$variation->set_props( array( 'parent_id' => $parent_id, 'regular_price' => '100' ) );
$variation_id = $variation->save();

$second = new WC_Product_Variation();
$second->set_props( array( 'parent_id' => $parent_id, 'regular_price' => '100' ) );
$second_id = $second->save();

$cfg = static fn( array $set ): array => BogoMeta::sanitize( $set + array( 'reward_mode' => 'free' ) );
$cases = array(
	array( 'same product', array( 'trigger_product_ids' => array( $buy ), 'reward_product_ids' => array( $buy ) ), array( 'bo-buy' ), 'none' ),
	array( 'different products', array( 'trigger_product_ids' => array( $buy ), 'reward_product_ids' => array( $give ) ), array(), 'available' ),
	array( 'some products', array( 'trigger_product_ids' => array( $buy ), 'reward_product_ids' => array( $buy, $give ) ), array( 'bo-buy' ), 'available' ),
	array( 'same category', array( 'trigger_category_ids' => array( $other ), 'reward_category_ids' => array( $other ) ), array( 'bo-other' ), 'none' ),
	array( 'category sharing a product', array( 'trigger_category_ids' => array( $top ), 'reward_category_ids' => array( $other ) ), array( 'bo-both' ), 'available' ),
	array( 'category below the other', array( 'trigger_category_ids' => array( $top ), 'reward_category_ids' => array( $child ) ), array( 'bo-both' ), 'none' ),
	array( 'gift product in the category', array( 'trigger_category_ids' => array( $top ), 'reward_product_ids' => array( $both ) ), array( 'bo-both' ), 'none' ),
	array( 'bought product in the gift category', array( 'trigger_product_ids' => array( $both ), 'reward_category_ids' => array( $other ) ), array( 'bo-both' ), 'available' ),
	array( 'every variation of the gift', array( 'trigger_product_ids' => array( $variation_id, $second_id ), 'reward_product_ids' => array( $parent_id ) ), array( wc_get_product( $variation_id )->get_name() ), 'none' ),
	array( 'variation of the gift', array( 'trigger_product_ids' => array( $variation_id ), 'reward_product_ids' => array( $parent_id ) ), array( wc_get_product( $variation_id )->get_name() ), 'available' ),
	array( 'nothing set', array(), array(), 'none' ),
);
foreach ( $cases as list( $label, $set, $names, $state ) ) {
	$mfc_same( $label . ': names', Overlap::names( $cfg( $set ) ), $names );
	$mfc_same( $label . ': gift', Overlap::reward_state( $cfg( $set ) ), $state );
}
$second->set_stock_status( 'outofstock' );
$second->save();
$mfc_same( 'the only variation left is out of stock: gift', Overlap::reward_state( $cfg( array( 'trigger_product_ids' => array( $variation_id ), 'reward_product_ids' => array( $parent_id ) ) ) ), 'out_of_stock' );
wp_delete_post( $second_id, true );
wp_delete_post( $variation_id, true );
wp_delete_post( $parent_id, true );

$make = static function ( string $code, string $type, array $meta, array $props = array() ): int {
	$id     = wc_get_coupon_id_by_code( $code );
	$coupon = new WC_Coupon( $id ? $id : 0 );
	$coupon->set_props( array( 'code' => $code, 'discount_type' => $type, 'amount' => 10 ) + $props );
	foreach ( $meta as $key => $value ) {
		$coupon->update_meta_data( $key, $value );
	}
	return $coupon->save();
};
$total = static function ( string $code, array $items ): array {
	WC()->cart->empty_cart();
	wc_clear_notices();
	foreach ( $items as $id => $qty ) {
		WC()->cart->add_to_cart( $id, $qty );
	}
	WC()->cart->apply_coupon( $code );
	WC()->cart->calculate_totals();
	$notes = (array) wp_json_encode( \Moksafocou\Coupon\CartNotes::data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	return array( (float) WC()->cart->get_total( 'edit' ), implode( ' ', $notes ) );
};
foreach ( array( 'bo-c-same' => array( $buy ), 'bo-c-part' => array( $buy, $give ) ) as $code => $gifts ) {
	BogoMeta::write( $make( $code, BogoMeta::TYPE, array(), array( 'amount' => 0 ) ), $cfg( array( 'trigger_product_ids' => array( $buy ), 'reward_product_ids' => $gifts ) ) );
}
// As it reads inside the JSON of the notes.
$ask_for_gift = static fn( string $code ): string => trim( (string) wp_json_encode( sprintf( __( 'You qualify for the Buy X Get Y offer on "%s" — add the gift to your cart to get the discount.', 'moksa-coupons-for-woocommerce' ), $code ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), '"' );
list( $sum, $note ) = $total( 'bo-c-same', array( $buy => 3 ) );
$mfc_same( 'same product: full price', $sum, 300.0 );
$mfc_same( 'same product: no request to add a gift', str_contains( $note, 'bo-c-same' ) && ! str_contains( $note, $ask_for_gift( 'bo-c-same' ) ) && ! str_contains( $note, 'bo-buy' ), true );
echo '     ', $note, PHP_EOL;
list( $sum, $note ) = $total( 'bo-c-part', array( $buy => 2 ) );
$mfc_same( 'some products: full price without the gift', $sum, 200.0 );
$mfc_same( 'some products: asks for a different gift', str_contains( $note, 'bo-buy' ), true );
$mfc_same( 'some products: request to add a gift', str_contains( $note, $ask_for_gift( 'bo-c-part' ) ), true );
echo '     ', $note, PHP_EOL;
list( $sum ) = $total( 'bo-c-part', array( $buy => 1, $give => 1 ) );
$mfc_same( 'some products: the other gift is free', $sum, 100.0 );

$ask = BogoOps::create_prepare( array( 'code' => 'bo-new', 'trigger_product_ids' => array( $buy ), 'reward_product_ids' => array( $buy ), 'reward_mode' => 'free' ) );
$mfc_same( 'assistant summary says so', is_array( $ask ) && str_contains( $ask['summary'], 'bo-buy' ), true );

$before = DeactivationNotice::affected();
$make( 'bo-n-plain', 'percent', array( Keys::MIN_SUBTOTAL => '0', Keys::SHIP_MODE => 'none', Keys::GIFT_ENABLED => '' ) );
$mfc_same( 'plain coupon is not counted', DeactivationNotice::affected()['count'], $before['count'] );
$make( 'bo-n-cap', 'percent', array( Keys::DISCOUNT_CAP => '50' ) );
$make( 'bo-n-role', 'percent', array( Keys::ROLE_ENABLED => 'yes' ) );
$make( 'bo-n-old', 'percent', array( Keys::ROLE_ENABLED => 'yes' ), array( 'date_expires' => time() - DAY_IN_SECONDS ) );
$make( 'bo-n-draft', 'percent', array( Keys::ROLE_ENABLED => 'yes' ), array( 'status' => 'draft' ) );
$after = DeactivationNotice::affected();
$mfc_same( 'capped and role coupons are counted, expired and drafts are not', $after['count'], $before['count'] + 2 );
$mfc_same( 'counted to the end', $after['complete'], true );
foreach ( array( 'bo-n-plain', 'bo-n-cap', 'bo-n-role', 'bo-n-old', 'bo-n-draft' ) as $code ) {
	foreach ( get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => 'any', 'title' => $code, 'fields' => 'ids' ) ) as $id ) {
		wp_delete_post( $id, true );
	}
}
WC()->cart->empty_cart();
echo 0 === $mfc_fail ? 'ALL OK' : 'FAILED ' . (string) $mfc_fail, PHP_EOL;
exit( 0 === $mfc_fail ? 0 : 1 );
