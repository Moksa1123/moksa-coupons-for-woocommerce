<?php
/**
 * The .l10n.php made at build time says exactly what the .mo says.
 *
 * @package Moksafocou\Tests
 */

declare( strict_types=1 );

namespace Moksafocou\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/scripts/make-l10n-php.php';

final class BundledPhpTranslationsTest extends TestCase {

	private const DOMAIN = 'moksa-coupons-for-woocommerce';

	private string $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/mfc-l10n-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );
		foreach ( glob( dirname( __DIR__, 2 ) . '/languages/*.mo' ) as $mo ) {
			copy( $mo, $this->dir . '/' . basename( $mo ) );
		}
		moksafocou_write_l10n_php( $this->dir, self::DOMAIN );
	}

	protected function tearDown(): void {
		array_map( 'unlink', glob( $this->dir . '/*' ) );
		rmdir( $this->dir );
	}

	private function file(): string {
		return $this->dir . '/' . self::DOMAIN . '-zh_TW.l10n.php';
	}

	public function test_every_string_matches_the_mo_and_the_bytes_repeat(): void {
		$this->assertSame( array(), moksafocou_l10n_php_diff( $this->dir ) );
		$first = file_get_contents( $this->file() );
		moksafocou_write_l10n_php( $this->dir, self::DOMAIN );
		$this->assertSame( $first, file_get_contents( $this->file() ) );
	}

	public function test_every_po_entry_is_found_by_the_key_wordpress_uses(): void {
		$messages = ( include $this->file() )['messages'];
		$po       = (string) file_get_contents( dirname( __DIR__, 2 ) . '/languages/' . self::DOMAIN . '-zh_TW.po' );
		$checked  = 0;
		foreach ( preg_split( '/\R\R+/', $po ) as $block ) {
			$id = self::field( 'msgid', $block );
			if ( '' === (string) $id || str_contains( $block, '#~' ) ) {
				continue;
			}
			$context = self::field( 'msgctxt', $block );
			$this->assertArrayHasKey( ( null === $context ? '' : $context . "\4" ) . $id, $messages );
			++$checked;
		}
		$this->assertGreaterThan( 1100, $checked );
	}

	/** A .po field, whose text may continue over several quoted lines. */
	private static function field( string $name, string $block ): ?string {
		if ( ! preg_match( '/^' . $name . ' ((?:"(?:[^"\\\\]|\\\\.)*"\R?)+)/m', $block, $found ) ) {
			return null;
		}
		preg_match_all( '/"((?:[^"\\\\]|\\\\.)*)"/', $found[1], $parts );
		return stripcslashes( implode( '', $parts[1] ) );
	}

	public function test_a_changed_string_is_reported(): void {
		$data = include $this->file();
		$key  = array_key_first( $data['messages'] );
		$data['messages'][ $key ] .= '!';
		file_put_contents( $this->file(), '<?php return ' . var_export( $data, true ) . ';' );
		clearstatcache();
		if ( function_exists( 'opcache_invalidate' ) ) {
			opcache_invalidate( $this->file(), true );
		}
		$this->assertCount( 1, moksafocou_l10n_php_diff( $this->dir ) );
	}
}
