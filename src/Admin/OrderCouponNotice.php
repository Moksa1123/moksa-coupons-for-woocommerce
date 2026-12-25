<?php

declare( strict_types=1 );

namespace Moksafocou\Admin;

use Moksafocou\Coupon\OrderPercent;
use Moksafocou\Coupon\OrderSpecialPrice;
use Moksafocou\Modules\CouponConditions\Validator;
use Moksafocou\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Tells staff, in the items box of an editable order, that changing quantities does not recalculate a
 * coupon with a maximum discount, tiers or a special-price offer. WooCommerce scales the saved line totals instead, and a
 * scaled total cannot be told apart from an amount staff typed in.
 */
final class OrderCouponNotice {

	/**
	 * @param mixed $order_id Order id.
	 */
	public static function render( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || ! $order->is_editable() ) {
			return;
		}
		foreach ( $order->get_items( 'coupon' ) as $item ) {
			$message = $item instanceof \WC_Order_Item_Coupon ? self::message( $order, $item ) : '';
			if ( '' !== $message ) {
				echo '<tr class="moksafocou-order-coupon-notice"><td colspan="3" style="text-align:left;white-space:normal;max-width:420px"><p style="margin:8px 0 0;padding:8px 12px;border-left:4px solid #dba617;background:#fcf9e8">' . esc_html( $message ) . '</p></td></tr>';
			}
		}
	}

	private static function message( \WC_Order $order, \WC_Order_Item_Coupon $item ): string {
		$code = (string) $item->get_code();
		$id   = wc_get_coupon_id_by_code( $code );
		if ( $id ) {
			$coupon = new \WC_Coupon( $id );
			if ( ! OrderPercent::applies( $coupon ) && ! OrderSpecialPrice::owns( $coupon->get_discount_type() ) ) {
				return '';
			}
			if ( OrderSpecialPrice::misses_product( $order ) ) {
				/* translators: %s: coupon code. */
				return sprintf( __( 'A product on this order no longer exists, so the discount of coupon "%s" cannot be fully worked out again. After adding or removing another coupon, check the amount due yourself. Do not remove this coupon, or its discount may be lost.', 'moksa-coupons-for-woocommerce' ), $code );
			}
			if ( self::can_apply_again( $order, $coupon ) ) {
				/* translators: %s: coupon code. */
				return sprintf( __( 'Changing quantities does not recalculate coupon "%s". Save the items first, then remove the coupon and apply it again. Adding or removing any coupon also resets line amounts changed by hand.', 'moksa-coupons-for-woocommerce' ), $code );
			}
		} elseif ( ! is_array( $item->get_meta( OrderPercent::RULES_META, true ) ) && ! is_array( $item->get_meta( OrderSpecialPrice::CONFIG_META, true ) ) ) {
			if ( ! self::may_have_had_rules( $item ) ) {
				return '';
			}
			/* translators: %s: coupon code. */
			return sprintf( __( 'Coupon "%s" has been deleted, and this order has no record of its maximum discount, tiers or offer. If you add or remove a coupon, check the discount yourself.', 'moksa-coupons-for-woocommerce' ), $code );
		}
		/* translators: %s: coupon code. */
		return sprintf( __( 'Changing quantities does not recalculate coupon "%s", and the coupon can no longer be applied. Check the discount yourself, and do not remove the coupon, or its discount is lost.', 'moksa-coupons-for-woocommerce' ), $code );
	}

	/** Whether the coupon would be accepted if staff removed it and applied it again. */
	private static function can_apply_again( \WC_Order $order, \WC_Coupon $coupon ): bool {
		$limit = (int) $coupon->get_usage_limit();
		if ( $limit > 0 && $coupon->get_usage_count() >= $limit ) {
			return false;
		}
		// The order already holds the coupon, so its schedule is not part of the check below.
		if ( Plugin::instance()->modules()->is_enabled( 'conditions' ) && null !== Validator::schedule_block( $coupon ) ) {
			return false;
		}
		return true === ( new \WC_Discounts( $order ) )->is_coupon_valid( $coupon );
	}

	/** Whether the coupon was of a type that can have them, from the summary WooCommerce keeps on the order. */
	private static function may_have_had_rules( \WC_Order_Item_Coupon $item ): bool {
		$info = json_decode( (string) $item->get_meta( 'coupon_info', true ), true );
		$type = is_array( $info ) ? (string) ( $info[2] ?? '' ) : '';
		return 'percent' === $type || OrderSpecialPrice::owns( $type );
	}
}
