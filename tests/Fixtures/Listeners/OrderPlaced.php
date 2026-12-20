<?php

namespace DevSarto\TelescopeLens\Tests\Fixtures\Listeners;

class OrderPlaced
{
    public function __construct(public int $orderId) {}
}
