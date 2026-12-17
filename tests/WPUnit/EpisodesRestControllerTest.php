<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Rest\Castos_Request_Authenticator;
use SeriouslySimplePodcasting\Rest\Episodes_Rest_Controller;

class EpisodesRestControllerTest extends \Codeception\TestCase\WPTestCase {

	private $had_use_post_types_option;

	private $original_use_post_types_option;

	protected function setUp(): void {
		parent::setUp();
		wp_cache_flush();

		$this->original_use_post_types_option = get_option( 'ss_podcasting_use_post_types' );
		$this->had_use_post_types_option      = false !== $this->original_use_post_types_option;
		update_option( 'ss_podcasting_use_post_types', array() );
		wp_cache_flush();

		// The WP test teardown unregisters custom post types and taxonomies after each test.
		ssp_app()->get_service( 'cpt_podcast_handler' )->register_post_type();
		ssp_app()->series_controller->register_taxonomy();
	}

	protected function tearDown(): void {
		if ( $this->had_use_post_types_option ) {
			update_option( 'ss_podcasting_use_post_types', $this->original_use_post_types_option );
		} else {
			delete_option( 'ss_podcasting_use_post_types' );
		}

		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * A logged-in cookie without a REST nonce must not expose private episodes (the CSRF gap).
	 */
	public function testGetItemsWithoutNonceHidesPrivateEpisodes() {
		$user    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$publish = $this->create_episode( 'publish', $user );
		$private = $this->create_episode( 'private', $user );

		// Logged-in browser cookie present, but no REST nonce accompanies the request.
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user, time() + HOUR_IN_SECONDS, 'logged_in' );
		wp_set_current_user( 0 );

		$ids = $this->get_items_ids();

		$this->assertContains( $publish, $ids, 'Published episode should be listed' );
		$this->assertNotContains( $private, $ids, 'Private episode must not leak without a valid REST nonce' );
	}

	/**
	 * A privileged user with a valid REST nonce defaults to published episodes.
	 */
	public function testGetItemsWithValidNonceDefaultsToPublishedEpisodes() {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		// A valid nonce is bound to the resolved user, exactly as core keeps the cookie user
		// when @wordpress/api-fetch sends X-WP-Nonce.
		wp_set_current_user( $user );
		$nonce = wp_create_nonce( 'wp_rest' );

		$publish = $this->create_episode( 'publish', $user );
		$private = $this->create_episode( 'private', $user );

		$ids = $this->get_items_ids( array( 'X-WP-Nonce' => $nonce ) );

		$this->assertContains( $publish, $ids );
		$this->assertNotContains( $private, $ids, 'A privileged user without an explicit status should only see published episodes' );
	}

	/**
	 * The episode GUID captured on import must be readable by Castos through
	 * the episode payload's meta; an episode without one is unaffected.
	 */
	public function testEpisodePayloadExposesOriginalGuid() {
		// The WP test case unregisters all meta keys in tearDown, so the plugin's
		// init-time registration is gone by this test — re-run it.
		ssp_get_service( 'cpt_podcast_handler' )->register_post_type();

		$user     = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$imported = $this->create_episode( 'publish', $user );
		$manual   = $this->create_episode( 'publish', $user );

		update_post_meta( $imported, 'ssp_original_guid', 'https://example.com/?p=123' );

		$request = new \WP_REST_Request( 'GET', '/ssp/v1/episodes' );
		$request->set_param( 'per_page', 10 );
		$request->set_param( 'page', 1 );

		$items = array();
		foreach ( (array) $this->make_controller()->get_items( $request )->get_data() as $item ) {
			$items[ $item['id'] ] = $item;
		}

		$this->assertSame(
			'https://example.com/?p=123',
			isset( $items[ $imported ]['meta']['ssp_original_guid'] ) ? $items[ $imported ]['meta']['ssp_original_guid'] : null,
			'Imported episode GUID must be exposed in the REST meta Castos pulls'
		);
		$this->assertSame(
			'',
			isset( $items[ $manual ]['meta']['ssp_original_guid'] ) ? $items[ $manual ]['meta']['ssp_original_guid'] : null,
			'An episode without an imported GUID exposes the field as empty'
		);
	}

	/**
	 * Both Castos routes report the resolved published GUID without changing legacy or core identity.
	 */
	public function testBothEpisodeRoutesExposePublishedGuidWithoutWritingOnRead() {
		ssp_get_service( 'cpt_podcast_handler' )->register_post_type();
		$series = self::factory()->term->create( array( 'taxonomy' => ssp_series_taxonomy() ) );
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$imported = $this->create_episode( 'publish', $user );
		$native = $this->create_episode( 'publish', $user );
		$legacy = $this->create_episode( 'publish', $user );
		$legacy_native = $this->create_episode( 'publish', $user );
		$fallback = $this->create_episode( 'publish', $user );
		foreach ( array( $imported, $native, $legacy, $legacy_native, $fallback ) as $id ) {
			wp_set_object_terms( $id, array( $series ), ssp_series_taxonomy() );
		}
		update_post_meta( $imported, 'ssp_original_guid', 'import-original' );
		update_post_meta( $imported, 'ssp_guid', 'import-stray' );
		update_post_meta( $imported, 'ssp_episode_guid', 'import-published' );
		update_post_meta( $native, 'ssp_episode_guid', 'native-published' );
		update_post_meta( $legacy, 'ssp_original_guid', 'legacy-original' );
		update_post_meta( $legacy, 'ssp_guid', 'legacy-stray' );
		update_post_meta( $legacy_native, 'ssp_guid', 'legacy-native' );

		// Initialise REST registration (including the computed field) after WPUnit's meta reset.
		rest_get_server();
		$expected = array(
			$imported => 'import-published',
			$native => 'native-published',
			$legacy => 'legacy-original',
			$legacy_native => 'legacy-native',
			$fallback => get_the_guid( $fallback ),
		);
		foreach ( array( '/ssp/v1/episodes', '/ssp/v1/podcasts/' . $series . '/episodes' ) as $route ) {
			$request = new \WP_REST_Request( 'GET', $route );
			$request->set_param( 'per_page', 20 );
			$request->set_param( 'page', 1 );
			$response = rest_do_request( $request );
			$this->assertSame( 200, $response->get_status(), $route );
			$items = array();
			foreach ( $response->get_data() as $item ) {
				$items[ $item['id'] ] = $item;
			}
			foreach ( $expected as $id => $guid ) {
				$this->assertArrayHasKey( $id, $items, $route );
				$this->assertSame( $guid, $items[ $id ]['ssp_episode_guid'], $route );
				$this->assertSame( get_the_guid( $id ), $items[ $id ]['guid']['rendered'], 'Core GUID remains the WP post GUID' );
				if ( in_array( $id, array( $legacy, $legacy_native, $fallback ), true ) ) {
					$this->assertFalse( metadata_exists( 'post', $id, 'ssp_episode_guid' ), 'Read must not store legacy GUIDs' );
				}
				if ( in_array( $id, array( $native, $fallback ), true ) ) {
					$this->assertFalse( metadata_exists( 'post', $id, 'ssp_guid' ), 'Read must not write the old key' );
				}
			}
			$this->assertSame( 'import-original', $items[ $imported ]['meta']['ssp_original_guid'] );
			$this->assertSame( '', $items[ $native ]['meta']['ssp_original_guid'] );
		}
	}

	/**
	 * A filtered REST GUID is output-only, and the core update route ignores writes to it.
	 */
	public function testEpisodeGuidRestFieldIsFilteredAndReadOnly() {
		ssp_get_service( 'cpt_podcast_handler' )->register_post_type();
		rest_get_server();
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$id = $this->create_episode( 'publish', $user );
		update_post_meta( $id, 'ssp_episode_guid', 'stored-guid' );
		$filter = function ( $guid ) { return 'filtered-' . $guid; };
		add_filter( 'ssp/episode/guid', $filter );
		try {
			$request = new \WP_REST_Request( 'GET', '/ssp/v1/episodes' );
			$request->set_param( 'per_page', 10 );
			$request->set_param( 'page', 1 );
			$items = rest_do_request( $request )->get_data();
			$found = wp_list_filter( $items, array( 'id' => $id ) );
			$this->assertSame( 'filtered-stored-guid', reset( $found )['ssp_episode_guid'] );
			$this->assertSame( 'stored-guid', get_post_meta( $id, 'ssp_episode_guid', true ) );

			wp_set_current_user( $user );
			$type = get_post_type_object( SSP_CPT_PODCAST );
			$base = $type->rest_base ?: SSP_CPT_PODCAST;
			$update = new \WP_REST_Request( 'POST', '/wp/v2/' . $base . '/' . $id );
			$update->set_param( 'ssp_episode_guid', 'attempted-overwrite' );
			$response = rest_do_request( $update );
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( 'stored-guid', get_post_meta( $id, 'ssp_episode_guid', true ) );
			$this->assertSame( 'filtered-stored-guid', $response->get_data()['ssp_episode_guid'] );
		} finally {
			remove_filter( 'ssp/episode/guid', $filter );
			wp_set_current_user( 0 );
		}
	}

