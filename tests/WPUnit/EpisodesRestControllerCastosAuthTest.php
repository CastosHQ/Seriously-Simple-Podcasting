<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Rest\Castos_Request_Authenticator;
use SeriouslySimplePodcasting\Rest\Episodes_Rest_Controller;

/**
 * Verifies Castos webhook signature authentication via the action-bound
 * signature scheme (CastosHQ/ssp-issues#859, #858).
 *
 * The action-bound signing format is mirrored from the Castos client
 * (App\Services\SSP\SspRequestSigner):
 * METHOD\nPATH\ncanonical_query\njson_body\ntimestamp\nnonce, where PATH is the
 * canonical `{home path}/{rest-prefix}{route}` and canonical_query is the ksort'd,
 * RFC3986-encoded query string ('' when empty).
 */
class EpisodesRestControllerCastosAuthTest extends \Codeception\TestCase\WPTestCase {

	const TOKEN = 'secret-api-token';

	const ROUTE = '/ssp/v1/episodes/123';

	protected function setUp(): void {
		parent::setUp();
		update_option( 'ss_podcasting_podmotor_account_api_token', self::TOKEN );

		// The WP test teardown unregisters custom post types and taxonomies after each test.
		ssp_app()->get_service( 'cpt_podcast_handler' )->register_post_type();
		ssp_app()->series_controller->register_taxonomy();
		rest_get_server();
	}

	protected function tearDown(): void {
		delete_option( 'ss_podcasting_podmotor_account_api_token' );
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		parent::tearDown();
	}

	/** A valid action-bound request authenticates. */
	public function test_valid_action_bound_request_passes() {
		$body    = array( 'file' => array( 'id' => 1 ) );
		$request = $this->action_bound_request( 'PUT', self::ROUTE, $body, time(), $this->nonce() );

		$this->assertTrue( Castos_Request_Authenticator::validate( $request, $body ) );
	}

	/** A future timestamp keeps the nonce record through the freshness window. */
	public function test_future_timestamp_nonce_record_lasts_through_freshness_window() {
		$timestamp = time() + 200;
		$nonce     = $this->nonce();
		$request   = $this->action_bound_request( 'GET', '/ssp/v1/episodes', array(), $timestamp, $nonce );

		$this->assertTrue( Castos_Request_Authenticator::validate( $request, array() ) );
		$timeout_option = '_transient_timeout_ssp_castos_nonce_' . md5( $nonce );
		$timeout        = (int) get_option( $timeout_option );
		$this->assertGreaterThanOrEqual( $timestamp + 5 * MINUTE_IN_SECONDS, $timeout );
		$this->assertLessThanOrEqual( $timestamp + 5 * MINUTE_IN_SECONDS + 2, $timeout );
	}

	/** An authenticated GET collection request with an empty body authenticates. */
	public function test_action_bound_get_with_empty_body_passes() {
		$request = $this->action_bound_request( 'GET', '/ssp/v1/episodes', array(), time(), $this->nonce() );

		$this->assertTrue( Castos_Request_Authenticator::validate( $request, array() ) );
	}

	/** The backward-compatible validation wrapper returns the same result as the authenticator. */
	public function test_validate_castos_authentication_wrapper_remains_compatible() {
		$body      = array( 'file' => array( 'id' => 1 ) );
		$timestamp = time();
		$direct    = Castos_Request_Authenticator::validate( $this->action_bound_request( 'PUT', self::ROUTE, $body, $timestamp, $this->nonce() ), $body );
		$wrapper   = Episodes_Rest_Controller::validate_castos_authentication( $this->action_bound_request( 'PUT', self::ROUTE, $body, $timestamp, $this->nonce() ), $body );

		$this->assertSame( $direct, $wrapper );
		$this->assertWPError( Castos_Request_Authenticator::validate( new \WP_REST_Request( 'GET', self::ROUTE ), array() ) );
		$this->assertWPError( Episodes_Rest_Controller::validate_castos_authentication( new \WP_REST_Request( 'GET', self::ROUTE ), array() ) );
	}

