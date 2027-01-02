<?php

namespace Lens\Laravel;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\InputInterface;
use WeakMap;

/** Follows artisan commands. One that another command calls with $this->call() is part of that one: Laravel does not tell. */
final class Commands
{
    private const NOT_RECORDED = [
        // They run until they are stopped. What they run is recorded.
        'queue:work', 'queue:listen', 'horizon', 'horizon:work', 'horizon:supervisor', 'schedule:run', 'schedule:work', 'schedule:finish',
        'octane', 'octane:*', 'serve', 'tinker', 'pail', 'reverb:start', 'pulse:work', 'pulse:check', 'inertia:start-ssr',
        // Composer and every deploy run them, often as another user and before the application is complete.
        'package:discover', 'vendor:publish', 'key:generate', 'storage:link', 'optimize', 'optimize:*', 'config:*', 'route:*', 'view:*', 'event:*',
        'lens:*', 'list', 'help', 'completion', '_complete', 'invoke-serialized-closure',
    ];

    /** @var WeakMap<InputInterface, Work> */
    private WeakMap $running;

    /** @param list<string> $ignore */
    public function __construct(private readonly Recorder $recorder, private readonly array $ignore)
    {
        $this->running = new WeakMap;
    }

    public function start(CommandStarting $event): void
    {
        if ($event->command !== '' && ! Str::is([...self::NOT_RECORDED, ...$this->ignore], $event->command)) {
            $this->running[$event->input] = $this->recorder->begin(['kind' => 'command', 'name' => $event->command, 'input' => self::given($event->input)]);
        }
    }

    public function finish(CommandFinished $event): void
    {
        $work = $this->running[$event->input] ?? null;
        if ($work === null) {
            return;
        }
        unset($this->running[$event->input]);
        $work->about['facts'] = ['exit_code' => $event->exitCode];
        $this->recorder->finish($work, $event->exitCode === 0 ? 'ok' : 'failed');
    }

    /** Its arguments and options, without the ones that are not used. */
    private static function given(InputInterface $input): array
    {
        $given = $input->getArguments();
        unset($given['command']);
        foreach ($input->getOptions() as $name => $value) {
            $given["--{$name}"] = $value;
        }

        // Artisan::call() gives the name of the command a second time, under a number.
        return array_filter($given, static fn (mixed $value, string|int $name): bool => is_string($name) && $value !== null && $value !== false && $value !== [], ARRAY_FILTER_USE_BOTH);
    }
}
