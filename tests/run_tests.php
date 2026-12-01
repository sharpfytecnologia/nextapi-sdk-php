<?php

// Contrato compartilhado pelos seis SDKs (sdks/contract/cases.json). Sem PHPUnit: só PHP e ext-curl.

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use Sharpfy\NextApi\Exceptions;
use Sharpfy\NextApi\Input;
use Sharpfy\NextApi\NextApiClient;
use Sharpfy\NextApi\Resources\Jobs;
use Sharpfy\NextApi\StreamingTransport;
use Sharpfy\NextApi\Transport;
use Sharpfy\NextApi\Webhooks;

const KEY = 'nxa_test_0123456789abcdef';
// Contrato em sdks/contract (monorepo) ou em contract/ dentro do SDK (espelho público).
$contractDir = is_dir(__DIR__ . '/../contract') ? __DIR__ . '/../contract' : __DIR__ . '/../../contract';
$contract = json_decode((string) file_get_contents($contractDir . '/cases.json'), true, 512, JSON_THROW_ON_ERROR);

final class Fake implements Transport
{
    public array $seen = [];

    /** @param \Closure(int): array $respond */
    public function __construct(private \Closure $respond)
    {
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array
    {
        $this->seen[] = compact('method', 'url', 'headers', 'body');
        return ($this->respond)(count($this->seen));
    }
}

function ok(mixed $body, int $status = 200, array $headers = []): array
{
    return [$status, $headers, json_encode($body)];
}

function client(Transport $t, int $retries = 2, float $timeout = 30.0): NextApiClient
{
    return new NextApiClient(KEY, maxRetries: $retries, timeout: $timeout, transport: $t, sleep: static function (float $s): void {});
}

/** Argumentos do contrato: {"$repeat": x, "count": n} vira uma lista com n cópias de x. */
function expand(array $args): array
{
    return array_map(static fn ($a) => is_array($a) && array_key_exists('$repeat', $a)
        ? array_fill(0, (int) $a['count'], $a['$repeat']) : $a, $args);
}

/** Chamada canônica: argumentos posicionais e, no fim, um objeto com os opcionais (viram argumentos nomeados). */
function invoke(NextApiClient $api, string $call, array $args): mixed
{
    [$resource, $method] = explode('.', $call);
    $args = expand($args);
    $named = [];
    if ($args !== [] && is_array(end($args)) && !array_is_list(end($args))) {
        $named = array_pop($args);
    }
    if (!method_exists($api->{$resource}, $method)) {
        throw new LogicException("SDK sem {$call}");
    }
    return $api->{$resource}->{$method}(...$args, ...$named);
}

$failures = 0;
$count = 0;
function check(string $name, callable $fn): void
{
    global $failures, $count;
    $count++;
    try {
        $fn();
        echo "ok   {$name}\n";
    } catch (Throwable $e) {
        $failures++;
        echo "FAIL {$name}: " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}

function same(mixed $expected, mixed $actual, string $what = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException("{$what} esperado " . var_export($expected, true) . ', veio ' . var_export($actual, true));
    }
}

function throws(string $class, callable $fn): Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return $e;
        }
        throw new RuntimeException('esperado ' . $class . ', veio ' . get_class($e) . ': ' . $e->getMessage());
    }
    throw new RuntimeException("esperado {$class}, nada foi lançado");
}

check('appInfo é filtrado antes dos cabeçalhos', function () use ($contract) {
    $spec = $contract['headers']['appInfo'];
    $fake = new Fake(static fn () => ok([]));
    $api = new NextApiClient(KEY, appInfo: $spec['input'], transport: $fake, sleep: static function (float $s): void {});
    $api->creditos->consultar();
    $h = $fake->seen[0]['headers'];
    if (!str_ends_with($h['User-Agent'], ' ' . $spec['sanitized']) || !str_ends_with($h['X-NextApi-Client-Info'], '; ' . $spec['sanitized'])
        || !preg_match('#' . $contract['headers']['info'] . '#', $h['X-NextApi-Client-Info'])) {
        throw new RuntimeException("UA {$h['User-Agent']} info {$h['X-NextApi-Client-Info']}");
    }
});

