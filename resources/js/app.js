import './session';
import './frota-motion';
import Modal from 'bootstrap/js/dist/modal';
import Dropdown from 'bootstrap/js/dist/dropdown';
import Collapse from 'bootstrap/js/dist/collapse';
import { initNavigation } from './navigation';
const temaFixo = () => new URLSearchParams(location.search).get('tema');
function aplicarTema(preferencia) {
    const tema =
        preferencia === 'system'
            ? matchMedia('(prefers-color-scheme: dark)').matches
                ? 'dark'
                : 'light'
            : preferencia;
    document.documentElement.dataset.bsTheme = ['light', 'dark'].includes(tema) ? tema : 'light';
}
function salvarTema(preferencia) {
    try {
        localStorage.setItem('frota-tema', preferencia);
    } catch (_) {}
    aplicarTema(preferencia);
}
function initTheme(root) {
    root.querySelectorAll('[data-theme-toggle]').forEach((botao) =>
        botao.addEventListener('click', () =>
            salvarTema(document.documentElement.dataset.bsTheme === 'dark' ? 'light' : 'dark'),
        ),
    );
    const temaMapa = { claro: 'light', escuro: 'dark', dispositivo: 'system' };
    root.querySelectorAll('[data-theme-select]').forEach((campo) => {
        try {
            if (!campo.dataset.themePersist) {
                campo.value =
                    localStorage.getItem('frota-tema') || document.documentElement.dataset.userTheme || 'system';
            }
        } catch (_) {}
        campo.addEventListener('change', () => salvarTema(temaMapa[campo.value] || campo.value));
    });
    const tema = temaFixo();
    if (['light', 'dark'].includes(tema)) {
        for (const link of root.querySelectorAll('a[href]')) {
            const destino = new URL(link.href, location.href);
            if (destino.origin === location.origin && !destino.hash) {
                destino.searchParams.set('tema', tema);
                link.href = destino.href;
            }
        }
    }
}
matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
    try {
        if (!temaFixo() && (localStorage.getItem('frota-tema') || 'system') === 'system') aplicarTema('system');
    } catch (_) {}
});
function initAccessForms(root) {
    const formularioReset = root.querySelector('[data-recovery-reset-form]');
    if (formularioReset) {
        const token = location.hash.slice(1),
            campo = formularioReset.querySelector('[name="token"]');
        if (/^[0-9a-f]{64}$/.test(token)) {
            campo.value = token;
            formularioReset.querySelector('[data-reset-submit]').disabled = false;
            history.replaceState(null, '', location.pathname + location.search);
        } else if (!/^[0-9a-f]{64}$/.test(campo.value)) {
            formularioReset.querySelector('[data-reset-link-error]').hidden = false;
        }
    }
    for (const botao of root.querySelectorAll('[data-password-toggle]')) {
        botao.addEventListener('click', () => {
            const campo = document.getElementById(botao.dataset.passwordToggle);
            campo.type = campo.type === 'password' ? 'text' : 'password';
            botao.textContent = campo.type === 'password' ? 'Mostrar' : 'Ocultar';
            botao.setAttribute('aria-label', `${botao.textContent} senha`);
        });
    }
}
let alterado = false,
    destinoPendente = null;
addEventListener('fleet-session-ended', () => {
    alterado = false;
});
addEventListener('fleet:discard-changes', () => {
    alterado = false;
});
document.addEventListener('input', (evento) => {
    if (evento.target.closest('[data-dirty-form]')) {
        alterado = true;
    }
});
addEventListener('beforeunload', (evento) => {
    if (alterado) {
        evento.preventDefault();
        evento.returnValue = '';
    }
});
document.addEventListener('click', (evento) => {
    const link = evento.target.closest?.('a[href]');
    if (
        evento.defaultPrevented ||
        !alterado ||
        !link ||
        link.target === '_blank' ||
        link.hasAttribute('download') ||
        link.getAttribute('href').startsWith('#') ||
        evento.shiftKey ||
        evento.altKey ||
        evento.ctrlKey ||
        evento.metaKey
    )
        return;
    evento.preventDefault();
    destinoPendente = () => location.assign(link.href);
    Modal.getOrCreateInstance(document.getElementById('discard-changes')).show(link);
});
document.querySelector('[data-discard-confirm]')?.addEventListener('click', () => {
    alterado = false;
    destinoPendente?.();
});
addEventListener('pageshow', () =>
    document.querySelectorAll('form[aria-busy]').forEach((formulario) => {
        formulario.removeAttribute('aria-busy');
        formulario.querySelector('[type=submit]')?.removeAttribute('disabled');
        formulario.querySelector('.submit-loading')?.classList.add('d-none');
    }),
);

