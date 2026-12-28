<?php
/**
 * Episode Repository class.
 *
 * @package SeriouslySimplePodcasting
 * @since 2.4.3
 */

namespace SeriouslySimplePodcasting\Repositories;

use SeriouslySimplePodcasting\Entities\Failed_Sync_Episode;
use SeriouslySimplePodcasting\Entities\Sync_Status;
use SeriouslySimplePodcasting\Handlers\Feed_Handler;
use SeriouslySimplePodcasting\Handlers\Options_Handler;
use SeriouslySimplePodcasting\Interfaces\Service;
use SeriouslySimplePodcasting\Traits\Useful_Variables;
use WP_Query;

/**
 * Episode Repository
 *
 * Used to set or get specific data for an episode
 * Eventually any methods on the episode controller
 * not specific to processing/rendering a request to display and episode
 * should be moved here
 *
 * @package Seriously Simple Podcasting
 * @since 2.4.3
 */
class Episode_Repository implements Service {

	use Useful_Variables;

	/**
	 * Meta sync status constant.
	 *
	 * @var string
	 */
	const META_SYNC_STATUS = 'sync_status';

	/**
	 * Meta sync error constant.
	 *
	 * @var string
	 */
	const META_SYNC_ERROR = 'ssp_sync_episode_error';

	/**
	 * Default maximum number of episodes a playlist returns per page (filter `ssp_podcast_playlist_max_limit`).
	 *
	 * @since 3.18.0
	 *
	 * @var int
	 */
	const MAX_PLAYLIST_LIMIT = 100;