foreach ($contract['cases'] as $c) {
    check('contrato: ' . $c['id'], function () use ($c) {
        $status = $c['status'] ?? 200;
        $fake = new Fake(static fn () => match (true) {
            $status === 204 => [204, [], ''],
            array_key_exists('responseText', $c) => [200, ['content-type' => $c['responseContentType'] ?? 'text/plain'], $c['responseText']],
            default => ok($c['response'], $status),
        });
        $result = invoke(client($fake), $c['call'] ?? $c['id'], $c['args']);
        same(1, count($fake->seen), 'requisições');
        $r = $fake->seen[0];
        $u = parse_url($r['url']);
        same($c['method'], $r['method'], 'método');
        same('https://api.nextapi.com.br', $u['scheme'] . '://' . $u['host'], 'origem');
        same($c['path'], $u['path'], 'caminho');
        parse_str($u['query'] ?? '', $q);
        $expected = $c['query'];
        ksort($q);
        ksort($expected);
        same($expected, $q, 'query');
        same('Bearer ' . KEY, $r['headers']['Authorization'], 'Authorization');
        if (!preg_match('#^nextapi-php/\d+\.\d+\.\d+ php/#', $r['headers']['User-Agent'])) {
            throw new RuntimeException('User-Agent ' . $r['headers']['User-Agent']);
        }
        global $contract;
        foreach (['X-NextApi-Client' => 'client', 'X-NextApi-Client-Info' => 'info'] as $h => $k) {
            if (!preg_match('#' . $contract['headers'][$k] . '#', $r['headers'][$h])) {
                throw new RuntimeException("{$h} {$r['headers'][$h]}");
            }
        }
        foreach ($c['requestHeaders'] ?? [] as $name => $value) {
            same($value, $r['headers'][$name] ?? null, $name);
        }
        if (!isset($c['requestHeaders']['Idempotency-Key'])) {
            same(false, array_key_exists('Idempotency-Key', $r['headers']), 'Idempotency-Key ausente');
        }
        if (array_key_exists('body', $c)) {
            same('application/json', $r['headers']['Content-Type'], 'Content-Type');
            same($c['body'], json_decode($r['body'], true), 'corpo');
        } elseif (isset($c['multipart'])) {
            if (!preg_match('#^multipart/form-data; boundary=(\S+)$#', $r['headers']['Content-Type'] ?? '', $m)) {
                throw new RuntimeException('Content-Type ' . ($r['headers']['Content-Type'] ?? ''));
            }
            $text = (string) $r['body'];
            same(true, str_contains($text, "--{$m[1]}\r\n"), 'boundary');
            same(true, str_contains($text, 'name="arquivo"; filename='), 'parte do arquivo');
            same(true, str_contains($text, $c['multipart']['arquivo']), 'conteúdo do CSV');
            $fields = $c['multipart']['fields'] ?? [];
            foreach ($fields as $name => $value) {
                same(true, str_contains($text, "name=\"{$name}\"\r\n\r\n{$value}\r\n"), "campo {$name}");
            }
            foreach (['referencia', 'permitirParcial', 'toleranceDays'] as $name) {
                if (!array_key_exists($name, $fields)) {
                    same(false, str_contains($text, "name=\"{$name}\""), "campo {$name} a mais");
                }
            }
        } else {
            same(null, $r['body'], 'corpo');
        }
        if (array_key_exists('responseText', $c)) {
            same(true, is_resource($result), 'stream');
            same($c['responseText'], stream_get_contents($result), 'conteúdo baixado');
        } else {
            same($c['response'] ?? null, $result, 'resposta');
        }
    });
}

