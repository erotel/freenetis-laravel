<?php

namespace Tests\Feature\Members;

use App\Domains\Acl\AclService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

/**
 * Karta řádného člena (typ 90): bez síťových odkazů a faktur, s převody.
 * Hlavička: ikona biometrie a přepínač režimu nesdílí id (JS měnil špatnou ikonu).
 */
class MemberCardRegularTest extends DatabaseTestCase
{
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = (int) DB::table('users')->where('type', 1)->value('id');
        $acl = $this->mock(AclService::class);
        $acl->shouldReceive('hasAccess')->andReturn(true);
        $acl->shouldReceive('flushUserCache')->andReturnNull();
    }

    private function member(int $type): int
    {
        $ap = (int) DB::table('members')->whereNotNull('address_point_id')->value('address_point_id');
        $id = (int) DB::table('members')->insertGetId([
            'name' => 'Char Karta', 'type' => $type, 'leaving_date' => '9999-12-31', 'registration' => 1, 'locked' => 0, 'address_point_id' => $ap,
        ]);
        DB::table('users')->insert([
            'member_id' => $id, 'login' => 'char_' . uniqid(), 'password' => 'x', 'type' => User::MAIN_USER,
            'application_password' => 'xxxxxxxx', 'settings' => '', 'name' => 'Char', 'surname' => 'Karta', 'comment' => '',
        ]);
        DB::table('accounts')->insert(['member_id' => $id, 'name' => 'Char Karta', 'account_attribute_id' => 221100, 'balance' => 0]);
        return $id;
    }

    private function card(int $id)
    {
        return $this->actingAs(User::find($this->adminId))->get(route('members.show', $id))->assertOk();
    }

    public function test_radny_clen_bez_sitovych_odkazu_s_prevody(): void
    {
        $id  = $this->member(90);
        $res = $this->card($id);
        foreach (['>Povolené podsítě</a>', '>Zařízení</a>', '>Žádosti o připojení</a>', '>Faktury</a>'] as $link) {
            $this->assertStringNotContainsString($link, $this->actionsBar($res->getContent()), $link);
        }
        $this->assertStringContainsString('>Převody</a>', $this->actionsBar($res->getContent()));
        // ani v sekci Hlavní uživatel
        $mainUser = (int) DB::table('users')->where('member_id', $id)->value('id');
        $this->assertStringNotContainsString(route('devices.by_user', $mainUser), $res->getContent());
    }

    public function test_zakaznik_odkazy_ma(): void
    {
        $id   = $this->member(2);
        $html = $this->card($id)->getContent();
        $bar  = $this->actionsBar($html);
        $this->assertSame(2, substr_count($html, route('devices.by_user', (int) DB::table('users')->where('member_id', $id)->value('id')) . '"'), 'lišta + hlavní uživatel');
        foreach (['>Povolené podsítě</a>', '>Zařízení</a>', '>Faktury</a>', '>Převody</a>'] as $link) {
            $this->assertStringContainsString($link, $bar, $link);
        }
    }

    public function test_prepinac_rezimu_ma_jedinecne_id(): void
    {
        $html = $this->card($this->member(90))->getContent();
        $this->assertSame(1, substr_count($html, 'id="dark-toggle"'));
        $this->assertStringContainsString('id="webauthn-link"', $html);
    }

    /** Lišta tlačítek karty (první .m-actions). */
    private function actionsBar(string $html): string
    {
        $start = strpos($html, '<div class="m-actions">');
        $this->assertNotFalse($start);
        return substr($html, $start, strpos($html, '</div>', $start) - $start);
    }
}
