<?php

namespace App\Console\Commands;

use App\Domains\Billing\Repositories\CreditSnapshotRepository;
use Illuminate\Console\Command;

/**
 * Snímek součtu kreditů zákazníků a členů k poslednímu dni měsíce.
 * Plánováno 1. dne v 00:01 → datum = včerejšek (ultimo předchozího měsíce).
 */
class CreditSnapshot extends Command
{
    protected $signature   = 'stats:credit-snapshot {--date= : Datum snímku YYYY-MM-DD (výchozí včerejšek)}';
    protected $description = 'Uloží součet kreditů zákazníků a členů (statistiky, ke konci měsíce)';

    public function handle(CreditSnapshotRepository $snapshots): int
    {
        $date = $this->option('date') ?: now()->subDay()->toDateString();
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $this->error('Neplatné datum, použijte YYYY-MM-DD.');
            return 1;
        }
        $r = $snapshots->capture($date);
        $this->info(sprintf('%s: zákazníci %d / %.2f Kč, členové %d / %.2f Kč', $date,
            $r['customers_count'], $r['customers_credit'], $r['members_count'], $r['members_credit']));
        return 0;
    }
}
