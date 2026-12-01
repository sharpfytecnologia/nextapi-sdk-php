<?php

declare(strict_types=1);

namespace Sharpfy\NextApi\Exceptions;

/** Chave ausente, inválida ou revogada (401/403; 400 com código 1001; 1016). Conta suspensa: a subclasse NextApiAccountSuspendedException. */
class NextApiAuthenticationException extends NextApiException
{
}
