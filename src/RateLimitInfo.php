<?php

declare(strict_types=1);

namespace Sharpfy\NextApi;

/** Limites de requisição informados pela API nos cabeçalhos `X-RateLimit-*` de cada resposta. */
final class RateLimitInfo
{
    public function __construct(
        /** Chamadas por minuto em vigor (`X-RateLimit-Limit`). */
        public readonly int $limit,
        /** Quantas ainda cabem na janela de 60 s, já descontada a resposta que trouxe a informação. */
        public readonly int $remaining,
        /** Segundos até abrir a próxima vaga; 0 enquanto ainda há vaga. */
        public readonly int $reset,
        /** Só no sandbox: teto de chamadas por dia (horário de Brasília). */
        public readonly ?int $limitDay = null,
        /** Só no sandbox: quantas chamadas ainda cabem hoje. */
        public readonly ?int $remainingDay = null,
    ) {
    }

    /**
     * Lê os cabeçalhos `X-RateLimit-*` (nomes sem diferença de maiúsculas). Sem `X-RateLimit-Limit` (resposta não
     * autenticada), null. Valor que não é inteiro não negativo é ignorado.
     *
     * @param array<string, string> $headers
     */
    public static function fromHeaders(array $headers): ?self
    {
        $headers = array_change_key_case($headers, CASE_LOWER);
        $limit = self::int($headers, 'x-ratelimit-limit');
        if ($limit === null) {
            return null;
        }
        return new self(
            $limit,
            self::int($headers, 'x-ratelimit-remaining') ?? 0,
            self::int($headers, 'x-ratelimit-reset') ?? 0,
            self::int($headers, 'x-ratelimit-limit-day'),
            self::int($headers, 'x-ratelimit-remaining-day'),
        );
    }

    /** @return array{limit: int, remaining: int, reset: int, limitDay: ?int, remainingDay: ?int} */
    public function toArray(): array
    {
        return [
            'limit' => $this->limit,
            'remaining' => $this->remaining,
            'reset' => $this->reset,
            'limitDay' => $this->limitDay,
            'remainingDay' => $this->remainingDay,
        ];
    }

    private static function int(array $headers, string $name): ?int
    {
        $raw = trim((string) ($headers[$name] ?? ''));
        return preg_match('/^[0-9]{1,18}$/D', $raw) ? (int) $raw : null;
    }
}
