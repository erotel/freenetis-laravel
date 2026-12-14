<?php

namespace App\Domains\Members\Repositories;

use App\Domains\Members\Support\FormerType;
use App\Models\Member;
use App\Models\SpeedClass;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Přístup k členům v legacy schématu (members, users, contacts).
 * Jediné místo domény Members, které sahá do DB — viz app/Domains/README.md.
 */
class MemberRepository
{
    /** @throws \Illuminate\Database\Eloquent\ModelNotFoundException */
    public function findOrFail(int $id): Member
    {
        return Member::findOrFail($id);
    }

    public function find(int $id): ?Member
    {
        return Member::find($id);
    }

    /**
     * Podepsaná přihláška/smlouva (registration=1), případně se změnou typu.
     * Změna typu = schválení → datum vstupu i přijetí přihlášky = $approvedOn.
     */
    public function markRegistered(Member $member, int $type, string $approvedOn): void
    {
        $updates = ['registration' => 1];
        if ($type !== (int) $member->type) {
            $updates['type']          = $type;
            $updates['entrance_date'] = $approvedOn;
            $member->entrance_form_accepted = $approvedOn;   // není fillable
            if ($type === \App\Helpers\MemberType::REGULAR) {
                $updates['speed_class_id'] = null;           // řádný člen nemá tarif
            }
        }
        $member->update($updates);
    }

    /** Uloží schválení: nový typ, datum přijetí přihlášky a datum vstupu (= den schválení). */
    public function markApproved(Member $member, int $newType, string $approvedOn): void
    {
        $member->type                   = $newType;
        $member->entrance_form_accepted = $approvedOn;
        $member->entrance_date          = $approvedOn;
        // Řádný člen tarif mít nesmí (jako při úpravě člena) — jinak by FeePolicy
        // účtovala cenu tarifu místo členského poplatku.
        if ($newType === \App\Helpers\MemberType::REGULAR) {
            $member->speed_class_id = null;
        }
        $member->save();
    }

    // ── založení ─────────────────────────────────────────────────────────────

    public function createAddressPoint(int $townId, ?int $streetId, ?string $streetNumber): int
    {
        return (int) DB::table('address_points')->insertGetId([
            'town_id'       => $townId,
            'street_id'     => $streetId,
            'street_number' => $streetNumber,
            'country_id'    => 1,
        ]);
    }

    /** Nový člen (nepodepsaná registrace, odemčený, bez data odchodu); čekající bez data vstupu. */
    public function create(string $name, int|string $type, ?string $entranceDate, ?string $comment, ?string $ico,
                           ?string $dic, int $addressPointId): int
    {
        return (int) DB::table('members')->insertGetId([
            'name'                        => $name,
            'type'                        => $type,
            'entrance_date'               => $entranceDate,
            'leaving_date'                => '9999-12-31',
            'comment'                     => $comment ?? '',
            'organization_identifier'     => $ico ?? '',
            'vat_organization_identifier' => $dic ?? '',
            'address_point_id'            => $addressPointId,
            'locked'                      => 0,
            'registration'                => 0,
        ]);
    }

    /** Hlavní uživatel člena (users.type 1) s náhodným aplikačním heslem. */
    public function createMainUser(int $memberId, string $name, ?string $surname, string $login, string $password, ?string $birthday): int
    {
        return (int) DB::table('users')->insertGetId([
            'member_id'            => $memberId,
            'name'                 => $name,
            'surname'              => $surname ?? '',
            'login'                => $login,
            'password'             => bcrypt($password),
            'application_password' => Crypt::encryptString(User::generateApplicationPassword()),
            'type'                 => 1, // MAIN_USER
            'birthday'             => $birthday ?: null,
            'comment'              => '',
            'settings'             => '',
        ]);
    }

    /** Kontakt uživatele (20 e-mail, 21 telefon). */
    public function addContact(int $userId, int $type, string $value): void
    {
        $contactId = DB::table('contacts')->insertGetId(['type' => $type, 'value' => $value]);
        DB::table('users_contacts')->insert([
            'user_id'          => $userId,
            'contact_id'       => $contactId,
            'mail_redirection' => 0,
        ]);
    }

    /** Výchozí třída rychlosti nového člena (regular_member_default), jinak 1. */
    public function defaultSpeedClassId(): int
    {
        return (int) (SpeedClass::where('regular_member_default', 1)->value('id') ?? 1);
    }

    public function setSpeedClass(int $id, ?int $speedClassId): void
    {
        DB::table('members')->where('id', $id)->update(['speed_class_id' => $speedClassId]);
    }

    /** Surový řádek members (hodnoty bez castů modelu — pro audit původních hodnot). */
    public function row(int $id): ?object
    {
        return DB::table('members')->where('id', $id)->first();
    }

