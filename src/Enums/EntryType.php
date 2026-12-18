<?php

namespace DevSarto\TelescopeLens\Enums;

/**
 * All known Telescope entry types, classified by their role in the batch hierarchy.
 *
 * PRIMARY types are top-level batch roots (shown in index/search responses).
 * HIDDEN (secondary) types are child entries only shown in batch-tree and sequence views.
 */
enum EntryType: string
{
    // ─── Primary (top-level) ─────────────────────────────────────────────────
    case Request       = 'request';
    case Exception     = 'exception';
    case Job           = 'job';
    case Command       = 'command';
    case Mail          = 'mail';
    case Notification  = 'notification';
    case Schedule      = 'schedule';
    case Event         = 'event';
    case ClientRequest = 'client_request';

    // ─── Secondary (batch/sequence only) ─────────────────────────────────────
    case Query  = 'query';
    case Log    = 'log';
    case Gate   = 'gate';
    case Model  = 'model';
    case Cache  = 'cache';
    case Redis  = 'redis';
    case View   = 'view';
    case Dump   = 'dump';
    case Span   = 'span';   // TelescopeLens::span(): a timed section inside a request, job or command

    public function isHidden(): bool
    {
        return match ($this) {
            self::Query, self::Log, self::Gate, self::Model,
            self::Cache, self::Redis, self::View, self::Dump, self::Span => true,
            default => false,
        };
    }

    public function isPrimary(): bool
    {
        return ! $this->isHidden();
    }

    /** @return string[] */
    public static function hiddenValues(): array
    {
        return array_values(array_map(
            fn (self $c) => $c->value,
            array_filter(self::cases(), fn (self $c) => $c->isHidden()),
        ));
    }

    /** @return string[] In batch-root priority order. */
    public static function primaryValues(): array
    {
        $priority = [
            self::Request->value, self::Job->value, self::Command->value,
            self::Schedule->value, self::Exception->value,
        ];

        $rest = array_values(array_map(
            fn (self $c) => $c->value,
            array_filter(self::cases(), fn (self $c) => $c->isPrimary() && ! in_array($c->value, $priority, true)),
        ));

        return array_merge($priority, $rest);
    }
}
