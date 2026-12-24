<?php
class WPCCUpdatesTest extends WP_UnitTestCase {
	private const FILE_NAME = 'wp-critical-css/wp-critical-css.php';

	private function release() {
		return array(
			'tag_name'   => 'v1.2.3',
			'draft'      => false,
			'prerelease' => false,
			'assets'     => array(
				array( 'name' => 'wp-critical-css-1.2.3.zip' ),
				array( 'name' => 'wp-critical-css-1.2.3.zip.sigstore.json' ),
			),
			'body'       => '<b>New release</b> & notes',
		);
	}

	public function test_stable_complete_release_required() {
		$data = $this->release();
		$this->assertSame( '1.2.3', wpcc_release_version( $data ) );
		foreach ( array( 'draft', 'prerelease' ) as $flag ) {
			$this->assertSame( '', wpcc_release_version( array( $flag => true ) + $data ) );
		}
		foreach ( array( 'v01.2.3', 'v1.2.3-rc1', '1.2.3', 'v1.2.3/other', null, array() ) as $tag ) {
			$this->assertSame( '', wpcc_release_version( array( 'tag_name' => $tag ) + $data ) );
		}
		array_pop( $data['assets'] );
		$this->assertSame( '', wpcc_release_version( $data ) );
	}

	public function test_wordpress_checks_only_our_plugin_and_never_advertises_an_unverified_download() {
		$calls = 0;
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$calls ) {
				++$calls;
				$this->assertSame( 'https://api.github.com/repos/solarssk/wp-critical-css/releases/latest', $url );
				$this->assertSame( 0, $args['redirection'] );
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( $this->release() ),
				);
			},
			10,
			3
		);
		$plugin = array( 'Version' => '1.2.2' );
		$this->assertSame( 'Checks off', wpcc_release_status() );
		$this->assertFalse( wpcc_release_check( false, $plugin, self::FILE_NAME ) );
		wpcc_save_settings( '', array( 'check_releases' => 1 ) );
		$this->assertSame( 'Awaiting update check', wpcc_release_status() );
		$this->assertFalse( wpcc_release_check( false, $plugin, 'unrelated/plugin.php' ) );
		$this->assertSame( 0, $calls );
		// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core appends the Update URI hostname verbatim.
		$update = apply_filters( 'update_plugins_github.com', false, $plugin, self::FILE_NAME, array() );
		$this->assertSame( '1.2.3', $update['version'] );
		$this->assertSame( '', $update['package'] );
		$this->assertSame( '1.2.3', wpcc_release_status() );
		foreach ( array( '1.2.3', '2.0.0' ) as $version ) {
			$this->assertFalse( wpcc_release_check( false, array( 'Version' => $version ), self::FILE_NAME ) );
		}
		$this->assertSame( 1, $calls );
		$args = (object) array( 'slug' => 'wp-critical-css' );
		$this->assertFalse( wpcc_release_details( false, 'plugin_information', $args ) );
		set_site_transient( 'update_plugins', (object) array( 'response' => array( self::FILE_NAME => (object) array( 'new_version' => '1.2.3' ) ) ) );
		$info = wpcc_release_details( false, 'plugin_information', $args );
		$this->assertSame( $update['url'], $info->homepage );
		$this->assertStringContainsString( 'New release &amp; notes', $info->sections['changelog'] );
		$this->assertFalse( wpcc_release_details( false, 'query_plugins', $args ) );
		wpcc_save_settings( '', array( 'check_releases' => 0 ) );
		$this->assertFalse( get_site_transient( 'update_plugins' ) );
	}

	public function test_unavailable_release_and_version_mismatch() {
		update_option( 'wpcc_check_releases', 1 );
		add_filter(
			'pre_http_request',
			static function () {
				return new WP_Error( 'timeout' );
			}
		);
		$this->assertSame( '', wpcc_latest_release() );
		$this->assertSame( 'Release unavailable', wpcc_release_status() );
		$this->assertStringContainsString( 'Versions differ', wpcc_connected_advice( array( 'version' => '0.1.0' ) ) );
	}
}
