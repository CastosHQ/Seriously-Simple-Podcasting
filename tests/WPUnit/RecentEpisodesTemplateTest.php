<?php
/**
 * Tests for the Recent Episodes template.
 *
 * @package SeriouslySimplePodcasting
 */

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Renderers\Renderer;
use SeriouslySimplePodcasting\Traits\Elementor_Widget_Helper;

/**
 * Exposes the Elementor helper's template-data preparation without Elementor.
 */
class ElementorWidgetHelperTestDouble {

	use Elementor_Widget_Helper;

	/**
	 * @param array $settings Widget settings.
	 * @param array $episodes Episodes to render.
	 *
	 * @return array
	 */
	public function prepare_template_data( $settings, $episodes ) {
		return $this->prepare_recent_episodes_template_data( $settings, $episodes );
	}
}

/**
 * Checks how the Recent Episodes template prints its settings.
 */
class RecentEpisodesTemplateTest extends \Codeception\TestCase\WPTestCase {

	/**
	 * Template renderer.
	 *
	 * @var Renderer
	 */
	protected $renderer;

	/**
	 * Elementor widget helper test double.
	 *
	 * @var ElementorWidgetHelperTestDouble
	 */
	protected $widget_helper;

	/**
	 * Sets up the renderer.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->renderer      = new Renderer();
		$this->widget_helper = new ElementorWidgetHelperTestDouble();
	}

	/**
	 * Renders the recent episodes template.
	 *
	 * @param array $overrides Template variables to override.
	 *
	 * @return string
	 */
	private function render_template( $overrides = array() ) {
		$vars = array(
			'episodes'             => array(),
			'show_episode_image'   => false,
			'show_episode_title'   => false,
			'show_episode_excerpt' => false,
			'show_read_more'       => false,
			'show_date'            => false,
			'read_more_text'       => 'Listen',
			'date_source'          => 'published',
			'date_format'          => 'F j, Y',
			'episode_image_source' => 'featured_image',
			'columns'              => 3,
		);

		return $this->renderer->fetch( 'episodes/recent-episodes', array_merge( $vars, $overrides ) );
	}

	/**
	 * Creates a published episode post.
	 *
	 * @param string $date Post date.
	 *
	 * @return \WP_Post
	 */
	private function create_episode( $date = '2026-01-05 12:00:00' ) {
		$post_id = $this->factory()->post->create(
			array(
				'post_title'    => 'Recent Episode',
				'post_status'   => 'publish',
				'post_date'     => $date,
				'post_date_gmt' => $date,
			)
		);

		return get_post( $post_id );
	}

	/**
	 * Parses an HTML string into an XPath helper.
	 *
	 * @param string $html HTML markup.
	 *
	 * @return \DOMXPath
	 */
	private function xpath( $html ) {
		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="UTF-8">' . $html );
		libxml_clear_errors();

		return new \DOMXPath( $dom );
	}

	/**
	 * Escapes every letter so the string is used literally as a date format.
	 *
	 * @param string $text Text to print.
	 *
	 * @return string
	 */
	private function literal_date_format( $text ) {
		return preg_replace( '/([A-Za-z])/', '\\\\$1', $text );
	}

	/**
	 * Settings that the template does not read are excluded from template data.
	 */
	public function testTemplateDataExcludesSettingsTheTemplateDoesNotRead() {
		$settings                  = $this->template_settings();
		$settings['template_file'] = '/path/to/alternate-template.php';
		$settings['podcast_term']  = 42;
		$episodes                  = array( 'episode' );

		$template_data = $this->widget_helper->prepare_template_data( $settings, $episodes );

		$this->assertArrayNotHasKey( 'template_file', $template_data );
		$this->assertArrayNotHasKey( 'podcast_term', $template_data );
	}

	/**
	 * Allowed settings and queried episodes reach template data.
	 */
	public function testTemplateDataKeepsAllowedSettingsAndEpisodes() {
		$settings      = $this->template_settings();
		$episodes      = array( 'episode' );
		$template_data = $this->widget_helper->prepare_template_data( $settings, $episodes );

		foreach ( $settings as $key => $value ) {
			$this->assertArrayHasKey( $key, $template_data );
			$this->assertSame( $value, $template_data[ $key ] );
		}

		$this->assertSame( $episodes, $template_data['episodes'] );
	}

