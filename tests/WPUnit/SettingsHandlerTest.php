<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Handlers\Settings_Handler;
use SeriouslySimplePodcasting\Renderers\Settings_Renderer;

class SettingsHandlerTest extends \Codeception\TestCase\WPTestCase {

	protected Settings_Handler $handler;
	protected int $default_series_id;

	protected function setUp(): void {
		parent::setUp();
		$this->handler           = new Settings_Handler();
		$this->default_series_id = ssp_get_default_series_id();
	}

	protected function tearDown(): void {
		unregister_setting( 'ss_podcasting', 'ss_podcasting_protection_password' );
		parent::tearDown();
	}

	/**
	 * @covers \SeriouslySimplePodcasting\Handlers\Settings_Handler::get_podcasts_list
	 */
	public function testGetPodcastsListAppendsDefaultLabel() {
		$list         = $this->callGetPodcastsList();
		$default_name = $list[ $this->default_series_id ] ?? null;

		$this->assertNotNull( $default_name, 'Default podcast should be in the list' );
		$this->assertStringContainsString( '(default)', $default_name );
	}

	/**
	 * The Hosting list uses a podcast's feed title when one is stored.
	 */
	public function testGetPodcastsListUsesFeedTitle() {
		$series_id = $this->factory()->term->create(
			array(
				'taxonomy' => ssp_series_taxonomy(),
				'name'     => 'Podcast Term Name',
			)
		);
		ssp_update_option( 'data_title', 'Imported Feed Title', $series_id );

		$list = $this->callGetPodcastsList();

		$this->assertSame( 'Imported Feed Title', $list[ $series_id ] );
	}

	/**
	 * The Hosting list falls back to the term name when the feed title is empty.
	 */
	public function testGetPodcastsListFallsBackToTermName() {
		$series_id = $this->factory()->term->create(
			array(
				'taxonomy' => ssp_series_taxonomy(),
				'name'     => 'Podcast Term Fallback',
			)
		);
		ssp_update_option( 'data_title', '', $series_id );

		$list = $this->callGetPodcastsList();

		$this->assertSame( 'Podcast Term Fallback', $list[ $series_id ] );
	}

	/**
	 * Regression test: get_podcasts_list() must not mutate the WP_Term objects shared
	 * with the wp_cache. Previously it did `$podcast->name = ssp_get_default_series_name(...)`,
	 * which poisoned the cache so that render_feed_link() would call the same function again
	 * on an already-decorated name, producing "Name (default) (default)".
	 *
	 * @covers \SeriouslySimplePodcasting\Handlers\Settings_Handler::get_podcasts_list
	 */
	public function testGetPodcastsListDoesNotMutateTermName() {
		$original_name = get_term( $this->default_series_id, ssp_series_taxonomy() )->name;

		$this->callGetPodcastsList();

		$podcasts = ssp_get_podcasts();
		foreach ( $podcasts as $podcast ) {
			if ( $podcast->term_id === $this->default_series_id ) {
				$this->assertSame(
					$original_name,
					$podcast->name,
					'get_podcasts_list() must not modify the WP_Term name in the object cache'
				);
				return;
			}
		}

		$this->fail( 'Default podcast not found in ssp_get_podcasts()' );
	}

	/**
	 * Regression test: after get_podcasts_list() runs, rendering the feed link must show
	 * "(default)" exactly once — not twice.
	 *
	 * @covers \SeriouslySimplePodcasting\Renderers\Settings_Renderer::render_feed_link
	 */
	public function testFeedLinkDoesNotShowDefaultLabelTwice() {
		$this->callGetPodcastsList();

		$render_feed_link = new \ReflectionMethod( Settings_Renderer::instance(), 'render_feed_link' );
		$render_feed_link->setAccessible( true );
		$html = $render_feed_link->invoke( Settings_Renderer::instance() );

		$this->assertSame(
			1,
			substr_count( $html, '(default)' ),
			'Feed link HTML must contain "(default)" exactly once'
		);
	}

	/**
	 * An updated credential is stored in the current format.
	 */
	public function testUpdatedCredentialIsStoredInCurrentFormat() {
		$option_name = 'ss_podcasting_protection_password';
		update_option( $option_name, 'stored-entry' );
		$this->registerPasswordSanitizer();

		$credential = 'replacement-entry';
		update_option( $option_name, $credential );

		$stored_value = get_option( $option_name );
		$this->assertNotSame( '75e74fd4c8b18985d6af6900310ff289', $stored_value, 'The stored value uses the current format.' );
		$this->assertTrue( wp_check_password( $credential, $stored_value ) );
	}

	/**
	 * An empty field leaves the stored value unchanged.
	 */
	public function testBlankCredentialLeavesStoredValueUnchanged() {
		$option_name  = 'ss_podcasting_protection_password';
		$stored_value = wp_hash_password( 'saved-entry' );
		update_option( $option_name, $stored_value );
		$this->registerPasswordSanitizer();

		update_option( $option_name, '' );

		$this->assertSame( $stored_value, get_option( $option_name ) );
	}

	/**
	 * An initial credential is stored in the current format.
	 */
	public function testInitialCredentialIsStoredInCurrentFormat() {
		$option_name = 'ss_podcasting_protection_password';
		$credential  = 'initial-entry';
		delete_option( $option_name );
		$this->registerPasswordSanitizer();

		update_option( $option_name, $credential );

		$stored_value = get_option( $option_name );
		$this->assertNotSame( 'd765649e831f2eb3b10501380bfb1790', $stored_value, 'The stored value uses the current format.' );
		$this->assertTrue( wp_check_password( $credential, $stored_value ) );
	}

	protected function registerPasswordSanitizer(): void {
		register_setting(
			'ss_podcasting',
			'ss_podcasting_protection_password',
			array( $this->handler, 'encode_password' )
		);
	}

	protected function callGetPodcastsList(): array {
		$method = new \ReflectionMethod( $this->handler, 'get_podcasts_list' );
		$method->setAccessible( true );
		return $method->invoke( $this->handler );
	}
}
