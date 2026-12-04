<?php

namespace Clonable\Services;

use Clonable\Helpers\Locales;
use Clonable\Objects\ClonableConfig;
use Clonable\Helpers\Html;
use Clonable\Helpers\UrlTranslator;
use Clonable\Helpers\Functions;
use Clonable\Helpers\Json;
use stdClass;
use Throwable;

defined('ABSPATH') || exit;

/**
 * Renders the language switcher.
 */
class LanguageSwitcherService {

	private const MENU_ITEM_CLASS    = 'clonable-language-switcher';
	private const MENU_ITEM_LI_CLASS = 'menu-item clonable-menu-item-language-switcher';

	private const LEGACY_STUB_MARKER = 'Legacy path';

	/**
	 * Registers the switcher hooks.
	 */
	public function __construct() {
		add_shortcode('clonable_language_switcher', [$this, 'language_switcher_shortcode']);

		// Before the early return.
		MigrationService::instance()->register_migration([$this, 'migrate_custom_stylesheet'], '2.15.1');

		$plugin_language_switcher_settings = $this->get_language_switcher_settings();

		if (!$plugin_language_switcher_settings['showFlag'] && !$plugin_language_switcher_settings['showTargetLanguage']) {
			return;
		}

		add_action('wp_head', [$this, 'print_language_switcher']);
		add_action('wp_head', [$this, 'include_language_switcher_assets']);
		add_action('admin_head', [$this, 'include_language_switcher_assets']);

		add_action('admin_head-nav-menus.php', [$this, 'register_nav_menu_meta_box']);
		add_filter('wp_nav_menu_objects', [$this, 'inject_language_menu_items'], 10, 2);
		add_filter('walker_nav_menu_start_el', [$this, 'customize_language_menu_item_output'], 10, 4);

		add_filter(
			'render_block_core/navigation-submenu',
			[$this, 'submenu_block_language_switcher'],
			10,
			2
		);
	}

	/**
	 * Callback for wp_nav_menu_items.
	 *
	 * @param string   $items     Menu items HTML.
	 * @param stdClass $menu_args wp_nav_menu() arguments.
	 */
	public function add_language_switcher_to_menu($items, $menu_args): string {
		$plugin_language_switcher_settings = $this->get_language_switcher_settings();
		return $this->build_language_switcher($plugin_language_switcher_settings, $items, $menu_args, 'traditional_menu');
	}

	public function include_language_switcher_assets(): void {
		// Admin: only on Clonable pages (preview).
		$is_clonable_page = Functions::is_clonable_page();
		if (is_admin() && !$is_clonable_page) {
			return;
		}

		Html::flags();
		Html::include_js('language-switcher.js', CLONABLE_VERSION);

		$this->include_language_switcher_styles();
	}

	/**
	 * Custom CSS replaces the default CSS. Default styles disabled: no default CSS, no menu colors.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	public function include_language_switcher_styles(): void {
		$disable_styles = get_option('clonable_disable_language_switcher_styles', 'off') === 'on';

		if (!$this->include_custom_stylesheet() && !$disable_styles) {
			Html::include_css('clonable-language-switcher.css', CLONABLE_VERSION);
		}

		if (!$disable_styles) {
			$this->add_menu_language_switcher_css();
		}
	}

	/**
	 * Custom stylesheet in uploads/clonable-cache/. Option is the source.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_upload_dir/
	 * @link https://developer.wordpress.org/reference/functions/trailingslashit/
	 *
	 * @return array{path: string, url: string}
	 */
	public static function custom_stylesheet(): array {
		$uploads = wp_upload_dir(null, false);
		$file    = 'clonable-cache/clonable-language-switcher_mod.css';

		return [
			'path' => trailingslashit($uploads['basedir']) . $file,
			'url'  => trailingslashit($uploads['baseurl']) . $file,
		];
	}

	/**
	 * WP_Filesystem, null when unavailable.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_filesystem/
	 */
	public static function filesystem(): ?object {
		global $wp_filesystem;
		if (empty($wp_filesystem)) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		return empty($wp_filesystem) ? null : $wp_filesystem;
	}

	/**
	 * Write CSS, directory included.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_mkdir_p/
	 * @link https://developer.wordpress.org/reference/classes/wp_filesystem_base/put_contents/
	 *
	 * @param string $path File path.
	 * @param string $css  CSS.
	 */
	public static function write_custom_stylesheet(string $path, string $css): bool {
		$filesystem = self::filesystem();
		if (!$filesystem) {
			return false;
		}

		return wp_mkdir_p(dirname($path)) && $filesystem->put_contents($path, $css, FS_CHMOD_FILE);
	}

