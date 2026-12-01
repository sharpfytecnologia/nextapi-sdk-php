<?php

declare(strict_types=1);

namespace Sharpfy\NextApi\Resources;

use Sharpfy\NextApi\Exceptions\NextApiValidationException;
use Sharpfy\NextApi\Input;
use Sharpfy\NextApi\NextApiClient;

/** Consultas por CNPJ, com ou sem pontuação, numérico ou alfanumérico. */
final class Cnpj extends Resource
{
    /**
     * Dados cadastrais do estabelecimento (1 crédito).
     *
     * @param int|null $toleranceDays idade máxima aceita do dado em cache, em dias (0 a 45); 0 força tempo real.
     */
    public function consultar(string $cnpj, ?int $toleranceDays = null): ?array
    {
        return $this->get('/v1/cnpj/' . Input::cnpj($cnpj) . Input::query(['toleranceDays' => $toleranceDays]));
    }

    /** Consulta em tempo real ao provedor (toleranceDays 0); exige plano que permita. */
    public function consultarAoVivo(string $cnpj): ?array
    {
        return $this->consultar($cnpj, 0);
    }

    /** Situação no Simples Nacional e no MEI. */
    public function obterSimples(string $cnpj, ?int $toleranceDays = null): ?array
    {
        return $this->get('/v1/cnpj/' . Input::cnpj($cnpj) . '/simples' . Input::query(['toleranceDays' => $toleranceDays]));
    }

    /** Inscrições estaduais do estabelecimento, uma por UF. */
    public function obterInscricoesEstaduais(string $cnpj): ?array
    {
        return $this->get('/v1/cnpj/' . Input::cnpj($cnpj) . '/ie');
    }

    /** Sanções (CEIS, CNEP, CEPIM) e dívida ativa da União. Planos pagos ou créditos avulsos. */
    public function obterConformidade(string $cnpj): ?array
    {
        return $this->get('/v1/cnpj/' . Input::cnpj($cnpj) . '/conformidade');
    }

    /** Sócios e empresas ligadas pelos mesmos sócios (grupo econômico). */
    public function obterRelacionamentos(string $cnpj, ?int $page = null, ?int $pageSize = null, ?bool $incluirInativas = null): ?array
    {
        return $this->get('/v1/cnpj/' . Input::cnpj($cnpj) . '/relacionamentos'
            . Input::query(['page' => $page, 'pageSize' => $pageSize, 'incluirInativas' => $incluirInativas]));
    }

    /** Lote síncrono: até 100 CNPJs numa chamada; 1 crédito por CNPJ encontrado. Nunca repetida automaticamente. */
    public function consultarLote(array $cnpjs): ?array
    {
        return $this->post('/v1/cnpj/batch', ['cnpjs' => Input::batch($cnpjs)]);
    }

    /** Lote síncrono do Simples Nacional: até 100 CNPJs numa chamada. Nunca repetida automaticamente. */
    public function obterSimplesLote(array $cnpjs): ?array
    {
        return $this->post('/v1/cnpj/batch/simples', ['cnpjs' => Input::batch($cnpjs)]);
    }

    /**
     * Lote assíncrono na base local: até 10.000 CNPJs, processados em segundo plano. Responde na hora com o job
     * (`estado: recebido`); acompanhe com `jobs->obter`/`jobs->aguardar` ou pelo webhook `job.*`. 1 crédito por CNPJ
     * encontrado. A lista vai como veio: CNPJ inválido vira item `invalido`, sem derrubar o job.
     *
     *     $job = $nextapi->cnpj->criarLote($cnpjs, referencia: 'pedido-42', gerarIdempotencyKey: true);
     *
     * @param string[] $cnpjs
     * @param string|null $referencia texto seu, devolvido no job e nos webhooks
     * @param bool|null $permitirParcial sem saldo para todos, processa até onde der (senão, recusa com 402/1031)
     * @param string|null $idempotencyKey repetir a criação com a mesma chave em 24 horas devolve o mesmo job, sem cobrar
     *                                    de novo. Com ela (ou com $gerarIdempotencyKey), o SDK também repete a criação
     *                                    sozinho em falha transitória; sem ela, nunca.
     * @param bool $gerarIdempotencyKey gera uma Idempotency-Key nova (UUID) para esta chamada, usada em todas as tentativas
     */
    public function criarLote(
        array $cnpjs,
        ?string $referencia = null,
        ?bool $permitirParcial = null,
        ?string $idempotencyKey = null,
        bool $gerarIdempotencyKey = false,
    ): ?array {
        return $this->criar(self::LOTES, Input::asyncBatch($cnpjs), null, $referencia, $permitirParcial, null, $idempotencyKey, $gerarIdempotencyKey);
    }

    /**
     * Lote assíncrono em tempo real: cada CNPJ é a consulta em tempo real (até 500 por job), ao preço dela. Com
     * $toleranceDays, dado local mais novo que isso sai da base, a 1 crédito. Demais opções: como criarLote.
     *
     * @param string[] $cnpjs
     */
    public function criarLoteTempoReal(
        array $cnpjs,
        ?string $referencia = null,
        ?bool $permitirParcial = null,
        ?int $toleranceDays = null,
        ?string $idempotencyKey = null,
        bool $gerarIdempotencyKey = false,
    ): ?array {
        return $this->criar(self::LOTES_TEMPO_REAL, Input::asyncBatch($cnpjs), null, $referencia, $permitirParcial, $toleranceDays, $idempotencyKey, $gerarIdempotencyKey);
    }