	/**
	 * Private podcast identity is hidden from public REST reads, not editors or Castos.
	 */
	public function testPrivatePodcastRestHidesGuidAndMetaOnlyFromAnonymousReaders() {
		ssp_get_service( 'cpt_podcast_handler' )->register_post_type();
		rest_get_server();
		$editor = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$series = self::factory()->term->create( array( 'taxonomy' => ssp_series_taxonomy() ) );
		$public_series = self::factory()->term->create( array( 'taxonomy' => ssp_series_taxonomy() ) );
		$private_series = $this->create_episode( 'publish', $editor );
		$private_default = $this->create_episode( 'publish', $editor );
		$public = $this->create_episode( 'publish', $editor );
		wp_set_object_terms( $private_series, array( $series ), ssp_series_taxonomy() );
		wp_set_object_terms( $private_default, array(), ssp_series_taxonomy() );
		$this->assertSame( array(), wp_get_post_terms( $private_default, ssp_series_taxonomy() ) );
		wp_set_object_terms( $public, array( $public_series ), ssp_series_taxonomy() );
		ssp_update_option( 'is_podcast_private', 'yes', $series );
		ssp_update_option( 'is_podcast_private', 'yes' );
		$guids = array(
			$private_series  => 'private-series-guid',
			$private_default => 'private-default-guid',
			$public          => 'public-guid',
		);
		foreach ( $guids as $id => $guid ) {
			update_post_meta( $id, 'ssp_episode_guid', $guid );
			update_post_meta( $id, 'ssp_original_guid', 'original-' . $guid );
		}
		$type = get_post_type_object( SSP_CPT_PODCAST );
		$base = $type->rest_base ?: SSP_CPT_PODCAST;
		update_option( 'ss_podcasting_podmotor_account_api_token', 'private-guid-test-token' );

		try {
			foreach ( $guids as $id => $guid ) {
				$route = '/wp/v2/' . $base . '/' . $id;
				$this->reset_rest_privacy_auth_cache();
				wp_set_current_user( 0 );
				$anonymous = rest_do_request( new \WP_REST_Request( 'GET', $route ) );
				$this->assertSame( 200, $anonymous->get_status(), $route );
				$data = $anonymous->get_data();
				if ( $public === $id ) {
					$this->assertSame( $guid, $data['ssp_episode_guid'] );
					$this->assertArrayHasKey( 'meta', $data );
				} else {
					$this->assertArrayNotHasKey( 'ssp_episode_guid', $data, $route );
					$this->assertArrayNotHasKey( 'meta', $data, $route );
				}

				$this->reset_rest_privacy_auth_cache();
				$ssp_route = $private_series === $id ? '/ssp/v1/podcasts/' . $series . '/episodes' : '/ssp/v1/episodes';
				$ssp_request = new \WP_REST_Request( 'GET', $ssp_route );
				$ssp_request->set_param( 'per_page', 20 );
				$ssp_response = rest_do_request( $ssp_request );
				$this->assertSame( 200, $ssp_response->get_status(), $ssp_route );
				$found = wp_list_filter( $ssp_response->get_data(), array( 'id' => $id ) );
				$this->assertCount( 1, $found, $ssp_route );
				$ssp_data = reset( $found );
				if ( $public === $id ) {
					$this->assertSame( $guid, $ssp_data['ssp_episode_guid'] );
					$this->assertArrayHasKey( 'meta', $ssp_data );
				} else {
					$this->assertArrayNotHasKey( 'ssp_episode_guid', $ssp_data, $ssp_route );
					$this->assertArrayNotHasKey( 'meta', $ssp_data, $ssp_route );
				}

				$this->reset_rest_privacy_auth_cache();
				wp_set_current_user( $editor );
				$editor_request = new \WP_REST_Request( 'GET', $route );
				$editor_request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
				$editor_response = rest_do_request( $editor_request );
				$this->assertSame( 200, $editor_response->get_status(), $route );
				$this->assertSame( $guid, $editor_response->get_data()['ssp_episode_guid'] );
				$this->assertArrayHasKey( 'meta', $editor_response->get_data() );

				$this->reset_rest_privacy_auth_cache();
				wp_set_current_user( 0 );
				$timestamp = (string) time();
				$nonce = bin2hex( random_bytes( 32 ) );
				$path = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' ) . '/' . trim( rest_get_url_prefix(), '/' ) . $route;
				$message = implode( "\n", array( 'GET', $path, '', wp_json_encode( array() ), $timestamp, $nonce ) );
				$castos_request = new \WP_REST_Request( 'GET', $route );
				$castos_request->set_header( 'X-Castos-Timestamp', $timestamp );
				$castos_request->set_header( 'X-Castos-Nonce', $nonce );
				$castos_request->set_header( 'X-Castos-Signature', hash_hmac( 'sha256', $message, 'private-guid-test-token' ) );
				$castos_response = rest_do_request( $castos_request );
				$this->assertSame( 200, $castos_response->get_status(), $route );
				$this->assertSame( $guid, $castos_response->get_data()['ssp_episode_guid'] );
				$this->assertArrayHasKey( 'meta', $castos_response->get_data() );
			}
		} finally {
			delete_option( 'ss_podcasting_podmotor_account_api_token' );
			ssp_update_option( 'is_podcast_private', 'no', $series );
			ssp_update_option( 'is_podcast_private', 'no' );
			wp_set_current_user( 0 );
			$this->reset_rest_privacy_auth_cache();
		}
	}

	/** Clears the request-scoped Castos authentication state between simulated REST requests. */
	private function reset_rest_privacy_auth_cache() {
		$property = new \ReflectionProperty( Castos_Request_Authenticator::class, 'authenticated_request' );
		$property->setAccessible( true );
		$property->setValue( null, null );
	}

	public function testAnonymousEditContextIsRefusedWithoutSensitiveFields() {
		wp_set_current_user( 0 );

		$response = $this->get_items_response( array( 'context' => 'edit' ) );

		$this->assertInstanceOf( '\\WP_Error', $response );
		$this->assertSame( 401, $response->get_error_data()['status'] );
	}

	public function testContributorCannotRequestNativePodcastEditContext() {
		$this->assertNativePodcastEditContextIsRefusedForRole( 'contributor' );
	}

	public function testAuthorCannotRequestNativePodcastEditContext() {
		$this->assertNativePodcastEditContextIsRefusedForRole( 'author' );
	}

	public function testAuthorEditContextIncludesOwnPostAndOmitsAnotherAuthorsProtectedPost() {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$other_id  = self::factory()->user->create( array( 'role' => 'author' ) );
		$password  = 'another-authors-protected-password';

		update_option( 'ss_podcasting_use_post_types', array( 'post' ) );

		$own_post_id = $this->create_episode(
			'publish',
			$author_id,
			array(
				'post_type'    => 'post',
				'post_title'   => 'Authors raw title',
				'post_content' => 'Authors raw content',
				'post_excerpt' => 'Authors raw excerpt',
			)
		);
		$other_post_id = $this->create_episode(
			'publish',
			$other_id,
			array(
				'post_type'     => 'post',
				'post_password' => $password,
				'post_title'    => 'Other authors raw title',
				'post_content'  => 'Other authors raw content',
				'post_excerpt'  => 'Other authors raw excerpt',
			)
		);

		wp_set_current_user( $author_id );
		$response = $this->get_items_response( array( 'context' => 'edit' ) );

		$this->assertInstanceOf( '\\WP_REST_Response', $response );
		$items = $this->get_items_by_id( $response );
		$this->assertArrayHasKey( $own_post_id, $items );
		$this->assertArrayNotHasKey( $other_post_id, $items );
		$this->assertSame( 'Authors raw title', $items[ $own_post_id ]['title']['raw'] );
		$this->assertSame( 'Authors raw content', $items[ $own_post_id ]['content']['raw'] );
		$this->assertSame( 'Authors raw excerpt', $items[ $own_post_id ]['excerpt']['raw'] );
		$this->assertStringNotContainsString( $password, wp_json_encode( $response->get_data() ) );
	}

	public function testEditorReceivesEditContextWithPasswordAndRawFields() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$password  = 'editors-protected-episode-password';
		$episode_id = $this->create_episode(
			'publish',
			$author_id,
			array(
				'post_password' => $password,
				'post_title'    => 'Editors raw title',
				'post_content'  => 'Editors raw content',
				'post_excerpt'  => 'Editors raw excerpt',
			)
		);

		wp_set_current_user( $editor_id );
		$response = $this->get_items_response( array( 'context' => 'edit' ) );

