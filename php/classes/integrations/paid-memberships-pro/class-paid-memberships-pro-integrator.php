<?php
/**
 * Paid Memberships Pro controller.
 *
 * @package Seriously Simple Podcasting
 * @since 2.9.6
 */

namespace SeriouslySimplePodcasting\Integrations\Paid_Memberships_Pro;

use SeriouslySimplePodcasting\Handlers\Admin_Notifications_Handler;
use SeriouslySimplePodcasting\Handlers\Castos_Handler;
use SeriouslySimplePodcasting\Handlers\Feed_Handler;
use SeriouslySimplePodcasting\Helpers\Log_Helper;
use SeriouslySimplePodcasting\Integrations\Abstract_Integrator;
use SeriouslySimplePodcasting\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Paid Memberships Pro controller
 *
 * @since 2.9.3
 * @package SeriouslySimplePodcasting
 * @author Sergiy Zakharchenko
 */
class Paid_Memberships_Pro_Integrator extends Abstract_Integrator {

	use Singleton;

	/**
	 * Bulk update started constant.
	 *
	 * @var string
	 */
	const BULK_UPDATE_STARTED = 'ssp_pmpro_bulk_update_started';

	/**
	 * Add list option constant.
	 *
	 * @var string
	 */
	const ADD_LIST_OPTION = 'ssp_pmpro_add_subscribers';

	/**
	 * Revoke list option constant.
	 *
	 * @var string
	 */
	const REVOKE_LIST_OPTION = 'ssp_pmpro_revoke_subscribers';

	/**
	 * Membership series option constant.
	 *
	 * @var string
	 */
	const MEMBERSHIP_SERIES_OPTION = 'ssp_pmpro_membership_series';

	/**
	 * Event bulk sync subscribers constant.
	 *
	 * @var string
	 */
	const EVENT_BULK_SYNC_SUBSCRIBERS = 'ssp_pmpro_bulk_sync_subscribers';

	/**
	 * Event add subscribers constant.
	 *
	 * @var string
	 */
	const EVENT_ADD_SUBSCRIBERS = 'ssp_pmpro_add_subscribers';

	/**
	 * Event revoke subscribers constant.
	 *
	 * @var string
	 */
	const EVENT_REVOKE_SUBSCRIBERS = 'ssp_pmpro_revoke_subscribers';

	/**
	 * Option with the required levels of a series.
	 *
	 * @var string
	 */
	const SERIES_LEVELS_OPTION = 'series_%s_pmpro_levels';

	/** Access to one restricted series of an episode is enough. */
	const ANY_SERIES_GRANTS_ACCESS = true;

	/**
	 * Episode currently being checked.
	 *
	 * @var \WP_Post|null
	 */
	protected $checked_episode;

	/**
	 * Initialize the Paid Memberships Pro integrator.
	 *
	 * @param Feed_Handler                $feed_handler    Feed handler instance.
	 * @param Castos_Handler              $castos_handler  Castos handler instance.
	 * @param Log_Helper                  $logger          Log helper instance.
	 * @param Admin_Notifications_Handler $notices_handler Admin notifications handler instance.
	 */
	public function init( $feed_handler, $castos_handler, $logger, $notices_handler ) {

		if ( ! $this->check_dependencies(
			array( 'PMPro_Membership_Level' ),
			array( 'pmpro_getMembershipLevelsForUser', 'pmpro_get_no_access_message' )
		) ) {
			return;
		}

		$this->feed_handler    = $feed_handler;
		$this->castos_handler  = $castos_handler;
		$this->logger          = $logger;
		$this->notices_handler = $notices_handler;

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
		return class_exists( 'PMPro_Membership_Level' ) && 'on' === ssp_get_option( 'enable_pmpro_integration', 'on' );
	}

