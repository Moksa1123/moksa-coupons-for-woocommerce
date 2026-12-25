<?php

declare( strict_types=1 );

namespace Moksafocou\Coupon;

use Moksafocou\Coupon\Meta\Keys;
use Moksafocou\Modules\DiscountTiers\Engine;
use Moksafocou\Support\Tiers;

defined( 'ABSPATH' ) || exit;

/**
 * Applies a percent coupon's maximum discount and tiers when WooCommerce calculates an ORDER.
 *
 * WooCommerce lets plugins change a percent coupon's discount line by line for a cart only. For an
 * order it reads the items to discount, then the coupon's percentage, and does the rest itself. So
 * each line's discount is worked out here from the order's own items, line by line as in the cart,
 * and handed over as copies of the items worth exactly that much, to be discounted by 100%. The 100
 * is given to that one read only. Nothing is written to the coupon object, and nothing is kept from
 * one calculation to the next.
 *
 * The coupon line also records the settings in use, so an order can still be recalculated after the
 * coupon itself is deleted. While the coupon exists, its current settings are used.
 */
final class OrderPercent {

	/** Coupon-line meta: the maximum discount and tier settings the coupon had. */
	public const RULES_META = '_moksafocou_percent_rules';

	private const TIER_KEYS = array(
		Keys::TIERS_ENABLED,
		Keys::TIERS,
		Keys::TIERS_BASIS,
		Keys::TIERS_TARGET_MODE,
		Keys::TIERS_TARGET_PRODUCTS,
		Keys::TIERS_TARGET_CATEGORIES,
	);

	private static bool $cap = false;

	private static bool $tiers = false;

	/** @var \WeakMap<\WC_Coupon,float>|null Coupons whose next read of the percentage is answered here. */
	private static ?\WeakMap $next = null;

	/** Called by the maximum discount module. */
	public static function use_cap(): void {
		self::$cap = true;
		self::boot();
	}

	/** Called by the tiered discount module. */
	public static function use_tiers(): void {
		self::$tiers = true;
		self::boot();
	}

	private static function boot(): void {
		if ( null !== self::$next ) {
			return;
		}
		self::$next = new \WeakMap();
		add_filter( 'woocommerce_coupon_get_items_to_apply', array( self::class, 'prepare' ), 90, 3 );
		add_filter( 'woocommerce_coupon_get_amount', array( self::class, 'amount' ), 90, 2 );
		add_filter( 'woocommerce_order_recalculate_coupons_coupon_object', array( self::class, 'recalculating' ), 10, 3 );
		add_action( 'woocommerce_checkout_create_order_coupon_item', array( self::class, 'record_checkout' ), 10, 3 );
		if ( is_admin() ) {
			add_action( 'woocommerce_admin_order_totals_after_total', array( \Moksafocou\Admin\OrderCouponNotice::class, 'render' ) );
		}
	}

	/** Whether the coupon has a maximum discount or tiers that an enabled module enforces. */
	public static function applies( \WC_Coupon $coupon ): bool {
		return $coupon->is_type( 'percent' ) && ( self::cap_of( $coupon ) > 0.0 || self::has_tiers( $coupon ) );
	}

