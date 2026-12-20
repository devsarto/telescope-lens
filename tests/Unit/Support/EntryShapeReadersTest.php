<?php

use DevSarto\TelescopeLens\Support\EventContent;
use DevSarto\TelescopeLens\Support\MailContent;

it('reads mail addresses in Telescope\'s shape and in older ones', function (mixed $to, array $expected) {
    expect(MailContent::addresses(['to' => $to]))->toBe($expected);
})->with([
    'address => name (Telescope)' => [['a@example.com' => 'A', 'b@example.com' => null], ['a@example.com', 'b@example.com']],
    'list of {address, name}'     => [[['address' => 'a@example.com', 'name' => 'A']], ['a@example.com']],
    'list of addresses'           => [['a@example.com'], ['a@example.com']],
    'one address'                 => ['a@example.com', ['a@example.com']],
    'none'                        => [null, []],
]);

it('reads event listeners in Telescope\'s shape and as plain names', function (array $listeners, array $expected) {
    expect(EventContent::listeners(['listeners' => $listeners]))->toBe($expected);
})->with([
    '{name, queued} (Telescope)' => [[['name' => 'App\\Listeners\\SendReceipt@handle', 'queued' => true], ['name' => 'App\\Listeners\\Audit@record', 'queued' => false]], ['App\\Listeners\\SendReceipt', 'App\\Listeners\\Audit@record']],
    'plain names'                => [['App\\Listeners\\SendReceipt'], ['App\\Listeners\\SendReceipt']],
]);
