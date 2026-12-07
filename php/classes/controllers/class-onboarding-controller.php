<?php
/**
 * Onboarding controller class file.
 *
 * @package Seriously Simple Podcasting
 */

namespace SeriouslySimplePodcasting\Controllers;

use SeriouslySimplePodcasting\Handlers\CPT_Podcast_Handler;
use SeriouslySimplePodcasting\Handlers\Onboarding_Import_Handler;
use SeriouslySimplePodcasting\Handlers\RSS_Import_Handler;
use SeriouslySimplePodcasting\Handlers\Roles_Handler;
use SeriouslySimplePodcasting\Handlers\Settings_Handler;
use SeriouslySimplePodcasting\Renderers\Renderer;
use SeriouslySimplePodcasting\Traits\Useful_Variables;
use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SSP Onboarding Controller
 *
 * @author      Serhiy Zakharchenko
 * @category    Class
 * @package     SeriouslySimplePodcasting/Controllers
 * @since       5.7.0
 */
class Onboarding_Controller {

	use Useful_Variables;

	const STEPS_NUMBER = 5;

	const ONBOARDING_BASE_SLUG = 'ssp-onboarding';

	/**
	 * Renderer instance.
	 *
	 * @var Renderer
	 */
	protected $renderer;

	/**
	 * Settings handler instance.
	 *
	 * @var Settings_Handler
	 */
	protected $settings_handler;

	/**
	 * Prepares and targets an import started from the wizard.
	 *
	 * @var Onboarding_Import_Handler
	 */
	protected $import_handler;

