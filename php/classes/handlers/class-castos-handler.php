<?php
/**
 * Castos Handler
 *
 * Handles all interactions with the Castos API.
 *
 * @package SeriouslySimplePodcasting
 * @category Handlers
 * @author Castos
 */

namespace SeriouslySimplePodcasting\Handlers;

use Exception;
use SeriouslySimplePodcasting\Entities\API_File_Data;
use SeriouslySimplePodcasting\Entities\API_Podcast;
use SeriouslySimplePodcasting\Entities\Castos_Response;
use SeriouslySimplePodcasting\Entities\Castos_Response_Episode;
use SeriouslySimplePodcasting\Entities\Sync_Status;
use SeriouslySimplePodcasting\Entities\Episode_File_Data;
use SeriouslySimplePodcasting\Helpers\Log_Helper;
use SeriouslySimplePodcasting\Interfaces\Service;
use SeriouslySimplePodcasting\Repositories\Episode_Repository;
use SeriouslySimplePodcasting\Repositories\Sync_Refusal_Repository;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Castos_Handler
 *
 * Handles all interactions with the Castos API, including podcast syncing,
 * episode management, and subscriber management.
 *
 * @package SeriouslySimplePodcasting
 */
class Castos_Handler implements Service {

	/**
	 * Minimum image size in pixels for episode cover images.
	 *
	 * @const int
	 */
	const MIN_IMG_SIZE = 300;

	/**
	 * API request timeout in seconds.
	 *
	 * @const int
	 */
	const TIMEOUT = 45;

	/**
	 * Option name for storing the Castos account email.
	 *
	 * @const string
	 */
	const API_EMAIL_OPTION = 'ss_podcasting_podmotor_account_email';

	/**
	 * Option name for storing the Castos API token.
	 *
	 * @const string
	 */
	const API_TOKEN_OPTION = 'ss_podcasting_podmotor_account_api_token';

	/**
	 * Key used to store and remove the disconnect constant notice.
	 *
	 * @const string
	 */
	const DISCONNECT_NOTICE_KEY = 'castos_disconnected';

	/**
	 * Transient name for storing cached podcasts data.
	 *
	 * @const string
	 */
	const TRANSIENT_PODCASTS = 'ssp_castos_podcasts';

	/**
	 * Transient name for storing the Castos account email.
	 *
	 * @const string
	 */
	const TRANSIENT_API_EMAIL = 'ssp_castos_api_email';

	/**
	 * @var string
	 */
	protected $api_token;

	/**
	 * Response array
	 *
	 * @var array
	 *
	 * Todo: get rid of storing response?
	 */
	public $response = array();

	/**
	 * @var Log_Helper
	 */
	public $logger;

	/**
	 * @var Feed_Handler
	 * */
	protected $feed_handler;

	/**
	 * @var Admin_Notifications_Handler
	 * */
	protected $notifications_handler;

	/**
	 * Stores Castos sync refusals against podcast series terms.
	 *
	 * @var Sync_Refusal_Repository
	 */
	protected $sync_refusal_repository;

	/**
	 * Stores episode GUIDs before episodes are pushed.
	 *
	 * @var Episode_Repository
	 */
	protected $episode_repository;

	/**
	 * @var Sync_Status[] $cached_podcast_statuses
	 * */
	protected $cached_podcast_statuses;

	/**
	 * @var array $cached_responses
	 * */
	protected $cached_responses;


	/**
	 * Castos_Handler constructor.
	 *
	 * @param Feed_Handler                $feed_handler
	 * @param Log_Helper                  $log_helper
	 * @param Admin_Notifications_Handler $notifications_handler
	 * @param Sync_Refusal_Repository     $sync_refusal_repository Sync refusal repository.
	 * @param Episode_Repository          $episode_repository      Episode repository.
	 */
	public function __construct( $feed_handler, $log_helper, $notifications_handler, Sync_Refusal_Repository $sync_refusal_repository, Episode_Repository $episode_repository ) {
		$this->feed_handler            = $feed_handler;
		$this->logger                  = $log_helper;
		$this->notifications_handler   = $notifications_handler;
		$this->sync_refusal_repository = $sync_refusal_repository;
		$this->episode_repository      = $episode_repository;

		add_filter( 'http_request_args', array( $this, 'authorization_headers' ), 10, 2 );
		add_action( 'add_option_' . self::API_TOKEN_OPTION, array( $this, 'refresh_active_token' ), 1, 0 );
		add_action( 'update_option_' . self::API_TOKEN_OPTION, array( $this, 'refresh_active_token' ), 1, 0 );
		add_action( 'delete_option_' . self::API_TOKEN_OPTION, array( $this, 'refresh_active_token' ), 1, 0 );
	}


	/**
	 * Adds authorization headers
	 *
	 * @since 3.4.1
	 *
	 * @param array  $args Request arguments.
	 * @param string $url Request URL.
	 *
	 * @return mixed
	 */
	public function authorization_headers( $args, $url ) {
		if ( ! $this->is_castos_url( $url ) ) {
			return $args;
		}

		$ssp_headers     = array(
			'Authorization'    => 'Bearer ' . $this->api_token(),
			// Castos matches Origin against the domain stored when this site connected.
			'Origin'           => home_url(),
			'X-SSP-Website'    => home_url(),
			'X-SSP-Version'    => SSP_VERSION,
			'X-SSP-WP-Version' => get_bloginfo( 'version' ),
		);
		$args['headers'] = array_merge( $ssp_headers, $args['headers'] );

		return $args;
	}

	/**
	 * Checks whether a URL matches the configured Castos origin.
	 *
	 * @since 3.17.1
	 *
	 * @param string $url Request URL.
	 *
	 * @return bool
	 */
	protected function is_castos_url( $url ) {
		$castos_origin = $this->get_url_origin( SSP_CASTOS_APP_URL );

		return '' !== $castos_origin && $castos_origin === $this->get_url_origin( $url );
	}

