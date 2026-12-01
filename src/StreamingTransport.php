<?php

declare(strict_types=1);

namespace Sharpfy\NextApi;

/**
 * Transporte que também sabe baixar em streaming (usado por `jobs->baixarResultado`). Opcional: com um transporte que
 * só implementa Transport, o SDK baixa o corpo inteiro com send() e depois o grava no destino.
 */
interface StreamingTransport extends Transport
{
    /**
     * Faz a requisição sem corpo e, se a resposta for 2xx, entrega o corpo em pedaços a $onChunk, à medida que chega.
     * Para os demais status, nada vai a $onChunk: o corpo volta inteiro no terceiro elemento (para montar o erro).
     * O tempo-limite vale até chegarem os cabeçalhos da resposta, não para o corpo inteiro.
     * Falha de rede vira \RuntimeException (código TRANSPORT_TIMEOUT quando o tempo se esgotou); exceção lançada por
     * $onChunk interrompe a transferência e é relançada como veio.
     *
     * @param array<string, string> $headers
     * @param callable(string): void $onChunk
     * @return array{0: int, 1: array<string, string>, 2: string} status, cabeçalhos (minúsculas), corpo se não for 2xx
     */
    public function download(string $method, string $url, array $headers, float $timeout, callable $onChunk): array;
}
