<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Controllers\Settings_Controller;

/**
 * Covers the Yoast description variables, llms.txt descriptions and Article schema text
 * of Private-series episodes (#903).
 *
 * Yoast SEO is not active in the WPUnit suite, so the tests run its filters the way
 * Yoast does: `wpseo_replacements` with the post object, `wpseo_llmstxt_link_description`
 * with the raw excerpt and post ID, `wpseo_schema_article` with the meta tags context.
 *
 * @covers \SeriouslySimplePodcasting\Controllers\Schema_Controller
 */
class YoastPrivateEpisodeDescriptionsTest extends \Codeception\TestCase\WPTestCase {

	const EXCERPT = 'Private manual excerpt';
	const CONTENT = 'Private show notes';

	/** @var int[] */
	private $private_series_ids = array();

	/** @var mixed */
	private $plain_private_backup;

	protected function setUp(): void {
		parent::setUp();

		$this->private_series_ids   = array();
		$this->plain_private_backup = get_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private', false );
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private', 'no' );
		wp_set_current_user( 0 );

		// WordPress unregisters custom post types and taxonomies between tests.
		ssp_app()->get_service( 'cpt_podcast_handler' )->register_post_type();
		$property = new \ReflectionProperty( 'SeriouslySimplePodcasting\\Controllers\\App_Controller', 'series_controller' );
		$property->setAccessible( true );
		$property->getValue( ssp_app() )->register_taxonomy();
	}

	protected function tearDown(): void {
		foreach ( $this->private_series_ids as $series_id ) {
			delete_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $series_id );
		}
		if ( false === $this->plain_private_backup ) {
			delete_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private' );
		} else {
			update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private', $this->plain_private_backup );
		}
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	public function testPrivateEpisodeVariablesAreEmptyForVisitors() {
		$episode_id = $this->createPrivateSeriesEpisode();

		$replacements = $this->applyReplacements( $episode_id );

		$this->assertSame( '', $replacements['%%excerpt%%'] );
		$this->assertSame( '', $replacements['%%excerpt_only%%'] );
		$this->assertSame( '', $replacements['%%post_content%%'] );
		$this->assertSame( 'Episode title', $replacements['%%title%%'], 'Titles stay visible.' );
	}

	public function testPrivateEpisodeVariablesAreKeptForUsersWhoCanEditIt() {
		$episode_id = $this->createPrivateSeriesEpisode();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( $this->replacements(), $this->applyReplacements( $episode_id ) );
	}

	public function testUppercasePrivateEpisodeVariablesAreEmptyForVisitors() {
		$episode_id   = $this->createPrivateSeriesEpisode();
		$replacements = array(
			'%%EXCERPT%%'      => self::EXCERPT,
			'%%Excerpt_Only%%' => self::EXCERPT,
			'%%POST_CONTENT%%' => self::CONTENT,
		);

		$replacements = apply_filters( 'wpseo_replacements', $replacements, (object) get_post( $episode_id )->to_array() );

		$this->assertSame( '', $replacements['%%EXCERPT%%'] );
		$this->assertSame( '', $replacements['%%Excerpt_Only%%'] );
		$this->assertSame( '', $replacements['%%POST_CONTENT%%'] );
	}

	public function testPrivateEpisodeVariablesAreEmptyForLoggedInUsersWhoCannotEditIt() {
		$episode_id = $this->createPrivateSeriesEpisode();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$replacements = $this->applyReplacements( $episode_id );

		$this->assertSame( '', $replacements['%%excerpt%%'] );
		$this->assertSame( '', $replacements['%%excerpt_only%%'] );
		$this->assertSame( '', $replacements['%%post_content%%'] );
	}

	public function testPublicEpisodeVariablesAreKept() {
		$episode_id = $this->createEpisode();

		$this->assertSame( $this->replacements(), $this->applyReplacements( $episode_id ) );
	}

