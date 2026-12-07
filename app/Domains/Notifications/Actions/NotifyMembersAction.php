<?php

namespace App\Domains\Notifications\Actions;

use App\Domains\Audit\AuditLogger;
use App\Domains\Notifications\Repositories\RedirectionRepository;
use App\Domains\Notifications\Support\MemberPlaceholders;
use App\Domains\Notifications\Support\NotificationResult;
use App\Domains\Notifications\Support\Outbox;
use App\Domains\Notifications\Support\PaymentQrEmbed;
use App\Models\Message;
use Illuminate\Support\Facades\DB;

/**
 * Hromadné upozornění zprávou: per člen přesměrování (aktivace nahradí /
 * ponechat / deaktivace — v jedné transakci kvůli souběhu s cronem; whitelist
 * se respektuje, pokud zpráva nemá ignore_whitelist), e-mail a SMS s {comment}
 * po dávkách mimo transakci (rozeslané dávky zůstanou ve frontě i při chybě).
 * Obsahuje-li text členské placeholdery ({balance}, {variable_symbol},
 * {payment_qr}…), sestaví se e-mail/SMS pro každého člena zvlášť.
 * Oprávnění kontroluje volající.
 */
class NotifyMembersAction
{
    public function __construct(
        private RedirectionRepository $redirects,
        private MemberPlaceholders $placeholders,
        private PaymentQrEmbed $qr,
    ) {
    }

    /**
     * @param array<int,int> $redirections member_id => akce (NotifyMemberAction::ACTIVATE|KEEP|DEACTIVATE)
     * @param int[] $emailMemberIds
     * @param int[] $smsMemberIds
     */
    public function handle(object $message, string $comment, array $redirections, array $emailMemberIds, array $smsMemberIds, ?int $userId): NotificationResult
    {
        $result = new NotificationResult();
        $now    = now()->format('Y-m-d H:i:s');

        $all = array_unique(array_map('intval', array_merge(array_keys($redirections), $emailMemberIds, $smsMemberIds)));
        $whitelisted = $this->redirects->whitelisted($all);

        DB::transaction(function () use ($message, $comment, $userId, $now, $redirections, $whitelisted, $result) {
            foreach ($redirections as $memberId => $action) {
                $memberId = (int) $memberId;
                $action   = (int) $action;
                if ($action === NotifyMemberAction::KEEP) continue;

                $ipIds = $this->redirects->memberIpIds($memberId);
                if ($ipIds->isEmpty()) continue;

                if ($action === NotifyMemberAction::DEACTIVATE) {
                    $result->redirectsDeactivated += $this->redirects->remove($message->id, $ipIds);
                } elseif ($action === NotifyMemberAction::ACTIVATE) {
                    if (!$message->ignore_whitelist && isset($whitelisted[$memberId])) continue;
                    $result->redirectsActivated += $this->redirects->replace($message->id, $ipIds, $userId, $comment ?: null, $now);
                }
            }
        });

        $personal = MemberPlaceholders::usedIn($message->email_text) || MemberPlaceholders::usedIn($message->sms_text);
        if ($personal) {
            // per-člen dotazy + QR: na ~2000 členů déle než výchozích 30 s
            @set_time_limit(600);
        }
        $vars = [];
        $varsFor = function (int $memberId) use (&$vars): array {
            return $vars[$memberId] ??= $this->placeholders->forMember($memberId);
        };

        if ($message->email_text && $emailMemberIds) {
            $subject = Outbox::subject($message->name);
            $body    = str_replace('{comment}', $comment, $message->email_text);
            if (MemberPlaceholders::usedIn($body)) {
                foreach ($this->redirects->contactsByMember($emailMemberIds, Outbox::CONTACT_EMAIL) as $memberId => $emails) {
                    [$personalBody, $png] = $this->qr->embed(Message::substitute($body, $varsFor($memberId)), $memberId);
                    foreach ($emails as $to) {
                        $id = (int) DB::table('email_queues')->insertGetId([
                            'from' => Outbox::from(), 'to' => $to, 'subject' => $subject, 'body' => $personalBody, 'state' => 0, 'access_time' => $now,
                        ]);
                        if ($png !== null) {
                            $this->qr->attach($id, $png);
                        }
                        $result->emails++;
                    }
                }
            } else {
                $result->emails = Outbox::insertChunked('email_queues', $this->redirects->contacts($emailMemberIds, Outbox::CONTACT_EMAIL)->map(fn ($to) => [
                    'from' => Outbox::from(), 'to' => $to, 'subject' => $subject, 'body' => $body, 'state' => 0, 'access_time' => $now,
                ]));
            }
        }

        if ($message->sms_text && ($gateway = Outbox::smsGateway()) && $smsMemberIds) {
            $text = str_replace('{comment}', $comment, $message->sms_text);
            if (MemberPlaceholders::usedIn($text)) {
                $rows = [];
                foreach ($this->redirects->contactsByMember($smsMemberIds, Outbox::CONTACT_PHONE) as $memberId => $phones) {
                    $personalText = str_replace(PaymentQrEmbed::PLACEHOLDER, '', Message::substitute($text, $varsFor($memberId), false));
                    foreach ($phones as $phone) {
                        $rows[] = Outbox::smsRow($userId, $now, $personalText, $phone, $gateway);
                    }
                }
                $result->sms = Outbox::insertChunked('sms_messages', $rows);
            } else {
                $result->sms = Outbox::insertChunked('sms_messages', $this->redirects->contacts($smsMemberIds, Outbox::CONTACT_PHONE)
                    ->map(fn ($phone) => Outbox::smsRow($userId, $now, $text, $phone, $gateway)));
            }
        }

        if ($result->redirectsActivated || $result->redirectsDeactivated) {
            AuditLogger::log('notified', 'messages_ip_addresses', $message->id, null, [
                'message_id'        => $message->id,
                'redir_activated'   => $result->redirectsActivated,
                'redir_deactivated' => $result->redirectsDeactivated,
            ]);
        }

        return $result;
    }
}
