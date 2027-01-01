<?php

namespace Lens\Laravel\Console;

use Illuminate\Console\Command;
use Lens\Laravel\Program\Lensd;
use Throwable;

/** lensd does the work, and also asks for the password: PHP never has it. */
final class UserCommand extends Command
{
    use NamesUsers;

    protected $signature = 'lens:user
        {email : Who can log in with it. Lens sends nothing to this address}';

    protected $description = 'Add a person who can log in to the Lens dashboard, or change a password';

    protected $help = 'It asks for the password twice. With --no-interaction it reads one line from standard input.';

    public function handle(): int
    {
        try {
            return $this->setPassword(new Lensd(config('lens')), $this->argument('email'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function setPassword(Lensd $lensd, string $email): int
    {
        if (! is_executable($lensd->program())) {
            $this->error("There is no program at {$lensd->program()} that this user can run. Run: php artisan lens:install");

            return self::FAILURE;
        }
        if ($lensd->owner() !== $this->me()) {
            $owner = $this->user($lensd->owner());
            $this->error("Lens belongs to {$owner} here, and only that user can write to its database. Run this instead:");
            $this->line("  sudo -u {$owner} php artisan lens:user " . escapeshellarg($email));
            $this->sayWithoutSudo('lens:user ' . escapeshellarg($email), $owner);

            return self::FAILURE;
        }
        if (($problem = $lensd->problem()) !== null) {
            $this->error($problem);

            return self::FAILURE;
        }
        if (! function_exists('proc_open')) {
            $this->error('PHP cannot start programs here. Run: php artisan lens:install. It says what to change.');

            return self::FAILURE;
        }
        if (! $lensd->hasUsers()) {
            $this->error("The program at {$lensd->program()} is an older one, without a dashboard. Run: php artisan lens:install");

            return self::FAILURE;
        }

        return $lensd->setPassword($email);
    }
}