	/**
	 * After update from 2.15.0: write missing uploads file from option.
	 * Single site: replace old-path stub too, for pages cached by 2.15.0. Multisite: shared plugin dir, skip.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @link https://developer.wordpress.org/reference/functions/wp_strip_all_tags/
	 * @link https://developer.wordpress.org/reference/functions/is_multisite/
	 * @link https://developer.wordpress.org/reference/classes/wp_filesystem_base/get_contents/
	 *
	 * @param string|null $legacy_path Old custom CSS path in the plugin, tests only.
	 */
	public function migrate_custom_stylesheet(?string $legacy_path = null): void {
		if (get_option('clonable_language_switcher_enable_custom_styles', 'off') !== 'on') {
			return;
		}

		$css = get_option('clonable_language_switcher_custom_styles', '');
		$css = is_string($css) ? wp_strip_all_tags($css) : '';
		if (trim($css) === '') {
			return;
		}

		$path = self::custom_stylesheet()['path'];
		if (!is_file($path)) {
			self::write_custom_stylesheet($path, $css);
		}

		$legacy_path ??= dirname(__DIR__) . '/assets/css/clonable-language-switcher_mod.css';
		if (is_multisite() || !is_file($legacy_path)) {
			return;
		}

		$legacy = self::filesystem()?->get_contents($legacy_path);
		if (is_string($legacy) && str_contains($legacy, self::LEGACY_STUB_MARKER)) {
			self::write_custom_stylesheet($legacy_path, $css);
		}
	}

	/**
	 * Enqueue custom CSS: file with filemtime version, else inline from option.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_enqueue_style/
	 * @link https://developer.wordpress.org/reference/functions/wp_register_style/
	 * @link https://developer.wordpress.org/reference/functions/wp_add_inline_style/
	 * @link https://developer.wordpress.org/reference/functions/wp_strip_all_tags/
	 *
	 * @return bool True when enqueued.
	 */
	private function include_custom_stylesheet(): bool {
		if (get_option('clonable_language_switcher_enable_custom_styles', 'off') !== 'on') {
			return false;
		}

		$handle     = 'clonable-language-switcher-custom';
		$stylesheet = self::custom_stylesheet();
		if (is_file($stylesheet['path'])) {
			wp_enqueue_style($handle, $stylesheet['url'], array(), CLONABLE_VERSION . '.' . (int) filemtime($stylesheet['path']));
			return true;
		}

		$css = get_option('clonable_language_switcher_custom_styles', '');
		if (!is_string($css) || trim($css) === '') {
			return false;
		}

		wp_register_style($handle, false, array(), CLONABLE_VERSION);
		wp_enqueue_style($handle);
		wp_add_inline_style($handle, wp_strip_all_tags($css));
		return true;
	}

	public function add_menu_language_switcher_css(): void {
		$plugin_language_switcher_settings = $this->get_language_switcher_settings();
		if (!$plugin_language_switcher_settings) {
			return;
		}

		// Menu item colors follow the floating switcher.
		$floating_language_switcher_enabled = (get_option('clonable_enable_language_switcher', 'off') === 'on');
		if (!$floating_language_switcher_enabled) {
			return;
		}

		$bg_color       = $plugin_language_switcher_settings['backgroundColor'] ?? '';
		$bg_hover_color = $plugin_language_switcher_settings['hoverBackgroundColor'] ?? '';
		?>
		<style class="clonable-language-switcher-style" type="text/css">
			/* Clonable Language Switcher Menu Styles */
			.clonable-menu-item-language-switcher .sub-menu {
				background-color: <?php echo esc_attr($bg_color); ?>;
			}
			/* ID weight, see clonable-language-switcher.css */
			.clonable-menu-item-language-switcher:not(#clonable-specificity) .sub-menu .cl-language-switcher-menu-item:hover {
				background-color: <?php echo esc_attr($bg_hover_color); ?>;
			}
		</style>
		<?php
	}

	/**
	 * Language switcher menu HTML.
	 *
	 * @param array    $plugin_language_switcher_settings Settings.
	 * @param string   $items      Menu items HTML.
	 * @param stdClass $menu_args  wp_nav_menu() arguments.
	 * @param string   $context    'traditional_menu', 'block_menu_submenu' or 'shortcode'.
	 */
	public function build_language_switcher(array $plugin_language_switcher_settings, $items, $menu_args, string $context): string {
		if (empty($plugin_language_switcher_settings)) {
			return $items;
		}

		$menu_languages = $this->build_menu_languages($plugin_language_switcher_settings);

		if (empty($menu_languages)) {
			return $items . $this->render_fallback_item();
		}

		$flag_dimensions_class = $this->get_flag_dimensions_class($plugin_language_switcher_settings);

		$html = match ($context) {
			'shortcode' => $this->render_traditional_menu($plugin_language_switcher_settings, $menu_languages, $flag_dimensions_class, $context),
			'block_menu_submenu' => $this->render_block_submenu($plugin_language_switcher_settings, $menu_languages, $flag_dimensions_class),
			default => '',
		};

		if ($html === '') {
			$html = $this->render_fallback_item();
		}

		return $items . $html;
	}

