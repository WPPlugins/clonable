<?php

namespace Clonable\Services;

use Clonable\Helpers\Html;
use Clonable\Objects\ClonableConfig;
use Throwable;

defined('ABSPATH') || exit;

/**
 * Crisp support chat on Clonable admin page. Nothing loads from Crisp until click.
 */
class SupportChatService {

	private const CRISP_WEBSITE_ID = '2abc5622-f68f-421e-a7ae-46e8dca9d4a0';

	// This is the ID of the Crisp workflow that directly enables Hugo AI chatbot
	private const CRISP_WORKFLOW_ID = 'b0eeb986-bbfb-4319-8b6b-867d13220379';

	private const ADMIN_HOOK = 'toplevel_page_clonable';

	private const SCRIPT_FILE = 'clonable-support-chat.js';

	private const STYLE_FILE = 'clonable-support-chat.css';

	private const ACCOUNT_TRANSIENT_PREFIX = 'clonable_support_chat_account_';

	private const PRIVACY_URL = 'https://crisp.chat/en/privacy/';

	/**
	 * Per-request account cache.
	 *
	 * @var array<string, array>
	 */
	private static array $accounts = array();

	/**
	 * Assets enqueued in this request.
	 *
	 * @var bool
	 */
	private static bool $assets_enqueued = false;

	/**
	 * Hook assets into admin.
	 *
	 * @link https://developer.wordpress.org/reference/functions/is_admin/
	 * @link https://developer.wordpress.org/reference/hooks/admin_enqueue_scripts/
	 */
	public function __construct() {
		if (is_admin()) {
			add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
		}
	}

