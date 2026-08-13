document.addEventListener('DOMContentLoaded', () => {
    const slides   = document.querySelectorAll('.carousel-slide');
    const dots     = document.querySelectorAll('.c-dot');
    const progress = document.getElementById('carouselProgress');

    if (slides.length && progress) {
        let current = 0;
        let timer   = null;

        function goTo(index) {
            slides[current].classList.remove('active');
            if (dots[current]) dots[current].classList.remove('active');

            current = (index + slides.length) % slides.length;

            slides[current].classList.add('active');
            if (dots[current]) dots[current].classList.add('active');

            resetProgress();
        }

        function resetProgress() {
            progress.style.transition = 'none';
            progress.style.width      = '0%';
            requestAnimationFrame(() => requestAnimationFrame(() => {
                progress.style.transition = 'width 3s linear';
                progress.style.width      = '100%';
            }));
        }

        function startAuto() {
            clearInterval(timer);
            if (slides.length > 1) {
                timer = setInterval(() => goTo(current + 1), 3000);
            }
        }

        document.getElementById('prevBtn')
            ?.addEventListener('click', () => { goTo(current - 1); startAuto(); });

        document.getElementById('nextBtn')
            ?.addEventListener('click', () => { goTo(current + 1); startAuto(); });

        dots.forEach(dot =>
            dot.addEventListener('click', () => { goTo(+dot.dataset.i); startAuto(); })
        );

        resetProgress();
        startAuto();
    }

    /* ── count-up stats ── */
    const statEls = document.querySelectorAll('.stat-num');
    if (statEls.length) {
        const statObserver = new IntersectionObserver(entries => {
            entries.forEach(entry => {
                if (!entry.isIntersecting) return;
                const el     = entry.target;
                const target = +el.dataset.count;
                const suffix = el.dataset.suffix || '';
                const duration = 1400;
                const start  = performance.now();

                function tick(now) {
                    const p = Math.min((now - start) / duration, 1);
                    const eased = 1 - Math.pow(1 - p, 3);
                    el.textContent = Math.round(target * eased) + (p === 1 ? suffix : '');
                    if (p < 1) requestAnimationFrame(tick);
                    else el.textContent = target + suffix;
                }
                requestAnimationFrame(tick);
                statObserver.unobserve(el);
            });
        }, { threshold: 0.4 });

        statEls.forEach(el => statObserver.observe(el));
    }

    /* ── Supabase realtime product sync ── */
    if (window.SUPABASE_URL && window.SUPABASE_ANON_KEY) {
        const client = supabase.createClient(window.SUPABASE_URL, window.SUPABASE_ANON_KEY);
        client
            .channel('products-realtime')
            .on('postgres_changes', { event: '*', schema: 'public', table: 'products' },
                () => window.location.reload())
            .subscribe();
    }

    /* ── featured product auto-rotate (per category card) ── */
    document.querySelectorAll('.product-card[data-rotate]').forEach(card => {
        const slides = card.querySelectorAll('.feat-slide');
        if (slides.length <= 1) return;

        const nameEl  = card.querySelector('.product-name');
        const codeEl  = card.querySelector('.product-code');
        const descEl  = card.querySelector('.product-desc');
        const priceEl = card.querySelector('.product-price');
        const ctnEl   = card.querySelector('.product-ctn');

        let idx = 0;
        const stagger = (+card.dataset.index || 0) * 400; // offsets cards so they don't all flip in unison

        function swap() {
            slides[idx].classList.remove('active');
            idx = (idx + 1) % slides.length;
            const s = slides[idx];
            s.classList.add('active');

            // fade text out, swap, fade back in
            [nameEl, codeEl, descEl, priceEl, ctnEl].forEach(el => el && (el.style.opacity = 0));

            setTimeout(() => {
                card.setAttribute('href', card.href.replace(/\/product\/[^/?#]+/, `/product/${s.dataset.slug}`));
                if (nameEl)  nameEl.textContent  = s.dataset.name  || '';
                if (codeEl)  codeEl.textContent  = s.dataset.code  || '';
                if (descEl)  descEl.textContent  = s.dataset.desc  || '';
                if (priceEl) priceEl.textContent = 'RM ' + (s.dataset.price || '0.00');
                if (ctnEl)   ctnEl.textContent   = s.dataset.ctn ? `${s.dataset.ctn} pcs/ctn` : '';

                [nameEl, codeEl, descEl, priceEl, ctnEl].forEach(el => el && (el.style.opacity = 1));
            }, 250);
        }

        setTimeout(() => {
            setInterval(swap, 5000);
        }, stagger);
    });
});