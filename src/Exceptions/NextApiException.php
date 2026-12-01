<?php

declare(strict_types=1);

namespace Sharpfy\NextApi\Exceptions;

use Sharpfy\NextApi\RateLimitInfo;

/**
 * Falha numa chamada à NextAPI. A subclasse diz o que fazer; $apiCode distingue casos com o mesmo status
 * HTTP (405 tanto para "sem créditos" quanto para "plano pago obrigatório").
 */
class NextApiException extends \RuntimeException
{
    /**
     * @param int $status status HTTP (0 quando a requisição nem chegou à API)
     * @param int|null $apiCode código de erro da NextAPI (ver ErrorCodes), quando a API o informou
     * @param mixed $body corpo da resposta de erro, já interpretado como JSON quando possível
     * @param string|null $requestId cabeçalho x-request-id, para o suporte
     * @param float|null $retryAfter quanto esperar antes de tentar de novo, em segundos (Retry-After, sem teto)
     * @param string|null $actionUrl onde o cliente resolve o problema no portal (comprar créditos, mudar de plano,
     *                               regularizar o pagamento)
     * @param RateLimitInfo|null $rateLimit cabeçalhos X-RateLimit-* da resposta de erro, quando a API os enviou
     */
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly ?int $apiCode = null,
        public readonly mixed $body = null,
        public readonly ?string $requestId = null,
        public readonly ?float $retryAfter = null,
        ?\Throwable $previous = null,
        public readonly ?string $actionUrl = null,
        public readonly ?RateLimitInfo $rateLimit = null,
    ) {
        parent::__construct($message, $status, $previous);
    }
}
