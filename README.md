# NextAPI para PHP (`sharpfy/nextapi`)

SDK oficial da [NextAPI](https://nextapi.com.br) para PHP 8.2+: CNPJ (inclusive alfanumérico), Simples Nacional, inscrições estaduais, conformidade, sócios, CEP com busca geográfica, pesquisa de empresas, localidades, mercado, créditos, monitoramento e lotes assíncronos de até 10.000 CNPJs. Sem dependências além das extensões `curl` e `json`. As respostas são arrays associativos.

## Requisitos

- PHP 8.2 ou mais recente (testado no 8.2 e no 8.5), com as extensões `curl` e `json`
- Uma chave de API (veja abaixo)

## Instalação

```bash
composer require sharpfy/nextapi
```

Sem Composer: `require 'caminho/para/nextapi-sdk-php/src/autoload.php';`

## Chave de API

Crie a sua em [app.nextapi.com.br](https://app.nextapi.com.br). São dois tipos:

| Prefixo | Ambiente | Custo |
|---|---|---|
| `nxa_test_…` | Sandbox: dados de um subconjunto real, limites próprios e CNPJs de teste que provocam cada erro | Nenhum: nada é debitado |
| `nxa_live_…` | Produção | Créditos do seu plano |

O ambiente sai do prefixo da chave; o endereço da API é o mesmo. Guarde a chave na variável de ambiente
`NEXTAPI_KEY`, que o cliente lê quando você não passa a chave. **Nunca** a coloque no código, no repositório ou num
front-end: quem tem a chave consome os seus créditos.

## Início rápido

```php
use Sharpfy\NextApi\NextApiClient;

$nextapi = new NextApiClient(); // lê NEXTAPI_KEY

$empresa = $nextapi->cnpj->consultar('11.222.333/0001-81');
echo $empresa['razaoSocial'], ' — ', $empresa['situacaoCadastral'], PHP_EOL;
```

## Configuração

```php
use Sharpfy\NextApi\NextApiClient;

$nextapi = new NextApiClient(
    apiKey: getenv('NEXTAPI_KEY'),          // padrão: NEXTAPI_KEY
    baseUrl: 'https://api.nextapi.com.br',  // só https (http apenas para localhost)
    timeout: 15.0,                          // segundos, por tentativa; padrão 30
    maxRetries: 3,                          // padrão 2; 0 desliga
    appInfo: 'minha-app/1.4.0',             // identifica a sua aplicação
);
```

| Parâmetro | Padrão | Efeito |
|---|---|---|
| `apiKey` | `NEXTAPI_KEY` | Chave de API; o prefixo define o ambiente (`$nextapi->environment`) |
| `baseUrl` | `https://api.nextapi.com.br` | Endereço da API |
| `timeout` | 30.0 | Tempo limite de cada tentativa, em segundos |
| `maxRetries` | 2 | Novas tentativas em falha transitória, só em GET (e na criação de lote assíncrono com Idempotency-Key) |
| `appInfo` | — | Nome e versão da sua aplicação, nos cabeçalhos |
| `transport` | `CurlTransport` | Transporte HTTP próprio (proxy, testes); implemente também `StreamingTransport` para o download do resultado dos lotes não passar pela memória |

### Laravel

<!-- readme-check: ignorar (depende do framework) -->
```php
// app/Providers/AppServiceProvider.php
public function register(): void
{
    $this->app->singleton(NextApiClient::class, fn () => new NextApiClient(
        apiKey: config('services.nextapi.key'),
        appInfo: 'loja/3.1',
    ));
}

// config/services.php
'nextapi' => ['key' => env('NEXTAPI_KEY')],
```

Depois, injete `NextApiClient` no controller.

## Exemplos

### CNPJ

```php
// Cadastro (1 crédito). toleranceDays: idade máxima aceita do dado em cache (0 a 45); 0 força tempo real.
$empresa = $nextapi->cnpj->consultar('11222333000181', toleranceDays: 30);
$aoVivo = $nextapi->cnpj->consultarAoVivo('11222333000181'); // tempo real; exige plano que permita

$simples = $nextapi->cnpj->obterSimples('11222333000181');
$ies = $nextapi->cnpj->obterInscricoesEstaduais('11222333000181');
$conformidade = $nextapi->cnpj->obterConformidade('11222333000181'); // sanções e dívida ativa
$alfanumerico = $nextapi->cnpj->consultar('12.ABC.345/01DE-35');
```

### Lotes síncronos (até 100 CNPJs)

```php
$lote = $nextapi->cnpj->consultarLote(['11222333000181', '45997418000153']); // 1 crédito por CNPJ encontrado
$simplesLote = $nextapi->cnpj->obterSimplesLote(['11222333000181']);

// Mais de 100: divida em blocos. Lote nunca é repetido sozinho; decida você numa falha.
foreach (array_chunk($todos, 100) as $bloco) {
    array_push($resultados, ...$nextapi->cnpj->consultarLote($bloco));
}
```

### Sócios e grupo econômico

```php
$rel = $nextapi->cnpj->obterRelacionamentos('11222333000181', page: 1, pageSize: 50);
foreach ($rel['socios'] ?? [] as $socio) {
    // hashSocio só é estável quando vinculoVerificavel é true: não guarde os provisórios.
    $empresas = $nextapi->socios->listarEmpresas($socio['hashSocio']);
}
```

### CEP

```php
$cep = $nextapi->ceps->consultar('01001-000');
$porRua = $nextapi->ceps->buscar(uf: 'SP', nomeMunicipio: 'São Paulo', logradouro: 'Paulista');
$raio = $nextapi->ceps->buscarProximos(-23.5505, -46.6333, raioMetro: 500);
$vizinhos = $nextapi->ceps->buscarProximosDoCep('01001000', raioMetro: 1000, pageSize: 100);
```

### Pesquisa de empresas, com paginação

```php
for ($page = 1; ; $page++) {
    $pagina = $nextapi->empresas->pesquisar(
        uf: 'SP',
        cnaes: '1091101',                    // vários: separados por vírgula
        dataAberturaInicio: new DateTimeImmutable('2024-01-01'),
        page: $page,
        pageSize: 100,
    );
    foreach ($pagina['items'] as $e) {
        echo $e['cnpj'], ' ', $e['razaoSocial'], PHP_EOL;
    }
    if ($page * $pagina['pageSize'] >= $pagina['total']) {
        break;
    }
}
```

### Localidades, mercado e créditos

```php
$estados = $nextapi->estados->listar();
$municipios = $nextapi->municipios->listar(uf: 'MG', pageSize: 100);
$bh = $nextapi->municipios->obterPorId(3106200);
$cnaes = $nextapi->cnaes->listar(page: 1, pageSize: 50);

$mercado = $nextapi->mercado->obterCnae('1091101', uf: 'SP', meses: 12);
$creditos = $nextapi->creditos->consultar();
echo "restam {$creditos['totalRemainingCredits']} créditos", PHP_EOL;
```

### Monitoramento de empresas

Cada CNPJ na carteira custa 2 créditos por mês, debitados na inclusão e a cada renovação da janela de créditos. Sem saldo para todos, ou acima de 10 CNPJs no plano gratuito, a inclusão é recusada e nada entra. A chave de teste (`nxa_test_`) não debita e informa quanto custaria. A inclusão nunca é repetida sozinha.

```php
// Inclui na carteira (até 100 por chamada) e recebe o resultado CNPJ a CNPJ.
$inclusao = $nextapi->monitoramentos->incluir(['11222333000181', '45997418000153'], canais: ['email']);
$carteira = $nextapi->monitoramentos->listar(page: 1, pageSize: 100);
$nextapi->monitoramentos->remover('45997418000153');

// Polling: guarde o cursor e continue de onde parou. Entrega pelo menos uma vez: deduplique pelo id.
$cursor = null;
while (true) {
    $pagina = $nextapi->monitoramentos->listarEventos(cursor: $cursor);
    foreach ($pagina['items'] ?? [] as $evento) {
        echo $evento['tipo'], ' ', $evento['cnpj'], PHP_EOL;
    }
    $cursor = $pagina['proximoCursor'] ?? $cursor;
    if (!($pagina['temMais'] ?? false)) {
        break;
    }
}
```

### Lotes assíncronos (até 10.000 CNPJs)

Para listas grandes, o lote assíncrono responde na hora com um job e processa em segundo plano. Na base local
(`criarLote`) são até 10.000 CNPJs, a 1 crédito por CNPJ encontrado; em tempo real (`criarLoteTempoReal`), até 500,
ao preço da consulta em tempo real. Não encontrado, inválido e erro não custam. CNPJ inválido na lista vira item
`invalido`, sem derrubar o job. Planos pagos; no sandbox, até 100 CNPJs e sem custo.

```php
// Por lista. Com Idempotency-Key, repetir a criação devolve o mesmo job (e o SDK pode repeti-la sozinho numa falha).
$job = $nextapi->cnpj->criarLote($todos, referencia: 'pedido-42', gerarIdempotencyKey: true);

// Por CSV de uma coluna (até 5 MB), em tempo real, aceitando dado local de até 7 dias.
// O arquivo pode ser o conteúdo (string), um stream aberto ou o caminho, como SplFileInfo.
$jobRt = $nextapi->cnpj->criarLoteTempoRealCsv(new SplFileInfo('cnpjs.csv'), toleranceDays: 7, permitirParcial: true);

// Espera o fim consultando o job, com intervalo crescente (o recomendado em produção é o webhook job.*).
$fim = $nextapi->jobs->aguardar(
    $job['id'],
    timeout: 600.0, // segundos
    aoAtualizar: function (array $j): void {
        echo $j['estado'], ' ', $j['itens']['processados'] ?? 0, '/', $j['itens']['total'] ?? '?', PHP_EOL;
    },
);
echo $fim['estado'], ' ', $fim['custoRealizado'] ?? 0, ' créditos', PHP_EOL; // concluido, concluido_parcial, falhou ou cancelado

// Itens página a página (um Generator), sem montar tudo em memória.
foreach ($nextapi->jobs->iterarItens($job['id'], situacao: 'ok') as $item) {
    echo $item['cnpj'], PHP_EOL;
}

// Ou o arquivo inteiro (jsonl ou csv), em streaming direto para o disco. Devolve os bytes gravados.
$bytes = $nextapi->jobs->baixarResultado($job['id'], formato: 'csv', destino: 'resultado.csv');

$recentes = $nextapi->jobs->listar(estado: 'processando');
$nextapi->jobs->cancelar($job['id']); // o que já rodou continua cobrado e disponível
```

Estados do job: `recebido`, `processando`, `pausado_saldo` (o saldo acabou; retoma sozinho quando houver crédito, por
até 7 dias), `pausado_bloqueio`, e os finais `concluido`, `concluido_parcial`, `falhou` e `cancelado`
(`Sharpfy\NextApi\Resources\Jobs::ESTADOS_FINAIS`). O resultado fica disponível por 7 dias depois do fim; depois disso
`iterarItens` e `baixarResultado` dão `NextApiNotFoundException` (410, código 1035) e `jobs->obter` continua trazendo
o resumo.

`baixarResultado` grava num caminho (o arquivo só é criado quando a resposta dá certo, e é apagado se o download cair
no meio) ou num recurso de stream aberto para escrita (`destino: $stream`). Sem `destino`, devolve um stream
`php://temp` já no começo (em memória até 2 MB, depois em arquivo temporário). Para `aguardar` parar antes, faça o
`aoAtualizar` devolver `false`: ele devolve o job daquele momento.

### Webhooks

Configure um endereço no portal para receber os avisos do monitoramento e dos lotes (`job.concluido`,
`job.concluido_parcial`, `job.pausado`, `job.falhou`, `job.cancelado`). Cada aviso vem assinado no cabeçalho
`X-Nextapi-Signature` (`Webhooks::SIGNATURE_HEADER`); confira antes de confiar no conteúdo, com o corpo **cru**, como
chegou:

```php
use Sharpfy\NextApi\Webhooks;

function receberAviso(string $corpoCru, ?string $assinatura): int
{
    $valido = Webhooks::verificarAssinatura($corpoCru, $assinatura, (string) getenv('NEXTAPI_WEBHOOK_SECRET'));
    if (!$valido) {
        return 400;
    }
    $aviso = json_decode($corpoCru, true);
    echo $aviso['tipo'], PHP_EOL; // ex.: job.concluido
    return 200;
}

// No endpoint: http_response_code(receberAviso(file_get_contents('php://input'), $_SERVER['HTTP_X_NEXTAPI_SIGNATURE'] ?? null));
```

A assinatura vale por 5 minutos (`toleranciaSegundos` muda isso). Na troca de segredo, a NextAPI assina com o novo e o
anterior, e qualquer um serve; durante a sua própria troca, passe os dois segredos num array. Os avisos podem chegar
repetidos: deduplique pelo id do evento.

## Limites de requisição

Cada plano tem um limite de chamadas por minuto (janela móvel de 60 s); o sandbox tem também um teto diário. Toda
resposta traz os cabeçalhos `X-RateLimit-*`, e o cliente guarda os da última resposta em `$nextapi->rateLimit()`
(as exceções trazem os seus em `$e->rateLimit`):

```php
$nextapi->creditos->consultar();
$limite = $nextapi->rateLimit(); // RateLimitInfo, ou null se a API não informou
if ($limite !== null && $limite->remaining === 0) {
    sleep($limite->reset); // segundos até abrir a próxima vaga
}
echo $limite?->limit, ' ', $limite?->remaining, ' ', $limite?->limitDay, ' ', $limite?->remainingDay, PHP_EOL; // os dois últimos, só no sandbox
```

Num 429, o SDK espera o `Retry-After` e repete a leitura sozinho, desde que a espera caiba em 60 s. O limite diário do
sandbox (código 1015) só volta à meia-noite de Brasília: esse não é repetido, e a exceção sobe com o tempo de espera em
`retryAfter` (segundos).

## Erros

Toda falha vira uma exceção do SDK; a classe diz o que fazer, e o código detalha.

| Classe | Quando | Status / código | O que fazer |
|---|---|---|---|
| `NextApiAuthenticationException` | Chave ausente, inválida ou revogada; sandbox desligado | 401 / 1002, 400 / 1001, 1016 | Confira a chave e o ambiente |
| `NextApiAccountSuspendedException` | Conta suspensa: assinatura em atraso, ou plano suspenso pelo suporte. Subclasse de `NextApiAuthenticationException` | 403 / 1026, 1027 | Regularize em `actionUrl` |
| `NextApiInsufficientCreditsException` | Créditos acabaram, ou o saldo não cobre o mês dos CNPJs monitorados ou a estimativa do lote | 405 / 1004; 400 / 1006; 402 / 1024, 1031 | Compre créditos em `actionUrl`, ou use `permitirParcial` no lote |
| `NextApiPaidPlanRequiredException` | Recurso exige plano pago, ou passou de 10 CNPJs monitorados no plano gratuito | 405 / 1012; 400 / 1005; 402 / 1025 | Mude de plano |
| `NextApiNotFoundException` | CNPJ, CEP, município ou job não existe; resultado do job expirado | 404 / 1000; 410 / 1035 | Trate como resultado, não como falha |
| `NextApiValidationException` | Entrada recusada pela API ou pelo SDK | 400 / 1007, 1028, 1033; 413 / 1029, 1030; ou status 0 | Corrija a entrada; não repita |
| `NextApiConflictException` | Jobs demais em andamento, job já terminado, Idempotency-Key reutilizada com outro corpo | 409 / 1032, 1034, 1036 | Espere um job terminar ou use outra chave |
| `NextApiRateLimitException` | Limite por minuto, ou o diário do sandbox | 429 / 1003, 1015 | O 1003 já foi repetido; diminua o ritmo. O 1015 volta à meia-noite |
| `NextApiServerException` | Falha da API ou do provedor externo | 5xx / 1014, 9999 | 503 é repetido sozinho; persistindo, fale com o suporte |
| `NextApiConnectionException` | Rede, tempo esgotado ou redirecionamento | status 0 | Verifique a conexão; GETs já foram repetidos |
| `NextApiTimeoutException` | `jobs->aguardar` passou do tempo-limite (o job continua rodando) | status 0 | Aguarde mais ou use o webhook |

Todas trazem o status HTTP, o código da API (constantes em `Sharpfy\NextApi\ErrorCodes`), a mensagem, o corpo da
resposta, o **request id**, os limites da resposta (`rateLimit`) e, quando o problema se resolve no portal (créditos,
plano, pagamento em atraso), o link em `actionUrl`. Ao falar com o suporte, mande o request id: ele localiza a
requisição nos nossos logs.

```php
use Sharpfy\NextApi\Exceptions\{NextApiException, NextApiNotFoundException, NextApiAccountSuspendedException,
    NextApiInsufficientCreditsException, NextApiRateLimitException};

try {
    $empresa = $nextapi->cnpj->consultar($cnpj);
} catch (NextApiNotFoundException) {
    $empresa = null;
} catch (NextApiAccountSuspendedException $e) {
    $log->warning("conta suspensa: regularize em {$e->actionUrl}");
} catch (NextApiInsufficientCreditsException $e) {
    $log->warning("sem créditos: {$e->actionUrl} ({$e->requestId})");
} catch (NextApiRateLimitException $e) {
    usleep((int) (($e->retryAfter ?? 5) * 1_000_000));
} catch (NextApiException $e) { // qualquer outra falha do SDK
    $log->error("NextAPI {$e->status}/{$e->apiCode} {$e->getMessage()} req={$e->requestId}");
}
```

As exceções trazem `status`, `apiCode`, `body`, `requestId`, `retryAfter` (segundos), `actionUrl` e `rateLimit`.

## Comportamento

**Novas tentativas.** Só leituras (`GET`) e a criação de lote assíncrono **com Idempotency-Key** são repetidas, e só
em falha transitória: `429`, `502`, `503`, `504` e erro de rede. Toda tentativa leva a mesma Idempotency-Key. O
cliente respeita o `Retry-After` da resposta, se couber em 60 s; acima disso (o limite diário do sandbox) a exceção
sobe na hora. Sem `Retry-After`, espera de 0,5 s a 8 s, com crescimento exponencial e variação aleatória. Os lotes
síncronos, o monitoramento, o cancelamento de job e a criação de lote sem Idempotency-Key **nunca** são repetidos
sozinhos, porque cobram ou mudam estado: numa falha, decida você se repete. O padrão é 2 novas tentativas;
`maxRetries: 0` desliga.

**Tempo limite.** `timeout` por tentativa (padrão 30 s). Com novas tentativas, o tempo total pode passar disso. No
`jobs->baixarResultado`, vale até a resposta começar: o arquivo pode levar mais tempo para chegar. O download só é
repetido enquanto nenhum byte foi gravado no destino.

**Validação local.** Entrada que a API recusaria com certeza nem sai do processo: vira
`NextApiValidationException` (status 0) antes da requisição. É o caso de CNPJ com tamanho ou dígitos verificadores errados,
lote vazio ou acima de 100 (10.000 no assíncrono), id de job que não é UUID, CEP sem 8 dígitos, raio menor ou igual a zero e latitude ou longitude fora da faixa.
CNPJ e CEP aceitam pontuação (`11.222.333/0001-81`, `01001-000`).

**CNPJ alfanumérico.** O formato novo da Receita (IN RFB 2.229/2024, a partir de julho de 2026) é aceito em todos os
métodos de CNPJ: `12.ABC.345/01DE-35` vira `12ABC34501DE35`, com letras em maiúsculas.

**Segurança.** A chave não aparece em logs, mensagens de erro nem na representação do cliente. O cliente não segue
redirecionamento, para a chave nunca ir para outro host, e só aceita `https` no `baseUrl` (`http` apenas para
`localhost`).

**Cabeçalhos enviados.** Além da autorização, cada requisição leva `User-Agent`, `X-NextApi-Client`
(`php/<versão>`) e `X-NextApi-Client-Info` (runtime, sistema e o seu `appInfo`). Servem para o suporte e para
medirmos o uso de cada versão; não carregam dado do seu negócio. O `appInfo` passa por um filtro: só
`A-Za-z0-9._/@+-`, até 64 caracteres.

**Reuso.** Crie um cliente por processo e reutilize (no Laravel, como singleton). O único estado guardado é o
`rateLimit()` da última resposta.

## Sandbox

Com a chave `nxa_test_`, estes CNPJs provocam cada resposta da API, para você testar o tratamento de erro sem
gastar nada:

| CNPJ | Resposta |
|---|---|
| `99999991000125` | 404, não encontrado |
| `99999992000170` | 405 / 1004, sem créditos |
| `99999993000114` | 429 / 1003, limite por minuto |
| `99999994000169` | 503 / 1014, falha do provedor |
| `99999995000103` | sucesso depois de 8 s (consulta lenta) |
| `99999996000158` | 405 / 1012, exige plano pago |
| `99999997000100` | 401 / 1002, chave inválida |

O sandbox tem limite próprio de requisições por minuto e por dia (429 / 1015 quando o diário acaba, até a meia-noite de
Brasília), e os dados vêm de um subconjunto real: um CNPJ ou CEP pode existir em produção e não no sandbox.

## Testes

Os testes não usam rede: conferem cada método contra o contrato da API, em `contract/cases.json` (rota, parâmetros, corpo, respostas e erros).

```bash
docker run --rm -v "$PWD":/src -w /src php:8.2-cli php tests/run_tests.php
```

Com `NEXTAPI_SMOKE_KEY` definida (e `NEXTAPI_SMOKE_ENV=sandbox` ou `production`), roda também a fumaça contra a API
publicada, com os passos de `contract/smoke.json`.

## Suporte e licença

Dúvidas e problemas: abra uma issue neste repositório ou escreva pelo [app.nextapi.com.br](https://app.nextapi.com.br),
com o request id do erro. Licença MIT.
