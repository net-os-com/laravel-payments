<?php

namespace NetOS\Payments\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use NetOS\Payments\Enums\DiscountCodeSource;
use NetOS\Payments\Enums\DiscountCodeStatus;
use NetOS\Payments\Enums\DiscountCodeType;
use NetOS\Payments\Enums\Provider;
use NetOS\Payments\Models\Concerns\UsesTenantConnection;

/**
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property string $code
 * @property DiscountCodeType $type
 * @property int $percent_off
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $valid_until
 * @property Provider $provider
 * @property string $provider_account_id
 * @property string $provider_coupon_id
 * @property string $provider_promotion_code_id
 * @property DiscountCodeSource $source
 * @property int $times_redeemed
 * @property int|null $created_by
 * @property CarbonImmutable|null $deactivated_at
 * @property int|null $deactivated_by
 * @property CarbonImmutable|null $deleted_at Deleted at the provider; the row stays for its history.
 * @property CarbonImmutable $created_at
 * @property DiscountCodeStatus $status
 */
class PaymentDiscountCode extends Model
{
    use UsesTenantConnection;

    /** @var list<string> */
    protected $fillable = [
        'name',
        'description',
        'code',
        'type',
        'percent_off',
        'valid_from',
        'valid_until',
        'provider',
        'provider_account_id',
        'provider_coupon_id',
        'provider_promotion_code_id',
        'source',
        'times_redeemed',
        'created_by',
        'deactivated_at',
        'deactivated_by',
        'deleted_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'source' => DiscountCodeSource::APP->value,
        'times_redeemed' => 0,
    ];

    /**
     * @param Builder<self> $query
     */
    public function scopeWhereCode(Builder $query, string $code): void
    {
        $query->where('code', mb_strtoupper(mb_trim($code)));
    }

    /**
     * The same rules as the status attribute: the first status that applies counts.
     *
     * @param Builder<self> $query
     * @param list<DiscountCodeStatus> $statuses
     */
    public function scopeWhereStatusIn(Builder $query, array $statuses): void
    {
        $conditions = [
            DiscountCodeStatus::DELETED->value => fn (Builder $query) => $query->whereNotNull('deleted_at'),
            DiscountCodeStatus::USED->value => fn (Builder $query) => $query
                ->where('type', DiscountCodeType::ONE_TIME)
                ->where('times_redeemed', '>', 0),
            DiscountCodeStatus::EXPIRED->value => fn (Builder $query) => $query
                ->whereNotNull('valid_until')
                ->whereDate('valid_until', '<', today()),
            DiscountCodeStatus::INACTIVE->value => fn (Builder $query) => $query->whereNotNull('deactivated_at'),
            DiscountCodeStatus::SCHEDULED->value => fn (Builder $query) => $query->whereDate('valid_from', '>', today()),
            DiscountCodeStatus::ACTIVE->value => fn (Builder $query) => $query,
        ];

        $query->where(function (Builder $query) use ($conditions, $statuses): void {
            $query->whereRaw('1 = 0');
            $earlier = [];

            foreach ($conditions as $status => $condition) {
                if (in_array(DiscountCodeStatus::from($status), $statuses, true)) {
                    $query->orWhere(function (Builder $query) use ($condition, $earlier): void {
                        $condition($query);

                        foreach ($earlier as $earlierCondition) {
                            $query->whereNot($earlierCondition);
                        }
                    });
                }

                $earlier[] = $condition;
            }
        });
    }

    public function status(): Attribute
    {
        return Attribute::get(fn (): DiscountCodeStatus => match (true) {
            $this->deleted_at !== null => DiscountCodeStatus::DELETED,
            $this->type === DiscountCodeType::ONE_TIME && $this->times_redeemed > 0 => DiscountCodeStatus::USED,
            $this->valid_until !== null && $this->valid_until->isBefore(today()) => DiscountCodeStatus::EXPIRED,
            $this->deactivated_at !== null => DiscountCodeStatus::INACTIVE,
            $this->valid_from->isAfter(today()) => DiscountCodeStatus::SCHEDULED,
            default => DiscountCodeStatus::ACTIVE,
        })->withoutObjectCaching();
    }

    protected function casts(): array
    {
        return [
            'type' => DiscountCodeType::class,
            'percent_off' => 'integer',
            'valid_from' => 'immutable_date',
            'valid_until' => 'immutable_date',
            'provider' => Provider::class,
            'source' => DiscountCodeSource::class,
            'times_redeemed' => 'integer',
            'deactivated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
