</div><!-- /container -->
        </main><!-- /app-content -->
    </div><!-- /app-main -->
</div><!-- /app-shell -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
/* ── Sidebar behaviour ─────────────────────────────────────── */
(function () {
    const root      = document.documentElement;
    const toggleBtn = document.getElementById('sidebarToggle');
    const mobileBtn = document.getElementById('mobileSidebarBtn');
    const backdrop  = document.getElementById('sidebarBackdrop');

    if (toggleBtn) {
        toggleBtn.addEventListener('click', () => {
            const collapsed = root.classList.toggle('sidebar-collapsed');
            try { localStorage.setItem('erms.sidebarCollapsed', collapsed ? '1' : '0'); } catch (e) {}
        });
    }

    function openMobile()  { root.classList.add('sidebar-open'); }
    function closeMobile() { root.classList.remove('sidebar-open'); }

    if (mobileBtn) mobileBtn.addEventListener('click', openMobile);
    if (backdrop)  backdrop.addEventListener('click', closeMobile);

    document.querySelectorAll('#appSidebar a.nav-link').forEach(a => {
        a.addEventListener('click', () => {
            if (window.matchMedia('(max-width: 991.98px)').matches) closeMobile();
        });
    });

    document.addEventListener('keydown', e => {
        if (e.key === 'Escape') closeMobile();
    });

    /* ── Collapsed-rail tooltips ─────────────────────────────── */
    let tip = null;

    function isRailCollapsed() {
        return root.classList.contains('sidebar-collapsed')
            && !window.matchMedia('(max-width: 991.98px)').matches;
    }

    function ensureTip() {
        if (!tip) {
            tip = document.createElement('div');
            tip.className = 'sidebar-tooltip';
            document.body.appendChild(tip);
        }
        return tip;
    }

    function showTip(link) {
        const label = link.querySelector('.nav-label')?.textContent?.trim();
        if (!label) return;

        const el = ensureTip();
        el.textContent = label;
        el.classList.add('is-visible');

        const r = link.getBoundingClientRect();
        el.style.top  = (r.top + r.height / 2) + 'px';
        el.style.left = (r.right + 8) + 'px';
    }

    function hideTip() {
        if (tip) tip.classList.remove('is-visible');
    }

    document.querySelectorAll('#appSidebar .nav-link').forEach(link => {
        link.addEventListener('mouseenter', () => {
            if (isRailCollapsed()) showTip(link);
        });
        link.addEventListener('mouseleave', hideTip);
        link.addEventListener('focus', () => {
            if (isRailCollapsed()) showTip(link);
        });
        link.addEventListener('blur', hideTip);
    });

    toggleBtn?.addEventListener('click', hideTip);
    window.addEventListener('resize', hideTip);
    window.addEventListener('scroll', hideTip, { passive: true });
})();
</script>
<?php if (isset($_SESSION['user_id'])): ?>
<script>
(function () {
    const TIMEOUT_MS = 120 * 60 * 1000;
    const WARN_MS    = 115 * 60 * 1000;

    let warnTimer, logoutTimer;

    function resetTimers() {
        clearTimeout(warnTimer);
        clearTimeout(logoutTimer);

        warnTimer = setTimeout(() => {
            alert('Sesi anda akan tamat dalam 5 minit. Sila simpan kerja anda.');
        }, WARN_MS);

        logoutTimer = setTimeout(() => {
            window.location.href = '/logout.php?timeout=1';
        }, TIMEOUT_MS);
    }

    ['mousemove', 'keydown', 'click', 'scroll'].forEach(evt =>
        document.addEventListener(evt, resetTimers, { passive: true })
    );

    resetTimers();
})();
</script>
<?php endif; ?>
</body>
</html>