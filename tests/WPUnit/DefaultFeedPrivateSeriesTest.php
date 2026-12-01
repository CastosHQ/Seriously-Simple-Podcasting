<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Controllers\Settings_Controller;

/**
 * Verifies the default feed leaves out episodes of Private series.
 */
class DefaultFeedPrivateSeriesTest extends \Codeception\TestCase\WPTestCase {

	/** @var int */
	private $default_series_id;

	/** @var int */
	private $public_series_id;

	/** @var int */
	private $private_series_id;

	/** @var mixed */
	private $default_series_backup;

	protected function setUp(): void {
		parent::setUp();
		$this->default_series_backup = get_option( Settings_Controller::SETTINGS_BASE . 'default_series' );

		// The test teardown unregisters custom post types and taxonomies after each test.
		ssp_app()->get_service( 'cpt_podcast_handler' )->register_post_type();
		$this->app_property( 'series_controller' )->register_taxonomy();

		$taxonomy                = ssp_series_taxonomy();
		$this->default_series_id = self::factory()->term->create( array( 'taxonomy' => $taxonomy, 'name' => 'Default show' ) );
		$this->public_series_id  = self::factory()->term->create( array( 'taxonomy' => $taxonomy, 'name' => 'Public show' ) );
		$this->private_series_id = self::factory()->term->create( array( 'taxonomy' => $taxonomy, 'name' => 'Private show' ) );

		update_option( Settings_Controller::SETTINGS_BASE . 'default_series', $this->default_series_id );
		// Series_Controller::exclude_feed_from_default() sets exclude_feed = 'on' on create_series.
		// Include the series in the default feed so each test isolates the Private rule.
		update_option( 'ss_podcasting_exclude_feed_' . $this->public_series_id, 'off' );
		update_option( 'ss_podcasting_exclude_feed_' . $this->private_series_id, 'off' );
		$this->set_private( $this->private_series_id );
	}

