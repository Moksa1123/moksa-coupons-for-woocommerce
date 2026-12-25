<?php

declare( strict_types=1 );

namespace Moksafocou\Coupon;

defined( 'ABSPATH' ) || exit;

/**
 * Short remarks about coupons, shown with the cart totals: "add the free item", "the gift is out of
 * stock". They are part of the page rather than notices, so reloading does not bring them up again.
 *
 * The block cart and checkout get them through the Store API, finished and translated.
 */
final class CartNotes {

	public const EXTENSION = 'moksafocou-notes';

	/** @var array<int,array{notes:callable,classic:bool}> */
	private static array $sources = array();

	/** @var callable|null Returns the cart item keys the shopper cannot remove. */
	private static $locked = null;

	/** @var callable|null Returns what the notes tell about, in a form that can be compared. */
	private static $shown = null;

	/**
	 * @param callable $notes   Returns coupon code => text.
	 * @param bool     $classic Also show them in the classic cart; false when it has them already.
	 */
	public static function add( callable $notes, bool $classic ): void {
		self::boot();
		self::$sources[] = array(
			'notes'   => $notes,
			'classic' => $classic,
		);
	}

	/** @param callable $keys Returns cart item keys. */
	public static function lock( callable $keys ): void {
		self::boot();
		self::$locked = $keys;
	}

	/** @param callable $state Returns what a page drawn from the cart as it is now tells about; a checkout page sends it back with the order. */
	public static function shown( callable $state ): void {
		self::boot();
		self::$shown = $state;
	}

	private static function boot(): void {
		static $booted = false;
		if ( $booted ) {
			return;
		}
		$booted = true;
		add_action( 'woocommerce_cart_totals_after_order_total', array( self::class, 'render' ) );
		add_action( 'woocommerce_review_order_after_order_total', array( self::class, 'render' ) );
		// Modules start on woocommerce_init, which is after this event on some requests.
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_data();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( self::class, 'register_data' ) );
		}
		add_action( 'woocommerce_blocks_cart_block_registration', array( self::class, 'register_script' ) );
		add_action( 'woocommerce_blocks_checkout_block_registration', array( self::class, 'register_script' ) );
	}

	public static function render(): void {
		foreach ( self::notes( true ) as $code => $text ) {
			printf(
				'<tr class="moksafocou-cart-note"><th>%1$s</th><td data-title="%1$s">%2$s</td></tr>',
				esc_html( (string) $code ),
				esc_html( $text )
			);
		}
	}

	public static function register_data(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'cart',
				'namespace'       => self::EXTENSION,
				'data_callback'   => array( self::class, 'data' ),
				'schema_callback' => array( self::class, 'schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
		// WooCommerce drops what a checkout page sends unless it is registered.
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'checkout',
				'namespace'       => self::EXTENSION,
				'schema_callback' => array( self::class, 'order_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * What a checkout page may send with the order. A missing or odd value must not refuse the order here.
	 *
	 * @return array<string,mixed>
	 */
	public static function order_schema(): array {
		return array(
			'shown' => array(
				'description' => __( 'Which coupons the remarks say were removed.', 'moksa-coupons-for-woocommerce' ),
				'type'        => array( 'string', 'null', 'number', 'boolean', 'array', 'object' ),
				'context'     => array(),
				'arg_options' => array(
					'validate_callback' => '__return_true',
					'sanitize_callback' => static fn( $value ): string => is_string( $value ) ? sanitize_text_field( $value ) : '',
				),
			),
		);
	}

	/** @param mixed $registry IntegrationRegistry. */
	public static function register_script( $registry ): void {
		// CartNotesBlocks names a WooCommerce Blocks interface, so it is loaded only when that exists.
		if ( ! is_object( $registry ) || ! interface_exists( '\Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface' ) || $registry->is_registered( CartNotesBlocks::NAME ) ) {
			return;
		}
		$registry->register( new CartNotesBlocks() );
	}

	/** @return array{notes:array<int,array{code:string,text:string}>,locked:array<int,string>,shown:string} */
	public static function data(): array {
		$rows = array();
		foreach ( self::notes( false ) as $code => $text ) {
			$rows[] = array(
				'code' => (string) $code,
				'text' => $text,
			);
		}
		return array(
			'notes'  => $rows,
			'locked' => null !== self::$locked ? array_map( 'strval', ( self::$locked )() ) : array(),
			'shown'  => null !== self::$shown ? (string) ( self::$shown )() : '',
		);
	}

	/** @return array<string,mixed> */
	public static function schema(): array {
		return array(
			'notes'  => array(
				'description' => __( 'Remarks about the coupons in the cart.', 'moksa-coupons-for-woocommerce' ),
				'type'        => 'array',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
				'items'       => array(
					'type'       => 'object',
					'properties' => array(
						'code' => array( 'type' => 'string' ),
						'text' => array( 'type' => 'string' ),
					),
				),
			),
			'shown'  => array(
				'description' => __( 'Which coupons the remarks say were removed.', 'moksa-coupons-for-woocommerce' ),
				'type'        => 'string',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'locked' => array(
				'description' => __( 'Keys of the gift items, which leave the cart with their coupon.', 'moksa-coupons-for-woocommerce' ),
				'type'        => 'array',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
				'items'       => array( 'type' => 'string' ),
			),
		);
	}

	/** @return array<string,string> Coupon code => text. */
	private static function notes( bool $classic ): array {
		$out = array();
		foreach ( self::$sources as $source ) {
			if ( ! $classic || $source['classic'] ) {
				$out += ( $source['notes'] )();
			}
		}
		return $out;
	}
}
