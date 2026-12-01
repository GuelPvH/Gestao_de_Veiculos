<?php

namespace Tests\Feature;

use App\Http\Middleware\PrivateResponse;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\Auth\ProcedureRunner;
use App\Services\Auth\TurnstileVerifier;
use App\Services\Authorization\AccessContext;
use App\Services\Drivers\DriverWorkflow;
use App\Services\Monitoring\TrackerWorkflow;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ReadFixture;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        ReadFixture::create();
    }

    protected function tearDown(): void
    {
        TrustProxies::flushState();
        parent::tearDown();
    }

    private function mockProcedures(): void
    {
        $procedimentos = Mockery::mock(ProcedureRunner::class);
        $procedimentos->shouldReceive('call')
            ->withArgs(fn (string $nome): bool => in_array($nome, ['sp_exigir_permissao', 'sp_auditar'], true))
            ->andReturn([]);
        app()->instance(ProcedureRunner::class, $procedimentos);
    }

    private function fakePdf(string $nome = 'documento.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nome, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
    }

    public function test_tracker_workflow_blocks_cross_unit_update_and_level_one_scope_bypass(): void
    {
        ReadFixture::profile(1);
        DB::table('vw_permissoes_efetivas')->delete();
        ReadFixture::grant('frota', 'gerenciar', 2);
        app(AccessContext::class)->load(app(AccessContext::class)->link());

        DB::table('rastreadores')->insert([
            'id' => 10,
            'provedor' => 'SASCAR',
            'identificador_externo' => 'IMEI-OUTRA-UNIDADE',
            'tipo' => 'gps',
            'modelo' => 'S-Track',
            'ativo' => 1,
        ]);
        // Veículo 3 pertence à unidade 2 no ReadFixture, enquanto o vínculo ativo pertence à unidade 1.
        DB::table('veiculo_rastreadores')->insert([
            'id' => 10,
            'veiculo_id' => 3,
            'rastreador_id' => 10,
            'instalado_em' => '2026-10-01 08:00:00',
            'instalado_por' => 1,
        ]);

        try {
            app(TrackerWorkflow::class)->updateTracker(10, [
                'provedor' => 'SASCAR',
                'identificador_externo' => 'IMEI-OUTRA-UNIDADE',
                'tipo' => 'gps',
                'modelo' => 'Alterado',
                'ativo' => 0,
            ]);
            $this->fail('Era esperado bloqueio 403 ao alterar rastreador instalado em outra unidade.');
        } catch (HttpException $erro) {
            $this->assertSame(403, $erro->getStatusCode());
        }

        ReadFixture::profile(1);
        DB::table('vw_permissoes_efetivas')->delete();
        ReadFixture::grant('rastreamento', 'consultar', 1);
        ReadFixture::grant('frota', 'gerenciar', 1);
        app(AccessContext::class)->load(app(AccessContext::class)->link());

        $fluxo = app(TrackerWorkflow::class);
        $this->assertFalse($fluxo->canManage());
        $this->assertSame([], $fluxo->availableVehiclesForInstall());
        $this->assertCount(0, $fluxo->listTrackers());
    }

    public function test_fine_proof_form_masks_value_without_ver_valores_permission(): void
    {
        ReadFixture::profile(1);
        DB::table('vw_permissoes_efetivas')->delete();
        ReadFixture::grant('multas', 'consultar', 3);
        ReadFixture::grant('multas', 'enviar_comprovante', 3);
        app(AccessContext::class)->load(app(AccessContext::class)->link());

        $this->get(route('fines.operation', ['registro' => 1, 'acao' => 'proof']))
            ->assertOk()
            ->assertSee('Valor declarado')
            ->assertDontSee('12345.67', false);
    }

    public function test_driver_workflow_blocks_level_one_self_manage_and_discards_previous_cnh(): void
    {
        Storage::fake('local');

        ReadFixture::profile(1);
        DB::table('vw_permissoes_efetivas')->delete();
        ReadFixture::grant('usuarios', 'consultar', 1);
        ReadFixture::grant('usuarios', 'editar', 1);
        app(AccessContext::class)->load(app(AccessContext::class)->link());

        $fluxo = app(DriverWorkflow::class);
        $this->assertFalse($fluxo->canManage());

        try {
            $fluxo->create([
                'usuario_id' => 1,
                'numero_cnh' => '01234567890',
                'categoria_cnh' => 'B',
                'categorias_autorizadas' => 'B',
                'validade_cnh' => '2029-12-31',
                'ativo' => 1,
            ]);
            $this->fail('Era esperado bloqueio 403 para nível 1.');
        } catch (HttpException $erro) {
            $this->assertSame(403, $erro->getStatusCode());
        }

        ReadFixture::profile(2);
        $this->mockProcedures();

        Storage::disk('local')->put('anexos/cnh-antiga-terceiro.pdf', 'conteudo-antigo');
        DB::table('arquivos')->insert([
            'id' => 99,
            'enviado_por' => 2,
            'chave_armazenamento' => 'anexos/cnh-antiga-terceiro.pdf',
            'nome_original' => 'cnh-antiga.pdf',
            'tipo_mime' => 'application/pdf',
            'tamanho_bytes' => 15,
            'situacao' => 'disponivel',
        ]);
        DB::table('motoristas')->insert([
            'usuario_id' => 2,
            'numero_cnh' => '99887766554',
            'categoria_cnh' => 'B',
            'categorias_autorizadas' => 'B',
            'validade_cnh' => '2029-12-31',
            'ativo' => 1,
            'cnh_arquivo_id' => 99,
        ]);

        $this->post(route('drivers.update', 2), [
            'numero_cnh' => '99887766554',
            'categoria_cnh' => 'C',
            'categorias_autorizadas' => 'B,C',
            'validade_cnh' => '2030-01-31',
            'ativo' => 1,
            'cnh_arquivo' => $this->fakePdf('cnh-nova.pdf'),
        ])->assertRedirect(route('drivers.show', 2));

        $this->assertSame('arquivado', DB::table('arquivos')->where('id', 99)->value('situacao'));
        Storage::disk('local')->assertMissing('anexos/cnh-antiga-terceiro.pdf');
    }

    public function test_invite_resend_requires_valid_fleet_session(): void
    {
        Auth::login(User::findOrFail(1));

        $this->post(route('identity.resend'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_admin_temporary_credential_rate_limit_persists_after_success(): void
    {
        ReadFixture::profile(4);
        $this->mockProcedures();
        DB::table('usuarios')->where('id', 1)->update([
            'senha_hash' => password_hash('SenhaAdminTeste!123', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
        DB::table('usuarios')->where('id', 2)->update([
            'identificador' => '11144477735',
        ]);
        RateLimiter::clear('fleet-admin-credential:'.hash('sha256', '1'));

        $dados = ['senha_atual' => 'SenhaAdminTeste!123', 'justificativa' => 'Identidade confirmada para recuperação.'];
        for ($tentativa = 0; $tentativa < 5; $tentativa++) {
            $this->post(route('users.temporary', 2), $dados)->assertRedirect(route('users.show', 2));
        }

        $this->post(route('users.temporary', 2), $dados)->assertStatus(429);
    }

    public function test_turnstile_verifier_checks_hostname_when_present(): void
    {
        config([
            'services.turnstile.enabled' => true,
            'services.turnstile.site_key' => '0x4AAAAAAATestSiteKey',
            'services.turnstile.secret_key' => '0x4AAAAAAATestSecretKey',
            'services.turnstile.verify_url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
            'services.turnstile.expected_hostname' => null,
        ]);

        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::sequence()
                ->push(['success' => true, 'hostname' => 'outro.exemplo.com'], 200)
                ->push(['success' => true, 'hostname' => 'frota.pf.gov.br'], 200)
                ->push(['success' => true], 200),
        ]);

        $verifier = app(TurnstileVerifier::class);
        $this->assertFalse($verifier->verify('token-1', '127.0.0.1', 'frota.pf.gov.br'));
        $this->assertTrue($verifier->verify('token-2', '127.0.0.1', 'frota.pf.gov.br'));
        $this->assertTrue($verifier->verify('token-3', '127.0.0.1', 'frota.pf.gov.br'));
    }

    public function test_solicitacoes_download_returns_404_when_file_is_missing_on_disk(): void
    {
        Storage::fake('local');
        ReadFixture::profile(1);

        DB::table('arquivos')->insert([
            'id' => 50,
            'enviado_por' => 1,
            'chave_armazenamento' => 'anexos/inexistente.pdf',
            'nome_original' => 'inexistente.pdf',
            'tipo_mime' => 'application/pdf',
            'tamanho_bytes' => 10,
            'situacao' => 'disponivel',
        ]);
        DB::table('anexos')->insert([
            'id' => 50,
            'revisao_id' => 1,
            'arquivo_id' => 50,
            'criado_em' => '2026-10-05 12:00:00',
        ]);

        $this->get(route('solicitacoes.download', ['registro' => 1, 'anexo' => 50]))->assertNotFound();
    }

    public function test_error_503_avoids_auth_lookup_and_security_headers_and_no_speculationrules(): void
    {
        session()->put(Auth::guard()->getName(), 1);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $html503 = view('errors.503')->render();
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        session()->forget(Auth::guard()->getName());
        $this->assertStringContainsString('Sistema temporariamente indisponível', $html503);
        $this->assertStringNotContainsString('speculationrules', $html503);

        $html500 = view('errors.500')->render();
        $this->assertStringContainsString('Erro interno do sistema', $html500);

        $loginResponse = $this->get('/entrar');
        $loginResponse->assertOk()
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->assertDontSee('speculationrules', false);

        config(['fleet.trusted_proxies' => ['*']]);
        app()->make(AppServiceProvider::class, ['app' => app()])->boot();

        $httpsResponse = $this->withServerVariables([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.42',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ])->get('/entrar');
        $httpsResponse->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $this->assertSame('203.0.113.42', request()->ip());

        $notFound = $this->get('/rota-inexistente-hardening-qa');
        $notFound->assertNotFound()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        $this->assertContains(PrivateResponse::class, app('router')->getMiddlewareGroups()['web']);
    }
}
