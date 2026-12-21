<?php

namespace DevSarto\TelescopeLens\Support;

/**
 * Reads a Telescope event entry's content, in the shape Telescope's EventWatcher writes it:
 * `name`, `payload`, `broadcast`, and `listeners` as a list of {name, queued}, where `name` is
 * `Class@method` or a closure's file and line.
 */
final class EventContent
{
    /**
     * The listeners' names, `@handle` dropped. An older shape (and other tools) listed plain names.
     *
     * @return list<string>
     */
    public static function listeners(array $content): array
    {
        $names = [];
        foreach ((array) ($content['listeners'] ?? []) as $listener) {
            $name = is_array($listener) ? $listener['name'] ?? null : $listener;
            if (is_string($name) && $name !== '') {
                $names[] = str_ends_with($name, '@handle') ? substr($name, 0, -strlen('@handle')) : $name;
            }
        }

        return $names;
    }
}
