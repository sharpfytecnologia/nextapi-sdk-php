<?php

declare(strict_types=1);

namespace Sharpfy\NextApi\Exceptions;

/** Sem créditos para a consulta (1004, 1006) ou para o mês dos CNPJs monitorados (1024). */
final class NextApiInsufficientCreditsException extends NextApiException
{
}
