<?php
/**
 * Tests for the security posture assessment.
 *
 * @package SecureTraffic_Dashboard
 */

use PHPUnit\Framework\TestCase;

/**
 * STD_Health checks, scoring and one-click fix mapping.
 */
class Health_Test extends TestCase {

	/**
	 * Reset shared state.
	 */
	protected function setUp(): void {
		std_test_reset();
	}

	/**
	 * Every item exposes the full shape the view and the JS rely on.
	 */
	public function test_items_have_a_complete_shape() {
		$health = STD_Health::checks();

		$this->assertNotEmpty( $health['items'] );

		foreach ( $health['items'] as $item ) {
			$this->assertArrayHasKey( 'status', $item );
			$this->assertArrayHasKey( 'label', $item );
			$this->assertArrayHasKey( 'advice', $item );
			$this->assertArrayHasKey( 'id', $item );
			$this->assertArrayHasKey( 'fix', $item );
			$this->assertContains( $item['status'], array( 'good', 'warn', 'bad', 'info' ) );
		}
	}

	/**
	 * The score stays inside the range the ring can render.
	 */
	public function test_score_is_a_percentage() {
		$health = STD_Health::checks();

		$this->assertIsInt( $health['score'] );
		$this->assertGreaterThanOrEqual( 0, $health['score'] );
		$this->assertLessThanOrEqual( 100, $health['score'] );
	}

	/**
	 * Items are ordered so the urgent ones come first.
	 */
	public function test_items_are_sorted_by_severity() {
		$ranks = array(
			'bad'  => 0,
			'warn' => 1,
			'info' => 2,
			'good' => 3,
		);
		$last  = -1;

		foreach ( STD_Health::checks()['items'] as $item ) {
			$rank = $ranks[ $item['status'] ];
			$this->assertGreaterThanOrEqual( $last, $rank );
			$last = $rank;
		}
	}

	/**
	 * Every fix targets a setting that actually exists.
	 */
	public function test_fix_map_targets_real_settings() {
		$defaults = STD_Settings::defaults();

		foreach ( STD_Health::fix_map() as $id => $pair ) {
			$this->assertCount( 2, $pair, $id );
			$this->assertArrayHasKey( $pair[0], $defaults, $id );
		}
	}

	/**
	 * Anything flagged as fixable must be applicable by the AJAX handler.
	 */
	public function test_every_fixable_item_is_mapped() {
		$map = STD_Health::fix_map();

		foreach ( STD_Health::checks()['items'] as $item ) {
			if ( $item['fix'] ) {
				$this->assertArrayHasKey( $item['id'], $map, $item['id'] );
			}
		}
	}

	/**
	 * Applying a mapped fix flips its check to good and stops offering it.
	 */
	public function test_applying_a_fix_resolves_its_check() {
		$this->assertSame( 'warn', $this->item_status( 'xmlrpc' ) );

		list( $key, $value ) = STD_Health::fix_map()['xmlrpc'];

		$settings         = STD_Settings::get_settings();
		$settings[ $key ] = $value;
		update_option( STD_Settings::OPTION, $settings );
		STD_Settings::flush_cache();

		$this->assertSame( 'good', $this->item_status( 'xmlrpc' ) );
	}

	/**
	 * Turning on a hardening measure raises the score.
	 */
	public function test_hardening_raises_the_score() {
		$before = STD_Health::checks()['score'];

		$settings = STD_Settings::get_settings();
		foreach ( array( 'harden_disable_xmlrpc', 'harden_block_enumeration', 'harden_security_headers' ) as $key ) {
			$settings[ $key ] = 1;
		}
		update_option( STD_Settings::OPTION, $settings );
		STD_Settings::flush_cache();

		$this->assertGreaterThan( $before, STD_Health::checks()['score'] );
	}

	/**
	 * PHP branches are rated against their security-support status.
	 */
	public function test_php_version_bands() {
		$this->assertSame( 'bad', STD_Health::php_version_status( '7.2.34' ) );
		$this->assertSame( 'bad', STD_Health::php_version_status( '7.3.9' ) );
		$this->assertSame( 'warn', STD_Health::php_version_status( '7.4.33' ) );
		$this->assertSame( 'warn', STD_Health::php_version_status( '8.0.0' ) );
		$this->assertSame( 'good', STD_Health::php_version_status( '8.1.0' ) );
		$this->assertSame( 'good', STD_Health::php_version_status( '8.3.2' ) );
	}

	/**
	 * A pending core update is the most serious environment finding.
	 */
	public function test_core_update_is_flagged_as_critical() {
		$this->assertSame( 'good', $this->item_status( 'core_updates' ) );

		$GLOBALS['std_test_site_transients']['update_core'] = (object) array(
			'updates' => array( (object) array( 'response' => 'upgrade' ) ),
		);

		$this->assertSame( 'bad', $this->item_status( 'core_updates' ) );
	}

	/**
	 * An account called "admin" is reported.
	 */
	public function test_default_admin_account_is_flagged() {
		$this->assertSame( 'good', $this->item_status( 'admin_username' ) );

		$GLOBALS['std_test_users'][] = 'admin';

		$this->assertSame( 'warn', $this->item_status( 'admin_username' ) );
	}

	/**
	 * Look up one check's status by id.
	 *
	 * @param string $id Item id.
	 * @return string
	 */
	private function item_status( $id ) {
		foreach ( STD_Health::checks()['items'] as $item ) {
			if ( $id === $item['id'] ) {
				return $item['status'];
			}
		}

		return '';
	}
}
