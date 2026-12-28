<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Helpers\Episode_Membership_Query;

require_once __DIR__ . '/_membership-testcase.php';

/** REST lists and their totals agree with ssp_can_access_episode(). */
class MembershipRestListsTest extends MembershipTestCase {
	private $series;
	private $open_series;
	private $episodes;
	private $sql = array();

	protected function setUp(): void {
		parent::setUp();
		update_option( 'ss_podcasting_use_post_types', array( 'post' ) );
		$this->series      = $this->create_series();
		$this->open_series = $this->create_series();
		$this->episodes    = array(
			'member' => $this->create_episode( 'member', array( $this->series, $this->open_series ) ),
			'open'   => $this->create_episode( 'open', $this->open_series ),
			'child'  => $this->create_episode( 'child', $this->create_series( array( 'parent' => $this->series ) ) ),
			'none'   => $this->create_episode( 'none', array() ),
		);
	}

	public function callers() {
		return array(
			array( 'ssp', 'visitor' ),
			array( 'ssp', 'non-member' ),
			array( 'ssp', 'member' ),
			array( 'ssp', 'editor' ),
			array( 'ssp', 'castos' ),
			array( 'ssp', 'invalid signature' ),
			array( 'series', 'visitor' ),
			array( 'series', 'castos' ),
			array( 'podcast', 'visitor' ),
			array( 'podcast', 'castos' ),
		);
	}

	/** @dataProvider callers */
	public function test_list_and_totals_match_the_access_check( $route, $caller ) {
		$this->activate_pmpro();
		$signature = in_array( $caller, array( 'castos', 'invalid signature' ), true ) ? $caller : '';
		$this->login( $signature ? 'visitor' : $caller );
		$expected = 'series' === $route ? array( 'open' ) : array( 'open', 'child', 'none' );
		if ( in_array( $caller, array( 'member', 'editor', 'castos' ), true ) ) {
			$expected[] = 'member';
		}
		$request = $this->request( $route, array( 'per_page' => 1 ), $signature );
		foreach ( $this->episodes as $name => $episode ) {
			if ( 'series' !== $route || in_array( $name, array( 'member', 'open' ), true ) ) {
				$this->assertSame( in_array( $name, $expected, true ), ssp_can_access_episode( $episode, $request ), $name );
			}
		}
		$seen = array();
		foreach ( array_keys( $expected ) as $index ) {
			$params   = array( 'per_page' => 1, 'page' => $index + 1, 'orderby' => 'id' );
			$response = rest_do_request( $this->request( $route, $params, $signature ) );
			$this->assertSame( count( $expected ), (int) $response->get_headers()['X-WP-Total'] );
			$this->assertSame( count( $expected ), (int) $response->get_headers()['X-WP-TotalPages'] );
			$seen[] = array_search( $response->get_data()[0]['id'], $this->episodes, true );
		}
		$this->assertEqualsCanonicalizing( $expected, $seen );
	}

	/** @dataProvider integrations */
	public function test_several_series_follow_the_integration_rule( $integration ) {
		$this->activate( $integration, $this->series );
		$second = $this->create_series();
		$this->require_level( $integration, $second, 3 );
		wp_set_object_terms( $this->episodes['member'], array( $this->series, $second ), ssp_series_taxonomy() );
		$this->login( 'member' );
		$any_is_enough = in_array( $integration, array( 'pmpro', 'woocommerce' ), true );
		$this->assert_list( $any_is_enough ? array( 'member', 'open', 'child', 'none' ) : array( 'open', 'child', 'none' ) );
		$this->set_levels( array( 2, 3 ) );
		$this->assert_list( array( 'member', 'open', 'child', 'none' ) );
	}

	public function test_every_active_integration_is_applied() {
		$this->activate_pmpro();
		$this->activate( 'memberpress', $this->open_series );
		$this->assert_list( array( 'child', 'none' ) );
	}

	public function test_parameters_do_not_bring_the_episode_back() {
		$this->activate_pmpro();
		$this->assert_list( array(), array( 'include' => array( $this->episodes['member'] ) ) );
		$this->assert_list( array(), array( 'search' => 'member' ) );
		$this->assert_list( array(), array( 'series' => array( $this->series ) ) );
		$this->assert_list( array( 'child', 'none' ), array( 'orderby' => 'id', 'order' => 'asc', 'offset' => 1 ), 3 );
	}

	/** Polylang limits term queries to the language in ?lang=. */
	public function test_hidden_series_stays_restricted() {
		$this->activate_pmpro();
		add_filter( 'get_terms', array( $this, 'hide_series' ), 10, 3 );
		$this->assert_list( array( 'open', 'child', 'none' ) );
	}

	public function hide_series( $terms, $taxonomies, $args ) {
		return empty( $args['object_ids'] ) ? array() : $terms;
	}

	public function test_suppressed_filters_do_not_bring_the_episode_back() {
		$this->activate_pmpro();
		// Later than the default priority, so the membership condition has to run later still.
		add_filter( 'rest_episode_query', array( $this, 'suppress_filters' ), 20 );
		$this->assert_list( array( 'open', 'child', 'none' ) );
	}

