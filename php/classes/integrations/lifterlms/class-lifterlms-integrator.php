<?php
/**
 * Lifter LMS integrator.
 *
 * @package Seriously Simple Podcasting
 * @since 2.12.0
 */

namespace SeriouslySimplePodcasting\Integrations\LifterLMS;

use SeriouslySimplePodcasting\Handlers\Castos_Handler;
use SeriouslySimplePodcasting\Handlers\Feed_Handler;
use SeriouslySimplePodcasting\Helpers\Log_Helper;
use SeriouslySimplePodcasting\Integrations\Abstract_Integrator;
use SeriouslySimplePodcasting\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lifter LMS integrator.
 *
 * @author Sergiy Zakharchenko
 * @package SeriouslySimplePodcasting
 * @since 2.12.0
 */
class LifterLMS_Integrator extends Abstract_Integrator {

	/**
	 * Single sync event constant.
	 *
	 * @var string
	 */
	const SINGLE_SYNC_EVENT = 'ssp_lifterlms_single_sync';

	/**
	 * Single sync data option constant.
	 *
	 * @var string
	 */
	const SINGLE_SYNC_DATA_OPTION = 'ssp_lifterlms_single_sync_data';

	/**
	 * Option with the required courses of a series.
	 *
	 * @var string
	 */
	const SERIES_LEVELS_OPTION = 'series_%s_lifterlms_courses';

	use Singleton;

	/**
	 * Initialize the LifterLMS integrator.
	 *
	 * @param Feed_Handler   $feed_handler   Feed handler instance.
	 * @param Castos_Handler $castos_handler Castos handler instance.
	 * @param Log_Helper     $logger         Log helper instance.
	 */
	public function init( $feed_handler, $castos_handler, $logger ) {
		if ( ! $this->check_dependencies( array( 'LifterLMS', 'LLMS_Student' ), array( 'llms_page_restricted' ) ) ) {
			return;
		}

		$this->feed_handler   = $feed_handler;
		$this->castos_handler = $castos_handler;
		$this->logger         = $logger;

		if ( is_admin() && ! ssp_is_ajax() ) {
			$this->init_integration_settings();
		}

		if ( self::integration_enabled() ) {
			$this->protect_private_series();
		}

		if ( ssp_is_connected_to_castos() ) {
			$this->init_subscribers_sync();
		}
	}

	/**
	 * Checks if integration is enabled.
	 *
	 * @return bool
	 */
	public static function integration_enabled() {
		return class_exists( 'LifterLMS' ) && 'on' === ssp_get_option( 'enable_lifterlms_integration' );
	}


	/**
	 * Inits subscribers sync.
	 * There are 3 cases when sync is needed:
	 * 1. When user is enrolled in course.
	 * 2. When user is removed from course.
	 * 3. When Series -> Course association is changed (bulk sync).
	 */
	protected function init_subscribers_sync() {

		// Sync users when their Membership Level is changed (from admin panel, when registered or cancelled).
		add_filter(
			'llms_user_enrolled_in_course',
			array(
				$this,
				'sync_subscriber_on_user_enrolled_in_course',
			),
			10,
			2
		);

		add_filter(
			'llms_user_removed_from_course',
			array(
				$this,
				'sync_subscriber_on_user_removed_from_course',
			),
			10,
			2
		);

		add_action( self::SINGLE_SYNC_EVENT, array( $this, 'process_single_sync_events' ) );

		// Schedule the bulk sync when Series -> Membership Level association is changed.
		add_filter(
			'allowed_options',
			function ( $allowed_options ) {
				// Option ss_podcasting_is_lifterlms_integration is just a marker that PMPro integration settings have been saved.
				// If so, we can do the sync magic.
				if ( isset( $allowed_options['ss_podcasting'] ) ) {
					$key = array_search( 'ss_podcasting_is_lifterlms_integration', $allowed_options['ss_podcasting'] );
					if ( false !== $key ) {
						unset( $allowed_options['ss_podcasting'][ $key ] );
						$this->schedule_bulk_sync_subscribers();
					}
				}

				return $allowed_options;
			},
			20
		);

		// Run the scheduled bulk sync.
		add_action( 'ssp_bulk_sync_lifterlms_subscribers', array( $this, 'bulk_sync_subscribers' ) );
	}