    /**
     * Zapíše ukončení: typ, zámek, datum odchodu, rychlost a reset prepaid flagů
     * (bývalý / odcházející člen už není kandidát na ukončení ani na redirect
     * pro nedostatek kreditu).
     */
    public function markLeaving(int $id, int $type, int $locked, string $leavingDate, ?int $speedClassId): void
    {
        DB::table('members')->where('id', $id)->update([
            'type'                  => $type,
            'locked'                => $locked,
            'leaving_date'          => $leavingDate,
            'payment_blocked'       => 0,
            'payment_blocked_since' => null,
            'pending_termination'   => 0,
            'speed_class_id'        => $speedClassId,
        ]);
    }

    /** Bývalý k datu: typ 15/16, zamčený, rychlost „žádná" (prepaid flagy beze změny). */
    public function markFormer(int $id, int $formerType, string $leavingDate): void
    {
        DB::table('members')->where('id', $id)->update([
            'type'           => $formerType,
            'locked'         => 1,
            'leaving_date'   => $leavingDate,
            'speed_class_id' => null,
        ]);
    }

    /**
     * Aktivní členové, jejichž odchod dnes nastal nebo už uplynul (cron
     * překlopí na bývalé). 9999-12-31 / 0000-00-00 = bez odchodu.
     */
    public function dueToBecomeFormer(string $today): Collection
    {
        return DB::table('members')
            ->whereNotIn('type', FormerType::TYPES)
            ->whereNotNull('leaving_date')
            ->where('leaving_date', '!=', '9999-12-31')
            ->where('leaving_date', '!=', '0000-00-00')
            ->where('leaving_date', '<=', $today)
            ->get(['id', 'type', 'leaving_date']);
    }

    /** Hromadné překlopení na bývalé daného typu: zámek, rychlost „žádná". @return int počet */
    public function markFormerMany(array $ids, int $formerType): int
    {
        return DB::table('members')->whereIn('id', $ids)->update([
            'type'           => $formerType,
            'locked'         => 1,
            'speed_class_id' => null,
        ]);
    }

    /** Bývalí ukončení s budoucím datem, kterým odchod dnes nastal: zámek + bez rychlosti. @return int počet */
    public function lockFormerLeftBy(string $today): int
    {
        return $this->formerWithLeaving()
            ->where('locked', 0)
            ->where('leaving_date', '<=', $today)
            ->update(['locked' => 1, 'speed_class_id' => null]);
    }

    /** Bývalí s odchodem v daném rozmezí (včetně). */
    public function formerLeftBetween(string $from, string $to): Collection
    {
        return $this->formerWithLeaving()->whereBetween('leaving_date', [$from, $to])->pluck('id');
    }

    /** Bývalí, jejichž odchod už nastal (ne „neurčeno“). */
    public function formerLeftBy(string $today): Collection
    {
        return $this->formerWithLeaving()->where('leaving_date', '<=', $today)->pluck('id');
    }

    /**
     * Kandidáti na ukončení pro neplacení (VOP): zablokovaný od předchozího
     * měsíce nebo dřív, ještě neoznačený, ne bývalý a ne ve výpovědní lhůtě.
     * Se stavem kreditního účtu.
     */
    public function pendingTerminationCandidates(string $currentMonth): Collection
    {
        return DB::table('members as m')
            ->join('accounts as a', function ($j) {
                $j->on('a.member_id', '=', 'm.id')
                  ->where('a.account_attribute_id', 221100);
            })
            ->where('m.payment_blocked', 1)
            ->where('m.pending_termination', 0)
            ->whereNotIn('m.type', [15, 16])
            ->where(function ($q) {
                $q->whereIn('m.leaving_date', ['9999-12-31', '0000-00-00'])
                  ->orWhereNull('m.leaving_date');
            })
            ->whereNotNull('m.payment_blocked_since')
            ->whereRaw("DATE_FORMAT(m.payment_blocked_since, '%Y-%m') < ?", [$currentMonth])
            ->select('m.id', 'm.name', 'm.type', 'm.payment_blocked_since', 'a.balance')
            ->get();
    }

    /** Variabilní symboly kreditních účtů členů (member_id => „vs1,vs2“). */
    public function creditVariableSymbols(array $memberIds): Collection
    {
        return DB::table('variable_symbols as vs')
            ->join('accounts as a', 'a.id', '=', 'vs.account_id')
            ->whereIn('a.member_id', $memberIds)
            ->where('a.account_attribute_id', 221100)
            ->select('a.member_id', DB::raw('GROUP_CONCAT(vs.variable_symbol) AS vs'))
            ->groupBy('a.member_id')
            ->pluck('vs', 'member_id');
    }

    public function markPendingTermination(array $memberIds): void
    {
        DB::table('members')->whereIn('id', $memberIds)->update(['pending_termination' => 1]);
    }