	/** The backward-compatible authentication wrapper returns the same result as the authenticator. */
	public function test_is_castos_authenticated_wrapper_remains_compatible() {
		$timestamp = time();
		$direct    = Castos_Request_Authenticator::is_authenticated( $this->action_bound_request( 'GET', self::ROUTE, array(), $timestamp, $this->nonce() ) );
		$wrapper   = Episodes_Rest_Controller::is_castos_authenticated( $this->action_bound_request( 'GET', self::ROUTE, array(), $timestamp, $this->nonce() ) );

		$this->assertSame( $direct, $wrapper );
		$this->assertFalse( Castos_Request_Authenticator::is_authenticated( new \WP_REST_Request( 'GET', self::ROUTE ) ) );
		$this->assertFalse( Episodes_Rest_Controller::is_castos_authenticated( new \WP_REST_Request( 'GET', self::ROUTE ) ) );
	}

	/** A Castos-authenticated edit-context collection includes every returned episode. */
	public function test_action_bound_get_collection_edit_context_receives_every_episode() {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$published_password = 'castos-published-episode-password';
		$published_id       = self::factory()->post->create(
			array(
				'post_type'     => SSP_CPT_PODCAST,
				'post_status'   => 'publish',
				'post_author'   => $author_id,
				'post_password' => $published_password,
				'post_title'    => 'Published raw title',
				'post_content'  => 'Published raw content',
				'post_excerpt'  => 'Published raw excerpt',
			)
		);
		$private_id = self::factory()->post->create(
			array(
				'post_type'   => SSP_CPT_PODCAST,
				'post_status' => 'private',
				'post_author' => $author_id,
				'post_title'  => 'Private raw title',
			)
		);
		$query = array(
			'context'  => 'edit',
			'per_page' => 10,
			'page'     => 1,
		);

		wp_set_current_user( 0 );
		$request  = $this->action_bound_request( 'GET', '/ssp/v1/episodes', array(), time(), $this->nonce(), $query );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$items = $this->get_items_by_id( $response );
		$this->assertArrayHasKey( $published_id, $items );
		$this->assertArrayHasKey( $private_id, $items );
		$this->assertSame( $published_password, $items[ $published_id ]['password'] );
		$this->assertSame( 'private', $items[ $private_id ]['status'] );
		$this->assertSame( 'Private raw title', $items[ $private_id ]['title']['raw'] );
		$this->assertSame( 'Published raw title', $items[ $published_id ]['title']['raw'] );
		$this->assertSame( 'Published raw content', $items[ $published_id ]['content']['raw'] );
		$this->assertSame( 'Published raw excerpt', $items[ $published_id ]['excerpt']['raw'] );
	}

	/**
	 * A signed collection request counts each private episode regardless of its author.
	 *
	 * @dataProvider castosPrivateCollectionProvider
	 */
	public function test_action_bound_get_collection_counts_all_private_episodes( $status_query ) {
		$original_user_id = get_current_user_id();
		$viewer_id        = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$owner_id         = self::factory()->user->create( array( 'role' => 'author' ) );
		$other_id         = self::factory()->user->create( array( 'role' => 'author' ) );
		$viewer           = new \WP_User( $viewer_id );
		$viewer->add_cap( 'edit_podcasts' );
		$private_ids = array(
			self::factory()->post->create(
				array(
					'post_type'   => SSP_CPT_PODCAST,
					'post_status' => 'private',
					'post_author' => $owner_id,
				)
			),
			self::factory()->post->create(
				array(
					'post_type'   => SSP_CPT_PODCAST,
					'post_status' => 'private',
					'post_author' => $other_id,
				)
			),
		);

		try {
			wp_set_current_user( $viewer_id );
			$query = array_merge( array( 'per_page' => 10, 'page' => 1 ), $status_query );
			$request = $this->action_bound_request( 'GET', '/ssp/v1/episodes', array(), time(), $this->nonce(), $query );
			$response = rest_do_request( $request );
		} finally {
			$viewer->remove_cap( 'edit_podcasts' );
			wp_set_current_user( $original_user_id );
		}

		$this->assertSame( 200, $response->get_status() );
		$ids = $this->response_ids( $response );
		$this->assertCount( count( $private_ids ), $ids );
		foreach ( $private_ids as $private_id ) {
			$this->assertContains( $private_id, $ids );
		}
		$this->assertSame( count( $private_ids ), (int) $response->get_headers()['X-WP-Total'] );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-TotalPages'] );
	}