	/**
	 * Inits subscribers sync.
	 * There are 2 cases when sync is needed:
	 * 1. When user's Membership Level is changed.
	 * 2. When Series -> Membership Level association is changed.
	 */
	protected function init_subscribers_sync() {

		// Sync users when their Membership Level is changed (from admin panel, when registered or cancelled).
		add_filter(
			'pmpro_before_change_membership_level',
			array(
				$this,
				'sync_subscribers_on_change_membership_level',
			),
			10,
			2
		);

		// Schedule the bulk sync when Series -> Membership Level association is changed.
		add_filter( 'allowed_options', array( $this, 'schedule_bulk_sync_on_settings_update' ), 20 );

		// Step 1. Run the scheduled bulk sync. Prepare add and remove lists, and run add process.
		add_action( self::EVENT_BULK_SYNC_SUBSCRIBERS, array( $this, 'bulk_sync_subscribers' ) );

		// Step 2. Run add process.
		add_action( self::EVENT_ADD_SUBSCRIBERS, array( $this, 'bulk_add_subscribers' ) );

		// Step 3. Run revoke process.
		add_action( self::EVENT_REVOKE_SUBSCRIBERS, array( $this, 'bulk_revoke_subscribers' ) );
	}

	/**
	 * Schedules bulk sync cronjob when integration settings are updated.
	 *
	 * @since 3.4.1
	 *
	 * @param array $allowed_options
	 *
	 * @return array
	 */
	public function schedule_bulk_sync_on_settings_update( $allowed_options ) {
		// Option ss_podcasting_is_pmpro_integration is a marker that PMPro integration settings have been saved.
		if ( ! isset( $allowed_options['ss_podcasting'] ) ) {
			return $allowed_options;
		}

		$key = array_search( 'ss_podcasting_is_pmpro_integration', $allowed_options['ss_podcasting'] );
		if ( false !== $key ) {
			unset( $allowed_options['ss_podcasting'][ $key ] );
			$this->update_membership_series();
			$this->schedule_bulk_sync_subscribers();
		}

		return $allowed_options;
	}

	/**
	 * To prevent unexpected revokes from Castos when PMPro integration is enabled,
	 * sync only series that were connected to PMPro membership levels before or connected now.
	 * */
	protected function update_membership_series() {

		$series_ids = $this->get_current_membership_series_ids();

		$old_sync_series = $this->get_saved_membership_series();

		$new_sync_series = array_unique( array_merge( $old_sync_series, $series_ids ) );

		$this->save_membership_series_data( $new_sync_series );
	}

	/**
	 * Save membership series option to determine later which series can be synchronized with Castos.
	 *
	 * @since 3.4.1
	 *
	 * @param $series
	 *
	 * @return void
	 */
	protected function save_membership_series_data( $series ) {
		update_option( self::MEMBERSHIP_SERIES_OPTION, $series, false );
	}

	/**
	 * Get saved membership series option to determine which series can be synchronized with Castos.
	 *
	 * @since 3.4.1
	 *
	 * @return false|mixed|null
	 */
	protected function get_saved_membership_series() {
		return get_option( self::MEMBERSHIP_SERIES_OPTION, array() );
	}

	/**
	 * Gets membership series using previous and current membership series data.
	 * It's needed to make sure we sync only series that are or were involved with PMPro integration.
	 * */
	protected function get_membership_series_ids() {
		$ssp_membership_series_ids = $this->get_current_membership_series_ids();
		$castos_sync_series        = $this->get_saved_membership_series();

		return array_unique( array_merge( $ssp_membership_series_ids, $castos_sync_series ) );
	}