foreach ($contract['invalid'] as $c) {
    check('entrada inválida não chega à API: ' . $c['reason'], function () use ($c) {
        $fake = new Fake(static fn () => ok([]));
        $e = throws(Exceptions\NextApiValidationException::class, fn () => invoke(client($fake), $c['call'], $c['args']));
        same(0, $e->status, 'status');
        same(0, count($fake->seen), 'requisições');
    });
}

foreach ($contract['valid'] as $c) {
    check('entrada aceita: ' . $c['call'], function () use ($c) {
        $fake = new Fake(static fn () => ok([]));
        invoke(client($fake), $c['call'], $c['args']);
        same($c['path'], parse_url($fake->seen[0]['url'], PHP_URL_PATH));
    });
}

$classes = [
    'authentication' => Exceptions\NextApiAuthenticationException::class,
    'accountSuspended' => Exceptions\NextApiAccountSuspendedException::class,
    'insufficientCredits' => Exceptions\NextApiInsufficientCreditsException::class,
    'paidPlanRequired' => Exceptions\NextApiPaidPlanRequiredException::class,
    'notFound' => Exceptions\NextApiNotFoundException::class,
    'validation' => Exceptions\NextApiValidationException::class,
    'conflict' => Exceptions\NextApiConflictException::class,
    'rateLimit' => Exceptions\NextApiRateLimitException::class,
    'server' => Exceptions\NextApiServerException::class,
];
foreach ($contract['errors'] as $c) {
    check("erro {$c['status']}/{$c['body']['code']} vira {$c['error']}", function () use ($c, $classes) {
        $headers = $c['headers'] ?? ['x-request-id' => 'req-1', 'retry-after' => '0'];
        $fake = new Fake(static fn () => ok($c['body'], $c['status'], $headers));
        $e = throws(Exceptions\NextApiException::class, fn () => client($fake)->cnpj->consultar('11222333000181'));
        same($classes[$c['error']], get_class($e), 'classe');
        same($c['status'], $e->status, 'status');
        same($c['body']['code'], $e->apiCode, 'code');
        same($c['body']['message'], $e->getMessage(), 'message');
        same('req-1', $e->requestId, 'requestId');
        same($c['actionUrl'] ?? null, $e->actionUrl, 'actionUrl');
        if (array_key_exists('retryAfterSeconds', $c)) {
            same((float) $c['retryAfterSeconds'], $e->retryAfter, 'retryAfter');
        }
        if ($c['error'] === 'accountSuspended') {
            same(true, $e instanceof Exceptions\NextApiAuthenticationException, 'é autenticação');
        }
        same(($c['retryable'] ?? false) ? 3 : 1, count($fake->seen), 'tentativas');
    });
}

check('retry: 503 e depois 200', function () {
    $fake = new Fake(static fn (int $n) => $n === 1 ? ok([], 503, ['retry-after' => '0']) : ok(['cnpj' => '1']));
    same(['cnpj' => '1'], client($fake)->cnpj->consultar('11222333000181'));
    same(2, count($fake->seen));
});

check('retry: POST de lote nunca é repetido', function () {
    $fake = new Fake(static fn () => ok(['code' => 1014, 'message' => 'x'], 503));
    throws(Exceptions\NextApiServerException::class, fn () => client($fake)->cnpj->consultarLote(['11222333000181']));
    same(1, count($fake->seen));
});

check('falha de rede é repetida e vira NextApiConnectionException sem a chave', function () {
    $fake = new Fake(static fn () => throw new RuntimeException('connection refused'));
    $e = throws(Exceptions\NextApiConnectionException::class, fn () => client($fake, 1)->creditos->consultar());
    same(2, count($fake->seen));
    same(false, str_contains($e->getMessage(), KEY));
});

check('tempo esgotado vira NextApiConnectionException', function () {
    $fake = new Fake(static fn () => throw new RuntimeException('timeout', Transport::TRANSPORT_TIMEOUT));
    $e = throws(Exceptions\NextApiConnectionException::class, fn () => client($fake, 0, 0.02)->creditos->consultar());
    same(true, str_contains($e->getMessage(), '20 ms'), $e->getMessage());
});