	/**
	 * Onboarding_Controller constructor.
	 *
	 * @param Renderer         $renderer         Renderer instance for rendering views.
	 * @param Settings_Handler $settings_handler Handler for plugin settings.
	 */
	public function __construct( $renderer, $settings_handler ) {
		$this->renderer         = $renderer;
		$this->settings_handler = $settings_handler;
		$this->import_handler   = new Onboarding_Import_Handler();

		$this->init_useful_variables();

		add_action( 'admin_menu', array( $this, 'register_pages' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_action( 'activated_plugin', array( $this, 'maybe_start_onboarding' ) );
		add_action( 'admin_init', array( $this, 'fix_deprecated_warning' ) );
	}

	/**
	 * Fix PHP deprecated warning for new WordPress installations on the first onboarding step.
	 *
	 * @return void
	 */
	public function fix_deprecated_warning() {
		$page = filter_input( INPUT_GET, 'page' );
		if ( $page && ( false !== strpos( $page, self::ONBOARDING_BASE_SLUG ) ) ) {
			global $title;
			if ( ! isset( $title ) ) {
				$title = '';
			}
		}
	}

	public function maybe_start_onboarding( $plugin ) {
		if ( $plugin !== plugin_basename( $this->file ) || wp_doing_ajax() ) {
			return;
		}
		if ( ! ssp_onboarded() ) {
			wp_redirect( admin_url( sprintf( 'admin.php?page=%s-1', self::ONBOARDING_BASE_SLUG ) ) );
			exit();
		}
	}

	/**
	 * Checks whether the current screen is an onboarding page.
	 *
	 * @return bool
	 */
	public static function is_onboarding_screen() {
		$screen = get_current_screen();

		return $screen && false !== strpos( $screen->base, self::ONBOARDING_BASE_SLUG );
	}

	public function enqueue_scripts() {
		if ( self::is_onboarding_screen() ) {
			wp_enqueue_media();
			wp_enqueue_script(
				'ssp-onboarding',
				esc_url( $this->assets_url . 'admin/js/onboarding' . $this->script_suffix . '.js' ),
				array(
					'jquery',
				),
				$this->version
			);
			wp_localize_script(
				'ssp-onboarding',
				'sspOnboarding',
				array( 'i18n' => $this->get_script_strings() )
			);
		}
	}

	/**
	 * Returns the strings the import branch renders from JavaScript.
	 *
	 * @since 3.18.0
	 *
	 * @return string[]
	 */
	protected function get_script_strings() {
		return array(
			// translators: %d is the number of episodes found in the feed.
			'episodesFound' => __( '%d episodes found', 'seriously-simple-podcasting' ),
			'episodeFound'  => __( '1 episode found', 'seriously-simple-podcasting' ),
			// translators: %1$d is the episode being imported, %2$d the total number of episodes.
			'importingItem' => __( 'Importing episode %1$d of %2$d…', 'seriously-simple-podcasting' ),
			'finishingUp'   => __( 'Finishing up…', 'seriously-simple-podcasting' ),
			'checkFailed'   => __( 'We could not check that feed just now. Please try again.', 'seriously-simple-podcasting' ),
			'startFailed'   => __( 'We could not start the import just now. Please try again.', 'seriously-simple-podcasting' ),
			'importFailed'  => __( 'The import could not be reached. Check your connection and try again.', 'seriously-simple-podcasting' ),
			'importStalled' => __( 'The import stopped adding episodes. Retry to pick it up from where it stopped.', 'seriously-simple-podcasting' ),
			'noCoverArt'    => __( 'This feed has no cover art. You can add one in the next step.', 'seriously-simple-podcasting' ),
			'coverFailed'   => __( 'The cover art could not be previewed. We will still try to import it.', 'seriously-simple-podcasting' ),
		);
	}

	public function register_pages() {
		if ( ! ssp_onboarded() ) {
			add_submenu_page(
				'edit.php?post_type=' . SSP_CPT_PODCAST,
				__( 'Onboarding Wizard', 'seriously-simple-podcasting' ),
				__( 'Onboarding Wizard', 'seriously-simple-podcasting' ),
				'manage_podcast',
				'ssp-onboarding-1',
				array( $this, 'step_1' ),
				0
			);
		}

		for ( $page_number = 1; $page_number <= self::STEPS_NUMBER; $page_number++ ) {
			$this->register_page(
				'Onboarding wizard',
				$this->get_page_slug( $page_number ),
				array(
					$this,
					sprintf( 'step_%s', $page_number ),
				)
			);
		}
	}

	/**
	 * @param string   $title
	 * @param string   $slug
	 * @param callable $callable
	 */
	protected function register_page( $title, $slug, $callable ) {
		add_submenu_page( '', __( $title, 'seriously-simple-podcasting' ), __( $title, 'seriously-simple-podcasting' ), Roles_Handler::MANAGE_PODCAST, $slug, $callable );
	}

	protected function maybe_update_feed_title() {
		$series_id = $this->get_target_series_id();
		$title     = ssp_get_option( 'data_title', '', $series_id );
		if ( ! $title ) {
			$title = $this->settings_handler->get_feed_title( $series_id );
			$title = $title ?: __( 'My First Show', 'seriously-simple-podcasting' );
			ssp_update_option( 'data_title', $title, $series_id );
		}
	}

	public function step_1() {
		$import    = filter_input( INPUT_GET, 'import' );
		$is_import = ! empty( $import );

		// Leaving the import branch clears its target so later wizard steps use the
		// site's default podcast again.
		if ( '0' === $import ) {
			Onboarding_Import_Handler::forget_target_series();
			RSS_Import_Handler::reset_import_data();
		}

		// The import supplies the title, so do not save the usual placeholder.
		if ( ! $is_import ) {
			$this->maybe_update_feed_title();
		}

		$data = array(
			'is_import'  => $is_import,
			'import_url' => add_query_arg( 'import', 1, $this->get_step_url( 1 ) ),
			'cancel_url' => add_query_arg( 'import', 0, $this->get_step_url( 1 ) ),
			'ajax_url'   => admin_url( 'admin-ajax.php' ),
			'ajax_nonce' => wp_create_nonce( 'ss_podcasting_import' ),
		);

		$this->render(
			array_merge( $data, $this->get_step_data( 1 ) ),
			'onboarding/step-1'
		);
	}

	public function step_2() {
		$this->save_step( 1 );
		$this->render( $this->get_step_data( 2 ), 'onboarding/step-2' );
	}

	public function step_3() {
		$this->save_step( 2 );

		$categories    = $this->get_feed_settings( 'data_category' );
		$subcategories = $this->get_feed_settings( 'data_subcategory' );

		$data = compact( 'categories', 'subcategories' );

		$this->render( array_merge( $data, $this->get_step_data( 3 ) ), 'onboarding/step-3' );
	}

	public function step_4() {
		$this->save_step( 3 );
		$this->render( $this->get_step_data( 4 ), 'onboarding/step-4' );
	}

	public function step_5() {
		$this->save_step( 4 );
		$this->render( $this->get_step_data( 5 ), 'onboarding/step-5' );
	}

	/**
	 * @param string $settings_id
	 *
	 * @return array
	 */
	protected function get_feed_settings( $settings_id ) {
		$settings = $this->settings_handler->settings_fields();
		$fields   = $settings['feed-details']['fields'];

		foreach ( $fields as $field ) {
			if ( $settings_id == $field['id'] ) {
				return $field;
			}
		}

		return array();
	}

	/**
	 * @param int $step_number Step number.
	 *
	 * @return array
	 */
	protected function get_step_data( $step_number ) {

		$data = array(
			'step_number' => $step_number,
		);

		$step_urls = array();
		for ( $page_number = 1; $page_number <= self::STEPS_NUMBER; $page_number++ ) {
			$step_urls[ $page_number ] = $this->get_step_url( $page_number );
		}
		$data['step_urls'] = $step_urls;
		$data['steps']     = $this->get_step_labels();
		$data['imported']  = $this->has_imported_podcast();
		$series_id         = ( 4 === $step_number ) ? 0 : $this->get_target_series_id();

		foreach ( $this->get_step_fields( $step_number ) as $field_name ) {
			$data[ $field_name ] = ssp_get_option( $field_name, '', $series_id );
		}

		return $data;
	}


	/**
	 * @param int $step_number
	 *
	 * @return string
	 */
	protected function get_step_url( $step_number ) {
		return admin_url( 'admin.php?page=' . $this->get_page_slug( $step_number ) );
	}

	/**
	 * @param int $step_number Step number.
	 *
	 * @return string[]
	 */
	protected function get_step_fields( $step_number ) {
		$map = $this->get_step_fields_map();

		return $map[ $step_number ];
	}

	/**
	 * @return \string[][]
	 */
	protected function get_step_fields_map() {
		return array(
			1 => array( 'data_title', 'data_description' ),
			2 => array( 'data_image' ),
			3 => array( 'data_category', 'data_subcategory' ),
			4 => array( 'podmotor_account_email', 'podmotor_account_api_token' ),
			5 => array(),
		);
	}

	/**
	 * @param int $step_number
	 */
	protected function save_step( $step_number ) {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'ssp_onboarding_' . $step_number ) ) {
			return;
		}

		$target_series_id = $this->get_target_series_id();

		$series_id = ( 4 === $step_number ) ? 0 : $target_series_id;
		foreach ( $this->get_step_fields( $step_number ) as $field_id ) {
			$val = isset( $_POST[ $field_id ] ) && is_scalar( $_POST[ $field_id ] )
				? wp_strip_all_tags( wp_unslash( $_POST[ $field_id ] ) )
				: '';

			if ( $val ) {
				ssp_update_option( $field_id, $val, $series_id );
			}
		}

		if ( 1 === $step_number ) {
			$this->update_series_name( $target_series_id );
			ssp_add_option( 'series_slug', CPT_Podcast_Handler::DEFAULT_SERIES_SLUG );
		}
	}

