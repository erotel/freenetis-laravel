<?php

namespace App\Http\Controllers;

use App\Domains\Audit\AuditLogger;
use App\Domains\Members\Repositories\MemberRepository;
use App\Domains\Members\SledovaniTv\SledovaniTvService;
use App\Helpers\MemberType;
use App\Models\Member;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * SledovaniTV pro řádné členy (typ 90) — zdarma, na dobu neurčitou, bez účtování.
 * Nový účet se zakládá z formuláře: heslo vygeneruje FreenetIS, správce ho předá
 * členovi; nikam se neukládá ani neposílá e-mailem.
 */
class MemberSledovaniTvController extends Controller
{
    public function __construct(private SledovaniTvService $tv, private MemberRepository $members) {}

    public function activateForm(int $id): View|RedirectResponse
    {
        abort_unless($this->aclCheck('edit_all', 'Members_Controller', 'members'), 403);
        $member = $this->member($id);
        try {
            $account = $this->tv->findUser($member->id);
        } catch (\Throwable $e) {
            return redirect()->route('members.show', $member->id)->with('error', $e->getMessage());
        }

        $main = $member->users()->where('type', User::MAIN_USER)->first();
        $email = $main ? (string) $this->members->firstEmailOfUser((int) $main->id) : '';

        return view('members.sledovanitv_activate', [
            'member'   => $member,
            'account'  => $account,
            'email'    => $email,
            'password' => Str::password(16, symbols: false),
        ]);
    }

    public function activate(Request $request, int $id): RedirectResponse
    {
        abort_unless($this->aclCheck('edit_all', 'Members_Controller', 'members'), 403);
        $member = $this->member($id);
        try {
            $registered = null;
            if ($this->tv->findUser($member->id) === null) {
                $data = $request->validate([
                    'email'         => 'required|email|max:150',
                    'login'         => 'required|string|max:64',
                    'user_password' => 'required|string|min:8|max:64',
                ]);
                $this->tv->registerUser($member->id, [
                    'email' => $data['email'], 'login' => $data['login'], 'password' => $data['user_password'], 'fullName' => $member->name,
                ]);
                $registered = ['email' => $data['email'], 'login' => $data['login']];
            }
            $this->tv->activateUser($member->id);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return back()->withInput($request->except('user_password'))->with('error', $e->getMessage());
        }

        AuditLogger::log('tv_activated', 'members', $member->id, null, ['registered' => $registered !== null] + ($registered ?? []));
        $this->refresh($member->id);

        return redirect()->route('members.show', $member->id)->with('success', $registered
            ? "SledovaniTV: účet {$registered['login']} založen a aktivován na dobu neurčitou."
            : 'SledovaniTV aktivována na dobu neurčitou.');
    }

    public function deactivate(int $id): RedirectResponse
    {
        abort_unless($this->aclCheck('edit_all', 'Members_Controller', 'members'), 403);
        $member = $this->member($id);
        try {
            $this->tv->deactivateUser($member->id);
        } catch (\Throwable $e) {
            return redirect()->route('members.show', $member->id)->with('error', $e->getMessage());
        }

        AuditLogger::log('tv_deactivated', 'members', $member->id);
        $this->refresh($member->id);

        return redirect()->route('members.show', $member->id)->with('success', 'SledovaniTV deaktivována.');
    }

    /** Řádný člen a zapnutý modul (právo edit_all ověřuje každá akce). */
    private function member(int $id): Member
    {
        abort_unless($this->tv->isEnabled(), 404);
        $member = $this->members->findOrFail($id);
        abort_unless((int) $member->type === MemberType::REGULAR, 403);

        return $member;
    }

    /** Stav hned po změně; když se nepovede, srovná ho noční sync. */
    private function refresh(int $memberId): void
    {
        try {
            $this->tv->refreshMember($memberId);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
