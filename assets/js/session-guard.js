(function () {
    const body = document.body;
    const baseUrl = (body && body.dataset && body.dataset.baseUrl) ? body.dataset.baseUrl : '';
    const statusEndpoint = baseUrl + 'auth/session_status.php';
    const STORAGE_KEY = 'siphappens_auth_status_event';
    let lastCheckedAt = 0;
    let redirecting = false;

    function handleAuthRedirect(status, redirectUrl, message) {
        if (redirecting) return;
        redirecting = true;

        try {
            localStorage.setItem(STORAGE_KEY, JSON.stringify({
                status: status,
                redirect: redirectUrl,
                message: message || '',
                ts: Date.now()
            }));
        } catch (e) {}

        const target = redirectUrl || (baseUrl + (status === 'banned' ? 'auth/login.php?suspended=1' : 'auth/login.php'));
        window.location.href = target;
    }

    // Listen for suspension/logout detected in any other open tab
    window.addEventListener('storage', function (e) {
        if (e.key !== STORAGE_KEY || !e.newValue || redirecting) return;
        try {
            const payload = JSON.parse(e.newValue);
            if (payload && (payload.status === 'banned' || payload.status === 'logged_out')) {
                redirecting = true;
                window.location.href = baseUrl + (payload.status === 'banned' ? 'auth/login.php?suspended=1' : 'auth/login.php');
            }
        } catch (err) {}
    });

    function checkSessionStatus(force) {
        if (redirecting) return;
        const now = Date.now();
        if (!force && now - lastCheckedAt < 5000) return;
        lastCheckedAt = now;

        fetch(statusEndpoint, {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store'
        })
            .then(function (resp) {
                if (!resp.ok) return null;
                return resp.json();
            })
            .then(function (data) {
                if (!data) return;
                if (data.status === 'banned' || data.status === 'logged_out' || data.status === 'unverified') {
                    handleAuthRedirect(data.status, data.redirect, data.message);
                }
            })
            .catch(function () {});
    }

    // Lightweight periodic check (15s) and immediate check when switching back to a tab
    setInterval(function () {
        if (document.visibilityState === 'visible') {
            checkSessionStatus(false);
        }
    }, 15000);

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') {
            checkSessionStatus(false);
        }
    });
})();
