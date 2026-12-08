document.addEventListener('DOMContentLoaded', () => {
    const cartToggle = document.getElementById('cartToggleBtn');
    const cartSidebar = document.getElementById('cartSidebar');
    const closeCartBtn = document.getElementById('closeCartBtn');
    const cartOverlay = document.getElementById('cartOverlay');
    const cartItemsContainer = document.getElementById('sideCartItems');
    const cartTotalElement = document.getElementById('sideCartTotal');

    // Get CSRF token from the logout form in the header
    const csrfInput = document.querySelector('input[name="csrf_token"]');
    const csrfToken = csrfInput ? csrfInput.value : '';

    // Open Cart
    if (cartToggle) {
        cartToggle.addEventListener('click', (e) => {
            e.preventDefault();

            cartSidebar.classList.add('active');
            cartOverlay.classList.add('active');

            loadCartItems();
        });
    }

    // Close Cart
    const closeCart = () => {
        if (cartSidebar) cartSidebar.classList.remove('active');
        if (cartOverlay) cartOverlay.classList.remove('active');
    };

    if (closeCartBtn) closeCartBtn.addEventListener('click', closeCart);
    if (cartOverlay) cartOverlay.addEventListener('click', closeCart);

    function handleAuthRedirectResponse(response, data) {
        if ((response.status === 401 || response.status === 403) && data && data.redirect) {
            window.location.href = data.redirect;
            return true;
        }
        return false;
    }

    // Fetch cart items via PHP
    function loadCartItems() {
        fetch('cart-ajax.php?action=get_cart')
            .then(async response => {
                if (response.status === 401 || response.status === 403) {
                    const errData = await response.json().catch(() => null);
                    if (handleAuthRedirectResponse(response, errData)) return null;
                }
                if (!response.ok) {
                    throw new Error('Failed to load cart items.');
                }

                return response.text();
            })
            .then(html => {
                if (html === null) return;
                if (cartItemsContainer) {
                    cartItemsContainer.innerHTML = html;
                }

                updateCartTotal();
            })
            .catch(error => {
                console.error(error);

                if (cartItemsContainer) {
                    cartItemsContainer.innerHTML =
                        '<p>Unable to load cart items. Please try again.</p>';
                }
            });
    }

    // Update the total price displayed in the sidebar
    function updateCartTotal() {
        fetch('cart-ajax.php?action=get_total')
            .then(response => {
                if (!response.ok) {
                    throw new Error('Failed to load cart total.');
                }

                return response.json();
            })
            .then(data => {
                if (cartTotalElement) {
                    cartTotalElement.textContent = data.total;
                }

                const cartCountElement = document.getElementById('sideCartCount');

                if (cartCountElement) {
                    cartCountElement.textContent = data.count;
                }
            })
            .catch(error => {
                console.error(error);
            });
    }

    // Handle removing items inside the sidebar
    document.addEventListener('click', (e) => {
        const btn = e.target.closest('.remove-side-item');

        if (!btn) return;

        const cartKey = btn.dataset.key;

        if (!cartKey) return;

        if (!csrfToken) {
            console.error('CSRF token is missing.');
            return;
        }

        const formData = new FormData();

        formData.append('action', 'remove_side');
        formData.append('cart_key', cartKey);
        formData.append('csrf_token', csrfToken);

        fetch('cart-ajax.php', {
            method: 'POST',
            body: formData
        })
            .then(async response => {
                const data = await response.json().catch(() => null);
                if (handleAuthRedirectResponse(response, data)) return null;
                if (!response.ok || !data) {
                    throw new Error((data && data.message) || 'Failed to remove cart item.');
                }

                return data;
            })
            .then(data => {
                if (!data) return;
                if (data.status === 'success') {
                    loadCartItems();
                } else {
                    console.error(data.message || 'Unable to remove cart item.');
                }
            })
            .catch(error => {
                console.error(error);
            });
    });
});