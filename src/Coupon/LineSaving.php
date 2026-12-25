<?php

declare( strict_types=1 );

namespace Moksafocou\Coupon;

defined( 'ABSPATH' ) || exit;

/**
 * What a coupon line saved the customer.
 *
 * Buy X Get Y, Nth-item and Mix & Match coupons lower item prices, so WooCommerce records a discount
 * of 0 for them and the plugin keeps the saving on the coupon line. The two are never added up.
 */
final class LineSaving {

	private const META_KEYS = array(
		'_moksafocou_bogo_coupon_discount',
		'_moksafocou_nth_coupon_discount',
		'_moksafocou_mixmatch_coupon_discount',
	);

	public static function of( \WC_Order_Item_Coupon $line ): float {
		$recorded = array();
		foreach ( self::META_KEYS as $key ) {
			$recorded[] = $line->get_meta( $key, true );
		}
		return self::resolve( (float) $line->get_discount(), $recorded );
	}

	/**
	 * Pure: WooCommerce's own discount when there is one, otherwise the saving on record.
	 *
	 * @param float            $discount Discount WooCommerce recorded.
	 * @param array<int,mixed> $recorded Raw values of the plugin's saving meta.
	 */
	public static function resolve( float $discount, array $recorded ): float {
		if ( $discount > 0.0 ) {
			return $discount;
		}
		foreach ( $recorded as $value ) {
			if ( is_numeric( $value ) && (float) $value > 0.0 ) {
				return (float) $value;
			}
		}
		return 0.0;
	}
}
