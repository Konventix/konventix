<?php

declare(strict_types=1);

namespace Konventix\Commerce\Console;

use Illuminate\Console\Command;
use InvalidArgumentException;
use Konventix\Commerce\Actions\ResolveRefundAttempt;
use Konventix\Commerce\Models\RefundAttempt;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Lists the reduction refunds whose outcome nobody recorded, and settles one (#749).
 * Only meaningful with `commerce.refunds.guard_unkeyed_reductions` on.
 *
 * `commerce:refund-attempts` lists. `--resolve=<id> --outcome=paid|not_paid` settles,
 * after the provider's dashboard has been looked at.
 */
final class RefundAttemptsCommand extends Command
{
    protected $signature = 'commerce:refund-attempts {--resolve= : The attempt id to settle} {--outcome= : paid or not_paid}';

    protected $description = 'List reduction refunds with no recorded outcome, or settle one after checking the provider (#749)';

    public function handle(ActionDispatcher $dispatcher): int
    {
        $resolve = (string) $this->option('resolve');

        if ($resolve === '') {
            $rows = RefundAttempt::withoutBrandScope()->where('status', RefundAttempt::ASKED)->orderBy('created_at')->get();
            $this->table(['id', 'order', 'key', 'since'], $rows->map(fn (RefundAttempt $a): array => [$a->id, $a->order_id, $a->attempt_key, (string) $a->created_at])->all());

            return self::SUCCESS;
        }

        try {
            $dispatcher->as(Actor::system('commerce:refund-attempts'))->dispatch(ResolveRefundAttempt::class, $resolve, (string) $this->option('outcome'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Settled.');

        return self::SUCCESS;
    }
}
