<?php

declare(strict_types=1);

namespace Sharpfy\NextApi;

use Sharpfy\NextApi\Exceptions\NextApiAccountSuspendedException;
use Sharpfy\NextApi\Exceptions\NextApiAuthenticationException;
use Sharpfy\NextApi\Exceptions\NextApiConflictException;
use Sharpfy\NextApi\Exceptions\NextApiConnectionException;
use Sharpfy\NextApi\Exceptions\NextApiException;
use Sharpfy\NextApi\Exceptions\NextApiInsufficientCreditsException;
use Sharpfy\NextApi\Exceptions\NextApiNotFoundException;
use Sharpfy\NextApi\Exceptions\NextApiPaidPlanRequiredException;
use Sharpfy\NextApi\Exceptions\NextApiRateLimitException;
use Sharpfy\NextApi\Exceptions\NextApiServerException;
use Sharpfy\NextApi\Exceptions\NextApiValidationException;
use Sharpfy\NextApi\Resources;

/**
 * Cliente da NextAPI. Única exigência: ext-curl e ext-json (já presentes nas instalações comuns de PHP).
 *
 *     $nextapi = new NextApiClient();               // lê NEXTAPI_KEY
 *     $empresa = $nextapi->cnpj->consultar('11.222.333/0001-81');
 *
 * As respostas vêm como arrays associativos, com os nomes de campo da API.
 */
final class NextApiClient
{
    public const VERSION = '0.4.0';
    public const DEFAULT_BASE_URL = 'https://api.nextapi.com.br';
    private const RETRYABLE = [429, 502, 503, 504];
    /** Maior espera de Retry-After que o SDK aceita para repetir sozinho, em segundos. Acima disso, o erro sobe. */
    private const MAX_RETRY_AFTER = 60.0;

    /** "sandbox" para chaves nxa_test_, "production" para as demais. O endereço é o mesmo. */
    public readonly string $environment;
    public readonly string $baseUrl;

    public readonly Resources\Cnpj $cnpj;
    public readonly Resources\Socios $socios;
    public readonly Resources\Ceps $ceps;
    public readonly Resources\Empresas $empresas;
    public readonly Resources\Cnaes $cnaes;
    public readonly Resources\Estados $estados;
    public readonly Resources\Municipios $municipios;
    public readonly Resources\Mercado $mercado;
    public readonly Resources\Creditos $creditos;
    public readonly Resources\Monitoramentos $monitoramentos;
    public readonly Resources\Jobs $jobs;

    private readonly \Closure $key;
    private readonly string $userAgent;
    private readonly string $clientInfo;
    private readonly Transport $transport;
    /** @var \Closure(float): void */
    private readonly \Closure $sleep;
    private ?RateLimitInfo $rateLimit = null;

