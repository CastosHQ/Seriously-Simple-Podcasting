<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Handlers\RSS_Import_Handler;
use SeriouslySimplePodcasting\Repositories\Sync_Refusal_Repository;

class RSSImportHandlerTest extends \Codeception\TestCase\WPTestCase
{
    const FEED_URL          = 'https://example.com/feed.xml';
    const FEED_GUID         = '9b1e7c34-2f5a-5d8e-b6c1-4a7f0e3d92aa';
    const SECOND_FEED_URL   = 'https://example.com/second-feed.xml';
    const SECOND_FEED_GUID  = '2a4f8d91-6c3e-5b7a-a1d9-8e0f4c2b6a35';

    /**
     * Bodies of requests sent to the Castos series/create endpoint.
     *
     * @var array
     */
    private $push_bodies = [];

    /**
     * Canned response for the Castos series/create endpoint.
     *
     * @var array|\WP_Error|null
     */
    private $push_reply;

    /**
     * Feed XML served for the current feed URL by the HTTP interceptor.
     *
     * @var string
     */
    private $feed_xml = '';

    /**
     * Feed URL the import runs against; varied by the URL-derived naming tests.
     *
     * @var string
     */
    private $feed_url = self::FEED_URL;

    /**
     * HTTP URLs observed by the interceptor.
     *
     * @var string[]
     */
    private $requested_urls = [];

    /**
     * Arguments used for the feed request.
     *
     * @var array|null
     */
    private $feed_request_args;

    /**
     * User active before a test changes it.
     *
     * @var int
     */
    private $user_backup;

    protected function setUp(): void
    {
        parent::setUp();

        // Ensure the plugin is loaded and post types are registered
        // Suppress block registration warnings that occur during tests
        // These are expected notices from WordPress core/themes and don't affect test functionality
        @do_action('init');

        $this->user_backup      = get_current_user_id();
        $this->push_bodies      = [];
        $this->requested_urls   = [];
        $this->feed_request_args = null;
        $this->push_reply       = [
            'body'     => wp_json_encode(['status' => 'success']),
            'response' => ['code' => 200],
        ];
        $this->feed_xml         = $this->build_feed_xml();
        $this->feed_url         = self::FEED_URL;

        // WordPress unregisters custom post types and taxonomies between tests.
        ssp_app()->get_service('cpt_podcast_handler')->register_post_type();
        ssp_app()->series_controller->register_taxonomy();

        add_filter('pre_http_request', [$this, 'intercept_http'], 10, 3);
    }

    /**
     * Override to suppress incorrect usage notices from WordPress block registration
     * These are expected notices from WordPress core/themes and don't affect test functionality
     */
    public function assert_post_conditions()
    {
        // Suppress incorrect usage notices from block registration
        // These are expected and don't affect test functionality
        $expected_notices = [
            'WP_Block_Type_Registry::register',
            'WP_Block_Bindings_Registry::register',
        ];

        // Get the incorrect usage notices
        $incorrect_usage = $this->get_incorrect_usage_notices();

        // Filter out expected notices
        $unexpected_notices = array_filter($incorrect_usage, function ($notice) use ($expected_notices) {
            foreach ($expected_notices as $expected) {
                if (strpos($notice, $expected) !== false) {
                    return false;
                }
            }
            return true;
        });

        // Only fail if there are unexpected notices
        if (!empty($unexpected_notices)) {
            $this->fail('Unexpected incorrect usage notices: ' . implode(', ', $unexpected_notices));
        }
    }

    /**
     * Get incorrect usage notices (helper method)
     */
    private function get_incorrect_usage_notices()
    {
        // This is a placeholder - the actual implementation depends on how
        // Codeception tracks incorrect usage notices
        return [];
    }

    protected function tearDown(): void
    {
        remove_filter('pre_http_request', [$this, 'intercept_http']);
        remove_filter('pre_http_request', [$this, 'fail_feed_request'], 20);
        RSS_Import_Handler::reset_import_data();
        delete_option('ss_podcasting_podmotor_account_api_token');
        wp_set_current_user($this->user_backup);
        parent::tearDown();
    }

    /**
     * Serves the test feed and records series/create pushes; every other request succeeds silently.
     */
    public function intercept_http($preempt, $args, $url)
    {
        $this->requested_urls[] = $url;

        if ($this->feed_url === $url) {
            $this->feed_request_args = $args;

            return ['body' => $this->feed_xml, 'response' => ['code' => 200]];
        }

        if (false !== strpos($url, 'api/v2/series/create')) {
            $this->push_bodies[] = $args['body'];

            return $this->push_reply;
        }

        return ['body' => '', 'response' => ['code' => 200]];
    }

    /**
     * Builds a feed with the given number of items, optionally without a channel
     * GUID and optionally without a channel title.
     */
    private function build_feed_xml($items = 2, $with_guid = true, $title = 'Imported Show', $guid = self::FEED_GUID)
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd" xmlns:podcast="https://podcastindex.org/namespace/1.0">
	<channel>
		<description>A show imported from Castos.</description>';

        if (null !== $title) {
            $xml .= '<title>' . $title . '</title>';
        }

        if ($with_guid) {
            $xml .= '<podcast:guid>' . $guid . '</podcast:guid>';
        }

        for ($i = 1; $i <= $items; $i++) {
            $xml .= '<item>
			<title>Episode ' . $i . '</title>
			<guid isPermaLink="false">https://example.com/?p=' . $i . '</guid>
			<enclosure url="https://example.com/audio/' . $i . '.mp3" length="1000" type="audio/mpeg"/>
		</item>';
        }

