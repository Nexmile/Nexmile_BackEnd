<?php

namespace App\Console\Commands;

use App\Models\OrderMessage;
use Illuminate\Console\Command;

/**
 * Delete order chats past their retention period.
 *
 * The half of the feature that makes the other half defensible. A thread holds
 * a gate code, a floor number, who was home and who was not — personal detail
 * about where somebody lives, written by two people who needed it for twenty
 * minutes. Keeping it for years because deleting it was never scheduled is not
 * a decision anybody took; it is the absence of one.
 *
 * The order stays. Only the conversation goes: an order is a financial record
 * and lives far longer than the chat attached to it, which is why this deletes
 * rows rather than relying on a cascade.
 *
 * Deletes in chunks, for the same reason as the location trails — a single
 * DELETE across months of threads holds a lock long enough to be felt by people
 * mid-delivery, and this runs at night precisely so nobody notices it.
 */
class PruneOrderChatsCommand extends Command
{
    protected $signature = 'nexmile:prune-order-chats
                            {--days= : Override the configured retention period}
                            {--dry-run : Count what would go, delete nothing}';

    protected $description = 'Delete customer–rider order chats past their retention period';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?? config('chat.retention_days'));

        /*
         * Refused rather than read as "keep nothing". A typo in a cron entry
         * must not be the thing that wipes every transcript on the platform,
         * and a dispute two months old is exactly what these are kept for.
         */
        if ($days < 1) {
            $this->error('Retention must be at least one day. Got: '.$days);

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days)->startOfDay();

        $this->line('');
        $this->line("  Deleting chat messages sent before <options=bold>{$cutoff->toDateTimeString()}</> ({$days} days).");

        $total = OrderMessage::where('created_at', '<', $cutoff)->count();

        if ($total === 0) {
            $this->line('  <fg=green>Nothing to delete.</>');
            $this->line('');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->line("  <fg=yellow>{$total} message(s) would be deleted.</> Nothing was changed.");
            $this->line('');

            return self::SUCCESS;
        }

        $deleted = 0;

        // Bounded by the count taken above: people are still chatting while
        // this runs, and an unbounded loop would chase its own tail.
        while ($deleted < $total) {
            $batch = OrderMessage::where('created_at', '<', $cutoff)
                ->limit(1000)
                ->delete();

            if ($batch === 0) {
                break;
            }

            $deleted += $batch;
        }

        $this->line("  <fg=green;options=bold>Deleted {$deleted} message(s).</>");
        $this->line('');

        return self::SUCCESS;
    }
}
