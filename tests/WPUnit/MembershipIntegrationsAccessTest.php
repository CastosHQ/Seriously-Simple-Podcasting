<?php

namespace Tests\WPUnit;

require_once __DIR__ . '/_membership-testcase.php';

/** The rules of each integration, as ssp_can_access_episode() applies them. */
class MembershipIntegrationsAccessTest extends MembershipTestCase {
	private $series;
	private $open_series;
	private $episode;
	private $open_episode;

	protected function setUp(): void {
		parent::setUp();
		$this->series       = $this->create_series();
		$this->open_series  = $this->create_series();
		$this->episode      = $this->create_episode( 'member-episode', $this->series );
		$this->open_episode = $this->create_episode( 'open-episode', $this->open_series );
	}

	/** @dataProvider integrations */
	public function test_series_level_is_required( $integration ) {
		$this->activate( $integration, $this->series );
		$this->assert_callers( $this->episode, 2 );
		$this->login( 'visitor' );
		$this->assertTrue( ssp_can_access_episode( $this->open_episode ) );
	}

	/** @dataProvider integrations */
	public function test_several_series_follow_the_integration_rule( $integration ) {
		$this->activate( $integration, $this->series );
		$second = $this->create_series();
		$this->require_level( $integration, $second, 3 );
		wp_set_object_terms( $this->episode, array( $this->series, $second, $this->open_series ), ssp_series_taxonomy() );
		$any_is_enough = in_array( $integration, array( 'pmpro', 'woocommerce' ), true );
		$this->assert_levels( $this->episode, false, array() );
		$this->assert_levels( $this->episode, $any_is_enough, array( 2 ), array( 3 ) );
		$this->assert_levels( $this->episode, true, array( 2, 3 ) );
	}

	public function test_lifterlms_requires_every_course_of_a_series() {
		$this->activate( 'lifterlms', $this->series );
		update_option( 'ss_podcasting_series_' . $this->series . '_lifterlms_courses', array( 'course_2', 'course_3' ) );
		$this->assert_levels( $this->episode, false, array( 2 ), array( 3 ) );
		$this->assert_levels( $this->episode, true, array( 2, 3 ) );
	}

	public function test_earlier_refusal_is_preserved() {
		$this->activate( 'memberpress', $this->series );
		add_filter( 'ssp_can_access_episode', '__return_false', 1 );
		$this->login( 'member' );
		$this->assertFalse( ssp_can_access_episode( $this->episode ) );
	}

	/** @dataProvider integrations */
	public function test_admin_request_checks_access_without_page_and_feed_hooks( $integration ) {
		set_current_screen( 'edit-' . SSP_CPT_PODCAST );
		// AjaxHandlerTest defines DOING_AJAX for the rest of the run.
		add_filter( 'wp_doing_ajax', '__return_false' );
		$this->activate( $integration, $this->series );
		$this->login( 'member', array() );
		$this->assertFalse( ssp_can_access_episode( $this->episode ) );
		$this->set_levels( array( 2 ) );
		$this->assertTrue( ssp_can_access_episode( $this->episode ) );
		$page_hooks = array(
			'pmpro'       => array( 'ssp_show_media_player_in_content', 'filter_media_player' ),
			'memberpress' => array( 'mepr-last-chance-to-block-content', 'protect_content' ),
			'lifterlms'   => array( 'template_include', 'protect_content' ),
			'woocommerce' => array( 'ssp_show_excerpt_player', 'hide_player_from_excerpt' ),
		);
		list( $hook, $method ) = $page_hooks[ $integration ];
		$this->assertFalse( has_filter( $hook, array( $this->integrator, $method ) ) );
		$this->assertFalse( has_action( 'ssp_before_feed', array( $this->integrator, 'protect_feed_access' ) ) );

		// Last, so that this instance can't answer the access checks above.
		set_current_screen( 'front' );
		$this->activate( $integration, $this->series );
		$this->assertNotFalse( has_filter( $hook, array( $this->integrator, $method ) ) );
		$this->assertNotFalse( has_action( 'ssp_before_feed', array( $this->integrator, 'protect_feed_access' ) ) );
	}

	public function own_restriction_integrations() {
		return array_diff_key( $this->integrations(), array( 'woocommerce' => true ) );
	}