		$this->assertInstanceOf( '\\WP_REST_Response', $response );
		$items = $this->get_items_by_id( $response );
		$this->assertArrayHasKey( $episode_id, $items );
		$this->assertSame( $password, $items[ $episode_id ]['password'] );
		$this->assertSame( 'Editors raw title', $items[ $episode_id ]['title']['raw'] );
		$this->assertSame( 'Editors raw content', $items[ $episode_id ]['content']['raw'] );
		$this->assertSame( 'Editors raw excerpt', $items[ $episode_id ]['excerpt']['raw'] );
	}

	public function testAnonymousViewContextStillListsPublishedEpisodesWithoutPasswords() {
		$owner_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$password = 'anonymous-view-context-password';
		$regular_id = $this->create_episode( 'publish', $owner_id );
		$protected_id = $this->create_episode(
			'publish',
			$owner_id,
			array(
				'post_password' => $password,
				'post_title'    => 'Protected view title',
			)
		);
		wp_set_current_user( 0 );

		// No context parameter is supplied; the collection defaults to view context.
		$response = $this->get_items_response();

		$this->assertInstanceOf( '\\WP_REST_Response', $response );
		$items = $this->get_items_by_id( $response );
		$this->assertArrayHasKey( $regular_id, $items );
		$this->assertArrayHasKey( $protected_id, $items );
		$this->assertSame( 'publish', $items[ $protected_id ]['status'] );
		$this->assertArrayNotHasKey( 'password', $items[ $protected_id ] );
		$this->assertStringNotContainsString( $password, wp_json_encode( $response->get_data() ) );
	}

	private function assertNativePodcastEditContextIsRefusedForRole( $role ) {
		$owner_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$user_id  = self::factory()->user->create( array( 'role' => $role ) );
		$this->create_episode( 'publish', $owner_id );

		wp_set_current_user( $user_id );
		$native_post_types_filter = static function ( $post_types ) {
			return array( SSP_CPT_PODCAST );
		};
		add_filter( 'ssp_podcast_post_types', $native_post_types_filter, PHP_INT_MAX );

		try {
			$controller = $this->make_controller();
		} finally {
			remove_filter( 'ssp_podcast_post_types', $native_post_types_filter, PHP_INT_MAX );
		}

		$this->assertSame(
			array( SSP_CPT_PODCAST ),
			$controller->post_types,
			'Controller should use only the native podcast post type.'
		);

		$response = $this->get_items_response(
			array( 'context' => 'edit' ),
			array(),
			$controller
		);

		$this->assertInstanceOf( '\\WP_Error', $response );
		$this->assertSame( 403, $response->get_error_data()['status'] );
	}

	private function create_episode( $status, $author, $overrides = array() ) {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_type'   => SSP_CPT_PODCAST,
					'post_status' => $status,
					'post_author' => $author,
				),
				$overrides
			)
		);
	}

	/** Calls get_items() with the given params, headers, and optional controller. */
	private function get_items_response( $params = array(), $headers = array(), $controller = null ) {
		$request = new \WP_REST_Request( 'GET', '/ssp/v1/episodes' );
		$request->set_param( 'per_page', 10 );
		$request->set_param( 'page', 1 );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		foreach ( $headers as $key => $value ) {
			$request->set_header( $key, $value );
		}

		if ( null === $controller ) {
			$controller = $this->make_controller();
		}

		return $controller->get_items( $request );
	}

	/** Calls get_items() with the given headers and returns the listed episode IDs. */
	private function get_items_ids( $headers = array() ) {
		$response = $this->get_items_response( array(), $headers );

		$ids = array();
		foreach ( (array) $response->get_data() as $item ) {
			if ( isset( $item['id'] ) ) {
				$ids[] = $item['id'];
			}
		}

		return $ids;
	}

	/**
	 * Test that only allowlisted keys survive.
	 */
	public function testOnlyAllowlistedKeysPass() {
		$controller = $this->make_controller();

		$method = new \ReflectionMethod( $controller, 'sanitize_filter_args' );
		$method->setAccessible( true );

		$filter = array(
			'meta_query'       => array( array( 'key' => '_example_meta', 'value' => 'x' ) ),
			'meta_key'         => '_example_meta',
			'nopaging'         => true,
			'has_password'     => true,
			'suppress_filters' => true,
			'date_query'       => '2026',
			's'                => 'test',
			'posts_per_page'   => 10,
		);

		$result = $method->invoke( $controller, $filter );

		$this->assertArrayHasKey( 's', $result );
		$this->assertArrayHasKey( 'posts_per_page', $result );
		$this->assertArrayNotHasKey( 'meta_query', $result );
		$this->assertArrayNotHasKey( 'meta_key', $result );
		$this->assertArrayNotHasKey( 'nopaging', $result );
		$this->assertArrayNotHasKey( 'has_password', $result );
		$this->assertArrayNotHasKey( 'suppress_filters', $result );
		$this->assertArrayNotHasKey( 'date_query', $result );
	}

	/**
	 * Non-scalar filter values are discarded without emitting PHP warnings.
	 */
	public function testNonScalarFilterValuesAreDroppedWithoutWarnings() {
		$controller = $this->make_controller();
		$method     = new \ReflectionMethod( $controller, 'sanitize_filter_args' );
		$method->setAccessible( true );
		$warnings = array();

		set_error_handler(
			function ( $severity, $message ) use ( &$warnings ) {
				if ( E_WARNING === $severity ) {
					$warnings[] = $message;

					return true;
				}

				return false;
			}
		);

		try {
			$result = $method->invoke(
				$controller,
				array(
					's'              => array( 'episode' ),
					'orderby'        => array( 'date' ),
					'order'          => array( 'asc' ),
					'posts_per_page' => array( 10 ),
					'paged'          => array( 1 ),
					'offset'         => array( 0 ),
					'date_query'     => array( array( 'year' => 2026 ) ),
				)
			);
		} finally {
			restore_error_handler();
		}

		$this->assertSame( array(), $warnings );
		$this->assertSame( array(), $result );
	}

	/**
	 * Invalid scalar sort values retain the endpoint defaults.
	 */
	public function testInvalidScalarSortValuesFallBackToDefaults() {
		$controller = $this->make_controller();
		$method     = new \ReflectionMethod( $controller, 'sanitize_filter_args' );
		$method->setAccessible( true );

		$result = $method->invoke(
			$controller,
			array(
				'orderby' => 'modified',
				'order'   => 'sideways',
			)
		);

		$this->assertSame( 'date', $result['orderby'] );
		$this->assertSame( 'desc', $result['order'] );

		$normalized = $method->invoke(
			$controller,
			array(
				'order' => 'ASC',
				's'     => 'Episode <em>search</em>',
			)
		);

		$this->assertSame( 'asc', $normalized['order'] );
		$this->assertSame( 'Episode search', $normalized['s'] );
	}

	/**
	 * Numeric filter values are cast and bounded before reaching WP_Query.
	 *
	 * @dataProvider numericFilterValuesProvider
	 */
	public function testNumericFilterValuesAreNormalized( $key, $value, $expected ) {
		$captured = array();
		$recorder = function ( $args ) use ( &$captured ) {
			$captured = $args;

			return $args;
		};
		add_filter( 'rest_episode_query', $recorder );

		try {
			$response = $this->rest_episode_request(
				array(
					'filter' => array( $key => $value ),
				)
			);
		} finally {
			remove_filter( 'rest_episode_query', $recorder );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected, $captured[ $key ] );
	}

	public function numericFilterValuesProvider() {
		return array(
			'posts per page cast' => array( 'posts_per_page', '2', 2 ),
			'posts per page minimum' => array( 'posts_per_page', '0', 1 ),
			'posts per page maximum' => array( 'posts_per_page', '501', 500 ),
			'paged cast'            => array( 'paged', '3', 3 ),
			'paged minimum'         => array( 'paged', '0', 1 ),
			'offset cast'           => array( 'offset', '3', 3 ),
			'offset invalid'        => array( 'offset', 'abc', 0 ),
		);
	}

	/**
	 * The allowlisted filter keys work for anonymous and authenticated REST callers, while
	 * unlisted WP_Query arguments remain unavailable to both.
	 */
	public function testAllowlistedFilterKeysWorkForAnonymousAndEditors() {
		$owner_id  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$episode_id = $this->create_episode(
			'publish',
			$owner_id,
			array( 'post_title' => 'Allowlisted filter episode' )
		);

		foreach ( array( 'anonymous' => 0, 'editor' => $editor_id ) as $label => $user_id ) {
			wp_set_current_user( $user_id );

			$captured = array();
			$recorder = function ( $args ) use ( &$captured ) {
				$captured = $args;

				return $args;
			};
			add_filter( 'rest_episode_query', $recorder );

			try {
				$response = $this->rest_episode_request(
					array(
						'filter' => array(
							's'             => 'Allowlisted filter',
							'orderby'       => 'title',
							'order'         => 'asc',
							'posts_per_page' => 1,
							'paged'         => 1,
							'offset'        => 0,
							'post_status'   => 'draft',
							'post_type'     => 'page',
							'meta_query'    => array( array( 'key' => '_example_meta', 'value' => 'x' ) ),
							'date_query'    => array( array( 'year' => 1999 ) ),
						),
					)
				);
			} finally {
				remove_filter( 'rest_episode_query', $recorder );
			}

			$this->assertSame( 200, $response->get_status(), $label );
			$this->assertContains( $episode_id, $this->response_ids( $response ), $label );
			$this->assertSame( 'Allowlisted filter', $captured['s'], $label );
			$this->assertSame( 'title', $captured['orderby'], $label );
			$this->assertSame( 'asc', $captured['order'], $label );
			$this->assertSame( 1, $captured['posts_per_page'], $label );
			$this->assertSame( 0, $captured['offset'], $label );
			$this->assertSame( 'publish', $captured['post_status'], $label );
			$this->assertNotContains( 'page', (array) $captured['post_type'], $label );
			$this->assertArrayNotHasKey( 'meta_query', $captured, $label );
			$this->assertSame( array(), $captured['date_query'], $label );
		}
	}

	/**
	 * A plain date_query filter does not change the episode collection.
	 *
	 * @dataProvider dateQueryFilterCallersProvider
	 */
	public function testDateQueryInFilterDoesNotAffectResults( $label, $authenticated ) {
		global $wp_rest_auth_cookie;

		$owner_id  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$episode_id = $this->create_episode(
			'publish',
			$owner_id,
			array(
				'post_date'     => '2024-01-01 00:00:00',
				'post_date_gmt' => '2024-01-01 00:00:00',
			)
		);
		$original_user_id           = get_current_user_id();
		$had_cookie                 = array_key_exists( LOGGED_IN_COOKIE, $_COOKIE );
		$original_cookie            = $had_cookie ? $_COOKIE[ LOGGED_IN_COOKIE ] : null;
		$had_http_wp_nonce          = array_key_exists( 'HTTP_X_WP_NONCE', $_SERVER );
		$original_http_wp_nonce     = $had_http_wp_nonce ? $_SERVER['HTTP_X_WP_NONCE'] : null;
		$had_rest_auth_cookie       = array_key_exists( 'wp_rest_auth_cookie', $GLOBALS );
		$original_rest_auth_cookie  = $had_rest_auth_cookie ? $wp_rest_auth_cookie : null;
		$headers                    = array();

		try {
			wp_set_current_user( 0 );

			if ( $authenticated ) {
				$user_id = self::factory()->user->create( array( 'role' => 'contributor' ) );
				wp_set_current_user( $user_id );
				$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user_id, time() + HOUR_IN_SECONDS, 'logged_in' );
				$headers['X-WP-Nonce']       = wp_create_nonce( 'wp_rest' );
				$_SERVER['HTTP_X_WP_NONCE'] = $headers['X-WP-Nonce'];
				$wp_rest_auth_cookie       = true;
				$this->assertTrue( rest_cookie_check_errors( null ), $label . ' REST nonce' );
				$this->assertSame( $user_id, get_current_user_id(), $label . ' current user' );
			} else {
				unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
				unset( $_SERVER['HTTP_X_WP_NONCE'] );
				$wp_rest_auth_cookie = false;
			}

			$baseline = $this->rest_episode_request( array(), $headers );
			$this->assertSame( 200, $baseline->get_status(), $label . ' baseline' );
			$this->assertContains( $episode_id, $this->response_ids( $baseline ), $label . ' baseline episode' );

			$filtered = $this->rest_episode_request(
				array(
					'filter' => array(
						'date_query' => array( array( 'year' => 1999 ) ),
					),
				),
				$headers
			);
			$this->assertSame( 200, $filtered->get_status(), $label . ' filtered' );
			$this->assertSame( $this->response_ids( $baseline ), $this->response_ids( $filtered ), $label . ' episode IDs' );
			$this->assertSame(
				$baseline->get_headers()['X-WP-Total'],
				$filtered->get_headers()['X-WP-Total'],
				$label . ' total'
			);
		} finally {
			if ( $had_cookie ) {
				$_COOKIE[ LOGGED_IN_COOKIE ] = $original_cookie;
			} else {
				unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
			}

			if ( $had_http_wp_nonce ) {
				$_SERVER['HTTP_X_WP_NONCE'] = $original_http_wp_nonce;
			} else {
				unset( $_SERVER['HTTP_X_WP_NONCE'] );
			}

			if ( $had_rest_auth_cookie ) {
				$wp_rest_auth_cookie = $original_rest_auth_cookie;
			} else {
				unset( $GLOBALS['wp_rest_auth_cookie'] );
			}

			wp_set_current_user( $original_user_id );
		}
	}

	public function dateQueryFilterCallersProvider() {
		return array(
			'anonymous caller'          => array( 'anonymous', false ),
			'Contributor with REST nonce' => array( 'contributor', true ),
		);
	}

	/**
	 * Filter date_query is ignored while validated before/after parameters continue to constrain
	 * the anonymous result set.
	 */
	public function testFilterDateQueryIsIgnoredButBeforeAndAfterStillFilter() {
		$owner_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$old_id   = $this->create_episode(
			'publish',
			$owner_id,
			array(
				'post_date'     => '2020-01-01 00:00:00',
				'post_date_gmt' => '2020-01-01 00:00:00',
			)
		);
		$new_id = $this->create_episode(
			'publish',
			$owner_id,
			array(
				'post_date'     => '2021-01-01 00:00:00',
				'post_date_gmt' => '2021-01-01 00:00:00',
			)
		);

		wp_set_current_user( 0 );

		$before = $this->rest_episode_request(
			array(
				'before' => '2020-06-01T00:00:00+00:00',
				'filter' => array( 'date_query' => '1999' ),
			)
		);
		$this->assertSame( 200, $before->get_status() );
		$this->assertContains( $old_id, $this->response_ids( $before ) );
		$this->assertNotContains( $new_id, $this->response_ids( $before ) );

		$after = $this->rest_episode_request( array( 'after' => '2020-06-01T00:00:00+00:00' ) );
		$this->assertSame( 200, $after->get_status() );
		$this->assertNotContains( $old_id, $this->response_ids( $after ) );
		$this->assertContains( $new_id, $this->response_ids( $after ) );
	}

	/**
	 * Pagination links retain only the sanitized filter values.
	 */
	public function testPaginationLinksUseSanitizedFilter() {
		$owner_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->create_episode( 'publish', $owner_id, array( 'post_title' => 'Pagination filter first' ) );
		$this->create_episode( 'publish', $owner_id, array( 'post_title' => 'Pagination filter second' ) );

		$response = $this->rest_episode_request(
			array(
				'filter' => array(
					's'              => 'Pagination filter',
					'orderby'        => 'title',
					'order'          => 'asc',
					'posts_per_page' => 1,
					'paged'          => 1,
					'post_status'    => 'draft',
					'post_type'      => 'page',
					'meta_query'     => array( array( 'key' => '_example_meta', 'value' => 'x' ) ),
					'date_query'     => array( array( 'year' => 1999 ) ),
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$headers = $response->get_headers();
		$this->assertArrayHasKey( 'Link', $headers );
		$link_header = is_array( $headers['Link'] ) ? implode( ', ', $headers['Link'] ) : $headers['Link'];
		$this->assertStringContainsString( 'rel="next"', $link_header );
		preg_match( '/<([^>]+)>;\s*rel="next"/', $link_header, $matches );
		$this->assertNotEmpty( $matches[1] );

		$query = array();
		wp_parse_str( (string) wp_parse_url( html_entity_decode( $matches[1] ), PHP_URL_QUERY ), $query );
		$this->assertSame( 'Pagination filter', $query['filter']['s'] );
		$this->assertSame( 'title', $query['filter']['orderby'] );
		$this->assertSame( 'asc', $query['filter']['order'] );
		$this->assertSame( '1', $query['per_page'] );
		$this->assertArrayNotHasKey( 'posts_per_page', $query['filter'] );
		$this->assertArrayNotHasKey( 'paged', $query['filter'] );
		$this->assertArrayNotHasKey( 'post_status', $query['filter'] );
		$this->assertArrayNotHasKey( 'post_type', $query['filter'] );
		$this->assertArrayNotHasKey( 'meta_query', $query['filter'] );
		$this->assertArrayNotHasKey( 'date_query', $query['filter'] );

		foreach (
			array(
				'disallowed' => array( 'post_status' => 'draft' ),
				'scalar'     => 'abc',
			) as $label => $filter
		) {
			$response = $this->rest_episode_request(
				array(
					'per_page' => 1,
					'filter'   => $filter,
				)
			);
			$this->assertSame( 200, $response->get_status(), $label );

			$headers = $response->get_headers();
			$this->assertArrayHasKey( 'Link', $headers, $label );
			$link_header = is_array( $headers['Link'] ) ? implode( ', ', $headers['Link'] ) : $headers['Link'];
			preg_match( '/<([^>]+)>;\s*rel="next"/', $link_header, $matches );
			$this->assertNotEmpty( $matches[1], $label );

			$query = array();
			wp_parse_str( (string) wp_parse_url( html_entity_decode( $matches[1] ), PHP_URL_QUERY ), $query );
			$this->assertArrayNotHasKey( 'filter', $query, $label );
		}
	}

	/**
	 * A contributor's non-public status search counts no episodes owned by another author.
	 *
	 * @dataProvider contributorNonPublicStatusProvider
	 */
	public function testContributorStatusSearchExcludesAnotherAuthorsEpisodes( $status ) {
		$original_user_id = get_current_user_id();
		$contributor_id   = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$other_id        = self::factory()->user->create( array( 'role' => 'author' ) );
		$contributor     = new \WP_User( $contributor_id );
		$contributor->add_cap( 'edit_podcasts' );

		try {
			update_option( 'ss_podcasting_use_post_types', array( 'post' ) );
			$this->create_episode(
				$status,
				$other_id,
				array(
					'post_type'  => 'post',
					'post_title' => 'Status match post',
				)
			);
			$this->create_episode( $status, $other_id, array( 'post_title' => 'Status match podcast' ) );

			wp_set_current_user( $contributor_id );
			$response = $this->with_fresh_rest_server(
				function () use ( $status ) {
					return $this->rest_episode_request(
						array(
							'status'   => $status,
							'search'   => 'Status match',
							'per_page' => 10,
						)
					);
				}
			);
		} finally {
			$contributor->remove_cap( 'edit_podcasts' );
			wp_set_current_user( $original_user_id );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $this->response_ids( $response ) );
		$this->assertSame( 0, (int) $response->get_headers()['X-WP-Total'] );
		$this->assertSame( 0, (int) $response->get_headers()['X-WP-TotalPages'] );
	}

	public function contributorNonPublicStatusProvider() {
		return array(
			'private status' => array( 'private' ),
			'draft status'   => array( 'draft' ),
		);
	}

	/** A user with full access to one episode type receives its posts and only their own posts from another type. */
	public function testMixedPostTypeAccessTotalsMatchReadableEpisodes() {
		$original_user_id = get_current_user_id();
		$contributor_id   = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$other_id         = self::factory()->user->create( array( 'role' => 'author' ) );
		$contributor      = new \WP_User( $contributor_id );
		$podcast_type     = get_post_type_object( SSP_CPT_PODCAST );
		$read_podcast_cap = $podcast_type->cap->read_post;
		$contributor->add_cap( 'edit_podcasts' );
		$contributor->add_cap( $read_podcast_cap );

		try {
			update_option( 'ss_podcasting_use_post_types', array( 'post' ) );
			$own_post_id = $this->create_episode( 'private', $contributor_id, array( 'post_type' => 'post' ) );
			$this->create_episode( 'private', $other_id, array( 'post_type' => 'post' ) );
			$podcast_id = $this->create_episode( 'private', $other_id );

			wp_set_current_user( $contributor_id );
			$response = $this->with_fresh_rest_server(
				function () {
					return $this->rest_episode_request( array( 'status' => 'private', 'per_page' => 10 ) );
				}
			);
		} finally {
			$contributor->remove_cap( 'edit_podcasts' );
			$contributor->remove_cap( $read_podcast_cap );
			wp_set_current_user( $original_user_id );
		}

		$ids = $this->response_ids( $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 2, $ids );
		$this->assertContains( $own_post_id, $ids );
		$this->assertContains( $podcast_id, $ids );
		$this->assertSame( 2, (int) $response->get_headers()['X-WP-Total'] );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-TotalPages'] );
	}

	/**
	 * A contributor's non-public status total matches the readable episodes owned by that user.
	 *
	 * @dataProvider contributorNonPublicStatusProvider
	 */
	public function testContributorStatusTotalsIncludeOwnPostOnly( $status ) {
		$original_user_id = get_current_user_id();
		$contributor_id   = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$other_id        = self::factory()->user->create( array( 'role' => 'author' ) );
		$contributor     = new \WP_User( $contributor_id );
		$contributor->add_cap( 'edit_podcasts' );

		try {
			update_option( 'ss_podcasting_use_post_types', array( 'post' ) );
			$own_id = $this->create_episode(
				$status,
				$contributor_id,
				array(
					'post_type'  => 'post',
					'post_title' => 'Own status match',
				)
			);
			$this->create_episode(
				$status,
				$other_id,
				array(
					'post_type'  => 'post',
					'post_title' => 'Own status match other post',
				)
			);
			$own_podcast_id = $this->create_episode( $status, $contributor_id, array( 'post_title' => 'Own status match podcast' ) );
			$this->create_episode( $status, $other_id, array( 'post_title' => 'Own status match other podcast' ) );

			wp_set_current_user( $contributor_id );
			$response = $this->with_fresh_rest_server(
				function () use ( $status ) {
					return $this->rest_episode_request(
						array(
							'status'   => $status,
							'search'   => 'Own status match',
							'per_page' => 10,
						)
					);
				}
			);
		} finally {
			$contributor->remove_cap( 'edit_podcasts' );
			wp_set_current_user( $original_user_id );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $own_id ), $this->response_ids( $response ) );
		$this->assertNotContains( $own_podcast_id, $this->response_ids( $response ) );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-Total'] );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-TotalPages'] );
	}

	/** A contributor's any-status collection includes public episodes and that user's unpublished post. */
	public function testContributorAnyStatusTotalsIncludeReadableEpisodes() {
		$original_user_id = get_current_user_id();
		$contributor_id   = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$other_id        = self::factory()->user->create( array( 'role' => 'author' ) );
		$contributor     = new \WP_User( $contributor_id );
		$contributor->add_cap( 'edit_podcasts' );

		try {
			update_option( 'ss_podcasting_use_post_types', array( 'post' ) );
			$own_draft_id = $this->create_episode( 'draft', $contributor_id, array( 'post_type' => 'post' ) );
			$other_private_id = $this->create_episode( 'private', $other_id, array( 'post_type' => 'post' ) );
			$other_draft_id = $this->create_episode( 'draft', $other_id, array( 'post_title' => 'Other draft podcast' ) );
			$published_ids = array(
				$this->create_episode( 'publish', $contributor_id, array( 'post_type' => 'post' ) ),
				$this->create_episode( 'publish', $other_id, array( 'post_type' => 'post' ) ),
				$this->create_episode( 'publish', $other_id ),
			);

			wp_set_current_user( $contributor_id );
			$response = $this->with_fresh_rest_server(
				function () {
					return $this->rest_episode_request( array( 'status' => 'any', 'per_page' => 10 ) );
				}
			);
		} finally {
			$contributor->remove_cap( 'edit_podcasts' );
			wp_set_current_user( $original_user_id );
		}

		$ids = $this->response_ids( $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1 + count( $published_ids ), $ids );
		$this->assertContains( $own_draft_id, $ids );
		foreach ( $published_ids as $published_id ) {
			$this->assertContains( $published_id, $ids );
		}
		$this->assertNotContains( $other_private_id, $ids );
		$this->assertNotContains( $other_draft_id, $ids );
		$this->assertSame( 1 + count( $published_ids ), (int) $response->get_headers()['X-WP-Total'] );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-TotalPages'] );
	}

	/**
	 * An editor's status collections return and count every episode in both enabled post types.
	 *
	 * @dataProvider episodeStatusCollectionProvider
	 */
	public function testEditorStatusTotalsIncludeEpisodesFromBothAuthors( $status ) {
		$original_user_id = get_current_user_id();
		$editor_id       = self::factory()->user->create( array( 'role' => 'editor' ) );
		$owner_id        = self::factory()->user->create( array( 'role' => 'author' ) );
		$other_id        = self::factory()->user->create( array( 'role' => 'author' ) );
		$private_ids     = array();
		$draft_ids       = array();
		$published_ids   = array();

		try {
			update_option( 'ss_podcasting_use_post_types', array( 'post' ) );
			foreach ( array( $owner_id, $other_id ) as $author_id ) {
				$private_ids[]   = $this->create_episode( 'private', $author_id, array( 'post_type' => 'post' ) );
				$private_ids[]   = $this->create_episode( 'private', $author_id );
				$draft_ids[]     = $this->create_episode( 'draft', $author_id, array( 'post_type' => 'post' ) );
				$draft_ids[]     = $this->create_episode( 'draft', $author_id );
				$published_ids[] = $this->create_episode( 'publish', $author_id, array( 'post_type' => 'post' ) );
				$published_ids[] = $this->create_episode( 'publish', $author_id );
			}

			wp_set_current_user( $editor_id );
			$response = $this->with_fresh_rest_server(
				function () use ( $status ) {
					return $this->rest_episode_request( array( 'status' => $status, 'per_page' => 100 ) );
				}
			);
		} finally {
			wp_set_current_user( $original_user_id );
		}

		$expected = 'private' === $status ? $private_ids : ( 'draft' === $status ? $draft_ids : array_merge( $private_ids, $draft_ids, $published_ids ) );
		$ids      = $this->response_ids( $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( count( $expected ), $ids );
		foreach ( $expected as $expected_id ) {
			$this->assertContains( $expected_id, $ids );
		}
		$this->assertSame( count( $expected ), (int) $response->get_headers()['X-WP-Total'] );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-TotalPages'] );
	}

	public function episodeStatusCollectionProvider() {
		return array(
			'private status' => array( 'private' ),
			'draft status'   => array( 'draft' ),
			'any status'     => array( 'any' ),
		);
	}

	/** A non-public registered status total includes only the current author's readable posts. */
	public function testCustomStatusTotalsIncludeOwnPostOnly() {
		$original_user_id = get_current_user_id();
		$contributor_id   = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$other_id        = self::factory()->user->create( array( 'role' => 'author' ) );
		$contributor     = new \WP_User( $contributor_id );
		$contributor->add_cap( 'edit_podcasts' );
		$status = 'episode_review';

		try {
			register_post_status(
				$status,
				array(
					'label' => 'Episode review',
					'public' => false,
				)
			);
			update_option( 'ss_podcasting_use_post_types', array( 'post' ) );
			$this->create_episode( $status, $other_id, array( 'post_type' => 'post' ) );

			wp_set_current_user( $contributor_id );
			$response = $this->with_fresh_rest_server(
				function () use ( $status ) {
					return $this->rest_episode_request( array( 'status' => $status, 'per_page' => 10 ) );
				}
			);
		} finally {
			unset( $GLOBALS['wp_post_statuses'][ $status ] );
			$contributor->remove_cap( 'edit_podcasts' );
			wp_set_current_user( $original_user_id );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $this->response_ids( $response ) );
		$this->assertSame( 0, (int) $response->get_headers()['X-WP-Total'] );
		$this->assertSame( 0, (int) $response->get_headers()['X-WP-TotalPages'] );
	}

	/** An out-of-bounds page reports the total of readable episodes, not an empty page total. */
	public function testOutOfBoundsPageReportsReadableEpisodeTotal() {
		$original_user_id = get_current_user_id();
		$contributor_id   = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$other_id        = self::factory()->user->create( array( 'role' => 'author' ) );
		$contributor     = new \WP_User( $contributor_id );
		$contributor->add_cap( 'edit_podcasts' );

		try {
			update_option( 'ss_podcasting_use_post_types', array( 'post' ) );
			$own_id = $this->create_episode( 'private', $contributor_id, array( 'post_type' => 'post' ) );
			$this->create_episode( 'private', $other_id, array( 'post_type' => 'post' ) );

			wp_set_current_user( $contributor_id );
			$response = $this->with_fresh_rest_server(
				function () {
					return $this->rest_episode_request(
						array(
							'status'   => 'private',
							'per_page' => 1,
							'page'     => 2,
						)
					);
				}
			);
		} finally {
			$contributor->remove_cap( 'edit_podcasts' );
			wp_set_current_user( $original_user_id );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $this->response_ids( $response ) );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-Total'] );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-TotalPages'] );
	}

	/** An edit-context draft total stays author-scoped, while published rows require edit rights. */
	public function testContributorEditContextTotalsMatchEditableEpisodes() {
		$original_user_id = get_current_user_id();
		$contributor_id   = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$other_id        = self::factory()->user->create( array( 'role' => 'author' ) );
		$contributor     = new \WP_User( $contributor_id );
		$contributor->add_cap( 'edit_podcasts' );

		try {
			update_option( 'ss_podcasting_use_post_types', array( 'post' ) );
			$own_draft_id   = $this->create_episode( 'draft', $contributor_id, array( 'post_type' => 'post' ) );
			$other_draft_id = $this->create_episode( 'draft', $other_id, array( 'post_type' => 'post' ) );
			foreach ( array( $contributor_id, $other_id ) as $author_id ) {
				$this->create_episode( 'publish', $author_id, array( 'post_type' => 'post' ) );
				$this->create_episode( 'publish', $author_id );
			}

			wp_set_current_user( $contributor_id );
			$responses = $this->with_fresh_rest_server(
				function () {
					return array(
						'draft'          => $this->rest_episode_request( array( 'context' => 'edit', 'status' => 'draft' ) ),
						'published_edit' => $this->rest_episode_request( array( 'context' => 'edit', 'per_page' => 10 ) ),
					);
				}
			);
		} finally {
			$contributor->remove_cap( 'edit_podcasts' );
			wp_set_current_user( $original_user_id );
		}

		$this->assertSame( 200, $responses['draft']->get_status() );
		$this->assertSame( array( $own_draft_id ), $this->response_ids( $responses['draft'] ) );
		$this->assertNotContains( $other_draft_id, $this->response_ids( $responses['draft'] ) );
		$this->assertSame( 1, (int) $responses['draft']->get_headers()['X-WP-Total'] );
		$this->assertSame( 1, (int) $responses['draft']->get_headers()['X-WP-TotalPages'] );
		$this->assertSame( array(), $this->response_ids( $responses['published_edit'] ) );
		$this->assertSame( 0, (int) $responses['published_edit']->get_headers()['X-WP-Total'] );
	}

	/** An author receives only their editable published post in edit context. */
	public function testAuthorEditContextIncludesOnlyEditablePublishedPosts() {
		$original_user_id = get_current_user_id();
		$author_id        = self::factory()->user->create( array( 'role' => 'author' ) );
		$other_id         = self::factory()->user->create( array( 'role' => 'author' ) );
		$author           = new \WP_User( $author_id );
		$author->add_cap( 'edit_podcasts' );

		try {
			update_option( 'ss_podcasting_use_post_types', array( 'post' ) );
			$this->create_episode(
				'publish',
				$other_id,
				array(
					'post_type'     => 'post',
					'post_date'     => '2022-01-01 00:00:00',
					'post_date_gmt' => '2022-01-01 00:00:00',
				)
			);
			$own_id = $this->create_episode(
				'publish',
				$author_id,
				array(
					'post_type'     => 'post',
					'post_date'     => '2021-01-01 00:00:00',
					'post_date_gmt' => '2021-01-01 00:00:00',
				)
			);

			wp_set_current_user( $author_id );
			$response = $this->with_fresh_rest_server(
				function () {
					return $this->rest_episode_request( array( 'context' => 'edit', 'per_page' => 1 ) );
				}
			);
		} finally {
			$author->remove_cap( 'edit_podcasts' );
			wp_set_current_user( $original_user_id );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $own_id ), $this->response_ids( $response ) );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-Total'] );
	}

	/** An editor receives published posts from both authors in edit context. */
	public function testEditorEditContextIncludesPublishedPostsFromBothAuthors() {
		$original_user_id = get_current_user_id();
		$editor_id        = self::factory()->user->create( array( 'role' => 'editor' ) );
		$first_author_id  = self::factory()->user->create( array( 'role' => 'author' ) );
		$second_author_id = self::factory()->user->create( array( 'role' => 'author' ) );

		try {
			update_option( 'ss_podcasting_use_post_types', array( 'post' ) );
			$first_id = $this->create_episode( 'publish', $first_author_id, array( 'post_type' => 'post' ) );
			$second_id = $this->create_episode( 'publish', $second_author_id, array( 'post_type' => 'post' ) );

			wp_set_current_user( $editor_id );
			$response = $this->with_fresh_rest_server(
				function () {
					return $this->rest_episode_request( array( 'context' => 'edit', 'per_page' => 10 ) );
				}
			);
		} finally {
			wp_set_current_user( $original_user_id );
		}

		$ids = $this->response_ids( $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 2, $ids );
		$this->assertContains( $first_id, $ids );
		$this->assertContains( $second_id, $ids );
		$this->assertSame( 2, (int) $response->get_headers()['X-WP-Total'] );
	}

	/** A private post collection uses read permissions in view context and edit permissions in edit context. */
	public function testPrivatePostTotalsFollowCollectionContext() {
		$original_user_id = get_current_user_id();
		$reader_id        = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$author_id        = self::factory()->user->create( array( 'role' => 'author' ) );
		$reader           = new \WP_User( $reader_id );
		$reader->add_cap( 'edit_podcasts' );
		$reader->add_cap( 'read_private_posts' );

		try {
			update_option( 'ss_podcasting_use_post_types', array( 'post' ) );
			$private_id = $this->create_episode(
				'private',
				$author_id,
				array(
					'post_type'  => 'post',
					'post_title' => 'Context private post',
				)
			);

			wp_set_current_user( $reader_id );
			$responses = $this->with_fresh_rest_server(
				function () {
					return array(
						'view' => $this->rest_episode_request(
							array(
								'status'   => 'private',
								'search'   => 'Context private post',
								'per_page' => 10,
							)
						),
						'edit' => $this->rest_episode_request(
							array(
								'context'  => 'edit',
								'status'   => 'private',
								'search'   => 'Context private post',
								'per_page' => 10,
							)
						),
					);
				}
			);
		} finally {
			$reader->remove_cap( 'edit_podcasts' );
			$reader->remove_cap( 'read_private_posts' );
			wp_set_current_user( $original_user_id );
		}

		$this->assertSame( 200, $responses['view']->get_status() );
		$this->assertSame( array( $private_id ), $this->response_ids( $responses['view'] ) );
		$this->assertSame( 1, (int) $responses['view']->get_headers()['X-WP-Total'] );
		$this->assertSame( 200, $responses['edit']->get_status() );
		$this->assertSame( array(), $this->response_ids( $responses['edit'] ) );
		$this->assertSame( 0, (int) $responses['edit']->get_headers()['X-WP-Total'] );
	}

	/** A scheduled post is returned only to users with the required other-author rights. */
	public function testScheduledPostTotalsFollowOtherAuthorRights() {
		$original_user_id = get_current_user_id();
		$contributor_id   = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$editor_id        = self::factory()->user->create( array( 'role' => 'editor' ) );
		$author_id        = self::factory()->user->create( array( 'role' => 'author' ) );
		$contributor      = new \WP_User( $contributor_id );
		$contributor->add_cap( 'edit_podcasts' );

		try {
			update_option( 'ss_podcasting_use_post_types', array( 'post' ) );
			$future_id = $this->create_episode(
				'future',
				$author_id,
				array(
					'post_type'     => 'post',
					'post_title'    => 'Scheduled post',
					'post_date'     => '2035-01-01 00:00:00',
					'post_date_gmt' => '2035-01-01 00:00:00',
				)
			);

			wp_set_current_user( $contributor_id );
			$contributor_response = $this->with_fresh_rest_server(
				function () {
					return $this->rest_episode_request(
						array(
							'status'   => 'future',
							'search'   => 'Scheduled post',
							'per_page' => 10,
						)
					);
				}
			);

			wp_set_current_user( $editor_id );
			$editor_response = $this->with_fresh_rest_server(
				function () {
					return $this->rest_episode_request(
						array(
							'status'   => 'future',
							'search'   => 'Scheduled post',
							'per_page' => 10,
						)
					);
				}
			);
		} finally {
			$contributor->remove_cap( 'edit_podcasts' );
			wp_set_current_user( $original_user_id );
		}

		$this->assertSame( 200, $contributor_response->get_status() );
		$this->assertSame( array(), $this->response_ids( $contributor_response ) );
		$this->assertSame( 0, (int) $contributor_response->get_headers()['X-WP-Total'] );
		$this->assertSame( 200, $editor_response->get_status() );
		$this->assertSame( array( $future_id ), $this->response_ids( $editor_response ) );
		$this->assertSame( 1, (int) $editor_response->get_headers()['X-WP-Total'] );
	}

	/** An other author's draft is included when only other-author rights are available. */
	public function testOtherAuthorDraftIsIncludedWhenOnlyOtherAuthorRightsAreAvailable() {
		$original_user_id = get_current_user_id();
		$viewer_id        = self::factory()->user->create();
		$other_author_id  = self::factory()->user->create( array( 'role' => 'author' ) );
		$viewer           = new \WP_User( $viewer_id );
		$post_type        = 'ssp_custom_episode';
		$viewer->set_role( '' );
		$viewer->add_cap( 'edit_posts' );
		$viewer->add_cap( 'edit_podcasts' );
		$viewer->add_cap( 'edit_custom_episodes' );
		$viewer->add_cap( 'edit_others_custom_episodes' );
		register_post_type(
			$post_type,
			array(
				'public'          => true,
				'show_in_rest'    => true,
				'capability_type' => 'custom_episode',
				'map_meta_cap'    => true,
			)
		);

		try {
			update_option( 'ss_podcasting_use_post_types', array( $post_type ) );
			$other_draft_id = $this->create_episode( 'draft', $other_author_id, array( 'post_type' => $post_type ) );
			$this->create_episode( 'draft', $viewer_id, array( 'post_type' => $post_type ) );

			wp_set_current_user( $viewer_id );
			$response = $this->with_fresh_rest_server(
				function () {
					return $this->rest_episode_request( array( 'status' => 'draft', 'per_page' => 10 ) );
				}
			);
		} finally {
			unregister_post_type( $post_type );
			$viewer->remove_cap( 'edit_posts' );
			$viewer->remove_cap( 'edit_podcasts' );
			$viewer->remove_cap( 'edit_custom_episodes' );
			$viewer->remove_cap( 'edit_others_custom_episodes' );
			wp_set_current_user( $original_user_id );
		}

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $other_draft_id ), $this->response_ids( $response ) );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-Total'] );
	}

	/** A non-REST episode type is excluded from an anonymous collection. */
	public function testNonRestPostTypeIsExcludedFromAnonymousCollection() {
		$original_user_id = get_current_user_id();
		$post_type        = 'ssp_non_rest_test';
		register_post_type(
			$post_type,
			array(
				'public'       => true,
				'show_in_rest' => false,
			)
		);

		try {
			update_option( 'ss_podcasting_use_post_types', array( $post_type ) );
			$this->create_episode(
				'publish',
				0,
				array(
					'post_type'     => $post_type,
					'post_date'     => '2022-01-01 00:00:00',
					'post_date_gmt' => '2022-01-01 00:00:00',
				)
			);
			$podcast_id = $this->create_episode(
				'publish',
				0,
				array(
					'post_date'     => '2021-01-01 00:00:00',
					'post_date_gmt' => '2021-01-01 00:00:00',
				)
			);

			wp_set_current_user( 0 );
			$response = $this->with_fresh_rest_server(
				function () {
					return $this->rest_episode_request( array( 'per_page' => 1 ) );
				}
			);
		} finally {
			unregister_post_type( $post_type );
			wp_set_current_user( $original_user_id );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $podcast_id ), $this->response_ids( $response ) );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-Total'] );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-TotalPages'] );
	}

	/** A non-REST episode type is excluded from a status collection. */
	public function testNonRestPostTypeIsExcludedFromStatusAnyCollection() {
		$original_user_id = get_current_user_id();
		$contributor_id   = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$contributor      = new \WP_User( $contributor_id );
		$post_type        = 'ssp_non_rest_test';
		$contributor->add_cap( 'edit_podcasts' );
		register_post_type(
			$post_type,
			array(
				'public'       => true,
				'show_in_rest' => false,
			)
		);

		try {
			update_option( 'ss_podcasting_use_post_types', array( $post_type ) );
			$this->create_episode( 'publish', 0, array( 'post_type' => $post_type ) );
			$podcast_id = $this->create_episode( 'publish', 0 );

			wp_set_current_user( $contributor_id );
			$response = $this->with_fresh_rest_server(
				function () {
					return $this->rest_episode_request( array( 'status' => 'any', 'per_page' => 10 ) );
				}
			);
		} finally {
			unregister_post_type( $post_type );
			$contributor->remove_cap( 'edit_podcasts' );
			wp_set_current_user( $original_user_id );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $podcast_id ), $this->response_ids( $response ) );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-Total'] );
	}

	/** A visibility condition for the endpoint does not change a separate private-post query. */
	public function testEndpointVisibilityConditionDoesNotAffectSeparateQueries() {
		$original_user_id = get_current_user_id();
		$contributor_id   = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$other_id        = self::factory()->user->create( array( 'role' => 'author' ) );
		$contributor     = new \WP_User( $contributor_id );
		$contributor->add_cap( 'edit_podcasts' );
		$during_ids    = array();
		$running_query = false;
		$observer      = function ( $query ) use ( &$during_ids, &$running_query ) {
			$post_types = (array) $query->get( 'post_type' );
			if (
				$running_query
				|| ! in_array( 'private', (array) $query->get( 'post_status' ), true )
				|| ! in_array( 'post', $post_types, true )
				|| ! in_array( SSP_CPT_PODCAST, $post_types, true )
			) {
				return;
			}

			$running_query  = true;
			$separate_query = new \WP_Query(
				array(
					'post_type'      => array( 'post', SSP_CPT_PODCAST ),
					'post_status'    => 'private',
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			);
			$during_ids    = array_map( 'intval', (array) $separate_query->posts );
			$running_query = false;
		};

		try {
			update_option( 'ss_podcasting_use_post_types', array( 'post' ) );
			$own_id = $this->create_episode( 'private', $contributor_id, array( 'post_type' => 'post' ) );
			$other_post_id = $this->create_episode( 'private', $other_id, array( 'post_type' => 'post' ) );
			$other_podcast_id = $this->create_episode( 'private', $other_id );

			wp_set_current_user( $contributor_id );
			add_action( 'pre_get_posts', $observer );
			try {
				$response = $this->with_fresh_rest_server(
					function () {
						return $this->rest_episode_request( array( 'status' => 'private', 'per_page' => 10 ) );
					}
				);
			} finally {
				remove_action( 'pre_get_posts', $observer );
			}

		} finally {
			remove_action( 'pre_get_posts', $observer );
			$contributor->remove_cap( 'edit_podcasts' );
			wp_set_current_user( $original_user_id );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( $own_id, $this->response_ids( $response ) );
		$this->assertNotContains( $other_post_id, $this->response_ids( $response ) );
		$this->assertNotContains( $other_podcast_id, $this->response_ids( $response ) );
		$this->assertContains( $other_post_id, $during_ids );
		$this->assertContains( $other_podcast_id, $during_ids );
	}

	/**
	 * The next link keeps each collection route and dispatches the following page.
	 *
	 * @dataProvider paginationRouteProvider
	 */
	public function testPaginationNextLinkDispatchesTheFollowingRoutePage( $route_type ) {
		$oldest_id = $this->create_episode(
			'publish',
			0,
			array(
				'post_date'     => '2020-01-01 00:00:00',
				'post_date_gmt' => '2020-01-01 00:00:00',
			)
		);
		$middle_id = $this->create_episode(
			'publish',
			0,
			array(
				'post_date'     => '2021-01-01 00:00:00',
				'post_date_gmt' => '2021-01-01 00:00:00',
			)
		);
		$newest_id = $this->create_episode(
			'publish',
			0,
			array(
				'post_date'     => '2022-01-01 00:00:00',
				'post_date_gmt' => '2022-01-01 00:00:00',
			)
		);
		$route    = '/ssp/v1/episodes';
		$other_id = 0;

		if ( 'series' === $route_type ) {
			$series = wp_insert_term( 'Pagination target', ssp_series_taxonomy(), array( 'slug' => 'pagination-target' ) );
			$other_series = wp_insert_term( 'Pagination other', ssp_series_taxonomy(), array( 'slug' => 'pagination-other' ) );
			$this->assertIsArray( $series );
			$this->assertIsArray( $other_series );
			wp_set_object_terms( $oldest_id, array( $series['term_id'] ), ssp_series_taxonomy() );
			wp_set_object_terms( $middle_id, array( $series['term_id'] ), ssp_series_taxonomy() );
			wp_set_object_terms( $newest_id, array( $series['term_id'] ), ssp_series_taxonomy() );
			$other_id = $this->create_episode(
				'publish',
				0,
				array(
					'post_date'     => '2023-01-01 00:00:00',
					'post_date_gmt' => '2023-01-01 00:00:00',
				)
			);
			wp_set_object_terms( $other_id, array( $other_series['term_id'] ), ssp_series_taxonomy() );
			$route = '/ssp/v1/podcasts/' . $series['term_id'] . '/episodes';
		}

		$response = $this->with_fresh_rest_server(
			function () use ( $route ) {
				$first_response = $this->rest_episode_request( array( 'per_page' => 2, 'page' => 1 ), array(), $route );
				$next_url      = $this->get_link_url( $first_response, 'next' );
				$this->assertNotEmpty( $next_url );
				$path = wp_parse_url( $next_url, PHP_URL_PATH );
				$this->assertSame( false, strpos( (string) $path, '//' ), $next_url );
				$next_request = \WP_REST_Request::from_url( $next_url );
				$next_response = rest_do_request( $next_request );

				return array( $first_response, $next_response );
			}
		);

		$this->assertSame( 200, $response[0]->get_status() );
		$this->assertSame( 200, $response[1]->get_status() );
		$this->assertSame( array( $oldest_id ), $this->response_ids( $response[1] ) );
		if ( 'series' === $route_type ) {
			$this->assertNotContains( $other_id, $this->response_ids( $response[1] ) );
		}
		$this->assertNotContains( $middle_id, $this->response_ids( $response[1] ) );
		$this->assertNotContains( $newest_id, $this->response_ids( $response[1] ) );
	}

	public function paginationRouteProvider() {
		return array(
			'all episodes route'    => array( 'all' ),
			'podcast episodes route' => array( 'series' ),
		);
	}

	/** A search containing an ampersand survives the next link and keeps the same result set. */
	public function testSearchValueWithAmpersandSurvivesPaginationLink() {
		kses_remove_filters();
		try {
			$first_id = $this->create_episode(
				'publish',
				0,
				array(
					'post_title'    => 'R&B Alpha',
					'post_date'     => '2020-01-01 00:00:00',
					'post_date_gmt' => '2020-01-01 00:00:00',
				)
			);
			$second_id = $this->create_episode(
				'publish',
				0,
				array(
					'post_title'    => 'R&B Beta',
					'post_date'     => '2021-01-01 00:00:00',
					'post_date_gmt' => '2021-01-01 00:00:00',
				)
			);
			$this->create_episode( 'publish', 0, array( 'post_title' => 'Different title' ) );
		} finally {
			kses_init();
		}

		$response = $this->with_fresh_rest_server(
			function () {
				$first_response = $this->rest_episode_request(
					array(
						'search'   => 'R&B',
						'orderby'  => 'title',
						'order'    => 'asc',
						'per_page' => 1,
						'page'     => 1,
					)
				);
				$next_url = $this->get_link_url( $first_response, 'next' );
				$this->assertNotEmpty( $next_url );
				$query = array();
				wp_parse_str( (string) wp_parse_url( html_entity_decode( $next_url ), PHP_URL_QUERY ), $query );
				$this->assertSame( 'R&B', $query['search'] );
				$next_response = rest_do_request( \WP_REST_Request::from_url( $next_url ) );

				return array( $first_response, $next_response );
			}
		);

		$this->assertSame( 200, $response[0]->get_status() );
		$this->assertSame( 200, $response[1]->get_status() );
		$this->assertSame( array( $first_id ), $this->response_ids( $response[0] ) );
		$this->assertSame( array( $second_id ), $this->response_ids( $response[1] ) );
	}


	/**
	 * Offset requests do not emit page links.
	 *
	 * @dataProvider offsetPaginationProvider
	 */
	public function testOffsetRequestsDoNotProvidePaginationLinks( $params ) {
		$this->create_episode( 'publish', 0 );
		$this->create_episode( 'publish', 0 );
		$this->create_episode( 'publish', 0 );

		$response = $this->with_fresh_rest_server(
			function () use ( $params ) {
				return $this->rest_episode_request( $params );
			}
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'Link', $response->get_headers() );
	}

	public function offsetPaginationProvider() {
		return array(
			'top-level offset' => array( array( 'offset' => 1, 'per_page' => 1, 'page' => 2 ) ),
			'zero offset'     => array( array( 'offset' => 0, 'per_page' => 1, 'page' => 2 ) ),
			'filter offset'   => array( array( 'filter' => array( 'offset' => 0 ), 'per_page' => 1, 'page' => 2 ) ),
		);
	}

	/**
	 * An offset after all matching episodes keeps their total.
	 *
	 * @dataProvider exhaustedOffsetProvider
	 */
	public function testExhaustedOffsetReportsMatchingEpisodeTotals( $params ) {
		$this->create_episode( 'publish', 0 );
		$this->create_episode( 'publish', 0 );

		$response = $this->with_fresh_rest_server(
			function () use ( $params ) {
				return $this->rest_episode_request( $params );
			}
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $this->response_ids( $response ) );
		$this->assertSame( 2, (int) $response->get_headers()['X-WP-Total'] );
		$this->assertSame( 2, (int) $response->get_headers()['X-WP-TotalPages'] );
	}

	/** Provides top-level and filter offsets after the matching episodes. */
	public function exhaustedOffsetProvider() {
		return array(
			'top-level offset' => array( array( 'offset' => 2, 'per_page' => 1 ) ),
			'filter offset'   => array( array( 'filter' => array( 'offset' => 2 ), 'per_page' => 1 ) ),
		);
	}

	/** An empty page 2 does not receive a previous-page link when the collection is empty. */
	public function testEmptyPageTwoDoesNotProvidePreviousLink() {
		$this->create_episode( 'publish', 0, array( 'post_title' => 'Existing episode' ) );

		$response = $this->with_fresh_rest_server(
			function () {
				return $this->rest_episode_request(
					array(
						'search'   => 'No matching episode',
						'per_page' => 1,
						'page'     => 2,
					)
				);
			}
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, (int) $response->get_headers()['X-WP-Total'] );
		$this->assertSame( 0, (int) $response->get_headers()['X-WP-TotalPages'] );
		$this->assertNull( $this->get_link_url( $response, 'prev' ) );
	}

	/**
	 * Filter and top-level orderby values produce their literal expected order.
	 *
	 * @dataProvider episodeOrderbyProvider
	 */
	public function testEpisodeOrderbyValuesProduceExpectedOrder( $use_filter, $orderby ) {
		$first_id = $this->create_episode(
			'publish',
			0,
			array(
				'post_name'     => 'zulu-episode',
				'post_date'     => '2022-01-01 00:00:00',
				'post_date_gmt' => '2022-01-01 00:00:00',
			)
		);
		$second_id = $this->create_episode(
			'publish',
			0,
			array(
				'post_name'     => 'alpha-episode',
				'post_date'     => '2020-01-01 00:00:00',
				'post_date_gmt' => '2020-01-01 00:00:00',
			)
		);
		$third_id = $this->create_episode(
			'publish',
			0,
			array(
				'post_name'     => 'mike-episode',
				'post_date'     => '2021-01-01 00:00:00',
				'post_date_gmt' => '2021-01-01 00:00:00',
			)
		);
		$include = array( $second_id, $first_id, $third_id );
		$expected = array(
			'id'      => array( $first_id, $second_id, $third_id ),
			'slug'    => array( $second_id, $third_id, $first_id ),
			'include' => $include,
		);
		$params = array( 'order' => 'asc', 'include' => $include );
		if ( $use_filter ) {
			$params['filter'] = array( 'orderby' => $orderby );
		} else {
			$params['orderby'] = $orderby;
		}

		$response = $this->with_fresh_rest_server(
			function () use ( $params ) {
				return $this->rest_episode_request( $params );
			}
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected[ $orderby ], $this->response_ids( $response ) );
	}

	public function episodeOrderbyProvider() {
		return array(
			'filter id'      => array( true, 'id' ),
			'filter slug'    => array( true, 'slug' ),
			'filter include' => array( true, 'include' ),
			'top-level id'   => array( false, 'id' ),
			'top-level slug' => array( false, 'slug' ),
			'top-level include' => array( false, 'include' ),
		);
	}

	/** A filter title order takes precedence over a different top-level orderby value. */
	public function testFilterTitleOrderTakesPrecedenceOverTopLevelIdOrder() {
		$first_id = $this->create_episode( 'publish', 0, array( 'post_title' => 'Zulu title' ) );
		$second_id = $this->create_episode( 'publish', 0, array( 'post_title' => 'Alpha title' ) );
		$third_id = $this->create_episode( 'publish', 0, array( 'post_title' => 'Middle title' ) );

		$response = $this->with_fresh_rest_server(
			function () {
				return $this->rest_episode_request(
					array(
						'orderby' => 'id',
						'order'   => 'asc',
						'filter'  => array(
							'orderby' => 'title',
							'order'   => 'asc',
						),
					)
				);
			}
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $second_id, $third_id, $first_id ), $this->response_ids( $response ) );
	}

	private function rest_episode_request( $params = array(), $headers = array(), $route = '/ssp/v1/episodes' ) {
		rest_get_server();
		$request = new \WP_REST_Request( 'GET', $route );
		$request->set_query_params( array_merge( array( 'per_page' => 10, 'page' => 1 ), $params ) );

		foreach ( $headers as $key => $value ) {
			$request->set_header( $key, $value );
		}

		return rest_do_request( $request );
	}

	private function with_fresh_rest_server( $callback ) {
		$had_server      = array_key_exists( 'wp_rest_server', $GLOBALS );
		$original_server = $had_server ? $GLOBALS['wp_rest_server'] : null;
		$GLOBALS['wp_rest_server'] = null;

		try {
			return call_user_func( $callback );
		} finally {
			if ( $had_server ) {
				$GLOBALS['wp_rest_server'] = $original_server;
			} else {
				unset( $GLOBALS['wp_rest_server'] );
			}
		}
	}

	private function get_link_url( $response, $relation ) {
		$headers = $response->get_headers();
		if ( ! isset( $headers['Link'] ) ) {
			return null;
		}

		$link_header = is_array( $headers['Link'] ) ? implode( ', ', $headers['Link'] ) : $headers['Link'];
		$pattern     = '/<([^>]+)>;\\s*rel="' . preg_quote( $relation, '/' ) . '"/';
		if ( ! preg_match( $pattern, $link_header, $matches ) ) {
			return null;
		}

		return html_entity_decode( $matches[1], ENT_QUOTES, 'UTF-8' );
	}


	private function response_ids( $response ) {
		return array_map( 'intval', wp_list_pluck( (array) $response->get_data(), 'id' ) );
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

	private function make_controller() {
		$episode_repo = ssp_episode_repository();

		return new Episodes_Rest_Controller( $episode_repo );
	}
}
