<?php

namespace Clonable\Traits;

use Clonable\Views\SectionedViewInterface;

trait HasSections {
	public function attach_sections(array $sections): void {
		$this->sections = $sections;
	}

	public function render_sections(string $current_section, array $sections) {
		$get_data              = wp_unslash($_GET);
		$existing_query_filter = "?page={$get_data['page']}&tab={$get_data['tab']}&section=";
		$last                  = array_key_last($sections);
		?>
			<ul class="subsubsub" style="display: block">
				<?php foreach ($sections as $slug => $name) : ?>
					<li>
						<?php if ($slug === $current_section) : ?>
							<a class="current" href="<?php echo ($existing_query_filter . $slug); ?>">
								<?php echo $name; ?>
							</a>
						<?php else : ?>
							<a href="<?php echo ($existing_query_filter . $slug); ?>">
								<?php echo $name; ?>
							</a>
						<?php endif ?>

						<?php
						if ($slug !== $last) {
							echo '|';}
						?>
					</li>
				<?php endforeach; ?>
			</ul>
			<br class="clear"/>
		<?php
	}

	public function section(?string $section): string {
		$default_section = $this->default_section();
		return ($section === null ? $default_section : $section);
	}

	public function filter_sections(array $fields, ?string $section): array {
		if ($this instanceof SectionedViewInterface) {
			$default_section = $this->default_section();
			$section         = ($section === null ? $default_section : $section);
			return array_filter(
				$fields,
				function ($field) use ($section, $default_section) {
					$field_section = $field['section'] ?? $default_section;
					return $field_section === $section;
				}
			);
		}

		// When this method is used inside a class that does not implement the SectionedViewInterface
		// we can just return the original fields
		return $fields;
	}
}
