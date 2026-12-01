<x-layouts.base titulo="Erro interno do sistema">
    <main id="main-content" class="auth-wrapper" tabindex="-1">
        <x-ui.logo />
        <h1 class="mt-4">Erro interno do sistema</h1>
        <p>Ocorreu uma falha inesperada ao processar sua solicitação. Tente novamente em instantes.</p>
        <a href="{{ route('login') }}" class="btn btn-outline-secondary">Voltar ao acesso</a>
    </main>
</x-layouts.base>
