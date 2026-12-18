(() => {
    const root = document.documentElement;
    const sidebar = document.querySelector('#sidebar');
    const toggle = document.querySelector('#toggle');
    const theme = document.querySelector('#theme');
    const mobile = matchMedia('(max-width: 900px)');
    const dark = matchMedia('(prefers-color-scheme: dark)');
    const ranges = document.querySelector('.controls details');
    const followUp = document.querySelector('.incident-review select[name="follow_up"]');
    const times = document.querySelectorAll('time[data-relative]');
    if (times.length && Intl.RelativeTimeFormat) setupTimes(times);

    function setupTimes(elements) {
        const format = new Intl.RelativeTimeFormat('en');
        const offset = Number(document.body.dataset.now) * 1000 - Date.now();
        const tooltip = document.createElement('span');
        tooltip.id = 'exact-time';
        tooltip.setAttribute('role', 'tooltip');
        tooltip.hidden = true;
        document.body.append(tooltip);
        let current;

        function hide() {
            current?.removeAttribute('aria-describedby');
            current = null;
            tooltip.hidden = true;
        }

        function show(element) {
            hide();
            current = element;
            tooltip.textContent = element.dataset.exact;
            tooltip.hidden = false;
            element.setAttribute('aria-describedby', tooltip.id);
            position();
        }

        function position() {
            const rect = current.getBoundingClientRect();
            const left = rect.left + (rect.width - tooltip.offsetWidth) / 2;
            tooltip.style.left = Math.max(8, Math.min(left, window.innerWidth - tooltip.offsetWidth - 8)) + 'px';
            tooltip.style.top = (rect.top >= tooltip.offsetHeight + 8
                ? rect.top - tooltip.offsetHeight : rect.bottom) + 'px';
        }

        for (const element of elements) {
            element.dataset.exact = element.textContent;
            element.tabIndex = 0;
            for (const event of ['focus', 'pointerenter', 'click']) {
                element.addEventListener(event, () => show(element));
            }
            element.addEventListener('pointerleave', event => {
                if (current === element && event.relatedTarget !== tooltip && !element.matches(':focus')) hide();
            });
            element.addEventListener('blur', () => { if (current === element) hide(); });
        }
        tooltip.addEventListener('pointerleave', event => {
            if (event.relatedTarget !== current && current !== document.activeElement) hide();
        });
        document.addEventListener('pointerdown', event => {
            if (event.target !== current && event.target !== tooltip) hide();
        });
        document.addEventListener('keydown', event => { if (event.key === 'Escape') hide(); });
        document.addEventListener('scroll', () => {
            if (!current) return;
            // Tabbing down a long table can scroll the focused entry into view.
            const rect = current.getBoundingClientRect();
            if (current === document.activeElement && rect.bottom > 0 && rect.top < window.innerHeight) position();
            else hide();
        }, true);
        window.addEventListener('resize', hide);

        function refresh() {
            const now = Math.floor((Date.now() + offset) / 1000);
            for (const element of elements) {
                const delta = Date.parse(element.dateTime) / 1000 - now;
                const age = Math.abs(delta);
                const [unit, seconds] = age >= 86400 ? ['day', 86400] : age >= 3600 ? ['hour', 3600]
                    : age >= 60 ? ['minute', 60] : ['second', 1];
                const label = age < 1 ? 'just now' : format.format(Math.trunc(delta / seconds), unit);
                if (element.textContent !== label) element.textContent = label;
            }
        }
        refresh();
        window.setInterval(() => { if (!document.hidden) refresh(); }, 1000);
        document.addEventListener('visibilitychange', refresh);
    }

    document.querySelectorAll('.monitor-form').forEach(form => {
        const monitor = form.elements.namedItem('monitor');
        const invalid = form.querySelector('[aria-invalid="true"]');
        if (!monitor) {
            invalid?.focus();
            return;
        }
        const result = form.querySelector('.rule-preview');
        const minutes = form.querySelector('[data-recovery]');
        const recovery = form.querySelector('[data-health-recovery]');
        recovery.addEventListener('change', () => { minutes.value = recovery.value; });
        const restart = form.elements.namedItem('confirm_restart');
        if (restart || result) {
            form.addEventListener('input', event => {
                if (event.target === restart) return;
                if (restart) restart.checked = false;
                // Naming a suggested rule doesn't change its matches. Submitted drafts still require a fresh review.
                if (result?.hasAttribute('data-report-preview')
                    && ['name', 'description', 'severity', 'channels[]', 'cooldown', 'recovery'].includes(event.target.name)) return;
                if (result) result.hidden = true;
            });
        }
        const updateCapture = () => {
            const hint = form.querySelector('.capture-hint:not([hidden])');
            if (!hint || !hint.querySelector('.capture-info')) return;
            let warn = false;
            if (hint.dataset.minimum) {
                const duration = form.elements.namedItem('duration').valueAsNumber;
                warn = duration > 0 && duration < Number(hint.dataset.minimum);
            } else if (hint.dataset.levels) {
                const level = form.elements.namedItem('level').value;
                const severity = form.elements.namedItem('event_severity').value;
                warn = !Object.entries(JSON.parse(hint.dataset.levels)).some(([name, value]) =>
                    (!level || level === name) && (!severity || severity === value));
            }
            hint.querySelector('.capture-gap').hidden = !warn;
            hint.querySelector('.capture-info').hidden = warn;
        };
        const update = () => {
            form.querySelectorAll('[data-for]').forEach(part => {
                part.hidden = !part.dataset.for.split(' ').includes(monitor.value);
            });
            form.querySelectorAll('input, select, button').forEach(control => {
                control.disabled = control.hasAttribute('data-unavailable') || Boolean(control.closest('[hidden]'));
            });
            // Health rules treat every positive duration as enabled. Keep the saved
            // number so an unrelated edit or a round trip between types is lossless.
            if (minutes.validity.valid && minutes.valueAsNumber > 0) recovery.options[1].value = minutes.value;
            recovery.selectedIndex = minutes.valueAsNumber > 0 ? 1 : 0;
            minutes.name = recovery.disabled ? 'recovery' : '';
            recovery.name = recovery.disabled ? '' : 'recovery';
            form.elements.namedItem('event_name').required = monitor.value === 'missing';
            updateCapture();
        };
        update();
        form.querySelector('[aria-invalid="true"]:not(:disabled)')?.focus();
        monitor.addEventListener('change', update);
        form.addEventListener('input', updateCapture);
        window.addEventListener('pageshow', event => {
            if (event.persisted && restart) restart.checked = false;
            update();
        });
        result?.focus();
    });

    if (followUp) {
        const handoff = followUp.form.querySelector('.handoff');
        // The decision may have changed before this deferred script ran.
        let showError = followUp.querySelector('option[selected]')?.value === 'none_required'
            && Boolean(handoff.querySelector('[aria-invalid="true"]'));
        const updateHandoff = () => {
            const needed = followUp.value === 'handed_off';
            handoff.hidden = !needed && !showError;
            handoff.disabled = handoff.hidden;
            handoff.querySelectorAll('input').forEach(input => { input.required = needed; });
        };
        updateHandoff();
        followUp.addEventListener('change', () => {
            showError = false;
            updateHandoff();
        });
        window.addEventListener('pageshow', updateHandoff);
    }

    // Keep only form references in memory. Never persist an operator's draft.
    const unsaved = new Set();
    const beforeLeave = event => {
        event.preventDefault();
        event.returnValue = true;
    };
    const watch = (form, changed) => {
        if (changed) unsaved.add(form);
        else unsaved.delete(form);
        if (unsaved.size) window.addEventListener('beforeunload', beforeLeave);
        else window.removeEventListener('beforeunload', beforeLeave);
    };
    document.querySelectorAll('form.rule-form[method="post"]').forEach(form => {
        const edited = field => {
            if (field.type === 'checkbox') return field.checked !== field.defaultChecked;
            if (field.tagName === 'SELECT') {
                const initial = Array.from(field.options).findIndex(option => option.defaultSelected);
                return field.selectedIndex !== Math.max(0, initial);
            }
            return field.value !== field.defaultValue;
        };
        const changed = () => watch(form, form.hasAttribute('data-draft')
            || Array.from(form.querySelectorAll('input:not([type="hidden"]), select, textarea')).some(edited));
        form.addEventListener('input', changed);
        form.addEventListener('change', changed);
        window.addEventListener('pageshow', changed);
        changed();
    });

    const settings = document.querySelector('#monitoring-settings');
    if (settings) {
        const days = settings.querySelector('#retention_days');
        const autoPrune = settings.querySelector('#schedule_pruning');
        const choices = Array.from(settings.querySelectorAll('[data-current]'));
        const dependencies = settings.querySelectorAll('.preference-row .capture-switch[aria-describedby]');
        const confirmation = settings.querySelector('#confirm-retention');
        const checkbox = confirmation.querySelector('input');
        const update = () => {
            dependencies.forEach(control => {
                const note = document.getElementById(control.getAttribute('aria-describedby'));
                note.querySelector('strong').hidden = control.checked;
            });
            const shorter = !days.dataset.current || days.valueAsNumber < Number(days.dataset.current);
            const enabling = autoPrune.checked && autoPrune.dataset.current === '0';
            confirmation.hidden = !(shorter || enabling);
            checkbox.required = shorter || enabling;
            if (confirmation.hidden) checkbox.checked = false;
            const changed = choices.some(control => {
                const value = control.type === 'checkbox' ? String(Number(control.checked)) : control.value;
                return value !== control.dataset.current;
            });
            watch(settings, changed);
        };
        settings.addEventListener('input', event => {
            if (event.target === days || event.target === autoPrune) checkbox.checked = false;
            if (event.target === days) {
                const preview = document.querySelector('#retention-preview');
                if (preview) preview.hidden = true;
            }
            update();
        });
        window.addEventListener('pageshow', update);
        update();
    }

    const feedback = document.querySelector('#submit-status');
    let pending;
    const ready = () => {
        window.clearTimeout(pending);
        if (feedback) feedback.textContent = '';
        document.querySelectorAll('form[aria-busy]').forEach(form => form.removeAttribute('aria-busy'));
    };
    document.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        const form = event.target;
        if (form.hasAttribute('aria-busy')) {
            event.preventDefault();
            return;
        }
        const dirty = unsaved.has(form);
        watch(form, false);
        form.setAttribute('aria-busy', 'true');
        pending = window.setTimeout(() => {
            // A rule filter named "method" shadows HTMLFormElement.method.
            if (feedback) feedback.textContent = form.getAttribute('method') === 'post' ? 'Submitting…' : 'Loading…';
        }, 450);
        // A cancelled navigation may leave the current document open.
        window.setTimeout(() => {
            if (!form.hasAttribute('aria-busy')) return;
            ready();
            if (dirty) watch(form, true);
        }, 15000);
    });
    window.addEventListener('pageshow', ready);

    function read(key) {
        try { return localStorage.getItem('correlateops.' + key); } catch { return null; }
    }

    function save(key, value) {
        try { localStorage.setItem('correlateops.' + key, value); } catch { /* Session only. */ }
    }

    const setup = document.querySelector('[data-setup]');
    if (setup) {
        const key = 'setup.' + setup.dataset.setup;
        const dismiss = setup.querySelector('[data-dismiss-setup]');
        if (new URLSearchParams(location.search).get('setup') === '1') save(key, 'show');
        else setup.hidden = read(key) === 'dismissed';
        dismiss.hidden = false;
        dismiss.addEventListener('click', () => {
            save(key, 'dismissed');
            setup.hidden = true;
            const url = new URL(location.href);
            url.searchParams.delete('setup');
            if (url.hash === '#setup') url.hash = '';
            history.replaceState(history.state, '', url);
            const heading = document.querySelector('h1');
            heading.tabIndex = -1;
            heading.focus();
        });
    }

    function setTheme(mode) {
        const night = mode === 'dark' || (mode !== 'light' && dark.matches);
        root.dataset.theme = night ? 'dark' : 'light';
        theme.querySelector('use').setAttribute('href', night ? '#sun' : '#moon');
        theme.title = night ? 'Use light theme' : 'Use dark theme';
        theme.setAttribute('aria-label', theme.title);
    }

    function navigation(open) {
        root.classList.toggle('collapsed', !open);
        sidebar.hidden = mobile.matches && !open;
        toggle.setAttribute('aria-expanded', String(open));
    }

    const layout = () => navigation(!mobile.matches && read('nav') !== 'collapsed');
    layout();
    setTheme(read('theme'));
    theme.hidden = toggle.hidden = false;
    mobile.addEventListener('change', layout);
    dark.addEventListener('change', () => setTheme(read('theme')));
    toggle.addEventListener('click', () => {
        const open = root.classList.contains('collapsed');
        navigation(open);
        if (!mobile.matches) save('nav', open ? 'open' : 'collapsed');
        if (mobile.matches && open) sidebar.querySelector('nav a').focus();
    });
    theme.addEventListener('click', () => {
        setTheme(root.dataset.theme === 'dark' ? 'light' : 'dark');
        save('theme', root.dataset.theme);
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        if (ranges?.open) {
            ranges.open = false;
            ranges.querySelector('summary').focus();
        } else if (mobile.matches && !sidebar.hidden) {
            navigation(false);
            toggle.focus();
        }
    });
    document.addEventListener('click', event => {
        if (ranges?.open && !ranges.contains(event.target)) ranges.open = false;
        if (mobile.matches && !sidebar.contains(event.target) && !toggle.contains(event.target)) navigation(false);
    });
})();
