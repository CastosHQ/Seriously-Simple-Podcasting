<?php

namespace Tests\WPUnit;

/**
 * The cached podcast list follows podcast changes.
 */
class GetPodcastsCacheTest extends \Codeception\TestCase\WPTestCase {

	/**
	 * A podcast created after the list was cached is included.
	 */
	public function testIncludesPodcastCreatedAfterCaching() {
		ssp_get_podcasts();

		$series_id = $this->factory()->term->create( array( 'taxonomy' => ssp_series_taxonomy() ) );

		$this->assertContains( $series_id, wp_list_pluck( ssp_get_podcasts(), 'term_id' ) );
	}

	/**
	 * A deleted podcast is dropped from the cached list.
	 */
	public function testDropsDeletedPodcast() {
		$series_id = $this->factory()->term->create( array( 'taxonomy' => ssp_series_taxonomy() ) );
		ssp_get_podcasts();

		wp_delete_term( $series_id, ssp_series_taxonomy() );

		$this->assertNotContains( $series_id, wp_list_pluck( ssp_get_podcasts(), 'term_id' ) );
	}
}
