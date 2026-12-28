<?php
/**
 * GET api/happy-hour.php  →  the Small Bites shown in the scrolling ticker, as JSON.
 *
 * Small Bites replaced the Happy Hour menu in the 2027 menu. The dishes and prices
 * are the "Small Bites" category of the food menu (data/menu.json plus the admin's
 * Menu & food changes), so a price is set in one place. The only setting here is
 * whether the ticker shows (admin/?page=happy-hour), kept in the 'happy_hour'
 * setting. The file keeps its old name so existing links and settings still work.
 */
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/menu.php';

/** The saved settings; only 'tickerEnabled' is used now. */
function small_bites_settings(): array
{
    try {
        require_once __DIR__ . '/db.php';
        $saved = db_setting('happy_hour');
    } catch (Throwable $e) {
        $saved = null;
    }
    return (is_array($saved) ? $saved : []) + ['tickerEnabled' => true];
}

function write_small_bites_settings(array $data): bool
{
    try {
        require_once __DIR__ . '/db.php';
        db_setting_save('happy_hour', $data);
        return true;
    } catch (Throwable $e) {
        error_log('write_small_bites_settings: ' . $e->getMessage());
        return false;
    }
}

/** Cents → "$8" or "$8.50". */
function small_bites_price(int $cents): string
{
    return '$' . ($cents % 100 ? number_format($cents / 100, 2) : (string) intdiv($cents, 100));
}

/** The Small Bites on the menu now, for the ticker, the dashboard and the chat. */
function small_bites_public(): array
{
    $menu = load_menu();
    $items = [];
    $low = null;
    foreach ($menu['categories'] ?? [] as $cat) {
        if ($cat['id'] !== 'small-bites') continue;
        foreach ($cat['itemIds'] as $id) {
            $it = $menu['items'][$id] ?? null;
            if (!$it || !empty($it['soldOut'])) continue;
            $price = min(array_column($it['variations'], 'price'));
            $low = $low === null ? $price : min($low, $price);
            $items[] = ['name' => str_replace(' (Small Bite)', '', $it['name']), 'price' => small_bites_price((int) $price)];
        }
    }
    return [
        'tickerEnabled' => (bool) small_bites_settings()['tickerEnabled'],
        'tickerLabel'   => 'Small Bites' . ($low === null ? '' : ' · From ' . small_bites_price((int) $low)),
        'items'         => $items,
    ];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__ && PHP_SAPI !== 'cli') {
    send_json(small_bites_public());
}
