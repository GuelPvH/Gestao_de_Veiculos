import Dropdown from 'bootstrap/js/dist/dropdown';
import Offcanvas from 'bootstrap/js/dist/offcanvas';

const mainSelector = '.app-shell #main-content';
const sessionSelector = '[data-session-status]';
const pageAssets = 'script, link[rel="stylesheet"], link[rel="modulepreload"]';
const needsFullPage = 'script, .leaflet-container';
const fileRoute = /\/(?:(?:anexos|documentos|comprovantes)\/\d+|comprovante|arquivo|cnh)\/?$/;
const fullPageRoute = /^\/(?:monitoramento(?:\/\d+)?|historico-trajetos|solicitacoes\/novo|agenda\/reservas\/\d+)\/?$/;

export function initNavigation(initPage, isDirty, disposePage) {
    const panel = document.querySelector(sessionSelector);
    if (!panel?.dataset.sessionScope || !document.querySelector(mainSelector)) return;

    const progress = document.createElement('div');
    progress.className = 'fleet-nav-progress';
    progress.setAttribute('aria-hidden', 'true');
    progress.hidden = true;
    document.body.append(progress);
    let current = new URL(location.href);
    let position = history.state?.fleetPosition ?? 0;
    history.replaceState({ ...history.state, fleetPosition: position }, '');
    let prefetched, pending;

    function destination(event) {
        if (
            event.defaultPrevented ||
            event.button !== 0 ||
            event.ctrlKey ||
            event.metaKey ||
            event.shiftKey ||
            event.altKey ||
            isDirty() ||
            document.querySelector('.modal.show') ||
            document.querySelector(mainSelector)?.querySelector(needsFullPage)
        )
            return;
        const link = event.target.closest?.('.app-shell a[href]');
        if (!link || link.matches('[target], [download], [data-bs-toggle], [data-bs-dismiss]')) return;
        const url = new URL(link.href, location.href);
        if (
            url.origin === location.origin &&
            url.searchParams.get('tema') === current.searchParams.get('tema') &&
            !url.hash &&
            !link.getAttribute('href').startsWith('#') &&
            !fileRoute.test(url.pathname) &&
            !fullPageRoute.test(url.pathname) &&
            url.href !== location.href
        )
            return url;
    }

    function request(url) {
        const controller = new AbortController();
        const result = (async () => {
            const started = performance.now();
            const response = await fetch(url, {
                headers: { Accept: 'text/html' },
                cache: 'no-store',
                redirect: 'manual',
                signal: AbortSignal.any([controller.signal, AbortSignal.timeout(8000)]),
            });
            if (!response.ok || !response.headers.get('Content-Type')?.includes('text/html')) return null;
            const html = new DOMParser().parseFromString(await response.text(), 'text/html');
            const session = html.querySelector(sessionSelector);
            const state = JSON.parse(session?.dataset.sessionInitial || 'null');
            return { html, session, state, started };
        })().catch(() => null);
        return { url: url.href, controller, result };
    }

    function stopPrefetch() {
        prefetched?.controller.abort();
        prefetched = null;
    }

    function cancel() {
        stopPrefetch();
        pending?.controller.abort();
        pending = null;
        progress.hidden = true;
    }

    document.addEventListener('pointerdown', (event) => {
        stopPrefetch();
        if (event.pointerType !== 'mouse') return;
        const url = destination(event);
        if (!url || pending || !event.isPrimary) return;
        const preload = request(url);
        prefetched = preload;
        setTimeout(() => {
            if (prefetched === preload) stopPrefetch();
        }, 1200);
    });
    document.addEventListener('pointercancel', stopPrefetch);
    document.addEventListener('submit', cancel);
    addEventListener('fleet-session-ended', cancel);
    addEventListener('pagehide', cancel);

    function compatible(html, nextMain, nextPanel) {
        if (
            !nextMain ||
            nextMain.querySelector(needsFullPage) ||
            nextPanel?.dataset.sessionScope !== panel.dataset.sessionScope ||
            !nextPanel.dataset.sessionInitial ||
            nextPanel.querySelector('[name="_token"]')?.value !== panel.querySelector('[name="_token"]')?.value
        )
            return false;

        // Só reaproveita a página quando os assets e a estrutura da conta continuam válidos.
        const assets = (root) => [...root.querySelectorAll(pageAssets)].map((asset) => asset.outerHTML).join('');
        const account = (root) =>
            [...root.querySelectorAll('.header-unit, .account-button, .sidebar-footer, .app-footer')]
                .map((node) => node.textContent.trim())
                .join('\n');
        const menu = (root) =>
            [...root.querySelectorAll('.fleet-sidebar nav a')].map((link) => {
                const href = new URL(link.getAttribute('href'), location.href);
                href.searchParams.delete('tema');
                return [href.href, link.textContent.trim()];
            });
        return (
            html.documentElement.dataset.userTheme === document.documentElement.dataset.userTheme &&
            assets(html) === assets(document) &&
            account(html) === account(document) &&
            JSON.stringify(menu(html)) === JSON.stringify(menu(document))
        );
    }

    async function navigate(url, popPosition) {
        const fromHistory = popPosition !== undefined;
        pending?.controller.abort();
        const load = prefetched?.url === url.href ? prefetched : request(url);
        if (load !== prefetched) stopPrefetch();
        prefetched = null;
        pending = load;
        progress.hidden = false;
        const page = await load.result;
        if (pending !== load) return;
        pending = null;
        progress.hidden = true;
        if (!fromHistory && (isDirty() || document.querySelector('.modal.show'))) return;
        const html = page?.html;
        const nextMain = html?.querySelector(mainSelector);
        if (!page?.state || !compatible(html, nextMain, page.session)) {
            if (fromHistory) location.reload();
            else location.assign(url.href);
            return;
        }

        if (!fromHistory) history.pushState({ fleetPosition: ++position }, '', url);
        else position = popPosition;
        current = url;
        const focusMain = () => nextMain.focus({ preventScroll: true });
        const offcanvas = document.getElementById('fleet-menu');
        if (offcanvas?.matches('.show, .showing')) {
            offcanvas.addEventListener('hidden.bs.offcanvas', focusMain, { once: true });
            Offcanvas.getInstance(offcanvas)?.hide();
        }
        document.querySelectorAll('.app-header [data-bs-toggle="dropdown"].show').forEach((toggle) => {
            Dropdown.getInstance(toggle)?.hide();
        });
        const nextLinks = html.querySelectorAll('.fleet-sidebar nav a');
        document.querySelectorAll('.fleet-sidebar nav a').forEach((link, index) => {
            const active = nextLinks[index].hasAttribute('aria-current');
            link.classList.toggle('active', active);
            if (active) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        });
        const main = document.querySelector(mainSelector);
        disposePage(main);
        main.replaceWith(nextMain);
        document.title = html.title;
        disposePage = initPage(nextMain);
        if (!fromHistory) scrollTo(0, 0);
        focusMain();
        dispatchEvent(
            new CustomEvent('fleet:session-snapshot', {
                detail: {
                    scope: page.session.dataset.sessionScope,
                    state: page.state,
                    transit: performance.now() - page.started,
                },
            }),
        );
    }

    document.addEventListener('click', (event) => {
        const url = destination(event);
        if (!url) return;
        event.preventDefault();
        navigate(url);
    });
    addEventListener('popstate', (event) => {
        cancel();
        const url = new URL(location.href);
        if (url.pathname === current.pathname && url.search === current.search) return;
        const nextPosition = event.state?.fleetPosition;
        if (isDirty() && Number.isInteger(nextPosition)) {
            if (confirm('Descartar alterações e sair desta página?')) {
                dispatchEvent(new Event('fleet:discard-changes'));
            } else {
                history.go(position - nextPosition);
                return;
            }
        }
        if (
            !Number.isInteger(nextPosition) ||
            url.hash ||
            url.searchParams.get('tema') !== current.searchParams.get('tema') ||
            document.querySelector('.modal.show') ||
            document.querySelector(mainSelector)?.querySelector(needsFullPage)
        ) {
            location.reload();
            return;
        }
        navigate(url, nextPosition);
    });
}
