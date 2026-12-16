<?php

namespace DevSarto\TelescopeLens\Commands;

use DevSarto\TelescopeLens\Services\Integrations\TicketCreator;
use DevSarto\TelescopeLens\Services\Integrations\TicketDeliveries;
use Illuminate\Console\Command;

class ReconcileTicketsCommand extends Command
{
    protected $signature = 'telescope-lens:tickets:reconcile
        {id? : Delivery ID, omit to list uncertain writes}
        {--url= : Verified URL of an existing ticket}
        {--commented : The comment exists on the tracker}
        {--missing : Verified absent on the tracker, allow a future attempt}';

    protected $description = 'Resolve uncertain tracker writes locally after checking Jira or GitHub';

    public function handle(TicketDeliveries $deliveries, TicketCreator $tickets): int
    {
        $pending = $deliveries->records()->whereNull('result');
        if ($this->argument('id') === null) {
            $columns = ['id', 'issue_id', 'target', 'operation', 'started_at'];
            $this->table($columns, $pending->orderBy('id')->limit(100)->get($columns)->map(fn ($row) => (array) $row));

            return self::SUCCESS;
        }

        $url = (string) $this->option('url');
        $missing = $this->option('missing');
        $commented = $this->option('commented');
        if (! ctype_digit($this->argument('id')) || (int) $missing + (int) $commented + (int) ($url !== '') !== 1) {
            $this->error('Supply a delivery ID and exactly one of --url, --commented or --missing.');

            return self::INVALID;
        }

        $pending->where('id', $this->argument('id'))->where('started_at', '<', now()->subMinute());

        return $pending->getConnection()->transaction(function () use ($pending, $missing, $commented, $url, $tickets) {
            $row = (clone $pending)->lockForUpdate()->first();
            if (! $row) {
                $this->error('No matching pending delivery older than one minute.');

                return self::FAILURE;
            }

            if ($missing) {
                $pending->delete();
            } elseif ($commented && str_starts_with($row->operation, 'comment:')) {
                $pending->update(['result' => 'commented']);
            } elseif ($row->operation === 'create' && strlen($url) <= 500 && filter_var($url, FILTER_VALIDATE_URL)
                && parse_url($url, PHP_URL_SCHEME) === 'https' && TicketCreator::targetOf($url) === $row->target) {
                $pending->update(['result' => $url]);
                $tickets->link((int) $row->issue_id, $row->target, $url, 'reconcile');
            } else {
                $this->error('The action or ticket URL does not match this delivery.');

                return self::INVALID;
            }

            $this->info('Updated the local delivery record.');

            return self::SUCCESS;
        });
    }
}