	public function test_unknown_condition_key_returns_no_episodes() {
		$query = new \WP_Query(
			array(
				'post_type'                             => SSP_CPT_PODCAST,
				Episode_Membership_Query::CONDITION_ARG => 'unknown',
			)
		);
		$this->assertSame( array(), $query->posts );
	}

	public function suppress_filters( $args ) {
		$args['suppress_filters'] = true;
		return $args;
	}

	public function test_pmpro_opt_out_leaves_the_list_unfiltered() {
		$this->activate_pmpro();
		add_filter( 'ssp_pmpro_protect_private_episodes', '__return_false' );
		$this->assert_list( array( 'member', 'open', 'child', 'none' ) );
	}

	/** Core adds sticky posts to the first page with a query of its own. */
	public function test_sticky_post_stays_out() {
		$this->activate_pmpro();
		$sticky = $this->create_episode( 'sticky', $this->series, array( 'post_type' => 'post' ) );
		stick_post( $sticky );
		$this->create_episode( 'open post', $this->open_series, array( 'post_type' => 'post' ) );
		$response = rest_do_request( $this->request( 'posts', array( 'ignore_sticky' => false ) ) );
		$this->assertNotContains( $sticky, wp_list_pluck( $response->get_data(), 'id' ) );
	}

	public function statuses() {
		return array( array( 'publish' ), array( 'draft' ), array( 'trash' ) );
	}

	/** @dataProvider statuses */
	public function test_author_sees_only_their_own_members_only_posts( $status ) {
		$this->activate_pmpro();
		$other = $this->create_episode( 'other', $this->series, array( 'post_type' => 'post' ) );
		$this->login( 'author' );
		$own = $this->create_episode( 'own', $this->series, array( 'post_type' => 'post', 'post_author' => get_current_user_id() ) );
		foreach ( array( $own, $other ) as $post ) {
			if ( 'trash' === $status ) {
				wp_trash_post( $post );
			} else {
				wp_update_post( array( 'ID' => $post, 'post_status' => $status ) );
			}
		}
		$response = rest_do_request( $this->request( 'posts', array( 'context' => 'edit', 'status' => $status, 'include' => array( $own, $other ) ) ) );
		$this->assertSame( array( $own ), wp_list_pluck( $response->get_data(), 'id' ) );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-Total'] );
	}

	public function test_query_is_unchanged_without_restricted_series() {
		add_filter( 'posts_request', array( $this, 'record_sql' ) );
		rest_do_request( $this->request( 'ssp' ) );
		$before    = $this->sql;
		$this->sql = array();
		$this->activate_pmpro();
		delete_option( 'ss_podcasting_series_' . $this->series . '_pmpro_levels' );
		rest_do_request( $this->request( 'ssp' ) );
		$this->assertNotEmpty( $before );
		$this->assertSame( $before, $this->sql );
	}

	public function record_sql( $sql ) {
		$this->sql[] = $sql;
		return $sql;
	}

	private function activate_pmpro() {
		$this->activate( 'pmpro', $this->series );
	}

	/** Compares names of listed episodes, and the total when it differs from their number. */
	private function assert_list( $expected, $params = array(), $total = null ) {
		$response = rest_do_request( $this->request( 'ssp', $params ) );
		$names    = array();
		foreach ( wp_list_pluck( $response->get_data(), 'id' ) as $id ) {
			$names[] = array_search( $id, $this->episodes, true );
		}
		$this->assertEqualsCanonicalizing( $expected, $names );
		$this->assertSame( $total ?? count( $expected ), (int) $response->get_headers()['X-WP-Total'] );
	}

	private function request( $route, $params = array(), $signature = '' ) {
		$paths   = array(
			'ssp'     => '/ssp/v1/episodes',
			'series'  => "/ssp/v1/podcasts/{$this->open_series}/episodes",
			'podcast' => '/wp/v2/' . SSP_CPT_PODCAST,
			'posts'   => '/wp/v2/posts',
		);
		$request = new \WP_REST_Request( 'GET', $paths[ $route ] );
		$request->set_query_params( $params );
		if ( $signature ) {
			$this->sign( $request, $params, 'castos' === $signature ? self::TOKEN : 'wrong-token' );
		}
		return $request;
	}

	private function sign( $request, $params, $token ) {
		update_option( 'ss_podcasting_podmotor_account_api_token', self::TOKEN );
		ksort( $params );
		$timestamp = time();
		$nonce     = bin2hex( random_bytes( 32 ) );
		$path      = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' ) . '/' . rest_get_url_prefix() . $request->get_route();
		$message   = implode( "\n", array( 'GET', $path, http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ), '[]', $timestamp, $nonce ) );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( '[]' );
		$request->set_header( 'X-Castos-Signature', hash_hmac( 'sha256', $message, $token ) );
		$request->set_header( 'X-Castos-Timestamp', $timestamp );
		$request->set_header( 'X-Castos-Nonce', $nonce );
	}
}
