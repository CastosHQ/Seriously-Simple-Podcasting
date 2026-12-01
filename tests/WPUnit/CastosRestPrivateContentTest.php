<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Controllers\Settings_Controller;

/**
 * Verifies Castos-authenticated REST requests get the real content and excerpt of
 * Private series episodes, while everyone else gets the private message.
 */
class CastosRestPrivateContentTest extends \Codeception\TestCase\WPTestCase {

	const TOKEN = 'secret-api-token';

	const MESSAGE = 'This content is Private. To access this podcast, contact the site owner.';

	/** @var int */
	private $series_id;

	/** @var int */
	private $episode_id;

	protected function setUp(): void {
		parent::setUp();
		update_option( 'ss_podcasting_podmotor_account_api_token', self::TOKEN );

		// The test teardown unregisters custom post types and taxonomies after each test.
		ssp_app()->get_service( 'cpt_podcast_handler' )->register_post_type();
		$property = new \ReflectionProperty( 'SeriouslySimplePodcasting\Controllers\App_Controller', 'series_controller' );
		$property->setAccessible( true );
		$property->getValue( ssp_app() )->register_taxonomy();

		$this->series_id = self::factory()->term->create( array( 'taxonomy' => ssp_series_taxonomy(), 'name' => 'Private show' ) );
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $this->series_id, 'yes' );

		$this->episode_id = self::factory()->post->create(
			array(
				'post_type'    => SSP_CPT_PODCAST,
				'post_status'  => 'publish',
				'post_title'   => 'Private episode',
				'post_excerpt' => 'Manual private excerpt',
				'post_content' => 'Classic private content',
			)
		);
		update_post_meta( $this->episode_id, 'audio_file', 'https://example.com/episode.mp3' );
		wp_set_object_terms( $this->episode_id, array( $this->series_id ), ssp_series_taxonomy() );

		wp_set_current_user( 0 );
		rest_get_server();
	}

	protected function tearDown(): void {
		delete_option( 'ss_podcasting_podmotor_account_api_token' );
		delete_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $this->series_id );
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		parent::tearDown();
	}

	public function test_castos_request_gets_real_excerpt_and_content_of_private_series_episode() {
		$item = $this->episode_item( $this->castos_request( '/ssp/v1/episodes' ) );

		$this->assertStringContainsString( 'Manual private excerpt', $item['excerpt']['rendered'] );
		$this->assertStringNotContainsString( self::MESSAGE, $item['excerpt']['rendered'] );
		$this->assertStringContainsString( 'Classic private content', $item['content']['rendered'] );
		$this->assertStringNotContainsString( self::MESSAGE, $item['content']['rendered'] );
	}

	public function test_unsigned_request_gets_private_message_instead_of_excerpt() {
		$item = $this->episode_item( new \WP_REST_Request( 'GET', '/ssp/v1/episodes' ) );

		$this->assertStringContainsString( self::MESSAGE, $item['excerpt']['rendered'] );
		$this->assertStringNotContainsString( 'Manual private excerpt', $item['excerpt']['rendered'] );
	}

	public function test_private_message_filters_are_restored_after_castos_request() {
		$this->episode_item( $this->castos_request( '/ssp/v1/episodes' ) );

		wp_set_current_user( 0 );
		$this->assertSame( self::MESSAGE, get_the_excerpt( $this->episode_id ) );
	}

	private function episode_item( $request ) {
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );

		foreach ( $response->get_data() as $item ) {
			if ( $this->episode_id === $item['id'] ) {
				return $item;
			}
		}

		$this->fail( 'Episode is not in the REST response.' );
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
