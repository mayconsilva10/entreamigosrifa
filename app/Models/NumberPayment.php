<?php

namespace App\Models;

use App\Services\Gateways\GatewayPaymentStatus;
use App\Services\Gateways\PaymentGateways;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pagamento de números feito pelo colaborador na conta Mercado Pago do dono da rifa.
 *
 * @property list<int> $numbers
 * @property list<int>|null $issue_numbers
 * @property list<string>|null $duplicate_mp_payment_ids
 * @property list<string>|null $gateway_duplicate_payment_ids
 */
class NumberPayment extends Model
{
    use HasFactory;

    public const METHOD_PIX = 'pix';

    public const METHOD_CHECKOUT_PRO = 'checkout_pro';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_EXPIRED = 'expired';

    /** Substituído por um pagamento mais novo do mesmo comprador na mesma rifa. */
    public const STATUS_SUPERSEDED = 'superseded';

    /** Estornado ou contestado (chargeback) depois de aprovado. */
    public const STATUS_REFUNDED = 'refunded';

    /** Pago, mas parte dos números já era de outro comprador (ver issue_numbers). */
    public const ISSUE_NUMBERS_TAKEN = 'numbers_taken';

    /** Pago com a rifa fora de "em andamento": os números não foram confirmados. */
    public const ISSUE_RAFFLE_CLOSED = 'raffle_closed';

    /** Pago de novo para números que o comprador já tinha pago em outro pagamento. */
    public const ISSUE_DUPLICATE = 'duplicate';

    public const ISSUE_REFUNDED_AFTER_APPROVAL = 'refunded_after_approval';

    public const ISSUE_CHARGEBACK = 'chargeback';

    /** A tentativa que deu a baixa foi estornada/contestada, mas outra aprovada no mesmo link assumiu (números mantidos). */
    public const ISSUE_REFUND_REPLACED = 'refund_replaced';

    /** Valor menor que o cobrado ou moeda diferente de BRL: não dá baixa. */
    public const ISSUE_AMOUNT_MISMATCH = 'amount_mismatch';

    /** Moeda dos pagamentos de números. */
    public const CURRENCY = 'BRL';

    /** Prefixo do external_reference enviado ao Mercado Pago ("np:{id}"). */
    public const REFERENCE_PREFIX = 'np:';

    /**
     * Teto (dias desde a criação) em que um Checkout Pro em análise continua pendente, segurando os números, e é
     * reconsultado pelo comando. Depois disso só o webhook muda o status e o dono resolve no painel.
     */
    public const IN_REVIEW_MAX_DAYS = 30;

    /** Gateway dos pagamentos criados antes da escolha de gateway (e padrão da coluna). */
    public const DEFAULT_GATEWAY = 'mercadopago';

    /**
     * Escrita dupla até a etapa 6: coluna mp_* => coluna gateway_* equivalente.
     *
     * @var array<string, string>
     */
    public const MIRRORED_GATEWAY_COLUMNS = [
        'mp_payment_id' => 'gateway_payment_id',
        'mp_status' => 'gateway_status',
        'mp_status_detail' => 'gateway_status_detail',
        'mp_preference_id' => 'gateway_reference_id',
        'mp_collector_id' => 'gateway_collector_id',
        'duplicate_mp_payment_ids' => 'gateway_duplicate_payment_ids',
    ];

    protected $attributes = [
        'gateway' => self::DEFAULT_GATEWAY,
    ];

    protected $fillable = [
        'raffle_id', 'customer_id', 'method', 'status', 'amount', 'numbers',
        'gateway', 'gateway_account_id', 'gateway_payment_id', 'gateway_status', 'gateway_status_detail', 'gateway_reference_id',
        'gateway_collector_id', 'gateway_duplicate_payment_ids',
        'mp_payment_id', 'mp_preference_id', 'mp_collector_id', 'checkout_url', 'mp_status', 'mp_status_detail', 'issue', 'issue_numbers',
        'issue_resolved_at', 'issue_resolved_by', 'duplicate_mp_payment_ids', 'preference_expired_at', 'qr_code', 'qr_code_base64', 'expires_at', 'paid_at', 'refunded_at', 'released_at', 'checked_at',
    ];

