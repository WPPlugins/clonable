/**
 * Keep Fomantic dropdowns in Alpine x-for tables in sync with Alpine data.
 */
(function () {
    const DROPDOWN_SETTINGS = { fullTextSearch: true };
    const watched = new WeakSet();

    // Get x-model expression of input
    function modelExpression(input) {
        const attribute = Array.from(input.attributes).find(function (attr) {
            return attr.name === 'x-model' || attr.name.startsWith('x-model.');
        });
        return attribute ? attribute.value : null;
    }

    function syncDropdowns(container) {
        if (!window.jQuery || !jQuery.fn.dropdown) return;

        jQuery(container).find('.ui.dropdown').each(function () {
            const input = Array.from(this.querySelectorAll('input[type="hidden"]')).find(modelExpression);
            if (!input) return; // Not bound to Alpine data

            const $dropdown = jQuery(this);
            if (!$dropdown.data('module-dropdown')) {
                $dropdown.dropdown(DROPDOWN_SETTINGS);
            }

            const value = Alpine.evaluate(input, modelExpression(input));
            const expected = value === null || value === undefined ? '' : String(value);
            const shown = $dropdown.find('.menu .item.active').attr('data-value') || '';
            if (shown === expected) return;

            const hasItem = $dropdown.find('.menu .item').filter(function () {
                return this.getAttribute('data-value') === expected;
            }).length > 0;

            if (expected !== '' && hasItem) {
                $dropdown.dropdown('set selected', expected);
            } else {
                $dropdown.dropdown('clear');
            }
        });
    }

    // Observe rows of x-for table, sync once after Alpine changed them.
    function watchTable(template) {
        const container = template.parentElement;
        if (!container || watched.has(container)) return;
        watched.add(container);

        let pending = false;
        new MutationObserver(function () {
            if (pending) return;
            pending = true;
            // Wait until Alpine finished row scopes + bindings.
            Alpine.nextTick(function () {
                pending = false;
                syncDropdowns(container);
            });
        }).observe(container, { childList: true });

        if (window.jQuery) {
            jQuery(function () {
                syncDropdowns(container);
            });
        }
    }

    document.addEventListener('alpine:initialized', function () {
        document.querySelectorAll('template[x-for]').forEach(watchTable);
    });
})();

document.addEventListener('alpine:init', () => {
    Alpine.data('languageTags', (languageTags) => ({
        languageTagData: languageTags,
        init() {
            if (languageTags == null) {
                // if the language tags are empty, use some decent default
                this.languageTagData = {
                    version: 2,
                    data: {
                        original: {
                            domain: window.location.hostname,
                            langcode: 'nl-nl',
                            original_subfolder: "/",
                            clone_subfolder: "/",
                            include: true
                        },
                        clones: []
                    }
                }
            }
        },
        addRow() {
            let data = {
                domain: "",
                langcode: "",
                original_subfolder: "/",
                clone_subfolder: "/",
            }
            this.languageTagData.data.clones.push(data);
        },
        removeRow(index) {
            this.languageTagData.data.clones.splice(index, 1);
        }
    }));

    Alpine.data('languageSwitcher', (languages) => ({
        languages: languages ?? [],
        addRow() {
            let data = {
                clonableLocaleCode: "de_DE",
                clonableDisplayLanguage: "German (Germany)",
                clonableUrl: "https://",
            }
            this.languages.push(data);
        },
        removeRow(index) {
            this.languages.splice(index, 1);
        },
        selectFlag(index, locale, display) {
            this.languages[index].clonableLocaleCode = locale;
            this.languages[index].clonableDisplayLanguage = display;
        }
    }));

    Alpine.data('wooCommerceAllowedOrigins', (allowedOrigins) => ({
        origins: allowedOrigins ?? [],
        addRow() {
            this.origins.push("")
        },
        removeRow(index) {
            this.origins.splice(index, 1);
        },
    }))

    // Price per clone. Fixed rows. Percentage can never be < -99, no upper bound.
    Alpine.data('clonablePricePerClone', (rows) => ({
        rows: rows ?? [],
        // Comma = decimal point (0,95 = 0.95). Mirrors Functions::parse_decimal().
        toNumber(value) {
            return Number(String(value ?? '').trim().replace(',', '.'));
        },
        normalize(index) {
            const value = this.toNumber(this.rows[index].percentage);
            this.rows[index].percentage = Number.isFinite(value)
                ? Math.max(-99, Math.round(value * 100) / 100)
                : 0;
        },
        // Fixed ending: 2 decimals, null if not > 0. 
        normalizeEnding(index) {
            const value = this.toNumber(this.rows[index].ending);
            this.rows[index].ending = Number.isFinite(value) && value > 0
                ? Math.round(value * 100) / 100
                : null;
        },
    }))
})