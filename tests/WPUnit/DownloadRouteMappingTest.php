<?php

namespace Tests\WPUnit;

require_once __DIR__ . '/_download_route_signal.php';

class DownloadRouteMappingController extends \SeriouslySimplePodcasting\Controllers\Frontend_Controller {
	public function __construct( $repository ) { $this->episode_repository = $repository; }
	protected function set_cache_control_headers() {}
	protected function set_download_headers( $episode_id, $size ) {
		throw new DownloadRouteSignal( 'stream', array( $episode_id, $size ) );
	}
}

class DownloadRouteMappingTest extends \Codeception\TestCase\WPTestCase {
	private $base;
	private $outside;
	private $controller;
	private $old_query;
	private $old_get;
	private $old_user;
	private $download_actions;

	protected function setUp(): void {
		parent::setUp();
		ssp_app()->get_service( 'cpt_podcast_handler' )->register_post_type();
		ssp_app()->series_controller->register_taxonomy();
		$this->old_user = get_current_user_id();
		wp_set_current_user( 0 );
		global $wp_query;
		$this->old_query = $wp_query;
		$this->old_get = $_GET;
		$wp_query = new \WP_Query();
		$this->base = get_temp_dir() . 'ssp-route-' . uniqid();
		wp_mkdir_p( $this->base );
		$this->outside = $this->base . '-outside.mp3';
		file_put_contents( $this->outside, 'outside' );
		file_put_contents( $this->base . '/notes.txt', 'not media' );
		file_put_contents( $this->base . '/first.mp3', 'audio' );
		file_put_contents( $this->base . '/second.mp3', 'second' );
		$this->controller = new DownloadRouteMappingController( ssp_get_service( 'episode_repository' ) );
		$this->download_actions = 0;
		add_filter( 'upload_dir', array( $this, 'uploads' ) );
		add_filter( 'wp_redirect', array( $this, 'redirect' ), 10, 2 );
		add_filter( 'wp_die_handler', array( $this, 'die_handler' ) );
		add_filter( 'wp_die_ajax_handler', array( $this, 'die_handler' ) );
		add_filter( 'wp_die_json_handler', array( $this, 'die_handler' ) );
		add_action( 'ssp_file_download', array( $this, 'download_action' ) );
	}

	protected function tearDown(): void {
		remove_filter( 'upload_dir', array( $this, 'uploads' ) );
		remove_filter( 'wp_redirect', array( $this, 'redirect' ), 10 );
		remove_filter( 'wp_die_handler', array( $this, 'die_handler' ) );
		remove_filter( 'wp_die_ajax_handler', array( $this, 'die_handler' ) );
		remove_filter( 'wp_die_json_handler', array( $this, 'die_handler' ) );
		remove_action( 'ssp_file_download', array( $this, 'download_action' ) );
		foreach ( array( 'notes.txt', 'first.mp3', 'second.mp3' ) as $file ) { unlink( $this->base . '/' . $file ); }
		unlink( $this->outside );
		rmdir( $this->base );
		global $wp_query;
		$wp_query = $this->old_query;
		$_GET = $this->old_get;
		wp_set_current_user( $this->old_user );
		parent::tearDown();
	}

	public function uploads( $uploads ) {
		$uploads['baseurl'] = 'http://93.184.216.34/uploads';
		$uploads['basedir'] = $this->base;
		return $uploads;
	}
	public function redirect( $location, $status ) { throw new DownloadRouteSignal( 'redirect', array( $location, $status ) ); }
	public function die_handler() { return array( $this, 'die_response' ); }
	public function die_response( $message, $title = '', $args = array() ) { throw new DownloadRouteSignal( 'die', $args ); }
	public function download_action() { ++$this->download_actions; }

	private function request( $url, $ref = 'download', $status = 'publish' ) {
		$id = $this->factory()->post->create( array( 'post_type' => SSP_CPT_PODCAST, 'post_status' => $status ) );
		update_post_meta( $id, 'audio_file', $url );
		global $wp_query;
		$wp_query->query_vars['podcast_episode'] = $id;
		$wp_query->query_vars['podcast_ref'] = $ref;
		try {
			$this->controller->download_file();
			$this->fail( 'Download route returned without streaming, redirecting or denying.' );
		} catch ( DownloadRouteSignal $signal ) {
			return $signal;
		}
	}

	public function test_published_local_download_and_feed_redirect() {
		$url = 'http://93.184.216.34/uploads/first.mp3';
		$stream = $this->request( $url );
		$this->assertSame( 'stream', $stream->getMessage() );
		$this->assertSame( 5, $stream->details[1] );
		$redirect = $this->request( $url, 'feed' );
		$this->assertSame( 'redirect', $redirect->getMessage() );
		$this->assertSame( array( $url, 302 ), $redirect->details );
	}

	public function test_private_episode_is_denied() {
		$result = $this->request( 'http://93.184.216.34/uploads/first.mp3', 'download', 'private' );
		$this->assertSame( 'die', $result->getMessage() );
		$this->assertSame( 403, $result->details['response'] );
		$this->assertSame( 0, $this->download_actions );
	}

	public function test_invalid_enclosure_is_denied_before_download_hook() {
		$result = $this->request( 'http://169.254.169.254/latest/meta-data' );
		$this->assertSame( 'die', $result->getMessage() );
		$this->assertSame( 403, $result->details['response'] );
		$this->assertSame( 0, $this->download_actions );
	}

	public function test_modified_local_enclosure_redirects() {
		$filtered = 'http://93.184.216.34/uploads/second.mp3';
		$filter = function () use ( $filtered ) { return $filtered; };
		add_filter( 'ssp_enclosure_url', $filter );
		try {
			$result = $this->request( 'http://93.184.216.34/uploads/first.mp3' );
			$this->assertSame( 'redirect', $result->getMessage() );
			$this->assertSame( array( $filtered, 302 ), $result->details );
			$this->assertSame( 1, $this->download_actions );
		} finally {
			remove_filter( 'ssp_enclosure_url', $filter );
		}
	}

	public function test_filtered_refused_enclosure_is_denied() {
		$filter = function () { return 'http://127.0.0.1/ad.mp3'; };
		add_filter( 'ssp_enclosure_url', $filter );
		try {
			$result = $this->request( 'http://93.184.216.34/uploads/first.mp3' );
			$this->assertSame( 'die', $result->getMessage() );
			$this->assertSame( 403, $result->details['response'] );
		} finally {
			remove_filter( 'ssp_enclosure_url', $filter );
		}
	}

	public function test_non_media_and_outside_files_are_not_streamed() {
		foreach ( array( 'http://93.184.216.34/uploads/notes.txt', 'http://93.184.216.34/' . basename( $this->outside ) ) as $url ) {
			$result = $this->request( $url );
			$this->assertSame( 'redirect', $result->getMessage() );
			$this->assertSame( array( $url, 302 ), $result->details );
		}
	}
}
