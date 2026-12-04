=== Clonable - Översätt Woocommerce / WordPress-webbplats. Flerspråkig på 5 minuter. ===
Contributors: clonable
Tags: översättningar, översätta, flerspråkig, clonable, seo
Requires at least: 5.0
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 2.16.0
License: GPL v2 or later

Översätt och underhåll dina flerspråkiga webbplatser på ett smidigt sätt. Snabba upp och förenkla din internationalisering med Clonable.

== Description ==
Internationalisering online utan krångel:  Snabba upp och förenkla dina översättningsprocesser. Din flerspråkiga webbplats uppdateras automatiskt.

= Utmaningen =
Att översätta en WordPress/Woocommerce-webbplats kan vara både kostsamt och tidskrävande. Utöver det inledande översättningsarbetet krävs löpande underhåll för att se till att den översatta versionen är uppdaterad med nytt innehåll. Därför förbises eller försummas ofta översättningar efter att de har skapats, trots den stora potentialen på utländska marknader.

= Vår lösning =
Vi presenterar Clonable, en banbrytande lösning för WordPress-webbplatsägare. Clonable gör det möjligt att enkelt skapa "kloner" av dina WordPress-webbplatser, vilket säkerställer att de är konsekvent synkroniserade med originalversionen. Alla ändringar som görs på den ursprungliga webbplatsen återspeglas omedelbart i klonen, vilket avsevärt minskar underhållskostnaderna. Med Clonable kan du skapa en klonad webbplats på bara 5 minuter, vilket drastiskt minskar time-to-market.

= Viktiga funktioner =
1. SEO-förbättring: Vårt plugin lägger sömlöst till språktaggar i huvudsektionen på alla dina sidor. Detta säkerställer att dina kloner och den ursprungliga webbplatsen är korrekt länkade för förbättrad SEO-prestanda. Denna funktionalitet sträcker sig till både översatta och icke-översatta kloner och stöder även kloner av undermappar.
2. Enkel integration av undermappar: Clonable ger dig möjlighet att enkelt integrera en klon i en undermapp på din webbplats, vilket eliminerar behovet av komplexa tekniska konfigurationer inom WordPress.
3. Användarvänlig språkväxlare: Clonable erbjuder också en intuitiv språkväxlare som gör det möjligt för användare att enkelt navigera mellan de olika språk som finns tillgängliga på din webbplats.
4. Stöd för Woocommerce för enklare konverteringsspårning på olika språk.