	/**
	 * Returns the podcast the wizard is working on — the imported one after an
	 * import, the site default otherwise.
	 *
	 * @since 3.18.0
	 *
	 * @return int
	 */
	protected function get_target_series_id() {
		return $this->import_handler->get_target_series_id();
	}

	/**
	 * Whether the wizard's podcast came from an RSS import.
	 *
	 * @since 3.18.0
	 *
	 * @return bool
	 */
	protected function has_imported_podcast() {
		$target = (int) get_option( Onboarding_Import_Handler::TARGET_SERIES_OPTION, 0 );

		// A target that no longer resolves falls back to the default podcast, and
		// the wizard must stop calling itself imported when it does.
		return $target && $target === $this->get_target_series_id();
	}

	/**
	 * Returns the step track labels, keyed by step number.
	 *
	 * @since 3.18.0
	 *
	 * @return string[]
	 */
	protected function get_step_labels() {
		return array(
			1 => __( 'Start', 'seriously-simple-podcasting' ),
			2 => __( 'Cover', 'seriously-simple-podcasting' ),
			3 => __( 'Categories', 'seriously-simple-podcasting' ),
			4 => __( 'Hosting', 'seriously-simple-podcasting' ),
			5 => __( 'Done!', 'seriously-simple-podcasting' ),
		);
	}

	/**
	 * @param int $series_id
	 *
	 * @return array|WP_Error
	 */
	protected function update_series_name( $series_id ) {
		$series = get_term_by( 'id', $series_id, ssp_series_taxonomy() );
		$name   = ssp_get_option( 'data_title', get_bloginfo( 'name' ), $series_id );
		$slug   = wp_unique_term_slug( sanitize_title( $name ), $series );

		return wp_update_term(
			$series_id,
			ssp_series_taxonomy(),
			array(
				'name' => $name,
				'slug' => $slug,
			)
		);
	}

	/**
	 * @param int $page_number
	 *
	 * @return string
	 */
	protected function get_page_slug( $page_number ) {
		return sprintf( '%s-%d', self::ONBOARDING_BASE_SLUG, $page_number );
	}

	/**
	 * @param array  $data Template data.
	 * @param string $template Template path.
	 */
	protected function render( $data, $template ) {
		echo $this->renderer->render_deprecated( $data, $template );
	}
}
