<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Detecta se o visitante está num smartphone para servir o layout mobile.
 *
 * Ordem de decisão:
 *  1. ?view=mobile|desktop na URL (forçar o layout, útil para testes);
 *  2. Client Hint Sec-CH-UA-Mobile (Chrome/Edge/Android enviam por padrão);
 *  3. User-Agent (iPhone, Android "Mobile", Windows Phone etc.). Tablets ficam no layout desktop.
 */
class Device
{
    private const MOBILE_USER_AGENT = '/iPhone|iPod|Android.*Mobile|Windows Phone|IEMobile|BlackBerry|BB10|Opera Mini|Mobile Safari|webOS|Mobile.*Firefox/i';

    public static function isMobile(Request $request): bool
    {
        $forced = $request->query('view');
        if ($forced === 'mobile' || $forced === 'desktop') {
            return $forced === 'mobile';
        }

        $clientHint = $request->header('Sec-CH-UA-Mobile');
        if ($clientHint === '?1') {
            return true;
        }

        return (bool) preg_match(self::MOBILE_USER_AGENT, (string) $request->userAgent());
    }
}
