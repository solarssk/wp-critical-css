<?php
/**
 * Byte-plan validation and rendering. No browser or DB is needed by these
 * assertions; the plugin is loaded by the regular WordPress test bootstrap.
 */
class WPCCSharedCssPlanTest extends WP_UnitTestCase {
	private function fixture() {
		$common  = str_repeat( '.common\:icon{content:"é";color:green}', 25 );
		$mobile  = '.x{color:red}' . $common . '.x{color:blue}';
		$desktop = '.x{color:blue}' . $common . '.x{color:red}';
		$plan    = array(
			'version'        => 1,
			'mobile_sha256'  => hash( 'sha256', $mobile ),
			'desktop_sha256' => hash( 'sha256', $desktop ),
			'runs'           => array(
				array( 1, strlen( '.x{color:red}' ) ),
				array( 2, strlen( '.x{color:blue}' ) ),
				array( 3, strlen( $common ) ),
				array( 1, strlen( '.x{color:blue}' ) ),
				array( 2, strlen( '.x{color:red}' ) ),
			),
		);
		return array( $mobile, $desktop, $plan, $common );
	}

	public function test_shared_rules_are_scoped_to_the_exact_original_media_conditions() {
		list( $mobile, $desktop, $plan, $common ) = $this->fixture();

		$expected = '@media (max-width:600px){.x{color:red}}'
			. '@media (min-width:601px){.x{color:blue}}'
			. '@media (max-width:600px),(min-width:601px){' . $common . '}'
			. '@media (max-width:600px){.x{color:blue}}'
			. '@media (min-width:601px){.x{color:red}}';
		$this->assertSame( $expected, wpcc_render_shared_css( $mobile, $desktop, $plan, 600 ) );
	}

	public function test_invalid_or_stale_plans_fall_back() {
		list( $mobile, $desktop, $plan ) = $this->fixture();

		$invalid = array(
			null,
			'not a plan',
			array_merge( $plan, array( 'version' => 2 ) ),
			array_merge( $plan, array( 'mobile_sha256' => str_repeat( '0', 64 ) ) ),
			array_merge( $plan, array( 'runs' => array() ) ),
			array_merge( $plan, array( 'runs' => array( array( 0, 1 ) ) ) ),
			array_merge( $plan, array( 'runs' => array( array( 3, 0 ) ) ) ),
			array_merge( $plan, array( 'runs' => array( array( 3, '1' ) ) ) ),
			array_merge( $plan, array( 'runs' => array( array( 3, PHP_INT_MAX ) ) ) ),
			array_merge( $plan, array( 'runs' => array( array( 3, strlen( $mobile ) ) ) ) ),
			array_merge( $plan, array( 'runs' => array( array( 3, 1 ) ) ) ),
			array_merge( $plan, array( 'runs' => array( array( 1, strlen( $mobile ) ), array( 2, strlen( $desktop ) ) ) ) ),
			array_merge( $plan, array( 'runs' => array_fill( 0, 2049, array( 3, 1 ) ) ) ),
			array_merge( $plan, array( 'runs' => array( 1 => array( 3, 1 ) ) ) ),
		);
		foreach ( $invalid as $bad ) {
			$this->assertSame( '', wpcc_render_shared_css( $mobile, $desktop, $bad, 782 ) );
		}
		$this->assertSame( '', wpcc_render_shared_css( '', $desktop, $plan, 782 ) );
		$this->assertSame( '', wpcc_render_shared_css( $mobile . '.new{}', $desktop, $plan, 782 ) );
		$this->assertSame( '', wpcc_render_shared_css( $mobile, $desktop, $plan, -1 ) );
		$this->assertSame( '', wpcc_render_shared_css( $mobile, $desktop, $plan, PHP_INT_MAX ) );
		$this->assertSame( '', wpcc_render_shared_css( str_repeat( 'x', 524289 ), $desktop, $plan, 782 ) );
	}

	public function test_a_plan_cannot_make_output_larger_or_bypass_css_sanitization() {
		$tiny = 'a{}';
		$plan = array(
			'version'        => 1,
			'mobile_sha256'  => hash( 'sha256', $tiny ),
			'desktop_sha256' => hash( 'sha256', $tiny ),
			'runs'           => array( array( 1, 1 ), array( 2, 1 ), array( 3, 2 ) ),
		);
		$this->assertSame( '', wpcc_render_shared_css( $tiny, $tiny, $plan, 782 ) );

		$bad = str_repeat( 'a{color:red}', 50 ) . '</style>';

		$plan['mobile_sha256']  = hash( 'sha256', $bad );
		$plan['desktop_sha256'] = hash( 'sha256', $bad );
		$plan['runs']           = array( array( 3, strlen( $bad ) ) );
		$this->assertSame( '', wpcc_render_shared_css( $bad, $bad, $plan, 782 ) );
	}

	public function test_post_injection_uses_valid_plan_then_falls_back_when_source_changes() {
		list( $mobile, $desktop, $plan, $common ) = $this->fixture();

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wpcc_receiver_store_css( $post_id, $mobile, $desktop, $plan );
		$this->assertSame( $mobile, get_post_meta( $post_id, '_wpcc_critical_css_mobile', true ) );
		$this->assertSame( $desktop, get_post_meta( $post_id, '_wpcc_critical_css_desktop', true ) );
		$this->go_to( get_permalink( $post_id ) );

		ob_start();
		wpcc_inline_critical_css();
		$output = ob_get_clean();
		$this->assertStringContainsString( '@media (max-width:782px),(min-width:783px){' . $common . '}', $output );
		$this->assertSame( 1, substr_count( $output, $common ) );
		$this->assertTrue( $GLOBALS['wpcc_critical_css_active'] );

		update_post_meta( $post_id, '_wpcc_critical_css_mobile', 'a{color:black}' );
		ob_start();
		wpcc_inline_critical_css();
		$output = ob_get_clean();
		$this->assertStringContainsString( '@media (max-width:782px){a{color:black}}', $output );
		$this->assertStringContainsString( '@media (min-width:783px){' . $desktop . '}', $output );
		$this->assertStringNotContainsString( '(max-width:782px),(min-width:783px)', $output );

		wpcc_receiver_store_css( $post_id, 'a{color:black}', '' );
		$this->assertSame( '', get_post_meta( $post_id, '_wpcc_critical_css_shared_plan', true ) );
		unset( $GLOBALS['wpcc_critical_css_active'] );
	}

	public function test_front_page_plan_is_language_scoped_and_removed_on_partial_delivery() {
		list( $mobile, $desktop, $plan ) = $this->fixture();

		$prefix = 'wpcc_front_page_css_';
		$other  = $prefix . hash( 'sha256', 'https://example.test/en' ) . '_';
		wpcc_receiver_store_front_page_css( $mobile, $desktop, $prefix, $plan );
		wpcc_receiver_store_front_page_css( $mobile, $desktop, $other, $plan );
		$this->assertSame( $plan, get_option( $prefix . 'shared_plan' ) );
		$this->assertSame( $plan, get_option( $other . 'shared_plan' ) );
		update_option( 'show_on_front', 'posts' );
		$this->go_to( home_url( '/' ) );
		ob_start();
		wpcc_inline_critical_css();
		$output = ob_get_clean();
		$this->assertStringContainsString( '@media (max-width:782px),(min-width:783px)', $output );
		wpcc_receiver_store_front_page_css( 'a{}', '', $other );
		$this->assertFalse( get_option( $other . 'shared_plan' ) );
		$this->assertSame( $plan, get_option( $prefix . 'shared_plan' ) );
		unset( $GLOBALS['wpcc_critical_css_active'] );
	}
}
