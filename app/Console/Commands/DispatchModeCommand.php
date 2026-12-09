<?php

namespace App\Console\Commands;

use App\Models\Merchant;
use Illuminate\Console\Command;

/**
 * Move one restaurant between board and push dispatch.
 *
 * The rollout tool. `DISPATCH_MODE` in the environment is the default for
 * everybody, and flipping it is a bet on a mechanism that has never run on
 * real orders; this moves one restaurant at a time, so the first day of push
 * dispatch is one kitchen and two riders rather than the whole city.
 *
 * Deliberately a command and not a merchant setting. A restaurant switching
 * itself to push would be running an experiment on riders nobody chose to
 * include — see the note in Merchant::$fillable.
 */
class DispatchModeCommand extends Command
{
    protected $signature = 'nexmile:dispatch-mode
                            {merchant? : Merchant id, or part of the business name}
                            {mode? : push, board, or default to follow DISPATCH_MODE}';

    protected $description = 'Show or set how riders are found for one restaurant';

    private const MODES = ['push', 'board', 'default'];

    public function handle(): int
    {
        $global = (string) config('dispatch.mode');

        $merchant = $this->argument('merchant');
        $mode = $this->argument('mode');

        if ($merchant === null) {
            return $this->report($global);
        }

        $found = $this->find((string) $merchant);

        if ($found === null) {
            return self::FAILURE;
        }

        if ($mode === null) {
            $this->line(sprintf(
                '%s: %s',
                $found->business_name,
                $this->describe($found->dispatch_mode, $global),
            ));

            return self::SUCCESS;
        }

        $mode = strtolower((string) $mode);

        if (! in_array($mode, self::MODES, true)) {
            $this->error('Mode must be one of: '.implode(', ', self::MODES).'.');

            return self::FAILURE;
        }

        /*
         * forceFill because dispatch_mode is deliberately not fillable: it is
         * an operations decision, and the merchant profile endpoint must not
         * be able to write it.
         */
        $found->forceFill(['dispatch_mode' => $mode === 'default' ? null : $mode])->save();

        $this->info(sprintf(
            '%s: %s',
            $found->business_name,
            $this->describe($found->dispatch_mode, $global),
        ));

        /*
         * Push dispatch with no queue worker is the one way to make an order
         * disappear: the first wave goes out, every timeout is a delayed job
         * that never runs, and the order sits in "finding a delivery partner"
         * with nobody looking at it. Worth saying out loud at the moment
         * somebody turns it on, rather than in a document.
         */
        if ($found->dispatch_mode === 'push' || ($found->dispatch_mode === null && $global === 'push')) {
            $this->newLine();
            $this->warn('Push dispatch needs a queue worker running. Check it before the next order:');
            $this->line('    systemctl is-active nexmile-worker');
        }

        return self::SUCCESS;
    }

    /** Everything that is not on the default, plus what the default is. */
    private function report(string $global): int
    {
        $this->line('DISPATCH_MODE (everybody not listed below): <info>'.$global.'</info>');

        $overridden = Merchant::query()
            ->whereNotNull('dispatch_mode')
            ->orderBy('business_name')
            ->get(['id', 'business_name', 'dispatch_mode']);

        if ($overridden->isEmpty()) {
            $this->newLine();
            $this->line('No restaurant is set individually.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->table(
            ['id', 'Restaurant', 'Mode'],
            $overridden->map(fn (Merchant $m) => [$m->id, $m->business_name, $m->dispatch_mode])->all(),
        );

        return self::SUCCESS;
    }

    /**
     * By id when the argument is a number, otherwise by name.
     *
     * Name matching is there because whoever runs this during a rollout knows
     * the restaurant, not its row id. Ambiguity is refused rather than
     * guessed: switching the wrong kitchen to push mid-service would send
     * offers for orders no rider is expecting.
     */
    private function find(string $needle): ?Merchant
    {
        if (ctype_digit($needle)) {
            $merchant = Merchant::find((int) $needle);

            if ($merchant === null) {
                $this->error('No merchant with id '.$needle.'.');
            }

            return $merchant;
        }

        $matches = Merchant::query()
            ->where('business_name', 'like', '%'.$needle.'%')
            ->orderBy('business_name')
            ->get(['id', 'business_name', 'dispatch_mode']);

        if ($matches->isEmpty()) {
            $this->error('No restaurant matching "'.$needle.'".');

            return null;
        }

        if ($matches->count() > 1) {
            $this->error('"'.$needle.'" matches '.$matches->count().' restaurants. Use the id:');

            foreach ($matches as $match) {
                $this->line('    '.$match->id.'  '.$match->business_name);
            }

            return null;
        }

        return $matches->first();
    }

    private function describe(?string $mode, string $global): string
    {
        return $mode === null
            ? 'following DISPATCH_MODE ('.$global.')'
            : $mode.' (set individually)';
    }
}
