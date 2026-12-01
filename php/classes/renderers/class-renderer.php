<?php
/**
 * Renderer class.
 *
 * @package SeriouslySimplePodcasting
 * @since 2.0.0
 */

namespace SeriouslySimplePodcasting\Renderers;

// Exit if accessed directly.
use SeriouslySimplePodcasting\Interfaces\Service;
use SeriouslySimplePodcasting\Traits\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renderer class for handling template rendering.
 *
 * @author Serhiy Zakharchenko
 * @package SeriouslySimplePodcasting
 * @since 2.0.0
 */
class Renderer implements Service {

	use Singleton;

	/**
	 * Path of the template currently being included.
	 *
	 * @since 3.18.0
	 *
	 * @var string|null
	 */
	private $template_file;

	/**
	 * Constructor.
	 *
	 * @todo Get rid of direct instance creating.
	 */
	public function __construct() {
		return $this;
	}

	/**
	 * Includes a template with the supplied data.
	 *
	 * The resolved path is stored on the renderer so extracted data cannot replace
	 * it.
	 *
	 * @since 3.18.0
	 *
	 * @param string $template_file Template file path.
	 * @param array  $data          Template data array.
	 *
	 * @return void
	 */
	private function include_template( $template_file, $data ) {
		$this->template_file = $template_file;

		try {
			extract( $data, EXTR_OVERWRITE );
			include $this->template_file;
		} finally {
			$this->template_file = null;
		}
	}

	/**
	 * Renderer function (old).
	 *
	 * @param array  $data          Template data array.
	 * @param string $template_path Template path.
	 *
	 * @return string
	 *
	 * @deprecated Changed the parameters order. Please use the new fetch() and render() functions.
	 * @todo Change all the places where it's used to the new fetch() function and remove it.
	 */
	public function render_deprecated( $data, $template_path ) {
		ob_start();

		$template_file = SSP_PLUGIN_PATH . 'templates/' . $template_path . '.php';
		$this->include_template( $template_file, $data );

		$template_content = ob_get_clean();

		$template_content = apply_filters( 'ssp_render_template', $template_content );

		return $template_content;
	}


	/**
	 * Prints the template.
	 *
	 * @param string $template_path Template path.
	 * @param array  $data          Template data array.
	 *
	 * @return void
	 */
	public function render( $template_path, $data = array() ) {
		$html = $this->fetch( $template_path, $data );

		echo $html;
	}

	/**
	 * Fetches the template string.
	 *
	 * There are 4 possible path variants:
	 * 1. Absolute path: /app/wp-content/plugins/seriously-simple-podcasting/templates/feed/feed-item.php
	 * 2. Relative WP path: wp-content/plugins/seriously-simple-podcasting/templates/feed/feed-item.php
	 * 3. Relative plugin path: templates/feed/feed-item.php
	 * 4. Relative plugin path inside templates folder: feed/feed-item.php
	 * And each path variant can be with and without .php extension.
	 *
	 * @param string $template_path Template path.
	 * @param array  $data          Template data array.
	 *
	 * @return string
	 */
	public function fetch( $template_path, $data = array() ) {
		$abs_path = '';

		// Check if there is extension in the end. If not, let's add it.
		$ext = pathinfo( $template_path, PATHINFO_EXTENSION );

		if ( ! $ext ) {
			$template_path .= '.php';
		}

		// Now try to search template in different locations
		if ( file_exists( SSP_PLUGIN_PATH . 'templates/' . $template_path ) ) {
			$abs_path = SSP_PLUGIN_PATH . 'templates/' . $template_path;
		}

		if ( ! $abs_path && file_exists( SSP_PLUGIN_PATH . $template_path ) ) {
			$abs_path = SSP_PLUGIN_PATH . $template_path;
		}

		if ( ! $abs_path && file_exists( ABSPATH . $template_path ) ) {
			$abs_path = ABSPATH . $template_path;
		}

		if ( ! $abs_path && file_exists( $template_path ) ) {
			$abs_path = $template_path;
		}

		if ( ! $abs_path ) {
			return '';
		}

		ob_start();

		$this->include_template( $abs_path, $data );

		$template_content = (string) ob_get_clean();

		return apply_filters( 'ssp_render_template', $template_content );
	}
}
