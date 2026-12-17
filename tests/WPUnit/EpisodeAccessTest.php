<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Controllers\Settings_Controller;

/**
 * Verifies the shared episode access check and the media paths it gates:
 * the download route, REST link fields and meta, the audio player endpoint, playlist AJAX
 * items, and password-protected episodes in the SSP feed and core's series feed.
 */
class EpisodeAccessTest extends \Codeception\TestCase\WPTestCase {

	const TOKEN = 'secret-api-token';

	const PASSWORD = 'episode-password';

	const AUDIO = 'https://example.com/episode.mp3';

	const VIDEO = 'https://example.com/episode.mp4';

	/** @var int */
	private $series_id;

	/** @var int */
	private $default_series_id;

	/** @var array */
	private $server_backup;

	/** @var mixed */
	private $default_series_backup;

	/** @var mixed */
	private $default_podcast_private_backup;

	/** @var int */
	private $public_id;

	/** @var int */
	private $protected_id;

	protected function setUp(): void {
		parent::setUp();
		$this->server_backup                  = $_SERVER;
		$this->default_series_backup          = get_option( Settings_Controller::SETTINGS_BASE . 'default_series' );
		$this->default_podcast_private_backup = get_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private', false );
		update_option( 'ss_podcasting_podmotor_account_api_token', self::TOKEN );

		// The test teardown unregisters custom post types and taxonomies after each test.
		ssp_app()->get_service( 'cpt_podcast_handler' )->register_post_type();
		$this->app_property( 'series_controller' )->register_taxonomy();

		// Earlier tests may leave DOING_AJAX or a JSON request behind, which route wp_die() past the test handler.
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		add_filter( 'wp_die_json_handler', array( $this, 'get_wp_die_handler' ) );

		$this->default_series_id = self::factory()->term->create( array( 'taxonomy' => ssp_series_taxonomy() ) );
		$this->series_id         = self::factory()->term->create(
			array(
				'taxonomy' => ssp_series_taxonomy(),
				'name'     => 'Z private',
			)
		);
		update_option( Settings_Controller::SETTINGS_BASE . 'default_series', $this->default_series_id );
		$this->public_id = $this->create_episode( array( 'post_title' => 'Public episode' ) );
		$this->protected_id = $this->create_episode(
			array(
				'post_title'    => 'Protected episode',
				'post_password' => self::PASSWORD,
			)
		);
	}

