<?php
/**
 * Minimal WordPress doubles for the URL-coupon exposure tests (WP_Query, WP_Post_Type, post types).
 *
 * @package Moksafocou\Tests
 */

declare( strict_types=1 );

namespace {
	if ( ! class_exists( 'WP_Query' ) ) {
		class WP_Query {
			/** @var array<string,mixed> */
			public array $vars = array();
			public bool $main  = true;

			public function __construct( array $vars = array(), bool $main = true ) {
				$this->vars = $vars;
				$this->main = $main;
			}

			/** @return mixed */
			public function get( string $key ) {
				return $this->vars[ $key ] ?? '';
			}

			/** @param mixed $value */
			public function set( string $key, $value ): void {
				$this->vars[ $key ] = $value;
			}

			public function is_main_query(): bool {
				return $this->main;
			}
		}
	}
	if ( ! class_exists( 'WP_Post_Type' ) ) {
		class WP_Post_Type {
			public string $name;

			public function __construct( string $name ) {
				$this->name = $name;
			}
		}
	}
	if ( ! function_exists( 'is_admin' ) ) {
		function is_admin(): bool {
			return ! empty( $GLOBALS['__url_stub']['is_admin'] );
		}
	}
	if ( ! function_exists( 'get_post_type' ) ) {
		/** @return string|false */
		function get_post_type( $post = null ) {
			return $GLOBALS['__url_stub']['types'][ (int) $post ] ?? false;
		}
	}
}
