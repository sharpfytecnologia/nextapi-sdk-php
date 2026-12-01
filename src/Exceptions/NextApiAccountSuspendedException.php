<?php

declare(strict_types=1);

namespace Sharpfy\NextApi\Exceptions;

/**
 * Conta suspensa (403): pagamento da assinatura em atraso (1026) ou plano suspenso (1027). $actionUrl leva à
 * regularização. Subclasse de NextApiAuthenticationException, que já tratava o 403.
 */
final class NextApiAccountSuspendedException extends NextApiAuthenticationException
{
}
