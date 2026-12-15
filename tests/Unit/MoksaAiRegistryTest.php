<?php
/**
 * Shared moksa-ai Registry: deciding whether the AI button shows reads only the names the plugins
 * hand over, never the Abilities API (reading it starts the API and loads every plugin's ability
 * classes on every admin page). The tool list handed to the model still drops unregistered names.
 *
 * @package Moksafocou\Tests
 */

declare( strict_types=1 );

namespace Moksafocou\Tests\Unit;

use Moksa\AI\Registry;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/Support/McpStubs.php';
require_once dirname( __DIR__, 2 ) . '/lib/moksa-ai/src/Registry.php';

final class MoksaAiRegistryTest extends TestCase {

	protected function setUp(): void {
		mcp_stub_reset();
		unset( $GLOBALS['__ai_abilities'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__ai_abilities'] );
	}

	private static function provide( array $items ): void {
		$GLOBALS['__mcp']['filters']['moksa_ai_abilities'] = array( fn( $a ) => array_merge( $a, $items ) );
	}

	public function test_has_agent_does_not_touch_the_abilities_api(): void {
		self::provide( array( 'moksafocou/list-coupons' ) );
		$this->assertTrue( Registry::has_agent() );
		$this->assertSame( 0, $GLOBALS['__mcp']['reads'], 'no wp_get_ability()' );
		$this->assertSame( 0, $GLOBALS['__mcp']['loads'], 'no wp_get_abilities()' );
	}

	public function test_has_agent_is_false_when_nobody_provides_a_tool(): void {
		$this->assertFalse( Registry::has_agent() );
	}

	public function test_names_accept_strings_ability_objects_and_arrays(): void {
		$object = new class() {
			public function get_name(): string {
				return 'points/get-balance';
			}
		};
		self::provide( array( 'moksafocou/a', $object, array( 'name' => 'member/tier' ), 'moksafocou/a', '', array( 'x' => 1 ), null ) );
		$this->assertSame( array( 'moksafocou/a', 'points/get-balance', 'member/tier' ), Registry::names() );
		$this->assertTrue( Registry::has_agent() );
		$this->assertSame( 0, $GLOBALS['__mcp']['reads'] );
	}

	public function test_tool_list_for_the_model_keeps_only_registered_abilities(): void {
		self::provide( array( 'moksafocou/on', 'moksafocou/off' ) );
		$GLOBALS['__ai_abilities'] = array( 'moksafocou/on' => new \stdClass() );
		$this->assertSame( array( 'moksafocou/on' ), Registry::abilities() );
		$this->assertSame( 1, $GLOBALS['__mcp']['loads'], 'the API is started before the filter runs' );
	}
}
