<?php
/**
 * Tests for the pure decision logic behind the hardening measures.
 *
 * @package SecureTraffic_Dashboard
 */

use PHPUnit\Framework\TestCase;

/**
 * STD_Hardening helpers.
 */
class Hardening_Test extends TestCase {

	/**
	 * Reset shared state.
	 */
	protected function setUp(): void {
		std_test_reset();
	}

	/**
	 * With nothing already queued, all three headers are sent.
	 */
	public function test_sends_all_headers_when_none_present() {
		$send = STD_Hardening::headers_to_send( array() );

		$this->assertCount( 3, $send );
		$this->assertSame( 'SAMEORIGIN', $send['X-Frame-Options'] );
		$this->assertSame( 'nosniff', $send['X-Content-Type-Options'] );
	}

	/**
	 * A header the server already sends is not duplicated, whatever its case.
	 */
	public function test_skips_headers_already_sent() {
		$send = STD_Hardening::headers_to_send( array( 'x-frame-options: DENY', 'Content-Type: text/html' ) );

		$this->assertArrayNotHasKey( 'X-Frame-Options', $send );
		$this->assertArrayHasKey( 'X-Content-Type-Options', $send );
		$this->assertArrayHasKey( 'Referrer-Policy', $send );
	}

	/**
	 * Only the core version is stripped; asset cache-busting survives.
	 */
	public function test_strips_only_the_core_version() {
		$this->assertSame(
			'https://example.com/wp-includes/css/a.css',
			STD_Hardening::strip_version_query_arg( 'https://example.com/wp-includes/css/a.css?ver=6.5', '6.5' )
		);

		$this->assertSame(
			'https://example.com/wp-content/plugins/x/a.css?ver=1.1.0',
			STD_Hardening::strip_version_query_arg( 'https://example.com/wp-content/plugins/x/a.css?ver=1.1.0', '6.5' )
		);

		$this->assertSame(
			'https://example.com/a.css',
			STD_Hardening::strip_version_query_arg( 'https://example.com/a.css', '6.5' )
		);
	}

	/**
	 * Other query arguments are preserved when the version is removed.
	 */
	public function test_keeps_other_query_args() {
		$this->assertSame(
			'https://example.com/a.css?foo=bar',
			STD_Hardening::strip_version_query_arg( 'https://example.com/a.css?ver=6.5&foo=bar', '6.5' )
		);
	}

	/**
	 * The pingback header is dropped regardless of the case used.
	 */
	public function test_removes_pingback_header() {
		$headers = STD_Hardening::remove_pingback_header(
			array(
				'X-Pingback'   => 'https://example.com/xmlrpc.php',
				'Content-Type' => 'text/html',
			)
		);

		$this->assertArrayNotHasKey( 'X-Pingback', $headers );
		$this->assertArrayHasKey( 'Content-Type', $headers );

		$lower = STD_Hardening::remove_pingback_header( array( 'x-pingback' => 'x' ) );
		$this->assertSame( array(), $lower );
	}

	/**
	 * Author-ID probes are recognised; similarly-named arguments are not.
	 */
	public function test_detects_enumeration_probes() {
		$this->assertTrue( STD_Hardening::is_enumeration_request( 'author=1' ) );
		$this->assertTrue( STD_Hardening::is_enumeration_request( 'foo=bar&author=27' ) );

		$this->assertFalse( STD_Hardening::is_enumeration_request( 'author_name=bob' ) );
		$this->assertFalse( STD_Hardening::is_enumeration_request( 'coauthor=1' ) );
		$this->assertFalse( STD_Hardening::is_enumeration_request( '' ) );
	}
}
