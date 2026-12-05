<?php

namespace App\Services\Sms;

use App\Contracts\SmsSender;
use Illuminate\Support\Facades\Log;

/**
 * Writes the message to the application log instead of sending it.
 *
 * Lets the whole OTP flow work end to end before an SMS account exists —
 * read the code from storage/logs/laravel.log.
 *
 * The variables are logged beside the sentence because they, not the
 * sentence, are what a real gateway receives. Seeing them here is the
 * cheapest way to notice that a template blank is unmapped before a
 * customer notices it as a code that never arrived.
 */
class LogSmsSender implements SmsSender
{
    public function send(string $phone, string $message, array $variables = []): void
    {
        Log::channel(config('logging.default'))->info('SMS (not sent — log driver)', [
            'to' => $phone,
            'message' => $message,
            'variables' => $variables,
        ]);
    }
}