	public function castosPrivateCollectionProvider() {
		return array(
			'explicit private status' => array( array( 'status' => 'private' ) ),
			'default collection status' => array( array() ),
		);
	}

	/** An explicit published status restricts a Castos-authenticated collection. */
	public function test_action_bound_get_collection_with_publish_status_excludes_private_episodes() {
		$published_id = self::factory()->post->create( array( 'post_type' => SSP_CPT_PODCAST, 'post_status' => 'publish' ) );
		$private_id   = self::factory()->post->create( array( 'post_type' => SSP_CPT_PODCAST, 'post_status' => 'private' ) );
		$query        = array( 'context' => 'edit', 'status' => 'publish' );

		wp_set_current_user( 0 );
		$request  = $this->action_bound_request( 'GET', '/ssp/v1/episodes', array(), time(), $this->nonce(), $query );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$items = $this->get_items_by_id( $response );
		$this->assertArrayHasKey( $published_id, $items );
		$this->assertArrayNotHasKey( $private_id, $items );
	}

	/** A non-Castos editor still defaults to published episodes during REST dispatch. */
	public function test_editor_get_collection_without_status_excludes_private_episodes() {
		$editor_id    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$published_id = self::factory()->post->create( array( 'post_type' => SSP_CPT_PODCAST, 'post_status' => 'publish' ) );
		$private_id   = self::factory()->post->create( array( 'post_type' => SSP_CPT_PODCAST, 'post_status' => 'private' ) );

		wp_set_current_user( $editor_id );
		$request = new \WP_REST_Request( 'GET', '/ssp/v1/episodes' );
		$request->set_query_params( array( 'context' => 'edit' ) );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$items = $this->get_items_by_id( $response );
		$this->assertArrayHasKey( $published_id, $items );
		$this->assertArrayNotHasKey( $private_id, $items );
	}

	/** An editor with a valid REST nonce can explicitly request private episodes. */
	public function test_editor_get_collection_with_private_status_receives_private_episode() {
		$editor_id    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$published_id = self::factory()->post->create( array( 'post_type' => SSP_CPT_PODCAST, 'post_status' => 'publish' ) );
		$private_id   = self::factory()->post->create( array( 'post_type' => SSP_CPT_PODCAST, 'post_status' => 'private' ) );

		wp_set_current_user( $editor_id );
		$request = new \WP_REST_Request( 'GET', '/ssp/v1/episodes' );
		$request->set_query_params( array( 'status' => 'private' ) );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$items = $this->get_items_by_id( $response );
		$this->assertArrayHasKey( $private_id, $items );
		$this->assertArrayNotHasKey( $published_id, $items );
	}

