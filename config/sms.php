<?php

return [

    /*
     * 'msg91' — a real gateway, over a DLT-registered template.
     * 'log'   — writes the message to the Laravel log. Default for local work
     *           and for the Flutter developer before a gateway exists.
     * 'null'  — silently discards. Used by the test suite.
     *
     * Add a provider by implementing App\Contracts\SmsSender and registering
     * it in AppServiceProvider.
     */
    'driver' => env('SMS_DRIVER', 'log'),

    'from' => env('SMS_SENDER_ID', 'NEXMLE'),

    'providers' => [

        'msg91' => [
            'key' => env('MSG91_AUTH_KEY'),
            'template_id' => env('MSG91_TEMPLATE_ID'),
            'url' => env('MSG91_URL', 'https://control.msg91.com/api/v5/flow'),
            'timeout_seconds' => (int) env('MSG91_TIMEOUT_SECONDS', 15),

            /*
             * Which blank in the DLT template each value fills.
             *
             * Configuration rather than code because MSG91 names these when
             * the template is created, and nothing in this repository can
             * work out what they were called. `var1` is the usual name of
             * the first one.
             *
             * An empty name means that value is not sent at all. `minutes`
             * defaults to empty because most OTP templates write the
             * validity period as fixed text, and sending a blank the
             * template does not have fails the whole message.
             */
            'variables' => [
                'code' => env('MSG91_VAR_CODE', 'var1'),
                'minutes' => env('MSG91_VAR_MINUTES', ''),
            ],
        ],

        'fast2sms' => [
            'key' => env('FAST2SMS_API_KEY'),
        ],

    ],

];
