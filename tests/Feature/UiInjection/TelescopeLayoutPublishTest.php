<?php

use Illuminate\Support\Facades\Artisan;

it('publishes telescope layout override from package', function () {
    // Arrange
    $target = resource_path('views/vendor/telescope/layout.blade.php');
    if (file_exists($target)) {
        unlink($target);
    }

    // Act
    Artisan::call('vendor:publish', [
        '--tag' => 'telescope-sarto-telescope-views',
        '--force' => true,
    ]);

    // Assert
    expect(file_exists($target))->toBeTrue()
        ->and(file_get_contents($target))->toContain('telescope-sarto')
        ->and(file_get_contents($target))->toContain('AI Search');
});
