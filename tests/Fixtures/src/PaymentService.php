<?php

namespace App\Services;

class PaymentService
{
    public function charge(int $amount): void
    {
        if ($amount <= 0) {
            throw new \RuntimeException('Invalid amount');
        }
    }

    public function refund(int $amount): void
    {
        throw new \RuntimeException('Refund failed');
    }
}
