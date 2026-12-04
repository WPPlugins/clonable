// Collect every nested string/number in meta value. Decoded JSON meta nests
// arbitrarily deep — shallow flat() misses those.
function flattenMetaValues(value, acc = []) {
    if (typeof value === 'string' || typeof value === 'number') {
        acc.push(String(value));
    } else if (Array.isArray(value)) {
        value.forEach((entry) => flattenMetaValues(entry, acc));
    } else if (value && typeof value === 'object') {
        Object.values(value).forEach((entry) => flattenMetaValues(entry, acc));
    }
    return acc;
}

// Fuse.js config: fields and their search weights.
const searchOptions = {
    includeScore: true,
    minMatchCharLength: 3,
    ignoreLocation: true,
    threshold: 0.3,
    keys: [
        { name: 'id', weight: 1 },
        { name: 'post_type', weight: 2 },
        { name: 'title', weight: 5 },
        { name: 'url', weight: 2 },
        { name: 'description_excerpt', weight: 3 },
        { name: 'short_description', weight: 3 },
        { name: 'categories.title', weight: 2 },
        { name: 'tags.title', weight: 2 },
        { name: 'sku', weight: 2 },
        // All meta values → searchable strings
        { name: 'meta', weight: 4, getFn: (post) => flattenMetaValues(post.meta) },
        // Flattened WooCommerce attribute values to make them searchable
        { name: 'attributes', weight: 2, getFn: (post) => Object.values(post.attributes || {}).flat() },
    ]
}

// Built once the index is fetched; requires fuse.js to be loaded first.
let fuse = null;

// Subfolder-clone path prefix (e.g. "/fi"), localized from PHP; "" on main/domain clones.
function cloneBasePath() {
    return (typeof clonableSearch !== "undefined" && clonableSearch.basePath) || "";
}

// Clone percentage. Index is cached per language, so it holds source prices; factor is
// localized per request and applied here. Mirrors PriceAdjustmentModule::filter_price().
// No rule: formatPrice() rounds to currency decimals.
function applyClonePrice(amount) {
    if (typeof clonableSearch === "undefined") return amount;

    const rule = clonableSearch.priceRounding;
    let factor = Number(clonableSearch.priceFactor);
    if (!Number.isFinite(factor)) factor = 1;

    // Rule also at 0% (factor 1).
    if (rule) return roundUpPrice(amount * factor, rule);

    return factor === 1 ? amount : amount * factor;
}

// Mirrors PriceRounding::round_up(): keep in sync.
// Up, in minor units; <= 0 unchanged.
function roundUpPrice(amount, rule) {
    if (!(amount > 0)) return amount;

    const decimals = Math.max(0, Number(rule.decimals) || 0);
    const scale = 10 ** decimals;
    const minor = Math.round(amount * scale);
    const step = roundingStep(decimals, String(rule.mode), rule.ending);
    if (step === null || minor <= 0) return minor / scale;

    if (rule.mode === "ending") {
        let candidate = Math.floor(minor / step) * step + Math.round(Number(rule.ending) * scale);
        if (candidate < minor) candidate += step;
        return candidate / scale;
    }

    return (Math.ceil(minor / step) * step) / scale;
}

// Step (or ending period) in minor units; null = invalid mode/ending.
function roundingStep(decimals, mode, ending) {
    const precisions = { "2": 2, "1": 1, "0": 0, "-1": -1 };
    if (Object.prototype.hasOwnProperty.call(precisions, mode)) {
        return 10 ** (decimals - Math.min(precisions[mode], decimals));
    }

    const value = Number(ending);
    if (mode !== "ending" || !(value > 0) || value >= 1000) return null;

    const scaled = value * 10 ** decimals;
    if (Math.abs(scaled - Math.round(scaled)) >= 1e-6) return null;

    const period = value < 1 ? 1 : 10 ** String(Math.floor(value)).length;
    return period * 10 ** decimals;
}

const SEARCH_ENDPOINT = "/wp-json/clonable/v1/search";

// Max parallel part fetches
const PART_CONCURRENCY = 2;

// Browsers refuse keepalive bodies over 64 KB
const KEEPALIVE_MAX_BYTES = 60000;

// Fetch the index; search works from the first part on.
async function initSearch() {
    try {
        await loadIndexPosts({ cache: "no-cache" }, addIndexPosts);
    } catch (error) {
        console.error("[Clonable] Search index fetch failed:", error);
    }
}

