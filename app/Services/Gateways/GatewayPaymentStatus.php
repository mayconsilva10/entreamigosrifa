<?php

namespace App\Services\Gateways;

/**
 * Status de um pagamento, igual para todos os gateways. A baixa decide só por ele.
 */
enum GatewayPaymentStatus: string
{
    case Pending = 'pending';
    case InReview = 'in_review';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';
    case ChargedBack = 'charged_back';

    /** Encerrado sem pagar ou com o dinheiro devolvido: não aprova mais. */
    public function isFinal(): bool
    {
        return in_array($this, [self::Rejected, self::Cancelled, self::Refunded, self::ChargedBack], true);
    }

    /** Ainda pode aprovar (aguardando pagamento ou em análise). */
    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::InReview;
    }

    /**
     * Status que ainda podem aprovar (ver isOpen).
     *
     * @return list<self>
     */
    public static function openStatuses(): array
    {
        return [self::Pending, self::InReview];
    }

    /**
     * Status que encerram sem pagar ou devolvem o dinheiro (ver isFinal).
     *
     * @return list<self>
     */
    public static function finalStatuses(): array
    {
        return [self::Rejected, self::Cancelled, self::Refunded, self::ChargedBack];
    }

    /** Desfaz uma aprovação anterior. */
    public function reversesApproval(): bool
    {
        return $this === self::Refunded || $this === self::ChargedBack;
    }

    /** Relevância entre tentativas da mesma referência: aprovada > estornada > em andamento > encerrada. */
    public function rank(): int
    {
        return match ($this) {
            self::Approved => 4,
            self::Refunded, self::ChargedBack => 3,
            self::Pending, self::InReview => 2,
            self::Rejected, self::Cancelled => 1,
        };
    }
}