function initReviewForms(root) {
    for (const formulario of root.querySelectorAll('[data-review-form]')) {
        const etapas = [...formulario.querySelectorAll('.form-stage')];
        let etapa = 0;
        function mostrarEtapa(indice) {
            etapa = indice;
            etapas.forEach((painel, i) => {
                painel.hidden = i !== indice;
            });
            formulario.querySelectorAll('[data-step-label]').forEach((rotulo, i) => {
                rotulo.classList.toggle('active', i === indice);
                if (i === indice) rotulo.setAttribute('aria-current', 'step');
                else rotulo.removeAttribute('aria-current');
            });
            formulario.querySelector('[data-step-prev]')?.toggleAttribute('hidden', indice === 0);
            formulario.querySelector('[data-step-next]')?.toggleAttribute('hidden', indice >= etapas.length - 1);
            formulario
                .querySelector('[data-review-submit]')
                ?.toggleAttribute('hidden', etapas.length > 0 && indice < etapas.length - 1);
        }
        function validar(campos) {
            const partida = formulario.querySelector('[data-date-start]'),
                retorno = formulario.querySelector('[data-date-end]');
            if (retorno)
                retorno.setCustomValidity(
                    partida?.value && retorno.value && retorno.value <= partida.value
                        ? 'O retorno deve ser posterior à partida.'
                        : '',
                );
            for (const arquivo of formulario.querySelectorAll('input[type=file]'))
                arquivo.setCustomValidity(
                    [...arquivo.files].some((item) => item.size > 10 * 1024 * 1024)
                        ? 'Selecione arquivos de até 10 MB.'
                        : '',
                );
            const invalido = campos.find((campo) => !campo.checkValidity());
            if (!invalido) return true;
            const painel = invalido.closest('.form-stage');
            if (painel) mostrarEtapa(etapas.indexOf(painel));
            invalido.reportValidity();
            invalido.focus();
            formulario.classList.add('was-validated');
            return false;
        }
        formulario.querySelector('[data-step-next]')?.addEventListener('click', () => {
            if (validar([...etapas[etapa].querySelectorAll('input,select,textarea')])) {
                mostrarEtapa(etapa + 1);
                etapas[etapa].querySelector('h2')?.focus();
            }
        });
        formulario
            .querySelector('[data-step-prev]')
            ?.addEventListener('click', () => mostrarEtapa(Math.max(0, etapa - 1)));
        root.querySelector(`[data-confirm-operation][form="${formulario.id}"]`)?.addEventListener('click', () => {
            formulario.dataset.reviewConfirmed = 'true';
            alterado = false;
        });
        formulario.addEventListener('submit', (evento) => {
            if (formulario.dataset.reviewConfirmed === 'true') return;
            evento.preventDefault();
            if (!validar([...formulario.querySelectorAll('input,select,textarea')])) return;
            const modal = document.getElementById(formulario.dataset.reviewForm),
                resumo = modal.querySelector('[data-review-summary]');
            resumo.replaceChildren();
            for (const campo of formulario.querySelectorAll(
                'input:not([type=hidden]):not([type=password]),select,textarea',
            )) {
                if (campo.type === 'checkbox' && !campo.checked) continue;
                const rotulo = document.querySelector(`label[for="${CSS.escape(campo.id)}"]`)?.textContent.trim();
                if (!rotulo) continue;
                const item = document.createElement('div'),
                    titulo = document.createElement('dt'),
                    valor = document.createElement('dd');
                titulo.textContent = rotulo;
                valor.textContent =
                    campo.type === 'file'
                        ? [...campo.files].map((arquivo) => arquivo.name).join(', ') || 'Nenhum arquivo'
                        : campo.tagName === 'SELECT'
                          ? campo.selectedOptions[0]?.text || '—'
                          : campo.value || '—';
                item.append(titulo, valor);
                resumo.append(item);
            }
            Modal.getOrCreateInstance(modal).show(formulario.querySelector('[data-review-submit]'));
        });
        if (etapas.length) mostrarEtapa(0);
    }
}