	/**
	 * Bulk sync subscribers after settings change.
	 * Modified version of @see parent::bulk_sync_subscribers() that uses current Castos emails instead of the previous settings state.
	 *
	 * @since 3.4.1
	 */
	public function bulk_sync_subscribers() {
		try {
			if ( $this->bulk_update_started() ) {
				throw new \Exception( 'Another bulk update has already started' );
			}
			$users_series_map      = $this->generate_users_series_map();
			$membership_series_ids = $this->get_membership_series_ids();

			$series_emails_map = $this->get_series_emails_map( $users_series_map );

			$list_to_add    = array();
			$list_to_revoke = array();

			foreach ( $membership_series_ids as $series_id ) {
				$ssp_series_emails            = isset( $series_emails_map[ $series_id ] ) ? $series_emails_map[ $series_id ] : array();
				$castos_series_emails         = $this->get_castos_series_emails( $series_id );
				$list_to_add[ $series_id ]    = array_diff( $ssp_series_emails, $castos_series_emails );
				$list_to_revoke[ $series_id ] = array_diff( $castos_series_emails, $ssp_series_emails );
			}

			// Convert emails to ids for Add for backward compatibility,
			// and because we'll need not only email but also username.
			update_option( static::ADD_LIST_OPTION, $this->convert_emails_to_ids( $list_to_add ) );

			// For revoke, we'll need a list of emails, so don't convert it and use directly.
			// Also, this approach allows removing emails that are not associated with any user in WordPress.
			update_option( static::REVOKE_LIST_OPTION, $list_to_revoke );

			$this->schedule_bulk_add_subscribers( 0 );
		} catch ( \Exception $e ) {
			$this->logger->log( __METHOD__ . ': Something went wrong! Bulk sync process rescheduled. ' . $e->getMessage() );

			// Another process is running, try to sync later.
			if ( ! wp_next_scheduled( static::EVENT_BULK_SYNC_SUBSCRIBERS ) ) {
				wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, static::EVENT_BULK_SYNC_SUBSCRIBERS );
			}
		}
	}

	/**
	 * Recursively converts user emails in the list to ids.
	 * We need the user ids format for the backward compatibility and to determine emails and user names in the bulk add function.
	 *
	 * @since 3.4.1
	 *
	 * @param array $list
	 *
	 * @return array
	 */
	protected function convert_emails_to_ids( $list ) {
		$converted = array();
		foreach ( $list as $k => $v ) {
			if ( is_array( $v ) ) {
				$converted[ $k ] = $this->convert_emails_to_ids( $v );
			}
			if ( is_string( $v ) && filter_var( $v, FILTER_VALIDATE_EMAIL ) ) {
				$user = get_user_by( 'email', $v );
				if ( $user ) {
					$converted[ $k ] = $user->ID;
				}
			}
		}

		return $converted;
	}

	/**
	 * Revoke subscribers from Castos podcasts. Uses emails list instead of IDs.
	 *
	 * @since 3.4.1
	 *
	 * @see parent::revoke_subscribers_from_podcast()
	 *
	 * @param int      $series_id
	 * @param string[] $emails
	 *
	 * @return int
	 */
	protected function revoke_subscribers_from_podcast( $series_id, $emails ) {
		$podcast_ids = $this->convert_series_ids_to_podcast_ids( array( $series_id ) );

		$count = $this->castos_handler->revoke_subscribers_from_podcasts( $podcast_ids, $emails );

		$this->logger->log( __METHOD__ . ' Revoked subscribers: ' . $count . PHP_EOL . print_r( $emails, true ) );

		return $count;
	}

	/**
	 * Converts "user_ids->series_ids" map to "series_ids->emails" map.
	 *
	 * @since 3.4.1
	 *
	 * @param array $users_series_map
	 *
	 * @return array
	 */
	public function get_series_emails_map( $users_series_map ) {
		$users_data = $this->get_users_data( array_keys( $users_series_map ) );

		$series_emails_map = array();
		foreach ( $users_series_map as $user_id => $series_ids ) {
			$user_email = isset( $users_data[ $user_id ]['user_email'] ) ? $users_data[ $user_id ]['user_email'] : '';
			if ( ! $series_ids || ! $user_email ) {
				continue;
			}
			foreach ( $series_ids as $series_id ) {
				$series_emails_map[ $series_id ][] = $user_email;
			}
		}
		foreach ( $series_emails_map as $series_id => $user_emails ) {
			$series_emails_map[ $series_id ] = array_unique( $user_emails );
		}

		return $series_emails_map;
	}

	/**
	 * Gets all series ids currently involved in PMPro integration.
	 *
	 * @since 3.4.1
	 *
	 * @return array
	 * */
	public function get_current_membership_series_ids() {
		$membership_levels = $this->get_membership_levels();

		$membership_series_ids = array();
		foreach ( $membership_levels as $level ) {
			$membership_series_ids = array_unique(
				array_merge(
					$membership_series_ids,
					$this->get_series_ids_by_level( $level->id )
				)
			);
		}

		return $membership_series_ids;
	}

	/**
	 * Gets Castos series active subscriber emails
	 *
	 * @since 3.4.1
	 *
	 * @param int $series_id
	 *
	 * @return array
	 * @throws \Exception
	 */
	public function get_castos_series_emails( $series_id ) {
		$subscribers = array();
		$podcast     = $this->get_castos_podcast_by_series_id( $series_id );
		if ( $podcast ) {
			$subscribers = $this->castos_handler->get_podcast_subscribers( $podcast['id'] );
		}
		$emails = array();
		foreach ( $subscribers as $subscriber ) {
			if ( 'active' === $subscriber['status'] ) {
				$emails[] = $subscriber['email'];
			}
		}

		return $emails;
	}

	/**
	 * Gets users series map.
	 *
	 * @return array
	 */
	protected function get_users_series_map() {
		return get_option( 'ss_pmpro_users_series_map', array() );
	}

	/**
	 * Updates users series map.
	 *
	 * @param array $map
	 *
	 * @return void
	 */
	protected function update_users_series_map( $map ) {
		update_option( 'ss_pmpro_users_series_map', $map, false );
	}

	/**
	 * Gets the map between users and related series [['2' => [3, 4]]].
	 *
	 * @return array
	 */
	protected function generate_users_series_map() {
		$map = array();

		$membership_users = $this->get_membership_user_ids();

		foreach ( $membership_users as $user ) {
			$series = $this->get_series_ids_by_level( $user->membership_id );

			$map[ $user->user_id ] = $series;
		}

		return $map;
	}


	/**
	 * @return string
	 */
	protected function get_successfully_finished_notice() {
		return __( 'PMPro data successfully synchronized!', 'seriously-simple-podcasting' );
	}


	/**
	 * Sync subscribers when user's Membership Level is changed (case 1).
	 *
	 * @param array|int $level
	 * @param int       $user_id
	 */
	public function sync_subscribers_on_change_membership_level( $level, $user_id ) {

		$level_id = is_array( $level ) ? $level['membership_id'] : $level;

		$old_level = pmpro_getMembershipLevelForUser( $user_id );

		$old_series_ids = isset( $old_level->id ) ? $this->get_series_ids_by_level( $old_level->id ) : array();

		$new_series_ids = $this->get_series_ids_by_level( $level_id );

		$revoke_series_ids = array_diff( $old_series_ids, $new_series_ids );

		$add_series_ids = array_diff( $new_series_ids, $old_series_ids );

		$this->sync_user( $user_id, $revoke_series_ids, $add_series_ids );

		return $level;
	}


	/**
	 * Gets IDs of all users who have any membership level.
	 *
	 * @return array
	 */
	protected function get_membership_user_ids() {

		global $wpdb;

		$query = "SELECT DISTINCT user_id, membership_id from {$wpdb->pmpro_memberships_users} WHERE status='active'";

		$res = $wpdb->get_results( $query );

		return $res;
	}


	/**
	 * Inits integration settings.
	 * */
	protected function init_integration_settings() {
		// Use priority 12 because Podcast and Series post types registered on 11.
		add_action( 'init', array( $this, 'integration_settings' ), 12 );
	}


	/**
	 * Protects private series.
	 * */
	protected function protect_private_series() {
		add_filter( 'pmpro_has_membership_access_filter', array( $this, 'access_filter' ), 10, 4 );
		add_filter( 'pmpro_membership_access_post', array( $this, 'membership_access_post' ), PHP_INT_MAX );

		parent::protect_private_series();
	}

	/**
	 * Registers the player check and the list of private feeds.
	 *
	 * @since 3.18.2
	 *
	 * @return void
	 */
	protected function register_frontend_hooks() {
		add_filter( 'ssp_show_media_player_in_content', array( $this, 'filter_media_player' ) );
		$this->print_private_podcast_feeds();
	}

	/**
	 * Hides the player when Paid Memberships Pro refuses access.
	 *
	 * @since 3.18.2
	 *
	 * @param bool $show Existing decision.
	 * @return bool
	 */
	public function filter_media_player( $show ) {
		if ( function_exists( 'pmpro_has_membership_access' ) && ! pmpro_has_membership_access() ) {
			return false;
		}
		return $show;
	}

	/**
	 * Checks the episode's Paid Memberships Pro access.
	 *
	 * @since 3.18.2
	 *
	 * @param \WP_Post $episode Episode post.
	 * @return bool
	 */
	protected function can_access_episode( $episode ) {
		list( $has_access ) = $this->check_episode( $episode );
		return $has_access;
	}

	/**
	 * Checks the episode's Paid Memberships Pro post and term levels.
	 *
	 * @since 3.18.2
	 *
	 * @param \WP_Post $episode Episode post.
	 * @return bool
	 */
	protected function is_episode_restricted( $episode ) {
		list( , $episode_level_ids ) = $this->check_episode( $episode );
		return (bool) $episode_level_ids;
	}

	/**
	 * Asks Paid Memberships Pro about this episode, whatever object the main query found.
	 *
	 * @since 3.18.2
	 *
	 * @param \WP_Post $episode Episode post.
	 * @return array Whether the current user has access, and the level IDs set on the episode itself.
	 */
	protected function check_episode( $episode ) {
		if ( ! function_exists( 'pmpro_has_membership_access' ) ) {
			return array( false, array() );
		}

		$previous              = $this->checked_episode;
		$this->checked_episode = $episode;
		try {
			return pmpro_has_membership_access( $episode->ID, get_current_user_id(), true );
		} finally {
			$this->checked_episode = $previous;
		}
	}

	/**
	 * Uses the requested episode during the shared access check.
	 *
	 * @since 3.18.2
	 *
	 * @param mixed $post PMPro's selected object.
	 * @return mixed
	 */
	public function membership_access_post( $post ) {
		return $this->checked_episode ?? $post;
	}

	/**
	 * Leaves lists unfiltered when the per-episode opt-out is in use.
	 *
	 * @since 3.18.2
	 *
	 * @param array    $rules  Existing rules.
	 * @param array    $series Series terms.
	 * @param \WP_User $user   Current user.
	 * @return array
	 */
	public function add_membership_query_rule( $rules, $series, $user ) {
		if ( has_filter( 'ssp_pmpro_protect_private_episodes' ) ) {
			return $rules;
		}
		return parent::add_membership_query_rule( $rules, $series, $user );
	}

	/**
	 * Prints list of private podcast feeds
	 *
	 * @return void
	 */
	protected function print_private_podcast_feeds() {
		add_action(
			'pmpro_account_bullets_top',
			function () {
				$feed_urls = $this->get_private_feed_urls();

				if ( empty( $feed_urls ) ) {
					return;
				}

				$add = '<li class="ssp-pmpro-private-feeds"><strong>' . __( 'Private Podcast Feeds', 'seriously-simple-podcasting' ) . ':</strong> ' . '<ul>';

				foreach ( $feed_urls as $feed_url ) {
					$add .= '<li>' . make_clickable( $feed_url ) . '</li>';
				}

				$add .= '</ul></li>';

				echo $add;
			}
		);
	}

	/**
	 * Get array of private feed URLs
	 *
	 * @return string[]
	 */
	protected function get_private_feed_urls() {
		$current_user     = wp_get_current_user();
		$users_series_map = $this->generate_users_series_map();

		$feed_urls = get_transient( 'ssp_pmpro_feed_urls_user_' . $current_user->ID );

		if ( $feed_urls ) {
			return $feed_urls;
		}

		if ( ! empty( $users_series_map[ $current_user->ID ] ) ) {
			$podcast_ids = $this->convert_series_ids_to_podcast_ids( $users_series_map[ $current_user->ID ] );
		}

		if ( empty( $podcast_ids ) ) {
			return array();
		}

		foreach ( $podcast_ids as $podcast_id ) {
			$feed_urls[] = $this->get_podcast_feed_url( $podcast_id );
		}

		$feed_urls = array_values( $feed_urls );

		if ( $feed_urls ) {
			set_transient( 'ssp_pmpro_feed_urls_user_' . $current_user->ID, $feed_urls, HOUR_IN_SECONDS );
		}

		return $feed_urls;
	}

	/**
	 * Get podcast feed url.
	 *
	 * @param $podcast_id
	 *
	 * @return string|null
	 */
	protected function get_podcast_feed_url( $podcast_id ) {
		$current_user  = wp_get_current_user();
		$subscriptions = $this->castos_handler->get_subscriptions_by_email( $current_user->user_email );

		foreach ( $subscriptions as $subscription ) {
			if (
				isset( $subscription['status'] ) && 'active' === $subscription['status'] &&
				isset( $subscription['podcast_id'] ) && $podcast_id === $subscription['podcast_id'] &&
				isset( $subscription['feed_url'] )
			) {
				return $subscription['feed_url'];
			}
		}

		return null;
	}

	/**
	 * Returns the Paid Memberships Pro feed message.
	 *
	 * @since 3.18.2
	 *
	 * @param array $levels Required levels.
	 * @return string
	 */
	protected function feed_no_access_message( $levels ) {
		return wp_strip_all_tags( pmpro_get_no_access_message( '', $levels ) );
	}


	/**
	 * Protects access to private episodes.
	 *
	 * @param bool     $access
	 * @param \WP_Post $post
	 * @param \WP_User $user
	 * @param object[] $post_levels
	 *
	 * @return bool
	 */
	public function access_filter( $access, $post, $user, $post_levels ) {

		// If there is no access to this post, do not modify it.
		if ( ! $access ) {
			return $access;
		}

		$should_protect = apply_filters( 'ssp_pmpro_protect_private_episodes', true, $post, $user, $post_levels );

		if ( ! $should_protect ) {
			return $access;
		}

		// Get level ids.
		$post_level_ids = array_filter(
			array_map(
				function ( $item ) {
					return isset( $item->id ) ? $item->id : null;
				},
				(array) $post_levels
			)
		);

		// The shared access check applies in wp-admin too.
		$is_admin_view = is_admin() && ! ssp_is_ajax() && ! $this->checked_episode;
		$is_podcast    = in_array( $post->post_type, ssp_post_types() );

		// Users who can edit the episode must not be blocked.
		$can_edit = user_can( $user, 'edit_post', $post->ID );

		if ( $is_admin_view || $can_edit || ! $is_podcast || ! $access ) {
			return $access;
		}

		$series_level_ids = $this->get_combined_level_ids( $this->get_episode_series( $post->ID ) );

		return $this->has_access( $user, array_merge( $post_level_ids, $series_level_ids ) );
	}


	/**
	 * Gets the IDs of the user's membership levels.
	 *
	 * @since 3.18.2
	 *
	 * @param int $user_id User ID.
	 * @return int[]
	 */
	protected function get_user_level_ids( $user_id ) {
		$levels = pmpro_getMembershipLevelsForUser( $user_id );
		return is_array( $levels ) ? wp_list_pluck( $levels, 'id' ) : array();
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
		} elseif ( 'podcast_settings' === filter_input( INPUT_GET, 'page' ) && $this->bulk_update_started() ) {
				$this->notices_handler->add_flash_notice( __( 'Synchronizing Paid Memberships Pro data with Castos...', 'seriously-simple-podcasting' ) );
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
		$levels = $this->get_membership_levels();

		$settings = array(
			'id'          => 'paid_memberships_pro',
			'title'       => __( 'Paid Memberships Pro', 'seriously-simple-podcasting' ),
			'description' => __(
				'Select which Podcast you would like to be available only
								to Members via Paid Memberships Pro.',
				'seriously-simple-podcasting'
			),
			'fields'      => array(
				array(
					'id'   => 'is_pmpro_integration',
					'type' => 'hidden',
				),
				array(
					'id'          => 'enable_pmpro_integration',
					'type'        => 'checkbox',
					'default'     => 'on',
					'label'       => __( 'Enable integration', 'seriously-simple-podcasting' ),
					'description' => __( 'Enable Paid Memberships Pro integration', 'seriously-simple-podcasting' ),
				),
			),
		);

		if ( ! self::integration_enabled() ) {
			$settings['description'] = '';

			return $settings;
		}

		if ( ! $levels ) {
			$levels_url              = admin_url( 'admin.php?page=pmpro-membershiplevels' );
			$settings['description'] = sprintf(
				__(
					'To require membership to access a podcast please <a href="%s">set up a
										membership level</a> first.',
					'seriously-simple-podcasting'
				),
				$levels_url
			);
		}

		$checkbox_options = array();

		foreach ( $levels as $level ) {
			$checkbox_options[ 'lvl_' . $level->id ] = sprintf( 'Require %s to access', $level->name );
		}

		$settings['fields'] = array_merge(
			$settings['fields'],
			$this->membership_settings_fields( $series, $checkbox_options, 'Require enrollment to level' )
		);

		return $settings;
	}


	/**
	 * Gets all possible membership levels.
	 *
	 * @return array
	 */
	protected function get_membership_levels() {
		return (array) pmpro_getAllLevels();
	}
}
