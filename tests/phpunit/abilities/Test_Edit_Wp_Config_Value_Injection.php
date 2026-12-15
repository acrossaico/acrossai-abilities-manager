<?php
/**
 * file-manager/edit-wp-config must write the value as a literal, never as PHP.
 *
 * The rewrite used to pass the caller's value as the REPLACEMENT argument of
 * preg_replace(), where PCRE expands $1 / \1 / ${1} as backreferences. Group 1
 * of the pattern is the quote character around the constant name, and
 * addslashes() does not escape '$' — so a value of `$1.$_GET[0]($_GET[1]).$1`
 * was written to wp-config.php as `define( 'WP_DEBUG', ''.$_GET[0]($_GET[1]).'' )`,
 * valid PHP that runs on every request. The ability's contract is "set a
 * non-sensitive constant to a string"; these pin it to that.
 *
 * Host-free: the rewrite is pure string handling.
 *
 * @package AcrossAI_Abilities_Manager
 * @since   0.0.45
 */

declare( strict_types = 1 );

namespace AcrossAI_Abilities_Manager\Tests\PHPUnit\Abilities;

use AcrossAI_Abilities_Manager\Includes\Abilities\FileManager\Edit_Wp_Config;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class Test_Edit_Wp_Config_Value_Injection extends TestCase {

	/**
	 * A wp-config fixture with no variables and no calls of its own, so any
	 * that show up in the output came from the value.
	 */
	private const FIXTURE = "<?php\ndefine( 'WP_DEBUG', false );\n";

	/**
	 * Run the ability's rewrite over the fixture.
	 *
	 * @param  string $value Caller-supplied value.
	 * @return string
	 */
	private function rewrite( string $value ): string {
		$ref = new ReflectionMethod( Edit_Wp_Config::class, 'rewrite_constant' );
		$ref->setAccessible( true );

		$count = 0;
		$args  = array( self::FIXTURE, 'WP_DEBUG', $value, &$count );
		$out   = (string) $ref->invokeArgs( null, $args );

		$this->assertSame( 1, $count, 'The fixture defines WP_DEBUG exactly once.' );

		return $out;
	}

	/**
	 * Assert the rewritten file still holds the constant as one string literal.
	 *
	 * @param  string $php   Rewritten wp-config contents.
	 * @param  string $value The value that was asked for.
	 * @return void
	 */
	private function assertValueIsStillALiteral( string $php, string $value ): void {
		$this->assertSame(
			"<?php\ndefine( 'WP_DEBUG', '" . addslashes( $value ) . "' );\n",
			$php
		);

		foreach ( token_get_all( $php ) as $token ) {
			$this->assertNotSame(
				T_VARIABLE,
				is_array( $token ) ? $token[0] : null,
				'The rewritten wp-config.php must contain no variables: ' . $php
			);
		}
	}

	/**
	 * The payload that was confirmed to execute: $1 closes the string, the call
	 * is concatenated in, and $1 reopens it.
	 */
	public function test_a_backreference_payload_stays_inside_the_string(): void {
		$value = '$1.$_GET[0]($_GET[1]).$1';

		$this->assertValueIsStillALiteral( $this->rewrite( $value ), $value );
	}

	/**
	 * @dataProvider backreference_spellings
	 *
	 * @param  string $value Caller-supplied value.
	 * @return void
	 */
	public function test_every_pcre_backreference_spelling_stays_literal( string $value ): void {
		$this->assertValueIsStillALiteral( $this->rewrite( $value ), $value );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function backreference_spellings(): array {
		return array(
			'dollar group'       => array( '$1' ),
			'braced group'       => array( '${1}' ),
			'backslash group'    => array( '\\1' ),
			'whole match'        => array( '$0' ),
			'two digit group'    => array( '$01' ),
			'dollar and a quote' => array( "\$1'" ),
		);
	}

	/**
	 * A quote in the value was already escaped; it must stay escaped now that
	 * the replacement is built in a callback rather than parsed by PCRE.
	 */
	public function test_a_quote_in_the_value_cannot_close_the_string(): void {
		$value = "it's ' ); echo 1; //";

		$this->assertValueIsStillALiteral( $this->rewrite( $value ), $value );
	}

	/**
	 * Source contract: execute() cannot be staged without a filesystem
	 * transport, so the scalar floor the schema promises is pinned here.
	 */
	public function test_execute_refuses_a_non_scalar_value(): void {
		$src = (string) file_get_contents(
			dirname( __DIR__, 3 ) . '/includes/Abilities/FileManager/Edit_Wp_Config.php'
		);

		$this->assertStringContainsString( '! is_scalar( $value )', $src );
	}
}
