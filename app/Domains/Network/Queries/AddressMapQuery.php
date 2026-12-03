<?php

namespace App\Domains\Network\Queries;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;

/**
 * Mapa adres (náhrada Kohana subnets/address_map): rozsahy z nastavení
 * `address_ranges` rozdělené po /24 řádcích, v každém řádku podsítě jako
 * úseky s obsazeností. Souvislé prázdné řádky se slučují do jednoho.
 * Podsítě mimo nastavené rozsahy jdou do rozsahů po /16.
 */
class AddressMapQuery
{
    /**
     * @return list<array{cidr:string, total:int, used:int, subnets:int, rows:list<array>}>
     *   řádek: ['type'=>'row', 'prefix'=>'10.133.5', 'blocks'=>[...]] nebo
     *          ['type'=>'gap', 'from'=>'10.133.100', 'to'=>'10.133.120', 'count'=>21]
     *   blok:  ['id','name','cidr','start'(0–255),'len'(1–256),'size','used','first'(bool)]
     */
    public function build(): array
    {
        $subnets = DB::table('subnets as s')
            ->leftJoin(DB::raw('(SELECT subnet_id, COUNT(*) n FROM ip_addresses WHERE subnet_id IS NOT NULL GROUP BY subnet_id) ip'), 'ip.subnet_id', '=', 's.id')
            ->get(['s.id', 's.name', 's.network_address', 's.netmask', DB::raw('COALESCE(ip.n, 0) AS used')])
            ->map(function ($s) {
                $net  = ip2long((string) $s->network_address);
                $mask = ip2long((string) $s->netmask);
                if ($net === false || $mask === false) {
                    return null;
                }
                $size = (~$mask & 0xFFFFFFFF) + 1;
                $net &= $mask;
                $bits = 32 - (int) log($size, 2);
                return (object) ['id' => (int) $s->id, 'name' => (string) $s->name, 'start' => $net, 'end' => $net + $size - 1,
                    'size' => $size, 'used' => (int) $s->used, 'cidr' => long2ip($net) . '/' . $bits];
            })
            ->filter()
            ->sortBy('start')
            ->values();

        $ranges = $this->configuredRanges();
        // podsítě mimo nastavené rozsahy → jejich /16
        foreach ($subnets as $s) {
            if (!$this->inAny($s->start, $ranges)) {
                $start = $s->start & 0xFFFF0000;
                $ranges[] = ['start' => $start, 'end' => $start + 0xFFFF, 'cidr' => long2ip($start) . '/16'];
            }
        }
        $ranges = collect($ranges)->unique('start')->sortBy('start')->values()->all();

        $map = [];
        foreach ($ranges as $r) {
            $inRange = $subnets->filter(fn ($s) => $s->start >= $r['start'] && $s->start <= $r['end']);
            $map[] = [
                'cidr'    => $r['cidr'],
                'total'   => $r['end'] - $r['start'] + 1,
                'covered' => (int) $inRange->sum(fn ($s) => min($s->end, $r['end']) - $s->start + 1),
                'subnets' => $inRange->count(),
                'rows'    => $this->rows($r, $inRange->all()),
            ];
        }
        return $map;
    }

    /** @return list<array{start:int,end:int,cidr:string}> */
    private function configuredRanges(): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', (string) Setting::get('address_ranges', '')))) as $item) {
            [$addr, $bits] = array_pad(explode('/', $item, 2), 2, '32');
            $start = ip2long($addr);
            $bits  = (int) $bits;
            if ($start === false || $bits < 8 || $bits > 32) {
                continue;
            }
            $size  = 1 << (32 - $bits);
            $start &= ~($size - 1) & 0xFFFFFFFF;
            $out[] = ['start' => $start, 'end' => $start + $size - 1, 'cidr' => long2ip($start) . '/' . $bits];
        }
        return $out;
    }

    private function inAny(int $ip, array $ranges): bool
    {
        foreach ($ranges as $r) {
            if ($ip >= $r['start'] && $ip <= $r['end']) {
                return true;
            }
        }
        return false;
    }

    private function rows(array $range, array $subnets): array
    {
        // bloky po /24 řádcích (podsíť větší než /24 se rozloží do více řádků)
        $byRow = [];
        foreach ($subnets as $s) {
            $first = true;
            for ($p = $s->start; $p <= min($s->end, $range['end']); ) {
                $row    = $p & 0xFFFFFF00;
                $rowEnd = min($row + 255, $s->end);
                $byRow[$row][] = ['id' => $s->id, 'name' => $s->name, 'cidr' => $s->cidr, 'start' => $p - $row,
                    'len' => $rowEnd - $p + 1, 'size' => $s->size, 'used' => $s->used, 'first' => $first];
                $first = false;
                $p = $rowEnd + 1;
            }
        }

        $rows = [];
        $gap  = null;
        for ($row = $range['start'] & 0xFFFFFF00; $row <= $range['end']; $row += 256) {
            $prefix = substr(long2ip($row), 0, -2);
            if (!isset($byRow[$row])) {
                $gap = $gap ? ['type' => 'gap', 'from' => $gap['from'], 'to' => $prefix, 'count' => $gap['count'] + 1]
                            : ['type' => 'gap', 'from' => $prefix, 'to' => $prefix, 'count' => 1];
                continue;
            }
            if ($gap) {
                $rows[] = $gap;
                $gap = null;
            }
            $rows[] = ['type' => 'row', 'prefix' => $prefix, 'blocks' => $byRow[$row]];
        }
        if ($gap) {
            $rows[] = $gap;
        }
        return $rows;
    }
}
