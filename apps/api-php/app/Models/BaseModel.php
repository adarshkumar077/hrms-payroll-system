<?php

namespace App\Models;

use App\Models\Concerns\HasCuid;
use App\Support\Money;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Base for models over the Prisma-managed schema:
 *  - string (cuid) primary keys generated client-side;
 *  - TIMESTAMP(3) WITHOUT TIME ZONE columns hold UTC (app.timezone = UTC);
 *  - no mass-assignment guard (callers/FormRequests validate);
 *  - toApi() returns the Nest/Prisma JSON shape (camelCase keys, ISO-UTC dates, money as numbers).
 */
abstract class BaseModel extends Model
{
    use HasCuid;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function serializeDate(DateTimeInterface $date): string
    {
        return \Carbon\CarbonImmutable::instance($date)->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    /** @return array<string,mixed> */
    public function toApi(): array
    {
        $out = [];
        foreach ($this->attributesToArray() as $k => $v) {
            $out[Str::camel($k)] = Money::serializeMoney($v);
        }
        foreach ($this->getRelations() as $name => $rel) {
            $out[Str::camel($name)] = $rel instanceof Collection
                ? $rel->map(fn ($m) => $m->toApi())->values()->all()
                : ($rel?->toApi());
        }

        return $out;
    }
}
