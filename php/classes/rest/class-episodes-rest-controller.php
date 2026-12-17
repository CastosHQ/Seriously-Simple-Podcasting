<?php
/**
 * Episodes REST Controller class.
 *
 * Custom endpoint for querying multiple post-types for episodes.
 * Mimics `WP_REST_Posts_Controller` as closely as possible.
 *
 * @package SeriouslySimplePodcasting
 * @since 1.19.12
 */

namespace SeriouslySimplePodcasting\Rest;

use SeriouslySimplePodcasting\Controllers\Passthrough_Controller;
use SeriouslySimplePodcasting\Entities\Sync_Status;
use SeriouslySimplePodcasting\Repositories\Episode_Repository;
use WP_REST_Controller;
use WP_REST_Posts_Controller;
use WP_REST_Server;
use WP_Query;

/**
 * Custom endpoint for querying for multiple post-types for episodes.
 * Mimics `WP_REST_Posts_Controller` as closely as possible.
 *
 * New filters:
 *  - `rest_episode_query` Filters the query arguments as generated
 *    from the request parameters.
 *
 * @author Jonathan Bossenger
 * @package Seriously Simple Podcasting
 * @since 1.19.12
 */

/**
 * Extended from the code shared by Ruben Vreeken, (https://github.com/Rayraz)
 * on stackoverflow (http://stackoverflow.com/questions/38059805/query-multiple-post-types-using-wp-rest-api-v2-wordpress)
 */

/**
 * Class Episodes_Controller
 */
class Episodes_Rest_Controller extends WP_REST_Controller {

	/**
	 * REST API namespace.
	 *
	 * @var string
	 */
	public $namespace;

	/**
	 * REST API base.
	 *
	 * @var string
	 */
	public $rest_base;

	/**
	 * Post types array.
	 *
	 * @var array
	 */
	public $post_types;

	/**
	 * Episode repository instance.
	 *
	 * @var Episode_Repository
	 */
	protected $episode_repository;

	/**
	 * Runs episode queries limited to what the current user may read.
	 *
	 * @since 3.18.1
	 *
	 * @var Episode_Visibility_Query
	 */
	private $visibility_query;

	/**
	 * Constructor.
	 *
	 * @param Episode_Repository $episode_repository Episode repository instance.
	 */
	public function __construct( $episode_repository ) {
		$this->episode_repository = $episode_repository;
		$this->visibility_query   = new Episode_Visibility_Query();

		$this->namespace  = 'ssp/v1';
		$this->rest_base  = '/episodes';
		$this->post_types = ssp_post_types();
	}

	/**
	 * Register the routes for the objects of the controller.
	 *
	 * Sets up REST API endpoints for episodes.
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			$this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/podcasts/(?P<series>[\d]+)' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
			)
		);

		/**
		 * Custom route to update the episode's podmotor_episode_id and audio_file.
		 * Might be used in future to update other episode properties.
		 * In future should replace @see update_rest_podcast()
		 */
		register_rest_route(
			'ssp/v1',
			'/episodes/(?P<episode_id>[\d]+)',
			array(
				'methods'             => 'PUT',
				'callback'            => array( $this, 'update_episode' ),
				'permission_callback' => array( $this, 'update_item_permissions_check' ),
			)
		);

