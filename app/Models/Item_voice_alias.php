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

    public function replaceForItem(int $itemId, array $aliases): bool
    {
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
