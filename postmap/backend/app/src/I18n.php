<?php
declare(strict_types=1);

namespace PostMap;

/**
 * Языки на сервере: какие бывают, как называть их для ИИ, названия папок по умолчанию.
 * Порядок = порядок в настройках. Первый язык — язык по умолчанию.
 * Новый язык: добавить код в LANGS и LANG_NAMES, названия папок ниже, и файл frontend/i18n/<код>.json.
 */
final class I18n
{
    public const DEFAULT = 'nl';

    public const LANGS = ['nl', 'en', 'pl', 'ru', 'uk', 'tr'];

    /** Название языка по-английски — так его понимает ИИ. */
    public const LANG_NAMES = [
        'nl' => 'Dutch', 'en' => 'English', 'pl' => 'Polish', 'ru' => 'Russian', 'uk' => 'Ukrainian', 'tr' => 'Turkish',
    ];

    public const DEFAULT_FOLDERS = [
        'receipts' => [
            'names' => ['nl' => 'Bonnetjes', 'en' => 'Receipts', 'pl' => 'Paragony', 'ru' => 'Чеки', 'uk' => 'Чеки', 'tr' => 'Fişler'],
            'color' => '#C8553D', 'icon' => 'receipt',
            'ai' => 'Receipts and proofs of payment (bonnetjes, kassabonnen, betaalbewijzen) for things already paid',
        ],
        'quotes' => [
            'names' => ['nl' => 'Offertes', 'en' => 'Quotes', 'pl' => 'Oferty', 'ru' => 'Оферты', 'uk' => 'Пропозиції', 'tr' => 'Teklifler'],
            'color' => '#D9A441', 'icon' => 'quote',
            'ai' => 'Quotes and offers not yet accepted (offertes, aanbiedingen, prijsopgaven)',
        ],
        'purchases' => [
            'names' => ['nl' => 'Aankopen', 'en' => 'Purchases', 'pl' => 'Zakupy', 'ru' => 'Покупки', 'uk' => 'Покупки', 'tr' => 'Satın alımlar'],
            'color' => '#6B8F71', 'icon' => 'cart',
            'ai' => 'Orders, invoices for bought goods/services, delivery notes, warranties (bestellingen, facturen, garantie)',
        ],
        'lease' => [
            'names' => ['nl' => 'Lease', 'en' => 'Lease', 'pl' => 'Leasing', 'ru' => 'Лизинг', 'uk' => 'Лізинг', 'tr' => 'Leasing'],
            'color' => '#2A7F8E', 'icon' => 'car',
            'ai' => 'Car lease / leasing contracts and lease invoices (leasecontract, leasemaatschappij)',
        ],
        'taxes' => [
            'names' => ['nl' => 'Belastingen', 'en' => 'Taxes', 'pl' => 'Podatki', 'ru' => 'Налоги', 'uk' => 'Податки', 'tr' => 'Vergiler'],
            'color' => '#1F3A5F', 'icon' => 'landmark',
            'ai' => 'Tax letters: Belastingdienst, aanslag, aangifte, toeslagen, gemeentelijke belastingen, waterschap',
        ],
        'other' => [
            'names' => ['nl' => 'Overig', 'en' => 'Other', 'pl' => 'Inne', 'ru' => 'Прочее', 'uk' => 'Інше', 'tr' => 'Diğer'],
            'color' => '#6B7280', 'icon' => 'box',
            'ai' => 'Anything that does not fit the other folders',
        ],
    ];

    public static function valid(mixed $lang): bool
    {
        return is_string($lang) && in_array($lang, self::LANGS, true);
    }

    public static function folderName(string $key, string $lang): string
    {
        $names = self::DEFAULT_FOLDERS[$key]['names'] ?? null;
        if (!$names) return $key;
        return $names[$lang] ?? $names[self::DEFAULT];
    }
}
