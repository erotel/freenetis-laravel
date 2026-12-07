<?php

namespace App\Domains\Notifications\Support;

use App\Domains\Billing\Documents\PaymentQrService;
use Illuminate\Support\Facades\DB;

/**
 * {payment_qr} v e-mailu: QR platba podle tarifu člena jako inline (cid)
 * obrázek — spolehlivě i v Gmailu. Když QR nejde sestavit (chybí účet / VS /
 * tarif), placeholder zmizí.
 */
class PaymentQrEmbed
{
    public const PLACEHOLDER = '{payment_qr}';

    public function __construct(private PaymentQrService $payments)
    {
    }

    /** @return array{0:string, 1:?string} [tělo, PNG nebo null] */
    public function embed(string $body, int $memberId): array
    {
        if (!str_contains($body, self::PLACEHOLDER)) {
            return [$body, null];
        }
        $png = $this->payments->pngBytesForMember($memberId);
        return [str_replace(self::PLACEHOLDER, $png
            ? '<img src="cid:payment_qr.png" alt="QR platba" width="200" height="200" style="width:200px;height:200px">'
            : '', $body), $png];
    }

    public function attach(int $emailQueueId, string $png): void
    {
        $dir = storage_path('app/private/qr');
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $path = $dir . '/qr_' . $emailQueueId . '.png';
        file_put_contents($path, $png);

        DB::table('email_queue_attachments')->insert([
            'email_queue_id' => $emailQueueId, 'path' => $path, 'name' => 'payment_qr.png', 'mime' => 'image/png', 'inline' => 1, 'created_at' => now(),
        ]);
    }
}