// Add arrived posts to the search, then rerun typed queries.
function addIndexPosts(posts) {
    if (!fuse) {
        fuse = new Fuse(posts, searchOptions);
    } else {
        posts.forEach(post => fuse.add(post));
    }

    document.querySelectorAll("[data-clonable-search]").forEach(searcher => {
        if (searcher.value.trim().length < 3) return;

        const container = searcher.closest(".clonable-search-widget-wrapper")?.querySelector("[data-clonable-search-results]");
        const closed = container?.hidden === true;
        handleSearch(searcher, { target: searcher });
        // Results the visitor closed stay closed.
        if (closed) setResultsHidden(searcher, true);
    });
}

// onPosts(posts) per arrived part (or once for a whole index).
async function loadIndexPosts(fetchOptions = { cache: "no-cache" }, onPosts = () => {}) {
    const direct = await fetchDirectIndex(fetchOptions);
    if (direct) {
        onPosts(direct);
        return direct;
    }

    const first = await fetchIndex("?parts=1", fetchOptions);
    const meta = first.data.clonable_search?.meta ?? {};
    const parts = Number(first.response.headers.get("X-Clonable-Search-Parts") ?? meta.parts);
    const build = first.response.headers.get("X-Clonable-Search-Build") ?? meta.build ?? "";

    if (!Number.isInteger(parts) || parts < 2 || build === "") {
        if (first.data.clonable_search?.error) console.warn("[Clonable] Search index:", first.data.clonable_search.error);
        captureIfAsked(first.response, first.data, "");
        const posts = first.data.clonable_search?.posts ?? [];
        onPosts(posts);
        return posts;
    }

    // Build in every request: rebuilt index = 409.
    const partQuery = (part) => "?part=" + part + "&build=" + encodeURIComponent(build);

    const results = [first.data.clonable_search?.posts ?? []];
    onPosts(results[0]);
    captureIfAsked(first.response, first.data, partQuery(1));

    // Failed part = gap.
    let next = 2;
    const worker = async () => {
        while (next <= parts) {
            const part = next++;
            try {
                const { response, data } = await fetchIndex(partQuery(part), fetchOptions);
                results[part - 1] = data.clonable_search?.posts ?? [];
                onPosts(results[part - 1]);
                captureIfAsked(response, data, partQuery(part));
            } catch (error) {
                console.error("[Clonable] Search index part " + part + " failed:", error);
            }
        }
    };
    await Promise.all(Array.from({ length: Math.min(PART_CONCURRENCY, parts - 1) }, worker));

    return results.filter(Array.isArray).flat();
}

// Subdomain clone: cached translated index straight from the main site. Null = load via the proxy.
async function fetchDirectIndex(fetchOptions) {
    let url = "";
    try {
        url = typeof clonableSearch !== "undefined" && clonableSearch.directIndex ? atob(clonableSearch.directIndex) : "";
    } catch (error) {
        return null;
    }
    if (!url) return null;

    try {
        const response = await fetch(url, { ...fetchOptions, credentials: "omit" });
        if (!response.ok) return null;

        const posts = (await response.json()).clonable_search?.posts;
        return Array.isArray(posts) ? posts : null;
    } catch (error) {
        return null;
    }
}

async function fetchIndex(query, fetchOptions) {
    const response = await fetch(SEARCH_ENDPOINT + query, fetchOptions);
    if (!response.ok) throw new Error("HTTP " + response.status);

    return { response, data: await response.json() };
}

// Post translated index (or part) back when the server asks.
function captureIfAsked(response, data, query) {
    if (response.headers.get("X-Clonable-Capture") === "1") {
        persistTranslatedIndex(data, query);
    }
}

// Send the (already proxy-translated) index back to WordPress for caching.
function persistTranslatedIndex(data, query = "") {
    const body = JSON.stringify(data);
    fetch(SEARCH_ENDPOINT + "/cache" + query, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body,
        cache: "no-cache",
        keepalive: new TextEncoder().encode(body).length < KEEPALIVE_MAX_BYTES,
    }).catch(() => { /* ignore */ });
}


function handleSearch(searchElement, event) {
    // Index still loading: addIndexPosts() reruns the query.
    if (!fuse) return;

    const query = (event?.target?.value || "").trim();
    if (!query) {
        // Emptied field: clear stale results (empty list hides via :empty).
        renderResult(searchElement, []);
        return;
    }

    const results = query.length > 2 ? fuse.search(query, { limit: 25 }) : [];

    renderResult(searchElement, results);
}

