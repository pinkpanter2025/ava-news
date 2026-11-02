<?php

namespace Database\Seeders;

use App\Models\PriceItem;
use Illuminate\Database\Seeder;

/** اقلام بازار (فقط تعریف؛ بدون قیمت و تاریخچه) */
class PriceItemSeeder extends Seeder
{
    /** @return list<array{key: string, fa: string, en: string, unit: string}> */
    private function items(): array
    {
        return [
            ['key' => 'usd', 'fa' => 'دلار', 'en' => 'US Dollar', 'unit' => 'تومان'],
            ['key' => 'eur', 'fa' => 'یورو', 'en' => 'Euro', 'unit' => 'تومان'],
            ['key' => 'coin_emami', 'fa' => 'سکه امامی', 'en' => 'Emami Gold Coin', 'unit' => 'تومان'],
            ['key' => 'gold_18k', 'fa' => 'طلای ۱۸ عیار', 'en' => '18K Gold', 'unit' => 'تومان'],
            ['key' => 'tse_index', 'fa' => 'شاخص بورس', 'en' => 'Tehran Stock Index', 'unit' => 'امتیاز'],
        ];
    }

    public function run(): void
    {
        foreach ($this->items() as $index => $item) {
            PriceItem::firstOrCreate(['key' => $item['key']], [
                'name' => ['fa' => $item['fa'], 'en' => $item['en']],
                'unit' => $item['unit'],
                'sort_order' => $index + 1,
                'show_in_ticker' => true,
                'show_in_table' => true,
            ]);
        }
    }
}