	/**
	 * Flag dimensions CSS class.
	 *
	 * @param array $settings Settings.
	 */
	private function get_flag_dimensions_class(array $settings): string {
		return !empty($settings['roundedFlag']) ? 'ff-rounded' : 'ff-rectangle';
	}

	/**
	 * Current request path.
	 */
	private function get_request_path(): string {
		return parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
	}

	/**
	 * Menu languages with translated URLs.
	 *
	 * @param array $settings Settings.
	 */
	private function build_menu_languages(array $settings): array {
		$menu_languages = $this->get_language_switcher_languages();

		$languages_map = $this->parse_languages_setting($settings['languages'] ?? '[]');

		foreach ($menu_languages as &$lang) {
			// Country code: region of the locale (en_US → US).
			if (!empty($settings['showCountry'])) {
				$lang['display_name'] = $lang['flag_code'];
				continue;
			}

			$lang['display_name'] = $languages_map[$lang['lang_code']] ?? $lang['lang_code'];
		}

		unset($lang);
		return $menu_languages;
	}

	/**
	 * Languages setting JSON to lang_code => display_name.
	 *
	 * @param mixed $languages_setting JSON string or array.
	 * @return array<string, string>
	 */
	private function parse_languages_setting($languages_setting): array {
		try {
			if (is_array($languages_setting)) {
				$json = json_encode($languages_setting);
			} else {
				$json = (string) $languages_setting;
			}

			$json = str_replace('U+002E', '.', $json);
			$arr  = json_decode($json, true);

			if (!is_array($arr)) {
				return [];
			}

			$map = [];
			foreach ($arr as $entry) {
				if (is_array($entry)
					&& isset($entry['clonableLocaleCode'], $entry['clonableDisplayLanguage'])
				) {
					$map[ (string) $entry['clonableLocaleCode']] = (string) $entry['clonableDisplayLanguage'];
				}
			}

			return $map;
		} catch (Throwable) {
			return [];
		}
	}

	/**
	 * Flag and name HTML of one language.
	 *
	 * @param array  $settings             Settings.
	 * @param array  $language             Single language entry.
	 * @param string $flag_dimensions_class CSS class for flag dimensions.
	 * @param string $name_class           CSS class for the name span.
	 *
	 * @return array{flag: string, name: string}
	 */
	private function render_language_parts(array $settings, array $language, string $flag_dimensions_class, string $name_class = 'cl-language-switcher-lan-name'): array {
		$flag_html = '';
		$name_html = '';

		if (!empty($settings['showFlag'])) {
			$flag_code = esc_attr(strtoupper($language['flag_code']));
			$flag_html = '<i class="cl-language-switcher-lan-flag mr-2 fflag-' . $flag_code
				. ' fflag ' . esc_attr($flag_dimensions_class) . ' ff-md"></i>';
		}

		if (!empty($settings['showTargetLanguage'])) {
			$flag_html_safe = esc_html(wp_strip_all_tags($language['display_name']));
			$name_html      = '<span class="' . esc_attr($name_class) . ' notranslate">' . $flag_html_safe . '</span>';
		}

		return [
			'flag' => $flag_html,
			'name' => $name_html,
		];
	}

	/**
	 * Chevron SVG.
	 *
	 * @param string $type 'up' for traditional menu, 'down' for block/shortcode.
	 */
	private function render_chevron_svg(string $type = 'up'): string {
		if ($type === 'down') {
			return '<svg class="clonable-language-switcher-chevron clonable-chevron-down" xmlns="http://www.w3.org/2000/svg" width="12" height="6" viewBox="0 3 12 6" fill="none" aria-hidden="true" focusable="false">'
				. '<path d="M1.50002 4L6.00002 8L10.5 4" stroke-width="1.5"></path>'
				. '</svg>';
		}

		return '<svg class="clonable-language-switcher-chevron clonable-chevron-up clonable-rotate" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" style="width: 1.25rem;">'
			. '<path stroke-linecap="round" stroke-linejoin="round" d="M4.5 15.75l7.5-7.5 7.5 7.5"></path>'
			. '</svg>';
	}

	/**
	 * Href stays "#", real URL lives in data-href-encoded and is inserted via JS.
	 *
	 * @param string $href_encoded base64 of the target URL, '' when unknown.
	 * @param string $locale       hreflang value, e.g. 'nl-NL'.
	 * @link https://developer.wordpress.org/reference/functions/esc_attr/
	 */
	private function render_link_attributes(string $href_encoded, string $locale): string {
		return ' href="#"'
			. ' hreflang="' . esc_attr($locale) . '"'
			. ' data-href-encoded="' . esc_attr($href_encoded) . '"';
	}

