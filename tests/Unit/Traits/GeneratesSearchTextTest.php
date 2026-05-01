<?php

use DevSarto\TelescopeSarto\Tests\Fixtures\TelescopeEntryFactory;
use DevSarto\TelescopeSarto\Traits\GeneratesSearchText;

// Concrete test class that uses the trait
$traitUser = new class {
    use GeneratesSearchText;

    public function generate(object $entry): string
    {
        return $this->generateSearchText($entry);
    }
};

beforeEach(function () use ($traitUser) {
    $this->subject = $traitUser;
});

it('generates search text for a request entry without a user', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()->type('request')->create();

    // Act
    $text = $this->subject->generate($entry);

    // Assert
    expect($text)->toContain('GET')
        ->toContain('/api/v1/orders')
        ->toContain('200');
    expect($text)->not->toContain('[User:');
});

it('includes user info in request search text when content.user is present', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()
        ->type('request')
        ->withUser(1, 'John Doe', 'john@mail.com')
        ->create();

    // Act
    $text = $this->subject->generate($entry);

    // Assert
    expect($text)->toContain('john@mail.com');
});

it('generates search text for a slow query entry', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()
        ->type('query')
        ->content([
            'connection' => 'mysql',
            'driver'     => 'mysql',
            'bindings'   => [],
            'sql'        => "select * from `orders`",
            'time'       => '350.00',
            'slow'       => true,
            'file'       => 'app/Services/OrderService.php',
            'line'       => 47,
            'hash'       => 'abc123',
        ])
        ->create();

    // Act
    $text = $this->subject->generate($entry);

    // Assert
    expect($text)->toContain('select * from `orders`')
        ->toContain('mysql')
        ->toContain('350.00')
        ->toContain('slow query');
});

it('generates search text for a normal (non-slow) query entry without SLOW label', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()->type('query')->create();

    // Act
    $text = $this->subject->generate($entry);

    // Assert
    expect($text)->not->toContain('slow query');
});

it('generates search text for an exception entry', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()->type('exception')->create();

    // Act
    $text = $this->subject->generate($entry);

    // Assert
    expect($text)->toContain('RuntimeException')
        ->toContain('Payment gateway timeout')
        ->toContain('PaymentService.php');
});

it('generates search text for a job entry without user info', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()->type('job')->create();

    // Act
    $text = $this->subject->generate($entry);

    // Assert
    expect($text)->toContain('ProcessOrder')
        ->toContain('default');
    // Jobs run in worker — never have user context
    expect($text)->not->toContain('[User:');
});

it('generates search text for a failed job entry', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()
        ->type('job')
        ->content([
            'status'      => 'failed',
            'displayName' => 'App\\Jobs\\ProcessPayment',
            'job'         => 'App\\Jobs\\ProcessPayment',
            'connection'  => 'redis',
            'queue'       => 'payments',
            'tries'       => 3,
            'timeout'     => null,
            'data'        => [],
            'exception'   => 'Connection refused',
        ])
        ->create();

    // Act
    $text = $this->subject->generate($entry);

    // Assert
    expect($text)->toContain('ProcessPayment')
        ->toContain('failed')
        ->toContain('payments');
});

it('generates search text for a log entry', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()->type('log')->create();

    // Act
    $text = $this->subject->generate($entry);

    // Assert
    expect($text)->toContain('level=error')
        ->toContain('Payment failed: insufficient funds');
});

it('generates search text for a cache miss entry', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()->type('cache')->create();

    // Act
    $text = $this->subject->generate($entry);

    // Assert
    expect($text)->toContain('miss')
        ->toContain('cache:orders:user:5:page:1');
});

it('generates search text for a command entry', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()->type('command')->create();

    // Act
    $text = $this->subject->generate($entry);

    // Assert
    expect($text)->toContain('queue:work')
        ->toContain('exit=0');
    // Commands run in CLI — no user context
    expect($text)->not->toContain('[User:');
});

it('generates search text for a gate entry', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()->type('gate')->create();

    // Act
    $text = $this->subject->generate($entry);

    // Assert
    expect($text)->toContain('view-admin-panel')
        ->toContain('denied');
});

it('generates search text for a model entry', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()->type('model')->create();

    // Act
    $text = $this->subject->generate($entry);

    // Assert
    expect($text)->toContain('Order')
        ->toContain('created');
});

it('generates search text for a notification entry', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()->type('notification')->create();

    // Act
    $text = $this->subject->generate($entry);

    // Assert
    expect($text)->toContain('PaymentReceived')
        ->toContain('mail');
});

it('falls back to key-value string for unknown entry types', function () {
    // Arrange
    $entry = TelescopeEntryFactory::new()
        ->type('unknown_type')
        ->content(['foo' => 'bar', 'baz' => 'qux'])
        ->create();

    // Act
    $text = $this->subject->generate($entry);

    // Assert — should not throw, should return something readable
    expect($text)->toBeString()->not->toBeEmpty();
});
