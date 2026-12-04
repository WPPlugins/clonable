<?php

namespace Clonable\Views;

use Clonable\Helpers\Html;
use Clonable\Helpers\Locales;
use Clonable\Helpers\Session;
use Clonable\Models\LanguageSwitcher;
use Clonable\Traits\Forms;
use Clonable\Traits\HasSections;

class LanguageSwitcherView implements SectionedViewInterface {

	use Forms;
	use HasSections;

	private array $sections = [];

	public function render(?string $section): void {
		Html::include_fomantic_dropdown();
		Html::include_alpine();
		Html::include_css('clonable-thumbnails.css', CLONABLE_VERSION);

		$resolved_section = $this->section($section);
		$fields           = $this->filter_sections(LanguageSwitcher::$fields, $section);
		$this->render_sections($resolved_section, $this->sections);
		$this->render_fields(LanguageSwitcher::PAGE, $fields, 'Language switcher Settings');
		$this->render_form(LanguageSwitcher::PAGE);
	}

	/**
	 * Tab for fields without a 'section' key, and the tab shown when the URL has none.
	 * The controller passes the same value to validate_fields(), so saving a tab only touches its own fields.
	 */
	public function default_section(): string {
		return LanguageSwitcher::DEFAULT_SECTION;
	}

	public function description() {

		echo '<p style="max-width: 75%">Configure the Clonable language switcher to match your site\'s design and placement needs.
            The language switcher can be displayed as a floating widget, embedded anywhere via shortcode,
            added to traditional WordPress menus, or inserted into Gutenberg block navigations.
            Use the options below to configure its appearance. For customized language representations, set the <a href="' . esc_url(admin_url('admin.php?page=clonable&tab=language-switcher&section=languages')) . '" style="text-decoration: underline; cursor: pointer;">language customization table</a>.
            <br>For additional floating language switcher settings and analytics, visit the
            <a href="https://app.clonable.net/sites" target="_blank">Clonable dashboard</a>.</p>';
	}

	public function show_flag_field() {
		$this->create_checkbox('clonable_show_flag');
	}

	public function rounded_flag_field() {
		$this->create_checkbox('clonable_rounded_flag');
	}

	public function show_text_field() {
		$this->create_checkbox('clonable_show_text');
	}

	public function show_country_code_field() {
		$this->create_checkbox('clonable_show_country_code');
	}

	public function render_cls_shortcode() {
		echo do_shortcode('[clonable_language_switcher]');
	}

	public function background_color_field() {
		$this->create_color_field('clonable_background_color', '#ffffff', 'test');
	}

	public function background_hover_color_field() {
		$this->create_color_field('clonable_hover_background_color', '#efefef');
	}

	public function show_dropdown_icon_field() {
		$this->create_checkbox('clonable_language_switcher_show_dropdown_icon', 'off');
	}

	public function disable_language_switcher_styles() {
		$this->create_checkbox('clonable_disable_language_switcher_styles');
	}

	public function clonable_language_switcher_enable_custom_styles_field(): void {
		$this->create_checkbox('clonable_language_switcher_enable_custom_styles', 'off');
	}

	/**
	 * Textarea for the custom switcher CSS. Hidden while custom styles are off.
	 * Shows the input of a failed save (Session::old()), else the saved CSS,
	 * else the default stylesheet as a starting point.
	 *
	 * @link https://developer.wordpress.org/reference/functions/get_option/
	 * @link https://developer.wordpress.org/reference/functions/plugin_dir_path/
	 * @link https://developer.wordpress.org/reference/functions/esc_attr/
	 * @link https://developer.wordpress.org/reference/functions/esc_textarea/
	 */
	public function clonable_language_switcher_custom_styles_field(): void {
		$custom_styles_enabled = get_option('clonable_language_switcher_enable_custom_styles', 'off') === 'on';
		if (!$custom_styles_enabled) {
			return;
		}

		$css_path = plugin_dir_path(__DIR__) . 'assets/css/clonable-language-switcher.css';
		$default  = file_exists($css_path) ? (string) file_get_contents($css_path) : '';

		$value = Session::old('clonable_language_switcher_custom_styles', $default);

		// if empty, use default
		if (empty(trim($value))) {
			$value = $default;
		}

		$name = 'clonable_language_switcher_custom_styles';
		echo '<textarea name="' . esc_attr($name) . '" rows="20" style="width:100%;max-width:700px;font-family:monospace;font-size:13px;">' . esc_textarea( (string) $value) . '</textarea>';
		$this->render_error($name);
	}

