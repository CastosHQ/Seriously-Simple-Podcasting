<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Controllers\Players_Controller;
use SeriouslySimplePodcasting\Handlers\Options_Handler;
use SeriouslySimplePodcasting\Renderers\Renderer;
use SeriouslySimplePodcasting\Repositories\Episode_Repository;
use SeriouslySimplePodcasting\ShortCodes\Podcast_Playlist;

class PlayersControllerTest extends \Codeception\TestCase\WPTestCase
{
    /**
     * @var Players_Controller
     */
    protected $players_controller;

    protected function setUp(): void
    {
        parent::setUp();

        ssp_app()->get_service( 'cpt_podcast_handler' )->register_post_type();
        ssp_app()->series_controller->register_taxonomy();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    /**
     * @covers Players_Controller::render_html_player() method returns the new html player code
     */
    public function testPlayerControllerHtmlPlayerMethod()
    {
        $renderer = new Renderer();
        $options_handler = new Options_Handler();
        $episode_repository = $this->episodeRepository();

        $this->players_controller = new Players_Controller($renderer, $options_handler, $episode_repository);
        $episode_id = $this->factory()->post->create([
            'title'       => 'My Custom Podcast',
            'post_status' => 'publish',
            'post_type'   => SSP_CPT_PODCAST,
        ]);
        $episode = get_post($episode_id);

        $html_player_content = $this->players_controller->render_html_player($episode->ID);

        // Empty, because the file is not assigned
        $this->assertEmpty($html_player_content);

        // Now, let's check that it's not empty for admin
        define('WP_ADMIN', true);
        $html_player_content = $this->players_controller->render_html_player($episode->ID);
        $this->assertNotEmpty($html_player_content);

        $permalink = get_post_permalink($episode_id);
        $site_url = site_url();

        $this->assertStringContainsString('Warning: the player will not be shown', $html_player_content);
        $this->assertStringNotContainsString('class="share-icon download"', $html_player_content);

        $player_parts = [
            'class="castos-player dark-mode',
            'role="region" aria-label="Podcast player"',
            '<div class="currently-playing">',
            sprintf('<div class="episode-title player__episode-title">%s</div>', $episode->post_title),
            '<div class="play-progress">',
            '<div class="play-pause-controls">',
            '<button title="Play" aria-label="Play Episode" aria-pressed="false" class="play-btn">',
            '<span class="screen-reader-text">Play Episode</span>',
            '<button title="Pause" aria-label="Pause Episode" aria-pressed="false" class="pause-btn hide">',
            '<span class="screen-reader-text">Pause Episode</span>',
            '/wp-content/plugins/seriously-simple-podcasting/assets/css/images/player/images/icon-loader.svg" alt="Loading" class="ssp-loader hide"/>',
            sprintf('<audio preload="none" class="clip clip-%s">', $episode_id),
            '<div class="ssp-progress" role="progressbar" title="Seek" aria-valuenow="0" aria-valuemin="0" aria-valuemax="',
            '<span class="progress__filled"></span>',

            '<div class="ssp-playback playback">',
            '<div class="playback__controls">',
            '<button class="player-btn player-btn__volume" title="Mute/Unmute" aria-label="Mute audio" aria-pressed="false">',

            '<button data-skip="-10" class="player-btn player-btn__rwd" title="Rewind 10 seconds" aria-label="Rewind 10 seconds">',
            '<button data-speed="1" class="player-btn player-btn__speed" title="Playback Speed" aria-label="Playback speed, currently 1x">1x</button>',
            '<button data-skip="30" class="player-btn player-btn__fwd" title="Fast Forward 30 seconds" aria-label="Fast forward 30 seconds">',
            '<div class="playback__timers">',
            '<time class="ssp-timer" aria-live="off">00:00</time>',
            '<time class="ssp-duration" datetime="PT0H0M0S"></time>',

            '<nav class="player-panels-nav">',
            sprintf('<button class="subscribe-btn" id="subscribe-btn-%s" title="Subscribe" aria-expanded="false">Subscribe</button>', $episode_id),
            sprintf('<button class="share-btn" id="share-btn-%s" title="Share" aria-expanded="false">Share</button>', $episode_id),
            sprintf('<div class="player-panels player-panels-%s">', $episode_id),
            sprintf('<div class="subscribe player-panel subscribe-%s">', $episode_id),
            sprintf('<button class="close-btn close-btn-%s" aria-label="Close">', $episode_id),

            '<div class="panel__inner">',
            '<div class="subscribe-icons">',

            '<div class="player-panel-row">',

            '<div class="player-panel-row" role="group" aria-label="RSS Feed URL">',

            'RSS Feed',
            sprintf('<input value="%s/?feed=podcast&amp;podcast_series=wordpress-test" class="input-rss input-rss-%s" title="RSS Feed URL" readonly />', $site_url, $episode_id),

            sprintf('<button class="copy-rss copy-rss-%s" title="Copy RSS Feed URL" aria-label="Copy RSS Feed URL"></button>', $episode_id),

            sprintf('<div class="share share-%s player-panel">', $episode_id),
            sprintf('<button class="close-btn close-btn-%s" aria-label="Close">', $episode_id),

            '<div class="player-panel-row">',

            'Share',
            '<div class="icons-holder">',
            sprintf(
                '<a href="https://www.facebook.com/sharer/sharer.php?u=%s&#038;t=%s"',
                rawurlencode( $permalink ),
                rawurlencode( $episode->post_title )
            ),
            'target="_blank" rel="noopener noreferrer" class="share-icon facebook" title="Share on Facebook" aria-label="Share on Facebook"',
            sprintf(
                '<a href="https://twitter.com/intent/tweet?text=%s&#038;url=%s"',
                rawurlencode( $episode->post_title ),
                rawurlencode( $permalink )
            ),
            'target="_blank" rel="noopener noreferrer" class="share-icon twitter" title="Share on Twitter" aria-label="Share on Twitter">',
            '<div class="title">',
            'Link',
            sprintf('<input value="%s" class="input-link input-link-%d" title="Episode URL" readonly />', esc_url( $permalink ), $episode_id),
            sprintf('<button class="copy-link copy-link-%s" title="Copy Episode URL" aria-label="Copy Episode URL"></button>', $episode_id),
            '<div class="player-panel-row">',
            'Embed',
            sprintf('class="input-embed input-embed-%s" readonly>', $episode_id),
            sprintf('<button class="copy-embed copy-embed-%s" title="Copy Embed Code" aria-label="Copy Embed Code"></button>', $episode_id),
        ];

        foreach ($player_parts as $player_part) {
            $this->assertStringContainsString($player_part, $html_player_content);
        }
    }

    /**
     * A playlist uses the permalink of the post showing it, even when the request path contains shortcode syntax characters.
     *
     * @covers \SeriouslySimplePodcasting\ShortCodes\Podcast_Playlist::shortcode()
     * @covers \SeriouslySimplePodcasting\Controllers\Players_Controller::render_playlist_player()
     */
    public function testPlaylistShareLinksUseShowingPostPermalinkOnBracketedRequestPath()
    {
        $title      = 'Episode & "Share"';
        $episode_id = $this->createPlaylistEpisode( $title );
        $this->assertSame( 'Episode &amp; "Share"', get_post( $episode_id )->post_title );

        $rendered_playlist = $this->renderPlaylistWithBracketedRequestPath( $episode_id );
        $html              = $rendered_playlist['html'];
        $permalink         = $rendered_playlist['permalink'];

        $facebook_href = sprintf(
            '<a href="%s"',
            esc_url(
                'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode( $permalink ) .
                '&t=' . rawurlencode( $title )
            )
        );
        $twitter_href = sprintf(
            '<a href="%s"',
            esc_url(
                'https://twitter.com/intent/tweet?text=' . rawurlencode( $title ) .
                '&url=' . rawurlencode( $permalink )
            )
        );
        $copy_link = sprintf(
            '<input value="%s" class="input-link input-link-%d"',
            esc_url( $permalink ),
            $episode_id
        );

        $this->assertStringNotContainsString( '[share]', $html );
        $this->assertStringNotContainsString( rawurlencode( '[share]' ), $html );
        $this->assertStringContainsString( $facebook_href, $html );
        $this->assertStringContainsString( $twitter_href, $html );
        $this->assertStringContainsString( $copy_link, $html );
    }

    /**
     * Decodes HTML entities in playlist share titles before URL encoding.
     *
     * @covers \SeriouslySimplePodcasting\ShortCodes\Podcast_Playlist::shortcode()
     * @covers \SeriouslySimplePodcasting\Controllers\Players_Controller::render_playlist_player()
     */
    public function testPlaylistShareLinksDecodeApostropheEntityInTitle()
    {
        $title       = 'Episode &apos;Share&apos;';
        $share_title = "Episode 'Share'";
        $episode_id  = $this->createPlaylistEpisode( $title );
        $this->assertSame( 'Episode &apos;Share&apos;', get_post( $episode_id )->post_title );

        $rendered_playlist = $this->renderPlaylistWithBracketedRequestPath( $episode_id );
        $html              = $rendered_playlist['html'];
        $permalink         = $rendered_playlist['permalink'];

        $facebook_href = sprintf(
            '<a href="%s"',
            esc_url(
                'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode( $permalink ) .
                '&t=' . rawurlencode( $share_title )
            )
        );
        $twitter_href = sprintf(
            '<a href="%s"',
            esc_url(
                'https://twitter.com/intent/tweet?text=' . rawurlencode( $share_title ) .
                '&url=' . rawurlencode( $permalink )
            )
        );

        $this->assertStringContainsString( $facebook_href, $html );
        $this->assertStringContainsString( $twitter_href, $html );
    }

    /**
     * Creates an episode for a playlist share-link test.
     *
     * @param string $title Episode title.
     *
     * @return int Episode ID.
     */
    protected function createPlaylistEpisode( $title )
    {
        $episode_id = $this->factory()->post->create(
            array(
                'post_type'   => SSP_CPT_PODCAST,
                'post_status' => 'publish',
                'post_title'  => $title,
            )
        );
        update_post_meta( $episode_id, 'audio_file', 'https://example.com/episode.mp3' );

        return $episode_id;
    }

    /**
     * Renders a playlist while the showing post has a bracketed request path.
     *
     * @param int $episode_id Episode ID.
     *
     * @return array Rendered HTML and showing-post permalink.
     */
    protected function renderPlaylistWithBracketedRequestPath( $episode_id )
    {
        if ( ! shortcode_exists( 'podcast_playlist' ) ) {
            add_shortcode( 'podcast_playlist', array( new Podcast_Playlist(), 'shortcode' ) );
        }

        $page_id = $this->factory()->post->create(
            array(
                'post_type'   => 'page',
                'post_status' => 'publish',
                'post_title'  => 'Playlist page',
            )
        );
        $page          = get_post( $page_id );
        $permalink     = get_permalink( $page_id );
        $path          = '/playlist/[share]';

        global $wp;

        $server_backup   = $_SERVER;
        $request_backup  = $wp->request;
        $had_global_post = array_key_exists( 'post', $GLOBALS );
        $previous_post   = $had_global_post ? $GLOBALS['post'] : null;

        try {
            $this->go_to( home_url( $path ) );
            // Set the parsed request explicitly so the test does not depend on the seed permalink structure.
            $wp->request      = trim( $path, '/' );
            $GLOBALS['post'] = $page;
            setup_postdata( $page );

            $html = do_shortcode( sprintf( '[podcast_playlist episodes="%d"]', $episode_id ) );
        } finally {
            $_SERVER    = $server_backup;
            $wp->request = $request_backup;
            wp_reset_postdata();
            if ( $had_global_post ) {
                $GLOBALS['post'] = $previous_post;
            } else {
                unset( $GLOBALS['post'] );
            }
        }

        return array(
            'html'      => $html,
            'permalink' => $permalink,
        );
    }

    /**
     * Renders the compact playlist player template for the given tracks.
     *
     * @param array $tracks Playlist tracks.
     *
     * @return string
     */
    protected function renderCompactPlaylist($tracks)
    {
        $renderer   = new Renderer();
        $safe_style = 'light';
        $safe_type  = 'audio';
        $width      = 640;
        $height     = 360;
        $class      = '';
        $data       = [
            'type'         => 'audio',
            'tracklist'    => true,
            'tracknumbers' => true,
            'images'       => true,
            'artists'      => false,
            'tracks'       => $tracks,
        ];

        return $renderer->fetch(
            'players/playlist-compact-player',
            compact('safe_style', 'safe_type', 'data', 'width', 'height', 'class')
        );
    }

    /**
     * Returns the markup inside the noscript element.
     *
     * @param string $html Player HTML.
     *
     * @return string
     */
    protected function noscriptMarkup($html)
    {
        $this->assertSame(1, preg_match('#<noscript>(.*?)</noscript>#s', $html, $matches));

        return $matches[1];
    }

    /**
     * A track URL containing quotes and markup stays plain text in the list.
     */
    public function testCompactPlaylistNoscriptEscapesTrackUrl()
    {
        $html = $this->renderCompactPlaylist([
            ['src' => 'https://example.com/a.mp3<b>y</b>'],
            ['src' => 'https://example.com/b.mp3" data-x="1'],
        ]);

        $noscript = $this->noscriptMarkup($html);

        $this->assertStringNotContainsString('<b>y</b>', $noscript);
        $this->assertStringNotContainsString('<b>', $noscript);
        $this->assertStringNotContainsString('" data-x=', $noscript);
        $this->assertStringNotContainsString('"', $noscript);
        $this->assertSame(2, preg_match_all('#<li>[^<>]*</li>#', $noscript));
    }

    /**
     * An ordinary track URL is listed unchanged, with the ampersand HTML-encoded.
     */
    public function testCompactPlaylistNoscriptKeepsOrdinaryTrackUrl()
    {
        $url  = 'https://example.com/audio/episode.mp3?a=1&b=2';
        $html = $this->renderCompactPlaylist([['src' => $url]]);

        $noscript = $this->noscriptMarkup($html);

        $this->assertStringContainsString('<li>https://example.com/audio/episode.mp3?a=1&amp;b=2</li>', $noscript);
        $this->assertSame(1, preg_match('#<li>(.*?)</li>#', $noscript, $matches));
        $this->assertSame($url, html_entity_decode($matches[1]));
    }

    /**
     * @return Episode_Repository
     */
    protected function episodeRepository()
    {
        return ssp_get_service('episode_repository');
    }
}

