<?php

declare( strict_types=1 );

namespace Moksafocou\Coupon;

defined( 'ABSPATH' ) || exit;

/**
 * What a Buy X Get Y, Nth-item or Mix & Match coupon takes off the cart, and the cart's subtotal
 * without it.
 *
 * These coupons lower item prices, which lowers the cart's subtotal too. Spending limits are about
 * what the shopper puts in the cart, so they are checked against the subtotal at full price: a
 * coupon must not fall below its own minimum because of the discount it gives. Orders keep the full
 * price in their subtotal, so they need nothing here.
 */
final class CartOffer {

	/** Session key: the saving in the cart's stored totals, [ without tax, tax ]. */
	private const SESSION = 'moksafocou_offer_saving';

	private static bool $booted = false;

	/** @var bool Whether the subtotal read last was an order's. WooCommerce reads it right before it checks a limit. */
	private static bool $order_read = false;

	/** @var array<string,array{product:\WC_Product,before:string,after:float,total:float}> Cart item key => lowered line. */
	private static array $lowered = array();

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		add_action( 'woocommerce_before_calculate_totals', array( self::class, 'restore' ), 0 );
		add_action( 'woocommerce_after_calculate_totals', array( self::class, 'remember' ) );
		add_filter( 'woocommerce_order_get_subtotal', array( self::class, 'order_read' ) );
		add_filter( 'woocommerce_cart_get_subtotal', array( self::class, 'cart_read' ) );
		add_filter( 'woocommerce_coupon_validate_minimum_amount', array( self::class, 'below_minimum' ), 10, 2 );
		add_filter( 'woocommerce_coupon_validate_maximum_amount', array( self::class, 'above_maximum' ), 10, 2 );
	}

	/** Lowers a line's price and notes the saving, in the prices the shop enters. */
	public static function lower( string $key, \WC_Product $product, float $price, float $total ): void {
		self::$lowered[ $key ] = array(
			'product' => $product,
			'before'  => (string) $product->get_price( 'edit' ),
			'after'   => $price,
			'total'   => $total,
		);
		$product->set_price( (string) $price );
	}

	/**
	 * Every calculation starts from the prices before the offer, so an offer that no longer applies
	 * leaves nothing behind. A price someone else has set since is left alone.
	 */
	public static function restore(): void {
		foreach ( self::$lowered as $line ) {
			if ( abs( (float) $line['product']->get_price( 'edit' ) - $line['after'] ) < 0.000001 ) {
				$line['product']->set_price( $line['before'] );
			}
		}
		self::$lowered = array();
	}

	/** The saving in this calculation, in the prices the shop enters. */
	public static function saving(): float {
		return (float) array_sum( array_column( self::$lowered, 'total' ) );
	}

	/**
	 * Keeps the saving next to the totals WooCommerce stores: a later request checks coupons against
	 * those totals without calculating them again.
	 *
	 * @param mixed $cart WC_Cart.
	 */
	public static function remember( $cart ): void {
		if ( ! $cart instanceof \WC_Cart || WC()->cart !== $cart || ! WC()->session ) {
			return;
		}
		$net   = 0.0;
		$gross = 0.0;
		foreach ( self::$lowered as $key => $line ) {
			$qty = (int) ( $cart->get_cart_item( $key )['quantity'] ?? 0 );
			if ( $qty <= 0 ) {
				continue;
			}
			$now    = array(
				'qty'   => $qty,
				'price' => $line['after'],
			);
			$full   = array(
				'qty'   => $qty,
				'price' => $line['after'] + $line['total'] / $qty,
			);
			$net   += self::net( $line['product'], $full ) - self::net( $line['product'], $now );
			$gross += (float) wc_get_price_including_tax( $line['product'], $full ) - (float) wc_get_price_including_tax( $line['product'], $now );
		}
		WC()->session->set( self::SESSION, $gross > 0.0 ? array( $net, $gross - $net ) : null );
	}

	/**
	 * A line without tax, rounded as the cart rounds it.
	 *
	 * @param \WC_Product                   $product Product.
	 * @param array{qty:int,price:float} $line    Quantity and unit price.
	 */
	private static function net( \WC_Product $product, array $line ): float {
		$net = (float) wc_get_price_excluding_tax( $product, $line );
		return 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' ) ? $net : round( $net, wc_get_price_decimals() );
	}

	/** The cart's subtotal at full price, without tax. */
	public static function subtotal( \WC_Cart $cart ): float {
		return self::tidy( (float) $cart->get_subtotal() + self::stored( $cart )[0] );
	}

	/** The tax on subtotal(). */
	public static function subtotal_tax( \WC_Cart $cart ): float {
		return self::tidy( (float) $cart->get_subtotal_tax() + self::stored( $cart )[1] );
	}

	/**
	 * @param mixed $subtotal An order's subtotal.
	 * @return mixed
	 */
	public static function order_read( $subtotal ) {
		self::$order_read = true;
		return $subtotal;
	}

	/**
	 * @param mixed $subtotal The cart's subtotal.
	 * @return mixed
	 */
	public static function cart_read( $subtotal ) {
		self::$order_read = false;
		return $subtotal;
	}

	/**
	 * @param mixed $below  Whether WooCommerce finds the subtotal too low.
	 * @param mixed $coupon WC_Coupon.
	 * @return mixed
	 */
	public static function below_minimum( $below, $coupon ) {
		$cart = self::cart_with_offer();
		return ! $below || ! $coupon instanceof \WC_Coupon || null === $cart ? $below : (float) $coupon->get_minimum_amount() > self::displayed( $cart );
	}

	/**
	 * @param mixed $above  Whether WooCommerce finds the subtotal too high.
	 * @param mixed $coupon WC_Coupon.
	 * @return mixed
	 */
	public static function above_maximum( $above, $coupon ) {
		$cart = self::cart_with_offer();
		return $above || ! $coupon instanceof \WC_Coupon || null === $cart ? $above : (float) $coupon->get_maximum_amount() < self::displayed( $cart );
	}

	/** The full-price subtotal as the shop displays prices, which is what WooCommerce's own limits use. */
	private static function displayed( \WC_Cart $cart ): float {
		return self::tidy( self::subtotal( $cart ) + ( $cart->display_prices_including_tax() ? self::subtotal_tax( $cart ) : 0.0 ) );
	}

	/** The cart, when it is what WooCommerce is checking and an offer lowers it. */
	private static function cart_with_offer(): ?\WC_Cart {
		$cart = function_exists( 'WC' ) && ! self::$order_read ? WC()->cart : null;
		return $cart instanceof \WC_Cart && self::stored( $cart )[0] > 0.0 ? $cart : null;
	}

	/** @return array{0:float,1:float} The saving in the cart's current totals: without tax, and its tax. */
	private static function stored( \WC_Cart $cart ): array {
		$saving = self::$booted && WC()->session && ! $cart->is_empty() ? WC()->session->get( self::SESSION ) : null;
		return is_array( $saving ) ? array( (float) ( $saving[0] ?? 0 ), (float) ( $saving[1] ?? 0 ) ) : array( 0.0, 0.0 );
	}

	/** Removes what adding fractions leaves behind, so that an amount equal to the limit counts as equal. */
	private static function tidy( float $amount ): float {
		return round( $amount, 4 );
	}
}
