<?php
/**
 * Schema controller class file.
 *
 * @package Seriously Simple Podcasting
 */

namespace SeriouslySimplePodcasting\Controllers;

use SeriouslySimplePodcasting\Integrations\Yoast\Schema\PodcastEpisode;
use SeriouslySimplePodcasting\Integrations\Yoast\Schema\PodcastSeries;
use SeriouslySimplePodcasting\Repositories\Episode_Repository;
use Yoast\WP\SEO\Context\Meta_Tags_Context;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


/**
 * Schema controller
 *
 * @author      Serhiy Zakharchenko
 * @package     SeriouslySimplePodcasting/Controllers
 * @since       2.7.3
 */
class Schema_Controller {

	/**
	 * Yoast replacement variables that carry the episode excerpt or content.
	 *
	 * @since 3.18.0
	 *
	 * @var string[]
	 */
	const CONTENT_VARIABLES = array( '%%excerpt%%', '%%excerpt_only%%', '%%post_content%%' );

	/**
	 * Route prefix of Yoast's schema aggregation endpoint.
	 *
	 * @since 3.18.0
	 *
	 * @var string
	 */
	const SCHEMA_AGGREGATOR_ROUTE = '/yoast/v1/schema-aggregator/';

	/**
	 * Episode repository instance.
	 *
	 * @var Episode_Repository
	 */
	protected $episode_repository;

	/**
	 * ID of the user suspended while the schema aggregation endpoint runs.
	 *
	 * @since 3.18.0
	 *
	 * @var int|null
	 */
	protected $suspended_user_id;

	/**
	 * The schema aggregation request the user was suspended for.
	 *
	 * @since 3.18.0
	 *
	 * @var \WP_REST_Request|null
	 */
	protected $suspended_request;

	/**
	 * Constructor.
	 *
	 * @param Episode_Repository $episode_repository Episode repository instance.
	 */
	public function __construct( $episode_repository ) {
		$this->episode_repository = $episode_repository;

		add_filter( 'wpseo_schema_graph_pieces', array( $this, 'add_graph_pieces' ) );
		add_filter( 'wpseo_schema_webpage', array( $this, 'filter_webpage' ), 10, 2 );
		add_filter( 'wpseo_replacements', array( $this, 'hide_private_content_variables' ), 10, 2 );
		add_filter( 'wpseo_llmstxt_link_description', array( $this, 'hide_private_llms_txt_description' ), 10, 2 );
		add_filter( 'wpseo_schema_article', array( $this, 'hide_private_article_text' ), 10, 2 );
		add_filter( 'rest_dispatch_request', array( $this, 'serve_schema_aggregator_anonymously' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'restore_schema_aggregator_user' ), 10, 3 );
	}

	/**
	 * Adds pieces to the Yoast SEO graph
	 *
	 * @param array $data Graph pieces data.
	 *
	 * @return array
	 */
	public function add_graph_pieces( $data ) {
		$data[] = new PodcastEpisode( $this->episode_repository );
		$data[] = new PodcastSeries();

		return $data;
	}

	/**
	 * Changes the Yoast webpage output.
	 *
	 * @param array             $data    The Schema Organization data.
	 * @param Meta_Tags_Context $context Context value object.
	 *
	 * @return array $data The Schema Organization data.
	 */
	public function filter_webpage( $data, $context ) {
		$ssp_post_types = ssp_post_types( true );

		if ( is_singular( $ssp_post_types ) ) {
			$data['mainEntityOfPage'] = $context->canonical . '#/schema/podcast';
			$data['potentialAction']  = array(
				'@type'  => 'ListenAction',
				'target' => $context->canonical . '#podcast_player_' . get_the_ID(),
				'object' => array( '@id' => $context->canonical . '#/schema/podcast' ),
			);
		}

		return $data;
	}

