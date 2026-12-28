<?php

namespace Tests\WPUnit;

require_once __DIR__ . '/_mp3-fixtures.php';
require_once __DIR__ . '/_episode_file_checks_transport.php';

class EpisodeRepositoryFileChecksTest extends \Codeception\TestCase\WPTestCase {

	use Mp3_Fixtures;

	private $repository;
	private $root;
	private $base;
	private $baseurl = 'https://example.com/app/uploads';
	private $http_requests = array();
	private $http_result;
	private $transport_urls = array();
	private $transport_siteurl;
	private $transport;

	protected function setUp(): void {
		parent::setUp();
		$this->repository = ssp_get_service( 'episode_repository' );
		$this->root = get_temp_dir() . 'ssp-file-checks-' . uniqid();
		$this->base = $this->root . '/uploads';
		wp_mkdir_p( $this->base );
		add_filter( 'upload_dir', array( $this, 'upload_dir' ) );
		add_filter( 'pre_http_request', array( $this, 'intercept_http' ), 1, 3 );
	}

	protected function tearDown(): void {
		remove_filter( 'upload_dir', array( $this, 'upload_dir' ) );
		remove_filter( 'pre_http_request', array( $this, 'intercept_http' ), 1 );
		$this->remove_fixtures();
		if ( is_dir( $this->root ) ) {
			$this->remove_tree( $this->root );
		}
		parent::tearDown();
	}