	public function testLegacyEpisodeWithoutSeriesOfThePrivateDefaultPodcastIsHidden() {
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private', 'yes' );
		$episode_id = $this->createEpisode();
		// New episodes get the default series term; legacy ones have none.
		wp_set_object_terms( $episode_id, array(), ssp_series_taxonomy() );

		$replacements = $this->applyReplacements( $episode_id );

		$this->assertSame( '', $replacements['%%excerpt%%'] );
		$this->assertSame( '', $replacements['%%excerpt_only%%'] );
		$this->assertSame( '', $replacements['%%post_content%%'] );
		$this->assertSame( '', $this->applyLlmsTxtDescription( $episode_id ) );
	}

	public function testPostsAreNotTreatedAsEpisodesOfThePrivateDefaultPodcast() {
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private', 'yes' );
		$post_id = self::factory()->post->create( array( 'post_type' => 'page' ) );

		$this->assertSame( $this->replacements(), $this->applyReplacements( $post_id ) );
	}

	public function testPrivateEpisodeLlmsTxtDescriptionIsEmptyEvenForAdmins() {
		$episode_id = $this->createPrivateSeriesEpisode();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( '', $this->applyLlmsTxtDescription( $episode_id ) );
	}

	public function testPublicEpisodeLlmsTxtDescriptionIsKept() {
		$episode_id = $this->createEpisode();

		$this->assertSame( self::EXCERPT, $this->applyLlmsTxtDescription( $episode_id ) );
	}

	public function testPrivateEpisodeArticleSchemaTextIsEmptyEvenForAdmins() {
		$episode_id = $this->createPrivateSeriesEpisode();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$article = $this->applyArticleSchema( $episode_id );

		$this->assertSame( '', $article['description'] );
		$this->assertSame( '', $article['articleBody'] );
		$this->assertSame( 'Episode title', $article['headline'] );
	}

	public function testPublicEpisodeArticleSchemaIsKept() {
		$episode_id = $this->createEpisode();

		$this->assertSame( $this->article(), $this->applyArticleSchema( $episode_id ) );
	}

	public function testSchemaAggregatorRouteRunsAsAnonymousVisitor() {
		$episode_id = $this->createPrivateSeriesEpisode();
		$editor_id  = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );
		$seen = $this->dispatchRoute( 'yoast/v1', '/schema-aggregator/get-schema/podcast', $episode_id );

