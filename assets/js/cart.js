// Cart: the visible "update cart" button proxies the real one inside the cart form.
document.addEventListener('click', function (e) {
  var p = e.target.closest('[data-kd-update-cart]');
  if (!p) return;
  var real = document.querySelector('.woocommerce-cart-form [name="update_cart"]');
  if (!real) return;
  real.disabled = false;
  real.removeAttribute('aria-disabled');
  real.click();
});

// Keep the header cart badge in sync after the cart is updated/changed by AJAX.
if (window.jQuery) {
  jQuery(document.body).on('updated_cart_totals removed_from_cart', function () {
    jQuery(document.body).trigger('wc_fragment_refresh');
  });
}

// Mobile: the update button is hidden, so quantity changes apply on their own (debounced).
(function () {
  var t;
  document.addEventListener('change', function (e) {
    if (!e.target.matches('.woocommerce-cart-form input.qty') || window.innerWidth > 767) return;
    clearTimeout(t);
    t = setTimeout(function () {
      var real = document.querySelector('.woocommerce-cart-form [name="update_cart"]');
      if (!real) return;
      real.disabled = false;
      real.removeAttribute('aria-disabled');
      real.click();
    }, 600);
  });
})();