	/**
	 * Traditional/shortcode menu HTML.
	 *
	 * @param array  $settings             Settings.
	 * @param array  $menu_languages       Array of language data.
	 * @param string $flag_dimensions_class CSS class for flag shape.
	 * @param string $context              'traditional_menu' or 'shortcode'.
	 */
	private function render_traditional_menu(array $settings, array $menu_languages, string $flag_dimensions_class, string $context): string {
		$li_classes    = esc_attr(self::MENU_ITEM_LI_CLASS . ' menu-item-has-children');
		$a_class       = esc_attr(self::MENU_ITEM_CLASS);
		$toggle_label  = 'Languages';
		$dropdown_icon = !empty($settings['showDropdownIcon']) ? ' ' . $this->render_chevron_svg('down') : '';

		$html  = '<li data-loading class="' . $li_classes . '">';
		$html .= '<a href="#" rel="nofollow" role="button" class="' . $a_class . '"'
			. ' aria-haspopup="true" aria-expanded="false">'
			. $toggle_label
			. '</a>' . $dropdown_icon;

		$html .= '<ul class="sub-menu">';

		foreach ($menu_languages as $language) {

			$parts = $this->render_language_parts($settings, $language, $flag_dimensions_class);

			if ($parts['flag'] === '' && $parts['name'] === '') {
				continue;
			}

			$html .= '<li class="menu-item cl-language-switcher-menu-item">'
				. '<a class="cl-language-switcher-link"'
				. $this->render_link_attributes(base64_encode($language['href'] ?? ''), $language['locale'])
				. '>'
				. '<span class="cl-language-switcher-lan-container">'
				. $parts['flag']
				. $parts['name']
				. '</span></a>'
				. '</li>';
		}

		$html .= '</ul>';
		$html .= '</li>';

		return $html;
	}

	/**
	 * Block navigation submenu HTML.
	 *
	 * @param array  $settings             Settings.
	 * @param array  $menu_languages       Array of language data.
	 * @param string $flag_dimensions_class CSS class for flag shape.
	 */
	private function render_block_submenu(array $settings, array $menu_languages, string $flag_dimensions_class): string {
		$toggle_label = 'Languages';

		$wp_context = esc_attr(
			json_encode(
				[
					'submenuOpenedBy' => [
						'click' => false,
						'hover' => true,
						'focus' => false,
					],
					'type'            => 'submenu',
					'modal'           => null,
					'previousFocus'   => null,
				],
				JSON_UNESCAPED_SLASHES
			)
		);

		$html = '<li'
			. ' data-wp-context=\'' . $wp_context . '\''
			. ' data-wp-interactive="core/navigation"'
			. ' data-wp-on--focusout="actions.handleMenuFocusout"'
			. ' data-wp-on--keydown="actions.handleMenuKeydown"'
			. ' data-wp-on--mouseenter="actions.openMenuOnHover"'
			. ' data-wp-on--mouseleave="actions.closeMenuOnHover"'
			. ' data-wp-watch="callbacks.initMenu"'
			. ' tabindex="-1"'
			. ' class="wp-block-navigation-item has-child open-on-hover-click wp-block-navigation-submenu clonable-language-switcher-block-submenu-item"'
			. ' data-loading>';

		$html .= '<a class="wp-block-navigation-item__content">'
			. '<span class="wp-block-navigation-item__label">' . esc_html($toggle_label) . '</span>'
			. '</a>';

		$html .= '<button'
			. ' data-wp-bind--aria-expanded="state.isMenuOpen"'
			. ' data-wp-on--click="actions.toggleMenuOnClick"'
			. ' aria-label="' . esc_attr($toggle_label . ' submenu') . '"'
			. ' class="wp-block-navigation__submenu-icon wp-block-navigation-submenu__toggle"'
			. ' aria-expanded="false">'
			. $this->render_chevron_svg('down')
			. '</button>';

		$html .= '<ul data-wp-on--focus="actions.openMenuOnFocus"'
			. ' class="wp-block-navigation__submenu-container wp-block-navigation-submenu clonable-language-switcher-block-submenu">';

		foreach ($menu_languages as $language) {
			$parts = $this->render_language_parts(
				$settings,
				$language,
				$flag_dimensions_class,
				'wp-block-navigation-item__label'
			);

			if ($parts['flag'] === '' && $parts['name'] === '') {
				continue;
			}

			$html .= '<li class="wp-block-navigation-item wp-block-navigation-link">'
				. '<a class="wp-block-navigation-item__content cl-language-switcher-link"'
				. $this->render_link_attributes(base64_encode($language['href'] ?? ''), $language['locale'])
				. '>'
				. $parts['flag']
				. $parts['name']
				. '</a>'
				. '</li>';
		}

		$html .= '</ul>';
		$html .= '</li>';

		return $html;
	}

