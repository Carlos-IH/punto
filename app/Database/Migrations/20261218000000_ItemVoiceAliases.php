<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class ItemVoiceAliases extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'item_voice_alias_id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'item_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'alias' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
            ],
            'alias_normalized' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
            ],
        ]);

        $this->forge->addKey('item_voice_alias_id', true);
        $this->forge->addKey(['item_id', 'alias_normalized'], false, true);
        $this->forge->addKey('alias_normalized');
        $this->forge->createTable('item_voice_aliases');
    }

    public function down(): void
    {
        $this->forge->dropTable('item_voice_aliases', true);
    }
}