	/** @dataProvider own_restriction_integrations */
	public function test_restriction_set_in_the_plugin_is_required( $integration ) {
		$this->activate( $integration, $this->series );
		$this->restrict_in_plugin( $this->open_episode, array( 3, 4 ) );
		$this->assert_callers( $this->open_episode, 3 );
		$this->assert_levels( $this->open_episode, true, array( 4 ) );
	}

	/** @dataProvider own_restriction_integrations */
	public function test_series_level_does_not_replace_the_plugin_restriction( $integration ) {
		$this->activate( $integration, $this->series );
		$this->restrict_in_plugin( $this->episode );
		$this->assert_levels( $this->episode, false, array(), array( 2 ) );
		// Paid Memberships Pro accepts any level of the episode or its series.
		$this->assert_levels( $this->episode, 'pmpro' === $integration, array( 3 ) );
		$this->assert_levels( $this->episode, true, array( 2, 3 ) );
	}

	public function test_memberpress_rules_count_drip_expiry_and_scope() {
		$this->activate( 'memberpress', $this->series );
		$rules = array(
			'undripped' => array( array( 'levels' => array( 3 ), 'undripped' => true ) ),
			'expired'   => array( array( 'levels' => array( 3 ), 'expired' => true ) ),
		);
		foreach ( $rules as $rule ) {
			$GLOBALS['ssp_test_mepr_rules'][ $this->open_episode ] = $rule;
			$this->assert_levels( $this->open_episode, false, array( 3 ) );
			$GLOBALS['ssp_test_mepr_rules'][ $this->open_episode ][] = array( 'levels' => array( 4 ) );
			$this->assert_levels( $this->open_episode, true, array( 3, 4 ) );
		}
		$GLOBALS['ssp_test_mepr_rules'][ $this->open_episode ] = array( array( 'levels' => array( 3 ), 'type' => 'all' ) );
		$this->assert_levels( $this->open_episode, true, array() );
	}

	public function woocommerce_caps() {
		return array(
			array( 'wc_memberships_view_restricted_post_content' ),
			array( 'wc_memberships_view_delayed_post_content' ),
		);
	}

	/** @dataProvider woocommerce_caps */
	public function test_woocommerce_page_permission_is_required( $cap ) {
		$this->activate( 'woocommerce', $this->series );
		$this->assert_levels( $this->episode, true, array( 2 ) );
		$GLOBALS['ssp_test_denied_caps'][ $cap ] = array( $this->episode );
		$this->assert_levels( $this->episode, false, array( 2 ) );
	}

	public function test_pmpro_opt_out_keeps_the_plugin_restriction() {
		$this->activate( 'pmpro', $this->series );
		add_filter( 'ssp_pmpro_protect_private_episodes', '__return_false' );
		$this->assertTrue( ssp_can_access_episode( $this->episode ) );
		$this->restrict_in_plugin( $this->episode );
		$this->assertFalse( ssp_can_access_episode( $this->episode ) );
	}

	/** With ?author=<episode ID>, the main query finds a user that has the episode's ID. */
	public function test_pmpro_ignores_a_queried_user_with_the_episode_id() {
		global $wp_query;
		$this->activate( 'pmpro', $this->series );
		$wp_query->queried_object     = new \WP_User();
		$wp_query->queried_object->ID = $this->episode;
		$wp_query->queried_object_id  = $this->episode;
		$this->assertSame( 403, $this->request_file( $this->episode ) );
		$this->login( 'member' );
		$this->assertSame( $this->audio_url( 'member-episode' ), $this->request_file( $this->episode ) );
	}

	private function assert_callers( $episode, $level ) {
		foreach ( array( 'visitor' => false, 'non-member' => false, 'member' => true, 'editor' => true ) as $caller => $expected ) {
			$this->login( $caller, array( $level ) );
			$this->assertSame( $expected, ssp_can_access_episode( $episode ), $caller );
		}
	}

	/** Checks the access of a logged-in user for each set of levels. */
	private function assert_levels( $episode, $expected, ...$sets ) {
		$this->login( 'non-member' );
		foreach ( $sets as $levels ) {
			$this->set_levels( $levels );
			$this->assertSame( $expected, ssp_can_access_episode( $episode ), wp_json_encode( $levels ) );
		}
	}
}