	/**
	 * The template-data filter receives all settings and can add or change template data.
	 */
	public function testTemplateDataFilterReceivesAllSettingsAndCanAddOrChangeTemplateData() {
		$settings                  = $this->template_settings();
		$settings['template_file'] = '/path/to/alternate-template.php';
		$settings['podcast_term']  = 42;
		$episodes                  = array( 'episode' );
		$received                  = null;
		$changed_columns           = 7;
		$changed_episodes          = array( 'callback episode' );
		$changed_template_file     = '/path/to/callback-template.php';
		$added_key                 = 'callback_added';
		$added_value               = 'added by callback';
		$filter                    = function ( $filter_data ) use ( &$received, $changed_columns, $changed_episodes, $changed_template_file, $added_key, $added_value ) {
			$received                    = $filter_data;
			$filter_data['columns']      = $changed_columns;
			$filter_data['episodes']     = $changed_episodes;
			$filter_data['template_file'] = $changed_template_file;
			$filter_data[ $added_key ]   = $added_value;

			return $filter_data;
		};

		add_filter( 'recent_episodes_template_data', $filter, 10, 1 );

		try {
			$template_data = $this->widget_helper->prepare_template_data( $settings, $episodes );
		} finally {
			remove_filter( 'recent_episodes_template_data', $filter, 10 );
		}

		$this->assertIsArray( $received );
		foreach ( $settings as $key => $value ) {
			$this->assertArrayHasKey( $key, $received );
			$this->assertSame( $value, $received[ $key ] );
		}
		$this->assertSame( $episodes, $received['episodes'] );
		$this->assertSame( $changed_columns, $template_data['columns'] );
		$this->assertSame( $changed_episodes, $template_data['episodes'] );
		$this->assertSame( $added_value, $template_data[ $added_key ] );
		$this->assertArrayNotHasKey( 'template_file', $template_data );
		$this->assertArrayNotHasKey( 'podcast_term', $template_data );
	}

	/**
	 * @return array
	 */
	private function template_settings() {
		return array(
			'columns'              => 4,
			'date_format'          => 'Y-m-d',
			'date_source'          => 'recorded',
			'episode_image_source' => 'player_image',
			'read_more_text'       => 'Read',
			'show_date'            => true,
			'show_episode_excerpt' => true,
			'show_episode_image'   => true,
			'show_episode_title'   => true,
			'show_read_more'       => true,
		);
	}

	/**
	 * The columns value is printed as a whole number.
	 */
	public function testColumnsValueIsNumeric() {
		$html = $this->render_template( array( 'columns' => '3 a' ) );

		$this->assertMatchesRegularExpression( '/--ssp-recent-episodes-columns:\s*3\s*\}/', $html );
		$this->assertStringNotContainsString( '3 a', $html );
	}

	/**
	 * The default columns value is printed unchanged.
	 */
	public function testColumnsKeepsDefaultValue() {
		$html = $this->render_template();

		$this->assertMatchesRegularExpression( '/:root\s*\{\s*--ssp-recent-episodes-columns:\s*3\s*\}/', $html );
	}

	/**
	 * The date is printed escaped as text.
	 */
	public function testDateEscapesValue() {
		$episode = $this->create_episode();
		$text    = '"<b>y</b>';
		$html    = $this->render_template(
			array(
				'episodes'    => array( $episode ),
				'show_date'   => true,
				'date_format' => $this->literal_date_format( $text ),
			)
		);

		$this->assertStringNotContainsString( '<b>y</b>', $html );

		$dates = $this->xpath( $html )->query( '//p[contains(@class, "ssp-recent-episode-post__date")]' );
		$this->assertSame( 1, $dates->length );
		$this->assertSame( $text, $dates->item( 0 )->textContent );
		$this->assertSame( 0, $dates->item( 0 )->getElementsByTagName( '*' )->length );
	}

	/**
	 * An ordinary date is printed unchanged.
	 */
	public function testDateKeepsOrdinaryValue() {
		$episode = $this->create_episode( '2026-01-05 12:00:00' );
		$html    = $this->render_template(
			array(
				'episodes'  => array( $episode ),
				'show_date' => true,
			)
		);

		$this->assertStringContainsString( '<p class="ssp-recent-episode-post__date">January 5, 2026</p>', $html );
	}

