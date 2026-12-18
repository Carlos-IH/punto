<?php

namespace App\Models;

use CodeIgniter\Model;

class Item_voice_alias extends Model
{
    protected $table = 'item_voice_aliases';
    protected $primaryKey = 'item_voice_alias_id';
    protected $useAutoIncrement = true;
    protected $allowedFields = ['item_id', 'alias', 'alias_normalized'];
    protected $returnType = 'array';

    public function getForItem(int $itemId): array
    {
        return $this->select('item_voice_alias_id, item_id, alias')
            ->where('item_id', $itemId)
            ->orderBy('alias', 'asc')
            ->findAll();
    }

    /**
     * Resolves a unique exact alias to an active catalog item.
     *
     * Returning null for an ambiguous alias keeps the sales register from
     * guessing when legacy data contains the same alias on multiple items.
     */
    public function findUniqueItemId(string $alias): ?int
    {
        $normalized = self::normalize($alias);

        if ($normalized === '') {
            return null;
        }

        $rows = $this->db->table($this->table . ' AS aliases')
            ->select('aliases.item_id')
            ->join('items', 'items.item_id = aliases.item_id')
            ->where('aliases.alias_normalized', $normalized)
            ->where('items.deleted', 0)
            ->limit(2)
            ->get()
            ->getResultArray();

        return count($rows) === 1 ? (int) $rows[0]['item_id'] : null;
    }

    /**
     * Finds catalog aliases and names mentioned in a spoken order.
     * Longer terms win when one term contains another ("coca de 3" over
     * "coca"), and overlapping matches are only counted once.
     */
    public function parseVoiceOrder(string $transcript): array
    {
        $normalizedTranscript = self::normalize($transcript);

        if ($normalizedTranscript === '') {
            return ['matches' => [], 'ambiguous' => []];
        }

        // Start from the catalog so an item can be found by its name even
        // when no voice alias has been registered yet.
        $rows = $this->db->table('items')
            ->select('items.item_id, items.name, items.item_type, aliases.alias')
            ->join($this->table . ' AS aliases', 'aliases.item_id = items.item_id', 'left')
            ->where('items.deleted', 0)
            ->whereIn('items.item_type', [ITEM, ITEM_AMOUNT_ENTRY])
            ->get()
            ->getResultArray();

        $terms = [];
        $itemTypes = [];
        $voiceStopWords = [
            'a', 'al', 'con', 'de', 'del', 'el', 'en', 'la', 'las', 'los',
            'para', 'por', 'un', 'una', 'y', 'kilo', 'kilos', 'kilogramo',
            'kilogramos', 'kg', 'gramo', 'gramos', 'g', 'litro', 'litros',
            'l', 'peso', 'pesos', 'medio', 'media', 'mitad', 'cuarto'
        ];

        $addTerm = static function (string $value, int $itemId, string $display) use (&$terms, $voiceStopWords): void {
            $normalized = self::normalize($value);

            if ($normalized === '') {
                return;
            }

            $terms[$normalized][$itemId] = $display;

            // A spoken order often omits the presentation details from the
            // catalog name ("medio de arroz" for "Arroz 1kg"). Keep the full
            // name/alias as the preferred match and add meaningful words as a
            // fallback. Ambiguous words still go through the normal options
            // response instead of guessing.
            foreach (preg_split('/\s+/', $normalized) ?: [] as $word) {
                if (mb_strlen($word, 'UTF-8') < 3
                    || in_array($word, $voiceStopWords, true)
                    || preg_match('/\d/u', $word)) {
                    continue;
                }

                $terms[$word][$itemId] = $display;
            }
        };

        foreach ($rows as $row) {
            $itemId = (int) $row['item_id'];
            $itemTypes[$itemId] = (int) $row['item_type'];
            $addTerm((string) $row['alias'], $itemId, (string) $row['alias']);
            $addTerm((string) $row['name'], $itemId, (string) $row['name']);
        }

        $terms = array_filter($terms, static fn (string $term): bool => $term !== '');
        $normalizedWithBoundaries = ' ' . $normalizedTranscript . ' ';
        $candidates = [];

        foreach ($terms as $term => $itemTerms) {
            $needle = ' ' . $term . ' ';
            $offset = 0;

            while (($position = strpos($normalizedWithBoundaries, $needle, $offset)) !== false) {
                $start = $position;
                $end = $position + strlen($needle) - 2;
                $candidates[] = [
                    'term'       => $term,
                    'start'      => $start,
                    'end'        => $end,
                    'item_terms' => $itemTerms,
                ];
                $offset = $position + 1;
            }
        }

        usort($candidates, static function (array $left, array $right): int {
            $lengthComparison = strlen($right['term']) <=> strlen($left['term']);
            return $lengthComparison !== 0 ? $lengthComparison : $left['start'] <=> $right['start'];
        });

        $selected = [];
        foreach ($candidates as $candidate) {
            $overlaps = false;
            foreach ($selected as $existing) {
                if ($candidate['start'] < $existing['end'] && $candidate['end'] > $existing['start']) {
                    $overlaps = true;
                    break;
                }
            }

            if (!$overlaps) {
                $selected[] = $candidate;
            }
        }

        usort($selected, static fn (array $left, array $right): int => $left['start'] <=> $right['start']);

        $matches = [];
        $ambiguous = [];
        $previousEnd = 0;

        foreach ($selected as $candidate) {
            $itemTerms = $candidate['item_terms'];
            $prefix = substr($normalizedTranscript, $previousEnd, $candidate['start'] - $previousEnd);
            $parsedQuantity = $this->parseVoiceQuantity($prefix);
            $termQuantity = $this->parseVoiceQuantityFromTerm($candidate['term']);

            // An alias may have been registered exactly as the customer says
            // it, including the quantity (for example, "medio de huevo").
            // In that case the candidate starts at the beginning of the
            // quantity and the prefix is empty, so recover the directive from
            // the matched alias instead of silently using one whole unit.
            if ($termQuantity !== null
                && ($prefix === '' || ($parsedQuantity['amount'] === null && (float) $parsedQuantity['quantity'] === 1.0))) {
                $parsedQuantity = $termQuantity;
            }

            $requiresAmountEntry = $parsedQuantity['amount'] !== null
                || fmod((float) $parsedQuantity['quantity'], 1.0) != 0.0;

            // When a short spoken term matches both a complete-piece item and
            // a weight/amount item, use the latter for fractional requests.
            // If none exists, the controller will enforce the complete-piece
            // rule and return a clear message instead of adding the wrong item.
            if ($requiresAmountEntry && count($itemTerms) > 1) {
                $amountItemTerms = array_filter(
                    $itemTerms,
                    static fn (int $itemId): bool => ($itemTypes[$itemId] ?? ITEM) == ITEM_AMOUNT_ENTRY,
                    ARRAY_FILTER_USE_KEY
                );

                if ($amountItemTerms !== []) {
                    $itemTerms = $amountItemTerms;
                }
            }

            if (count($itemTerms) !== 1) {
                $ambiguous[] = [
                    'term'    => $candidate['term'],
                    'options' => array_values($itemTerms),
                ];
            } else {
                $itemId = (int) array_key_first($itemTerms);
                $matches[] = [
                    'item_id'  => $itemId,
                    'quantity' => $parsedQuantity['quantity'],
                    'amount'   => $parsedQuantity['amount'],
                    'term'     => $candidate['term'],
                ];
            }

            $previousEnd = $candidate['end'];
        }

        return ['matches' => $matches, 'ambiguous' => $ambiguous];
    }