	/**
	 * Process single sync events.
	 */
	public function process_single_sync_events() {
		$single_sync_events = get_option( self::SINGLE_SYNC_DATA_OPTION, array() );

		foreach ( $single_sync_events as $event ) {
			$user_id           = $event['user_id'];
			$add_series_ids    = $this->get_series_ids_by_course( $event['add_course_id'] );
			$revoke_series_ids = $this->get_series_ids_by_course( $event['revoke_course_id'] );

			$this->sync_user( $user_id, $revoke_series_ids, $add_series_ids );
		}
	}

	/**
	 * @param int $user_id
	 * @param int $course_id
	 *
	 * @return void
	 */
	public function sync_subscriber_on_user_enrolled_in_course( $user_id, $course_id ) {
		$single_sync_events = get_option( self::SINGLE_SYNC_DATA_OPTION, array() );

		// Make sure that if there are multiple events, we don't miss any.
		$single_sync_events[] = array(
			'user_id'          => $user_id,
			'add_course_id'    => $course_id,
			'revoke_course_id' => '',
		);

		update_option( self::SINGLE_SYNC_DATA_OPTION, $single_sync_events );

		$this->schedule_single_sync( 0 );
	}

	/**
	 * @param int $user_id
	 * @param int $course_id
	 *
	 * @return void
	 */
	public function sync_subscriber_on_user_removed_from_course( $user_id, $course_id ) {
		$single_sync_events = get_option( self::SINGLE_SYNC_DATA_OPTION, array() );

		// Make sure that if there are multiple events, we don't miss any.
		$single_sync_events[] = array(
			'user_id'          => $user_id,
			'add_course_id'    => '',
			'revoke_course_id' => $course_id,
		);

		update_option( self::SINGLE_SYNC_DATA_OPTION, $single_sync_events );

		$this->schedule_single_sync( 0 );
	}

	/**
	 * Schedule single sync.
	 *
	 * @param int $delay Schedule delay in minutes.
	 *
	 * @return void
	 */
	protected function schedule_single_sync( $delay = 5 ) {
		if ( ! wp_next_scheduled( self::SINGLE_SYNC_EVENT ) ) {
			wp_schedule_single_event( time() + $delay * MINUTE_IN_SECONDS, self::SINGLE_SYNC_EVENT );
		}
	}


	/**
	 * Schedule bulk sync subscribers.
	 */
	protected function schedule_bulk_sync_subscribers() {
		if ( ! wp_next_scheduled( 'ssp_bulk_sync_lifterlms_subscribers' ) ) {
			// 1. Save old membership level map: [['level' => ['users']['series']]]
			update_option( 'ssp_lifterlms_users_series_map', $this->get_users_series_map(), false );

			// 2. Schedule a task to add/revoke users
			wp_schedule_single_event( time(), 'ssp_bulk_sync_lifterlms_subscribers' );
		}
	}


	/**
	 * Gets the map users and series [['user_id' => ['series1_id', 'series2_id']]].
	 *
	 * @return array
	 */
	protected function get_users_series_map() {
		$map = array();

		$users = get_users( array( 'fields' => array( 'ID' ) ) );

		foreach ( $users as $user ) {
			$student      = new \LLMS_Student( $user->ID );
			$user_courses = $student->get_courses( array( 'status' => 'enrolled' ) );

			$user_series = array();
			foreach ( $user_courses['results'] as $course_id ) {
				$series = $this->get_series_ids_by_course( $course_id );

				$user_series = array_merge( $user_series, $series );
			}

			$map[ $user->ID ] = array_unique( $user_series );
		}

		return $map;
	}


	/**
	 * Bulk sync subscribers after settings change.
	 */
	public function bulk_sync_subscribers() {
		$old_map = get_option( 'ssp_lifterlms_users_series_map', array() );

		$new_map = $this->get_users_series_map();

		foreach ( $new_map as $user_id => $new_series ) {
			$old_series = isset( $old_map[ $user_id ] ) ? $old_map[ $user_id ] : array();

			$add_series    = array_diff( $new_series, $old_series );
			$revoke_series = array_diff( $old_series, $new_series );

			if ( $add_series || $revoke_series ) {
				$this->sync_user( $user_id, $revoke_series, $add_series );
			}
		}
	}


