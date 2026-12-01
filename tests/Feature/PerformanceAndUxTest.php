<?php

namespace Tests\Feature;

use App\Http\Controllers\CatalogController;
use App\Services\Admin\AdminWorkflow;
use App\Services\Admin\CatalogWorkflow;
use App\Services\Auth\ProcedureRunner;
use App\Services\Authorization\AccessContext;
use App\Services\Authorization\RequestAccessReader;
use App\Services\Files\PrivateFileService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Support\ReadFixture;
use Tests\TestCase;

class PerformanceAndUxTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        ReadFixture::create();
    }

    private function mockProcedures(): void
    {
        $procedimentos = Mockery::mock(ProcedureRunner::class);
        $procedimentos->shouldReceive('call')
            ->withArgs(fn (string $nome): bool => in_array($nome, ['sp_exigir_permissao', 'sp_auditar'], true))
            ->andReturn([]);
        app()->instance(ProcedureRunner::class, $procedimentos);
    }

    public function test_catalog_summary_and_units_section_avoid_redundant_queries(): void
    {
        ReadFixture::profile(4);

        $queriesSummary = [];
        DB::listen(function ($query) use (&$queriesSummary): void {
            $queriesSummary[] = strtolower($query->sql);
        });
        $resumo = app(CatalogWorkflow::class)->summary();
        DB::flushQueryLog();

        $this->assertCount(1, $queriesSummary);
        $this->assertSame(2, $resumo['unidades']['total']);

        $queriesSection = [];
        DB::listen(function ($query) use (&$queriesSection): void {
            $queriesSection[] = strtolower($query->sql);
        });
        $view = app(CatalogController::class)->section(Request::create('/administracao/cadastros/unidades'), 'unidades');

        $this->assertCount(1, $queriesSection);
        $this->assertArrayHasKey(1, $view->getData()['unidadesOpcoes']);
        $this->assertArrayHasKey(2, $view->getData()['unidadesOpcoes']);

        $this->get(route('catalogs.section', ['tipo' => 'unidades']))
            ->assertOk()
            ->assertSee('aria-label="Código"', false)
            ->assertSee('aria-label="Nome da unidade"', false)
            ->assertSee('aria-label="Situação"', false);
    }

    public function test_admin_workflow_duplicate_role_and_grant_link_avoid_n_plus_one(): void
    {
        ReadFixture::profile(4);
        $this->mockProcedures();

        // Caminho sem delegação total (executa o ramo PHP que insere em lote).
        DB::table('vw_permissoes_efetivas')->delete();
        foreach (['perfis' => ['consultar', 'criar', 'gerenciar', 'delegar'], 'usuarios' => ['consultar', 'gerenciar', 'delegar']] as $mod => $acoes) {
            foreach ($acoes as $acao) {
                ReadFixture::grant($mod, $acao, 3, true);
            }
        }
        app(AccessContext::class)->load(app(AccessContext::class)->link());

        DB::table('perfis')->insert(['id' => 90, 'codigo' => 'qa_origem', 'nome' => 'QA Origem', 'ativo' => 1, 'criado_por' => 1]);
        $permIds = DB::table('permissoes')->limit(4)->pluck('id');
        foreach ($permIds as $pid) {
            DB::table('perfil_permissoes')->insert(['perfil_id' => 90, 'permissao_id' => $pid, 'delegavel' => 0, 'concedido_por' => 1]);
        }

        $insertQueries = 0;
        DB::listen(function ($query) use (&$insertQueries): void {
            if (str_contains(strtolower($query->sql), 'insert into "perfil_permissoes"')) {
                $insertQueries++;
            }
        });
        $novoId = app(AdminWorkflow::class)->duplicateRole(90, [
            'codigo' => 'qa_copia',
            'nome' => 'QA Copia',
            'justificativa' => 'Duplicação em lote',
        ]);
        $this->assertSame(1, $insertQueries);
        $this->assertSame(4, DB::table('perfil_permissoes')->where('perfil_id', $novoId)->count());

        // Caminho não-agência em grantLink: lê vw_permissoes_efetivas uma única vez.
        DB::table('vw_permissoes_efetivas')->delete();
        ReadFixture::grant('usuarios', 'consultar', 2, true);
        ReadFixture::grant('usuarios', 'delegar', 2, true);
        ReadFixture::grant('frota', 'consultar', 2, true);
        ReadFixture::grant('viagens', 'consultar', 2, true);
        ReadFixture::grant('solicitacoes', 'consultar', 2, true);
        app(AccessContext::class)->load(app(AccessContext::class)->link());

        DB::table('perfis')->insert(['id' => 191, 'codigo' => 'qa_unidade', 'nome' => 'QA Unidade', 'ativo' => 1, 'criado_por' => 1]);
        $permUnidade = DB::table('permissoes')
            ->where('alcance', 'unidade')
            ->where('acao_codigo', 'consultar')
            ->whereIn('modulo_codigo', ['frota', 'viagens', 'solicitacoes'])
            ->pluck('id');
        $this->assertGreaterThanOrEqual(3, $permUnidade->count());
        foreach ($permUnidade as $pid) {
            DB::table('perfil_permissoes')->insert(['perfil_id' => 191, 'permissao_id' => $pid, 'delegavel' => 0, 'concedido_por' => 1]);
        }

        $effectivePermissionReads = 0;
        DB::listen(function ($query) use (&$effectivePermissionReads): void {
            if (str_contains(strtolower($query->sql), 'vw_permissoes_efetivas')) {
                $effectivePermissionReads++;
            }
        });
        $linkId = app(AdminWorkflow::class)->linkUser(2, [
            'perfil_id' => 191,
            'unidade_id' => 1,
            'vigente_desde' => '2026-10-01T08:00',
            'justificativa' => 'Concessão sem N+1',
        ]);
        $this->assertGreaterThan(0, $linkId);
        $this->assertSame(1, $effectivePermissionReads);
    }

    public function test_request_access_reader_skips_menu_query_on_post_and_logo_requests(): void
    {
        $vinculo = ReadFixture::profile(1);
        $reader = app(RequestAccessReader::class);

        $postRequest = Request::create('/solicitacoes/novo', 'POST');
        $postRoute = (new Route('POST', '/solicitacoes/novo', fn () => null))
            ->middleware(['web', 'auth', 'fleet.session', 'fleet.profile', 'fleet.enabled'])
            ->name('solicitacoes.store');
        $postRoute->bind($postRequest);
        $postRequest->setRouteResolver(fn () => $postRoute);

        $postSqls = [];
        DB::listen(function ($query) use (&$postSqls): void {
            $postSqls[] = strtolower($query->sql);
        });
        $reader->load($postRequest, $vinculo, app(AccessContext::class));
        $this->assertTrue($postRequest->attributes->get('fleet.menu_routes')->isEmpty());
        $this->assertFalse(collect($postSqls)->contains(fn (string $sql): bool => str_contains($sql, "'menu' as kind")));

        $logoRequest = Request::create('/sistema/logo', 'GET');
        $logoRoute = (new Route('GET', '/sistema/logo', fn () => null))
            ->middleware(['web', 'auth', 'fleet.session', 'fleet.profile', 'fleet.enabled'])
            ->name('configuration.logo');
        $logoRoute->bind($logoRequest);
        $logoRequest->setRouteResolver(fn () => $logoRoute);

        $logoSqls = [];
        DB::listen(function ($query) use (&$logoSqls): void {
            $logoSqls[] = strtolower($query->sql);
        });
        $reader->load($logoRequest, $vinculo, app(AccessContext::class));
        $this->assertTrue($logoRequest->attributes->get('fleet.menu_routes')->isEmpty());
        $this->assertFalse(collect($logoSqls)->contains(fn (string $sql): bool => str_contains($sql, "'menu' as kind")));
    }

    public function test_private_file_service_uses_configured_private_disk(): void
    {
        config(['filesystems.private_disk' => 'custom']);
        Storage::fake('custom');
        ReadFixture::profile(1);

        $this->assertSame('custom', PrivateFileService::diskName());
        $id = app(PrivateFileService::class)->store(
            UploadedFile::fake()->createWithContent('anexo.pdf', "%PDF-1.4\n%%EOF\n"),
        );
        $this->assertGreaterThan(0, $id);
        $this->assertCount(1, Storage::disk('custom')->allFiles('anexos'));
    }

    public function test_tyres_pagination_uses_bootstrap_component_and_monitoring_has_unique_ids(): void
    {
        ReadFixture::profile(3);

        $this->get(route('tyres.index'))
            ->assertOk()
            ->assertSee('aria-label="Paginação"', false)
            ->assertSee('table-pagination', false)
            ->assertDontSee('w-5 h-5', false);

        ReadFixture::profile(2);

        DB::table('rastreadores')->insert([
            'id' => 20,
            'provedor' => 'SASCAR',
            'identificador_externo' => 'IMEI-UNICO',
            'tipo' => 'gps',
            'ativo' => 1,
        ]);
        DB::table('veiculo_rastreadores')->insert([
            'id' => 20,
            'veiculo_id' => 1,
            'rastreador_id' => 20,
            'instalado_em' => '2026-10-01 08:00:00',
            'instalado_por' => 1,
        ]);
        DB::table('solicitacoes')->insert(['id' => 20, 'solicitante_id' => 1, 'unidade_id' => 1]);
        DB::table('solicitacao_revisoes')->insert(['id' => 20, 'solicitacao_id' => 20]);
        DB::table('viagens')->insert([
            'id' => 20,
            'revisao_id' => 20,
            'veiculo_id' => 1,
            'motorista_id' => 1,
            'situacao' => 'em_andamento',
            'saida_real' => '2026-10-05 12:00:00',
        ]);

        $this->get(route('monitoring.show', 1))
            ->assertOk()
            ->assertSee('id="gps-latitude"', false)
            ->assertSee('id="manual-latitude"', false)
            ->assertSee('id="gps-viagem_id"', false)
            ->assertSee('id="manual-viagem_id"', false)
            ->assertDontSee('id="field-latitude"', false)
            ->assertDontSee('id="field-viagem_id"', false);
    }

    public function test_account_sessions_marks_expired_reauth_deadline_and_status_badges_use_expected_tones(): void
    {
        ReadFixture::profile(1);

        DB::table('sessoes')->insert([
            'id' => 77,
            'usuario_id' => 1,
            'vinculo_ativo_id' => 10,
            'token_hash' => hash('sha256', 'sessao-expirada', true),
            'criado_em' => now('UTC')->subMinutes(40)->format('Y-m-d H:i:s'),
            'ultima_atividade_em' => now('UTC')->subMinutes(5)->format('Y-m-d H:i:s'),
            'expira_em' => now('UTC')->addHours(2)->format('Y-m-d H:i:s'),
            'reautenticar_ate' => now('UTC')->subMinute()->format('Y-m-d H:i:s'),
            'encerrada_em' => null,
        ]);

        $this->get(route('account.index'))
            ->assertOk()
            ->assertSee('Prazo encerrado');

        foreach (['paga', 'transmitindo', 'instalado'] as $okStatus) {
            $this->assertStringContainsString('status-success', Blade::render('<x-ui.status :valor="$valor" />', ['valor' => $okStatus]));
        }
        foreach (['descartado', 'sem_comunicacao'] as $dangerStatus) {
            $this->assertStringContainsString('status-danger', Blade::render('<x-ui.status :valor="$valor" />', ['valor' => $dangerStatus]));
        }
    }
}
