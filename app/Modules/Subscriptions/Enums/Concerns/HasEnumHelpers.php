<?php

namespace App\Modules\Subscriptions\Enums\Concerns;

trait HasEnumHelpers
{
    /**
     * Return all backed string values of the enum.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn(self $case) => $case->value, self::cases());
    }

    /**
     * Return label/value option pairs suitable for API metadata and UI dropdowns.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function options(): array
    {
        return array_map(static function (self $case) {
            $option = [
                'value' => $case->value,
                'label' => method_exists($case, 'label') ? $case->label() : $case->name,
            ];

            if (method_exists($case, 'icon')) {
                $option['icon'] = $case->icon();
            }

            if (method_exists($case, 'color')) {
                $option['color'] = $case->color();
            }

            return $option;
        }, self::cases());
    }
}