	/**
	 * Empty fallback item.
	 */
	private function render_fallback_item(): string {
		return '<li class="' . esc_attr(self::MENU_ITEM_LI_CLASS) . '">'
			. '<div class="' . esc_attr(self::MENU_ITEM_CLASS) . '"></div>'
			. '</li>';
	}

	/**
	 * Callback for render_block_core/navigation-submenu.
	 *
	 * @param string $block_content Block HTML.
	 * @param array  $block         Parsed block.
	 */
	public function submenu_block_language_switcher(string $block_content, array $block): string {
		if ($block['blockName'] !== 'core/navigation-submenu') {
			return $block_content;
		}

		$attrs = $block['attrs'] ?? [];

		$block_class = $attrs['className'] ?? '';
		// Only submenus with the clonable-language-switcher class.
		if (!$block_class || strpos($block_class, 'clonable-language-switcher') === false) {
			return $block_content;
		}

		$plugin_language_switcher_settings = $this->get_language_switcher_settings();

		$output = $this->build_language_switcher($plugin_language_switcher_settings, '', new stdClass(), 'block_menu_submenu');

		if (!$output) {
			return $block_content;
		}

		// Replaces the submenu content.
		return $output;
	}

	/**
	 * Meta box on Appearance → Menus to add the switcher as a menu item.
	 *
	 * @link https://developer.wordpress.org/reference/functions/add_meta_box/
	 */
	public function register_nav_menu_meta_box(): void {
		add_meta_box(
			'clonable-language-switcher',
			'Clonable Language Switcher',
			[$this, 'render_nav_menu_meta_box'],
			'nav-menus',
			'side',
			'default'
		);
	}

	/**
	 * Meta box content.
	 */
	public function render_nav_menu_meta_box(): void {
		global $_nav_menu_placeholder;
		$_nav_menu_placeholder = $_nav_menu_placeholder < -1 ? $_nav_menu_placeholder - 1 : -1;
		?>
		<div id="clonable-language-switcher-div" class="posttypediv">
			<div id="tabs-panel-clonable-language-switcher" class="tabs-panel tabs-panel-active">
				<ul id="clonable-language-switcher-checklist" class="categorychecklist form-no-clear">
					<li>
						<label class="menu-item-title">
							<input type="checkbox" class="menu-item-checkbox"
								name="menu-item[<?php echo esc_attr($_nav_menu_placeholder); ?>][menu-item-object-id]"
								value="-1"> <?php esc_html_e('Language Switcher'); ?>
						</label>
						<input type="hidden" class="menu-item-type"
							name="menu-item[<?php echo esc_attr($_nav_menu_placeholder); ?>][menu-item-type]"
							value="custom">
						<input type="hidden" class="menu-item-title"
							name="menu-item[<?php echo esc_attr($_nav_menu_placeholder); ?>][menu-item-title]"
							value="<?php esc_attr_e('Language Switcher'); ?>">
						<input type="hidden" class="menu-item-url"
							name="menu-item[<?php echo esc_attr($_nav_menu_placeholder); ?>][menu-item-url]"
							value="#clonable-language-switcher">
						<input type="hidden" class="menu-item-classes"
							name="menu-item[<?php echo esc_attr($_nav_menu_placeholder); ?>][menu-item-classes]"
							value="clonable-language-switcher">
					</li>
				</ul>
			</div>
			<p class="button-controls wp-clearfix">
				<span class="add-to-menu">
					<input type="submit" class="button submit-add-to-menu right"
						value="<?php esc_attr_e('Add to Menu'); ?>"
						name="add-clonable-language-switcher-menu-item"
						id="submit-clonable-language-switcher">
				</span>
				<span class="spinner"></span>
			</p>
		</div>
		<?php
	}

