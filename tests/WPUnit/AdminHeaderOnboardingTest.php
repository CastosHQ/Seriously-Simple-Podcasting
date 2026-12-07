<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Controllers\Admin_Controller;
use SeriouslySimplePodcasting\Handlers\Castos_Handler;
use SeriouslySimplePodcasting\Renderers\Renderer;

/**
 * Simulates the request input that PHP's filter_input() cannot read from $_GET in WPUnit.
 */
class AdminHeaderRequestController extends Admin_Controller
{
    protected function is_ssp_admin_page()
    {
        return isset($_GET['post_type']) && SSP_CPT_PODCAST === $_GET['post_type'];
    }
}

class AdminHeaderOnboardingTest extends \Codeception\TestCase\WPTestCase
{
    private $original_get;
    private $original_screen;
    private $controller;

    protected function setUp(): void
    {
        parent::setUp();
        global $current_screen;
        $this->original_get = $_GET;
        $this->original_screen = $current_screen ?? null;
    }

    protected function tearDown(): void
    {
        global $current_screen;
        if ($this->controller) {
            remove_action('in_admin_header', [$this->controller, 'render_ssp_info_section']);
            remove_action('current_screen', [$this->controller, 'disable_notices'], 99);
        }
        $_GET = $this->original_get;
        $current_screen = $this->original_screen;
        parent::tearDown();
    }

    public function wizardScreens()
    {
        return [
            'step 1 menu URL' => ['podcast_page_ssp-onboarding-1', true],
            'step 1 activation URL with post type' => ['admin_page_ssp-onboarding-1', true],
            'step 2' => ['admin_page_ssp-onboarding-2', true],
            'step 3' => ['admin_page_ssp-onboarding-3', true],
            'step 4' => ['admin_page_ssp-onboarding-4', true],
            'step 5' => ['admin_page_ssp-onboarding-5', true],
        ];
    }

    /**
     * @dataProvider wizardScreens
     */
    public function testWizardScreensDoNotRenderTheAdminHeader($screen, $has_post_type)
    {
        $_GET = $has_post_type ? ['post_type' => SSP_CPT_PODCAST] : [];
        set_current_screen($screen);

        $renderer = $this->createMock(Renderer::class);
        $renderer->expects($this->never())->method('render');
        $this->controller = new AdminHeaderRequestController($renderer, $this->createMock(Castos_Handler::class));

        $this->controller->render_ssp_info_section();
    }

    public function testRegularPodcastAdminScreenRendersTheAdminHeader()
    {
        $_GET = ['post_type' => SSP_CPT_PODCAST];
        set_current_screen('edit-podcast');

        $renderer = $this->createMock(Renderer::class);
        $renderer->expects($this->once())
            ->method('render')
            ->with('admin/ssp-info-section', $this->isType('array'));
        $this->controller = new AdminHeaderRequestController($renderer, $this->createMock(Castos_Handler::class));

        $this->controller->render_ssp_info_section();
    }
}
