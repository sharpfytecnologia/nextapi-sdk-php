<?php

declare(strict_types=1);

namespace Sharpfy\NextApi\Exceptions;

/** O CNPJ, CEP, sócio ou job pesquisado não existe (404), ou o resultado do job expirou (410, código 1035). */
final class NextApiNotFoundException extends NextApiException
{
}