	/**
	 * Works out the discount just before WooCommerce reads the percentage.
	 *
	 * @param mixed $items     Items the coupon is about to be applied to: copies made for this coupon.
	 * @param mixed $coupon    WC_Coupon.
	 * @param mixed $discounts WC_Discounts.
	 * @return mixed The items that get a discount.
	 */
	public static function prepare( $items, $coupon, $discounts ) {
		if ( ! $coupon instanceof \WC_Coupon || ! $discounts instanceof \WC_Discounts || ! is_array( $items ) ) {
			return $items;
		}
		unset( self::$next[ $coupon ] );
		if ( ! $discounts->get_object() instanceof \WC_Abstract_Order || ! self::applies( $coupon ) ) {
			return $items;
		}

		$cap = self::cap_of( $coupon );
		if ( self::has_tiers( $coupon ) ) {
			$scope   = Engine::scope( $coupon );
			$items   = array_filter( $items, static fn( $item ): bool => self::in_scope( $item, $scope ) );
			$amounts = self::amounts( $items, $coupon, $discounts );
			$base    = (float) wc_remove_number_precision( array_sum( $amounts ) );

			list( $subtotal, $qty, $weight ) = self::measure( $discounts->get_items() );

			// Tiers with dates are those of the day the order was placed, whenever it is edited.
			$placed = $discounts->get_object()->get_date_created();
			$tier   = Engine::tier( $coupon, $subtotal, $qty, $weight, $base, $placed ? $placed->getTimestamp() : null );
			$grants = 'fixed' === $tier['kind']
				? self::share( $amounts, wc_add_number_precision( min( $tier['value'], $base ) ) )
				: self::percent_of( $amounts, $tier['value'] );
		} else {
			$amounts = self::amounts( $items, $coupon, $discounts );
			$percent = (float) $coupon->get_amount( 'edit' );
			if ( array_sum( $amounts ) * $percent / 100 <= wc_add_number_precision( $cap ) ) {
				return $items; // The maximum is not reached: WooCommerce's own calculation stands.
			}
			$grants = self::percent_of( $amounts, $percent );
		}
		if ( $cap > 0.0 ) {
			$grants = self::cap( $grants, (int) wc_add_number_precision( $cap ) );
		}

		foreach ( $items as $index => $item ) {
			$left  = $discounts->get_discounted_price_in_cents( $item );
			$grant = min( $left, $grants[ $index ] );
			if ( $grant <= 0 ) {
				unset( $items[ $index ] );
				continue;
			}
			// What earlier coupons took is still counted against the copy, so it stays in its price.
			$item->price   += $grant - $left;
			$item->quantity = 1; // Limits on the number of items are already in the amounts.
		}
		self::$next[ $coupon ] = 100.0;
		return $items;
	}

	/**
	 * Answers the read of the percentage that follows prepare(), once.
	 *
	 * @param mixed $amount Coupon amount.
	 * @param mixed $coupon WC_Coupon.
	 * @return mixed
	 */
	public static function amount( $amount, $coupon ) {
		if ( ! $coupon instanceof \WC_Coupon || ! isset( self::$next[ $coupon ] ) ) {
			return $amount;
		}
		$amount = self::$next[ $coupon ];
		unset( self::$next[ $coupon ] );
		return $amount;
	}

	/**
	 * Keeps the coupon line's record current, or restores the settings of a deleted coupon from it.
	 *
	 * @param mixed $coupon Coupon about to be applied again.
	 * @param mixed $code   Its code.
	 * @param mixed $item   WC_Order_Item_Coupon.
	 * @return mixed
	 */
	public static function recalculating( $coupon, $code, $item ) {
		if ( ! $coupon instanceof \WC_Coupon || ! $item instanceof \WC_Order_Item_Coupon ) {
			return $coupon;
		}
		if ( wc_get_coupon_id_by_code( (string) $code ) ) {
			self::record( $item, $coupon );
			return $coupon;
		}
		$rules = $item->get_meta( self::RULES_META, true );
		if ( is_array( $rules ) && array() !== $rules ) {
			// WooCommerce turns a deleted coupon without an amount into a fixed discount.
			$coupon->set_discount_type( 'percent' );
			foreach ( $rules as $key => $value ) {
				$coupon->update_meta_data( (string) $key, $value );
			}
		}
		return $coupon;
	}

	/**
	 * @param mixed $item   WC_Order_Item_Coupon.
	 * @param mixed $code   Coupon code.
	 * @param mixed $coupon WC_Coupon.
	 */
	public static function record_checkout( $item, $code, $coupon ): void {
		if ( $item instanceof \WC_Order_Item_Coupon && $coupon instanceof \WC_Coupon ) {
			self::record( $item, $coupon );
		}
	}

	private static function record( \WC_Order_Item_Coupon $item, \WC_Coupon $coupon ): void {
		$rules = array();
		if ( $coupon->is_type( 'percent' ) ) {
			if ( self::cap_of( $coupon ) > 0.0 ) {
				$rules[ Keys::DISCOUNT_CAP ] = $coupon->get_meta( Keys::DISCOUNT_CAP, true );
			}
			if ( self::has_tiers( $coupon ) ) {
				foreach ( self::TIER_KEYS as $key ) {
					$rules[ $key ] = $coupon->get_meta( $key, true );
				}
			}
		}
		if ( array() !== $rules ) {
			$item->update_meta_data( self::RULES_META, $rules );
		} elseif ( $item->meta_exists( self::RULES_META ) ) {
			$item->delete_meta_data( self::RULES_META );
		}
	}

