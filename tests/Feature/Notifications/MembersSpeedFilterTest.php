<?php

namespace Tests\Feature\Notifications;

use App\Domains\Acl\AclService;
use App\Domains\Notifications\Queries\NotificationMembersQuery;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

/** Hromadné notifikace: filtr podle rychlosti připojení (members.speed_class_id). */
class MembersSpeedFilterTest extends DatabaseTestCase
{
    private int $speedId;
    private int $messageId;

    protected function setUp(): void
    {
        parent::setUp();
        $acl = $this->mock(AclService::class);
        $acl->shouldReceive('hasAccess')->andReturn(true)->byDefault();
        $this->speedId = (int) DB::table('speed_classes')->insertGetId(['name' => 'Test 77M', 'd_ceil' => 77000000, 'd_rate' => 77000000,
            'u_ceil' => 7000000, 'u_rate' => 7000000]);
        $this->messageId = (int) DB::table('messages')->insertGetId(['name' => 'Test rychlost', 'text' => 'web', 'type' => 0,
            'self_cancel' => 0, 'ignore_whitelist' => 0]);
    }

    private function member(?int $speedId): int
    {
        return (int) DB::table('members')->insertGetId(['name' => 'Speed Test ' . uniqid(), 'type' => 2, 'registration' => 1, 'locked' => 0,
            'address_point_id' => (int) DB::table('members')->whereNotNull('address_point_id')->value('address_point_id'),
            'entrance_date' => '2020-01-01', 'leaving_date' => '9999-12-31', 'speed_class_id' => $speedId]);
    }

    public function test_query_vraci_rychlost_clena(): void
    {
        $with = $this->member($this->speedId);
        $without = $this->member(null);

        $rows = app(NotificationMembersQuery::class)->forMessage($this->messageId)->keyBy('id');

        $this->assertSame($this->speedId, (int) $rows[$with]->speed_class_id);
        $this->assertSame('Test 77M', $rows[$with]->speed_class_name);
        $this->assertNull($rows[$without]->speed_class_id);
    }

    public function test_stranka_ma_filtr_a_data_atribut_rychlosti(): void
    {
        $with = $this->member($this->speedId);
        $admin = User::find((int) DB::table('users')->where('type', 1)->value('id'));

        $html = $this->actingAs($admin)->get(route('notifications.members', $this->messageId))->assertOk()->getContent();

        $this->assertStringContainsString('id="filter-speed"', $html);
        $this->assertStringContainsString('<option value="' . $this->speedId . '">Test 77M', $html);
        $this->assertStringContainsString('<option value="none">Bez rychlosti', $html);
        $this->assertMatchesRegularExpression('/data-member-id="' . $with . '"[^>]*data-speed="' . $this->speedId . '"/s', $html);
    }
}
