<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Handlers\Settings_Handler;
use SeriouslySimplePodcasting\Renderers\Settings_Renderer;

class ImportOutputTest extends \Codeception\TestCase\WPTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // WordPress unregisters custom post types and taxonomies between tests.
        ssp_app()->get_service('cpt_podcast_handler')->register_post_type();
        ssp_app()->series_controller->register_taxonomy();
    }

    /**
     * Stored feed details preserve allowed description markup and escape other values.
     */
    public function testPodcastFeedDetailsEscapesStoredValues()
    {
        $term_id = $this->factory()->term->create([
            'taxonomy' => ssp_series_taxonomy(),
            'name'     => 'Stored Show',
        ]);
        $values = [
            'data_title'       => '<strong>Stored title</strong>',
            'data_description' => '<p>Read <a href="https://example.com/details">details</a>.</p><style>.example { color: red; }</style><form action="/example">Field</form>',
            'data_copyright'   => '&#xA9; 2026 Example',
            'data_image'     => 'https://example.com/cover.jpg?format=image&size=large',
        ];
        foreach ($values as $option => $value) {
            ssp_update_option($option, $value, $term_id);
        }
        $settings_handler = new Settings_Handler();
        $term = get_term($term_id, ssp_series_taxonomy());
        $edit_feed_url = 'https://example.com/edit?tab=feed&series=stored';

        // The image validation result is cached so the stored URL is used.
        $image_cache_key = md5($values['data_image']);
        wp_cache_set($image_cache_key, true, 'valid');
        try {
            ob_start();
            include SSP_PLUGIN_PATH . 'templates/settings/podcast-feed-details.php';
            $html = ob_get_clean();
        } finally {
            wp_cache_delete($image_cache_key, 'valid');
        }

        $this->assertStringContainsString('&lt;strong&gt;Stored title&lt;/strong&gt;', $html);
        $this->assertStringNotContainsString('<strong>Stored title</strong>', $html);
        $this->assertStringContainsString('<p>Read <a href="https://example.com/details">details</a>.</p>', $html);
        $this->assertStringNotContainsString('<style', $html);
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringContainsString('cover.jpg?format=image&#038;size=large', $html);
        $this->assertStringNotContainsString('cover.jpg?format=image&size=large', $html);
        $this->assertStringContainsString('&#xA9; 2026 Example', $html);
    }

    /**
     * The podcast feed escapes a stored show type before writing XML.
     */
    public function testPodcastFeedEscapesShowTypeMarkup()
    {
        $feed = $this->render_podcast_feed('<strong>serial</strong>');

        $this->assertStringContainsString(
            '<itunes:type>&lt;strong&gt;serial&lt;/strong&gt;</itunes:type>',
            $feed
        );
    }

    /**
     * Textarea values are displayed as entered.
     */
    public function testTextareaDisplaysValuesAsEntered()
    {
        $field = [
            'id'          => 'stored_message',
            'type'        => 'textarea',
            'placeholder' => 'Message',
            'class'       => '',
        ];
        $html = Settings_Renderer::instance()->render_field(
            $field,
            '<p>Stored text</p>',
            'settings[stored_message]'
        );

        $this->assertStringContainsString('&lt;p&gt;Stored text&lt;/p&gt;', $html);
        $this->assertSame(1, substr_count($html, '</textarea>'));
    }

    /**
     * A stored entity remains stable through two display and validation rounds.
     */
    public function testMessageEntityRemainsStableAcrossTwoRounds()
    {
        $field = [
            'id'          => 'message',
            'type'        => 'textarea',
            'placeholder' => 'Message',
            'class'       => '',
        ];
        $settings_handler = new Settings_Handler();
        $value = 'Q &amp; A';

        for ($round = 0; $round < 2; $round++) {
            $html = Settings_Renderer::instance()->render_field($field, $value, 'settings[message]');

            $this->assertStringContainsString('>Q &amp; A</textarea>', $html);
            $this->assertStringNotContainsString('&amp;amp;', $html);
            $this->assertSame(1, preg_match('~<textarea\b[^>]*>(.*?)</textarea>~s', $html, $matches));
            $submitted = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $value = $settings_handler->validate_message($submitted);
        }

        $this->assertSame('Q &amp; A', $value);
    }

    private function render_podcast_feed($itunes_type)
    {
        $title            = 'Stored Show';
        $podcast_series   = 'stored-show';
        $description      = 'Stored description';
        $language         = 'en-US';
        $copyright        = '&#xA9; 2026 Example';
        $subtitle         = 'Stored subtitle';
        $author           = 'Stored author';
        $owner_name       = 'Owner';
        $owner_email      = 'owner@example.com';
        $itunes_explicit  = 'no';
        $complete         = '';
        $image            = '';
        $new_feed_url     = '';
        $turbo            = 'off';
        $googleplay_explicit = 'No';
        $exclude_series   = false;
        $locked           = 'no';
        $is_blocked       = false;
        $funding          = [];
        $podcast_value    = [];
        $guid             = '';
        $series_id        = 0;
        $pub_date_type    = 'latest';
        $feed_link        = 'https://example.com/feed.xml';
        $feed_controller  = null;
        $is_excerpt_mode  = false;
        $media_prefix     = '';
        $category1        = [];
        $category2        = [];
        $category3        = [];
        $qry              = new \WP_Query(['post__in' => [0]]);

        ob_start();
        include SSP_PLUGIN_PATH . 'templates/feed-podcast.php';

        return ob_get_clean();
    }
}
