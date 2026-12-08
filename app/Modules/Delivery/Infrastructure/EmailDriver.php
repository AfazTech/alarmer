<?php

namespace App\Modules\Delivery\Infrastructure;

use App\Modules\Delivery\Application\ChannelRegistry;
use App\Modules\Delivery\Domain\ChannelDriver;
use App\Modules\Delivery\Domain\Outcome;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

final class EmailDriver implements ChannelDriver
{
    public function channel(): string
    {
        return 'email';
    }

    public function capabilities(): array
    {
        return ['provider' => 'installation_smtp', 'target' => 'email_address', 'max_body' => 16384, 'authentication' => 'installation', 'inbound' => false, 'interactive' => true, 'receipts' => false, 'test_mode' => 'verification_probe'];
    }

    public function configuration(array $input): array
    {
        if (! filter_var($input['target'], FILTER_VALIDATE_EMAIL) || strlen($input['target']) > 254) {
            throw ValidationException::withMessages(['target' => 'Invalid email address.']);
        }

        return ['target' => $input['target']];
    }

    public function send(array $configuration, array $payload, string $deliveryId): Outcome
    {
        // SMTP is installation-managed; tenant-controlled SMTP servers are not allowed.
        $mailer = $configuration['mailer'] ?? 'smtp';
        $from = $configuration['from'] ?? config('mail.from.address');
        if ((! isset($configuration['mailer']) && config('mail.default') !== 'smtp') || config('mail.mailers.'.$mailer.'.transport') !== 'smtp' || ! config('mail.mailers.'.$mailer.'.host') || ! $from) {
            return new Outcome('permanent_failure', 'smtp_not_configured');
        }
        try {
            $message = Mail::mailer($mailer)->raw(ChannelRegistry::message($payload), function ($message) use ($configuration, $payload, $from): void {
                $message->from($from);
                $message->to($configuration['target'])->subject(str_replace(["\r", "\n"], ' ', ($payload['rendered']['subject'] ?? ((($payload['phase'] ?? null) === 'recovery' ? 'Resolved: ' : '').$payload['event']['title']))));
            });

            return $message ? new Outcome('accepted') : new Outcome('unknown', 'smtp_unconfirmed');
        } catch (Throwable) {
            return new Outcome('unknown', 'smtp_uncertain');
        }
    }
}