	/**
	 * Gets IDs of the series attached to the Membership Level.
	 *
	 * @param int $course_id
	 *
	 * @return array
	 */
	protected function get_series_ids_by_course( $course_id ) {

		$series_ids = array();

		if ( empty( $course_id ) ) {
			return $series_ids;
		}

		$series_terms = $this->get_series();

		foreach ( $series_terms as $series ) {
			$course_ids = $this->get_series_level_ids( $series->term_id );

			if ( in_array( $course_id, $course_ids ) ) {
				$series_ids[] = $series->term_id;
			}
		}

		return $series_ids;
	}


	/**
	 * Inits integration settings.
	 * */
	protected function init_integration_settings() {
		// Use priority 12 because Podcast and Series post types registered on 11.
		add_action( 'init', array( $this, 'integration_settings' ), 12 );
	}


	/**
	 * Registers the page protection.
	 *
	 * @since 3.18.2
	 *
	 * @return void
	 */
	protected function register_frontend_hooks() {
		add_filter( 'template_include', array( $this, 'protect_content' ) );
	}

	/**
	 * Checks the episode's LifterLMS membership restriction.
	 *
	 * @since 3.18.2
	 *
	 * @param \WP_Post $episode Episode post.
	 * @return bool
	 */
	protected function is_episode_restricted( $episode ) {
		return function_exists( 'llms_is_post_restricted_by_membership' ) && llms_is_post_restricted_by_membership( $episode->ID );
	}

	/**
	 * Checks the series courses and the episode's own LifterLMS membership.
	 *
	 * @since 3.18.2
	 *
	 * @param \WP_Post $episode Episode post.
	 * @return bool
	 */
	protected function can_access_episode( $episode ) {
		if ( ! parent::can_access_episode( $episode ) ) {
			return false;
		}
		if ( ! function_exists( 'llms_is_post_restricted_by_membership' ) ) {
			return true;
		}

		// LifterLMS returns a membership ID for enrolled users too.
		$membership_id = llms_is_post_restricted_by_membership( $episode->ID, get_current_user_id() );
		return ! $membership_id || $this->has_access( wp_get_current_user(), array( $membership_id ) );
	}

	/**
	 * This code was partially copied and modified from LLMS_Template_Loader::template_loader()
	 * */
	public function protect_content( $template ) {

		// We need to protect series and their episodes
		$current_series = $this->get_current_page_related_series();

		if ( empty( $current_series ) ) {
			return $template;
		}

		// We need to protect only private series
		$private_series = array();

		foreach ( $current_series as $series ) {
			if ( $this->is_series_protected_in_castos( $series->term_id ) ) {
				$private_series[] = $series;
			}
		}

		// Let's find courses that are related to private series
		// If user don't have access to any of those courses then don't provide access to them
		$course_ids = $this->get_combined_level_ids( $private_series );

		$restrict_filter = function ( $results, $post_id ) {
			$results['restriction_id'] = $post_id;
			$results['reason']         = 'enrollment_lesson';

			return $results;
		};

		add_filter( 'llms_page_restricted_before_check_access', $restrict_filter, 10, 2 );

		foreach ( $course_ids as $course_id ) {
			$page_restricted = llms_page_restricted( $course_id );

			if ( ! $page_restricted['is_restricted'] ) {
				continue;
			}
			/**
			 * Generic action triggered when content is restricted.
			 *
			 * @param array $page_restricted Restriction information from `llms_page_restricted()`.
			 *
			 * @see llms_content_restricted_by_{$page_restricted['reason']} A specific hook triggered by a specific restriction reason.
			 *
			 * @since Unknown
			 */
			do_action( 'lifterlms_content_restricted', $page_restricted );

			/**
			 * Action triggered when content is restricted for the specified reason.
			 *
			 * The dynamic portion of this hook, `{$page_restricted['reason']}` refers to the restriction reason
			 * code generated by `llms_page_restricted()`.
			 *
			 * @param array $page_restricted Restriction information from `llms_page_restricted()`.
			 *
			 * @see llms_content_restricted A generic hook triggered at the same time.
			 *
			 * @since Unknown
			 */
			do_action( 'llms_content_restricted_by_enrollment_lesson', $page_restricted );
		}

		remove_filter( 'llms_page_restricted_before_check_access', $restrict_filter );

		return $template;
	}


