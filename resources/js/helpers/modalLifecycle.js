/** One Bootstrap 4 runtime, with reversible portals for Vue-owned dialogs. */
export function installModalLifecycle(app, router, win = window) {
    if (win.__kainatModalLifecycle) return win.__kainatModalLifecycle;
    const $ = win.jQuery || win.$;
    if (!$?.fn?.modal?.Constructor?.VERSION?.startsWith('4.')) return null;
    const doc = win.document;
    const portals = new Map();
    let scrollSnapshot = null;
    let tearingDown = false;

    function rememberScroll() {
        if (scrollSnapshot) return;
        scrollSnapshot = [doc.body, ...doc.querySelectorAll('.fixed-top, .fixed-bottom, .is-fixed, .sticky-top')]
            .map(element => ({ element, padding: element.style.paddingRight, margin: element.style.marginRight }));
    }

    function syncStack() {
        let level = 0;
        for (const [element] of portals) {
            const instance = $(element).data('bs.modal');
            element.style.zIndex = String(1050 + level * 20);
            if (instance?._backdrop) instance._backdrop.style.zIndex = String(1040 + level * 20);
            level++;
        }
        if (portals.size) {
            doc.body.classList.add('modal-open');
            const last = [...portals.keys()].pop();
            const instance = $(last).data('bs.modal');
            if (instance?._isShown && instance._config.focus) instance._enforceFocus();
        } else if (scrollSnapshot) {
            doc.body.classList.remove('modal-open');
            for (const { element, padding, margin } of scrollSnapshot) {
                element.style.paddingRight = padding;
                element.style.marginRight = margin;
            }
            scrollSnapshot = null;
        }
    }

    function restore(element) {
        const entry = portals.get(element);
        if (!entry) return;
        portals.delete(element);
        element.style.zIndex = entry.zIndex;
        if (entry.anchor.isConnected) entry.anchor.replaceWith(element);
        else element.remove();
        syncStack();
    }

    function dispose(element) {
        const instance = $(element).data('bs.modal');
        // Cancel pending transition handlers before disposing; their timers may
        // otherwise call back into an instance whose element is now null.
        $(element).off('bsTransitionEnd').off('.modalLifecycleClose');
        $(element).find('.modal-dialog').off('bsTransitionEnd');
        if (instance?._backdrop) $(instance._backdrop).off('bsTransitionEnd').remove();
        if (instance) instance.dispose();
        element.classList.remove('show');
        element.style.display = 'none';
        element.setAttribute('aria-hidden', 'true');
        element.removeAttribute('aria-modal');
        restore(element);
    }

    const prototype = $.fn.modal.Constructor.prototype;
    const hide = prototype.hide;
    prototype.hide = function (event) {
        // Bootstrap ignores hide during the opening animation. Queue it instead
        // so a quick click on X/Close or the backdrop is not silently lost.
        if (this._isTransitioning && this._isShown && this._element) {
            event?.preventDefault();
            $(this._element).off('shown.bs.modal.modalLifecycleClose').one('shown.bs.modal.modalLifecycleClose', () => hide.call(this));
            return;
        }
        return hide.call(this, event);
    };

    $(doc).on('show.bs.modal.modalLifecycle', '.modal', function (event) {
        if (event.target !== this || event.isDefaultPrevented() || portals.has(this)) return;
        rememberScroll();
        const anchor = doc.createComment('modal-origin');
        this.before(anchor);
        portals.set(this, { anchor, zIndex: this.style.zIndex });
        doc.body.appendChild(this);
        // Bootstrap creates its backdrop after emitting show.bs.modal.
        Promise.resolve().then(() => {
            if (!portals.has(this)) return;
            const instance = $(this).data('bs.modal');
            if (!instance?._isShown && !instance?._isTransitioning) restore(this);
            else syncStack();
        });
    });
    $(doc).on('hide.bs.modal.modalLifecycle', '.modal', function (event) {
        if (!tearingDown && this.dataset.modalBusy === 'true') event.preventDefault();
    });
    $(doc).on('shown.bs.modal.modalLifecycle', '.modal', syncStack);
    $(doc).on('hidden.bs.modal.modalLifecycle', '.modal', function (event) {
        if (event.target === this) restore(this);
    });

    function cleanup(root = null) {
        tearingDown = true;
        try {
            for (const [element, { anchor }] of [...portals]) {
                if (!root || root === element || root.contains?.(anchor) || root.contains?.(element)) dispose(element);
            }
        } finally { tearingDown = false; }
    }

    // Put nodes back before Vue removes its page, avoiding stale IDs, old event
    // handlers and backdrops when a user revisits the same page.
    app.mixin({ beforeUnmount() { if (this.$el) cleanup(this.$el); } });
    router.afterEach((to, from, failure) => {
        if (!failure && to.fullPath !== from.fullPath) cleanup();
    });
    const observer = new win.MutationObserver(() => {
        for (const [element, { anchor }] of [...portals]) {
            if (!anchor.isConnected) dispose(element);
        }
    });
    observer.observe(doc.body, { childList: true, subtree: true });
    win.__kainatModalLifecycle = { cleanup };
    return win.__kainatModalLifecycle;
}
