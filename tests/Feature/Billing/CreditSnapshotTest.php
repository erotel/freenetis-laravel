<?php

namespace Tests\Feature\Billing;

use App\Domains\Acl\AclService;
use App\Domains\Billing\Support\AccountAttribute;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

/** Měsíční snímek součtu kreditů zákazníků (typ 2) a členů (typ 90) + zobrazení ve statistikách. */
class CreditSnapshotTest extends DatabaseTestCase
{
    private function member(int $type, float $balance): void
    {
        $id = (int) DB::table('members')->insertGetId(['name' => 'Char Kredit', 'type' => $type, 'registration' => 1, 'locked' => 0,
            'address_point_id' => (int) DB::table('members')->whereNotNull('address_point_id')->value('address_point_id'),
            'entrance_date' => '2020-01-01', 'leaving_date' => '9999-12-31']);
        DB::table('accounts')->insert(['member_id' => $id, 'account_attribute_id' => AccountAttribute::CREDIT, 'balance' => $balance, 'comment' => '']);
    }

    private function sums(): array
    {
        $q = fn (int $t) => DB::table('accounts as a')->join('members as m', 'm.id', '=', 'a.member_id')
            ->where('a.account_attribute_id', AccountAttribute::CREDIT)->where('m.type', $t);
        return [(clone $q(2))->count(), round((float) $q(2)->sum('a.balance'), 2), (clone $q(90))->count(), round((float) $q(90)->sum('a.balance'), 2)];
    }

    public function test_snimek_scita_zakazniky_a_cleny_a_prepisuje_den(): void
    {
        $this->member(2, 500);
        $this->member(2, -120.5);
        $this->member(90, 300);
        $this->member(3, 1000);   // čestný člen se nepočítá
        $this->member(15, 999);   // bývalý se nepočítá
        [$cn, $cs, $mn, $ms] = $this->sums();

        $this->artisan('stats:credit-snapshot', ['--date' => '2026-11-30'])->assertExitCode(0);
        $row = DB::table('credit_snapshots')->where('snapshot_date', '2026-11-30')->first();
        $this->assertSame([$cn, $cs, $mn, $ms], [(int) $row->customers_count, (float) $row->customers_credit, (int) $row->members_count, (float) $row->members_credit]);

        $this->member(90, 50);
        $this->artisan('stats:credit-snapshot', ['--date' => '2026-11-30'])->assertExitCode(0);
        $this->assertSame(1, DB::table('credit_snapshots')->where('snapshot_date', '2026-11-30')->count(), 'opakovaný běh přepíše');
        $this->assertSame(round($ms + 50, 2), (float) DB::table('credit_snapshots')->where('snapshot_date', '2026-11-30')->value('members_credit'));

        $this->artisan('stats:credit-snapshot', ['--date' => '30.11.2026'])->assertExitCode(1);
    }

    public function test_vychozi_datum_je_vcerejsek_a_planovani(): void
    {
        $this->travelTo('2027-01-01 00:01:00');
        $this->artisan('stats:credit-snapshot')->assertExitCode(0);
        $this->assertTrue(DB::table('credit_snapshots')->where('snapshot_date', '2026-12-31')->exists());

        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'stats:credit-snapshot'));
        $this->assertSame('1 0 1 * *', $event->expression);
    }

    public function test_zobrazeni_ve_statistikach(): void
    {
        DB::table('credit_snapshots')->insert(['snapshot_date' => '2026-11-30', 'customers_credit' => 2920975.26, 'customers_count' => 1717,
            'members_credit' => 63010, 'members_count' => 231, 'created_at' => now()]);
        $acl = $this->mock(AclService::class);
        $acl->shouldReceive('hasAccess')->andReturn(true);
        $acl->shouldReceive('flushUserCache')->andReturnNull();
        $this->actingAs(User::find((int) DB::table('users')->where('type', 1)->value('id')))
            ->get(route('stats.index'))->assertOk()
            ->assertSee('Součet kreditů ke konci měsíce')
            ->assertSee('30.11.2026')
            ->assertSee('2 920 975,26')
            ->assertSee('2 983 985,26');
    }
}