    private function formerWithLeaving(): \Illuminate\Database\Query\Builder
    {
        return DB::table('members')
            ->whereIn('type', FormerType::TYPES)
            ->whereNotNull('leaving_date')
            ->where('leaving_date', '!=', '9999-12-31')
            ->where('leaving_date', '!=', '0000-00-00');
    }

    /** Obnovený bývalý: nový typ, odemčený, datum odchodu „neurčeno". */
    public function markRestored(int $id, int $type): void
    {
        DB::table('members')->where('id', $id)->update([
            'type'         => $type,
            'locked'       => 0,
            'leaving_date' => '9999-12-31',
        ]);
    }

    /** Obnovené přerušení: bez data odchodu, odemčený, prepaid flagy vynulované. */
    public function markResumed(int $id): void
    {
        DB::table('members')->where('id', $id)->update([
            'leaving_date'          => '9999-12-31',
            'locked'                => 0,
            'payment_blocked'       => 0,
            'payment_blocked_since' => null,
            'pending_termination'   => 0,
        ]);
    }

    /**
     * „+U" k (prvnímu) variabilnímu symbolu kreditního účtu — po odchodu se VS
     * už nepáruje s platbami (jako Kohana). Idempotentní.
     */
    public function markVariableSymbolLeft(int $memberId): void
    {
        $accountId = DB::table('accounts')
            ->where('member_id', $memberId)
            ->where('account_attribute_id', 221100)
            ->value('id');
        if (!$accountId) {
            return;
        }
        $vs = DB::table('variable_symbols')->where('account_id', $accountId)->orderBy('id')->first();
        if ($vs && !str_ends_with($vs->variable_symbol, '+U')) {
            DB::table('variable_symbols')->where('id', $vs->id)->update(['variable_symbol' => $vs->variable_symbol . '+U']);
        }
    }

    /**
     * Trvale smaže člena a jeho data: kontakty uživatelů, uživatele, účty
     * s převody (obě strany) a VS, poplatky, povolené podsítě, člena. Zařízení
     * maže volající (MemberDeviceRepository::deleteDevices) předem.
     *
     * Přímo přiřazené IP (ip_addresses.member_id) se nemažou — FK SET NULL je
     * nechá bez vlastníka (zachované legacy chování). subnets_owners a další
     * vazby se smažou kaskádou FK. Volat uvnitř transakce.
     */
    public function purge(int $id): void
    {
        $userIds    = DB::table('users')->where('member_id', $id)->pluck('id');
        $contactIds = DB::table('users_contacts')->whereIn('user_id', $userIds)->pluck('contact_id');
        DB::table('users_contacts')->whereIn('user_id', $userIds)->delete();
        DB::table('contacts')->whereIn('id', $contactIds)->delete();

        DB::table('users')->where('member_id', $id)->delete();

        $accountIds = DB::table('accounts')->where('member_id', $id)->pluck('id');
        DB::table('variable_symbols')->whereIn('account_id', $accountIds)->delete();
        DB::table('transfers')->whereIn('origin_id', $accountIds)->delete();
        DB::table('transfers')->whereIn('destination_id', $accountIds)->delete();
        DB::table('accounts')->where('member_id', $id)->delete();

        DB::table('members_fees')->where('member_id', $id)->delete();
        DB::table('allowed_subnets')->where('member_id', $id)->delete();
        DB::table('members')->where('id', $id)->delete();
    }

    /** Hlavní uživatel člena (users.type 1), nebo null. */
    public function mainUserId(int $memberId): ?int
    {
        $id = DB::table('users')->where('member_id', $memberId)->where('type', 1)->value('id');
        return $id ? (int) $id : null;
    }

    /** Nejstarší e-mailový kontakt (typ 20) uživatele, nebo null. */
    public function firstEmailOfUser(int $userId): ?string
    {
        return DB::table('contacts as c')
            ->join('users_contacts as uc', 'uc.contact_id', '=', 'c.id')
            ->where('uc.user_id', $userId)
            ->where('c.type', 20)
            ->orderBy('c.id')
            ->value('c.value') ?: null;
    }

    /** Kanály oznámení, které si člen nastavuje sám. */
    public function setNotificationChannels(Member $member, bool $redirection, bool $email, bool $sms): void
    {
        $member->update([
            'notification_by_redirection' => $redirection,
            'notification_by_email'       => $email,
            'notification_by_sms'         => $sms,
        ]);
    }

    /**
     * E-mail hlavního uživatele člena (kontakt typu 20). Při více uživatelích /
     * kontaktech vrací první, který DB vydá — shodně s původním chováním.
     */
    public function primaryEmail(int $memberId): ?string
    {
        $userId = DB::table('users')->where('member_id', $memberId)->value('id');
        if (!$userId) {
            return null;
        }

        return DB::table('contacts as c')
            ->join('users_contacts as uc', 'uc.contact_id', '=', 'c.id')
            ->where('uc.user_id', $userId)
            ->where('c.type', 20)
            ->value('c.value') ?: null;
    }
}
