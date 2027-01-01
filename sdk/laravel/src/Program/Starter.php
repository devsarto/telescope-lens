<?php

namespace Lens\Laravel\Program;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Process\PhpExecutableFinder;

/** The text for what starts lensd, and starts it again when it stops: lensd leaves that to others. */
final class Starter
{
    public const WAYS = ['systemd', 'supervisor', 'scheduler'];

    /** @param string $application its folder, by a path that stays right after a deploy */
    public function __construct(private readonly string $application, private readonly string $user) {}

    /**
     * Deploy tools give each release its own folder and a link to the newest, such as "current". Null when the
     * application is in such a folder and no link to it is found.
     */
    public static function stablePath(string $application): ?string
    {
        $places = [(string) getenv('PWD'), ...glob(dirname($application, 2) . '/*') ?: [], ...glob(dirname($application) . '/*') ?: []];
        foreach ($places as $place) {
            if (is_link($place) && realpath($place) === realpath($application)) {
                return $place;
            }
        }

        return basename(dirname($application)) === 'releases' ? null : $application;
    }

    public function text(string $way): string
    {
        return match ($way) {
            'systemd'    => $this->systemd(),
            'supervisor' => $this->supervisor(),
            'scheduler'  => $this->scheduler(),
            default      => throw new InvalidArgumentException($way),
        };
    }

    /** RestartSec and StartLimitIntervalSec: it tries again for ever, and not too often. */
    private function systemd(): string
    {
        $name    = $this->name();
        $path    = str_replace('%', '%%', $this->application);
        $command = str_replace(['%', '$'], ['%%', '$$'], $this->php());

        return <<<TEXT
            Put this in /etc/systemd/system/{$name}.service:

            [Unit]
            Description=Lens for {$path}
            StartLimitIntervalSec=0

            [Service]
            User={$this->user}
            WorkingDirectory={$path}
            ExecStart="{$command}" artisan lens:start
            Restart=always
            RestartSec=2

            [Install]
            WantedBy=multi-user.target

            Then run:

            sudo systemctl daemon-reload
            sudo systemctl enable --now {$name}
            systemctl status {$name}
            TEXT;
    }

    /**
     * startretries: Supervisor gives up after 3 by default. It waits one second longer each time, so this is days.
     * The two "asgroup" are for a PHP without pcntl, which stays between Supervisor and lensd.
     */
    private function supervisor(): string
    {
        $name    = $this->name();
        $path    = str_replace('%', '%%', $this->application);
        $command = str_replace('%', '%%', $this->php());

        return <<<TEXT
            Put this in /etc/supervisor/conf.d/{$name}.conf (on some systems /etc/supervisord.d/{$name}.ini):

            [program:{$name}]
            command="{$command}" artisan lens:start
            directory={$path}
            user={$this->user}
            autostart=true
            autorestart=true
            startretries=1000
            stopasgroup=true
            killasgroup=true
            redirect_stderr=true
            stdout_logfile=/var/log/{$name}.log
            stdout_logfile_maxbytes=1MB

            Then run:

            sudo supervisorctl reread
            sudo supervisorctl update
            sudo supervisorctl status {$name}
            TEXT;
    }

    private function scheduler(): string
    {
        $cron = '* * * * * cd ' . escapeshellarg($this->application) . ' && ' . escapeshellarg($this->php()) . ' artisan schedule:run >> /dev/null 2>&1';

        return <<<TEXT
            Add this line to routes/console.php:

            \\Illuminate\\Support\\Facades\\Schedule::command('lens:start --background')->everyMinute()->evenInMaintenanceMode();

            Laravel's scheduler must run every minute, as the user {$this->user}. If it does not yet, add this line with "crontab -e" as that user:

            {$cron}
            TEXT;
    }

    private function name(): string
    {
        $folder = basename($this->application);

        return 'lens-' . (Str::slug($folder === 'current' ? basename(dirname($this->application)) : $folder) ?: 'app');
    }

    private function php(): string
    {
        return (new PhpExecutableFinder)->find(false) ?: '/usr/bin/php';
    }
}
