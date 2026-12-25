<?php

declare( strict_types=1 );

namespace Moksafocou\Tests\Unit;

use Moksafocou\Coupon\OrderPercent;
use Moksafocou\Coupon\OrderSpecialPrice;
use PHPUnit\Framework\TestCase;

final class OrderDiscountMathTest extends TestCase {

	public function test_a_shared_total_always_adds_up(): void {
		$this->assertSame( 333, array_sum( OrderPercent::share( array( 1280.0, 500.0, 333.0 ), 333.0 ) ) );
		$this->assertSame( array( 34, 33, 33 ), array_values( self::sorted( OrderPercent::share( array( 1.0, 1.0, 1.0 ), 100.0 ) ) ) );
		$this->assertSame( array( 0, 0 ), OrderPercent::share( array( 0.0, 0.0 ), 100.0 ) );
	}

	public function test_the_maximum_is_used_up_in_order(): void {
		$this->assertSame( array( 'a' => 150, 'b' => 50, 'c' => 0 ), OrderPercent::cap( array( 'a' => 150, 'b' => 100, 'c' => 20 ), 200 ) );
		$this->assertSame( array( 10, 20 ), OrderPercent::cap( array( 10, 20 ), 200 ) );
	}

	public function test_a_unit_price_survives_a_rounded_subtotal(): void {
		$this->assertSame( 1280.0, OrderSpecialPrice::unit_price( 1280.3, 1, 0 ) );
		$this->assertSame( 500.0, OrderSpecialPrice::unit_price( 1499.6, 3, 0 ) );
		$this->assertSame( 333.33, OrderSpecialPrice::unit_price( 666.6633, 2, 2 ) );
	}

	public function test_a_subtotal_that_does_not_divide_is_kept_exact(): void {
		$this->assertSame( 1000.0, OrderSpecialPrice::unit_price( 1000.0, 3, 0 ) * 3 );
	}

	/**
	 * @param array<int,int> $parts Parts.
	 * @return array<int,int>
	 */
	private static function sorted( array $parts ): array {
		rsort( $parts );
		return $parts;
	}
}
