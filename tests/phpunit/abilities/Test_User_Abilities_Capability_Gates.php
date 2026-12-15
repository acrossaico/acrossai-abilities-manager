<?php
/**
 * The user-management abilities gate on the core user capabilities, not manage_options.
 *
 * `manage_options` is not the capability WordPress uses to guard users. Core deliberately
 * withholds create_users / edit_user(s) / delete_user(s) from a multisite SUBSITE
 * administrator — wp-includes/capabilities.php maps them to `do_not_allow` without
 * manage_network_users, and refuses a super-admin target outright. A subsite admin holds
 * manage_options, so gating on it handed them network-wide user takeover: reset any super
 * admin's password, grant themselves manage_network, delete accounts across the network.
 *
 * Drives each ability's own ability() output and execute() rather than asserting on source
 * text wherever the stub harness can stage it, so a wrong gate fails and not merely a
 * missing one.
 *
 * @package AcrossAI_Abilities_Manager
 * @since   0.0.45
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/includes/Abilities/Users/Create_User.php';
require_once dirname( __DIR__, 3 ) . '/includes/Abilities/Users/Update_User.php';
require_once dirname( __DIR__, 3 ) . '/includes/Abilities/Users/Delete_User.php';
require_once dirname( __DIR__, 3 ) . '/includes/Abilities/Users/Add_User_Capability.php';
require_once dirname( __DIR__, 3 ) . '/includes/Abilities/Users/Reset_User_Password.php';

final class Test_User_Abilities_Capability_Gates extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['acrossai_test_capabilities'] = array();
	}

	protected function tearDown(): void {
		$GLOBALS['acrossai_test_capabilities'] = array();
		parent::tearDown();
	}

	/**
	 * Give the current user a set of capabilities for one assertion.
	 *
	 * @param string ...$caps Capabilities.
	 * @return void
	 */
	private function as_user( string ...$caps ): void {
		$GLOBALS['acrossai_test_capabilities'] = $caps;
	}

	/**
	 * The assembled spec for one ability.
	 *
	 * @param string $class Ability class.
	 * @return array<string,mixed>
	 */
	private function spec( string $class ): array {
		$object = new $class();
		$method = new ReflectionMethod( $object, 'ability' );
		$method->setAccessible( true );

		return (array) $method->invoke( $object );
	}

	/**
	 * Read one ability source file.
	 *
	 * @param string $file File name under includes/Abilities/Users.
	 * @return string
	 */
	private function source( string $file ): string {
		return (string) file_get_contents(
			dirname( __DIR__, 3 ) . '/includes/Abilities/Users/' . $file
		);
	}

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function gate_provider(): array {
		$ns = 'AcrossAI_Abilities_Manager\\Includes\\Abilities\\Users\\';

		return array(
			'create-user'         => array( $ns . 'Create_User', 'create_users' ),
			'update-user'         => array( $ns . 'Update_User', 'edit_users' ),
			'delete-user'         => array( $ns . 'Delete_User', 'delete_users' ),
			'add-user-capability' => array( $ns . 'Add_User_Capability', 'promote_users' ),
			'reset-user-password' => array( $ns . 'Reset_User_Password', 'edit_users' ),
		);
	}

	/**
	 * manage_options alone no longer opens any of them.
	 *
	 * @dataProvider gate_provider
	 * @param string $class Ability class.
	 * @param string $cap   Expected core capability.
	 */
	public function test_manage_options_alone_does_not_open_a_user_ability( string $class, string $cap ): void {
		$callback = $this->spec( $class )['args']['permission_callback'];

		$this->as_user( 'manage_options' );

		$this->assertFalse(
			$callback(),
			$class . " must not answer to manage_options — that is the capability a multisite subsite administrator already holds, while core withholds {$cap} from them."
		);
	}

	/**
	 * The capability core uses for this operation is the one that opens it.
	 *
	 * @dataProvider gate_provider
	 * @param string $class Ability class.
	 * @param string $cap   Expected core capability.
	 */
	public function test_each_ability_gates_on_its_core_user_capability( string $class, string $cap ): void {
		$callback = $this->spec( $class )['args']['permission_callback'];

		$this->as_user( $cap );

		$this->assertTrue( $callback(), $class . " must gate on {$cap}." );
	}

	/**
	 * The per-target check core expects runs before the mutation, not only the blanket one.
	 *
	 * Staged behaviourally: user_id arrives straight off the input, so the refusal lands
	 * before get_userdata() and needs no user fixture.
	 */
	public function test_add_user_capability_refuses_a_target_the_caller_may_not_edit(): void {
		$class  = 'AcrossAI_Abilities_Manager\\Includes\\Abilities\\Users\\Add_User_Capability';
		$object = new $class();

		// Holds the blanket capability, but not edit_user for this target.
		$this->as_user( 'promote_users' );

		$result = $object->execute(
			array(
				'user_id'    => 7,
				'capability' => 'manage_network',
			)
		);

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'insufficient_capability', $result['blocked_reason'] );
	}

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function per_target_provider(): array {
		return array(
			'update-user'         => array( 'Update_User.php', 'edit_user' ),
			'delete-user'         => array( 'Delete_User.php', 'delete_user' ),
			'reset-user-password' => array( 'Reset_User_Password.php', 'edit_user' ),
		);
	}

	/**
	 * The three abilities that resolve their target first still check it before mutating.
	 *
	 * Source-contract: reaching their execute() needs get_user_by() and a users table, which
	 * this harness does not have.
	 *
	 * @dataProvider per_target_provider
	 * @param string $file File name.
	 * @param string $cap  Expected meta capability.
	 */
	public function test_execute_checks_the_resolved_target_before_mutating( string $file, string $cap ): void {
		$this->assertMatchesRegularExpression(
			"/!\s*current_user_can\(\s*'{$cap}',\s*\(int\)\s*\\\$user->ID\s*\)/",
			$this->source( $file ),
			"{$file} must check current_user_can( '{$cap}', \$user->ID ) on the resolved target before it mutates."
		);
	}

	/**
	 * A reset link signs its holder in as that user, so it never leaves in the response.
	 *
	 * The send_email=false branch used to return a live
	 * network_site_url( 'wp-login.php?action=rp&key=…' ) in the payload — a working login for
	 * any account the caller could name, with no mail ever sent and nothing in the user's
	 * inbox to notice.
	 */
	public function test_reset_user_password_never_returns_a_live_reset_link(): void {
		$src = $this->source( 'Reset_User_Password.php' );

		$this->assertStringNotContainsString( 'get_password_reset_key', $src );
		$this->assertStringNotContainsString( 'wp-login.php?action=rp', $src );
		$this->assertStringNotContainsString( 'reset_link', $src );
	}
}
