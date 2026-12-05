<?php

namespace App\Console\Commands;

use App\Contracts\SmsSender;
use App\Services\Sms\Msg91SmsSender;
use Illuminate\Console\Command;
use Throwable;

/**
 * What state the SMS gateway is actually in.
 *
 * The sibling of nexmile:payments-doctor, written for the same reason and
 * against a worse failure. A misconfigured payment gateway is at least
 * visible — somebody cannot pay and says so. A misconfigured SMS gateway
 * means nobody can sign in at all, and the API reports success the whole
 * time, because from the application's side writing a code to a log file
 * and handing one to an operator look identical.
 *
 * Read-only unless --to is given, and it prints no secret: the auth key is
 * reported as set or missing, with its length, never its value.
 */
class SmsDoctorCommand extends Command
{
    protected $signature = 'nexmile:sms-doctor {--to= : send a real test message to this 10-digit mobile}';

    protected $description = 'Report the SMS gateway configuration, and optionally send a test message';

    public function handle(): int
    {
        $this->components->info('SMS gateway');

        $driver = (string) config('sms.driver');

        $this->components->twoColumnDetail('SMS_DRIVER', $driver);
        $this->components->twoColumnDetail('Environment', app()->environment());
        $this->components->twoColumnDetail('SMS_SENDER_ID', (string) config('sms.from'));

        /*
         * Resolved rather than read from config. The binding is what decides
         * at runtime, and config and binding disagreeing is most of what
         * this command exists to catch.
         */
        try {
            $bound = app(SmsSender::class);
        } catch (Throwable $e) {
            $this->components->twoColumnDetail('Bound class', '<fg=red>REFUSED</>');
            $this->newLine();
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $real = $bound instanceof Msg91SmsSender;

        $this->components->twoColumnDetail(
            'Bound class',
            ($real ? '<fg=green>' : '<fg=yellow>').get_class($bound).'</>',
        );

        $this->newLine();
        $this->components->info('MSG91');

        $key = (string) (config('sms.providers.msg91.key') ?? '');
        $template = (string) (config('sms.providers.msg91.template_id') ?? '');

        $this->components->twoColumnDetail(
            'MSG91_AUTH_KEY',
            $key === ''
                ? '<fg=red>MISSING</>'
                : '<fg=green>set</> ('.mb_strlen($key).' characters)',
        );

        // Not a secret — it identifies a template, and it is printed on the
        // MSG91 dashboard beside the sample code.
        $this->components->twoColumnDetail(
            'MSG91_TEMPLATE_ID',
            $template === '' ? '<fg=red>MISSING</>' : $template,
        );

        $this->components->twoColumnDetail('Endpoint', (string) config('sms.providers.msg91.url'));

        $this->newLine();
        $this->components->info('Template variables');

        /*
         * The quiet one. A code mapped to a blank the template does not
         * have, or mapped to nothing at all, fails every message — and the
         * name is whatever was typed into the MSG91 dashboard months ago.
         */
        foreach ((array) config('sms.providers.msg91.variables') as $name => $blank) {
            $this->components->twoColumnDetail(
                $name,
                $blank === '' || $blank === null
                    ? '<fg=gray>not sent</>'
                    : '<fg=green>'.$blank.'</>',
            );
        }

        if (! $real) {
            $this->newLine();
            $this->components->warn(
                'No code will reach a phone with this driver. Customers cannot sign in.'
            );
        }

        $to = $this->option('to');

        if ($to === null) {
            return self::SUCCESS;
        }

        return $this->sendTest($bound, (string) $to);
    }

    /**
     * Send one real message.
     *
     * The code is printed before it is sent, because the only useful
     * question afterwards is whether the thing that arrived is the thing
     * that was sent — a different code means the template is filling its
     * blank from somewhere else.
     */
    private function sendTest(SmsSender $sender, string $to): int
    {
        $code = (string) random_int(100000, 999999);
        $minutes = (int) ceil(config('otp.ttl_seconds') / 60);

        $this->newLine();
        $this->components->info('Sending a test message');
        $this->components->twoColumnDetail('Code sent', $code);

        try {
            $sender->send(
                $to,
                "{$code} is your Nexmile verification code. Valid for {$minutes} minutes. Do not share it with anyone.",
                ['code' => $code, 'minutes' => $minutes],
            );
        } catch (Throwable $e) {
            $this->newLine();
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->components->info('MSG91 accepted the message.');
        $this->components->warn('Accepted is not delivered — check the handset.');

        return self::SUCCESS;
    }
}
