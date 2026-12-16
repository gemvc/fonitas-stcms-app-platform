<?php

declare(strict_types=1);

namespace Fonitas\Platform\FonitasIntegration;

final readonly class Offer
{
    private const PERIODS = ['ONE_TIME', 'MONTHLY', 'QUARTERLY', 'SEMIANNUAL', 'YEARLY'];
    private const MODELS = ['FREEMIUM', 'TRIAL', 'ONE_TIME', 'MONTHLY', 'QUARTERLY', 'SEMIANNUAL', 'YEARLY', 'ONE_TIME_YEARLY_SUPPORT'];

    private function __construct(
        public string $id,
        public string $title,
        public int $amountMinor,
        public string $period,
        public int $discount,
        public string $model,
        public string $edition,
        public int $seats,
        public int $devicesPerSeat,
        public array $platforms,
        public ?int $supportMinor,
        public ?int $trialDays,
    ) {
    }

    public static function parse(array $row): ?self
    {
        // Legacy caller-priced and non-checkout-ready offers are intentionally excluded.
        if (($row['checkout_ready'] ?? null) !== true || !is_array($row['license_definition'] ?? null)) {
            return null;
        }
        $definition = $row['license_definition'];
        $price = $definition['pricing'] ?? null;
        $terms = $definition['license_terms'] ?? null;
        $model = $definition['billing_model'] ?? ($price['billing_period'] ?? null);
        $support = $definition['support_pricing'] ?? null;
        $trialDays = $terms['trial_days'] ?? null;
        if (!Identifiers::uuid($row['id'] ?? null) || !is_string($row['title'] ?? null)
            || trim($row['title']) === '' || strlen($row['title']) > 1024
            || !is_int($row['discount_percent'] ?? null) || $row['discount_percent'] < 0 || $row['discount_percent'] > 100
            || ($definition['revision'] ?? null) !== 1 || !self::validPrice($price) || !is_array($terms)
            || !in_array($model, self::MODELS, true) || !is_string($terms['edition_id'] ?? null)
            || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $terms['edition_id']) || strlen($terms['edition_id']) > 64
            || !is_int($terms['seats'] ?? null) || $terms['seats'] < 1 || $terms['seats'] > 10000
            || !is_int($terms['devices_per_seat'] ?? null) || $terms['devices_per_seat'] < 1 || $terms['devices_per_seat'] > 100
            || !is_array($terms['covered_platforms'] ?? null) || !array_is_list($terms['covered_platforms'])
            || count($terms['covered_platforms']) < 1 || count($terms['covered_platforms']) > 32
            || ($support !== null && (!self::validPrice($support) || $support['billing_period'] !== 'YEARLY' || $support['amount_minor'] <= 0))
            || ($model === 'ONE_TIME_YEARLY_SUPPORT') !== ($support !== null)
            || ($trialDays !== null && (!is_int($trialDays) || $trialDays < 1 || $trialDays > 365))
            || ($model === 'TRIAL') !== ($trialDays !== null)
            || (in_array($model, ['FREEMIUM','TRIAL'], true) && ($price['amount_minor'] !== 0 || $price['billing_period'] !== 'ONE_TIME'))) {
            throw new ContractError('Unsupported licensed offer contract.');
        }
        foreach ($terms['covered_platforms'] as $platform) {
            if (!is_string($platform) || preg_match('/^[A-Z][A-Z0-9_]{1,31}$/D', $platform) !== 1) {
                throw new ContractError('Invalid offer platform.');
            }
        }
        return new self(
            $row['id'], $row['title'], $price['amount_minor'], $price['billing_period'], $row['discount_percent'],
            $model, $terms['edition_id'], $terms['seats'], $terms['devices_per_seat'],
            $terms['covered_platforms'], $support['amount_minor'] ?? null, $trialDays,
        );
    }

    private static function validPrice(mixed $price): bool
    {
        return is_array($price) && is_int($price['amount_minor'] ?? null)
            && $price['amount_minor'] >= 0 && $price['amount_minor'] <= 2147483647
            && ($price['currency'] ?? null) === 'EUR'
            && in_array($price['billing_period'] ?? null, self::PERIODS, true);
    }

    private static function euros(int $minor, string $locale): string
    {
        return intdiv($minor, 100) . ($locale === 'de' ? ',' : '.')
            . str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT) . ' EUR';
    }

    public function forView(string $locale): array
    {
        return [
            'id' => $this->id, 'title' => $this->title, 'price' => self::euros($this->amountMinor, $locale),
            'period' => $this->period, 'discount' => $this->discount, 'model' => $this->model,
            'edition' => $this->edition, 'seats' => $this->seats, 'devices' => $this->devicesPerSeat,
            'platforms' => $this->platforms,
            'support' => $this->supportMinor === null ? null : self::euros($this->supportMinor, $locale),
            'trial_days' => $this->trialDays,
        ];
    }
}
