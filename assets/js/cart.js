document.addEventListener('DOMContentLoaded', () => {
    const cartToggle = document.getElementById('cartToggleBtn');
    const cartSidebar = document.getElementById('cartSidebar');
    const closeCartBtn = document.getElementById('closeCartBtn');
    const cartOverlay = document.getElementById('cartOverlay');
    const cartItemsContainer = document.getElementById('sideCartItems');
    const cartTotalElement = document.getElementById('sideCartTotal');
    const body = document.body;
    const baseUrl = (body && body.dataset && body.dataset.baseUrl) ? body.dataset.baseUrl : '';

    const csrfInput = document.querySelector('input[name="csrf_token"]');
    const csrfToken = csrfInput ? csrfInput.value : '';

    const inFlightKeys = new Set();
    const inputDebounceTimers = new Map();
    let toastTimer = null;

    function getOrCreateToast() {
        let toast = document.getElementById('cartToast');
        if (!toast) {
            toast = document.createElement('div');
            toast.id = 'cartToast';
            toast.setAttribute('role', 'status');
            toast.setAttribute('aria-live', 'polite');
            document.body.appendChild(toast);
        }
        return toast;
    }

    function showToast(message, isError = false) {
        if (!message) return;
        const toast = getOrCreateToast();
        toast.textContent = message;
        toast.classList.toggle('error', Boolean(isError));
        toast.classList.add('show');

        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
            toast.classList.remove('show');
        }, 3500);
    }

    function handleAuthRedirectResponse(response, data) {
        if ((response.status === 401 || response.status === 403) && data && data.redirect) {
            window.location.href = data.redirect;
            return true;
        }
        return false;
    }

    function updateSummaryDisplay(formattedTotal, count) {
        if (cartTotalElement && typeof formattedTotal === 'string') {
            cartTotalElement.textContent = formattedTotal;
        }
        const cartCountElement = document.getElementById('sideCartCount');
        if (cartCountElement && count !== undefined && count !== null) {
            cartCountElement.textContent = String(count);
        }
    }

    function recalculateSiblingLimits(productId, liveStock) {
        if (!cartItemsContainer || !productId || liveStock < 0) return;
        const siblings = Array.from(
            cartItemsContainer.querySelectorAll(`.side-cart-item[data-product-id="${productId}"]`)
        );
        let totalProductQty = 0;
        siblings.forEach((row) => {
            const inp = row.querySelector('.side-qty-input');
            const val = inp ? parseInt(inp.dataset.lastValid || inp.value || '0', 10) : 0;
            if (!Number.isNaN(val) && val > 0) {
                totalProductQty += val;
            }
        });

        siblings.forEach((row) => {
            row.dataset.stock = String(liveStock);
            const isActive = row.dataset.active !== '0';
            const inp = row.querySelector('.side-qty-input');
            const minusBtn = row.querySelector('.side-qty-minus');
            const plusBtn = row.querySelector('.side-qty-plus');
            const curQty = inp ? parseInt(inp.dataset.lastValid || inp.value || '1', 10) : 1;
            const otherQty = Math.max(0, totalProductQty - curQty);
            const maxAllowed = (isActive && liveStock > 0) ? Math.max(0, Math.min(99, liveStock - otherQty)) : 0;
            row.dataset.maxQty = String(maxAllowed);

            if (minusBtn) minusBtn.disabled = (curQty <= 1 || maxAllowed < 1);
            if (plusBtn) plusBtn.disabled = (maxAllowed < 1 || curQty >= maxAllowed);
            if (inp) inp.disabled = (maxAllowed < 1);
        });
    }

    function updateCartTotal() {
        return fetch(baseUrl + 'cart-ajax.php?action=get_total', { credentials: 'same-origin' })
            .then(async (response) => {
                if (response.status === 401 || response.status === 403) {
                    const errData = await response.json().catch(() => null);
                    if (handleAuthRedirectResponse(response, errData)) return null;
                }
                if (!response.ok) {
                    throw new Error('Failed to load cart total.');
                }
                return response.json();
            })
            .then((data) => {
                if (!data) return null;
                updateSummaryDisplay(data.total, data.count);
                return data;
            })
            .catch((error) => {
                console.error(error);
                return null;
            });
    }

    function loadCartItems() {
        return fetch(baseUrl + 'cart-ajax.php?action=get_cart', { credentials: 'same-origin' })
            .then(async (response) => {
                if (response.status === 401 || response.status === 403) {
                    const errData = await response.json().catch(() => null);
                    if (handleAuthRedirectResponse(response, errData)) return null;
                }
                if (!response.ok) {
                    throw new Error('Failed to load cart items.');
                }
                return response.text();
            })
            .then((html) => {
                if (html === null) return null;
                if (cartItemsContainer) {
                    cartItemsContainer.innerHTML = html;
                }
                return updateCartTotal();
            })
            .catch((error) => {
                console.error(error);
                if (cartItemsContainer) {
                    cartItemsContainer.innerHTML = '<p>Unable to load cart items. Please try again.</p>';
                }
                return null;
            });
    }

    function refreshSidebar(openSidebar = true) {
        if (openSidebar) {
            if (cartSidebar) cartSidebar.classList.add('active');
            if (cartOverlay) cartOverlay.classList.add('active');
        }
        return loadCartItems();
    }

    function setRowControlsBusy(row, busy) {
        if (!row) return;
        const minusBtn = row.querySelector('.side-qty-minus');
        const plusBtn = row.querySelector('.side-qty-plus');
        const input = row.querySelector('.side-qty-input');
        const removeBtn = row.querySelector('.remove-side-item');

        if (busy) {
            row.classList.add('updating');
            if (minusBtn) minusBtn.disabled = true;
            if (plusBtn) plusBtn.disabled = true;
            if (input) input.readOnly = true;
            if (removeBtn) removeBtn.disabled = true;
        } else {
            row.classList.remove('updating');
            if (input) input.readOnly = false;
            if (removeBtn) removeBtn.disabled = false;
            const pid = parseInt(row.dataset.productId || '0', 10);
            const liveStock = parseInt(row.dataset.stock || '0', 10);
            recalculateSiblingLimits(pid, liveStock);
        }
    }

    function applyServerRowUpdate(row, data) {
        const inp = row.querySelector('.side-qty-input');
        const unitEl = row.querySelector('.side-unit-price');
        const lineEl = row.querySelector('.side-line-total');

        if (inp && typeof data.quantity === 'number' && data.quantity >= 1) {
            inp.value = String(data.quantity);
            inp.dataset.lastValid = String(data.quantity);
        }
        if (unitEl && data.formatted_unit_price) {
            unitEl.textContent = data.formatted_unit_price + ' each';
        }
        if (lineEl && data.formatted_line_total) {
            lineEl.textContent = data.formatted_line_total;
        }
        if (typeof data.stock === 'number') {
            const pid = parseInt(row.dataset.productId || '0', 10);
            recalculateSiblingLimits(pid, data.stock);
        }
        updateSummaryDisplay(data.cart_total, data.cart_count);
    }

    async function submitQuantityUpdate(row, requestedRaw) {
        if (!row) return;
        const cartKey = row.dataset.key;
        if (!cartKey || inFlightKeys.has(cartKey)) return;

        const inp = row.querySelector('.side-qty-input');
        const lastValid = parseInt((inp && inp.dataset.lastValid) || '1', 10) || 1;
        const trimmed = String(requestedRaw ?? '').trim();

        if (!/^\d+$/.test(trimmed)) {
            if (inp) inp.value = String(lastValid);
            showToast('Please enter a positive whole number (minimum 1).', true);
            return;
        }

        const parsedQty = parseInt(trimmed, 10);
        if (parsedQty < 1) {
            if (inp) inp.value = String(lastValid);
            showToast('Quantity must be at least 1. Use the trash button to remove an item.', true);
            return;
        }

        if (!csrfToken) {
            if (inp) inp.value = String(lastValid);
            showToast('Security token missing. Please refresh the page.', true);
            return;
        }

        const activeTimer = inputDebounceTimers.get(cartKey);
        if (activeTimer) {
            clearTimeout(activeTimer);
            inputDebounceTimers.delete(cartKey);
        }

        inFlightKeys.add(cartKey);
        setRowControlsBusy(row, true);

        try {
            const formData = new FormData();
            formData.append('is_ajax', '1');
            formData.append('action', 'update');
            formData.append('cart_key', cartKey);
            formData.append('quantity', String(parsedQty));
            formData.append('csrf_token', csrfToken);

            const response = await fetch(baseUrl + 'cart.php', {
                method: 'POST',
                body: formData,
                credentials: 'same-origin'
            });

            const data = await response.json().catch(() => null);
            if (handleAuthRedirectResponse(response, data)) return;

            if (!response.ok || !data) {
                throw new Error((data && data.message) || 'Failed to update cart quantity.');
            }

            if (data.status === 'success') {
                applyServerRowUpdate(row, data);
                return;
            }

            // Server returned a controlled validation or over-stock clamp response
            if (data.clamped && typeof data.quantity === 'number' && data.quantity >= 1) {
                applyServerRowUpdate(row, data);
            } else if (data.unavailable) {
                await loadCartItems();
            } else {
                if (inp) inp.value = String(lastValid);
                if (typeof data.stock === 'number') {
                    const pid = parseInt(row.dataset.productId || '0', 10);
                    recalculateSiblingLimits(pid, data.stock);
                }
                if (data.cart_total !== undefined) {
                    updateSummaryDisplay(data.cart_total, data.cart_count);
                }
            }
            showToast(data.message || 'Unable to update quantity.', true);
        } catch (error) {
            console.error(error);
            if (inp) inp.value = String(lastValid);
            showToast(error.message || 'Unable to update cart right now.', true);
        } finally {
            inFlightKeys.delete(cartKey);
            setRowControlsBusy(row, false);
        }
    }

    // Open & Close Cart Sidebar
    if (cartToggle) {
        cartToggle.addEventListener('click', (e) => {
            e.preventDefault();
            refreshSidebar(true);
        });
    }

    const closeCart = () => {
        if (cartSidebar) cartSidebar.classList.remove('active');
        if (cartOverlay) cartOverlay.classList.remove('active');
    };

    if (closeCartBtn) closeCartBtn.addEventListener('click', closeCart);
    if (cartOverlay) cartOverlay.addEventListener('click', closeCart);

    // Delegate sidebar clicks (plus, minus, remove)
    if (cartItemsContainer) {
        cartItemsContainer.addEventListener('click', (e) => {
            const minusBtn = e.target.closest('.side-qty-minus');
            if (minusBtn) {
                const row = minusBtn.closest('.side-cart-item');
                const inp = row ? row.querySelector('.side-qty-input') : null;
                const current = inp ? (parseInt(inp.dataset.lastValid || inp.value || '1', 10) || 1) : 1;
                if (current <= 1) return;
                submitQuantityUpdate(row, current - 1);
                return;
            }

            const plusBtn = e.target.closest('.side-qty-plus');
            if (plusBtn) {
                const row = plusBtn.closest('.side-cart-item');
                const inp = row ? row.querySelector('.side-qty-input') : null;
                const current = inp ? (parseInt(inp.dataset.lastValid || inp.value || '1', 10) || 1) : 1;
                submitQuantityUpdate(row, current + 1);
                return;
            }

            const removeBtn = e.target.closest('.remove-side-item');
            if (removeBtn) {
                const cartKey = removeBtn.dataset.key;
                if (!cartKey || inFlightKeys.has(cartKey)) return;

                if (!csrfToken) {
                    console.error('CSRF token is missing.');
                    return;
                }

                inFlightKeys.add(cartKey);
                removeBtn.disabled = true;

                const formData = new FormData();
                formData.append('action', 'remove_side');
                formData.append('cart_key', cartKey);
                formData.append('csrf_token', csrfToken);

                fetch(baseUrl + 'cart-ajax.php', {
                    method: 'POST',
                    body: formData,
                    credentials: 'same-origin'
                })
                    .then(async (response) => {
                        const data = await response.json().catch(() => null);
                        if (handleAuthRedirectResponse(response, data)) return null;
                        if (!response.ok || !data) {
                            throw new Error((data && data.message) || 'Failed to remove cart item.');
                        }
                        return data;
                    })
                    .then((data) => {
                        if (!data) return;
                        if (data.status === 'success') {
                            loadCartItems();
                        } else {
                            showToast(data.message || 'Unable to remove cart item.', true);
                        }
                    })
                    .catch((error) => {
                        console.error(error);
                        showToast(error.message || 'Failed to remove cart item.', true);
                    })
                    .finally(() => {
                        inFlightKeys.delete(cartKey);
                        removeBtn.disabled = false;
                    });
            }
        });

        // Debounced manual input typing
        cartItemsContainer.addEventListener('input', (e) => {
            const inp = e.target.closest('.side-qty-input');
            if (!inp) return;
            const row = inp.closest('.side-cart-item');
            const cartKey = row ? row.dataset.key : '';
            if (!cartKey) return;

            const prevTimer = inputDebounceTimers.get(cartKey);
            if (prevTimer) clearTimeout(prevTimer);

            const val = inp.value.trim();
            if (val === '') return; // Wait for blur/Enter or continued typing

            inputDebounceTimers.set(cartKey, setTimeout(() => {
                inputDebounceTimers.delete(cartKey);
                submitQuantityUpdate(row, inp.value);
            }, 450));
        });

        // Immediate apply on Enter
        cartItemsContainer.addEventListener('keydown', (e) => {
            const inp = e.target.closest('.side-qty-input');
            if (!inp || e.key !== 'Enter') return;
            e.preventDefault();
            const row = inp.closest('.side-cart-item');
            submitQuantityUpdate(row, inp.value);
        });

        // Apply on blur if changed or empty/invalid
        cartItemsContainer.addEventListener('blur', (e) => {
            const inp = e.target.closest('.side-qty-input');
            if (!inp) return;
            const row = inp.closest('.side-cart-item');
            const cartKey = row ? row.dataset.key : '';
            const lastValid = String(inp.dataset.lastValid || '1');
            if (cartKey && inputDebounceTimers.has(cartKey)) {
                clearTimeout(inputDebounceTimers.get(cartKey));
                inputDebounceTimers.delete(cartKey);
            }
            if (inp.value.trim() !== lastValid) {
                submitQuantityUpdate(row, inp.value);
            }
        }, true);
    }

    window.SipCart = {
        loadCartItems,
        updateCartTotal,
        refreshSidebar,
        showToast
    };
});