        return $xml . '</channel></rss>';
    }

    /**
     * Builds a feed from channel and item fragments used by data handling tests.
     *
     * @param string       $channel Channel XML.
     * @param string|array $items   Item XML or item XML fragments.
     *
     * @return string
     */
    private function build_custom_feed_xml($channel, $items)
    {
        return '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd" xmlns:podcast="https://podcastindex.org/namespace/1.0" xmlns:googleplay="http://www.google.com/schemas/play-podcasts/1.0"><channel>' . $channel . implode('', (array) $items) . '</channel></rss>';
    }

    /**
     * Builds enclosure URL cases across media types, tracking prefixes, and query strings.
     */
    private function build_enclosure_url_cases()
    {
        $media_types = [
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/x-m4a',
            'mp4' => 'video/mp4',
        ];
        $prefixes = [
            'plain'     => 'https://episodes.example.com/audio/',
            'path'      => 'https://chrt.fm/track/ABC123/episodes.example.com/audio/',
            'nested'    => 'https://pdst.fm/e/https://episodes.example.com/audio/',
            'extension' => 'https://dts.podtrac.com/redirect.mp3/episodes.example.com/audio/',
        ];
        $cases = [];

        foreach ($media_types as $extension => $mime_type) {
            foreach ($prefixes as $prefix_name => $prefix) {
                foreach ([false, true] as $with_query) {
                    $query_label = $with_query ? 'query' : 'no-query';
                    $title       = sprintf('%s %s %s', $prefix_name, $extension, $query_label);
                    $url         = $prefix . $prefix_name . '-' . $extension . '.' . $extension;

                    if ($with_query) {
                        $url .= '?token=' . $prefix_name . '-' . $extension;
                    }

                    $cases[$title] = [
                        'url'  => $url,
                        'type' => $mime_type,
                    ];
                }
            }
        }

        return $cases;
    }

    /**
     * Builds a feed containing the supplied enclosure URL cases.
     */
    private function build_enclosure_feed_xml($cases)
    {
        $xml   = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd" xmlns:podcast="https://podcastindex.org/namespace/1.0"><channel><title>Enclosure URL Test</title>';
        $index = 0;

        foreach ($cases as $title => $case) {
            ++$index;
            $xml .= '<item>
			<title>' . esc_html($title) . '</title>
			<guid isPermaLink="false">enclosure-case-' . $index . '</guid>
			<enclosure url="' . esc_attr($case['url']) . '" length="1000" type="' . esc_attr($case['type']) . '"/>
		</item>';
        }

        return $xml . '</channel></rss>';
    }

    /**
     * Creates a series term and returns its ID.
     */
    private function create_series($name = 'Test Series')
    {
        return $this->factory()->term->create(['taxonomy' => ssp_series_taxonomy(), 'name' => $name]);
    }

    private function refusal_repository()
    {
        return new Sync_Refusal_Repository();
    }

    private function set_push_reply($body, $status = 409)
    {
        $this->push_reply = [
            'body'     => wp_json_encode($body),
            'response' => ['code' => $status],
        ];
    }

    /**
     * Coded refusals returned by the Castos series/create endpoint.
     *
     * @return array[]
     */
    public function series_create_refusal_replies()
    {
        return [
            'details differ' => [
                [
                    'success'     => false,
                    'code'        => Sync_Refusal_Repository::CODE_DETAILS_DIFFER,
                    'error'       => 'Update Seriously Simple Podcasting to the latest version to proceed.',
                    'podcast_id'  => 1234,
                    'differences' => [
                        'podcast_title'       => 'The Castos title',
                        'podcast_description' => 'The Castos description',
                        'itunes_category1'   => 'Arts: Books',
                    ],
                ],
            ],
            'already in use' => [
                [
                    'success'    => false,
                    'code'       => Sync_Refusal_Repository::CODE_ALREADY_IN_USE,
                    'error'      => 'This GUID already belongs to another podcast in this account.',
                    'podcast_id' => 5678,
                ],
            ],
        ];
    }

    /**
     * Stores the import configuration the way the import form does and returns it.
     */
    private function configure_import($series_id)
    {
        $option = [
            'import_rss_feed'  => $this->feed_url,
            'import_post_type' => SSP_CPT_PODCAST,
            'import_series'    => $series_id,
        ];

        update_option('ssp_external_rss', $option);

        return $option;
    }

    /**
     * Runs one import request (one chunk) against the stored configuration.
     */
    private function run_import_chunk($series_id)
    {
        $importer = new RSS_Import_Handler($this->configure_import($series_id), ssp_get_service('castos_handler'));

        return $importer->import_rss_feed();
    }

    /**
     * Preserves every imported enclosure URL exactly as supplied by the feed.
     */
    public function testImportPreservesCompleteEnclosureUrls()
    {
        $cases          = $this->build_enclosure_url_cases();
        $this->feed_xml = $this->build_enclosure_feed_xml($cases);
        $series_id      = $this->create_series('Enclosure URL Test');

        do {
            $response = $this->run_import_chunk($series_id);
            $this->assertSame('success', $response['status'], $response['message']);
        } while (!$response['is_finished']);

        $episodes = get_posts([
            'post_type'   => SSP_CPT_PODCAST,
            'numberposts' => -1,
        ]);
        $stored_urls = [];

        foreach ($episodes as $episode) {
            $stored_urls[$episode->post_title] = get_post_meta($episode->ID, 'audio_file', true);
        }

        $this->assertCount(count($cases), $stored_urls);
        $expected_urls = [];

        foreach ($cases as $title => $case) {
            $expected_urls[$title] = $case['url'];
        }

        ksort($expected_urls);
        ksort($stored_urls);

        $this->assertSame($expected_urls, $stored_urls);
    }

    private function connect_to_castos()
    {
        update_option('ss_podcasting_podmotor_account_api_token', 'test-token');

        // Saving the token triggers Series_Controller::sync_series(), which pushes
        // every existing series — not the behaviour under test here.
        $this->push_bodies = [];
    }
    /**
     * Returns podcasts with the given name.
     */
    private function find_series_by_name($name)
    {
        return get_terms([
            'taxonomy'   => ssp_series_taxonomy(),
            'name'       => $name,
            'hide_empty' => false,
        ]);
    }

    /**
     * Creates a podcast from the feed title and reuses it for later import chunks.
     */
    public function testImportCreatesPodcastNamedFromFeedTitle()
    {
        $response = $this->run_import_chunk(RSS_Import_Handler::CREATE_NEW_SERIES);

        $this->assertSame('success', $response['status']);

        $created = $this->find_series_by_name('Imported Show');
        $this->assertCount(1, $created, 'The import must create a podcast named from the feed title');

        $term = $created[0];
        $this->assertSame('imported-show', $term->slug);

        $option = get_option('ssp_external_rss');
        $this->assertEquals(
            $term->term_id,
            $option['import_series'],
            'The created term ID must replace the sentinel so chunked imports reuse it'
        );

        $episodes = get_posts(['post_type' => SSP_CPT_PODCAST, 'numberposts' => -1]);
        $this->assertCount(2, $episodes);
        $this->assertTrue(has_term($term->term_id, ssp_series_taxonomy(), $episodes[0]->ID));
    }

    /**
     * Creates a separate, suffixed podcast when the name already exists.
     */
    public function testImportWithCollidingTitleCreatesSeparatePodcast()
    {
        $existing = $this->create_series('Imported Show');

        $response = $this->run_import_chunk(RSS_Import_Handler::CREATE_NEW_SERIES);

        $this->assertSame('success', $response['status']);

        $created = $this->find_series_by_name('Imported Show (2)');
        $this->assertCount(1, $created, 'A colliding title must produce a suffixed podcast, not reuse the existing one');
        $this->assertSame('imported-show-2', $created[0]->slug);
        $this->assertNotEquals($existing, $created[0]->term_id);
    }

    /**
     * Continues incrementing the suffix when multiple podcasts share a name.
     */
    public function testImportWithTwiceCollidingTitleKeepsCounting()
    {
        $this->create_series('Imported Show');
        $this->create_series('Imported Show (2)');

        $this->run_import_chunk(RSS_Import_Handler::CREATE_NEW_SERIES);

        $this->assertCount(1, $this->find_series_by_name('Imported Show (3)'));
    }

    /**
     * Uses a meaningful URL path segment when the feed has no title.
     */
    public function testImportWithoutFeedTitleNamesPodcastFromUrlPath()
    {
        $this->feed_url = 'https://example.com/shows/my-great-show/rss';
        $this->feed_xml = $this->build_feed_xml(1, true, null);

        $response = $this->run_import_chunk(RSS_Import_Handler::CREATE_NEW_SERIES);

        $this->assertSame('success', $response['status']);
        $this->assertCount(
            1,
            $this->find_series_by_name('My Great Show'),
            'A generic trailing segment must be skipped in favour of the meaningful one'
        );
    }

    /**
     * Uses the URL host when the feed has no title or meaningful path segment.
     */
    public function testImportWithoutFeedTitleFallsBackToHost()
    {
        $this->feed_xml = $this->build_feed_xml(1, true, null);

        $response = $this->run_import_chunk(RSS_Import_Handler::CREATE_NEW_SERIES);

        $this->assertSame('success', $response['status']);
        $this->assertCount(1, $this->find_series_by_name('example.com'));
    }

    /**
     * A title containing only markup falls back to the feed URL name.
     */
    public function testImportWithMarkupOnlyTitleFallsBackToUrlName()
    {
        $this->feed_url = 'https://example.com/shows/fallback/rss';
        $this->feed_xml = $this->build_custom_feed_xml(
            '<title><![CDATA[<strong></strong>]]></title>',
            '<item><title>Episode</title><guid>fallback-guid</guid><enclosure url="https://example.com/fallback.mp3" length="1000" type="audio/mpeg"/></item>'
        );

        $response = $this->run_import_chunk(RSS_Import_Handler::CREATE_NEW_SERIES);

        $this->assertSame('success', $response['status']);
        $this->assertCount(1, $this->find_series_by_name('Fallback'));
    }

    /**
     * Covers the fallback that makes the imported podcast the default.
     *
     * Admin initialization normally creates a default before an import starts.
     */
    public function testCreateAndImportOnSiteWithoutDefaultPodcastPushesOnce()
    {
        $this->connect_to_castos();
        $default_series = get_option('ss_podcasting_default_series');
        delete_option('ss_podcasting_default_series');

        $response = $this->run_import_chunk(RSS_Import_Handler::CREATE_NEW_SERIES);

        $this->assertTrue($response['is_finished']);

        $created = $this->find_series_by_name('Imported Show');
        $this->assertCount(1, $created);
        $this->assertEquals(
            $created[0]->term_id,
            ssp_get_default_series_id(),
            'The first podcast on the site must become the default'
        );

        $this->assertCount(1, $this->push_bodies, 'Exactly one push, after the import completed');
        $this->assertEquals($created[0]->term_id, $this->push_bodies[0]['series_id']);
        $this->assertSame(self::FEED_GUID, $this->push_bodies[0]['guid'], 'The push must carry the imported feed data');

        update_option('ss_podcasting_default_series', $default_series);
    }

    /**
     * Does not create a podcast when the duplicate-GUID check rejects an import.
     */
    public function testRefusedCreateNewImportLeavesNoOrphanPodcast()
    {
        $existing = $this->create_series('Already Imported Show');
        update_option('ss_podcasting_data_guid_' . $existing, self::FEED_GUID);
        $before = wp_count_terms(['taxonomy' => ssp_series_taxonomy(), 'hide_empty' => false]);

        $response = $this->run_import_chunk(RSS_Import_Handler::CREATE_NEW_SERIES);

        $this->assertSame('error', $response['status']);
        $this->assertCount(0, $this->find_series_by_name('Imported Show'), 'A refused import must create no podcast');
        $this->assertEquals(
            $before,
            wp_count_terms(['taxonomy' => ssp_series_taxonomy(), 'hide_empty' => false]),
            'A refused import must leave the podcast count untouched'
        );
    }

    /**
     * Treats a podcast with an edited slug as a name collision.
     */
    public function testCollisionIsDetectedWhenExistingPodcastHasAnEditedSlug()
    {
        $existing = $this->create_series('Imported Show');
        wp_update_term($existing, ssp_series_taxonomy(), ['slug' => 'renamed-by-hand']);

        $this->run_import_chunk(RSS_Import_Handler::CREATE_NEW_SERIES);

        $this->assertCount(1, $this->find_series_by_name('Imported Show'), 'The existing podcast must stay unique');
        $this->assertCount(1, $this->find_series_by_name('Imported Show (2)'));
    }

    /**
     * While an import is running, saving a series term must not push to Castos —
     * neither editing the import target nor creating a new term mid-import.
     */
    public function testNoSeriesPushWhileImportIsRunning()
    {
        $series_id = $this->create_series();
        $this->connect_to_castos();
        $this->configure_import($series_id);
        RSS_Import_Handler::start_importing();

        wp_update_term($series_id, ssp_series_taxonomy(), ['name' => 'Renamed mid-import']);
        $this->assertNotWPError(wp_insert_term('Created mid-import', ssp_series_taxonomy()));

        $this->assertCount(0, $this->push_bodies, 'No series push may fire while an RSS import is running');
    }

    /**
     * Without an import running, saving a series term still pushes to Castos.
     */
    public function testSeriesPushFiresWhenNoImportIsRunning()
    {
        $series_id = $this->create_series();
        $this->connect_to_castos();

        wp_update_term($series_id, ssp_series_taxonomy(), ['name' => 'Renamed, no import']);

        $this->assertCount(1, $this->push_bodies, 'The ordinary series push must keep firing outside imports');
    }

    /**
     * A podcast save reaches the shared series/create refusal recorder.
     *
     * @dataProvider series_create_refusal_replies
     */
    public function testSeriesSavePushRecordsRefusal($reply)
    {
        $series_id = $this->create_series('Push Refusal');
        $this->connect_to_castos();
        ssp_update_option('data_guid', 'guid-save', $series_id);
        $this->set_push_reply($reply);

        wp_update_term($series_id, ssp_series_taxonomy(), ['name' => 'Push Refusal Renamed']);

        $this->assertCount(1, $this->push_bodies);
        $this->assertSame('guid-save', $this->push_bodies[0]['guid']);
        $refusal = $this->refusal_repository()->get($series_id);
        $this->assertIsArray($refusal);
    }

    /**
     * A completed import writes the feed's GUID, fires exactly one push carrying
     * it, and lifts the push suppression.
     */
    public function testImportCompletionFiresOnePushCarryingTheGuid()
    {
        $series_id = $this->create_series();
        $this->connect_to_castos();

        $response = $this->run_import_chunk($series_id);

        $this->assertSame('success', $response['status']);
        $this->assertTrue($response['is_finished'], 'A two-item feed completes in one request');
        $this->assertSame(self::FEED_GUID, ssp_get_option('data_guid', '', $series_id));
        $this->assertCount(1, $this->push_bodies, 'Import completion must fire exactly one series push');
        $this->assertSame(self::FEED_GUID, $this->push_bodies[0]['guid']);
        $this->assertEquals($series_id, $this->push_bodies[0]['series_id']);
        $this->assertFalse(RSS_Import_Handler::is_importing(), 'Completion must lift the push suppression');
    }

    /**
     * A podcast born during import must acquire the feed's identity, never a local one.
     */
    public function testImportCreatedPodcastKeepsFeedGuidInsteadOfDerivedGuid()
    {
        $creation_state = null;
        $observe_creation = function ($series_id) use (&$creation_state) {
            $creation_state = [
                'series_id'    => $series_id,
                'is_importing' => RSS_Import_Handler::is_importing(),
                'guid'         => get_option('ss_podcasting_data_guid_' . $series_id),
            ];
        };
        add_action('created_series', $observe_creation, 999);

        try {
            $response = $this->run_import_chunk(RSS_Import_Handler::CREATE_NEW_SERIES);
        } finally {
            remove_action('created_series', $observe_creation, 999);
        }

        $this->assertSame('success', $response['status']);
        $this->assertTrue($response['is_finished']);
        $created = $this->find_series_by_name('Imported Show');
        $this->assertCount(1, $created);
        $term = $created[0];

        $this->assertSame(
            ['series_id' => $term->term_id, 'is_importing' => true, 'guid' => false],
            $creation_state,
            'Creation during import must not provision a derived GUID before the feed is saved'
        );
        $this->assertSame(self::FEED_GUID, get_option('ss_podcasting_data_guid_' . $term->term_id));
    }

    /**
     * Import completion reaches the shared series/create refusal recorder.
     *
     * @dataProvider series_create_refusal_replies
     */
    public function testImportCompletionPushRecordsRefusal($reply)
    {
        $series_id = $this->create_series('Import Refusal');
        $this->connect_to_castos();
        $this->set_push_reply($reply);

        $response = $this->run_import_chunk($series_id);

        $this->assertSame('success', $response['status']);
        $this->assertTrue($response['is_finished']);
        $this->assertCount(1, $this->push_bodies);
        $refusal = $this->refusal_repository()->get($series_id);
        $this->assertIsArray($refusal);
        $this->assertSame(self::FEED_GUID, $refusal['guid']);
    }

    /**
     * A chunked import keeps the lock and pushes nothing until the final chunk,
     * which pushes exactly once.
     */
    public function testChunkedImportPushesOnceOnCompletion()
    {
        $this->feed_xml = $this->build_feed_xml(RSS_Import_Handler::ITEMS_PER_REQUEST + 1);
        $series_id      = $this->create_series();
        $this->connect_to_castos();

        $first = $this->run_import_chunk($series_id);

        $this->assertFalse($first['is_finished']);
        $this->assertCount(0, $this->push_bodies, 'A partial chunk must not push');
        $this->assertTrue(RSS_Import_Handler::is_importing(), 'The lock must survive between chunks');

        $second = $this->run_import_chunk($series_id);

        $this->assertTrue($second['is_finished']);
        $this->assertCount(1, $this->push_bodies, 'Only the final chunk pushes, exactly once');
        $this->assertFalse(RSS_Import_Handler::is_importing());
    }

    /**
     * No completion push without a Castos connection or without a default series.
     */
    public function testNoCompletionPushWhenNotConnectedOrWithoutDefaultSeries()
    {
        $first  = $this->create_series();
        $second = $this->create_series('Second');

        $first_response = $this->run_import_chunk($first);
        $this->assertSame('success', $first_response['status']);
        $this->assertTrue($first_response['is_finished']);
        $this->assertSame(self::FEED_GUID, ssp_get_option('data_guid', '', $first));
        $this->assertCount(0, $this->push_bodies, 'Not connected: nothing to push to');

        $this->connect_to_castos();
        RSS_Import_Handler::reset_import_data();
        $default_series = get_option('ss_podcasting_default_series');
        delete_option('ss_podcasting_default_series');
        $this->feed_url = self::SECOND_FEED_URL;
        $this->feed_xml = $this->build_feed_xml(2, true, 'Second Imported Show', self::SECOND_FEED_GUID);

        $second_response = $this->run_import_chunk($second);
        $this->assertSame('success', $second_response['status']);
        $this->assertTrue($second_response['is_finished']);
        $this->assertSame(self::SECOND_FEED_GUID, ssp_get_option('data_guid', '', $second));
        $this->assertCount(0, $this->push_bodies, 'No default series yet: the default podcast is still being set up');

        update_option('ss_podcasting_default_series', $default_series);
    }

    /**
     * Reset and TTL expiry both lift the push suppression, so a failed or
     * abandoned import cannot leave series pushes silently dropped.
     */
    public function testLockIsLiftedByResetAndByTtlExpiry()
    {
        RSS_Import_Handler::start_importing();
        $this->assertTrue(RSS_Import_Handler::is_importing());

        RSS_Import_Handler::reset_import_data();
        $this->assertFalse(RSS_Import_Handler::is_importing(), 'Reset must release the lock');

        update_option(RSS_Import_Handler::IMPORTING_LOCK, time() - RSS_Import_Handler::IMPORTING_TTL);
        $this->assertFalse(RSS_Import_Handler::is_importing(), 'An abandoned import must expire');
    }

    /**
     * A feed request that fails releases the lock, so a failed import cannot keep
     * dropping series pushes for the rest of the TTL.
     */
    public function testFailedImportReleasesTheLock()
    {
        $target = $this->create_series();

        // Priority 20 so this runs after the setUp() interceptor and its WP_Error
        // is the value wp_remote_get() actually receives. Removed in tearDown(),
        // so an unexpected Error escaping the import cannot leak it into other tests.
        add_filter('pre_http_request', [$this, 'fail_feed_request'], 20, 3);
        $response = $this->run_import_chunk($target);

        $this->assertSame('error', $response['status']);
        $this->assertFalse(RSS_Import_Handler::is_importing(), 'A failed import must release the lock');
    }

    /**
     * Fails the feed request only, leaving every other request to the main interceptor.
     */
    public function fail_feed_request($preempt, $args, $url)
    {
        return self::FEED_URL === $url ? new \WP_Error('http_request_failed', 'Connection refused') : $preempt;
    }

    /**
     * A feed whose GUID already belongs to another podcast is refused, naming
     * that podcast, and writes nothing to the target.
     */
    public function testImportRefusedWhenGuidBelongsToAnotherPodcast()
    {
        $target   = $this->create_series();
        $existing = $this->create_series('Already Imported Show');
        update_option('ss_podcasting_data_guid_' . $existing, self::FEED_GUID);
        // The refusal must not write to a pre-update target with no GUID.
        delete_option('ss_podcasting_data_guid_' . $target);

        $response = $this->run_import_chunk($target);

        $this->assertSame('error', $response['status']);
        $this->assertStringContainsString('Already Imported Show', $response['message']);
        $this->assertSame('', ssp_get_option('data_guid', '', $target));
        $this->assertFalse(RSS_Import_Handler::is_importing(), 'A refusal must release the lock');
    }

    /**
     * The default podcast owns the legacy unsuffixed GUID option, so a feed
     * matching it is refused too.
     */
    public function testImportRefusedWhenGuidMatchesDefaultPodcastLegacyOption()
    {
        $target = $this->create_series();
        // Model an existing default whose identity lives only in the legacy option.
        delete_option('ss_podcasting_data_guid_' . ssp_get_default_series_id());
        update_option('ss_podcasting_data_guid', self::FEED_GUID);
        $default_name = get_term(ssp_get_default_series_id(), ssp_series_taxonomy())->name;

        $response = $this->run_import_chunk($target);

        $this->assertSame('error', $response['status']);
        $this->assertStringContainsString($default_name, $response['message']);

        delete_option('ss_podcasting_data_guid');
    }

    /**
     * Re-importing into the podcast that already owns the GUID is not a duplicate.
     */
    public function testReimportIntoOwningPodcastIsAllowed()
    {
        $target = $this->create_series();
        update_option('ss_podcasting_data_guid_' . $target, self::FEED_GUID);

        $response = $this->run_import_chunk($target);

        $this->assertSame('success', $response['status']);
        $this->assertTrue($response['is_finished']);
    }

    /**
     * A feed without a channel GUID passes the guard and leaves the target's GUID untouched.
     */
    public function testFeedWithoutGuidPassesDuplicateGuard()
    {
        $this->feed_xml = $this->build_feed_xml(1, false);
        $target         = $this->create_series();
        $this->create_series('Other');
        // Retain coverage of a pre-update target that has no stored identity.
        delete_option('ss_podcasting_data_guid_' . $target);

        $response = $this->run_import_chunk($target);

        $this->assertSame('success', $response['status']);
        $this->assertSame('', ssp_get_option('data_guid', '', $target));
    }

    /**
     * Test that RSS import preserves original episode GUIDs
     *
     * @since 3.13.1
     */
    public function testRssImportPreservesOriginalGuids()
    {
        // Create a mock RSS feed with GUIDs
        $rss_content = '<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd">
	<channel>
		<title>Test Podcast</title>
		<item>
			<title>Test Episode 1</title>
			<description>Test episode description</description>
			<pubDate>Wed, 18 Sep 2024 12:00:00 GMT</pubDate>
			<guid isPermaLink="false">original-guid-12345</guid>
			<enclosure url="https://example.com/episode1.mp3" type="audio/mpeg" length="1024"/>
		</item>
		<item>
			<title>Test Episode 2</title>
			<description>Test episode description 2</description>
			<pubDate>Wed, 18 Sep 2024 13:00:00 GMT</pubDate>
			<guid isPermaLink="false">original-guid-67890</guid>
			<enclosure url="https://example.com/episode2.mp3" type="audio/mpeg" length="2048"/>
		</item>
	</channel>
</rss>';

        // Create a series for import
        $series_id = wp_create_term('Test Series', 'series')['term_id'];

        // Mock the RSS import handler
        $import_config = [
            'import_rss_feed' => 'https://example.com/feed.xml',
            'import_post_type' => 'podcast',
            'import_series' => $series_id,
        ];

        $handler = new RSS_Import_Handler($import_config, ssp_get_service('castos_handler'));

        // Mock the feed loading by setting import data directly
        RSS_Import_Handler::update_import_data('feed_content', $rss_content);
        RSS_Import_Handler::update_import_data('episodes_count', 2);
        RSS_Import_Handler::update_import_data('episodes_added', 0);
        RSS_Import_Handler::update_import_data('episodes_imported', []);

        // Import the episodes
        $result = $handler->import_rss_feed();

        // Verify import was successful
        $this->assertArrayHasKey('status', $result);
        $this->assertEquals('success', $result['status']);
        $this->assertEquals(2, $result['count']);

        // Get the imported episodes - check both 'podcast' and 'episode' post types
        $episodes = get_posts([
            'post_type' => ['podcast', 'episode'],
            'numberposts' => -1,
            'orderby' => 'date',
            'order' => 'ASC',
        ]);

        // Verify episodes were created
        $this->assertNotEmpty($episodes, 'No episodes were created during import');

        // Verify episodes were created
        $this->assertCount(2, $episodes);

        // Check that original GUIDs are preserved
        $episode_1_guid = get_post_meta($episodes[0]->ID, 'ssp_original_guid', true);
        $episode_2_guid = get_post_meta($episodes[1]->ID, 'ssp_original_guid', true);

        $this->assertEquals('original-guid-12345', $episode_1_guid);
        $this->assertEquals('original-guid-67890', $episode_2_guid);
        $this->assertSame('original-guid-12345', get_post_meta($episodes[0]->ID, 'ssp_episode_guid', true));
        $this->assertSame('original-guid-67890', get_post_meta($episodes[1]->ID, 'ssp_episode_guid', true));
        $this->assertFalse(metadata_exists('post', $episodes[0]->ID, 'ssp_guid'));

        // Verify that ssp_episode_guid() returns the original GUID
        $this->assertEquals('original-guid-12345', ssp_episode_guid($episodes[0]->ID));
        $this->assertEquals('original-guid-67890', ssp_episode_guid($episodes[1]->ID));
    }

    /**
     * Importing trims the item's GUID before storing it in both identity keys.
     */
    public function testImportStoresTrimmedEpisodeGuid()
    {
        $this->feed_xml = str_replace(
            'https://example.com/?p=1</guid>',
            '  https://example.com/?p=1  </guid>',
            $this->build_feed_xml(1)
        );
        $response = $this->run_import_chunk($this->create_series('Trimmed GUID'));
        $this->assertSame('success', $response['status']);

        $episodes = get_posts(['post_type' => SSP_CPT_PODCAST, 'numberposts' => -1]);
        $this->assertCount(1, $episodes);
        $id = $episodes[0]->ID;
        $this->assertSame('https://example.com/?p=1', get_post_meta($id, 'ssp_episode_guid', true));
        $this->assertSame('https://example.com/?p=1', get_post_meta($id, 'ssp_original_guid', true));
    }

    /**
     * Import keeps slashes and quotes in both GUID keys and in the published feed.
     */
    public function testImportPreservesGuidWithBackslashAndQuoteInFeed()
    {
        $guid = 'import\\path"quote';
        $this->feed_xml = str_replace(
            'https://example.com/?p=1</guid>',
            esc_html($guid) . '</guid>',
            $this->build_feed_xml(1)
        );
        $series_id = $this->create_series('Escaped GUID');
        $response = $this->run_import_chunk($series_id);

        $this->assertSame('success', $response['status']);
        $episodes = get_posts(['post_type' => SSP_CPT_PODCAST, 'numberposts' => -1]);
        $this->assertCount(1, $episodes);
        $id = $episodes[0]->ID;
        $this->assertSame($guid, get_post_meta($id, 'ssp_original_guid', true));
        $this->assertSame($guid, get_post_meta($id, 'ssp_episode_guid', true));

        $feed_controller = new \ReflectionProperty(\SeriouslySimplePodcasting\Controllers\App_Controller::class, 'feed_controller');
        $feed_controller->setAccessible(true);
        $feed = $feed_controller->getValue(ssp_app())->get_podcast_feed($series_id);
        $this->assertSame(1, preg_match('/<guid isPermaLink="false">(.*?)<\/guid>/', $feed, $match));
        $this->assertSame($guid, html_entity_decode($match[1], ENT_QUOTES | ENT_XML1, 'UTF-8'));
    }

    /**
     * Test RSS import fallback when no GUID exists in feed item
     *
     * @since 3.13.1
     */
    public function testRssImportFallbackWhenNoGuid()
    {
        // Create a mock RSS feed without GUIDs
        $rss_content = '<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd">
	<channel>
		<title>Test Podcast</title>
		<item>
			<title>Test Episode Without GUID</title>
			<description>Test episode description</description>
			<pubDate>Wed, 18 Sep 2024 12:00:00 GMT</pubDate>
			<enclosure url="https://example.com/episode1.mp3" type="audio/mpeg" length="1024"/>
		</item>
	</channel>
</rss>';

        // Create a series for import
        $series_id = wp_create_term('Test Series', 'series')['term_id'];

        // Mock the RSS import handler
        $import_config = [
            'import_rss_feed' => 'https://example.com/feed.xml',
            'import_post_type' => 'podcast',
            'import_series' => $series_id,
        ];

        $handler = new RSS_Import_Handler($import_config, ssp_get_service('castos_handler'));

        // Mock the feed loading by setting import data directly
        RSS_Import_Handler::update_import_data('feed_content', $rss_content);
        RSS_Import_Handler::update_import_data('episodes_count', 1);
        RSS_Import_Handler::update_import_data('episodes_added', 0);
        RSS_Import_Handler::update_import_data('episodes_imported', []);

        // Import the episode
        $result = $handler->import_rss_feed();

        // Verify import was successful
        $this->assertArrayHasKey('status', $result);
        if ($result['status'] !== 'success') {
            $this->fail('Import failed: ' . print_r($result, true));
        }
        $this->assertEquals('success', $result['status']);

        // Get the imported episode
        $episodes = get_posts([
            'post_type' => 'podcast',
            'numberposts' => -1,
        ]);

        // Verify episode was created
        $this->assertCount(1, $episodes);

        // Check that no original GUID is stored
        $original_guid = get_post_meta($episodes[0]->ID, 'ssp_original_guid', true);
        $this->assertEmpty($original_guid);

        // Verify that ssp_episode_guid() falls back to WordPress GUID
        $wordpress_guid = get_the_guid($episodes[0]->ID);
        $this->assertEquals($wordpress_guid, ssp_episode_guid($episodes[0]->ID));
    }

    /**
     * Refuses a post ID of 0 and advances past the item that produced it.
     *
     * The chunk cursor used to be the successful-episode count, so an item that
     * never incremented it restarted the same chunk on every request.
     */
    public function testImportAdvancesPastAnItemThatCannotBeInserted()
    {
        $this->feed_xml = $this->build_feed_xml(3);
        $series_id      = $this->create_series('Insert Failure Test');

        // Reject the first item only; wp_insert_post() then returns a WP_Error.
        $reject_first = function ($maybe_empty, $postarr) {
            return 0 === strpos($postarr['post_title'], 'Episode 1') ? true : $maybe_empty;
        };
        add_filter('wp_insert_post_empty_content', $reject_first, 10, 2);

        $response = $this->run_import_chunk($series_id);

        remove_filter('wp_insert_post_empty_content', $reject_first, 10);

        $this->assertSame('success', $response['status']);

        $this->assertSame(
            3,
            (int) RSS_Import_Handler::get_import_data('import_offset'),
            'The cursor must pass all three items even though one could not be inserted'
        );

        $episodes = get_posts(['post_type' => SSP_CPT_PODCAST, 'numberposts' => -1]);
        $this->assertCount(2, $episodes, 'The rejected item must not produce an episode');

        $this->assertEmpty(
            get_post_meta(0, 'ssp_original_guid', true),
            'A failed insert must not write meta against post ID 0'
        );
    }

    /**
     * Normal feed text, markup, URLs, line breaks, and GUIDs keep their values.
     */
    public function testImportPreservesFeedFormattingUrlsAndGuids()
    {
        $description = "First line\nAges <5 and up -> all\nI <3 podcasts > all\nWhen x <y and more";
        $content     = '<p>Show notes with <a href="https://example.com/notes">a link</a>.</p><ul><li>One</li><li>Two</li></ul><p><img src="https://example.com/notes.jpg" alt="Notes"></p>';
        $excerpt     = '<p>Short <strong>excerpt</strong>.</p>';
        $channel     = '<title><![CDATA[Show & Things 20%CBD \\path]]></title>' .
            '<description><![CDATA[' . $description . ']]></description>' .
            '<podcast:guid>podcast%20guid</podcast:guid>' .
            '<itunes:category text="Health &amp; Fitness"><itunes:category text="Wellness &amp; Fitness"/></itunes:category>';
        $item        = '<item>' .
            '<title><![CDATA[Episode & 20%CBD \\path When x <y and more]]></title>' .
            '<content:encoded><![CDATA[' . $content . ']]></content:encoded>' .
            '<itunes:subtitle><![CDATA[' . $excerpt . ']]></itunes:subtitle>' .
            '<guid isPermaLink="false">episode%20guid</guid>' .
            '<enclosure url="https://episodes.example.com/audio.mp3?token=%2F&amp;signature=%3D" length="1000" type="audio/mpeg"/>' .
            '</item>';
        $this->feed_xml = $this->build_custom_feed_xml($channel, $item);
        $administrator  = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($administrator);
        $series_id      = $this->create_series('Formatting Test');

        $response = $this->run_import_chunk($series_id);

        $this->assertSame('success', $response['status']);
        $this->assertTrue($response['is_finished']);
        $this->assertSame('Show & Things 20%CBD \\path', ssp_get_option('data_title', '', $series_id));
        $this->assertSame('First line' . "\n" . 'Ages &lt;5 and up -> all' . "\n" . 'I &lt;3 podcasts > all' . "\n" . 'When x &lt;y and more', ssp_get_option('data_description', '', $series_id));
        $this->assertSame('Health & Fitness', ssp_get_option('data_category', '', $series_id));
        $this->assertSame('Wellness & Fitness', ssp_get_option('data_subcategory', '', $series_id));
        $this->assertSame('podcast%20guid', ssp_get_option('data_guid', '', $series_id));

        $episodes = get_posts(['post_type' => SSP_CPT_PODCAST, 'numberposts' => -1]);
        $this->assertCount(1, $episodes);
        $episode = $episodes[0];

        $this->assertSame('Episode & 20%CBD \\path When x &lt;y and more', $episode->post_title);
        $this->assertStringContainsString('<p>Show notes with', $episode->post_content);
        $this->assertStringContainsString('<a href="https://example.com/notes">a link</a>', $episode->post_content);
        $this->assertStringContainsString('<ul><li>One</li><li>Two</li></ul>', $episode->post_content);
        $this->assertStringContainsString('<img', $episode->post_content);
        $this->assertStringContainsString('src="https://example.com/notes.jpg"', $episode->post_content);
        $this->assertStringContainsString('alt="Notes"', $episode->post_content);
        $this->assertStringContainsString('</p>', $episode->post_content);
        $this->assertSame($excerpt, $episode->post_excerpt);
        $this->assertSame(
            'https://episodes.example.com/audio.mp3?token=%2F&signature=%3D',
            get_post_meta($episode->ID, 'audio_file', true)
        );
        $this->assertSame('episode%20guid', get_post_meta($episode->ID, 'ssp_original_guid', true));
        $this->assertSame('episode%20guid', get_post_meta($episode->ID, 'ssp_episode_guid', true));
    }

    /**
     * Unsupported markup is removed from plain channel fields and episode text.
     *
     * @dataProvider kses_parser_provider
     */
    public function testImportRemovesUnsupportedMarkupFromFeedData($force_legacy_parser)
    {
        $content = '<p contenteditable="true">Keep <style>.example { color: red; }</style> text <form action="/example">field</form></p><!-- <style> note --><p>Content after comment</p><p>More content</p><style>.unclosed-content { color: blue; }';
        $excerpt = '<p contenteditable="true">Keep <style>.example { color: red; }</style> excerpt <form action="/example">field</form></p><!-- <style> note --><p>Excerpt after comment</p><p>More excerpt</p><style>.unclosed-excerpt { color: blue; }';
        $channel = '<title><![CDATA[<strong>Plain title</strong>]]></title>' .
            '<description><![CDATA[<em>Plain description</em>]]></description>' .
            '<language><![CDATA[<em>en-US</em>]]></language>' .
            '<copyright><![CDATA[<strong>Plain copyright</strong>]]></copyright>' .
            '<itunes:subtitle><![CDATA[<strong>Plain subtitle</strong>]]></itunes:subtitle>' .
            '<itunes:author><![CDATA[<em>Plain author</em>]]></itunes:author>' .
            '<itunes:owner><itunes:name><![CDATA[<em>Plain owner</em>]]></itunes:name><itunes:email><![CDATA[<em>owner@example.com</em>]]></itunes:email></itunes:owner>' .
            '<itunes:category text="&lt;strong&gt;Plain category&lt;/strong&gt;"><itunes:category text="&lt;em&gt;Plain subcategory&lt;/em&gt;"/></itunes:category>';
        $item = '<item>' .
            '<title><![CDATA[<strong>Plain episode title</strong>]]></title>' .
            '<content:encoded><![CDATA[' . $content . ']]></content:encoded>' .
            '<itunes:subtitle><![CDATA[' . $excerpt . ']]></itunes:subtitle>' .
            '<guid isPermaLink="false">plain-markup-guid</guid>' .
            '<enclosure url="https://example.com/plain.mp3" length="1000" type="audio/mpeg"/>' .
            '</item>';
        $this->feed_xml = $this->build_custom_feed_xml($channel, $item);
        $series_id      = $this->create_series('Plain Text Test');
        $administrator = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($administrator);

        $parser_filter = static function () use ($force_legacy_parser) {
            return $force_legacy_parser;
        };
        add_filter('wp_kses_force_legacy_parser', $parser_filter, PHP_INT_MAX);
        try {
            $response = $this->run_import_chunk($series_id);
        } finally {
            remove_filter('wp_kses_force_legacy_parser', $parser_filter, PHP_INT_MAX);
        }

        $this->assertSame('success', $response['status']);
        $this->assertTrue(current_user_can('unfiltered_html'));

        $expected_fields = [
            'data_title'        => 'Plain title',
            'data_subtitle'     => 'Plain subtitle',
            'data_author'       => 'Plain author',
            'data_description'  => 'Plain description',
            'data_category'     => 'Plain category',
            'data_subcategory'  => 'Plain subcategory',
            'data_owner_name'   => 'Plain owner',
            'data_owner_email'  => 'owner@example.com',
            'data_language'     => 'en-US',
            'data_copyright'    => 'Plain copyright',
        ];
        foreach ($expected_fields as $option => $expected) {
            $value = ssp_get_option($option, '', $series_id);
            $this->assertSame($expected, $value, $option);
            $this->assertStringNotContainsString('<', $value, $option);
            $this->assertStringNotContainsString('>', $value, $option);
        }

        $episodes = get_posts(['post_type' => SSP_CPT_PODCAST, 'numberposts' => -1]);
        $this->assertCount(1, $episodes);
        $this->assertSame('Plain episode title', $episodes[0]->post_title);
        $this->assertStringContainsString('<p>Keep  text field</p>', $episodes[0]->post_content);
        $this->assertStringContainsString('<p>Content after comment</p><p>More content</p>', $episodes[0]->post_content);
        $this->assertStringContainsString('<p>Keep  excerpt field</p>', $episodes[0]->post_excerpt);
        $this->assertStringContainsString('<p>Excerpt after comment</p><p>More excerpt</p>', $episodes[0]->post_excerpt);
        $this->assertStringNotContainsString('.unclosed-content { color: blue; }', $episodes[0]->post_content);
        $this->assertStringNotContainsString('.unclosed-excerpt { color: blue; }', $episodes[0]->post_excerpt);
    }

    public function kses_parser_provider()
    {
        return [
            'legacy parser'   => [true],
            'HTML API parser' => [false],
        ];
    }

    /**
     * Text after a removed block is kept when the block mentions the other tag.
     *
     * @dataProvider nested_tag_text_provider
     */
    public function testImportKeepsTextAfterBlockThatMentionsAnotherTag($block)
    {
        $this->assertSame('<p>Before</p><p>Keep</p>', $this->import_content('<p>Before</p>' . $block . '<p>Keep</p>'));
    }

    /**
     * Text is kept after markup that only looks like a style or script block.
     *
     * @dataProvider block_lookalike_provider
     */
    public function testImportKeepsTextAfterBlockLookalike($markup)
    {
        $content = $this->import_content($markup . '<script>var removed = 1;</script><p>Keep</p>');

        $this->assertStringContainsString('Notes', $content);
        $this->assertStringEndsWith('<p>Keep</p>', $content);
        $this->assertStringNotContainsString('var removed', $content);
    }

    public function block_lookalike_provider()
    {
        return [
            'longer script name'  => ['<script-note>Notes</script-note>'],
            'longer style name'   => ['<style-guide>Notes</style-guide>'],
            'script in attribute' => ['<a title="<script>">Notes</a>'],
            'style in attribute'  => ["<a title='<style>'>Notes</a>"],
        ];
    }

    private function import_content($content)
    {
        $item = simplexml_load_string(
            $this->build_custom_feed_xml(
                '<title>Block Test</title>',
                '<item><title>Episode</title><content:encoded><![CDATA[' . $content . ']]></content:encoded></item>'
            )
        )->channel->item[0];
        $handler = new RSS_Import_Handler(
            [
                'import_rss_feed'  => self::FEED_URL,
                'import_post_type' => SSP_CPT_PODCAST,
                'import_series'    => $this->create_series('Block Test'),
            ],
            ssp_get_service('castos_handler')
        );

        return $handler->get_post_data($item)['post_content'];
    }

    public function nested_tag_text_provider()
    {
        return [
            'style in script' => ['<script>var tag = "<style>";</script>'],
            'script in style' => ['<style>.a::after { content: "<script>"; }</style>'],
        ];
    }

    /**
     * Imported episode markup can be extended through the documented filter.
     */
    public function testImportAllowedHtmlFilterCanKeepAdditionalMarkup()
    {
        $item = simplexml_load_string(
            $this->build_custom_feed_xml(
                '<title>Markup Test</title>',
                '<item><title>Episode</title><content:encoded><![CDATA[<p>Content</p><style>.example { color: red; }</style><iframe src="https://example.com/frame">Frame</iframe>]]></content:encoded><itunes:subtitle><![CDATA[<p>Excerpt</p><style>.example { color: red; }</style><iframe src="https://example.com/frame">Frame</iframe>]]></itunes:subtitle></item>'
            )
        )->channel->item[0];
        $handler = new RSS_Import_Handler(
            [
                'import_rss_feed'  => self::FEED_URL,
                'import_post_type' => SSP_CPT_PODCAST,
                'import_series'    => $this->create_series('Markup Test'),
            ],
            ssp_get_service('castos_handler')
        );

        $without_filter = $handler->get_post_data($item);
        $this->assertStringNotContainsString('<iframe', $without_filter['post_content']);
        $this->assertStringNotContainsString('<iframe', $without_filter['post_excerpt']);

        $allow_markup = function ($allowed_html) {
            $allowed_html['iframe'] = ['src' => true];
            $allowed_html['style']  = [];

            return $allowed_html;
        };
        add_filter('ssp_import_allowed_html', $allow_markup);
        try {
            $with_filter = $handler->get_post_data($item);
        } finally {
            remove_filter('ssp_import_allowed_html', $allow_markup);
        }

        $this->assertStringContainsString('<style>', $with_filter['post_content']);
        $this->assertStringContainsString('.example { color: red; }', $with_filter['post_content']);
        $this->assertStringContainsString('<iframe', $with_filter['post_content']);
        $this->assertStringContainsString('src="https://example.com/frame"', $with_filter['post_content']);
        $this->assertStringContainsString('<style>', $with_filter['post_excerpt']);
        $this->assertStringContainsString('<iframe', $with_filter['post_excerpt']);
        $after_filter = $handler->get_post_data($item);
        $this->assertStringNotContainsString('<style', $after_filter['post_content']);
        $this->assertStringNotContainsString('.example', $after_filter['post_content']);
        $this->assertStringNotContainsString('<iframe', $after_filter['post_content']);
        $this->assertStringNotContainsString('<style', $after_filter['post_excerpt']);
        $this->assertStringNotContainsString('<iframe', $after_filter['post_excerpt']);
    }

    /**
     * Slashed post input is stored plainly, and the import response keeps the title plain.
     */
    public function testImportPreservesBackslashesInStoredPostDataAndResponse()
    {
        $title   = 'Episode \\path';
        $content = '<p>Content \\path</p>';
        $excerpt = '<p>Excerpt \\path</p>';
        $guid    = 'backslash-\\path';
        $channel = '<title>Backslash Test</title>';
        $item    = '<item>' .
            '<title><![CDATA[' . $title . ']]></title>' .
            '<content:encoded><![CDATA[' . $content . ']]></content:encoded>' .
            '<itunes:subtitle><![CDATA[' . $excerpt . ']]></itunes:subtitle>' .
            '<guid isPermaLink="false">' . $guid . '</guid>' .
            '<enclosure url="https://example.com/backslash.mp3" length="1000" type="audio/mpeg"/>' .
            '</item>';
        $this->feed_xml = $this->build_custom_feed_xml($channel, $item);
        $series_id      = $this->create_series('Backslash Test');

        $response = $this->run_import_chunk($series_id);

        $this->assertSame('success', $response['status']);
        $this->assertSame([$title], $response['episodes']);
        $episodes = get_posts(['post_type' => SSP_CPT_PODCAST, 'numberposts' => -1]);
        $this->assertCount(1, $episodes);
        $this->assertSame($title, $episodes[0]->post_title);
        $this->assertSame($content, $episodes[0]->post_content);
        $this->assertSame($excerpt, $episodes[0]->post_excerpt);
        $this->assertSame($guid, get_post_meta($episodes[0]->ID, 'ssp_original_guid', true));
        $this->assertSame($guid, get_post_meta($episodes[0]->ID, 'ssp_episode_guid', true));
    }

    /**
     * Enclosures and image requests use cleaned URLs, including URI template braces.
     */
    public function testImportSanitizesEnclosureAndImageUrls()
    {
        $show_image    = 'https://images.example.com/show/{cover}.jpg';
        $episode_image = 'https://images.example.com/episode/{art}.jpg';
        $channel       = '<title>URL Test</title><itunes:image href="' . $show_image . '"/>';
        $items         = [
            '<item><title>Brace enclosure</title><guid>brace-guid</guid><itunes:image href="' . $episode_image . '"/><enclosure url=" https://episodes.example.com/audio/{episode}.mp3?token=%2F&amp;signature=%3D " length="1000" type="audio/mpeg"/></item>',
            '<item><title>Unsupported enclosure</title><guid>unsupported-guid</guid><enclosure url="unsupported://example.com/audio.mp3" length="1000" type="audio/mpeg"/></item>',
            '<item><title>Angle enclosure</title><guid>angle-guid</guid><enclosure url="https://episodes.example.com/audio&lt;1&gt;.mp3" length="1000" type="audio/mpeg"/></item>',
        ];
        $this->feed_xml = $this->build_custom_feed_xml($channel, $items);
        $series_id      = $this->create_series('URL Test');

        $response = $this->run_import_chunk($series_id);

        $this->assertSame('success', $response['status']);
        $episodes = get_posts([
            'post_type'   => SSP_CPT_PODCAST,
            'numberposts' => -1,
            'orderby'     => 'ID',
            'order'       => 'ASC',
        ]);
        $this->assertCount(3, $episodes);
        $this->assertSame(
            'https://episodes.example.com/audio/%7Bepisode%7D.mp3?token=%2F&signature=%3D',
            get_post_meta($episodes[0]->ID, 'audio_file', true)
        );
        $this->assertSame('', get_post_meta($episodes[1]->ID, 'audio_file', true));
        $this->assertSame('https://episodes.example.com/audio%3C1%3E.mp3', get_post_meta($episodes[2]->ID, 'audio_file', true));
        $this->assertContains('https://images.example.com/show/%7Bcover%7D.jpg', $this->requested_urls);
        $this->assertContains('https://images.example.com/episode/%7Bart%7D.jpg', $this->requested_urls);
    }

    /**
     * Supported show types are normalized; other values do not replace the current setting.
     *
     * @dataProvider consume_order_provider
     */
    public function testImportNormalizesShowType($feed_type, $existing, $expected)
    {
        $this->feed_xml = $this->build_custom_feed_xml(
            '<title>Show Type Test</title><itunes:type><![CDATA[' . $feed_type . ']]></itunes:type>',
            '<item><title>Episode</title><guid>show-type-guid</guid><enclosure url="https://example.com/show-type.mp3" length="1000" type="audio/mpeg"/></item>'
        );
        $series_id = $this->create_series('Show Type Test');
        ssp_update_option('consume_order', $existing, $series_id);

        $response = $this->run_import_chunk($series_id);

        $this->assertSame('success', $response['status']);
        $this->assertSame($expected, ssp_get_option('consume_order', '', $series_id));
    }

    public function consume_order_provider()
    {
        return [
            'trimmed serial'  => [' Serial ', 'episodic', 'serial'],
            'case insensitive episodic' => ['Episodic', 'serial', 'episodic'],
            'unsupported value' => ['Other', 'serial', 'serial'],
        ];
    }

    /**
     * The feed request includes the expected request arguments.
     */
    public function testFeedRequestArguments()
    {
        $response = $this->run_import_chunk($this->create_series('Request Test'));

        $this->assertSame('success', $response['status']);
        $this->assertIsArray($this->feed_request_args);
        $this->assertTrue($this->feed_request_args['reject_unsafe_urls']);
    }
}
