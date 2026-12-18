<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Notifications;

use CorrelateOps\LaravelPhp\Alerts\MonitorRule;
use CorrelateOps\LaravelPhp\EventDelivery;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/** @internal */
final class SendNotifications extends Command
{
    protected $signature = 'correlateops:notify {--status : Show stored counts without sending anything}';

    protected $description = 'Send up to ten due local Alert notifications';

    public function handle(NotificationOutbox $outbox, WebhookClient $client, EventDelivery $delivery): int
    {
        $status = $this->option('status');
        $config = $this->laravel['config'];
        try {
            $invalid = false;
            try {
                $destination = WebhookDestination::configured($config);
            } catch (InvalidArgumentException) {
                $destination = null;
                $invalid = true;
                $this->error('Invalid Alert webhook configuration. Check '.implode(' and ', WebhookDestination::invalidVariables($config)).'.');
                $this->line('Refresh cached configuration and restart long-running processes. Failed openings are final. Restore the original URL to resume paused deliveries before expiry.');
            }
            if ($status && ! $invalid) {
                $this->info($destination === null ? 'Webhook disabled' : 'Webhook enabled');
            }
            if (! $status && $destination === null && $config->get('correlateops.driver') !== 'local') {
                $this->info('Alert notifications are disabled.');

                return self::SUCCESS;
            }
            if ($status) {
                $summary = $delivery->withoutReporting($outbox->summary(...));
                $counts = $summary['counts'];
                if (! $summary['legacyOutbox'] && WebhookDestination::enabled($config)) {
                    $invalid = true;
                    $this->error('Missing notification outbox. Review php artisan correlateops:install --plan, install the missing tables and rerun php artisan correlateops:signals.');
                }
            } else {
                $counts = $delivery->withoutReporting(static fn () => $outbox->dispatch($destination, $client));
            }
        } catch (Throwable) {
            $this->error('Check local storage, the notification migration and Alert webhook configuration.');

            return self::FAILURE;
        }
        $this->line($status ? 'Stored notifications' : 'Notifications processed this run');
        foreach (['pending', 'processing', 'sent', 'cancelled', 'failed'] as $state) {
            $this->line(ucfirst($state).' '.($counts[$state] ?? 0));
        }

        if ($status) {
            foreach ($summary['channels'] as $channel => $totals) {
                $this->line(sprintf('%s · %d pending · %d processing · %d accepted · %d failed · %d cancelled',
                    MonitorRule::CHANNELS[$channel] ?? 'Other', $totals['pending'] ?? 0, $totals['processing'] ?? 0,
                    $totals['sent'] ?? 0, $totals['failed'] ?? 0, $totals['cancelled'] ?? 0));
                if (isset($totals['paused']) || isset($totals['expired']) || isset($totals['changed'])) {
                    $this->warn(sprintf('  Includes %d paused · %d expired · %d changed destination',
                        $totals['paused'] ?? 0, $totals['expired'] ?? 0, $totals['changed'] ?? 0));
                }
                if (isset($totals['unconfigured'])) {
                    $this->warn("  {$totals['unconfigured']} failed at opening. No retry. Repair applies to new openings.");
                }
                if (isset($totals['sender_config'])) {
                    $this->warn("  {$totals['sender_config']} failed during delivery. Check the PHP cURL extension on the sender.");
                }
            }
            if (! ChannelDestination::configured($config, 'email')) {
                $this->line('Email unavailable. Set CORRELATEOPS_ALERT_EMAIL for one recipient.');
            } else {
                foreach (ChannelDestination::emailWarnings($config) as $warning) {
                    $this->warn($warning);
                }
                $this->line('Sent email was accepted by the mailer. Inbox delivery depends on the mail service.');
            }
        }

        return $invalid || (! $status && ! empty($counts['failed'])) ? self::FAILURE : self::SUCCESS;
    }
}
