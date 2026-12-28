<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Presenters\Episode_List_Presenter;
use SeriouslySimplePodcasting\ShortCodes\Episode_List;
use SeriouslySimplePodcasting\ShortCodes\Podcast_Playlist;

require_once __DIR__ . '/_membership-testcase.php';

/** Every place that hands out audio follows the shared access check. */
class MembershipEpisodeAccessTest extends MembershipTestCase {
	private $member_episode;
	private $open_episode;
	private $checks = array();

	protected function setUp(): void {
		parent::setUp();
		$series = $this->create_series();
		$this->activate( 'pmpro', $series );
		$this->member_episode = $this->create_episode( 'member-episode', $series );
		$this->open_episode   = $this->create_episode( 'open-episode', $this->create_series() );
	}

	public function routes() {
		return array(
			'download' => array( '' ),
			'player'   => array( 'player' ),
		);
	}

	/** @dataProvider routes */
	public function test_file_routes_require_membership( $ref ) {
		$this->assertSame( 403, $this->request_file( $this->member_episode, $ref ) );
		$this->login( 'member' );
		$this->assertSame( $this->audio_url( 'member-episode' ), $this->request_file( $this->member_episode, $ref ) );
	}

	/** One check serves all fields of an item, but not a repeated request. */
	public function test_rest_items_check_access_once_and_afresh() {
		add_filter( 'ssp_can_access_episode', array( $this, 'record_check' ), 10, 2 );
		$request = new \WP_REST_Request( 'GET', '/wp/v2/' . SSP_CPT_PODCAST . '/' . $this->member_episode );

		$this->login( 'non-member' );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assert_no_audio( wp_json_encode( $response->get_data() ) );
		$this->assertSame( '', $response->get_data()['player_link'] );
		$this->assertSame( array( $this->member_episode ), $this->checks );

		// The content has a player of its own, so only the field shows what the repeated request decided.
		$this->set_levels( array( 2 ) );
		$this->assertNotSame( '', rest_do_request( $request )->get_data()['player_link'] );
	}

	/** The fields are read without finishing an item, so only the key separates the answers. */
	public function test_rest_access_is_not_shared_between_episodes_users_or_requests() {
		$request = new \WP_REST_Request();
		$this->login( 'non-member' );
		$this->assertNotSame( '', $this->player_link( $this->open_episode, $request ) );
		$this->assertSame( '', $this->player_link( $this->member_episode, $request ) );
		$this->login( 'member' );
		$this->assertNotSame( '', $this->player_link( $this->member_episode, $request ) );
		$this->set_levels( array() );
		$this->assertSame( '', $this->player_link( $this->member_episode, new \WP_REST_Request() ) );
	}

	public function record_check( $access, $episode ) {
		$this->checks[] = $episode->ID;
		return $access;
	}

	public function test_audio_player_route_requires_membership() {
		$request = new \WP_REST_Request( 'GET', '/ssp/v1/audio_player' );
		$request->set_query_params( array( 'ssp_podcast_id' => (string) $this->member_episode ) );
		$response = rest_do_request( $request );
		$this->assertSame( 401, $response->get_status() );
		$this->assert_no_audio( wp_json_encode( $response->get_data() ) );
		$this->login( 'member' );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
	}

	public function test_media_player() {
		$players = ssp_app()->players_controller;
		$this->assertSame( '', $players->load_media_player( $this->audio_url( 'member-episode' ), $this->member_episode, 'standard' ) );
		$this->assertStringContainsString( 'open-episode.mp3', $players->load_media_player( $this->audio_url( 'open-episode' ), $this->open_episode, 'standard' ) );
	}

	public function test_playlist() {
		$playlist = ( new Podcast_Playlist() )->shortcode(
			array(
				'episodes'     => $this->member_episode . ',' . $this->open_episode,
				'player_style' => 'compact',
			)
		);
		$this->assertStringContainsString( 'open-episode.mp3', $playlist );
		$this->assert_no_audio( $playlist );
	}

	public function test_episode_list() {
		$presenter = new Episode_List_Presenter( ssp_get_service( 'episode_repository' ), ssp_app()->players_controller, ssp_get_service( 'renderer' ) );
		$list      = ( new Episode_List( $presenter ) )->shortcode( array( 'display_player' => '1' ) );
		$this->assertStringContainsString( 'open-episode.mp3', $list );
		$this->assertStringNotContainsString( 'member-episode.mp3', $list );
	}

	private function player_link( $episode, $request ) {
		$item = array( 'id' => $episode, 'meta' => array( 'audio_file' => 'file' ) );
		return $this->app_property( 'rest_controller' )->get_rest_audio_player_link( $item, '', $request );
	}

	private function assert_no_audio( $output ) {
		$this->assertStringNotContainsString( 'member-episode.mp3', $output );
		$this->assertDoesNotMatchRegularExpression( '~(podcast_episode=|podcast-download\W+|podcast-player\W+)' . $this->member_episode . '\b~', $output );
	}
}
