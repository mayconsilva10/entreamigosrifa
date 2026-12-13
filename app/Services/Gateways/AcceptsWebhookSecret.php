<?php

namespace App\Services\Gateways;

/**
 * Gateway cujo webhook do dono é assinado com um segredo. Quando o endpoint não pôde ser criado sozinho (site sem https
 * ou falha da API), o dono cadastra a URL no painel do gateway e cola aqui o segredo que ele gerou.
 */
interface AcceptsWebhookSecret
{
    /** URL a cadastrar no painel do gateway; null quando o webhook já foi criado automaticamente ou a conta não está conectada. */
    public function manualWebhookUrl(): ?string;

    /**
     * Eventos a marcar no painel do gateway ao cadastrar a URL.
     *
     * @return list<string>
     */
    public function webhookEvents(): array;

    /** A conta já tem um segredo de webhook salvo (criado automaticamente ou colado pelo dono). */
    public function hasWebhookSecret(): bool;

    /** Grava o segredo colado pelo dono; false = formato inválido ou conta não conectada. */
    public function storeWebhookSecret(string $secret): bool;
}
