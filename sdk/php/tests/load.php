<?php

// In a container of root.sh and two-users.sh the sources are in /src.
spl_autoload_register(static fn (string $class) => require '/src/' . substr($class, strlen('Lens\\')) . '.php');
