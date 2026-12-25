<?php

declare( strict_types=1 );

namespace Moksafocou\Support;

defined( 'ABSPATH' ) || exit;

/** Whether the shop can supply a product on top of what the cart already holds. */
final class CartStock {

	/**
	 * The same rules WooCommerce checks a cart with: backorders count as available, and stock held
	 * by other shoppers' unpaid orders does not.
	 *
	 * @param \WC_Product $product  Product.
	 * @param int         $qty      Number wanted.
	 * @param string      $own_line Cart item key of the line these items are already in, or ''.
	 */
	public static function can_supply( \WC_Product $product, int $qty, string $own_line = '' ): bool {
		if ( ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return false;
		}
		if ( ! $product->managing_stock() || $product->backorders_allowed() ) {
			return true;
		}
		$cart  = function_exists( 'WC' ) && WC()->cart instanceof \WC_Cart ? WC()->cart : null;
		$stock = $product->get_stock_managed_by_id();
		$taken = $cart ? (int) ( $cart->get_cart_item_quantities()[ $stock ] ?? 0 ) : 0;
		if ( $cart && '' !== $own_line ) {
			$taken -= (int) ( $cart->get_cart_item( $own_line )['quantity'] ?? 0 );
		}
		return (float) $product->get_stock_quantity() - self::held( $product ) >= $taken + $qty;
	}

	/** Stock held by orders other than this shopper's own unfinished one. */
	private static function held( \WC_Product $product ): float {
		$session = WC()->session;
		$own     = $session ? absint( $session->get( 'order_awaiting_payment' ) ) : 0;
		if ( $session && 0 === $own ) {
			$own = absint( $session->get( 'store_api_draft_order', 0 ) );
		}
		return (float) wc_get_held_stock_quantity( $product, $own );
	}
}