// Currency-format a price; plain 2-decimal fallback, "" for invalid (collapses via :empty).
function formatPrice(value, currency) {
    const raw = Number(value);
    if (!Number.isFinite(raw) || raw <= 0) return "";

    const amount = applyClonePrice(raw);

    if (currency) {
        try {
            return new Intl.NumberFormat(undefined, { style: "currency", currency }).format(amount);
        } catch (e) {
            // Invalid/unknown currency code — fall through to plain formatting.
        }
    }
    return amount.toFixed(2);
}

// The shortcode renders the labels as hidden page text so the
// Clonable proxy translates them on clones; empty map when the badge setting is off.
function readPostTypeLabels(widget) {
    const labels = new Map();
    widget.querySelectorAll("[data-clonable-post-type-labels] [data-post-type]").forEach(item => {
        labels.set(item.getAttribute("data-post-type"), item.textContent.trim());
    });
    return labels;
}

// Max chips per term group (categories / tags); 
const MAX_TERM_CHIPS = 3;

// Comma-separated widget attribute
function readAttributeSet(widget, attribute) {
    const value = widget.getAttribute(attribute) || "";
    return new Set(value.split(",").map(name => name.trim()).filter(Boolean));
}

const entityDecoder = document.createElement("textarea");
function decodeEntities(text) {
    if (!text.includes("&")) return text;
    entityDecoder.innerHTML = text;
    return entityDecoder.value;
}

function termChip(text) {
    const chip = document.createElement("span");
    chip.className = "clonable-search-result-term";
    chip.textContent = text;
    return chip;
}

function renderTermChips(element, terms, termOrder, hiddenTerms) {
    element.textContent = "";
    if (!Array.isArray(terms)) return;

    const names = [];
    terms
        .filter(term => term && typeof term.title === "string" && termOrder.has(term.taxonomy)
            && !hiddenTerms.has(term.taxonomy + ":" + term.id))
        .sort((a, b) => termOrder.get(a.taxonomy) - termOrder.get(b.taxonomy)) // Stable sort.
        .forEach(term => {
            const name = decodeEntities(term.title).trim();
            if (name && !names.includes(name)) names.push(name);
        });

    names.slice(0, MAX_TERM_CHIPS).forEach(name => element.appendChild(termChip(name)));

    const rest = names.slice(MAX_TERM_CHIPS);
    if (rest.length) {
        const more = termChip("+" + rest.length);
        more.classList.add("clonable-search-result-term-more");
        more.title = rest.join(", ");
        element.appendChild(more);
    }
}

// Show / hide a widget's results dropdown; content stays, so refocus brings it back.
function setResultsHidden(element, hidden) {
    const container = element.closest(".clonable-search-widget-wrapper")?.querySelector("[data-clonable-search-results]");
    if (container) container.hidden = hidden;
}

