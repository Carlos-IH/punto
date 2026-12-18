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

    public function replaceForItem(int $itemId, array $aliases): bool
    {
        if ($this->getConflictingAliases($aliases, $itemId) !== []) {
            return false;
        }

        $this->db->table($this->table)->where('item_id', $itemId)->delete();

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

        return empty($rows) || $this->insertBatch($rows) !== false;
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
        $value = strtr($value, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'ü' => 'u', 'ñ' => 'n',
        ]);
        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? '';

        return trim(preg_replace('/\s+/', ' ', $value) ?? '');
    }
}
