<?php
declare(strict_types=1);

namespace PostMap;

/** Немного переводов, которые нужны на сервере (названия папок по умолчанию, язык для ИИ). */
final class I18n
{
    public const LANGS = ['ru', 'en', 'nl'];

    public const LANG_NAMES = ['ru' => 'Russian', 'en' => 'English', 'nl' => 'Dutch'];

    public const DEFAULT_FOLDERS = [
        // key => [ru, en, nl, color, icon, описание для ИИ]
        'receipts'  => ['Чеки', 'Receipts', 'Bonnetjes', '#C8553D', 'receipt',
            'Receipts and proofs of payment (bonnetjes, kassabonnen, betaalbewijzen) for things already paid'],
        'quotes'    => ['Оферты', 'Quotes', 'Offertes', '#D9A441', 'quote',
            'Quotes and offers not yet accepted (offertes, aanbiedingen, prijsopgaven)'],
        'purchases' => ['Покупки', 'Purchases', 'Aankopen', '#6B8F71', 'cart',
            'Orders, invoices for bought goods/services, delivery notes, warranties (bestellingen, facturen, garantie)'],
        'lease'     => ['Лизинг', 'Lease', 'Lease', '#2A7F8E', 'car',
            'Car lease / leasing contracts and lease invoices (leasecontract, leasemaatschappij)'],
        'taxes'     => ['Налоги', 'Taxes', 'Belastingen', '#1F3A5F', 'landmark',
            'Tax letters: Belastingdienst, aanslag, aangifte, toeslagen, gemeentelijke belastingen, waterschap'],
        'other'     => ['Прочее', 'Other', 'Overig', '#6B7280', 'box',
            'Anything that does not fit the other folders'],
    ];

    public static function folderName(string $key, string $lang): string
    {
        $idx = array_search($lang, self::LANGS, true);
        return self::DEFAULT_FOLDERS[$key][$idx === false ? 0 : $idx] ?? $key;
    }
}
