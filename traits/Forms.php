<?php

namespace Clonable\Traits;

use Clonable\Routes\Router;

/**
 * Class with common render functions for forms inside views.
 */
trait Forms {

	/**
	 * Renders the actual form for the Clonable plugin with the correct CSRF fields and submit button.
	 *
	 * @param $page string name of the settings section that should be rendered, often called the page.
	 * @return void echos out the form
	 */
	public function render_form($page, $button_name = '') {
		?>
		<div>
			<form method="post" action="">
				<?php
				settings_fields('clonable_options');
				do_settings_sections($page);
				submit_button($button_name ?? 'Submit', 'primary', 'submit', true);
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Renders the actual form for the Clonable plugin with the correct CSRF fields and submit button.
	 *
	 * @param $page string name of the settings section that should be rendered, often called the page.
	 * @param $id string the id of the form, used for JavaScript purposes
	 * @return void echos out the form
	 */
	public function render_javascript_form($page, $id, $button_text = 'register') {
		?>
		<div>
			<form id="<?php echo esc_attr($id); ?>" action="">
				<?php
				settings_fields('clonable_options');
				do_settings_sections($page);
				?>
				<button type="submit" class="button button-primary"><?php echo esc_html($button_text); ?></button>
			</form>
		</div>
		<?php
	}

	/**
	 * Renders the $fields variables from a Model object.
	 *
	 * @param $page string name of the settings section that should be created, often called the page.
	 * @param $fields array the fields that should be created for the page, given as an associative array. These fields should have the following format:
	 * <pre>
	 * "id_of_the_field" => [
	 *      "render" => "render_function_in_the_view",
	 *      "name" => "Visual name in the view",
	 *      "setting" => "wordpress_option_name"
	 * ]</pre>
	 * @param $title string the title of the settings, this get displayed at the top of the page.
	 * @return void registers the settings inside a setting_section.
	 */
	public function render_fields($page, $fields, $title, $description = 'description') {
		$section = $page . '_section';
		$title   = $this->append_beta_badge($title);
		add_settings_section($section, $title, array($this, $description), $page);

		foreach ($fields as $id => $field) {
			if (!empty($field['setting'])) {
				register_setting('clonable_options', $field['setting']);
			}
			$callback        = (is_callable([$this, $field['render']]) ? $field['render'] : 'render_method_not_found');
			$hide_field      = (isset($field['hidden']) && $field['hidden']);
			$extra_arguments = array('class' => (($hide_field) ? 'hidden' : ''));
			$description     = ($field['description'] ?? null);
			$experimental    = ($field['experimental'] ?? false);

			$hide_when_disabled = ($field['hide_when_disabled'] ?? null);
			if ($hide_when_disabled) {
				// Check if the option communicated by the hide_when_disabled is enabled (on), if not, skip the field
				$enabled = get_option($hide_when_disabled, 'off') == 'on';
				if (!$enabled) {
					continue;
				}
			}

			add_settings_field($id, $this->render_title($field['name'], $description, $experimental), array($this, $callback), $page, $section, $extra_arguments);
		}
	}

	/**
	 * Appends a [BETA] badge to a section title when the currently active route is flagged as beta.
	 * The active route is derived from the request's tab slug; the beta flag lives in the Router config.
	 *
	 * @param string $title the section title.
	 * @return string the title, with the beta badge appended when applicable.
	 */
	private function append_beta_badge(string $title): string {
		$tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';

		if (Router::is_beta($tab)) {
			$title .= ' <span class="beta">[BETA]</span>';
		}

		return $title;
	}

	/**
	 * Function for creating the title of a form field.
	 *
	 * @param $name string the name of the fields.
	 * @param $description string|null an optional description for the field
	 * @return string returns the html of the title.
	 */
	public function render_title($name, $description, $experimental = false) {
		$name_addition = '';
		if ($experimental) {
			$name_addition = '&nbsp;<span style="color: red">(Experimental)</span>';
		}

		if ($description != null) {
			$info_mark = "<div class='clonable-info-wrapper'> 
                <span class='clonable-info-description'>$description</span>
                <span class='dashicons dashicons-info clonable-info-mark'></span>
            </div>";
			return "<div class='clonable-setting-title'>" . $name . $name_addition . $info_mark . '</div>';
		}
		return $name . $name_addition;
	}

	/**
	 * Function used when a render function is not found.
	 *
	 * @return void prints out a span tag
	 */
	public function render_method_not_found() {
		echo '<span>Could not render field associated with this setting</span>';
	}

	/**
	 * Renders a checkbox field. Also renders an error when it occurs.
	 *
	 * @param $name string the name attribute of the checkbox
	 * @param $description string|null an optional description.
	 * @return void echos out the checkbox.
	 */
	public function create_checkbox($name, $default = 'off') {
		$option = get_option($name, $default);
		echo '<label>';
		echo "<input type='checkbox' name='" . esc_attr($name) . "'" . esc_attr(($option == 'on') ? 'checked' : '') . ' />';
		echo '</label>';
		$this->render_error($name);
	}

	/**
	 * Renders a color input field. Also renders an error when it occurs.
	 *
	 * @param $name string the name attribute of the color input
	 * @param $default string the default color
	 * @param $description string|null an optional description.
	 * @return void echos out the color field
	 */
	public function create_color_field($name, $default, $description = null) {
		$option = get_option($name, $default);
		echo "<input id='" . esc_attr($name) . "' name='" . esc_attr($name) . "' placeholder='color...' type='color' value='" . esc_attr($option) . "'>";
		$this->render_error($name);
	}

	/**
	 * Renders a select input field. Also renders an error when it occurs.
	 * Use this for general options fields
	 *
	 * @param $name string the name attribute of the select input
	 * @param $values string[] the options of the checkbox.
	 * @param $description string|null an optional description.
	 * @return void echos out the select field
	 */
	public function create_select($name, $values, $description = null) {
		$this->create_select_element(true, $name, $values);
	}

	/**
	 * Renders a select input field.
	 * Use this when you want to work around the get_option field
	 *
	 * @param $field_name string name and id of the select field
	 * @param $default string the default value of the select
	 * @param $values array the possible values of the select
	 * @return void echos out the select field
	 */
	public function create_default_select($field_name, $default, $values) {
		$this->create_select_element(false, $field_name, $values, $default);
	}

	private function create_select_element($use_option, $name, $values, $default = '') {
		if ($use_option) {
			$option = get_option($name, $values[array_key_first($values)]);
		} else {
			$option = $default;
		}

		echo "<select id='" . esc_attr($name) . "' name='" . esc_attr($name) . "'>";
		foreach ($values as $value => $name) {
			$visual = ($name ?? $value);
			if ( (string) $option === (string) $value) {
				echo "<option value='" . esc_attr($value) . "' selected>" . esc_html($visual) . '</option>';
			} else {
				echo "<option value='" . esc_attr($value) . "'>" . esc_html($visual) . '</option>';
			}
		}
		echo '</select>';
		if ($use_option) {
			$this->render_error($name);
		}
	}

	public function create_multiselect($name, $values) {
		$this->create_multiselect_element(true, $name, $values);
	}

	public function create_default_multiselect($name, $default, $values) {
		$this->create_multiselect_element(false, $name, $values, $default);
	}

	private function create_multiselect_element($use_option, $name, $values, $default = []) {
		if ($use_option) {
			$selected = get_option($name, $default);
			if (!is_array($selected)) {
				$selected = (array) $selected;
			}
		} else {
			$selected = (array) $default;
		}

		echo "<select style=\"min-width: 400px;\" id='" . esc_attr($name) . "' name='" . esc_attr($name) . "[]' multiple>";
		foreach ($values as $value => $label) {
			$visual = ($label ?? $value);
			if (in_array($value, $selected, true)) {
				echo "<option value='" . esc_attr($value) . "' selected>" . esc_html($visual) . '</option>';
			} else {
				echo "<option value='" . esc_attr($value) . "'>" . esc_html($visual) . '</option>';
			}
		}
		echo '</select>';
		if ($use_option) {
			$this->render_error($name);
		}
	}


	/**
	 * Renders all the errors for a field generated by the add_settings_error function.
	 * Renders a <li> for each error inside a <ul> element.
	 *
	 * @param $setting string the name of the setting
	 * @return void echos out the error list.
	 */
	public function render_error($setting) {
		$errors = get_settings_errors($setting);
		if ($errors != null) {
			echo "<br/><ul style='color: red'>";
			foreach ($errors as $id => $error) {
				echo '<li>' . esc_html($error['message']) . '</li>';
			}
			echo '</ul>';
		}
	}
}
