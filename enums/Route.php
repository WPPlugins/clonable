<?php

namespace Clonable\Enums;

enum Route: string {
	case Setup             = 'setup';
	case Dashboard         = 'dashboard';
	case LanguageTag       = 'language-tag';
	case LanguageSwitcher  = 'language-switcher';
	case Woocommerce       = 'woocommerce';
	case MultiCurrency     = 'multi-currency';
	case EmailTranslations = 'email-translations';
	case Exclusions        = 'exclusions';
	case Search            = 'search';
	case Settings          = 'settings';
}
