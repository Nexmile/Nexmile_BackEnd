<?php

namespace Tests\Feature;

use App\Contracts\SmsSender;
use App\Services\Sms\LogSmsSender;
use App\Services\Sms\Msg91SmsSender;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class Msg91SmsTest extends TestCase
{
    private function sender(array $variableNames = ['code' => 'var1', 'minutes' => '']): Msg91SmsSender
    {
        return new Msg91SmsSender(
            key: 'test-auth-key',
            templateId: '6b13f07035b43f77350f7a03',
            url: 'https://control.msg91.com/api/v5/flow',
            timeout: 15,
            variableNames: $variableNames,
        );
    }

    private function accepted(): void
    {
        Http::fake([
            'control.msg91.com/*' => Http::response(['message' => 'ok', 'type' => 'success'], 200),
        ]);
    }

    public function test_it_sends_the_template_id_the_number_and_the_code(): void
    {
        $this->accepted();

        $this->sender()->send('9000000001', 'ignored sentence', ['code' => '482913', 'minutes' => 5]);

        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return $body['template_id'] === '6b13f07035b43f77350f7a03'
                && $body['recipients'][0]['mobiles'] === '919000000001'
                && $body['recipients'][0]['var1'] === '482913';
        });
    }

    public function test_the_auth_key_travels_as_a_header_and_never_in_the_body(): void
    {
        $this->accepted();

        $this->sender()->send('9000000001', 'x', ['code' => '482913']);

        Http::assertSent(function (Request $request) {
            return $request->header('authkey') === ['test-auth-key']
                && ! str_contains($request->body(), 'test-auth-key');
        });
    }

    /**
     * A blank the template does not have fails the whole message, so a value
     * with no name configured is dropped rather than guessed at.
     */
    public function test_an_unmapped_variable_is_not_sent(): void
    {
        $this->accepted();

        $this->sender()->send('9000000001', 'x', ['code' => '482913', 'minutes' => 5]);

        Http::assertSent(function (Request $request) {
            return ! array_key_exists('minutes', $request->data()['recipients'][0])
                && ! array_key_exists('var2', $request->data()['recipients'][0]);
        });
    }

    public function test_it_sends_the_validity_period_when_the_template_has_a_blank_for_it(): void
    {
        $this->accepted();

        $this->sender(['code' => 'var1', 'minutes' => 'var2'])
            ->send('9000000001', 'x', ['code' => '482913', 'minutes' => 5]);

        Http::assertSent(fn (Request $request) => $request->data()['recipients'][0]['var2'] === '5');
    }

    /**
     * The one that matters most. MSG91 answers an unapproved template or an
     * empty balance with HTTP 200, so a sender that checks only the status
     * reports a code it never sent.
     */
    public function test_it_fails_on_an_error_body_despite_http_200(): void
    {
        Http::fake([
            'control.msg91.com/*' => Http::response(
                ['message' => 'template not approved', 'type' => 'error'],
                200,
            ),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('template not approved');

        $this->sender()->send('9000000001', 'x', ['code' => '482913']);
    }

    public function test_it_fails_on_an_http_error(): void
    {
        Http::fake(['control.msg91.com/*' => Http::response('gateway down', 502)]);

        $this->expectException(RuntimeException::class);

        $this->sender()->send('9000000001', 'x', ['code' => '482913']);
    }

    #[DataProvider('shapesOfTheSameNumber')]
    public function test_it_normalises_how_a_person_typed_the_number(string $typed): void
    {
        $this->accepted();

        $this->sender()->send($typed, 'x', ['code' => '482913']);

        Http::assertSent(fn (Request $request) => $request->data()['recipients'][0]['mobiles'] === '919000000001');
    }

    public static function shapesOfTheSameNumber(): array
    {
        return [
            'plain ten digits' => ['9000000001'],
            'with a leading zero' => ['09000000001'],
            'with the country code' => ['919000000001'],
            'spaced and punctuated' => ['+91 90000 00001'],
        ];
    }

    public function test_it_refuses_a_number_that_is_not_an_indian_mobile(): void
    {
        $this->accepted();

        try {
            $this->sender()->send('12345', 'x', ['code' => '482913']);
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $e) {
            // The number is a customer's and must not reach the log.
            $this->assertStringNotContainsString('12345', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_the_log_driver_is_bound_outside_production(): void
    {
        config(['sms.driver' => 'log']);

        $this->assertInstanceOf(LogSmsSender::class, app(SmsSender::class));
    }

    /**
     * The silent failure this whole arrangement exists to prevent: a
     * production server writing every login code to a file nobody reads,
     * while the API answers 200 and the app says "code sent".
     */
    public function test_the_log_driver_refuses_to_bind_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['sms.driver' => 'log']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('refuses to run in production');

        app(SmsSender::class);
    }

    public function test_msg91_refuses_to_bind_without_a_key(): void
    {
        config([
            'sms.driver' => 'msg91',
            'sms.providers.msg91.key' => '',
            'sms.providers.msg91.template_id' => 'abc123',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MSG91_AUTH_KEY');

        app(SmsSender::class);
    }

    public function test_an_unknown_driver_is_an_error_rather_than_a_quiet_fallback(): void
    {
        config(['sms.driver' => 'twilio']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unknown SMS_DRIVER');

        app(SmsSender::class);
    }
}
