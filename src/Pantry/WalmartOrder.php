<?php

declare(strict_types=1);

namespace Dashboard\Pantry;

use Dashboard\Support\ValidationException;

/**
 * Walmart order text, CSV, or JSON from the order page or the order email.
 * Pasted text is read as lines. Nothing is fetched from Walmart.
 */
final class WalmartOrder
{
    /**
     * @param array<string, mixed> $body
     * @return array{store: string, order_ref: string, purchased_at: ?string, items: list<array<string, mixed>>}|null
     */
    public const MAX_BYTES = 256000;

    public static function fromBody(array $body): ?array
    {
        self::cap($body);
        if (isset($body['json']) && (is_array($body['json']) || is_string($body['json']))) {
            $raw = $body['json'];
        } elseif (isset($body['csv']) && is_string($body['csv']) && trim($body['csv']) !== '') {
            return self::fromCsv(trim($body['csv']), $body);
        } else {
            $raw = $body['text'] ?? $body['raw'] ?? $body['walmart'] ?? null;
        }
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_array($raw)) {
            return self::fromJson($raw, $body);
        }
        if (!is_string($raw)) {
            throw ValidationException::withFields(['text' => 'Paste the order as text, CSV, or JSON.']);
        }
        $trim = trim($raw);
        if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
            $decoded = json_decode($trim, true);
            if (!is_array($decoded)) {
                throw ValidationException::withFields(['text' => 'That JSON could not be read.']);
            }

