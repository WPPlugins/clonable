// Expandable search field.
(function () {
    "use strict";

    const WIDGET = ".clonable-search-widget-wrapper.clonable-search-expandable";
    const TOGGLE = "[data-clonable-search-toggle]";
    const OPEN_CLASS = "is-expanded";
    const VIEWPORT_MARGIN = 16;

    // Measure --csw-expand-width in px.
    function wantedWidth(widget) {
        const probe = document.createElement("span");
        probe.style.cssText = "position:absolute;visibility:hidden;pointer-events:none;height:0;width:var(--csw-expand-width,320px)";
        widget.appendChild(probe);
        const width = probe.getBoundingClientRect().width;
        probe.remove();
        return width || 320;
    }

    // Pick side and cap width to the room there.
    function place(widget, toggle) {
        const rect = toggle.getBoundingClientRect();
        const viewport = document.documentElement.clientWidth;
        const room = {
            right: viewport - rect.left - VIEWPORT_MARGIN,
            left: rect.right - VIEWPORT_MARGIN,
        };

        const rtl = getComputedStyle(widget).direction === "rtl";
        const preferred = rtl ? "left" : "right";
        const other = rtl ? "right" : "left";

        const direction = (room[preferred] < wantedWidth(widget) && room[other] > room[preferred]) ? other : preferred;

        widget.setAttribute("data-clonable-expand", direction);
        widget.style.setProperty("--csw-expand-available", Math.max(Math.floor(room[direction]), Math.ceil(rect.width)) + "px");
    }

    function isExpanded(widget) {
        return widget.classList.contains(OPEN_CLASS);
    }

    function setExpanded(widget, expanded) {
        const toggle = widget.querySelector(TOGGLE);
        if (!toggle) return;

        if (expanded) {
            place(widget, toggle);
        } else {
            // No focus in the hidden field.
            const active = document.activeElement;
            const panel = widget.querySelector(".clonable-search-expand-panel");
            if (active instanceof HTMLElement && panel && panel.contains(active)) active.blur();
        }

        widget.classList.toggle(OPEN_CLASS, expanded);
        toggle.setAttribute("aria-expanded", expanded ? "true" : "false");
    }

    function widgetOf(target) {
        return target instanceof Element ? target.closest(WIDGET) : null;
    }

    document.addEventListener("click", event => {
        const toggle = event.target instanceof Element ? event.target.closest(TOGGLE) : null;
        const widget = toggle ? toggle.closest(WIDGET) : null;
        if (!widget) return;

        event.preventDefault();

        const expand = !isExpanded(widget);
        setExpanded(widget, expand);

        if (expand) {
            const input = widget.querySelector("[data-clonable-search]");
            if (input) input.focus({ preventScroll: true });
        } else {
            toggle.focus({ preventScroll: true });
        }
    });

    document.addEventListener("keydown", event => {
        if (event.key !== "Escape") return;

        const widget = widgetOf(event.target);
        if (!widget || !isExpanded(widget)) return;

        setExpanded(widget, false);

        const toggle = widget.querySelector(TOGGLE);
        if (toggle) toggle.focus({ preventScroll: true });
    });

    // Capture: theme stopPropagation() can't block it.
    document.addEventListener("pointerdown", event => {
        document.querySelectorAll(WIDGET + "." + OPEN_CLASS).forEach(widget => {
            if (!(event.target instanceof Node) || !widget.contains(event.target)) setExpanded(widget, false);
        });
    }, true);

    document.addEventListener("focusout", event => {
        const widget = widgetOf(event.target);
        if (!widget || !isExpanded(widget)) return;

        const next = event.relatedTarget;
        if (next instanceof Node && !widget.contains(next)) setExpanded(widget, false);
    });

    let resizeFrame = 0;
    window.addEventListener("resize", () => {
        if (resizeFrame) return;

        resizeFrame = requestAnimationFrame(() => {
            resizeFrame = 0;
            document.querySelectorAll(WIDGET + "." + OPEN_CLASS).forEach(widget => {
                const toggle = widget.querySelector(TOGGLE);
                if (toggle) place(widget, toggle);
            });
        });
    });
})();
