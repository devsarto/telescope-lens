<?php

namespace Lens\Laravel;

use Illuminate\Database\Eloquent\Model;
use Throwable;

/** Which models the work changed: the class, the key and the names of the changed columns. What is in them only by choice. */
final class Models
{
    /** As Eloquent names them. What it reads is not one of them: that can be thousands. */
    public const CHANGES = '/^eloquent\.(created|updated|deleted|restored): /';

    private const MAX_COLUMNS = 20;

    /** Such as: updated App\Models\Order 7 (status, total) */
    public static function change(string $action, Model $model): string
    {
        $columns = $action === 'updated' ? array_keys(array_diff_key($model->getChanges(), [(string) $model->getUpdatedAtColumn() => true])) : [];
        $more    = count($columns) - self::MAX_COLUMNS;
        $columns = array_slice($columns, 0, self::MAX_COLUMNS);

        return "{$action} " . self::name($model) . ($columns === [] ? '' : ' (' . implode(', ', $columns) . ($more > 0 ? ", {$more} more" : '') . ')');
    }

    /** What was written. For who has chosen "models" in LENS_SEND. */
    public static function values(string $action, Model $model): array
    {
        $values = match ($action) {
            'created' => More::attributes($model),
            'updated' => More::attributes($model, $model->getChanges()),
            default   => [],
        };

        return $values === [] ? [] : ['changes' => More::values($values)];
    }

    public static function name(Model $model): string
    {
        try {
            $key = $model->getKey();
        } catch (Throwable) {   // strict models throw for a key that was not selected
            $key = null;
        }

        return Errors::className($model::class) . (is_int($key) || is_string($key) && $key !== '' ? " {$key}" : '');
    }
}