	/**
	 * Inject a child item per language under the switcher placeholder; the theme walker renders the dropdown.
	 * $args untyped: menu builders may pass an array.
	 *
	 * @param array               $sorted_menu_items Menu items.
	 * @param stdClass|array|null $args              Unused.
	 * @see https://developer.wordpress.org/reference/hooks/wp_nav_menu_objects/
	 * @link https://developer.wordpress.org/reference/functions/sanitize_title/
	 */
	public function inject_language_menu_items(array $sorted_menu_items, mixed $args = null): array {
		$switcher_item = null;

		foreach ($sorted_menu_items as $item) {
			if ($item->url === '#clonable-language-switcher' ||
				(is_array($item->classes) && in_array('clonable-language-switcher', $item->classes, true))
			) {
				$switcher_item = $item;
				break;
			}
		}

		if ($switcher_item === null) {
			return $sorted_menu_items;
		}

		// Walker renders a sub-menu container.
		$switcher_item->classes[] = 'menu-item-has-children';
		$switcher_item->classes[] = 'clonable-menu-item-language-switcher';
		$switcher_item->url       = '#';

		$plugin_language_switcher_settings = $this->get_language_switcher_settings();

		// Toggle marker for customize_language_menu_item_output().
		if (!empty($plugin_language_switcher_settings['showDropdownIcon'])) {
			$switcher_item->clonable_is_switcher_toggle = true;
		}

		$menu_languages = $this->build_menu_languages($plugin_language_switcher_settings);

		if (empty($menu_languages)) {
			return $sorted_menu_items;
		}

		$counter = 900000; // Avoid ID collisions.

		foreach ($menu_languages as $menu_language) {
			$display_name                 = $menu_language['display_name'] ?? $menu_language['lang_code'];
			$child                        = new stdClass();
			$child->ID                    = $counter;
			$child->db_id                 = $counter;
			$child->menu_item_parent      = $switcher_item->ID;
			$child->object_id             = $counter;
			$child->object                = 'custom';
			$child->type                  = 'custom';
			$child->type_label            = '';
			$child->title                 = $display_name;
			$child->url                   = $menu_language['href'] ?? '#';
			$child->target                = '_self';
			$child->attr_title            = $display_name;
			$child->description           = '';
			$child->classes               = ['menu-item', 'cl-language-switcher-menu-item', 'clonable-language-item'];
			$child->xfn                   = '';
			$child->current               = false;
			$child->current_item_ancestor = false;
			$child->current_item_parent   = $switcher_item->ID;
			$child->menu_order            = $counter;
			$child->post_name             = sanitize_title('clonable-language-' . $menu_language['lang_code']); // read unguarded by some builders
			$child->post_type             = 'nav_menu_item';
			$child->post_status           = 'publish';

			// Read by customize_language_menu_item_output().
			$child->clonable_lang_code    = $menu_language['lang_code'];
			$child->clonable_flag_code    = $menu_language['flag_code'];
			$child->clonable_locale       = $menu_language['locale'] ?? str_replace('_', '-', $menu_language['lang_code']);
			$child->clonable_href_encoded = isset($menu_language['href']) ? base64_encode($menu_language['href']) : '';

			$sorted_menu_items[] = $child;
			++$counter;
		}

		return $sorted_menu_items;
	}

	/**
	 * Callback for walker_nav_menu_start_el: link HTML of injected language items.
	 *
	 * @param string   $item_output Item HTML.
	 * @param object   $menu_item   Menu item.
	 * @param int      $depth       Depth.
	 * @param stdClass $args        wp_nav_menu() arguments.
	 */
	public function customize_language_menu_item_output(string $item_output, $menu_item, int $depth, $args): string {
		if (!empty($menu_item->clonable_is_switcher_toggle)) {
			return $this->append_toggle_chevron($item_output);
		}

		if (!isset($menu_item->clonable_lang_code)) {
			return $item_output;
		}

		$settings              = $this->get_language_switcher_settings();
		$flag_dimensions_class = $this->get_flag_dimensions_class($settings);

		$language = [
			'flag_code'    => $menu_item->clonable_flag_code,
			'lang_code'    => $menu_item->clonable_lang_code,
			'display_name' => $menu_item->title,
		];

		$parts = $this->render_language_parts($settings, $language, $flag_dimensions_class);

		$link_html = '<a class="cl-language-switcher-link"'
			. $this->render_link_attributes($menu_item->clonable_href_encoded, $menu_item->clonable_locale)
			. '><span class="cl-language-switcher-lan-container">'
			. $parts['flag']
			. $parts['name']
			. '</span></a>';

		$before = '';
		$after  = '';
		if (is_object($args)) {
			$before = $args->before ?? '';
			$after  = $args->after ?? '';
		}

		return $before . $link_html . $after;
	}

	/**
	 * Chevron after the last </a> (walker owns the toggle, themes may nest markup): direct child of the <li>.
	 *
	 * @param string $item_output Item HTML.
	 */
	private function append_toggle_chevron(string $item_output): string {
		$position = strrpos($item_output, '</a>');
		if ($position === false) {
			return $item_output;
		}

		return substr_replace(
			$item_output,
			'</a>' . $this->render_chevron_svg('down'),
			$position,
			strlen('</a>')
		);
	}

