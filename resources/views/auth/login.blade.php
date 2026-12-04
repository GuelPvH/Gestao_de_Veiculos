<x-layouts.base
    titulo="Acesso"
    :referrer="($turnstileAtivo ?? false) ? 'strict-origin-when-cross-origin' : 'no-referrer'"
>
    @if (! empty($turnstileAtivo))
        <x-slot:head>
            <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
        </x-slot:head>
    @endif
    <main class="auth-page" id="main-content" tabindex="-1">
        <section class="auth-hero" aria-label="Gestão da frota">
            <img
                class="auth-login-photo"
                src="{{ asset('images/login/frota.png') }}"
                style="height: 100%; width: 100%"
            />
            <x-ui.logo variante="horizontal" superficie="azul" :entrada="true" />
            <div class="auth-hero-message">
                <div class="auth-hero-headline">
                    Cada viagem.<br class="d-md-none" />
                    Tudo sob controle.
                </div>
                <p
                    class="auth-hero-subtext"
                    style="font-size: clamp(1rem, 1vw, 2.25rem)"
                >Solicitações, veículos e pessoas conectados em uma operação mais organizada.</p>
            </div>
        </section>
        <section class="auth-right">
            <div class="auth-form">
                <h1>Acesse o sistema</h1>
                <p class="text-body-secondary mb-4">Entre com seu CPF. Se sua conta ainda usa o identificador institucional, ele continua válido.</p>
                <x-ui.feedback />
                <form action="{{ route('login.submit') }}" method="post" data-loading-form>
                    @csrf
                    <x-forms.field
                        nome="identificador"
                        rotulo="CPF ou identificador institucional"
                        :obrigatorio="true"
                        autocomplete="username"
                        maxlength="100"
                    />
                    <x-forms.password />
                    @if (! empty($turnstileAtivo))
                        <div class="mb-3">
                            <div
                                class="cf-turnstile"
                                data-sitekey="{{ $turnstileSiteKey }}"
                                data-language="pt-BR"
                                data-theme="auto"
                            ></div>
                            @error ('cf-turnstile-response')
                                <div class="invalid-feedback d-block">{{ $message }}</div>
                            @enderror
                        </div>
                    @endif
                    <button type="submit" class="btn btn-primary w-100">Acessar</button><x-ui.loading />
                </form>
                <a href="{{ route('recovery.index') }}" class="mt-3">Esqueci minha senha</a>
            </div>
        </section>
    </main>
</x-layouts.base>