	/**
	 * The read-more text keeps only HTML allowed in post content.
	 */
	public function testReadMoreTextAllowsOnlyPostHtml() {
		$episode = $this->create_episode();
		$html    = $this->render_template(
			array(
				'episodes'       => array( $episode ),
				'show_read_more' => true,
				'read_more_text' => '<span contenteditable="true">Go</span><input type="text"><span>Listen</span>',
			)
		);

		$this->assertStringNotContainsString( 'contenteditable', $html );
		$this->assertStringNotContainsString( '<input', $html );
		$this->assertStringContainsString( '<span>Go</span><span>Listen</span>', $html );
	}

	/**
	 * Creates a podcast episode with a manual excerpt in the given series.
	 *
	 * @param int    $series_id Series term ID.
	 * @param string $excerpt   Manual excerpt.
	 *
	 * @return \WP_Post
	 */
	private function create_podcast_episode( $series_id, $excerpt ) {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'    => SSP_CPT_PODCAST,
				'post_status'  => 'publish',
				'post_excerpt' => $excerpt,
			)
		);
		wp_set_object_terms( $post_id, array( $series_id ), ssp_series_taxonomy() );

		return get_post( $post_id );
	}

	/**
	 * Registers the podcast post type and series taxonomy, and creates a public and a Private series.
	 *
	 * @return int[] Public and Private series IDs.
	 */
	private function create_public_and_private_series() {
		ssp_app()->get_service( 'cpt_podcast_handler' )->register_post_type();
		$property = new \ReflectionProperty( 'SeriouslySimplePodcasting\Controllers\App_Controller', 'series_controller' );
		$property->setAccessible( true );
		$property->getValue( ssp_app() )->register_taxonomy();

		$taxonomy   = ssp_series_taxonomy();
		$public_id  = $this->factory()->term->create( array( 'taxonomy' => $taxonomy, 'name' => 'Public show' ) );
		$private_id = $this->factory()->term->create( array( 'taxonomy' => $taxonomy, 'name' => 'Private show' ) );
		update_option( 'ss_podcasting_is_podcast_private_' . $private_id, 'yes' );

		return array( $public_id, $private_id );
	}

	/**
	 * A Private series episode's excerpt is replaced; a public one is unchanged.
	 */
	public function testExcerptIsReplacedForPrivateEpisodeAndKeptForPublicEpisode() {
		list( $public_id, $private_id ) = $this->create_public_and_private_series();
		wp_set_current_user( 0 );

		try {
			$private =$this->create_podcast_episode( $private_id, 'Secret excerpt' );
			$public  = $this->create_podcast_episode( $public_id, 'Public excerpt' );

			$html = $this->render_template(
				array(
					'episodes'             => array( $private, $public ),
					'show_episode_excerpt' => true,
				)
			);
		} finally {
			delete_option( 'ss_podcasting_is_podcast_private_' . $private_id );
		}

		$this->assertStringNotContainsString( 'Secret excerpt', $html );
		$this->assertStringContainsString( 'This content is Private. To access this podcast, contact the site owner.', $html );
		$this->assertStringContainsString( 'Public excerpt', $html );
	}

	/**
	 * An empty excerpt on a public episode prints an empty paragraph with no extra text.
	 */
	public function testEmptyExcerptOnPublicEpisodePrintsNothingExtra() {
		list( $public_id, $private_id ) = $this->create_public_and_private_series();

		try {
			$public = $this->create_podcast_episode( $public_id, '' );
			$html   = $this->render_template(
				array(
					'episodes'             => array( $public ),
					'show_episode_excerpt' => true,
				)
			);
		} finally {
			delete_option( 'ss_podcasting_is_podcast_private_' . $private_id );
		}

		$excerpts = $this->xpath( $html )->query( '//p[contains(@class, "ssp-recent-episode-post__excerpt")]' );
		$this->assertSame( 1, $excerpts->length );
		$this->assertSame( '', trim( $excerpts->item( 0 )->textContent ) );
		$this->assertStringNotContainsString( 'This content is Private', $html );
	}

	/**
	 * Ordinary read-more text is printed unchanged.
	 */
	public function testReadMoreTextKeepsOrdinaryValue() {
		$episode = $this->create_episode();
		$html    = $this->render_template(
			array(
				'episodes'       => array( $episode ),
				'show_read_more' => true,
				'read_more_text' => 'Listen →',
			)
		);

		$links = $this->xpath( $html )->query( '//a[contains(@class, "view-episode")]' );
		$this->assertSame( 1, $links->length );
		$this->assertSame( 'Listen →', $links->item( 0 )->textContent );
		$this->assertStringContainsString( 'class="view-episode">Listen →</a>', $html );
	}
}
