const API_BASE = 'https://testbox.taleai.ir';
const SESSION_KEY = 'testbox_session';
const SESSION_TTL_MS = 7 * 24 * 60 * 60 * 1000; // ۷ روز

/* ============ مدیریت نشست (Session) ============ */
function saveSession(accessToken, refreshToken) {
    localStorage.setItem(SESSION_KEY, JSON.stringify({
        accessToken, refreshToken, savedAt: Date.now()
    }));
}
function getSession() {
    const raw = localStorage.getItem(SESSION_KEY);
    if (!raw) return null;
    try { return JSON.parse(raw); } catch { return null; }
}
function isSessionExpired() {
    const s = getSession();
    if (!s) return true;
    return (Date.now() - s.savedAt) > SESSION_TTL_MS; // بعد از ۷ روز باطل
}
function clearSession() { localStorage.removeItem(SESSION_KEY); }
function getToken() { const s = getSession(); return s ? s.accessToken : null; }
function getRefreshToken() { const s = getSession(); return s ? s.refreshToken : null; }

/* ============ احراز هویت خودکار صفحات ============ */
function requireAuth() {
    if (isSessionExpired()) { clearSession(); window.location.href = 'auth.html'; return false; }
    if (!getToken()) { window.location.href = 'auth.html'; return false; }
    return true;
}
function logout() { clearSession(); window.location.href = 'auth.html'; }

/* ============ تمدید خودکار توکن ============ */
async function tryRefresh() {
    const rt = getRefreshToken();
    if (!rt) return false;
    try {
        const res = await fetch(`${API_BASE}/v1/auth/refresh`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ refresh_token: rt })
        });
        const data = await res.json();
        if (data.ok && data.data && data.data.access_token) {
            saveSession(data.data.access_token, data.data.refresh_token);
            return true;
        }
    } catch (e) {}
    clearSession();
    return false;
}

/* ============ فراخوانی API با رفرش خودکار ============ */
async function apiCall(endpoint, options = {}, allowRetry = true) {
    const token = getToken();
    const headers = { 'Content-Type': 'application/json', ...(options.headers || {}) };
    if (token) headers['Authorization'] = `Bearer ${token}`;

    const res = await fetch(`${API_BASE}${endpoint}`, { ...options, headers });

    // اگر توکن منقضی شده بود، یک بار رفرش کن و دوباره بزن
    if (res.status === 401 && allowRetry && getRefreshToken()) {
        const ok = await tryRefresh();
        if (ok) return apiCall(endpoint, options, false);
    }

    let data;
    try { data = await res.json(); }
    catch { throw new Error('پاسخ نامعتبر از سرور'); }

    if (!res.ok || data.ok === false) {
        const msg = (data && data.error && data.error.message) || (data && data.message) || 'خطای سرور';
        throw new Error(msg);
    }
    return data;
}

