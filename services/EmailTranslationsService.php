<?php

namespace Clonable\Services;

use Clonable\Enums\ContentType;
use Clonable\Helpers\Functions;
use Clonable\Helpers\TextTranslator;
use Clonable\Objects\MailHeaders;
use Clonable\Services\ClonableWooCommerceService;
use function is_string;
use function trim;
use const PREG_SPLIT_NO_EMPTY;

if (!defined('ABSPATH')) {
	exit; // Exit if accessed directly.
}

class EmailTranslationsService {
	private const OPT_ENABLED           = 'clonable_email_translations_enabled';
	private const OPT_EXCLUDED          = 'clonable_email_translations_excluded_addresses';
	private const OPT_HEADERS_BY_DOMAIN = 'clonable_email_headers_by_domain';
	private $currentOrderId             = null;

	/**
	 * True while WooCommerce sends an admin email; those stay untouched.
	 *
	 * @var bool
	 */
	private bool $sending_admin_email = false;

	/**
	 * Hook mail filters when email translations are on.
	 *
	 * @link https://developer.wordpress.org/reference/functions/add_filter/
	 * @link https://developer.wordpress.org/reference/functions/add_action/
	 */
	public function __construct() {
		if (!$this->emailTranslationsEnabled()) {
			return;
		}

		add_filter('wp_mail', [$this ,'translateMail'], 20, 1);
		add_filter('wp_mail_from', [$this ,'setMailFrom'], PHP_INT_MAX);
		add_filter('wp_mail_from_name', [$this ,'setMailSenderName'], PHP_INT_MAX);
		add_filter('option_woocommerce_email_header_image', [$this ,'setMailHeaderImage'], PHP_INT_MAX);
		add_action('phpmailer_init', [$this ,'override_phpmailer_sender'], PHP_INT_MAX);

		// Capture order ID for use in email translations (in case clone ID is not available in the request, e.g. for async emails)
		add_action('woocommerce_after_order_object_save', [$this ,'captureOrderFromSave'], 10, 1);

		// WooCommerce builds the headers right before wp_mail() and fires email_sent after it.
		add_filter('woocommerce_email_headers', [$this, 'detect_admin_email'], 10, 4);
		add_action('woocommerce_email_sent', [$this, 'reset_admin_email'], 10, 0);
	}

	/**
	 * Filter woocommerce_email_headers: flag admin emails. Headers unchanged.
	 *
	 * @param mixed $headers   Headers built by WC_Email::get_headers().
	 * @param mixed $email_id  WooCommerce email ID.
	 * @param mixed $wc_object Email object, e.g. the order.
	 * @param mixed $email     WC_Email instance.
	 * @return mixed
	 */
	public function detect_admin_email($headers, $email_id = null, $wc_object = null, $email = null) {
		$this->sending_admin_email = $email instanceof \WC_Email && !$email->is_customer_email();

		return $headers;
	}

	/**
	 * Action woocommerce_email_sent: WooCommerce send done.
	 */
	public function reset_admin_email(): void {
		$this->sending_admin_email = false;
	}

	public function captureOrderFromSave($order) {
		if ($order instanceof \WC_Order) {
			$order_id             = $order->get_id();
			$this->currentOrderId = $order_id;
		}
	}

	public function translateMail(array $args): array {
		$clone_id = $this->getCloneId();
		if (empty($clone_id)) {
			return $args;
		}

		if ($this->isRecipientExcluded($args)) {
			return $args;
		}

		$has_subject = isset($args['subject']) && is_string($args['subject']) && $args['subject'] !== '';
		if ($has_subject) {
			try {
				$args['subject'] = TextTranslator::translateText($args['subject'], $clone_id, ContentType::TEXT_PLAIN->value);
			} catch (\Throwable $e) {
				TextTranslator::log_debug('EmailTranslationsService subject translation error: ' . $e->getMessage());
			}
		}

		$has_message  = isset($args['message']) && is_string($args['message']) && $args['message'] !== '';
		$content_type = $has_message ? Functions::determine_content_type($args['message']) : null;
		if ($content_type !== null) {
			// Plain-text mails keep their line breaks: minify HTML only.
			$message = $content_type === ContentType::TEXT_HTML->value ? Functions::minify_html($args['message']) : $args['message'];
			try {
				$args['message'] = TextTranslator::translateText( (string) $message, $clone_id, $content_type);
			} catch (\Throwable $e) {
				TextTranslator::log_debug('EmailTranslationsService message translation error: ' . $e->getMessage());
			}
		}

		$header_info = $this->getMailSavedHeaders($clone_id);
		if ($header_info === null) {
			return $args;
		}

		// Check whether the user has entered a custom reply-to-address
		$reply_to_address = $header_info->reply_to;

		if ($reply_to_address !== null) {
			$headers           = $args['headers'] ?? [];
			$string_headers    = is_string($headers);
			$header_lines      = $string_headers ? preg_split('/\r\n|\n|\r/', $headers) : (is_array($headers) ? $headers : []);
			$headers           = [];
			$removing_reply_to = false;
			foreach ($header_lines as $line) {
				// Drop existing Reply-To fields, including any folded continuation lines.
				if ($removing_reply_to && preg_match('/^[ \t]/', $line)) {
					continue;
				}
				$removing_reply_to = preg_match('/^Reply-To\s*:/i', $line) === 1;
				if (!$removing_reply_to) {
					$headers[] = $line;
				}
			}
			$headers[]       = "Reply-To: $reply_to_address";
			$args['headers'] = $string_headers ? implode("\r\n", $headers) : $headers;
		}

		return $args;
	}