	/**
	 * Available languages with translated URLs.
	 *
	 * @link https://developer.wordpress.org/reference/functions/is_404/
	 *
	 * @return array lang_code, locale, flag_code and href per language.
	 */
	private function get_language_switcher_languages(): array {
		$request_path      = $this->get_request_path();
		$menu_languages    = [];
		$site              = ClonableConfig::get_site();
		$urls_to_translate = [];

		if (!$site) {
			return [];
		}

		$locally_set_languages = $this->get_locally_set_languages();
		$clones                = self::clones_in_table($site->get_clones(), $locally_set_languages);

		// Source URL is never translated; keep it out of the batch.
		$source_match = $this->normalize_href_for_match(rtrim($site->get_url(), '/') . $request_path);

		// Hide per-post excluded languages (like tags + menus).
		$excluded_lang_codes = ClonableConfig::get_excluded_lang_codes_for_current_post();

		if ($clones) {
			foreach ($clones as $index => $clone) {
				if (in_array(strtolower(str_replace('_', '-', $clone['lang_code'])), $excluded_lang_codes, true)) {
					continue;
				}

				$href = rtrim($site->get_clone_url($index), '/') . $request_path;
				if ($this->normalize_href_for_match($href) !== $source_match) {
					$urls_to_translate[] = [
						'o' => $href,
						'r' => $href,
					];
				}

				$menu_languages[$index] = [
					'lang_code' => $clone['lang_code'],
					'locale'    => str_replace('_', '-', $clone['lang_code']),
					'flag_code' => Locales::get_region($clone['lang_code']),
					'href'      => $href,
				];
			}
		}

		if ($locally_set_languages) {
			foreach ($locally_set_languages as $local_lang) {
				// Already a clone language.
				if (array_search($local_lang->clonableLocaleCode, array_column($menu_languages, 'lang_code')) !== false) {
					continue;
				}

				$href = rtrim($local_lang->clonableUrl, '/') . $request_path;

				if ($this->normalize_href_for_match($href) !== $source_match) {
					$urls_to_translate[] = [
						'o' => $href,
						'r' => $href,
					];
				}

				$menu_languages[] = [
					'lang_code' => $local_lang->clonableLocaleCode,
					'locale'    => str_replace('_', '-', $local_lang->clonableLocaleCode),
					'flag_code' => Locales::get_region($local_lang->clonableLocaleCode),
					'href'      => $href,
				];
			}
		}

		// Bulk translate; skip on 404 (default hrefs stay, no scanner API calls).
		if ($urls_to_translate && !is_404()) {
			try {
				// Same transient cache + debounce as the language tags, no API call per render.
				$translate_results = UrlTranslator::clonable_translate_hrefs($urls_to_translate);

				if ($translate_results) {
					// Match on the normalised original URL, not the index: dropped or reordered items cannot mismatch. O(n2), n < 10.
					foreach ($translate_results as $result) {
						if (!isset($result['o'], $result['r'])) {
							continue;
						}
						$normalized_original = $this->normalize_href_for_match( (string) $result['o']);
						foreach ($menu_languages as $key => $language) {
							if (!isset($language['href'])) {
								continue;
							}
							if ($this->normalize_href_for_match( (string) $language['href']) === $normalized_original) {
								$menu_languages[$key]['href'] = $result['r'];
								break;
							}
						}
					}
				}
			} catch (Throwable) {
				// Default URLs stay.
			}
		}

		// Append the source language when missing (by URL).
		$source_href            = rtrim($site->get_url(), '/') . $request_path;
		$normalized_source_href = $this->normalize_href_for_match($source_href);

		$source_url_exists = false;
		foreach ($menu_languages as $language) {
			if (!isset($language['href'])) {
				continue;
			}

			if ($this->normalize_href_for_match( (string) $language['href']) === $normalized_source_href) {
				$source_url_exists = true;
				break;
			}
		}

		if (!$source_url_exists) {
			$menu_languages[] = [
				'lang_code' => $site->get_locale(),
				'locale'    => str_replace('_', '-', $site->get_locale()),
				'flag_code' => Locales::get_region($site->get_locale()),
				'href'      => $source_href,
			];
		}

		return $menu_languages;
	}

	/**
	 * Clones the language switcher shows. Language switcher CMS table leads: clone not in this table (by lang_code) is hidden.
	 * @param array $clones                Clones from the site, keyed by clone index.
	 * @param array $locally_set_languages Switcher table rows (stdClass).
	 * @return array
	 */
	private static function clones_in_table(array $clones, array $locally_set_languages): array {
		$table_codes = array_filter(array_map('strval', array_column($locally_set_languages, 'clonableLocaleCode')), 'strlen');
		if (!$table_codes) {
			return $clones;
		}

		$visible = [];
		foreach ($clones as $index => $clone) {
			if (in_array( (string) ( $clone['lang_code'] ?? '' ), $table_codes, true)) {
				$visible[$index] = $clone;
			}
		}

		return $visible;
	}

