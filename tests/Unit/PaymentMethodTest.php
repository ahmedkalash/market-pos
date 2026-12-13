<?php

namespace Tests\Unit;

use App\Enums\PaymentMethod;
use Tests\TestCase;

class PaymentMethodTest extends TestCase
{
    public function test_payment_method_enum_exposes_supported_v1_cases_labels_and_colors(): void
    {
        $this->assertSame(
            [
                PaymentMethod::Cash,
                PaymentMethod::Card,
                PaymentMethod::MobileWallet,
                PaymentMethod::Instapay,
            ],
            PaymentMethod::cases()
        );

        $this->assertNull(PaymentMethod::tryFrom('split'));

        foreach (PaymentMethod::cases() as $method) {
            $this->assertNotEmpty($method->getLabel());
            $this->assertNotEmpty($method->getColor());
        }
    }
}
