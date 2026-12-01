// Yalda popup on product pages (inc/yalda.php): after half the page is scrolled or 15 s, once per visitor.
(function () {
    var dlg = document.getElementById('kd-yalda');
    if (!dlg || !dlg.showModal) return;
    var KEY = 'kd_yalda_seen_1405';
    try { if (localStorage.getItem(KEY) && !/kd_yalda_preview/.test(location.search)) return; } catch (e) {}

    var done = false, timer;
    function open() {
        if (done) return;
        if (document.querySelector('dialog[open]') || document.querySelector('.is-open[aria-hidden="false"]')) { timer = setTimeout(open, 4000); return; }
        done = true;
        clearTimeout(timer);
        window.removeEventListener('scroll', onScroll);
        try { localStorage.setItem(KEY, String(Date.now())); } catch (e) {}
        dlg.showModal();
        dlg.focus();                                   // no focus ring on × at open
    }
    function onScroll() {
        var max = document.documentElement.scrollHeight - window.innerHeight;
        if (max > 0 && window.scrollY / max >= 0.5) open();
    }
    timer = setTimeout(open, 15000);
    window.addEventListener('scroll', onScroll, { passive: true });

    dlg.addEventListener('click', function (e) {
        if (e.target === dlg || e.target.closest('[data-yalda-close]')) dlg.close();   // backdrop or ×
    });
})();
