<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Controllers\Settings_Controller;

/**
 * Verifies SSP feeds and excerpts hide Private series episodes.
 */
class PrivateSeriesFeedAndExcerptTest extends \Codeception\TestCase\WPTestCase {

	const MESSAGE = 'This content is Private. To access this podcast, contact the site owner.';

	const AUDIO = 'https://example.com/private-feed-episode.mp3';

	/** @var int */
	private $public_series_id;

	/** @var int */
	private $private_series_id;

	/** @var mixed */
	private $legacy_option_backup;

	/** @var int */
	private $original_user_id;

	protected function setUp(): void {
		parent::setUp();
		$this->original_user_id     = get_current_user_id();
		$this->legacy_option_backup = get_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private', null );

		// The test teardown unregisters custom post types and taxonomies after each test.
		ssp_app()->get_service( 'cpt_podcast_handler' )->register_post_type();
		$this->app_property( 'series_controller' )->register_taxonomy();

		$taxonomy                = ssp_series_taxonomy();
		$this->public_series_id  = self::factory()->term->create( array( 'taxonomy' => $taxonomy, 'name' => 'Public show' ) );
		$this->private_series_id = self::factory()->term->create( array( 'taxonomy' => $taxonomy, 'name' => 'Private show' ) );
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $this->private_series_id, 'yes' );