	/**
	 * IPv4 ranges the server must not contact when it checks a remote file.
	 *
	 * Listed here because older supported WordPress versions block only some of them.
	 *
	 * @since 3.18.2
	 */
	const INTERNAL_IP_RANGES = array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.88.99.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/3',
	);

	/**
	 * Feed handler instance.
	 *
	 * @var Feed_Handler
	 */
	protected $feed_handler;

	/**
	 * Database instance.
	 *
	 * @var \wpdb
	 */
	protected $db;

	/**
	 * Constructor.
	 *
	 * @param Feed_Handler $feed_handler Feed handler instance.
	 */
	public function __construct( $feed_handler ) {
		$this->init_useful_variables();
		$this->feed_handler = $feed_handler;

		global $wpdb;
		$this->db = $wpdb;
	}


	/**
	 * Stores an episode's resolved GUID if it has no authoritative GUID yet.
	 *
	 * @since 3.18.0
	 *
	 * @param int               $post_id Episode post ID.
	 * @param string|false|null $guid    GUID to store; null resolves the unfiltered published value.
	 *
	 * @return void
	 */
	public function maybe_store_episode_guid( $post_id, $guid = null ) {
		if ( get_post_meta( $post_id, 'ssp_episode_guid', true ) ) {
			return;
		}

		if ( null === $guid ) {
			$guid = ssp_get_raw_episode_guid( $post_id );
		}

		if ( $guid ) {
			update_post_meta( $post_id, 'ssp_episode_guid', wp_slash( $guid ) );
		}
	}

	/**
	 * Stores the published GUID or generates one for a new episode.
	 *
	 * An episode already on Castos is published, so it keeps its legacy GUID
	 * (the WordPress post GUID when it has no GUID meta) instead of a new one.
	 *
	 * @since 3.18.0
	 *
	 * @param int $post_id Episode post ID.
	 *
	 * @return void
	 */
	public function ensure_episode_guid( $post_id ) {
		if ( get_post_meta( $post_id, 'ssp_episode_guid', true ) ) {
			return;
		}

		$episode = get_post( $post_id );
		if ( ! $episode ) {
			return;
		}

		if ( get_post_meta( $post_id, 'ssp_original_guid', true )
			|| get_post_meta( $post_id, 'ssp_guid', true )
			|| get_post_meta( $post_id, 'podmotor_episode_id', true ) ) {
			$this->maybe_store_episode_guid( $post_id );
			return;
		}

		$this->maybe_store_episode_guid( $post_id, ssp_generate_episode_guid( $episode ) );
	}

	/**
	 * Get scheduled episodes.
	 *
	 * @return \WP_Post[]
	 */
	public function get_scheduled_episodes() {
		$args = array(
			'post_type'  => ssp_post_types(),
			'orderby'    => 'ID',
			'order'      => 'ASC',
			'meta_query' => array(
				array(
					'key'   => 'podmotor_schedule_upload',
					'value' => 1,
				),
			),
		);

		$query = new \WP_Query( $args );

		return $query->get_posts();
	}

	/**
	 * Get episodes by Podmotor episode ID.
	 *
	 * @param int $id Podmotor episode ID.
	 *
	 * @return int[]
	 */
	public function get_by_podmotor_episode_id( $id ) {
		$query = "SELECT pm.post_id
					FROM {$this->db->postmeta} AS pm
					WHERE pm.meta_key = 'podmotor_episode_id' AND pm.meta_value = %d
					GROUP BY pm.post_id";
		$query = $this->db->prepare( $query, $id );

		$post_ids = $this->db->get_col( $query );

		return is_array( $post_ids ) ? array_filter( array_map( 'intval', $post_ids ) ) : array();
	}

	/**
	 * Get episodes by Podmotor file ID.
	 *
	 * @param int $id Podmotor file ID.
	 *
	 * @return int[]
	 */
	public function get_by_podmotor_file_id( $id ) {
		$query = "SELECT pm.post_id
					FROM {$this->db->postmeta} AS pm
					WHERE pm.meta_key = 'podmotor_file_id' AND pm.meta_value = %d
					GROUP BY pm.post_id";
		$query = $this->db->prepare( $query, $id );

		$post_ids = $this->db->get_col( $query );

		return is_array( $post_ids ) ? array_filter( array_map( 'intval', $post_ids ) ) : array();
	}

	/**
	 * @param Failed_Sync_Episode[] $episodes
	 *
	 * @return void
	 */
	public function update_failed_sync_episodes_option( $episodes ) {
		update_option( 'ssp_failed_sync_episodes', $episodes, false );
	}

	/**
	 * @return Failed_Sync_Episode[]
	 */
	public function get_failed_sync_episodes_option() {
		return get_option( 'ssp_failed_sync_episodes', array() );
	}


	/**
	 * @return Failed_Sync_Episode[]
	 */
	public function get_failed_sync_episodes() {
		$episode_ids = array_filter( array_map( 'absint', ssp_episode_ids() ) );

		if ( empty( $episode_ids ) ) {
			return array();
		}

		$episode_ids = implode( ',', $episode_ids );
		$domain      = (string) parse_url( $this->site_url, PHP_URL_HOST );

		$query = "SELECT pm.post_id,
       					pm.meta_value AS `audio_file`,
       					pm2.meta_value AS `podmotor_file_id`,
       					pm3.meta_value AS `podmotor_episode_id`
					FROM {$this->db->postmeta} AS pm
         			LEFT JOIN {$this->db->postmeta} as pm2 ON pm.post_id = pm2.post_id AND pm2.meta_key = 'podmotor_file_id'
         			LEFT JOIN {$this->db->postmeta} as pm3 ON pm.post_id = pm3.post_id AND pm3.meta_key = 'podmotor_episode_id'
					WHERE pm.post_id IN ( $episode_ids ) AND pm.meta_key = 'audio_file'
					GROUP BY pm.post_id, podmotor_file_id
					HAVING audio_file > '' AND audio_file NOT LIKE %s AND
					       ( podmotor_file_id IS NULL OR podmotor_file_id = '' OR
					       podmotor_episode_id IS NULL OR podmotor_episode_id = '' )
					ORDER BY pm.post_id";
		$query = $this->db->prepare( $query, '%' . $this->db->esc_like( $domain ) . '%' );

		$res = $this->db->get_results( $query );

		if ( ! is_array( $res ) ) {
			return array();
		}

		foreach ( $res as $k => $item ) {
			$res[ $k ] = new Failed_Sync_Episode( $item );
		}

		return $res;
	}

	/**
	 * Return feed url for a specific episode.
	 *
	 * @param $id
	 *
	 * @return string
	 */
	public function get_feed_url( $id ) {
		$feed_series = 'default';
		$series_id   = $this->get_episode_series_id( $id );
		if ( $series_id ) {
			$series      = get_term_by( 'id', $series_id, ssp_series_taxonomy() );
			$feed_series = $series->slug;
		}

		$permalink_structure = get_option( 'permalink_structure' );

		if ( $permalink_structure ) {
			$feed_slug = apply_filters( 'ssp_feed_slug', SSP_CPT_PODCAST );
			$feed_url  = trailingslashit( home_url() ) . 'feed/' . $feed_slug;
		} else {
			$feed_url = trailingslashit( home_url() ) . '?feed=' . $this->token;
		}

		if ( $feed_series && 'default' !== $feed_series ) {
			if ( $permalink_structure ) {
				$feed_url .= '/' . $feed_series;
			} else {
				$feed_url .= '&podcast_series=' . $feed_series;
			}
		}

		$feed_url = apply_filters( 'ssp_feed_url', $feed_url );

		return $feed_url;
	}


	/**
	 * @param $episode_id
	 *
	 * @return int|null
	 */
	public function get_episode_series_id( $episode_id ) {
		return ssp_get_episode_series_id( $episode_id );
	}

	/**
	 * Gets the number of episodes per playlist page, from 1 to the playlist maximum.
	 *
	 * A limit of zero or below falls back to 10, or to the playlist maximum when that is lower.
	 *
	 * @since 3.18.0
	 *
	 * @param mixed $limit Requested limit.
	 *
	 * @return int
	 */
	protected function get_playlist_limit( $limit ) {
		$limit = (int) $limit;

		if ( $limit <= 0 ) {
			$limit = 10;
		}

		return min( $limit, $this->get_playlist_max_limit() );
	}

	/**
	 * Gets the maximum number of episodes a playlist returns per page.
	 *
	 * @since 3.18.0
	 *
	 * @return int
	 */
	protected function get_playlist_max_limit() {
		/**
		 * Filters the maximum number of episodes a playlist returns per page.
		 *
		 * A value that is not a whole number of 1 or more is ignored and the default is used.
		 *
		 * @since 3.18.0
		 *
		 * @param int $max_limit Maximum number of episodes per page. Default 100.
		 */
		$max_limit = apply_filters( 'ssp_podcast_playlist_max_limit', self::MAX_PLAYLIST_LIMIT );
		$max_limit = is_bool( $max_limit ) ? false : filter_var( $max_limit, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );

		return false === $max_limit ? self::MAX_PLAYLIST_LIMIT : $max_limit;
	}

	/**
	 * @param array $atts
	 *
	 * @return int[]|\WP_Post[]
	 */
	public function get_episodes( $atts ) {
		// Get all podcast post types
		$podcast_post_types = ssp_post_types( true );

		// Set up query arguments for fetching podcast episodes
		$query_args = array(
			'post_status'         => 'publish',
			'post_type'           => $podcast_post_types,
			'posts_per_page'      => $this->get_playlist_limit( $atts['limit'] ),
			'order'               => $atts['order'],
			'orderby'             => $atts['orderby'],
			'ignore_sticky_posts' => true,
			'post__in'            => is_array( $atts['include'] ) ? $atts['include'] : array(),
			'post__not_in'        => is_array( $atts['exclude'] ) ? $atts['exclude'] : array(),
			'paged'               => $atts['page'] > 0 ? $atts['page'] : 1,
		);

		// Make sure to only fetch episodes that have a media file
		$query_args['meta_query'] = array(
			array(
				'key'     => 'audio_file',
				'compare' => '!=',
				'value'   => '',
			),
		);

		// Limit query to episodes in defined series only
		if ( $atts['series'] && is_string( $atts['series'] ) ) {
			$series_arr = strpos( $atts['series'], ',' ) ? explode( ',', $atts['series'] ) : (array) $atts['series'];

			foreach ( $series_arr as $series ) {
				$query_args['tax_query'][] = array(
					'taxonomy' => ssp_series_taxonomy(),
					'field'    => 'slug',
					'terms'    => $series,
				);
			}

			if ( count( $series_arr ) > 1 ) {
				$query_args['tax_query']['relation'] = 'OR';
			}
		}

		// Limit query to only episodes with specified tag(s)
		if ( $atts['tag'] ) {
			$query_args['tag'] = $atts['tag'];
		}

		// Allow dynamic filtering of query args
		$query_args = apply_filters( 'ssp_podcast_playlist_query_args', $query_args );

		// Fetch all episodes for display
		return get_posts( $query_args );
	}

	/**
	 * @param array $atts
	 * @depreacted
	 * @use self::get_episodes() instead
	 *
	 * @return int[]|\WP_Post[]
	 */
	public function get_playlist_episodes( $atts ) {
		return $this->get_episodes( $atts );
	}

	/**
	 * @param int $podcast_id
	 *
	 * @return \WP_Post[]
	 */
	public function get_podcast_episodes( $podcast_id, $max = - 1 ) {
		// Get all podcast post types
		$podcast_post_types = ssp_post_types();

		// Set up query arguments for fetching podcast episodes
		$query_args = array(
			'post_status'    => 'publish',
			'post_type'      => $podcast_post_types,
			'posts_per_page' => $max,
		);

		$tax_query                 = ( 0 === $podcast_id ) ?
			array(
				'taxonomy' => ssp_series_taxonomy(),
				'operator' => 'NOT EXISTS',
			) :
			array(
				'taxonomy' => ssp_series_taxonomy(),
				'field'    => 'term_id',
				'terms'    => $podcast_id,
			);
		$query_args['tax_query'][] = $tax_query;

		// Fetch all episodes for display
		return get_posts( $query_args );
	}

	/**
	 * @param $post_id
	 *
	 * @return Sync_Status
	 */
	public function check_episode_sync_status( $post_id ) {
		$sync_status = $this->get_episode_sync_status( $post_id );
		$this->update_episode_sync_status( $post_id, $sync_status->status );

		return $sync_status;
	}

	/**
	 *
	 * @param int $post_id
	 *
	 * @return Sync_Status
	 * @throws \Exception
	 */
	public function get_episode_sync_status( $post_id ) {
		$status            = $this->get_episode_sync_status_option( $post_id );
		$file_id           = $this->get_podmotor_file_id( $post_id );
		$castos_episode_id = $this->get_podmotor_episode_id( $post_id );

		if ( Sync_Status::SYNC_STATUS_SYNCING === $status ) {
			do_action( 'ssp_check_episode_sync_status', $post_id, $status );
			$status = $this->get_episode_sync_status_option( $post_id );
		}

		// If there is a status let's return it.
		if ( $status && array_key_exists( $status, Sync_Status::get_available_sync_statuses() ) ) {
			if ( Sync_Status::SYNC_STATUS_SYNCED === $status && ( ! $file_id || ! $castos_episode_id ) ) {
				$status = Sync_Status::SYNC_STATUS_NONE;
			}

			return $this->maybe_add_error( $post_id, new Sync_Status( $status ) );
		}

		// Otherwise just guess the status
		return ( $file_id && $castos_episode_id ) ?
			new Sync_Status( Sync_Status::SYNC_STATUS_SYNCED ) :
			new Sync_Status( Sync_Status::SYNC_STATUS_NONE );
	}

	/**
	 * @param int         $post_id
	 * @param Sync_Status $status
	 *
	 * @return Sync_Status
	 */
	protected function maybe_add_error( $post_id, $status ) {
		$error         = Sync_Status::SYNC_STATUS_FAILED === $status->status ?
			$this->get_episode_sync_error( $post_id ) : '';
		$status->error = $error;

		return $status;
	}

	/**
	 * @param Sync_Status $status
	 *
	 * @return string
	 */
	public function get_episode_sync_label( $status ) {
		return ssp_renderer()->fetch( 'settings/sync-label', compact( 'status' ) );
	}

	/**
	 * @param string $title
	 * @param string $message
	 * @param string $error
	 *
	 * @return Sync_Status
	 */
	protected function sync_status( $title, $message, $error ) {
		return new Sync_Status( compact( 'title', 'message', 'error' ) );
	}

	/**
	 * @param int $post_id
	 *
	 * @return string
	 */
	public function get_podmotor_file_id( $post_id ) {
		return get_post_meta( $post_id, 'podmotor_file_id', true );
	}

	/**
	 * @param int $post_id
	 *
	 * @return string
	 */
	public function get_podmotor_episode_id( $post_id ) {
		return get_post_meta( $post_id, 'podmotor_episode_id', true );
	}

	/**
	 * @param int $post_id
	 *
	 * @return bool
	 */
	public function delete_podmotor_episode_id( $post_id ) {
		return delete_post_meta( $post_id, 'podmotor_episode_id' );
	}

	/**
	 * @param int $post_id
	 *
	 * @return bool
	 */
	public function delete_podmotor_file_id( $post_id ) {
		return delete_post_meta( $post_id, 'podmotor_file_id' );
	}

	/**
	 * @param int $post_id
	 *
	 * @return bool
	 */
	public function delete_sync_error( $post_id ) {
		return delete_post_meta( $post_id, self::META_SYNC_ERROR );
	}

	/**
	 * @param int $post_id
	 *
	 * @return void
	 */
	public function delete_sync_info( $post_id ) {
		$this->delete_podmotor_file_id( $post_id );
		$this->delete_podmotor_episode_id( $post_id );
		$this->delete_episode_sync_status( $post_id );
		$this->delete_sync_error( $post_id );
	}

	/**
	 * @param int $post_id
	 *
	 * @return bool
	 */
	public function delete_audio_file( $post_id ) {
		$meta_key = apply_filters( 'ssp_audio_file_meta_key', 'audio_file' );
		$res1     = delete_post_meta( $post_id, $meta_key );
		$res2     = delete_post_meta( $post_id, 'enclosure' );
		delete_post_meta( $post_id, 'duration' );
		delete_post_meta( $post_id, 'filesize' );
		delete_post_meta( $post_id, 'filesize_raw' );
		delete_post_meta( $post_id, 'date_recorded' );

		return $res1 || $res2;
	}

	/**
	 * @param int $episode_id
	 *
	 * @return mixed
	 */
	public function get_episode_sync_status_option( $episode_id ) {
		return get_post_meta( $episode_id, self::META_SYNC_STATUS, true );
	}

	/**
	 * @param int    $episode_id
	 * @param string $status
	 *
	 * @return bool|int
	 */
	public function update_episode_sync_status( $episode_id, $status ) {
		return update_post_meta( $episode_id, self::META_SYNC_STATUS, $status );
	}


	/**
	 * @param int $episode_id
	 *
	 * @return bool
	 */
	public function delete_episode_sync_status( $episode_id ) {
		return delete_post_meta( $episode_id, self::META_SYNC_STATUS );
	}

	/**
	 * @param $episode_id
	 *
	 * @return bool|int
	 */
	public function get_episode_sync_error( $episode_id ) {
		return get_post_meta( $episode_id, self::META_SYNC_ERROR, true );
	}

	/**
	 * @param $episode_id
	 * @param $error
	 *
	 * @return bool|int
	 */
	public function update_episode_sync_error( $episode_id, $error ) {
		return update_post_meta( $episode_id, self::META_SYNC_ERROR, $error );
	}

	/**
	 * @param $episode_id
	 *
	 * @return bool|int
	 */
	public function delete_episode_sync_error( $episode_id ) {
		return delete_post_meta( $episode_id, self::META_SYNC_ERROR );
	}

	/**
	 * @param $episode_id
	 *
	 * @return false|mixed|void
	 */
	public function get_podcast_title( $episode_id ) {
		$series_id = $this->get_episode_series_id( $episode_id );

		return $this->feed_handler->get_podcast_title( $series_id );
	}


	/**
	 * Get the latest episode ID for a player
	 *
	 * @return int
	 */
	public function get_latest_episode_id() {
		if ( is_admin() ) {
			$post_status = array( 'publish', 'draft', 'future' );
		} else {
			$post_status = array( 'publish' );
		}
		$args     = array(
			'fields'         => array( 'post_title, id' ),
			'posts_per_page' => 1,
			'post_type'      => ssp_post_types( true ),
			'post_status'    => $post_status,
		);
		$episodes = get_posts( $args );
		if ( empty( $episodes ) ) {
			return 0;
		}
		$episode = $episodes[0];

		return $episode->ID;
	}

	/**
	 * Resolves the episode a player plays.
	 *
	 * Outside an episode, such as on a page or in a template editor, the current episode
	 * falls back to the latest one.
	 *
	 * @since 3.17.1
	 *
	 * @param int|string $id Episode ID, 0 or '' for the current episode, -1 for the latest.
	 *
	 * @return int
	 */
	public function get_player_episode_id( $id ) {
		if ( $this->is_current_player_episode( $id ) ) {
			global $post;

			$allowed_post_types = array_merge( ssp_post_types(), array( 'auto_draft' ) );

			if ( empty( $post ) || ! in_array( $post->post_type, $allowed_post_types, true ) ) {
				// Possibly it's a page, or a Gutenberg template editor.
				return $this->get_latest_episode_id();
			}

			return $post->ID;
		}

		if ( in_array( $id, array( -1, '-1' ), true ) ) {
			return $this->get_latest_episode_id();
		}

		return (int) $id;
	}

	/**
	 * Checks whether a player episode ID means the current episode.
	 *
	 * @since 3.17.1
	 *
	 * @param int|string $id Episode ID.
	 *
	 * @return bool
	 */
	private function is_current_player_episode( $id ) {
		return in_array( $id, array( 0, '0', '' ), true );
	}

	/**
	 * Sets up the template data for the HTML5 player, based on the episode id passed.
	 *
	 * @param int      $id Episode id, 0 for current, -1 for latest
	 * @param \WP_Post $current_post Current post
	 *
	 * @return array
	 */
	public function get_player_data( $id, $current_post = null, $skip_empty_audio = true ) {
		try {
			$player_mode           = get_option( 'ss_podcasting_player_mode', 'dark' );
			$show_subscribe_button = 'on' === get_option( 'ss_podcasting_subscribe_button_enabled', 'on' );
			$show_share_button     = 'on' === get_option( 'ss_podcasting_share_button_enabled', 'on' );

			$is_current_episode = $this->is_current_player_episode( $id );
			$id                 = $this->get_player_episode_id( $id );

			if ( $is_current_episode ) {
				global $post;

				if ( $post && 'Auto Draft' === $post->post_title ) {
					$post->post_title = __( 'Current Episode', 'seriously-simple-podcasting' );
				}
			}

			$audio_file = $this->get_enclosure( $id );

			if ( $skip_empty_audio && empty( $audio_file ) ) {
				throw new \Exception();
			}

			$options_handler = new Options_Handler();

			/**
			 * Get the episode (post) object
			 * If the id passed is empty or 0, get_post will return the current post
			 */
			$episode          = isset( $post ) ? $post : get_post( $id );
			$current_post     = $current_post ?: $episode;
			$episode_duration = get_post_meta( $id, 'duration', true );
			$current_url      = get_permalink( $current_post->ID );

			$audio_file      = $this->get_player_url( $id, $audio_file );
			$album_art       = $this->get_album_art( $id, 'thumbnail' );
			$podcast_title   = $this->get_podcast_title( $id );
			$feed_url        = $this->get_feed_url( $id );
			$embed_code      = preg_replace( '/(\r?\n){2,}/', '\n\n', get_post_embed_html( 500, 350, $current_post ) );
			$subscribe_links = $options_handler->get_subscribe_urls( $id, 'subscribe_buttons' );

			// set any other info
			$template_data = array(
				'episode'               => $episode,
				'episode_id'            => $episode->ID,
				'date'                  => $this->format_post_date( $episode->post_date ),
				'duration'              => $episode_duration,
				'current_url'           => $current_url,
				'audio_file'            => $audio_file,
				'album_art'             => $album_art,
				'podcast_title'         => $podcast_title,
				'feed_url'              => $feed_url,
				'subscribe_links'       => $subscribe_links,
				'embed_code'            => $embed_code,
				'player_mode'           => $player_mode,
				'show_subscribe_button' => $show_subscribe_button,
				'show_share_button'     => $show_share_button,
				'title'                 => $episode->post_title,
				'excerpt'               => ssp_get_episode_excerpt( $episode->ID ),
				'player_id'             => wp_rand(),
				'add_empty_warning'     => false,
				'class'                 => '',
			);

			return apply_filters( 'ssp_html_player_data', $template_data );
		} catch ( \Exception $e ) {
			return apply_filters( 'ssp_html_player_data', array() );
		}
	}

	protected function format_post_date( $post_date, $format = 'M j, Y' ) {
		$timestamp = strtotime( $post_date );
		$format    = apply_filters( 'ssp_date_format', $format );

		return date( $format, $timestamp );
	}

	/**
	 * Get the unescaped media URL used by episode players.
	 *
	 * @since 3.18.0
	 *
	 * @param int         $episode_id Episode ID.
	 * @param string|null $enclosure  Previously retrieved enclosure, if available.
	 * @return string
	 */
	public function get_player_url( $episode_id, $enclosure = null ) {
		if ( ssp_episode_passthrough_required( $episode_id ) ) {
			// The download link is HTML-escaped; players escape the URL on output.
			$passthrough_url = html_entity_decode( $this->get_passthrough_url( $episode_id ), ENT_QUOTES, 'UTF-8' );

			return $this->add_video_extension_arg( $episode_id, $passthrough_url );
		}

		return null === $enclosure ? $this->get_enclosure( $episode_id ) : $enclosure;
	}

	/**
	 * Add the video file extension to a plain-permalink passthrough URL.
	 *
	 * WordPress renders a video player only when the source URL ends in a video extension,
	 * which the `?podcast_episode=` passthrough URL doesn't have.
	 *
	 * @since 3.18.0
	 *
	 * @param int    $episode_id      Episode ID.
	 * @param string $passthrough_url Passthrough URL for the episode.
	 * @return string
	 */
	private function add_video_extension_arg( $episode_id, $passthrough_url ) {
		if ( ! $passthrough_url || get_option( 'permalink_structure' ) || 'video' !== $this->get_episode_type( $episode_id ) ) {
			return $passthrough_url;
		}

		$path      = wp_parse_url( $this->get_enclosure( $episode_id ), PHP_URL_PATH );
		$file_type = wp_check_filetype( $path ? $path : '', wp_get_mime_types() );
		$extension = strtolower( (string) $file_type['ext'] );

		if ( ! in_array( $extension, wp_get_video_extensions(), true ) ) {
			return $passthrough_url;
		}

		return add_query_arg( 'ssp_video_file', 'video.' . $extension, $passthrough_url );
	}

	/**
	 * Get player link for episode.
	 *
	 * @param int $episode_id
	 *
	 * @return string
	 */
	public function get_passthrough_url( $episode_id ) {
		$file = $this->get_episode_download_link( $episode_id );

		// Switch to podcast player URL
		$file = str_replace( 'podcast-download', 'podcast-player', $file );

		return $file;
	}

	/**
	 * Get download link for episode
	 *
	 * @param $episode_id
	 * @param string $referrer
	 *
	 * @return string
	 */
	public function get_episode_download_link( $episode_id, $referrer = '' ) {

		// Get file URL
		$file = $this->get_enclosure( $episode_id );

		if ( ! $file ) {
			return '';
		}

		// Get download link based on permalink structure
		if ( get_option( 'permalink_structure' ) ) {
			$episode = get_post( $episode_id );
			// Get file extension - default to MP3 to prevent empty extension strings.
			$link = $this->home_url . 'podcast-download/' . $episode_id . '/' . $episode->post_name;

			// Avoid extensions if possible because the new NGINX version can't handle it properly.
			if ( ssp_episode_passthrough_required( $episode_id ) ) {
				$ext   = pathinfo( $file, PATHINFO_EXTENSION );
				$link .= $ext ? '.' . $ext : '.mp3';
			}
		} else {
			$link = add_query_arg( array( 'podcast_episode' => $episode_id ), $this->home_url );
		}

		// Allow for dynamic referrer
		$referrer = apply_filters( 'ssp_download_referrer', $referrer, $episode_id );

		// Add referrer flag if supplied
		if ( $referrer ) {
			$link = add_query_arg( array( 'ref' => $referrer ), $link );
		}

		// If there is a media file prefix, lets add it
		$series_id    = ssp_get_episode_series_id( $episode_id );
		$media_prefix = ssp_get_media_prefix( $series_id );
		if ( $media_prefix ) {
			$link = parse_episode_url_with_media_prefix( $link, $media_prefix );
		}

		return apply_filters( 'ssp_episode_download_link', esc_url( $link ), $episode_id, $file );
	}

	/**
	 * Get episode enclosure
	 *
	 * @param integer $episode_id ID of episode
	 *
	 * @return string              URL of enclosure
	 */
	public function get_enclosure( $episode_id = 0 ) {

		if ( $episode_id ) {
			$file = get_post_meta( $episode_id, apply_filters( 'ssp_audio_file_meta_key', 'audio_file' ), true );

			return apply_filters( 'ssp_episode_enclosure', $file, $episode_id );
		}

		return '';
	}

	/**
	 * Set episode enclosure
	 *
	 * @param integer $episode_id ID of episode.
	 *
	 * @return int|bool  Meta ID if the key didn't exist, true on successful update, false on failure
	 */
	public function set_enclosure( $episode_id, $enclosure ) {
		$meta_key = apply_filters( 'ssp_audio_file_meta_key', 'audio_file' );

		return update_post_meta( $episode_id, $meta_key, $enclosure );
	}


	/**
	 * Get Album Art for Player
	 *
	 * Iteratively tries to find the correct album art based on whether the desired image is of square aspect ratio.
	 * Falls back to default album art if it can not find the correct ones.
	 *
	 * @param int $episode_id ID of the episode being loaded into the player
	 *
	 * @return array [ $src, $width, $height ]
	 */
	public function get_album_art( $episode_id = false, $size = 'full' ) {

		/**
		 * In case the episode id is not passed
		 */
		if ( ! $episode_id ) {
			return $this->get_no_album_art_image_array();
		}

		/**
		 * Option 1: if the episode has a custom field image that is square, then use that
		 */
		$thumb_id = get_post_meta( $episode_id, 'cover_image_id', true );
		if ( ! empty( $thumb_id ) ) {
			$image_data_array = ssp_get_attachment_image_src( $thumb_id, $size );
			if ( ssp_is_image_square( $image_data_array ) ) {
				return apply_filters( 'ssp_album_art', $image_data_array, $episode_id, $size, 'cover_image' );
			}
		}

		/**
		 * Option 2: if the episode belongs to a series, which has an image that is square, then use that
		 */
		$series_id = $this->get_episode_series_id( $episode_id );

		if ( $series_id ) {
			$series_image_attachment_id = get_term_meta( $series_id, $this->token . '_series_image_settings', true );
		}

		if ( ! empty( $series_image_attachment_id ) ) {
			$image_data_array = ssp_get_attachment_image_src( $series_image_attachment_id, $size );
			if ( ssp_is_image_square( $image_data_array ) ) {
				return apply_filters( 'ssp_album_art', $image_data_array, $episode_id, $size, 'series_image' );
			}
		}

		/**
		 * Option 3: if the series feed settings have an image that is square, then use that
		 */
		if ( $series_id ) {
			$feed_image = get_option( 'ss_podcasting_data_image_' . $series_id, false );
		}

		if ( ! empty( $feed_image ) ) {
			$feed_image_attachment_id = attachment_url_to_postid( $feed_image );
			$image_data_array         = ssp_get_attachment_image_src( $feed_image_attachment_id, $size );
			if ( ssp_is_image_square( $image_data_array ) ) {
				return apply_filters( 'ssp_album_art', $image_data_array, $episode_id, $size, 'series_feed_image' );
			}
		}

		/**
		 * Option 4: if the default feed settings have an image that is square, then use that
		 */
		$feed_image = get_option( 'ss_podcasting_data_image', false );
		if ( $feed_image ) {
			$feed_image_attachment_id = attachment_url_to_postid( $feed_image );
			$image_data_array         = ssp_get_attachment_image_src( $feed_image_attachment_id, $size );
			if ( ssp_is_image_square( $image_data_array ) ) {
				return apply_filters( 'ssp_album_art', $image_data_array, $episode_id, $size, 'default_feed_image' );
			}
		}

		/**
		 * Option 5: if the post has a featured image, use that (no squareness check —
		 * the HTML5 player handles non-square images via CSS)
		 *
		 * @param bool $use_featured Whether to use the featured image. Default true.
		 * @param int  $episode_id   The episode post ID.
		 */
		$use_featured_image = apply_filters( 'ssp_use_featured_image_for_player', true, $episode_id );

		if ( $use_featured_image ) {
			$thumb_id = get_post_thumbnail_id( $episode_id );
			if ( ! empty( $thumb_id ) ) {
				$image_data_array = ssp_get_attachment_image_src( $thumb_id, $size );
				if ( ! empty( $image_data_array['src'] ) ) {
					return apply_filters( 'ssp_album_art', $image_data_array, $episode_id, $size, 'featured_image' );
				}
			}
		}

		/**
		 * Option 6: None of the above passed, return the no-album-art image
		 */
		$image_data_array = $this->get_no_album_art_image_array();

		return apply_filters( 'ssp_album_art', $image_data_array, $episode_id, $size, 'no_album_art_image' );
	}

	/**
	 * Get featured image src.
	 *
	 * @param int $episode_id ID of the episode.
	 *
	 * @return array|null [ $src, $width, $height ]
	 *
	 * @since 2.9.9
	 */
	public function get_featured_image_src( $episode_id, $size = 'full' ) {
		$thumb_id = get_post_thumbnail_id( $episode_id );
		if ( empty( $thumb_id ) ) {
			return null;
		}
		return ssp_get_attachment_image_src( $thumb_id, $size );
	}


	/**
	 * Returns the no album art image
	 *
	 * @return array
	 */
	public function get_no_album_art_image_array() {
		$src    = SSP_PLUGIN_URL . 'assets/images/no-album-art.png';
		$width  = 300;
		$height = 300;

		$img_data = compact( 'src', 'width', 'height' );

		return apply_filters( 'ssp_no_album_image', $img_data );
	}


	/**
	 * Gather a list of the last 3 episodes for the Elementor Recent Episodes Widget
	 *
	 * @param array $args {
	 *     Optional. Array or string of Query parameters.
	 *
	 * @type int $episodes_number Number of episodes. Default: 3.
	 * @type string $episode_types Episode types. Variants: all_podcast_types, podcast. Default: podcast.
	 * @type string $order_by Order by field. Variants: published, recorded. Default: published.
	 * @type string $podcast_term Fetch episodes from the specified podcast.
	 * @type int $paged Page number.
	 * }
	 *
	 * @return WP_Query
	 */
	public function get_episodes_query( $args = array() ) {
		$defaults = array(
			'episodes_number' => 3,
			'episode_types'   => 'all_podcast_types',
			'order_by'        => 'published',
			'podcast_term'    => 0,
			'paged'           => 1,
			'order'           => 'DESC',
		);

		$args = wp_parse_args( $args, $defaults );

		$post_types = ( 'all_podcast_types' === $args['episode_types'] ) ? ssp_post_types( true ) : SSP_CPT_PODCAST;

		$query = array(
			'posts_per_page' => $args['episodes_number'],
			'post_type'      => $post_types,
			'post_status'    => array( 'publish' ),
			'paged'          => $args['paged'],
			'order'          => $args['order'],
		);

		if ( 'recorded' === $args['order_by'] ) {
			$query['orderby']  = 'meta_value';
			$query['meta_key'] = 'date_recorded';
		}

		if ( $args['podcast_term'] ) {
			$query['tax_query'] = array(
				array(
					'taxonomy' => ssp_series_taxonomy(),
					'field'    => 'id',
					'terms'    => $args['podcast_term'],
				),
			);
		}

		return new WP_Query( $query );
	}

	/**
	 * @return int[]
	 */
	public function get_orphan_episode_ids() {
		$series_terms = get_terms(
			array(
				'taxonomy'   => ssp_series_taxonomy(),
				'hide_empty' => false,
				'fields'     => 'all',
			)
		);

		$series_terms = array_column( $series_terms, 'slug' );

		$args           = ssp_episodes( - 1, '', true, '', $series_terms );
		$args['fields'] = 'ids';

		return get_posts( $args );
	}

	/**
	 * Get the type of podcast episode (audio or video)
	 *
	 * @param int $episode_id ID of episode
	 *
	 * @return string  The type of the episode (audio|video).
	 */
	public function get_episode_type( $episode_id = 0 ) {

		if ( ! $episode_id ) {
			return false;
		}

		$type = get_post_meta( $episode_id, 'episode_type', true );

		if ( ! $type ) {
			$type = 'audio';
		}

		return $type;
	}


	/**
	 * Get size of media file
	 *
	 * @param string $file File name & path
	 *
	 * @return boolean       File size on success, boolean false on failure
	 */
	public function get_file_size( $file = '' ) {

		/**
		 * ssp_enable_get_file_size filter to allow this functionality to be disabled programmatically
		 */
		$enabled = apply_filters( 'ssp_enable_get_file_size', true );
		if ( ! $enabled ) {
			return false;
		}

		if ( $file ) {

			// Include media functions if necessary
			if ( ! function_exists( 'wp_read_audio_metadata' ) ) {
				require_once ABSPATH . 'wp-admin/includes/media.php';
			}

			$local_file = $this->get_local_file_path( $file );
			$data       = $local_file ? wp_read_audio_metadata( $local_file ) : false;

			$raw = $formatted = '';

			if ( $data ) {
				$raw       = $data['filesize'];
				$formatted = $this->format_bytes( $raw );
			} else {
				$data = $this->get_safe_remote_file_headers( $file );

				if ( 200 === wp_remote_retrieve_response_code( $data ) && isset( $data['headers']['content-length'] ) ) {
					$raw       = $data['headers']['content-length'];
					$formatted = $this->format_bytes( $raw );
				}
			}

			if ( $raw || $formatted ) {
				$size = array(
					'raw'       => $raw,
					'formatted' => $formatted,
				);

				return apply_filters( 'ssp_file_size', $size, $local_file ? $local_file : $file );
			}
		}

		return false;
	}

	/**
	 * Fetches remote headers after checking each redirect destination.
	 *
	 * @since 3.18.2
	 * @param string $url Media URL.
	 * @return array|false HTTP response, or false if the request cannot be made safely.
	 */
	protected function get_safe_remote_file_headers( $url ) {
		$max_requests = 6; // The first request and up to five redirects.
		$cookies      = array();

		for ( $request = 1; $request <= $max_requests; $request++ ) {
			if ( ! $url || ! $this->is_safe_file_size_host( $url ) ) {
				return false;
			}

			$response = wp_safe_remote_head(
				$url,
				array(
					'timeout'     => 10,
					'redirection' => 0,
					'cookies'     => $cookies,
				)
			);
			if ( is_wp_error( $response ) ) {
				return false;
			}

			$status = wp_remote_retrieve_response_code( $response );
			if ( $status < 300 || $status > 399 ) {
				return $response;
			}

			$cookies = $this->get_redirect_cookies( $response );
			$url     = $this->resolve_redirect_url( $url, wp_remote_retrieve_header( $response, 'location' ) );
		}

		return false;
	}

	/**
	 * Gets the cookies to send with the next redirect request, including those already sent.
	 *
	 * Reads the raw values, because wp_remote_retrieve_cookies() decodes them and they are not encoded again.
	 *
	 * @since 3.18.2
	 * @param array $response HTTP response.
	 * @return \WP_Http_Cookie[]
	 */
	protected function get_redirect_cookies( $response ) {
		$http_response = $response['http_response'] ?? null;
		if ( ! $http_response instanceof \WP_HTTP_Requests_Response ) {
			return array();
		}

		$cookies = array();
		foreach ( $http_response->get_response_object()->cookies as $cookie ) {
			if ( $cookie->is_expired() ) {
				continue;
			}

			$cookies[] = new \WP_Http_Cookie(
				array(
					'name'      => $cookie->name,
					'value'     => $cookie->value,
					'expires'   => $cookie->attributes['max-age'] ?? $cookie->attributes['expires'] ?? null, // Max-Age wins; Requests stores it as a timestamp.
					'path'      => $cookie->attributes['path'] ?? null,
					'domain'    => $cookie->attributes['domain'] ?? null,
					'host_only' => $cookie->flags['host-only'] ?? null,
				)
			);
		}

		return $cookies;
	}

	/**
	 * Resolves a redirect's Location header against the URL that sent it.
	 *
	 * Uses the Requests library because WP_Http::make_absolute_url() can loop forever
	 * on crafted paths in older supported WordPress versions.
	 *
	 * @since 3.18.2
	 * @param string       $url      URL that answered with the redirect.
	 * @param string|array $location Location header; the last one counts if there are several.
	 * @return string|false Absolute URL, or false if it cannot be resolved.
	 */
	protected function resolve_redirect_url( $url, $location ) {
		if ( is_array( $location ) ) {
			$location = end( $location );
		}

		// Resolving gets slow for very long values.
		if ( ! is_string( $location ) || '' === $location || strlen( $location ) > 8192 ) {
			return false;
		}

		$iri_class = class_exists( '\\WpOrg\\Requests\\Iri' ) ? '\\WpOrg\\Requests\\Iri' : '\\Requests_IRI';

		try {
			$resolved = $iri_class::absolutize( $url, $location );

			return $resolved ? $resolved->uri : false;
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * Checks that a URL's host does not point to an internal IPv4 address.
	 *
	 * Makes the same exceptions as WordPress: the site's own host, and hosts allowed
	 * through the http_request_host_is_external filter.
	 *
	 * @since 3.18.2
	 * @param string $url Media URL.
	 * @return bool Whether the host is eligible for a safe HTTP request.
	 */
	protected function is_safe_file_size_host( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}

		$site_host = wp_parse_url( get_option( 'home' ), PHP_URL_HOST );
		if ( is_string( $site_host ) && 0 === strcasecmp( $host, $site_host ) ) {
			return true;
		}

		$host      = trim( $host, '.' );
		$addresses = filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ? array( $host ) : gethostbynamel( $host );
		if ( ! $addresses ) {
			return false;
		}

		foreach ( $addresses as $address ) {
			if ( $this->is_internal_ip( $address ) ) {
				return (bool) apply_filters( 'http_request_host_is_external', false, $host, $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Use the core HTTP host filter.
			}
		}

		return true;
	}

	/**
	 * Checks whether an IPv4 address belongs to an internal range.
	 *
	 * @since 3.18.2
	 * @param string $address IPv4 address.
	 * @return bool
	 */
	protected function is_internal_ip( $address ) {
		foreach ( self::INTERNAL_IP_RANGES as $range ) {
			list( $network, $prefix_length ) = explode( '/', $range );

			$host_bits = 32 - (int) $prefix_length;
			if ( 0 === ( ip2long( $address ) ^ ip2long( $network ) ) >> $host_bits ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get duration of audio file
	 *
	 * @param string $file File name & path
	 *
	 * @return mixed        File duration on success, boolean false on failure
	 */
	public function get_file_duration( $file ) {
		/**
		 * ssp_enable_get_file_duration filter to allow this functionality to be disabled programmatically
		 */
		$enabled = apply_filters( 'ssp_enable_get_file_duration', true );
		if ( ! $enabled ) {
			return false;
		}

		if ( $file ) {

			// Include media functions if necessary
			if ( ! function_exists( 'wp_read_audio_metadata' ) ) {
				require_once ABSPATH . 'wp-admin/includes/media.php';
			}

			$local_file = $this->get_local_file_path( $file );
			$data       = $local_file ? wp_read_audio_metadata( $local_file ) : false;

			$duration = false;

			if ( isset( $data['length_formatted'] ) && strlen( $data['length_formatted'] ) > 0 ) {
				$duration = $data['length_formatted'];
			} elseif ( isset( $data['length'] ) && strlen( $data['length'] ) > 0 ) {
				$duration = gmdate( 'H:i:s', $data['length'] );
			}

			// getID3 reports half the real duration for some mono MP3s. Working it out from
			// the frame count is a no-op for the rest, so every mono file takes this path
			// rather than us second-guessing which ones getID3 got wrong.
			if ( $this->is_mono_mp3( $data ) ) {
				$frame_duration = $this->get_mp3_frame_based_duration( $local_file );

				if ( false !== $frame_duration ) {
					$duration = $frame_duration;
				}
			}

			return apply_filters( 'ssp_file_duration', $duration, $local_file ? $local_file : $file );
		}

		return false;
	}

	/**
	 * Checks whether audio metadata describes a mono MP3, the case getID3 mis-times.
	 *
	 * @since 3.17.0
	 *
	 * @param array $data Metadata as returned by wp_read_audio_metadata().
	 *
	 * @return bool
	 */
	protected function is_mono_mp3( $data ) {
		return ! empty( $data['dataformat'] )
			&& 'mp3' === $data['dataformat']
			&& isset( $data['channels'] )
			&& 1 === (int) $data['channels'];
	}

	/**
	 * Loads WordPress's bundled getID3, unless a copy is already available.
	 *
	 * @since 3.17.0
	 *
	 * @return bool Whether the getID3 class can be used.
	 */
	protected function ensure_getid3() {
		// Mirrors the guard in wp_read_audio_metadata() — another plugin may have
		// loaded its own copy, and redeclaring the class is fatal.
		if ( class_exists( 'getID3', false ) ) {
			return true;
		}

		$getid3 = ABSPATH . WPINC . '/ID3/getid3.php';

		// A failed require is a fatal, and fatals cannot be caught.
		if ( ! file_exists( $getid3 ) ) {
			return false;
		}

		require_once $getid3;

		return true;
	}

	/**
	 * Calculates MP3 duration from the frame count in the Xing/Info header.
	 *
	 * @since 3.17.0
	 *
	 * @param string $file Local file path.
	 *
	 * @return string|false Formatted duration, or false if it cannot be calculated.
	 */
	protected function get_mp3_frame_based_duration( $file ) {
		if ( ! is_readable( $file ) ) {
			return false;
		}

		if ( ! $this->ensure_getid3() ) {
			return false;
		}

		try {
			$id3  = new \getID3();
			$info = $id3->analyze( $file );

			if ( empty( $info['fileformat'] ) || 'mp3' !== $info['fileformat'] ) {
				return false;
			}

			$mpeg = isset( $info['mpeg']['audio'] ) ? $info['mpeg']['audio'] : array();

			$frames      = isset( $mpeg['VBR_frames'] ) ? (int) $mpeg['VBR_frames'] : 0;
			$sample_rate = isset( $info['audio']['sample_rate'] ) ? (int) $info['audio']['sample_rate'] : 0;

			$samples_per_frame = $this->mp3_samples_per_frame(
				isset( $mpeg['version'] ) ? (string) $mpeg['version'] : '',
				isset( $mpeg['layer'] ) ? (string) $mpeg['layer'] : ''
			);

			if ( $frames <= 0 || ! $sample_rate || ! $samples_per_frame ) {
				return false;
			}

			// new \getID3() above should have loaded getid3_lib, but a foreign build may not.
			if ( ! method_exists( 'getid3_lib', 'PlaytimeString' ) ) {
				return false;
			}

			return \getid3_lib::PlaytimeString( (int) round( $frames * $samples_per_frame / $sample_rate ) );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Returns the samples-per-frame for an MPEG audio version and layer.
	 *
	 * @since 3.17.0
	 *
	 * @param string $version MPEG version ('1', '2' or '2.5').
	 * @param string $layer   MPEG layer ('1', '2' or '3').
	 *
	 * @return int Samples per frame, or 0 when unknown.
	 */
	protected function mp3_samples_per_frame( $version, $layer ) {
		// Layers 1 and 2 are the same across every MPEG version.
		if ( '1' === $layer ) {
			return 384;
		}

		if ( '2' === $layer ) {
			return 1152;
		}

		if ( '3' === $layer ) {
			if ( '1' === $version ) {
				return 1152;
			}

			// Guessing here would halve the duration of an MPEG-1 file.
			return in_array( $version, array( '2', '2.5' ), true ) ? 576 : 0;
		}

		return 0;
	}

	/**
	 * Format filesize for display
	 *
	 * @param int $size Raw file size
	 * @param int $precision Level of precision for formatting
	 *
	 * @return int|false          Formatted file size on success, false on failure
	 */
	protected function format_bytes( $size, $precision = 2 ) {

		if ( $size ) {
			$base           = log( $size ) / log( 1024 );
			$suffixes       = array( '', 'k', 'M', 'G', 'T' );
			$formatted_size = round( pow( 1024, $base - floor( $base ) ), $precision ) . $suffixes[ floor( $base ) ];

			return apply_filters( 'ssp_file_size_formatted', $formatted_size, $size );
		}

		return false;
	}

	/**
	 * Builds the WordPress-standard enclosure meta value: "url\nsize\nmime\n".
	 *
	 * Mirrors core do_enclose() so the `enclosure` meta stays parseable by WP core's
	 * rss_enclosure() and by other podcasting plugins. The size is always numeric
	 * (0 when unknown) and the MIME type is always derived from the file extension,
	 * so the value always carries three newline-separated parts.
	 *
	 * @param string     $url  Enclosure file URL.
	 * @param int|string $size Raw file size in bytes; 0/empty when unknown.
	 * @param string     $mime Optional MIME type; derived from the URL when empty.
	 *
	 * @return string Formatted enclosure value, or empty string when no URL is given.
	 */
	public function format_enclosure( $url, $size = 0, $mime = '' ) {
		if ( ! $url ) {
			return '';
		}

		if ( ! $mime ) {
			$mime = $this->get_file_mime_type( $url );
		}

		return $url . "\n" . intval( $size ) . "\n" . $mime . "\n";
	}

	/**
	 * Derives a MIME type from a file URL's extension, defaulting to audio/mpeg.
	 *
	 * Keeps the enclosure value's third part non-empty even for URLs WordPress
	 * can't map, matching the audio-first default of Feed_Handler::get_feed_item_mime_type().
	 *
	 * @param string $url File URL.
	 *
	 * @return string MIME type.
	 */
	public function get_file_mime_type( $url ) {
		$filetype = wp_check_filetype( $url );
		$mime     = empty( $filetype['type'] ) ? '' : $filetype['type'];

		return apply_filters( 'ssp_enclosure_mime_type', $mime ? $mime : 'audio/mpeg', $url );
	}

	/**
	 * Resolves an uploads URL to a local audio or video file.
	 *
	 * @since 3.18.2 Returns false for URLs that cannot be mapped to an uploads media file.
	 *
	 * @param string $url File URL.
	 * @return string|false Resolved file path, or false if the URL cannot be mapped.
	 */
	public function get_local_file_path( $url ) {
		$uploads = wp_upload_dir();
		if ( ! is_string( $url ) || empty( $uploads['baseurl'] ) || empty( $uploads['basedir'] ) ) {
			return false;
		}

		$base_url = trailingslashit( $uploads['baseurl'] );
		$origin   = $this->get_url_origin( $url );
		if ( ! $origin || $origin !== $this->get_url_origin( $base_url ) ) {
			return false;
		}

		$path      = (string) wp_parse_url( $url, PHP_URL_PATH );
		$base_path = (string) wp_parse_url( $base_url, PHP_URL_PATH );
		if ( 0 !== strpos( $path, $base_path ) ) {
			return false;
		}

		$relative_path = rawurldecode( substr( $path, strlen( $base_path ) ) );
		if ( false !== strpos( $relative_path, "\0" ) ) {
			return false;
		}

		$base_dir = realpath( $uploads['basedir'] );
		$file     = realpath( trailingslashit( $uploads['basedir'] ) . $relative_path );
		if ( ! $base_dir || ! $file || ! is_file( $file ) ) {
			return false;
		}

		// realpath() has resolved any "../" and symlinks, so this proves the file is inside uploads.
		if ( 0 !== strpos( wp_normalize_path( $file ), trailingslashit( wp_normalize_path( $base_dir ) ) ) ) {
			return false;
		}

		$filetype = wp_check_filetype( $file );

		return preg_match( '#^(audio|video)/#', (string) $filetype['type'] ) ? $file : false;
	}

	/**
	 * Gets the host and port of an HTTP or HTTPS URL, ignoring which of the two it uses.
	 *
	 * @since 3.18.2
	 * @param string $url URL.
	 * @return string|false Host and port, or false if the URL is not plain HTTP(S).
	 */
	protected function get_url_origin( $url ) {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}

		if ( ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}

		return strtolower( $parts['host'] ) . ':' . ( $parts['port'] ?? '' );
	}


	/**
	 * Get episode from audio file
	 *
	 * @param  string $file File name & path
	 * @return object       Episode post object
	 */
	public function get_episode_from_file( $file = '' ) {
		global $post;

		$episode = false;

		if ( $file != '' ) {
			$post_types = ssp_post_types( true );

			$args = array(
				'post_type'      => $post_types,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'meta_key'       => 'audio_file',
				'meta_value'     => $file,
			);

			$qry = new WP_Query( $args );

			if ( $qry->have_posts() ) {
				while ( $qry->have_posts() ) {
					$qry->the_post();
					$episode = $post;
					break;
				}
			}
		}

		return apply_filters( 'ssp_episode_from_file', $episode, $file );
	}
}