check('redirecionamento vira erro', function () {
    $fake = new Fake(static fn () => [302, ['location' => 'https://evil.example/'], '']);
    throws(Exceptions\NextApiConnectionException::class, fn () => client($fake)->creditos->consultar());
    same(1, count($fake->seen));
});

check('transporte curl não segue redirecionamento', function () {
    $port = random_int(20000, 40000);
    $base = tempnam(sys_get_temp_dir(), 'srv');
    $script = $base . '.php';
    file_put_contents($script, '<?php file_put_contents("' . $script . '.log", $_SERVER["REQUEST_URI"] . "\n", FILE_APPEND); header("Location: /outro", true, 302);');
    $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $script], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    try {
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(50_000);
        }
        $api = new NextApiClient(KEY, baseUrl: "http://localhost:{$port}");
        throws(Exceptions\NextApiConnectionException::class, fn () => $api->creditos->consultar());
        same("/v1/credits\n", (string) file_get_contents($script . '.log'));
    } finally {
        proc_terminate($proc);
        proc_close($proc);
        @unlink($script . '.log');
        @unlink($script);
        @unlink($base);
    }
});

check('a chave não aparece no cliente', function () {
    $api = client(new Fake(static fn () => ok([])));
    foreach ([print_r($api, true), json_encode($api), (function () use ($api) { ob_start(); var_dump($api); return ob_get_clean(); })()] as $dump) {
        same(false, str_contains((string) $dump, KEY), 'dump');
    }
    same('sandbox', $api->environment);
    throws(LogicException::class, fn () => serialize($api));
});

check('baseUrl exige https (exceto localhost)', function () {
    throws(InvalidArgumentException::class, fn () => new NextApiClient(KEY, baseUrl: 'http://api.nextapi.com.br'));
    new NextApiClient(KEY, baseUrl: 'http://localhost:5112');
});

check('sem chave: erro claro; NEXTAPI_KEY é lida do ambiente', function () {
    putenv('NEXTAPI_KEY');
    throws(Exceptions\NextApiAuthenticationException::class, fn () => new NextApiClient());
    putenv('NEXTAPI_KEY=nxa_live_abc');
    same('production', (new NextApiClient())->environment);
    putenv('NEXTAPI_KEY');
});

check('corpo de erro que não é JSON', function () {
    $fake = new Fake(static fn () => [500, [], '<html>Bad Gateway</html>']);
    $e = throws(Exceptions\NextApiServerException::class, fn () => client($fake, 0)->creditos->consultar());
    same('HTTP 500', $e->getMessage());
    same('<html>Bad Gateway</html>', $e->body);
});

