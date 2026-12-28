<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Controllers\Settings_Controller;
use SeriouslySimplePodcasting\Renderers\Settings_Renderer;

require_once __DIR__ . '/_membership-testcase.php';

/** Saving an integration's settings screen keeps the levels a podcast requires. */
class MembershipSettingsTest extends MembershipTestCase {
	private $series;
	private $option;

	protected function setUp(): void {
		parent::setUp();
		$this->series = $this->create_series( array( 'name' => 'Settings series' ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp_settings_sections']['ss_podcasting'], $GLOBALS['wp_settings_fields']['ss_podcasting'], $GLOBALS['new_allowed_options']['ss_podcasting'] );
		parent::tearDown();
	}

	public function screens() {
		$cases = array();
		foreach ( array_keys( self::INTEGRATIONS ) as $integration ) {
			$cases[ "$integration unprotected" ] = array( $integration, array( 'is_feed_protected' => false ) );
		}
		$cases['Castos unreachable'] = array( 'pmpro', null );
		$cases['protected']          = array( 'pmpro', array( 'is_feed_protected' => true ) );
		return $cases;
	}

	/** @dataProvider screens */
	public function test_stored_levels_are_kept_and_removable( $integration, $castos_podcast ) {
		$prefix = self::INTEGRATIONS[ $integration ][3];
		$stored = array( $prefix . 2, $prefix . 3 );
		$screen = $this->open_screen( $integration, $castos_podcast, $stored );
		$this->assertSame( $stored, $this->selected( $screen ) );
		$this->save( $screen );
		$this->assertSame( $stored, get_option( $this->option ) );
		$this->save( $screen, array( $prefix . 3 ) );
		$this->assertSame( array( $prefix . 3 ), get_option( $this->option ) );
		$this->save( $screen, array() );
		$this->assertEmpty( get_option( $this->option ) );
	}

	/** @dataProvider integrations */
	public function test_stored_level_that_is_no_longer_offered_is_kept( $integration ) {
		$stored = array( self::INTEGRATIONS[ $integration ][3] . 98765 );
		$screen = $this->open_screen( $integration, array( 'is_feed_protected' => true ), $stored, array() );
		$this->assertSame( $stored, $this->selected( $screen ) );
		$this->save( $screen );
		$this->assertSame( $stored, get_option( $this->option ) );
	}

	public function test_podcast_must_be_private_in_castos_first() {
		$screen = $this->open_screen( 'pmpro', array( 'is_feed_protected' => false ), array() );
		$this->assertStringContainsString( 'Please first make this podcast private in your Castos dashboard', $screen->document->textContent );
		$this->assertCount( 0, $screen->query( '//select' ) );
	}

	public function test_series_is_not_listed_with_nothing_to_select() {
		$screen = $this->open_screen( 'memberpress', array( 'is_feed_protected' => true ), array(), array() );
		$this->assertStringNotContainsString( 'Settings series', $screen->document->textContent );
	}

	public function test_lifterlms_offers_every_published_course() {
		register_post_type( 'course' );
		$courses = self::factory()->post->create_many( 7, array( 'post_type' => 'course' ) );
		$screen  = $this->open_screen( 'lifterlms', array( 'is_feed_protected' => true ), array(), array() );
		unregister_post_type( 'course' );
		$offered = array();
		foreach ( $screen->query( '//select/option' ) as $option ) {
			$offered[] = (int) str_replace( 'course_', '', $option->getAttribute( 'value' ) );
		}
		$this->assertEqualsCanonicalizing( $courses, $offered );
	}

	/** Registers and renders the settings of an integration. */
	private function open_screen( $integration, $castos_podcast, $stored, $available_levels = array( 2, 3 ) ) {
		list( $class, $enable, $option ) = self::INTEGRATIONS[ $integration ];
		$this->option = 'ss_podcasting_' . sprintf( $option, $this->series );
		update_option( 'ss_podcasting_enable_' . $enable . '_integration', 'on' );
		update_option( $this->option, $stored );
		$fixture = new $class( $castos_podcast ? array( $castos_podcast + array( 'series_id' => $this->series ) ) : array() );
		$fixture->available_levels = $available_levels;

		$controller = new class( Settings_Renderer::instance() ) extends Settings_Controller {
			public function __construct( $renderer ) {
				$this->settings_base     = self::SETTINGS_BASE;
				$this->settings_renderer = $renderer;
			}

			public function register( $settings ) {
				$this->register_settings_section( 'integrations', $settings );
			}
		};
		$controller->register( $fixture->settings() );

		ob_start();
		do_settings_fields( 'ss_podcasting', 'integrations' );
		$document = new \DOMDocument();
		$errors   = libxml_use_internal_errors( true );
		$document->loadHTML( '<html><body><form>' . ob_get_clean() . '</form></body></html>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $errors );
		return new \DOMXPath( $document );
	}

	private function selected( $screen ) {
		$values = array();
		foreach ( $screen->query( '//select[@name="' . $this->option . '[]"]/option[@selected]' ) as $option ) {
			$values[] = $option->getAttribute( 'value' );
		}
		return $values;
	}

	/** Saves like wp-admin/options.php: every registered option is updated, with null when the screen has no value for it. */
	private function save( $screen, $selected = null ) {
		$posted = array();
		foreach ( $screen->query( '//input[@name][not(@type="checkbox") or @checked]' ) as $input ) {
			$posted[ $input->getAttribute( 'name' ) ] = $input->getAttribute( 'value' );
		}
		$selected = $selected ?? $this->selected( $screen );
		if ( $selected && $screen->query( '//select[@name="' . $this->option . '[]"]' )->length ) {
			$posted[ $this->option ] = $selected;
		}
		foreach ( $GLOBALS['new_allowed_options']['ss_podcasting'] as $option ) {
			update_option( $option, $posted[ $option ] ?? null );
		}
	}
}
