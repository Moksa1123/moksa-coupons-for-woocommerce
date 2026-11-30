<?php

declare( strict_types=1 );

namespace Moksafocou\Modules\UrlCoupons;

use Moksafocou\Coupon\Meta\Keys;
use Moksafocou\Support\CouponIndex;

defined( 'ABSPATH' ) || exit;

/**
 * Front-end URL-coupon engine: the pretty endpoint /<endpoint>/<code> and the
 * optional ?coupon=CODE query string. Both apply a coupon to the visitor's own
 * cart and redirect.
 *
 * Security model:
 *  - shop_coupon is never publicly queryable, so coupon codes cannot be listed through
 *    archives, feeds, search or oEmbed. The pretty link is our own rewrite rule → QUERY_SLUG,
 *    resolved here;
 *  - defence in depth: coupons are never "viewable", never oEmbedded, and are stripped from
 *    any front-end query, even if another plugin makes the type public;
 *  - a pretty-link hit ALWAYS wp_safe_redirect()+exit — a coupon post never renders;
 *  - invalid / disabled / draft coupons all funnel through ONE generic invalid
 *    path (no existence oracle);
 *  - all redirects are wp_safe_redirect; merchant off-site targets are allow-listed
 *    transiently; request input is never reflected back onto the redirect URL.
 */
final class UrlHandler {

	/** Query-string apply link: ?coupon=CODE. */
	private const QUERY_VAR = 'coupon';

	/** Private query var our /<endpoint>/<slug> rewrite rule fills. */
	public const QUERY_SLUG = 'moksafocou_url_coupon';

	/**
	 * The ?coupon= value taken from the parsed request ('' when absent).
	 *
	 * @var string
	 */
	private static string $query_code = '';

	/** @var bool Guards the query-string handler against re-entrancy / loops. */
	private static bool $query_done = false;

	public static function register(): void {
		// Must register synchronously (boot runs on woocommerce_init = init:0, the CPT
		// is registered at init:5).
		add_filter( 'woocommerce_register_post_type_shop_coupon', array( self::class, 'override_registration' ), 10, 1 );

		// Our own pretty link: /<endpoint>/<slug> → index.php?moksafocou_url_coupon=<slug>.
		add_rewrite_rule( '^' . preg_quote( ShareService::endpoint(), '/' ) . '/([^/]+)/?$', 'index.php?' . self::QUERY_SLUG . '=$matches[1]', 'top' );
		add_filter( 'query_vars', array( self::class, 'add_slug_var' ) );

		add_action( 'template_redirect', array( self::class, 'maybe_apply_pretty' ), 5 );

		// Coupons are never public content, whatever else touches the post type.
		add_filter( 'is_post_type_viewable', array( self::class, 'never_viewable' ), 99, 2 );
		add_filter( 'oembed_request_post_id', array( self::class, 'no_coupon_oembed' ), 99 );
		add_action( 'pre_get_posts', array( self::class, 'strip_coupons_from_front_query' ), 99 );

		if ( ShareService::query_enabled() ) {
			add_filter( 'query_vars', array( self::class, 'add_query_var' ) );
			add_action( 'parse_request', array( self::class, 'take_query_var' ) );
			add_action( 'wp', array( self::class, 'maybe_apply_query_string' ) );
		}

		// Defense in depth: never let a shop_coupon single render, and keep it out of sitemaps.
		add_filter( 'template_include', array( self::class, 'block_coupon_render' ), 99 );
		add_filter( 'wp_sitemaps_post_types', array( self::class, 'hide_from_sitemap' ) );
	}

	/**
	 * @param array<string,mixed> $args shop_coupon registration args.
	 * @return array<string,mixed>
	 */
	public static function override_registration( $args ) {
		$args = is_array( $args ) ? $args : array();
		// Never public: no single pages, archives, feeds, search or oEmbed for coupons. The pretty
		// link is our own rewrite rule (see register()).
		$args['public']              = false;
		$args['publicly_queryable']  = false;
		$args['rewrite']             = false;
		$args['query_var']           = false;
		$args['exclude_from_search'] = true;
		// WP 7.2 adds /random, which picks posts from "randomable" types. Coupons must never be
		// reached that way (older WordPress ignores the unknown argument).
		$args['randomable'] = false;
		return $args;
	}

