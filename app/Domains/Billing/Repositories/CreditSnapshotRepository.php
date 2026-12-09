<?php

namespace App\Domains\Billing\Repositories;

use App\Domains\Billing\Support\AccountAttribute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Měsíční snímky součtu kreditů zákazníků (typ 2) a členů (řádný člen 90). */
class CreditSnapshotRepository
{
    public const CUSTOMER_TYPES = [2];
    public const MEMBER_TYPES   = [90];

    /** Spočítá aktuální součty a uloží je k datu (opakované spuštění přepíše). */
    public function capture(string $date): array
    {
        $sum = fn (array $types) => DB::table('accounts as a')
            ->join('members as m', 'm.id', '=', 'a.member_id')
            ->where('a.account_attribute_id', AccountAttribute::CREDIT)
            ->whereIn('m.type', $types)
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(a.balance), 0) AS total')
            ->first();

        $c = $sum(self::CUSTOMER_TYPES);
        $m = $sum(self::MEMBER_TYPES);
        $row = [
            'customers_credit' => round((float) $c->total, 2), 'customers_count' => (int) $c->n,
            'members_credit'   => round((float) $m->total, 2), 'members_count'   => (int) $m->n,
        ];
        DB::table('credit_snapshots')->updateOrInsert(['snapshot_date' => $date], $row + ['created_at' => now()]);

        return $row;
    }

    /** Posledních N snímků, nejnovější první. */
    public function latest(int $limit = 24): Collection
    {
        return DB::table('credit_snapshots')->orderByDesc('snapshot_date')->limit($limit)->get();
    }
}
