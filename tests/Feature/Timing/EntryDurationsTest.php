<?php

use DevSarto\TelescopeLens\Services\Timing\EntryDurations;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

afterEach(function () {
    Telescope::$updatesQueue = [];
    Telescope::stopRecording();
});

function commandEntry(string $name): IncomingEntry
{
    return IncomingEntry::make(['command' => $name, 'exit_code' => 0])->type(EntryType::COMMAND);
}

it('puts a measured duration on each command entry before Telescope stores it', function () {
    $input = new ArrayInput([]);
    event(new CommandStarting('reports:daily', $input, new NullOutput()));
    event(new CommandStarting('cache:clear', $input, new NullOutput()));   // nested, finishes first
    usleep(20_000);
    event(new CommandFinished('cache:clear', $input, new NullOutput(), 0));
    event(new CommandFinished('reports:daily', $input, new NullOutput(), 0));

    $outer = commandEntry('reports:daily');
    $inner = commandEntry('cache:clear');
    $keep = collect(Telescope::$filterBatchUsing)->every->__invoke(collect([$inner, $outer]));

    expect($keep)->toBeTrue()
        ->and($inner->content['duration'])->toBeGreaterThanOrEqual(20)
        ->and($outer->content['duration'])->toBeGreaterThanOrEqual($inner->content['duration']);
});

it('registers its batch filter once, however often the application boots', function () {
    $this->app->make(EntryDurations::class)->register($this->app['events']);
    $this->app->make(EntryDurations::class)->register($this->app['events']);

    $ours = collect(Telescope::$filterBatchUsing)->filter(fn ($f) => (new ReflectionFunction($f))->getClosureScopeClass()?->getName() === EntryDurations::class);

    expect($ours)->toHaveCount(1);
});

it('leaves commands it did not time alone, and forgets leftovers after each store', function () {
    $input = new ArrayInput([]);
    event(new CommandStarting('ignored:by-telescope', $input, new NullOutput()));
    event(new CommandFinished('ignored:by-telescope', $input, new NullOutput(), 0));

    $durations = $this->app->make(EntryDurations::class);
    $other = commandEntry('never:started');
    $durations->timeCommands(collect([$other]));
    $later = commandEntry('ignored:by-telescope');
    $durations->timeCommands(collect([$later]));

    expect($other->content)->not->toHaveKey('duration')
        ->and($later->content)->not->toHaveKey('duration');
});

it('records a queued job\'s run time on its Telescope job entry', function () {
    $this->app->instance(\Laravel\Telescope\Contracts\EntriesRepository::class,
        new \Laravel\Telescope\Storage\DatabaseEntriesRepository('testing', 1000));
    $entry = \DevSarto\TelescopeLens\Tests\Fixtures\TelescopeEntryFactory::new()->type('job')
        ->content(['name' => 'App\\Jobs\\SendInvoice', 'status' => 'pending'])->create();
    Telescope::startRecording();
    $job = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
    $job->shouldReceive('payload')->andReturn(['telescope_uuid' => $entry->uuid]);

    event(new JobProcessing('redis', $job));
    usleep(15_000);
    event(new JobProcessed('redis', $job));
    Telescope::store($this->app->make(\Laravel\Telescope\Contracts\EntriesRepository::class));

    $content = json_decode(\Illuminate\Support\Facades\DB::table('telescope_entries')->where('uuid', $entry->uuid)->value('content'), true);
    expect($content['duration'])->toBeGreaterThanOrEqual(15);
});
