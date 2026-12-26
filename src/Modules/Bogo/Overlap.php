<?php

declare( strict_types=1 );

namespace Moksafocou\Modules\Bogo;

use Moksafocou\Support\CartStock;

defined( 'ABSPATH' ) || exit;

/**
 * Products that a Buy X Get Y coupon lists on both sides. They always count as items bought, so they
 * are never discounted; the shop owner and the shopper are both told so.
 */
final class Overlap {

	/** How many names the notice lists. */
	private const NAMES = 5;

	/**
	 * What a product is for this offer: an item to buy, an item to discount, or neither.
	 *
	 * @param \WC_Product         $product Product.
	 * @param array<string,mixed> $cfg     From BogoMeta::read().
	 */
	public static function role( \WC_Product $product, array $cfg ): string {
		if ( self::matches( $product, $cfg['trigger_product_ids'], $cfg['trigger_category_ids'] ) ) {
			return 'trigger';
		}
		return self::matches( $product, $cfg['reward_product_ids'], $cfg['reward_category_ids'] ) ? 'reward' : 'none';
	}

	/**
	 * Whether a product is set both as an item to buy and as an item to discount.
	 *
	 * @param \WC_Product         $product Product.
	 * @param array<string,mixed> $cfg     From BogoMeta::read().
	 */
	public static function on_both_sides( \WC_Product $product, array $cfg ): bool {
		return self::matches( $product, $cfg['trigger_product_ids'], $cfg['trigger_category_ids'] )
			&& self::matches( $product, $cfg['reward_product_ids'], $cfg['reward_category_ids'] );
	}

	/**
	 * Names of the categories and products set on both sides, up to a handful.
	 *
	 * @param array<string,mixed> $cfg From BogoMeta::read().
	 * @return array<int,string>
	 */
	public static function names( array $cfg ): array {
		$names = array();
		$same  = array_intersect( $cfg['trigger_category_ids'], $cfg['reward_category_ids'] );
		foreach ( $same as $id ) {
			$term = get_term( (int) $id, 'product_cat' );
			if ( $term instanceof \WP_Term ) {
				$names[] = $term->name;
			}
		}

		$ids = array_merge(
			$cfg['reward_product_ids'],
			$cfg['trigger_product_ids'],
			// Products of a category that is itself on both sides are covered by its name.
			array_diff(
				array_intersect( self::in_categories( $cfg['trigger_category_ids'] ), self::in_categories( $cfg['reward_category_ids'] ) ),
				self::in_categories( $same )
			)
		);
		foreach ( array_unique( $ids ) as $id ) {
			if ( count( $names ) >= self::NAMES ) {
				break;
			}
			$product = wc_get_product( $id );
			if ( $product instanceof \WC_Product && 'trash' !== $product->get_status() && self::on_both_sides( $product, $cfg ) ) {
				$names[] = $product->get_name();
			}
		}
		return array_slice( array_values( array_unique( $names ) ), 0, self::NAMES );
	}

	/**
	 * Sentence for the shop owner, or '' when nothing is on both sides.
	 *
	 * @param array<string,mixed> $cfg From BogoMeta::read().
	 */
	public static function warning( array $cfg ): string {
		$names = self::names( $cfg );
		if ( array() === $names ) {
			return '';
		}
		return sprintf(
			/* translators: %s: product and category names. */
			__( 'Buy X Get Y: these are set both as items to buy and as gifts: %s. They count as items bought and are never discounted. To discount the same product or category (for example buy one get one free), use the "Nth-item discount" type instead.', 'moksa-coupons-for-woocommerce' ),
			implode( ', ', $names )
		);
	}

	/**
	 * Whether the shopper can still add an item that the offer would discount.
	 *
	 * @param array<string,mixed> $cfg From BogoMeta::read().
	 * @return string 'available', 'out_of_stock', or 'none' when no item can ever be discounted.
	 */
	public static function reward_state( array $cfg ): string {
		$state = 'none';
		foreach ( $cfg['reward_product_ids'] as $id ) {
			$product = wc_get_product( $id );
			// A shopper buys a variation, and each one can be an item to buy instead.
			$choices = $product instanceof \WC_Product_Variable ? array_map( 'wc_get_product', $product->get_children() ) : array( $product );
			foreach ( $choices as $choice ) {
				if ( ! $choice instanceof \WC_Product || 'reward' !== self::role( $choice, $cfg ) ) {
					continue;
				}
				if ( CartStock::can_supply( $choice, 1 ) ) {
					return 'available';
				}
				$state = 'out_of_stock';
			}
		}

		$listed = self::in_categories( $cfg['reward_category_ids'] );
		if ( array() === $listed ) {
			return $state;
		}
		$gifts = array_diff( $listed, $cfg['trigger_product_ids'], self::in_categories( $cfg['trigger_category_ids'] ) );
		if ( array() === $gifts ) {
			return $state;
		}
		$found = wc_get_products(
			array(
				'status'       => 'publish',
				'limit'        => 1,
				'return'       => 'ids',
				'stock_status' => array( 'instock', 'onbackorder' ),
				'include'      => array_values( $gifts ),
			)
		);
		return array() === $found ? 'out_of_stock' : 'available';
	}

	/**
	 * @param \WC_Product    $product      Product or variation.
	 * @param array<int,int> $product_ids  Configured product IDs.
	 * @param array<int,int> $category_ids Configured category term IDs.
	 */
	private static function matches( \WC_Product $product, array $product_ids, array $category_ids ): bool {
		$pid    = $product->get_id();
		$parent = $product->get_parent_id();
		if ( in_array( $pid, $product_ids, true ) || ( $parent && in_array( $parent, $product_ids, true ) ) ) {
			return true;
		}
		return array() !== $category_ids && array() !== array_intersect( $category_ids, wc_get_product_cat_ids( $parent ? $parent : $pid ) );
	}

	/**
	 * Products in the categories or in any category below them.
	 *
	 * @param array<int,int> $category_ids Category term IDs.
	 * @return array<int,int>
	 */
	private static function in_categories( array $category_ids ): array {
		$terms = array();
		foreach ( $category_ids as $id ) {
			$below = get_term_children( (int) $id, 'product_cat' );
			$terms = array_merge( $terms, array( (int) $id ), is_array( $below ) ? $below : array() );
		}
		$ids = array() === $terms ? array() : get_objects_in_term( array_unique( $terms ), 'product_cat' );
		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	private function __construct() {}
}