// Render results by cloning the widget's <template> once per row.
// https://developer.mozilla.org/en-US/docs/Web/HTML/Reference/Elements/template
function renderResult (searchElement, results) {

    const widget = searchElement.closest(".clonable-search-widget-wrapper");
    if (!widget) return;

    const template = widget.querySelector("template");
    if (!template) return;

    const resultsContainer = widget.querySelector("[data-clonable-search-results]");
    if (!resultsContainer) return;

    resultsContainer.innerHTML = "";
    resultsContainer.hidden = false;

    const postTypeLabels = readPostTypeLabels(widget);
    const termOrder = new Map([...readAttributeSet(widget, "data-clonable-term-taxonomies")].map((name, index) => [name, index]));
    const hiddenTerms = readAttributeSet(widget, "data-clonable-hidden-terms");

    results.forEach(({ item: searchRow }) => {
        const clone = document.importNode(template.content, true);

        Object.keys(searchRow).forEach(fieldname => {

            // Each field maps to a [data-<fieldname>] element in the template, if present.
            const renderedElement = clone.querySelector('[data-' + fieldname + ']');
            if (!renderedElement) return;

            const value = searchRow[fieldname];

            // url > href on every [data-url] anchor (text + image), leaving inner spans intact.
            // Prefix the subfolder-clone base path so links target the clone, not its root.
            if (fieldname === 'url') {
                const href = cloneBasePath() + value;
                clone.querySelectorAll('[data-url]').forEach(anchor => {
                    anchor.setAttribute('href', href);
                });
                return;
            }

            // Readable (translated) label, never the raw slug; unknown type = empty badge (hidden via :empty).
            if (fieldname === 'post_type') {
                renderedElement.textContent = postTypeLabels.get(value) || '';
                return;
            }

            // Term titles from the index (translated on clones) as chips, displayable taxonomies only.
            if (fieldname === 'categories' || fieldname === 'tags') {
                renderTermChips(renderedElement, value, termOrder, hiddenTerms);
                return;
            }

            // Images get the value as src; drop the <img> entirely when empty.
            if (renderedElement.tagName === 'IMG') {
                if (value) {
                    renderedElement.setAttribute('src', value);
                } else {
                    renderedElement.remove();
                }
                return;
            }

            // WooCommerce-only fields; absent on other post types (elements hidden via :empty).
            if (fieldname === 'sku') {
                renderedElement.innerText = value ? 'SKU: ' + value : '';
                return;
            }
            if (fieldname === 'price') {
                renderedElement.innerText = formatPrice(value, searchRow.currency);
                return;
            }
            if (fieldname === 'stock_quantity') {
                renderedElement.innerText =
                    (value === null || value === undefined || value === '')
                        ? ''
                        : value + ' in stock';
                return;
            }

            renderedElement.innerText = value;
        });

        resultsContainer.appendChild(clone);
    });
}

document.addEventListener("DOMContentLoaded", () => {
    // No widget on this page: skip the (potentially large) index fetch.
    const searchElements = document.querySelectorAll("[data-clonable-search]");
    if (searchElements.length === 0) return;

    searchElements.forEach(searcher => {
        searcher.addEventListener("input", e => handleSearch(searcher, e));
        searcher.addEventListener("change", e => handleSearch(searcher, e));

        // Back into the field reopens hidden results; click too, since a focused field gets no new focus event.
        searcher.addEventListener("focus", () => setResultsHidden(searcher, false));
        searcher.addEventListener("click", () => setResultsHidden(searcher, false));
        // Escape = keyboard counterpart of clicking outside.
        searcher.addEventListener("keydown", e => {
            if (e.key === "Escape") setResultsHidden(searcher, true);
        });
    });

    // Pointer down outside a widget hides its results. Capture phase: theme scripts calling
    // stopPropagation() can't block it. Inside the widget (input, results, scrollbar) stays open,
    // so clicks on results still land.
    document.addEventListener("pointerdown", event => {
        document.querySelectorAll(".clonable-search-widget-wrapper").forEach(widget => {
            if (!widget.contains(event.target)) setResultsHidden(widget, true);
        });
    }, true);

    // After the listeners: typing during the load searches once the first part is in.
    initSearch();
});

// -- BENCHMARK UTILITY --
// Run via "clonableSearchBenchmark('query')" in console
async function clonableSearchBenchmark(query = 'product', searchRuns = 100) {
    const KEYS = searchOptions.keys.map(k => k.name ?? k);

    // Fetch fresh data (bypass cache for accurate measurement)
    const fetchStart = performance.now();
    const list = await loadIndexPosts({ cache: "no-store" });
    const fetchTime = performance.now() - fetchStart;

    // Benchmark indexing
    const indexStart = performance.now();
    const testFuse = new Fuse(list, searchOptions);
    const indexTime = performance.now() - indexStart;

    // Benchmark search (average over multiple runs)
    const searchStart = performance.now();
    for (let i = 0; i < searchRuns; i++) {
        testFuse.search(query);
    }
    const searchTime = (performance.now() - searchStart) / searchRuns;

    const results = testFuse.search(query);

    console.group('[Clonable] Search benchmark');
    console.log('List size:    ' + list.length.toLocaleString() + ' items');
    console.log('Keys:         ' + KEYS.join(', '));
    console.log('Fetch time:   ' + fetchTime.toFixed(2) + 'ms');
    console.log('Index time:   ' + indexTime.toFixed(2) + 'ms');
    console.log('Search time:  ' + searchTime.toFixed(2) + 'ms (avg over ' + searchRuns + ' runs)');
    console.log('Results:      ' + results.length + ' matches for "' + query + '"');
    console.groupEnd();

    return { list, results, fetchTime, indexTime, searchTime };
}

window.clonableSearchBenchmark = clonableSearchBenchmark;