	/** An anonymous caller cannot explicitly request private episodes. */
	public function test_anonymous_get_collection_with_private_status_is_rejected_without_episodes() {
		self::factory()->post->create( array( 'post_type' => SSP_CPT_PODCAST, 'post_status' => 'publish' ) );
		self::factory()->post->create( array( 'post_type' => SSP_CPT_PODCAST, 'post_status' => 'private' ) );

		wp_set_current_user( 0 );
		$request = new \WP_REST_Request( 'GET', '/ssp/v1/episodes' );
		$request->set_query_params( array( 'status' => 'private' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'rest_invalid_param', $data['code'] );
		$this->assertSame( 'rest_forbidden_status', $data['data']['details']['status']['code'] );
		$this->assertSame( 401, $data['data']['details']['status']['data']['status'] );
		$this->assertSame( array(), $this->get_items_by_id( $response ) );
	}

	/** Signature is bound to the HTTP method — a method mismatch is rejected. */
	public function test_tampered_method_rejected() {
		$body      = array( 'file' => array( 'id' => 1 ) );
		$timestamp = time();
		$nonce     = $this->nonce();
		// Signed as GET, sent as PUT.
		$signature = $this->action_bound_signature( 'GET', self::ROUTE, $body, $timestamp, $nonce );
		$request   = $this->request( 'PUT', self::ROUTE, $body, $timestamp, $signature, $nonce );

		$this->assertWPError( Castos_Request_Authenticator::validate( $request, $body ) );
	}

	/** Signature is bound to the request path — a path mismatch (retargeting) is rejected. */
	public function test_tampered_path_rejected() {
		$body      = array( 'file' => array( 'id' => 1 ) );
		$timestamp = time();
		$nonce     = $this->nonce();
		// Signed for episode 123, replayed against episode 456.
		$signature = $this->action_bound_signature( 'PUT', self::ROUTE, $body, $timestamp, $nonce );
		$request   = $this->request( 'PUT', '/ssp/v1/episodes/456', $body, $timestamp, $signature, $nonce );

		$this->assertWPError( Castos_Request_Authenticator::validate( $request, $body ) );
	}

	/** Signature is bound to the body — a body mismatch is rejected. */
	public function test_tampered_body_rejected() {
		$timestamp = time();
		$nonce     = $this->nonce();
		$signature = $this->action_bound_signature( 'PUT', self::ROUTE, array( 'file' => array( 'id' => 1 ) ), $timestamp, $nonce );
		$tampered  = array( 'file' => array( 'id' => 999 ) );
		$request   = $this->request( 'PUT', self::ROUTE, $tampered, $timestamp, $signature, $nonce );

		$this->assertWPError( Castos_Request_Authenticator::validate( $request, $tampered ) );
	}

	/** An expired timestamp is rejected regardless of signature validity. */
	public function test_expired_timestamp_rejected() {
		$body    = array( 'file' => array( 'id' => 1 ) );
		$request = $this->action_bound_request( 'PUT', self::ROUTE, $body, time() - 11 * MINUTE_IN_SECONDS, $this->nonce() );

		$this->assertWPError( Castos_Request_Authenticator::validate( $request, $body ) );
	}

	/** A replayed nonce is rejected on the second use within the freshness window. */
	public function test_replayed_nonce_rejected() {
		$body      = array( 'file' => array( 'id' => 1 ) );
		$timestamp = time();
		$nonce     = $this->nonce();

		$first = Castos_Request_Authenticator::validate(
			$this->action_bound_request( 'PUT', self::ROUTE, $body, $timestamp, $nonce ),
			$body
		);
		$this->assertTrue( $first, 'First use of the nonce should authenticate' );

		$second = Castos_Request_Authenticator::validate(
			$this->action_bound_request( 'PUT', self::ROUTE, $body, $timestamp, $nonce ),
			$body
		);
		$this->assertWPError( $second, 'Replayed nonce should be rejected' );
	}

	/** A request without the X-Castos-Nonce header is rejected, even with an otherwise-valid action-bound signature. */
	public function test_request_without_nonce_is_rejected() {
		$body      = array( 'file' => array( 'id' => 1 ) );
		$timestamp = time();
		$nonce     = $this->nonce();
		$signature = $this->action_bound_signature( 'PUT', self::ROUTE, $body, $timestamp, $nonce );
		// Valid action-bound signature, but the nonce header is withheld.
		$request = $this->request( 'PUT', self::ROUTE, $body, $timestamp, $signature, null );

		$this->assertWPError( Castos_Request_Authenticator::validate( $request, $body ) );
	}

	/** An authenticated GET carrying real query params authenticates when the query is signed. */
	public function test_action_bound_get_with_query_passes() {
		$query   = array( 'per_page' => 25, 'page' => 2, 'castos-nonce' => 1700000000 );
		$request = $this->action_bound_request( 'GET', '/ssp/v1/podcasts/42/episodes', array(), time(), $this->nonce(), $query );

		$this->assertTrue( Castos_Request_Authenticator::validate( $request, array() ) );
	}

	/** Signature is bound to the query — mutating a signed query value is rejected. */
	public function test_tampered_query_value_rejected() {
		$timestamp = time();
		$nonce     = $this->nonce();
		$signature = $this->action_bound_signature( 'GET', '/ssp/v1/podcasts/42/episodes', array(), $timestamp, $nonce, array( 'per_page' => 25, 'page' => 2 ) );
		// Signed page=2, sent page=99.
		$request   = $this->request( 'GET', '/ssp/v1/podcasts/42/episodes', array(), $timestamp, $signature, $nonce, array( 'per_page' => 25, 'page' => 99 ) );

		$this->assertWPError( Castos_Request_Authenticator::validate( $request, array() ) );
	}

	/** An on-path attacker injecting an authority-bearing query param onto a signed GET is rejected. */
	public function test_injected_authority_query_param_rejected() {
		$timestamp = time();
		$nonce     = $this->nonce();
		$signed    = array( 'per_page' => 25, 'page' => 2 );
		$signature = $this->action_bound_signature( 'GET', '/ssp/v1/podcasts/42/episodes', array(), $timestamp, $nonce, $signed );
		// Attacker appends filter[post_status]=private, which the signer never covered.
		$tampered  = $signed + array( 'filter' => array( 'post_status' => 'private' ) );
		$request   = $this->request( 'GET', '/ssp/v1/podcasts/42/episodes', array(), $timestamp, $signature, $nonce, $tampered );

		$this->assertWPError( Castos_Request_Authenticator::validate( $request, array() ) );
	}

	/** Query key order is irrelevant — both sides ksort before signing. */
	public function test_query_binding_is_order_independent() {
		$timestamp = time();
		$nonce     = $this->nonce();
		// Sign one key order...
		$signature = $this->action_bound_signature( 'GET', '/ssp/v1/podcasts/42/episodes', array(), $timestamp, $nonce, array( 'page' => 2, 'per_page' => 25 ) );
		// ...send the reverse order; the ksort on both sides makes the signature still match.
		$request   = $this->request( 'GET', '/ssp/v1/podcasts/42/episodes', array(), $timestamp, $signature, $nonce, array( 'per_page' => 25, 'page' => 2 ) );

		$this->assertTrue( Castos_Request_Authenticator::validate( $request, array() ) );
	}

	/**
	 * Cross-repo pin shared with App\Services\SSP\SspRequestSignerTest::test_golden_vector_matches_the_shared_canonical_form.
	 * Any drift in the canonical form (key sorting, RFC3986 encoding, segment order) on either
	 * side breaks this identical vector.
	 */
	public function test_golden_vector_matches_the_shared_canonical_form() {
		$expected = 'f8fea0761219ff3f6fd9b997ac0571612f5fa222b39dfa3d2e9130c794e3e238';

		$message = implode(
			"\n",
			array(
				'GET',
				'/wp-json/ssp/v1/podcasts/42/episodes',
				'castos-nonce=1700000000&page=2&per_page=25',
				json_encode( array() ),
				1700000000,
				'golden-nonce',
			)
		);

		$this->assertSame( $expected, hash_hmac( 'sha256', $message, self::TOKEN ) );
	}

	/**
	 * Castos collection parameters keep their existing WP_Query shape when sent at the top level.
	 */
	public function test_action_bound_get_collection_preserves_query_shape() {
		$episodes = array(
			'latest' => self::factory()->post->create(
				array(
					'post_type'     => SSP_CPT_PODCAST,
					'post_status'   => 'publish',
					'post_title'    => 'Castos latest episode',
					'post_date'     => '2023-01-01 00:00:00',
					'post_date_gmt' => '2023-01-01 00:00:00',
				)
			),
			'oldest' => self::factory()->post->create(
				array(
					'post_type'     => SSP_CPT_PODCAST,
					'post_status'   => 'publish',
					'post_title'    => 'Castos oldest episode',
					'post_date'     => '2020-01-01 00:00:00',
					'post_date_gmt' => '2020-01-01 00:00:00',
				)
			),
			'newest' => self::factory()->post->create(
				array(
					'post_type'     => SSP_CPT_PODCAST,
					'post_status'   => 'publish',
					'post_title'    => 'Castos newest episode',
					'post_date'     => '2022-01-01 00:00:00',
					'post_date_gmt' => '2022-01-01 00:00:00',
				)
			),
			'middle' => self::factory()->post->create(
				array(
					'post_type'     => SSP_CPT_PODCAST,
					'post_status'   => 'publish',
					'post_title'    => 'Castos middle episode',
					'post_date'     => '2021-01-01 00:00:00',
					'post_date_gmt' => '2021-01-01 00:00:00',
				)
			),
		);
		$cases = array(
			'page' => array(
				'query'        => array( 'per_page' => 2, 'page' => 2 ),
				'expected_ids' => array( $episodes['middle'], $episodes['oldest'] ),
				'expected_args' => array(
					'posts_per_page' => 2,
					'paged'          => 2,
				),
			),
			'offset' => array(
				'query'        => array( 'orderby' => 'id', 'per_page' => 2, 'offset' => 1 ),
				'expected_ids' => array( $episodes['newest'], $episodes['oldest'] ),
				'expected_args' => array(
					'orderby'        => 'id',
					'posts_per_page' => 2,
					'offset'         => 1,
				),
			),
		);

		foreach ( $cases as $label => $case ) {
			$captured = array();
			$recorder = function ( $args ) use ( &$captured ) {
				$captured = $args;

				return $args;
			};
			add_filter( 'rest_episode_query', $recorder );

			try {
				wp_set_current_user( 0 );
				$response = rest_do_request(
					$this->action_bound_request( 'GET', '/ssp/v1/episodes', array(), time(), $this->nonce(), $case['query'] )
				);
			} finally {
				remove_filter( 'rest_episode_query', $recorder );
			}

			$this->assertSame( 200, $response->get_status(), $label );
			$this->assertSame( $case['expected_ids'], $this->response_ids( $response ), $label );
			$this->assertSame( array( 'publish', 'private' ), $captured['post_status'], $label . ' Castos authentication' );
			foreach ( $case['expected_args'] as $key => $value ) {
				$this->assertSame( $value, $captured[ $key ], $label . ' ' . $key );
			}
		}
	}

	/**
	 * Castos callers receive the same strict filter allowlist as anonymous and editor callers.
	 */
	public function test_action_bound_get_collection_strictly_sanitizes_filter() {
		$matching_id = self::factory()->post->create(
			array(
				'post_type'   => SSP_CPT_PODCAST,
				'post_status' => 'publish',
				'post_title'  => 'Castos filter episode',
			)
		);
		$captured = array();
		$recorder = function ( $args ) use ( &$captured ) {
			$captured = $args;

			return $args;
		};
		add_filter( 'rest_episode_query', $recorder );

		$query = array(
			'per_page' => 10,
			'page'     => 1,
			'filter'   => array(
				's'              => 'Castos filter',
				'orderby'        => 'title',
				'order'          => 'asc',
				'posts_per_page' => 1,
				'paged'          => 1,
				'offset'         => 0,
				'date_query'     => array( array( 'year' => 1999 ) ),
				'post_status'    => 'draft',
				'post_type'      => 'page',
				'meta_query'     => array( array( 'key' => '_example_meta', 'value' => 'x' ) ),
			),
		);

		try {
			wp_set_current_user( 0 );
			$response = rest_do_request( $this->action_bound_request( 'GET', '/ssp/v1/episodes', array(), time(), $this->nonce(), $query ) );
		} finally {
			remove_filter( 'rest_episode_query', $recorder );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( $matching_id, $this->get_items_by_id( $response ) );
		$this->assertSame( 'Castos filter', $captured['s'] );
		$this->assertSame( 'title', $captured['orderby'] );
		$this->assertSame( 'asc', $captured['order'] );
		$this->assertSame( 1, $captured['posts_per_page'] );
		$this->assertSame( 0, $captured['offset'] );
		$this->assertSame( array(), $captured['date_query'] );
		$this->assertSame( array( 'publish', 'private' ), $captured['post_status'] );
		$this->assertNotContains( 'page', (array) $captured['post_type'] );
		$this->assertArrayNotHasKey( 'meta_query', $captured );
	}

	private function get_items_by_id( $response ) {
		$items = array();

		foreach ( (array) $response->get_data() as $item ) {
			if ( isset( $item['id'] ) ) {
				$items[ $item['id'] ] = $item;
			}
		}

		return $items;
	}

	private function response_ids( $response ) {
		return array_map( 'intval', wp_list_pluck( (array) $response->get_data(), 'id' ) );
	}

	private function nonce() {
		return bin2hex( random_bytes( 32 ) );
	}

	/** Canonical `{home path}/{rest-prefix}{route}` — mirrors how the verifier and Castos signer derive PATH. */
	private function route_path( $route ) {
		$home_path = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );

		return $home_path . '/' . trim( rest_get_url_prefix(), '/' ) . $route;
	}

	/** Canonicalizes the query the way both the Castos signer and the verifier do (ksort + RFC3986, '' when empty). */
	private function canonical_query( $query ) {
		if ( empty( $query ) ) {
			return '';
		}

		ksort( $query );

		return http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/** Builds the action-bound canonical message and HMAC, mirroring the Castos signer. */
	private function action_bound_signature( $method, $route, $body, $timestamp, $nonce, $query = array() ) {
		$message = implode( "\n", array( strtoupper( $method ), $this->route_path( $route ), $this->canonical_query( $query ), json_encode( $body ), $timestamp, $nonce ) );

		return hash_hmac( 'sha256', $message, self::TOKEN );
	}

	/** Builds a request carrying a valid action-bound signature for the given inputs. */
	private function action_bound_request( $method, $route, $body, $timestamp, $nonce, $query = array() ) {
		$signature = $this->action_bound_signature( $method, $route, $body, $timestamp, $nonce, $query );

		return $this->request( $method, $route, $body, $timestamp, $signature, $nonce, $query );
	}

	/** Builds a WP_REST_Request with the given Castos auth headers ($nonce = null omits the nonce header). */
	private function request( $method, $route, $body, $timestamp, $signature, $nonce, $query = array() ) {
		$request = new \WP_REST_Request( $method, $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( json_encode( $body ) );
		if ( ! empty( $query ) ) {
			$request->set_query_params( $query );
		}
		$request->set_header( 'X-Castos-Signature', $signature );
		$request->set_header( 'X-Castos-Timestamp', $timestamp );
		if ( null !== $nonce ) {
			$request->set_header( 'X-Castos-Nonce', $nonce );
		}

		return $request;
	}

	private function assertWPError( $value, $message = '' ) {
		$this->assertInstanceOf( '\WP_Error', $value, $message );
	}
}
