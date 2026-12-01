document.addEventListener('DOMContentLoaded', () => {
    const cartToggle = document.getElementById('cartToggleBtn');
    const cartSidebar = document.getElementById('cartSidebar');
    const closeCartBtn = document.getElementById('closeCartBtn');
    const cartOverlay = document.getElementById('cartOverlay');
    const cartItemsContainer = document.getElementById('sideCartItems');
    const cartTotalElement = document.getElementById('sideCartTotal');
    
    // Open Cart
    if(cartToggle) {
        cartToggle.addEventListener('click', (e) => {
            e.preventDefault();
            cartSidebar.classList.add('active');
            cartOverlay.classList.add('active');
            loadCartItems();
        });
    }

    // Close Cart
    const closeCart = () => {
        cartSidebar.classList.remove('active');
        cartOverlay.classList.remove('active');
    };

    if(closeCartBtn) closeCartBtn.addEventListener('click', closeCart);
    if(cartOverlay) cartOverlay.addEventListener('click', closeCart);

    // Fetch cart items via PHP
    function loadCartItems() {
        fetch('cart-ajax.php?action=get_cart')
            .then(response => response.text())
            .then(html => {
                cartItemsContainer.innerHTML = html;
                updateCartTotal();
            });
    }

    // Update the total price displayed in the sidebar
    function updateCartTotal() {
        fetch('cart-ajax.php?action=get_total')
            .then(response => response.json())
            .then(data => {
                cartTotalElement.textContent = data.total;
                document.getElementById('sideCartCount').textContent = data.count;
            });
    }

    // Handle removing items inside the sidebar
    document.addEventListener('click', (e) => {
        if (e.target.closest('.remove-side-item')) {
            const btn = e.target.closest('.remove-side-item');
            const cartKey = btn.dataset.key;
            
            const formData = new FormData();
            formData.append('action', 'remove_side');
            formData.append('cart_key', cartKey);

            fetch('cart-ajax.php', {
                method: 'POST',
                body: formData
            })
            .then(() => {
                loadCartItems(); // Reload items
            });
        }
    });
});