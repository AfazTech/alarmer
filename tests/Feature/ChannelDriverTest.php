<?php

namespace Tests\Feature;

use App\Modules\Delivery\Application\ChannelRegistry;
use App\Modules\Delivery\Domain\GatewayTransport;
use App\Modules\Delivery\Domain\JsonTransport;
use App\Modules\Delivery\Domain\Outcome;
use App\Modules\Delivery\Domain\Provider;
use App\Modules\Templates\Domain\Renderer;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ChannelDriverTest extends TestCase
{
    public function test_telegram_and_webhook_drivers_with_fake_http(): void
    {
        $transport = new class implements JsonTransport
        {
            public array $calls = [];

            public function post(string $url, array $body, string $deliveryId, bool $telegram = false): Outcome
            {
                $this->calls[] = [$url, $body, $deliveryId, $telegram];

                return new Outcome('accepted', providerId: 'test');
            }
        };
        $this->app->instance(JsonTransport::class, $transport);
        $registry = app(ChannelRegistry::class);
        $payload = ['alert_id' => 'test-alert', 'event' => ['severity' => 'critical', 'title' => 'BGP down', 'message' => 'Peer down']];
        $telegram = $registry->configuration('telegram', ['target' => '-12345', 'token' => '123456:'.str_repeat('x', 30)]);
        $provider = app(Provider::class);
        $this->assertSame('accepted', $provider->send('telegram', $telegram, $payload, 'test-delivery')->state);
        $this->assertSame('-12345', $transport->calls[0][1]['chat_id']);
        $this->assertStringContainsString('BGP down', $transport->calls[0][1]['text']);
        $this->assertTrue($transport->calls[0][3]);
        $webhook = $registry->configuration('webhook', ['target' => 'https://example.invalid/alerts']);
        $this->assertSame('accepted', $provider->send('webhook', $webhook, $payload, 'webhook-delivery')->state);
        $this->assertSame(['https://example.invalid/alerts', $payload, 'webhook-delivery', false], $transport->calls[1]);
    }

    public function test_bale_uses_its_own_bot_endpoint(): void
    {
        $transport = new class implements JsonTransport
        {
            public array $calls = [];

            public function post(string $url, array $body, string $deliveryId, bool $telegram = false): Outcome
            {
                $this->calls[] = [$url, $body, $deliveryId, $telegram];

                return new Outcome('accepted', providerId: 'bale-test');
            }
        };
        $this->app->instance(JsonTransport::class, $transport);
        $token = '123456:'.str_repeat('x', 30);
        $config = app(ChannelRegistry::class)->configuration('bale', ['target' => '-12345', 'token' => $token]);
        $result = app(Provider::class)->send('bale', $config, ['event' => ['title' => 'Link down', 'severity' => 'critical'], 'alert_id' => 'a1'], 'delivery-1');
        $this->assertSame('accepted', $result->state);
        $this->assertSame('https://tapi.bale.ai/bot'.$token.'/sendMessage', $transport->calls[0][0]);
        $this->assertSame('-12345', $transport->calls[0][1]['chat_id']);
        $this->assertTrue($transport->calls[0][3]);
    }

    public function test_gateway_channels_use_authenticated_contract_and_channel_bounds(): void
    {
        $transport = new class implements GatewayTransport
        {
            public array $calls = [];

            public function postGateway(string $url, string $token, array $body, string $deliveryId): Outcome
            {
                $this->calls[] = [$url, $token, $body, $deliveryId];

                return new Outcome('accepted', providerId: 'gateway-test');
            }
        };
        $this->app->instance(GatewayTransport::class, $transport);
        $registry = app(ChannelRegistry::class);
        $caps = $registry->capabilities();
        $this->assertCount(7, $caps);
        $payload = ['event' => ['title' => 'Link down', 'severity' => 'critical'], 'alert_id' => 'a1', 'rendered' => ['body' => 'Network incident']];
        $token = str_repeat('x', 32);
        foreach (['sms' => '+12025550123', 'call' => '+12025550123', 'push' => 'device-1'] as $channel => $target) {
            $config = $registry->configuration($channel, ['endpoint' => 'https://gateway.example.invalid/send', 'token' => $token, 'target' => $target]);
            $result = app(Provider::class)->send($channel, $config, $payload, 'delivery-'.$channel);
            $this->assertSame('accepted', $result->state);
            $this->assertSame(['https://gateway.example.invalid/send', $token, ['schema_version' => '1.0', 'channel' => $channel, 'delivery_id' => 'delivery-'.$channel, 'target' => $target, 'message' => 'Network incident'], 'delivery-'.$channel], end($transport->calls));
            $this->assertTrue($caps[$channel]['receipts']);
            $this->assertSame(['body' => 'Link down'], Renderer::render([$channel => '{{ event.title }}'], $channel, $payload));
            $oversize = array_replace($payload, ['rendered' => ['body' => str_repeat('x', $caps[$channel]['max_body'] + 1)]]);
            $this->assertSame('permanent_failure', app(Provider::class)->send($channel, $config, $oversize, 'oversize')->state);
        }
        $this->assertCount(3, $transport->calls);
    }

    public function test_gateway_configuration_rejects_bad_endpoint_token_and_recipient(): void
    {
        $registry = app(ChannelRegistry::class);
        $base = ['endpoint' => 'https://gateway.example.invalid/send', 'token' => str_repeat('x', 32), 'target' => '+12025550123'];
        foreach ([['endpoint' => 'http://example.invalid'], ['endpoint' => 'https://127.0.0.1/send'], ['token' => "bad\r\nheader"], ['target' => 'local-number']] as $invalid) {
            try {
                $registry->configuration('sms', array_replace($base, $invalid));
                $this->fail('Invalid configuration accepted.');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_email_driver_uses_configured_smtp_and_safe_subject(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.invalid', 'mail.from.address' => 'sender@example.invalid']);
        $message = new class
        {
            public array $fields = [];

            public function to(string $address): self
            {
                $this->fields['to'] = $address;

                return $this;
            }

            public function from(string $from): self
            {
                $this->fields['from'] = $from;

                return $this;
            }

            public function subject(string $subject): self
            {
                $this->fields['subject'] = $subject;

                return $this;
            }
        };
        $mailer = new class($message)
        {
            public string $body = '';

            public function __construct(private object $message) {}

            public function raw(string $text, callable $configure): object
            {
                $this->body = $text;
                $configure($this->message);

                return $this->message;
            }
        };
        Mail::swap(new class($mailer)
        {
            public function __construct(private object $mailer) {}

            public function mailer(string $name): object
            {
                if (! in_array($name, ['smtp', 'noc'], true)) {
                    throw new \LogicException('Unexpected mailer.');
                }

                return $this->mailer;
            }
        });
        $payload = ['alert_id' => 'test', 'event' => ['severity' => 'warning', 'title' => "Test\r\nSubject"]];
        $outcome = app(Provider::class)->send('email', ['target' => 'recipient@example.invalid'], $payload, 'test');
        $this->assertSame('accepted', $outcome->state);
        $this->assertSame(['from' => config('mail.from.address'), 'to' => 'recipient@example.invalid', 'subject' => 'Test  Subject'], $message->fields);
        $this->assertStringContainsString('Alert: test', $mailer->body);
        config(['mail.mailers.noc' => ['transport' => 'smtp', 'host' => 'smtp.example.invalid']]);
        $outcome = app(Provider::class)->send('email', ['target' => 'recipient@example.invalid', 'mailer' => 'noc', 'from' => 'noc@example.invalid'], $payload, 'test');
        $this->assertSame('accepted', $outcome->state);
        $this->assertSame('noc@example.invalid', $message->fields['from']);
    }
}
