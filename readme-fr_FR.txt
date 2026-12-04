===== Clonable - Traduire un site Woocommerce / WordPress. Multilingue en 5 minutes. ===
Contributors : clonable
Tags : traductions, traduire, multilingue, clonable, seo
Requires at least: 5.0
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 2.16.0
License: GPL v2 or later

Traduisez et maintenez vos sites Web multilingues en toute transparence. Accélérez et simplifiez votre internationalisation avec Clonable.

== Description ==
L'internationalisation en ligne sans tracas :  Accélérez et simplifiez vos processus de traduction. Votre site Web multilingue est mis à jour automatiquement.

= Le défi =
La traduction d'un site WordPress / Woocommerce peut s'avérer à la fois coûteuse et chronophage. Au-delà de l'effort de traduction initial, une maintenance continue est essentielle pour s'assurer que la version traduite reste à jour avec le nouveau contenu. Par conséquent, les traductions sont souvent négligées après leur création initiale, malgré le potentiel substantiel des marchés étrangers.

= Notre solution =
Nous vous présentons Clonable, une solution révolutionnaire pour les propriétaires de sites web WordPress. Clonable permet de créer sans effort des "clones" de vos sites Web WordPress, en veillant à ce qu'ils soient toujours synchronisés avec la version originale. Toute modification apportée au site d'origine est instantanément répercutée sur le clone, ce qui réduit considérablement les coûts de maintenance. Avec Clonable, vous pouvez générer un clone de site web en seulement 5 minutes, ce qui réduit considérablement les délais de mise sur le marché.

= Caractéristiques principales =
1. Amélioration du référencement : Notre plugin ajoute de manière transparente des balises de langue à la section d'en-tête de toutes vos pages. Cela garantit que vos clones et le site d'origine sont liés de manière appropriée pour une meilleure performance SEO. Cette fonctionnalité s'étend aux clones traduits et non traduits et prend également en charge les clones de sous-dossiers.
2. Intégration sans effort des sous-dossiers : Clonable vous permet d'incorporer sans effort un clone dans un sous-dossier de votre site web, éliminant ainsi le besoin de configurations techniques complexes au sein de WordPress.
3. Un sélecteur de langue convivial : Clonable offre également un sélecteur de langue intuitif, permettant aux utilisateurs de naviguer sans effort entre les différentes langues disponibles sur votre site Web.
4. Prise en charge de Woocommerce pour faciliter le suivi des conversions dans différentes langues.

== Installation ==
Vous aurez besoin d'un [compte Clonable] (https://app.clonable.net/register) pour utiliser le plugin. Lorsque vous avez connecté avec succès le plugin à votre compte Clonable, les paramètres se synchronisent automatiquement avec votre installation WordPress.
synchroniseront automatiquement avec votre installation WordPress.

Si les paramètres ne sont pas synchronisés correctement, vous pouvez le faire manuellement en cliquant sur le bouton 'Sync with Clonable' sur la page des paramètres généraux du plugin.

== Changelog ==
v2.16.0
Support chatbox inclusion on the Clonable settings pages within WordPress admin
Syncing with Clonable no longer re-adds languages removed from the language switcher
Some small CMS area bugfixes
Language switcher bugfix

v2.15.1
Language switcher stylesheet modifications
Language switcher CMS section layout modifications
Custom language switcher CSS survives plugin updates
Custom language switcher CSS fixes
Search index caching fix for subfolder clones

v2.15.0
Clonable Multilingual Search: optional post type, categories and tags per search result, including WooCommerce brands and product attributes
Optional expandable search field 
Large search indexes on clones are translated and cached in parts; the part size is adjustable in the advanced search settings
Subfolder clones load a cached search index directly 
Some small improvements and bugfixes

v2.14.1
Email and PDF invoice translations use the new Clonable Translations API
Some small improvements

v2.14.0
Price per clone for WooCommerce: percentage markup or discount per clone, also applied in price filters and Clonable Multilingual Search
Optional upward rounding of adjusted WooCommerce product prices per clone (decimals, whole numbers, tens or a fixed ending)
Built-in WP Rocket support: subfolder and subdomain clones get their own page cache
Various small bug fixes 

