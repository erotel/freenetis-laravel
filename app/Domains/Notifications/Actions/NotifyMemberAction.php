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
 * Upozornění jednoho člena zprávou (karta člena): přesměrování všech jeho IP
 * (aktivace upsertem / deaktivace), e-mail a SMS na jeho kontakty. Whitelist
 * se tu NEuplatňuje (na rozdíl od hromadného {@see NotifyMembersAction}).
 * {comment} a členské placeholdery ({balance}, {variable_symbol},
 * {payment_qr}…) se dosadí jako hromadně. Oprávnění kontroluje volající.
 */
class NotifyMemberAction
{
    public const ACTIVATE   = 1;
    public const KEEP       = 2;
    public const DEACTIVATE = 3;

    public function __construct(
        private RedirectionRepository $redirects,
        private MemberPlaceholders $placeholders,
        private PaymentQrEmbed $qr,
    ) {
    }

    public function handle(int $memberId, object $message, string $comment, int $redirection, int $email, int $sms, ?int $userId): NotificationResult
    {
        $result = new NotificationResult();

        if ($redirection !== self::KEEP) {
            $ipIds = $this->redirects->memberIpIds($memberId);
            if ($redirection === self::ACTIVATE) {
                $result->redirectsActivated = $this->redirects->upsert($message->id, $ipIds, $userId, $comment ?: null, now()->format('Y-m-d H:i:s'));
            } elseif ($redirection === self::DEACTIVATE) {
                $result->redirectsDeactivated = $this->redirects->remove($message->id, $ipIds);
            }
        }

        $vars = null;
        $render = function (string $text, bool $html) use ($memberId, $comment, &$vars): string {
            $text = str_replace('{comment}', $comment, $text);
            if (!MemberPlaceholders::usedIn($text)) {
                return $text;
            }
            return Message::substitute($text, $vars ??= $this->placeholders->forMember($memberId), $html);
        };

        if ($email === self::ACTIVATE && $message->email_text) {
            [$body, $png] = $this->qr->embed($render($message->email_text, true), $memberId);
            foreach ($this->redirects->contacts([$memberId], Outbox::CONTACT_EMAIL) as $to) {
                $id = (int) DB::table('email_queues')->insertGetId([
                    'from' => Outbox::from(), 'to' => $to, 'subject' => Outbox::subject($message->name), 'body' => $body, 'state' => 0,
                ]);
                if ($png !== null) {
                    $this->qr->attach($id, $png);
                }
                $result->emails++;
            }
        }

        if ($sms === self::ACTIVATE && $message->sms_text && ($gateway = Outbox::smsGateway())) {
            $phones = $this->redirects->contacts([$memberId], Outbox::CONTACT_PHONE);
            $now    = now()->format('Y-m-d H:i:s');
            $text   = str_replace(PaymentQrEmbed::PLACEHOLDER, '', $render($message->sms_text, false));
            DB::transaction(function () use ($phones, $text, $userId, $now, $gateway, $result) {
                foreach ($phones as $phone) {
                    DB::table('sms_messages')->insert(Outbox::smsRow($userId, $now, $text, $phone, $gateway));
                    $result->sms++;
                }
            });
        }

        if ($result->redirectsActivated || $result->redirectsDeactivated) {
            AuditLogger::log('notified', 'messages_ip_addresses', $memberId, null, [
                'member_id'         => $memberId,
                'redir_activated'   => $result->redirectsActivated,
                'redir_deactivated' => $result->redirectsDeactivated,
            ]);
        }

        return $result;
    }
}
