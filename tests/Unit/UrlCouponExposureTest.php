<?php
/**
 * URL coupons (1.3.2): coupons are never public content. Until 1.3.1 the module made shop_coupon
 * publicly queryable, so anonymous visitors could list every published coupon code through
 * ?post_type[]=shop_coupon (archives, feeds, search) and oEmbed.
 *
 * @package Moksafocou\Tests
 */

declare( strict_types=1 );

namespace Moksafocou\Tests\Unit;

use Moksafocou\Modules\UrlCoupons\UrlHandler;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/Support/UrlStubs.php';

final class UrlCouponExposureTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__url_stub'] = array(
			'is_admin' => false,
			'types'    => array(
				11 => 'shop_coupon',
				12 => 'post',
			),
		);
	}

	public function test_registration_keeps_coupons_private(): void {
		$args = UrlHandler::override_registration(
			array(
				'public'             => false,
				'publicly_queryable' => true,
				'show_ui'            => true,
				'rewrite'            => array( 'slug' => 'coupon' ),
			)
		);
		$this->assertFalse( $args['public'] );
		$this->assertFalse( $args['publicly_queryable'] );
		$this->assertFalse( $args['rewrite'] );
		$this->assertFalse( $args['query_var'] );
		$this->assertTrue( $args['exclude_from_search'] );
		$this->assertFalse( $args['randomable'] );
		$this->assertTrue( $args['show_ui'], 'the admin screens are untouched' );
	}

	public function test_coupon_type_is_never_viewable(): void {
		$this->assertFalse( UrlHandler::never_viewable( true, new \WP_Post_Type( 'shop_coupon' ) ) );
		$this->assertTrue( UrlHandler::never_viewable( true, new \WP_Post_Type( 'post' ) ) );
		$this->assertFalse( UrlHandler::never_viewable( false, new \WP_Post_Type( 'post' ) ) );
	}

	public function test_oembed_never_resolves_a_coupon(): void {
		$this->assertSame( 0, UrlHandler::no_coupon_oembed( 11 ) );
		$this->assertSame( 12, UrlHandler::no_coupon_oembed( 12 ) );
		$this->assertSame( 0, UrlHandler::no_coupon_oembed( 0 ) );
	}

	/**
	 * @return array<string,array{0:mixed,1:mixed,2:bool}>
	 */
	public static function front_queries(): array {
		return array(
			'plain string (feed / archive)' => array( 'shop_coupon', 'post', true ),
			'array: only coupons'           => array( array( 'shop_coupon' ), 'post', true ),
			'array: coupons + posts'        => array( array( 'shop_coupon', 'post' ), array( 'post' ), false ),
			'array: posts + products'       => array( array( 'post', 'product' ), array( 'post', 'product' ), false ),
			'no post_type'                  => array( '', '', false ),
		);
	}

	/**
	 * @dataProvider front_queries
	 * @param mixed $asked    post_type from the URL.
	 * @param mixed $expected post_type after the filter.
	 */
	public function test_front_main_query_never_returns_coupons( $asked, $expected, bool $emptied ): void {
		$q = new \WP_Query( array( 'post_type' => $asked ) );
		UrlHandler::strip_coupons_from_front_query( $q );
		$this->assertSame( $expected, $q->get( 'post_type' ) );
		$this->assertSame( $emptied ? array( 0 ) : '', $q->get( 'post__in' ) );
	}

	public function test_secondary_and_admin_queries_are_left_alone(): void {
		$secondary = new \WP_Query( array( 'post_type' => 'shop_coupon' ), false );
		UrlHandler::strip_coupons_from_front_query( $secondary );
		$this->assertSame( 'shop_coupon', $secondary->get( 'post_type' ), 'our coupon list / My Account queries still work' );

		$GLOBALS['__url_stub']['is_admin'] = true;
		$admin                             = new \WP_Query( array( 'post_type' => 'shop_coupon' ) );
		UrlHandler::strip_coupons_from_front_query( $admin );
		$this->assertSame( 'shop_coupon', $admin->get( 'post_type' ), 'the coupon list in wp-admin still works' );
	}

	public function test_pretty_link_query_var_is_registered(): void {
		$this->assertContains( UrlHandler::QUERY_SLUG, UrlHandler::add_slug_var( array( 'p' ) ) );
	}
}
