<?php

namespace Tests\WPUnit;

require_once __DIR__ . '/_membership-testcase.php';

/** Which episodes and links each podcast feed contains. */
class MembershipFeedsTest extends MembershipTestCase {
	private $default_series;
	private $open_series;
	private $member_series;
	private $feed_limit;
	private $older_template;

	protected function setUp(): void {
		parent::setUp();
		$this->default_series = $this->create_series();
		$this->open_series    = $this->create_series();
		$this->member_series  = $this->create_series();
		update_option( 'ss_podcasting_default_series', $this->default_series );
		update_option( 'ss_podcasting_exclude_feed_' . $this->open_series, 'off' );
		update_option( 'ss_podcasting_exclude_feed_' . $this->member_series, 'off' );
	}

	public function callers() {
		return array( array( 'member' ), array( 'editor' ) );
	}

	/**
	 * Open feeds may be cached, so members and editors get the same feed as visitors.
	 *
	 * @dataProvider callers
	 */
	public function test_open_feeds_leave_out_members_only_podcasts( $caller ) {
		$this->activate( 'pmpro', $this->member_series );
		$this->create_episode( 'member', $this->member_series );
		$this->create_episode( 'shared', array( $this->member_series, $this->open_series ) );
		$this->create_episode( 'open', $this->open_series );
		$this->create_episode( 'without-series', array() );
		$this->login( $caller );
		$this->assertSame( array( 'open', 'without-series' ), $this->sorted_titles( $this->default_series ) );
		$this->assertSame( array( 'open' ), $this->sorted_titles( $this->open_series ) );
	}

	/** @dataProvider integrations */
	public function test_open_feeds_leave_out_episodes_restricted_in_the_plugin( $integration ) {
		$this->activate( $integration, $this->member_series );
		$this->restrict_in_plugin( $this->create_episode( 'restricted', $this->open_series ) );
		$this->create_episode( 'open', $this->open_series );
		$this->login( 'member', array( 3 ) );
		$this->assertSame( array( 'open' ), $this->titles( $this->default_series ) );
		$this->assertSame( array( 'open' ), $this->titles( $this->open_series ) );
	}

	/** Each integration reports only its own restrictions, and a later one must not overrule an earlier one. */
	public function test_open_feed_keeps_the_restrictions_of_every_integration() {
		$this->activate( 'pmpro', $this->member_series );
		$this->activate( 'memberpress', $this->create_series() );
		$this->create_episode( 'shared', array( $this->member_series, $this->open_series ) );
		$GLOBALS['ssp_test_own_levels'][ $this->create_episode( 'restricted', $this->open_series ) ] = array( 3 );
		$this->create_episode( 'open', $this->open_series );
		$this->assertSame( array( 'open' ), $this->titles( $this->open_series ) );
	}

	/** Site-wide rules and site filters would empty public feeds. */
	public function test_open_feed_keeps_episodes_without_a_restriction_of_their_own() {
		$this->activate( 'memberpress', $this->member_series );
		$episode = $this->create_episode( 'site-wide', $this->open_series );
		$GLOBALS['ssp_test_mepr_rules'][ $episode ] = array( array( 'levels' => array( 3 ), 'type' => 'all' ) );
		$this->create_episode( 'password', $this->open_series, array( 'post_password' => 'example' ) );
		add_filter( 'ssp_feed_include_password_protected', '__return_true' );
		add_filter( 'ssp_can_access_episode', '__return_false', PHP_INT_MAX );
		$this->assertSame( array( 'Protected: password', 'site-wide' ), $this->sorted_titles( $this->open_series ) );
	}

	public function feed_limits() {
		return array(
			'filled past the restricted ones' => array( 3, 'ororrorro', array( 0, 2, 5 ) ),
			'more than one batch'             => array( 1, str_repeat( 'r', 51 ) . 'o', array( 51 ) ),
			'unlimited'                       => array( -1, 'roo', array( 1, 2 ) ),
			'only restricted ones'            => array( 3, 'rr', array() ),
		);
	}

