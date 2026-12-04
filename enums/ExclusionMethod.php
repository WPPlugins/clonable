<?php

namespace Clonable\Enums;

enum PostExclusionMethod: string {

	case RedirectHome = 'redirect_home';
	case Redirect404  = 'redirect_404';

	public function label(): string {
		return match ($this) {
			self::RedirectHome => 'Redirect excluded items to homepage of the original site',
			self::Redirect404 => 'Redirect excluded items to a 404 page',
		};
	}

	public function hook(object $context): void {
		match ($this) {
			self::RedirectHome => add_action('wp', [$context, 'item_exclusion_homepage_redirect']),
			self::Redirect404 => add_action('template_redirect', [$context, 'item_exclusion_return_404']),        };
	}
}
