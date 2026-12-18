<?php

namespace App\Services;

use App\Models\AccountingSetting;
use App\Models\DepositControl;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Optional rule (Settings → Accounting): no financial transaction may be recorded unless a deposit-control
 * shift is open, i.e. started and its closing snapshot not yet captured. Anything recorded outside a shift
 * would fall outside every opening/closing snapshot and never be counted.
 */
class DepositGate
{
    public const MESSAGE = 'Deposit control is not open. Start a shift in Deposit Control before recording sales, payments or other transactions.';

    private static int $bypass = 0;

    public static function required(): bool
    {
        return AccountingSetting::requiresOpenDepositControl();
    }

    public static function isOpen(): bool
    {
        return DepositControl::where('active_slot', 1)->whereNull('closed_at')->exists();
    }

    /** Throws 423 when the rule is on and no shift is open. */
    public static function ensureOpen(): void
    {
        if (self::$bypass > 0 || self::exemptContext() || ! self::required() || self::isOpen()) {
            return;
        }

        throw new HttpException(423, self::MESSAGE);
    }

    /**
     * Runs $callback with the gate lifted. Only for entries that belong to the deposit control itself,
     * such as posting an approved over/short adjustment for a shift that has already been counted.
     */
    public static function bypass(callable $callback): mixed
    {
        self::$bypass++;

        try {
            return $callback();
        } finally {
            self::$bypass--;
        }
    }

    /** Artisan maintenance commands and seeders run outside any shift; tests still go through the gate. */
    private static function exemptContext(): bool
    {
        return app()->runningInConsole() && ! app()->runningUnitTests();
    }
}
