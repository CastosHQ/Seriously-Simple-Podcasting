<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Controllers\Review_Controller;
use SeriouslySimplePodcasting\Renderers\Renderer;

class ReviewControllerTestDouble extends Review_Controller {
	protected function is_podcast_related_request() {
		return true;
	}
}

class ReviewControllerTest extends \Codeception\TestCase\WPTestCase {
	private $original_user_id;
	private $original_get;
	private $original_post;
	private $original_request;
	private $original_screen;
	private $original_review_status;

	protected function setUp(): void {
		parent::setUp();
		global $current_screen;
		$this->original_screen        = $current_screen;
		$this->original_user_id       = get_current_user_id();
		$this->original_get           = $_GET;
		$this->original_post          = $_POST;
		$this->original_request       = $_REQUEST;
		$this->original_review_status = get_option( 'ss_podcasting_review_status', null );
		$_GET                         = array();
		$_POST                        = array();
		$_REQUEST                     = array();
		ssp_app()->get_service( 'roles_handler' )->add_podcast_editor_role();
		ssp_app()->get_service( 'cpt_podcast_handler' )->register_post_type();
		set_current_screen( 'edit-' . SSP_CPT_PODCAST );
		ssp_update_option( Review_Controller::REVIEW_STATUS_OPTION, Review_Controller::STATUS_REVIEWED );
	}

	protected function tearDown(): void {
		global $current_screen;
		if ( null === $this->original_review_status ) {
			delete_option( 'ss_podcasting_review_status' );
		} else {
			update_option( 'ss_podcasting_review_status', $this->original_review_status );
		}
		$current_screen = $this->original_screen;
		$_GET           = $this->original_get;
		$_POST          = $this->original_post;
		$_REQUEST       = $this->original_request;
		wp_set_current_user( $this->original_user_id );
		parent::tearDown();
	}

	public function testReviewStatusForPodcastEditors(): void {
		$this->set_podcast_editor_user();
		$this->assertFalse( current_user_can( 'manage_podcast' ) );
		$this->set_review_request( Review_Controller::STATUS_DISMISS );
		$controller = $this->make_controller( true );

		$response = $this->capture_json_response( array( $controller, 'ssp_review_notice_status' ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( Review_Controller::STATUS_REVIEWED, ssp_get_option( Review_Controller::REVIEW_STATUS_OPTION ) );
	}

	public function testReviewNoticeActionsForPodcastManagers(): void {
		$this->set_podcast_editor_user( true );
		$this->assertTrue( current_user_can( 'manage_podcast' ) );
		$controller = $this->make_controller( true );

		$this->set_review_request( Review_Controller::STATUS_DISMISS );
		$response = $this->capture_json_response( array( $controller, 'ssp_review_notice_status' ) );
		$this->assertTrue( $response['success'] );
		$this->assertSame( Review_Controller::STATUS_DISMISS, ssp_get_option( Review_Controller::REVIEW_STATUS_OPTION ) );

		$this->set_review_request( Review_Controller::STATUS_LATER );
		$before   = time();
		$response = $this->capture_json_response( array( $controller, 'ssp_review_notice_status' ) );
		$status   = ssp_get_option( Review_Controller::REVIEW_STATUS_OPTION );
		$this->assertTrue( $response['success'] );
		$this->assertMatchesRegularExpression( '/^start_since_[0-9]+$/', $status );
		$scheduled = (int) substr( $status, strlen( 'start_since_' ) );
		$this->assertGreaterThanOrEqual( $before + Review_Controller::LATER_DELAY - 1, $scheduled );
		$this->assertLessThanOrEqual( time() + Review_Controller::LATER_DELAY + 1, $scheduled );
	}

	public function testReviewNoticeForPodcastEditors(): void {
		$this->set_podcast_editor_user();
		$this->assertFalse( current_user_can( 'manage_podcast' ) );
		$this->make_review_notice_ready();
		$controller = $this->make_controller();

		$this->assertSame( '', trim( $this->render_review_notice( $controller ) ) );
	}

	public function testReviewNoticeForPodcastManagers(): void {
		$this->set_podcast_editor_user( true );
		$this->assertTrue( current_user_can( 'manage_podcast' ) );
		$this->make_review_notice_ready();
		$controller = $this->make_controller();

		$this->assertStringContainsString( 'ssp-review-notice', $this->render_review_notice( $controller ) );
	}

	public function testReviewControllerRegistersReviewHooks(): void {
		$this->make_review_notice_ready();
		$ajax_controller   = $this->make_controller( true );
		$notice_controller = $this->make_controller();

		$this->assertSame( 10, has_action( 'wp_ajax_ssp_review_notice_status', array( $ajax_controller, 'ssp_review_notice_status' ) ) );
		$this->assertSame( 12, has_action( 'admin_notices', array( $notice_controller, 'display_review_notice' ) ) );
	}

	private function make_review_notice_ready(): void {
		ssp_update_option( Review_Controller::REVIEW_STATUS_OPTION, 'start_since_' . ( time() - 1 ) );
	}

	private function make_controller( $is_ajax = false ): Review_Controller {
		$doing_ajax_filter = static function () use ( $is_ajax ) {
			return $is_ajax;
		};
		add_filter( 'wp_doing_ajax', $doing_ajax_filter, PHP_INT_MAX );
		try {
			$controller = new ReviewControllerTestDouble( null, new Renderer() );
		} finally {
			remove_filter( 'wp_doing_ajax', $doing_ajax_filter, PHP_INT_MAX );
		}

		return $controller;
	}

	private function set_review_request( $status ): void {
		$_POST = array(
			'action' => 'ssp_review_notice_status',
			'status' => $status,
			'nonce'  => wp_create_nonce( 'ssp_review_notice_' . $status ),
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

	private function capture_json_response( callable $callback ): array {
		$die_filter = static function () {
			return static function () {
				throw new \Error( 'Ajax response complete' );
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die_filter );
		add_filter( 'wp_die_json_handler', $die_filter );
		ob_start();
		try {
			call_user_func( $callback );
			$this->fail( 'The AJAX handler should terminate after sending JSON.' );
		} catch ( \Error $error ) {
			$this->assertSame( 'Ajax response complete', $error->getMessage() );
		} finally {
			$output = ob_get_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $die_filter );
			remove_filter( 'wp_die_json_handler', $die_filter );
		}
		$response = json_decode( $output, true );
		$this->assertIsArray( $response, 'Expected a JSON response: ' . $output );

		return $response;
	}

	private function render_review_notice( Review_Controller $controller ): string {
		ob_start();
		try {
			$controller->display_review_notice();
			return ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}
}
