/* Кнопка «Поделиться»: копирование адреса в буфер обмена. */
(function () {
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-sb-copy]');
        if (!btn) return;

        var wrap = btn.closest('.sb-share');
        var url = wrap && wrap.getAttribute('data-sb-url');

        if (!url) return;

        var copyLabel = btn.getAttribute('data-sb-copy-label') || btn.textContent;
        var copiedLabel = btn.getAttribute('data-sb-copied-label') || copyLabel;

        var done = function () {
            btn.setAttribute('data-sb-copied', '1');
            btn.textContent = copiedLabel;
            setTimeout(function () {
                btn.removeAttribute('data-sb-copied');
                btn.textContent = copyLabel;
            }, 2000);
        };

        // Clipboard API; fallback — textarea + execCommand для старых браузеров.
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(url).then(done, function () {
                legacyCopy(url, btn, done);
            });
        } else {
            legacyCopy(url, btn, done);
        }
    });

    function legacyCopy(text, btn, done) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try {
            document.execCommand('copy');
            done();
        } catch (err) {
            /* ignore */
        }
        document.body.removeChild(ta);
    }
})();