	/**
	 * Empties the excerpt and content variables of a Private-series episode,
	 * except for users who can edit it, so meta and social descriptions don't reveal them.
	 *
	 * @since 3.18.0
	 *
	 * @param array        $replacements Replacement values keyed by variable.
	 * @param object|array $args         The post, term or other object the values come from.
	 *
	 * @return array
	 */
	public function hide_private_content_variables( $replacements, $args ) {
		$args    = (object) $args;
		$post_id = isset( $args->ID ) ? (int) $args->ID : 0;

		if ( ! is_array( $replacements ) || ! $this->is_private_episode( $post_id ) || current_user_can( 'edit_post', $post_id ) ) {
			return $replacements;
		}

		// Yoast matches variables case-insensitively but keeps their case in the keys.
		foreach ( array_keys( $replacements ) as $variable ) {
			if ( in_array( strtolower( $variable ), self::CONTENT_VARIABLES, true ) ) {
				$replacements[ $variable ] = '';
			}
		}

		return $replacements;
	}

	/**
	 * Empties the llms.txt description of a Private-series episode.
	 *
	 * Yoast also builds the file when an admin saves its settings, so nobody is exempt.
	 *
	 * @since 3.18.0
	 *
	 * @param string     $description Link description, the raw excerpt.
	 * @param int|string $post_id     Post ID.
	 *
	 * @return string
	 */
	public function hide_private_llms_txt_description( $description, $post_id ) {
		return $this->is_private_episode( (int) $post_id ) ? '' : $description;
	}

	/**
	 * Sets an empty description and body on the Article schema of a Private-series episode.
	 *
	 * Yoast's schema aggregation endpoint fills both from the raw excerpt and content
	 * only when they are missing, and caches its output for everyone, so nobody is exempt.
	 *
	 * @since 3.18.0
	 *
	 * @param array             $data    Article schema data.
	 * @param Meta_Tags_Context $context Context value object.
	 *
	 * @return array
	 */
	public function hide_private_article_text( $data, $context ) {
		$post_id = isset( $context->indexable->object_type, $context->indexable->object_id ) && 'post' === $context->indexable->object_type
			? (int) $context->indexable->object_id
			: 0;

		if ( ! is_array( $data ) || ! $this->is_private_episode( $post_id ) ) {
			return $data;
		}

		$data['description'] = '';
		$data['articleBody'] = '';

		return $data;
	}

	/**
	 * Builds Yoast's schema aggregation response as an anonymous visitor.
	 *
	 * Yoast caches that response for everyone, so a logged-in editor must not seed it
	 * with Private episode text. Runs after the route's permission check.
	 *
	 * @since 3.18.0
	 *
	 * @param mixed            $dispatch_result Dispatch result, null to let the route run.
	 * @param \WP_REST_Request $request         REST request.
	 * @param string           $route           Matched route pattern; lowercase, unlike the request path.
	 *
	 * @return mixed
	 */
	public function serve_schema_aggregator_anonymously( $dispatch_result, $request, $route ) {
		if ( null !== $dispatch_result || ! is_user_logged_in() || 0 !== strpos( $route, self::SCHEMA_AGGREGATOR_ROUTE ) ) {
			return $dispatch_result;
		}

		$this->suspended_user_id = get_current_user_id();
		$this->suspended_request = $request;
		wp_set_current_user( 0 );

		return $dispatch_result;
	}

	/**
	 * Restores the user suspended for the schema aggregation endpoint, once that
	 * request is done; nested REST requests leave the visitor anonymous.
	 *
	 * @since 3.18.0
	 *
	 * @param mixed            $response REST response.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  REST request.
	 *
	 * @return mixed
	 */
	public function restore_schema_aggregator_user( $response, $handler, $request ) {
		if ( null !== $this->suspended_request && $request === $this->suspended_request ) {
			wp_set_current_user( $this->suspended_user_id );
			$this->suspended_user_id = null;
			$this->suspended_request = null;
		}

		return $response;
	}

	/**
	 * Checks whether the post is an episode in a Private series.
	 *
	 * @since 3.18.0
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return bool
	 */
	protected function is_private_episode( $post_id ) {
		$post_type = $post_id ? get_post_type( $post_id ) : false;

		return $post_type && in_array( $post_type, ssp_post_types(), true ) && ssp_is_private_series_episode( $post_id );
	}
}
