<?php

namespace Tests\Unit;

use App\Models\Customer;
use Tests\TestCase;

class CustomerAvatarTest extends TestCase
{
    public function test_initials_use_first_and_last_name(): void
    {
        $this->assertSame('MS', (new Customer(['name' => 'maycon  da silva']))->initials());
        $this->assertSame('M', (new Customer(['name' => 'Maycon']))->initials());
    }

    public function test_initials_fall_back_to_email_without_name(): void
    {
        $customer = new Customer(['name' => '', 'email' => 'joao@example.com']);

        $this->assertSame('J', $customer->initials());
    }

    public function test_photo_url_without_photo_is_initials_svg(): void
    {
        $customer = new Customer(['name' => 'Ana Souza']);

        $url = $customer->photoUrl();

        $this->assertStringStartsWith('data:image/svg+xml;base64,', $url);
        $svg = base64_decode(substr($url, strlen('data:image/svg+xml;base64,')));
        $this->assertStringContainsString('>AS</text>', $svg);
    }

    public function test_photo_url_with_photo_points_to_file(): void
    {
        $customer = new Customer;
        $customer->photo = 'storage/images/profile/me.jpg';

        $this->assertSame(url('storage/images/profile/me.jpg'), $customer->photoUrl());
    }
}