    /**
     * Como criarLote, com os CNPJs num CSV de uma coluna (cabeçalho opcional, até 5 MB), enviado em multipart.
     *
     * @param string|resource|\SplFileInfo $arquivo o conteúdo do CSV (string), um recurso de stream aberto para
     *                                             leitura, ou o caminho do arquivo como \SplFileInfo
     */
    public function criarLoteCsv(
        mixed $arquivo,
        ?string $referencia = null,
        ?bool $permitirParcial = null,
        ?string $idempotencyKey = null,
        bool $gerarIdempotencyKey = false,
    ): ?array {
        return $this->criar(self::LOTES, null, self::csv($arquivo), $referencia, $permitirParcial, null, $idempotencyKey, $gerarIdempotencyKey);
    }

    /**
     * Como criarLoteTempoReal, com os CNPJs num CSV de uma coluna, enviado em multipart.
     *
     * @param string|resource|\SplFileInfo $arquivo como em criarLoteCsv
     */
    public function criarLoteTempoRealCsv(
        mixed $arquivo,
        ?string $referencia = null,
        ?bool $permitirParcial = null,
        ?int $toleranceDays = null,
        ?string $idempotencyKey = null,
        bool $gerarIdempotencyKey = false,
    ): ?array {
        return $this->criar(self::LOTES_TEMPO_REAL, null, self::csv($arquivo), $referencia, $permitirParcial, $toleranceDays, $idempotencyKey, $gerarIdempotencyKey);
    }

    private const LOTES = '/v1/cnpj/lotes';
    private const LOTES_TEMPO_REAL = '/v1/cnpj/lotes/tempo-real';

    /** @param list<string>|null $cnpjs lista (corpo JSON) ou null quando vai o CSV (multipart) */
    private function criar(
        string $path,
        ?array $cnpjs,
        ?string $csv,
        ?string $referencia,
        ?bool $permitirParcial,
        ?int $toleranceDays,
        ?string $idempotencyKey,
        bool $gerarIdempotencyKey,
    ): ?array {
        $key = $idempotencyKey ?? ($gerarIdempotencyKey ? NextApiClient::novaIdempotencyKey() : null);
        $headers = $key !== null ? ['Idempotency-Key' => self::headerValue($key)] : [];
        $retry = $key !== null;
        if ($cnpjs !== null) {
            $body = ['cnpjs' => $cnpjs];
            if ($referencia !== null) {
                $body['referencia'] = $referencia;
            }
            if ($permitirParcial !== null) {
                $body['permitirParcial'] = $permitirParcial;
            }
            if ($toleranceDays !== null) {
                $body['toleranceDays'] = $toleranceDays;
            }
            return $this->client->request('POST', $path, $body, $headers, $retry);
        }

        $fields = [];
        if ($referencia !== null) {
            $fields['referencia'] = $referencia;
        }
        if ($permitirParcial !== null) {
            $fields['permitirParcial'] = $permitirParcial ? 'true' : 'false';
        }
        if ($toleranceDays !== null) {
            $fields['toleranceDays'] = (string) $toleranceDays;
        }
        $boundary = '----NextApiSdk' . bin2hex(random_bytes(12));
        $payload = "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"arquivo\"; filename=\"cnpjs.csv\"\r\n"
            . "Content-Type: text/csv\r\n\r\n" . $csv . "\r\n";
        foreach ($fields as $name => $value) {
            $payload .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        $payload .= "--{$boundary}--\r\n";
        return $this->client->requestRaw('POST', $path, $payload, "multipart/form-data; boundary={$boundary}", $headers, $retry);
    }

    /** Conteúdo do CSV a partir de string, recurso de stream ou \SplFileInfo (caminho). */
    private static function csv(mixed $arquivo): string
    {
        if ($arquivo instanceof \SplFileInfo) {
            $content = @file_get_contents($arquivo->getPathname());
            if ($content === false) {
                throw new NextApiValidationException("Não foi possível ler o CSV em \"{$arquivo->getPathname()}\".");
            }
            return $content;
        }
        if (is_resource($arquivo)) {
            $content = stream_get_contents($arquivo);
            if ($content === false) {
                throw new NextApiValidationException('Não foi possível ler o CSV do stream informado.');
            }
            return $content;
        }
        if (is_string($arquivo)) {
            return $arquivo;
        }
        throw new NextApiValidationException('arquivo: informe o conteúdo do CSV (string), um stream ou um \SplFileInfo.');
    }

    /** Idempotency-Key vai num cabeçalho: CR/LF permitiria injetar outro cabeçalho no curl. */
    private static function headerValue(string $key): string
    {
        $v = trim($key);
        if ($v === '' || preg_match('/[\x00-\x1f\x7f]/', $v)) {
            throw new NextApiValidationException('idempotencyKey inválida: vazia ou com caracteres de controle.');
        }
        return $v;
    }
}