		$this->assertSame( 0, $seen['user_id'] );
		$this->assertSame( '', $seen['replacements']['%%excerpt%%'] );
		$this->assertSame( $editor_id, get_current_user_id(), 'The user is restored after the response.' );
	}

	public function testMixedCaseSchemaAggregatorPathRunsAsAnonymousVisitor() {
		$episode_id = $this->createPrivateSeriesEpisode();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$seen = $this->dispatchRoute( 'yoast/v1', '/schema-aggregator/get-schema/podcast', $episode_id, '/YOAST/v1/Schema-Aggregator/get-schema/podcast' );

		$this->assertSame( 0, $seen['user_id'] );
		$this->assertSame( '', $seen['replacements']['%%excerpt%%'] );
	}

	public function testNestedRestRequestDoesNotRestoreTheEditorEarly() {
		$episode_id = $this->createPrivateSeriesEpisode();
		$editor_id  = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );
		$seen = $this->dispatchRoute( 'yoast/v1', '/schema-aggregator/get-schema/podcast', $episode_id, null, true );

		$this->assertSame( 0, $seen['user_id'] );
		$this->assertSame( '', $seen['replacements']['%%excerpt%%'] );
		$this->assertSame( $editor_id, get_current_user_id(), 'The user is restored after the response.' );
	}

	public function testOtherRoutesKeepTheEditor() {
		$episode_id = $this->createPrivateSeriesEpisode();
		$editor_id  = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );
		$seen = $this->dispatchRoute( 'ssp-test/v1', '/schema', $episode_id );

		$this->assertSame( $editor_id, $seen['user_id'] );
		$this->assertSame( self::EXCERPT, $seen['replacements']['%%excerpt%%'] );
	}

	/**
	 * Registers a public route, dispatches a GET to it and returns what its callback saw.
	 *
	 * @param string      $route_namespace Route namespace.
	 * @param string      $route           Route, registered as given.
	 * @param int         $episode_id      Episode whose replacements the callback applies.
	 * @param string|null $request_path    Path to request; defaults to the registered route.
	 * @param bool        $nested          Whether the callback first makes a nested REST request.
	 */
	protected function dispatchRoute( $route_namespace, $route, $episode_id, $request_path = null, $nested = false ) {
		$test = $this;
		add_action(
			'rest_api_init',
			function () use ( $route_namespace, $route, $episode_id, $nested, $test ) {
				register_rest_route(
					'ssp-test/v1',
					'/nested',
					array(
						'methods'             => 'GET',
						'permission_callback' => '__return_true',
						'callback'            => '__return_true',
					)
				);
				register_rest_route(
					$route_namespace,
					$route,
					array(
						'methods'             => 'GET',
						'permission_callback' => '__return_true',
						'callback'            => function () use ( $episode_id, $nested, $test ) {
							if ( $nested ) {
								rest_do_request( new \WP_REST_Request( 'GET', '/ssp-test/v1/nested' ) );
							}

							return array(
								'user_id'      => get_current_user_id(),
								'replacements' => $test->applyReplacementsFor( $episode_id ),
							);
						},
					)
				);
			}
		);

		$GLOBALS['wp_rest_server'] = null;
		$response = rest_do_request( new \WP_REST_Request( 'GET', $request_path ? $request_path : '/' . $route_namespace . $route ) );
		$GLOBALS['wp_rest_server'] = null;

		return $response->get_data();
	}

	/**
	 * Public wrapper of applyReplacements() for route callbacks.
	 */
	public function applyReplacementsFor( $post_id ) {
		return $this->applyReplacements( $post_id );
	}

	/**
	 * Article schema data as Yoast generates it, before its aggregator fills the text fields.
	 */
	protected function article() {
		return array(
			'@type'    => 'Article',
			'headline' => 'Episode title',
		);
	}

	/**
	 * Runs the Yoast Article schema filter with a meta tags context for the post.
	 */
	protected function applyArticleSchema( $post_id ) {
		$context            = new \stdClass();
		$context->indexable = (object) array(
			'object_type' => 'post',
			'object_id'   => $post_id,
		);

		return apply_filters( 'wpseo_schema_article', $this->article(), $context );
	}

	/**
	 * Replacement values as Yoast computes them from the raw episode fields.
	 */
	protected function replacements() {
		return array(
			'%%title%%'        => 'Episode title',
			'%%excerpt%%'      => self::EXCERPT,
			'%%excerpt_only%%' => self::EXCERPT,
			'%%post_content%%' => self::CONTENT,
		);
	}

	/**
	 * Runs the Yoast replacements filter with the post object, as WPSEO_Replace_Vars does.
	 */
	protected function applyReplacements( $post_id ) {
		return apply_filters( 'wpseo_replacements', $this->replacements(), (object) get_post( $post_id )->to_array() );
	}

	/**
	 * Runs the Yoast llms.txt link description filter, as the content types collector does.
	 */
	protected function applyLlmsTxtDescription( $post_id ) {
		return apply_filters( 'wpseo_llmstxt_link_description', self::EXCERPT, (string) $post_id, SSP_CPT_PODCAST );
	}

	protected function createEpisode() {
		return self::factory()->post->create(
			array(
				'post_type'    => SSP_CPT_PODCAST,
				'post_title'   => 'Episode title',
				'post_excerpt' => self::EXCERPT,
				'post_content' => self::CONTENT,
			)
		);
	}

	protected function createPrivateSeriesEpisode() {
		$series_id  = self::factory()->term->create(
			array(
				'taxonomy' => ssp_series_taxonomy(),
				'name'     => 'Private Yoast series',
			)
		);
		$episode_id = $this->createEpisode();
		wp_set_object_terms( $episode_id, array( $series_id ), ssp_series_taxonomy() );
		update_option( Settings_Controller::SETTINGS_BASE . 'is_podcast_private_' . $series_id, 'yes' );
		$this->private_series_ids[] = $series_id;

		return $episode_id;
	}
}
