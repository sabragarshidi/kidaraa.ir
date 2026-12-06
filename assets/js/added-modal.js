// Product page: AJAX add to cart + confirmation modal (inc/added-modal.php). Falls back to a normal submit on any failure.
(function () {
    var dlg = document.getElementById('kd-added');
    if (!dlg || !window.fetch || !dlg.showModal) return;
    var $ = function (s) { return dlg.querySelector(s); };
    var esc = function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };

    function show(d) {
        $('[data-added-img]').src = d.image;
        $('[data-added-img]').alt = d.name;
        $('[data-added-name]').textContent = d.name;
        $('[data-added-opts]').innerHTML = (d.options || []).map(function (o) {
            return '<li>' + esc(o.label) + ': <b class="text-heading">' + esc(o.value) + '</b></li>';
        }).join('');
        $('[data-added-qty]').textContent = d.qty;
        $('[data-added-price]').innerHTML = d.price;
        $('[data-added-count]').textContent = d.count;
        $('[data-added-subtotal]').innerHTML = d.subtotal;
        $('[data-added-cart]').href = d.cart_url;
        dlg.showModal(); dlg.focus();
    }

    function fragments(f) {
        Object.keys(f || {}).forEach(function (sel) {
            document.querySelectorAll(sel).forEach(function (el) {
                var t = document.createElement('div'); t.innerHTML = f[sel];
                var n = t.firstElementChild; if (!n) return;
                if (el.classList.contains('kd-cart-badge')) {   // badges differ per place (header / bottom nav): keep each one's position, update the number only
                    el.textContent = n.textContent; el.classList.toggle('hidden', n.classList.contains('hidden'));
                } else el.replaceWith(n.cloneNode(true));
            });
        });
        if (window.jQuery) jQuery(document.body).trigger('added_to_cart', [f, '', null]);
    }

    window.kdFragments = fragments;

    function toast(msg) {
        var n = document.querySelector('.kd-summary .kd-added-err');
        if (!n) {
            n = document.createElement('p');
            n.className = 'kd-added-err m-0 mt-3 rounded-xl border border-hot/30 bg-hot/5 px-4 py-2.5 text-sm text-hot';
            n.setAttribute('role', 'alert');
            var cart = document.querySelector('.kd-summary .kd-cart'); if (cart) cart.after(n);
        }
        n.textContent = msg;
    }

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form.matches || !form.matches('.kd-summary form.cart') || form.matches('.grouped_form')) return;
        if (form.dataset.kdNative) return;
        e.preventDefault();
        var btn = e.submitter || form.querySelector('.single_add_to_cart_button');
        var fd = new FormData(form);
        if (!fd.get('add-to-cart') && btn && btn.name === 'add-to-cart') fd.set('add-to-cart', btn.value);
        if (btn) { btn.classList.add('loading'); btn.disabled = true; }
        var old = document.querySelector('.kd-summary .kd-added-err'); if (old) old.remove();
        fetch('/?wc-ajax=kidara_add_to_cart', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (r) {
                if (r && r.success) {
                    fragments(r.data.fragments);
                    var bar = document.querySelector('[data-buybar]');
                    if (bar && getComputedStyle(bar).display !== 'none') document.dispatchEvent(new CustomEvent('kd:added', { detail: r.data }));   // phone: bar becomes a counter
                    else show(r.data);
                }
                else toast((r && r.data && r.data.message) || 'افزودن به سبد انجام نشد.');
            })
            .catch(function () {
                form.dataset.kdNative = '1';
                if (btn && btn.name === 'add-to-cart' && !form.querySelector('input[name="add-to-cart"]')) {
                    var h = document.createElement('input'); h.type = 'hidden'; h.name = 'add-to-cart'; h.value = btn.value; form.appendChild(h);
                }
                form.submit();
            })
            .finally(function () { if (btn) { btn.classList.remove('loading'); btn.disabled = false; } });
    });

    dlg.addEventListener('click', function (e) {
        if (e.target === dlg || e.target.closest('[data-added-close]')) dlg.close();
    });
})();
