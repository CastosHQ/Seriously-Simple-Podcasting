<?php

namespace Tests\WPUnit;

/**
 * Run the real streaming helper in a child: it closes every output buffer before
 * writing. The child captures PHP headers and redirects, and uses fake responses.
 */
class DownloadRouteProcessTest extends \Codeception\TestCase\WPTestCase {

	private function run_download( $config ) {
		$this->assertTrue( function_exists( 'proc_open' ), 'proc_open is required for isolated download output.' );
		$server = null;
		if ( isset( $config['socket_response'] ) ) {
			$server = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $error );
			$this->assertIsResource( $server, $error );
			$address = stream_socket_get_name( $server, false );
			$config['real_opener_url'] = 'http://' . $address . '/episode.mp3';
		}
		$command = 'exec ' . escapeshellarg( PHP_BINARY ) . ' -d output_buffering=0 -d zlib.output_compression=0';
		if ( ! empty( $config['short_stream_timeout'] ) ) {
			$command .= ' -d default_socket_timeout=1';
		}
		if ( ! empty( $config['disable_fpassthru'] ) ) {
			$command .= ' -d disable_functions=fpassthru';
		}
		$command .= ' ' . escapeshellarg( __DIR__ . '/_download_route_process.php' );
		$process = proc_open( $command, array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), array( 'pipe', 'w' ) ), $pipes );
		$this->assertIsResource( $process );
		fwrite( $pipes[0], json_encode( $config ) );
		fclose( $pipes[0] );
		if ( $server ) {
			try {
				$client = stream_socket_accept( $server, 5 );
				$this->assertIsResource( $client, 'The real HTTP opener did not connect.' );
				stream_set_timeout( $client, 5 );
				while ( ( $line = fgets( $client ) ) !== false && "\r\n" !== $line && "\n" !== $line ) {}
				$response = str_replace( '{address}', $address, $config['socket_response'] );
				fwrite( $client, $response );
				fflush( $client );
				if ( ! empty( $config['stall_before_close'] ) ) {
					// Exceed the child's one-second socket timeout before closing.
					usleep( 2500000 );
				}
				fclose( $client );
			} catch ( \Throwable $error ) {
				proc_terminate( $process, 9 );
				fclose( $pipes[1] );
				fclose( $pipes[2] );
				proc_close( $process );
				throw $error;
			} finally {
				fclose( $server );
			}
		}
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );
		$body = '';
		$metadata = '';
		$deadline = microtime( true ) + 8;
		$exit_code = null;
		try {
			do {
				$body .= stream_get_contents( $pipes[1] );
				$metadata .= stream_get_contents( $pipes[2] );
				$state = proc_get_status( $process );
				if ( ! $state['running'] ) {
					$exit_code = $state['exitcode'];
					break;
				}
				usleep( 10000 );
			} while ( microtime( true ) < $deadline );
			if ( null === $exit_code ) {
				proc_terminate( $process, 9 );
				$this->fail( 'Download child exceeded the eight-second deadline.' );
			}
			$body .= stream_get_contents( $pipes[1] );
			$metadata .= stream_get_contents( $pipes[2] );
		} finally {
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			proc_close( $process );
		}
		$this->assertSame( 0, $exit_code, $metadata );
		$result = json_decode( $metadata, true );
		$this->assertIsArray( $result, $metadata );
		$result['body'] = $body;
		return $result;
	}

	private function assert_download( $result, $body, $length ) {
		$this->assertSame( $body, $result['body'] );
		$this->assertNull( $result['redirect'] );
		$this->assertContains( 'Content-Disposition: attachment; filename="episode.mp3";', $result['headers'] );
		$this->assertContains( 'Content-Type: application/force-download', $result['headers'] );
		$length_headers = array_values( array_filter( $result['headers'], function ( $header ) {
			return 0 === stripos( $header, 'Content-Length:' );
		} ) );
		$this->assertSame( false === $length ? array() : array( 'Content-Length: ' . $length ), $length_headers );
	}

	private function assert_redirect( $result, $url ) {
		$this->assertSame( '', $result['body'] );
		$this->assertSame( array( $url, 302 ), $result['redirect'] );
		$this->assertSame( array(), $result['headers'], 'Redirect must not carry download headers.' );
	}

	public function test_local_media_streams_exact_bytes_and_real_length() {
		$url = 'https://example.org/uploads/episode.mp3';
		$body = "local\x00audio\n";
		$result = $this->run_download( array( 'url' => $url, 'local_body' => $body, 'attachment' => true, 'stored_size' => 999999 ) );
		$this->assert_download( $result, $body, strlen( $body ) );
		$this->assertSame( array(), $result['requests'] );
		$this->assertSame( array(), $result['meta_updates'] );
	}

	public function test_empty_local_media_sends_zero_length() {
		$result = $this->run_download( array( 'url' => 'https://example.org/uploads/episode.mp3', 'local_body' => '' ) );
		$this->assert_download( $result, '', 0 );
	}

	public function test_local_attachment_populates_missing_size() {
		$url = 'https://example.org/uploads/episode.mp3';
		$result = $this->run_download( array( 'url' => $url, 'local_body' => 'audio', 'attachment' => true, 'stored_size' => '' ) );
		$this->assert_download( $result, 'audio', 5 );
		$this->assertSame( array( array( 1, 'filesize_raw', 5 ) ), $result['meta_updates'] );
	}

	public function test_local_non_attachment_does_not_populate_missing_size() {
		$url = 'https://example.org/uploads/episode.mp3';
		$result = $this->run_download( array( 'url' => $url, 'local_body' => 'audio', 'attachment' => false, 'stored_size' => '' ) );
		$this->assert_download( $result, 'audio', 5 );
		$this->assertSame( array(), $result['meta_updates'] );
	}

	public function test_approved_host_sends_body_as_download() {
		$url = 'https://castos.com/my episode.mp3';
		$body = "remote\x00audio\n";
		$result = $this->run_download( array(
			'url' => $url, 'response_body' => $body,
			'response_headers' => array( 'HTTP/1.1 200 OK', 'Content-Length: ' . strlen( $body ) ),
		) );
		$this->assert_download( $result, $body, strlen( $body ) );
		$this->assertCount( 1, $result['requests'] );
		$this->assertSame( 'https://castos.com/my%20episode.mp3', $result['requests'][0][0] );
	}

	/** @dataProvider real_http_responses */
	public function test_real_http_opener_reads_response_headers( $response, $download ) {
		$url = 'https://castos.com/a.mp3';
		$result = $this->run_download( array( 'url' => $url, 'socket_response' => $response ) );
		if ( $download ) {
			$this->assert_download( $result, 'abc', 3 );
		} else {
			$this->assert_redirect( $result, $url );
		}
		$this->assertCount( 1, $result['requests'] );
	}

	public static function real_http_responses() {
		return array(
			array( "HTTP/1.1 200 OK\r\nContent-Length: 3\r\nConnection: close\r\n\r\nabc", true ),
			array( "HTTP/1.1 302 Found\r\nLocation: http://{address}/target\r\nContent-Length: 4\r\nConnection: close\r\n\r\nnope", false ),
		);
	}

	/** @dataProvider interrupted_remote_bodies */
	public function test_real_remote_stream_failure_respects_first_byte( $body, $stall ) {
		$url = 'https://castos.com/a.mp3';
		$response = "HTTP/1.1 200 OK\r\nContent-Length: 12\r\nConnection: close\r\n\r\n" . $body;
		$result = $this->run_download( array( 'url' => $url, 'socket_response' => $response, 'stall_before_close' => $stall, 'short_stream_timeout' => true ) );
		$this->assertCount( 1, $result['requests'] );
		if ( '' === $body ) {
			$this->assert_redirect( $result, $url );
		} else {
			$this->assertSame( $body, $result['body'] );
			$this->assertNull( $result['redirect'] );
			$this->assertContains( 'Content-Disposition: attachment; filename="episode.mp3";', $result['headers'] );
		}
	}

	public static function interrupted_remote_bodies() {
		return array(
			'closed before bytes' => array( '', false ),
			'timed out before bytes' => array( '', true ),
			'closed after bytes' => array( 'abc', false ),
			'timed out after bytes' => array( 'abc', true ),
		);
	}

	public function test_unknown_length_remote_closed_before_bytes_redirects() {
		$url = 'https://castos.com/a.mp3';
		$result = $this->run_download( array(
			'url' => $url,
			'socket_response' => "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n",
			'short_stream_timeout' => true,
		) );
		$this->assert_redirect( $result, $url );
		$this->assertCount( 1, $result['requests'] );
	}

	public function test_final_lowercase_length_after_informational_response() {
		$result = $this->run_download( array( 'url' => 'https://castos.com/a.mp3', 'response_body' => 'abc', 'response_headers' => array( 'HTTP/1.1 100 Continue', 'Content-Length: 99', 'HTTP/1.1 200 OK', 'content-length: 3' ) ) );
		$this->assert_download( $result, 'abc', 3 );
	}

	/** @dataProvider unknown_lengths */
	public function test_unknown_or_ambiguous_remote_length_is_omitted( $headers ) {
		$url = 'https://castos.com/a.mp3';
		$result = $this->run_download( array( 'url' => $url, 'response_body' => 'abc', 'response_headers' => $headers ) );
		$this->assert_download( $result, 'abc', false );
	}

	public static function unknown_lengths() {
		return array(
			array( array( 'HTTP/1.1 200 OK' ) ),
			array( array( 'HTTP/1.1 200 OK', 'Content-Length: 3', 'Content-Length: 3' ) ),
			array( array( 'HTTP/1.1 200 OK', 'Content-Length: nope' ) ),
			array( array( 'HTTP/1.1 200 OK', 'Content-Length: 3', 'transfer-encoding: chunked' ) ),
		);
	}

	public function test_unapproved_remote_redirects_without_fetching() {
		$url = 'https://media.example.org/a.mp3';
		$result = $this->run_download( array( 'url' => $url ) );
		$this->assert_redirect( $result, $url );
		$this->assertSame( array(), $result['requests'] );
	}

	/** @dataProvider failed_responses */
	public function test_failed_or_redirecting_proxy_falls_back_cleanly( $config ) {
		$url = 'https://castos.com/a.mp3';
		$result = $this->run_download( array_merge( array( 'url' => $url, 'response_body' => 'response body' ), $config ) );
		$this->assert_redirect( $result, $url );
		$this->assertCount( 1, $result['requests'] );
		$this->assertSame( $url, $result['requests'][0][0] );
	}

	public static function failed_responses() {
		return array(
			array( array( 'open_failure' => true ) ),
			array( array( 'response_headers' => array( 'HTTP/1.1 206 Partial Content' ) ) ),
			array( array( 'response_headers' => array( 'HTTP/1.1 302 Found', 'Location: https://internal.example/a' ) ) ),
		);
	}

	public function test_legacy_filename_only_helper_streams_local_file() {
		$local = $this->run_download( array( 'url' => 'https://example.org/uploads/a.mp3', 'local_body' => 'local', 'legacy' => true ) );
		$this->assert_download( $local, 'local', 5 );
		$this->assertSame( array( true ), $local['legacy_inputs'] );
		$this->assertSame( array(), $local['requests'] );
	}

	public function test_legacy_helper_redirects_approved_remote_without_fetching() {
		$url = 'https://castos.com/a.mp3';
		$result = $this->run_download( array( 'url' => $url, 'legacy' => true, 'response_body' => 'response body', 'response_headers' => array( 'HTTP/1.1 200 OK' ) ) );
		$this->assert_redirect( $result, $url );
		$this->assertSame( array(), $result['requests'] );
		$this->assertSame( array(), $result['helper_calls'] );
	}

	/** @dataProvider stream_failure_cases */
	public function test_stream_failure_before_output_redirects_without_download_headers( $config ) {
		$result = $this->run_download( $config );
		$this->assert_redirect( $result, $config['url'] );
	}

	public static function stream_failure_cases() {
		return array(
			'stream local false' => array( array( 'url' => 'https://example.org/uploads/a.mp3', 'local_body' => 'local', 'helper_mode' => 'false' ) ),
		);
	}

	/** @dataProvider stream_failure_cases */
	public function test_stream_failure_after_output_never_redirects( $config ) {
		$config['helper_mode'] = 'partial';
		$result = $this->run_download( $config );
		$this->assertSame( 'partial', $result['body'] );
		$this->assertNull( $result['redirect'] );
		$this->assertContains( 'Content-Disposition: attachment; filename="episode.mp3";', $result['headers'] );
	}

	/** @dataProvider builtin_failure_cases */
	public function test_builtin_helper_failure_before_output_redirects( $config ) {
		if ( PHP_VERSION_ID < 80000 ) {
			$this->markTestSkipped( 'Disabled functions throw on PHP 8 and later.' );
		}
		$config['disable_fpassthru'] = true;
		$result = $this->run_download( $config );
		$this->assert_redirect( $result, $config['url'] );
	}

	public static function builtin_failure_cases() {
		return array(
			'local' => array( array( 'url' => 'https://example.org/uploads/a.mp3', 'local_body' => 'local' ) ),
		);
	}

}
