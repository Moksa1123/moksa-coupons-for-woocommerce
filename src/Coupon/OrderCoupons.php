<?php

declare( strict_types=1 );

namespace Moksafocou\Coupon;

defined( 'ABSPATH' ) || exit;

/**
 * Tells whether a coupon being validated is one the order already holds.
 *
 * Updating an order with `coupon_lines` over REST removes every coupon and applies them again, and
 * the conditions this plugin adds are judged when a coupon is first put on an order, not each time
 * the order is written back. Only stored coupon lines count: what was read from the database, never
 * what the request says.
 */
final class OrderCoupons {

	/** @var array<int,array<int,string>> Order id => codes of stored coupon lines deleted during this request. */
	private static array $removed = array();

	public static function boot(): void {
		add_action( 'woocommerce_before_delete_order_item', array( self::class, 'remember' ) );
	}

	/**
	 * Notes a coupon line just before its row is deleted.
	 *
	 * @param mixed $item_id Order item id.
	 */
	public static function remember( $item_id ): void {
		$item = \WC_Order_Factory::get_order_item( (int) $item_id );
		if ( $item instanceof \WC_Order_Item_Coupon ) {
			self::$removed[ (int) $item->get_order_id() ][] = (string) $item->get_code();
		}
	}

	/**
	 * @param mixed      $discounts WC_Discounts being calculated, when WooCommerce passes it.
	 * @param \WC_Coupon $coupon    Coupon under validation.
	 */
	public static function already_applied( $discounts, \WC_Coupon $coupon ): bool {
		$order = is_object( $discounts ) && method_exists( $discounts, 'get_object' ) ? $discounts->get_object() : null;
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_order_number' ) || ! method_exists( $order, 'get_data_store' ) ) {
			return false; // A cart is checked every time.
		}
		$order_id = (int) $order->get_id();
		if ( $order_id <= 0 ) {
			return false;
		}
		$codes = self::$removed[ $order_id ] ?? array();
		// Read through the data store: the order object may also carry lines that are not saved yet.
		foreach ( (array) $order->get_data_store()->read_items( $order, 'coupon' ) as $item ) {
			$codes[] = (string) $item->get_code();
		}
		foreach ( $codes as $code ) {
			if ( wc_is_same_coupon( $code, $coupon->get_code() ) ) {
				return true;
			}
		}
		return false;
	}
}
