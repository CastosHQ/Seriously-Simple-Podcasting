<?php

namespace Tests\WPUnit;

class AppControllerImportTest extends \Codeception\TestCase\WPTestCase {
	private $original_user_id;
	private $original_get;
	private $original_post;
	private $original_request;
	private $original_screen;
	private $original_external_rss;
	private $import_notice_added = false;

	protected function setUp(): void {
		parent::setUp();
		global $current_screen;
		$this->original_screen       = $current_screen;
		$this->original_user_id      = get_current_user_id();
		$this->original_get          = $_GET;
		$this->original_post         = $_POST;
		$this->original_request      = $_REQUEST;
		$this->original_external_rss = get_option( 'ssp_external_rss', null );
		$_GET                       = array();
		$_POST                      = array();
		$_REQUEST                   = array();
		$this->ensure_podcast_editor_role();
		update_option(
			'ssp_external_rss',
			array(
				'import_rss_feed'     => 'https://example.com/previous-feed.xml',
				'import_post_type'    => SSP_CPT_PODCAST,
				'import_series'       => 'previous-series',
				'import_podcast_data' => false,
			)
		);
	}

	protected function tearDown(): void {
		global $current_screen;
		if ( $this->import_notice_added ) {
			remove_action( 'admin_notices', array( ssp_app(), 'import_form_success' ) );
		}
		$current_screen = $this->original_screen;
		$_GET           = $this->original_get;
		$_POST          = $this->original_post;
		$_REQUEST       = $this->original_request;
		if ( null === $this->original_external_rss ) {
			delete_option( 'ssp_external_rss' );
		} else {
			update_option( 'ssp_external_rss', $this->original_external_rss );
		}
		wp_set_current_user( $this->original_user_id );
		parent::tearDown();
	}

	public function testImportSyncForPodcastEditors(): void {
		$this->set_podcast_editor_user();
		$this->assertFalse( current_user_can( 'manage_podcast' ) );
		$this->set_import_request(
			'Trigger sync',
			array(
				'ss_podcasting_podmotor_import' => 'on',
				'external_rss'                  => 'https://example.com/new-feed.xml',
			)
		);
		$requests    = 0;
		$http_filter = static function ( $preempt, $args, $url ) use ( &$requests ) {
			++$requests;

			return new \WP_Error( 'test_http_request' );
		};
		add_filter( 'pre_http_request', $http_filter, 10, 3 );
		try {
			ssp_app()->submit_import_form();
		} finally {
			remove_filter( 'pre_http_request', $http_filter, 10 );
		}

		$this->assertSame( 0, $requests );
	}

	public function testImportConfigurationForPodcastEditors(): void {
		$this->set_podcast_editor_user();
		$this->assertFalse( current_user_can( 'manage_podcast' ) );
		$this->set_import_request(
			'Begin Import Now',
			array(
				'external_rss'        => 'https://example.com/editor-feed.xml',
				'import_post_type'    => SSP_CPT_PODCAST,
				'import_series'       => 'editor-series',
				'import_podcast_data' => '1',
			)
		);

		ssp_app()->submit_import_form();

		$this->assertSame(
			array(
				'import_rss_feed'     => 'https://example.com/previous-feed.xml',
				'import_post_type'    => SSP_CPT_PODCAST,
				'import_series'       => 'previous-series',
				'import_podcast_data' => false,
			),
			get_option( 'ssp_external_rss' )
		);
	}

	public function testImportConfigurationForPodcastManagers(): void {
		$this->set_podcast_editor_user( true );
		$this->assertTrue( current_user_can( 'manage_podcast' ) );
		$this->import_notice_added = true;
		$this->set_import_request(
			'Begin Import Now',
			array(
				'external_rss'        => 'https://example.com/new-feed.xml',
				'import_post_type'    => SSP_CPT_PODCAST,
				'import_series'       => 'series-7',
				'import_podcast_data' => '1',
			)
		);

		ssp_app()->submit_import_form();

		$this->assertSame(
			array(
				'import_rss_feed'     => 'https://example.com/new-feed.xml',
				'import_post_type'    => SSP_CPT_PODCAST,
				'import_series'       => 'series-7',
				'import_podcast_data' => true,
			),
			get_option( 'ssp_external_rss' )
		);
	}

	private function set_import_request( $submit, $fields ): void {
		$_POST = array_merge(
			array(
				'action'   => 'post_import_form',
				'_wpnonce' => wp_create_nonce( 'ss_podcasting_import' ),
				'Submit'   => $submit,
			),
			$fields
		);
		$_REQUEST = $_POST;
	}

	private function set_podcast_editor_user( $can_manage = false ): void {
		$user = $this->factory()->user->create_and_get( array( 'role' => 'podcast_editor' ) );
		if ( $can_manage ) {
			$user->add_cap( 'manage_podcast' );
		}
		wp_set_current_user( $user->ID );
	}

	private function ensure_podcast_editor_role(): void {
		ssp_app()->get_service( 'roles_handler' )->add_podcast_editor_role();
	}
}
