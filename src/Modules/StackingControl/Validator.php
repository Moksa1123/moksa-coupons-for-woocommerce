<?php

declare( strict_types=1 );

namespace Moksafocou\Modules\StackingControl;

use Moksafocou\Coupon\OrderCoupons;
use Moksafocou\Coupon\OrderSubject;
use Moksafocou\Coupon\Subject;
use Moksafocou\Coupon\Subjects;

defined( 'ABSPATH' ) || exit;

/**
 * Enforces coupon stacking rules at apply + recalculation time via the shared
 * woocommerce_coupon_is_valid path (classic + Block/Store API). A conflict throws an
 * Exception whose message names the conflicting coupon; for the Block checkout the
 * message is restored through woocommerce_coupon_error.
 *
 * Runs at priority 12 — after the conditions Validator (10) and BOGO (11) — so those
 * cheaper, single-coupon checks fail first and we only reach stacking once a coupon
 * is otherwise valid.
 */
final class Validator {

	/** @var array<int,string> Custom error message per coupon id, for the Block error filter. */
	private static array $last_error = array();

	/**
	 * @param mixed $valid  WC's prior validity result.
	 * @param mixed $coupon WC_Coupon.
	 * @return mixed
	 * @throws \Exception When the coupon conflicts with an already-applied coupon.
	 */
	public static function validate( $valid, $coupon, $discounts = null ) {
		if ( ! $coupon instanceof \WC_Coupon ) {
			return $valid;
		}
		if ( OrderCoupons::already_applied( $discounts, $coupon ) ) {
			return $valid;
		}
		$subject  = Subjects::for_discounts( $discounts );
		$conflict = self::conflict( $coupon, $subject );
		if ( null === $conflict ) {
			return $valid;
		}

		$id  = $coupon->get_id();
		$cfg = StackConfig::read( $coupon );
		// The coupon's own message is written for shoppers; an order editor needs the other code.
		$msg = '' !== trim( $cfg['msg'] ) && ! $subject instanceof OrderSubject
			? $cfg['msg']
			: sprintf(
				/* translators: %s: the conflicting coupon code. */
				__( 'This coupon cannot be used together with "%s".', 'moksa-coupons-for-woocommerce' ),
				$conflict
			);
		self::$last_error[ $id ] = $msg;
		throw new \Exception( wp_kses_post( $msg ) );
	}

	/**
	 * The conflicting already-applied coupon code, or null. Builds the "others" rule
	 * set from the coupons on the basket (excluding the one under validation).
	 */
	public static function conflict( \WC_Coupon $coupon, Subject $subject ): ?string {
		$code = StackConfig::normalize( $coupon->get_code() );
		$self = StackConfig::read( $coupon );

		$others = array();
		foreach ( $subject->applied_coupons() as $applied_code ) {
			$norm = StackConfig::normalize( (string) $applied_code );
			if ( $norm === $code || '' === $norm ) {
				continue;
			}
			$other = new \WC_Coupon( (string) $applied_code );
			if ( ! $other->get_id() ) {
				continue;
			}
			$rules    = StackConfig::read( $other );
			$others[] = array(
				'code'       => $norm,
				'no_stack'   => $rules['no_stack'],
				'allowed'    => $rules['allowed'],
				'disallowed' => $rules['disallowed'],
			);
		}

		return StackConfig::stack_conflict( $code, $self, $others );
	}

	/**
	 * Store API shows WC_Coupon::get_error_message() (by code), not the thrown
	 * Exception text — restore our custom message here.
	 *
	 * @param mixed $message Default WC message.
	 * @param mixed $code    Error code.
	 * @param mixed $coupon  WC_Coupon.
	 * @return mixed
	 */
	public static function block_error( $message, $code, $coupon ) {
		if ( $coupon instanceof \WC_Coupon && isset( self::$last_error[ $coupon->get_id() ] ) ) {
			return self::$last_error[ $coupon->get_id() ];
		}
		return $message;
	}
}