	public function setMailFrom(string $from): string {
		$clone_id = $this->getCloneId();
		if (empty($clone_id)) {
			return $from;
		}

		$header_info = $this->getMailSavedHeaders($clone_id);
		if ($header_info === null) {
			return $from;
		}

		return $header_info->from_address ?? $from;
	}

	public function setMailSenderName(string $name): string {
		$clone_id = $this->getCloneId();
		if (empty($clone_id)) {
			return $name;
		}

		$header_info = $this->getMailSavedHeaders($clone_id);
		if ($header_info === null) {
			return $name;
		}

		return $header_info->sender_name ?? $name;
	}

	public function setMailHeaderImage(string $image): string {
		$clone_id = $this->getCloneId();
		if (empty($clone_id)) {
			return $image;
		}

		$header_info = $this->getMailSavedHeaders($clone_id);
		if ($header_info === null) {
			return $image;
		}

		return $header_info->email_logo ?? $image;
	}

	/**
	 * Directly override the sender details on the PHPMailer instance.
	 * This helps ensure compatibility with SMTP plugins such as WP Mail SMTP.
	 *
	 * @param \PHPMailer PHPMailer instance
	 */
	public function override_phpmailer_sender($php_mailer) {
		$from_name  = $this->setMailSenderName($php_mailer->FromName);
		$from_email = $this->setMailFrom($php_mailer->From);

		// Override From Name
		if (!empty($from_name)) {
			$php_mailer->FromName = $from_name;
		}

		// Override From Email
		if (!empty($from_email)) {
			$php_mailer->From   = $from_email;
			$php_mailer->Sender = $from_email; // Also set Sender for better compatibility
		}

		// Set Reply-To if specified
		$clone_id    = $this->getCloneId();
		$header_info = $this->getMailSavedHeaders($clone_id);

		if ($header_info !== null) {
			if (isset($header_info->reply_to)) {
				try {
					$php_mailer->clearReplyTos();
					$php_mailer->addReplyTo($header_info->reply_to, $from_name);
				} catch (\Exception $e) {
					// Ignore invalid email address
				}
			}
		}

		// Ensure UTF-8 charset
		$php_mailer->CharSet = 'UTF-8';
	}

	private function getCloneId(): ?string {
		// No clone for admin emails: no translation, sender or Reply-To changes.
		if ($this->sending_admin_email) {
			return null;
		}

		$clone_id = isset($_POST['clonable_clone_id']) ? (string) $_POST['clonable_clone_id'] : null;
		if (!empty($clone_id)) {
			return $clone_id;
		}

		// Use the same order fallback for translation and all sender/header callbacks.
		if (!empty($this->currentOrderId)) {
			$order = wc_get_order($this->currentOrderId);
			if ($order instanceof \WC_Order) {
				$clone_id = $order->get_meta('clonable_clone_id', true);

				return !empty($clone_id) ? (string) $clone_id : null;
			}
		}

		return null;
	}

	private function emailTranslationsEnabled(): bool {
		return get_option(self::OPT_ENABLED, 'off') === 'on';
	}

	private function getHeadersByDomain(): array {
		$raw     = get_option(self::OPT_HEADERS_BY_DOMAIN, '[]');
		$decoded = json_decode( (string) $raw, true);

		return is_array($decoded) ? $decoded : [];
	}

	/**
	 * Retrieves the mail headers associated with a specific clone ID.
	 * The headers are fetched from a collection of headers organized by domain.
	 *
	 * @param string|null $clone_id The clone ID for which mail headers are to be retrieved.
	 *                              If null or empty, no headers will be returned.
	 *
	 * @return MailHeaders|null Mail headers if a match is found, or null if no match exists.
	 */
	private function getMailSavedHeaders(?string $clone_id): ?MailHeaders {
		if (empty($clone_id)) {
			return null;
		}

		foreach ($this->getHeadersByDomain() as $header_info) {
			if (!is_array($header_info)) {
				continue;
			}

			$header_clone_id = isset($header_info['clone_id']) ? trim( (string) $header_info['clone_id']) : '';
			if ($header_clone_id === $clone_id) {
				return new MailHeaders($header_info);
			}
		}

		return null;
	}

	private function isRecipientExcluded(array $args): bool {
		$option = get_option(self::OPT_EXCLUDED, '');
		if (!is_string($option) || $option === '') {
			return false;
		}

		$excluded = $this->parseLowercasedList($option);
		if ($excluded === []) {
			return false;
		}

		$to         = $args['to'] ?? null;
		$recipients = [];

		if (is_string($to) && $to !== '') {
			$recipients = preg_split('/[\s,;]+/', $to, - 1, PREG_SPLIT_NO_EMPTY) ?: [];
		} elseif (is_array($to)) {
			$recipients = $to;
		}

		foreach ($recipients as $recipient) {
			if (!is_string($recipient) || $recipient === '') {
				continue;
			}

			$recipientLower = Functions::lower($recipient);
			foreach ($excluded as $needle) {
				if ($needle !== '' && strpos($recipientLower, $needle) !== false) {
					return true;
				}
			}
		}

		return false;
	}

	private function parseLowercasedList(string $value): array {
		$parts = preg_split('/[\s,;]+/', $value, - 1, PREG_SPLIT_NO_EMPTY) ?: [];
		$out   = [];

		foreach ($parts as $part) {
			$part = trim( (string) $part);
			if ($part !== '') {
				$out[] = Functions::lower($part);
			}
		}

		return $out;
	}
}
