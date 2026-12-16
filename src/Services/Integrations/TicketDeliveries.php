<?php

namespace DevSarto\TelescopeLens\Services\Integrations;

use DevSarto\TelescopeLens\Traits\UsesTelescopeDatabase;
use Illuminate\Database\Query\Builder;

/**
 * Commit the claim before contacting the tracker. A null result means the
 * outcome is unknown, even if the worker died and its cache lock expired.
 */
final class TicketDeliveries
{
    use UsesTelescopeDatabase;

    public function records(): Builder
    {
        return $this->telescopeQuery('telescope_lens_ticket_deliveries')->useWritePdo();
    }

    /** Writes whose outcome is unknown: someone must check the tracker and run tickets:reconcile. */
    public function uncertain(): Builder
    {
        return $this->records()->whereNull('result');
    }

    public function deliver(int $issueId, string $target, string $operation, \Closure $send): string
    {
        if ($this->records()->getConnection()->transactionLevel() > 0) {
            throw new \RuntimeException('Ticket delivery must run after the Telescope database transaction commits.');
        }

        $key = ['issue_id' => $issueId, 'target' => $target, 'operation' => $operation];
        $claimed = $this->records()->insertOrIgnore($key + ['started_at' => now()]);
        $record = $this->records()->where($key)->first();
        if (! $record) {
            throw new \RuntimeException('Could not reserve ticket delivery.');
        }
        if ($record->result !== null) {
            return $record->result;
        }

        $pending = $this->records()->where('id', $record->id)->whereNull('result');
        $uncertain = "Check the tracker before retrying delivery {$record->id}. Use telescope-lens:tickets:reconcile.";
        if (! $claimed) {
            throw new \RuntimeException($uncertain);
        }

        try {
            $result = $send();
            if ($pending->update(['result' => $result]) !== 1) {
                throw new \RuntimeException('Delivery record changed.');
            }
        } catch (TicketRejected $e) {
            $pending->delete();
            throw $e;
        } catch (\Throwable $e) {
            // Never re-POST on a timeout, malformed success or lost database connection.
            throw new \RuntimeException($uncertain, previous: $e);
        }

        return $result;
    }
}
