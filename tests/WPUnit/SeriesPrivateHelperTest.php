<?php

namespace Tests\WPUnit;

/**
 * Tests the ssp_is_series_private() helper.
 */
class SeriesPrivateHelperTest extends \Codeception\TestCase\WPTestCase {

	private const SERIES_ID = 987;

	protected function tearDown(): void {
		delete_option( 'ss_podcasting_is_podcast_private' );
		delete_option( 'ss_podcasting_is_podcast_private_' . self::SERIES_ID );
		parent::tearDown();
	}

	public function test_series_zero_reads_plain_option(): void {
		update_option( 'ss_podcasting_is_podcast_private', 'yes' );
		$this->assertTrue( ssp_is_series_private( 0 ) );
	}

	public function test_series_does_not_fall_back_to_plain_option(): void {
		update_option( 'ss_podcasting_is_podcast_private', 'yes' );
		$this->assertFalse( ssp_is_series_private( self::SERIES_ID ) );
	}
}
