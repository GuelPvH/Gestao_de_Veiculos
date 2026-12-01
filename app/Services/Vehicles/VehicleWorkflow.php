<?php

namespace App\Services\Vehicles;

use App\Services\Auth\ProcedureRunner;
use App\Services\Authorization\AccessContext;
use App\Services\Files\PrivateFileService;
use App\Services\Finance\FinanceQueryService;
use App\Support\Value;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;
use Throwable;

class VehicleWorkflow
{
    public function __construct(private AccessContext $acesso, private ProcedureRunner $procedimentos) {}

    /**
     * @param  array<string, mixed>  $dados
     */
    public function create(array $dados): int
    {
        return DB::transaction(function () use ($dados): int {
            $unidade = Value::integer($dados['unidade_id']);
            $this->authorize('criar', $unidade, false);
            $this->activeUnit($unidade);
            $this->activeCategory(Value::integer($dados['categoria_id']));
            if ($dados['situacao_cadastro'] === 'baixado') {
                throw ValidationException::withMessages(['situacao_cadastro' => 'Um veículo novo não pode ser cadastrado como baixado.']);
            }
            $this->checkIdentifiers($dados);
            $this->checkYears($dados);
            $this->procedimentos->call('sp_exigir_permissao', [$this->linkId(), 'frota', 'criar', null, $unidade]);
            $id = (int) DB::table('veiculos')->insertGetId($this->fields($dados) + [
                'unidade_id' => $unidade,
                'criado_por' => (int) Auth::id(),
            ]);
            $this->audit('veiculo_criado', $id, 'Veículo cadastrado.');

            return $id;
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    public function update(int $id, array $dados): void
    {
        DB::transaction(function () use ($id, $dados): void {
            $veiculo = $this->vehicle($id);
            $this->authorize('editar', Value::integer($veiculo->unidade_id));
            $this->version($veiculo, Value::integer($dados['versao']));
            $this->activeCategory(Value::integer($dados['categoria_id']));
            $this->checkIdentifiers($dados, $id);
            $this->checkYears($dados);
            if (Value::number($dados['quilometragem_atual']) < Value::number($veiculo->quilometragem_atual)) {
                throw ValidationException::withMessages(['quilometragem_atual' => 'A quilometragem não pode diminuir.']);
            }
            if ($veiculo->situacao_cadastro !== 'baixado' && $dados['situacao_cadastro'] === 'baixado' && ($dados['confirmacao_baixa'] ?? '') !== 'BAIXAR') {
                throw ValidationException::withMessages(['confirmacao_baixa' => 'Digite BAIXAR para confirmar a baixa.']);
            }
            if ($veiculo->situacao_cadastro === 'baixado' && $dados['situacao_cadastro'] !== 'baixado') {
                throw ValidationException::withMessages(['situacao_cadastro' => 'Um veículo baixado não pode ser reativado por esta operação.']);
            }
            if ($veiculo->situacao_cadastro !== 'ativo' && $dados['situacao_cadastro'] === 'ativo') {
                $this->activeUnit(Value::integer($veiculo->unidade_id));
            }
            if ($dados['situacao_cadastro'] !== 'ativo' && $veiculo->situacao_cadastro === 'ativo') {
                $ocupado = DB::table('reservas')->where('veiculo_id', $id)->where('situacao', 'ativa')->exists()
                    || DB::table('viagens')->where('veiculo_id', $id)->where('situacao', 'em_andamento')->exists();
                if ($ocupado) {
                    throw ValidationException::withMessages(['situacao_cadastro' => 'Libere as reservas e conclua as viagens antes de desativar ou baixar o veículo.']);
                }
            }
            if ((Value::integer($dados['categoria_id']) !== Value::integer($veiculo->categoria_id) || Value::integer($dados['capacidade']) !== Value::integer($veiculo->capacidade))
                && DB::table('reservas')->where('veiculo_id', $id)->where('situacao', 'ativa')->where('tipo', 'viagem')->exists()) {
                throw ValidationException::withMessages(['categoria_id' => 'Não altere categoria ou capacidade enquanto houver viagem reservada.']);
            }
            $this->procedimentos->call('sp_exigir_permissao', [$this->linkId(), 'frota', 'editar', null, Value::integer($veiculo->unidade_id)]);
            $alterados = DB::table('veiculos')->where('id', $id)->where('versao', $dados['versao'])->update($this->fields($dados) + ['versao' => DB::raw('versao + 1')]);
            if ($alterados !== 1) {
                $this->conflict();
            }
            $this->audit('veiculo_atualizado', $id, mb_substr(trim(Value::string($dados['justificativa'])), 0, 1000));
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    public function block(int $id, array $dados): int
    {
        return DB::transaction(function () use ($id, $dados): int {
            $veiculo = $this->vehicle($id);
            $this->authorize('gerenciar', Value::integer($veiculo->unidade_id));
            $this->version($veiculo, Value::integer($dados['versao']));
            if ($veiculo->situacao_cadastro !== 'ativo') {
                throw ValidationException::withMessages(['operacao' => 'Somente veículos ativos podem receber bloqueios.']);
            }
            $inicio = $this->utc(Value::string($dados['inicio']));
            $fim = $this->utc(Value::string($dados['fim']));
            if ($inicio->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
                throw ValidationException::withMessages(['inicio' => 'O início do bloqueio deve ser futuro.']);
            }
            $this->checkAvailability($id, $inicio, $fim);
            $this->procedimentos->call('sp_exigir_permissao', [$this->linkId(), 'frota', 'gerenciar', null, Value::integer($veiculo->unidade_id)]);
            // No MySQL, tg_reserva_bi e sp_validar_reserva revalidam a agenda sob lock.
            $reserva = (int) DB::table('reservas')->insertGetId([
                'veiculo_id' => $id,
                'tipo' => $dados['tipo'],
                'inicio' => $inicio->format('Y-m-d H:i:s.u'),
                'fim' => $fim->format('Y-m-d H:i:s.u'),
                'situacao' => 'ativa',
                'descricao' => trim(Value::string($dados['descricao'])),
                'criado_por' => (int) Auth::id(),
            ]);
            $this->incrementVersion($id, Value::integer($dados['versao']));
            $this->audit('veiculo_bloqueado', $id, 'Bloqueio de agenda '.$reserva.' registrado.');

            return $reserva;
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    public function release(int $id, array $dados): void
    {
        DB::transaction(function () use ($id, $dados): void {
            $veiculo = $this->vehicle($id);
            $this->authorize('gerenciar', Value::integer($veiculo->unidade_id));
            $this->version($veiculo, Value::integer($dados['versao']));
            $reserva = DB::table('reservas')->where('id', Value::integer($dados['reserva_id']))->where('veiculo_id', $id)->lockForUpdate()->first(['id', 'tipo', 'situacao']);
            if (! $reserva || $reserva->situacao !== 'ativa' || $reserva->tipo === 'viagem') {
                throw ValidationException::withMessages(['reserva_id' => 'Selecione um bloqueio manual ativo deste veículo.']);
            }
            if (DB::table('manutencoes')->where('reserva_id', $reserva->id)->exists()) {
                throw ValidationException::withMessages(['reserva_id' => 'Este bloqueio pertence a uma manutenção e deve ser encerrado nela.']);
            }
            $this->procedimentos->call('sp_exigir_permissao', [$this->linkId(), 'frota', 'gerenciar', null, Value::integer($veiculo->unidade_id)]);
            $alteradas = DB::table('reservas')->where('id', $reserva->id)->where('situacao', 'ativa')->update(['situacao' => 'liberada', 'liberada_em' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u')]);
            if ($alteradas !== 1) {
                $this->conflict();
            }
            $this->incrementVersion($id, Value::integer($dados['versao']));
            $this->audit('veiculo_liberado', $id, 'Bloqueio de agenda '.Value::string($reserva->id).' liberado.');
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    public function transfer(int $id, array $dados): void
    {
        DB::transaction(function () use ($id, $dados): void {
            abort_unless($this->acesso->level('frota', 'gerenciar') === 3, 403);
            $veiculo = $this->vehicle($id);
            $origemId = Value::integer($veiculo->unidade_id);
            $destinoId = Value::integer($dados['unidade_destino_id']);
            $this->authorize('gerenciar', $origemId);
            $this->authorize('gerenciar', $destinoId, false);
            $this->version($veiculo, Value::integer($dados['versao']));
            if ($veiculo->situacao_cadastro === 'baixado') {
                throw ValidationException::withMessages(['unidade_destino_id' => 'Veículo baixado não pode ser transferido de unidade.']);
            }
            if ($destinoId === $origemId) {
                throw ValidationException::withMessages(['unidade_destino_id' => 'Selecione uma unidade de destino diferente da atual.']);
            }
            $this->activeUnit($destinoId);
            $ocupado = DB::table('reservas')->where('veiculo_id', $id)->where('situacao', 'ativa')->exists()
                || DB::table('viagens')->where('veiculo_id', $id)->whereIn('situacao', ['programada', 'em_andamento'])->exists();
            if ($ocupado) {
                throw ValidationException::withMessages(['unidade_destino_id' => 'Encerre reservas ativas e viagens em andamento ou programadas antes de transferir o veículo.']);
            }
            $this->procedimentos->call('sp_exigir_permissao', [$this->linkId(), 'frota', 'gerenciar', null, $origemId]);
            $this->procedimentos->call('sp_exigir_permissao', [$this->linkId(), 'frota', 'gerenciar', null, $destinoId]);
            $alterados = DB::table('veiculos')->where('id', $id)->where('versao', $dados['versao'])->update([
                'unidade_id' => $destinoId,
                'versao' => DB::raw('versao + 1'),
            ]);
            if ($alterados !== 1) {
                $this->conflict();
            }
            $motivo = mb_substr('Unidade '.$origemId.' -> '.$destinoId.': '.trim(Value::string($dados['justificativa'])), 0, 1000);
            $this->audit('veiculo_transferido', $id, $motivo);
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    public function storeDocument(int $id, array $dados, UploadedFile $arquivo): int
    {
        $arquivos = app(PrivateFileService::class);
        $arquivoId = $arquivos->store($arquivo);
        try {
            return DB::transaction(function () use ($id, $dados, $arquivoId): int {
                $veiculo = $this->vehicle($id);
                $unidade = Value::integer($veiculo->unidade_id);
                $this->authorize('editar', $unidade);
                $substitui = isset($dados['substitui_documento_id']) && $dados['substitui_documento_id'] !== ''
                    ? Value::integer($dados['substitui_documento_id'])
                    : null;
                if ($substitui !== null && ! DB::table('documentos_veiculo')->where('id', $substitui)->where('veiculo_id', $id)->exists()) {
                    throw ValidationException::withMessages(['substitui_documento_id' => 'Selecione um documento pertencente a este veículo.']);
                }
                $this->procedimentos->call('sp_exigir_permissao', [$this->linkId(), 'frota', 'editar', null, $unidade]);
                $docId = (int) DB::table('documentos_veiculo')->insertGetId([
                    'veiculo_id' => $id,
                    'arquivo_id' => $arquivoId,
                    'tipo' => trim(Value::string($dados['tipo'])),
                    'numero' => trim(Value::string($dados['numero'] ?? '')) ?: null,
                    'exercicio' => isset($dados['exercicio']) && $dados['exercicio'] !== '' ? Value::integer($dados['exercicio']) : null,
                    'emitido_em' => ($dados['emitido_em'] ?? null) ?: null,
                    'vence_em' => ($dados['vence_em'] ?? null) ?: null,
                    'substitui_documento_id' => $substitui,
                ]);
                $this->audit('documento_veiculo_registrado', $id, 'Documento '.$docId.' ('.trim(Value::string($dados['tipo'])).') registrado.');

                return $docId;
            }, 3);
        } catch (Throwable $erro) {
            $arquivos->discardUnlinked($arquivoId);
            throw $erro;
        }
    }

    public function downloadDocument(int $veiculoId, int $documentoId): stdClass
    {
        $veiculo = DB::table('veiculos')->where('id', $veiculoId)->first(['id', 'unidade_id']);
        abort_unless($veiculo !== null, 404);
        $this->authorize('consultar', Value::integer($veiculo->unidade_id));
        $doc = DB::table('documentos_veiculo as dv')
            ->join('arquivos as a', 'a.id', '=', 'dv.arquivo_id')
            ->where('dv.id', $documentoId)
            ->where('dv.veiculo_id', $veiculoId)
            ->where('a.situacao', 'disponivel')
            ->first(['a.chave_armazenamento', 'a.nome_original']);
        abort_unless($doc !== null && str_starts_with(Value::string($doc->chave_armazenamento), 'anexos/'), 404);

        return $doc;
    }

    /**
     * @param  array<string, mixed>  $dados
     * @return array<string, mixed>
     */
    private function fields(array $dados): array
    {
        return [
            'categoria_id' => Value::integer($dados['categoria_id']),
            'nome' => trim(Value::string($dados['nome'])),
            'placa' => $dados['placa'],
            'renavam' => $dados['renavam'] ?? null,
            'chassi' => $dados['chassi'] ?? null,
            'marca' => isset($dados['marca']) ? trim(Value::string($dados['marca'])) : null,
            'modelo' => isset($dados['modelo']) ? trim(Value::string($dados['modelo'])) : null,
            'ano_fabricacao' => $dados['ano_fabricacao'] ?? null,
            'ano_modelo' => $dados['ano_modelo'] ?? null,
            'capacidade' => Value::integer($dados['capacidade']),
            'quilometragem_atual' => $dados['quilometragem_atual'],
            'situacao_cadastro' => $dados['situacao_cadastro'],
            'observacoes' => isset($dados['observacoes']) ? trim(Value::string($dados['observacoes'])) : null,
        ];
    }

    private function vehicle(int $id): stdClass
    {
        $veiculo = DB::table('veiculos')->where('id', $id)->lockForUpdate()->first(['id', 'unidade_id', 'categoria_id', 'capacidade', 'versao', 'situacao_cadastro', 'quilometragem_atual']);
        abort_unless($veiculo !== null, 404);

        return $veiculo;
    }

    private function authorize(string $acao, int $unidade, bool $consultar = true): void
    {
        $vinculo = $this->acesso->link();
        abort_unless($vinculo !== null && Auth::id() !== null && Value::integer($vinculo->usuario_id) === Value::integer(Auth::id()), 403);
        abort_unless((! $consultar || $this->acesso->can('frota', 'consultar', null, $unidade))
            && $this->acesso->can('frota', $acao, null, $unidade), 403);
    }

    private function linkId(): int
    {
        return Value::integer($this->acesso->requireLink()->vinculo_id);
    }

    private function activeUnit(int $id): void
    {
        if (! DB::table('unidades')->where('id', $id)->where('ativa', 1)->exists()) {
            throw ValidationException::withMessages(['unidade_id' => 'Selecione uma unidade ativa.']);
        }
    }

    private function activeCategory(int $id): void
    {
        if (! DB::table('categorias_veiculo')->where('id', $id)->where('ativa', 1)->exists()) {
            throw ValidationException::withMessages(['categoria_id' => 'Selecione uma categoria ativa.']);
        }
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function checkIdentifiers(array $dados, ?int $except = null): void
    {
        $placa = ($dados['placa'] ?? null) !== null && $dados['placa'] !== '' ? Value::string($dados['placa']) : null;
        $renavam = ($dados['renavam'] ?? null) !== null && $dados['renavam'] !== '' ? Value::string($dados['renavam']) : null;
        $chassi = ($dados['chassi'] ?? null) !== null && $dados['chassi'] !== '' ? Value::string($dados['chassi']) : null;
        if ($placa === null && $renavam === null && $chassi === null) {
            return;
        }
        $normalizada = $placa !== null ? FinanceQueryService::normalizePlate($placa) : null;
        $candidatos = $placa !== null ? FinanceQueryService::plateCandidates($placa) : [];
        $consulta = DB::table('veiculos')->where(function (Builder $busca) use ($normalizada, $candidatos, $renavam, $chassi): void {
            if ($normalizada !== null) {
                $busca->orWhere(function (Builder $q) use ($candidatos, $normalizada): void {
                    $q->whereIn('placa', $candidatos)
                        ->orWhereRaw("REPLACE(REPLACE(UPPER(placa), ' ', ''), '-', '') = ?", [$normalizada]);
                });
            }
            if ($renavam !== null) {
                $busca->orWhere('renavam', $renavam);
            }
            if ($chassi !== null) {
                $busca->orWhere('chassi', $chassi);
            }
        });
        if ($except !== null) {
            $consulta->where('id', '<>', $except);
        }
        $conflitos = $consulta->limit(3)->get(['placa', 'renavam', 'chassi']);
        if ($conflitos->isEmpty()) {
            return;
        }
        foreach (['placa', 'renavam', 'chassi'] as $campo) {
            foreach ($conflitos as $registro) {
                if ($campo === 'placa' && $normalizada !== null
                    && FinanceQueryService::normalizePlate(Value::string($registro->placa)) === $normalizada) {
                    throw ValidationException::withMessages(['placa' => 'Este identificador já pertence a outro veículo.']);
                }
                if ($campo === 'renavam' && $renavam !== null && Value::nullableString($registro->renavam) === $renavam) {
                    throw ValidationException::withMessages(['renavam' => 'Este identificador já pertence a outro veículo.']);
                }
                if ($campo === 'chassi' && $chassi !== null && Value::nullableString($registro->chassi) === $chassi) {
                    throw ValidationException::withMessages(['chassi' => 'Este identificador já pertence a outro veículo.']);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function checkYears(array $dados): void
    {
        if (isset($dados['ano_fabricacao'], $dados['ano_modelo']) && Value::integer($dados['ano_modelo']) < Value::integer($dados['ano_fabricacao'])) {
            throw ValidationException::withMessages(['ano_modelo' => 'O ano do modelo não pode ser anterior ao de fabricação.']);
        }
    }

    private function checkAvailability(int $id, CarbonImmutable $inicio, CarbonImmutable $fim): void
    {
        $inicioSql = $inicio->format('Y-m-d H:i:s.u');
        $fimSql = $fim->format('Y-m-d H:i:s.u');
        $ocupado = DB::table('reservas')->where('veiculo_id', $id)->where('situacao', 'ativa')->where('inicio', '<', $fimSql)->where('fim', '>', $inicioSql)->exists();
        $concluida = DB::table('viagens')->where('veiculo_id', $id)->where('situacao', 'concluida')->where('saida_real', '<', $fimSql)->where('retorno_real', '>', $inicioSql)->exists();
        if ($ocupado || $concluida) {
            throw ValidationException::withMessages(['inicio' => 'O veículo já está reservado ou possui viagem nesse período.']);
        }
    }

    private function utc(string $valor): CarbonImmutable
    {
        return CarbonImmutable::parse($valor, config('fleet.timezone'))->utc();
    }

    private function incrementVersion(int $id, int $versao): void
    {
        $alterados = DB::table('veiculos')->where('id', $id)->where('versao', $versao)->update(['versao' => DB::raw('versao + 1')]);
        if ($alterados !== 1) {
            $this->conflict();
        }
    }

    private function version(stdClass $veiculo, int $versao): void
    {
        if (Value::integer($veiculo->versao) !== $versao) {
            $this->conflict();
        }
    }

    private function conflict(): never
    {
        throw ValidationException::withMessages(['versao' => 'O veículo mudou. Atualize a página antes de continuar.']);
    }

    private function audit(string $evento, int $id, string $descricao): void
    {
        $this->procedimentos->call('sp_auditar', [$this->linkId(), $evento, 'veiculos', $id, $descricao]);
    }
}
