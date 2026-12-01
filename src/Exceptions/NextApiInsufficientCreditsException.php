<?php

declare(strict_types=1);

namespace Sharpfy\NextApi\Exceptions;

/**
 * Sem créditos para a consulta (1004; 1006 no tempo real), para o mês dos CNPJs monitorados (1024) ou para a
 * estimativa do lote assíncrono (1031). $actionUrl leva à compra de créditos.
 */
final class NextApiInsufficientCreditsException extends NextApiException
{
}
