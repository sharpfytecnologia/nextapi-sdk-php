<?php

declare(strict_types=1);

namespace Sharpfy\NextApi;

/** Transporte padrão sobre ext-curl. Nunca segue redirecionamento (a chave iria junto) e só fala http(s). */
final class CurlTransport implements StreamingTransport
{
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array
    {
        $received = [];
        $ch = $this->open($method, $url, $headers, $timeout);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$received): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $received[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($ch);
        if ($response === false) {
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            throw new \RuntimeException($error, $errno === CURLE_OPERATION_TIMEDOUT ? self::TRANSPORT_TIMEOUT : 0);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return [$status, $received, (string) $response];
    }

    /**
     * Baixa em streaming: o corpo 2xx vai em pedaços para $onChunk, sem ficar em memória. O tempo-limite vale até
     * chegarem os cabeçalhos; depois disso o corpo pode levar o tempo que precisar.
     */
    public function download(string $method, string $url, array $headers, float $timeout, callable $onChunk): array
    {
        $received = [];
        $status = 0;
        $headersDone = false;
        $errorBody = '';
        $callbackError = null;
        $timedOut = false;
        $start = microtime(true);
        $ch = $this->open($method, $url, $headers, $timeout);
        curl_setopt_array($ch, [
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$received, &$status, &$headersDone): int {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                    // Nova linha de status (ex.: depois de um 100 Continue): recomeça os cabeçalhos.
                    $status = (int) $m[1];
                    $received = [];
                } elseif (trim($line) === '') {
                    $headersDone = $status >= 200;
                } else {
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $received[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use (&$status, &$errorBody, &$callbackError, $onChunk): int {
                if ($status >= 200 && $status < 300) {
                    try {
                        $onChunk($data);
                    } catch (\Throwable $e) {
                        $callbackError = $e;
                        return 0; // interrompe a transferência
                    }
                } elseif (strlen($errorBody) < 1_048_576) {
                    $errorBody .= $data;
                }
                return strlen($data);
            },
            // Tempo-limite só até os cabeçalhos: o curl chama esta função periodicamente, mesmo sem dados chegando.
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static function () use (&$headersDone, &$timedOut, $start, $timeout): int {
                if (!$headersDone && microtime(true) - $start > $timeout) {
                    $timedOut = true;
                    return 1;
                }
                return 0;
            },
        ]);
        $ok = curl_exec($ch);
        if ($callbackError !== null) {
            throw $callbackError;
        }
        if ($ok === false) {
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            $timeoutCode = $timedOut || $errno === CURLE_OPERATION_TIMEDOUT ? self::TRANSPORT_TIMEOUT : 0;
            throw new \RuntimeException($timedOut ? 'tempo esgotado esperando a resposta' : $error, $timeoutCode);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return [$status, $received, $status >= 200 && $status < 300 ? '' : $errorBody];
    }

    private function open(string $method, string $url, array $headers, float $timeout): \CurlHandle
    {
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "{$k}: {$v}";
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) (min($timeout, 10) * 1000)),
        ]);
        return $ch;
    }
}
