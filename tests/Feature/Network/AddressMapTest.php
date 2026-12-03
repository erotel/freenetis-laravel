<?php

namespace Tests\Feature\Network;

use App\Domains\Acl\AclService;
use App\Domains\Network\Queries\AddressMapQuery;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

/** Mapa adres: rozsahy po /24 řádcích, slučování prázdných řádků, obsazenost, ACL. */
class AddressMapTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('ip_addresses')->whereIn('subnet_id', DB::table('subnets')->where('network_address', 'like', '10.251.%')->pluck('id'))->delete();
        DB::table('subnets')->where('network_address', 'like', '10.251.%')->delete();
        Setting::set('address_ranges', '10.251.0.0/22');
    }

    private function subnet(string $net, string $mask, int $ips = 0): int
    {
        $id = (int) DB::table('subnets')->insertGetId(['name' => 'AM ' . $net, 'network_address' => $net, 'netmask' => $mask]);
        for ($i = 1; $i <= $ips; $i++) {
            DB::table('ip_addresses')->insert(['subnet_id' => $id, 'ip_address' => long2ip(ip2long($net) + $i)]);
        }
        return $id;
    }

    public function test_rozsah_radky_mezery_a_obsazenost(): void
    {
        $a = $this->subnet('10.251.0.64', '255.255.255.192', 3);   // /26 v řádku .0
        $b = $this->subnet('10.251.3.0', '255.255.255.0');          // /24 v řádku .3

        $range = collect(app(AddressMapQuery::class)->build())->firstWhere('cidr', '10.251.0.0/22');

        $this->assertSame(1024, $range['total']);
        $this->assertSame(64 + 256, $range['covered']);
        $this->assertSame(2, $range['subnets']);
        $this->assertSame(['row', 'gap', 'row'], array_column($range['rows'], 'type'));
        $this->assertSame(['10.251.1', '10.251.2', 2], [$range['rows'][1]['from'], $range['rows'][1]['to'], $range['rows'][1]['count']]);
        $blk = $range['rows'][0]['blocks'][0];
        $this->assertSame([$a, 64, 64, 3, '10.251.0.64/26'], [$blk['id'], $blk['start'], $blk['len'], $blk['used'], $blk['cidr']]);
        $this->assertSame([$b, 0, 256], [$range['rows'][2]['blocks'][0]['id'], $range['rows'][2]['blocks'][0]['start'], $range['rows'][2]['blocks'][0]['len']]);
    }

    public function test_podsit_vetsi_nez_24_se_rozlozi_a_mimo_rozsah_jde_do_16(): void
    {
        $this->subnet('10.251.0.0', '255.255.254.0');               // /23 → 2 řádky
        $this->subnet('10.252.7.0', '255.255.255.248');             // mimo rozsahy → 10.252.0.0/16

        $map = collect(app(AddressMapQuery::class)->build());
        $rows = $map->firstWhere('cidr', '10.251.0.0/22')['rows'];
        $this->assertSame([true, false], [$rows[0]['blocks'][0]['first'], $rows[1]['blocks'][0]['first']]);
        $this->assertNotNull($map->firstWhere('cidr', '10.252.0.0/16'));
    }

    public function test_stranka_a_pravo(): void
    {
        $id = $this->subnet('10.251.0.0', '255.255.255.0', 1);
        $admin = User::find((int) DB::table('users')->where('type', 1)->value('id'));
        $acl = $this->mock(AclService::class);
        $acl->shouldReceive('hasAccess')->andReturn(true)->byDefault();

        $this->actingAs($admin)->get(route('subnets.address_map'))->assertOk()
            ->assertSee('10.251.0.0/22')->assertSee(route('subnets.show', $id), false);
        $this->actingAs($admin)->get(route('subnets.index'))->assertSee(route('subnets.address_map'), false);

        $acl->shouldReceive('hasAccess')->andReturn(false);
        $this->actingAs($admin)->get(route('subnets.address_map'))->assertForbidden();
    }
}
