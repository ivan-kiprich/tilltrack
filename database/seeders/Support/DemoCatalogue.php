<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

/**
 * Static, Faker-free catalogue of realistic phone-accessory products for DemoSeeder.
 *
 * Every category has 6 base items x 5 variants (210 products). Prices are integer cents.
 */
final class DemoCatalogue
{
    /**
     * @return array<string, array{bases: list<array{name: string, price: int, cost_percent: int}>, variants: list<array{label: string, delta: int}>}>
     */
    private static function definitions(): array
    {
        return [
            'Chargers' => [
                'bases' => [
                    ['name' => 'Anker 20W USB-C Wall Charger', 'price' => 1499, 'cost_percent' => 62],
                    ['name' => 'Baseus 65W GaN Fast Charger', 'price' => 3999, 'cost_percent' => 60],
                    ['name' => 'Samsung 25W Super Fast Charger', 'price' => 2299, 'cost_percent' => 64],
                    ['name' => 'Belkin 3-Port USB Wall Charger', 'price' => 3499, 'cost_percent' => 61],
                    ['name' => 'UGREEN 45W Dual Port Charger', 'price' => 2799, 'cost_percent' => 58],
                    ['name' => 'Spigen 30W PD Charger', 'price' => 2499, 'cost_percent' => 63],
                ],
                'variants' => [['label' => 'White', 'delta' => 0], ['label' => 'Black', 'delta' => 0], ['label' => 'Grey', 'delta' => 100], ['label' => 'Blue', 'delta' => 150], ['label' => 'Pink', 'delta' => 150]],
            ],
            'Cables' => [
                'bases' => [
                    ['name' => 'USB-C to USB-C Cable', 'price' => 899, 'cost_percent' => 45],
                    ['name' => 'USB-C to Lightning Cable', 'price' => 1599, 'cost_percent' => 50],
                    ['name' => 'Micro-USB Charging Cable', 'price' => 599, 'cost_percent' => 42],
                    ['name' => 'Braided USB-A to USB-C Cable', 'price' => 999, 'cost_percent' => 46],
                    ['name' => 'HDMI 2.1 Cable', 'price' => 1899, 'cost_percent' => 48],
                    ['name' => '3.5mm Aux Audio Cable', 'price' => 699, 'cost_percent' => 44],
                ],
                'variants' => [['label' => '0.5 m', 'delta' => 0], ['label' => '1 m', 'delta' => 100], ['label' => '1.5 m', 'delta' => 200], ['label' => '2 m', 'delta' => 300], ['label' => '3 m', 'delta' => 500]],
            ],
            'Covers' => [
                'bases' => [
                    ['name' => 'iPhone 15 Silicone Case', 'price' => 1899, 'cost_percent' => 40],
                    ['name' => 'iPhone 15 Pro Clear Case', 'price' => 1599, 'cost_percent' => 38],
                    ['name' => 'Galaxy S24 Armor Case', 'price' => 2199, 'cost_percent' => 42],
                    ['name' => 'Pixel 8 Slim Case', 'price' => 1499, 'cost_percent' => 39],
                    ['name' => 'Galaxy A55 Wallet Case', 'price' => 2499, 'cost_percent' => 44],
                    ['name' => 'Xiaomi 14 Soft Case', 'price' => 1299, 'cost_percent' => 37],
                ],
                'variants' => [['label' => 'Black', 'delta' => 0], ['label' => 'Navy', 'delta' => 0], ['label' => 'Red', 'delta' => 0], ['label' => 'Forest Green', 'delta' => 100], ['label' => 'Transparent', 'delta' => 0]],
            ],
            'Earphones' => [
                'bases' => [
                    ['name' => 'Wired In-Ear Earphones', 'price' => 1299, 'cost_percent' => 48],
                    ['name' => 'Bluetooth Neckband Earphones', 'price' => 2499, 'cost_percent' => 55],
                    ['name' => 'True Wireless Earbuds', 'price' => 4999, 'cost_percent' => 58],
                    ['name' => 'Over-Ear Bluetooth Headphones', 'price' => 5999, 'cost_percent' => 60],
                    ['name' => 'Gaming Headset with Microphone', 'price' => 4499, 'cost_percent' => 57],
                    ['name' => 'Sport Earhook Earphones', 'price' => 2999, 'cost_percent' => 54],
                ],
                'variants' => [['label' => 'Black', 'delta' => 0], ['label' => 'White', 'delta' => 0], ['label' => 'Blue', 'delta' => 100], ['label' => 'Red', 'delta' => 100], ['label' => 'Grey', 'delta' => 0]],
            ],
            'Screen Protectors' => [
                'bases' => [
                    ['name' => 'iPhone 15 Screen Protector', 'price' => 999, 'cost_percent' => 30],
                    ['name' => 'iPhone 15 Pro Screen Protector', 'price' => 1199, 'cost_percent' => 30],
                    ['name' => 'Galaxy S24 Screen Protector', 'price' => 1099, 'cost_percent' => 32],
                    ['name' => 'Galaxy A55 Screen Protector', 'price' => 799, 'cost_percent' => 28],
                    ['name' => 'Pixel 8 Screen Protector', 'price' => 999, 'cost_percent' => 31],
                    ['name' => 'Xiaomi 14 Screen Protector', 'price' => 899, 'cost_percent' => 29],
                ],
                'variants' => [['label' => 'Clear', 'delta' => 0], ['label' => 'Matte', 'delta' => 100], ['label' => 'Privacy', 'delta' => 300], ['label' => 'Anti-Blue Light', 'delta' => 200], ['label' => 'Full Cover', 'delta' => 150]],
            ],
            'Power Banks' => [
                'bases' => [
                    ['name' => 'Anker 10000mAh Power Bank', 'price' => 2999, 'cost_percent' => 62],
                    ['name' => 'Xiaomi 20000mAh Power Bank', 'price' => 3499, 'cost_percent' => 60],
                    ['name' => 'Baseus 20W Slim Power Bank', 'price' => 3299, 'cost_percent' => 61],
                    ['name' => 'Magnetic Wireless Power Bank', 'price' => 3999, 'cost_percent' => 64],
                    ['name' => 'Solar Power Bank 15000mAh', 'price' => 3799, 'cost_percent' => 66],
                    ['name' => 'Mini Pocket Power Bank 5000mAh', 'price' => 1899, 'cost_percent' => 59],
                ],
                'variants' => [['label' => 'Black', 'delta' => 0], ['label' => 'White', 'delta' => 0], ['label' => 'Blue', 'delta' => 100], ['label' => 'Green', 'delta' => 100], ['label' => 'Rose Gold', 'delta' => 200]],
            ],
            'Accessories' => [
                'bases' => [
                    ['name' => 'Magnetic Car Phone Mount', 'price' => 1799, 'cost_percent' => 50],
                    ['name' => 'Phone Ring Holder', 'price' => 599, 'cost_percent' => 35],
                    ['name' => 'Flexible Phone Tripod', 'price' => 1999, 'cost_percent' => 52],
                    ['name' => 'Bluetooth Selfie Stick', 'price' => 2299, 'cost_percent' => 54],
                    ['name' => 'Lanyard Phone Strap', 'price' => 799, 'cost_percent' => 36],
                    ['name' => 'Cable Organizer Clips', 'price' => 499, 'cost_percent' => 33],
                ],
                'variants' => [['label' => 'Black', 'delta' => 0], ['label' => 'Silver', 'delta' => 50], ['label' => 'Blue', 'delta' => 0], ['label' => 'Red', 'delta' => 0], ['label' => 'Green', 'delta' => 0]],
            ],
        ];
    }

    /**
     * Products per category, as integer cents. Names are unique within a category.
     *
     * @return array<string, list<array{name: string, cost: int, price: int}>>
     */
    public static function all(): array
    {
        $catalogue = [];

        foreach (self::definitions() as $category => $definition) {
            $products = [];

            foreach ($definition['bases'] as $base) {
                foreach ($definition['variants'] as $variant) {
                    $price = $base['price'] + $variant['delta'];

                    $products[] = [
                        'name' => $base['name'].' - '.$variant['label'],
                        'cost' => intdiv($price * $base['cost_percent'], 100),
                        'price' => $price,
                    ];
                }
            }

            $catalogue[$category] = $products;
        }

        return $catalogue;
    }

    public static function size(): int
    {
        $total = 0;

        foreach (self::all() as $products) {
            $total += count($products);
        }

        return $total;
    }
}
