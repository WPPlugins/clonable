<?php

namespace Clonable\Views;

interface SectionedViewInterface {
	/**
	 * The method that will be used the render the content
	 * of the tab page
	 *
	 * @param string|null $section
	 *
	 * @return void
	 */
	public function render(?string $section): void;

	/**
	 * The description at the top of the tab page.
	 * Is only used when the render_form function of the Forms trait is invoked.
	 *
	 * @return void does not return just echos
	 */
	public function description();

	public function attach_sections(array $sections);

	public function default_section();
}
