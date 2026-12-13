<?php

namespace App\Enums;

/** How the rent of one of the kiln's machines is counted. */
enum RentBasis: string
{
    case PerHour = 'per_hour';
    case PerDay = 'per_day';

    public function label(): string
    {
        return match ($this) {
            self::PerHour => __('Per hour'),
            self::PerDay => __('Per day'),
        };
    }

    /** What the rate is for, e.g. "per hour". */
    public function rateUnit(): string
    {
        return match ($this) {
            self::PerHour => __('per hour'),
            self::PerDay => __('per day'),
        };
    }

    /** What a work entry counts. */
    public function quantityLabel(): string
    {
        return match ($this) {
            self::PerHour => __('Hours'),
            self::PerDay => __('Days'),
        };
    }

    /** Decimal places of the quantity: quarter hours, half days. */
    public function decimals(): int
    {
        return match ($this) {
            self::PerHour => 2,
            self::PerDay => 1,
        };
    }

    /** The most one machine can work on one date. */
    public function maxPerDate(): int
    {
        return match ($this) {
            self::PerHour => 24,
            self::PerDay => 1,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
