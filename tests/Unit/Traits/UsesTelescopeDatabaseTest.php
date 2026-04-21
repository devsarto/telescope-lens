<?php

use DevSarto\TelescopeSarto\Traits\UsesTelescopeDatabase;
use Illuminate\Database\Query\Builder;

$traitUser = new class {
    use UsesTelescopeDatabase;

    public function getQuery(): Builder
    {
        return $this->telescopeQuery();
    }

    public function getConnection(): string
    {
        return $this->getTelescopeConnection();
    }
};

beforeEach(function () use ($traitUser) {
    $this->subject = $traitUser;
});

it('returns the default connection when no telescope connection is configured', function () {
    // Arrange
    config(['telescope.storage.database.connection' => null]);
    config(['database.default' => 'testing']);

    // Act
    $connection = $this->subject->getConnection();

    // Assert
    expect($connection)->toBe('testing');
});

it('returns the telescope-specific connection when configured', function () {
    // Arrange
    config(['telescope.storage.database.connection' => 'mysql_telescope']);

    // Act
    $connection = $this->subject->getConnection();

    // Assert
    expect($connection)->toBe('mysql_telescope');
});

it('telescopeQuery returns a query builder targeting telescope_entries', function () {
    // Arrange — uses testing connection (SQLite in-memory)
    config(['telescope.storage.database.connection' => 'testing']);

    // Act
    $query = $this->subject->getQuery();

    // Assert
    expect($query)->toBeInstanceOf(Builder::class);
    expect($query->from)->toBe('telescope_entries');
});
