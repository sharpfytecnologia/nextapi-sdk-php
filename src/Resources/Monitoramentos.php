<?php

declare(strict_types=1);

namespace Sharpfy\NextApi\Resources;

use Sharpfy\NextApi\Input;

/**
 * Monitoramento de empresas: a carteira de CNPJs acompanhados e os eventos de mudança deles. Cada CNPJ custa créditos
 * por mês, debitados na inclusão; a chave de teste (nxa_test_) não debita.
 */
final class Monitoramentos extends Resource
{
    /**
     * Inclui até 100 CNPJs na carteira; o resultado vem CNPJ a CNPJ. Sem saldo para todos, lança
     * NextApiInsufficientCreditsException e não inclui nenhum. Nunca é repetida sozinha (debita créditos).
     *
     * @param string[] $cnpjs
     * @param string[]|null $eventos tipos de evento (cadastro.alterado, socios.alterado); nulo: todos
     * @param string|null $cadencia mensal (padrão)
     * @param string[]|null $canais avisos além do polling, email e/ou webhook; nulo: nenhum
     */
    public function incluir(array $cnpjs, ?array $eventos = null, ?string $cadencia = null, ?array $canais = null): ?array
    {
        $body = ['cnpjs' => Input::batch($cnpjs)];
        if ($eventos !== null) {
            $body['eventos'] = array_values($eventos);
        }
        if ($cadencia !== null) {
            $body['cadencia'] = $cadencia;
        }
        if ($canais !== null) {
            $body['canais'] = array_values($canais);
        }
        return $this->post('/v1/monitoramentos', $body);
    }

    /** CNPJs ativos na carteira, em ordem de CNPJ, paginados. */
    public function listar(?int $page = null, ?int $pageSize = null): ?array
    {
        return $this->get('/v1/monitoramentos' . Input::query(compact('page', 'pageSize')));
    }

    /** Tira o CNPJ da carteira. Os eventos já observados continuam no polling. */
    public function remover(string $cnpj): void
    {
        $this->delete('/v1/monitoramentos/' . Input::cnpj($cnpj));
    }

    /**
     * Eventos da carteira, em ordem. Guarde proximoCursor e envie em $cursor na chamada seguinte. Entrega pelo menos
     * uma vez: deduplique pelo id.
     *
     * @param string|null $tipo tipos de evento separados por vírgula
     * @param string|null $desde só eventos observados a partir deste instante (ISO 8601, UTC)
     * @param int|null $limite eventos por página (padrão e máximo 100)
     */
    public function listarEventos(?string $cursor = null, ?string $tipo = null, ?string $desde = null, ?int $limite = null): ?array
    {
        return $this->get('/v1/monitoramentos/eventos' . Input::query(compact('cursor', 'tipo', 'desde', 'limite')));
    }
}