check('retry: criação de lote com Idempotency-Key gerada é repetida, com a mesma chave', function () use ($contract) {
    $job = ['id' => $contract['wait']['id'], 'estado' => 'recebido'];
    $fake = new Fake(static fn (int $n) => $n === 1 ? ok(['code' => 1014, 'message' => 'x'], 503, ['retry-after' => '0']) : ok($job, 202));
    same($job, client($fake)->cnpj->criarLote(['11222333000181'], gerarIdempotencyKey: true));
    same(2, count($fake->seen), 'requisições');
    $keys = array_map(static fn ($s) => $s['headers']['Idempotency-Key'] ?? null, $fake->seen);
    same(1, preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', (string) $keys[0]), 'UUID v4 ' . $keys[0]);
    same($keys[0], $keys[1], 'mesma chave');
});

check('retry: criação de lote CSV com Idempotency-Key informada também é repetida', function () {
    $fake = new Fake(static fn (int $n) => $n === 1 ? ok([], 503, ['retry-after' => '0']) : ok(['id' => 'x'], 202));
    client($fake)->cnpj->criarLoteCsv("cnpj\n11222333000181\n", idempotencyKey: 'k-1');
    same(2, count($fake->seen));
    same('k-1', $fake->seen[1]['headers']['Idempotency-Key']);
    same($fake->seen[0]['body'] !== null, true);
});

check('retry: criação de lote sem Idempotency-Key nunca é repetida (cobra)', function () {
    $fake = new Fake(static fn () => ok(['code' => 1014, 'message' => 'x'], 503, ['retry-after' => '0']));
    throws(Exceptions\NextApiServerException::class, fn () => client($fake)->cnpj->criarLote(['11222333000181']));
    same(1, count($fake->seen));
});

check('retry: cancelamento de job nunca é repetido', function () use ($contract) {
    $fake = new Fake(static fn () => ok([], 503, ['retry-after' => '0']));
    throws(Exceptions\NextApiServerException::class, fn () => client($fake)->jobs->cancelar($contract['wait']['id']));
    same(1, count($fake->seen));
});

check('Retry-After acima de 60 s não é esperado: o erro sobe com o tempo real', function () {
    $slept = [];
    $fake = new Fake(static fn () => ok(['code' => 1003, 'message' => 'x'], 429, ['retry-after' => '120']));
    $api = new NextApiClient(KEY, transport: $fake, sleep: static function (float $s) use (&$slept): void { $slept[] = $s; });
    $e = throws(Exceptions\NextApiRateLimitException::class, fn () => $api->creditos->consultar());
    same(120.0, $e->retryAfter);
    same(1, count($fake->seen));
    same([], $slept);
});

check('rateLimit: cliente guarda o da última resposta; o erro traz o seu', function () use ($contract) {
    $rl = $contract['rateLimit'];
    $fake = new Fake(static fn (int $n) => match ($n) {
        1 => ok([], 200, $rl['headers']),
        2 => ok([], 200, $rl['productionHeaders']),
        default => ok(['code' => 1000, 'message' => 'x'], 404, $rl['headers']),
    });
    $api = client($fake);
    same(null, $api->rateLimit());
    $api->creditos->consultar();
    same($rl['expected'], $api->rateLimit()?->toArray(), 'sandbox');
    $api->creditos->consultar();
    same($rl['productionExpected'], $api->rateLimit()?->toArray(), 'produção');
    $e = throws(Exceptions\NextApiNotFoundException::class, fn () => $api->creditos->consultar());
    same($rl['expected'], $e->rateLimit?->toArray(), 'erro');
    same($rl['expected'], $api->rateLimit()?->toArray(), 'cliente depois do erro');
});

check('rateLimit: sem X-RateLimit-Limit, nada; valor inválido é ignorado', function () {
    same(null, Sharpfy\NextApi\RateLimitInfo::fromHeaders(['x-ratelimit-remaining' => '3']));
    $info = Sharpfy\NextApi\RateLimitInfo::fromHeaders(['X-RATELIMIT-LIMIT' => '10', 'x-ratelimit-remaining' => '-1', 'x-ratelimit-reset' => '1.5']);
    same(['limit' => 10, 'remaining' => 0, 'reset' => 0, 'limitDay' => null, 'remainingDay' => null], $info?->toArray());
});

check('jobs.iterarItens segue o cursor', function () use ($contract) {
    $pg = $contract['pagination'];
    $fake = new Fake(static fn (int $n) => ok($pg['pages'][$n - 1]['response']));
    [, $method] = explode('.', $pg['call']);
    [$id, $opts] = $pg['args'];
    $positions = [];
    foreach (client($fake)->jobs->{$method}($id, ...$opts) as $item) {
        $positions[] = $item['posicao'];
    }
    same($pg['positions'], $positions, 'posições');
    same(count($pg['pages']), count($fake->seen), 'páginas');
    foreach ($pg['pages'] as $i => $page) {
        parse_str((string) parse_url($fake->seen[$i]['url'], PHP_URL_QUERY), $q);
        $expected = $page['query'];
        ksort($q);
        ksort($expected);
        same($expected, $q, "query da página " . ($i + 1));
    }
});

check('jobs.iterarItens valida o id na chamada', function () {
    $fake = new Fake(static fn () => ok([]));
    throws(Exceptions\NextApiValidationException::class, fn () => client($fake)->jobs->iterarItens('123'));
    same(0, count($fake->seen));
});

check('jobs.aguardar segue os estados até um final (pausado não é final)', function () use ($contract) {
    $w = $contract['wait'];
    $fake = new Fake(static fn (int $n) => ok(['id' => $w['id'], 'estado' => $w['sequence'][min($n, count($w['sequence'])) - 1]]));
    $estados = [];
    $job = client($fake)->jobs->aguardar($w['id'], intervalo: 0.001, aoAtualizar: function (array $j) use (&$estados) { $estados[] = $j['estado']; });
    same($w['sequence'], $estados);
    same(end($w['sequence']), $job['estado']);
    same(true, in_array($job['estado'], $w['final'], true));
    same($w['final'], Jobs::ESTADOS_FINAIS);
    same(count($w['sequence']), count($fake->seen));
});

check('jobs.aguardar: tempo-limite vira NextApiTimeoutException', function () use ($contract) {
    $w = $contract['wait'];
    $fake = new Fake(static fn () => ok(['id' => $w['id'], 'estado' => 'processando']));
    $api = new NextApiClient(KEY, transport: $fake, sleep: static function (float $s): void { usleep((int) ($s * 1_000_000)); });
    $e = throws(Exceptions\NextApiTimeoutException::class, fn () => $api->jobs->aguardar($w['id'], intervalo: 0.001, timeout: 0.05));
    same(0, $e->status);
    same(true, str_contains($e->getMessage(), $w['id']) && str_contains($e->getMessage(), 'processando'), $e->getMessage());
});

check('jobs.aguardar: aoAtualizar devolvendo false interrompe a espera', function () use ($contract) {
    $fake = new Fake(static fn () => ok(['estado' => 'processando']));
    $job = client($fake)->jobs->aguardar($contract['wait']['id'], intervalo: 0.001, aoAtualizar: fn () => false);
    same('processando', $job['estado']);
    same(1, count($fake->seen));
});

foreach ($contract['webhooks']['vectors'] as $v) {
    check("webhook: {$v['id']}", function () use ($v, $contract) {
        $wh = $contract['webhooks'];
        same(Webhooks::SIGNATURE_HEADER, $wh['header']);
        $tol = $v['tolerance'] ?? 300;
        same($v['valid'], Webhooks::verificarAssinatura($wh['body'], $v['header'], $wh['secret'], $tol, $v['now']), 'segredo único');
        same($v['valid'], Webhooks::verificarAssinatura($wh['body'], $v['header'], ['outro', $wh['secret']], $tol, $v['now']), 'lista de segredos');
    });
}

/** Transporte com streaming de mentira: entrega o corpo em pedaços de 7 bytes, ou falha conforme o roteiro. */
final class StreamFake implements StreamingTransport
{
    public int $calls = 0;

    /** @param list<array{0: int, 1: string, 2?: int}> $script status, corpo e, opcional, bytes entregues antes de cair */
    public function __construct(private array $script)
    {
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array
    {
        throw new LogicException('send não deveria ser usado no download');
    }

    public function download(string $method, string $url, array $headers, float $timeout, callable $onChunk): array
    {
        $step = $this->script[min($this->calls++, count($this->script) - 1)];
        [$status, $body] = $step;
        if ($status === 0) {
            throw new RuntimeException('connection reset');
        }
        if ($status < 200 || $status >= 300) {
            return [$status, ['retry-after' => '0'], $body];
        }
        $limit = $step[2] ?? strlen($body);
        foreach (str_split(substr($body, 0, $limit), 7) as $chunk) {
            $onChunk($chunk);
        }
        if ($limit < strlen($body)) {
            throw new RuntimeException('connection reset');
        }
        return [$status, [], ''];
    }
}

check('download em streaming: pedaços, destino em caminho e em recurso', function () use ($contract) {
    $id = $contract['wait']['id'];
    $text = str_repeat("linha;ok\n", 50);
    $api = client(new StreamFake([[200, $text]]));
    same($text, stream_get_contents($api->jobs->baixarResultado($id)), 'php://temp');
    $file = tempnam(sys_get_temp_dir(), 'res');
    try {
        same(strlen($text), $api->jobs->baixarResultado($id, formato: 'csv', destino: $file), 'bytes');
        same($text, file_get_contents($file), 'arquivo');
    } finally {
        @unlink($file);
    }
    $mem = fopen('php://memory', 'w+b');
    fwrite($mem, 'ANTES:');
    same(strlen($text), $api->jobs->baixarResultado($id, destino: $mem));
    rewind($mem);
    same('ANTES:' . $text, stream_get_contents($mem), 'recurso');
});

check('download: erro HTTP vira exceção tipada sem criar o arquivo; repete antes do corpo, não depois', function () use ($contract) {
    $id = $contract['wait']['id'];
    $file = sys_get_temp_dir() . '/nextapi-nao-existe-' . getmypid() . '.csv';
    $fake = new StreamFake([[410, '{"code":1035,"message":"expirou"}']]);
    $e = throws(Exceptions\NextApiNotFoundException::class, fn () => client($fake)->jobs->baixarResultado($id, destino: $file));
    same(1035, $e->apiCode);
    same(false, file_exists($file), 'arquivo');
    same(1, $fake->calls);

    $fake = new StreamFake([[503, ''], [0, ''], [200, 'abc']]);
    same('abc', stream_get_contents(client($fake)->jobs->baixarResultado($id)));
    same(3, $fake->calls);

    $fake = new StreamFake([[200, str_repeat('x', 30), 10], [200, 'nunca']]);
    $e = throws(Exceptions\NextApiConnectionException::class, fn () => client($fake)->jobs->baixarResultado($id, destino: $file));
    same(1, $fake->calls, 'sem nova tentativa depois de gravar');
    same(true, str_contains($e->getMessage(), 'interrompido'), $e->getMessage());
    same(false, file_exists($file), 'arquivo pela metade removido');
});

check('transporte curl: download em streaming e erro HTTP', function () {
    $port = random_int(20000, 40000);
    $base = tempnam(sys_get_temp_dir(), 'srv');
    $script = $base . '.php';
    file_put_contents($script, '<?php if (str_contains($_SERVER["REQUEST_URI"], "/x/resultado")) {'
        . ' header("Content-Type: text/csv"); header("X-RateLimit-Limit: 60"); header("X-RateLimit-Remaining: 7");'
        . ' for ($i = 0; $i < 2000; $i++) { echo "linha {$i};ok\n"; flush(); } }'
        . ' else { http_response_code(404); header("Content-Type: application/json"); echo json_encode(["code" => 1000, "message" => "Job não encontrado."]); }');
    $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $script], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    try {
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(50_000);
        }
        $api = new NextApiClient(KEY, baseUrl: "http://localhost:{$port}", maxRetries: 0);
        $chunks = 0;
        $api->download('/v1/jobs/x/resultado', function (string $c) use (&$chunks, &$all) { $chunks++; $all .= $c; });
        $expected = '';
        for ($i = 0; $i < 2000; $i++) {
            $expected .= "linha {$i};ok\n";
        }
        same($expected, $all, 'corpo');
        same(7, $api->rateLimit()?->remaining, 'rateLimit');
        $e = throws(Exceptions\NextApiNotFoundException::class, fn () => $api->jobs->baixarResultado('3f2b8c1e-5d4a-4e6b-9c7d-0a1b2c3d4e5f'));
        same('Job não encontrado.', $e->getMessage());
    } finally {
        proc_terminate($proc);
        proc_close($proc);
        @unlink($script);
        @unlink($base);
    }
});

