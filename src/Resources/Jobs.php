<?php

declare(strict_types=1);

namespace Sharpfy\NextApi\Resources;

use Sharpfy\NextApi\Exceptions\NextApiTimeoutException;
use Sharpfy\NextApi\Exceptions\NextApiValidationException;
use Sharpfy\NextApi\Input;

/**
 * Acompanhamento dos lotes assíncronos (jobs), criados por `cnpj->criarLote` e `cnpj->criarLoteTempoReal`.
 * Consultar não consome créditos. O jeito recomendado de saber do fim é o webhook `job.*`; aguardar() é o atalho
 * por polling.
 */
final class Jobs extends Resource
{
    /** Estados em que o job não muda mais. `pausado_*` não é final: o job retoma sozinho. */
    public const ESTADOS_FINAIS = ['concluido', 'concluido_parcial', 'falhou', 'cancelado'];

    /**
     * Jobs do workspace no ambiente da chave, do mais recente para o mais antigo.
     *
     * @param string|null $estado recebido, processando, pausado_saldo, pausado_bloqueio, concluido, concluido_parcial,
     *                            falhou ou cancelado
     * @param string|null $tipo cnpj.consulta ou cnpj.tempo_real
     * @param string|null $cursor proximoCursor da página anterior
     */
    public function listar(?string $estado = null, ?string $tipo = null, ?string $cursor = null, ?int $limite = null): ?array
    {
        return $this->get('/v1/jobs' . Input::query(compact('estado', 'tipo', 'cursor', 'limite')));
    }

    /** Estado, contagens, custo estimado e realizado de um job. */
    public function obter(string $id): ?array
    {
        return $this->get('/v1/jobs/' . Input::jobId($id));
    }

    /**
     * Uma página de itens, em ordem de posição. Use proximoCursor em $cursor enquanto temMais.
     *
     * @param string|null $situacao ok, nao_encontrado, invalido, erro...
     */
    public function listarItens(string $id, ?string $cursor = null, ?string $situacao = null, ?int $limite = null): ?array
    {
        return $this->get('/v1/jobs/' . Input::jobId($id) . '/itens' . Input::query(compact('cursor', 'situacao', 'limite')));
    }

    /**
     * Todos os itens, página a página, seguindo o cursor (uma página em memória por vez).
     *
     *     foreach ($nextapi->jobs->iterarItens($job['id'], situacao: 'ok') as $item) { echo $item['cnpj'], PHP_EOL; }
     *
     * @return \Generator<int, array>
     */
    public function iterarItens(string $id, ?string $situacao = null, ?int $limite = null): \Generator
    {
        $path = Input::jobId($id); // valida já na chamada, antes da primeira iteração
        return (function () use ($path, $situacao, $limite): \Generator {
            $cursor = null;
            do {
                $page = $this->listarItens($path, situacao: $situacao, limite: $limite, cursor: $cursor) ?? [];
                foreach ($page['items'] ?? [] as $item) {
                    yield $item;
                }
                $next = $page['proximoCursor'] ?? null;
                $cursor = ($page['temMais'] ?? false) && is_string($next) && $next !== '' ? $next : null;
            } while ($cursor !== null);
        })();
    }

