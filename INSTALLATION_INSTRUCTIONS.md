# Installation Instructions for devsarto/telescope-sarto (Local Package)

1. Ensure the local package exists at `../telescope-sarto` relative to your Laravel project.
2. In the Laravel project `composer.json`, add a path repository for the local package:

```json
"repositories": [
  {
    "type": "path",
    "url": "../telescope-sarto",
    "options": {
      "symlink": true
    }
  }
]
```

3. Require the package via Composer:

```bash
composer require devsarto/telescope-sarto:dev-main
```

4. Run the install command:

```bash
php artisan telescope-sarto:install
```

5. (Optional) Publish the override layout for Telescope UI:

```bash
php artisan vendor:publish --tag=telescope-sarto-telescope-views
```

6. Run migrations:

```bash
php artisan migrate
```

7. Configure `.env` and `config/telescope-sarto.php` as needed (see README for details).