    /**
     * @param string|null $apiKey  nxa_live_… (produção) ou nxa_test_… (sandbox). Padrão: NEXTAPI_KEY.
     * @param string      $baseUrl só https (http apenas para localhost).
     * @param float       $timeout segundos por tentativa.
     * @param int         $maxRetries novas tentativas em falha transitória (429, 502, 503, 504, rede), só em GET e na
     *                                criação de lote assíncrono com Idempotency-Key.
     * @param string|null $appInfo complemento do User-Agent (ex.: "minha-app/1.2").
     */
    public function __construct(
        #[\SensitiveParameter] ?string $apiKey = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly float $timeout = 30.0,
        private readonly int $maxRetries = 2,
        ?string $appInfo = null,
        ?Transport $transport = null,
        ?\Closure $sleep = null,
    ) {
        $key = trim($apiKey ?? (string) getenv('NEXTAPI_KEY'));
        if ($key === '') {
            throw new NextApiAuthenticationException('Chave de API não informada: passe apiKey ou defina NEXTAPI_KEY.');
        }
        // A chave fica numa closure: não aparece em var_dump, print_r, var_export nem json_encode do cliente.
        $this->key = static fn (): string => $key;
        $this->environment = str_starts_with($key, 'nxa_test_') ? 'sandbox' : 'production';
        $this->baseUrl = self::checkBaseUrl($baseUrl);
        $app = self::sanitizeAppInfo($appInfo);
        $runtime = 'php/' . PHP_VERSION;
        $ua = 'nextapi-php/' . self::VERSION . ' ' . $runtime;
        $this->userAgent = $app !== '' ? "{$ua} {$app}" : $ua;
        $os = match (PHP_OS_FAMILY) { 'Linux' => 'linux', 'Darwin' => 'darwin', 'Windows' => 'windows', default => 'other' };
        $this->clientInfo = "{$runtime}; {$os}" . ($app !== '' ? "; {$app}" : '');
        $this->transport = $transport ?? new CurlTransport();
        $this->sleep = $sleep ?? static function (float $s): void { usleep((int) ($s * 1_000_000)); };

        $this->cnpj = new Resources\Cnpj($this);
        $this->socios = new Resources\Socios($this);
        $this->ceps = new Resources\Ceps($this);
        $this->empresas = new Resources\Empresas($this);
        $this->cnaes = new Resources\Cnaes($this);
        $this->estados = new Resources\Estados($this);
        $this->municipios = new Resources\Municipios($this);
        $this->mercado = new Resources\Mercado($this);
        $this->creditos = new Resources\Creditos($this);
        $this->monitoramentos = new Resources\Monitoramentos($this);
        $this->jobs = new Resources\Jobs($this);
    }

    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'environment' => $this->environment];
    }

    public function __serialize(): array
    {
        throw new \LogicException('NextApiClient não é serializável (guarda a chave).');
    }

    private static function checkBaseUrl(string $raw): string
    {
        $parts = parse_url($raw);
        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';
        if ($host === '') {
            throw new \InvalidArgumentException("baseUrl inválida: {$raw}");
        }
        $local = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        if ($scheme !== 'https' && !($scheme === 'http' && $local)) {
            throw new \InvalidArgumentException('baseUrl tem de usar https (http só para localhost): a chave vai no cabeçalho.');
        }
        return rtrim($raw, '/');
    }

    /**
     * Limites da última resposta recebida por este cliente (cabeçalhos X-RateLimit-*), ou null antes da primeira
     * (ou se a API não os enviou).
     */
    public function rateLimit(): ?RateLimitInfo
    {
        return $this->rateLimit;
    }

    /** Idempotency-Key nova (UUID v4), para repetir a criação de um lote sem risco de criar outro. */
    public static function novaIdempotencyKey(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /**
     * @internal Uso dos recursos. Corpo JSON. Repete em falha transitória só em GET, ou quando $retry é true
     * (POST com Idempotency-Key).
     *
     * @param array<string, string> $headers cabeçalhos a mais (ex.: Idempotency-Key)
     */
    public function request(string $method, string $path, ?array $body = null, array $headers = [], ?bool $retry = null): mixed
    {
        $payload = $body === null ? null
            : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $this->requestRaw($method, $path, $payload, $body === null ? null : 'application/json', $headers, $retry);
    }

    /**
     * @internal Uso dos recursos. Corpo já montado (ex.: multipart/form-data), com o seu Content-Type.
     *
     * @param array<string, string> $headers
     */
    public function requestRaw(string $method, string $path, ?string $payload, ?string $contentType, array $headers = [], ?bool $retry = null): mixed
    {
        [$status, , $raw] = $this->exchange($method, $path, $payload, $contentType, $headers, $retry ?? $method === 'GET', null);
        if ($raw === '') {
            return null;
        }
        try {
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new NextApiServerException('Resposta inválida da NextAPI: ' . $e->getMessage(), $status, body: $raw, previous: $e);
        }
    }

    /**
     * @internal Uso dos recursos. GET cujo corpo (2xx) vai em pedaços para $onChunk, sem ficar em memória, quando o
     * transporte implementa StreamingTransport; com outro transporte, o corpo é lido inteiro e entregue de uma vez.
     * Erro HTTP vira a exceção tipada antes de qualquer pedaço. Repete só enquanto nenhum byte foi entregue.
     *
     * @param callable(string): void $onChunk
     */
    public function download(string $path, callable $onChunk): void
    {
        $this->exchange('GET', $path, null, null, [], true, $onChunk);
    }

    /** @internal Espera entre consultas (jobs->aguardar); o mesmo relógio injetável das novas tentativas. */
    public function pause(float $seconds): void
    {
        if ($seconds > 0) {
            ($this->sleep)($seconds);
        }
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private function exchange(
        string $method,
        string $path,
        ?string $payload,
        ?string $contentType,
        array $extraHeaders,
        bool $retry,
        ?\Closure $onChunk,
    ): array {
        $headers = [
            'Authorization' => 'Bearer ' . ($this->key)(),
            'Accept' => $onChunk === null ? 'application/json' : '*/*',
            'User-Agent' => $this->userAgent,
            'X-NextApi-Client' => 'php/' . self::VERSION,
            'X-NextApi-Client-Info' => $this->clientInfo,
        ];
        if ($contentType !== null) {
            $headers['Content-Type'] = $contentType;
        }
        foreach ($extraHeaders as $name => $value) {
            $headers[$name] = $value;
        }
        // Só repete o que não cobra duas vezes: leituras e POST com Idempotency-Key. O lote síncrono nunca.
        $retries = $retry ? max(0, $this->maxRetries) : 0;
        $url = $this->baseUrl . $path;
        $streaming = $onChunk !== null && $this->transport instanceof StreamingTransport;

        for ($attempt = 0; ; $attempt++) {
            $written = 0;
            $sinkError = null;
            try {
                if ($streaming) {
                    /** @var StreamingTransport $transport */
                    $transport = $this->transport;
                    [$status, $responseHeaders, $raw] = $transport->download($method, $url, $headers, $this->timeout,
                        static function (string $chunk) use ($onChunk, &$written, &$sinkError): void {
                            try {
                                $onChunk($chunk);
                            } catch (\Throwable $e) {
                                $sinkError = $e;
                                throw $e;
                            }
                            $written += strlen($chunk);
                        });
                } else {
                    [$status, $responseHeaders, $raw] = $this->transport->send($method, $url, $headers, $payload, $this->timeout);
                }
            } catch (\RuntimeException $e) {
                if ($sinkError !== null) {
                    throw $sinkError; // falha ao gravar no destino: não é da rede
                }
                // Download só repete se nada foi gravado ainda; depois disso o destino já tem parte do arquivo.
                if ($attempt < $retries && $written === 0) {
                    ($this->sleep)(self::backoff($attempt + 1));
                    continue;
                }
                $message = $e->getCode() === Transport::TRANSPORT_TIMEOUT
                    ? sprintf('Sem resposta da NextAPI em %d ms.', (int) ($this->timeout * 1000))
                    : 'Falha de conexão com a NextAPI: ' . $e->getMessage();
                if ($written > 0) {
                    $message = "O download foi interrompido depois de {$written} bytes. " . $message;
                }
                throw new NextApiConnectionException($message, previous: $e);
            }

            $responseHeaders = array_change_key_case($responseHeaders, CASE_LOWER);
            $rateLimit = RateLimitInfo::fromHeaders($responseHeaders);
            if ($rateLimit !== null) {
                $this->rateLimit = $rateLimit;
            }

            if ($status >= 200 && $status < 300) {
                if ($onChunk !== null && !$streaming) {
                    // Transporte sem streaming: o corpo veio inteiro; entrega de uma vez.
                    if ($raw !== '') {
                        $onChunk($raw);
                    }
                    $raw = '';
                }
                return [$status, $responseHeaders, $raw];
            }
            if ($status >= 300 && $status < 400) {
                throw new NextApiConnectionException(
                    "A NextAPI respondeu com redirecionamento ({$status}); o SDK não o segue para não reenviar a chave.",
                    $status,
                    rateLimit: $rateLimit,
                );
            }
            $wait = self::retryAfter($responseHeaders['retry-after'] ?? null);
            // Retry-After acima do teto (o limite diário do sandbox, que volta à meia-noite) não é esperado: o erro sobe.
            $fits = $wait === null || $wait <= self::MAX_RETRY_AFTER;
            if (in_array($status, self::RETRYABLE, true) && $attempt < $retries && $fits) {
                ($this->sleep)($wait ?? self::backoff($attempt + 1));
                continue;
            }
            throw self::toException($status, $responseHeaders, $raw, $wait, $rateLimit);
        }
    }

    private static function toException(int $status, array $headers, string $raw, ?float $wait, ?RateLimitInfo $rateLimit): NextApiException
    {
        $decoded = json_decode($raw, true);
        $body = $decoded ?? $raw;
        $code = is_array($decoded) && is_int($decoded['code'] ?? null) ? $decoded['code'] : null;
        $message = is_array($decoded) && is_string($decoded['message'] ?? null) && $decoded['message'] !== ''
            ? $decoded['message'] : "HTTP {$status}";
        $actionUrl = is_array($decoded) && is_string($decoded['actionUrl'] ?? null) && $decoded['actionUrl'] !== ''
            ? $decoded['actionUrl'] : null;
        $rid = $headers['x-request-id'] ?? null;

        // Pelo código primeiro; o status só decide quando o código não é conhecido.
        $class = match (true) {
            in_array($code, [ErrorCodes::TOKEN_NOT_PROVIDED, ErrorCodes::TOKEN_INVALID, ErrorCodes::SANDBOX_DISABLED], true) => NextApiAuthenticationException::class,
            in_array($code, [ErrorCodes::PLAN_BLOCKED_FOR_NON_PAYMENT, ErrorCodes::PLAN_SUSPENDED], true) => NextApiAccountSuspendedException::class,
            in_array($code, [ErrorCodes::MISSING_CREDITS, ErrorCodes::LIVE_SEARCH_MISSING_CREDITS, ErrorCodes::MONITORING_INSUFFICIENT_CREDITS, ErrorCodes::JOB_INSUFFICIENT_CREDITS], true) => NextApiInsufficientCreditsException::class,
            in_array($code, [ErrorCodes::REQUIRES_PAID_PLAN, ErrorCodes::LIVE_SEARCH_NOT_ALLOWED, ErrorCodes::MONITORING_FREE_PLAN_LIMIT], true) => NextApiPaidPlanRequiredException::class,
            in_array($code, [ErrorCodes::TOO_MANY_REQUESTS, ErrorCodes::SANDBOX_DAILY_LIMIT], true) => NextApiRateLimitException::class,
            in_array($code, [ErrorCodes::JOB_INVALID_REQUEST, ErrorCodes::JOB_TOO_MANY_ITEMS, ErrorCodes::JOB_FILE_TOO_LARGE, ErrorCodes::JOB_INVALID_CURSOR], true) => NextApiValidationException::class,
            in_array($code, [ErrorCodes::JOB_TOO_MANY_ACTIVE, ErrorCodes::JOB_NOT_CANCELABLE, ErrorCodes::JOB_IDEMPOTENCY_CONFLICT], true) => NextApiConflictException::class,
            $code === ErrorCodes::JOB_RESULT_EXPIRED => NextApiNotFoundException::class,
            $status === 401, $status === 403 => NextApiAuthenticationException::class,
            $status === 404, $status === 410 => NextApiNotFoundException::class,
            $status === 409 => NextApiConflictException::class,
            $status === 429 => NextApiRateLimitException::class,
            $status >= 500 => NextApiServerException::class,
            $status === 400, $status === 413, $status === 422 => NextApiValidationException::class,
            default => NextApiException::class,
        };
        return new $class($message, $status, $code, $body, $rid, $wait, actionUrl: $actionUrl, rateLimit: $rateLimit);
    }

    /** Retry-After em segundos ou data HTTP, sem teto (quem decide se repete é o cliente). */
    private static function retryAfter(?string $header): ?float
    {
        if ($header === null || trim($header) === '') {
            return null;
        }
        if (is_numeric($header)) {
            $s = (float) $header;
        } else {
            $t = strtotime($header);
            if ($t === false) {
                return null;
            }
            $s = $t - time();
        }
        return max($s, 0.0);
    }

    private static function backoff(int $attempt): float
    {
        $base = min(8.0, 0.5 * 2 ** ($attempt - 1));
        return $base / 2 + mt_rand() / mt_getrandmax() * $base / 2;
    }

    /** Só caracteres seguros num cabeçalho: o curl repassa CR/LF do appInfo e abriria espaço para injeção de cabeçalho. */
    public static function sanitizeAppInfo(?string $info): string
    {
        return substr((string) preg_replace('#[^A-Za-z0-9._/@+-]#', '', (string) $info), 0, 64);
    }
}
