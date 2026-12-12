<?php

namespace App\Services\Gateways;

use App\Models\Customer;
use App\Models\NumberPayment;
use App\Models\Raffle;
use Illuminate\Http\Request;

/**
 * Gateway que cobra os números dos compradores direto na conta do dono da rifa.
 *
 * Cada instância já está ligada a um dono (credenciais dele). Métodos que consultam a API devolvem null quando a
 * API falhou; nesse caso nada deve mudar no pagamento local (confira com lastCallFailed()).
 */
interface PaymentGateway
{
    /** Chave do gateway no registro (config rifa.payment_gateways). */
    public function key(): string;

    /** Nome exibido para o dono. */
    public function label(): string;

    /** O dono tem credenciais para cobrar neste gateway. */
    public function isConnected(): bool;

    /** Como o dono conecta a conta (OAuth ou chave de API colada): define o card em Configurações > Pagamentos. */
    public static function connection(): GatewayConnection;

    /** OAuth: endereço que começa a conexão; null quando o gateway é por chave ou a plataforma não tem a aplicação configurada. */
    public function connectUrl(): ?string;

    /**
     * Chave de API: confere a chave na API do gateway e, se valer, grava as credenciais na conta do dono
     * (GatewayAccount::storeApiKey). false = chave recusada, API fora do ar ou gateway que não conecta por chave.
     */
    public function connectWithApiKey(string $apiKey): bool;

    /** Apaga as credenciais do dono neste gateway (os pagamentos antigos continuam ligados à conta). */
    public function disconnect(): void;

    /** Conta recebedora do dono no gateway (confere o recebedor dos pagamentos); null quando ainda não é conhecida. */
    public function accountId(): ?string;

    /** O gateway tem link de pagamento com cartão (Checkout Pro); false = só Pix na página. */
    public function supportsCheckout(): bool;

    /**
     * O gateway precisa do CPF deste comprador para gerar o Pix (ex.: Asaas, enquanto o comprador ainda não tem
     * cliente na conta do dono). Com true, o checkout pede o CPF e o passa para createPix.
     */
    public function requiresBuyerDocument(Customer $buyer): bool;

    /**
     * Cria o Pix dos números do pagamento; null quando a API falhou. $buyerDocument = CPF só com dígitos, já validado,
     * quando o gateway o exige (nunca logar nem guardar).
     */
    public function createPix(NumberPayment $payment, Raffle $raffle, Customer $buyer, ?string $buyerDocument = null): ?PixCharge;

    /** Cria o link de pagamento (cartão) dos números; null quando a API falhou ou o gateway não tem link. */
    public function createCheckout(NumberPayment $payment, Raffle $raffle): ?CheckoutLink;

    /** Encerra o link de pagamento agora (deixa de aceitar pagamentos); false quando a API falhou. */
    public function expireCheckout(string $referenceId): bool;

    /** Pagamento pelo id do gateway; null quando a API falhou ou ele não existe nesta conta. */
    public function fetchPayment(string $gatewayPaymentId): ?GatewayPayment;

    /** Tentativa mais relevante com a referência "np:{id}"; null quando não há nenhuma ou a API falhou. */
    public function findByReference(string $externalReference): ?GatewayPayment;

    /**
     * Todas as tentativas com a referência "np:{id}", da mais recente para a mais antiga ([] = nenhuma; null = a API falhou).
     *
     * @return list<GatewayPayment>|null
     */
    public function searchByReference(string $externalReference): ?array;

    /** Cancela um pagamento ainda não pago e devolve como ficou; null quando não foi cancelado (ex.: já pago ou falha). */
    public function cancelPayment(string $gatewayPaymentId): ?GatewayPayment;

    /**
     * Id do pagamento a consultar a partir da notificação do webhook do dono; null quando a notificação não é de
     * pagamento (responder 200 sem consultar). O corpo nunca decide o status: ele só diz qual pagamento olhar.
     *
     * @throws InvalidWebhookSignatureException quando a assinatura exigida pelo gateway não confere
     */
    public function parseWebhook(Request $request): ?string;

    /** A última chamada falhou (erro HTTP, timeout ou sem credencial); "não encontrado" não é falha. */
    public function lastCallFailed(): bool;

    /** Se a última chamada foi recusada por credencial inválida, marca a conta do dono para reconectar. */
    public function flagRejectedCredentials(): void;

    /** Status cru do gateway no formato comum; desconhecido conta como pendente (nunca aprova nem libera). */
    public static function mapStatus(string $status): GatewayPaymentStatus;

    /**
     * Status crus conhecidos do gateway que correspondem aos status comuns (para consultas no banco).
     *
     * @return list<string>
     */
    public static function rawStatusesFor(GatewayPaymentStatus ...$statuses): array;
}
