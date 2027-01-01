#!/bin/sh
# Makes a new Laravel application and installs this package as a user would: make.sh 12 folder
set -eu
here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../../../.." && pwd)
app=$2

# Old versions of Laravel have known holes, which Composer refuses. This application is thrown away.
export COMPOSER_NO_SECURITY_BLOCKING=1 COMPOSER_NO_AUDIT=1
composer create-project --quiet --no-interaction --no-progress --prefer-dist "laravel/laravel:^$1.0" "$app"
cd "$app"
php artisan config:cache > /dev/null
cp bootstrap/cache/config.php storage/config-before-the-install.php
composer config repositories.lens "{\"type\":\"path\",\"url\":\"$root\",\"options\":{\"symlink\":false,\"versions\":{\"devsarto/telescope-lens\":\"2.0.x-dev\"}}}"
composer require --quiet --no-interaction --no-progress "devsarto/telescope-lens:2.0.x-dev"
php artisan --version
test ! -e vendor/devsarto/telescope-lens/core || { echo "The core is in the download"; exit 1; }

cp "$here/routes.php" routes/web.php
cp "$here/LensTask.php" "$here/LensMail.php" "$here/LensNotice.php" app/
printf '<p>\n{{ $missing->name() }}\n</p>' > resources/views/lens-broken.blade.php
echo "Artisan::command('lens-broken', fn () => throw new RuntimeException('a command broke'));" >> routes/console.php
cat > app/Providers/AppServiceProvider.php <<'PHP'
<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/lens/boot')) {
            throw new \RuntimeException('a provider broke');
        }
    }
}
PHP
