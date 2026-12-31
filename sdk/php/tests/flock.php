<?php

namespace Lens;

use Lens\Tests\InboxTest;

/** Inbox calls this one instead of PHP's: a test can do something in the moment between opening and locking. */
function flock($file, int $operation): bool
{
    (InboxTest::$beforeLock)();

    return \flock($file, $operation);
}