	/**
	 * Episodes are given from newest to oldest: o is open, r is restricted.
	 *
	 * @dataProvider feed_limits
	 */
	public function test_open_feed_is_filled_up_to_its_limit( $limit, $episodes, $expected ) {
		$this->activate( 'pmpro', $this->member_series );
		foreach ( str_split( $episodes ) as $age => $type ) {
			$date    = gmdate( 'Y-m-d H:i:s', strtotime( '2020-06-01' ) - $age * DAY_IN_SECONDS );
			$episode = $this->create_episode( "episode-$age", $this->open_series, array( 'post_date' => $date ) );
			if ( 'r' === $type ) {
				$this->restrict_in_plugin( $episode );
			}
		}
		$this->feed_limit = $limit;
		add_filter( 'ssp_feed_number_of_posts', array( $this, 'get_feed_limit' ) );
		$titles = array();
		foreach ( $expected as $age ) {
			$titles[] = "episode-$age";
		}
		$this->assertSame( $titles, $this->titles( $this->open_series ) );
	}

	public function test_open_feed_is_filled_when_a_site_skips_the_newest_episode() {
		$this->activate( 'pmpro', $this->member_series );
		$this->create_episode( 'oldest', $this->open_series, array( 'post_date' => '2020-01-01 00:00:00' ) );
		$this->restrict_in_plugin( $this->create_episode( 'restricted', $this->open_series, array( 'post_date' => '2020-01-02 00:00:00' ) ) );
		$this->create_episode( 'newest', $this->open_series, array( 'post_date' => '2020-01-03 00:00:00' ) );
		$this->feed_limit = 1;
		add_filter( 'ssp_feed_number_of_posts', array( $this, 'get_feed_limit' ) );
		add_filter( 'ssp_episode_query_args', array( $this, 'skip_newest' ) );
		$this->assertSame( array( 'oldest' ), $this->titles( $this->open_series ) );
	}

	public function skip_newest( $args ) {
		$args['offset'] = 1;
		return $args;
	}

	public function get_feed_limit() {
		return $this->feed_limit;
	}

	public function test_members_feed_uses_direct_links_and_open_feed_the_passthrough() {
		$this->activate( 'pmpro', $this->member_series );
		$this->create_episode( 'member', $this->member_series );
		$open = $this->create_episode( 'open', $this->open_series );
		update_option( 'permalink_structure', '/%postname%/' );
		ssp_update_option( 'media_prefix', 'https://tracking.example/', $this->member_series );
		add_filter( 'ssp_series_passthrough_required', '__return_true' );
		add_filter( 'ssp_feed_item_enclosure', array( $this, 'mark_enclosure' ) );
		$this->login( 'member' );
		$feed = $this->feed( $this->member_series );
		$this->assertStringContainsString( 'https://tracking.example/media.castos.com/member.mp3?marked', $feed );
		$this->assertStringNotContainsString( '/podcast-download/', $feed );
		$this->assertStringContainsString( "/podcast-download/$open/", $this->feed( $this->open_series ) );
	}

	/** Theme templates copied before 3.6.1 call fetch_feed_item() without the series ID. */
	public function test_older_feed_template_follows_the_rules_of_its_own_podcast() {
		$this->activate( 'lifterlms', $this->member_series );
		$this->restrict_in_plugin( $this->create_episode( 'restricted', $this->member_series ) );
		update_option( 'permalink_structure', '/%postname%/' );
		add_filter( 'ssp_series_passthrough_required', '__return_true' );
		$template             = file_get_contents( dirname( __DIR__, 2 ) . '/templates/feed-podcast.php' );
		$this->older_template = get_temp_dir() . uniqid( 'ssp-feed-' ) . '.php';
		file_put_contents( $this->older_template, str_replace( '$qry, $args, $series_id )', '$qry, $args )', $template, $replaced ) );
		$this->assertSame( 1, $replaced );
		add_filter( 'ssp_feed_template_file', array( $this, 'get_older_template' ) );
		$this->login( 'member', array( 2, 3 ) );
		$feed = $this->feed( $this->member_series );
		unlink( $this->older_template );
		$this->assertStringContainsString( 'https://media.castos.com/restricted.mp3', $feed );
		$this->assertStringNotContainsString( '/podcast-download/', $feed );
	}

	public function get_older_template() {
		return $this->older_template;
	}

	public function mark_enclosure( $url ) {
		return $url . '?marked';
	}

	public function shared_episode_cases() {
		return array( array( 'pmpro', true ), array( 'lifterlms', false ) );
	}

	/** @dataProvider shared_episode_cases */
	public function test_members_feed_applies_the_rule_for_several_podcasts( $integration, $is_listed ) {
		$this->activate( $integration, $this->member_series );
		$second = $this->create_series();
		$this->require_level( $integration, $second, 3 );
		$this->create_episode( 'member', $this->member_series );
		$this->create_episode( 'shared', array( $this->member_series, $second ) );
		$this->login( 'member' );
		$this->assertSame( $is_listed ? array( 'member', 'shared' ) : array( 'member' ), $this->sorted_titles( $this->member_series ) );
	}