		delete_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private' );
		wp_set_current_user( 0 );
	}

	protected function tearDown(): void {
		foreach ( array( $this->public_series_id, $this->private_series_id ) as $id ) {
			delete_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $id );
		}
		if ( null === $this->legacy_option_backup ) {
			delete_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private' );
		} else {
			update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private', $this->legacy_option_backup );
		}
		wp_set_current_user( $this->original_user_id );
		unset( $GLOBALS['post'] );
		parent::tearDown();
	}

	public function test_feed_item_is_empty_for_episode_in_public_and_private_series() {
		$episode_id = $this->create_episode( array( $this->public_series_id, $this->private_series_id ) );

		$this->assertSame( '', $this->feed_item( $episode_id, $this->public_series_id ) );
	}

	public function test_feed_item_renders_for_public_only_episode() {
		$episode_id = $this->create_episode( array( $this->public_series_id ) );

		$item = $this->feed_item( $episode_id, $this->public_series_id );

		$this->assertNotSame( '', $item );
		$this->assertStringContainsString( '<item>', $item );
		$this->assertStringContainsString( self::AUDIO, $item );
	}

	public function test_feed_item_is_empty_for_legacy_episode_when_plain_option_is_private() {
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private', 'yes' );
		$episode_id = $this->create_episode( array() );

		$this->assertSame( '', $this->feed_item( $episode_id, 0 ) );
	}

	public function test_series_less_episode_is_left_out_of_feed_query_and_dropped_per_item_when_plain_option_is_private() {
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private', 'yes' );
		$episode_id = $this->create_episode( array() );

		$feed_handler = $this->app_property( 'feed_handler' );
		$query        = $feed_handler->get_feed_query( '', $feed_handler->get_excluded_series( 0 ), 'published' );

		$this->assertNotContains( $episode_id, wp_list_pluck( $query->posts, 'ID' ) );
		$this->assertSame( '', $this->feed_item( $episode_id, 0 ) );
	}

	public function test_feed_item_renders_for_legacy_episode_when_plain_option_is_not_private() {
		$episode_id = $this->create_episode( array() );

		$item = $this->feed_item( $episode_id, 0 );

		$this->assertStringContainsString( self::AUDIO, $item );
	}

	public function test_editor_gets_real_excerpt_of_private_series_episode() {
		$episode_id = $this->create_episode( array( $this->private_series_id ), 'Secret excerpt' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 'Secret excerpt', get_the_excerpt( $episode_id ) );
	}

	public function test_castos_episode_content_uses_real_excerpt_and_restores_filter() {
		$episode_id = $this->create_episode( array( $this->private_series_id ), 'Secret excerpt' );
		update_option( 'ss_podcasting_episode_description_' . $this->private_series_id, 'excerpt' );
		wp_set_current_user( 0 );

		try {
			$content = $this->app_property( 'castos_handler' )->get_episode_content( $episode_id, $this->private_series_id );
		} finally {
			delete_option( 'ss_podcasting_episode_description_' . $this->private_series_id );
		}

		$this->assertStringContainsString( 'Secret excerpt', $content );
		$this->assertStringNotContainsString( 'This content is Private', $content );
		$this->assertSame( self::MESSAGE, get_the_excerpt( $episode_id ) );

		$other_id = self::factory()->post->create( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_excerpt' => 'Other excerpt' ) );
		$this->set_post( $other_id );
		$this->assertSame( self::MESSAGE, get_the_excerpt( $episode_id ) );
	}

	public function test_castos_episode_content_uses_real_show_notes_in_full_content_mode_and_restores_filters() {
		$episode_id = $this->create_episode( array( $this->private_series_id ), 'Secret excerpt' );
		wp_update_post( array( 'ID' => $episode_id, 'post_content' => '<p>Real show notes</p>' ) );
		update_option( 'ss_podcasting_episode_description_' . $this->private_series_id, 'full' );
		wp_set_current_user( 0 );
		// Classic content is read from the global post, as on episode save.
		$this->set_post( $episode_id );

		try {
			$content = $this->app_property( 'castos_handler' )->get_episode_content( $episode_id, $this->private_series_id );
		} finally {
			delete_option( 'ss_podcasting_episode_description_' . $this->private_series_id );
		}

		$this->assertStringContainsString( 'Real show notes', $content );
		$this->assertStringNotContainsString( 'This content is Private', $content );

		$this->set_post( $episode_id );
		$this->assertStringContainsString( self::MESSAGE, apply_filters( 'the_content', '<p>Real show notes</p>' ) );
		$this->assertStringNotContainsString( 'Real show notes', apply_filters( 'the_content', '<p>Real show notes</p>' ) );
		$this->assertSame( self::MESSAGE, apply_filters( 'the_content_rss', '<p>Real show notes</p>' ) );
	}

	public function test_excerpt_uses_post_argument_not_global_post() {
		$episode_id = $this->create_episode( array( $this->private_series_id ), 'Secret excerpt' );

		// Excerpt is replaced with the message even without a global post.
		$this->assertSame( self::MESSAGE, get_the_excerpt( $episode_id ) );

		$other_id = self::factory()->post->create( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_excerpt' => 'Other excerpt' ) );
		$this->set_post( $other_id );

		$this->assertSame( self::MESSAGE, get_the_excerpt( $episode_id ) );
		$this->assertSame( 'Other excerpt', get_the_excerpt( $other_id ) );
	}

	public function test_excerpt_of_public_episode_is_unchanged() {
		$episode_id = $this->create_episode( array( $this->public_series_id ), 'Public excerpt' );

		$this->assertSame( 'Public excerpt', get_the_excerpt( $episode_id ) );
	}

	public function test_excerpt_of_legacy_episode_is_replaced_when_plain_option_is_private() {
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private', 'yes' );
		$episode_id = $this->create_episode( array(), 'Legacy excerpt' );

		$this->assertSame( self::MESSAGE, get_the_excerpt( $episode_id ) );
	}

	/**
	 * @param int[]  $series_ids Series term IDs; empty leaves the episode without a series.
	 * @param string $excerpt    Manual excerpt.
	 *
	 * @return int
	 */
	private function create_episode( array $series_ids, $excerpt = '' ) {
		$episode_id = self::factory()->post->create(
			array(
				'post_type'    => SSP_CPT_PODCAST,
				'post_status'  => 'publish',
				'post_excerpt' => $excerpt,
			)
		);
		update_post_meta( $episode_id, 'audio_file', self::AUDIO );
		// Replaces any default series assigned on save_post.
		wp_set_object_terms( $episode_id, $series_ids, ssp_series_taxonomy() );

		return $episode_id;
	}

	private function feed_item( $episode_id, $series_id ) {
		$query = new \WP_Query(
			array(
				'post_type'   => SSP_CPT_PODCAST,
				'post__in'    => array( $episode_id ),
				'post_status' => 'publish',
			)
		);

		$feed_controller = $this->app_property( 'feed_controller' );

		return $feed_controller->fetch_feed_item( $query, array(), $series_id );
	}

	private function set_post( $post_id ) {
		$GLOBALS['post'] = get_post( $post_id );
		setup_postdata( $GLOBALS['post'] );
	}

	private function app_property( $name ) {
		$property = new \ReflectionProperty( 'SeriouslySimplePodcasting\Controllers\App_Controller', $name );
		$property->setAccessible( true );

		return $property->getValue( ssp_app() );
	}
}
