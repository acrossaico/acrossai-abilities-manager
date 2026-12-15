<?php
/**
 * Backup archives must not be fetchable by anyone who can guess a name.
 *
 * Three related holes are pinned here:
 *
 *   1. The archive filename the helper calls "random" was `{slug}-{unix}-{ms}`,
 *      which anyone who knows roughly when a backup ran can enumerate — 1000
 *      candidates per second of uncertainty.
 *   2. The archives live in uploads/, which the web server serves, and the
 *      hardening `.htaccess` binds Apache only — so the path segment has to be
 *      unguessable too, not just the deny file.
 *   3. A pre-image backup of wp-config.php left the database credentials and
 *      the auth salts in cleartext under wp-content behind that same
 *      Apache-only guard.
 *
 * @package AcrossAI_Abilities_Manager
 * @since   0.0.47
 */

namespace AcrossAI_Abilities_Manager\Tests\PHPUnit\Abilities;

use AcrossAI_Abilities_Manager\Includes\Abilities\Utilities\Audit_Trail;
use AcrossAI_Abilities_Manager\Includes\Abilities\Utilities\Backups_Storage;
use AcrossAI_Abilities_Manager\Includes\Abilities\Utilities\Hardening_Settings;
use WP_UnitTestCase;

/**
 * Test_Zip_Backup_Storage_Exposure.
 */
class Test_Zip_Backup_Storage_Exposure extends WP_UnitTestCase {

	protected function setUp(): void {
		parent::setUp();

		global $__acrossai_test_options, $wp_filesystem;
		$__acrossai_test_options = array();
		$wp_filesystem           = new \Test_Fake_WP_Filesystem();

		$this->purge_workspace();
	}

	protected function tearDown(): void {
		global $__acrossai_test_options, $wp_filesystem;
		$this->purge_workspace();
		$__acrossai_test_options = array();
		$wp_filesystem           = null;
		parent::tearDown();
	}