check('transporte curl: no download, o tempo-limite vale até os cabeçalhos', function () {
    $port = random_int(20000, 40000);
    $base = tempnam(sys_get_temp_dir(), 'srv');
    $script = $base . '.php';
    file_put_contents($script, '<?php if (str_contains($_SERVER["REQUEST_URI"], "/lento")) { usleep(2_500_000); echo "tarde"; }'
        . ' else { echo "inicio;"; flush(); usleep(1_500_000); echo "fim"; }');
    $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $script], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    try {
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(50_000);
        }
        $api = new NextApiClient(KEY, baseUrl: "http://localhost:{$port}", timeout: 0.5, maxRetries: 0);
        $all = '';
        $api->download('/corpo-lento', function (string $c) use (&$all) { $all .= $c; });
        same('inicio;fim', $all, 'corpo que passa do tempo-limite depois dos cabeçalhos');
        $e = throws(Exceptions\NextApiConnectionException::class, fn () => $api->download('/lento', fn () => null));
        same(true, str_contains($e->getMessage(), '500 ms'), $e->getMessage());
    } finally {
        proc_terminate($proc);
        proc_close($proc);
        @unlink($script);
        @unlink($base);
    }
});

check('download com transporte sem streaming: lê inteiro e grava', function () use ($contract) {
    $fake = new Fake(static fn () => [200, [], "a\nb\n"]);
    same("a\nb\n", stream_get_contents(client($fake)->jobs->baixarResultado($contract['wait']['id'])));
    same('*/*', $fake->seen[0]['headers']['Accept']);
});