/* ============ توابع کمکی UI ============ */
function showLoading(show) {
    let o = document.getElementById('loading-overlay');
    if (!o) {
        o = document.createElement('div');
        o.id = 'loading-overlay';
        o.style.cssText = 'position:fixed;inset:0;background:rgba(255,255,255,.75);display:flex;justify-content:center;align-items:center;font-size:18px;font-weight:bold;z-index:9999;color:#4f46e5;';
        o.textContent = '⏳ در حال پردازش...';
        document.body.appendChild(o);
    }
    o.style.display = show ? 'flex' : 'none';
}
function toast(msg, type = 'info') {
    const colors = { info: '#4f46e5', success: '#10b981', error: '#ef4444' };
    const t = document.createElement('div');
    t.textContent = msg;
    t.style.cssText = `position:fixed;bottom:24px;left:50%;transform:translateX(-50%);background:${colors[type]};color:#fff;padding:12px 22px;border-radius:30px;box-shadow:0 8px 24px rgba(0,0,0,.2);z-index:10000;font-size:14px;max-width:90%;`;
    document.body.appendChild(t);
    setTimeout(() => t.remove(), 3200);
}
function faNum(n) { return Number(n || 0).toLocaleString('fa-IR'); }
// لود خودکار سایدبار
async function loadSidebar() {
    const sidebarContainer = document.getElementById('sidebar-container');
    if (!sidebarContainer) return;
    
    try {
        const res = await fetch('sidebar.html');
        const html = await res.text();
        sidebarContainer.innerHTML = html;
        
        // هایلایت صفحه فعلی
        const currentPage = window.location.pathname.split('/').pop().replace('.html', '');
        document.querySelectorAll('.side-link[data-page]').forEach(link => {
            if (link.dataset.page === currentPage) {
                link.classList.add('active');
            }
        });
        
        // لود سکه کاربر
        try {
            const me = await apiCall('/v1/auth/me');
            const u = (me.data && me.data.user) || {};
            const coinEl = document.getElementById('user-coins');
            if (coinEl) coinEl.textContent = faNum(u.coins);
        } catch (e) {}
    } catch (e) {
        console.error('خطا در لود سایدبار:', e);
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', loadSidebar);
} else {
    loadSidebar();
}

// ===== سایدبار موبایل (drawer) — بدون fetch =====
function initSidebarToggle() {
    const open = document.getElementById('mobile-menu-btn');
    const close = document.getElementById('sidebar-close');
    const backdrop = document.getElementById('sidebar-backdrop');
    if (!open || !close) return; // یعنی این صفحه سایدبار نداره

    const show = () => document.body.classList.add('sidebar-open');
    const hide = () => document.body.classList.remove('sidebar-open');

    open.addEventListener('click', show);
    close.addEventListener('click', hide);
    if (backdrop) backdrop.addEventListener('click', hide);
    document.querySelectorAll('.side-link').forEach(l => l.addEventListener('click', hide));
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initSidebarToggle);
} else {
    initSidebarToggle();
}
// لود خودکار سایدبار + نوار موبایل + drawer
async function loadSidebar() {
    const sidebarContainer = document.getElementById('sidebar-container');
    if (!sidebarContainer) return;

    try {
        const res = await fetch('sidebar.html');
        const html = await res.text();
        sidebarContainer.innerHTML = html;

        // نوار بالای موبایل (فقط یک‌بار)
        if (!document.querySelector('.mobile-topbar')) {
            const topbar = document.createElement('div');
            topbar.className = 'mobile-topbar';
            topbar.innerHTML = `
                <button class="mobile-menu-btn" id="mobile-menu-btn" aria-label="منو">
                    <svg class="ic"><use href="icons.svg#i-menu"/></svg>
                </button>
                <a href="dashboard.html" class="mobile-brand">
                    <svg class="logo-icon" viewBox="0 0 64 64" xmlns="http://www.w3.org/2000/svg">
                        <rect x="15.5" y="18.75" width="33" height="31.25" rx="4.25" fill="none" stroke="#5b7cf6" stroke-width="1.75"/>
                        <polygon points="15,13 49,13 48.5,20 15.5,20" fill="#f5b942"/>
                        <rect x="18.75" y="22.75" width="12" height="12" rx="2.25" fill="#5b7cf6"/>
                        <rect x="32.75" y="22.75" width="12" height="12" rx="2.25" fill="none" stroke="#f5b942" stroke-width="1.5"/>
                        <path d="M35.75 28.75 L38 31 L42 26.5" fill="none" stroke="#f5b942" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                        <rect x="18.75" y="36.75" width="12" height="12" rx="2.25" fill="#5b7cf6"/>
                        <rect x="32.75" y="36.75" width="12" height="12" rx="2.25" fill="#5b7cf6"/>
                    </svg>
                    <span>تست‌باکس</span>
                </a>
                <a href="packages.html" class="mobile-coin">
                    <svg class="ic"><use href="icons.svg#i-coin"/></svg>
                    <span id="mobile-coins">…</span>
                </a>
            `;
            document.body.prepend(topbar);

            // backdrop
            const backdrop = document.createElement('div');
            backdrop.className = 'sidebar-backdrop';
            document.body.appendChild(backdrop);

            backdrop.addEventListener('click', closeSidebar);
            document.getElementById('mobile-menu-btn').addEventListener('click', toggleSidebar);
            const closeBtn = document.getElementById('sidebar-close');
            if (closeBtn) closeBtn.addEventListener('click', closeSidebar);
        }

        // بستن drawer با کلیک روی لینک‌ها
        sidebarContainer.querySelectorAll('.side-link').forEach(link => {
            link.addEventListener('click', closeSidebar);
        });

        // هایلایت صفحه فعلی
        const currentPage = (window.location.pathname.split('/').pop() || 'dashboard.html').replace('.html', '');
        document.querySelectorAll('.side-link[data-page]').forEach(link => {
            if (link.dataset.page === currentPage) link.classList.add('active');
        });

        // سکه
        try {
            const me = await apiCall('/v1/auth/me');
            const u = (me.data && me.data.user) || {};
            const c1 = document.getElementById('user-coins');
            const c2 = document.getElementById('mobile-coins');
            if (c1) c1.textContent = faNum(u.coins);
            if (c2) c2.textContent = faNum(u.coins);
        } catch (e) {}
    } catch (e) {
        console.error('خطا در لود سایدبار:', e);
    }
}

function toggleSidebar() {
    document.body.classList.toggle('sidebar-open');
}
function closeSidebar() {
    document.body.classList.remove('sidebar-open');
}

document.addEventListener('DOMContentLoaded', loadSidebar);