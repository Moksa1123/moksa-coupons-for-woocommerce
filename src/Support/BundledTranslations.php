<?php

declare( strict_types=1 );

namespace Moksafocou\Support;

defined( 'ABSPATH' ) || exit;

/**
 * 外掛自帶的翻譯（languages/）：官方語言包（wp-content/languages/plugins/）優先，自帶的補官方沒翻到的字串；
 * 沒有官方語言包時整份用自帶的。PHP 字串和 JS 字串（.json）都一樣。
 */
final class BundledTranslations {

	public const DOMAIN = 'moksa-coupons-for-woocommerce';

	private static bool $loading = false;

	public static function init(): void {
		add_filter( 'lang_dir_for_domain', [ self::class, 'lang_dir' ], 10, 3 );
		add_filter( 'override_load_textdomain', [ self::class, 'load_with_fallback' ], 10, 4 );
		add_filter( 'load_script_translation_file', [ self::class, 'script_file' ], 10, 3 );
		add_filter( 'load_script_translations', [ self::class, 'script_with_fallback' ], 10, 4 );
	}

	/**
	 * WordPress 要載入官方語言包時，先照常載入官方的，再載入自帶的。同一個網域有多個檔案時，
	 * 先載入的優先，所以官方有的字串用官方譯文，官方還沒翻的字串由自帶的補上。
	 *
	 * @param bool        $override 其他程式是否已經接手。
	 * @param string      $domain   文字網域。
	 * @param string      $mofile   要載入的檔案。
	 * @param string|null $locale   語系。
	 */
	public static function load_with_fallback( $override, $domain, $mofile, $locale = null ): bool {
		if ( $override || self::$loading || self::DOMAIN !== $domain || ! is_string( $mofile ) ) {
			return (bool) $override;
		}
		$locale  = is_string( $locale ) && '' !== $locale ? $locale : determine_locale();
		$bundled = self::bundled_file( $locale );
		if ( null === $bundled || str_starts_with( wp_normalize_path( $mofile ), wp_normalize_path( self::dir() ) ) ) {
			return false;
		}
		global $wp_textdomain_registry;
		self::$loading = true;
		$official      = load_textdomain( $domain, $mofile, $locale );
		// 每次 load_textdomain 都會把實際載入的檔案所在資料夾記成這個網域的語言資料夾，而 JS 翻譯沒指定路徑時
		// 會先去那裡找 .json。先記下官方那次的資料夾，載完自帶後再改回去，JS 字串才會先用官方的。
		$official_dir  = $official ? $wp_textdomain_registry->get( $domain, $locale ) : false;
		$own           = load_textdomain( $domain, $bundled, $locale );
		self::$loading = false;
		if ( is_string( $official_dir ) && '' !== $official_dir ) {
			$wp_textdomain_registry->set( $domain, $locale, $official_dir );
		}
		return $official || $own;
	}

	/**
	 * JS 翻譯讀到官方的 .json 時，用自帶的同名 .json 補官方沒有的字串；官方有的照官方。
	 *
	 * @param string|false $translations WordPress 讀到的 JSON 內容。
	 * @param string|false $file         讀取的檔案。
	 * @param string       $handle       腳本 handle。
	 * @param string       $domain       文字網域。
	 * @return string|false
	 */
	public static function script_with_fallback( $translations, $file, $handle, $domain ) {
		unset( $handle );
		if ( self::DOMAIN !== $domain || ! is_string( $translations ) || ! is_string( $file ) ) {
			return $translations;
		}
		$bundled_file = self::dir() . basename( $file );
		if ( wp_normalize_path( $bundled_file ) === wp_normalize_path( $file ) || ! is_readable( $bundled_file ) ) {
			return $translations;
		}
		$official = json_decode( $translations, true );
		$bundled  = wp_json_file_decode( $bundled_file, [ 'associative' => true ] );
		if ( ! is_array( $official ) ) {
			// 官方檔讀得到但內容是空的或壞的（例如語言包沒下載完整）：改用自帶的，不讓字串變英文。
			$raw = is_array( $bundled ) ? wp_json_encode( $bundled, JSON_UNESCAPED_UNICODE ) : false;
			return is_string( $raw ) ? $raw : $translations;
		}
		$key    = isset( $official['locale_data'][ $domain ] ) ? $domain : 'messages';
		$theirs = $official['locale_data'][ $key ] ?? null;
		$ours   = is_array( $bundled ) ? ( $bundled['locale_data'][ $domain ] ?? $bundled['locale_data']['messages'] ?? null ) : null;
		if ( ! is_array( $theirs ) || ! is_array( $ours ) ) {
			return $translations;
		}
		$official['locale_data'][ $key ] = $theirs + $ours;
		$merged                          = wp_json_encode( $official, JSON_UNESCAPED_UNICODE );
		return is_string( $merged ) ? $merged : $translations;
	}

	/** 自帶的 .mo 路徑；這個語系沒有自帶翻譯時回傳 null。 */
	private static function bundled_file( string $locale ): ?string {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]+$/', $locale ) ) {
			return null;
		}
		$base = self::dir() . self::DOMAIN . '-' . $locale;
		return ( is_readable( $base . '.l10n.php' ) || is_readable( $base . '.mo' ) ) ? $base . '.mo' : null;
	}

	public static function dir(): string {
		return trailingslashit( MOKSAFOCOU_PLUGIN_DIR . 'languages' );
	}

	/**
	 * WordPress 找不到官方語言包時（$path 是 false）才指到外掛的 languages/。
	 *
	 * @param string|false $path   WordPress 找到的語言檔資料夾。
	 * @param string       $domain 文字網域。
	 * @param string       $locale 語系。
	 * @return string|false
	 */
	public static function lang_dir( $path, $domain, $locale ) {
		if ( self::DOMAIN !== $domain || false !== $path || ! is_string( $locale ) ) {
			return $path;
		}
		return null !== self::bundled_file( $locale ) ? self::dir() : $path;
	}

	/**
	 * JS 翻譯：官方的 .json 讀不到時，改讀外掛 languages/ 裡同名的檔案。
	 *
	 * @param string|false $file   WordPress 要讀的 .json 路徑。
	 * @param string       $handle 腳本 handle。
	 * @param string       $domain 文字網域。
	 * @return string|false
	 */
	public static function script_file( $file, $handle, $domain ) {
		unset( $handle );
		if ( self::DOMAIN !== $domain || ! is_string( $file ) || '' === $file || is_readable( $file ) ) {
			return $file;
		}
		$bundled = self::dir() . basename( $file );
		return is_readable( $bundled ) ? $bundled : $file;
	}
}
