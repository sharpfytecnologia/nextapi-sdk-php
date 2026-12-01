<?php

declare(strict_types=1);

namespace Sharpfy\NextApi;

/**
 * Verificação da assinatura dos webhooks da NextAPI (monitoramento e lotes assíncronos `job.*`).
 *
 * Cabeçalho `X-Nextapi-Signature: t=<unix>,v1=<hex>[,v1=<hex>]`: HMAC-SHA256 do segredo do endereço sobre
 * `t + "." + corpo`, com os bytes exatos recebidos. Na rotação do segredo vêm duas assinaturas; vale qualquer uma.
 */
final class Webhooks
{
    /** Nome do cabeçalho com a assinatura. */
    public const SIGNATURE_HEADER = 'X-Nextapi-Signature';

    /**
     * Confere a assinatura de um aviso de webhook. Devolve false (sem lançar) para assinatura errada, vencida ou
     * cabeçalho malformado. Passe o corpo **cru** (`file_get_contents('php://input')`), antes de interpretar o JSON:
     * qualquer byte a mais muda a assinatura.
     *
     * @param string $corpo corpo da requisição, exatamente como chegou.
     * @param string|null $cabecalho valor de X-Nextapi-Signature (`$_SERVER['HTTP_X_NEXTAPI_SIGNATURE']`).
     * @param string|string[] $segredo segredo do endereço (ou vários, durante a sua própria troca de segredo).
     * @param int $toleranciaSegundos diferença máxima entre `t` e agora; padrão 300 (5 minutos), contra reenvio.
     * @param int|\DateTimeInterface|null $agora "agora" em segundos Unix (para testes); padrão: o relógio do sistema.
     */
    public static function verificarAssinatura(
        string $corpo,
        ?string $cabecalho,
        #[\SensitiveParameter] string|array $segredo,
        int $toleranciaSegundos = 300,
        int|\DateTimeInterface|null $agora = null,
    ): bool {
        if ($cabecalho === null || $cabecalho === '') {
            return false;
        }
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $cabecalho) as $part) {
            $eq = strpos($part, '=');
            if ($eq === false || $eq === 0) {
                continue;
            }
            $key = trim(substr($part, 0, $eq));
            $value = trim(substr($part, $eq + 1));
            if ($key === 't' && preg_match('/^[0-9]{1,18}$/D', $value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && preg_match('/^[0-9a-fA-F]{64}$/D', $value)) {
                $signatures[] = strtolower($value);
            }
        }
        if ($timestamp === null || $signatures === []) {
            return false;
        }

        $now = match (true) {
            $agora === null => time(),
            $agora instanceof \DateTimeInterface => $agora->getTimestamp(),
            default => $agora,
        };
        if (abs($now - $timestamp) > $toleranciaSegundos) {
            return false;
        }

        $payload = $timestamp . '.' . $corpo;
        foreach (is_array($segredo) ? $segredo : [$segredo] as $secret) {
            if (!is_string($secret) || $secret === '') {
                continue;
            }
            $expected = hash_hmac('sha256', $payload, $secret);
            foreach ($signatures as $signature) {
                if (hash_equals($expected, $signature)) {
                    return true;
                }
            }
        }
        return false;
    }
}
