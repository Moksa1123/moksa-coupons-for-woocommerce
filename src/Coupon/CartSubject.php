<?php

declare( strict_types=1 );

namespace Moksafocou\Coupon;

defined( 'ABSPATH' ) || exit;

/** The logged-in shopper and their cart. */
final class CartSubject implements Subject {

	public function user_id(): int {
		return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	}

	public function roles(): array {
		if ( function_exists( 'wp_get_current_user' ) ) {
			$user = wp_get_current_user();
			if ( $user && $user->ID ) {
				return (array) $user->roles;
			}
		}
		return array( 'guest' );
	}

	public function has_basket(): bool {
		return null !== self::cart();
	}

	public function subtotal(): float {
		$cart = self::cart();
		return $cart ? CartOffer::subtotal( $cart ) : 0.0;
	}

	public function subtotal_tax(): float {
		$cart = self::cart();
		return $cart ? CartOffer::subtotal_tax( $cart ) : 0.0;
	}

	public function quantity(): int {
		$cart = self::cart();
		return $cart ? (int) $cart->get_cart_contents_count() : 0;
	}

	public function weight(): float {
		$cart = self::cart();
		return $cart ? (float) $cart->get_cart_contents_weight() : 0.0;
	}

	public function items(): array {
		$cart = self::cart();
		return $cart ? (array) $cart->get_cart_contents() : array();
	}

	public function applied_coupons(): array {
		$cart = self::cart();
		return $cart ? array_values( (array) $cart->get_applied_coupons() ) : array();
	}

	public function shipping_country(): string {
		if ( ! function_exists( 'WC' ) || ! ( WC()->customer instanceof \WC_Customer ) ) {
			return '';
		}
		return (string) WC()->customer->get_shipping_country();
	}

	public function shipping_zone(): string {
		$cart = self::cart();
		if ( null === $cart || ! class_exists( '\WC_Shipping_Zones' ) ) {
			return '';
		}
		foreach ( $cart->get_shipping_packages() as $package ) {
			$zone = \WC_Shipping_Zones::get_zone_matching_package( $package );
			if ( $zone ) {
				return (string) $zone->get_id();
			}
		}
		return '';
	}

	/** A cart's gateway is judged by the checkout hooks, which receive the choice. */
	public function payment_method(): string {
		return '';
	}

	public function excluded_order_id(): int {
		return 0;
	}

	private static function cart(): ?\WC_Cart {
		return function_exists( 'WC' ) && WC()->cart instanceof \WC_Cart ? WC()->cart : null;
	}
}
