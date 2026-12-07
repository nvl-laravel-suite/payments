<?php

declare(strict_types=1);

namespace Nvl\Payments\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Nvl\Payments\Contracts\PaymentOwnerWorklist;
use Nvl\Payments\Services\PaymentReconciliation;
use Nvl\Payments\Services\PaymentsModelRegistry;
use Nvl\Payments\Services\ReconcilableAttempts;
use Nvl\Support\Ownership\Contracts\OwnershipSystemRunner;
use Nvl\Support\Ownership\Exceptions\OwnershipViolation;
use Nvl\Support\Ownership\Services\OwnershipResourceRegistry;
use Throwable;

/** Runs a targeted repair or a bounded, paginated sweep of payment attempts. */
final class PaymentsReconcileCommand extends Command
{
    protected $signature = 'nvl:payments:reconcile {--payment= : One attempt UUID}';

    protected $description = 'Reconcile order payments with authoritative Stripe facts';

    /** Repair attempts while reporting sanitized identifiers and outcomes only. */
    public function handle(PaymentReconciliation $reconcile, PaymentOwnerWorklist $worklist, OwnershipSystemRunner $runner, OwnershipResourceRegistry $resources): int
    {
        if (! config()->boolean('nvl-payments.enabled')) {
            $this->error('Payments is disabled.');

            return self::FAILURE;
        }
        $target = $this->option('payment');
        if ($target !== null && ! Str::isUuid($target)) {
            $this->error('Payment must be an attempt UUID.');

            return self::FAILURE;
        }
        $batch = max(1, min(1000, config()->integer('nvl-payments.reconciliation.batch_size', 100)));
        $maximum = max(1, min(10000, config()->integer('nvl-payments.reconciliation.max_attempts', 1000)));
        $processed = 0;
        $failed = 0;
        $remaining = $maximum;
        if ($resources->get('payments.attempts')->ownership->strategy === 'unscoped') {
            $counts = $this->reconcileWithinScope($reconcile, $target, $batch, $remaining);
            $processed = $counts['processed'];
            $failed = $counts['failed'];
        } else {
            foreach ($worklist->owners($target, $maximum) as $owner) {
                if ($remaining === 0) {
                    break;
                }
                try {
                    $counts = $runner->runSystem($owner, 'payments.reconcile', fn () => $this->reconcileWithinScope($reconcile, $target, $batch, $remaining));
                } catch (OwnershipViolation) {
                    // A refused owner keeps its place at the head of the worklist; it must not stop the owners behind it.
                    $failed++;
                    $this->error('Reconciliation was refused for one payment owner.');

                    continue;
                }
                $processed += $counts['processed'];
                $failed += $counts['failed'];
                $remaining -= $counts['visited'];
            }
        }
        $this->info($processed.' reconciled; '.$failed.' failed.');

        return $failed > 0 || ($target !== null && $processed === 0) ? self::FAILURE : self::SUCCESS;
    }

    /** Process a bounded admitted partition without moving scopes or granting provider authority.
     * @return array{processed:int,failed:int,visited:int}
     */
    private function reconcileWithinScope(PaymentReconciliation $reconcile, ?string $target, int $batch, int $maximum): array
    {
        $query = PaymentsModelRegistry::attemptQuery();
        if ($target !== null) {
            $query->whereKey($target);
        } else {
            ReconcilableAttempts::constrain($query->getQuery(), $query->getModel()->getTable());
        }
        $processed = 0;
        $failed = 0;
        $visited = [];
        while (count($visited) < $maximum) {
            $ids = (clone $query)->whereNotIn('id', $visited)->orderByRaw('CASE WHEN last_reconcile_attempt_at IS NULL THEN 0 ELSE 1 END')->orderBy('last_reconcile_attempt_at')->orderBy('id')
                ->limit(min($batch, $maximum - count($visited)))->pluck('id')->filter(static fn (mixed $id): bool => is_string($id))->values();
            if ($ids->isEmpty()) {
                break;
            }
            foreach ($ids as $id) {
                $visited[] = $id;
                try {
                    PaymentsModelRegistry::attemptQuery()->whereKey($id)->update(['last_reconcile_attempt_at' => now()]);
                    $reconcile->reconcile($id);
                    $processed++;
                } catch (Throwable $failure) {
                    Log::warning('payments.reconciliation_failed', ['attempt_id' => $id, 'exception_type' => $failure::class]);
                    $failed++;
                    $this->error('Reconciliation failed for attempt '.$id.'.');
                }
            }
        }

        return ['processed' => $processed, 'failed' => $failed, 'visited' => count($visited)];
    }
}
