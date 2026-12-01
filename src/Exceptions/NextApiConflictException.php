<?php

declare(strict_types=1);

namespace Sharpfy\NextApi\Exceptions;

/** Conflito com o estado atual (409): jobs demais em andamento (1032), job já terminado (1034), Idempotency-Key reutilizada (1036). */
final class NextApiConflictException extends NextApiException
{
}
