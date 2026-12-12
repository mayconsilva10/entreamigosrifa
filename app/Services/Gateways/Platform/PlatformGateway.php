<?php

namespace App\Services\Gateways\Platform;

use App\Models\PlatformGatewayAccount;
use App\Models\Raffle;
use App\Services\Gateways\CheckoutLink;
use App\Services\Gateways\GatewayPayment;
use App\Services\Gateways\InvalidWebhookSignatureException;
use App\Services\Gateways\PixCharge;
use Illuminate\Http\Request;

/**
 * Gateway em que a plataforma recebe a taxa de liberação das rifas (conta da plataforma, não a do dono).
 *
 * As cobranças usam a referência "rl:{raffle_id}" (ReleaseFee::reference). Métodos que consultam a API devolvem null
 * quando a API falhou; confira com lastCallFailed() antes de concluir qualquer coisa ("não encontrado" não é falha).
 * O status vem sempre da API: o webhook só diz qual pagamento consultar.
 */
interface PlatformGateway
{
    /**
     * Instância com as credenciais da conta salva na gestão; null = sem conta salva (o Mercado Pago usa o .env como
     * reserva, os demais ficam sem configuração).
     */
    public static function fromAccount(?PlatformGatewayAccount $account): self;

    /** Chave do gateway no registro (config rifa.platform_gateways). */
    public function key(): string;

    /** Nome exibido na gestão e para o dono. */
    public function label(): string;

    /** A plataforma tem credenciais para cobrar neste gateway. */
    public function isConfigured(): bool;

    /** O gateway tem link de pagamento com cartão; false = só Pix. */
    public function supportsCheckout(): bool;

    /** Menor valor que o gateway aceita cobrar (0 = sem mínimo); abaixo dele não há Pix nem link. */
    public function minimumAmount(): float;

    /** O gateway precisa do CPF/CNPJ do dono para gerar o Pix (ex.: Asaas, enquanto o dono não é cliente na conta). */
    public function requiresPayerDocument(Raffle $raffle): bool;

    /**
     * Pix da taxa de liberação da rifa no valor informado; null quando a API falhou ou o valor não é cobrável.
     * $payerDocument = CPF/CNPJ do dono só com dígitos, quando o gateway o exige (nunca logar nem guardar).
     */
    public function createReleasePix(Raffle $raffle, float $amount, ?string $payerDocument = null): ?PixCharge;

    /** Link de pagamento (cartão) da taxa; null quando a API falhou ou o gateway não tem link. */
    public function createReleaseCheckout(Raffle $raffle, float $amount, string $backUrl): ?CheckoutLink;

    /** Pagamento pelo id do gateway; null quando a API falhou ou ele não existe nesta conta. */
    public function fetchPayment(string $gatewayPaymentId): ?GatewayPayment;

    /**
     * Pagamento aprovado que paga a liberação da rifa (ReleaseFee::isPaidBy: referência "rl:{id}" — no Mercado Pago
     * também o id puro das cobranças antigas —, BRL e valor que cobre a taxa). null = nenhum ou a API falhou.
     */
    public function findApprovedByReference(Raffle $raffle): ?GatewayPayment;

    /** Estorna o pagamento inteiro e devolve como ficou; null quando a API recusou ou falhou. */
    public function refund(string $gatewayPaymentId): ?GatewayPayment;

    /**
     * Id do pagamento a consultar a partir da notificação do webhook da plataforma; null quando não é de pagamento.
     *
     * @throws InvalidWebhookSignatureException quando a assinatura exigida pelo gateway não confere
     */
    public function parseWebhook(Request $request): ?string;

    /** A última chamada falhou (erro HTTP, timeout ou sem credencial); "não encontrado" não é falha. */
    public function lastCallFailed(): bool;

    /**
     * Credenciais digitadas na gestão para conectar (chave em credentials => obrigatória). A primeira é a principal,
     * exibida como "final 1234". As geradas pelo sistema (ex.: token do webhook do Asaas) não entram.
     *
     * @return array<string, bool>
     */
    public static function credentialFields(): array;

    /** O webhook da plataforma é criado pela API ao conectar (true) ou o administrador cola a URL no painel do gateway (false). */
    public static function managesWebhook(): bool;

    /** Confere as credenciais na API e devolve o id da conta no gateway; null = recusadas ou a API falhou (não salvar). */
    public function verifyAccount(): ?string;

    /**
     * Cria ou atualiza o webhook da plataforma na conta, quando o gateway permite pela API. Devolve as credenciais a gravar
     * junto (ex.: webhook_token e webhook_id); [] = o gateway não cria webhook ou a API falhou sem nada salvo antes.
     *
     * @param  array<string, string>  $known  credenciais já salvas da mesma conta (reaproveita o webhook existente)
     * @return array<string, string>
     */
    public function configureWebhook(array $known): array;

    /**
     * Apaga o webhook criado por configureWebhook (melhor esforço, ao desconectar ou trocar de conta).
     *
     * @param  array<string, string>  $credentials  credenciais salvas da conta
     */
    public function removeWebhook(array $credentials): void;
}