            return self::fromJson($decoded, $body);
        }
        $header = strtolower((string) strtok($trim, "\n"));
        if (str_contains($header, ',') && preg_match('/\b(item|name|product|qty|quantity|order_number|order_ref)\b/', $header) === 1) {
            return self::fromCsv($trim, $body);
        }

        return self::fromText($trim, $body);
    }

    /**
     * @param array<string, mixed> $json
     * @param array<string, mixed> $body
     * @return array{store: string, order_ref: string, purchased_at: ?string, items: list<array<string, mixed>>}
     */
    private static function fromJson(array $json, array $body): array
    {
        $order = isset($json['order']) && is_array($json['order']) ? $json['order'] : $json;
        $items = $order['items'] ?? $order['orderLines'] ?? $order['lines'] ?? $json['items'] ?? null;
        if (!is_array($items) || $items === []) {
            throw ValidationException::withFields(['items' => 'Add at least one line.']);
        }
        $out = [];
        foreach ($items as $line) {
            if (!is_array($line)) {
                continue;
            }
            $out[] = self::line($line);
        }

        return [
            'store' => self::text($body['store'] ?? $order['store'] ?? 'Walmart', 80) ?: 'Walmart',
            'order_ref' => self::orderRef($body['order_ref'] ?? $order['order_ref'] ?? $order['orderId'] ?? $order['order_id'] ?? $order['id'] ?? ''),
            'purchased_at' => self::day($body['purchased_at'] ?? $order['purchased_at'] ?? $order['orderDate'] ?? $order['date'] ?? null),
            'items' => $out,
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{store: string, order_ref: string, purchased_at: ?string, items: list<array<string, mixed>>}
     */
    private static function fromCsv(string $csv, array $body): array
    {
        $rows = preg_split("/\r\n|\n|\r/", trim($csv)) ?: [];
        $header = str_getcsv((string) array_shift($rows));
        $keys = array_map(static fn (string $h): string => strtolower(trim($h)), $header);
        $items = [];
        $orderRef = (string) ($body['order_ref'] ?? '');
        $day = $body['purchased_at'] ?? null;
        foreach ($rows as $row) {
            if (trim($row) === '') {
                continue;
            }
            $vals = str_getcsv($row);
            $line = [];
            foreach ($keys as $i => $key) {
                $line[$key] = $vals[$i] ?? '';
            }
            if ($orderRef === '') {
                $orderRef = (string) ($line['order'] ?? $line['order_number'] ?? $line['order_ref'] ?? $line['orderid'] ?? '');
            }
            if ($day === null || $day === '') {
                $day = $line['date'] ?? $line['purchased_at'] ?? null;
            }
            $items[] = self::line([
                'name' => $line['item'] ?? $line['name'] ?? $line['product'] ?? '',
                'quantity' => $line['qty'] ?? $line['quantity'] ?? 1,
                'unit_price' => $line['price'] ?? $line['unit_price'] ?? null,
                'upc' => $line['upc'] ?? null,
                'original_name' => $line['substituted_from'] ?? $line['original'] ?? $line['original_name'] ?? '',
                'substituted' => $line['substituted'] ?? '',
                'approved' => $line['approved'] ?? $line['substitution_approved'] ?? null,
            ]);
        }
        if ($items === []) {
            throw ValidationException::withFields(['items' => 'Add at least one line.']);
        }

        return [
            'store' => self::text($body['store'] ?? 'Walmart', 80) ?: 'Walmart',
            'order_ref' => self::orderRef($orderRef),
            'purchased_at' => self::day($day),
            'items' => $items,
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{store: string, order_ref: string, purchased_at: ?string, items: list<array<string, mixed>>}
     */
    private static function fromText(string $text, array $body): array
    {
        $orderRef = (string) ($body['order_ref'] ?? '');
        if ($orderRef === '' && preg_match('/order\s*(?:#|number|no\.?)?\s*[:#]?\s*([A-Z0-9-]{5,})/i', $text, $m) === 1) {
            $orderRef = $m[1];
        }
        $day = $body['purchased_at'] ?? null;
        if (($day === null || $day === '') && preg_match('/\b(20\d{2}-\d{2}-\d{2})\b/', $text, $m) === 1) {
            $day = $m[1];
        }
        if (($day === null || $day === '') && preg_match('/\b((?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\.?\s+\d{1,2},?\s+20\d{2})\b/i', $text, $m) === 1) {
            $day = $m[1];
        }
        $items = [];
        $pendingOriginal = '';
        $openSub = null;
        foreach (preg_split("/\r\n|\n|\r/", $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^substituted\s+with\s+(.+)$/i', $line, $m) === 1 && $items !== []) {
                $openSub = count($items) - 1;
                $got = trim($m[1]);
                $items[$openSub] = self::line([
                    'name' => self::withoutApproval($got),
                    'quantity' => $items[$openSub]['quantity'] ?? 1,
                    'unit_price' => $items[$openSub]['unit_price'] ?? null,
                    'original_name' => (string) ($items[$openSub]['name'] ?? ''),
                    'substituted' => true,
                    'approved' => self::approvalIn($got),
                ]);
                continue;
            }
            if (preg_match('/substitut(?:ed|ion)\s*:?\s*(.+?)\s*(?:->|→|with)\s*(.+)$/i', $line, $m) === 1) {
                $pendingOriginal = trim($m[1]);
                $got = trim($m[2]);
                $items[] = self::line([
                    'name' => self::withoutApproval($got),
                    'original_name' => $pendingOriginal,
                    'substituted' => true,
                    'approved' => self::approvalIn($got),
                ]);
                $pendingOriginal = '';
                $openSub = null;
                continue;
            }
            if (preg_match('/^(?:sub:|substituted\s+with)\s*(.+)$/i', $line, $m) === 1 && $items !== []) {
                $openSub = count($items) - 1;
                $got = trim($m[1]);
                $original = (string) ($items[$openSub]['name'] ?? '');
                $items[$openSub] = self::line([
                    'name' => self::withoutApproval($got),
                    'quantity' => $items[$openSub]['quantity'] ?? 1,
                    'unit_price' => $items[$openSub]['unit_price'] ?? null,
                    'original_name' => $original,
                    'substituted' => true,
                    'approved' => self::approvalIn($got),
                ]);
                continue;
            }
            $looksLikeItem = preg_match('/^(?:qty|quantity)?\s*(\d+(?:\.\d+)?)\s*[x×]?\s+(.+?)(?:\s+\$(\d+(?:\.\d{2})?))?$/i', $line) === 1
                || preg_match('/^(.+?)\s+qty\s*(\d+(?:\.\d+)?)(?:\s+\$(\d+(?:\.\d{2})?))?$/i', $line) === 1
                || preg_match('/^(.+?)\s+(\d+(?:\.\d+)?)\s+\$(\d+(?:\.\d{2})?)$/', $line) === 1;
            if ($openSub !== null && !$looksLikeItem && !preg_match('/^(order|delivered|walmart)\b/i', $line)) {
                $got = trim((string) $items[$openSub]['name'] . ' ' . $line);
                $approved = $items[$openSub]['approved'] ?? null;
                if ($approved === null) {
                    $approved = self::approvalIn($got);
                }
                $items[$openSub] = self::line([
                    'name' => self::withoutApproval($got),
                    'quantity' => $items[$openSub]['quantity'] ?? 1,
                    'unit_price' => $items[$openSub]['unit_price'] ?? null,
                    'original_name' => $items[$openSub]['original_name'] ?? '',
                    'substituted' => true,
                    'approved' => $approved,
                ]);
                continue;
            }
            $openSub = null;
            if (preg_match('/^(?:qty|quantity)?\s*(\d+(?:\.\d+)?)\s*[x×]?\s+(.+?)(?:\s+\$(\d+(?:\.\d{2})?))?$/i', $line, $m) === 1
                || preg_match('/^(.+?)\s+qty\s*(\d+(?:\.\d+)?)(?:\s+\$(\d+(?:\.\d{2})?))?$/i', $line, $m) === 1
            ) {
                $nameFirst = !is_numeric($m[1]);
                $items[] = self::line([
                    'name' => $nameFirst ? $m[1] : $m[2],
                    'quantity' => $nameFirst ? $m[2] : $m[1],
                    'unit_price' => $m[3] ?? null,
                ]);
                continue;
            }
            if (preg_match('/^(.+?)\s+(\d+(?:\.\d+)?)\s+\$(\d+(?:\.\d{2})?)$/', $line, $m) === 1) {
                $items[] = self::line([
                    'name' => $m[1],
                    'quantity' => $m[2],
                    'unit_price' => $m[3],
                ]);
            }
        }
        if ($items === []) {
            throw ValidationException::withFields(['items' => 'No order lines were found in that text.']);
        }

        return [
            'store' => self::text($body['store'] ?? 'Walmart', 80) ?: 'Walmart',
            'order_ref' => self::orderRef($orderRef),
            'purchased_at' => self::day($day),
            'items' => $items,
        ];
    }

    /**
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private static function line(array $line): array
    {
        $sub = $line['substitution'] ?? $line['substituted_item'] ?? null;
        $original = (string) ($line['original_name'] ?? $line['original'] ?? $line['substituted_from'] ?? '');
        $name = (string) ($line['name'] ?? $line['productName'] ?? $line['product'] ?? $line['item'] ?? '');
        $approved = $line['approved'] ?? $line['substitution_approved'] ?? $line['substitutionApproved'] ?? null;
        if (is_array($sub)) {
            $original = $original !== '' ? $original : (string) ($sub['original'] ?? $sub['original_name'] ?? $name);
            $name = (string) ($sub['name'] ?? $sub['substituted'] ?? $name);
            $approved = $sub['approved'] ?? $approved;
            $line['substituted'] = true;
        }
        $flag = $line['substituted'] ?? null;
        $substituted = ($flag === null || $flag === '')
            ? ($original !== '' && strcasecmp($original, $name) !== 0)
            : filter_var($flag, FILTER_VALIDATE_BOOLEAN);
        if ($approved !== null && $approved !== '') {
            $approved = filter_var($approved, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        } else {
            $approved = null;
        }
        $name = self::withoutApproval($name);

        return [
            'name' => $name,
            'upc' => $line['upc'] ?? $line['upcCode'] ?? null,
            'quantity' => $line['quantity'] ?? $line['qty'] ?? $line['quantityOrdered'] ?? 1,
            'unit' => $line['unit'] ?? null,
            'unit_price' => $line['unit_price'] ?? $line['price'] ?? $line['itemPrice'] ?? null,
            'original_name' => $original,
            'substituted' => $substituted,
            'approved' => $approved,
        ];
    }

    private static function orderRef(mixed $value): string
    {
        $text = is_string($value) || is_numeric($value) ? trim((string) $value) : '';
        if ($text === '') {
            throw ValidationException::withFields(['order_ref' => 'The order number is needed to import this once.']);
        }
        if (mb_strlen($text) > 80) {
            throw ValidationException::withFields(['order_ref' => 'Keep the order number to 80 characters.']);
        }

        return $text;
    }

    private static function day(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $text = trim((string) $value);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $text, $m) === 1) {
            return $m[1];
        }
        $at = strtotime($text);

        return $at === false ? null : date('Y-m-d', $at);
    }

    private static function text(mixed $value, int $max): string
    {
        $text = is_string($value) ? trim($value) : '';

        return mb_substr($text, 0, $max);
    }

    /** @param array<string, mixed> $body */
    private static function cap(array $body): void
    {
        foreach (['text', 'csv', 'json', 'raw', 'walmart'] as $key) {
            if (!array_key_exists($key, $body)) {
                continue;
            }
            $value = $body[$key];
            $bytes = is_string($value) ? strlen($value) : (is_array($value) ? strlen((string) json_encode($value)) : 0);
            if ($bytes > self::MAX_BYTES) {
                throw ValidationException::withFields([$key => 'Keep the import under ' . self::MAX_BYTES . ' bytes.']);
            }
        }
    }

    private static function approvalIn(string $text): ?bool
    {
        if (preg_match('/\b(declined|rejected|not approved)\b/i', $text) === 1) {
            return false;
        }
        if (preg_match('/\b(approved|accepted)\b/i', $text) === 1) {
            return true;
        }

        return null;
    }

    private static function withoutApproval(string $name): string
    {
        $clean = preg_replace('/\b(declined|rejected|not approved|approved|accepted)\b/i', '', $name) ?? $name;
        $clean = preg_replace('/\(\s*\)/', '', $clean) ?? $clean;

        return trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);
    }
}
