<?php

namespace App\Contracts;

interface SmsSender
{
    /**
     * Deliver a message to an Indian mobile number.
     *
     * The same message is passed twice, in two forms, because Indian SMS
     * works two ways at once. `$message` is the sentence a person reads, and
     * it is what the log driver prints. `$variables` is the same content as
     * named parts, because a DLT-registered gateway will not accept a
     * sentence at all — it accepts a template id and the values that fill
     * that template's blanks, with the wording held at the operator.
     *
     * A sender uses whichever form it needs and ignores the other.
     *
     * @param  string  $phone  10 digits, no country code
     * @param  array<string, string|int>  $variables  semantic names, e.g. ['code' => '482913']
     *
     * @throws \RuntimeException when the provider rejects the message
     */
    public function send(string $phone, string $message, array $variables = []): void;
}