    private function parseVoiceQuantityFromTerm(string $term): ?array
    {
        $term = self::normalize($term);
        $numberPattern = '(?:\d+(?:[.,]\d+)?|once|doce|trece|catorce|quince|veinte|treinta|cuarenta|cincuenta|sesenta|setenta|ochenta|noventa|cien)';
        $amountPattern = '/^(?:por\s+)?(' . $numberPattern . ')\s+pesos?(?:\s+(?:de|del))?\s+/u';

        if (preg_match($amountPattern, $term, $matches)) {
            return [
                'quantity' => 1.0,
                'amount'   => $this->parseVoiceNumber($matches[1]),
            ];
        }

        $quantityPattern = '/^(\d+(?:[.,]\d+)?|\d+\/\d+|medio|media|mitad|cuarto|un|una|uno|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez)'
            . '(?:\s+(?:kilo|kilos|kilogramo|kilogramos|kg|gramo|gramos|g|litro|litros|l))?'
            . '\s+(?:de|del)\s+/u';

        if (!preg_match($quantityPattern, $term, $matches)) {
            return null;
        }

        return [
            'quantity' => $this->parseVoiceNumber($matches[1]),
            'amount'   => null,
        ];
    }

    private function parseVoiceQuantity(string $prefix): array
    {
        $prefix = self::normalize($prefix);
        $amountPattern = '/(?:^|\s)(?:por\s+)?(\d+(?:[.,]\d+)?|once|doce|trece|catorce|quince|veinte|treinta|cuarenta|cincuenta|sesenta|setenta|ochenta|noventa|cien)'
            . '\s+pesos?(?:\s+(?:de|del))?\s*$/u';

        if (preg_match($amountPattern, $prefix, $amountMatches)) {
            return [
                'quantity' => 1.0,
                'amount'   => $this->parseVoiceNumber($amountMatches[1]),
            ];
        }

        $pattern = '/(?:^|\s)(\d+(?:[.,]\d+)?|\d+\/\d+|medio|media|mitad|cuarto|un|una|uno|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez)'
            . '(?:\s+(?:kilo|kilos|kilogramo|kilogramos|kg|gramo|gramos|g|litro|litros|l))?'
            . '(?:\s+(?:de|del))?\s*$/u';

        if (!preg_match($pattern, $prefix, $matches)) {
            return ['quantity' => 1.0, 'amount' => null];
        }

        return ['quantity' => $this->parseVoiceNumber($matches[1]), 'amount' => null];
    }

