<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cliente do comprador já cadastrado na conta do dono num gateway (ex.: Asaas). external_account_id é a conta em que
 * o cliente foi criado: trocando a chave para outra conta, o cliente antigo não vale mais. O CPF não é guardado.
 */
class GatewayCustomer extends Model
{
    use HasFactory;

    protected $fillable = ['gateway_account_id', 'customer_id', 'external_account_id', 'external_customer_id'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(GatewayAccount::class, 'gateway_account_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /** Id do cliente do comprador na conta do gateway (null = ainda não cadastrado nela). */
    public static function externalIdFor(GatewayAccount $account, Customer $buyer): ?string
    {
        if ((string) $account->external_account_id === '') {
            return null;
        }

        $id = self::query()
            ->where('gateway_account_id', $account->id)
            ->where('customer_id', $buyer->id)
            ->where('external_account_id', $account->external_account_id)
            ->value('external_customer_id');

        return $id !== null ? (string) $id : null;
    }

    /** Lembra o cliente criado no gateway para o próximo Pix do comprador nesta conta. */
    public static function remember(GatewayAccount $account, Customer $buyer, string $externalCustomerId): void
    {
        self::query()->updateOrCreate(
            ['gateway_account_id' => $account->id, 'customer_id' => $buyer->id, 'external_account_id' => (string) $account->external_account_id],
            ['external_customer_id' => $externalCustomerId],
        );
    }
}
