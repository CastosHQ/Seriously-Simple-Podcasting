<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Controllers\App_Controller;

class EpisodeEmbedCodeTest extends \Codeception\TestCase\WPTestCase {
	protected function setUp(): void {
		parent::setUp();

		ssp_app()->get_service( 'cpt_podcast_handler' )->register_post_type();
		set_current_screen( 'post.php' );

		$reflection = new \ReflectionMethod( App_Controller::class, 'register_hooks_and_filters' );
		$reflection->setAccessible( true );
		$reflection->invoke( ssp_app() );
	}

	public function testEpisodeAndRegularPostEmbedCode(): void {
		$episode_id = self::factory()->post->create(
			array(
				'post_type'   => SSP_CPT_PODCAST,
				'post_status' => 'publish',
			)
		);
		$post_id    = self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
			)
		);

		$episode_embed = get_post_embed_html( 600, 400, $episode_id );
		$post_embed    = get_post_embed_html( 600, 400, $post_id );

		$this->assertStringContainsString( 'sandbox="allow-scripts allow-same-origin"', $episode_embed, 'episode embed' );
		$this->assertStringContainsString( 'sandbox="allow-scripts"', $post_embed, 'regular post embed' );
	}

	public function testConfiguredPostTypeEmbedCode(): void {
		$original_post_types = get_option( 'ss_podcasting_use_post_types', null );
		update_option( 'ss_podcasting_use_post_types', array( 'post' ) );

		try {
			$post_id = self::factory()->post->create(
				array(
					'post_type'   => 'post',
					'post_status' => 'publish',
				)
			);
			$post_embed = get_post_embed_html( 600, 400, $post_id );

			$this->assertStringContainsString( 'sandbox="allow-scripts allow-same-origin"', $post_embed, 'configured post type embed' );
		} finally {
			null === $original_post_types
				? delete_option( 'ss_podcasting_use_post_types' )
				: update_option( 'ss_podcasting_use_post_types', $original_post_types );
		}
	}
}
