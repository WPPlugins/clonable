<?php

namespace Clonable\Helpers;

class Html {
	/**
	 * Enqueues a custom CSS file from the /assets/css directory
	 *
	 * @param $file string the name of the file excluding the assets/css directory, should not start with a /.
	 * @return void does not return, enqueues the given css file
	 */
	public static function include_css($file, $version = CLONABLE_VERSION) {
		wp_enqueue_style(
			CLONABLE_URL . 'assets/css/' . $file,
			CLONABLE_URL . 'assets/css/' . $file,
			array(),
			$version
		);
	}

	/**
	 * Enqueues a custom JavaScript file from the /assets/js directory
	 *
	 * @param $file string the name of the file excluding the assets/js directory, should not start with a /.
	 * @return void does not return, enqueues the given script
	 */
	public static function include_js($file, $version = CLONABLE_VERSION) {
		wp_enqueue_script(
			$file,
			CLONABLE_URL . 'assets/js/' . $file,
			array(),
			$version
		);
	}

	/**
	 * Enqueues a custom CSS file for the WordPress admin area from the /assets/css directory.
	 *
	 * @param string $file The name of the CSS file (should not start with a /).
	 * @return void
	 */
	public static function admin_include_css($file, $version = CLONABLE_VERSION) {
		// Use a unique handle based on the file name to avoid conflicts
		$handle = 'clonable-admin-style-' . sanitize_title($file);

		add_action(
			'admin_enqueue_scripts',
			function () use ($file, $handle, $version) {
				$css_url = CLONABLE_URL . 'assets/css/' . ltrim($file, '/');
				wp_enqueue_style(
					$handle,
					$css_url,
					array(),
					$version
				);
			}
		);
	}


	/**
	 * Include a CDN link to a script or link tag in a WordPress save way.
	 *
	 * @param $name string the visual name of the script (should be unique)
	 * @param $link string the link to the cdn
	 * @param $is_css string whether the cdn is css (if not javascript is the default)
	 * @param $defer string if a script tag should be deferred
	 * @return void does not return, enqueues the given CDN links
	 */
	public static function include_cdn($name, $link, $is_css = false, $defer = false) {
		if ($is_css) {
			wp_register_style($name, $link, array(), CLONABLE_VERSION);
			wp_enqueue_style($name);
		} else {
			wp_register_script($name, $link, array(), CLONABLE_VERSION, (($defer) ? array('strategy' => 'defer') : array()));
			wp_enqueue_script($name);
		}
	}

	/**
	 * Enqueues a custom JavaScript file from the /assets/js directory.
	 * This function should be used for files that have Jquery dependencies.
	 *
	 * @param $file string the name of the file excluding the assets/js directory, should not start with a /.
	 * @param $options array wp_enqueue_script() $args: in_footer, strategy, fetchpriority.
	 *                       No 'version': fixed to CLONABLE_VERSION; WP 7.0+ warns on unknown keys.
	 * @return void does not return, enqueues the given script
	 * @link https://developer.wordpress.org/reference/functions/wp_enqueue_script/
	 */
	public static function include_jquery_script($file, $options = array()) {
		$options = array_merge(array('in_footer' => true), $options);
		wp_enqueue_script(
			$file,
			CLONABLE_URL . 'assets/js/' . $file,
			array('jquery'),
			CLONABLE_VERSION,
			$options
		);
	}

	/**
	 * Includes FreakFlags into the page.
	 *
	 * @return void does not return, enqueues the freakflags.css file
	 */
	public static function flags() {
		self::include_css('freakflags.css', CLONABLE_VERSION);
		$plugin_folder_name = basename(dirname(__DIR__, 1));
		$wp_content         = basename(WP_CONTENT_DIR);
		$plugins            = basename(WP_PLUGIN_DIR);
		$image              = '/' . $wp_content . '/' . $plugins . '/' . $plugin_folder_name . '/images/flags.png';
		?>
		<style>
			.fflag {
				background-image: url(<?php echo esc_attr($image); ?>);
			}
		</style>
		<?php
	}

	/**
	 * Includes Fomantic dropdown into the page
	 *
	 * @return void does not return, enqueues all the required fomantic css and script files
	 */
	public static function include_fomantic_dropdown() {
		self::include_css('fomantic-dropdown.css', CLONABLE_VERSION);
		self::include_css('fomantic-transition.css', CLONABLE_VERSION);
		self::flags();
		self::include_jquery_script('fomantic-dropdown.js');
		self::include_jquery_script('fomantic-transition.js');
		self::include_jquery_script('onload.js', array('strategy' => 'defer'));
	}

	/**
	 * Includes Alpine.js into the page
	 *
	 * @return void does not return, enqueues all the required Alpine css and script files
	 */
	public static function include_alpine() {
		self::include_jquery_script('alpine.js', array('in_footer' => false));
		self::include_cdn('Alpine-Tooltip.js', 'https://cdn.jsdelivr.net/npm/@ryangjchandler/alpine-tooltip@1.x.x/dist/cdn.min.js', false, true);
		self::include_cdn('Tippy.css', 'https://unpkg.com/tippy.js@6/dist/tippy.css', true);
		self::include_cdn('Collapse', 'https://cdn.jsdelivr.net/npm/@alpinejs/collapse@3.x.x/dist/cdn.min.js', false, true);
		self::include_cdn('Alpine.js', 'https://unpkg.com/alpinejs', false, true);
	}
}
