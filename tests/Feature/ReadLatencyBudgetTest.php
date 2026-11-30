<?php

namespace Tests\Feature;

use App\Http\Controllers\FinanceController;
use App\Http\Controllers\RecordController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\VehicleController;
use App\Services\Authorization\AccessContext;
use App\Services\Finance\FinanceQueryService;
use App\Services\Read\FleetReadRepository;
use App\Services\Read\OperationalReadRepository;
use App\Services\Read\OperationCatalog;
use App\Services\Read\ReferenceReadRepository;
use App\Services\Requests\RequestReadRepository;
use App\Services\Tickets\TicketService;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\ReadFixture;
use Tests\Support\TripFixture;
use Tests\TestCase;

class ReadLatencyBudgetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        ReadFixture::create();
        TripFixture::seed();
        ReadFixture::profile(2);
        DB::table('veiculos')->update(['situacao_cadastro' => 'ativo', 'versao' => 1, 'categoria_id' => 1]);
        foreach ([1, 3] as $id) {
            DB::table('viagem_checklists')->insert(['id' => $id, 'viagem_id' => $id, 'tipo' => 'saida', 'preenchido_por' => $id, 'finalizado_em' => '2026-10-05 12:00:00']);
            DB::table('viagem_checklist_respostas')->insert(['checklist_id' => $id, 'item_id' => 1, 'resultado' => 'conforme', 'descricao_item' => 'Vistoria da viagem '.$id, 'observacao' => 'Observação da viagem '.$id]);
            DB::table('viagem_ocorrencias')->insert(['id' => $id, 'viagem_id' => $id, 'registrado_por' => $id, 'tipo' => 'outro', 'ocorrido_em' => '2026-10-05 13:00:00', 'descricao' => 'Ocorrência da viagem '.$id]);
        }
        foreach ([1, 2, 3] as $id) {
            DB::table('pneus')->insert(['id' => $id, 'codigo' => 'PNEU-'.$id, 'marca' => 'Teste', 'modelo' => 'Modelo de teste', 'medida' => '195/65R15', 'despesa_aquisicao_id' => $id, 'situacao' => 'instalado']);
            DB::table('pneu_instalacoes')->insert(['id' => $id, 'pneu_id' => $id, 'veiculo_id' => $id === 2 ? 1 : $id, 'posicao' => 'DT', 'instalado_em' => '2026-10-05 11:00:00', 'removido_em' => $id === 2 ? '2026-10-05 12:00:00' : null]);
        }
        DB::table('arquivos')->insert(['id' => 50, 'enviado_por' => 1, 'nome_original' => 'documento-financeiro-restrito.pdf', 'situacao' => 'disponivel']);
        DB::table('anexos')->insert(['id' => 50, 'arquivo_id' => 50, 'manutencao_id' => 1]);
        DB::table('reservas')->insert([
            ['id' => 10, 'veiculo_id' => 1, 'tipo' => 'indisponibilidade', 'situacao' => 'ativa', 'inicio' => '2026-10-06 12:00:00', 'fim' => '2026-10-06 18:00:00', 'descricao' => 'Bloqueio manual disponível'],
            ['id' => 11, 'veiculo_id' => 1, 'tipo' => 'manutencao', 'situacao' => 'ativa', 'inicio' => '2026-10-07 12:00:00', 'fim' => '2026-10-07 18:00:00', 'descricao' => 'Manutenção vinculada restrita'],
        ]);
        DB::table('manutencoes')->where('id', 1)->update(['reserva_id' => 11]);
    }

    private function permissions(string $module, int $scope, array $actions = []): void
    {
        $access = app(AccessContext::class);
        $link = $access->link();
        DB::table('vw_permissoes_efetivas')->delete();
        foreach (array_unique(['consultar', ...$actions]) as $action) {
            ReadFixture::grant($module, $action, $scope);
        }
        $access->load($link);
    }

    private function measured(callable $action): array
    {
        $connection = DB::connection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();
        try {
            $result = $action();
            $queries = $connection->getQueryLog();
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        return [$result, $queries];
    }

    public function test_trip_details_authorize_once_and_preserve_only_the_requested_children(): void
    {
        foreach ([1, 2] as $profile) {
            ReadFixture::profile($profile);
            [$details, $queries] = $this->measured(fn () => app(OperationalReadRepository::class)->details('trips', 1));
            $this->assertCount(2, $queries, 'Viagem: uma autorização e uma leitura agrupada de vistoria e ocorrências.');
            $this->assertSame(1, (int) $details['registro']->id);
            $this->assertSame('Vistoria da viagem 1', $details['vistoria']->sole()->descricao_item);
            $this->assertSame('Ocorrência da viagem 1', $details['ocorrencias']->sole()->descricao);
            $this->assertTrue($details['pneus']->isEmpty());
        }
    }

    public function test_maintenance_details_keep_open_tyres_and_financial_attachments_in_two_reads(): void
    {
        ReadFixture::profile(3);
        $this->permissions('despesas', 2, ['ver_valores']);
        [$details, $queries] = $this->measured(fn () => app(OperationalReadRepository::class)->details('maintenance', 1));
        $this->assertCount(2, $queries);
        $this->assertSame('PNEU-1', $details['pneus']->sole()->codigo);
        $this->assertSame('documento-financeiro-restrito.pdf', $details['arquivos'][0]['nome']);
        $this->assertTrue($details['vistoria']->isEmpty());
        $this->assertTrue($details['ocorrencias']->isEmpty());
    }

    public function test_maintenance_read_without_value_permission_does_not_load_financial_attachments(): void
    {
        ReadFixture::profile(4);
        $this->permissions('despesas', 2);
        [$details, $queries] = $this->measured(fn () => app(OperationalReadRepository::class)->details('maintenance', 1));
        $this->assertCount(2, $queries);
        $this->assertNull($details['registro']->valor);
        $this->assertSame([], $details['arquivos']);
        $this->assertSame('PNEU-1', $details['pneus']->sole()->codigo);
        $this->assertStringNotContainsString('anexos', implode("\n", array_column($queries, 'query')));
    }

    public function test_aggregate_and_standalone_reads_reject_other_owners_and_units_before_reading_children(): void
    {
        foreach ([['trips', 1, 1, 2], ['trips', 2, 2, 3], ['maintenance', 3, 1, 2], ['maintenance', 3, 2, 3]] as [$code, $profile, $scope, $id]) {
            ReadFixture::profile($profile);
            $this->permissions($code === 'trips' ? 'viagens' : 'despesas', $scope);
            $reads = app(OperationalReadRepository::class);
            $actions = [fn () => $reads->details($code, $id)];
            if ($code === 'trips') {
                $actions[] = fn () => $reads->checklist($id);
                $actions[] = fn () => $reads->occurrences($id);
            } else {
                $actions[] = fn () => $reads->tyres($id);
            }
            foreach ($actions as $action) {
                [$error, $queries] = $this->measured(function () use ($action) {
                    try {
                        $action();

                        return null;
                    } catch (HttpExceptionInterface $error) {
                        return $error;
                    }
                });
                $this->assertInstanceOf(HttpExceptionInterface::class, $error);
                $this->assertSame(404, $error->getStatusCode());
                $this->assertCount(1, $queries, 'O ID fora do alcance deve falhar antes de qualquer consulta filha.');
                $sql = implode("\n", array_column($queries, 'query'));
                foreach (['viagem_checklists', 'viagem_ocorrencias', 'pneu_instalacoes', 'anexos'] as $child) {
                    $this->assertStringNotContainsString($child, $sql);
                }
            }
        }
    }

    public function test_operational_details_do_not_accept_unrelated_modules(): void
    {
        [$status, $queries] = $this->measured(function () {
            try {
                app(OperationalReadRepository::class)->details('users', 1);

                return null;
            } catch (HttpExceptionInterface $error) {
                return $error->getStatusCode();
            }
        });
        $this->assertSame(404, $status);
        $this->assertSame([], $queries);
    }

    public function test_vehicle_forms_fetch_only_options_used_by_the_action(): void
    {
        $this->permissions('frota', 2, ['criar', 'editar', 'gerenciar']);
        $controller = app(VehicleController::class);
        [$create, $createQueries] = $this->measured(fn () => $controller->create());
        $this->assertCount(2, $createQueries);
        $this->assertNotEmpty($create->getData()['unidadesDisponiveis']);
        $this->assertNotEmpty($create->getData()['categoriasDisponiveis']);
        $this->assertSame([], $create->getData()['reservasDisponiveis'] ?? []);

        foreach (['edit' => 2, 'block' => 1, 'release' => 2] as $action => $budget) {
            [$form, $queries] = $this->measured(fn () => $controller->operation(1, $action));
            $data = $form->getData();
            $this->assertCount($budget, $queries, 'Orçamento da operação '.$action);
            $this->assertSame([], $data['unidadesDisponiveis'] ?? []);
            if ($action === 'edit') {
                $this->assertNotEmpty($data['categoriasDisponiveis']);
            } else {
                $this->assertSame([], $data['categoriasDisponiveis'] ?? []);
            }
            if ($action === 'release') {
                $this->assertArrayHasKey(10, $data['reservasDisponiveis']);
                $this->assertArrayNotHasKey(11, $data['reservasDisponiveis']);
                $this->assertCount(1, $data['reservasDisponiveis']);
            } else {
                $this->assertSame([], $data['reservasDisponiveis'] ?? []);
            }
        }
    }

    public function test_vehicle_actions_use_the_authorized_projection_and_read_state_again_on_the_next_call(): void
    {
        $this->permissions('frota', 2, ['editar', 'gerenciar']);
        $reads = app(FleetReadRepository::class);
        $catalog = app(OperationCatalog::class);
        [$actions, $queries] = $this->measured(fn () => $catalog->allowed('vehicles', $reads->record('vehicles', 1)));
        $this->assertCount(1, $queries);
        $this->assertArrayHasKey('block', $actions);
        $this->assertArrayHasKey('release', $actions);

        DB::table('veiculos')->where('id', 1)->update(['situacao_cadastro' => 'inativo']);
        DB::table('reservas')->where('id', 10)->update(['situacao' => 'liberada']);
        [$actions, $queries] = $this->measured(fn () => $catalog->allowed('vehicles', $reads->record('vehicles', 1)));
        $this->assertCount(1, $queries);
        $this->assertArrayHasKey('edit', $actions);
        $this->assertArrayNotHasKey('block', $actions);
        $this->assertArrayNotHasKey('release', $actions, 'A manutenção vinculada não pode ser liberada como bloqueio manual.');
    }

    public function test_reference_vehicles_read_the_active_vehicles_from_the_current_unit(): void
    {
        $this->permissions('frota', 2, ['selecionar']);
        DB::table('veiculos')->where('id', 2)->update(['situacao_cadastro' => 'inativo']);
        [$options, $queries] = $this->measured(fn () => app(ReferenceReadRepository::class)->vehicles());

        $this->assertSame([1], array_keys($options));
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('from "veiculos"', $queries[0]['query']);
    }

    public function test_request_forms_batch_revision_passengers_stops_and_scoped_options(): void
    {
        $link = app(AccessContext::class)->link();
        $this->permissions('solicitacoes', 2, ['aprovar', 'editar']);
        foreach (['consultar', 'selecionar'] as $action) {
            ReadFixture::grant('frota', $action, 2);
        }
        app(AccessContext::class)->load($link);
        DB::table('veiculos')->update(['capacidade' => 4]);
        DB::table('reservas')->whereIn('id', [2, 3])->update(['situacao' => 'liberada']);
        DB::table('motoristas')->insert(['usuario_id' => 2, 'categorias_autorizadas' => 'B', 'validade_cnh' => '2027-12-31', 'ativo' => 1]);
        DB::table('solicitacao_revisoes')->where('id', 2)->update(['observacoes' => 'Levar os documentos', 'origem_latitude' => -8.76]);
        DB::table('solicitacao_passageiros')->insert([
            ['id' => 4, 'revisao_id' => 2, 'nome' => 'Passageiro B'],
            ['id' => 2, 'revisao_id' => 2, 'nome' => 'Passageiro A'],
            ['id' => 3, 'revisao_id' => 3, 'nome' => 'Outra solicitação'],
        ]);
        DB::table('solicitacao_paradas')->insert([
            ['id' => 5, 'revisao_id' => 2, 'ordem' => 2, 'descricao' => 'Segunda parada'],
            ['id' => 6, 'revisao_id' => 2, 'ordem' => 1, 'descricao' => 'Primeira parada'],
        ]);

        foreach (['approve', 'revision'] as $action) {
            [$data, $queries] = $this->measured(fn () => app(RequestReadRepository::class)->formData(2, $action));
            $this->assertCount(2, $queries, 'Orçamento do formulário '.$action);
            $this->assertStringContainsString('union all', $queries[1]['query']);
            $this->assertSame('Levar os documentos', $data['registro']->observacoes);
            $this->assertSame(-8.76, (float) $data['registro']->origem_latitude);
            $this->assertSame("Passageiro A\nPassageiro B", $data['registro']->nomes_passageiros);
            $this->assertSame("Primeira parada\nSegunda parada", $data['registro']->paradas_texto);
            $this->assertArrayHasKey($action === 'approve' ? 2 : 1, $data['veiculosDisponiveis']);
            $this->assertArrayNotHasKey(3, $data['veiculosDisponiveis']);
            if ($action === 'approve') {
                $this->assertSame('B', $data['motoristasCnh'][2]);
            }
        }
    }

    public function test_finance_summary_reuses_the_selected_vehicle_for_monthly_costs(): void
    {
        $this->permissions('despesas', 2, ['ver_valores']);
        DB::table('veiculos')->where('id', 1)->update(['placa' => 'A BC-1D21']);
        DB::table('vw_resumo_financeiro_veiculo')->insert([
            ['veiculo_id' => 1, 'placa' => 'A BC-1D21', 'unidade_id' => 1, 'despesas_registradas' => 125, 'despesas_pagas' => 30],
            ['veiculo_id' => 2, 'placa' => 'ABC1D22', 'unidade_id' => 1, 'despesas_registradas' => 50, 'despesas_pagas' => 0],
            ['veiculo_id' => 3, 'placa' => 'ABC1D23', 'unidade_id' => 2, 'despesas_registradas' => 99, 'despesas_pagas' => 0],
        ]);
        DB::table('vw_custos_veiculo_mensais')->insert(['veiculo_id' => 1, 'unidade_id' => 1, 'mes' => '2026-10-01', 'valor_despesas' => 125, 'quantidade_despesas' => 2]);
        $finance = app(FinanceQueryService::class);
        [$filtered, $indexed] = $this->measured(fn () => $finance->vehicleSummary('abc-1d22'));
        $this->assertCount(1, $indexed);
        $this->assertStringContainsString('"placa" in', $indexed[0]['query']);
        $this->assertSame([2], array_column($filtered, 'veiculo_id'));

        $request = Request::create('/financeiro/resumo', 'GET', ['veiculo' => 'abc-1d21', 'de' => '2026-10']);
        [$view, $queries] = $this->measured(fn () => app(FinanceController::class)->summary($request, $finance, app(FleetReadRepository::class)));
        $data = $view->getData();
        $this->assertCount(2, $queries);
        $this->assertSame(['A BC-1D21', 'ABC1D22'], array_keys($data['opcoesVeiculos']));
        $this->assertSame([1], array_column($data['resumo'], 'veiculo_id'));
        $this->assertSame('95.00', $data['totais']['pendente']);
        $this->assertSame('125.00', $data['mensal']['total']);
    }

    public function test_maintenance_costs_keep_the_linked_expense_when_no_items_exist(): void
    {
        $this->permissions('despesas', 2, ['ver_valores']);
        DB::table('manutencoes')->where('id', 1)->update(['despesa_id' => 1]);
        $record = app(FleetReadRepository::class)->record('maintenance', 1);
        [$costs, $queries] = $this->measured(fn () => app(FinanceQueryService::class)->maintenanceCosts(1, $record));

        $this->assertCount(1, $queries);
        $this->assertSame([], $costs['itens']);
        $this->assertSame('0.00', $costs['total']);
        $this->assertSame(1, $costs['despesa']['id']);
        $this->assertSame('12345.67', $costs['despesa']['diferenca']);
    }

    public function test_ticket_fine_and_request_details_batch_children_into_two_reads(): void
    {
        ReadFixture::profile(1);
        [$ticketView, $ticketQueries] = $this->measured(fn () => app(TicketController::class)->show(
            1,
            app(TicketService::class),
            app(FleetReadRepository::class),
            app(AccessContext::class),
        ));
        $this->assertCount(2, $ticketQueries, 'Chamado: uma leitura autorizada com versão e uma leitura agrupada de mensagens, anexos e histórico.');
        $this->assertSame(1, (int) $ticketView->getData()['chamado']->id);

        ReadFixture::profile(3);
        $fineRequest = Request::create('/financeiro/multas/1');
        $fineRoute = (new Route('GET', '/financeiro/multas/{registro}', fn () => null))->defaults('tela', 'fines');
        $fineRoute->bind($fineRequest);
        $fineRequest->setRouteResolver(fn () => $fineRoute);
        [$fineView, $fineQueries] = $this->measured(fn () => app(RecordController::class)->show($fineRequest, 1));
        $this->assertCount(2, $fineQueries, 'Multa: uma leitura autorizada e uma leitura agrupada de eventos, anexos, comprovantes e conferências.');
        $this->assertSame(1, (int) $fineView->getData()['registro']->id);

        ReadFixture::profile(2);
        DB::table('veiculos')->update(['capacidade' => 4]);
        DB::table('motoristas')->insert(['usuario_id' => 2, 'numero_cnh' => 'QA2', 'categoria_cnh' => 'B', 'categorias_autorizadas' => 'B', 'validade_cnh' => '2027-12-31', 'ativo' => 1]);
        [$requestDetails, $requestQueries] = $this->measured(fn () => app(RequestReadRepository::class)->details(2));
        $this->assertCount(2, $requestQueries, 'Solicitação aprovável: uma leitura autorizada e uma leitura agrupada de histórico, anexos, veículos e motoristas.');
        $this->assertArrayHasKey('veiculosDisponiveis', $requestDetails);
        $this->assertArrayHasKey('motoristasDisponiveis', $requestDetails);

        ReadFixture::profile(2);
        $monitoringRequest = Request::create('/monitoramento/1');
        $monitoringRoute = (new Route('GET', '/monitoramento/{registro}', fn () => null))->defaults('tela', 'monitoring');
        $monitoringRoute->bind($monitoringRequest);
        $monitoringRequest->setRouteResolver(fn () => $monitoringRoute);
        [$monitoringView, $monitoringQueries] = $this->measured(fn () => app(RecordController::class)->show($monitoringRequest, 1));
        $this->assertCount(2, $monitoringQueries, 'Monitoramento: uma leitura autorizada e uma leitura agrupada de trajeto, rastreador e viagens.');
        $this->assertSame(1, (int) $monitoringView->getData()['registro']->id);

        ReadFixture::profile(4);
        $userRequest = Request::create('/administracao/usuarios/1');
        $userRequest->setLaravelSession($this->app['session']->driver());
        $userRoute = (new Route('GET', '/administracao/usuarios/{registro}', fn () => null))->defaults('tela', 'users');
        $userRoute->bind($userRequest);
        $userRequest->setRouteResolver(fn () => $userRoute);
        [$userView, $userQueries] = $this->measured(fn () => app(RecordController::class)->show($userRequest, 1));
        $this->assertCount(2, $userQueries, 'Usuário: uma leitura autorizada e uma leitura agrupada de motorista e vínculos.');
        $this->assertSame(1, (int) $userView->getData()['registro']->id);
    }
}
