<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Handlers\Feed_Handler;
use SeriouslySimplePodcasting\Renderers\Renderer;

/**
 * Tests Feed_Handler::maybe_protect_private_feed().
 */
class FeedPrivateProtectionTest extends \Codeception\TestCase\WPTestCase {

	private const SERIES_ID = 987;

	/** @var callable|null */
	private $force_no;

	protected function tearDown(): void {
		if ( $this->force_no ) {
			remove_filter( 'ssp_get_setting', $this->force_no, 99 );
			$this->force_no = null;
		}
		delete_option( 'ss_podcasting_is_podcast_private_' . self::SERIES_ID );
		parent::tearDown();
	}

	public function test_private_series_renders_no_access_feed(): void {
		update_option( 'ss_podcasting_is_podcast_private_' . self::SERIES_ID, 'yes' );

		$rendered = array();
		$renderer = $this->getMockBuilder( Renderer::class )->onlyMethods( array( 'render' ) )->getMock();
		$renderer->expects( $this->once() )->method( 'render' )->willReturnCallback(
			static function ( $path ) use ( &$rendered ) {
				$rendered[] = $path;
				// Interrupt before the handler calls exit.
				throw new \RuntimeException( 'Feed rendered' );
			}
		);

		try {
			$this->handler( $renderer )->maybe_protect_private_feed( self::SERIES_ID );
			$this->fail( 'Expected the no-access feed to be rendered.' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'Feed rendered', $exception->getMessage() );
		}

		$this->assertSame( array( 'feed/feed-no-access' ), $rendered );
	}

	public function test_public_series_returns_without_rendering(): void {
		update_option( 'ss_podcasting_is_podcast_private_' . self::SERIES_ID, 'no' );

		$renderer = $this->getMockBuilder( Renderer::class )->onlyMethods( array( 'render' ) )->getMock();
		$renderer->expects( $this->never() )->method( 'render' );

		$this->handler( $renderer )->maybe_protect_private_feed( self::SERIES_ID );
	}

	public function test_private_series_forced_public_by_filter_returns_without_rendering(): void {
		update_option( 'ss_podcasting_is_podcast_private_' . self::SERIES_ID, 'yes' );
		$this->force_no = static function () {
			return 'no';
		};
		add_filter( 'ssp_get_setting', $this->force_no, 99 );

		$renderer = $this->getMockBuilder( Renderer::class )->onlyMethods( array( 'render' ) )->getMock();
		$renderer->expects( $this->never() )->method( 'render' );

		$this->handler( $renderer )->maybe_protect_private_feed( self::SERIES_ID );
	}

	private function handler( $renderer ) {
		return new Feed_Handler( ssp_app()->get_settings_handler(), $renderer );
	}
}