check('novaIdempotencyKey gera UUID v4', function () {
    $a = NextApiClient::novaIdempotencyKey();
    same(1, preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $a), $a);
    same(false, $a === NextApiClient::novaIdempotencyKey());
});

check('Idempotency-Key com quebra de linha é recusada antes da requisição', function () {
    $fake = new Fake(static fn () => ok([]));
    throws(Exceptions\NextApiValidationException::class, fn () => client($fake)->cnpj->criarLote(['1'], idempotencyKey: "a\r\nX-Evil: 1"));
    same(0, count($fake->seen));
});

check('CNPJ alfanumérico', fn () => same('12ABC34501DE35', Input::cnpj('12.abc.345/01de-35')));

// ---- Fumaça contra a API publicada (sdks/smoke.sh): só roda com NEXTAPI_SMOKE_KEY. ----
$smokeKey = (string) getenv('NEXTAPI_SMOKE_KEY');
if ($smokeKey !== '') {
    $env = getenv('NEXTAPI_SMOKE_ENV') ?: 'production';
    $steps = json_decode((string) file_get_contents($contractDir . '/smoke.json'), true)['steps'];
    foreach ($steps as $step) {
        if (isset($step['env']) && $step['env'] !== $env) {
            continue;
        }
        check("smoke {$env}: {$step['id']}", function () use ($step, $smokeKey, $env, $classes) {
            $key = !empty($step['badKey']) ? substr($smokeKey, 0, 9) . 'chave-invalida' : $smokeKey;
            $api = new NextApiClient($key, maxRetries: 4);
            $got = 'ok';
            $detail = '';
            try {
                invoke($api, $step['call'], $step['args']);
            } catch (Exceptions\NextApiConnectionException $e) {
                $got = 'connection';
                $detail = " ({$e->getMessage()})";
            } catch (Exceptions\NextApiException $e) {
                $got = array_search(get_class($e), $classes, true) ?: 'other';
                $detail = " ({$e->status}/{$e->apiCode} {$e->getMessage()} req={$e->requestId})";
            }
            echo "SMOKE php {$env} {$step['id']}: {$got}{$detail}\n";
            if (!in_array($got, $step['expect'], true)) {
                throw new RuntimeException("veio {$got}, esperado " . implode('|', $step['expect']));
            }
        });
    }
}

echo "\n{$count} testes, {$failures} falhas\n";
exit($failures === 0 ? 0 : 1);