	/**
	 * @param mixed $vars Public query vars.
	 * @return array<int,string>
	 */
	public static function add_slug_var( $vars ): array {
		$vars   = is_array( $vars ) ? $vars : array();
		$vars[] = self::QUERY_SLUG;
		return $vars;
	}

	/**
	 * @param bool                   $viewable  Whether the type is viewable.
	 * @param \WP_Post_Type|mixed     $post_type Post type object.
	 */
	public static function never_viewable( $viewable, $post_type ): bool {
		if ( $post_type instanceof \WP_Post_Type && 'shop_coupon' === $post_type->name ) {
			return false;
		}
		return (bool) $viewable;
	}

	/**
	 * oEmbed resolves ?p=<id> URLs straight to a post ID; never for a coupon.
	 *
	 * @param int|mixed $post_id Post ID.
	 */
	public static function no_coupon_oembed( $post_id ): int {
		$post_id = (int) $post_id;
		return ( $post_id > 0 && 'shop_coupon' === get_post_type( $post_id ) ) ? 0 : $post_id;
	}

	/**
	 * The front-end main query (the one built from the URL) never returns coupons, whatever
	 * post_type it asks for (?post_type[]=shop_coupon on archives, feeds and search). Our own
	 * secondary queries (coupon list shortcode, My Account) are not touched.
	 *
	 * @param \WP_Query|mixed $query The query.
	 */
	public static function strip_coupons_from_front_query( $query ): void {
		if ( ! $query instanceof \WP_Query || ! $query->is_main_query() || is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		$types = $query->get( 'post_type' );
		if ( 'shop_coupon' === $types ) {
			$query->set( 'post_type', 'post' );
			$query->set( 'post__in', array( 0 ) );
			return;
		}
		if ( is_array( $types ) && in_array( 'shop_coupon', $types, true ) ) {
			$rest = array_values( array_diff( $types, array( 'shop_coupon' ) ) );
			$query->set( 'post_type', array() === $rest ? 'post' : $rest );
			if ( array() === $rest ) {
				$query->set( 'post__in', array( 0 ) );
			}
		}
	}

	/* ---------------- pretty endpoint ---------------- */

	public static function maybe_apply_pretty(): void {
		if ( ! self::is_front_get() ) {
			return;
		}

		$raw  = get_query_var( self::QUERY_SLUG );
		$slug = is_scalar( $raw ) ? (string) $raw : '';
		if ( '' === $slug ) {
			return;
		}

		// From here on this IS a coupon-link request: we must redirect, never render.
		$coupon = self::resolve_url_coupon( $slug );
		if ( ! $coupon instanceof \WC_Coupon ) {
			self::redirect_invalid();
			return;
		}

		$result = self::apply_to_cart( $coupon->get_code() );
		self::redirect_after_pretty( $coupon, $result['applied'] );
	}

	/**
	 * Resolve a publish + URL-enabled coupon from the request slug, or null. Draft /
	 * disabled / non-URL coupons all return null (single generic invalid funnel).
	 */
	private static function resolve_url_coupon( string $slug ): ?\WC_Coupon {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return null;
		}

		$post = get_page_by_path( $slug, OBJECT, 'shop_coupon' );
		$id   = $post instanceof \WP_Post ? (int) $post->ID : 0;

		if ( ! $id ) {
			// Fall back to the slug override, via the coupon index (published coupons only).
			$id = 0;
			foreach ( CouponIndex::ids( CouponIndex::name( 'url_slug', strtolower( $slug ) ) ) as $candidate ) {
				if ( 'publish' === get_post_status( $candidate ) ) {
					$id = $candidate;
					break;
				}
			}
		}

		if ( ! $id || 'publish' !== get_post_status( $id ) ) {
			return null;
		}
		$coupon = new \WC_Coupon( $id );
		if ( ! $coupon->get_id() || 'yes' !== $coupon->get_meta( Keys::URL_ENABLED, true ) ) {
			return null;
		}
		return $coupon;
	}

