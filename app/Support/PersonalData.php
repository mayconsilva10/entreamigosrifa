<?php

namespace App\Support;

/**
 * Máscara de dados pessoais nas listas da gestão (LGPD): o dado completo só aparece na tela de detalhe.
 */
final class PersonalData
{
    /** maria@gmail.com -> ma***@gmail.com; sem e-mail válido -> "". */
    public static function maskEmail(?string $email): string
    {
        $email = trim((string) $email);
        $at = strrpos($email, '@');

        if ($at === false || $at === 0) {
            return '';
        }

        $local = substr($email, 0, $at);
        $visible = mb_substr($local, 0, mb_strlen($local) > 2 ? 2 : 1);

        return $visible.'***'.substr($email, $at);
    }

    /** 18991234115 -> (18) 9****-4115; 1832224115 -> (18) ****-4115; outro formato -> ****4115. */
    public static function maskPhone(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        if (strlen($digits) >= 12 && str_starts_with($digits, '55')) {
            $digits = substr($digits, 2);
        }

        return match (true) {
            $digits === '' => '',
            strlen($digits) <= 4 => '****',
            strlen($digits) === 11 => '('.substr($digits, 0, 2).') '.$digits[2].'****-'.substr($digits, -4),
            strlen($digits) === 10 => '('.substr($digits, 0, 2).') ****-'.substr($digits, -4),
            default => '****'.substr($digits, -4),
        };
    }
}
