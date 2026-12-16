<?php
/**
 * users/update-user must refuse the user_meta keys that ARE the role and credential stores.
 *
 * The "meta" map went straight to update_user_meta() with the key merely run through
 * sanitize_text_field(): no allowlist, no denylist, no protected-meta check. `wp_capabilities`
 * and `wp_user_level` are not profile data — they are where WordPress keeps a user's roles — so
 * a caller could write the literal key and hand itself administrator while skipping every role
 * check the ability's own set_roles / add_roles inputs run. On multisite the unprefixed key
 * resolves to blog 1, the network's primary site, so a subsite administrator could promote
 * themselves there. `_application_passwords` and `session_tokens` are credential stores, where a
 * forged entry is a standing login.
 *
 * Staged behaviourally against User_Helpers, which is where the write happened. The Update_User
 * half is a source contract: reaching its execute() needs get_user_by() and a users table, which
 * this harness does not have.
 *
 * @package AcrossAI_Abilities_Manager
 * @since   0.0.45
 */

declare( strict_types = 1 );

namespace AcrossAI_Abilities_Manager\Tests\PHPUnit\Abilities;

use AcrossAI_Abilities_Manager\Includes\Abilities\Utilities\User_Helpers;
use PHPUnit\Framework\TestCase;

final class Test_Update_User_Protected_Meta extends TestCase {

	/**
	 * The fake user the write would land on.
	 */
	private const USER_ID = 7;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['__acrossai_test_user_meta'] = array();
	}

	protected function tearDown(): void {
		$GLOBALS['__acrossai_test_user_meta'] = array();
		parent::tearDown();
	}

	/**
	 * Every key that must never be written, whatever the site's table prefix.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function refused_key_provider(): array {
		return array(
			'blog 1 capabilities'   => array( 'wp_capabilities' ),
			'blog 2 capabilities'   => array( 'wp_2_capabilities' ),
			'custom prefix'         => array( 'my_prefix_capabilities' ),
			'bare capabilities'     => array( 'capabilities' ),
			'user level'            => array( 'wp_user_level' ),
			'application passwords' => array( '_application_passwords' ),
			'session tokens'        => array( 'session_tokens' ),
			// sanitize_text_field() strips the tag, so the key that reaches the DB is the real one.
			'tag-smuggled'          => array( 'wp_capab<x>ilities' ),
		);
	}

	/**
	 * @dataProvider refused_key_provider
	 * @param string $key Caller-supplied meta key.
	 */
	public function test_apply_meta_writes_nothing_for_a_refused_key( string $key ): void {
		$result = User_Helpers::apply_meta( self::USER_ID, array( $key => array( 'administrator' => true ) ) );

		$this->assertSame(
			array(),
			(array) ( $GLOBALS['__acrossai_test_user_meta'][ self::USER_ID ] ?? array() ),
			"apply_meta() must not write \"{$key}\" — it is a role or credential store, not profile data."
		);
		$this->assertSame( array(), $result['updated'] );
		$this->assertNotEmpty( $result['refused'], "\"{$key}\" must be reported as refused, not dropped in silence." );
	}

	/**
	 * A refused key takes the whole payload with it, so no half-applied write is left behind.
	 */
	public function test_a_refused_key_refuses_the_whole_payload(): void {
		$result = User_Helpers::apply_meta(
			self::USER_ID,
			array(
				'nickname'        => 'editor-bob',
				'wp_capabilities' => array( 'administrator' => true ),
			)
		);

		$this->assertSame( array( 'wp_capabilities' ), $result['refused'] );
		$this->assertSame( array(), $result['updated'] );
		$this->assertSame( array(), (array) ( $GLOBALS['__acrossai_test_user_meta'][ self::USER_ID ] ?? array() ) );
	}

	/**
	 * Ordinary profile meta still goes through — the guard is a denylist, not a lockout.
	 */
	public function test_ordinary_meta_is_still_written(): void {
		$result = User_Helpers::apply_meta(
			self::USER_ID,
			array(
				'nickname'     => 'editor-bob',
				'description'  => 'Writes things.',
				'billing_city' => 'Mumbai',
			)
		);

		$this->assertSame( array(), $result['refused'] );
		$this->assertSame( array( 'nickname', 'description', 'billing_city' ), $result['updated'] );
		$this->assertSame(
			array( 'nickname', 'description', 'billing_city' ),
			array_keys( (array) $GLOBALS['__acrossai_test_user_meta'][ self::USER_ID ] )
		);
	}

	/**
	 * The ability refuses before it writes anything at all, core fields included.
	 */
	public function test_update_user_refuses_protected_meta_before_any_write(): void {
		$src = (string) file_get_contents(
			dirname( __DIR__, 3 ) . '/includes/Abilities/Users/Update_User.php'
		);

		$refusal  = strpos( $src, 'User_Helpers::refused_meta_keys(' );
		$mutation = strpos( $src, "\$update    = array( 'ID' => \$user->ID );" );

		$this->assertNotFalse( $refusal, 'Update_User must screen the caller\'s meta keys.' );
		$this->assertNotFalse( $mutation );
		$this->assertLessThan(
			$mutation,
			$refusal,
			'The refusal must run before the core-field update, so a refused payload leaves the user untouched.'
		);
	}
}