	private static function redirect_after_pretty( \WC_Coupon $coupon, bool $applied ): void {
		$target  = '';
		$message = (string) $coupon->get_meta( Keys::URL_REDIRECT, true );

		if ( '' !== trim( $message ) ) {
			$target = self::expand_placeholders( $message, $coupon, $applied );
		} elseif ( 'yes' === $coupon->get_meta( Keys::URL_REDIRECT_ORIGIN, true ) ) {
			$origin = self::safe_origin();
			$target = '' !== $origin ? $origin : '';
		}

		if ( '' === $target ) {
			$target = wc_get_cart_url();
		}

		// Surface a custom success message (apply_coupon adds its own otherwise).
		if ( $applied ) {
			$success = (string) $coupon->get_meta( Keys::URL_SUCCESS_MSG, true );
			if ( '' !== trim( $success ) ) {
				wc_clear_notices();
				wc_add_notice( wp_kses_post( $success ), 'success' );
			}
		}

		self::safe_redirect( $target );
	}

	/* ---------------- ?coupon=CODE query string ---------------- */

	/**
	 * Register ?coupon= as a public query var, so WordPress parses it and we read it through
	 * get_query_var() instead of $_GET.
	 *
	 * @param mixed $vars Public query vars.
	 * @return array<int,string>
	 */
	public static function add_query_var( $vars ): array {
		$vars   = is_array( $vars ) ? $vars : array();
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * Take ?coupon= out of the parsed request before the main query runs. Left in, an extra public
	 * query var makes WordPress treat a static front page request as the blog index, so
	 * "/?coupon=X" on such a site would show the posts list instead of the home page.
	 *
	 * @param \WP $wp The request.
	 */
	public static function take_query_var( $wp ): void {
		if ( ! is_object( $wp ) || ! isset( $wp->query_vars[ self::QUERY_VAR ] ) ) {
			return;
		}
		$raw              = $wp->query_vars[ self::QUERY_VAR ];
		self::$query_code = is_scalar( $raw ) ? sanitize_text_field( (string) $raw ) : '';
		unset( $wp->query_vars[ self::QUERY_VAR ] );
	}

	public static function maybe_apply_query_string(): void {
		if ( self::$query_done || ! self::is_front_get() || ! is_main_query() ) {
			return;
		}
		// The pretty endpoint owns shop_coupon requests; don't double-fire.
		if ( is_singular( 'shop_coupon' ) ) {
			return;
		}
		// A public, idempotent apply link to the visitor's own cart (like a coupon link in an email
		// or banner), so it carries no nonce by design. Read from the parsed request (take_query_var).
		$raw = self::$query_code;
		if ( '' === $raw ) {
			return;
		}
		self::$query_done = true;

		// Every code that does not end up on the cart leaves the page exactly as it was: no notice,
		// no redirect and no new session cookie, whether the code is unknown or cannot be used.
		$code = wc_format_coupon_code( $raw );
		if ( 0 === \Moksafocou\Coupon\CouponService::find_id_by_code( $code ) ) {
			return;
		}

		$result = self::apply_to_cart( $code, true );

		$mode = (string) get_option( 'moksafocou_url_query_redirect', 'same_page' );
		switch ( $mode ) {
			case 'checkout':
				$target = wc_get_checkout_url();
				break;
			case 'cart':
				$target = wc_get_cart_url();
				break;
			case 'same_page':
			default:
				$here   = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
				$target = remove_query_arg( 'coupon', home_url( $here ) );
				break;
		}

		if ( $result['applied'] ) {
			self::safe_redirect( $target );
		}
	}

	/* ---------------- shared apply + redirect helpers ---------------- */

	/**
	 * Load the cart (null for guests at this hook) and apply a coupon, reporting
	 * the real applied state from get_applied_coupons() — not apply_coupon()'s
	 * return, which can be true even when a Validator later rejects it.
	 *
	 * With $quiet_failure, a coupon that is not applied leaves no trace: the notices WooCommerce
	 * added are taken back and the visitor's session cookie is only started on success.
	 *
	 * @param string $code          Coupon code.
	 * @param bool   $quiet_failure Leave no notice or new session when the coupon is not applied.
	 * @return array{applied:bool}
	 */
	private static function apply_to_cart( string $code, bool $quiet_failure = false ): array {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return array( 'applied' => false );
		}
		if ( ! $quiet_failure ) {
			WC()->session->set_customer_session_cookie( true );
		}
		if ( null === WC()->cart && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		if ( ! WC()->cart instanceof \WC_Cart ) {
			return array( 'applied' => false );
		}

		$formatted = wc_format_coupon_code( $code );
		if ( WC()->cart->has_discount( $formatted ) ) {
			return array( 'applied' => true ); // Already on the cart.
		}

		$notices = $quiet_failure ? wc_get_notices() : array();
		WC()->cart->apply_coupon( $formatted );
		$applied = WC()->cart->has_discount( $formatted );

		if ( $quiet_failure ) {
			if ( $applied ) {
				WC()->session->set_customer_session_cookie( true );
			} else {
				wc_set_notices( $notices );
			}
		}
		return array( 'applied' => $applied );
	}

	private static function redirect_invalid(): void {
		wc_clear_notices();
		wc_add_notice( __( 'This coupon is invalid or unavailable.', 'moksa-coupons-for-woocommerce' ), 'error' );
		self::safe_redirect( wc_get_cart_url() );
	}

	/**
	 * Replace the merchant-redirect placeholders with URL-safe values.
	 */
	private static function expand_placeholders( string $url, \WC_Coupon $coupon, bool $applied ): string {
		$error = '';
		if ( ! $applied ) {
			$notices = function_exists( 'wc_get_notices' ) ? wc_get_notices( 'error' ) : array();
			$last    = is_array( $notices ) && ! empty( $notices ) ? end( $notices ) : '';
			$error   = is_array( $last ) ? (string) ( $last['notice'] ?? '' ) : (string) $last;
		}
		return str_replace(
			array( '{coupon_code}', '{coupon_applied}', '{coupon_error}' ),
			array(
				rawurlencode( $coupon->get_code() ),
				$applied ? 'true' : 'false',
				rawurlencode( wp_strip_all_tags( $error ) ),
			),
			$url
		);
	}

	/**
	 * The HTTP referer, only if it is same-host and not our own coupon endpoint
	 * (prevents an apply→referer→apply loop); else ''.
	 */
	private static function safe_origin(): string {
		if ( empty( $_SERVER['HTTP_REFERER'] ) ) {
			return '';
		}
		$referer = esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) );
		$r_host  = (string) wp_parse_url( $referer, PHP_URL_HOST );
		$h_host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === $r_host || strtolower( $r_host ) !== strtolower( $h_host ) ) {
			return '';
		}
		$path = (string) wp_parse_url( $referer, PHP_URL_PATH );
		if ( false !== strpos( $path, '/' . ShareService::endpoint() . '/' ) ) {
			return '';
		}
		return $referer;
	}

	/**
	 * wp_safe_redirect + exit. An off-host target (a deliberate merchant redirect)
	 * is allow-listed transiently so wp_safe_redirect honours it without becoming a
	 * general open redirect.
	 */
	private static function safe_redirect( string $target ): void {
		if ( '' === $target ) {
			$target = wc_get_cart_url();
		}
		nocache_headers();

		$host = (string) wp_parse_url( $target, PHP_URL_HOST );
		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$add  = null;
		if ( '' !== $host && strtolower( $host ) !== strtolower( $home ) ) {
			$add = static function ( $hosts ) use ( $host ) {
				$hosts[] = $host;
				return $hosts;
			};
			add_filter( 'allowed_redirect_hosts', $add );
			// Off-site redirect → don't carry our notices to another domain.
			wc_clear_notices();
		}

		// try/finally so a thrown error can never leave the host allow-listed for a
		// later request served by the same FPM worker (a latent open-redirect).
		try {
			wp_safe_redirect( $target );
		} finally {
			if ( null !== $add ) {
				remove_filter( 'allowed_redirect_hosts', $add );
			}
		}
		exit;
	}

	/* ---------------- defense in depth ---------------- */

	/**
	 * @param string $template
	 * @return string
	 */
	public static function block_coupon_render( $template ) {
		if ( is_singular( 'shop_coupon' ) ) {
			self::safe_redirect( wc_get_cart_url() );
		}
		return $template;
	}

	/**
	 * @param array<string,mixed> $post_types
	 * @return array<string,mixed>
	 */
	public static function hide_from_sitemap( $post_types ) {
		unset( $post_types['shop_coupon'] );
		return $post_types;
	}

	private static function is_front_get(): bool {
		if ( is_admin() || wp_doing_cron() || wp_doing_ajax() ) {
			return false;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		return 'GET' === $method;
	}
}
