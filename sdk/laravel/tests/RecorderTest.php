<?php

namespace Lens\Laravel\Tests;

use Lens\Inbox;
use Lens\Laravel\Errors;
use Lens\Laravel\Recorder;
use RuntimeException;

final class RecorderTest extends TestCase
{
    public function test_what_began_inside_ends_with_it(): void
    {
        $recorder = new Recorder(new Inbox($this->inbox), new Errors(base_path()));
        $outer    = $recorder->begin(['kind' => 'job', 'name' => 'outer']);
        $inner    = $recorder->begin(['kind' => 'job', 'name' => 'inner']);
        $recorder->finish($outer, 'ok');
        $recorder->finish($inner, 'ok');   // too late
        $recorder->stop();
        self::assertSame('outer', $this->message()['name']);

        $recorder->error(new RuntimeException('after it'));   // and nothing that is over gets it
        self::assertSame('error', $this->message()['kind']);
    }
}