		/**
		 * Update podcast passthrough settings (ads, campaigns).
		 */
		register_rest_route(
			$this->namespace,
			'/podcasts/(?P<series_id>[\d]+)',
			array(
				'methods'             => 'PUT',
				'callback'            => array( $this, 'update_podcast' ),
				'permission_callback' => array( $this, 'update_item_permissions_check' ),
			)
		);
	}

	/**
	 * Validates Castos authentication headers.
	 *
	 * @since 3.14.0
	 * @deprecated 3.18.1 Use Castos_Request_Authenticator::validate().
	 *
	 * @param \WP_REST_Request $request      Full data about the request.
	 * @param array            $request_data Request data to use for signature calculation (typically JSON body or empty array for GET).
	 *
	 * @return bool|\WP_Error True if authentication is valid, WP_Error if invalid (with appropriate error code).
	 */
	public static function validate_castos_authentication( $request, $request_data = array() ) {
		return Castos_Request_Authenticator::validate( $request, $request_data );
	}

	/**
	 * Checks whether a GET request carries valid Castos authentication.
	 *
	 * @since 3.17.1
	 * @deprecated 3.18.1 Use Castos_Request_Authenticator::is_authenticated().
	 *
	 * @param \WP_REST_Request $request Full data about the request.
	 *
	 * @return bool
	 */
	public static function is_castos_authenticated( $request ) {
		return Castos_Request_Authenticator::is_authenticated( $request );
	}

	/**
	 * Determines the appropriate post_status for WP_Query based on authentication.
	 *
	 * Castos-authenticated requests default to published and private episodes unless a
	 * status is requested. WordPress users with edit_posts capability may request a
	 * status but default to published episodes. Everyone else only receives published episodes.
	 *
	 * @param \WP_REST_Request $request            Full data about the request.
	 * @param bool             $castos_authenticated Whether the request has valid Castos authentication.
	 *
	 * @return string|array Post status(es) to use in WP_Query.
	 */
	protected function get_post_status_for_query( $request, $castos_authenticated ) {
		if ( $castos_authenticated ) {
			return $request['status'] ?? array( 'publish', 'private' );
		}

		if ( current_user_can( 'edit_posts' ) ) {
			return $request['status'] ?? 'publish';
		}

		return 'publish';
	}


	/**
	 * @param $request
	 *
	 * @return bool|\WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		$request_data = $request->get_json_params();
		return Castos_Request_Authenticator::validate( $request, $request_data );
	}

	/**
	 * Get a collection of items
	 *
	 * @param \WP_REST_Request $request Full data about the request.
	 *
	 * @return \WP_Error|\WP_REST_Response
	 */
	public function update_episode( $request ) {
		try {
			$this->validate_update_episode_request( $request );
			$url_params = $request->get_url_params();
			$episode_id = $url_params['episode_id'];
			$new_data   = $request->get_json_params();

			// In case of the error update sync information to show it to user.
			if ( ! empty( $new_data['error'] ) ) {
				$this->episode_repository->update_episode_sync_error( $episode_id, $new_data['error'] );
			} else {
				// Successful sync, remove the possible previous error.
				$this->episode_repository->delete_episode_sync_error( $episode_id );
			}

			// Update file URL (meta key defaults to 'audio_file').
			$audio_file_meta_key = apply_filters( 'ssp_audio_file_meta_key', 'audio_file' );

			// Update the file data.
			if ( ! empty( $new_data['file']['id'] ) && ! empty( $new_data['file']['url'] ) ) {

				// Update Castos file ID.
				update_post_meta( $episode_id, 'podmotor_file_id', $new_data['file']['id'] );

				update_post_meta( $episode_id, $audio_file_meta_key, $new_data['file']['url'] );

				// Also, update the 'enclosure' field (WP-standard "url\nsize\nmime\n" format) for
				// easy moving from/to other plugins. Size/MIME come from the Castos payload when
				// present, falling back to the stored filesize_raw meta, then 0 + extension MIME.
				$file_size = ! empty( $new_data['file']['size'] )
					? $new_data['file']['size']
					: get_post_meta( $episode_id, 'filesize_raw', true );
				$mime_type = empty( $new_data['file']['mime_type'] ) ? '' : $new_data['file']['mime_type'];
				$enclosure = $this->episode_repository->format_enclosure( $new_data['file']['url'], $file_size, $mime_type );
				update_post_meta( $episode_id, 'enclosure', $enclosure );
			}

			// Update Castos episode ID
			if ( ! empty( $new_data['episode']['id'] ) ) {
				update_post_meta( $episode_id, 'podmotor_episode_id', $new_data['episode']['id'] );
			}

			$full_success = ! empty( $new_data['file']['id'] ) && ! empty( $new_data['file']['url'] ) && ! empty( $new_data['episode']['id'] );

			$sync_status = $full_success ? Sync_Status::SYNC_STATUS_SYNCED : Sync_Status::SYNC_STATUS_FAILED;

			$this->episode_repository->update_episode_sync_status( $episode_id, $sync_status );

			return rest_ensure_response(
				array(
					'id'      => intval( $episode_id ),
					'file'    => array(
						'id'  => intval( get_post_meta( $episode_id, 'podmotor_file_id', true ) ),
						'url' => get_post_meta( $episode_id, $audio_file_meta_key, true ),
					),
					'episode' => array(
						'id' => intval( get_post_meta( $episode_id, 'podmotor_episode_id', true ) ),
					),
				)
			);
		} catch ( \Exception $e ) {
			return new \WP_Error( $e->getCode(), $e->getMessage() );
		}
	}

	/**
	 * Updates podcast passthrough settings (ads, campaigns).
	 *
	 * @param \WP_REST_Request $request Full data about the request.
	 *
	 * @return \WP_REST_Response Response indicating success or failure.
	 */
	public function update_podcast( $request ) {
		$series_id         = (int) $request->get_param( 'series_id' );
		$ads_enabled       = $request->get_param( 'ads_enabled' );
		$campaigns_enabled = $request->get_param( 'campaigns_enabled' );

		if ( null !== $ads_enabled ) {
			ssp_update_option( Passthrough_Controller::ENABLE_ADS_OPTION, rest_sanitize_boolean( $ads_enabled ) ? 'on' : '', $series_id );
		}

		if ( null !== $campaigns_enabled ) {
			ssp_update_option( Passthrough_Controller::ENABLE_CAMPAIGNS_OPTION, rest_sanitize_boolean( $campaigns_enabled ) ? 'on' : '', $series_id );
		}

		$this->flush_episode_file_data_transients( $series_id );

		return rest_ensure_response(
			array(
				'updated'   => true,
				'series_id' => $series_id,
			)
		);
	}

	/**
	 * Flushes cached episode file data transients for all episodes in a series.
	 *
	 * @param int $series_id Series ID.
	 */
	protected function flush_episode_file_data_transients( $series_id ) {
		$args = array(
			'post_type'      => ssp_post_types(),
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		);

		if ( $series_id ) {
			$args['tax_query'] = array(
				array(
					'taxonomy' => ssp_series_taxonomy(),
					'field'    => 'term_id',
					'terms'    => $series_id,
				),
			);
		}

		$episode_ids = get_posts( $args );

		foreach ( $episode_ids as $episode_id ) {
			delete_transient( 'ssp_episode_file_data_' . $episode_id );
		}
	}

	/**
	 * Validates update request
	 *
	 * @param \WP_REST_Request $request Full data about the request.
	 *
	 * @throws \Exception
	 */
	private function validate_update_episode_request( $request ) {
		$url_params = $request->get_url_params();

		if ( ! is_array( $url_params ) || empty( $url_params['episode_id'] ) ) {
			throw new \Exception( 'Empty episode ID', 400 );
		}

		$episode = get_post( intval( $url_params['episode_id'] ) );

		if ( ! $episode ) {
			throw new \Exception( 'Episode not found', 404 );
		}

		$new_data = $request->get_json_params();

		if ( ! is_array( $new_data ) || empty( $new_data ) ) {
			throw new \Exception( 'Empty JSON', 400 );
		}

		// In case there is an error message don't validate it further.
		if ( ! empty( $new_data['error'] ) ) {
			return;
		}

		if ( empty( $new_data['file']['id'] ) ) {
			throw new \Exception( 'Empty file ID', 400 );
		}

		if ( empty( $new_data['file']['url'] ) ) {
			throw new \Exception( 'Empty file URL', 400 );
		}

		if ( empty( $new_data['episode']['id'] ) ) {
			throw new \Exception( 'Empty Castos episode ID', 400 );
		}
	}

	/**
	 * Check if a given request has access to get items
	 *
	 * @param \WP_REST_Request $request Full data about the request.
	 *
	 * @return bool Always returns true; edit-context checks run after authentication in get_items().
	 */
	public function get_items_permissions_check( $request ) {
		return true;
	}

	/**
	 * Check collection edit permissions using the established authentication state.
	 *
	 * @since 3.17.1
	 *
	 * @param \WP_REST_Request $request              Full data about the request.
	 * @param bool             $castos_authenticated Whether Castos authentication succeeded.
	 *
	 * @return true|\WP_Error
	 */
	protected function check_edit_context_permissions( $request, $castos_authenticated ) {
		if ( $castos_authenticated || 'edit' !== $request['context'] ) {
			return true;
		}

		foreach ( (array) $this->post_types as $post_type ) {
			$post_type_obj = get_post_type_object( $post_type );

			if ( $post_type_obj && current_user_can( $post_type_obj->cap->edit_posts ) ) {
				return true;
			}
		}

		return new \WP_Error(
			'rest_forbidden_context',
			__( 'Sorry, you are not allowed to edit posts in this post type.', 'seriously-simple-podcasting' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Decide whether the caller may receive an episode in the requested context.
	 *
	 * @since 3.17.1
	 *
	 * @param \WP_Post                 $post                 Episode to check.
	 * @param \WP_REST_Request         $request              Full data about the request.
	 * @param WP_REST_Posts_Controller $posts_controller     Controller for the episode's post type.
	 * @param bool                     $castos_authenticated Whether Castos authentication succeeded.
	 *
	 * @return bool
	 */
	protected function can_receive_episode_in_context( $post, $request, $posts_controller, $castos_authenticated ) {
		if ( $castos_authenticated ) {
			return true;
		}

		if ( 'edit' === $request['context'] ) {
			// Mirror core's protected check_update_permission(): REST-enabled type and edit_post.
			$post_type = get_post_type_object( $post->post_type );

			return ! empty( $post_type->show_in_rest ) && current_user_can( 'edit_post', $post->ID );
		}

		return $posts_controller->check_read_permission( $post );
	}

	/**
	 * Runs one episode query. Castos-authenticated queries are not limited by the current user's rights.
	 *
	 * @since 3.18.1
	 *
	 * @param array  $query_args           Query arguments after all query filters.
	 * @param string $context              Requested REST context.
	 * @param bool   $castos_authenticated Whether Castos authentication succeeded.
	 *
	 * @return WP_Query
	 */
	private function query_episode_posts( $query_args, $context, $castos_authenticated ) {
		if ( ! $castos_authenticated ) {
			return $this->visibility_query->query( $query_args, $context );
		}

		$posts_query = new WP_Query();
		$posts_query->query( $query_args );

		return $posts_query;
	}

	/**
	 * Get a collection of items
	 *
	 * @param \WP_REST_Request $request Full data about the request.
	 *
	 * @return \WP_Error|\WP_REST_Response
	 */
	public function get_items( $request ) {
		// Check if request has valid Castos authentication (optional for GET requests)
		$castos_authenticated = Castos_Request_Authenticator::is_authenticated( $request );

		$permission = $this->check_edit_context_permissions( $request, $castos_authenticated );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}

		$args                        = array();
		$args['author__in']          = $request['author'];
		$args['author__not_in']      = $request['author_exclude'];
		$args['menu_order']          = $request['menu_order'];
		$args['offset']              = $request['offset'];
		$args['order']               = $request['order'];
		$args['orderby']             = $request['orderby'];
		$args['paged']               = $request['page'];
		$args['post__in']            = $request['include'];
		$args['post__not_in']        = $request['exclude'];
		$args['posts_per_page']      = $request['per_page'];
		$args['name']                = $request['slug'];
		$args['post_type']           = $this->post_types;
		$args['post_parent__in']     = $request['parent'];
		$args['post_parent__not_in'] = $request['parent_exclude'];

		// Handle post_status: if Castos authenticated, include private episodes in query
			$args['post_status'] = $this->get_post_status_for_query( $request, $castos_authenticated );

		$args['s'] = $request['search'];

		$args['date_query'] = array();
		// Set before into date query. Date query must be specified as an array
		// of an array.
		if ( isset( $request['before'] ) ) {
			$args['date_query'][0]['before'] = $request['before'];
		}

		// Set after into date query. Date query must be specified as an array
		// of an array.
		if ( isset( $request['after'] ) ) {
			$args['date_query'][0]['after'] = $request['after'];
		}

		$filter = array();
		if ( is_array( $request['filter'] ) ) {
			$filter = $this->sanitize_filter_args( $request['filter'] );
			$args   = array_merge( $args, $filter );
		}

		// Ensure array of post_types
		if ( ! is_array( $args['post_type'] ) ) {
			$args['post_type'] = array( $args['post_type'] );
		}

		/**
		 * Filter the query arguments for a request.
		 *
		 * Enables adding extra arguments or setting defaults for a post
		 * collection request.
		 *
		 * @see https://developer.wordpress.org/reference/classes/wp_user_query/
		 *
		 * @param array $args Key value array of query var to query value.
		 * @param \WP_REST_Request $request The request used.
		 */
		$args       = apply_filters( 'rest_episode_query', $args, $request );
		$query_args = $this->prepare_items_query( $args, $request );

		// Get taxonomies for each of the requested post_types
		$taxonomies = wp_list_filter( get_object_taxonomies( $query_args['post_type'], 'objects' ), array( 'show_in_rest' => true ) );

		// Construct taxonomy query
		foreach ( $taxonomies as $taxonomy ) {
			$base = ! empty( $taxonomy->rest_base ) ? $taxonomy->rest_base : $taxonomy->name;

			if ( ! empty( $request[ $base ] ) ) {
				$query_args['tax_query'][] = array(
					'taxonomy'         => $taxonomy->name,
					'field'            => 'term_id',
					'terms'            => $request[ $base ],
					'include_children' => false,
				);
			}
		}

		// Execute the query.
		$posts_query  = $this->query_episode_posts( $query_args, $request['context'], $castos_authenticated );
		$query_result = $posts_query->posts;

		// Handle query results
		$posts = array();

		// Prepare Divi content
		add_filter(
			'the_content',
			function ( $content ) {
				if ( false !== strpos( $content, '[et_pb_' ) ) {
					// Remove all [et_pb...] and [/et_pb...] shortcodes
					$content = preg_replace( '/\\[\\/et_pb[^\\]]*\\]|\\[et_pb[^\\]]*\\]/', '', $content );
				}

				return $content;
			}
		);

		foreach ( $query_result as $post ) {

			// Get PostController for Post Type
			$posts_controller = new WP_REST_Posts_Controller( $post->post_type );

			if ( ! $this->can_receive_episode_in_context( $post, $request, $posts_controller, $castos_authenticated ) ) {
				continue;
			}

			$data    = $posts_controller->prepare_item_for_response( $post, $request );
			$posts[] = $posts_controller->prepare_response_for_collection( $data );
		}

		// Calc total post count. Non-Castos queries use the same visibility condition as the item check;
		// Castos-authenticated queries remain unfiltered.
		$page        = (int) $query_args['paged'];
		$total_posts = $posts_query->found_posts;

		// Out-of-bounds, run the query again without LIMIT for total count.
		if ( $total_posts < 1 ) {
			$count_args = $query_args;
			unset( $count_args['paged'], $count_args['offset'] );
			$count_query = $this->query_episode_posts( $count_args, $request['context'], $castos_authenticated );
			$total_posts = $count_query->found_posts;
		}

		// Calc total page count
		$max_pages = ceil( $total_posts / (int) $query_args['posts_per_page'] );

		$request_params = $request->get_query_params();

		// Add additional current and recent options to the response
		if ( ! empty( $request_params['get_additional_options'] ) ) {
			array_unshift(
				$posts,
				array(
					'id'    => 0,
					'title' => array(
						'rendered' => __( 'Current Episode', 'seriously-simple-podcasting' ),
					),
				)
			);

			array_unshift(
				$posts,
				array(
					'id'    => - 1,
					'title' => array(
						'rendered' => __( 'Latest Episode', 'seriously-simple-podcasting' ),
					),
				)
			);
		}

		// Construct response
		$response = rest_ensure_response( $posts );
		$response->header( 'X-WP-Total', (int) $total_posts );
		$response->header( 'X-WP-TotalPages', (int) $max_pages );

		$this->add_pagination_links( $response, $request, $filter, $query_args, $page, (int) $max_pages );

		return $response;
	}

	/**
	 * Adds the previous and next page links to an episode collection response.
	 *
	 * @since 3.18.1
	 *
	 * @param \WP_REST_Response $response   Collection response.
	 * @param \WP_REST_Request  $request    Full data about the request.
	 * @param array             $filter     Sanitized filter arguments.
	 * @param array             $query_args Final query arguments.
	 * @param int               $page       Current page.
	 * @param int               $max_pages  Total page count.
	 */
	private function add_pagination_links( $response, $request, $filter, $query_args, $page, $max_pages ) {
		// WP_Query lets a numeric offset override the page, so page links would repeat the same episodes.
		if ( isset( $query_args['offset'] ) && is_numeric( $query_args['offset'] ) ) {
			return;
		}

		$request_params = $request->get_query_params();
		unset( $request_params['filter'] );
		if ( isset( $filter['posts_per_page'] ) ) {
			$request_params['per_page'] = $filter['posts_per_page'];
		}
		unset( $filter['posts_per_page'], $filter['paged'] );
		if ( ! empty( $filter ) ) {
			$request_params['filter'] = $filter;
		}
		$base = add_query_arg( urlencode_deep( $request_params ), rest_url( $request->get_route() ) );

		if ( $max_pages > 0 && $page > 1 ) {
			$response->link_header( 'prev', add_query_arg( 'page', min( $page - 1, $max_pages ), $base ) );
		}

		if ( $max_pages > $page ) {
			$response->link_header( 'next', add_query_arg( 'page', $page + 1, $base ) );
		}
	}

	/**
	 * Sanitize filter args.
	 *
	 * Uses a strict allowlist and type validation for every caller.
	 *
	 * @param array $filter Raw filter arguments from the request.
	 *
	 * @return array Sanitized filter arguments.
	 */
	protected function sanitize_filter_args( array $filter ): array {
		$allowed_keys = array(
			's',
			'orderby',
			'order',
			'posts_per_page',
			'paged',
			'offset',
		);

		$sanitized = array_intersect_key( $filter, array_flip( $allowed_keys ) );

		foreach ( $sanitized as $key => $value ) {
			if ( ! is_scalar( $value ) ) {
				unset( $sanitized[ $key ] );
			}
		}

		if ( isset( $sanitized['s'] ) ) {
			$sanitized['s'] = sanitize_text_field( (string) $sanitized['s'] );
		}

		if ( isset( $sanitized['order'] ) ) {
			$order              = strtolower( (string) $sanitized['order'] );
			$sanitized['order'] = in_array( $order, array( 'asc', 'desc' ), true ) ? $order : 'desc';
		}

		if ( isset( $sanitized['orderby'] ) ) {
			$allowed_orderby = array( 'date', 'id', 'include', 'title', 'slug', 'menu_order' );
			$orderby         = (string) $sanitized['orderby'];
			if ( ! in_array( $orderby, $allowed_orderby, true ) ) {
				$sanitized['orderby'] = 'date';
			}
		}

		if ( isset( $sanitized['posts_per_page'] ) ) {
			$sanitized['posts_per_page'] = min( 500, max( 1, absint( $sanitized['posts_per_page'] ) ) );
		}

		if ( isset( $sanitized['paged'] ) ) {
			$sanitized['paged'] = max( 1, absint( $sanitized['paged'] ) );
		}

		if ( isset( $sanitized['offset'] ) ) {
			$sanitized['offset'] = max( 0, absint( $sanitized['offset'] ) );
		}

		return $sanitized;
	}

	/**
	 * Determine the allowed query_vars for a get_items() response and prepare
	 * for WP_Query.
	 *
	 * @param array            $prepared_args
	 * @param \WP_REST_Request $request
	 *
	 * @return array            $query_args
	 */
	protected function prepare_items_query( $prepared_args = array(), $request = null ) {
		$query_args = array();

		foreach ( $prepared_args as $key => $value ) {
			/**
			 * Filters the query_vars used in get_items() for the constructed query.
			 *
			 * The dynamic portion of the hook name, `$key`, refers to the query_var key.
			 *
			 * @param string $value The query_var value.
			 *
			 * @since 4.7.0
			 */
			$query_args[ $key ] = apply_filters( "rest_query_var-{$key}", $value ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}

		if ( ! in_array( 'post', $this->post_types ) || ! isset( $query_args['ignore_sticky_posts'] ) ) {
			$query_args['ignore_sticky_posts'] = true;
		}

		// Map to proper WP_Query orderby param.
		if ( isset( $query_args['orderby'] ) && is_string( $query_args['orderby'] ) ) {
			$orderby_mappings = array(
				'id'            => 'ID',
				'include'       => 'post__in',
				'slug'          => 'post_name',
				'include_slugs' => 'post_name__in',
			);

			if ( isset( $orderby_mappings[ $query_args['orderby'] ] ) ) {
				$query_args['orderby'] = $orderby_mappings[ $query_args['orderby'] ];
			}
		}

		return $query_args;
	}

	/**
	 * Get the query params for collections of attachments.
	 *
	 * @return array
	 */
	public function get_collection_params() {
		$params = parent::get_collection_params();

		$params['context']['default'] = 'view';

		$params['per_page'] = array(
			'description'       => 'Maximum number of items to be returned in result set.',
			'type'              => 'integer',
			'default'           => 10,
			'minimum'           => 1,
			'maximum'           => 500,
			'sanitize_callback' => 'absint',
			'validate_callback' => 'rest_validate_request_arg',
		);

		$params['after'] = array(
			'description'       => __( 'Limit response to resources published after a given ISO8601 compliant date.' ),
			'type'              => 'string',
			'format'            => 'date-time',
			'validate_callback' => 'rest_validate_request_arg',
		);

		$params['author']         = array(
			'description'       => __( 'Limit result set to posts assigned to specific authors.' ),
			'type'              => 'array',
			'default'           => array(),
			'sanitize_callback' => 'wp_parse_id_list',
			'validate_callback' => 'rest_validate_request_arg',
		);
		$params['author_exclude'] = array(
			'description'       => __( 'Ensure result set excludes posts assigned to specific authors.' ),
			'type'              => 'array',
			'default'           => array(),
			'sanitize_callback' => 'wp_parse_id_list',
			'validate_callback' => 'rest_validate_request_arg',
		);

		$params['before']  = array(
			'description'       => __( 'Limit response to resources published before a given ISO8601 compliant date.' ),
			'type'              => 'string',
			'format'            => 'date-time',
			'validate_callback' => 'rest_validate_request_arg',
		);
		$params['exclude'] = array(
			'description'       => __( 'Ensure result set excludes specific ids.' ),
			'type'              => 'array',
			'default'           => array(),
			'sanitize_callback' => 'wp_parse_id_list',
		);
		$params['include'] = array(
			'description'       => __( 'Limit result set to specific ids.' ),
			'type'              => 'array',
			'default'           => array(),
			'sanitize_callback' => 'wp_parse_id_list',
		);

		$params['menu_order'] = array(
			'description'       => __( 'Limit result set to resources with a specific menu_order value.' ),
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
			'validate_callback' => 'rest_validate_request_arg',
		);

		$params['offset']  = array(
			'description'       => __( 'Offset the result set by a specific number of items.' ),
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
			'validate_callback' => 'rest_validate_request_arg',
		);
		$params['order']   = array(
			'description'       => __( 'Order sort attribute ascending or descending.' ),
			'type'              => 'string',
			'default'           => 'desc',
			'enum'              => array( 'asc', 'desc' ),
			'validate_callback' => 'rest_validate_request_arg',
		);
		$params['orderby'] = array(
			'description'       => __( 'Sort collection by object attribute.' ),
			'type'              => 'string',
			'default'           => 'date',
			'enum'              => array(
				'date',
				'id',
				'include',
				'title',
				'slug',
			),
			'validate_callback' => 'rest_validate_request_arg',
		);

		$params['orderby']['enum'][] = 'menu_order';

		$params['parent']         = array(
			'description'       => __( 'Limit result set to those of particular parent ids.' ),
			'type'              => 'array',
			'sanitize_callback' => 'wp_parse_id_list',
			'default'           => array(),
		);
		$params['parent_exclude'] = array(
			'description'       => __( 'Limit result set to all items except those of a particular parent id.' ),
			'type'              => 'array',
			'sanitize_callback' => 'wp_parse_id_list',
			'default'           => array(),
		);

		$params['slug']   = array(
			'description'       => __( 'Limit result set to posts with a specific slug.' ),
			'type'              => 'string',
			'validate_callback' => 'rest_validate_request_arg',
		);
		$params['status'] = array(
			'description'       => __( 'Limit result set to posts assigned a specific status.' ),
			'sanitize_callback' => 'sanitize_key',
			'type'              => 'string',
			'validate_callback' => array( $this, 'validate_user_can_query_private_statuses' ),
		);
		$params['filter'] = array(
			'description' => __( 'Use the allowed query arguments to modify the response.', 'seriously-simple-podcasting' ),
		);

		$taxonomies = wp_list_filter( get_object_taxonomies( get_post_types( array(), 'names' ), 'objects' ), array( 'show_in_rest' => true ) );
		foreach ( $taxonomies as $taxonomy ) {
			$base = ! empty( $taxonomy->rest_base ) ? $taxonomy->rest_base : $taxonomy->name;

			$params[ $base ] = array(
				'description'       => sprintf( __( 'Limit result set to all items that have the specified term assigned in the %s taxonomy.' ), $base ),
				'type'              => 'array',
				'sanitize_callback' => 'wp_parse_id_list',
				'default'           => array(),
			);
		}

		return $params;
	}

	/**
	 * Validate whether the user can query private statuses
	 *
	 * @param mixed $value
	 *
	 * @return \WP_Error|boolean
	 */
	public function validate_user_can_query_private_statuses( $value ) {
		if ( 'publish' === $value ) {
			return true;
		}

		foreach ( $this->post_types as $post_type ) {
			$post_type_obj = get_post_type_object( $post_type );
			if ( ! current_user_can( $post_type_obj->cap->edit_posts ) ) {
				return new \WP_Error(
					'rest_forbidden_status',
					__( 'Status is forbidden' ),
					array(
						'status'    => rest_authorization_required_code(),
						'post_type' => $post_type_obj->name,
					)
				);
			}
		}

		return true;
	}
}