	private function remove_tree( $path ) {
		foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $entry ) {
			$child = $path . '/' . $entry;
			if ( is_dir( $child ) && ! is_link( $child ) ) {
				$this->remove_tree( $child );
			} else {
				unlink( $child );
			}
		}
		rmdir( $path );
	}

	public function upload_dir( $uploads ) {
		$uploads['basedir'] = $this->base;
		$uploads['baseurl'] = $this->baseurl;
		return $uploads;
	}

	public function intercept_http( $pre, $args, $url ) {
		$this->http_requests[] = array( $url, $args );
		// Only fixed numeric IPs reach core; the Requests transport is always mocked.
		if ( in_array( $url, $this->transport_urls, true ) ) {
			return false;
		}
		return null !== $this->http_result ? $this->http_result : new \WP_Error( 'test_blocked', 'Network disabled' );
	}

	public function allow_mock_request( $pre, $args, $url ) {
		if ( ! in_array( $url, $this->transport_urls, true ) ) {
			return $pre;
		}
		$parts = wp_parse_url( $url );
		$this->transport_siteurl = $parts['scheme'] . '://' . $parts['host'];
		return false;
	}

	public function use_mock_transport( &$url, &$headers, &$data, &$type, &$options ) {
		$options['transport'] = $this->transport;
	}

	private function with_transport( $responses, $callback ) {
		$this->transport = new EpisodeFileChecksTransport();
		$this->transport->responses = $responses;
		$this->transport_urls = array_keys( $responses );
		$first = wp_parse_url( $this->transport_urls[0] );
		$this->transport_siteurl = $first['scheme'] . '://' . $first['host'];
		$siteurl_filter = function () {
			return $this->transport_siteurl;
		};
		add_filter( 'pre_option_siteurl', $siteurl_filter );
		add_filter( 'pre_http_request', array( $this, 'allow_mock_request' ), PHP_INT_MAX, 3 );
		add_action( 'requests-requests.before_request', array( $this, 'use_mock_transport' ), 10, 5 );
		try {
			$callback( $this->transport );
		} finally {
			remove_action( 'requests-requests.before_request', array( $this, 'use_mock_transport' ), 10 );
			remove_filter( 'pre_http_request', array( $this, 'allow_mock_request' ), PHP_INT_MAX );
			remove_filter( 'pre_option_siteurl', $siteurl_filter );
			$this->transport_urls = array();
			$this->transport_siteurl = null;
			$this->transport = null;
		}
	}

	private function with_scripted_http( $responses, $callback ) {
		$requests = array();
		$stub = function ( $pre, $args, $url ) use ( &$requests, $responses ) {
			$requests[] = $url;
			return isset( $responses[ $url ] ) ? $responses[ $url ] : new \WP_Error( 'test_blocked', 'Unexpected URL' );
		};
		add_filter( 'pre_http_request', $stub, 2, 3 );
		try {
			$callback( $requests );
		} finally {
			remove_filter( 'pre_http_request', $stub, 2 );
		}
	}

	private function response( $status, $size ) {
		return array(
			'headers' => array( 'content-length' => (string) $size ),
			'body' => '',
			'response' => array( 'code' => $status, 'message' => '' ),
			'cookies' => array(),
			'filename' => null,
		);
	}

	private function media( $name = 'episode.mp3' ) {
		$source = $this->build_mp3( array( 'frames' => 100 ) );
		$path = $this->base . '/' . $name;
		wp_mkdir_p( dirname( $path ) );
		$this->assertTrue( copy( $source, $path ) );
		return $path;
	}

	public function testMapsMediaInsideUploadsForEitherHttpScheme() {
		$path = $this->media();
		foreach ( array( 'https', 'http' ) as $scheme ) {
			$url = $scheme . '://example.com/app/uploads/episode.mp3';
			$this->assertSame( realpath( $path ), $this->repository->get_local_file_path( $url ) );
		}
		$video = $this->media( 'episode.mp4' );
		$this->assertSame( realpath( $video ), $this->repository->get_local_file_path( $this->baseurl . '/episode.mp4' ) );
		$encoded = $this->media( 'a+b 1.mp3' );
		$this->assertSame( realpath( $encoded ), $this->repository->get_local_file_path( $this->baseurl . '/a+b%201.mp3' ) );
	}

	public function testRejectsTraversalSiblingOutsideHostPortAndNonMedia() {
		$this->media();
		$outside = $this->root . '/outside.mp3';
		copy( $this->build_mp3( array( 'frames' => 100 ) ), $outside );
		wp_mkdir_p( $this->root . '/uploads-sibling' );
		copy( $outside, $this->root . '/uploads-sibling/episode.mp3' );
		file_put_contents( $this->base . '/notes.txt', 'not media' );
		$inputs = array(
			$this->baseurl . '/../outside.mp3',
			$this->baseurl . '/%2e%2e%2foutside.mp3',
			$this->baseurl . '/../uploads-sibling/episode.mp3',
			'https://example.com/old/uploads/episode.mp3',
			'https://other.example/app/uploads/episode.mp3',
			'https://example.com:8443/app/uploads/episode.mp3',
			$this->baseurl . '/%00.mp3',
			$this->baseurl . '/notes.txt',
		);
		foreach ( $inputs as $input ) {
			$this->assertFalse( $this->repository->get_local_file_path( $input ), $input );
		}
	}

	public function testRejectsSymlinkOutsideUploads() {
		$outside = $this->root . '/outside.mp3';
		copy( $this->build_mp3( array( 'frames' => 100 ) ), $outside );
		if ( ! function_exists( 'symlink' ) || ! @symlink( $outside, $this->base . '/link.mp3' ) ) {
			$this->markTestSkipped( 'Symlinks are unavailable.' );
		}
		$this->assertFalse( $this->repository->get_local_file_path( $this->baseurl . '/link.mp3' ) );
	}

	public function testFilteredBedrockAndMultisiteUploads() {
		foreach ( array( 'web/app/uploads', 'web/app/uploads/sites/7' ) as $layout ) {
			$this->base = $this->root . '/' . $layout;
			$this->baseurl = 'https://example.com/' . substr( $layout, 4 );
			$path = $this->media();
			$this->assertSame( realpath( $path ), $this->repository->get_local_file_path( $this->baseurl . '/episode.mp3' ) );
		}
	}

	public function testMapsMediaInSymlinkedUploadsFolder() {
		$actual = $this->root . '/actual-uploads';
		wp_mkdir_p( $actual );
		$link = $this->root . '/linked-uploads';
		if ( ! function_exists( 'symlink' ) || ! @symlink( $actual, $link ) ) {
			$this->markTestSkipped( 'Symlinks are unavailable.' );
		}
		$this->base = $link;
		$path = $this->media();
		$this->assertSame( realpath( $path ), $this->repository->get_local_file_path( $this->baseurl . '/episode.mp3' ) );
	}

	public function testUnmappedRawFileCannotSupplySizeOrDuration() {
		$outside = $this->build_mp3( array( 'frames' => 460 ) );
		$this->assertNotEmpty( wp_read_audio_metadata( $outside )['length_formatted'] );
		$this->assertFalse( $this->repository->get_file_duration( $outside ) );
		$this->assertFalse( $this->repository->get_file_size( $outside ) );
	}

	public function testLocalhostResolutionIsRejectedBeforeHttp() {
		$home = function () { return 'http://93.184.216.34'; };
		add_filter( 'pre_option_home', $home );
		try {
			$this->with_scripted_http(
				array( 'http://localhost/episode.mp3' => $this->response( 200, 321 ) ),
				function ( &$requests ) {
					$this->assertFalse( $this->repository->get_file_size( 'http://localhost/episode.mp3' ) );
					$this->assertSame( array(), $requests );
				}
			);
		} finally {
			remove_filter( 'pre_option_home', $home );
		}
	}

	public function testRedirectToInternalHostIsRejectedBeforeTransport() {
		$public = 'http://93.184.216.34/start.mp3';
		$internal = 'http://127.0.0.1/episode.mp3';
		$this->with_transport(
			array(
				$public => "HTTP/1.1 302 Found\r\nLocation: $internal\r\nContent-Length: 999\r\n\r\n",
				$internal => "HTTP/1.1 200 OK\r\nContent-Length: 321\r\n\r\n",
			),
			function ( $transport ) use ( $public ) {
				$this->assertFalse( $this->repository->get_file_size( $public ) );
				$this->assertSame( array( $public ), $transport->requests );
			}
		);
	}

	public function testPublicRedirectUsesFinalResponseSize() {
		$public = 'http://93.184.216.34/start.mp3';
		$final = 'http://93.184.216.34/final.mp3';
		$this->with_transport(
			array(
				$public => "HTTP/1.1 302 Found\r\nLocation: $final\r\nContent-Length: 999\r\n\r\n",
				$final => "HTTP/1.1 200 OK\r\nContent-Length: 12345\r\n\r\n",
			),
			function ( $transport ) use ( $public, $final ) {
				$size = $this->repository->get_file_size( $public );
				$this->assertSame( '12345', $size['raw'] );
				$this->assertSame( array( $public, $final ), $transport->requests );
			}
		);
	}

	/** @dataProvider cookie_redirect_cases */
	public function testRedirectCookiesStayOnTheirOriginalHost( $urls, $set_cookie, $expected_cookies ) {
		$responses = array();
		$last = count( $urls ) - 1;
		foreach ( $urls as $index => $url ) {
			if ( $index === $last ) {
				$responses[ $url ] = "HTTP/1.1 200 OK\r\nContent-Length: 12345\r\n\r\n";
			} else {
				$cookie = 0 === $index && $set_cookie ? "Set-Cookie: session=abc; Path=/\r\n" : '';
				$responses[ $url ] = "HTTP/1.1 302 Found\r\nLocation: " . $urls[ $index + 1 ] . "\r\n" . $cookie . "Content-Length: 0\r\n\r\n";
			}
		}
		$this->with_transport(
			$responses,
			function ( $transport ) use ( $urls, $set_cookie, $expected_cookies ) {
				if ( $set_cookie && $expected_cookies[ count( $urls ) - 1 ] ) {
					$transport->required_cookies[ end( $urls ) ] = 'session=abc';
				}
				$size = $this->repository->get_file_size( $urls[0] );
				$this->assertIsArray( $size );
				$this->assertSame( '12345', $size['raw'] );
				$this->assertSame( $urls, $transport->requests );
				foreach ( $transport->request_headers as $index => $headers ) {
					$cookie = '';
					foreach ( $headers as $name => $value ) {
						if ( 0 === strcasecmp( $name, 'Cookie' ) ) {
							$cookie = is_array( $value ) ? implode( '; ', $value ) : $value;
						}
					}
					$this->assertSame( $expected_cookies[ $index ], false !== strpos( $cookie, 'session=abc' ), $urls[ $index ] );
				}
			}
		);
	}

	public static function cookie_redirect_cases() {
		$a = 'http://93.184.216.34/';
		$b = 'http://93.184.216.35/';
		return array(
			'same host cookie required' => array( array( $a . 'start', $a . 'final' ), true, array( false, true ) ),
			'direct different host' => array( array( $a . 'start', $b . 'final' ), true, array( false, false ) ),
			'later different host' => array( array( $a . 'start', $a . 'middle', $b . 'final' ), true, array( false, true, false ) ),
			'no cookies' => array( array( $a . 'start', $a . 'middle', $b . 'final' ), false, array( false, false, false ) ),
		);
	}

	/** @dataProvider cookie_value_cases */
	public function testRedirectCookiesKeepRawValuesAndUpdates( $first, $second, $expected_cookies ) {
		$host = 'http://93.184.216.34/';
		$redirect = "HTTP/1.1 302 Found\r\nLocation: %s\r\nSet-Cookie: %s\r\nContent-Length: 0\r\n\r\n";
		$this->with_transport(
			array(
				$host . 'start' => sprintf( $redirect, $host . 'middle', $first ),
				$host . 'middle' => sprintf( $redirect, $host . 'final', $second ),
				$host . 'final' => "HTTP/1.1 200 OK\r\nContent-Length: 12345\r\n\r\n",
			),
			function ( $transport ) use ( $host, $expected_cookies ) {
				$size = $this->repository->get_file_size( $host . 'start' );
				$this->assertIsArray( $size );
				$this->assertSame( '12345', $size['raw'] );
				$cookies = array();
				foreach ( $transport->request_headers as $headers ) {
					$cookies[] = $headers['Cookie'] ?? '';
				}
				$this->assertSame( $expected_cookies, $cookies );
			}
		);
	}

	public static function cookie_value_cases() {
		$encoded = 'sig=a%2Bb%3Bc+d%0D%0AX-Test: 1';
		return array(
			'encoded value stays raw' => array( $encoded . '; Path=/', 'b=2', array( '', $encoded, $encoded . '; b=2' ) ),
			'updated value' => array( 's=1; Path=/', 's=2; Path=/', array( '', 's=1', 's=2' ) ),
			'max-age wins over past expires' => array( 's=1; Path=/; Max-Age=3600; Expires=Thu, 01 Jan 1970 00:00:01 GMT', 'b=2', array( '', 's=1', 's=1; b=2' ) ),
			'deleted cookie' => array( 's=1; Path=/', 's=gone; Path=/; Max-Age=0', array( '', 's=1', '' ) ),
		);
	}

	public function testRemoteHeadUsesSafeRedirectsAndAcceptsOnly200() {
		$url = 'https://93.184.216.34/episode.mp3';
		$this->http_result = $this->response( 200, 12345 );
		$size = $this->repository->get_file_size( $url );
		$this->assertSame( '12345', $size['raw'] );
		$args = $this->http_requests[0][1];
		$this->assertSame( 'HEAD', $args['method'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertNotEmpty( $args['reject_unsafe_urls'] );
		$this->http_result = $this->response( 206, 999 );
		$this->assertFalse( $this->repository->get_file_size( $url ) );
		$this->http_result = $this->response( 404, 999 );
		$this->assertFalse( $this->repository->get_file_size( $url ) );
		$this->http_result = $this->response( 302, 999 );
		$this->assertFalse( $this->repository->get_file_size( $url ) );
	}

	public function testPluginRejectsInternalRangesBeforeHttpEvenIfCoreWouldAllowThem() {
		$ips = array(
			'0.0.0.0', '0.255.255.255', '10.0.0.0', '10.255.255.255',
			'100.64.0.0', '100.127.255.255', '127.0.0.0', '127.255.255.255',
			'169.254.0.0', '169.254.255.255', '172.16.0.0', '172.31.255.255',
			'192.0.0.0', '192.0.0.255', '192.0.2.0', '192.0.2.255',
			'192.88.99.0', '192.88.99.255', '192.168.0.0', '192.168.255.255',
			'198.18.0.0', '198.19.255.255', '198.51.100.0', '198.51.100.255',
			'203.0.113.0', '203.0.113.255', '224.0.0.0', '255.255.255.255',
		);
		$responses = array();
		foreach ( $ips as $ip ) {
			$responses[ 'http://' . $ip . '/episode.mp3' ] = $this->response( 200, 321 );
		}
		$this->with_scripted_http(
			$responses,
			function ( &$requests ) use ( $ips ) {
				// The stub preempts core validation: only the plugin can stop these requests.
				$control = 'http://' . $ips[0] . '/episode.mp3';
				$this->assertSame( 200, wp_remote_retrieve_response_code( wp_safe_remote_head( $control ) ) );
				$requests = array();
				foreach ( $ips as $ip ) {
					$this->assertFalse( $this->repository->get_file_size( 'http://' . $ip . '/episode.mp3' ), $ip );
				}
				$this->assertSame( array(), $requests );
			}
		);
	}

	public function testPluginRejectsInternalRangesAtLaterRedirectHops() {
		foreach ( array( '169.254.1.1', '100.64.1.1', '198.18.1.1' ) as $ip ) {
			$start = 'http://93.184.216.34/start';
			$middle = 'http://93.184.216.34/middle';
			$internal = 'http://' . $ip . '/episode.mp3';
			$redirect = $this->response( 302, 999 );
			$redirect['headers']['location'] = $middle;
			$second = $this->response( 302, 999 );
			$second['headers']['location'] = $internal;
			$this->with_scripted_http(
				array( $start => $redirect, $middle => $second, $internal => $this->response( 200, 321 ) ),
				function ( &$requests ) use ( $start, $middle, $ip ) {
					$this->assertFalse( $this->repository->get_file_size( $start ), $ip );
					$this->assertSame( array( $start, $middle ), $requests );
				}
			);
		}
	}

	public function testPublicAddressesAdjacentToRestrictedRangesStillWork() {
		$ips = array(
			'1.0.0.0', '9.255.255.255', '11.0.0.0', '100.63.255.255', '100.128.0.0',
			'126.255.255.255', '128.0.0.0', '169.253.255.255', '169.255.0.0',
			'172.15.255.255', '172.32.0.0', '191.255.255.255', '192.0.1.0',
			'192.0.1.255', '192.0.3.0', '192.88.98.255', '192.88.100.0',
			'192.167.255.255', '192.169.0.0', '198.17.255.255', '198.20.0.0',
			'198.51.99.255', '198.51.101.0', '203.0.112.255', '203.0.114.0', '223.255.255.255',
		);
		$responses = array();
		foreach ( $ips as $ip ) {
			$responses[ 'http://' . $ip . '/episode.mp3' ] = $this->response( 200, 12345 );
		}
		$this->with_scripted_http(
			$responses,
			function ( &$requests ) use ( $ips ) {
				foreach ( $ips as $ip ) {
					$size = $this->repository->get_file_size( 'http://' . $ip . '/episode.mp3' );
					$this->assertSame( '12345', $size['raw'], $ip );
				}
				$this->assertCount( count( $ips ), $requests );
			}
		);
	}

	public function testOwnInternalHostStillProvidesSize() {
		$url = 'http://169.254.12.34/episode.mp3';
		$home = function () { return 'http://169.254.12.34'; };
		add_filter( 'pre_option_home', $home );
		try {
			$this->with_transport(
				array( $url => "HTTP/1.1 200 OK\r\nContent-Length: 12345\r\n\r\n" ),
				function ( $transport ) use ( $url ) {
					$size = $this->repository->get_file_size( $url );
					$this->assertSame( '12345', $size['raw'] );
					$this->assertSame( array( $url ), $transport->requests );
				}
			);
		} finally {
			remove_filter( 'pre_option_home', $home );
		}
	}

	public function testInternalHostAllowedByCoreFilterGetsSize() {
		$url = 'http://169.254.12.34/episode.mp3';
		$this->with_transport(
			array( $url => "HTTP/1.1 200 OK\r\nContent-Length: 12345\r\n\r\n" ),
			function ( $transport ) use ( $url ) {
				$this->assertFalse( $this->repository->get_file_size( $url ) );
				$this->assertSame( array(), $transport->requests );
				$allow = function ( $external, $host ) {
					return '169.254.12.34' === $host ? true : $external;
				};
				add_filter( 'http_request_host_is_external', $allow, 10, 2 );
				try {
					$size = $this->repository->get_file_size( $url );
					$this->assertSame( '12345', $size['raw'] );
					$this->assertSame( array( $url ), $transport->requests );
				} finally {
					remove_filter( 'http_request_host_is_external', $allow, 10 );
				}
			}
		);
	}

	/** @dataProvider crafted_redirects */
	public function testCraftedRelativeRedirectResolvesToExpectedUrl( $location, $final ) {
		$has_alarm = function_exists( 'pcntl_alarm' ) && function_exists( 'pcntl_async_signals' ) && function_exists( 'pcntl_signal_get_handler' ) && function_exists( 'pcntl_signal' );
		$start = 'http://93.184.216.34/audio/start.mp3';
		$redirect = $this->response( 302, 999 );
		$redirect['headers']['location'] = $location;
		// Keep the deadline: the old helper can loop indefinitely on older WordPress.
		if ( $has_alarm ) {
			$previous_handler = pcntl_signal_get_handler( SIGALRM );
			$previous_async = pcntl_async_signals( true );
			$previous_alarm = pcntl_alarm( 0 );
			pcntl_signal( SIGALRM, function () {
				throw new \RuntimeException( 'Redirect resolution exceeded the safety deadline.' );
			} );
		}
		try {
			if ( $has_alarm ) { pcntl_alarm( 2 ); }
			$this->with_scripted_http(
				array( $start => $redirect, $final => $this->response( 200, 12345 ) ),
				function ( &$requests ) use ( $start, $final ) {
					$size = $this->repository->get_file_size( $start );
					$this->assertIsArray( $size );
					$this->assertSame( '12345', $size['raw'] );
					$this->assertSame( array( $start, $final ), $requests );
				}
			);
		} finally {
			if ( $has_alarm ) {
				pcntl_alarm( 0 );
				pcntl_signal( SIGALRM, $previous_handler );
				pcntl_async_signals( $previous_async );
				if ( $previous_alarm > 0 ) { pcntl_alarm( $previous_alarm ); }
			}
		}
	}

	public static function crafted_redirects() {
		return array(
			'double slash and parent' => array( 'x//../y.mp3', 'http://93.184.216.34/audio/x/y.mp3' ),
			'three dots' => array( 'a/.../y.mp3', 'http://93.184.216.34/audio/a/.../y.mp3' ),
		);
	}

	public function testOversizedRedirectLocationIsRejectedBeforeSecondRequest() {
		$start = 'http://93.184.216.34/audio/start.mp3';
		$redirect = $this->response( 302, 999 );
		$redirect['headers']['location'] = str_repeat( 'a', 8193 );
		$this->with_scripted_http(
			array( $start => $redirect ),
			function ( &$requests ) use ( $start ) {
				$this->assertFalse( $this->repository->get_file_size( $start ) );
				$this->assertSame( array( $start ), $requests );
			}
		);
	}

	public function testRelativeRedirectAndEndlessRedirectLimit() {
		$start = 'http://93.184.216.34/audio/start.mp3';
		$final = 'http://93.184.216.34/audio/final.mp3';
		$redirect = $this->response( 302, 999 );
		$redirect['headers']['location'] = 'final.mp3';
		$this->with_scripted_http(
			array( $start => $redirect, $final => $this->response( 200, 12345 ) ),
			function ( &$requests ) use ( $start, $final ) {
				$this->assertSame( '12345', $this->repository->get_file_size( $start )['raw'] );
				$this->assertSame( array( $start, $final ), $requests );
			}
		);
		$redirect['headers']['location'] = array( 'wrong.mp3', 'final.mp3' );
		$this->with_scripted_http(
			array( $start => $redirect, $final => $this->response( 200, 12345 ) ),
			function ( &$requests ) use ( $start, $final ) {
				$this->assertSame( '12345', $this->repository->get_file_size( $start )['raw'] );
				$this->assertSame( array( $start, $final ), $requests );
			}
		);
		$loop = $this->response( 302, 999 );
		$loop['headers']['location'] = 'start.mp3';
		$this->with_scripted_http(
			array( $start => $loop ),
			function ( &$requests ) use ( $start ) {
				$this->assertFalse( $this->repository->get_file_size( $start ) );
				$this->assertCount( 6, $requests );
			}
		);
	}

	public function testSizeAndDurationFiltersRun() {
		$path = $this->media();
		$url = $this->baseurl . '/episode.mp3';
		$seen_size = null;
		$seen_duration = null;
		$size_filter = function ( $size, $file ) use ( &$seen_size ) {
			$seen_size = array( $size, $file );
			return $size;
		};
		$duration_filter = function ( $duration, $file ) use ( &$seen_duration ) {
			$seen_duration = array( $duration, $file );
			return $duration;
		};
		add_filter( 'ssp_file_size', $size_filter, 10, 2 );
		add_filter( 'ssp_file_duration', $duration_filter, 10, 2 );
		try {
			$size = $this->repository->get_file_size( $url );
			$this->assertSame( filesize( $path ), $size['raw'] );
			$this->assertSame( realpath( $path ), $seen_size[1] );
			$this->repository->get_file_duration( $url );
			$this->assertSame( realpath( $path ), $seen_duration[1] );
		} finally {
			remove_filter( 'ssp_file_size', $size_filter, 10 );
			remove_filter( 'ssp_file_duration', $duration_filter, 10 );
		}
	}
}
