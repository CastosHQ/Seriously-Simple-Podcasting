<?php
/** Isolated download harness: real controller and streaming helper, no WordPress or network. */
namespace SeriouslySimplePodcasting\Traits {
	trait Logger {}
	trait Useful_Variables {}
}
namespace SeriouslySimplePodcasting\Helpers {
	class Log_Helper {
		public function log( ...$args ) {}
	}
}
namespace SeriouslySimplePodcasting\Controllers {
	function header( $header, $replace = true, $code = 0 ) {
		$GLOBALS['observed_headers'][] = $header;
	}
	function header_remove( $name = null ) {
		if ( null === $name ) {
			$GLOBALS['observed_headers'] = array();
			return;
		}
		$GLOBALS['observed_headers'] = array_values( array_filter( $GLOBALS['observed_headers'], function ( $header ) use ( $name ) {
			return 0 !== stripos( $header, $name . ':' );
		} ) );
	}
}
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$config = json_decode( stream_get_contents( STDIN ), true );
	$GLOBALS['observed_headers'] = array();
	$GLOBALS['requests'] = array();
	$GLOBALS['redirect'] = null;
	$GLOBALS['legacy_inputs'] = array();
	$GLOBALS['helper_calls'] = array();
	$GLOBALS['meta_updates'] = array();
	$GLOBALS['config'] = $config;
	register_shutdown_function( function () {
		fwrite( STDERR, json_encode( array(
			'headers' => $GLOBALS['observed_headers'],
			'requests' => $GLOBALS['requests'],
			'redirect' => $GLOBALS['redirect'],
			'legacy_inputs' => $GLOBALS['legacy_inputs'],
			'helper_calls' => $GLOBALS['helper_calls'],
			'meta_updates' => $GLOBALS['meta_updates'],
		) ) );
		if ( ! empty( $GLOBALS['local_path'] ) && file_exists( $GLOBALS['local_path'] ) ) {
			unlink( $GLOBALS['local_path'] );
		}
		if ( ! empty( $GLOBALS['local_dir'] ) && is_dir( $GLOBALS['local_dir'] ) ) {
			rmdir( $GLOBALS['local_dir'] );
		}
	} );

	// A real pluggable replacement must be defined before ssp-functions.php loads.
	if ( ! empty( $config['legacy'] ) || ! empty( $config['helper_mode'] ) ) {
		if ( empty( $config['legacy'] ) ) {
			define( 'SSP_READFILE_CHUNKED_SUPPORTS_STREAMS', true );
		}
		function ssp_readfile_chunked( $file, $retbytes = true ) {
			$GLOBALS['helper_calls'][] = is_resource( $file ) ? 'stream' : 'filename';
			if ( ! empty( $GLOBALS['config']['legacy'] ) ) {
				$GLOBALS['legacy_inputs'][] = is_string( $file ) && is_file( $file );
			}
			$mode = $GLOBALS['config']['helper_mode'] ?? 'normal';
			if ( 'false' === $mode ) {
				return false;
			}
			if ( 'partial' === $mode ) {
				echo 'partial';
				flush();
				return false;
			}
			if ( ! is_string( $file ) || ! is_file( $file ) ) {
				return false;
			}
			readfile( $file );
			return true;
		}
	}
	function add_action( ...$args ) {}
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
	function wp_upload_dir() { return array( 'baseurl' => 'https://example.org/uploads', 'basedir' => $GLOBALS['local_dir'] ?? '' ); }
	function trailingslashit( $value ) { return rtrim( $value, '/\\' ) . '/'; }
	function wp_normalize_path( $value ) { return str_replace( '\\', '/', $value ); }
	function wp_check_filetype( $file ) {
		$ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
		return array( 'type' => 'mp3' === $ext ? 'audio/mpeg' : ( 'mp4' === $ext ? 'video/mp4' : false ) );
	}
	function apply_filters( $name, $value, ...$args ) {
		if ( 'ssp_download_proxy_hosts' === $name ) {
			return $GLOBALS['config']['extra_hosts'] ?? array();
		}
		return $value;
	}
	function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['config']['stored_size'] ?? 999999; }
	function update_post_meta( $id, $key, $value ) { $GLOBALS['meta_updates'][] = array( $id, $key, $value ); }
	function wp_redirect( $url, $status = 302 ) { $GLOBALS['redirect'] = array( $url, $status ); return true; }
	function esc_html( $text ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }

	require dirname( __DIR__, 2 ) . '/php/includes/ssp-functions.php';
	require dirname( __DIR__, 2 ) . '/php/classes/interfaces/interface-service.php';
	require dirname( __DIR__, 2 ) . '/php/classes/repositories/class-episode-repository.php';
	require dirname( __DIR__, 2 ) . '/php/classes/controllers/class-frontend-controller.php';

	class DownloadProcessController extends \SeriouslySimplePodcasting\Controllers\Frontend_Controller {
		public function __construct() {
			$reflection = new \ReflectionClass( \SeriouslySimplePodcasting\Repositories\Episode_Repository::class );
			$this->episode_repository = $reflection->newInstanceWithoutConstructor();
		}
		public function serve( $url ) { $this->serve_download_file( 1, $url ); }
		protected function open_download_response( $url, $options ) {
			$GLOBALS['requests'][] = array( $url, $options );
			if ( ! empty( $GLOBALS['config']['real_opener_url'] ) ) {
				$response = parent::open_download_response( $GLOBALS['config']['real_opener_url'], $options );
				if ( $response && ! empty( $GLOBALS['config']['short_stream_timeout'] ) ) {
					stream_set_timeout( $response['stream'], 1 );
				}
				return $response;
			}
			if ( ! empty( $GLOBALS['config']['open_failure'] ) ) { return false; }
			$stream = fopen( 'php://temp', 'w+b' );
			fwrite( $stream, $GLOBALS['config']['response_body'] ?? '' );
			rewind( $stream );
			return array( 'stream' => $stream, 'headers' => $GLOBALS['config']['response_headers'] ?? array() );
		}
		protected function get_file_name( $episode_id ) { return 'episode.mp3'; }
		public function get_attachment_id_from_url( $url = '' ) { return ! empty( $GLOBALS['config']['attachment'] ) ? 42 : 0; }
		public function validate_file_url( $url ) { return true; }
	}
	if ( isset( $config['local_body'] ) ) {
		$GLOBALS['local_dir'] = tempnam( sys_get_temp_dir(), 'ssp-route-' );
		unlink( $GLOBALS['local_dir'] );
		mkdir( $GLOBALS['local_dir'] );
		$GLOBALS['local_path'] = $GLOBALS['local_dir'] . '/' . basename( parse_url( $config['url'], PHP_URL_PATH ) );
		file_put_contents( $GLOBALS['local_path'], $config['local_body'] );
	}
	$controller = new DownloadProcessController();
	$controller->serve( $config['url'] );
}
