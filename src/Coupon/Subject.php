<?php

declare( strict_types=1 );

namespace Moksafocou\Coupon;

defined( 'ABSPATH' ) || exit;

/**
 * Who a coupon is being judged for and what they are buying. Conditions read their data from
 * here and nowhere else; the judging itself stays in the validators.
 */
interface Subject {

	/** The shopper, 0 for a guest. */
	public function user_id(): int;

	/** @return array<int,string> The shopper's roles, or array( 'guest' ). */
	public function roles(): array;

	/** Whether there are items to judge. */
	public function has_basket(): bool;

	/** Items before discounts, without tax. */
	public function subtotal(): float;

	public function subtotal_tax(): float;

	public function quantity(): int;

	public function weight(): float;

	/**
	 * Cart-item shaped rows: product_id, variation_id, quantity, data (the product), plus any
	 * custom item fields as top-level keys.
	 *
	 * @return array<int|string,array<string,mixed>>
	 */
	public function items(): array;

	/** @return array<int,string> Coupon codes already on the basket. */
	public function applied_coupons(): array;

	/** Destination country code, '' when unknown. */
	public function shipping_country(): string;

	/** Id of the shipping zone for the destination, '' when unknown. */
	public function shipping_zone(): string;

	/** The chosen gateway id, '' while there is none to judge. */
	public function payment_method(): string;

	/** The order being edited, which does not count towards the shopper's history; 0 when none. */
	public function excluded_order_id(): int;
}
