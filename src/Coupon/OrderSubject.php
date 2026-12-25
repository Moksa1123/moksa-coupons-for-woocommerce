<?php

declare( strict_types=1 );

namespace Moksafocou\Coupon;

defined( 'ABSPATH' ) || exit;

/**
 * The customer an order belongs to and what the order holds. Whoever is logged in plays no
 * part: staff and API users act for the customer and lend them none of their own standing.
 */
final class OrderSubject implements Subject {

	private \WC_Abstract_Order $order;

	public function __construct( \WC_Abstract_Order $order ) {
		$this->order = $order;
	}

	public function user_id(): int {
		return method_exists( $this->order, 'get_customer_id' ) ? (int) $this->order->get_customer_id() : 0;
	}

	public function roles(): array {
		$user = $this->user_id() > 0 ? get_userdata( $this->user_id() ) : false;
		return $user ? (array) $user->roles : array( 'guest' );
	}

	public function has_basket(): bool {
		return true;
	}

	public function subtotal(): float {
		$sum = 0.0;
		foreach ( $this->lines() as $line ) {
			$sum += (float) $line->get_subtotal();
		}
		return $sum;
	}

	public function subtotal_tax(): float {
		$sum = 0.0;
		foreach ( $this->lines() as $line ) {
			$sum += (float) $line->get_subtotal_tax();
		}
		return $sum;
	}

	public function quantity(): int {
		$sum = 0;
		foreach ( $this->lines() as $line ) {
			$sum += (int) $line->get_quantity();
		}
		return $sum;
	}

	public function weight(): float {
		$sum = 0.0;
		foreach ( $this->lines() as $line ) {
			$product = $line->get_product();
			if ( $product && $product->has_weight() ) {
				$sum += (float) $product->get_weight() * (int) $line->get_quantity();
			}
		}
		return $sum;
	}

	public function items(): array {
		$out = array();
		foreach ( $this->lines() as $key => $line ) {
			$row = array(
				'product_id'   => (int) $line->get_product_id(),
				'variation_id' => (int) $line->get_variation_id(),
				'quantity'     => (int) $line->get_quantity(),
				'data'         => $line->get_product(),
			);
			foreach ( $line->get_meta_data() as $meta ) {
				if ( ! array_key_exists( $meta->key, $row ) ) {
					$row[ $meta->key ] = $meta->value;
				}
			}
			$out[ $key ] = $row;
		}
		return $out;
	}

	public function applied_coupons(): array {
		return array_values( $this->order->get_coupon_codes() );
	}

	public function shipping_country(): string {
		return $this->destination()['country'];
	}

	public function shipping_zone(): string {
		$destination = $this->destination();
		if ( '' === $destination['country'] || ! class_exists( '\WC_Shipping_Zones' ) ) {
			return '';
		}
		$zone = \WC_Shipping_Zones::get_zone_matching_package( array( 'destination' => $destination ) );
		return $zone ? (string) $zone->get_id() : '';
	}

	public function payment_method(): string {
		return method_exists( $this->order, 'get_payment_method' ) ? sanitize_key( (string) $this->order->get_payment_method() ) : '';
	}

	public function excluded_order_id(): int {
		return (int) $this->order->get_id();
	}

	/** @return array<int|string,\WC_Order_Item_Product> */
	private function lines(): array {
		return array_filter( $this->order->get_items(), static fn( $line ): bool => $line instanceof \WC_Order_Item_Product );
	}

	/**
	 * The shipping address, or the billing address when the order has no shipping country.
	 *
	 * @return array{country:string,state:string,postcode:string}
	 */
	private function destination(): array {
		$type = method_exists( $this->order, 'get_shipping_country' ) && '' !== (string) $this->order->get_shipping_country() ? 'shipping' : 'billing';
		$out  = array();
		foreach ( array( 'country', 'state', 'postcode' ) as $field ) {
			$getter        = "get_{$type}_{$field}";
			$out[ $field ] = method_exists( $this->order, $getter ) ? (string) $this->order->$getter() : '';
		}
		return $out;
	}
}