	/**
	 * Chat on? Admin only, filter not false.
	 *
	 * @return bool
	 * @link https://developer.wordpress.org/reference/functions/current_user_can/
	 * @link https://developer.wordpress.org/reference/functions/apply_filters/
	 */
	public static function is_enabled(): bool {
		if (!current_user_can('manage_options') || self::CRISP_WEBSITE_ID === '') {
			return false;
		}

		/**
		 * Filters whether the Clonable support chat shows. Return false to hide it.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters('clonable_support_chat_enabled', true);
	}

	/**
	 * Enqueue chat script, style and config on Clonable page.
	 *
	 * @param string $hook_suffix current admin page hook.
	 * @return void
	 * @link https://developer.wordpress.org/reference/functions/wp_add_inline_script/
	 * @link https://developer.wordpress.org/reference/functions/wp_json_encode/
	 */
	public function enqueue_assets($hook_suffix): void {
		if (self::ADMIN_HOOK !== $hook_suffix || !self::is_enabled()) {
			return;
		}

		$config = wp_json_encode(self::config(), JSON_HEX_TAG | JSON_HEX_AMP);
		if (!is_string($config)) {
			return;
		}

		Html::include_js(self::SCRIPT_FILE, CLONABLE_VERSION);
		Html::include_css(self::STYLE_FILE, CLONABLE_VERSION);
		wp_add_inline_script(self::SCRIPT_FILE, 'window.clonableSupportChat = ' . $config . ';', 'before');
		self::$assets_enqueued = true;
	}

	/**
	 * Print chat button. Needs enqueue_assets(): footer also shows on other URLs with page=clonable.
	 *
	 * @return void
	 * @link https://developer.wordpress.org/reference/functions/esc_html_e/
	 * @link https://developer.wordpress.org/reference/functions/esc_attr_e/
	 * @link https://developer.wordpress.org/reference/functions/esc_url/
	 */
	public static function render_button(): void {
		if (!self::$assets_enqueued || !self::is_enabled()) {
			return;
		}

		$chat_email = self::chat_email();
		?>
		<div class="clonable-support-chat">
			<div class="clonable-support-chat__info" id="clonable-support-chat-info">
				<p class="description">
					<?php esc_html_e('Opens a live chat with Clonable support, provided by Crisp. Nothing is loaded from Crisp until you click.', 'clonable'); ?>
					<?php self::render_shared_data($chat_email); ?>
					<a href="<?php echo esc_url(self::PRIVACY_URL); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Crisp privacy policy', 'clonable'); ?></a>
				</p>
			</div>
			<div class="clonable-support-chat__status" role="status" data-clonable-support-chat-status
				data-error-load="<?php esc_attr_e('The chat could not load on this page (blocked by a browser extension or security policy). Click the button again to open it in a new tab.', 'clonable'); ?>"
				data-error-timeout="<?php esc_attr_e('The chat did not start (blocked by a security policy, or not available in your region). Click the button again to open it in a new tab.', 'clonable'); ?>">
				<div class="notice notice-error inline" hidden><p></p></div>
			</div>
			<a class="button button-primary clonable-support-chat__button" href="<?php echo esc_url(self::direct_chat_url()); ?>"
				target="_blank" rel="noopener noreferrer" aria-describedby="clonable-support-chat-info" data-clonable-support-chat>
				<span class="dashicons dashicons-format-chat" aria-hidden="true"></span><?php esc_html_e('Clonable support chat', 'clonable'); ?>
			</a>
		</div>
		<?php
	}

	/**
	 * Direct Crisp chat URL.
	 *
	 * @return string
	 */
	public static function direct_chat_url(): string {
		return 'https://go.crisp.chat/chat/embed/?website_id=' . rawurlencode(self::CRISP_WEBSITE_ID);
	}

	/**
	 * Print which data goes to Crisp.
	 *
	 * @param array{email: string, source: string} $chat_email result of chat_email().
	 * @return void
	 * @link https://developer.wordpress.org/reference/functions/esc_html__/
	 */
	private static function render_shared_data(array $chat_email): void {
		switch ($chat_email['source']) {
			case 'clonable':
				printf(
					/* translators: %s: email address of the Clonable account. */
					esc_html__("On click, your Clonable account email address (%s) and name, your WordPress user name and email, this site's domain and the plugin, WordPress and PHP versions are shared with Crisp, and Crisp sets cookies for the chat.", 'clonable'),
					esc_html($chat_email['email'])
				);
				break;
			case 'wordpress':
				printf(
					/* translators: %s: email address of the logged-in WordPress user. */
					esc_html__("On click, your email address (%s), this site's domain and the plugin, WordPress and PHP versions are shared with Crisp, and Crisp sets cookies for the chat.", 'clonable'),
					esc_html($chat_email['email'])
				);
				break;
			default:
				esc_html_e("On click, this site's domain and the plugin, WordPress and PHP versions are shared with Crisp, and Crisp sets cookies for the chat.", 'clonable');
		}
	}

	/**
	 * Config for chat script.
	 *
	 * @return array<string, string>
	 * @link https://developer.wordpress.org/reference/functions/wp_get_current_user/
	 * @link https://developer.wordpress.org/reference/functions/get_bloginfo/
	 * @link https://developer.wordpress.org/reference/functions/is_email/
	 */
	private static function config(): array {
		$chat_email = self::chat_email();
		$account    = self::clonable_account();
		$wp_user    = wp_get_current_user();
		$wp_email   = (string) $wp_user->user_email;

		return array(
			'websiteId'      => self::CRISP_WEBSITE_ID,
			'workflowId'     => self::CRISP_WORKFLOW_ID,
			'pluginVersion'  => (string) CLONABLE_VERSION,
			'wpVersion'      => (string) get_bloginfo('version'),
			'phpVersion'     => self::php_version(),
			'site'           => self::site_domain(),
			'email'          => $chat_email['email'],
			'emailSource'    => $chat_email['source'],
			'nickname'       => $account['name'] ?? '',
			'clonableSiteId' => self::site_prop('id'),
			'wpUserEmail'    => is_email($wp_email) ? $wp_email : '',
			'wpUserName'     => (string) $wp_user->display_name,
			'locale'         => self::chat_locale(),
		);
	}

	/**
	 * Chat email: Clonable account, else WP user, else none.
	 *
	 * @return array{email: string, source: string}
	 * @link https://developer.wordpress.org/reference/functions/wp_get_current_user/
	 * @link https://developer.wordpress.org/reference/functions/is_email/
	 */
	private static function chat_email(): array {
		$account_email = self::clonable_account()['email'] ?? '';
		if ($account_email !== '') {
			return array(
				'email'  => $account_email,
				'source' => 'clonable',
			);
		}

		$wp_email = (string) wp_get_current_user()->user_email;
		if (is_email($wp_email)) {
			return array(
				'email'  => $wp_email,
				'source' => 'wordpress',
			);
		}

		return array(
			'email'  => '',
			'source' => '',
		);
	}

	/**
	 * Clonable account per API key. Failure cached 1 h: API call is synchronous.
	 *
	 * @return array{email?: string, name?: string}
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @link https://developer.wordpress.org/reference/functions/get_transient/
	 * @link https://developer.wordpress.org/reference/functions/set_transient/
	 */
	private static function clonable_account(): array {
		$api_key = get_option('clonable_api_key');
		if (!is_string($api_key) || $api_key === '') {
			return array();
		}

		$transient = self::ACCOUNT_TRANSIENT_PREFIX . substr(md5($api_key), 0, 12);
		if (isset(self::$accounts[$transient])) {
			return self::$accounts[$transient];
		}

		$account = get_transient($transient);
		if (!is_array($account)) {
			$account = self::fetch_account();
			set_transient($transient, $account, $account === array() ? HOUR_IN_SECONDS : 12 * HOUR_IN_SECONDS);
		}

		self::$accounts[$transient] = $account;
		return $account;
	}

	/**
	 * Get account from Clonable API. Never throws.
	 *
	 * @return array{email?: string, name?: string}
	 * @link https://developer.wordpress.org/reference/functions/is_email/
	 * @link https://developer.wordpress.org/reference/functions/sanitize_text_field/
	 */
	private static function fetch_account(): array {
		try {
			$response = ApiService::get_user();
			$code     = (int) $response->get_code();
			if ($code !== 200) {
				return array();
			}
			$body = $response->get_response();
		} catch (Throwable) {
			return array();
		}

		$user = (is_array($body) && is_array($body['user'] ?? null)) ? $body['user'] : null;
		if ($user === null) {
			return array();
		}

		$email = is_string($user['email'] ?? null) ? trim($user['email']) : '';
		$name  = is_string($user['name'] ?? null) ? sanitize_text_field($user['name']) : '';

		return array(
			'email' => is_email($email) ? $email : '',
			'name'  => $name,
		);
	}

	/**
	 * PHP version without distro suffix.
	 *
	 * @return string
	 */
	private static function php_version(): string {
		return PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
	}

	/**
	 * Chat language from WP user language: nl_NL gives nl. No two-letter code: empty, Crisp picks.
	 *
	 * @return string
	 * @link https://developer.wordpress.org/reference/functions/get_user_locale/
	 */
	private static function chat_locale(): string {
		$language = strtolower(explode('_', (string) get_user_locale())[0]);
		return preg_match('/^[a-z]{2}$/', $language) ? $language : '';
	}

	/**
	 * Clonable site domain, else home_url() host.
	 *
	 * @return string
	 * @link https://developer.wordpress.org/reference/functions/home_url/
	 * @link https://developer.wordpress.org/reference/functions/wp_parse_url/
	 */
	private static function site_domain(): string {
		$domain = self::site_prop('domain');
		if ($domain !== '') {
			return $domain;
		}

		$host = wp_parse_url(home_url(), PHP_URL_HOST);
		return is_string($host) ? $host : '';
	}

	/**
	 * @param string $prop key in clonable_site option.
	 * @return string
	 */
	private static function site_prop(string $prop): string {
		$site  = ClonableConfig::get_site();
		$value = $site ? ($site->get_all_props()[$prop] ?? '') : '';
		return is_scalar($value) ? (string) $value : '';
	}
}
