<?php

declare(strict_types=1);

namespace Sharpfy\NextApi\Exceptions;

/**
 * Limite de requisições (429): por minuto (1003) ou, no sandbox, diário (1015). retryAfter em segundos, sem teto. O SDK
 * só repete sozinho quando o Retry-After cabe em 60 s; o limite diário (espera até a meia-noite de Brasília) sobe direto.
 */
final class NextApiRateLimitException extends NextApiException
{
}
