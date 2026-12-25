<?php

declare( strict_types=1 );

namespace Moksafocou\Modules\MixMatch;

use Moksafocou\Support\SpecialPriceFrontend;
use Moksafocou\Support\SpecialPriceTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Mix & match runtime: turns a 'moksafocou_mixmatch' coupon into a real discount by lowering the
 * price of the bundle-priced units already in the cart (set_price), never via WC's coupon-amount
 * engine. Works for classic AND Block/Store-API because both run the standard WC_Cart calculation.
 *
 * The shared set_price plumbing (boot, one-per-cart validity, cart/order display, savings feed,
 * persistence, anti-compounding base price) lives in SpecialPriceFrontend; this class supplies only
 * the mix & match engine (set membership → MixMatchCalc) and its notice wording.
 */
final class Frontend {

	use SpecialPriceFrontend;

	private const ORDER_META       = '_moksafocou_mixmatch_order_discounts';
	private const COUPON_LINE_META = '_moksafocou_mixmatch_coupon_discount';

	protected static function coupon_type(): string {
		return MixMatchMeta::TYPE;
	}

	protected static function css_slug(): string {
		return 'mixmatch';
	}

	/** before_calculate_totals priority for the Mix & Match price engine (filterable). */
	protected static function priority(): int {
		return (int) apply_filters( 'moksafocou_mixmatch_priority', 11 );
	}

	/**
	 * @param mixed $cart WC_Cart passed by the hook.
	 */
	public static function apply( $cart ): void {
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		$applied = $cart->get_applied_coupons();
		if ( empty( $applied ) ) {
			self::reset();
			return;
		}

		$code = '';
		foreach ( $applied as $applied_code ) {
			$coupon = SpecialPriceTypes::safe_coupon( (string) $applied_code );
			if ( $coupon instanceof \WC_Coupon && $coupon->is_type( MixMatchMeta::TYPE ) ) {
				$code = $applied_code;
				break;
			}
		}
		if ( '' === $code ) {
			self::reset();
			return;
		}

		$coupon = new \WC_Coupon( $code );
		$cfg    = self::config( $coupon->get_id() );
		$plan   = self::plan( $cfg, self::cart_units( $cart ) );

		$display = self::set_reward_prices( $cart, $plan['rewards'] );

		self::$price_display = array() === $display ? array() : array( $code => $display );
		self::$notices       = $plan['short'] ? array( $code => self::notice_text( $cfg, $coupon ) ) : array();
	}

	/**
	 * @return array<string,mixed> The coupon's offer settings.
	 */
	public static function config( int $coupon_id ): array {
		return MixMatchMeta::read( $coupon_id );
	}

	/**
	 * Works out the offer for the items of a cart or an order.
	 *
	 * @param array<string,mixed>                                                          $cfg   From config().
	 * @param array<int,array{key:string,qty:int,price:float,product:\WC_Product}> $units Items at full price.
	 * @return array<string,mixed> Result of MixMatchCalc::compute().
	 */
	public static function plan( array $cfg, array $units ): array {
		$lines = array();
		foreach ( $units as $line ) {
			if ( self::is_member( $line['product'], $cfg ) ) {
				$lines[] = $line;
			}
		}

		return MixMatchCalc::compute(
			array(
				'qty'          => $cfg['qty'],
				'price_mode'   => $cfg['price_mode'],
				'price_value'  => $cfg['price_value'],
				'deal_mode'    => $cfg['deal_mode'],
				'repeat_limit' => $cfg['repeat_limit'],
			),
			$lines
		);
	}

	/** Whether a product is a member of the set. Empty config (no products AND no categories) = all. */
	private static function is_member( \WC_Product $product, array $cfg ): bool {
		$product_ids  = $cfg['product_ids'];
		$category_ids = $cfg['category_ids'];
		if ( array() === $product_ids && array() === $category_ids ) {
			return true;
		}
		$pid       = $product->get_id();
		$parent_id = $product->get_parent_id();
		if ( in_array( $pid, $product_ids, true ) || ( $parent_id && in_array( $parent_id, $product_ids, true ) ) ) {
			return true;
		}
		if ( ! empty( $category_ids ) && function_exists( 'wc_get_product_cat_ids' ) ) {
			$terms = wc_get_product_cat_ids( $parent_id ? $parent_id : $pid );
			if ( array_intersect( $category_ids, $terms ) ) {
				return true;
			}
		}
		return false;
	}

	private static function notice_text( array $cfg, \WC_Coupon $coupon ): string {
		$msg = trim( (string) ( $cfg['notice_msg'] ?? '' ) );
		if ( '' === $msg ) {
			/* translators: %d: required item count N. */
			$msg = sprintf( __( 'Pick any %d items to enjoy the special price.', 'moksa-coupons-for-woocommerce' ), (int) ( $cfg['qty'] ?? 1 ) );
		}
		return str_replace(
			array( '{mixmatch_qty}', '{coupon_code}' ),
			array( (string) ( $cfg['qty'] ?? 1 ), $coupon->get_code() ),
			$msg
		);
	}
}
