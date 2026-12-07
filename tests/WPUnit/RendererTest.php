<?php

namespace Tests\WPUnit;

use SeriouslySimplePodcasting\Renderers\Renderer;

class RendererTest extends \Codeception\TestCase\WPTestCase
{
    /**
     * @var Renderer
     */
    protected $renderer;

    /**
     * @var string
     */
    protected $target_template;

    /**
     * @var string
     */
    protected $alternate_template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->renderer = new Renderer();
        $this->target_template = SSP_PLUGIN_PATH . 'templates/ssp-renderer-test-target.php';
        $this->alternate_template = SSP_PLUGIN_PATH . 'templates/ssp-renderer-test-alternate.php';

        file_put_contents(
            $this->target_template,
            <<<'PHP'
<?php
echo 'TARGET_TEMPLATE|' .
    'abs_path=' . $abs_path . '|' .
    'template_path=' . $template_path . '|' .
    'template_file=' . $template_file . '|' .
    'data=' . $data . '|' .
    'ext=' . $ext . '|' .
    'ordinary_data=' . $ordinary_data;
PHP
        );
        file_put_contents( $this->alternate_template, "<?php echo 'ALTERNATE_TEMPLATE';" );
    }

    protected function tearDown(): void
    {
        if ( file_exists( $this->target_template ) ) {
            unlink( $this->target_template );
        }

        if ( file_exists( $this->alternate_template ) ) {
            unlink( $this->alternate_template );
        }

        parent::tearDown();
    }

    /**
     * @covers \SeriouslySimplePodcasting\Renderers\Renderer::fetch()
     */
    public function testFetchPath()
    {
        // There are 4 possible path variants:
        // 1. Absolute path: /app/wp-content/plugins/seriously-simple-podcasting/templates/test.php
        // 2. Relative WP path: wp-content/plugins/seriously-simple-podcasting/templates/test.php
        // 3. Relative plugin path: templates/test.php
        // 4. Relative plugin path inside templates folder: test.php
        // And each of them can be with .php extension and without.
        $paths = [
            SSP_PLUGIN_PATH . 'templates/test',
            SSP_PLUGIN_PATH . 'templates/test.php',
            'wp-content/plugins/seriously-simple-podcasting/templates/test.php',
            'wp-content/plugins/seriously-simple-podcasting/templates/test',
            'templates/test.php',
            'templates/test',
            'test.php',
            'test',
        ];

        $template_path = SSP_PLUGIN_PATH . 'templates/test.php';

        file_put_contents($template_path, '<p>Test Variable: <?php echo $test_var ?></p>');

        foreach ($paths as $path) {
            $test_var = 'Some Value';
            $tmpl = $this->renderer->fetch($path, compact('test_var'));

            $this->assertEquals($tmpl, '<p>Test Variable: Some Value</p>');
        }

        unlink($template_path);
    }

    /**
     * @covers \SeriouslySimplePodcasting\Renderers\Renderer::fetch()
     */
    public function testFetchDataKeysCannotChangeIncludedTemplate()
    {
        foreach ( $this->renderer_variable_names() as $variable ) {
            $alternate_value = $this->alternate_template;
            $data            = $this->renderer_data( $variable, $alternate_value );
            $output          = $this->renderer->fetch( $this->target_template, $data );

            $this->assertIsolatedTemplateData( $output, $variable, $alternate_value );
        }
    }

    /**
     * @covers \SeriouslySimplePodcasting\Renderers\Renderer::render_deprecated()
     */
    public function testRenderDeprecatedDataKeysCannotChangeIncludedTemplate()
    {
        $target_template = basename( $this->target_template, '.php' );
        $alternate_template = basename( $this->alternate_template, '.php' );

        foreach ( $this->renderer_variable_names() as $variable ) {
            $alternate_value = 'template_path' === $variable ? $alternate_template : $this->alternate_template;
            $data            = $this->renderer_data( $variable, $alternate_value );
            $output          = $this->renderer->render_deprecated( $data, $target_template );

            $this->assertIsolatedTemplateData( $output, $variable, $alternate_value );
        }
    }

    /**
     * @return array
     */
    private function renderer_variable_names()
    {
        return array( 'abs_path', 'template_path', 'template_file', 'data', 'ext' );
    }

    /**
     * @param string $variable        Renderer variable name.
     * @param string $alternate_value Value that points to the alternate template.
     *
     * @return array
     */
    private function renderer_data( $variable, $alternate_value )
    {
        $data = array(
            'abs_path'      => 'ordinary-abs-path',
            'template_path' => 'ordinary-template-path',
            'template_file' => 'ordinary-template-file',
            'data'          => 'ordinary-data',
            'ext'           => 'ordinary-ext',
            'ordinary_data' => 'ordinary-data',
        );

        $data[ $variable ] = $alternate_value;

        return $data;
    }

    /**
     * @param string $output          Rendered template output.
     * @param string $variable        Renderer variable name.
     * @param string $alternate_value Value that points to the alternate template.
     */
    private function assertIsolatedTemplateData( $output, $variable, $alternate_value )
    {
        $message = sprintf( 'Renderer variable %s should remain template data.', $variable );

        $this->assertStringContainsString( 'TARGET_TEMPLATE', $output, $message );
        $this->assertStringNotContainsString( 'ALTERNATE_TEMPLATE', $output, $message );
        $this->assertStringContainsString( $variable . '=' . $alternate_value, $output, $message );
        $this->assertStringContainsString( 'ordinary_data=ordinary-data', $output, $message );
    }
}
