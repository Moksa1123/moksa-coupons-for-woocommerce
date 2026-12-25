<?php

declare( strict_types=1 );

namespace Moksafocou\Coupon;

defined( 'ABSPATH' ) || exit;

/** Picks who a validation is about, and words a refusal for whoever will read it. */
final class Subjects {

	/** @param mixed $discounts The WC_Discounts being validated, when WooCommerce passes it. */
	public static function for_discounts( $discounts ): Subject {
		$object = is_object( $discounts ) && method_exists( $discounts, 'get_object' ) ? $discounts->get_object() : null;
		return $object instanceof \WC_Abstract_Order ? new OrderSubject( $object ) : new CartSubject();
	}

	/**
	 * The order being edited, when it is stored as this shopper's and as paid, and so is part of
	 * what the order store reports as their history.
	 */
	public static function counted_order( int $order_id, int $user_id ): ?\WC_Order {
		$stored = $order_id > 0 && $user_id > 0 ? wc_get_order( $order_id ) : false;
		if ( ! $stored instanceof \WC_Order || (int) $stored->get_customer_id() !== $user_id || ! $stored->has_status( wc_get_is_paid_statuses() ) ) {
			return null;
		}
		return $stored;
	}

	/**
	 * A shopper gets the coupon's own message. Someone editing an order gets the name of the
	 * condition the order's customer does not meet.
	 */
	public static function refusal( Subject $subject, string $condition, string $message ): string {
		if ( ! $subject instanceof OrderSubject ) {
			return $message;
		}
		return sprintf(
			/* translators: %s: the name of the coupon condition, e.g. "Customer role". */
			__( 'This coupon cannot be added to the order. Condition not met: %s.', 'moksa-coupons-for-woocommerce' ),
			$condition
		);
	}
}
