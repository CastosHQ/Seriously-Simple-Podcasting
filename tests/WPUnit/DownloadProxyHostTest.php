<?php

namespace Tests\WPUnit;

/** A network-free wrapper: records attempts and always fails to open. */
class DownloadProxyFailingWrapper {
	public $context;
	public static $attempts = array();

	public function stream_open( $path, $mode, $options, &$opened_path ) {
		self::$attempts[] = array( $path, stream_context_get_options( $this->context ) );
		return false;
	}
}

class DownloadProxyHostTest extends \Codeception\TestCase\WPTestCase {

	private function attempt( $url, $extra_hosts = array() ) {
		$filter = function () use ( $extra_hosts ) {
			return $extra_hosts;
		};
		$installed = array();
		DownloadProxyFailingWrapper::$attempts = array();
		add_filter( 'ssp_download_proxy_hosts', $filter );
		try {
			foreach ( array( 'http', 'https' ) as $scheme ) {
				$this->assertTrue( stream_wrapper_unregister( $scheme ) );
				$installed[] = $scheme;
				$this->assertTrue( stream_wrapper_register( $scheme, DownloadProxyFailingWrapper::class ) );
			}
			$method = new \ReflectionMethod( ssp_frontend_controller(), 'open_proxy_download' );
			$method->setAccessible( true );
			$this->assertFalse( $method->invoke( ssp_frontend_controller(), $url ) );
			return DownloadProxyFailingWrapper::$attempts;
		} finally {
			foreach ( array_reverse( $installed ) as $scheme ) {
				if ( in_array( $scheme, stream_get_wrappers(), true ) ) {
					stream_wrapper_unregister( $scheme );
				}
				stream_wrapper_restore( $scheme );
			}
			remove_filter( 'ssp_download_proxy_hosts', $filter );
		}
	}

	/** @dataProvider allowed_urls */
	public function test_allowed_host_opens_without_following_redirects( $url ) {
		$attempts = $this->attempt( $url );
		$this->assertCount( 1, $attempts );
		$this->assertSame( $url, $attempts[0][0] );
		$this->assertSame( 0, $attempts[0][1]['http']['follow_location'] );
		$this->assertSame( 0, $attempts[0][1]['http']['max_redirects'] );
	}

	public static function allowed_urls() {
		return array(
			array( 'https://castos.com/audio.mp3' ),
			array( 'https://episodes.castos.com/audio.mp3' ),
			array( 'https://episodes.seriouslysimplepodcasting.com/audio.mp3' ),
			array( 'https://seriouslysimplepodcasting.s3.amazonaws.com/audio.mp3' ),
			array( 'https://s3.amazonaws.com/seriouslysimplepodcasting/audio.mp3' ),
			array( 'https://s3.amazonaws.com/seriouslysimplepodcasting/my%20episode.mp3' ),
			array( 'https://s3.us-west-001.backblazeb2.com/seriouslysimplepodcasting/audio.mp3' ),
		);
	}

	/** @dataProvider denied_urls */
	public function test_unapproved_url_never_opens( $url ) {
		$this->assertSame( array(), $this->attempt( $url ) );
	}

	public static function denied_urls() {
		return array(
			array( 'http://castos.com/audio.mp3' ),
			array( 'https://evilcastos.com/audio.mp3' ),
			array( 'https://castos.com.example.org/audio.mp3' ),
			array( 'https://user@castos.com/audio.mp3' ),
			array( 'https://s3.amazonaws.com/other/audio.mp3' ),
			array( 'https://s3.us-west-001.backblazeb2.com/other/audio.mp3' ),
			array( 'https://s3.amazonaws.com/seriouslysimplepodcasting/../other/audio.mp3' ),
			array( 'https://s3.amazonaws.com/seriouslysimplepodcasting/%2e%2e/other/audio.mp3' ),
			array( 'https://s3.amazonaws.com/seriouslysimplepodcasting-other/audio.mp3' ),
			array( 'https://s3.us-west-001.backblazeb2.com/seriouslysimplepodcasting/%252e%252e/other/audio.mp3' ),
		);
	}

	public function test_filter_allows_only_exact_https_host() {
		$hosts = array( 'Media.Example.org' );
		$this->assertCount( 1, $this->attempt( 'https://media.example.org/audio.mp3', $hosts ) );
		$this->assertSame( array(), $this->attempt( 'https://sub.media.example.org/audio.mp3', $hosts ) );
		$this->assertSame( array(), $this->attempt( 'https://media.example.org.evil.test/audio.mp3', $hosts ) );
		$this->assertSame( array(), $this->attempt( 'http://media.example.org/audio.mp3', $hosts ) );
	}
}
