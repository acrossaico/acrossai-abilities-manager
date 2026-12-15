<?php
/**
 * PATH A is claimed by the route being dispatched, not by a substring of the URL.
 *
 * A query string travels inside REQUEST_URI, so matching it as a whole let `?x=/wp-json/acrossai/v1/`
 * on ANY url claim PATH A — and PATH A registers neither the permission floor, the site_allowed kill
 * switch, nor the access-control rules. A subscriber could run a DB-managed ability with it.
 *
 * @package AcrossAI_Abilities_Manager
 * @since   0.0.47
 */

namespace AcrossAI_Abilities_Manager\Tests\PHPUnit\Modules\Abilities;

use AcrossAI_Abilities_Manager\Includes\Modules\Abilities\AcrossAI_Ability_Override_Processor as Processor;
use PHPUnit\Framework\TestCase;

class Test_Manager_Rest_Request_Detection extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->reset_request();
	}

	protected function tearDown(): void {
		$this->reset_request();
		parent::tearDown();
	}

	/**
	 * Clear the memoised answer and everything the request reads.
	 */
	private function reset_request(): void {
		$checked = new \ReflectionProperty( Processor::class, 'checked' );
		$checked->setAccessible( true );
		$checked->setValue( null, false );

		$is_manager = new \ReflectionProperty( Processor::class, 'is_manager' );
		$is_manager->setAccessible( true );
		$is_manager->setValue( null, false );

		unset( $_SERVER['REQUEST_URI'], $_GET['rest_route'], $_POST['rest_route'] );
		unset( $GLOBALS['acrossai_test_recorded_filters'], $GLOBALS['acrossai_test_recorded_actions'] );
		unset( $GLOBALS['__acrossai_test_options']['home'] );
	}

	/**
	 * Run boot() with hook registration recorded, and report the hook names it registered.
	 *
	 * @return string[]
	 */
	private function hooks_registered_by_boot(): array {
		$GLOBALS['acrossai_test_recorded_filters'] = array();
		$GLOBALS['acrossai_test_recorded_actions'] = array();

		Processor::boot();

		return array_merge(
			array_column( $GLOBALS['acrossai_test_recorded_filters'], 'hook' ),
			array_column( $GLOBALS['acrossai_test_recorded_actions'], 'hook' )
		);
	}

	/**
	 * The regression: a query parameter cannot disarm the request.
	 *
	 * The URL is the one from the escalation — an ability run with the Manager namespace parked in a
	 * parameter. Before the fix this returned true and boot() registered nothing, which left the run
	 * with no floor, no kill switch and no access rules.
	 */
	public function test_a_query_parameter_cannot_claim_the_manager_route(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/wp-abilities/v1/abilities/acrossai/update-post/run?x=/wp-json/acrossai/v1/';

		$this->assertFalse(
			Processor::is_manager_rest_request(),
			'A Manager namespace inside the query string must not claim PATH A.'
		);

		$this->assertSame(
			array( 'wp_register_ability_args', 'wp_abilities_api_init' ),
			$this->hooks_registered_by_boot(),
			'PATH B must install the permission floor and the kill switch on this request.'
		);
	}

	/**
	 * The Manager's own route is still PATH A, and still registers nothing.
	 */
	public function test_the_manager_route_is_recognised(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/acrossai/v1/abilities?page=2';

		$this->assertTrue( Processor::is_manager_rest_request() );
		$this->assertSame( array(), $this->hooks_registered_by_boot(), 'PATH A registers no hooks.' );
	}

	/**
	 * A namespace lookalike deeper in the path is not the Manager either.
	 *
	 * The abilities run route accepts slashes in the ability name, so the path after it is
	 * attacker-controlled too.
	 */
	public function test_a_namespace_lookalike_deeper_in_the_path_is_not_the_manager(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/wp-abilities/v1/abilities/wp-json/acrossai/v1/run';

		$this->assertFalse( Processor::is_manager_rest_request() );
	}

	/**
	 * With plain permalinks the route arrives as ?rest_route=, which core resolves from — so we do.
	 */
	public function test_a_rest_route_parameter_naming_the_manager_is_recognised(): void {
		$_SERVER['REQUEST_URI'] = '/index.php?rest_route=/acrossai/v1/abilities';
		$_GET['rest_route']     = '/acrossai/v1/abilities';

		$this->assertTrue( Processor::is_manager_rest_request() );
	}

	/**
	 * `rest_route` wins over the path, because it wins in WP::parse_request.
	 *
	 * Otherwise a path naming the Manager would claim PATH A for a call core dispatches elsewhere.
	 */
	public function test_a_rest_route_parameter_pointing_elsewhere_beats_the_path(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/acrossai/v1/abilities';
		$_GET['rest_route']     = '/wp-abilities/v1/abilities/acrossai/update-post/run';

		$this->assertFalse( Processor::is_manager_rest_request() );
	}

	/**
	 * The body form of the same parameter, which core reads before the query string.
	 */
	public function test_a_rest_route_body_parameter_pointing_elsewhere_beats_the_path(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/acrossai/v1/abilities';
		$_POST['rest_route']    = '/wp-abilities/v1/abilities/acrossai/update-post/run';

		$this->assertFalse( Processor::is_manager_rest_request() );
	}

	/**
	 * A subdirectory install: the REST base is anchored at the home path, not at the site root.
	 */
	public function test_the_manager_route_is_recognised_on_a_subdirectory_install(): void {
		$GLOBALS['__acrossai_test_options']['home'] = 'https://example.test/sub';
		$_SERVER['REQUEST_URI']                     = '/sub/wp-json/acrossai/v1/abilities';

		$this->assertTrue( Processor::is_manager_rest_request() );
	}

	/**
	 * No request at all is PATH B.
	 */
	public function test_an_absent_request_uri_is_path_b(): void {
		$this->assertFalse( Processor::is_manager_rest_request() );
	}
}
