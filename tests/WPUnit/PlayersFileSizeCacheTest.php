<?php

namespace Tests\WPUnit;

class PlayersFileSizeCacheTest extends \Codeception\TestCase\WPTestCase {

	private $controller;
	private $requests = array();
	private $responses = array();
	private $transients = array();

	protected function setUp(): void {
		parent::setUp();
		ssp_app()->get_service( 'cpt_podcast_handler' )->register_post_type();
		ssp_app()->series_controller->register_taxonomy();
		$this->controller = ssp_app()->players_controller;
		add_filter( 'pre_http_request', array( $this, 'intercept_http' ), 10, 3 );
		add_filter( 'pre_option_ss_podcasting_podmotor_account_api_token', array( $this, 'disconnect_castos' ) );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'intercept_http' ), 10 );
		remove_filter( 'pre_option_ss_podcasting_podmotor_account_api_token', array( $this, 'disconnect_castos' ) );
		foreach ( $this->transients as $key ) {
			delete_transient( $key );
		}
		parent::tearDown();
	}

	public function disconnect_castos() {
		return '0';
	}

	public function intercept_http( $pre, $args, $url ) {
		if ( 0 !== strpos( $url, 'http://93.184.216.34/' ) ) {
			return $pre;
		}
		$this->requests[] = $url;
		if ( ! isset( $this->responses[ $url ] ) ) {
			return new \WP_Error( 'test_blocked', 'Unexpected HTTP request' );
		}
		return $this->responses[ $url ];
	}

	private function response( $code, $size = 12345 ) {
		return array(
			'headers' => array( 'content-length' => (string) $size ),
			'body' => '',
			'response' => array( 'code' => $code, 'message' => '' ),
			'cookies' => array(),
			'filename' => null,
		);
	}

	private function episode( $name ) {
		$url = 'http://93.184.216.34/' . $name . '-' . uniqid() . '.mp3';
		$id = $this->factory()->post->create( array( 'post_type' => SSP_CPT_PODCAST, 'post_status' => 'publish' ) );
		update_post_meta( $id, 'audio_file', $url );
		$key = 'ssp_size_failure_' . md5( $url );
		$this->transients[] = $key;
		return array( $id, $url, $key );
	}

	public function testFailedViewIsCachedUntilExpiryThenRetried() {
		list( $id, $url, $key ) = $this->episode( 'failure' );
		$this->responses[ $url ] = $this->response( 404 );
		$this->controller->episode_meta_details( $id, 'content', true );
		$this->controller->episode_meta_details( $id, 'content', true );
		$this->assertSame( array( $url ), $this->requests );
		$this->assertNotFalse( get_transient( $key ) );

		if ( wp_using_ext_object_cache() ) {
			// Simulate cache expiry without waiting for the external cache TTL.
			wp_cache_delete( $key, 'transient' );
		} else {
			update_option( '_transient_timeout_' . $key, time() - 1 );
		}
		$this->responses[ $url ] = $this->response( 200 );
		$this->controller->episode_meta_details( $id, 'content', true );
		$this->assertSame( array( $url, $url ), $this->requests );
		$this->assertSame( '12345', (string) get_post_meta( $id, 'filesize_raw', true ) );
		$this->assertNotEmpty( get_post_meta( $id, 'filesize', true ) );
		$this->controller->episode_meta_details( $id, 'content', true );
		$this->assertCount( 2, $this->requests );
	}

	public function testFailedFileDoesNotStopAnotherFileBeingChecked() {
		list( $first, $first_url ) = $this->episode( 'first' );
		list( $second, $second_url ) = $this->episode( 'second' );
		$this->responses[ $first_url ] = $this->response( 404 );
		$this->responses[ $second_url ] = $this->response( 200 );
		$this->controller->episode_meta_details( $first, 'content', true );
		$this->controller->episode_meta_details( $second, 'content', true );
		$this->assertSame( array( $first_url, $second_url ), $this->requests );
		$this->assertSame( '12345', (string) get_post_meta( $second, 'filesize_raw', true ) );
		$this->assertNotEmpty( get_post_meta( $second, 'filesize', true ) );
	}

	public function testSaveChecksDespiteCachedFailureWhenSizeMissing() {
		list( $id, $url ) = $this->episode( 'save' );
		$this->responses[ $url ] = $this->response( 404 );
		$this->controller->episode_meta_details( $id, 'content', true );
		$this->responses[ $url ] = $this->response( 200 );
		$handler = ssp_app()->podcast_post_types_controller;
		$handler->handle_enclosure_update( get_post( $id ), $url );
		$this->assertSame( array( $url, $url ), $this->requests, 'Save must bypass a cached failure when size is missing.' );
		$this->assertSame( '12345', (string) get_post_meta( $id, 'filesize_raw', true ) );
		$this->assertSame( '12.06k', get_post_meta( $id, 'filesize', true ) );

		$changed_url = 'http://93.184.216.34/changed-' . uniqid() . '.mp3';
		$this->responses[ $changed_url ] = $this->response( 200, 23456 );
		$handler->handle_enclosure_update( get_post( $id ), $changed_url );
		$this->assertSame( array( $url, $url, $changed_url ), $this->requests );
		$this->assertSame( '23456', (string) get_post_meta( $id, 'filesize_raw', true ) );
		$this->assertSame( '22.91k', get_post_meta( $id, 'filesize', true ) );
	}
}