	protected function tearDown(): void {
		// go_to() rewrites the request URI, which later feed tests read for the self link.
		$_SERVER = $this->server_backup;
		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ], $_COOKIE[ LOGGED_IN_COOKIE ] );
		$GLOBALS['wp_rest_auth_cookie'] = null;
		delete_option( 'ss_podcasting_podmotor_account_api_token' );
		delete_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $this->default_series_id );
		delete_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $this->series_id );
		if ( false === $this->default_podcast_private_backup ) {
			delete_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private' );
		} else {
			update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private', $this->default_podcast_private_backup );
		}
		update_option( Settings_Controller::SETTINGS_BASE . 'default_series', $this->default_series_backup );
		remove_all_filters( 'ssp_feed_include_password_protected' );
		remove_all_filters( 'ssp_can_access_episode' );
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		parent::tearDown();
	}

	/* Shared access check */

	public function test_anonymous_visitor_can_access_published_episode() {
		$this->assertTrue( ssp_can_access_episode( $this->public_id ) );
	}

	public function test_anonymous_visitor_cannot_access_private_default_podcast_episode() {
		$episode_id = $this->create_private_default_episode();

		$this->assertFalse( ssp_can_access_episode( $episode_id ) );
	}

	public function test_stale_plain_private_option_does_not_hide_default_series_episode() {
		delete_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $this->default_series_id );
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private', 'yes' );
		$episode_id = $this->create_episode(
			array( 'post_title' => 'Default series with stale private option' ),
			array( $this->default_series_id )
		);
		wp_set_current_user( 0 );

		$this->assertTrue( ssp_can_access_episode( $episode_id ) );
	}

	public function test_anonymous_visitor_cannot_access_legacy_seriesless_private_episode() {
		$episode_id = $this->create_legacy_private_seriesless_episode();

		$this->assertFalse( ssp_can_access_episode( $episode_id ) );
	}

	public function test_anonymous_visitor_cannot_access_episode_when_any_series_is_private() {
		$public_series_id = self::factory()->term->create(
			array(
				'taxonomy' => ssp_series_taxonomy(),
				'name'     => 'A public',
			)
		);
		$episode_id       = $this->create_episode(
			array( 'post_title' => 'Private series episode' ),
			array( $this->series_id, $public_series_id )
		);
		$this->set_private_podcast( $this->series_id );

		$this->assertFalse( ssp_can_access_episode( $episode_id ) );
	}

	public function test_anonymous_visitor_cannot_access_private_series_when_terms_filter_returns_term_id() {
		$episode_id   = $this->create_episode( array( 'post_title' => 'Filtered private series episode' ) );
		$series_id    = $this->series_id;
		$terms_filter = function () use ( $series_id ) {
			return array( $series_id );
		};

		$this->set_private_podcast( $series_id );
		wp_set_current_user( 0 );
		add_filter( 'wp_get_object_terms', $terms_filter );

		try {
			$this->assertFalse( ssp_can_access_episode( $episode_id ) );
		} finally {
			remove_filter( 'wp_get_object_terms', $terms_filter );
		}
	}

	public function test_membership_integration_override_keeps_private_series_episode_accessible() {
		$episode_id  = $this->create_private_series_episode();
		$option_name = Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $this->series_id;
		$filter      = function ( $value, $data ) use ( $option_name ) {
			if ( $option_name === $data['option'] ) {
				return 'no';
			}

			return $value;
		};

		$this->assertSame( 'yes', get_option( $option_name ) );
		add_filter( 'ssp_get_setting', $filter, 10, 2 );

		try {
			$this->assertTrue( ssp_can_access_episode( $episode_id ) );
		} finally {
			remove_filter( 'ssp_get_setting', $filter, 10 );
		}
	}

	public function test_anonymous_visitor_can_access_public_series_when_terms_filter_returns_term_id_without_warning() {
		$episode_id     = $this->create_episode( array( 'post_title' => 'Filtered public series episode' ) );
		$series_id      = $this->series_id;
		$terms_filter   = function () use ( $series_id ) {
			return array( $series_id );
		};
		$warnings       = array();
		$warning_handler = function ( $errno, $message ) use ( &$warnings ) {
			if ( E_WARNING === $errno || E_USER_WARNING === $errno ) {
				$warnings[] = $message;

				return true;
			}

			return false;
		};

		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $series_id, 'no' );
		wp_set_current_user( 0 );
		add_filter( 'wp_get_object_terms', $terms_filter );
		set_error_handler( $warning_handler );

		try {
			$access = ssp_can_access_episode( $episode_id );
		} finally {
			restore_error_handler();
			remove_filter( 'wp_get_object_terms', $terms_filter );
		}

		$this->assertTrue( $access );
		$this->assertSame( array(), $warnings );
	}

	public function test_editor_can_access_private_default_and_series_episodes() {
		$episode_ids = array(
			$this->create_private_default_episode(),
			$this->create_private_series_episode(),
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		foreach ( $episode_ids as $episode_id ) {
			$this->assertTrue( ssp_can_access_episode( $episode_id ) );
		}
	}

	public function test_castos_request_can_access_private_default_and_series_episodes() {
		$episode_ids = array(
			$this->create_private_default_episode(),
			$this->create_private_series_episode(),
		);
		$request = $this->castos_request( '/ssp/v1/episodes' );

		foreach ( $episode_ids as $episode_id ) {
			$this->assertTrue( ssp_can_access_episode( $episode_id, $request ) );
		}
	}

	public function test_public_default_podcast_episode_remains_accessible_to_anonymous_visitor() {
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $this->default_series_id, 'no' );
		$episode_id = $this->create_episode( array( 'post_title' => 'Public default episode' ), array( $this->default_series_id ) );

		$this->assertTrue( ssp_can_access_episode( $episode_id ) );
		$this->assertTrue( $this->check_file_access( $episode_id ) );

		$items = $this->rest_items( new \WP_REST_Request( 'GET', '/ssp/v1/episodes' ) );
		$this->assert_rest_item_is_visible( $items[ $episode_id ] );
	}

	public function test_anonymous_visitor_cannot_access_password_protected_episode() {
		$this->assertFalse( ssp_can_access_episode( $this->protected_id ) );
	}

	public function test_visitor_who_entered_the_password_can_access_episode() {
		$this->enter_password( self::PASSWORD );

		$this->assertTrue( ssp_can_access_episode( $this->protected_id ) );
	}

	public function test_wrong_password_cookie_does_not_grant_access() {
		$this->enter_password( 'wrong-password' );

		$this->assertFalse( ssp_can_access_episode( $this->protected_id ) );
	}

	public function test_unpublished_episodes_are_denied_to_other_users() {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$draft_id  = $this->create_episode( array( 'post_status' => 'draft', 'post_author' => $author_id ) );
		$private_id = $this->create_episode( array( 'post_status' => 'private', 'post_author' => $author_id ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );

		$this->assertFalse( ssp_can_access_episode( $draft_id ) );
		$this->assertFalse( ssp_can_access_episode( $private_id ) );
	}

	public function test_editor_can_access_password_protected_and_draft_episodes() {
		$draft_id = $this->create_episode( array( 'post_status' => 'draft' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertTrue( ssp_can_access_episode( $this->protected_id ) );
		$this->assertTrue( ssp_can_access_episode( $draft_id ) );
	}

	public function test_non_podcast_post_is_denied() {
		$post_id = self::factory()->post->create( array( 'post_type' => 'page' ) );

		$this->assertFalse( ssp_can_access_episode( $post_id ) );
	}

	public function test_castos_authenticated_request_can_access_password_protected_episode_repeatedly() {
		$request = $this->castos_request( '/ssp/v1/episodes' );

		$this->assertTrue( ssp_can_access_episode( $this->protected_id, $request ) );
		$this->assertTrue( ssp_can_access_episode( $this->protected_id, $request ) );
	}

	public function test_castos_authentication_is_not_shared_with_a_replayed_request() {
		$request = $this->castos_request( '/ssp/v1/episodes' );
		$replay  = new \WP_REST_Request( 'GET', '/ssp/v1/episodes' );
		foreach ( $request->get_headers() as $name => $values ) {
			$replay->set_header( $name, $values );
		}
		$replay->set_body( $request->get_body() );

		$this->assertTrue( ssp_can_access_episode( $this->protected_id, $request ) );
		$this->assertFalse( ssp_can_access_episode( $this->protected_id, $replay ) );
	}

	public function test_access_filter_can_deny_access() {
		add_filter( 'ssp_can_access_episode', '__return_false' );

		$this->assertFalse( ssp_can_access_episode( $this->public_id ) );
	}

	public function test_private_podcast_refusal_happens_before_access_filter() {
		$episode_id  = $this->create_private_series_episode();
		$filter_used = false;

		add_filter(
			'ssp_can_access_episode',
			function ( $access ) use ( &$filter_used ) {
				$filter_used = true;

				return $access;
			}
		);

		$this->assertFalse( ssp_can_access_episode( $episode_id ) );
		$this->assertFalse( $filter_used, 'Private podcast access must be refused before the access filter runs.' );
	}

	/* Download route */

	public function test_download_route_refuses_password_protected_episode() {
		$this->expectException( \WPDieException::class );
		$this->expectExceptionCode( 403 );

		$this->check_file_access( $this->protected_id );
	}

	public function test_download_route_serves_published_episode() {
		$this->assertTrue( $this->check_file_access( $this->public_id ) );
	}

	public function test_download_route_refuses_private_series_episode() {
		$episode_id = $this->create_private_series_episode();

		$this->expectException( \WPDieException::class );
		$this->expectExceptionCode( 403 );

		$this->check_file_access( $episode_id );
	}

	public function test_editor_can_download_private_series_episode() {
		$episode_id = $this->create_private_series_episode();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertTrue( $this->check_file_access( $episode_id ) );
	}

	public function test_download_route_serves_password_protected_episode_after_password_entry() {
		$this->enter_password( self::PASSWORD );

		$this->assertTrue( $this->check_file_access( $this->protected_id ) );
	}

	public function test_download_route_serves_password_protected_episode_restored_to_its_feed() {
		$this->restore_password_protected_in( $this->series_id );

		$this->assertTrue( $this->check_file_access( $this->protected_id ) );
	}

	public function test_download_route_refuses_episode_when_another_series_feed_is_restored() {
		$other_series_id = self::factory()->term->create( array( 'taxonomy' => ssp_series_taxonomy() ) );
		add_filter(
			'ssp_feed_include_password_protected',
			function ( $include, $series_id ) use ( $other_series_id ) {
				return $series_id === $other_series_id;
			},
			10,
			2
		);

		$this->expectException( \WPDieException::class );
		$this->expectExceptionCode( 403 );

		$this->check_file_access( $this->protected_id );
	}

	public function test_download_route_serves_episode_when_the_default_feed_is_restored() {
		$default_series_id = self::factory()->term->create( array( 'taxonomy' => ssp_series_taxonomy() ) );
		update_option( Settings_Controller::SETTINGS_BASE . 'default_series', $default_series_id );
		$this->restore_password_protected_in( $default_series_id );

		$this->assertTrue( $this->check_file_access( $this->protected_id ) );
	}

	public function test_download_route_refuses_unpublished_password_protected_episode_restored_to_its_feed() {
		$draft_id = $this->create_episode(
			array(
				'post_status'   => 'draft',
				'post_password' => self::PASSWORD,
			)
		);
		$this->restore_password_protected_in( $this->series_id );

		$this->expectException( \WPDieException::class );
		$this->expectExceptionCode( 403 );

		$this->check_file_access( $draft_id );
	}

	public function test_download_route_refuses_restored_episode_when_the_access_filter_denies_it() {
		$this->restore_password_protected_in( $this->series_id );
		add_filter( 'ssp_can_access_episode', '__return_false' );

		$this->expectException( \WPDieException::class );
		$this->expectExceptionCode( 403 );

		$this->check_file_access( $this->protected_id );
	}

	public function test_download_route_refuses_draft_episode_to_contributor() {
		$draft_id = $this->create_episode( array( 'post_status' => 'draft' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );

		$this->expectException( \WPDieException::class );
		$this->expectExceptionCode( 403 );

		$this->check_file_access( $draft_id );
	}

	/* Media player */

	public function test_media_player_hides_private_video_episode_from_anonymous_visitor() {
		wp_set_current_user( 0 );
		$episode_id = $this->create_video_episode();
		$this->set_private_podcast( $this->series_id );

		$player = $this->load_video_player( $episode_id );

		$this->assertSame( '', $player );
		$this->assertStringNotContainsString( '<video', $player );
		$this->assertStringNotContainsString( self::VIDEO, $player );
	}

	public function test_media_player_hides_password_protected_video_episode_from_anonymous_visitor() {
		wp_set_current_user( 0 );
		$episode_id = $this->create_video_episode( array( 'post_password' => self::PASSWORD ) );

		$player = $this->load_video_player( $episode_id );

		$this->assertSame( '', $player );
		$this->assertStringNotContainsString( '<video', $player );
		$this->assertStringNotContainsString( self::VIDEO, $player );
	}

	public function test_editor_can_load_private_video_player() {
		$episode_id = $this->create_video_episode();
		$this->set_private_podcast( $this->series_id );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$player = $this->load_video_player( $episode_id );

		$this->assertStringContainsString( '<video', $player );
		$this->assertStringContainsString( self::VIDEO, $player );
	}

	public function test_public_video_episode_keeps_its_video_player() {
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $this->series_id, 'no' );
		wp_set_current_user( 0 );
		$episode_id = $this->create_video_episode();

		$player = $this->load_video_player( $episode_id );

		$this->assertStringContainsString( '<video', $player );
		$this->assertStringContainsString( self::VIDEO, $player );
	}

	/* REST */

	public function test_rest_listing_hides_media_of_password_protected_episode_from_anonymous_visitor() {
		$items = $this->rest_items( new \WP_REST_Request( 'GET', '/ssp/v1/episodes' ) );

		$this->assertArrayHasKey( $this->protected_id, $items, 'Title and permalink stay listed.' );
		$protected = $items[ $this->protected_id ];
		$this->assertEmpty( $protected['download_link'] );
		$this->assertEmpty( $protected['player_link'] );
		$this->assertEmpty( $protected['audio_player'] );
		$this->assertArrayNotHasKey( 'meta', $protected );
		$this->assertNotEmpty( $protected['link'] );

		$public = $items[ $this->public_id ];
		$this->assertNotEmpty( $public['download_link'] );
		$this->assertNotEmpty( $public['player_link'] );
		$this->assertSame( self::AUDIO, $public['meta']['audio_file'] );
	}

	public function test_rest_listing_keeps_media_for_castos_authenticated_request() {
		$items = $this->rest_items( $this->castos_request( '/ssp/v1/episodes' ) );

		$protected = $items[ $this->protected_id ];
		$this->assertNotEmpty( $protected['download_link'] );
		$this->assertNotEmpty( $protected['player_link'] );
		$this->assertSame( self::AUDIO, $protected['meta']['audio_file'] );
	}

	public function test_rest_listing_hides_private_series_links_and_meta_for_anonymous_visitor() {
		$episode_id = $this->create_private_series_episode();
		$items      = $this->rest_items( new \WP_REST_Request( 'GET', '/ssp/v1/episodes' ) );

		$this->assert_rest_item_is_hidden( $items[ $episode_id ] );
	}

	public function test_rest_listing_keeps_private_series_media_for_editor() {
		$episode_id = $this->create_private_series_episode();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$items = $this->rest_items( new \WP_REST_Request( 'GET', '/ssp/v1/episodes' ) );

		$this->assert_rest_item_is_visible( $items[ $episode_id ] );
	}

	public function test_rest_listing_keeps_private_series_media_for_castos() {
		$episode_id = $this->create_private_series_episode();
		$items      = $this->rest_items( $this->castos_request( '/ssp/v1/episodes' ) );

		$this->assert_rest_item_is_visible( $items[ $episode_id ] );
	}

	public function test_rest_listing_keeps_meta_of_private_podcast_for_castos_authenticated_request() {
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $this->series_id, 'yes' );

		$anonymous = $this->rest_items( new \WP_REST_Request( 'GET', '/ssp/v1/episodes' ) );
		$castos    = $this->rest_items( $this->castos_request( '/ssp/v1/episodes' ) );

		$this->assertArrayNotHasKey( 'meta', $anonymous[ $this->public_id ] );
		$this->assertSame( self::AUDIO, $castos[ $this->public_id ]['meta']['audio_file'] );
	}

	public function test_rest_listing_keeps_media_of_password_protected_episode_for_editor() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$items = $this->rest_items( new \WP_REST_Request( 'GET', '/ssp/v1/episodes' ) );

		$protected = $items[ $this->protected_id ];
		$this->assertNotEmpty( $protected['download_link'] );
		$this->assertNotEmpty( $protected['player_link'] );
		$this->assertSame( self::AUDIO, $protected['meta']['audio_file'] );
	}

	public function test_core_rest_route_hides_meta_of_password_protected_episode() {
		$response = rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/' . SSP_CPT_PODCAST . '/' . $this->protected_id ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'meta', $response->get_data() );
		$this->assertEmpty( $response->get_data()['download_link'] );
	}

	public function test_audio_player_endpoint_refuses_password_protected_episode() {
		$response = rest_do_request( $this->audio_player_request( (string) $this->protected_id ) );

		$this->assertSame( 401, $response->get_status() );
	}

	public function test_audio_player_endpoint_serves_password_protected_episode_to_castos() {
		$response = rest_do_request( $this->castos_request( '/ssp/v1/audio_player', array( 'ssp_podcast_id' => (string) $this->protected_id ) ) );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_audio_player_endpoint_serves_published_episode() {
		$response = rest_do_request( $this->audio_player_request( (string) $this->public_id ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * @dataProvider invalid_podcast_id_provider
	 */
	public function test_audio_player_endpoint_rejects_invalid_podcast_id( $podcast_id ) {
		$response = rest_do_request( $this->audio_player_request( $podcast_id ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_episode_id', $response->as_error()->get_error_code() );
	}

	public function test_audio_player_endpoint_returns_integer_id_for_string_podcast_id() {
		$response = rest_do_request( $this->audio_player_request( (string) $this->public_id ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $this->public_id, $response->get_data()['id'] );
	}

	public function test_audio_player_endpoint_uses_episode_id_from_query_string() {
		$request = $this->audio_player_request( (string) $this->public_id );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'ssp_podcast_id' => (string) $this->protected_id ) ) );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $this->public_id, $response->get_data()['id'] );
	}

	/* Login cookie without a REST nonce */

	public function test_rest_listing_hides_private_media_from_login_cookie_without_nonce() {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$first  = $this->create_private_series_episode();
		$second = $this->create_private_series_episode();
		$this->arrive_with_login_cookie_without_nonce( $editor );

		$items = $this->rest_items( new \WP_REST_Request( 'GET', '/ssp/v1/episodes' ) );

		// Two episodes: a user restored while preparing the first item would stay for the second.
		$this->assert_rest_item_is_hidden( $items[ $first ] );
		$this->assert_rest_item_is_hidden( $items[ $second ] );
		$this->assertSame( 0, get_current_user_id() );
	}

	public function test_rest_listing_keeps_private_media_for_editor_with_nonce() {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$first  = $this->create_private_series_episode();
		$second = $this->create_private_series_episode();
		wp_set_current_user( $editor );

		$items = $this->rest_items( $this->with_rest_nonce( new \WP_REST_Request( 'GET', '/ssp/v1/episodes' ) ) );

		$this->assert_rest_item_is_visible( $items[ $first ] );
		$this->assert_rest_item_is_visible( $items[ $second ] );
	}

	public function test_audio_player_endpoint_refuses_login_cookie_without_nonce() {
		$editor     = self::factory()->user->create( array( 'role' => 'editor' ) );
		$private_id = $this->create_private_series_episode();
		$draft_id   = $this->create_episode( array( 'post_status' => 'draft' ) );
		$this->arrive_with_login_cookie_without_nonce( $editor );

		$this->assertSame( 401, rest_do_request( $this->audio_player_request( (string) $private_id ) )->get_status() );
		$this->assertSame( 401, rest_do_request( $this->audio_player_request( (string) $draft_id ) )->get_status() );
	}

	public function test_audio_player_endpoint_serves_editor_with_nonce() {
		$editor     = self::factory()->user->create( array( 'role' => 'editor' ) );
		$private_id = $this->create_private_series_episode();
		$draft_id   = $this->create_episode( array( 'post_status' => 'draft' ) );
		wp_set_current_user( $editor );

		foreach ( array( $private_id, $draft_id ) as $episode_id ) {
			$response = rest_do_request( $this->with_rest_nonce( $this->audio_player_request( (string) $episode_id ) ) );

			$this->assertSame( 200, $response->get_status() );
			$this->assertNotEmpty( $response->get_data()['audio_player'] );
		}
	}

	public function invalid_podcast_id_provider() {
		return array(
			'zero'             => array( '0' ),
			'negative'         => array( '-5' ),
			'trailing letters' => array( '12abc' ),
			'missing'          => array( null ),
			'empty string'     => array( '' ),
			'array'            => array( array( '1' ) ),
		);
	}

	public function test_private_default_and_series_episodes_show_private_content_message() {
		$episode_ids = array(
			$this->create_private_default_episode(),
			$this->create_private_series_episode(),
		);
		$message = __( 'This content is Private. To access this podcast, contact the site owner.', 'seriously-simple-podcasting' );

		$post_was_set = array_key_exists( 'post', $GLOBALS );
		$original_post = $post_was_set ? $GLOBALS['post'] : null;

		try {
			foreach ( $episode_ids as $episode_id ) {
				$GLOBALS['post'] = get_post( $episode_id );
				$this->assertSame( $message, ssp_frontend_controller()->show_private_content_message( 'Episode content' ) );
			}
			update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $this->series_id, 'no' );
			$GLOBALS['post'] = get_post( $this->public_id );
			$this->assertSame( 'Episode content', ssp_frontend_controller()->show_private_content_message( 'Episode content' ) );
		} finally {
			if ( $post_was_set ) {
				$GLOBALS['post'] = $original_post;
			} else {
				unset( $GLOBALS['post'] );
			}
		}
	}

	/* Playlist AJAX */

	public function test_playlist_items_omit_media_and_excerpt_of_password_protected_episode() {
		$items = $this->playlist_items( array( get_post( $this->public_id ), get_post( $this->protected_id ) ) );

		$this->assertCount( 2, $items );
		$this->assertNotEmpty( $items[0]['audio_file'] );
		$this->assertSame( '', $items[1]['audio_file'] );
		$this->assertSame( '', $items[1]['excerpt'] );
		$this->assertSame( 'Protected episode', $items[1]['title'] );
	}

	public function test_playlist_items_keep_media_and_excerpt_after_password_entry() {
		$this->enter_password( self::PASSWORD );

		$items = $this->playlist_items( array( get_post( $this->protected_id ), get_post( $this->public_id ) ) );

		$this->assertCount( 2, $items );
		$this->assertSame( self::AUDIO, $items[0]['audio_file'] );
		$this->assertStringContainsString( 'Episode excerpt', $items[0]['excerpt'] );
	}

	/* Feeds */

	public function test_ssp_feed_excludes_password_protected_episode() {
		$ids = $this->ssp_feed_ids();

		$this->assertContains( $this->public_id, $ids );
		$this->assertNotContains( $this->protected_id, $ids );
	}

	public function test_restore_filter_returns_password_protected_episode_to_ssp_feed() {
		$this->restore_password_protected_in( $this->series_id );

		$this->assertContains( $this->protected_id, $this->ssp_feed_ids() );
	}

	public function test_core_series_feed_excludes_password_protected_episode() {
		$ids = $this->core_series_feed_ids();

		$this->assertContains( $this->public_id, $ids );
		$this->assertNotContains( $this->protected_id, $ids );
	}

	public function test_restore_filter_returns_password_protected_episode_to_core_series_feed() {
		$this->restore_password_protected_in( $this->series_id );

		$this->assertContains( $this->protected_id, $this->core_series_feed_ids() );
	}

	/* Helpers */

	private function create_video_episode( $args = array(), $series_ids = null ) {
		$episode_id = $this->create_episode( $args, $series_ids );
		update_post_meta( $episode_id, 'episode_type', 'video' );
		update_post_meta( $episode_id, 'audio_file', self::VIDEO );

		return $episode_id;
	}

	private function load_video_player( $episode_id ) {
		return ssp_app()->players_controller->load_media_player( self::VIDEO, $episode_id, 'standard' );
	}

	private function create_episode( $args = array(), $series_ids = null ) {
		$episode_id = self::factory()->post->create(
			array_merge(
				array(
					'post_type'    => SSP_CPT_PODCAST,
					'post_status'  => 'publish',
					'post_excerpt' => 'Episode excerpt',
				),
				$args
			)
		);
		update_post_meta( $episode_id, 'audio_file', self::AUDIO );

		if ( null === $series_ids ) {
			$series_ids = array( $this->series_id );
		}
		if ( ! empty( $series_ids ) ) {
			wp_set_object_terms( $episode_id, $series_ids, ssp_series_taxonomy() );
		}

		return $episode_id;
	}

	private function create_private_default_episode() {
		$episode_id = $this->create_episode( array( 'post_title' => 'Private default episode' ), array( $this->default_series_id ) );
		$this->set_private_podcast( $this->default_series_id );

		return $episode_id;
	}

	private function create_legacy_private_seriesless_episode() {
		$episode_id = $this->create_episode( array( 'post_title' => 'Legacy private episode' ), array() );
		wp_set_object_terms( $episode_id, array(), ssp_series_taxonomy() );
		$this->set_private_podcast();

		return $episode_id;
	}

	private function create_private_series_episode() {
		$episode_id = $this->create_episode( array( 'post_title' => 'Private series episode' ) );
		$this->set_private_podcast( $this->series_id );

		return $episode_id;
	}

	private function set_private_podcast( $series_id = 0 ) {
		$option = Settings_Controller::SETTINGS_BASE . 'is_podcast_private';
		if ( $series_id ) {
			$option .= '_' . $series_id;
		}

		update_option( $option, 'yes' );
	}

	private function assert_rest_item_is_hidden( $item ) {
		$this->assertEmpty( $item['download_link'] );
		$this->assertEmpty( $item['player_link'] );
		$this->assertEmpty( $item['audio_player'] );
		$this->assertArrayNotHasKey( 'meta', $item );
		$this->assertNotEmpty( $item['link'] );
	}

	private function assert_rest_item_is_visible( $item ) {
		$this->assertNotEmpty( $item['download_link'] );
		$this->assertNotEmpty( $item['player_link'] );
		$this->assertNotEmpty( $item['audio_player'] );
		$this->assertSame( self::AUDIO, $item['meta']['audio_file'] );
	}

	/** Restores password-protected episodes to one series feed only. */
	private function restore_password_protected_in( $restored_series_id ) {
		add_filter(
			'ssp_feed_include_password_protected',
			function ( $include, $series_id ) use ( $restored_series_id ) {
				return $series_id === $restored_series_id;
			},
			10,
			2
		);
	}

	/** Sets the cookie WordPress stores after a visitor submits the post password form. */
	private function enter_password( $password ) {
		require_once ABSPATH . WPINC . '/class-phpass.php';
		$hasher = new \PasswordHash( 8, true );

		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = $hasher->HashPassword( $password );
	}

	private function check_file_access( $episode_id ) {
		$controller = ssp_frontend_controller();
		$method     = new \ReflectionMethod( $controller, 'check_episode_file_access' );
		$method->setAccessible( true );

		return $method->invoke( $controller, $episode_id, get_post( $episode_id ) );
	}

	private function rest_items( $request ) {
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );

		$items = array();
		foreach ( $response->get_data() as $item ) {
			$items[ $item['id'] ] = $item;
		}

		return $items;
	}

	private function playlist_items( $episodes ) {
		$controller = ssp_app()->players_controller;
		$method     = new \ReflectionMethod( $controller, 'prepare_playlist_items' );
		$method->setAccessible( true );

		return $method->invoke( $controller, $episodes );
	}

	private function ssp_feed_ids() {
		$series = get_term( $this->series_id, ssp_series_taxonomy() );
		$query  = $this->app_property( 'feed_handler' )->get_feed_query( $series->slug, array(), 'published' );

		return wp_list_pluck( $query->posts, 'ID' );
	}

	private function core_series_feed_ids() {
		$this->go_to( html_entity_decode( get_term_feed_link( $this->series_id, ssp_series_taxonomy() ) ) );

		return wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' );
	}

	private function app_property( $name ) {
		$property = new \ReflectionProperty( 'SeriouslySimplePodcasting\Controllers\App_Controller', $name );
		$property->setAccessible( true );

		return $property->getValue( ssp_app() );
	}

	/**
	 * Sets up a logged-in browser request without a REST nonce and runs core's cookie check,
	 * which drops the cookie user before any route runs.
	 */
	private function arrive_with_login_cookie_without_nonce( $user_id ) {
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user_id, time() + HOUR_IN_SECONDS, 'logged_in' );
		wp_set_current_user( $user_id );
		$GLOBALS['wp_rest_auth_cookie'] = true;
		unset( $_REQUEST['_wpnonce'], $_SERVER['HTTP_X_WP_NONCE'] );

		$this->assertTrue( rest_cookie_check_errors( null ) );
		$this->assertSame( 0, get_current_user_id(), 'Core treats a cookie without a nonce as anonymous.' );
	}

	/** Adds the REST nonce @wordpress/api-fetch sends, modelling a request whose nonce core already accepted. */
	private function with_rest_nonce( $request ) {
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );

		return $request;
	}

	/** Builds an audio player request for the given podcast ID (no ID param when null). */
	private function audio_player_request( $podcast_id ) {
		$request = new \WP_REST_Request( 'GET', '/ssp/v1/audio_player' );

		if ( null !== $podcast_id ) {
			$request->set_query_params( array( 'ssp_podcast_id' => $podcast_id ) );
		}

		return $request;
	}

	/** Builds a GET request with a valid Castos action-bound signature (see EpisodesRestControllerCastosAuthTest). */
	private function castos_request( $route, $query = array() ) {
		$timestamp = time();
		$nonce     = bin2hex( random_bytes( 32 ) );
		$home_path = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		$path      = $home_path . '/' . trim( rest_get_url_prefix(), '/' ) . $route;
		ksort( $query );
		$canonical = empty( $query ) ? '' : http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		$message   = implode( "\n", array( 'GET', $path, $canonical, json_encode( array() ), $timestamp, $nonce ) );

		$request = new \WP_REST_Request( 'GET', $route );
		$request->set_query_params( $query );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( json_encode( array() ) );
		$request->set_header( 'X-Castos-Signature', hash_hmac( 'sha256', $message, self::TOKEN ) );
		$request->set_header( 'X-Castos-Timestamp', $timestamp );
		$request->set_header( 'X-Castos-Nonce', $nonce );

		return $request;
	}
}
