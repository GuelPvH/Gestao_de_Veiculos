<?php

namespace App\Http\Controllers;

use App\Http\Requests\TripActionRequest;
use App\Services\Trips\TripWorkflow;
use App\Support\Value;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

class TripController extends Controller
{
    public function perform(TripActionRequest $requisicao, TripWorkflow $fluxo, int $registro, string $acao): RedirectResponse
    {
        try {
            $fluxo->perform($registro, $acao, $requisicao->validated(), Value::map($requisicao->all()));
        } catch (ValidationException $erro) {
            throw $erro->redirectTo($requisicao->getRedirectUrl());
        }

        return redirect()->route('trips.show', $registro)->with('status', match ($acao) {
            'departure' => 'Saída e vistoria registradas.',
            'return' => 'Retorno e vistoria registrados.',
            'occurrence' => 'Ocorrência registrada.',
            'cancel' => 'Viagem programada e solicitação canceladas.',
            default => throw new \LogicException('Ação de viagem inesperada.'),
        });
    }
}
