<?php

namespace Tests\Unit;

use App\Support\PersonalData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PersonalDataTest extends TestCase
{
    /** @return array<string, array{0: string|null, 1: string}> */
    public static function emails(): array
    {
        return [
            'comum' => ['maria@gmail.com', 'ma***@gmail.com'],
            'local curto' => ['ab@x.com', 'a***@x.com'],
            'vazio' => [null, ''],
            'sem arroba' => ['maria', ''],
        ];
    }

    #[DataProvider('emails')]
    public function test_masks_email(?string $email, string $expected): void
    {
        $this->assertSame($expected, PersonalData::maskEmail($email));
    }

    /** @return array<string, array{0: string|null, 1: string}> */
    public static function phones(): array
    {
        return [
            'celular' => ['18991234115', '(18) 9****-4115'],
            'celular com +55 e máscara' => ['+55 (18) 99123-4115', '(18) 9****-4115'],
            'fixo' => ['1832224115', '(18) ****-4115'],
            'internacional' => ['+44 20 7946 0958', '****0958'],
            'vazio' => [null, ''],
        ];
    }

    #[DataProvider('phones')]
    public function test_masks_phone(?string $phone, string $expected): void
    {
        $this->assertSame($expected, PersonalData::maskPhone($phone));
    }
}
