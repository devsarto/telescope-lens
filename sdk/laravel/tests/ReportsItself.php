<?php

namespace Lens\Laravel\Tests;

use RuntimeException;

class ReportsItself extends RuntimeException
{
    public function report(): void {}
}
