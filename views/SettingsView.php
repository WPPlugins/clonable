<?php

namespace Clonable\Views;

use Clonable\Helpers\Functions;
use Clonable\Helpers\Html;
use Clonable\Helpers\UrlTranslator;
use Clonable\Models\ClonedSite;
use Clonable\Models\Settings;
use Clonable\Models\Site;
use Clonable\Services\AllowedHostsService;
use Clonable\Services\ApiService;
use Clonable\Services\LanguageSwitcherService;
use Clonable\Services\LanguageTagService;
use Clonable\Traits\Forms;
use Clonable\Helpers\Locales;
use LocaleService;

class SettingsView implements ViewInterface {

	use Forms;

	public function render() {
		Html::include_alpine();
		$this->render_fields(Settings::PAGE, Settings::$fields, 'Miscellaneous settings');
		$this->render_form(Settings::PAGE);
		$this->render_cache_management();
	}

	/**
	 * Clear-cache section below the form (nonce link, outside the POST form).
	 *
	 * @see UrlTranslator::clear_cache_url()
	 * @link https://developer.wordpress.org/reference/functions/esc_html_e/
	 * @link https://developer.wordpress.org/reference/functions/esc_url/
	 */
	private function render_cache_management(): void {
		?>
		<hr />
		<h2><?php esc_html_e('URL Translation Cache', 'clonable'); ?></h2>
		<p style="max-width: 75%">
			<?php esc_html_e('Translated URLs (used by the language tags and language switcher) are cached for roughly 24 hours. Use this button to clear the cache immediately.', 'clonable'); ?>
		</p>
		<a href="<?php echo esc_url(UrlTranslator::clear_cache_url()); ?>" class="button button-secondary">
			<?php esc_html_e('Clear URL translation cache', 'clonable'); ?>
		</a>
		<?php
	}

	public function description() {
		echo 'These settings control more advanced features/settings in the plugin.';
	}

	public function max_proxy_timeout_field() {
		$option = get_option('clonable_max_proxy_timeout', 15);
		echo "<input name='clonable_max_proxy_timeout' type='number' value='$option'/>";
		echo ' seconds';
	}

	public function allowed_hosts_enabled_field() {
		$option = get_option('clonable_allowed_hosts_enabled', 'on');
		$this->create_checkbox('clonable_allowed_hosts_enabled', $option);
		echo '(Add the Clonable clone domains the the allowed redirects hosts, so the WordPress redirect functions work correctly.)';
	}

	public function subfolder_service_enabled_field() {
		$option = get_option('clonable_subfolder_service_enabled', 'on');
		$this->create_checkbox('clonable_subfolder_service_enabled', $option);
		echo '(Sets up the proxy communication between the subfolder clones and WordPress.)';
	}

	public function locale_service_enabled_field() {
		$option = get_option('clonable_locale_service_enabled', 'on');
		$this->create_checkbox('clonable_locale_service_enabled', $option);
		echo '(Sets the WordPress locale to the locale of the active clone. <strong>Note</strong>: this may result in caching errors if your cache is configured incorrectly.)';
	}

	public function language_tag_service_enabled_field() {
		$option = get_option('clonable_language_tag_service_enabled', 'on');
		$this->create_checkbox('clonable_language_tag_service_enabled', $option);
		echo '(Add the language tags of the original website and the clones to the header of the page.)';
	}

	public function shortcode_service_enabled_field() {
		$option = get_option('clonable_shortcode_service_enabled', 'off');
		$this->create_checkbox('clonable_shortcode_service_enabled', $option);
		echo '(Use shortcodes in WordPress to conditionally render blocks based on the locale of the clone)';
	}
	public function max_upstream_requests_field() {
		$option = max(2, intval(get_option('clonable_max_upstream_requests', 4)));
		echo "<input name='clonable_max_upstream_requests' min='2' max='200' type='number' value='$option'/>";
		echo '';
	}

	public function max_upstream_queued_field() {
		$option = max(0, intval(get_option('clonable_max_upstream_queued', 2)));
		echo "<input name='clonable_max_upstream_queued' min='0' max='200' type='number' value='$option'/>";
		echo '';
	}

	public function clonable_subfolder_clone_origin_domain_field() {
		$url_parts = parse_url(Functions::get_root_domain());

		$option = get_option('clonable_subfolder_clone_origin_domain', $url_parts['host']);
		echo "<input style='min-width: 300px' name='clonable_subfolder_clone_origin_domain' type='text' value='$option'/>";
		$this->render_error('clonable_subfolder_clone_origin_domain');
	}

	public function periodic_syncing_enabled_field() {
		$option = get_option('clonable_periodic_syncing_enabled', 'off');
		$this->create_checkbox('clonable_periodic_syncing_enabled', $option);
		echo '(Enable weekly syncing of data between the original site and the clones)';
	}

	/*
	Fresh install or plugin update → never saved → on (default).
	*/
	public function new_url_translation_api_enabled_field() {
		$option = get_option('clonable_enable_new_translation_api_enabled', 'on');
		$this->create_checkbox('clonable_enable_new_translation_api_enabled', $option);
		echo '(Enable the new URL translation API)';
	}
}