v2.13.7
Language switcher source URL and hreflang output modifications
Language switcher settings reorganised into tabs, including a new Styling tab with custom CSS support
Removed !important declarations from freakflags.css so flag styling can be overridden
Various small bug fixes
Optional dropdown icon next to the language switcher toggle

v2.13.6
Optional customer location based on clone for WooCommerce, more reliable clone ID and origin on orders, and fixes for menus, product exclusions, search and WordPress 7.0.

v2.13.5
Inclusion of the X-Forwarded-For header for subfolder proxy.

v2.13.4
Handle connection problems between WordPress and Clonable differently.

v2.13.3
Bugfixes for email translations

v2.13.2
Bug fixes and small improvements.

v2.13.1
Clonable Multilingual Search improvements

v2.13.0
Support for Clonable's new and faster URL Translation API

v2.12.1
Bugfixes related to search and woocommerce

v2.12.0
Addition of translated search feature

v2.11.0
Additional post exclusion possibilities for clones
Improved support for Aelia Currency Switcher

v2.10.2
Clonable language switcher improvements
Some bugfixes

v2.10.1
Fixed multicurrency view bug

v2.10.0
Improved multi-currency support.
Fixed checkout redirect compatiblity with Woocommerce HPOS.

v2.9.8
Clonable language switcher CMS section improvements and some small front-end changes

v2.9.7
WooCommerce email translation improvements for WC block checkout

v2.9.6
Clonable language switcher improvements

v2.9.5
Clonable language switcher improvements

v2.9.4 
Support for locally set languages in Clonable Language Switcher

v2.9.3
Problems with default emails when clonable email translations are turned off.

v2.9.2
Bugfix PHP versions lower that 8.0

v2.9.1
Fixed bug with checkout coutry field

v2.9.0
New WooCommerce email translations.
Configure translated emails for your WooCommerce store, including the invoices.

v2.8.2
Fixed bug with default country

v2.8.1
Fixed bug for new customers

v2.8.0
New language switcher
Default checkout countries
Clonable dashboard page improvments
Hide admin UI on clones

v2.7.7
Improve handling of empty file uploads

v2.7.6
Improve handling of nested file uploads

v2.7.5
Add connectivity checks when determining which IP version to use.

v2.7.4
Improved file uploads for subfolder clones.

v2.7.3
Improved support for IPv6 on hosts with Curl version < 7.34.0 (dec 2013).
Fixed warning about a script being enqueued too early.

v2.7.2
Improved form handling for subfolders.

v2.7.1
Added IPv6 compatibility

v2.7.0
Improved compatibility with caching plugins

v2.6.2
Added extra return filters hooks for WooCommerce.

v2.6.1
Fixed a warning with parsing of custom currencies.

v2.6.0
Added ability to override currencies for specific target regions.

v2.5.6
Added extra null check for WooCommerce service to resolve issues with the WP-CLI
Added the option to remove the trailing slash for the language tag subfolders

v2.5.5
Added WordPress CLI check in the WooCommerce service

v2.5.4
Fixed problems with null byte files

v2.5.3
Fixed deprecation warnings for implicitly nullable parameters types: https://wiki.php.net/rfc/deprecate-implicitly-nullable-types
Added support for optional files in multipart/form-data forms

v2.5.2
Added new multi-currency cookie compatibility script

v2.5.1
Fixed backward compatibility.

v2.5.0
Added new global function and hooks:
- action "clonable_before_page_translation": Gets fired just before the page gets sent to Clonable.
- action "clonable_after_page_translation": Get fired when the translated page is retrieved from Clonable, just before the page renders.
- global function: "clonable_current_domain()" which return the current clonable domain and subfolder.

Added option to change the site origin in de plugin.

v2.4.1
Fixed include_once problem in non-debug mode.

