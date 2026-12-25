<?php

declare( strict_types=1 );

namespace Moksafocou\Modules\Bogo;

use Moksafocou\Support\SpecialPriceFrontend;
use Moksafocou\Support\SpecialPriceTypes;

defined( 'ABSPATH' ) || exit;

/**
 * BOGO runtime: turns a 'moksafocou_bogo' coupon into a real discount by lowering the price of
 * reward line items already in the cart (set_price), never via WC's coupon-amount engine. Works for
 * classic AND Block/Store-API because both run the standard WC_Cart calculation.
 *
 * The shared set_price plumbing — boot, one-per-cart validity, cart/order display, savings feed,
 * order persistence and the anti-compounding base-price memo — lives in SpecialPriceFrontend. This
 * class supplies only the BOGO engine (trigger/reward roles → BogoCalc) and its notice wording.
 */
final class Frontend {

	use SpecialPriceFrontend;

	private const ORDER_META       = '_moksafocou_bogo_order_discounts';
	private const COUPON_LINE_META = '_moksafocou_bogo_coupon_discount';

	protected static function coupon_type(): string {
		return BogoMeta::TYPE;
	}

	protected static function css_slug(): string {
		return 'bogo';
	}

	/** before_calculate_totals priority for the BOGO price engine (filterable). */
	protected static function priority(): int {
		return (int) apply_filters( 'moksafocou_bogo_priority', 11 );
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

		// First applied BOGO coupon wins (one per cart — is_valid rejects the rest).
		$code = '';
		foreach ( $applied as $applied_code ) {
			$coupon = SpecialPriceTypes::safe_coupon( (string) $applied_code );
			if ( $coupon instanceof \WC_Coupon && $coupon->is_type( BogoMeta::TYPE ) ) {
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
		$units  = self::cart_units( $cart );
		$plan   = self::plan( $cfg, $units );

		$display = self::set_reward_prices( $cart, $plan['rewards'] );

		self::$price_display = array() === $display ? array() : array( $code => $display );
		self::$notices       = $plan['reward_short'] ? array( $code => self::notice_text( $cfg, $coupon, $units ) ) : array();
	}

	/**
	 * @return array<string,mixed> The coupon's offer settings.
	 */
	public static function config( int $coupon_id ): array {
		return BogoMeta::read( $coupon_id );
	}

	/**
	 * Works out the offer for the items of a cart or an order.
	 *
	 * @param array<string,mixed>                                                          $cfg   From config().
	 * @param array<int,array{key:string,qty:int,price:float,product:\WC_Product}> $units Items at full price.
	 * @return array<string,mixed> Result of BogoCalc::compute().
	 */
	public static function plan( array $cfg, array $units ): array {
		$lines = array();
		foreach ( $units as $line ) {
			$role = Overlap::role( $line['product'], $cfg );
			if ( 'none' !== $role ) {
				$lines[] = $line + array( 'role' => $role );
			}
		}

		return BogoCalc::compute(
			array(
				'trigger_qty'  => $cfg['trigger_qty'],
				'reward_qty'   => $cfg['reward_qty'],
				'reward_mode'  => $cfg['reward_mode'],
				'reward_value' => $cfg['reward_value'],
				'deal_mode'    => $cfg['deal_mode'],
				'repeat_limit' => $cfg['repeat_limit'],
			),
			$lines
		);
	}

	/**
	 * What the shopper has to do to get the discount, or why there is none.
	 *
	 * @param array<string,mixed>            $cfg    Offer settings.
	 * @param \WC_Coupon                     $coupon Coupon.
	 * @param array<int,array<string,mixed>> $units  Items in the cart.
	 */
	private static function notice_text( array $cfg, \WC_Coupon $coupon, array $units ): string {
		$state = Overlap::reward_state( $cfg );
		if ( 'none' === $state ) {
			/* translators: %s: coupon code. */
			return sprintf( __( 'There is no item that the Buy X Get Y offer on "%s" can discount right now.', 'moksa-coupons-for-woocommerce' ), $coupon->get_code() );
		}
		if ( 'out_of_stock' === $state ) {
			/* translators: %s: coupon code. */
			return sprintf( __( 'The item that comes with the Buy X Get Y offer on "%s" is out of stock right now.', 'moksa-coupons-for-woocommerce' ), $coupon->get_code() );
		}
		$msg = trim( (string) ( $cfg['notice_msg'] ?? '' ) );
		if ( '' === $msg ) {
			/* translators: %s: coupon code. */
			$msg = sprintf( __( 'You qualify for the Buy X Get Y offer on "%s" — add the gift to your cart to get the discount.', 'moksa-coupons-for-woocommerce' ), $coupon->get_code() );
		}
		foreach ( $units as $unit ) {
			if ( Overlap::on_both_sides( $unit['product'], $cfg ) ) {
				/* translators: %s: product name. */
				$msg .= ' ' . sprintf( __( '"%s" already counts as an item bought, so please add a different gift.', 'moksa-coupons-for-woocommerce' ), $unit['product']->get_name() );
				break;
			}
		}
		return str_replace(
			array( '{bogo_qty}', '{coupon_code}' ),
			array( (string) ( $cfg['reward_qty'] ?? 1 ), $coupon->get_code() ),
			$msg
		);
	}
}
