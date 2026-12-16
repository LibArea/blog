(function () {
    'use strict';

    var node = document.getElementById('consent-config');
    if (!node) {
        return;
    }

    var config;
    try {
        config = JSON.parse(node.getAttribute('data-consent') || '{}');
    } catch (e) {
        return;
    }
    if (!config || typeof config !== 'object') {
        return;
    }

    var cookieName = String(config.cookie || 'mts_consent');
    var maxAge = (Number(config.maxAgeDays) || 180) * 86400;
    var version = String(config.version || '1');
    var labels = config.labels || {};
    var policyUrl = typeof config.policyUrl === 'string' ? config.policyUrl : '';

    function readConsent() {
        var parts = document.cookie ? document.cookie.split('; ') : [];
        for (var i = 0; i < parts.length; i++) {
            var pos = parts[i].indexOf('=');
            if (pos < 0) {
                continue;
            }
            if (parts[i].slice(0, pos) !== cookieName) {
                continue;
            }
            try {
                var data = JSON.parse(decodeURIComponent(parts[i].slice(pos + 1)));
                if (data && String(data.v) === version) {
                    return { analytics: data.analytics === true };
                }
            } catch (e) {
                /* некорректная cookie — считаем, что решения нет */
            }
        }
        return null;
    }

    function writeConsent(analytics) {
        var value = encodeURIComponent(JSON.stringify({
            v: version,
            analytics: !!analytics,
            ts: Date.now()
        }));
        var cookie = cookieName + '=' + value + '; path=/; max-age=' + maxAge + '; SameSite=Lax';
        if (window.location.protocol === 'https:') {
            cookie += '; Secure';
        }
        document.cookie = cookie;
    }

    function fire(analytics) {
        try {
            window.dispatchEvent(new CustomEvent('consent:change', {
                detail: { analytics: !!analytics, version: version }
            }));
        } catch (e) {
            /* старый браузер без CustomEvent — аналитика прочитает cookie при загрузке */
        }
    }

    var current = readConsent();

    function el(tag, className, text) {
        var item = document.createElement(tag);
        if (className) {
            item.className = className;
        }
        if (typeof text === 'string') {
            item.textContent = text;
        }
        return item;
    }

    var overlay = null;
    var analyticsInput = null;
    var closeButton = null;

    function build() {
        overlay = el('div', 'consent-overlay');
        overlay.setAttribute('aria-hidden', 'true');

        var card = el('section', 'consent-card');
        card.setAttribute('role', 'dialog');
        card.setAttribute('aria-modal', 'false');
        card.setAttribute('aria-labelledby', 'consent-title');

        var head = el('div', 'consent-card__head');
        var title = el('h2', 'consent-card__title', labels.title || 'Cookies');
        title.id = 'consent-title';
        head.appendChild(title);

        closeButton = el('button', 'consent-close', '×');
        closeButton.type = 'button';
        closeButton.setAttribute('aria-label', labels.close || 'Close');
        closeButton.addEventListener('click', close);
        head.appendChild(closeButton);
        card.appendChild(head);

        card.appendChild(el('p', 'consent-card__text', labels.text || ''));

        var list = el('div', 'consent-options');

        var necessaryLabel = el('label', 'consent-option');
        var necessaryInput = el('input');
        necessaryInput.type = 'checkbox';
        necessaryInput.checked = true;
        necessaryInput.disabled = true;
        necessaryLabel.appendChild(necessaryInput);
        var necessaryBody = el('span', 'consent-option__body');
        necessaryBody.appendChild(el('span', 'consent-option__name', labels.necessary_title || 'Necessary'));
        necessaryBody.appendChild(el('span', 'consent-option__desc', labels.necessary_desc || ''));
        necessaryLabel.appendChild(necessaryBody);
        list.appendChild(necessaryLabel);

        var analyticsLabel = el('label', 'consent-option');
        analyticsInput = el('input');
        analyticsInput.type = 'checkbox';
        analyticsInput.id = 'consent-analytics';
        analyticsLabel.appendChild(analyticsInput);
        var analyticsBody = el('span', 'consent-option__body');
        analyticsBody.appendChild(el('span', 'consent-option__name', labels.analytics_title || 'Analytics'));
        analyticsBody.appendChild(el('span', 'consent-option__desc', labels.analytics_desc || ''));
        analyticsLabel.appendChild(analyticsBody);
        list.appendChild(analyticsLabel);

        card.appendChild(list);

        if (policyUrl) {
            var policy = el('a', 'consent-policy', labels.policy || '');
            policy.href = policyUrl;
            card.appendChild(policy);
        }

        var actions = el('div', 'consent-actions');

        var saveButton = el('button', 'consent-btn', labels.save || 'Save');
        saveButton.type = 'button';
        saveButton.addEventListener('click', function () {
            apply(analyticsInput.checked);
        });
        actions.appendChild(saveButton);

        var necessaryButton = el('button', 'consent-btn', labels.only_necessary || 'Only necessary');
        necessaryButton.type = 'button';
        necessaryButton.addEventListener('click', function () {
            apply(false);
        });
        actions.appendChild(necessaryButton);

        var allButton = el('button', 'consent-btn consent-btn--primary', labels.accept_all || 'Accept all');
        allButton.type = 'button';
        allButton.addEventListener('click', function () {
            apply(true);
        });
        actions.appendChild(allButton);

        card.appendChild(actions);
        overlay.appendChild(card);

        overlay.addEventListener('click', function (event) {
            if (event.target === overlay && current) {
                close();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && overlay.classList.contains('is-open') && current) {
                close();
            }
        });

        document.body.appendChild(overlay);
    }

    function open() {
        if (!overlay) {
            build();
        }
        analyticsInput.checked = current ? current.analytics === true : false;
        closeButton.style.display = current ? '' : 'none';
        overlay.classList.add('is-open');
        overlay.setAttribute('aria-hidden', 'false');
        var focusable = overlay.querySelector('button, input, a');
        if (focusable) {
            focusable.focus();
        }
    }

    function close() {
        if (!overlay) {
            return;
        }
        overlay.classList.remove('is-open');
        overlay.setAttribute('aria-hidden', 'true');
    }

    function apply(analytics) {
        writeConsent(analytics);
        current = { analytics: !!analytics };
        fire(analytics);
        close();
    }

    window.MtsConsent = {
        version: version,
        has: function (category) {
            if (category === 'necessary') {
                return true;
            }
            if (category === 'analytics') {
                var state = readConsent();
                return !!(state && state.analytics);
            }
            return false;
        },
        open: open
    };

    document.addEventListener('click', function (event) {
        var target = event.target && event.target.closest
            ? event.target.closest('[data-consent-open]')
            : null;
        if (target) {
            event.preventDefault();
            open();
        }
    });

    if (!current) {
        open();
    }
})();