	protected function tearDown(): void {
		remove_all_filters( 'ssp_get_setting' );
		remove_all_filters( 'ssp_feed_number_of_posts' );
		delete_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private' );
		foreach ( array( $this->default_series_id, $this->public_series_id, $this->private_series_id ) as $id ) {
			delete_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $id );
			delete_option( 'ss_podcasting_exclude_feed_' . $id );
		}
		update_option( Settings_Controller::SETTINGS_BASE . 'default_series', $this->default_series_backup );
		parent::tearDown();
	}

	public function test_default_feed_omits_private_series_episode_and_keeps_public_one() {
		$private_id = $this->create_episode( array( $this->private_series_id ) );
		$public_id  = $this->create_episode( array( $this->public_series_id ) );

		$ids = $this->default_feed_ids();

		$this->assertNotContains( $private_id, $ids );
		$this->assertContains( $public_id, $ids );
	}

	public function test_default_feed_omits_episode_in_default_and_private_series() {
		$episode_id = $this->create_episode( array( $this->default_series_id, $this->private_series_id ) );

		$this->assertNotContains( $episode_id, $this->default_feed_ids() );
	}

	public function test_default_feed_still_excludes_series_with_exclude_from_feed_option() {
		update_option( 'ss_podcasting_exclude_feed_' . $this->public_series_id, 'on' );

		$hidden_ep  = $this->create_episode( array( $this->public_series_id ) );
		$default_ep = $this->create_episode( array( $this->default_series_id ) );

		$ids = $this->default_feed_ids();

		$this->assertContains( $this->slug( $this->public_series_id ), $this->feed_handler()->get_excluded_series( $this->default_series_id ) );
		$this->assertNotContains( $hidden_ep, $ids );
		$this->assertContains( $default_ep, $ids );
	}

	public function test_public_series_feed_omits_private_series_but_not_exclude_from_feed_series() {
		$hidden_id = self::factory()->term->create( array( 'taxonomy' => ssp_series_taxonomy(), 'name' => 'Hidden from default' ) );
		update_option( 'ss_podcasting_exclude_feed_' . $hidden_id, 'on' );

		$private_ep = $this->create_episode( array( $this->public_series_id, $this->private_series_id ) );
		$hidden_ep  = $this->create_episode( array( $this->public_series_id, $hidden_id ) );
		$public_ep  = $this->create_episode( array( $this->public_series_id ) );

		$ids = $this->public_feed_ids();

		delete_option( 'ss_podcasting_exclude_feed_' . $hidden_id );
		$this->assertSame( array(), $this->feed_handler()->get_excluded_series( $this->public_series_id ) );
		$this->assertNotContains( $private_ep, $ids );
		$this->assertContains( $hidden_ep, $ids );
		$this->assertContains( $public_ep, $ids );
	}

	public function test_public_series_feed_does_not_return_other_series_episodes() {
		$public_only = $this->create_episode( array( $this->public_series_id ) );
		$default_ep  = $this->create_episode( array( $this->default_series_id ) );
		$other_id    = self::factory()->term->create( array( 'taxonomy' => ssp_series_taxonomy(), 'name' => 'Other show' ) );
		$other_ep    = $this->create_episode( array( $other_id ) );

		$ids = $this->public_feed_ids();

		$this->assertContains( $public_only, $ids );
		$this->assertNotContains( $default_ep, $ids );
		$this->assertNotContains( $other_ep, $ids );
	}

	public function test_excluded_private_episodes_do_not_use_up_public_series_feed_item_limit() {
		add_filter(
			'ssp_feed_number_of_posts',
			function () {
				return 2;
			}
		);

		$older_one = $this->create_episode( array( $this->public_series_id ), '2020-01-01 10:00:00' );
		$older_two = $this->create_episode( array( $this->public_series_id ), '2020-01-02 10:00:00' );
		$newest_a  = $this->create_episode( array( $this->public_series_id, $this->private_series_id ), '2021-01-01 10:00:00' );
		$newest_b  = $this->create_episode( array( $this->public_series_id, $this->private_series_id ), '2021-01-02 10:00:00' );

		$ids = $this->public_feed_ids();

		remove_all_filters( 'ssp_feed_number_of_posts' );
		$this->assertCount( 2, $ids );
		$this->assertContains( $older_one, $ids );
		$this->assertContains( $older_two, $ids );
		$this->assertNotContains( $newest_a, $ids );
		$this->assertNotContains( $newest_b, $ids );
	}

	public function test_public_series_feed_excludes_episode_also_in_private_default_series() {
		$this->set_private( $this->default_series_id );
		$public_only = $this->create_episode( array( $this->public_series_id ) );
		$both        = $this->create_episode( array( $this->public_series_id, $this->default_series_id ) );

		$ids = $this->public_feed_ids();

		$this->assertContains( $public_only, $ids );
		$this->assertNotContains( $both, $ids );
	}

	public function test_forced_public_private_option_keeps_series_episodes_in_default_feed() {
		add_filter(
			'ssp_get_setting',
			function ( $value, $data ) {
				if ( false !== strpos( $data['option'], Settings_Controller::SETTINGS_BASE . 'is_podcast_private' ) ) {
					return 'no';
				}

				return $value;
			},
			10,
			2
		);
		$episode_id = $this->create_episode( array( $this->private_series_id ) );

		$this->assertContains( $episode_id, $this->default_feed_ids() );
	}

	public function test_private_default_series_does_not_exclude_itself() {
		$this->set_private( $this->default_series_id );
		$episode_id = $this->create_episode( array( $this->default_series_id ) );

		$this->assertContains( $episode_id, $this->default_feed_ids() );
	}

	public function test_series_less_episodes_do_not_use_up_default_feed_item_limit_when_plain_option_is_private() {
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private', 'yes' );
		add_filter(
			'ssp_feed_number_of_posts',
			function () {
				return 2;
			}
		);

		$older_one = $this->create_episode( array( $this->default_series_id ), '2020-01-01 10:00:00' );
		$older_two = $this->create_episode( array( $this->default_series_id ), '2020-01-02 10:00:00' );
		$newer_a   = $this->create_episode( array(), '2021-01-01 10:00:00' );
		$newer_b   = $this->create_episode( array(), '2021-01-02 10:00:00' );

		$ids = $this->default_feed_ids();

		remove_all_filters( 'ssp_feed_number_of_posts' );
		$this->assertCount( 2, $ids );
		$this->assertContains( $older_one, $ids );
		$this->assertContains( $older_two, $ids );
		$this->assertNotContains( $newer_a, $ids );
		$this->assertNotContains( $newer_b, $ids );
	}

	public function test_series_less_episodes_are_returned_when_plain_option_is_not_private() {
		add_filter(
			'ssp_feed_number_of_posts',
			function () {
				return 2;
			}
		);

		$older = $this->create_episode( array( $this->default_series_id ), '2020-01-01 10:00:00' );
		$newer = $this->create_episode( array(), '2021-01-01 10:00:00' );

		$ids = $this->default_feed_ids();

		remove_all_filters( 'ssp_feed_number_of_posts' );
		$this->assertContains( $older, $ids );
		$this->assertContains( $newer, $ids );
	}

	public function test_child_series_feed_keeps_child_only_episode_and_omits_parent_episode() {
		list( $parent_id, $child_id ) = $this->create_private_parent_and_public_child();
		$child_only  = $this->create_episode( array( $child_id ) );
		$parent_both = $this->create_episode( array( $parent_id, $child_id ) );

		$query = $this->feed_handler()->get_feed_query(
			$this->slug( $child_id ),
			$this->feed_handler()->get_excluded_series( $child_id ),
			'published'
		);
		$ids   = wp_list_pluck( $query->posts, 'ID' );

		$this->assertContains( $child_only, $ids );
		$this->assertNotContains( $parent_both, $ids );
	}

	public function test_default_feed_omits_private_parent_episode_but_keeps_child_only_episode() {
		list( $parent_id, $child_id ) = $this->create_private_parent_and_public_child();
		$child_only  = $this->create_episode( array( $child_id ) );
		$parent_only = $this->create_episode( array( $parent_id ) );
		$parent_both = $this->create_episode( array( $parent_id, $child_id ) );

		$ids = $this->default_feed_ids();

		$this->assertContains( $child_only, $ids );
		$this->assertNotContains( $parent_only, $ids );
		$this->assertNotContains( $parent_both, $ids );
	}

	public function test_default_feed_omits_child_episodes_of_parent_with_exclude_from_feed_option() {
		$parent_id = $this->public_series_id;
		$child_id  = self::factory()->term->create(
			array(
				'taxonomy' => ssp_series_taxonomy(),
				'name'     => 'Child show',
				'parent'   => $parent_id,
			)
		);
		update_option( 'ss_podcasting_exclude_feed_' . $child_id, 'off' );
		update_option( 'ss_podcasting_exclude_feed_' . $parent_id, 'on' );

		$child_ep   = $this->create_episode( array( $child_id ) );
		$default_ep = $this->create_episode( array( $this->default_series_id ) );

		$ids = $this->default_feed_ids();

		delete_option( 'ss_podcasting_exclude_feed_' . $child_id );
		$this->assertNotContains( $child_ep, $ids );
		$this->assertContains( $default_ep, $ids );
	}

	public function test_default_feed_keeps_private_rule_when_filter_supplies_or_tax_query() {
		$taxonomy = ssp_series_taxonomy();
		$series_a = self::factory()->term->create( array( 'taxonomy' => $taxonomy, 'name' => 'Show A' ) );
		$series_b = self::factory()->term->create( array( 'taxonomy' => $taxonomy, 'name' => 'Show B' ) );
		$series_c = self::factory()->term->create( array( 'taxonomy' => $taxonomy, 'name' => 'Show C' ) );
		foreach ( array( $series_a, $series_b, $series_c ) as $id ) {
			update_option( 'ss_podcasting_exclude_feed_' . $id, 'off' );
		}

		$a_only    = $this->create_episode( array( $series_a ) );
		$b_only    = $this->create_episode( array( $series_b ) );
		$c_only    = $this->create_episode( array( $series_c ) );
		$a_private = $this->create_episode( array( $series_a, $this->private_series_id ) );

		$callback = function ( $args, $context ) use ( $taxonomy, $series_a, $series_b ) {
			if ( 'feed' !== $context ) {
				return $args;
			}
			$args['tax_query'] = array(
				'relation' => 'OR',
				array(
					'taxonomy' => $taxonomy,
					'field'    => 'term_id',
					'terms'    => array( $series_a ),
				),
				array(
					'taxonomy' => $taxonomy,
					'field'    => 'term_id',
					'terms'    => array( $series_b ),
				),
			);

			return $args;
		};
		add_filter( 'ssp_episode_query_args', $callback, 10, 2 );

		$ids = $this->default_feed_ids();

		remove_filter( 'ssp_episode_query_args', $callback, 10 );
		foreach ( array( $series_a, $series_b, $series_c ) as $id ) {
			delete_option( 'ss_podcasting_exclude_feed_' . $id );
		}

		$this->assertContains( $a_only, $ids );
		$this->assertContains( $b_only, $ids );
		$this->assertNotContains( $c_only, $ids );
		$this->assertNotContains( $a_private, $ids );
	}

	/**
	 * @return int[] Parent (Private) and child (public) series term IDs.
	 */
	private function create_private_parent_and_public_child() {
		$taxonomy  = ssp_series_taxonomy();
		$parent_id = self::factory()->term->create( array( 'taxonomy' => $taxonomy, 'name' => 'Private parent' ) );
		$child_id  = self::factory()->term->create(
			array(
				'taxonomy' => $taxonomy,
				'name'     => 'Public child',
				'parent'   => $parent_id,
			)
		);
		update_option( 'ss_podcasting_exclude_feed_' . $parent_id, 'off' );
		update_option( 'ss_podcasting_exclude_feed_' . $child_id, 'off' );
		$this->set_private( $parent_id );

		return array( $parent_id, $child_id );
	}

	private function public_feed_ids() {
		$query = $this->feed_handler()->get_feed_query(
			$this->slug( $this->public_series_id ),
			$this->feed_handler()->get_excluded_series( $this->public_series_id ),
			'published'
		);

		return wp_list_pluck( $query->posts, 'ID' );
	}

	private function create_episode( array $series_ids, $post_date = null ) {
		$args = array(
			'post_type'   => SSP_CPT_PODCAST,
			'post_status' => 'publish',
		);
		if ( $post_date ) {
			$args['post_date'] = $post_date;
		}
		$episode_id = self::factory()->post->create( $args );
		update_post_meta( $episode_id, 'audio_file', 'https://example.com/episode.mp3' );
		// Replaces any default series assigned on save_post.
		wp_set_object_terms( $episode_id, $series_ids, ssp_series_taxonomy() );

		return $episode_id;
	}

	private function default_feed_ids() {
		$feed_handler = $this->feed_handler();
		$query        = $feed_handler->get_feed_query(
			$this->slug( $this->default_series_id ),
			$feed_handler->get_excluded_series( $this->default_series_id ),
			'published'
		);

		return wp_list_pluck( $query->posts, 'ID' );
	}

	private function set_private( $series_id ) {
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $series_id, 'yes' );
	}

	private function slug( $term_id ) {
		return get_term( $term_id, ssp_series_taxonomy() )->slug;
	}

	private function feed_handler() {
		return $this->app_property( 'feed_handler' );
	}

	private function app_property( $name ) {
		$property = new \ReflectionProperty( 'SeriouslySimplePodcasting\Controllers\App_Controller', $name );
		$property->setAccessible( true );

		return $property->getValue( ssp_app() );
	}
}