	/**
	 * Gets the lowercase HTTP(S) origin, including its effective port.
	 *
	 * @since 3.17.1
	 *
	 * @param string $url URL to parse.
	 *
	 * @return string Origin in scheme://host:port format, or an empty string for invalid URLs.
	 */
	protected function get_url_origin( $url ) {
		$parsed_url = wp_parse_url( $url );

		if ( empty( $parsed_url['scheme'] ) || empty( $parsed_url['host'] ) ) {
			return '';
		}

		$scheme = strtolower( $parsed_url['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return '';
		}

		$default_port = 'https' === $scheme ? 443 : 80;
		$port         = isset( $parsed_url['port'] ) ? $parsed_url['port'] : $default_port;

		return $scheme . '://' . strtolower( $parsed_url['host'] ) . ':' . $port;
	}

	/**
	 * @return string
	 */
	protected function api_token() {
		if ( ! isset( $this->api_token ) ) {
			$this->api_token = get_option( self::API_TOKEN_OPTION, '' );
		}

		return $this->api_token;
	}

	/**
	 * Sets up the response array
	 */
	protected function setup_default_response() {
		$this->response = array(
			'status'  => 'error',
			'message' => 'An error occurred.',
		);
	}

	/**
	 * Updates the response array
	 *
	 * @param string $key Response key.
	 * @param mixed  $value Response value.
	 */
	protected function update_response( $key, $value ) {
		$this->response[ $key ] = $value;
	}

	public function remove_api_credentials() {
		delete_option( self::API_EMAIL_OPTION ); // Not used since 3.5.0
		if ( ! delete_option( self::API_TOKEN_OPTION ) ) {
			$this->refresh_active_token();
		}
	}

	/**
	 * Connect to Castos API and validate API credentials
	 *
	 * @param string $account_api_token
	 *
	 * @return Castos_Response
	 */
	public function connect( $account_api_token ) {

		$response = new Castos_Response();

		if ( empty( $account_api_token ) ) {
			$response->message = 'Invalid API Token.';

			return $response;
		}

		$api_url = SSP_CASTOS_APP_URL . 'api/v2/ssp/connect';

		$this->logger->log( 'Connecting to Castos : API URL', $api_url );

		$args = array(
			'timeout' => 45,
			'body'    => array(
				'website' => get_home_url(),
			),
			'headers' => array(
				'Authorization' => 'Bearer ' . $account_api_token,
			),
		);

		$app_response = wp_remote_post( $api_url, $args );

		$this->logger->log( 'Connect to Castos: App Response', $app_response );

		$response->update( $app_response );

		return $response;
	}

	/**
	 * Gets connected user email.
	 *
	 * @since 3.5.0
	 *
	 * @return string
	 */
	public function get_email() {
		try {
			$this->logger->log( __METHOD__ );

			$cache_key = self::TRANSIENT_API_EMAIL;

			if ( $email = get_transient( $cache_key ) ) {
				return $email;
			}

			$res = $this->me();

			$email = isset( $res['email'] ) ? $res['email'] : '';

			set_transient( $cache_key, $email, MINUTE_IN_SECONDS );

			return $email;
		} catch ( \Exception $e ) {
			return '';
		}
	}

	public function set_token( $token ) {
		if ( ! update_option( self::API_TOKEN_OPTION, $token ) ) {
			// An unchanged or failed update does not dispatch the option hook.
			$this->refresh_active_token();
		}
	}

	/**
	 * Refresh credentials before other option hooks can make Castos requests.
	 *
	 * @return void
	 */
	public function refresh_active_token() {
		$this->change_active_token( get_option( self::API_TOKEN_OPTION, '' ) );
	}

	/**
	 * Switch the active credentials and discard data cached for the previous account.
	 *
	 * @param string $token Active API token.
	 * @return void
	 */
	protected function change_active_token( $token ) {
		$this->api_token               = $token;
		$this->cached_podcast_statuses = array();
		$this->cached_responses        = array();
		$this->clear_podcasts_cache();
		delete_transient( self::TRANSIENT_API_EMAIL );
	}


	/**
	 * Connect to Castos API and validate API credentials
	 *
	 * @param string $account_api_token
	 * @param string $account_email
	 *
	 * @return array
	 */
	public function me(): ?array {
		try {
			$res = $this->send_request( 'api/v2/' );
			return $res;
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * Asks Castos to start syncing the podcast; Castos then pulls the data
	 * itself through the SSP REST API.
	 *
	 * @param int         $series_id     Series term ID.
	 * @param string|null $confirm_action Confirmation action.
	 *
	 * @return array|null Merged HTTP status and response body, or null on a transport error.
	 */
	public function trigger_podcast_sync( $series_id, $confirm_action = null ) {
		$this->logger->log( __METHOD__, compact( 'series_id', 'confirm_action' ) );
		$endpoint = sprintf( 'api/v2/ssp/podcast-sync/%d', intval( $series_id ) );
		$body     = Sync_Refusal_Repository::ACTION_CONNECT === $confirm_action
			? array( 'confirm_action' => Sync_Refusal_Repository::ACTION_CONNECT )
			: array();

		$response = $this->send_request_with_status( $endpoint, $body, 'POST' );
		if ( null === $response ) {
			return null;
		}

		$is_success = 200 === (int) $response['http_status'];

		$this->handle_sync_refusal_response( $series_id, $response['body'], $is_success );

		if ( $is_success ) {
			$this->clear_podcasts_cache();
		}

		return array_merge( $response['http_response'], $response['body'] );
	}

	/**
	 * Store or clear a refusal based on a Castos response pair.
	 *
	 * @since 3.18.0
	 *
	 * @param int   $series_id  Series term ID.
	 * @param array $body       Decoded Castos response body.
	 * @param bool  $is_success Whether Castos accepted the request.
	 *
	 * @return void
	 */
	protected function handle_sync_refusal_response( $series_id, array $body, $is_success ): void {
		if ( $is_success ) {
			$this->sync_refusal_repository->clear( $series_id );

			return;
		}

		$refusal = $this->build_sync_refusal( $series_id, $body );

		if ( null !== $refusal ) {
			$this->sync_refusal_repository->record( $series_id, $refusal );
		}
	}

	/**
	 * Build the refusal to store from a refused Castos response body.
	 *
	 * @since 3.18.0
	 *
	 * @param int   $series_id Series term ID.
	 * @param array $body      Decoded Castos response body.
	 *
	 * @return array|null Refusal data, or null when the response carries no refusal to store.
	 */
	protected function build_sync_refusal( $series_id, array $body ): ?array {
		$code = isset( $body['code'] ) ? (string) $body['code'] : '';

		if ( '' === $code ) {
			return null;
		}

		$refusal_codes = array(
			Sync_Refusal_Repository::CODE_DETAILS_DIFFER,
			Sync_Refusal_Repository::CODE_ALREADY_IN_USE,
		);
		$is_known_code = in_array( $code, $refusal_codes, true );
		$podcast_id    = isset( $body['podcast_id'] ) && is_numeric( $body['podcast_id'] ) ? (int) $body['podcast_id'] : 0;

		// A known refusal is about a specific Castos podcast, so it is useless without one.
		if ( $is_known_code && $podcast_id <= 0 ) {
			return null;
		}

		$refusal = array(
			'code'        => $code,
			'podcast_id'  => $podcast_id,
			'differences' => isset( $body['differences'] ) && is_array( $body['differences'] ) ? array_keys( $body['differences'] ) : array(),
			'guid'        => ssp_get_podcast_guid( $series_id ),
		);

		// An unknown code has no SSP copy, so Castos's own error is shown instead.
		if ( ! $is_known_code ) {
			$refusal['error'] = isset( $body['error'] ) ? (string) $body['error'] : '';
		}

		return $refusal;
	}

	/**
	 * Triggers the podcast import fom the Import settings screen
	 *
	 * @deprecated After the new sync process was made in 2.23.0
	 * @todo: remove after 3.0.0
	 */
	public function trigger_podcast_import() {
		$this->setup_default_response();

		$api_url = SSP_CASTOS_APP_URL . 'api/user/import';
		$this->logger->log( $api_url );

		$post_body = array(
			'api_token' => $this->api_token(),
		);
		$this->logger->log( $post_body );

		$app_response = wp_remote_get(
			$api_url,
			array(
				'timeout' => 45,
				'body'    => $post_body,
			)
		);

		if ( is_wp_error( $app_response ) ) {
			$this->update_response( 'message', 'An error occurred connecting to the Castos server to trigger the podcast import.' );
			$this->logger->log( $this->response );

			return $this->response;
		}

		$this->update_response( 'status', 'success' );
		$this->update_response( 'message', 'Podcast import started successfully.' );

		return $this->response;
	}

	/**
	 * Upload Podcast episode data to Seriously Simple Hosting
	 * Should only happen once the file has been uploaded to Seriously Simple Hosting Storage
	 *
	 * @param \WP_Post $post
	 *
	 * @return Castos_Response_Episode
	 */
	public function upload_episode_to_castos( $post ) {

		$response = new Castos_Response_Episode();

		try {
			if ( empty( $post ) || empty( $post->ID ) || empty( $post->post_title ) ) {
				throw new \Exception( __( 'Invalid episode data when uploading to Castos', 'seriously-simple-podcasting' ) );
			}

			$api_url = SSP_CASTOS_APP_URL . 'api/v2/posts/create';

			/**
			 * Don't trigger this unless we have a valid file id
			 */
			$podmotor_file_id = ssp_castos_file_id( $post->ID );
			if ( empty( $podmotor_file_id ) ) {
				throw new \Exception( __( 'Invalid file data when uploading the episode to Castos', 'seriously-simple-podcasting' ) );
			}

			/**
			 * Don't trigger this unless we have a valid file id
			 */
			$podmotor_episode_id = get_post_meta( $post->ID, 'podmotor_episode_id', true );
			if ( $podmotor_episode_id ) {
				$api_url = SSP_CASTOS_APP_URL . 'api/v2/posts/update';
			}

			$series_id = ssp_get_episode_series_id( $post->ID );

			$post_body = array(
				'token'          => $this->api_token(),
				'post_id'        => $post->ID,
				'post_title'     => $post->post_title,
				'post_content'   => $this->get_episode_content( $post->ID, $series_id ),
				'keywords'       => get_keywords_for_episode( $post->ID ),
				'series_number'  => get_post_meta( $post->ID, 'itunes_season_number', true ),
				'episode_number' => get_post_meta( $post->ID, 'itunes_episode_number', true ),
				'episode_type'   => get_post_meta( $post->ID, 'itunes_episode_type', true ),
				'post_date'      => $post->post_date,
				'post_date_gmt'  => $post->post_date_gmt,
				'file_id'        => $podmotor_file_id,
				'series_id'      => $series_id,
			);

			if ( ! empty( $podmotor_episode_id ) ) {
				$post_body['id'] = $podmotor_episode_id;
			}

			$this->episode_repository->ensure_episode_guid( $post->ID );
			$episode_guid = ssp_episode_guid( $post->ID );
			if ( is_string( $episode_guid ) && '' !== $episode_guid ) {
				$post_body['ssp_episode_guid'] = $episode_guid;
			}

			$this->logger->log( 'API URL', $api_url );

			$image_payload = $this->get_image_for_castos( $post, $podmotor_episode_id );
			if ( $image_payload !== null ) {
				$post_body['featured_image_url'] = $image_payload;
			}

			$this->logger->log( 'Post body', $post_body );

			$options = array(
				'body'    => wp_json_encode( $post_body ),
				'headers' => array(
					'Content-Type' => 'application/json',
				),
				'timeout' => 60,
			);

			$app_response = wp_remote_post( $api_url, $options );

			$this->logger->log( 'Upload episode app_response', $app_response );

			if ( is_wp_error( $app_response ) ) {
				throw new \Exception( $app_response->get_error_message() );
			}

			$response->update( $app_response );

			return $response;
		} catch ( \Exception $e ) {
			$this->logger->log( __METHOD__ . ': ' . $e->getMessage() . '; $post:' . serialize( $post ) );
			$response->message = $e->getMessage();

			return $response;
		}
	}


	/**
	 * Get episode content.
	 *
	 * @since 2.11.0
	 *
	 * @param int $series_id
	 *
	 * @param int $episode_id
	 *
	 * @return string
	 */
	public function get_episode_content( $episode_id, $series_id ) {
		$is_excerpt_mode = $this->feed_handler->is_excerpt_mode( $series_id );

		// Castos serves its own private feeds, so it receives the real show notes.
		$frontend = ssp_frontend_controller();
		$removed  = $frontend->suspend_private_content_filters();

		try {
			$content = $this->feed_handler->get_feed_item_description( $episode_id, $is_excerpt_mode );
		} finally {
			$frontend->restore_private_content_filters( $removed );
		}

		return $content;
	}

	/**
	 * Gets cover image url
	 *
	 * @param \WP_Post $post Post object.
	 *
	 * @return string
	 */
	public function get_episode_image_url( $post ) {
		$key    = 'cover_image';
		$id_key = 'cover_image_id';

		$episode_image = filter_input( INPUT_POST, $key, FILTER_VALIDATE_URL );
		$attachment_id = filter_input( INPUT_POST, $id_key );

		if ( ! $episode_image || ! $this->is_valid_episode_image( $attachment_id ) ) {
			$episode_image = get_post_meta( $post->ID, $key, true );
			$attachment_id = get_post_meta( $post->ID, $id_key, true );
		}

		if ( ! $episode_image || ! $this->is_valid_episode_image( $attachment_id ) ) {
			/**
			 * Controls whether the featured image is used as a fallback for the Castos sync image.
			 *
			 * @param bool $use_featured Whether to use the featured image. Default true.
			 * @param int  $episode_id   The episode post ID.
			 */
			$use_featured = apply_filters( 'ssp_use_featured_image_for_castos', true, $post->ID );

			if ( $use_featured ) {
				$episode_image = get_the_post_thumbnail_url( $post, 'full' );
				$attachment_id = get_post_thumbnail_id( $post );
			}
		}

		if ( ! $episode_image || ! $this->is_valid_episode_image( $attachment_id ) ) {
			$episode_image = '';
		}

		return $episode_image;
	}

	/**
	 * Resolves the featured_image_url value for the Castos API payload.
	 *
	 * @param \WP_Post   $post                Post object.
	 * @param string|int $podmotor_episode_id  Castos episode ID (empty for new episodes).
	 *
	 * @return string|null Image URL, empty string to clear, or null to omit the key.
	 */
	private function get_image_for_castos( $post, $podmotor_episode_id ) {
		$image_url           = $this->get_episode_image_url( $post );
		$is_existing_episode = ! empty( $podmotor_episode_id );

		// Has a valid image — always send it
		if ( ! empty( $image_url ) ) {
			return $image_url;
		}

		// New episode — nothing to clear on Castos
		if ( ! $is_existing_episode ) {
			return null;
		}

		// Existing episode with no image — clear if allowed
		/**
		 * Controls whether SSP sends an empty image value to Castos to clear a stale image.
		 *
		 * @param bool $allow   Whether to allow image removal. Default true.
		 * @param int  $post_id The episode post ID.
		 */
		$allow_removal = apply_filters( 'ssp_allow_castos_image_removal', true, $post->ID );

		return $allow_removal ? '' : null;
	}

	/**
	 * @param int $attachment_id
	 *
	 * @return bool
	 */
	public function is_valid_episode_image( $attachment_id ) {
		if ( empty( $attachment_id ) ) {
			return false;
		}

		$image = wp_get_attachment_image_src( $attachment_id, 'full' );

		if ( empty( $image[1] ) || empty( $image[2] ) ) {
			return false;
		}

		$width  = $image[1];
		$height = $image[2];

		return ( $width === $height ) && $width >= self::MIN_IMG_SIZE;
	}

	/**
	 * @param string $url
	 *
	 * @return API_File_Data
	 * @throws Exception
	 */
	public function get_file_data( $url ) {
		$this->logger->log( __METHOD__ );

		$url = esc_url_raw( $url );

		$res = $this->send_request( sprintf( 'api/v2/ssp/files?file_path=%s', $url ) );

		return new API_File_Data( $res );
	}


	/**
	 * Delete a post from Castos when it's trashed in WordPress
	 *
	 * @param \WP_Post $post
	 *
	 * @return bool
	 */
	public function delete_episode( $post ) {
		$this->setup_default_response();

		if ( empty( $post ) ) {
			$this->logger->log( 'Post to trash empty', array( 'post', $post ) );

			return false;
		}

		$episode_id = get_post_meta( $post->ID, 'podmotor_episode_id', true );
		if ( empty( $episode_id ) ) {
			$this->logger->log( 'Episode ID to trash empty', array( 'episode_id', $episode_id ) );

			return false;
		}

		$api_url = SSP_CASTOS_APP_URL . 'api/v2/posts/delete';

		$post_body = array(
			'token' => $this->api_token(),
			'id'    => $episode_id,
		);

		$api_response = wp_remote_request(
			$api_url,
			array(
				'method'  => 'DELETE',
				'timeout' => 45,
				'body'    => $post_body,
				'headers' => array(
					'X-SSP-VERSION' => ssp_version(),
				),
			)
		);

		$this->logger->log( 'Delete Episode api_response', $api_response );

		return true;
	}

	/**
	 * Upload series data to Castos
	 *
	 * @param array $podcast_data
	 *
	 * @return array
	 */
	public function update_podcast_data( $podcast_data ) {
		$this->setup_default_response();

		if ( empty( $podcast_data ) ) {
			$this->update_response( 'message', 'Invalid Podcast data' );
			$this->logger->log( 'Invalid Podcast data when uploading' );

			return $this->response;
		}

		$api_url = SSP_CASTOS_APP_URL . 'api/v2/series/create';

		$this->logger->log( 'API URL', $api_url );

		$podcast_data['token'] = $this->api_token();

		$app_response = wp_remote_post(
			$api_url,
			array(
				'timeout' => 45,
				'body'    => $podcast_data,
				'headers' => array(
					'X-SSP-VERSION' => ssp_version(),
				),
			)
		);

		if ( is_wp_error( $app_response ) ) {
			$this->logger->log( 'An unknown error occurred sending series data to castos: ' . $app_response->get_error_message() );
			$this->update_response( 'message', 'An unknown error occurred: ' . $app_response->get_error_message() );

			return $this->response;
		}

		$response_body = json_decode( wp_remote_retrieve_body( $app_response ), true );
		$response_body = is_array( $response_body ) ? $response_body : array();
		$this->logger->log( 'Response Object', $response_body );

		// Castos can answer 200 with a failure body, so the body decides success, not the status code.
		$is_success = 200 === (int) wp_remote_retrieve_response_code( $app_response ) && ! empty( $response_body['status'] );

		if ( isset( $podcast_data['series_id'] ) ) {
			$this->handle_sync_refusal_response( $podcast_data['series_id'], $response_body, $is_success );
		}

		if ( empty( $response_body['status'] ) ) {
			$this->logger->log( 'An error occurred uploading the series data to Castos', $response_body );
			$this->update_response( 'message', 'An error occurred uploading the series data to Castos' );

			return $this->response;
		}

		$this->logger->log( 'Podcast data successfully uploaded to Castos' );
		// The push can link the podcast, so the next connection check must see a fresh list.
		$this->clear_podcasts_cache();
		$this->update_response( 'status', 'success' );
		$this->update_response( 'message', 'Podcast data successfully uploaded to Castos' );

		return $this->response;
	}


	/**
	 * @return API_Podcast[]
	 */
	public function get_podcast_items() {
		$podcast_list = $this->get_podcast_list();

		return null === $podcast_list ? array() : $this->build_podcast_items( $podcast_list );
	}

	/**
	 * Gets the raw Castos podcast list, or null when it can't be fetched.
	 *
	 * @since 3.18.0
	 *
	 * @return array|null
	 */
	protected function get_podcast_list() {
		$podcasts = $this->get_podcasts();
		if ( ! isset( $podcasts['data']['podcast_list'] ) || ! is_array( $podcasts['data']['podcast_list'] ) ) {
			return null;
		}

		return $podcasts['data']['podcast_list'];
	}

	/**
	 * Builds podcast entities from a raw Castos podcast list.
	 *
	 * @since 3.18.0
	 *
	 * @param array $podcast_list Raw Castos podcast list.
	 *
	 * @return API_Podcast[]
	 */
	protected function build_podcast_items( $podcast_list ) {
		$items = array();
		foreach ( $podcast_list as $data ) {
			$items[] = new API_Podcast( $data );
		}

		return $items;
	}

	/**
	 * Get the Castos podcast list, optionally bypassing its transient cache.
	 *
	 * @param bool $force_refresh Whether to fetch a live response from Castos.
	 *
	 * @return array
	 */
	public function get_podcasts( $force_refresh = false ) {
		if ( empty( $this->api_token() ) ) {
			$this->setup_default_response();
			$this->update_response( 'message', 'Castos arguments not set' );

			return $this->response;
		}

		if ( ! $force_refresh && ( $cache = get_transient( self::TRANSIENT_PODCASTS ) ) ) {
			return $cache;
		}

		$this->setup_default_response();

		$api_url = SSP_CASTOS_APP_URL . 'api/v2/podcasts';

		$this->logger->log( 'Get podcasts', $api_url );

		$api_payload = array(
			'timeout' => 45,
			'body'    => array(
				'token'        => $this->api_token(),
				'show_details' => true,
			),
			'headers' => array(
				'X-SSP-VERSION' => ssp_version(),
			),
		);

		$app_response = wp_remote_get( $api_url, $api_payload );

		if ( is_wp_error( $app_response ) ) {
			$this->update_response( 'message', 'An error occurred connecting to the Castos server to get podcasts lists.' );
			$this->logger->log( 'response', $this->response );

			set_transient( self::TRANSIENT_PODCASTS, $this->response, MINUTE_IN_SECONDS );

			return $this->response;
		}

		$podcasts = json_decode( wp_remote_retrieve_body( $app_response ), true );

		// Any HTTP reply used to count as success, so an error page or a 5xx was
		// cached as an empty podcasts list.
		if ( 200 !== (int) wp_remote_retrieve_response_code( $app_response ) || ! isset( $podcasts['data']['podcast_list'] ) ) {
			$this->update_response( 'message', 'Castos did not return a podcasts list.' );
			$this->logger->log( 'Unexpected podcasts response', $app_response );

			set_transient( self::TRANSIENT_PODCASTS, $this->response, MINUTE_IN_SECONDS );

			return $this->response;
		}

		$this->update_response( 'status', 'success' );
		$this->update_response( 'message', 'Successfully retrieved podcasts.' );
		$this->update_response( 'data', $podcasts['data'] );

		set_transient( self::TRANSIENT_PODCASTS, $this->response, MINUTE_IN_SECONDS );

		return $this->response;
	}

	public function clear_podcasts_cache() {
		delete_transient( self::TRANSIENT_PODCASTS );
	}


	/**
	 * @param int $series_id
	 *
	 * @return array|null
	 * @throws Exception
	 */
	public function update_default_series_id( $series_id ) {

		$podcast = $this->get_podcast_by_series( 0 );
		if ( ! $podcast ) {
			return null;
		}

		$api_url = 'api/v2/podcasts/' . $podcast->id;

		$args = array(
			'series_id' => $series_id,
		);

		return $this->send_request( $api_url, $args, 'POST' );
	}

	/**
	 * Checks whether a series may be linked to a Castos podcast.
	 *
	 * When the site is connected but the Castos podcast list can't be fetched,
	 * the link is assumed, so an outage can't unlock changes to a linked podcast.
	 *
	 * @since 3.18.0
	 *
	 * @param int $series_id Series ID.
	 *
	 * @return bool
	 */
	public function is_series_connected( $series_id ) {
		if ( ! ssp_is_connected_to_castos() ) {
			return false;
		}

		// One snapshot for both checks, so an expiry between two reads can't unlock it.
		$podcast_list = $this->get_podcast_list();
		if ( null === $podcast_list ) {
			return true;
		}

		return null !== $this->find_podcast_by_series( $this->build_podcast_items( $podcast_list ), $series_id );
	}

	/**
	 * @param int $series_id Series ID.
	 *
	 * @return API_Podcast|null
	 */
	public function get_podcast_by_series( $series_id ) {
		return $this->find_podcast_by_series( $this->get_podcast_items(), $series_id );
	}

	/**
	 * Finds the Castos podcast linked to a series.
	 *
	 * @since 3.18.0
	 *
	 * @param API_Podcast[] $podcasts  Castos podcasts.
	 * @param int           $series_id Series ID.
	 *
	 * @return API_Podcast|null
	 */
	protected function find_podcast_by_series( $podcasts, $series_id ) {
		foreach ( $podcasts as $podcast ) {
			if ( $series_id === $podcast->series_id ) {
				return $podcast;
			}
		}

		return null;
	}


	/**
	 * @param int $series_id Series ID.
	 *
	 * @return Sync_Status
	 * @throws Exception
	 */
	public function get_podcast_sync_status( $series_id ) {
		if ( ! empty( $this->cached_podcast_statuses[ $series_id ] ) ) {
			return $this->cached_podcast_statuses[ $series_id ];
		}
		$status = new Sync_Status( Sync_Status::SYNC_STATUS_NONE );
		$res    = $this->get_podcasts();
		if ( ! empty( $res['data']['podcast_list'] ) ) {
			foreach ( $res['data']['podcast_list'] as $podcast ) {
				if ( isset( $podcast['series_id'] ) && $podcast['series_id'] === $series_id ) {
					$status = $this->retrieve_sync_status_by_podcast_data( $podcast );
					break;
				}
			}
		}
		$this->cached_podcast_statuses[ $series_id ] = $status;

		return $status;
	}


	/**
	 * @param array $castos_podcast
	 *
	 * @return Sync_Status
	 * @throws Exception
	 */
	public function retrieve_sync_status_by_podcast_data( $castos_podcast ) {
		$map    = array(
			'none'                  => Sync_Status::SYNC_STATUS_NONE,
			'in_progress'           => Sync_Status::SYNC_STATUS_SYNCING,
			'completed'             => Sync_Status::SYNC_STATUS_SYNCED,
			'completed_with_errors' => Sync_Status::SYNC_STATUS_SYNCED_WITH_ERRORS,
			'failed'                => Sync_Status::SYNC_STATUS_FAILED,
		);
		$status = new Sync_Status( Sync_Status::SYNC_STATUS_NONE );
		if ( isset( $castos_podcast['ssp_import_status'] ) && array_key_exists( $castos_podcast['ssp_import_status'], $map ) ) {
			$status = new Sync_Status( $map[ $castos_podcast['ssp_import_status'] ] );
		}

		return $status;
	}


	/**
	 * Gets podcast subscribers.
	 *
	 * @param int $podcast_id
	 *
	 * @return array
	 * @throws Exception
	 */
	public function get_podcast_subscribers( $podcast_id = null ) {
		$this->logger->log( __METHOD__ );

		$args = $podcast_id ? array( 'podcast_id' => $podcast_id ) : array();

		$res = $this->send_request( 'api/v2/private-subscribers', $args );

		return ! empty( $res['subscribers'] ) ? $res['subscribers'] : array();
	}


	/**
	 * Gets subscriber subscriptions by email.
	 *
	 * @param string $email
	 *
	 * @return array
	 */
	public function get_subscriptions_by_email( $email ) {
		$this->logger->log( __METHOD__ );

		$cache_key = 'ssp_castos_api_subscriptions_' . $email;

		$subscriptions = wp_cache_get( $cache_key );

		if ( $subscriptions && is_array( $subscriptions ) ) {
			return $subscriptions;
		}

		$res = $this->send_request( "api/v2/private-subscribers/email/$email" );

		if ( isset( $res['subscriptions'] ) ) {
			wp_cache_add( $cache_key, $res['subscriptions'] );
		}

		return ! empty( $res['subscriptions'] ) ? $res['subscriptions'] : array();
	}


	/**
	 * @param $castos_episode_id
	 *
	 * @return Episode_File_Data
	 * @throws Exception
	 */
	public function get_episode_file_data( $castos_episode_id ) {
		$this->logger->log( __METHOD__ );

		$cache_key = 'ssp_castos_api_episode_ads_' . $castos_episode_id;

		$file_data = wp_cache_get( $cache_key );

		if ( $file_data ) {
			return $file_data;
		}

		$res = $this->send_request( sprintf( 'api/v2/ssp/episodes/%d/file', $castos_episode_id ) );

		$file_data = new Episode_File_Data( $res );

		wp_cache_add( $cache_key, $file_data, '', MINUTE_IN_SECONDS );

		return $file_data;
	}


	/**
	 * Add single podcast subscriber.
	 *
	 * @param int    $podcast_id
	 * @param string $email
	 * @param string $name
	 *
	 * @throws Exception
	 */
	public function add_podcast_subscriber( $podcast_id, $email, $name ) {
		$this->logger->log( __METHOD__, compact( 'podcast_id', 'email', 'name' ) );

		if ( empty( $podcast_id ) || empty( $email ) ) {
			throw new Exception( __METHOD__ . ': Wrong arguments!' );
		}

		return $this->send_request( 'api/v2/private-subscribers', compact( 'podcast_id', 'email', 'name' ), 'POST' );
	}


	/**
	 * Add subscriber to multiple podcasts.
	 *
	 * @param array  $podcast_ids
	 * @param string $email
	 * @param string $name
	 *
	 * @return array|null
	 */
	public function add_subscriber_to_podcasts( $podcast_ids, $email, $name ) {
		$this->logger->log( __METHOD__, compact( 'podcast_ids', 'email', 'name' ) );

		$podcasts = array();

		if ( empty( $podcast_ids ) ) {
			return;
		}

		foreach ( $podcast_ids as $podcast_id ) {
			$podcasts[] = array( 'id' => $podcast_id );
		}

		$subscribers = array(
			array(
				'email' => $email,
				'name'  => $name,
			),
		);

		return $this->send_request( 'api/v2/create-private-subscribers', compact( 'podcasts', 'subscribers' ), 'POST' );
	}


	/**
	 * Add subscriber to multiple podcasts.
	 *
	 * @param array $podcast_ids
	 * @param array $subscribers {
	 *  array(
	 *     Subscriber data
	 *
	 * @type string $email User email.
	 * @type string $name User name.
	 *  )
	 * }
	 *
	 * @return int Number of added subscribers sent to all podcasts
	 */
	public function add_subscribers_to_podcasts( $podcast_ids, $subscribers ) {
		$count = 0;
		$this->logger->log(
			__METHOD__,
			array(
				'podcast_ids' => $podcast_ids,
				'subscribers' => array_keys( $subscribers ),
			)
		);

		$podcasts = array();

		foreach ( $podcast_ids as $podcast_id ) {
			$podcasts[] = array( 'id' => $podcast_id );
		}

		// If there's a lot of subscribers, API might fail, so let's chunk it and send 100 users per request
		$subscribers_groups = array_chunk( $subscribers, 100 );

		foreach ( $subscribers_groups as $subscribers_group ) {

			// Make sure that all subscribers are valid (have email and name);
			$subscribers_to_send = array_map(
				function ( $s ) {
					if ( empty( $s['email'] ) || empty( $s['name'] ) ) {
							$this->logger->log( __METHOD__, 'Error: wrong subscriber data: ' . print_r( $s, true ) );

							return null;
					}

					return array(
						'email' => $s['email'],
						'name'  => $s['name'],
					);
				},
				$subscribers_group
			);

			$subscribers_to_send = array_filter( $subscribers_to_send );

			$res = $this->send_request(
				'api/v2/create-private-subscribers',
				array(
					'podcasts'    => $podcasts,
					'subscribers' => $subscribers_to_send,
				),
				'POST'
			);

			if ( ! empty( $res['success'] ) ) {
				$count += count( $subscribers_to_send );
			} else {
				$this->logger->log( __METHOD__, 'API response error!' );
			}
		}

		return $count;
	}

	/**
	 * Revoke subscriber from multiple podcasts.
	 *
	 * @param array    $podcast_ids
	 * @param string[] $emails
	 *
	 * @return int Number of revoked subscribers from all podcasts
	 */
	public function revoke_subscribers_from_podcasts( $podcast_ids, $emails ) {
		$count = 0;
		$this->logger->log( __METHOD__, compact( 'podcast_ids', 'emails' ) );

		// If there's a lot of emails, API might fail, so let's chunk it and send 100 per request
		$email_groups = array_chunk( $emails, 100 );

		foreach ( $podcast_ids as $podcast_id ) {
			foreach ( $email_groups as $email_group ) {
				$subscribers = array();
				foreach ( $email_group as $email ) {
					$subscribers[] = array(
						'email'      => $email,
						'podcast_id' => $podcast_id,
					);
				}
				$res = $this->send_request( 'api/v2/revoke-private-subscribers', compact( 'subscribers' ), 'POST' );

				if ( ! empty( $res['success'] ) ) {
					$count += count( $subscribers );
				} else {
					$this->logger->log( __METHOD__, 'API response error!' );
				}
			}
		}

		return $count;
	}


	/**
	 * Revoke subscriber from multiple podcasts.
	 *
	 * @param array  $podcast_ids
	 * @param string $email
	 *
	 * @return array|null
	 */
	public function revoke_subscriber_from_podcasts( $podcast_ids, $email ) {
		$this->logger->log( __METHOD__, compact( 'podcast_ids', 'email' ) );

		if ( empty( $podcast_ids ) ) {
			return;
		}

		$subscribers = array();

		foreach ( $podcast_ids as $podcast_id ) {
			$subscribers[] = array(
				'email'      => $email,
				'podcast_id' => $podcast_id,
			);
		}

		return $this->send_request( 'api/v2/revoke-private-subscribers', compact( 'subscribers' ), 'POST' );
	}


	/**
	 * Sends request to Castos API.
	 *
	 * @param string $api_url
	 * @param array  $args
	 *
	 * @return array Response object or the default errors array.
	 * @throws Exception
	 */
	protected function send_request( $api_url, $args = array(), $method = 'GET' ): ?array {
		$response = $this->send_request_with_status( $api_url, $args, $method );
		if ( null === $response ) {
			return null;
		}

		return array_merge( $response['http_response'], $response['body'] );
	}

	/**
	 * Sends a request to Castos and retains the decoded body and HTTP status.
	 *
	 * @since 3.18.0
	 *
	 * @param string $api_url API endpoint.
	 * @param array  $args    Request arguments.
	 * @param string $method  HTTP method.
	 *
	 * @return array|null Response body and HTTP response data, or null on transport error.
	 * @throws Exception If Castos arguments are not set.
	 */
	protected function send_request_with_status( $api_url, $args = array(), $method = 'GET' ): ?array {
		// If we already sent this request, return cached response.
		$args_hash = md5( serialize( $args ) );
		if ( isset( $this->cached_responses[ $method ][ $api_url ][ $args_hash ] ) ) {
			return $this->cached_responses[ $method ][ $api_url ][ $args_hash ];
		}

		$token = apply_filters( 'ssp_castos_api_token', $this->api_token(), $api_url, $args, $method );

		if ( empty( $this->api_token() ) ) {
			throw new Exception( __( 'Castos arguments not set', 'seriously-simple-podcasting' ) );
		}

		$this->setup_default_response();

		$full_api_url = trailingslashit( SSP_CASTOS_APP_URL ) . ltrim( $api_url, '/' );

		$this->logger->log( sprintf( 'Sending %s request to: ', $method ), compact( 'api_url', 'args', 'method' ) );

		// Some endpoints ask for token, some - for api_token. Let's provide both.
		$default_args = array(
			'token'     => $token,
			'api_token' => $token,
		);

		$body = array_merge( $default_args, $args );

		$app_response = wp_remote_request(
			$full_api_url,
			array(
				'timeout' => self::TIMEOUT,
				'method'  => $method,
				'body'    => $body,
				'headers' => array(
					'X-SSP-VERSION' => ssp_version(),
				),
			)
		);

		$this->logger->log( 'Response:', $app_response );

		if ( is_wp_error( $app_response ) ) {
			$this->logger->log( 'Response error: ' . $app_response->get_error_message() );
			$this->update_response( 'message', 'An unknown error occurred: ' . $app_response->get_error_message() );

			return null;
		}

		$body = json_decode( wp_remote_retrieve_body( $app_response ), true );
		$body = is_array( $body ) ? $body : array();

		$http_response = isset( $app_response['response'] ) && is_array( $app_response['response'] ) ? $app_response['response'] : array();
		$http_status   = isset( $http_response['code'] ) ? (int) $http_response['code'] : (int) wp_remote_retrieve_response_code( $app_response );
		$response      = array_merge( $http_response, $body );

		// Castos already disconnected the account, so only the local side is left to clear.
		if ( isset( $response['code'], $response['message'] ) && 400 === (int) $response['code'] && strpos( $response['message'], 'disconnected' ) ) {
			$this->forget_castos( $response['message'] );
		}

		$response = array(
			'body'          => $body,
			'http_response' => $http_response,
			'http_status'   => $http_status,
		);

		if ( ! empty( $this->api_token() ) ) {
			$this->cached_responses[ $method ][ $api_url ][ $args_hash ] = $response;
		}

		return $response;
	}

	/**
	 * Disconnect this site from Castos, on both sides.
	 *
	 * The local disconnect happens first, so an unreachable Castos cannot delay it.
	 *
	 * @since 3.5.0
	 *
	 * @param string $notification Notice to show the user.
	 *
	 * @return void
	 */
	public function disconnect( $notification = '' ) {
		$token = $this->api_token();

		$this->forget_castos( $notification );
		$this->report_disconnect_to_castos( $token );
	}

	/**
	 * Drop this site's Castos connection locally.
	 *
	 * Used on its own only when Castos has already disconnected the account, so
	 * reporting the disconnect back to it would be redundant.
	 *
	 * @since 3.18.0
	 *
	 * @param string $notification Notice to show the user.
	 *
	 * @return void
	 */
	protected function forget_castos( $notification = '' ) {
		$this->clear_sync_refusals();
		$this->remove_api_credentials();

		if ( $notification ) {
			$this->notifications_handler->add_constant_notice( $notification, Admin_Notifications_Handler::WARNING, self::DISCONNECT_NOTICE_KEY );
		}
	}

	/**
	 * Tell Castos this site is no longer connected.
	 *
	 * Best effort: the local disconnect has already happened, so this request is
	 * given a short timeout, is not waited on, and a failure is only logged.
	 *
	 * @since 3.18.0
	 *
	 * @param string $token API token captured before the local disconnect removed it.
	 *
	 * @return void
	 */
	protected function report_disconnect_to_castos( $token ): void {
		if ( ! $token ) {
			return;
		}

		$this->api_token = $token;

		add_filter( 'http_request_args', array( $this, 'make_request_fire_and_forget' ), 20, 2 );

		try {
			$this->send_request( 'api/v2/ssp/connect', array(), 'DELETE' );
		} finally {
			remove_filter( 'http_request_args', array( $this, 'make_request_fire_and_forget' ), 20 );
			$this->change_active_token( '' );
		}
	}

	/**
	 * Stop a Castos request from being waited on.
	 *
	 * @since 3.18.0
	 *
	 * @param array  $args Request arguments.
	 * @param string $url  Request URL.
	 *
	 * @return array
	 */
	public function make_request_fire_and_forget( $args, $url ) {
		if ( false !== strpos( $url, SSP_CASTOS_APP_URL ) ) {
			$args['timeout']  = 5;
			$args['blocking'] = false;
		}

		return $args;
	}

	/**
	 * Clear refusals when the Castos account changes.
	 *
	 * @since 3.18.0
	 *
	 * @return void
	 */
	protected function clear_sync_refusals(): void {
		$series_ids = get_terms(
			array(
				'taxonomy'   => ssp_series_taxonomy(),
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);

		if ( is_wp_error( $series_ids ) ) {
			return;
		}

		foreach ( $series_ids as $series_id ) {
			$this->sync_refusal_repository->clear( $series_id );
		}
	}


	/**
	 * Get series data for Castos.
	 *
	 * @param int $series_id
	 *
	 * @return array
	 */
	public function generate_series_data_for_castos( $series_id ) {

		$podcast = array();

		$podcast['podcast_title']       = $this->feed_handler->get_podcast_title( $series_id );
		$podcast['podcast_description'] = $this->feed_handler->get_podcast_description( $series_id );
		$podcast['author_name']         = $this->feed_handler->get_podcast_author( $series_id );
		$podcast['podcast_owner']       = $this->feed_handler->get_podcast_owner_name( $series_id );
		$podcast['owner_email']         = $this->feed_handler->get_podcast_owner_email( $series_id );
		$podcast['explicit']            = $this->feed_handler->is_explicit( $series_id ) ? 1 : 0;
		$podcast['language']            = $this->feed_handler->get_podcast_language( $series_id );
		$podcast['cover_image']         = $this->feed_handler->get_feed_image( $series_id );
		$podcast['copyright']           = $this->feed_handler->get_podcast_copyright( $series_id );

		// Podcast Categories
		$podcast['itunes_category1'] = $this->get_castos_category( 1, $series_id );
		$podcast['itunes_category2'] = $this->get_castos_category( 2, $series_id );
		$podcast['itunes_category3'] = $this->get_castos_category( 3, $series_id );
		$podcast['itunes']           = ssp_get_option( 'itunes_url', '', $series_id );
		$podcast['google_play']      = ssp_get_option( 'google_play_url', '', $series_id );
		$guid                        = ssp_get_podcast_guid( $series_id );

		if ( $guid ) {
			$podcast['guid'] = $guid;
		}

		$itunes_type = ssp_get_option( 'consume_order', '', $series_id );
		if ( $itunes_type ) {
			$podcast['itunes_type'] = $itunes_type;
		}

		return $podcast;
	}

	/**
	 * @param int $number
	 * @param int $series_id
	 *
	 * @return string
	 */
	private function get_castos_category( $number, $series_id ) {
		$output = ssp_get_feed_category_output( $number, $series_id );

		return $this->feed_handler->get_castos_category_name( $output['category'], $output['subcategory'] );
	}
}
