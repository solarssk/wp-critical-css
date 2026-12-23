<?php
// Stand in for WP Rocket in the isolated WordPress test installation.
if ( ! function_exists( 'rocket_clean_domain' ) ) {
	function rocket_clean_domain() {
		do_action( 'wpcc_test_domain_purge', wpcc_stylesheet_rules() );
	}
}
