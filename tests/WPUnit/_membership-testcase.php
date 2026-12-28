<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Integrations\Lifterlms\LifterLMS_Integrator;
use SeriouslySimplePodcasting\Integrations\Memberpress\Memberpress_Integrator;
use SeriouslySimplePodcasting\Integrations\Paid_Memberships_Pro\Paid_Memberships_Pro_Integrator;
use SeriouslySimplePodcasting\Integrations\Woocommerce\WC_Memberships_Integrator;

require_once __DIR__ . '/_membership-stubs.php';

class MembershipFileReached extends \RuntimeException {}

/** Lets a test start an integration through its public init method, with a fresh instance each time. */
trait MembershipFixture {
	public $available_levels = array( 2, 3 );

	public function __construct( $castos_podcasts = array() ) {
		$this->castos_podcasts = $castos_podcasts;
	}

	protected function check_dependencies( $classes, $functions = array() ) {
		return true;
	}

	protected function needs_extended_integration_settings() {
		return true;
	}

	public function settings() {
		return $this->get_integration_settings();
	}
}

class PMPro_Fixture extends Paid_Memberships_Pro_Integrator {
	use MembershipFixture;

	protected function get_membership_levels() {
		return ssp_test_objects( $this->available_levels );
	}
}

class Memberpress_Fixture extends Memberpress_Integrator {
	use MembershipFixture;

	protected function get_membership_levels() {
		return ssp_test_objects( $this->available_levels, 'post_title' );
	}

	protected function get_user_level_ids( $user_id ) {
		return ssp_test_data( 'levels', $user_id );
	}
}

class LifterLMS_Fixture extends LifterLMS_Integrator {
	use MembershipFixture;

	protected function get_courses() {
		return $this->available_levels ? ssp_test_objects( $this->available_levels, 'post_title' ) : parent::get_courses();
	}
}

class WC_Memberships_Fixture extends WC_Memberships_Integrator {
	use MembershipFixture;

	protected function get_membership_levels() {
		return $this->available_levels ? ssp_test_objects( $this->available_levels ) : parent::get_membership_levels();
	}
}

/** Shared setup of the membership tests. WPTestCase itself resets hooks, options, the query, the user and the screen. */
abstract class MembershipTestCase extends \Codeception\TestCase\WPTestCase {
	const TOKEN        = 'membership-test-token';
	const INTEGRATIONS = array(
		'pmpro'       => array( PMPro_Fixture::class, 'pmpro', 'series_%d_pmpro_levels', 'lvl_' ),
		'memberpress' => array( Memberpress_Fixture::class, 'memberpress', 'series_%d_memberpress_levels', 'lvl_' ),
		'lifterlms'   => array( LifterLMS_Fixture::class, 'lifterlms', 'series_%d_lifterlms_courses', 'course_' ),
		'woocommerce' => array( WC_Memberships_Fixture::class, 'wcmps', 'series_%d_wcmps_levels', 'lvl_' ),
	);

	protected $integrator;
	protected $file_url;
	private $kept;

	protected function setUp(): void {
		parent::setUp();
		$this->kept = array( $_SERVER, $GLOBALS['wp_rest_server'] ?? null, error_reporting() );
		foreach ( array( 'levels', 'own_levels', 'mepr_rules', 'denied_caps' ) as $name ) {
			$GLOBALS[ 'ssp_test_' . $name ] = array();
		}
		$GLOBALS['ssp_test_integrations_active'] = true;
		$GLOBALS['wp_rest_server']               = null;
		ssp_app()->get_service( 'cpt_podcast_handler' )->register_post_type();
		ssp_app()->series_controller->register_taxonomy();
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		add_filter( 'wp_die_json_handler', array( $this, 'get_wp_die_handler' ) );
		add_filter( 'user_has_cap', array( $this, 'grant_woocommerce_caps' ), 10, 3 );
	}

	protected function tearDown(): void {
		foreach ( array( 'levels', 'own_levels', 'mepr_rules', 'denied_caps', 'integrations_active' ) as $name ) {
			unset( $GLOBALS[ 'ssp_test_' . $name ] );
		}
		parent::tearDown();
		list( $_SERVER, $GLOBALS['wp_rest_server'], $errors ) = $this->kept;
		error_reporting( $errors );
	}

