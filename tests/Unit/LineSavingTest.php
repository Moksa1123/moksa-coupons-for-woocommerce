<?php

declare( strict_types=1 );

namespace Moksafocou\Tests\Unit;

use Moksafocou\Coupon\LineSaving;
use PHPUnit\Framework\TestCase;

final class LineSavingTest extends TestCase {

	public function test_the_two_figures_are_never_added_up(): void {
		$this->assertSame( 160.0, LineSaving::resolve( 160.0, array() ) );
		$this->assertSame( 100.0, LineSaving::resolve( 100.0, array( '500', '', '' ) ) );
	}

	public function test_uses_the_recorded_saving_of_any_special_price_type(): void {
		$this->assertSame( 500.0, LineSaving::resolve( 0.0, array( '500', '', '' ) ) );
		$this->assertSame( 1280.0, LineSaving::resolve( 0.0, array( '', '1280', '' ) ) );
		$this->assertSame( 560.5, LineSaving::resolve( 0.0, array( '', null, '560.5' ) ) );
	}

	public function test_zero_without_a_usable_record(): void {
		$this->assertSame( 0.0, LineSaving::resolve( 0.0, array() ) );
		$this->assertSame( 0.0, LineSaving::resolve( 0.0, array( '', null, 'free', '-5' ) ) );
	}
}
