<?php

declare(strict_types=1);

namespace Nvl\Payments\Console\Commands;

use Illuminate\Console\Command;
use Nvl\Payments\Services\PaymentsDoctor;

/**
 * Renders the package-owned read-only installation diagnostics.
 *
 * @internal
 */
final class PaymentsDoctorCommand extends Command
{
    protected $signature = 'nvl:payments:doctor {--strict} {--stripe} {--format=text} {--json : Shorthand for --format=json}';

    protected $description = 'Check local Payments configuration, schema, and webhook readiness';

    /** Report local readiness without contacting Stripe or printing configuration values. */
    public function handle(PaymentsDoctor $doctor): int
    {

        $format = (bool) $this->option('json') ? 'json' : $this->option('format');
        if (! in_array($format, ['text', 'json'], true)) {
            $this->error('Format must be text or json.');

            return self::FAILURE;
        }
        $checks = $doctor->inspect((bool) $this->option('stripe'));
        $backlog = $doctor->inboxBacklog();

        if ($format === 'json') {
            $this->line(json_encode(['checks' => $checks, 'inbox' => $backlog], JSON_THROW_ON_ERROR));
        } else {
            foreach ($checks as $name => $ready) {
                $this->line($name.': '.($ready ? 'ready' : 'missing or invalid'));
            }
            foreach ($backlog as $status => $count) {
                $this->line('inbox '.$status.': '.$count);
            }
        }

        return $this->option('strict') && in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }
}