	/**
	 * Normalise a URL for comparison: ignore the "www." prefix and a trailing slash.
	 */
	private function normalize_href_for_match(string $url): string {
		return untrailingslashit(str_replace('www.', '', $url));
	}

	/**
	 * Switcher table languages. Broken JSON gives [].
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 */
	public function get_locally_set_languages(): array {
		return Json::decode_array(get_option('clonable_langswitch_data', []));
	}

	/**
	 * Switcher settings from the options.
	 */
	private function get_language_switcher_settings(): array {
		return [
			'showFlag'             => (get_option('clonable_show_flag', 'on') === 'on') ? 1 : 0,
			'roundedFlag'          => (get_option('clonable_rounded_flag', 'on') === 'on') ? 1 : 0,
			'showTargetLanguage'   => (get_option('clonable_show_text', 'on') === 'on') ? 1 : 0,
			'showCountry'          => (get_option('clonable_show_country_code', 'off') === 'on') ? 1 : 0,
			'showDropdownIcon'     => (get_option('clonable_language_switcher_show_dropdown_icon', 'off') === 'on') ? 1 : 0,
			'backgroundColor'      => get_option('clonable_background_color', '#ffffff'),
			'hoverBackgroundColor' => get_option('clonable_hover_background_color', '#efefef'),
			'languages'            => get_option('clonable_langswitch_data', []),
		];
	}

	public function print_language_switcher(): void {
		$build_language_switcher = get_option('clonable_enable_language_switcher', 'off') === 'on';

		if ($build_language_switcher) {
			$endpoint = ClonableConfig::MODULES_ENDPOINT;
			echo "<!-- Start Clonable Language Switcher -->\n";
			echo "<script>\n";
			$config = $this->create_clonable_config();
			echo ent2ncr($config);
			echo "</script>\n";
			echo '<script defer src="https://' . esc_attr($endpoint) . "/language-switcher/js/init.js?v=1.2.0\"></script>\n";
			echo "<!-- End Clonable Language Switcher -->\n";
		}
	}

	public function language_switcher_shortcode($items = '', $menu_args = ''): string {
		$plugin_language_switcher_settings = $this->get_language_switcher_settings();

		if (empty($plugin_language_switcher_settings)) {
			error_log('Clonable Language Switcher: Missing settings, cannot render shortcode.');
			return '';
		}

		if (! (bool) $plugin_language_switcher_settings['showFlag'] && ! (bool) $plugin_language_switcher_settings['showTargetLanguage']) {
			$wp_admin_url = admin_url('admin.php?page=clonable&tab=language-switcher');
			return '<small>Check your <a target="_blank" href="' . $wp_admin_url . '">Clonable Language Switcher settings</a> to display the language switcher.</small>';
		}

		$submenu = $this->build_language_switcher(
			$plugin_language_switcher_settings,
			is_array($items) ? implode('', $items) : $items,
			$menu_args,
			'shortcode'
		);

		ob_start();
		?>
		<!-- Start Clonable Language Switcher -->
		<div data-loading class="clonable-language-navigation clonable-language-switcher-shortcode">
			<ul id="menu-navlinks" class="menu nav-menu" aria-label="Language Switcher">
				<?php echo $submenu; ?>
			</ul>
		</div>
		<!-- End Clonable Language Switcher -->
		<?php
			return ob_get_clean() ?: '';
	}

	private function create_clonable_config() {
		$show_flag            = (get_option('clonable_show_flag', 'on') === 'on') ? 1 : 0;
		$rounded_flag         = (get_option('clonable_rounded_flag', 'on') === 'on') ? 1 : 0;
		$show_target_language = (get_option('clonable_show_text', 'on') === 'on') ? 1 : 0;

		$background_color       = get_option('clonable_background_color', '#ffffff');
		$hover_background_color = get_option('clonable_hover_background_color', '#efefef');

		$size      = get_option('clonable_size', 'md');
		$position  = get_option('clonable_position', 'bottom-left');
		$languages = get_option('clonable_langswitch_data', []);
		$languages = str_replace('.', 'U+002E', $languages);

		return "
            const clonableLSC = {
                'backgroundColor': '$background_color',
                'backgroundHoverColor': '$hover_background_color',
                'textColor': '#000000',
                'menuTextColor': '#000000',
                'hasRoundedFlags': ($rounded_flag === 1),
                'showFlag': ($show_flag === 1),
                'showName': ($show_target_language === 1),
                'size': '$size',
                'position': '$position',
                'isStatic': true,
                'placement': 'before',
                'queryInput': '',
                'hasHoverTrigger': true,
                'hasClickTrigger': true,
                'languages': $languages
            }
        ";
	}
}