	/**
	 * Finds the series the user can access: those with an enrollment in every required course.
	 *
	 * @since 3.18.2
	 *
	 * @param \WP_User $user         User to check.
	 * @param array    $requirements Series IDs and required courses.
	 * @return array
	 */
	protected function allowed_series( $user, $requirements ) {
		if ( ! $requirements ) {
			return array();
		}

		$student = new \LLMS_Student( $user );
		$allowed = array();
		foreach ( $requirements as $series_id => $course_ids ) {
			if ( $this->is_enrolled_in_all( $student, $course_ids ) ) {
				$allowed[] = $series_id;
			}
		}
		return $allowed;
	}

	/**
	 * Checks whether a student is enrolled in every given course or membership.
	 *
	 * @since 3.18.2
	 *
	 * @param \LLMS_Student $student    Student to check.
	 * @param int[]         $course_ids Course or membership IDs.
	 * @return bool
	 */
	protected function is_enrolled_in_all( $student, $course_ids ) {
		foreach ( $course_ids as $course_id ) {
			if ( ! $student->is_enrolled( $course_id ) ) {
				return false;
			}
		}
		return true;
	}


	/**
	 * Inits integration settings.
	 */
	public function integration_settings() {

		if ( ! $this->needs_integration_settings() ) {
			return;
		}

		$args = $this->get_integration_settings();

		if ( ! ssp_is_connected_to_castos() ) {
			$msg = __( 'Please <a href="%s">connect to Castos hosting</a> to enable integrations', 'seriously-simple-podcasting' );
			$msg = sprintf( $msg, admin_url( 'edit.php?post_type=podcast&page=podcast_settings&tab=castos-hosting' ) );

			$args['description'] = $msg;
			$args['fields']      = array();
		}

		$this->add_integration_settings( $args );
	}


	/**
	 * Checks if we need to obtain the dynamic integration settings.
	 *
	 * @return bool
	 */
	protected function needs_integration_settings() {
		global $pagenow;

		return 'options.php' === $pagenow || 'podcast_settings' === filter_input( INPUT_GET, 'page' );
	}


	/**
	 * Gets integration settings.
	 *
	 * @return array
	 */
	protected function get_integration_settings() {
		$series = $this->get_series();

		$settings = array(
			'id'          => 'lifterlms',
			'title'       => __( 'LifterLMS', 'seriously-simple-podcasting' ),
			'description' => __(
				'Select which Podcast you would like to be available only
								to Members via LifterLMS.',
				'seriously-simple-podcasting'
			),
			'fields'      => array(
				array(
					'id'   => 'is_lifterlms_integration',
					'type' => 'hidden',
				),
				array(
					'id'          => 'enable_lifterlms_integration',
					'type'        => 'checkbox',
					'label'       => __( 'Enable integration', 'seriously-simple-podcasting' ),
					'description' => __( 'Enable LifterLMS integration', 'seriously-simple-podcasting' ),
				),
			),
		);

		if ( ! self::integration_enabled() ) {
			$settings['description'] = '';

			return $settings;
		}

		$checkbox_options = array();

		$courses = $this->get_courses();

		foreach ( $courses as $course ) {
			$checkbox_options[ 'course_' . $course->ID ] = $course->post_title;
		}

		$settings['fields'] = array_merge(
			$settings['fields'],
			$this->membership_settings_fields( $series, $checkbox_options, 'Require enrollment to course', true )
		);

		return $settings;
	}


	/**
	 * @return \WP_Post[]
	 */
	protected function get_courses() {
		$args = array(
			'post_type'              => 'course',
			'post_status'            => 'publish',
			'posts_per_page'         => -1,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		return get_posts( $args );
	}
}