v2.4.0
Added support for WordPress 6.8.
- Integration with the [multi-currency](https://wordpress.org/plugins/woo-multi-currency/) plugin.
- Integration with [WP Super Cache](https://nl.wordpress.org/plugins/wp-super-cache/).

v2.3.4
Fixed forwarding for file uploads.

v2.3.3
Improved api errors

v2.3.2
Improved session storage system.
Improved visibility of input validation errors

v2.3.1
Support for non-trailing slash subfolder clones.
Fix for undefined sessions.

v2.3.0
Compatibility with WooCommerce High-Performance Order Storage

v2.2.8
Bug fix: externally managed subfolders

v2.2.7
Ajax url improvements for WooCommerce.
Added experimental feature for WordPress shortcodes.

v2.2.6
Bug fix: timeouts

v2.2.5
Improve circuit breaker logic

v2.2.4
Fix bug with incorrect saving location in language tags.

v2.2.3
Fixed bug with dropdown in language tag settings.

v2.2.2
Embedded videos into the plugin.
Added language-only options to the language tags

v2.2.1
Circuit breaker sensitivity improvements.

v2.2.0
Added support for WordPress 6.6 and bumped the minimum version for PHP.
Added circuit breaker for subfolder communication with Clonable.
Added settings window for enabling and disabling specific services.

v2.1.16
Better default values for Clonable options.
Added option to get the locale of the clones using the WordPress get_locale() function.
Bugfix: Disabled proxy loop for sites with multiple subfolders.

v2.1.15
Performance improvements for API communication

v2.1.14
Bugfix: Debounce algorithm fix
Bumped tested up to version

v2.1.13
Bugfix: Solved problem with Norwegian flag that could not be selected for the language switcher.

v2.1.12
Bug fix

v2.1.11
Support for site_url and home_url with a subdirectory.

v2.1.10
Performance improvements for the admin interface.

v2.1.9
Bugfix: Fixed mismatch in 'sync with Clonable' button for domains that use www. Added a notification system for better insights into background tasks. Improved stability for internal hooks.

v2.1.8
Bugfix: Read user data correctly when the content-type is multipart/form-data

v2.1.7
Bugfix: Fixed redirect behaviour for subfolder clones.

v2.1.6
Translation improvements for subfolder clones.

v2.1.5
Bugfixes and performance improvements.

v2.1.4
Bugfix: handle HTTP methods differently and fixed invalid content length header.

v2.1.3
Bugfix: edge case with the Mollie payment provider and domain-based clones causing indirect redirects

v2.1.2
Better support for error tracing with subfolder config errors.
Fixed formatting error.

v2.1.1
Bug fix

v2.1.0
Several bug fixes
Improved support for WooCommerce:
- Added product exclusions for WooCommerce products.
- Improved conversion tracking for subfolder clones.
- Clarified existing Analytics/WooCommerce modules.

v2.0.7
Bug fix in language tags setting screens in combination with some performance plug-ins

v2.0.6
Bug fix in setup
Updated to WordPress 6.4 compatibilty level

v2.0.5
Performance improvements.

v2.0.4
Fixed a bug for the input of the original site, where the input was not correctly sanitized.

v2.0.3
Fixed a bug where some function names could conflict with other plugins.

v2.0.2
Fixed several bugs in the language tag translations

v2.0.1
Fixed a bug where api keys error were not handled correctly during the site connection.
Added a button for disconnecting the Clonable plugin.

v2.0.0
New major version of the plugin.
- Added language switcher settings.
- Added connection to the control panel.
- Improved usability of the language tag settings.
- Added registration process for new users.
- Added automatic subfolder configuration for subfolder clones.

v1.3.0
Added option to turn off url translation for language tags.

v1.2.4:
Fixed a bug where an empty domain field would be seen as invalid input.

v1.2.3:
Fixed visitors not returning to the cart page when payment was cancelled while using Mollie.

v1.2.2:
Fix crash on some installations when trying to detect whether woocommerce is installed or not.

v1.2.1:
Add compatibility with Mollie Payment Gateway.

v1.2.0:
Add integration with Woocommerce for easier conversion tracking on cloned sites.

v1.1.2:
Improved cache hit rate and tweaked backoff algorithm.

v1.1.1:
Fix a crash when saving the settings

v1.1.0:
Use translated versions of url's in language tags

v1.0.2:
Fix compatibility with Wordpress 6.0
Fix incorrect language tags in some cases

v1.0.1:
Fix compatibility with Wordpress < 5.9

v1.0.0:
Initial release