== Installation ==
Du behöver ett [Clonable-konto](https://app.clonable.net/register) för att kunna använda pluginet. När du har anslutit pluginet till ditt Clonable-konto kommer inställningarna automatiskt att
automatiskt synkroniseras med din WordPress-installation.

Om inställningarna inte har synkroniserats korrekt kan du göra detta manuellt genom att trycka på knappen "Synkronisera med Clonable" på sidan för allmänna inställningar i insticksprogrammet.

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
Added support for WordPress 6.8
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
Stöd för kloner av undermappar med snedstreck utan efterföljande snedstreck.
Fix för odefinierade sessioner.

v2.3.0
Kompatibilitet med High-Performance Order Storage

v2.2.8
Bug fix: externally managed subfolders

v2.2.7
Förbättringar av Ajax url för WooCommerce.
Tillagd experimentell funktion för WordPress-kortkoder.

v2.2.6
Bug fix: timeouts

v2.2.5
Improve circuit breaker logic

v2.2.4
Åtgärdat fel med felaktig lagringsplats i språktaggar.

v2.2.3
Åtgärdat ett problem i språktaggarna för kloninställningarna

v2.2.2
Inbäddade videor i plugin-programmet.
Lagt till alternativ för endast språk till språktaggarna

v2.2.1
Förbättrad känslighet hos kretsbrytare.

v2.2.0
Lagt till stöd för WordPress 6.6 och höjt lägsta version för PHP.
Lagt till brytare för undermappskommunikation med Clonable.
Inställningsfönster för aktivering och inaktivering av specifika tjänster har lagts till.

v2.1.16
Bättre standardvärden för Clonable-alternativ.
Lagt till alternativ för att hämta klonernas språk med hjälp av WordPress get_locale()-funktionen.
Buggfix: Inaktiverad proxyslinga för webbplatser med flera undermappar.

v2.1.15
Prestandaförbättringar för API-kommunikation

v2.1.14
Buggfix: Debounce-algoritm fixad
Bumped testad upp till version

v2.1.13
Buggfix: Löste problem med norsk flagga som inte kunde väljas för språkväxlaren.

v2.1.12
Bug fix

v2.1.11
Stöd för site_url och home_url med en underkatalog.

v2.1.10
Prestandaförbättringar för admin-gränssnittet.

v2.1.9
Bugfix: Fixad felmatchning i knappen "Synkronisera med Clonable" för domäner som använder www. Lade till ett meddelandesystem för bättre insikter i bakgrundsuppgifter. Förbättrad stabilitet för interna krokar.

v2.1.8
Bugfix: Läs användardata korrekt när innehållstypen är multipart/form-data

v2.1.7
Bugfix: Fast omdirigeringsbeteende för kloner av undermappar.

v2.1.6
Förbättringar av översättningen för kloner av undermappar.

v2.1.5
Bugfixes och prestandaförbättringar.

v2.1.4
Bugfix: hanterar HTTP-metoder på olika sätt och fixade ogiltig innehållslängdsrubrik.

v2.1.3
Buggfix: Edge Case med betalningsleverantören Mollie och domänbaserade kloner som orsakar indirekta omdirigeringar

v2.1.2
Bättre stöd för felsökning vid konfigurationsfel i undermappar.
Fixat formateringsfel.

v2.1.1
Bug fix

v2.1.0
Flera buggfixar
Förbättrat stöd för WooCommerce:
- Lagt till produktundantag för WooCommerce-produkter.
- Förbättrad konverteringsspårning för kloner av undermappar.
- Förtydligande av befintliga Analytics/WooCommerce-moduler.

v2.0.7
Buggfix i inställningsskärmar för språktaggar i kombination med vissa prestandaplugins

v2.0.6
Buggfix i installationen
Uppdaterad till WordPress 6.4-kompatibilitetsnivå

v2.0.5
Prestandaförbättringar.

v2.0.4
Fixade en bugg för inmatningen på den ursprungliga webbplatsen, där inmatningen inte sanerades korrekt.

v2.0.3
Åtgärdat ett fel där vissa funktionsnamn kunde vara i konflikt med andra plugins.

v2.0.2
Flera buggar i översättningarna av språktaggar åtgärdade

v2.0.1
Åtgärdat ett fel där api-nycklar inte hanterades korrekt under anslutningen till webbplatsen.
Lade till en knapp för att koppla bort Clonable-pluginet.

v2.0.0
Ny huvudversion av pluginet.
- Lagt till inställningar för språkväxlare.
- Lagt till anslutning till kontrollpanelen.
- Förbättrad användbarhet för inställningarna för språktaggar.
- Lagt till registreringsprocess för nya användare.
- Lagt till automatisk undermappskonfiguration för undermappskloner.

v1.3.0
Lagt till alternativ för att stänga av url-översättning för språktaggar.

v1.2.4:
Fixade ett fel där ett tomt domänfält skulle ses som ogiltig inmatning.

v1.2.3:
Fixade besökare som inte återvände till kundvagnssidan när betalningen avbröts medan de använde Mollie.

v1.2.2:
Fixa krasch på vissa installationer när man försöker upptäcka om woocommerce är installerat eller inte.

v1.2.1:
Lägg till kompatibilitet med Mollie Payment Gateway.

v1.2.0:
Lägg till integration med Woocommerce för enklare konverteringsspårning på klonade webbplatser.

v1.1.2:
Förbättrad cache-träfffrekvens och finjusterad backoff-algoritm.

v1.1.1:
Fixa en krasch när du sparar inställningarna

v1.1.0:
Använd översatta versioner av webbadresser i språktaggar

v1.0.2:
Fixa kompatibilitet med Wordpress 6.0
Fixar felaktiga språktaggar i vissa fall

v1.0.1:
Fixa kompatibilitet med Wordpress < 5.9

v1.0.0:
Första utgåvan