    protected $hidden = ['qr_code_base64'];

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'numbers' => 'array',
            'issue_numbers' => 'array',
            'duplicate_mp_payment_ids' => 'array',
            'gateway_duplicate_payment_ids' => 'array',
            'gateway_account_id' => 'integer',
            'preference_expired_at' => 'datetime',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'refunded_at' => 'datetime',
            'released_at' => 'datetime',
            'issue_resolved_at' => 'datetime',
            'issue_resolved_by' => 'integer',
            'checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (NumberPayment $payment): void {
            $payment->linkOwnerGatewayAccount();
        });

        static::saving(function (NumberPayment $payment): void {
            $payment->mirrorGatewayColumns();
        });
    }

    /**
     * Mantém mp_* e gateway_* iguais nos pagamentos do Mercado Pago (não salva): o que o código antigo grava em mp_* vai
     * para gateway_* e o que o código novo grava em gateway_* volta para mp_*; se os dois mudaram, vale o mp_* não nulo.
     * Pagamentos de outro gateway nunca tocam nas colunas mp_* (mp_payment_id é único).
     */
    public function mirrorGatewayColumns(): void
    {
        if ($this->gateway !== self::DEFAULT_GATEWAY) {
            return;
        }

        foreach (self::MIRRORED_GATEWAY_COLUMNS as $legacy => $column) {
            $legacyChanged = $this->isDirty($legacy);
            $columnChanged = $this->isDirty($column);

            if ($legacyChanged && (! $columnChanged || $this->getAttribute($legacy) !== null)) {
                $this->setAttribute($column, $this->getAttribute($legacy));
            } elseif ($columnChanged) {
                $this->setAttribute($legacy, $this->getAttribute($column));
            }
        }
    }

    /** Pagamento novo sem conta: liga à conta do dono da rifa no gateway do pagamento (não salva). */
    public function linkOwnerGatewayAccount(): void
    {
        if ($this->gateway_account_id !== null || $this->raffle_id === null) {
            return;
        }

        $ownerId = Raffle::query()->whereKey($this->raffle_id)->value('customer_id');

        $this->gateway_account_id = $ownerId === null ? null : GatewayAccount::query()
            ->forGateway((string) $this->gateway)
            ->where('customer_id', $ownerId)
            ->value('id');
    }

    public function gatewayAccount(): BelongsTo
    {
        return $this->belongsTo(GatewayAccount::class, 'gateway_account_id');
    }

    public function raffle(): BelongsTo
    {
        return $this->belongsTo(Raffle::class, 'raffle_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /** Pagamentos com ocorrência ainda não marcada como resolvida pelo dono. */
    public function scopeWithIssue(Builder $query): Builder
    {
        return $query->whereNotNull('issue')->whereNull('issue_resolved_at');
    }

    /**
     * Ocorrências em aberto (não resolvidas) ou pendentes gerados numa conta de gateway que não é mais a conectada pelo
     * dono (sem baixa automática): o que o dono precisa resolver. Pendente de gateway que saiu do registro também conta.
     *
     * @param  array<string, string|null>  $ownerAccounts  gateway => conta conectada hoje (PaymentGateways::accountsOf)
     */
    public function scopeNeedsAttention(Builder $query, array $ownerAccounts): Builder
    {
        return $query->where(fn (Builder $where) => $where
            ->where(fn (Builder $issue) => $issue->whereNotNull('issue')->whereNull('issue_resolved_at'))
            ->orWhere(fn (Builder $other) => $other
                ->where('status', self::STATUS_PENDING)
                ->whereNotNull('gateway_collector_id')
                ->where(function (Builder $account) use ($ownerAccounts): void {
                    if ($ownerAccounts !== []) {
                        $account->whereNotIn('gateway', array_keys($ownerAccounts));
                    }
                    foreach ($ownerAccounts as $gateway => $accountId) {
                        $account->orWhere(fn (Builder $same) => $same
                            ->where('gateway', $gateway)
                            ->when((string) $accountId !== '', fn (Builder $changed) => $changed->where('gateway_collector_id', '!=', (string) $accountId)));
                    }
                })));
    }

    /**
     * Pendente gerado em outra conta do gateway (o dono trocou de conta ou desconectou) ou num gateway que saiu do
     * registro: sem baixa automática.
     *
     * @param  array<string, string|null>  $ownerAccounts  gateway => conta conectada hoje (PaymentGateways::accountsOf)
     */
    public function isFromOtherAccount(array $ownerAccounts): bool
    {
        $collector = (string) $this->gateway_collector_id;
        $gateway = (string) ($this->gateway ?: self::DEFAULT_GATEWAY);

        if (! $this->isPending() || $collector === '') {
            return false;
        }

        return ! array_key_exists($gateway, $ownerAccounts) || $collector !== (string) $ownerAccounts[$gateway];
    }

    public function hasIssue(): bool
    {
        return $this->issue !== null;
    }

    /** Ocorrência que o dono ainda não marcou como resolvida. */
    public function hasOpenIssue(): bool
    {
        return $this->hasIssue() && $this->issue_resolved_at === null;
    }

    /**
     * Registra a ocorrência com os números envolvidos (não salva).
     * Uma ocorrência nova (outro tipo ou outros números) reabre a que o dono já tinha resolvido;
     * a mesma ocorrência reaplicada (reenvio do webhook) não reabre.
     *
     * @param  list<int>  $numbers
     */
    public function flagIssue(string $issue, array $numbers = []): void
    {
        $numbers = $numbers === [] ? null : array_values(array_map('intval', $numbers));
        $current = $this->issue_numbers === null ? null : array_values(array_map('intval', $this->issue_numbers));

        if ($this->issue !== $issue || $current !== $numbers) {
            $this->issue_resolved_at = null;
            $this->issue_resolved_by = null;
        }

        $this->issue = $issue;
        $this->issue_numbers = $numbers;
    }

    /**
     * Outro pagamento aprovado no mesmo link do Checkout Pro (não salva): guarda o id para o dono devolver
     * e registra a ocorrência duplicate. Um id novo reabre a ocorrência mesmo que ela e os números sejam os mesmos;
     * retorna false quando o id já estava registrado (idempotente: não reabre).
     */
    public function flagDuplicatePayment(string $gatewayPaymentId): bool
    {
        $ids = array_values(array_map('strval', $this->gateway_duplicate_payment_ids ?? []));

        if (in_array($gatewayPaymentId, $ids, true)) {
            return false;
        }

        $this->gateway_duplicate_payment_ids = [...$ids, $gatewayPaymentId];
        $this->flagIssue(self::ISSUE_DUPLICATE, $this->numbers);
        $this->issue_resolved_at = null;
        $this->issue_resolved_by = null;

        return true;
    }

    /** O dono (ou a gestão, com null: o autor fica na auditoria da gestão) marcou a ocorrência como resolvida (não salva). */
    public function resolveIssue(?int $ownerId): void
    {
        $this->issue_resolved_at = now();
        $this->issue_resolved_by = $ownerId;
    }

    /** Chave do Cache::lock por comprador e rifa (criação de cobrança e liberação automática da reserva). */
    public static function buyerLockKey(int $raffleId, int $customerId): string
    {
        return self::REFERENCE_PREFIX.$raffleId.':'.$customerId;
    }

    public function externalReference(): string
    {
        return self::REFERENCE_PREFIX.$this->id;
    }

    /** Id do NumberPayment a partir do external_reference do Mercado Pago; null se não for nosso. */
    public static function idFromReference(?string $reference): ?int
    {
        $reference = (string) $reference;

        return str_starts_with($reference, self::REFERENCE_PREFIX) && ctype_digit(substr($reference, strlen(self::REFERENCE_PREFIX)))
            ? (int) substr($reference, strlen(self::REFERENCE_PREFIX))
            : null;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isRefunded(): bool
    {
        return $this->status === self::STATUS_REFUNDED;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Checkout Pro com tentativa em análise no Mercado Pago (in_process/authorized/pending), dentro do teto:
     * não vence localmente pela validade do link, porque ainda pode aprovar.
     */
    public function isInReview(): bool
    {
        return $this->method === self::METHOD_CHECKOUT_PRO
            && $this->gatewayStatus()?->isOpen() === true
            && ($this->created_at === null || $this->created_at->gt(now()->subDays(self::IN_REVIEW_MAX_DAYS)));
    }

    /** Checkout Pro em análise no gateway dentro do teto (ver isInReview); não filtra o status local. */
    public function scopeInReview(Builder $query): Builder
    {
        return $query->where('method', self::METHOD_CHECKOUT_PRO)
            ->gatewayStatusIn(GatewayPaymentStatus::openStatuses())
            ->where('created_at', '>', now()->subDays(self::IN_REVIEW_MAX_DAYS));
    }

    /** Status do pagamento no gateway (gateway_status) no formato comum; null sem consulta ou com gateway fora do registro. */
    public function gatewayStatus(): ?GatewayPaymentStatus
    {
        $gateways = app(PaymentGateways::class);
        $key = (string) ($this->gateway ?: self::DEFAULT_GATEWAY);

        if ((string) $this->gateway_status === '' || ! $gateways->has($key)) {
            return null;
        }

        return $gateways->classFor($key)::mapStatus((string) $this->gateway_status);
    }

    /**
     * Status no gateway (gateway_status) entre os status comuns informados, traduzidos para os status crus de cada
     * gateway do registro. gateway_status nulo nunca entra.
     *
     * @param  list<GatewayPaymentStatus>  $statuses
     */
    public function scopeGatewayStatusIn(Builder $query, array $statuses): Builder
    {
        $gateways = app(PaymentGateways::class);

        return $query->where(function (Builder $any) use ($gateways, $statuses) {
            $any->whereRaw('1 = 0');
            foreach (array_keys($gateways->all()) as $key) {
                $raw = $gateways->classFor($key)::rawStatusesFor(...$statuses);
                if ($raw !== []) {
                    $any->orWhere(fn (Builder $one) => $one->where('gateway', $key)->whereIn('gateway_status', $raw));
                }
            }
        });
    }

    /**
     * Status no gateway fora dos status comuns informados (gateway_status nulo entra).
     *
     * @param  list<GatewayPaymentStatus>  $statuses
     */
    public function scopeGatewayStatusNotIn(Builder $query, array $statuses): Builder
    {
        return $query->where(fn (Builder $outside) => $outside
            ->whereNull('gateway_status')
            ->orWhereNot(fn (Builder $inside) => $inside->gatewayStatusIn($statuses)));
    }

    /**
     * Pix (com QR Code) ou Checkout Pro (com link) ainda utilizável para os mesmos números e valor:
     * evita gerar outra cobrança a cada abertura do checkout.
     *
     * @param  list<int>  $numbers
     */
    public function isReusableFor(array $numbers, float $amount): bool
    {
        $mine = array_map('intval', $this->numbers);
        $numbers = array_map('intval', $numbers);
        sort($mine);
        sort($numbers);

        $hasCharge = match ($this->method) {
            self::METHOD_PIX => (bool) $this->qr_code,
            self::METHOD_CHECKOUT_PRO => (bool) $this->checkout_url,
            default => false,
        };

        return $this->isPending()
            && $hasCharge
            && $this->expires_at?->gt(now()->addMinutes(2))
            && $mine === $numbers
            && abs($this->amount - $amount) < 0.01;
    }

    public function isSuperseded(): bool
    {
        return $this->status === self::STATUS_SUPERSEDED;
    }
}
