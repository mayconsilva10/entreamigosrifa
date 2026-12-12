<?php

namespace App\Support;

/**
 * CPF do comprador (pedido por gateways que exigem documento, como o Asaas). Nunca deve ir para log.
 */
class Cpf
{
    /** Só os dígitos ("123.456.789-09" → "12345678909"). */
    public static function digits(?string $value): string
    {
        return (string) preg_replace('/\D/', '', (string) $value);
    }

    /** CPF com 11 dígitos e dígitos verificadores corretos (sequências repetidas são recusadas). */
    public static function isValid(?string $value): bool
    {
        $cpf = self::digits($value);

        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf) === 1) {
            return false;
        }

        foreach ([9, 10] as $length) {
            $sum = 0;
            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $cpf[$i] * ($length + 1 - $i);
            }

            $check = ($sum * 10) % 11 % 10;
            if ($check !== (int) $cpf[$length]) {
                return false;
            }
        }

        return true;
    }

    /** CPF válido ou CNPJ com 14 dígitos (o gateway confere o CNPJ ao criar o cliente). */
    public static function isValidDocument(?string $value): bool
    {
        return self::isValid($value) || strlen(self::digits($value)) === 14;
    }
}
