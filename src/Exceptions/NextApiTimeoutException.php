<?php

declare(strict_types=1);

namespace Sharpfy\NextApi\Exceptions;

/** `jobs->aguardar` passou do tempo-limite sem o job terminar (status 0). O job continua rodando na API; $body traz o último estado. */
final class NextApiTimeoutException extends NextApiException
{
}
