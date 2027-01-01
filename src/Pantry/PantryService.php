<?php

declare(strict_types=1);

namespace Dashboard\Pantry;

use Dashboard\DB\Database;
use Dashboard\Knowledge\PageUrl;
use Dashboard\Settings\PreferenceService;
use Dashboard\Shopping\ShoppingService;
use Dashboard\Shopping\ShoppingText;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * On-hand food and household lots. Use-by dates follow PantryDates.
 * Writes record a pantry_events row. The caller passes who did it.
 */
final class PantryService
{
    private const MAX_BATCH = 40;

    private const MAX_ADD = 200;

    private const SOON_DAYS = 3;

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly ShoppingService $shopping,
        private readonly ?ProductLookup $lookup = null,
    ) {}

    /**
     * @param array<string, mixed> $filters
     * @return array{lots: list<array<string, mixed>>, soon_days: int}
     */
    public function listLots(int $userId, array $filters): array
    {
        $this->ensureDefaults($userId);
        $soon = $this->soonDays($filters['soon_days'] ?? self::SOON_DAYS);
        $where = ['l.user_id = ?'];
        $params = [$userId];
        $status = $this->optionalEnum($filters['status'] ?? 'on_hand', ['on_hand', 'used', 'tossed', 'expired', 'any'], 'status');
        if ($status === 'any') {
            $where[] = "l.status <> 'tossed'";
        } else {
            $where[] = 'l.status = ?';
            $params[] = $status;
        }
        if (isset($filters['location']) && $filters['location'] !== '' && $filters['location'] !== null) {
            $where[] = 'l.location = ?';
            $params[] = $this->location((string) $filters['location']);
        }
        if (isset($filters['category']) && trim((string) $filters['category']) !== '') {
            $where[] = 'p.category = ?';
            $params[] = PantryCatalog::categoryName((string) $filters['category'], 'item');
        }
        if (isset($filters['expiring_within_days']) && $filters['expiring_within_days'] !== '' && $filters['expiring_within_days'] !== null) {
            $days = $this->windowDays($filters['expiring_within_days']);
            $where[] = 'l.status = \'on_hand\' AND l.use_by IS NOT NULL AND l.use_by <= ?';
            $params[] = PantryDates::addDays($this->clock->today(), $days);
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = '(p.name_key LIKE ? OR p.upc = ? OR p.brand ILIKE ?)';
            $params[] = '%' . $this->like($this->nameKey($search)) . '%';
            $params[] = preg_replace('/\D/', '', $search) ?? '';
            $params[] = '%' . $this->like($search) . '%';
        }
        $sql = 'SELECT l.*, p.name, p.brand, p.upc, p.category, p.name_key
                FROM pantry_lots l
                JOIN pantry_products p ON p.id = l.product_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY l.location, l.use_by ASC NULLS LAST, p.name_key, l.id';
        $rows = $this->db->fetchAll($sql, $params);
        return [
            'lots' => array_map(fn (array $row): array => $this->publicLot($row, $soon), $rows),
            'soon_days' => $soon,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(int $userId, int $soonDays = self::SOON_DAYS): array
    {
        $this->ensureDefaults($userId);
        $soonDays = $this->soonDays($soonDays);
        $today = $this->clock->today();
        $soon = PantryDates::addDays($today, $soonDays);
        $counts = ['pantry' => 0, 'fridge' => 0, 'freezer' => 0];
        foreach ($this->db->fetchAll(
            "SELECT location, COUNT(*) AS n FROM pantry_lots WHERE user_id = ? AND status = 'on_hand' GROUP BY location",
            [$userId]
        ) as $row) {
            $counts[(string) $row['location']] = (int) $row['n'];
        }
        $expiring = $this->expiring($userId, $soonDays)['lots'];
        $low = $this->lowStock($userId, false, null, 'david')['products'];
        return [
            'metric_ids' => [],
            'soon_days' => $soonDays,
            'counts' => $counts,
            'expiring' => array_slice($expiring, 0, 5),
            'expiring_count' => count($expiring),
            'low_stock' => array_slice($low, 0, 5),
            'low_stock_count' => count($low),
            'today' => $today,
            'soon_on' => $soon,
        ];
    }

    /**
     * @return array{lots: list<array<string, mixed>>, days: int}
     */
    public function expiring(int $userId, int $days): array
    {
        $this->ensureDefaults($userId);
        $days = $this->windowDays($days);
        $until = PantryDates::addDays($this->clock->today(), $days);
        $rows = $this->db->fetchAll(
            "SELECT l.*, p.name, p.brand, p.upc, p.category
             FROM pantry_lots l
             JOIN pantry_products p ON p.id = l.product_id
             WHERE l.user_id = ? AND l.status = 'on_hand' AND l.use_by IS NOT NULL AND l.use_by <= ?
             ORDER BY l.use_by, p.name_key, l.id",
            [$userId, $until]
        );
        return [
            'days' => $days,
            'lots' => array_map(fn (array $row): array => $this->publicLot($row, $days), $rows),
        ];
    }

    /**
     * On-hand and expired lots that are already past use-by or best-by.
     * days is how far ahead of today to include as well. Zero is already past.
     *
     * @return array{days: int, today: string, until: string, lots: list<array<string, mixed>>}
     */
    public function pastShelfLife(int $userId, int $days = 0): array
    {
        $this->ensureDefaults($userId);
        $days = $this->windowDays($days);
        $today = $this->clock->today();
        $until = PantryDates::addDays($today, $days);
        $compare = $days === 0 ? '<' : '<=';
        $bound = $days === 0 ? $today : $until;
        $rows = $this->db->fetchAll(
            "SELECT l.*, p.name, p.brand, p.upc, p.category
             FROM pantry_lots l
             JOIN pantry_products p ON p.id = l.product_id
             WHERE l.user_id = ? AND l.status IN ('on_hand', 'expired')
               AND (
                    l.status = 'expired'
                    OR (l.use_by IS NOT NULL AND l.use_by {$compare} ?)
                    OR (l.best_by IS NOT NULL AND l.best_by {$compare} ?)
               )
             ORDER BY COALESCE(l.use_by, l.best_by), p.name_key, l.id",
            [$userId, $bound, $bound]
        );
        $lots = [];
        foreach ($rows as $row) {
            $lot = $this->publicLot($row, max($days, self::SOON_DAYS));
            $useBy = $lot['use_by'];
            $bestBy = $lot['best_by'];
            $expired = $lot['status'] === 'expired' || ($useBy !== null && $useBy < $today);
            $pastBest = $bestBy !== null && $bestBy < $today;
            $lot['expired'] = $expired;
            $lot['past_best_by'] = $pastBest;
            $lot['within_lookahead'] = !$expired && !$pastBest;
            $lots[] = $lot;
        }

        return [
            'days' => $days,
            'today' => $today,
            'until' => $until,
            'lots' => $lots,
        ];
    }

    /**
     * Mark each lot tossed or eaten. One bad id does not undo the others.
     *
     * @param list<mixed> $lotIds
     * @return array{status: string, results: list<array<string, mixed>>}
     */
    public function dispose(int $userId, array $lotIds, string $status, string $reason, string $by): array
    {
        $status = $this->optionalEnum($status, ['tossed', 'eaten'], 'status');
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500 || preg_match('/[\x00-\x1F]/', $reason) === 1) {
            throw ValidationException::withFields(['reason' => 'Reason must be 1 to 500 characters of plain text.']);
        }
        $ids = $this->idList($lotIds, 'lot_ids');
        $stored = $status === 'eaten' ? 'used' : 'tossed';
        $action = $status === 'eaten' ? 'consume' : 'toss';
        $results = $this->db->transaction(function () use ($userId, $ids, $status, $stored, $action, $reason, $by): array {
            $out = [];
            foreach ($ids as $id) {
                $lot = $this->db->fetchOne(
                    'SELECT * FROM pantry_lots WHERE id = ? AND user_id = ? FOR UPDATE',
                    [$id, $userId]
                );
                if ($lot === null) {
                    $out[] = $this->disposition($id, false, null, false, 'Lot not found.');
                    continue;
                }
                $current = (string) $lot['status'];
                if ($current === $stored) {
                    $out[] = $this->disposition($id, true, $current, true, null);
                    continue;
                }
                if ($current !== 'on_hand' && $current !== 'used') {
                    $out[] = $this->disposition($id, false, $current, false, 'Lot is ' . $current . '.');
                    continue;
                }
                $quantity = (string) $lot['quantity'];
                if ($status === 'eaten') {
                    $this->db->execute(
                        "UPDATE pantry_lots SET status = 'used', quantity = 0, updated_at = (now() AT TIME ZONE 'UTC')
                         WHERE id = ? AND user_id = ?",
                        [$id, $userId]
                    );
                } else {
                    $this->db->execute(
                        "UPDATE pantry_lots SET status = 'tossed', updated_at = (now() AT TIME ZONE 'UTC')
                         WHERE id = ? AND user_id = ?",
                        [$id, $userId]
                    );
                }
                $this->event($userId, $id, $action, $quantity, $by, $reason);
                $out[] = $this->disposition($id, true, $stored, false, null) + ['lot' => $this->lot($userId, $id)];
            }

            return $out;
        });

        return ['status' => $status, 'results' => $results];
    }

    /**
     * @param list<mixed> $lotIds
     * @return array{tossed: list<array<string, mixed>>}
     */
    public function toss(int $userId, array $lotIds, string $by): array
    {
        $ids = $this->idList($lotIds, 'lot_ids');
        return $this->db->transaction(function () use ($userId, $ids, $by): array {
            $tossed = [];
            foreach ($ids as $id) {
                $lot = $this->lockLot($userId, $id);
                $previous = (string) $lot['status'];
                if ($previous !== 'on_hand' && $previous !== 'used') {
                    throw ValidationException::withFields(['lot_ids' => 'Lot ' . $id . ' is already ' . $previous . '.']);
                }
                $this->db->execute(
                    "UPDATE pantry_lots SET status = 'tossed', updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ?",
                    [$id, $userId]
                );
                $this->event($userId, $id, 'toss', (string) $lot['quantity'], $by, $previous === 'used' ? 'Was used' : null);
                $tossed[] = $this->lot($userId, $id);
            }
            return ['tossed' => $tossed];
        });
    }

    /**
     * @return array{products: list<array<string, mixed>>, added: list<array<string, mixed>>, list_id: ?int}
     */
    public function lowStock(int $userId, bool $add, ?int $listId, string $by): array
    {
        $this->ensureDefaults($userId);
        $rows = $this->db->fetchAll(
            "SELECT p.id, p.name, p.category, p.default_unit, p.piece_unit, p.min_on_hand,
                    COALESCE(SUM(l.quantity) FILTER (WHERE l.status = 'on_hand'), 0) AS on_hand,
                    BOOL_OR(l.status = 'on_hand' AND l.qty_level IN ('low', 'nearly_empty', 'empty')) AS level_low,
                    BOOL_OR(l.status = 'used' AND l.qty_level = 'empty') AS emptied,
                    (ARRAY_AGG(l.qty_level ORDER BY CASE l.qty_level
                        WHEN 'empty' THEN 0 WHEN 'nearly_empty' THEN 1 WHEN 'low' THEN 2 ELSE 9 END)
                     FILTER (WHERE l.status = 'on_hand' AND l.qty_level IN ('low', 'nearly_empty', 'empty')))[1] AS level_name
             FROM pantry_products p
             LEFT JOIN pantry_lots l ON l.product_id = p.id AND l.user_id = p.user_id
             WHERE p.user_id = ?
             GROUP BY p.id
             HAVING (p.min_on_hand IS NOT NULL AND COALESCE(SUM(l.quantity) FILTER (WHERE l.status = 'on_hand'), 0) < p.min_on_hand)
                OR BOOL_OR(l.status = 'on_hand' AND l.qty_level IN ('low', 'nearly_empty', 'empty'))
                OR (COALESCE(SUM(l.quantity) FILTER (WHERE l.status = 'on_hand'), 0) = 0
                    AND BOOL_OR(l.status = 'used' AND l.qty_level = 'empty'))
             ORDER BY p.name_key",
            [$userId]
        );
        $products = [];
        foreach ($rows as $row) {
            $onHand = $this->num($row['on_hand']);
            $min = $row['min_on_hand'] !== null ? $this->num($row['min_on_hand']) : null;
            $belowPar = $min !== null && $onHand + 0.0005 < $min;
            $levelLow = $this->flag($row['level_low']) || ($onHand <= 0.0005 && $this->flag($row['emptied']));
            $levelName = $row['level_name'] !== null ? (string) $row['level_name'] : ($levelLow && $onHand <= 0.0005 ? 'empty' : null);
            $products[] = [
                'product_id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'category' => (string) $row['category'],
                'unit' => $row['piece_unit'] !== null && $row['piece_unit'] !== ''
                    ? (string) $row['piece_unit']
                    : ($row['default_unit'] !== null ? (string) $row['default_unit'] : null),
                'min_on_hand' => $min,
                'on_hand' => $onHand,
                'short_by' => $belowPar ? round($min - $onHand, 3) : 1.0,
                'qty_level' => $levelName,
                'reason' => $belowPar && $levelLow ? 'both' : ($levelLow ? 'level' : 'par'),
            ];
        }
        $added = [];
        $usedList = null;
        if ($add && $products !== []) {
            $usedList = $this->groceriesId($userId, $listId);
            $items = [];
            foreach ($products as $product) {
                $items[] = [
                    'name' => $product['name'],
                    'quantity' => max(0.001, $product['short_by']),
                    'unit' => $this->shoppingUnit($product['unit']),
                    'category' => $product['category'],
                ];
            }
            $addedBy = $by === 'user' ? 'user' : 'agent';
            $added = $this->shopping->addItems($userId, $usedList, $items, $addedBy, true);
        }
        return ['products' => $products, 'added' => $added, 'list_id' => $usedList];
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(int $userId, ?string $from, ?string $to): array
    {
        $to = $to !== null && $to !== '' ? $this->date($to, 'to') : $this->clock->today();
        $from = $from !== null && $from !== '' ? $this->date($from, 'from') : PantryDates::addDays($to, -30);
        if ($from > $to) {
            throw ValidationException::withFields(['from' => 'from must be on or before to.']);
        }
        $rows = $this->db->fetchAll(
            "SELECT p.id, p.name, e.action, COALESCE(SUM(e.quantity), 0) AS qty, COUNT(*) AS n
             FROM pantry_events e
             JOIN pantry_lots l ON l.id = e.lot_id
             JOIN pantry_products p ON p.id = l.product_id
             WHERE e.user_id = ? AND e.at >= ? AND e.at < ? AND e.action IN ('consume', 'toss')
             GROUP BY p.id, p.name, e.action
             ORDER BY p.name",
            [$userId, $from . ' 00:00:00', PantryDates::addDays($to, 1) . ' 00:00:00']
        );
        $by = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (!isset($by[$id])) {
                $by[$id] = [
                    'product_id' => $id,
                    'name' => (string) $row['name'],
                    'used_qty' => 0.0,
                    'used_count' => 0,
                    'tossed_qty' => 0.0,
                    'tossed_count' => 0,
                ];
            }
            $slot = (string) $row['action'] === 'toss' ? 'tossed' : 'used';
            $by[$id][$slot . '_qty'] = $this->num($row['qty']);
            $by[$id][$slot . '_count'] = (int) $row['n'];
        }
        return ['from' => $from, 'to' => $to, 'products' => array_values($by)];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listProducts(int $userId, ?string $search): array
    {
        $this->ensureDefaults($userId);
        $params = [$userId];
        $sql = 'SELECT * FROM pantry_products WHERE user_id = ?';
        $search = trim((string) $search);
        if ($search !== '') {
            $sql .= ' AND (name_key LIKE ? OR upc = ? OR brand ILIKE ?)';
            $params[] = '%' . $this->like($this->nameKey($search)) . '%';
            $params[] = preg_replace('/\D/', '', $search) ?? '';
            $params[] = '%' . $this->like($search) . '%';
        }
        $sql .= ' ORDER BY name_key, id';
        return array_map(fn (array $row): array => $this->publicProduct($userId, $row), $this->db->fetchAll($sql, $params));
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public function upsertProduct(int $userId, array $fields): array
    {
        $this->ensureDefaults($userId);
        $id = isset($fields['product_id']) && $fields['product_id'] !== '' && $fields['product_id'] !== null
            ? (int) $fields['product_id']
            : 0;
        $existing = $id > 0 ? $this->requireProduct($userId, $id) : null;
        $upc = $this->nullableUpc($fields['upc'] ?? ($existing['upc'] ?? null));
        $name = $this->productName((string) ($fields['name'] ?? ($existing['name'] ?? '')));
        $category = PantryCatalog::categoryName(
            isset($fields['category']) ? (string) $fields['category'] : ($existing !== null ? (string) $existing['category'] : null),
            $name
        );
        $brand = array_key_exists('brand', $fields) ? $this->optionalText($fields['brand'], 120, 'brand') : ($existing['brand'] ?? null);
        $size = array_key_exists('default_size', $fields) ? $this->optionalText($fields['default_size'], 80, 'default_size') : ($existing['default_size'] ?? null);
        $unit = array_key_exists('default_unit', $fields)
            ? $this->nullableUnit($fields['default_unit'])
            : ($existing['default_unit'] ?? null);
        $pieceUnit = array_key_exists('piece_unit', $fields)
            ? $this->nullableUnit($fields['piece_unit'])
            : ($existing['piece_unit'] ?? null);
        $pack = $this->packCount($fields, $existing);
        $notes = array_key_exists('notes', $fields) ? $this->optionalText($fields['notes'], 2000, 'notes') : ($existing['notes'] ?? null);
        $image = array_key_exists('image_url', $fields) ? $this->imageUrl($fields['image_url']) : ($existing['image_url'] ?? null);
        $days = [
            'shelf_life_pantry_days' => $this->nullableDays($fields, 'shelf_life_pantry_days', $existing),
            'shelf_life_fridge_days' => $this->nullableDays($fields, 'shelf_life_fridge_days', $existing),
            'shelf_life_freezer_days' => $this->nullableDays($fields, 'shelf_life_freezer_days', $existing),
            'opened_life_days' => $this->nullableDays($fields, 'opened_life_days', $existing),
        ];
        $min = array_key_exists('min_on_hand', $fields) ? $this->nullableQty($fields['min_on_hand'], 'min_on_hand', true) : ($existing['min_on_hand'] ?? null);
        $this->assertUpcFree($userId, $upc, $existing !== null ? (int) $existing['id'] : null);
        if ($existing === null) {
            $newId = (int) $this->db->fetchScalar(
                'INSERT INTO pantry_products (
                    user_id, upc, name, name_key, brand, category, default_size, default_unit,
                    units_per_package, piece_unit,
                    shelf_life_pantry_days, shelf_life_fridge_days, shelf_life_freezer_days, opened_life_days,
                    min_on_hand, image_url, notes, source
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
                [
                    $userId, $upc, $name, $this->nameKey($name), $brand, $category, $size, $unit,
                    $pack, $pieceUnit,
                    $days['shelf_life_pantry_days'], $days['shelf_life_fridge_days'], $days['shelf_life_freezer_days'], $days['opened_life_days'],
                    $min, $image, $notes, 'manual',
                ]
            );
            return $this->publicProduct($userId, $this->requireProduct($userId, $newId));
        }
        $this->db->execute(
            'UPDATE pantry_products SET
                upc = ?, name = ?, name_key = ?, brand = ?, category = ?, default_size = ?, default_unit = ?,
                units_per_package = ?, piece_unit = ?,
                shelf_life_pantry_days = ?, shelf_life_fridge_days = ?, shelf_life_freezer_days = ?, opened_life_days = ?,
                min_on_hand = ?, image_url = ?, notes = ?, source = ?, updated_at = (now() AT TIME ZONE \'UTC\')
             WHERE id = ? AND user_id = ?',
            [
                $upc, $name, $this->nameKey($name), $brand, $category, $size, $unit,
                $pack, $pieceUnit,
                $days['shelf_life_pantry_days'], $days['shelf_life_fridge_days'], $days['shelf_life_freezer_days'], $days['opened_life_days'],
                $min, $image, $notes, 'manual', (int) $existing['id'], $userId,
            ]
        );
        return $this->publicProduct($userId, $this->requireProduct($userId, (int) $existing['id']));
    }

    /**
     * @return array<string, mixed>
     */
    public function productByUpc(int $userId, string $upc, bool $external): array
    {
        $this->ensureDefaults($userId);
        $digits = ProductLookup::requireUpc($upc);
        $local = $this->productByUpcVariants($userId, $digits);
        $suggestion = null;
        $error = null;
        if ($local === null && $external) {
            $looked = $this->lookup()->external($digits);
            $suggestion = $looked['suggestion'];
            $error = $looked['lookup_error'];
        }
        return [
            'upc' => $digits,
            'product' => $local !== null ? $this->publicProduct($userId, $local) : null,
            'suggestion' => $suggestion,
            'lookup_error' => $error,
        ];
    }

    /**
     * @param list<mixed> $items
     * @return array{lots: list<array<string, mixed>>}
     */
    public function addItems(int $userId, array $items, string $by): array
    {
        $this->ensureDefaults($userId);
        if ($items === []) {
            throw ValidationException::withFields(['items' => 'Add at least one item.']);
        }
        if (count($items) > self::MAX_ADD) {
            throw ValidationException::withFields(['items' => 'Add up to ' . self::MAX_ADD . ' items at a time.']);
        }
        return $this->db->transaction(function () use ($userId, $items, $by): array {
            $lots = [];
            foreach ($items as $i => $raw) {
                if (!is_array($raw)) {
                    throw ValidationException::withFields(["items.{$i}" => 'Each item must be an object.']);
                }
                try {
                    $lots[] = $this->addOne($userId, $raw, $by);
                } catch (ValidationException $e) {
                    $fields = [];
                    foreach ($e->fields() as $key => $message) {
                        $fields["items.{$i}.{$key}"] = $message;
                    }
                    throw ValidationException::withFields($fields !== [] ? $fields : ["items.{$i}" => $e->getMessage()]);
                }
            }
            return ['lots' => $lots];
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array{consumed: list<array<string, mixed>>, quantity: float}
     */
    public function consume(int $userId, array $input, string $by): array
    {
        $this->ensureDefaults($userId);
        $given = $input['quantity'] ?? null;
        $quantity = $given === null || $given === '' ? '1' : $this->qty($given, 'quantity');
        return $this->db->transaction(function () use ($userId, $input, $by, $quantity): array {
            if (isset($input['lot_id']) && $input['lot_id'] !== '' && $input['lot_id'] !== null) {
                $productId = (int) $this->lockLot($userId, (int) $input['lot_id'])['product_id'];
                $only = (int) $input['lot_id'];
            } else {
                $product = $this->matchProduct($userId, $input, false);
                $productId = (int) $product['id'];
                $only = null;
            }
            $sql = "SELECT id, quantity, qty_level FROM pantry_lots
                    WHERE user_id = ? AND product_id = ? AND status = 'on_hand'";
            $params = [$userId, $productId];
            if ($only !== null) {
                $sql .= ' AND id = ?';
                $params[] = $only;
            }
            $sql .= ' ORDER BY use_by ASC NULLS LAST, purchased_at ASC, id ASC FOR UPDATE';
            $lots = $this->db->fetchAll($sql, $params);
            $need = (float) $quantity;
            $levelTracked = false;
            $have = 0.0;
            foreach ($lots as $lot) {
                if ($this->trackedLevel($lot) !== null) {
                    $levelTracked = true;
                    $have += PantryDates::stepsLeft($this->trackedLevel($lot));
                } else {
                    $have += (float) $lot['quantity'];
                }
            }
            if ($levelTracked && abs($need - round($need)) > 0.0005) {
                throw ValidationException::withFields(['quantity' => 'A level-tracked lot takes a whole number of uses.']);
            }
            if ($have + 0.0005 < $need) {
                $name = (string) $this->requireProduct($userId, $productId)['name'];
                throw ValidationException::withFields([
                    'quantity' => 'Not enough ' . $name . ' on hand (have ' . $this->trimNum($have) . ', asked ' . $this->trimNum($need) . ').',
                ]);
            }
            $left = $need;
            $touched = [];
            foreach ($lots as $lot) {
                if ($left <= 0.0005) {
                    break;
                }
                $level = $this->trackedLevel($lot);
                if ($level !== null) {
                    $take = min(PantryDates::stepsLeft($level), (int) round($left));
                    for ($i = 0; $i < $take; $i++) {
                        $level = PantryDates::nextLevel($level);
                    }
                    if ($level === 'empty') {
                        $this->db->execute(
                            "UPDATE pantry_lots SET quantity = 0, qty_level = 'empty', status = 'used', updated_at = (now() AT TIME ZONE 'UTC')
                             WHERE id = ? AND user_id = ?",
                            [(int) $lot['id'], $userId]
                        );
                    } else {
                        $this->db->execute(
                            "UPDATE pantry_lots SET qty_level = ?, updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ?",
                            [$level, (int) $lot['id'], $userId]
                        );
                    }
                    $this->event($userId, (int) $lot['id'], 'consume', $this->trimNum((float) $take), $by, null);
                    $touched[] = $this->lot($userId, (int) $lot['id']);
                    $left = round($left - $take, 3);
                    continue;
                }
                $haveQty = (float) $lot['quantity'];
                $takeQty = min($haveQty, $left);
                $remain = round($haveQty - $takeQty, 3);
                if ($remain <= 0.0005) {
                    $this->db->execute(
                        "UPDATE pantry_lots SET quantity = 0, status = 'used', updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ?",
                        [(int) $lot['id'], $userId]
                    );
                } else {
                    $this->db->execute(
                        "UPDATE pantry_lots SET quantity = ?, updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ?",
                        [$this->trimNum($remain), (int) $lot['id'], $userId]
                    );
                }
                $this->event($userId, (int) $lot['id'], 'consume', $this->trimNum($takeQty), $by, null);
                $touched[] = $this->lot($userId, (int) $lot['id']);
                $left = round($left - $takeQty, 3);
            }
            return ['consumed' => $touched, 'quantity' => $need];
        });
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function splitOrMove(int $userId, int $lotId, array $body, string $by): array
    {
        return $this->db->transaction(function () use ($userId, $lotId, $body, $by): array {
            $lot = $this->lockLot($userId, $lotId);
            $this->requireOnHand($lot);
            $pieces = $body['pieces'] ?? null;
            if (is_array($pieces) && $pieces !== []) {
                return $this->splitPieces($userId, $lot, $pieces, $by);
            }
            if (!isset($body['location']) || $body['location'] === '') {
                throw ValidationException::withFields(['location' => 'Set location, or pass pieces.']);
            }
            $location = $this->location((string) $body['location']);
            $reset = filter_var($body['reset_use_by'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $qty = isset($body['quantity']) && $body['quantity'] !== '' && $body['quantity'] !== null
                ? (float) $this->qty($body['quantity'], 'quantity')
                : (float) $lot['quantity'];
            if ($qty - (float) $lot['quantity'] > 0.0005) {
                throw ValidationException::withFields(['quantity' => 'That is more than this lot has.']);
            }
            if (abs($qty - (float) $lot['quantity']) <= 0.0005) {
                return ['lot' => $this->moveWhole($userId, $lot, $location, $reset, $by)];
            }
            return $this->splitOff($userId, $lot, $qty, $location, $by);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function openLot(int $userId, int $lotId, string $by): array
    {
        return $this->db->transaction(function () use ($userId, $lotId, $by): array {
            $lot = $this->lockLot($userId, $lotId);
            $this->requireOnHand($lot);
            if ($lot['opened_at'] !== null) {
                throw ValidationException::withFields(['lot_id' => 'This lot is already open.']);
            }
            $openedOn = $this->clock->today();
            $product = $this->requireProduct($userId, (int) $lot['product_id']);
            $next = $this->calculatedUseBy(
                $userId,
                $product,
                (string) $lot['location'],
                (string) $lot['purchased_at'],
                $openedOn,
                $openedOn,
                $lot['use_by'] !== null ? (string) $lot['use_by'] : null,
                false,
                true
            );
            $this->db->execute(
                'UPDATE pantry_lots SET opened_at = ?, use_by = ?, use_by_overridden = ?, updated_at = (now() AT TIME ZONE \'UTC\')
                 WHERE id = ? AND user_id = ?',
                [$this->clock->utcString($this->clock->now()), $next['use_by'], $next['overridden'] ? 1 : 0, $lotId, $userId]
            );
            $this->event($userId, $lotId, 'open', (string) $lot['quantity'], $by, null);
            return ['lot' => $this->lot($userId, $lotId)];
        });
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public function adjust(int $userId, int $lotId, array $fields, string $by): array
    {
        return $this->db->transaction(function () use ($userId, $lotId, $fields, $by): array {
            $lot = $this->lockLot($userId, $lotId);
            $status = (string) $lot['status'];
            if ($status === 'tossed' || $status === 'expired') {
                throw ValidationException::withFields(['lot_id' => 'That lot is ' . $status . '.']);
            }
            if ($status !== 'on_hand' && $status !== 'used') {
                throw ValidationException::withFields(['lot_id' => 'That lot is ' . $status . '.']);
            }
            $quantity = array_key_exists('quantity', $fields) ? (float) $this->qtyAllowZero($fields['quantity']) : (float) $lot['quantity'];
            if ($status !== 'on_hand' && $quantity <= 0.0005) {
                throw ValidationException::withFields(['quantity' => 'Enter a quantity above zero to put this lot back on hand.']);
            }
            $location = isset($fields['location']) ? $this->location((string) $fields['location']) : (string) $lot['location'];
            $unit = isset($fields['unit']) ? $this->unit((string) $fields['unit']) : (string) $lot['unit'];
            $level = array_key_exists('qty_level', $fields) ? $this->level($fields['qty_level']) : ($lot['qty_level'] !== null ? (string) $lot['qty_level'] : null);
            $store = array_key_exists('store', $fields) ? $this->optionalText($fields['store'], 80, 'store') : ($lot['store'] !== null ? (string) $lot['store'] : null);
            $purchased = isset($fields['purchased_at']) ? $this->date((string) $fields['purchased_at'], 'purchased_at') : (string) $lot['purchased_at'];
            $moved = $location !== (string) $lot['location'];
            $reset = filter_var($fields['reset_use_by'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $product = $this->requireProduct($userId, (int) $lot['product_id']);
            $useBy = $lot['use_by'] !== null ? (string) $lot['use_by'] : null;
            $overridden = (int) $lot['use_by_overridden'] === 1;
            if ($moved || $reset) {
                $next = $this->calculatedUseBy(
                    $userId,
                    $product,
                    $location,
                    $purchased,
                    $this->clock->today(),
                    $lot['opened_at'] !== null ? (string) $lot['opened_at'] : null,
                    $useBy,
                    $overridden,
                    $reset
                );
                $useBy = $next['use_by'];
                $overridden = $next['overridden'];
            }
            if (array_key_exists('use_by', $fields)) {
                $useBy = $fields['use_by'] === null || $fields['use_by'] === '' ? null : $this->date((string) $fields['use_by'], 'use_by');
                $overridden = $useBy !== null;
            }
            $bestBy = isset($lot['best_by']) && $lot['best_by'] !== null && $lot['best_by'] !== ''
                ? (string) $lot['best_by']
                : null;
            if (array_key_exists('best_by', $fields)) {
                $bestBy = $fields['best_by'] === null || $fields['best_by'] === ''
                    ? null
                    : $this->date((string) $fields['best_by'], 'best_by');
            }
            $status = $quantity <= 0.0005 ? 'used' : 'on_hand';
            $this->db->execute(
                'UPDATE pantry_lots SET quantity = ?, unit = ?, qty_level = ?, location = ?, purchased_at = ?, store = ?,
                    use_by = ?, use_by_overridden = ?, best_by = ?, status = ?, updated_at = (now() AT TIME ZONE \'UTC\')
                 WHERE id = ? AND user_id = ?',
                [
                    $this->trimNum($quantity), $unit, $level, $location, $purchased, $store,
                    $useBy, $overridden ? 1 : 0, $bestBy, $status, $lotId, $userId,
                ]
            );
            $delta = abs($quantity - (float) $lot['quantity']);
            $action = $moved && abs($delta) <= 0.0005 ? 'move' : 'adjust';
            $this->event($userId, $lotId, $action, $this->trimNum($action === 'move' ? $quantity : $delta), $by, null);
            return ['lot' => $this->lot($userId, $lotId)];
        });
    }

    /**
     * @param array<string, mixed> $body
     * @return array{lots: list<array<string, mixed>>, unmatched: list<array<string, mixed>>, order_ref: ?string, updated: bool, substitutions: list<array<string, mixed>>}
     */
    public function importOrder(int $userId, array $body, string $by): array
    {
        $this->ensureDefaults($userId);
        $this->capImport($body);
        $parsed = WalmartOrder::fromBody($body);
        if ($parsed !== null) {
            $body['store'] = $body['store'] ?? $parsed['store'];
            $body['order_ref'] = $body['order_ref'] ?? $parsed['order_ref'];
            $body['purchased_at'] = $body['purchased_at'] ?? $parsed['purchased_at'];
            $body['items'] = $parsed['items'];
        }
        $store = mb_strtolower($this->optionalText($body['store'] ?? null, 80, 'store') ?? '');
        $orderRef = $this->optionalText($body['order_ref'] ?? null, 80, 'order_ref');
        $purchased = isset($body['purchased_at']) && $body['purchased_at'] !== ''
            ? $this->date((string) $body['purchased_at'], 'purchased_at')
            : $this->clock->today();
        $lines = $body['items'] ?? $body['lines'] ?? null;
        if (!is_array($lines) || $lines === []) {
            throw ValidationException::withFields(['items' => 'Add at least one line.']);
        }
        if (count($lines) > self::MAX_ADD) {
            throw ValidationException::withFields(['items' => 'Import up to ' . self::MAX_ADD . ' lines at a time.']);
        }
        $dry = $this->flag($body['dry_run'] ?? false);
        if ($dry) {
            return $this->previewOrder($userId, $lines, $store, $orderRef, $purchased);
        }
        return $this->db->transaction(function () use ($userId, $lines, $store, $orderRef, $purchased, $by): array {
            $orderId = null;
            $again = false;
            $oldLines = [];
            if ($orderRef !== null && $orderRef !== '') {
                $existing = $this->db->fetchOne(
                    'SELECT id FROM pantry_orders WHERE user_id = ? AND lower(store) = ? AND order_ref = ?',
                    [$userId, $store, $orderRef]
                );
                if ($existing !== null) {
                    $orderId = (int) $existing['id'];
                    $again = true;
                    $oldLines = $this->db->fetchAll(
                        'SELECT l.id, l.name, l.quantity, l.unit, l.lot_id, l.product_id, l.units_per_package, l.scaled_quantity, lots.product_id AS lot_product_id
                         FROM pantry_order_lines l
                         LEFT JOIN pantry_lots lots ON lots.id = l.lot_id
                         WHERE l.order_id = ? ORDER BY l.id',
                        [$orderId]
                    );
                    foreach ($oldLines as &$oldLine) {
                        if ($oldLine['product_id'] === null && $oldLine['lot_product_id'] !== null) {
                            $oldLine['product_id'] = $oldLine['lot_product_id'];
                        }
                    }
                    unset($oldLine);
                    $this->db->execute(
                        'UPDATE pantry_orders SET store = ?, purchased_at = ?, updated_at = (now() AT TIME ZONE \'UTC\') WHERE id = ?',
                        [$store, $purchased, $orderId]
                    );
                    $this->db->execute('DELETE FROM pantry_order_lines WHERE order_id = ?', [$orderId]);
                } else {
                    $orderId = (int) $this->db->fetchScalar(
                        'INSERT INTO pantry_orders (user_id, store, order_ref, purchased_at) VALUES (?, ?, ?, ?) RETURNING id',
                        [$userId, $store, $orderRef, $purchased]
                    );
                }
            }
            $lots = [];
            $unmatched = [];
            $substitutions = [];
            $usedOld = [];
            foreach ($lines as $i => $line) {
                if (!is_array($line)) {
                    $unmatched[] = ['index' => $i, 'reason' => 'Each line must be an object.'];
                    continue;
                }
                $matched = $this->matchOrderLine($userId, $line);
                $product = $matched['product'];
                $lot = null;
                $original = isset($line['original_name']) ? mb_substr(trim((string) $line['original_name']), 0, 200) : '';
                $substituted = !empty($line['substituted']) || ($original !== '' && strcasecmp($original, (string) ($line['name'] ?? '')) !== 0);
                $approved = array_key_exists('approved', $line) ? $line['approved'] : null;
                if ($approved === '') {
                    $approved = null;
                }
                $declined = $substituted && $approved === false;
                if ($declined) {
                    $product = null;
                } elseif ($product === null) {
                    $unmatched[] = [
                        'index' => $i,
                        'name' => isset($line['name']) ? mb_substr(trim((string) $line['name']), 0, 200) : null,
                        'upc' => isset($line['upc']) ? mb_substr(trim((string) $line['upc']), 0, 32) : null,
                        'reason' => $matched['reason'],
                    ];
                } else {
                    $lineUnit = $line['unit'] ?? null;
                    $prior = $again ? $this->takeOldLine($oldLines, $usedOld, (int) $product['id'], (string) ($line['name'] ?? '')) : null;
                    if ($prior !== null && $prior['lot_id'] !== null) {
                        $lot = $this->applyOrderDelta(
                            $userId,
                            (int) $prior['lot_id'],
                            $this->storedOrderQty($userId, $prior, $product),
                            $this->scaledOrderQty($product, $line['quantity'] ?? $line['qty'] ?? 1, $lineUnit),
                            $by
                        );
                    } else {
                        $lot = $this->addOne($userId, [
                            'product_id' => (int) $product['id'],
                            'quantity' => $line['quantity'] ?? $line['qty'] ?? 1,
                            'unit' => $lineUnit === '' ? null : $lineUnit,
                            'location' => $line['location'] ?? 'pantry',
                            'purchased_at' => $purchased,
                            'store' => $line['store'] ?? $store,
                            'order_ref' => $orderRef,
                            'unit_price' => $line['unit_price'] ?? $line['price'] ?? null,
                        ], $by);
                    }
                    if ($lot !== null) {
                        $lots[] = $lot;
                    }
                }
                if ($substituted) {
                    $substitutions[] = [
                        'original' => $original,
                        'item' => isset($line['name']) ? (string) $line['name'] : '',
                        'approved' => $approved === null ? null : (bool) $approved,
                        'salt_differs' => OrderSalt::differs($original, (string) ($line['name'] ?? '')),
                        'added' => !$declined,
                    ];
                }
                if ($orderId !== null) {
                    $scaled = $product === null ? null : $this->scaledOrderQty($product, $line['quantity'] ?? $line['qty'] ?? 1, $line['unit'] ?? null);
                    $pack = $product === null ? null : ($product['units_per_package'] ?? null);
                    $this->db->execute(
                        'INSERT INTO pantry_order_lines (
                            order_id, user_id, name, quantity, unit, unit_price, original_name, substituted, approved, lot_id, unmatched_reason, product_id, units_per_package, scaled_quantity
                         ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [
                            $orderId, $userId,
                            mb_substr(trim((string) ($line['name'] ?? 'Item')), 0, 200) ?: 'Item',
                            $line['quantity'] ?? $line['qty'] ?? 1,
                            mb_substr((string) ($line['unit'] ?? ''), 0, 16),
                            $line['unit_price'] ?? $line['price'] ?? null,
                            $original,
                            $substituted ? 1 : 0,
                            $approved === null ? null : ((bool) $approved ? 1 : 0),
                            $lot['id'] ?? null,
                            $declined ? 'Not added' : ($product === null ? mb_substr((string) ($matched['reason'] ?? ''), 0, 200) : ''),
                            $product === null ? null : (int) $product['id'],
                            is_numeric($pack) ? $pack : null,
                            $scaled,
                        ]
                    );
                }
            }
            if ($again) {
                foreach ($oldLines as $old) {
                    if (isset($usedOld[(int) $old['id']]) || $old['lot_id'] === null) {
                        continue;
                    }
                    $this->applyOrderDelta($userId, (int) $old['lot_id'], $this->storedOrderQty($userId, $old, null), 0.0, $by);
                }
            }
            return [
                'lots' => $lots,
                'unmatched' => $unmatched,
                'order_ref' => $orderRef,
                'updated' => $again,
                'substitutions' => $substitutions,
                'dry_run' => false,
            ];
        });
    }

    /**
     * @return array{orders: list<array<string, mixed>>}
     */
    public function listOrders(int $userId, ?string $store = null, mixed $days = null): array
    {
        $store = $store !== null ? trim($store) : '';
        $window = is_numeric($days) ? (int) $days : 0;
        $since = $window > 0
            ? (new \DateTimeImmutable($this->clock->today()))->modify('-' . ($window - 1) . ' days')->format('Y-m-d')
            : null;
        $rows = $this->db->fetchAll(
            "SELECT * FROM pantry_orders WHERE user_id = ? AND (? = '' OR lower(store) = lower(?))
             AND (?::date IS NULL OR purchased_at >= ?::date)
             ORDER BY purchased_at DESC, id DESC LIMIT 100",
            [$userId, $store, $store, $since, $since]
        );
        $orders = [];
        foreach ($rows as $row) {
            $lines = $this->db->fetchAll(
                'SELECT name, quantity, unit, unit_price, original_name, substituted, approved, lot_id, unmatched_reason
                 FROM pantry_order_lines WHERE order_id = ? ORDER BY id',
                [(int) $row['id']]
            );
            $presented = array_map(static function (array $line): array {
                $original = (string) $line['original_name'];
                $name = (string) $line['name'];
                $substituted = (bool) $line['substituted'];
                $approved = $line['approved'] === null ? null : (bool) $line['approved'];
                $declined = $substituted && $approved === false;

                return [
                    'name' => $name,
                    'quantity' => (float) $line['quantity'],
                    'unit' => (string) $line['unit'],
                    'unit_price' => $line['unit_price'] !== null ? (float) $line['unit_price'] : null,
                    'original_name' => $original,
                    'substituted' => $substituted,
                    'approved' => $approved,
                    'lot_id' => $line['lot_id'] !== null ? (int) $line['lot_id'] : null,
                    'unmatched_reason' => (string) $line['unmatched_reason'],
                    'salt_differs' => $substituted && OrderSalt::differs($original, $name),
                    'added' => !$declined && $line['lot_id'] !== null,
                    'declined' => $declined,
                ];
            }, $lines);
            $orders[] = [
                'id' => (int) $row['id'],
                'store' => (string) $row['store'],
                'order_ref' => (string) $row['order_ref'],
                'purchased_at' => (string) $row['purchased_at'],
                'created_at' => (string) $row['created_at'],
                'updated_at' => (string) $row['updated_at'],
                'lines' => $presented,
            ];
        }

        return ['orders' => $orders];
    }

    /**
     * @param list<mixed> $lines
     * @return array<string, mixed>
     */
    private function previewOrder(int $userId, array $lines, string $store, ?string $orderRef, string $purchased): array
    {
        $existing = null;
        $old = [];
        if ($orderRef !== null && $orderRef !== '') {
            $existing = $this->db->fetchOne(
                'SELECT id, created_at, updated_at FROM pantry_orders WHERE user_id = ? AND lower(store) = ? AND order_ref = ?',
                [$userId, $store, $orderRef]
            );
            if ($existing !== null) {
                $old = $this->db->fetchAll(
                    'SELECT name, quantity FROM pantry_order_lines WHERE order_id = ? ORDER BY id',
                    [(int) $existing['id']]
                );
            }
        }
        $used = [];
        $preview = [];
        $substitutions = [];
        $unmatched = [];
        $salt = [];
        $total = 0.0;
        $unknown = 0;
        $declinedCount = 0;
        $new = 0;
        $changed = 0;
        $same = 0;
        foreach ($lines as $i => $line) {
            if (!is_array($line)) {
                $unmatched[] = ['index' => $i, 'reason' => 'Each line must be an object.'];
                continue;
            }
            $name = isset($line['name']) ? trim((string) $line['name']) : '';
            $qty = (float) ($line['quantity'] ?? $line['qty'] ?? 1);
            $price = isset($line['unit_price']) || isset($line['price']) ? (float) ($line['unit_price'] ?? $line['price']) : null;
            if ($price !== null) {
                $total += $price * $qty;
            }
            $original = isset($line['original_name']) ? trim((string) $line['original_name']) : '';
            $substituted = !empty($line['substituted']) || ($original !== '' && strcasecmp($original, $name) !== 0);
            $approved = array_key_exists('approved', $line) ? $line['approved'] : null;
            if ($approved === '') {
                $approved = null;
            }
            $approved = $approved === null ? null : (bool) $approved;
            $declined = $substituted && $approved === false;
            $saltDiffers = $substituted && OrderSalt::differs($original, $name);
            $matched = $declined ? ['product' => null, 'reason' => 'Not added'] : $this->matchOrderLine($userId, $line);
            if (!$declined && $matched['product'] === null) {
                $unmatched[] = ['index' => $i, 'name' => $name !== '' ? $name : null, 'reason' => $matched['reason']];
            }
            $change = 'new';
            foreach ($old as $oi => $prior) {
                if (isset($used[$oi])) {
                    continue;
                }
                if (strcasecmp((string) $prior['name'], $name) === 0) {
                    $used[$oi] = true;
                    $change = abs((float) $prior['quantity'] - $qty) < 0.001 ? 'same' : 'changed';
                    break;
                }
            }
            if ($existing === null) {
                $change = 'new';
            }
            if ($change === 'new') {
                $new++;
            } elseif ($change === 'changed') {
                $changed++;
            } else {
                $same++;
            }
            if ($substituted) {
                if ($approved === null) {
                    $unknown++;
                }
                if ($declined) {
                    $declinedCount++;
                }
                $substitutions[] = [
                    'original' => $original,
                    'item' => $name,
                    'approved' => $approved,
                    'salt_differs' => $saltDiffers,
                    'added' => !$declined,
                ];
            }
            if ($saltDiffers) {
                $salt[] = ['original' => $original, 'item' => $name, 'approved' => $approved];
            }
            $preview[] = [
                'name' => $name,
                'quantity' => $qty,
                'unit_price' => $price,
                'original_name' => $original,
                'substituted' => $substituted,
                'approved' => $approved,
                'salt_differs' => $saltDiffers,
                'declined' => $declined,
                'added' => !$declined,
                'change' => $change,
                'matched' => $matched['product'] !== null,
            ];
        }
        $dropped = [];
        foreach ($old as $oi => $prior) {
            if (!isset($used[$oi])) {
                $dropped[] = (string) $prior['name'];
            }
        }

        return [
            'dry_run' => true,
            'store' => $store,
            'order_ref' => $orderRef,
            'purchased_at' => $purchased,
            'updated' => $existing !== null,
            'imported_at' => $existing['created_at'] ?? null,
            'updated_at' => $existing['updated_at'] ?? null,
            'lines' => $preview,
            'substitutions' => $substitutions,
            'unmatched' => $unmatched,
            'salt_changes' => $salt,
            'changes' => [
                'new' => $existing === null ? count($preview) : $new,
                'changed' => $existing === null ? 0 : $changed,
                'dropped' => count($dropped),
                'unchanged' => $existing === null ? 0 : $same,
                'dropped_names' => $dropped,
            ],
            'totals' => [
                'lines' => count($preview),
                'substitutions' => count($substitutions),
                'unknown' => $unknown,
                'declined' => $declinedCount,
                'salt' => count($salt),
                'total' => round($total, 2),
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function categories(int $userId): array
    {
        $this->ensureDefaults($userId);
        $rows = $this->db->fetchAll(
            'SELECT category, pantry_days, fridge_days, freezer_days, opened_days FROM category_shelf_life WHERE user_id = ? ORDER BY category',
            [$userId]
        );
        return array_map(static function (array $row): array {
            return [
                'category' => (string) $row['category'],
                'pantry_days' => $row['pantry_days'] !== null ? (int) $row['pantry_days'] : null,
                'fridge_days' => $row['fridge_days'] !== null ? (int) $row['fridge_days'] : null,
                'freezer_days' => $row['freezer_days'] !== null ? (int) $row['freezer_days'] : null,
                'opened_days' => $row['opened_days'] !== null ? (int) $row['opened_days'] : null,
            ];
        }, $rows);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public function updateCategory(int $userId, string $category, array $fields): array
    {
        $this->ensureDefaults($userId);
        $name = PantryCatalog::categoryName($category, 'item');
        $current = $this->db->fetchOne(
            'SELECT pantry_days, fridge_days, freezer_days, opened_days FROM category_shelf_life WHERE user_id = ? AND category = ?',
            [$userId, $name]
        );
        if ($current === null) {
            throw new NotFoundException('Unknown category.');
        }
        $pantry = $this->keepDays($fields, 'pantry_days', $current['pantry_days']);
        $fridge = $this->keepDays($fields, 'fridge_days', $current['fridge_days']);
        $freezer = $this->keepDays($fields, 'freezer_days', $current['freezer_days']);
        $opened = $this->keepDays($fields, 'opened_days', $current['opened_days']);
        $this->db->execute(
            'UPDATE category_shelf_life SET pantry_days = ?, fridge_days = ?, freezer_days = ?, opened_days = ?, updated_at = (now() AT TIME ZONE \'UTC\')
             WHERE user_id = ? AND category = ?',
            [$pantry, $fridge, $freezer, $opened, $userId, $name]
        );
        foreach ($this->categories($userId) as $row) {
            if ($row['category'] === $name) {
                return $row;
            }
        }
        throw new NotFoundException('Unknown category.');
    }

    /**
     * Shelf-life overrides only. Null clears a column so the category default applies.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public function updateProductShelf(int $userId, int $productId, array $fields): array
    {
        $existing = $this->requireProduct($userId, $productId);
        $keys = ['shelf_life_pantry_days', 'shelf_life_fridge_days', 'shelf_life_freezer_days', 'opened_life_days'];
        $seen = false;
        $values = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $fields)) {
                $seen = true;
                $values[] = $this->shelfDays($fields[$key], $key);
            } else {
                $values[] = $existing[$key] !== null ? (int) $existing[$key] : null;
            }
        }
        if (!$seen) {
            throw ValidationException::withFields(['shelf_life_pantry_days' => 'Set pantry, fridge, freezer, or opened days.']);
        }
        $values[] = (int) $existing['id'];
        $values[] = $userId;
        $this->db->execute(
            'UPDATE pantry_products SET
                shelf_life_pantry_days = ?, shelf_life_fridge_days = ?, shelf_life_freezer_days = ?, opened_life_days = ?,
                updated_at = (now() AT TIME ZONE \'UTC\')
             WHERE id = ? AND user_id = ?',
            $values
        );
        return $this->publicProduct($userId, $this->requireProduct($userId, (int) $existing['id']));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRecipes(int $userId, ?bool $mealPrep = null): array
    {
        $flag = $mealPrep === null ? '' : ($mealPrep ? '1' : '0');
        $rows = $this->db->fetchAll(
            'SELECT id, name, notes, servings, keeps_days, meal_prep, protein_g
             FROM pantry_recipes
             WHERE user_id = ? AND (? = \'\' OR meal_prep::text = ?)
             ORDER BY name, id',
            [$userId, $flag, $flag]
        );
        return array_map(fn (array $row): array => $this->publicRecipe($userId, $row), $rows);
    }

    /**
     * @return array<string, mixed>
     */
    public function recipe(int $userId, int $id): array
    {
        $row = $this->db->fetchOne(
            'SELECT id, name, notes, servings, keeps_days, meal_prep, protein_g
             FROM pantry_recipes WHERE id = ? AND user_id = ?',
            [$id, $userId]
        );
        if ($row === null) {
            throw new NotFoundException('Recipe not found.');
        }
        return $this->publicRecipe($userId, $row);
    }

    public function localToday(): string
    {
        return $this->clock->today();
    }

    /**
     * @return array{have: float, name: string}
     */
    public function onHandAmount(int $userId, int $productId): array
    {
        $product = $this->requireProduct($userId, $productId);
        $lots = $this->db->fetchAll(
            "SELECT quantity, qty_level FROM pantry_lots
             WHERE user_id = ? AND product_id = ? AND status = 'on_hand'",
            [$userId, $productId]
        );
        $have = 0.0;
        foreach ($lots as $lot) {
            $level = $this->trackedLevel($lot);
            $have += $level !== null ? PantryDates::stepsLeft($level) : (float) $lot['quantity'];
        }
        return ['have' => round($have, 3), 'name' => (string) $product['name']];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function upsertRecipe(int $userId, array $body): array
    {
        $name = $this->productName((string) ($body['name'] ?? ''));
        if (mb_strlen($name) > 160) {
            throw ValidationException::withFields(['name' => 'Name must be 160 characters or fewer.']);
        }
        $notes = $this->optionalText($body['notes'] ?? null, 4000, 'notes');
        $ingredients = $body['ingredients'] ?? [];
        if (!is_array($ingredients)) {
            throw ValidationException::withFields(['ingredients' => 'ingredients must be a list.']);
        }
        $id = isset($body['recipe_id']) && $body['recipe_id'] !== '' && $body['recipe_id'] !== null ? (int) $body['recipe_id'] : 0;
        return $this->db->transaction(function () use ($userId, $id, $name, $notes, $ingredients, $body): array {
            $existing = null;
            if ($id > 0) {
                $existing = $this->db->fetchOne(
                    'SELECT id, servings, keeps_days, meal_prep, protein_g FROM pantry_recipes WHERE id = ? AND user_id = ?',
                    [$id, $userId]
                );
                if ($existing === null) {
                    throw new NotFoundException('Recipe not found.');
                }
            }
            $servings = array_key_exists('servings', $body)
                ? $this->recipeServings($body['servings'])
                : ($existing !== null && $existing['servings'] !== null ? (int) $existing['servings'] : null);
            $keeps = array_key_exists('keeps_days', $body)
                ? $this->keepsDays($body['keeps_days'])
                : ($existing !== null ? (int) $existing['keeps_days'] : 3);
            $prep = array_key_exists('meal_prep', $body)
                ? $this->mealPrepFlag($body['meal_prep'])
                : ($existing !== null ? ((int) $existing['meal_prep'] === 1 ? 1 : 0) : 0);
            $protein = array_key_exists('protein_g', $body)
                ? $this->proteinGrams($body['protein_g'])
                : ($existing !== null && $existing['protein_g'] !== null ? (string) $existing['protein_g'] : null);
            if ($id > 0) {
                $this->db->execute(
                    'UPDATE pantry_recipes
                     SET name = ?, notes = ?, servings = ?, keeps_days = ?, meal_prep = ?, protein_g = ?,
                         updated_at = (now() AT TIME ZONE \'UTC\')
                     WHERE id = ? AND user_id = ?',
                    [$name, $notes, $servings, $keeps, $prep, $protein, $id, $userId]
                );
                $this->db->execute('DELETE FROM pantry_recipe_ingredients WHERE recipe_id = ? AND user_id = ?', [$id, $userId]);
                $recipeId = $id;
            } else {
                $recipeId = (int) $this->db->fetchScalar(
                    'INSERT INTO pantry_recipes (user_id, name, notes, servings, keeps_days, meal_prep, protein_g)
                     VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id',
                    [$userId, $name, $notes, $servings, $keeps, $prep, $protein]
                );
            }
            foreach ($ingredients as $i => $ingredient) {
                if (!is_array($ingredient)) {
                    throw ValidationException::withFields(["ingredients.{$i}" => 'Each ingredient must be an object.']);
                }
                $productId = isset($ingredient['product_id']) && $ingredient['product_id'] !== '' && $ingredient['product_id'] !== null
                    ? (int) $ingredient['product_id']
                    : null;
                if ($productId !== null) {
                    $this->requireProduct($userId, $productId);
                }
                $category = isset($ingredient['category']) && trim((string) $ingredient['category']) !== ''
                    ? PantryCatalog::categoryName((string) $ingredient['category'], 'item')
                    : null;
                if ($productId === null && $category === null) {
                    throw ValidationException::withFields(["ingredients.{$i}" => 'Set product_id or category.']);
                }
                $qty = isset($ingredient['quantity']) && $ingredient['quantity'] !== '' && $ingredient['quantity'] !== null
                    ? $this->qty($ingredient['quantity'], 'quantity')
                    : null;
                $unit = isset($ingredient['unit']) && $ingredient['unit'] !== '' && $ingredient['unit'] !== null
                    ? $this->unit((string) $ingredient['unit'])
                    : null;
                $this->db->execute(
                    'INSERT INTO pantry_recipe_ingredients (recipe_id, user_id, product_id, category, quantity, unit) VALUES (?, ?, ?, ?, ?, ?)',
                    [$recipeId, $userId, $productId, $category, $qty, $unit]
                );
            }
            $row = $this->db->fetchOne(
                'SELECT id, name, notes, servings, keeps_days, meal_prep, protein_g FROM pantry_recipes WHERE id = ? AND user_id = ?',
                [$recipeId, $userId]
            );
            return $this->publicRecipe($userId, $row ?? []);
        });
    }

    /**
     * @return array{recipes: list<array<string, mixed>>}
     */
    public function whatCanIMake(int $userId): array
    {
        $this->ensureDefaults($userId);
        $onHand = $this->db->fetchAll(
            "SELECT p.id, p.category, p.name, l.unit, l.use_by, l.quantity
             FROM pantry_lots l
             JOIN pantry_products p ON p.id = l.product_id
             WHERE l.user_id = ? AND l.status = 'on_hand'",
            [$userId]
        );
        $recipes = $this->listRecipes($userId);
        $ranked = [];
        foreach ($recipes as $recipe) {
            $ingredients = $recipe['ingredients'];
            $needed = count($ingredients);
            $covered = 0;
            $missing = [];
            $soonest = null;
            foreach ($ingredients as $ingredient) {
                $hit = $this->coverIngredient($onHand, $ingredient);
                if ($hit === null) {
                    $missing[] = $ingredient['label'];
                    continue;
                }
                $covered++;
                if ($hit !== '' && ($soonest === null || $hit < $soonest)) {
                    $soonest = $hit;
                }
            }
            $ranked[] = [
                'recipe_id' => $recipe['id'],
                'name' => $recipe['name'],
                'coverage' => $needed === 0 ? 0 : round($covered / $needed, 3),
                'covered' => $covered,
                'needed' => $needed,
                'missing' => $missing,
                'soonest_use_by' => $soonest,
                'servings' => $recipe['servings'],
                'keeps_days' => $recipe['keeps_days'],
                'meal_prep' => $recipe['meal_prep'],
                'protein_g' => $recipe['protein_g'],
            ];
        }
        usort($ranked, static function (array $a, array $b): int {
            $coverage = $b['coverage'] <=> $a['coverage'];
            if ($coverage !== 0) {
                return $coverage;
            }
            $aSoon = $a['soonest_use_by'] ?? '9999-99-99';
            $bSoon = $b['soonest_use_by'] ?? '9999-99-99';
            $soon = $aSoon <=> $bSoon;
            if ($soon !== 0) {
                return $soon;
            }
            return $a['name'] <=> $b['name'];
        });
        return ['recipes' => $ranked];
    }

    public function ensureDefaults(int $userId): void
    {
        $count = (int) $this->db->fetchScalar('SELECT COUNT(*) FROM category_shelf_life WHERE user_id = ?', [$userId]);
        if ($count === 0) {
            foreach (PantryCatalog::CATEGORIES as $category => $days) {
                $this->db->execute(
                    'INSERT INTO category_shelf_life (user_id, category, pantry_days, fridge_days, freezer_days, opened_days)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    [$userId, $category, $days['pantry'], $days['fridge'], $days['freezer'], $days['opened']]
                );
            }
        }
        $produce = (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM pantry_products WHERE user_id = ? AND source = 'produce'",
            [$userId]
        );
        if ($produce === 0) {
            foreach (PantryCatalog::PRODUCE as $item) {
                $this->db->execute(
                    'INSERT INTO pantry_products (
                        user_id, name, name_key, category, default_unit,
                        shelf_life_pantry_days, shelf_life_fridge_days, shelf_life_freezer_days, opened_life_days, source
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'produce\')',
                    [
                        $userId, $item['name'], $this->nameKey($item['name']), 'Produce', $item['unit'],
                        $item['pantry'], $item['fridge'], $item['freezer'], $item['opened'],
                    ]
                );
            }
        }
        $this->seedVault($userId);
    }

    private function seedVault(int $userId): void
    {
        $page = $this->preferencesPage($userId);
        $marker = $page === null ? 'missing' : ((string) $page['id'] . ':' . (string) $page['updated_at']);
        $prefs = new PreferenceService($this->db);
        if ($prefs->get($userId, 'pantry_upc_seeded') === $marker) {
            return;
        }
        if ($page !== null) {
            foreach (PantryCatalog::productsFromMarkdown((string) $page['body']) as $item) {
                $exists = $this->productByUpcVariants($userId, $item['upc']);
                if ($exists !== null) {
                    continue;
                }
                $category = PantryCatalog::categoryName($item['category'], $item['name']);
                $unit = $item['default_unit'] !== null ? $this->nullableUnit($item['default_unit']) : null;
                $this->db->execute(
                    'INSERT INTO pantry_products (user_id, upc, name, name_key, brand, category, default_size, default_unit, notes, source)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'vault\')',
                    [
                        $userId, $item['upc'], $item['name'], $this->nameKey($item['name']), $item['brand'],
                        $category, $item['default_size'], $unit, $item['notes'],
                    ]
                );
            }
        }
        $prefs->set($userId, 'pantry_upc_seeded', $marker);
    }

    /**
     * The vault page is the preference list. This read does not copy it into products or meals.
     *
     * @return array<string, mixed>
     */
    public function foodPreferences(int $userId): array
    {
        $page = $this->preferencesPage($userId);
        if ($page === null) {
            return [
                'source' => 'vault',
                'page' => null,
                'likes' => [],
                'dislikes' => [],
                'products' => [],
                'body' => null,
            ];
        }
        $body = (string) $page['body'];
        $lists = FoodPreferences::listsFromMarkdown($body);
        return [
            'source' => 'vault',
            'page' => [
                'id' => (int) $page['id'],
                'title' => (string) $page['title'],
                'url' => PageUrl::forId((int) $page['id']),
                'updated_at' => (string) $page['updated_at'],
            ],
            'likes' => $lists['likes'],
            'dislikes' => $lists['dislikes'],
            'products' => PantryCatalog::productsFromMarkdown($body),
            'body' => $body,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function preferencesPage(int $userId): ?array
    {
        return $this->db->fetchOne(
            "SELECT id, title, body, updated_at FROM pages
             WHERE user_id = ? AND archived_at IS NULL
               AND (id = 20 OR title = ?)
             ORDER BY CASE WHEN title = ? THEN 0 ELSE 1 END, id
             LIMIT 1",
            [$userId, FoodPreferences::PAGE_TITLE, FoodPreferences::PAGE_TITLE]
        );
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function addOne(int $userId, array $raw, string $by): array
    {
        $product = $this->matchProduct($userId, $raw, true);
        $location = $this->location((string) ($raw['location'] ?? 'pantry'));
        $rawUnit = isset($raw['unit']) && $raw['unit'] !== '' && $raw['unit'] !== null ? (string) $raw['unit'] : null;
        [$quantity, $unit] = $this->scaledQuantity($product, $raw['quantity'] ?? 1, $rawUnit);
        $purchased = isset($raw['purchased_at']) && $raw['purchased_at'] !== ''
            ? $this->date((string) $raw['purchased_at'], 'purchased_at')
            : $this->clock->today();
        $explicit = array_key_exists('use_by', $raw) && $raw['use_by'] !== null && $raw['use_by'] !== '';
        $useBy = $explicit
            ? $this->date((string) $raw['use_by'], 'use_by')
            : PantryDates::resolveUseBy(
                $location,
                $purchased,
                $this->clock->today(),
                null,
                $this->locationDays($userId, $product, $location),
                null
            );
        $bestBy = isset($raw['best_by']) && $raw['best_by'] !== null && $raw['best_by'] !== ''
            ? $this->date((string) $raw['best_by'], 'best_by')
            : null;
        $id = (int) $this->db->fetchScalar(
            'INSERT INTO pantry_lots (
                user_id, product_id, quantity, unit, qty_level, location, purchased_at, store, order_ref, unit_price,
                use_by, use_by_overridden, best_by
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [
                $userId, (int) $product['id'], $quantity, $unit, $this->level($raw['qty_level'] ?? null), $location, $purchased,
                $this->optionalText($raw['store'] ?? null, 80, 'store'),
                $this->optionalText($raw['order_ref'] ?? null, 80, 'order_ref'),
                $this->price($raw['unit_price'] ?? null),
                $useBy,
                $explicit ? 1 : 0,
                $bestBy,
            ]
        );
        $this->event($userId, $id, 'add', $quantity, $by, null);
        return $this->lot($userId, $id);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function matchProduct(int $userId, array $input, bool $create): array
    {
        if (isset($input['product_id']) && $input['product_id'] !== '' && $input['product_id'] !== null) {
            return $this->requireProduct($userId, (int) $input['product_id']);
        }
        $upc = isset($input['upc']) && trim((string) $input['upc']) !== '' ? ProductLookup::requireUpc((string) $input['upc']) : null;
        if ($upc !== null) {
            $found = $this->productByUpcVariants($userId, $upc);
            if ($found !== null) {
                return $found;
            }
        }
        $name = isset($input['name']) ? trim((string) $input['name']) : '';
        if ($name !== '') {
            $exact = $this->db->fetchAll(
                'SELECT * FROM pantry_products WHERE user_id = ? AND name_key = ? ORDER BY id',
                [$userId, $this->nameKey($name)]
            );
            if (count($exact) === 1) {
                return $exact[0];
            }
            if (count($exact) > 1) {
                throw ValidationException::withFields(['name' => 'More than one product is named ' . $name . '.']);
            }
            $like = $this->db->fetchAll(
                'SELECT * FROM pantry_products WHERE user_id = ? AND name_key LIKE ? ORDER BY name_key, id LIMIT 8',
                [$userId, '%' . $this->like($this->nameKey($name)) . '%']
            );
            if (count($like) === 1) {
                return $like[0];
            }
            if (count($like) > 1) {
                $names = implode(', ', array_map(static fn (array $row): string => (string) $row['name'], $like));
                throw ValidationException::withFields(['name' => 'Name matches more than one product: ' . $names . '.']);
            }
        }
        if (!$create || $name === '') {
            throw ValidationException::withFields(['name' => $upc !== null
                ? 'No product with that UPC. Pass a name to add it.'
                : 'Name, UPC, or product_id is required.']);
        }
        return $this->requireProduct($userId, (int) $this->db->fetchScalar(
            'INSERT INTO pantry_products (user_id, upc, name, name_key, brand, category, default_size, default_unit, source)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [
                $userId,
                $upc,
                $this->productName($name),
                $this->nameKey($name),
                $this->optionalText($input['brand'] ?? null, 120, 'brand'),
                PantryCatalog::categoryName(isset($input['category']) ? (string) $input['category'] : null, $name),
                $this->optionalText($input['default_size'] ?? $input['size'] ?? null, 80, 'default_size'),
                $this->nullableUnit($input['unit'] ?? $input['default_unit'] ?? null),
                $upc !== null ? 'lookup' : 'manual',
            ]
        ));
    }

    /** @param array<string, mixed> $body */
    private function capImport(array $body): void
    {
        foreach (['text', 'csv', 'json', 'raw', 'walmart', 'items', 'lines'] as $key) {
            if (!array_key_exists($key, $body)) {
                continue;
            }
            $value = $body[$key];
            $bytes = is_string($value) ? strlen($value) : (is_array($value) ? strlen((string) json_encode($value)) : 0);
            if ($bytes > WalmartOrder::MAX_BYTES) {
                throw ValidationException::withFields([$key => 'Keep the import under ' . WalmartOrder::MAX_BYTES . ' bytes.']);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $oldLines
     * @param array<int, true> $usedOld
     * @return array<string, mixed>|null
     */
    private function takeOldLine(array $oldLines, array &$usedOld, int $productId, string $name): ?array
    {
        $want = $this->nameKey($name);
        foreach ($oldLines as $old) {
            $id = (int) $old['id'];
            if (isset($usedOld[$id])) {
                continue;
            }
            $sameProduct = $old['product_id'] !== null && (int) $old['product_id'] === $productId;
            $sameName = $this->nameKey((string) $old['name']) === $want;
            if ($sameProduct || ($old['product_id'] === null && $sameName)) {
                $usedOld[$id] = true;

                return $old;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $product
     */
    private function scaledOrderQty(array $product, mixed $quantity, mixed $unit): float
    {
        $rawUnit = is_string($unit) && trim($unit) !== '' ? trim($unit) : null;

        return (float) $this->scaledQuantity($product, $quantity, $rawUnit)[0];
    }

    /**
     * The quantity that was applied when the line was stored. A later pack-size change must not rewrite it.
     *
     * @param array<string, mixed> $line
     * @param array<string, mixed>|null $product
     */
    private function storedOrderQty(int $userId, array $line, ?array $product): float
    {
        if (isset($line['scaled_quantity']) && is_numeric($line['scaled_quantity'])) {
            return (float) $line['scaled_quantity'];
        }
        $productId = isset($line['product_id']) && $line['product_id'] !== null ? (int) $line['product_id'] : 0;
        $row = $product;
        if ($row === null && $productId > 0) {
            $row = $this->db->fetchOne('SELECT * FROM pantry_products WHERE id = ? AND user_id = ?', [$productId, $userId]);
        }
        if ($row === null) {
            return (float) $line['quantity'];
        }
        if (isset($line['units_per_package']) && is_numeric($line['units_per_package'])) {
            $row['units_per_package'] = $line['units_per_package'];
        }

        return $this->scaledOrderQty($row, $line['quantity'], $line['unit'] ?? null);
    }

    /** @return array<string, mixed>|null */
    private function applyOrderDelta(int $userId, int $lotId, float $oldQty, float $newQty, string $by): ?array
    {
        $lot = $this->db->fetchOne('SELECT * FROM pantry_lots WHERE id = ? AND user_id = ? FOR UPDATE', [$lotId, $userId]);
        if ($lot === null) {
            return null;
        }
        $status = (string) $lot['status'];
        if ($status === 'tossed' || $status === 'expired') {
            return $this->lotOrSkip($userId, $lotId);
        }
        $current = $status === 'on_hand' ? (float) $lot['quantity'] : 0.0;
        $delta = $newQty - $oldQty;
        if ($status === 'used' && $delta >= -0.0005) {
            return $this->lotOrSkip($userId, $lotId);
        }
        $next = $current + $delta;
        if ($next < 0) {
            $next = 0.0;
        }
        if (abs($next - $current) <= 0.0005 && !($status === 'on_hand' && $next <= 0.0005 && $current > 0.0005)) {
            return $this->lotOrSkip($userId, $lotId);
        }
        $nextStatus = $next <= 0.0005 ? 'used' : 'on_hand';
        $this->db->execute(
            'UPDATE pantry_lots SET quantity = ?, status = ?, updated_at = (now() AT TIME ZONE \'UTC\') WHERE id = ? AND user_id = ?',
            [$this->trimNum($next), $nextStatus, $lotId, $userId]
        );
        $this->event($userId, $lotId, 'adjust', $this->trimNum(abs($next - $current)), $by, 'Order import');

        return $this->lotOrSkip($userId, $lotId);
    }

    /** @return array<string, mixed>|null */
    private function lotOrSkip(int $userId, int $lotId): ?array
    {
        try {
            return $this->lot($userId, $lotId);
        } catch (NotFoundException) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $line
     * @return array{product: ?array<string, mixed>, reason: ?string}
     */
    private function matchOrderLine(int $userId, array $line): array
    {
        $upc = isset($line['upc']) && trim((string) $line['upc']) !== '' ? ProductLookup::requireUpc((string) $line['upc']) : null;
        $name = isset($line['name']) ? trim((string) $line['name']) : '';
        if ($upc !== null) {
            $found = $this->productByUpcVariants($userId, $upc);
            if ($found !== null) {
                return ['product' => $found, 'reason' => null];
            }
            if ($name === '') {
                return ['product' => null, 'reason' => 'No product with that UPC, and the line has no name.'];
            }
        }
        if ($name === '') {
            return ['product' => null, 'reason' => 'Each line needs a name or a UPC.'];
        }
        $exact = $this->db->fetchAll(
            'SELECT * FROM pantry_products WHERE user_id = ? AND name_key = ? ORDER BY id',
            [$userId, $this->nameKey($name)]
        );
        if (count($exact) > 1) {
            return ['product' => null, 'reason' => 'Name matches more than one product.'];
        }
        if (count($exact) === 1) {
            $product = $exact[0];
            if ($upc !== null && ($product['upc'] === null || $product['upc'] === '')) {
                $this->assertUpcFree($userId, $upc, (int) $product['id']);
                $this->db->execute('UPDATE pantry_products SET upc = ? WHERE id = ? AND user_id = ?', [$upc, (int) $product['id'], $userId]);
                $product['upc'] = $upc;
            }
            if ($upc !== null && $product['upc'] !== null && !in_array((string) $product['upc'], ProductLookup::variants($upc), true)) {
                return ['product' => null, 'reason' => 'That name already has a different UPC.'];
            }
            return ['product' => $product, 'reason' => null];
        }
        $id = (int) $this->db->fetchScalar(
            'INSERT INTO pantry_products (user_id, upc, name, name_key, category, default_unit, source)
             VALUES (?, ?, ?, ?, ?, ?, \'order\') RETURNING id',
            [
                $userId, $upc, $this->productName($name), $this->nameKey($name),
                PantryCatalog::categoryName(isset($line['category']) ? (string) $line['category'] : null, $name),
                $this->nullableUnit($line['unit'] ?? null),
            ]
        );
        return ['product' => $this->requireProduct($userId, $id), 'reason' => null];
    }

    /**
     * @param array<string, mixed> $lot
     * @param list<mixed> $pieces
     * @return array<string, mixed>
     */
    private function splitPieces(int $userId, array $lot, array $pieces, string $by): array
    {
        $sum = 0.0;
        $parsed = [];
        foreach ($pieces as $i => $piece) {
            if (!is_array($piece)) {
                throw ValidationException::withFields(["pieces.{$i}" => 'Each piece must be an object.']);
            }
            $qty = (float) $this->qty($piece['quantity'] ?? null, 'quantity');
            $consume = filter_var($piece['consume'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $location = $consume ? (string) $lot['location'] : $this->location((string) ($piece['location'] ?? ''));
            $parsed[] = ['quantity' => $qty, 'consume' => $consume, 'location' => $location];
            $sum += $qty;
        }
        if (abs($sum - (float) $lot['quantity']) > 0.0005) {
            throw ValidationException::withFields(['pieces' => 'Pieces must add up to the lot quantity (' . $this->trimNum((float) $lot['quantity']) . ').']);
        }
        $product = $this->requireProduct($userId, (int) $lot['product_id']);
        $children = [];
        $consumed = 0.0;
        foreach ($parsed as $piece) {
            if ($piece['consume']) {
                $consumed += $piece['quantity'];
                continue;
            }
            $children[] = $this->insertChild($userId, $lot, $product, $piece['quantity'], $piece['location']);
        }
        $this->db->execute(
            "UPDATE pantry_lots SET quantity = 0, status = 'used', updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ?",
            [(int) $lot['id'], $userId]
        );
        if ($consumed > 0) {
            $this->event($userId, (int) $lot['id'], 'consume', $this->trimNum($consumed), $by, null);
        }
        $this->event($userId, (int) $lot['id'], 'split', (string) $lot['quantity'], $by, null);
        foreach ($children as $child) {
            $this->event($userId, (int) $child['id'], 'add', $this->trimNum((float) $child['quantity']), $by, 'Split from lot ' . $lot['id']);
        }
        return [
            'parent' => $this->lot($userId, (int) $lot['id']),
            'lots' => array_map(fn (array $child): array => $this->lot($userId, (int) $child['id']), $children),
        ];
    }

    /**
     * @param array<string, mixed> $lot
     * @return array<string, mixed>
     */
    private function splitOff(int $userId, array $lot, float $quantity, string $location, string $by): array
    {
        $remain = round((float) $lot['quantity'] - $quantity, 3);
        $product = $this->requireProduct($userId, (int) $lot['product_id']);
        $child = $this->insertChild($userId, $lot, $product, $quantity, $location);
        $this->db->execute(
            "UPDATE pantry_lots SET quantity = ?, updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ?",
            [$this->trimNum($remain), (int) $lot['id'], $userId]
        );
        $this->event($userId, (int) $lot['id'], 'split', $this->trimNum($quantity), $by, null);
        $this->event($userId, (int) $child['id'], 'add', $this->trimNum($quantity), $by, 'Split from lot ' . $lot['id']);
        return [
            'parent' => $this->lot($userId, (int) $lot['id']),
            'lots' => [$this->lot($userId, (int) $child['id'])],
        ];
    }

    /**
     * @param array<string, mixed> $lot
     * @param array<string, mixed> $product
     * @return array<string, mixed>
     */
    private function insertChild(int $userId, array $lot, array $product, float $quantity, string $location): array
    {
        $opened = $lot['opened_at'] !== null ? (string) $lot['opened_at'] : null;
        $samePlace = $location === (string) $lot['location'];
        if ($samePlace) {
            $useBy = $lot['use_by'] !== null ? (string) $lot['use_by'] : null;
            $overridden = (int) $lot['use_by_overridden'] === 1;
        } else {
            $next = $this->calculatedUseBy(
                $userId,
                $product,
                $location,
                (string) $lot['purchased_at'],
                $this->clock->today(),
                $opened,
                $lot['use_by'] !== null ? (string) $lot['use_by'] : null,
                false,
                true
            );
            $useBy = $next['use_by'];
            $overridden = false;
        }
        $id = (int) $this->db->fetchScalar(
            'INSERT INTO pantry_lots (
                user_id, product_id, quantity, unit, qty_level, location, purchased_at, store, order_ref, unit_price,
                use_by, use_by_overridden, opened_at, parent_lot_id
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [
                $userId, (int) $lot['product_id'], $this->trimNum($quantity), $lot['unit'], $lot['qty_level'], $location,
                $lot['purchased_at'], $lot['store'], $lot['order_ref'], $lot['unit_price'],
                $useBy, $overridden ? 1 : 0, $opened, (int) $lot['id'],
            ]
        );
        return ['id' => $id, 'quantity' => $quantity];
    }

    /**
     * @param array<string, mixed> $lot
     * @return array<string, mixed>
     */
    private function moveWhole(int $userId, array $lot, string $location, bool $reset, string $by): array
    {
        $product = $this->requireProduct($userId, (int) $lot['product_id']);
        $next = $this->calculatedUseBy(
            $userId,
            $product,
            $location,
            (string) $lot['purchased_at'],
            $this->clock->today(),
            $lot['opened_at'] !== null ? (string) $lot['opened_at'] : null,
            $lot['use_by'] !== null ? (string) $lot['use_by'] : null,
            (int) $lot['use_by_overridden'] === 1,
            $reset
        );
        $this->db->execute(
            'UPDATE pantry_lots SET location = ?, use_by = ?, use_by_overridden = ?, updated_at = (now() AT TIME ZONE \'UTC\')
             WHERE id = ? AND user_id = ?',
            [$location, $next['use_by'], $next['overridden'] ? 1 : 0, (int) $lot['id'], $userId]
        );
        $this->event($userId, (int) $lot['id'], 'move', (string) $lot['quantity'], $by, null);
        return $this->lot($userId, (int) $lot['id']);
    }

    /**
     * @param list<array<string, mixed>> $onHand
     * @param array<string, mixed> $ingredient
     */
    private function coverIngredient(array $onHand, array $ingredient): ?string
    {
        $need = $ingredient['quantity'];
        $unit = $ingredient['unit'];
        $have = 0.0;
        $soonest = null;
        $saw = false;
        foreach ($onHand as $lot) {
            $productMatch = $ingredient['product_id'] !== null && (int) $lot['id'] === (int) $ingredient['product_id'];
            $categoryMatch = $ingredient['product_id'] === null && (string) $lot['category'] === (string) $ingredient['category'];
            if (!$productMatch && !$categoryMatch) {
                continue;
            }
            if ($unit !== null && (string) $lot['unit'] !== $unit) {
                continue;
            }
            $saw = true;
            $have += (float) $lot['quantity'];
            if ($lot['use_by'] !== null && ($soonest === null || (string) $lot['use_by'] < $soonest)) {
                $soonest = (string) $lot['use_by'];
            }
        }
        if (!$saw) {
            return null;
        }
        if ($need !== null && $have + 0.0005 < (float) $need) {
            return null;
        }
        return $soonest ?? '';
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRecipe(int $userId, array $row): array
    {
        $ingredients = $this->db->fetchAll(
            'SELECT i.product_id, i.category, i.quantity, i.unit, p.name
             FROM pantry_recipe_ingredients i
             LEFT JOIN pantry_products p ON p.id = i.product_id
             WHERE i.recipe_id = ? AND i.user_id = ?
             ORDER BY i.id',
            [(int) $row['id'], $userId]
        );
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'notes' => $row['notes'] !== null ? (string) $row['notes'] : null,
            'servings' => isset($row['servings']) && $row['servings'] !== null && $row['servings'] !== '' ? (int) $row['servings'] : null,
            'keeps_days' => isset($row['keeps_days']) ? (int) $row['keeps_days'] : 3,
            'meal_prep' => isset($row['meal_prep']) && (int) $row['meal_prep'] === 1,
            'protein_g' => isset($row['protein_g']) && $row['protein_g'] !== null && $row['protein_g'] !== '' ? (float) $row['protein_g'] : null,
            'ingredients' => array_map(static function (array $ingredient): array {
                $label = $ingredient['name'] !== null ? (string) $ingredient['name'] : (string) $ingredient['category'];
                return [
                    'product_id' => $ingredient['product_id'] !== null ? (int) $ingredient['product_id'] : null,
                    'category' => $ingredient['category'] !== null ? (string) $ingredient['category'] : null,
                    'quantity' => $ingredient['quantity'] !== null ? (float) $ingredient['quantity'] : null,
                    'unit' => $ingredient['unit'] !== null ? (string) $ingredient['unit'] : null,
                    'label' => $label,
                ];
            }, $ingredients),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function productByUpcVariants(int $userId, string $upc): ?array
    {
        $variants = ProductLookup::variants($upc);
        $marks = implode(', ', array_fill(0, count($variants), '?'));
        return $this->db->fetchOne(
            "SELECT * FROM pantry_products WHERE user_id = ? AND upc IN ({$marks}) ORDER BY id LIMIT 1",
            array_merge([$userId], $variants)
        );
    }

    /**
     * @param array<string, mixed> $product
     * @return array{use_by: ?string, overridden: bool}
     */
    private function calculatedUseBy(
        int $userId,
        array $product,
        string $location,
        string $purchasedAt,
        string $asOf,
        ?string $openedAt,
        ?string $currentUseBy,
        bool $overridden,
        bool $reset,
    ): array {
        if ($overridden && !$reset) {
            return ['use_by' => $currentUseBy, 'overridden' => true];
        }
        $openedOn = $this->openedOnDate($openedAt);
        $locationDays = $this->locationDays($userId, $product, $location);
        $openedDays = $openedOn !== null ? $this->openedDays($userId, $product) : null;
        if ($locationDays === null && $openedDays === null) {
            return ['use_by' => $currentUseBy, 'overridden' => false];
        }
        return [
            'use_by' => PantryDates::resolveUseBy($location, $purchasedAt, $asOf, $openedOn, $locationDays, $openedDays),
            'overridden' => false,
        ];
    }

    private function openedOnDate(?string $openedAt): ?string
    {
        if ($openedAt === null || $openedAt === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $openedAt) === 1) {
            return $openedAt;
        }
        $utc = new \DateTimeImmutable($openedAt, new \DateTimeZone('UTC'));
        return $utc->setTimezone($this->clock->timezone())->format('Y-m-d');
    }

    /**
     * @param array<string, mixed> $product
     */
    private function locationDays(int $userId, array $product, string $location): ?int
    {
        $column = match ($location) {
            'fridge' => 'shelf_life_fridge_days',
            'freezer' => 'shelf_life_freezer_days',
            default => 'shelf_life_pantry_days',
        };
        $own = $product[$column] !== null ? (int) $product[$column] : null;
        $category = $this->categoryDays($userId, (string) $product['category']);
        $fallback = match ($location) {
            'fridge' => $category['fridge_days'],
            'freezer' => $category['freezer_days'],
            default => $category['pantry_days'],
        };
        return PantryDates::daysFor($location, $own, $fallback);
    }

    /**
     * @param array<string, mixed> $product
     */
    private function openedDays(int $userId, array $product): ?int
    {
        if ($product['opened_life_days'] !== null) {
            return (int) $product['opened_life_days'];
        }
        return $this->categoryDays($userId, (string) $product['category'])['opened_days'];
    }

    /**
     * @return array{pantry_days: ?int, fridge_days: ?int, freezer_days: ?int, opened_days: ?int}
     */
    private function categoryDays(int $userId, string $category): array
    {
        $row = $this->db->fetchOne(
            'SELECT pantry_days, fridge_days, freezer_days, opened_days FROM category_shelf_life WHERE user_id = ? AND category = ?',
            [$userId, $category]
        );
        if ($row === null) {
            $fallback = PantryCatalog::CATEGORIES[$category] ?? PantryCatalog::CATEGORIES['Other'];
            return [
                'pantry_days' => $fallback['pantry'],
                'fridge_days' => $fallback['fridge'],
                'freezer_days' => $fallback['freezer'],
                'opened_days' => $fallback['opened'],
            ];
        }
        return [
            'pantry_days' => $row['pantry_days'] !== null ? (int) $row['pantry_days'] : null,
            'fridge_days' => $row['fridge_days'] !== null ? (int) $row['fridge_days'] : null,
            'freezer_days' => $row['freezer_days'] !== null ? (int) $row['freezer_days'] : null,
            'opened_days' => $row['opened_days'] !== null ? (int) $row['opened_days'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function lot(int $userId, int $id): array
    {
        $row = $this->db->fetchOne(
            'SELECT l.*, p.name, p.brand, p.upc, p.category
             FROM pantry_lots l JOIN pantry_products p ON p.id = l.product_id
             WHERE l.id = ? AND l.user_id = ?',
            [$id, $userId]
        );
        if ($row === null) {
            throw new NotFoundException('Lot not found.');
        }
        return $this->publicLot($row, self::SOON_DAYS);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicLot(array $row, int $soonDays): array
    {
        $useBy = $row['use_by'] !== null ? (string) $row['use_by'] : null;
        $today = $this->clock->today();
        $freshness = 'unknown';
        $daysLeft = null;
        if ($useBy !== null) {
            $daysLeft = (int) (new \DateTimeImmutable($useBy))->diff(new \DateTimeImmutable($today))->format('%r%a');
            $daysLeft = -$daysLeft;
            if ($useBy < $today) {
                $freshness = 'expired';
            } elseif ($useBy <= PantryDates::addDays($today, $soonDays)) {
                $freshness = 'soon';
            } else {
                $freshness = 'fresh';
            }
        }
        return [
            'id' => (int) $row['id'],
            'product_id' => (int) $row['product_id'],
            'name' => (string) $row['name'],
            'brand' => $row['brand'] !== null ? (string) $row['brand'] : null,
            'upc' => $row['upc'] !== null ? (string) $row['upc'] : null,
            'category' => (string) $row['category'],
            'quantity' => $this->num($row['quantity']),
            'unit' => (string) $row['unit'],
            'qty_level' => $row['qty_level'] !== null ? (string) $row['qty_level'] : null,
            'location' => (string) $row['location'],
            'purchased_at' => (string) $row['purchased_at'],
            'store' => $row['store'] !== null ? (string) $row['store'] : null,
            'order_ref' => $row['order_ref'] !== null ? (string) $row['order_ref'] : null,
            'unit_price' => $row['unit_price'] !== null ? $this->num($row['unit_price']) : null,
            'use_by' => $useBy,
            'best_by' => isset($row['best_by']) && $row['best_by'] !== null && $row['best_by'] !== ''
                ? (string) $row['best_by']
                : null,
            'use_by_overridden' => (int) $row['use_by_overridden'] === 1,
            'opened_at' => $row['opened_at'] !== null ? (string) $row['opened_at'] : null,
            'status' => (string) $row['status'],
            'parent_lot_id' => $row['parent_lot_id'] !== null ? (int) $row['parent_lot_id'] : null,
            'freshness' => $freshness,
            'days_left' => $daysLeft,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicProduct(int $userId, array $row): array
    {
        $category = $this->categoryDays($userId, (string) $row['category']);
        return [
            'id' => (int) $row['id'],
            'upc' => $row['upc'] !== null ? (string) $row['upc'] : null,
            'name' => (string) $row['name'],
            'brand' => $row['brand'] !== null ? (string) $row['brand'] : null,
            'category' => (string) $row['category'],
            'default_size' => $row['default_size'] !== null ? (string) $row['default_size'] : null,
            'default_unit' => $row['default_unit'] !== null ? (string) $row['default_unit'] : null,
            'units_per_package' => isset($row['units_per_package']) && $row['units_per_package'] !== null ? (int) $row['units_per_package'] : null,
            'piece_unit' => isset($row['piece_unit']) && $row['piece_unit'] !== null && $row['piece_unit'] !== '' ? (string) $row['piece_unit'] : null,
            'shelf_life_pantry_days' => $row['shelf_life_pantry_days'] !== null ? (int) $row['shelf_life_pantry_days'] : null,
            'shelf_life_fridge_days' => $row['shelf_life_fridge_days'] !== null ? (int) $row['shelf_life_fridge_days'] : null,
            'shelf_life_freezer_days' => $row['shelf_life_freezer_days'] !== null ? (int) $row['shelf_life_freezer_days'] : null,
            'opened_life_days' => $row['opened_life_days'] !== null ? (int) $row['opened_life_days'] : null,
            'effective_shelf_life' => [
                'pantry' => PantryDates::daysFor('pantry', $row['shelf_life_pantry_days'] !== null ? (int) $row['shelf_life_pantry_days'] : null, $category['pantry_days']),
                'fridge' => PantryDates::daysFor('fridge', $row['shelf_life_fridge_days'] !== null ? (int) $row['shelf_life_fridge_days'] : null, $category['fridge_days']),
                'freezer' => PantryDates::daysFor('freezer', $row['shelf_life_freezer_days'] !== null ? (int) $row['shelf_life_freezer_days'] : null, $category['freezer_days']),
                'opened' => $row['opened_life_days'] !== null ? (int) $row['opened_life_days'] : $category['opened_days'],
            ],
            'min_on_hand' => $row['min_on_hand'] !== null ? $this->num($row['min_on_hand']) : null,
            'image_url' => $row['image_url'] !== null ? (string) $row['image_url'] : null,
            'notes' => $row['notes'] !== null ? (string) $row['notes'] : null,
            'source' => (string) $row['source'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function lockLot(int $userId, int $id): array
    {
        $row = $this->db->fetchOne('SELECT * FROM pantry_lots WHERE id = ? AND user_id = ? FOR UPDATE', [$id, $userId]);
        if ($row === null) {
            throw new NotFoundException('Lot not found.');
        }
        return $row;
    }

    /**
     * @param array<string, mixed> $lot
     */
    private function requireOnHand(array $lot): void
    {
        if ((string) $lot['status'] !== 'on_hand') {
            throw ValidationException::withFields(['lot_id' => 'That lot is ' . $lot['status'] . '.']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function requireProduct(int $userId, int $id): array
    {
        $row = $this->db->fetchOne('SELECT * FROM pantry_products WHERE id = ? AND user_id = ?', [$id, $userId]);
        if ($row === null) {
            throw new NotFoundException('Product not found.');
        }
        return $row;
    }

    private function assertUpcFree(int $userId, ?string $upc, ?int $exceptId): void
    {
        if ($upc === null) {
            return;
        }
        $row = $this->productByUpcVariants($userId, $upc);
        if ($row !== null && ($exceptId === null || (int) $row['id'] !== $exceptId)) {
            throw ValidationException::withFields(['upc' => 'That UPC is already on ' . $row['name'] . '.']);
        }
    }

    /**
     * @return array{lot_id: int, ok: bool, status: ?string, unchanged: bool, error: ?string}
     */
    private function disposition(int $id, bool $ok, ?string $status, bool $unchanged, ?string $error): array
    {
        return [
            'lot_id' => $id,
            'ok' => $ok,
            'status' => $status,
            'unchanged' => $unchanged,
            'error' => $error,
        ];
    }

    private function event(int $userId, int $lotId, string $action, string $quantity, string $by, ?string $note): void
    {
        $this->db->execute(
            'INSERT INTO pantry_events (user_id, lot_id, action, quantity, at, by_name, note) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$userId, $lotId, $action, $quantity, $this->clock->utcString($this->clock->now()), $this->actor($by), $note]
        );
    }

    private function groceriesId(int $userId, ?int $requested): int
    {
        if ($requested !== null && $requested > 0) {
            $row = $this->db->fetchOne('SELECT id FROM shopping_lists WHERE id = ? AND user_id = ?', [$requested, $userId]);
            if ($row !== null) {
                return (int) $row['id'];
            }
            if ($requested !== 1) {
                throw new NotFoundException('Shopping list not found.');
            }
        }
        foreach ($this->shopping->lists($userId) as $list) {
            if (strcasecmp((string) $list['name'], 'Groceries') === 0) {
                return (int) $list['id'];
            }
        }
        $lists = $this->shopping->lists($userId);
        return (int) $lists[0]['id'];
    }

    private function lookup(): ProductLookup
    {
        return $this->lookup ?? new ProductLookup($this->db);
    }

    private function actor(string $by): string
    {
        $by = trim(preg_replace('/[^A-Za-z0-9 ._-]/', '', $by) ?? '');
        if ($by === '') {
            return 'david';
        }
        return mb_substr($by, 0, 64);
    }

    private function location(string $value): string
    {
        $value = strtolower(trim($value));
        if (!in_array($value, PantryDates::LOCATIONS, true)) {
            throw ValidationException::withFields(['location' => 'Location must be pantry, fridge, or freezer.']);
        }
        return $value;
    }

    private function level(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $value = strtolower(trim((string) $value));
        if (!in_array($value, PantryDates::LEVELS, true)) {
            throw ValidationException::withFields(['qty_level' => 'Level must be full, most, half, low, nearly_empty, or empty.']);
        }
        return $value;
    }

    private function unit(string $value): string
    {
        return PantryUnits::normalize($value);
    }

    /**
     * @return array{units: list<string>}
     */
    public function units(): array
    {
        return ['units' => PantryUnits::canonical()];
    }

    private function nullableUnit(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        return $this->unit((string) $value);
    }

    private function shoppingUnit(?string $unit): ?string
    {
        if ($unit === null || in_array($unit, ['each', 'head', 'bunch'], true)) {
            return null;
        }
        try {
            return ShoppingText::unit($unit);
        } catch (ValidationException) {
            return null;
        }
    }

    private function date(string $value, string $field): string
    {
        try {
            return Clock::normalizeDate(trim($value));
        } catch (\InvalidArgumentException) {
            throw ValidationException::withFields([$field => 'Date must be YYYY-MM-DD.']);
        }
    }

    /**
     * A missing unit on a packed product means that many packages.
     * The piece unit, or any other explicit unit, is left as entered.
     *
     * @param array<string, mixed> $product
     * @return array{0: string, 1: string}
     */
    private function scaledQuantity(array $product, mixed $quantity, ?string $rawUnit): array
    {
        $qty = $this->qty($quantity, 'quantity');
        $pack = isset($product['units_per_package']) && $product['units_per_package'] !== null
            ? (int) $product['units_per_package'] : 0;
        $piece = isset($product['piece_unit']) && $product['piece_unit'] !== null && $product['piece_unit'] !== ''
            ? (string) $product['piece_unit'] : null;
        if ($pack >= 2 && $piece !== null) {
            if ($rawUnit === null) {
                return [$this->trimNum(round((float) $qty * $pack, 3)), $piece];
            }
            $unit = $this->unit($rawUnit);
            if ($unit === $piece || !in_array($unit, PantryUnits::PACKAGE, true)) {
                return [$qty, $unit];
            }
            return [$this->trimNum(round((float) $qty * $pack, 3)), $piece];
        }
        if ($rawUnit !== null) {
            return [$qty, $this->unit($rawUnit)];
        }
        $fallback = isset($product['default_unit']) && $product['default_unit'] !== null && $product['default_unit'] !== ''
            ? (string) $product['default_unit'] : 'each';
        return [$qty, $fallback];
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed>|null $existing
     */
    private function packCount(array $fields, ?array $existing): ?int
    {
        if (!array_key_exists('units_per_package', $fields)) {
            if ($existing === null || !isset($existing['units_per_package']) || $existing['units_per_package'] === null) {
                return null;
            }
            return (int) $existing['units_per_package'];
        }
        $value = $fields['units_per_package'];
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value) || (int) $value < 1 || (int) $value > 10000 || abs((float) $value - (int) $value) > 0.0001) {
            throw ValidationException::withFields(['units_per_package' => 'Pack size must be a whole number from 1 to 10000.']);
        }
        return (int) $value;
    }

    /**
     * @param array<string, mixed> $lot
     */
    private function trackedLevel(array $lot): ?string
    {
        if (!isset($lot['qty_level']) || $lot['qty_level'] === null || $lot['qty_level'] === '') {
            return null;
        }
        return (string) $lot['qty_level'];
    }

    private function flag(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }

    private function qty(mixed $value, string $field): string
    {
        if (!is_numeric($value)) {
            throw ValidationException::withFields([$field => 'Quantity must be a number.']);
        }
        $n = round((float) $value, 3);
        if ($n <= 0 || $n > 100000) {
            throw ValidationException::withFields([$field => 'Quantity must be greater than 0 and at most 100000.']);
        }
        return $this->trimNum($n);
    }

    private function qtyAllowZero(mixed $value): string
    {
        if (!is_numeric($value)) {
            throw ValidationException::withFields(['quantity' => 'Quantity must be a number.']);
        }
        $n = round((float) $value, 3);
        if ($n < 0 || $n > 100000) {
            throw ValidationException::withFields(['quantity' => 'Quantity must be from 0 to 100000.']);
        }
        return $this->trimNum($n);
    }

    private function nullableQty(mixed $value, string $field, bool $allowZero): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            throw ValidationException::withFields([$field => 'Enter a number.']);
        }
        $n = round((float) $value, 3);
        if ($n < 0 || (!$allowZero && $n <= 0) || $n > 100000) {
            throw ValidationException::withFields([$field => 'Enter a number from 0 to 100000.']);
        }
        return $this->trimNum($n);
    }

    private function price(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            throw ValidationException::withFields(['unit_price' => 'Price must be a number.']);
        }
        $n = round((float) $value, 2);
        if ($n < 0 || $n > 100000) {
            throw ValidationException::withFields(['unit_price' => 'Price must be from 0 to 100000.']);
        }
        return number_format($n, 2, '.', '');
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed>|null $existing
     */
    private function nullableDays(array $fields, string $key, ?array $existing): ?int
    {
        if (!array_key_exists($key, $fields)) {
            if ($existing === null || !array_key_exists($key, $existing) || $existing[$key] === null) {
                return null;
            }
            return (int) $existing[$key];
        }
        $value = $fields[$key];
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value) || (int) $value < 0 || (int) $value > 3650 || (string) (int) $value !== (string) $value && !ctype_digit((string) $value)) {
            if (is_numeric($value) && (int) $value >= 0 && (int) $value <= 3650) {
                return (int) $value;
            }
            throw ValidationException::withFields([$key => 'Days must be a whole number from 0 to 3650.']);
        }
        return (int) $value;
    }

    private function keepDays(array $fields, string $key, mixed $current): ?int
    {
        if (!array_key_exists($key, $fields)) {
            return $current === null ? null : (int) $current;
        }
        return $this->shelfDays($fields[$key], $key);
    }

    private function shelfDays(mixed $value, string $key): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $whole = false;
        if (is_int($value)) {
            $whole = true;
            $days = $value;
        } elseif (is_string($value) && preg_match('/^[0-9]+$/', $value) === 1) {
            $whole = true;
            $days = (int) $value;
        } elseif (is_float($value) && floor($value) === $value) {
            $whole = true;
            $days = (int) $value;
        } else {
            $days = 0;
        }
        if (!$whole || $days < 1 || $days > 3650) {
            throw ValidationException::withFields([$key => 'Days must be a whole number from 1 to 3650, or empty.']);
        }
        return $days;
    }

    private function recipeServings(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        return $this->wholeBetween($value, 1, 30, 'servings', 'Servings must be a whole number from 1 to 30, or empty.');
    }

    private function keepsDays(mixed $value): int
    {
        return $this->wholeBetween($value, 1, 30, 'keeps_days', 'Keeps days must be a whole number from 1 to 30.');
    }

    private function mealPrepFlag(mixed $value): int
    {
        if ($value === true || $value === 1 || $value === '1' || $value === 'true') {
            return 1;
        }
        if ($value === false || $value === 0 || $value === '0' || $value === 'false') {
            return 0;
        }
        throw ValidationException::withFields(['meal_prep' => 'meal_prep must be true or false.']);
    }

    private function proteinGrams(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            throw ValidationException::withFields(['protein_g' => 'Protein must be a number of grams, or empty.']);
        }
        $n = round((float) $value, 1);
        if ($n < 0 || $n > 999.9) {
            throw ValidationException::withFields(['protein_g' => 'Protein must be from 0 to 999.9 grams, or empty.']);
        }
        return number_format($n, 1, '.', '');
    }

    private function wholeBetween(mixed $value, int $min, int $max, string $field, string $message): int
    {
        $whole = is_int($value)
            || (is_string($value) && preg_match('/^[0-9]+$/', $value) === 1)
            || (is_float($value) && floor($value) === $value);
        $n = $whole ? (int) $value : 0;
        if (!$whole || $n < $min || $n > $max) {
            throw ValidationException::withFields([$field => $message]);
        }
        return $n;
    }

    private function productName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '') {
            throw ValidationException::withFields(['name' => 'Enter a name.']);
        }
        if (mb_strlen($name) > 200) {
            throw ValidationException::withFields(['name' => 'Name must be 200 characters or fewer.']);
        }
        return $name;
    }

    private function nameKey(string $name): string
    {
        return mb_strtolower($this->productName($name));
    }

    private function optionalText(mixed $value, int $max, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > $max) {
            throw ValidationException::withFields([$field => $field . ' must be ' . $max . ' characters or fewer.']);
        }
        return $text;
    }

    private function imageUrl(mixed $value): ?string
    {
        $text = $this->optionalText($value, 500, 'image_url');
        if ($text === null) {
            return null;
        }
        if (!str_starts_with($text, 'https://')) {
            throw ValidationException::withFields(['image_url' => 'Image URL must start with https://.']);
        }
        return $text;
    }

    private function nullableUpc(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        return ProductLookup::requireUpc((string) $value);
    }

    /**
     * @param list<mixed> $ids
     * @return list<int>
     */
    private function idList(array $ids, string $field): array
    {
        if ($ids === []) {
            throw ValidationException::withFields([$field => 'Choose at least one lot.']);
        }
        if (count($ids) > self::MAX_BATCH) {
            throw ValidationException::withFields([$field => 'Choose up to ' . self::MAX_BATCH . ' lots.']);
        }
        $out = [];
        foreach ($ids as $id) {
            if (!is_numeric($id) || (int) $id < 1) {
                throw ValidationException::withFields([$field => 'Lot ids must be positive integers.']);
            }
            $out[] = (int) $id;
        }
        return array_values(array_unique($out));
    }

    /**
     * @param list<string> $allowed
     */
    private function optionalEnum(mixed $value, array $allowed, string $field): string
    {
        $value = strtolower(trim((string) $value));
        if (!in_array($value, $allowed, true)) {
            throw ValidationException::withFields([$field => 'Unknown ' . $field . '.']);
        }
        return $value;
    }

    private function soonDays(mixed $value): int
    {
        $days = is_numeric($value) ? (int) $value : self::SOON_DAYS;
        if ($days < 1 || $days > 60) {
            throw ValidationException::withFields(['soon_days' => 'soon_days must be from 1 to 60.']);
        }
        return $days;
    }

    private function windowDays(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw ValidationException::withFields(['days' => 'days must be a number.']);
        }
        $days = (int) $value;
        if ($days < 0 || $days > 365) {
            throw ValidationException::withFields(['days' => 'days must be from 0 to 365.']);
        }
        return $days;
    }

    private function like(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function num(mixed $value): float
    {
        return round((float) $value, 3);
    }

    private function trimNum(float $value): string
    {
        $text = number_format(round($value, 3), 3, '.', '');
        return rtrim(rtrim($text, '0'), '.') ?: '0';
    }
}