	public function size_field() {
		$this->create_select(
			'clonable_size',
			array(
				'sm' => 'small',
				'md' => 'medium',
				'lg' => 'large',
			)
		);
	}

	public function position_field() {
		$this->create_select(
			'clonable_position',
			array(
				'bottom-left'  => 'Bottom left',
				'bottom-right' => 'Bottom right',
			)
		);
	}

	/**
	 * Language table, edited client-side by the Alpine component languageSwitcher().
	 * Rows are {clonableLocaleCode, clonableDisplayLanguage, clonableUrl}; the hidden input posts
	 * them as JSON to clonable_langswitch_data, validated by
	 * LanguageSwitcherController::clonable_language_switcher_items_validate() (URLs must use https://).
	 * After a failed save, Session::old() returns the submitted JSON instead of the stored option.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_unslash/
	 * @link https://developer.wordpress.org/reference/functions/esc_js/
	 * @link https://developer.wordpress.org/reference/functions/esc_attr/
	 * @link https://developer.wordpress.org/reference/functions/esc_html/
	 */
	public function languages_field() {
		$option = Session::old('clonable_langswitch_data');
		if (isset($_SERVER)) {
			$server_data = wp_unslash($_SERVER);
		}
		$domain = ($server_data['SERVER_NAME'] ?? '');
		?>
		<p id="clonable_langswitch_data">In the table below you can add your languages for the language switcher. There are a few rules for adding the languages:</p>
		<ul>
			<li>1: Domain names should always start with "https://".</li>
			<li>2: We recommend adding the current site to the language switcher (https://<?php echo esc_html($domain); ?>)</li>
			<li>3: The flag is the flag of the country you want the languge switcher to show.</li>
			<li>4: The text is the text of the language you want to show. For example: "de" or "german".</li>
			<li>5: Removing a clone language here also hides it from the shortcode and menu language switchers. When the table is empty, all clone languages are shown.</li>
		</ul>
		<div class="wrap">
			<div x-data="languageSwitcher(<?php echo esc_js($option); ?>)">
				<!-- hidden input field for submitting the json value -->
				<label for="clonable_langtag_data"></label>
				<input x-model="JSON.stringify(languages)" name="clonable_langswitch_data" id="clonable_langswitch_data" style="display: none" />
				<!-- Display data -->
				<table class="wp-list-table wide-fat striped" style="width: 75%">
					<thead>
						<tr>
							<th>Flag</th>
							<th>Text</th>
							<th>Domain</th>
							<th style="width: 25px">Actions</th>
						</tr>
					</thead>
					<tbody>
						<template x-for="(language, index) in languages" :key="index">
							<tr>
								<td>
									<div class="field">
										<div class="ui search selection dropdown" style="width: 75%">
											<input x-model="languages[index].clonableLocaleCode" type="hidden">
											<i class="dropdown icon"></i>
											<div class="default text mt-0.5"></div>
											<div class="menu">
												<?php
												foreach (Locales::filter_regions() as $language) {
													?>
													<div @click="selectFlag(index, '<?php echo esc_attr($language['locale']); ?>', '<?php echo esc_attr($language['display_country']); ?>')"
														class="item" data-value="<?php echo esc_attr($language['locale']); ?>">
														<i class="fflag-<?php echo esc_attr($language['region']); ?> fflag ff-sm" style="margin-right: 0.5rem; margin-bottom: 0.125rem"></i>
														<?php echo esc_html($language['display_country']) . ' <small>(' . esc_attr($language['locale']) . ')</small>'; ?>
													</div>
													<?php
												}
												?>
											</div>
										</div>
									</div>
								</td>
								<td><input type="text" x-model="languages[index].clonableDisplayLanguage" style="width: 100%" /></td>
								<td><input type="text" x-model="languages[index].clonableUrl" style="width: 100%" /></td>
								<td style="width: 25px">
									<div style="display: flex; justify-content: space-around">
										<button type="button" style="display: flex; justify-content: center; align-items: center;" class="button" @click="removeRow(index)">
											<span class="dashicons dashicons-trash"></span>
										</button>
									</div>
								</td>
							</tr>
						</template>
					</tbody>
				</table>

				<button type="button" class="button action" @click="addRow">Add another language</button>
			</div>
		</div>
		<?php
		$this->render_error('clonable_langswitch_data');
	}

	public function enable_language_switcher_field() {
		$file = plugin_dir_url(__DIR__) . 'images/language-switcher-thumbnail.png';
		?>
		<div class="thumbnail-container clonable-lan-switch-demo-thumb">
			<a href="https://youtu.be/MteYDXdBkTw" target="_blank">
				<img src="<?php echo esc_url($file); ?>" class="thumbnail smaller"
					alt="Configure the language switcher thumbnail" />
			</a>
			<p>Need help setting up the language switcher?</p>
			<p>Watch our instruction video!</p>
		</div>
		<?php
			$this->create_checkbox('clonable_enable_language_switcher');
	}

	public function shortcode_info_element() {
		?>
		<div style="display:inline-block; max-width:700px; background-color:#f9f9f9; padding:15px;">
			<strong>Shortcode</strong><br>
			You can use the <a style="text-decoration:none;" href="#" onclick="navigator.clipboard.writeText('[clonable_language_switcher]'); var el = this; el.textContent='Copied!'; setTimeout(function(){ el.innerHTML='&lt;strong&gt;[clonable_language_switcher]&lt;/strong&gt;'; }, 1500); return false;" style="cursor:pointer;"><strong>[clonable_language_switcher]</strong></a> shortcode to display the language switcher anywhere on your site. Note: the shortcode requires either the <em>Show flags</em> or <em>Show text</em> option to be enabled.<br>
			<hr style="margin: 15px 0; border-top-color:#efefef;" />
			<strong>Inclusion in traditional WordPress menu</strong><br>
			Traditional WordPress menu management can be found <a href="<?php echo esc_url(admin_url('nav-menus.php')); ?>" target="_blank"><strong>here</strong></a>. A Clonable language switcher menu item can be added to any WordPress menu from here. Note: this functionality requires either the Show flags or Show text option to be enabled.<br>
			<hr style="margin: 15px 0; border-top-color:#efefef;" />
			<strong>WordPress Block navigations</strong><br>
			WordPress block navigations (Gutenberg) can be found <a href="<?php echo esc_url(admin_url('edit.php?post_type=wp_navigation')); ?>" target="_blank"><strong>here</strong></a><br>
			A clonable language switcher can be added to any block menu by adding a submenu block to it having the class 'clonable-language-switcher'. Note: this functionality requires either the Show flags or Show text option to be enabled. In case the submenu block is not available, use a shortcode block with the <a style="text-decoration:none;" href="#" onclick="navigator.clipboard.writeText('[clonable_language_switcher]'); var el = this; el.textContent='Copied!'; setTimeout(function(){ el.innerHTML='&lt;strong&gt;[clonable_language_switcher]&lt;/strong&gt;'; }, 1500); return false;" style="cursor:pointer;"><strong>[clonable_language_switcher]</strong></a> shortcode to include the language switcher in your block navigation. <br>
		</div>
		<?php
	}
}