    /**
     * O resultado completo (`jsonl` ou `csv`), em streaming, sem carregar tudo em memória. Erro da API (404, 410...)
     * vira a exceção tipada antes de gravar qualquer byte.
     *
     *     $nextapi->jobs->baixarResultado($job['id'], formato: 'csv', destino: 'resultado.csv');
     *
     * @param string|null $formato jsonl (padrão da API) ou csv
     * @param string|resource|null $destino caminho do arquivo (criado ou sobrescrito), ou um recurso de stream aberto
     *                                      para escrita (fica aberto, na posição depois do que foi escrito)
     * @return resource|int sem $destino: um stream `php://temp` (memória até 2 MB, depois disco) já no começo; com
     *                      $destino: a quantidade de bytes gravados
     */
    public function baixarResultado(string $id, ?string $formato = null, mixed $destino = null): mixed
    {
        $path = '/v1/jobs/' . Input::jobId($id) . '/resultado' . Input::query(['formato' => $formato]);
        if ($destino !== null && !is_string($destino) && !is_resource($destino)) {
            throw new NextApiValidationException('destino: informe um caminho de arquivo ou um recurso de stream.');
        }
        $temp = $destino === null;
        $isPath = is_string($destino);
        $stream = $temp ? fopen('php://temp', 'w+b') : ($isPath ? null : $destino);
        $written = 0;
        try {
            $this->client->download($path, static function (string $chunk) use (&$stream, &$written, $isPath, $destino): void {
                if ($stream === null) {
                    // O arquivo só é aberto (e truncado) quando chega o primeiro byte de uma resposta de sucesso.
                    $stream = @fopen($destino, 'wb');
                    if ($stream === false) {
                        $stream = null;
                        throw new \RuntimeException("Não foi possível abrir \"{$destino}\" para escrita.");
                    }
                }
                for ($off = 0, $len = strlen($chunk); $off < $len; $off += $n) {
                    $n = fwrite($stream, $off === 0 ? $chunk : substr($chunk, $off));
                    if ($n === false || $n === 0) {
                        throw new \RuntimeException('Falha ao gravar o resultado no destino.');
                    }
                }
                $written += strlen($chunk);
            });
            if ($isPath && $stream === null) {
                file_put_contents($destino, ''); // resultado vazio: o arquivo existe, vazio
            }
        } catch (\Throwable $e) {
            if (is_resource($stream) && ($temp || $isPath)) {
                fclose($stream);
            }
            if ($isPath && $stream !== null) {
                @unlink($destino); // não deixa um arquivo pela metade
            }
            throw $e;
        }
        if ($isPath && is_resource($stream)) {
            fclose($stream);
        }
        if ($temp) {
            rewind($stream);
            return $stream;
        }
        return $written;
    }

    /** Cancela o que ainda não rodou; o que já foi processado continua cobrado e disponível. Não é repetido sozinho. */
    public function cancelar(string $id): ?array
    {
        return $this->client->request('POST', '/v1/jobs/' . Input::jobId($id) . '/cancelamento');
    }

    /**
     * Consulta o job até um estado final (concluido, concluido_parcial, falhou, cancelado), com espera crescente
     * (×1,5) entre as consultas, e devolve o job. Passou de $timeout: NextApiTimeoutException (o job continua rodando).
     * Para produção, prefira o webhook `job.*`.
     *
     * @param float $intervalo primeira espera entre consultas, em segundos (padrão 2)
     * @param float $intervaloMaximo teto da espera, em segundos (padrão 30)
     * @param float $timeout tempo máximo de espera, em segundos (padrão 1800, 30 minutos)
     * @param callable(array): mixed|null $aoAtualizar chamado a cada consulta com o job; se devolver false, a espera
     *                                                 para e o job daquele momento é devolvido (cancelamento)
     */
    public function aguardar(
        string $id,
        float $intervalo = 2.0,
        float $intervaloMaximo = 30.0,
        float $timeout = 1800.0,
        ?callable $aoAtualizar = null,
    ): array {
        $path = Input::jobId($id);
        $interval = max(0.0, $intervalo);
        $maxInterval = max($interval, $intervaloMaximo);
        $deadline = microtime(true) + $timeout;
        $wait = $interval;
        while (true) {
            $job = $this->obter($path) ?? [];
            if ($aoAtualizar !== null && $aoAtualizar($job) === false) {
                return $job;
            }
            $estado = $job['estado'] ?? null;
            if (in_array($estado, self::ESTADOS_FINAIS, true)) {
                return $job;
            }
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                throw new NextApiTimeoutException(
                    sprintf('O job %s não terminou em %s s (estado %s). Ele continua rodando na API.',
                        $path, rtrim(rtrim(sprintf('%.3F', $timeout), '0'), '.'), $estado ?? 'desconhecido'),
                    body: $job,
                );
            }
            $this->client->pause(min($wait, $left));
            $wait = min($maxInterval, max(0.001, $wait * 1.5));
        }
    }
}