	/**
	 * Wipe the managed dirs between tests. The bootstrap points WP_CONTENT_DIR
	 * at a per-PID temp workspace, so this can never touch real data.
	 */
	private function purge_workspace(): void {
		foreach (
			array(
				WP_CONTENT_DIR . '/uploads/' . Backups_Storage::BACKUPS_DIR,
				WP_CONTENT_DIR . '/uploads/' . Backups_Storage::STAGING_DIR,
				Audit_Trail::backup_base_dir(),
			) as $dir
		) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$iter = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $iter as $entry ) {
				if ( $entry->isDir() ) {
					@rmdir( $entry->getPathname() );
				} else {
					@unlink( $entry->getPathname() );
				}
			}
			@rmdir( $dir );
		}
	}

	/* ==================================================================== */
	/* 1. The filename carries real entropy                                  */
	/* ==================================================================== */

	/**
	 * The name is still readable — slug, unix seconds, milliseconds — but it
	 * ends in 32 characters that the clock cannot produce.
	 *
	 * @return void
	 */
	public function test_archive_filename_ends_in_a_random_segment(): void {
		$this->assertMatchesRegularExpression(
			'/^hello-dolly-\d{10,}-\d{3}-[A-Za-z0-9]{32}\.zip$/',
			Backups_Storage::random_backup_filename( 'plugin', 'hello-dolly' )
		);
	}

	/**
	 * Knowing the second AND the millisecond still leaves the name unguessable:
	 * every candidate the clock can spell is ruled out by the suffix.
	 *
	 * @return void
	 */
	public function test_the_filename_is_not_reconstructible_from_the_clock(): void {
		$name = Backups_Storage::random_backup_filename( 'plugin', 'hello-dolly' );

		$candidates = array();
		for ( $second = time() - 1; $second <= time() + 1; $second++ ) {
			for ( $ms = 0; $ms < 1000; $ms++ ) {
				$candidates[] = 'hello-dolly-' . $second . '-' . str_pad( (string) $ms, 3, '0', STR_PAD_LEFT ) . '.zip';
			}
		}

		$this->assertNotContains( $name, $candidates );
	}

	/**
	 * Two archives of the same target never collide, and they differ in the
	 * random segment rather than only in the millisecond.
	 *
	 * @return void
	 */
	public function test_every_archive_gets_its_own_random_segment(): void {
		$segments = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$name = Backups_Storage::random_backup_filename( 'uploads', '' );
			$this->assertMatchesRegularExpression( '/-([A-Za-z0-9]{32})\.zip$/', $name );
			preg_match( '/-([A-Za-z0-9]{32})\.zip$/', $name, $m );
			$segments[] = $m[1];
		}

		$this->assertSame( $segments, array_unique( $segments ) );
	}

	/* ==================================================================== */
	/* 2. The directory itself is non-enumerable                             */
	/* ==================================================================== */

	/**
	 * Archives live inside a random segment under acrossai-backups/, so the
	 * directory's URL is no more guessable than the filenames in it.
	 *
	 * @return void
	 */
	public function test_backups_dir_sits_inside_a_random_path_segment(): void {
		$dir = Backups_Storage::backups_path();

		$this->assertIsString( $dir );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{32}$/', basename( $dir ) );
		$this->assertSame(
			WP_CONTENT_DIR . '/uploads/' . Backups_Storage::BACKUPS_DIR,
			dirname( $dir )
		);
	}

	/**
	 * Staged chunk uploads are zips too; they sit behind the same segment.
	 *
	 * @return void
	 */
	public function test_staging_dir_sits_inside_the_same_random_path_segment(): void {
		$this->assertSame(
			basename( (string) Backups_Storage::backups_path() ),
			basename( (string) Backups_Storage::staging_path() )
		);
	}

	/**
	 * The URL helper has to spell the same directory the path helper creates,
	 * or every file_url the abilities return 404s.
	 *
	 * @return void
	 */
	public function test_backups_url_matches_the_backups_dir(): void {
		$dir = (string) Backups_Storage::backups_path();

		$this->assertStringEndsWith(
			'/' . Backups_Storage::BACKUPS_DIR . '/' . basename( $dir ),
			(string) Backups_Storage::backups_url()
		);
	}

	/**
	 * Both levels get the deny file and the index.php, so neither the named
	 * dir nor the segment inside it can be listed.
	 *
	 * @return void
	 */
	public function test_both_directory_levels_carry_the_hardening_files(): void {
		$dir = (string) Backups_Storage::backups_path();

		foreach ( array( $dir, dirname( $dir ) ) as $level ) {
			$this->assertFileExists( $level . '/.htaccess' );
			$this->assertFileExists( $level . '/index.php' );
		}
	}

	/* ==================================================================== */
	/* 3. No cleartext wp-config pre-image                                   */
	/* ==================================================================== */

	/**
	 * The pre-image writer refuses wp-config.php outright — the backup dir is
	 * web-served and its `.htaccess` only binds Apache, so a copy there is a
	 * cleartext credential file behind a clock-derived name.
	 *
	 * @return void
	 */
	public function test_a_wp_config_pre_image_is_never_written(): void {
		update_option( Hardening_Settings::OPTION_BACKUP_ENABLED, true );
		$src = $this->tmp_source( 'wp-config.php', "<?php\ndefine( 'DB_PASSWORD', 'hunter2' );\n" );

		$this->assertFalse( Audit_Trail::write_backup( $src ) );
		$this->assertSame( array(), $this->backup_entries() );
	}

	/**
	 * …and nothing else got caught by that refusal: an ordinary pre-image is
	 * still copied.
	 *
	 * @return void
	 */
	public function test_an_ordinary_pre_image_is_still_written(): void {
		update_option( Hardening_Settings::OPTION_BACKUP_ENABLED, true );
		$src = $this->tmp_source( 'readme.txt', 'the pre-image' );

		$backup = Audit_Trail::write_backup( $src );

		$this->assertIsString( $backup );
		$this->assertFileExists( $backup );
	}

	/**
	 * Write a file into the uploads workspace and return its absolute path.
	 *
	 * @param  string $basename File name to write.
	 * @param  string $content  File contents.
	 * @return string
	 */
	private function tmp_source( string $basename, string $content ): string {
		$dir = WP_CONTENT_DIR . '/uploads';
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0755, true );
		}
		$path = $dir . '/' . $basename;
		file_put_contents( $path, $content );
		return $path;
	}

	/**
	 * Every file sitting in today's pre-image backup directory.
	 *
	 * @return array<int,string>
	 */
	private function backup_entries(): array {
		$day_dir = Audit_Trail::backup_today_dir();
		if ( ! is_dir( $day_dir ) ) {
			return array();
		}
		$found = glob( $day_dir . '/*' );
		return is_array( $found ) ? array_values( array_filter( $found, 'is_file' ) ) : array();
	}
}