function initPage(root) {
    initTheme(root);
    initAccessForms(root);
    initReviewForms(root);
    for (const modal of root.querySelectorAll('.modal')) {
        let abertura;
        modal.addEventListener('show.bs.modal', (evento) => {
            abertura = evento.relatedTarget || document.activeElement;
        });
        modal.addEventListener('hidden.bs.modal', () => {
            if (abertura?.isConnected) abertura.focus({ preventScroll: true });
        });
    }
    for (const formulario of root.querySelectorAll('form[data-loading-form]')) {
        formulario.addEventListener('submit', (evento) => {
            if (!formulario.checkValidity()) return;
            if (alterado && formulario.hasAttribute('data-profile-switch')) {
                evento.preventDefault();
                destinoPendente = () => {
                    alterado = false;
                    formulario.requestSubmit();
                };
                Modal.getOrCreateInstance(document.getElementById('discard-changes')).show(evento.submitter);
                return;
            }
            formulario.setAttribute('aria-busy', 'true');
            formulario.querySelector('[type=submit]')?.setAttribute('disabled', '');
            formulario.querySelector('.submit-loading')?.classList.remove('d-none');
        });
    }
    const observers = [];
    for (const palco of root.querySelectorAll('[data-device-stage]')) {
        const iframe = palco.querySelector('iframe'),
            largura = Number(palco.dataset.deviceStage);
        const ajustar = () => {
            const escala = palco.clientWidth / largura;
            iframe.style.width = `${largura}px`;
            iframe.style.height = `${palco.clientHeight / escala}px`;
            iframe.style.transform = `scale(${escala})`;
        };
        const observer = new ResizeObserver(ajustar);
        observer.observe(palco);
        observers.push(observer);
        ajustar();
    }

    for (const botao of root.querySelectorAll('[data-report-reload]'))
        botao.addEventListener('click', () => {
            for (const campo of botao.form.querySelectorAll('input[name="campos[]"]')) campo.disabled = true;
        });
    for (const escolha of root.querySelectorAll('[data-checklist-result]'))
        escolha.addEventListener('change', () => {
            const nota = escolha.closest('.row').querySelector('[data-checklist-note]');
            nota.required = escolha.value === 'problema';
        });
    for (const escolha of root.querySelectorAll('[data-fuel-type]'))
        escolha.addEventListener('change', () => {
            const unidade = escolha.form.querySelector('[data-fuel-unit]');
            const correta = { gasolina: 'litro', etanol: 'litro', diesel: 'litro', gnv: 'm3', eletricidade: 'kwh' }[
                escolha.value
            ];
            if (correta) unidade.value = correta;
        });

    // Confere a selecao antes de abrir a confirmacao de aprovacao.
    root.querySelector('[data-request-approve]')?.addEventListener('click', () => {
        const formulario = document.getElementById('approve-request');
        if (formulario.reportValidity()) Modal.getOrCreateInstance(document.getElementById('request-approve')).show();
    });

    const reabrirSolicitacao = root.querySelector('[data-request-reopen]');
    if (reabrirSolicitacao) {
        const modal = document.getElementById(`request-${reabrirSolicitacao.dataset.requestReopen}`);
        if (modal) Modal.getOrCreateInstance(modal).show();
    }

    const reabrirAnexoChamado = root.querySelector('[data-ticket-attach-reopen]');
    if (reabrirAnexoChamado) {
        const modal = document.getElementById('ticket-attach');
        if (modal) Modal.getOrCreateInstance(modal).show();
    }

    return (outgoing) => {
        observers.forEach((observer) => observer.disconnect());
        for (const [selector, component] of [
            ['.modal', Modal],
            ['.collapse', Collapse],
            ['[data-bs-toggle="dropdown"]', Dropdown],
        ]) {
            outgoing.querySelectorAll(selector).forEach((element) => component.getInstance(element)?.dispose());
        }
    };
}

const disposeInitialPage = initPage(document);
initNavigation(initPage, () => alterado, disposeInitialPage);