	public function test_members_feed_keeps_an_episode_with_its_own_restriction() {
		$this->activate( 'lifterlms', $this->member_series );
		$this->restrict_in_plugin( $this->create_episode( 'restricted', $this->member_series ) );
		$this->login( 'member', array( 2, 3 ) );
		$this->assertSame( array( 'restricted' ), $this->titles( $this->member_series ) );
	}

	public function test_members_feed_leaves_out_an_episode_the_member_may_not_open_yet() {
		$this->activate( 'woocommerce', $this->member_series );
		$this->create_episode( 'member', $this->member_series );
		$delayed = $this->create_episode( 'delayed', $this->member_series );
		$GLOBALS['ssp_test_denied_caps']['wc_memberships_view_delayed_post_content'] = array( $delayed );
		$this->login( 'member' );
		$this->assertSame( array( 'member' ), $this->titles( $this->member_series ) );
	}

	/** @dataProvider integrations */
	public function test_members_feed_is_refused_without_the_level( $integration ) {
		$this->activate( $integration, $this->member_series );
		$this->login( 'non-member' );
		$message = 'pmpro' === $integration
			? 'Membership required.'
			: 'This content is Private. To access this podcast, contact the site owner.';
		$this->assert_refused( $this->member_series, $message, $this->slug( $this->member_series ) );
	}

	public function test_default_feed_is_refused_without_a_slug() {
		$this->activate( 'pmpro', $this->default_series );
		$this->assert_refused( $this->default_series, 'Membership required.', '' );
	}

	public function test_requested_series_wins_over_the_slug() {
		$this->activate( 'pmpro', $this->member_series );
		$this->set_slug( $this->slug( $this->open_series ) );
		$this->expect_refusal( $this->member_series, 'Membership required.' );
		$this->app_property( 'feed_controller' )->get_podcast_feed( $this->member_series );
	}

	public function open_feed_requests() {
		return array( 'member' => array( 'member' ), 'unknown slug' => array( 'unknown' ), 'other series' => array( 'other' ) );
	}

	/** @dataProvider open_feed_requests */
	public function test_feed_is_not_refused( $request ) {
		$this->activate( 'pmpro', $this->member_series );
		$this->login( 'member' === $request ? 'member' : 'visitor' );
		$this->set_slug( 'unknown' === $request ? 'unknown-slug' : $this->slug( $this->member_series ) );
		add_filter( 'ssp_feed_no_access_args', array( $this, 'stop_at_refusal' ), 10, 2 );
		do_action( 'ssp_before_feed', 'other' === $request ? $this->open_series : null );
		$this->addToAssertionCount( 1 );
	}

	private function assert_refused( $series, $message, $slug ) {
		$this->set_slug( $slug );
		$this->expect_refusal( $series, $message );
		do_action( 'ssp_before_feed', null );
	}

	private function expect_refusal( $series, $message ) {
		add_filter( 'ssp_feed_no_access_args', array( $this, 'stop_at_refusal' ), 10, 2 );
		$this->expectExceptionMessage( "$series: $message" );
	}

	/** Rendering the refusal ends the process, so stop right before it. */
	public function stop_at_refusal( $args, $series_id ) {
		throw new \RuntimeException( "$series_id: {$args['description']}" );
	}

	private function titles( $series ) {
		$titles = array();
		foreach ( ( new \SimpleXMLElement( $this->feed( $series ) ) )->channel->item as $item ) {
			$titles[] = (string) $item->title;
		}
		return $titles;
	}

	private function sorted_titles( $series ) {
		$titles = $this->titles( $series );
		sort( $titles );
		return $titles;
	}

	private function feed( $series ) {
		global $wp_query;
		$this->set_slug( $this->slug( $series ) );
		$wp_query->is_feed = true;
		$errors            = error_reporting();
		$feed              = $this->app_property( 'feed_controller' )->get_podcast_feed( $series );
		error_reporting( $errors );
		return $feed;
	}

	private function set_slug( $slug ) {
		$GLOBALS['wp_query']->query_vars['podcast_series'] = $slug;
	}

	private function slug( $series ) {
		return get_term( $series, ssp_series_taxonomy() )->slug;
	}
}
