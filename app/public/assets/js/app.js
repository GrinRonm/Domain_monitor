(() => {
    'use strict';

    const csrf = document.body.dataset.csrf || document.querySelector('meta[name="csrf-token"]')?.content || '';

    const toast = (message, type = 'info') => {
        const root = document.getElementById('toastRoot');
        if (!root) return;
        const el = document.createElement('div');
        el.className = `toast ${type}`;
        el.textContent = message;
        root.appendChild(el);
        setTimeout(() => {
            el.style.opacity = '0';
            el.style.transform = 'translateY(6px)';
            el.style.transition = 'all .2s ease';
            setTimeout(() => el.remove(), 220);
        }, 5200);
    };

    const api = async (path, options = {}) => {
        const headers = { Accept: 'application/json', ...(options.headers || {}) };
        let body = options.body;
        if (body && typeof body !== 'string') {
            headers['Content-Type'] = 'application/json';
            body = JSON.stringify(body);
        }
        if ((options.method || 'GET').toUpperCase() !== 'GET') {
            headers['X-CSRF-Token'] = csrf;
        }
        const response = await fetch(path, { ...options, headers, body, credentials: 'same-origin' });
        let payload = null;
        try {
            payload = await response.json();
        } catch (e) {
            throw new Error('Сервер вернул некорректный ответ.');
        }
        if (!response.ok || payload.ok === false) {
            throw new Error(payload?.error?.message || `Ошибка запроса (${response.status})`);
        }
        return payload.data;
    };

    window.DM = { api, toast, csrf };

    const setupSidebar = () => {
        const sidebar = document.getElementById('sidebar');
        const toggle = document.getElementById('menuToggle');
        const overlay = document.getElementById('sidebarOverlay');
        if (!sidebar || !toggle) return;
        const close = () => {
            sidebar.classList.remove('is-open');
            overlay?.classList.remove('is-open');
            toggle.setAttribute('aria-expanded', 'false');
        };
        toggle.addEventListener('click', () => {
            const open = !sidebar.classList.contains('is-open');
            sidebar.classList.toggle('is-open', open);
            overlay?.classList.toggle('is-open', open);
            toggle.setAttribute('aria-expanded', String(open));
        });
        overlay?.addEventListener('click', close);
        sidebar.querySelectorAll('a').forEach((link) => link.addEventListener('click', close));
        window.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') close();
        });
    };

    const setupAlerts = () => {
        document.querySelectorAll('.alert').forEach((alert) => {
            const close = alert.querySelector('.alert-close');
            close?.addEventListener('click', () => alert.remove());
        });
    };

    const setupConfirm = () => {
        document.querySelectorAll('form[data-confirm]').forEach((form) => {
            form.addEventListener('submit', (event) => {
                if (!window.confirm(form.dataset.confirm || 'Подтвердить действие?')) {
                    event.preventDefault();
                }
            });
        });
    };

    const setupRefresh = () => {
        document.querySelectorAll('#refreshDomain, .refresh-domain').forEach((button) => {
            button.addEventListener('click', async () => {
                const domain = button.dataset.domain;
                if (!domain) return;
                const original = button.innerHTML;
                button.disabled = true;
                button.setAttribute('aria-busy', 'true');
                button.textContent = 'Проверяем…';
                try {
                    await api(`/api/domain/${encodeURIComponent(domain)}/refresh`, { method: 'POST' });
                    toast(`Проверка ${domain} завершена.`, 'success');
                    setTimeout(() => window.location.reload(), 350);
                } catch (error) {
                    toast(error.message, 'error');
                    button.disabled = false;
                    button.removeAttribute('aria-busy');
                    button.innerHTML = original;
                }
            });
        });
    };

    const setupExamples = () => {
        document.querySelectorAll('.example-domain').forEach((button) => {
            button.addEventListener('click', () => {
                const form = button.closest('section')?.querySelector('form.search-form') || document.querySelector('form.search-form');
                const input = form?.querySelector('input[name="domain"]');
                if (!form || !input) return;
                input.value = button.dataset.domain || '';
                input.focus();
                if (typeof form.requestSubmit === 'function') form.requestSubmit();
            });
        });
    };

    const setupSearchLoading = () => {
        document.querySelectorAll('form.search-form').forEach((form) => {
            form.addEventListener('submit', () => {
                const button = form.querySelector('button[type="submit"]');
                if (!button) return;
                button.disabled = true;
                button.dataset.original = button.innerHTML;
                button.textContent = 'Проверяем…';
            });
        });
    };

    const setupShortScan = () => {
        const root = document.querySelector('[data-scan-live]');
        if (!root) return;
        const tld = root.dataset.tld;
        const length = root.dataset.length;
        let status = root.dataset.status || '';
        if (!tld || !length) return;

        const fields = (name) => document.querySelectorAll(`[data-scan-field="${name}"]`);
        const number = new Intl.NumberFormat('ru-RU');
        const labels = {
            pending: 'В очереди',
            running: 'Идёт сканирование',
            paused: 'Пауза',
            completed: 'Завершено',
            failed: 'Ошибка',
        };
        const tones = {
            pending: 'warning',
            running: 'success',
            paused: 'muted',
            completed: 'success',
            failed: 'danger',
        };

        const params = new URLSearchParams(window.location.search);
        const canAutoReload = !params.has('page') && !params.has('q') && !params.has('confidence');
        let lastReload = Date.now();
        let reloaded = false;

        const poll = async () => {
            try {
                const data = await api(`/api/available/status?tld=${encodeURIComponent(tld)}&length=${encodeURIComponent(length)}`);
                const scan = data?.scan;
                if (!scan) return;
                fields('checked').forEach((el) => { el.textContent = number.format(scan.checked); });
                fields('available').forEach((el) => { el.textContent = number.format(scan.available); });
                fields('registered').forEach((el) => { el.textContent = number.format(scan.registered); });
                fields('errors').forEach((el) => { el.textContent = number.format(scan.errors); });
                fields('verified').forEach((el) => { el.textContent = number.format(data.counts?.available_verified || 0); });
                fields('progress').forEach((el) => { el.style.width = `${Math.min(100, scan.progress)}%`; });
                fields('progress_label').forEach((el) => { el.textContent = String(scan.progress).replace('.', ','); });
                fields('status_label').forEach((el) => { el.textContent = labels[scan.status] || scan.status; });

                const badge = document.querySelector('[data-scan-status-badge]');
                if (badge) {
                    badge.className = `badge badge-${tones[scan.status] || 'muted'}`;
                }

                if (scan.status !== status) {
                    status = scan.status;
                    if (['completed', 'paused', 'failed'].includes(status) && !reloaded) {
                        reloaded = true;
                        setTimeout(() => window.location.reload(), 900);
                    }
                }

                if (
                    canAutoReload &&
                    ['pending', 'running'].includes(status) &&
                    Date.now() - lastReload > 45000
                ) {
                    lastReload = Date.now();
                    window.location.reload();
                }
            } catch (error) {
                // Status polling is best-effort; keep the page usable.
            }
        };

        if (['pending', 'running'].includes(status)) {
            setInterval(poll, 8000);
            poll();
        }
    };

    const drawChart = () => {
        const canvas = document.getElementById('checksChart');
        if (!canvas) return;
        let labels = [];
        let values = [];
        try {
            labels = JSON.parse(canvas.dataset.labels || '[]');
            values = JSON.parse(canvas.dataset.values || '[]');
        } catch (e) {
            return;
        }
        if (!Array.isArray(labels) || !Array.isArray(values) || values.length === 0) return;

        const ctx = canvas.getContext('2d');
        const dpr = Math.min(window.devicePixelRatio || 1, 2);
        const rect = canvas.getBoundingClientRect();
        const width = Math.max(300, rect.width);
        const height = 220;
        canvas.width = Math.floor(width * dpr);
        canvas.height = Math.floor(height * dpr);
        canvas.style.height = `${height}px`;
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        ctx.clearRect(0, 0, width, height);

        const padding = { top: 14, right: 10, bottom: 26, left: 30 };
        const chartW = width - padding.left - padding.right;
        const chartH = height - padding.top - padding.bottom;
        const max = Math.max(1, ...values);
        const niceMax = Math.max(4, Math.ceil(max / 4) * 4);
        const steps = 4;

        ctx.font = '10px Inter, Segoe UI, sans-serif';
        ctx.textAlign = 'right';
        ctx.textBaseline = 'middle';
        for (let i = 0; i <= steps; i++) {
            const y = padding.top + (chartH / steps) * i;
            const value = Math.round(niceMax - (niceMax / steps) * i);
            ctx.strokeStyle = 'rgba(148, 163, 184, 0.08)';
            ctx.lineWidth = 1;
            ctx.beginPath();
            ctx.moveTo(padding.left, y);
            ctx.lineTo(width - padding.right, y);
            ctx.stroke();
            ctx.fillStyle = '#64748B';
            ctx.fillText(String(value), padding.left - 7, y);
        }

        const gap = Math.max(5, Math.min(16, chartW / values.length * 0.35));
        const barW = Math.max(4, (chartW - gap * (values.length - 1)) / values.length);
        values.forEach((value, index) => {
            const x = padding.left + index * (barW + gap);
            const h = Math.max(value > 0 ? 3 : 0, (value / niceMax) * chartH);
            const y = padding.top + chartH - h;
            const gradient = ctx.createLinearGradient(0, y, 0, y + h);
            gradient.addColorStop(0, '#818CF8');
            gradient.addColorStop(1, 'rgba(79, 70, 229, .35)');
            ctx.fillStyle = gradient;
            const radius = Math.min(5, barW / 2);
            ctx.beginPath();
            if (ctx.roundRect) {
                ctx.roundRect(x, y, barW, h, [radius, radius, 2, 2]);
            } else {
                ctx.rect(x, y, barW, h);
            }
            ctx.fill();

            ctx.fillStyle = '#64748B';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'top';
            if (values.length <= 14 || index % 2 === 0) {
                ctx.fillText(labels[index] || '', x + barW / 2, height - 20);
            }
        });
    };

    let resizeTimer = null;
    window.addEventListener('resize', () => {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(drawChart, 120);
    });

    document.addEventListener('DOMContentLoaded', () => {
        setupSidebar();
        setupAlerts();
        setupConfirm();
        setupRefresh();
        setupExamples();
        setupSearchLoading();
        setupShortScan();
        drawChart();
    });
})();
