<?php

namespace App\Services\Sms;

use App\Contracts\SmsSender;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Sends through MSG91, over a DLT-registered template.
 *
 * The thing worth understanding before reading the code: **this class does
 * not send the sentence it is given.** Indian operators only carry text that
 * matches a template registered with the DLT registry, so MSG91 takes a
 * template id and the values that fill its blanks, and the wording itself
 * lives at MSG91 rather than in this repository.
 *
 * That has a consequence somebody will eventually be confused by. Editing
 * the message in OtpDelivery changes what the log driver prints and changes
 * nothing a customer sees. Changing what a customer sees means editing the
 * template in the MSG91 dashboard and re-approving it.
 *
 * Which blank each value fills is configuration, not code, because MSG91
 * names those blanks when the template is created and the names cannot be
 * derived from anything here.
 */
class Msg91SmsSender implements SmsSender
{
    /**
     * @param  array<string, string>  $variableNames  semantic name => template blank
     */
    public function __construct(
        private readonly string $key,
        private readonly string $templateId,
        private readonly string $url,
        private readonly int $timeout,
        private readonly array $variableNames,
    ) {}

    public function send(string $phone, string $message, array $variables = []): void
    {
        $recipient = ['mobiles' => $this->mobile($phone)];

        foreach ($variables as $name => $value) {
            $blank = $this->variableNames[$name] ?? '';

            /*
             * An unmapped value is dropped rather than guessed at. Most
             * OTP templates have exactly one blank, and sending a second
             * one MSG91 does not know about fails the whole message.
             */
            if ($blank === '') {
                continue;
            }

            $recipient[$blank] = (string) $value;
        }

        $response = Http::asJson()
            ->timeout($this->timeout)
            ->withHeaders([
                'accept' => 'application/json',
                'authkey' => $this->key,
            ])
            ->post($this->url, [
                'template_id' => $this->templateId,
                /*
                 * Without this MSG91 accepts the call and reports problems
                 * later, out of band — which for a login code is the same
                 * as losing them.
                 */
                'realTimeResponse' => 1,
                'recipients' => [$recipient],
            ]);

        if ($response->failed()) {
            throw new RuntimeException('MSG91 returned HTTP '.$response->status().': '.$this->reason($response));
        }

        /*
         * 200 is not success. An unapproved template, an empty balance and a
         * number MSG91 will not send to all come back as HTTP 200 with a
         * type of "error" in the body, so checking the status alone reports
         * a delivered code that was never sent.
         */
        if ($response->json('type') !== 'success') {
            throw new RuntimeException('MSG91 refused the message: '.$this->reason($response));
        }
    }

    /**
     * MSG91 puts the number into the right shape or refuses the batch, and
     * a number typed by a person arrives in three shapes.
     */
    private function mobile(string $phone): string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);
        $digits = (string) preg_replace('/^(?:0|91)(?=\d{10}$)/', '', $digits);

        /*
         * The number is deliberately absent from this message. It is a
         * customer's mobile and an exception goes to the log, which is read
         * by more people and kept longer than anything holding PII should
         * be.
         */
        if (preg_match('/^[6-9]\d{9}$/', $digits) !== 1) {
            throw new RuntimeException('Not a valid Indian mobile number.');
        }

        return '91'.$digits;
    }

    /**
     * Why MSG91 said no, safe to log.
     *
     * The auth key travels as a header and is never echoed in the body, so
     * what comes back here carries no secret.
     */
    private function reason(Response $response): string
    {
        $message = $response->json('message');

        if (is_string($message) && $message !== '') {
            return $message;
        }

        return mb_substr(trim($response->body()), 0, 200) ?: 'no reason given';
    }
}