	private static function cap_of( \WC_Coupon $coupon ): float {
		return self::$cap ? max( 0.0, (float) $coupon->get_meta( Keys::DISCOUNT_CAP, true ) ) : 0.0;
	}

	private static function has_tiers( \WC_Coupon $coupon ): bool {
		return self::$tiers && 'yes' === $coupon->get_meta( Keys::TIERS_ENABLED, true );
	}

	/**
	 * Pure: a percentage of each amount, rounded line by line as the cart does.
	 *
	 * @param array<int|string,float> $amounts In the smallest currency unit.
	 * @return array<int|string,int>
	 */
	public static function percent_of( array $amounts, float $percent ): array {
		return array_map( static fn( float $amount ): int => (int) wc_round_discount( $amount * $percent / 100, 0 ), $amounts );
	}

	/**
	 * Pure: a fixed total spread over the amounts in proportion. The parts add up to the total.
	 *
	 * @param array<int|string,float> $amounts In the smallest currency unit.
	 * @return array<int|string,int>
	 */
	public static function share( array $amounts, float $total ): array {
		$sum    = array_sum( $amounts );
		$passed = 0.0;
		$given  = 0;
		$out    = array();
		foreach ( $amounts as $index => $amount ) {
			$passed       += $amount;
			$upto          = $sum > 0.0 ? (int) round( $total * $passed / $sum ) : 0;
			$out[ $index ] = $upto - $given;
			$given         = $upto;
		}
		return $out;
	}

	/**
	 * Pure: the discounts in order until the maximum is used up, as DiscountCap does in the cart.
	 *
	 * @param array<int|string,int> $grants In the smallest currency unit.
	 * @return array<int|string,int>
	 */
	public static function cap( array $grants, int $left ): array {
		foreach ( $grants as $index => $grant ) {
			$grants[ $index ] = max( 0, min( $grant, $left ) );
			$left            -= $grants[ $index ];
		}
		return $grants;
	}

	/**
	 * @param mixed                                                                  $item  Item of WC_Discounts.
	 * @param array{mode:string,products:array<int,int>,categories:array<int,int>} $scope Tier scope.
	 */
	private static function in_scope( $item, array $scope ): bool {
		$line = $item->object ?? null;
		if ( ! $line instanceof \WC_Order_Item_Product ) {
			return 'all' === $scope['mode'];
		}
		$product_id = (int) $line->get_product_id();
		$categories = $product_id > 0 ? array_map( 'intval', wc_get_product_cat_ids( $product_id ) ) : array();
		return Tiers::is_targeted( $scope['mode'], $scope['products'], $scope['categories'], $product_id, (int) $line->get_variation_id(), $categories );
	}

	/**
	 * The order's subtotal, quantity and weight, as Engine::measure() reads them from a cart.
	 *
	 * @param array<int|string,object> $items Items of WC_Discounts.
	 * @return array{0:float,1:int,2:float}
	 */
	private static function measure( array $items ): array {
		$subtotal = 0.0;
		$qty      = 0;
		$weight   = 0.0;
		foreach ( $items as $item ) {
			$count     = (int) $item->quantity;
			$subtotal += (float) wc_remove_number_precision( (float) $item->price );
			$qty      += $count;
			if ( $item->product instanceof \WC_Product ) {
				$weight += (float) $item->product->get_weight() * $count;
			}
		}
		return array( $subtotal, $qty, $weight );
	}

	/**
	 * The amount of each line WooCommerce is about to take the percentage of: the same prices and
	 * quantities WC_Discounts::apply_coupon_percent() uses.
	 *
	 * @param array<int|string,object> $items Items to discount.
	 * @return array<int|string,float> In the smallest currency unit, with the keys of $items.
	 */
	private static function amounts( array $items, \WC_Coupon $coupon, \WC_Discounts $discounts ): array {
		$sequential = 'yes' === get_option( 'woocommerce_calc_discounts_sequentially', 'no' );
		$limit      = (int) $coupon->get_limit_usage_to_x_items();
		$used       = 0;
		$out        = array();
		foreach ( $items as $index => $item ) {
			$price         = $sequential ? $discounts->get_discounted_price_in_cents( $item ) : round( (float) $item->price );
			$qty           = $limit > 0 ? min( $limit - $used, $item->quantity ) : $item->quantity;
			$out[ $index ] = (float) $price / $item->quantity * $qty;
			$used         += $qty;
		}
		return $out;
	}
}