    private function parseVoiceNumber(string $value): float
    {
        $value = mb_strtolower($value, 'UTF-8');
        $words = [
            'un' => 1.0, 'una' => 1.0, 'uno' => 1.0,
            'dos' => 2.0, 'tres' => 3.0, 'cuatro' => 4.0, 'cinco' => 5.0,
            'seis' => 6.0, 'siete' => 7.0, 'ocho' => 8.0, 'nueve' => 9.0, 'diez' => 10.0,
            'once' => 11.0, 'doce' => 12.0, 'trece' => 13.0, 'catorce' => 14.0,
            'quince' => 15.0, 'veinte' => 20.0, 'treinta' => 30.0, 'cuarenta' => 40.0,
            'cincuenta' => 50.0, 'sesenta' => 60.0, 'setenta' => 70.0,
            'ochenta' => 80.0, 'noventa' => 90.0, 'cien' => 100.0,
            'medio' => 0.5, 'media' => 0.5, 'mitad' => 0.5, 'cuarto' => 0.25,
        ];

        if (isset($words[$value])) {
            return $words[$value];
        }

        if (str_contains($value, '/')) {
            [$numerator, $denominator] = array_map('floatval', explode('/', $value, 2));
            return $denominator > 0 ? $numerator / $denominator : 1.0;
        }

        return max(0.000001, (float) str_replace(',', '.', $value));
    }

    public function replaceForItem(int $itemId, array $aliases): bool
    {
        if ($this->getConflictingAliases($aliases, $itemId) !== []) {
            return false;
        }

        if (!$this->db->table($this->table)->where('item_id', $itemId)->delete()) {
            log_message('error', 'Unable to remove voice aliases for item {itemId}: {error}', [
                'itemId' => $itemId,
                'error'  => json_encode($this->db->error(), JSON_UNESCAPED_UNICODE),
            ]);
            return false;
        }

        $rows = [];
        $seen = [];
        foreach ($aliases as $alias) {
            $alias = trim((string) $alias);
            $normalized = self::normalize($alias);

            if ($normalized === '' || isset($seen[$normalized])) {
                continue;
            }

            $seen[$normalized] = true;
            $rows[] = [
                'item_id'         => $itemId,
                'alias'           => mb_substr($alias, 0, 100),
                'alias_normalized' => mb_substr($normalized, 0, 100),
            ];
        }

        if (empty($rows)) {
            return true;
        }

        $inserted = $this->insertBatch($rows);
        if ($inserted === false) {
            log_message('error', 'Unable to save voice aliases for item {itemId}: {error}', [
                'itemId' => $itemId,
                'error'  => json_encode($this->db->error(), JSON_UNESCAPED_UNICODE),
            ]);
            return false;
        }

        return true;
    }

    /**
     * Finds aliases already assigned to another item.
     * Comparison is case-, accent- and whitespace-insensitive through normalize().
     */
    public function getConflictingAliases(array $aliases, int $itemId): array
    {
        $normalizedAliases = [];
        foreach ($aliases as $alias) {
            $alias = trim((string) $alias);
            $normalized = self::normalize($alias);

            if ($normalized !== '') {
                $normalizedAliases[$normalized] = $alias;
            }
        }

        if ($normalizedAliases === []) {
            return [];
        }

        $rows = $this->select('alias, alias_normalized')
            ->whereIn('alias_normalized', array_keys($normalizedAliases))
            ->where('item_id !=', $itemId)
            ->findAll();

        return array_values(array_unique(array_map(
            static fn (array $row): string => $row['alias'],
            $rows
        )));
    }

    public static function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value), 'UTF-8');
        // Keep fractions intact so "1/4 de azúcar" remains a quarter and is
        // not normalized into the unrelated text "1 4 de azúcar".
        $value = preg_replace_callback('/(\d+)\s*\/\s*(\d+)/u', static fn (array $matches): string => $matches[1] . '/' . $matches[2], $value) ?? $value;
        $value = strtr($value, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'ü' => 'u', 'ñ' => 'n',
        ]);
        $value = preg_replace('/[^\p{L}\p{N}\/]+/u', ' ', $value) ?? '';

        return trim(preg_replace('/\s+/', ' ', $value) ?? '');
    }
}
