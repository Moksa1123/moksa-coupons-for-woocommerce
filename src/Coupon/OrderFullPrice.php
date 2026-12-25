<?php

declare( strict_types=1 );

namespace Moksafocou\Coupon;

defined( 'ABSPATH' ) || exit;

/**
 * The full price, before a special-price offer, that an order line keeps as its subtotal.
 *
 * Order lines are stored without tax. An order's record of its savings comes in two shapes:
 * - a plain list of savings: the subtotals are right;
 * - the savings grouped by coupon: each subtotal is the price paid without tax plus a saving that
 *   still includes tax. settle() puts such an order right and stores the plain list.
 */
final class OrderFullPrice {

	/**
	 * Checkout: writes the full price of a line, split into price and tax for this customer.
	 *
	 * @param \WC_Order_Item_Product $line    New order line.
	 * @param \WC_Product            $product Product in the cart.
	 * @param float                  $full    Full price of the line as the shop enters prices.
	 * @param int                    $qty     Quantity.
	 */
	public static function write( \WC_Order_Item_Product $line, \WC_Product $product, float $full, int $qty ): void {
		$net = (float) wc_get_price_excluding_tax(
			$product,
			array(
				'qty'   => $qty,
				'price' => $full / max( 1, $qty ),
			)
		);
		$line->set_subtotal( (string) $net );
		$taxes = $line->get_taxes();
		if ( array() !== $taxes['total'] ) {
			$taxes['subtotal'] = \WC_Tax::calc_tax( $net, \WC_Tax::get_rates( $product->get_tax_class(), WC()->customer ), false );
			$line->set_taxes( $taxes );
		}
	}

	/**
	 * The savings on record, whichever shape they are in.
	 *
	 * @return array<int,array{name:string,quantity:int,total:float}>
	 */
	public static function record( \WC_Abstract_Order $order, string $meta_key ): array {
		$rows = $order->get_meta( $meta_key, true );
		if ( ! is_array( $rows ) || array() === $rows ) {
			return array();
		}
		if ( self::grouped( $rows ) ) {
			$rows = array_merge( ...array_map( 'array_values', array_filter( array_values( $rows ), 'is_array' ) ) );
		}
		return array_values( array_filter( $rows, static fn( $row ): bool => is_array( $row ) && isset( $row['name'], $row['quantity'], $row['total'] ) ) );
	}

	/** @param array<int|string,mixed> $rows */
	private static function grouped( array $rows ): bool {
		$first = reset( $rows );
		return is_array( $first ) && ! isset( $first['total'] );
	}

	/**
	 * Finds the line each saving belongs to. Lines are matched by name, as the record has no line id.
	 *
	 * @param array<int,array{name:string,quantity:int,total:float}> $rows  Savings on record.
	 * @param array<int|string,\WC_Order_Item_Product>                $lines Order lines.
	 * @return array<int|string,array{name:string,quantity:int,total:float}> By line key.
	 */
	public static function match( array $rows, array $lines ): array {
		$out = array();
		foreach ( $rows as $row ) {
			foreach ( $lines as $key => $line ) {
				if ( ! isset( $out[ $key ] ) && $line->get_name() === $row['name'] && (int) $line->get_quantity() >= (int) $row['quantity'] ) {
					$out[ $key ] = $row;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Puts the subtotals right on an order whose record is grouped by coupon.
	 *
	 * @param \WC_Abstract_Order                       $order    Order.
	 * @param string                                   $meta_key Its record of savings.
	 * @param array<int|string,\WC_Order_Item_Product> $lines    Its lines.
	 * @param bool                                     $totals   Whether the line totals were just set from the subtotals and have to follow.
	 * @return array<int|string,float> Full price of the lines put right, as the shop enters prices.
	 */
	public static function settle( \WC_Abstract_Order $order, string $meta_key, array $lines, bool $totals ): array {
		$rows = $order->get_meta( $meta_key, true );
		if ( ! is_array( $rows ) || array() === $rows || ! self::grouped( $rows ) ) {
			return array();
		}
		$rows = self::record( $order, $meta_key );
		$out  = array();
		foreach ( self::match( $rows, $lines ) as $key => $row ) {
			$line = $lines[ $key ];
			if ( ! self::holds_tax( $order, $line ) ) {
				continue;
			}
			$rates    = self::rates( $order, $line );
			$subtotal = (float) $line->get_subtotal();
			$full     = self::full_price( $subtotal, (float) $line->get_subtotal_tax(), (float) $row['total'], $rates );
			$net      = $full - array_sum( \WC_Tax::calc_tax( $full, $rates, true ) );
			$line->set_subtotal( (string) $net );
			if ( $totals ) {
				$line->set_total( (string) max( 0.0, $net - ( $subtotal - (float) $line->get_total() ) ) );
			}
			$taxes = $line->get_taxes();
			if ( array() !== $taxes['total'] ) {
				$taxes['subtotal'] = \WC_Tax::calc_tax( $net, $rates, false );
				$line->set_taxes( $taxes );
			}
			$out[ $key ] = $full;
		}
		$order->update_meta_data( $meta_key, $rows );
		return $out;
	}

	/**
	 * The full price with tax. The line's tax is either that of the price paid, as checkout wrote it, or
	 * has since been worked out again from the subtotal; the second is told by how far it is from the
	 * tax of the subtotal.
	 *
	 * @param float                                 $subtotal Stored subtotal.
	 * @param float                                 $tax      Stored tax of the subtotal.
	 * @param float                                 $saving   Saving on record, with tax.
	 * @param array<int|string,array<string,mixed>> $rates    Tax rates of the line.
	 */
	private static function full_price( float $subtotal, float $tax, float $saving, array $rates ): float {
		$tax_of = static fn( float $amount ): float => (float) array_sum( \WC_Tax::calc_tax( $amount, $rates, false ) );
		if ( abs( $tax_of( $subtotal ) - $tax ) < $tax_of( $saving ) / 2 ) {
			$tax = $tax_of( $subtotal - $saving );
		}
		return round( $subtotal + $tax, wc_get_price_decimals() );
	}

	/** Whether the shop entered this line's price with tax that the stored amounts leave out. */
	public static function holds_tax( \WC_Abstract_Order $order, \WC_Order_Item_Product $line ): bool {
		return $order->get_prices_include_tax() && wc_tax_enabled() && 'taxable' === $line->get_tax_status() && 'yes' !== $order->get_meta( 'is_vat_exempt' );
	}

	/** @return array<int|string,array<string,mixed>> Tax rates of a line at the order's address. */
	public static function rates( \WC_Abstract_Order $order, \WC_Order_Item_Product $line ): array {
		$place = $order->get_taxable_location();
		return \WC_Tax::get_rates_from_location( $line->get_tax_class(), array( $place['country'], $place['state'], $place['postcode'], $place['city'] ) );
	}

	private function __construct() {}
}
