<?php

namespace Tests\Feature;

use App\Modules\Delivery\Application\ChannelRegistry;
use App\Modules\Delivery\Domain\JsonTransport;
use App\Modules\Delivery\Domain\Outcome;
use App\Modules\Delivery\Domain\Provider;
use Illuminate\Support\Facades\Mail;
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
                if ($name !== 'smtp') {
                    throw new \LogicException('Unexpected mailer.');
                }

                return $this->mailer;
            }
        });
        $payload = ['alert_id' => 'test', 'event' => ['severity' => 'warning', 'title' => "Test\r\nSubject"]];
        $outcome = app(Provider::class)->send('email', ['target' => 'recipient@example.invalid'], $payload, 'test');
        $this->assertSame('accepted', $outcome->state);
        $this->assertSame(['to' => 'recipient@example.invalid', 'subject' => 'Test  Subject'], $message->fields);
        $this->assertStringContainsString('Alert: test', $mailer->body);
    }
}
