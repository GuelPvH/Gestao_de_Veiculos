<?php

namespace App\Services\Read;

use App\Services\Authorization\AccessContext;
use App\Support\Value;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ReferenceReadRepository
{
    public function __construct(private AccessContext $acesso) {}

    /**
     * @return array<int, string>
     */
    public function vehicles(): array
    {
        return $this->vehicleQuery()?->get(['id', 'nome', 'placa', 'capacidade'])
            ->mapWithKeys(fn ($veiculo) => [Value::integer($veiculo->id) => self::label($veiculo->placa, $veiculo->nome, $veiculo->capacidade)])
            ->all() ?? [];
    }

    public function vehicleQuery(): ?Builder
    {
        $nivel = $this->acesso->level('frota', 'selecionar');
        if ($nivel === 0) {
            return null;
        }
        $consulta = DB::table('veiculos')->where('situacao_cadastro', 'ativo');
        // Uma referência no pedido próprio não estabelece propriedade do veículo.
        // Para próprios/unidade, a seleção mínima fica limitada à unidade do vínculo.
        if ($nivel < 3) {
            $consulta->where('unidade_id', $this->acesso->requireLink()->unidade_id);
        }

        return $consulta->orderBy('nome')->limit(100);
    }

    public static function label(mixed $placa, mixed $nome, mixed $capacidade): string
    {
        return Value::string($placa).' · '.Value::string($nome).' · '.Value::string($capacidade).' lugares';
    }
}
