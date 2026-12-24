<?php

namespace Pinoox\Database\migrations;

use Illuminate\Database\Schema\Blueprint;
use Pinoox\Component\Migration\MigrationBase;
use Pinoox\Model\Table;

return new class extends MigrationBase {
    private function hasExpirationDateIndex(): bool
    {
        try {
            return $this->schema->hasIndex(Table::TOKEN, ['expiration_date']);
        } catch (\Throwable) {
            return false;
        }
    }

    public function up(): void
    {
        if (
            $this->schema->hasTable(Table::TOKEN) &&
            $this->schema->hasColumn(Table::TOKEN, 'expiration_date') &&
            !$this->hasExpirationDateIndex()
        ) {
            $this->schema->table(Table::TOKEN, function (Blueprint $table) {
                $table->index('expiration_date');
            });
        }
    }

    public function down(): void
    {
        if (
            $this->schema->hasTable(Table::TOKEN) &&
            $this->schema->hasColumn(Table::TOKEN, 'expiration_date') &&
            $this->hasExpirationDateIndex()
        ) {
            $this->schema->table(Table::TOKEN, function (Blueprint $table) {
                $table->dropIndex(['expiration_date']);
            });
        }
    }
};
