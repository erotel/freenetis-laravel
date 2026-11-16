<?php

namespace Tests\Feature\Members;

use App\Domains\Acl\AclService;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\DatabaseTestCase;

/**
 * Aktivace / deaktivace SledovaniTV z karty člena: jen řádný člen (typ 90),
 * jen s edit_all na členy, nový účet se zakládá z formuláře (heslo se nikam
 * neukládá ani neposílá), zdarma na dobu neurčitou. API je vždy jen simulované.
 */
class SledovaniTvActivationTest extends DatabaseTestCase
{
    private int $memberId;
    private int $adminId;
    private bool $canEdit = true;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Setting::set('sledovanitv_enabled', 1);
        Setting::set('sledovanitv_partner', 'char-partner');
        Setting::set('sledovanitv_password', \Tests\Support\Fake::secret('stv'));

        $acl = $this->mock(AclService::class);
        $acl->shouldReceive('hasAccess')->andReturnUsing(fn ($u, $aco, $section, $value) => !($aco === 'edit_all' && $value === 'members') || $this->canEdit);
        $acl->shouldReceive('flushUserCache')->andReturnNull();

        $this->adminId  = (int) DB::table('users')->where('type', 1)->value('id');
        $this->memberId = $this->member(90);
    }

    private function member(int $type): int
    {
        $id = (int) DB::table('members')->insertGetId([
            'name' => 'Char Televize', 'type' => $type, 'registration' => 1, 'locked' => 0,
            'address_point_id' => (int) DB::table('members')->whereNotNull('address_point_id')->value('address_point_id'),
            'entrance_date' => '2020-01-01', 'leaving_date' => '9999-12-31', 'organization_identifier' => '', 'vat_organization_identifier' => '',
        ]);
        $uid = (int) DB::table('users')->insertGetId(['member_id' => $id, 'login' => 'chartv_' . uniqid(), 'password' => Hash::make('x'),
            'type' => User::MAIN_USER, 'application_password' => 'xxxxxxxx', 'settings' => '', 'name' => 'Char', 'surname' => 'Televize', 'comment' => '', 'birthday' => '1985-04-03']);
        $cid = (int) DB::table('contacts')->insertGetId(['type' => 20, 'value' => "tv{$id}@example.invalid"]);
        DB::table('users_contacts')->insert(['user_id' => $uid, 'contact_id' => $cid]);

        return $id;
    }

    private function admin()
    {
        return $this->actingAs(User::find($this->adminId));
    }

    private function user(string $activation): array
    {
        return ['status' => 1, 'user' => ['id' => 777, 'partnerid' => (string) $this->memberId, 'login' => 'tvlogin', 'email' => 'tv@example.invalid', 'partnerActivation' => $activation]];
    }

    /** Fake API: účet existuje/neexistuje, get-user po aktivaci vrátí $after. */
    private function fakeApi(bool $exists, ?string $after = '9999-01-01'): void
    {
        $calls = 0;
        Http::fake(function (HttpRequest $r) use ($exists, $after, &$calls) {
            $fn = basename(parse_url($r->url(), PHP_URL_PATH));
            if ($fn === 'get-user') {
                $calls++;
                if (!$exists && $calls === 1) {
                    return Http::response(['status' => 0, 'error' => 'user not found'], 400);
                }
                return Http::response($this->user($after ?? ''));
            }
            return Http::response(['status' => 1, 'userId' => 777]);
        });
    }

    private function sent(string $fn): array
    {
        return Http::recorded(fn ($r) => basename(parse_url($r->url(), PHP_URL_PATH)) === $fn)->map(fn ($p) => $p[0])->values()->all();
    }

    public function test_formular_noveho_uctu_je_predvyplneny(): void
    {
        $this->fakeApi(false);
        $html = $this->admin()->get(route('members.sledovanitv.activate', $this->memberId))->assertOk()
            ->assertSee("tv{$this->memberId}@example.invalid")->assertSee('name="user_password"', false)->getContent();

        preg_match('/name="user_password"[^>]*value="([^"]+)"/', $html, $m);
        $this->assertGreaterThanOrEqual(12, strlen($m[1] ?? ''));
    }

    public function test_aktivace_noveho_uctu_zalozi_a_aktivuje_na_neurcito(): void
    {
        $this->fakeApi(false);
        $password = \Tests\Support\Fake::secret('tv-user');

        $this->admin()->post(route('members.sledovanitv.activate.store', $this->memberId), [
            'email' => 'novy@example.invalid', 'login' => 'novy@example.invalid', 'user_password' => $password,
        ])->assertRedirect(route('members.show', $this->memberId))->assertSessionHas('success');

        $register = $this->sent('register-user')[0];
        $this->assertSame('POST', $register->method());
        $this->assertSame((string) $this->memberId, (string) $register['partnerid']);
        $this->assertSame('novy@example.invalid', $register['email']);
        $this->assertSame($password, $register['userPassword']);
        $this->assertArrayNotHasKey('password', $register->data(), 'partnerské heslo jen v Basic auth');

        $activate = $this->sent('activate-user')[0];
        $this->assertSame((string) $this->memberId, (string) $activate['partnerid']);
        $this->assertArrayNotHasKey('to', $activate->data(), 'bez data do = na dobu neurčitou');

        $m = DB::table('members')->find($this->memberId);
        $this->assertSame(1, (int) $m->tv_active);
        $this->assertSame('9999-01-01', (string) $m->tv_valid_until);

        $audit = DB::table('audit_logs')->where('auditable_type', 'members')->where('auditable_id', $this->memberId)->where('action', 'tv_activated')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString($password, (string) $audit->new_values);
        $this->assertStringContainsString('novy@example.invalid', (string) $audit->new_values);
    }

    public function test_hned_po_aktivaci_staci_bezici_zakladni_sluzba(): void
    {
        $basic = fn (string $from, ?string $to) => ['status' => 1, 'user' => ['partnerid' => (string) $this->memberId, 'partnerActivation' => null,
            'activeBasicServices' => [['type' => 'deviceGroup', 'from' => '2020-01-01', 'to' => null], ['type' => 'bundle', 'from' => $from, 'to' => $to]]]];
        $svc = app(\App\Domains\Members\SledovaniTv\SledovaniTvService::class);

        Http::fake(['*' => Http::sequence()->push($basic(date('Y-m-d'), null))
            ->push($basic(date('Y-m-d', strtotime('+1 day')), null))->push($basic('2020-01-01', '2020-12-31'))]);
        $svc->refreshMember($this->memberId);
        $this->assertSame(1, (int) DB::table('members')->where('id', $this->memberId)->value('tv_active'));
        $this->assertNull(DB::table('members')->where('id', $this->memberId)->value('tv_valid_until'));

        foreach ([[date('Y-m-d', strtotime('+1 day')), null], ['2020-01-01', '2020-12-31']] as [$from, $to]) {
            $svc->refreshMember($this->memberId);
            $this->assertSame(0, (int) DB::table('members')->where('id', $this->memberId)->value('tv_active'), "bundle {$from}–{$to}");
        }
    }

    public function test_existujici_ucet_se_jen_aktivuje(): void
    {
        $this->fakeApi(true, '2026-12-31');
        $this->admin()->get(route('members.sledovanitv.activate', $this->memberId))->assertOk()
            ->assertSee('tvlogin')->assertDontSee('name="user_password"', false);

        $this->admin()->post(route('members.sledovanitv.activate.store', $this->memberId))->assertRedirect(route('members.show', $this->memberId));
        $this->assertCount(0, $this->sent('register-user'));
        $this->assertCount(1, $this->sent('activate-user'));
    }

    public function test_deaktivace_vypne_i_rozsirujici_sluzby(): void
    {
        $this->fakeApi(true, '2020-01-01');
        DB::table('members')->where('id', $this->memberId)->update(['tv_active' => 1, 'tv_valid_until' => '9999-01-01']);

        $this->admin()->post(route('members.sledovanitv.deactivate', $this->memberId))->assertRedirect(route('members.show', $this->memberId))->assertSessionHas('success');

        $call = $this->sent('deactivate-user')[0];
        $this->assertSame((string) $this->memberId, (string) $call['partnerid']);
        $this->assertSame('1', (string) $call['all']);
        $this->assertSame(0, (int) DB::table('members')->where('id', $this->memberId)->value('tv_active'));
        $this->assertTrue(DB::table('audit_logs')->where('auditable_id', $this->memberId)->where('action', 'tv_deactivated')->exists());
    }

    public function test_chyba_api_se_zobrazi_a_nic_se_neaudituje(): void
    {
        Http::fake(fn (HttpRequest $r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH), 'get-user')
            ? Http::response(['status' => 0, 'error' => 'user not found'], 400)
            : Http::response(['status' => 0, 'error' => 'login used'], 400));

        $this->admin()->from(route('members.sledovanitv.activate', $this->memberId))
            ->post(route('members.sledovanitv.activate.store', $this->memberId), [
                'email' => 'x@example.invalid', 'login' => 'obsazeny', 'user_password' => \Tests\Support\Fake::secret('tv-user'),
            ])->assertRedirect(route('members.sledovanitv.activate', $this->memberId))->assertSessionHas('error', fn ($e) => str_contains($e, 'login used'));

        $this->assertCount(0, $this->sent('activate-user'));
        $this->assertFalse(DB::table('audit_logs')->where('auditable_id', $this->memberId)->where('action', 'tv_activated')->exists());
    }

    public function test_jen_radny_clen_jen_s_pravem_a_zapnutym_modulem(): void
    {
        $this->fakeApi(true);
        $zakaznik = $this->member(2);
        $this->admin()->get(route('members.sledovanitv.activate', $zakaznik))->assertForbidden();
        $this->admin()->post(route('members.sledovanitv.activate.store', $zakaznik))->assertForbidden();
        $this->admin()->post(route('members.sledovanitv.deactivate', $zakaznik))->assertForbidden();

        $this->canEdit = false;
        $this->admin()->get(route('members.sledovanitv.activate', $this->memberId))->assertForbidden();
        $this->admin()->post(route('members.sledovanitv.deactivate', $this->memberId))->assertForbidden();

        $this->canEdit = true;
        Setting::set('sledovanitv_enabled', 0);
        $this->admin()->post(route('members.sledovanitv.deactivate', $this->memberId))->assertNotFound();
        $this->assertCount(0, $this->sent('deactivate-user'));
    }

    public function test_tlacitka_na_karte_clena(): void
    {
        $this->admin()->get(route('members.show', $this->memberId))->assertOk()
            ->assertSee(route('members.sledovanitv.activate', $this->memberId));

        DB::table('members')->where('id', $this->memberId)->update(['tv_active' => 1, 'tv_synced_at' => now(), 'tv_valid_until' => '9999-01-01']);
        $this->admin()->get(route('members.show', $this->memberId))->assertOk()
            ->assertSee(route('members.sledovanitv.deactivate', $this->memberId))->assertSee('na dobu neurčitou');

        $this->admin()->get(route('members.show', $this->member(2)))->assertOk()
            ->assertDontSee('sledovanitv/activate');
    }
}
