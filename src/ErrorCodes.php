<?php

declare(strict_types=1);

namespace Sharpfy\NextApi;

/** Códigos de erro devolvidos pela NextAPI no corpo { status, code, message }. */
final class ErrorCodes
{
    public const NOT_FOUND = 1000;
    public const TOKEN_NOT_PROVIDED = 1001;
    public const TOKEN_INVALID = 1002;
    public const TOO_MANY_REQUESTS = 1003;
    /** Sem créditos (405). */
    public const MISSING_CREDITS = 1004;
    /** Tempo real não permitido no plano (400). */
    public const LIVE_SEARCH_NOT_ALLOWED = 1005;
    /** Sem créditos para consultas em tempo real (400). */
    public const LIVE_SEARCH_MISSING_CREDITS = 1006;
    public const INVALID_CEP = 1007;
    public const REQUIRES_PAID_PLAN = 1012;
    public const EXTERNAL_PROVIDER_FAILURE = 1014;
    /** Limite diário do sandbox (429), até a meia-noite de Brasília; não é repetido sozinho. */
    public const SANDBOX_DAILY_LIMIT = 1015;
    public const SANDBOX_DISABLED = 1016;
    /** Monitoramento: o saldo não cobre o mês dos CNPJs novos (402). Nada foi incluído. */
    public const MONITORING_INSUFFICIENT_CREDITS = 1024;
    /** Monitoramento: o plano gratuito acompanha até 10 CNPJs (402). Nada foi incluído. */
    public const MONITORING_FREE_PLAN_LIMIT = 1025;
    /** Acesso suspenso por pagamento em atraso da assinatura (403). actionUrl leva à regularização. */
    public const PLAN_BLOCKED_FOR_NON_PAYMENT = 1026;
    /** Plano suspenso por outro motivo, como bloqueio pelo suporte (403). */
    public const PLAN_SUSPENDED = 1027;
    /** Lote assíncrono: entrada inválida (400). */
    public const JOB_INVALID_REQUEST = 1028;
    /** Lote assíncrono: mais CNPJs que o limite do tipo (413). Nada foi criado. */
    public const JOB_TOO_MANY_ITEMS = 1029;
    /** Lote assíncrono: arquivo acima de 5 MB (413). Nada foi criado. */
    public const JOB_FILE_TOO_LARGE = 1030;
    /** Lote assíncrono: o saldo não cobre a estimativa (402). Envie permitirParcial: true ou compre créditos. */
    public const JOB_INSUFFICIENT_CREDITS = 1031;
    /** Lote assíncrono: jobs demais em andamento no workspace (409). */
    public const JOB_TOO_MANY_ACTIVE = 1032;
    /** Jobs: cursor inválido (400). */
    public const JOB_INVALID_CURSOR = 1033;
    /** Jobs: o job já terminou e não pode ser cancelado (409). */
    public const JOB_NOT_CANCELABLE = 1034;
    /** Jobs: o resultado expirou (410); o resumo continua em jobs->obter. */
    public const JOB_RESULT_EXPIRED = 1035;
    /** Lote assíncrono: a mesma Idempotency-Key foi usada com outro corpo nas últimas 24 horas (409). */
    public const JOB_IDEMPOTENCY_CONFLICT = 1036;
}
