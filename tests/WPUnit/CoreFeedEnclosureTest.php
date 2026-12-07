<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Controllers\Settings_Controller;

/**
 * Verifies core feeds drop the enclosure of episodes the visitor cannot access.
 */
class CoreFeedEnclosureTest extends \Codeception\TestCase\WPTestCase {

	const ENCLOSURE = '<enclosure url="https://example.com/episode.mp3" length="1" type="audio/mpeg" />';

	/** @var int */
	private $public_series_id;

	/** @var int */
	private $private_series_id;

	/** @var int */
	private $original_user_id;

	protected function setUp(): void {
		parent::setUp();
		$this->original_user_id = get_current_user_id();

		// The test teardown unregisters custom post types and taxonomies after each test.
		ssp_app()->get_service( 'cpt_podcast_handler' )->register_post_type();
		$property = new \ReflectionProperty( 'SeriouslySimplePodcasting\Controllers\App_Controller', 'series_controller' );
		$property->setAccessible( true );
		$property->getValue( ssp_app() )->register_taxonomy();

		$taxonomy                = ssp_series_taxonomy();
		$this->public_series_id  = self::factory()->term->create( array( 'taxonomy' => $taxonomy, 'name' => 'Public show' ) );
		$this->private_series_id = self::factory()->term->create( array( 'taxonomy' => $taxonomy, 'name' => 'Private show' ) );
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $this->private_series_id, 'yes' );

		wp_set_current_user( 0 );
	}

	protected function tearDown(): void {
		foreach ( array( $this->public_series_id, $this->private_series_id ) as $id ) {
			delete_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $id );
		}
		wp_set_current_user( $this->original_user_id );
		unset( $GLOBALS['post'] );
		parent::tearDown();
	}

	public function test_logged_out_private_series_episode_enclosure_removed_in_rss_and_atom() {
		$this->set_post( $this->create_episode( $this->private_series_id ) );

		$this->assertSame( '', apply_filters( 'rss_enclosure', self::ENCLOSURE ) );
		$this->assertSame( '', apply_filters( 'atom_enclosure', self::ENCLOSURE ) );
	}

	public function test_logged_out_public_episode_keeps_enclosure() {
		$this->set_post( $this->create_episode( $this->public_series_id ) );

		$this->assertSame( self::ENCLOSURE, apply_filters( 'rss_enclosure', self::ENCLOSURE ) );
		$this->assertSame( self::ENCLOSURE, apply_filters( 'atom_enclosure', self::ENCLOSURE ) );
	}

	public function test_editor_keeps_enclosure_of_private_series_episode() {
		$episode_id = $this->create_episode( $this->private_series_id );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->set_post( $episode_id );

		$this->assertSame( self::ENCLOSURE, apply_filters( 'rss_enclosure', self::ENCLOSURE ) );
		$this->assertSame( self::ENCLOSURE, apply_filters( 'atom_enclosure', self::ENCLOSURE ) );
	}

	public function test_regular_post_keeps_enclosure() {
		$post_id = self::factory()->post->create( array( 'post_type' => 'post', 'post_status' => 'publish' ) );
		$this->set_post( $post_id );

		$this->assertSame( self::ENCLOSURE, apply_filters( 'rss_enclosure', self::ENCLOSURE ) );
		$this->assertSame( self::ENCLOSURE, apply_filters( 'atom_enclosure', self::ENCLOSURE ) );
	}

	public function test_rss_enclosure_output_empty_for_private_series_episode() {
		$episode_id = $this->create_episode( $this->private_series_id );
		update_post_meta( $episode_id, 'enclosure', "https://example.com/episode.mp3\n1\naudio/mpeg\n" );
		$this->set_post( $episode_id );

		ob_start();
		rss_enclosure();
		$output = ob_get_clean();

		$this->assertSame( '', trim( $output ) );
	}

	private function create_episode( $series_id ) {
		$episode_id = self::factory()->post->create(
			array(
				'post_type'   => SSP_CPT_PODCAST,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $episode_id, 'audio_file', 'https://example.com/episode.mp3' );
		// Replaces any default series assigned on save_post.
		wp_set_object_terms( $episode_id, array( $series_id ), ssp_series_taxonomy() );

		return $episode_id;
	}

	private function set_post( $post_id ) {
		$GLOBALS['post'] = get_post( $post_id );
		setup_postdata( $GLOBALS['post'] );
	}
}