	public function integrations() {
		$cases = array();
		foreach ( array_keys( self::INTEGRATIONS ) as $integration ) {
			$cases[ $integration ] = array( $integration );
		}
		return $cases;
	}

	/** Starts an integration like the plugin does and requires level 2 for the series. */
	protected function activate( $integration, $series ) {
		list( $class, $option ) = self::INTEGRATIONS[ $integration ];
		update_option( 'ss_podcasting_enable_' . $option . '_integration', 'on' );
		$this->require_level( $integration, $series, 2 );
		$this->integrator = new $class();
		$this->integrator->init( $this->app_property( 'feed_handler' ), null, null, null );
		if ( 'woocommerce' === $integration ) {
			$this->integrator->late_init();
		}
	}

	protected function require_level( $integration, $series, $level ) {
		list( , , $option, $prefix ) = self::INTEGRATIONS[ $integration ];
		update_option( 'ss_podcasting_' . sprintf( $option, $series ), array( $prefix . $level ) );
	}

	/** Restricts an episode in the membership plugin itself. */
	protected function restrict_in_plugin( $episode, $levels = array( 3 ) ) {
		$GLOBALS['ssp_test_own_levels'][ $episode ] = $levels;
		foreach ( $levels as $level ) {
			$GLOBALS['ssp_test_mepr_rules'][ $episode ][] = array( 'levels' => array( $level ) );
		}
	}

	/** Grants the WooCommerce Memberships page permissions, except the ones a test denies for a post. */
	public function grant_woocommerce_caps( $caps, $requested, $args ) {
		if ( 0 === strpos( $args[0], 'wc_memberships_view_' ) ) {
			$denied = $GLOBALS['ssp_test_denied_caps'][ $args[0] ] ?? array();
			foreach ( $requested as $cap ) {
				$caps[ $cap ] = ! in_array( $args[2], $denied, true );
			}
		}
		return $caps;
	}

	protected function login( $caller, $levels = array( 2 ) ) {
		if ( 'visitor' === $caller ) {
			wp_set_current_user( 0 );
			return;
		}
		$user = self::factory()->user->create( array( 'role' => in_array( $caller, array( 'editor', 'author' ), true ) ? $caller : 'subscriber' ) );
		wp_set_current_user( $user );
		if ( 'member' === $caller ) {
			$this->set_levels( $levels );
		}
	}

	protected function set_levels( $levels ) {
		$GLOBALS['ssp_test_levels'][ get_current_user_id() ] = $levels;
	}

	protected function create_series( $args = array() ) {
		return self::factory()->term->create( array_merge( array( 'taxonomy' => ssp_series_taxonomy() ), $args ) );
	}

	protected function create_episode( $title, $series, $args = array() ) {
		$defaults = array(
			'post_type'   => SSP_CPT_PODCAST,
			'post_status' => 'publish',
			'post_title'  => $title,
		);
		$episode  = self::factory()->post->create( array_merge( $defaults, $args ) );
		wp_set_object_terms( $episode, (array) $series, ssp_series_taxonomy() );
		update_post_meta( $episode, 'audio_file', $this->audio_url( $title ) );
		return $episode;
	}

	protected function audio_url( $title ) {
		return 'https://media.castos.com/' . $title . '.mp3';
	}

	/** Requests a file through the download handler. Returns its URL, or the error code when refused. */
	protected function request_file( $episode, $ref = '' ) {
		global $wp_query;
		$wp_query->query_vars['podcast_episode'] = $episode;
		$wp_query->query_vars['podcast_ref']     = $ref;
		add_filter( 'ssp_enclosure_url', array( $this, 'stop_at_file' ), PHP_INT_MAX );
		$this->file_url = null;
		try {
			ssp_frontend_controller()->download_file();
		} catch ( MembershipFileReached $exception ) {
			return $this->file_url;
		} catch ( \WPDieException $exception ) {
			return $exception->getCode();
		}
		$this->fail( 'The request was not handled.' );
	}

	public function stop_at_file( $url ) {
		$this->file_url = $url;
		throw new MembershipFileReached();
	}

	protected function app_property( $name ) {
		$property = new \ReflectionProperty( \SeriouslySimplePodcasting\Controllers\App_Controller::class, $name );
		$property->setAccessible( true );
		return $property->getValue( ssp_app() );
	}
}
