<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Give violation change requests a stable account identity.
 *
 * A student created through the identity provider may have no student number
 * yet, so `student_number` becomes optional and `user_id` carries the owner.
 *
 * Idempotent and portable: every step inspects the current schema first and the
 * MySQL-only DDL (foreign keys) is skipped on other drivers.
 */
return new class extends Migration
{
    private const TABLE = 'violation_correction_requests';

    private const USERS = 'users_tbl';

    private const FOREIGN = 'fk_correction_request_user_id';

    private const INDEX = 'idx_correction_request_user_id';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (! Schema::hasColumn(self::TABLE, 'user_id')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $column = collect(Schema::getColumns(self::USERS))->firstWhere('name', 'user_id');

                $method = $this->blueprintMethod($this->columnDefinition($column));

                $table->{$method}('user_id')->nullable()->after('request_id');
            });
        }

        if (Schema::hasColumn(self::TABLE, 'student_number')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->string('student_number', 50)->nullable()->change();
            });
        }

        $this->backfillUserId();
        $this->ensureIndex();
        $this->ensureForeignKey();
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, 'user_id')) {
            return;
        }

        // student_number intentionally stays nullable so NULL-number records
        // are never invalidated by a rollback.
        $this->dropForeignKey();

        foreach (Schema::getIndexes(self::TABLE) as $index) {
            $name = (string) ($index['name'] ?? '');

            if ($name === self::INDEX
                || array_map('strtolower', (array) ($index['columns'] ?? [])) === ['user_id']) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($name): void {
                    $table->dropIndex($name);
                });

                break;
            }
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropColumn('user_id');
        });
    }

    private function backfillUserId(): void
    {
        if (! Schema::hasColumn(self::TABLE, 'student_number')) {
            return;
        }

        DB::table(self::TABLE)
            ->whereNull('user_id')
            ->whereNotNull('student_number')
            ->where('student_number', '!=', '')
            ->distinct()
            ->select('student_number')
            ->orderBy('student_number')
            ->chunk(500, function ($rows): void {
                $numbers = $rows
                    ->pluck('student_number')
                    ->filter(static fn ($number): bool => trim((string) $number) !== '')
                    ->values()
                    ->all();

                if ($numbers === []) {
                    return;
                }

                $map = DB::table(self::USERS)
                    ->whereIn('student_number', $numbers)
                    ->pluck('user_id', 'student_number');

                foreach ($map as $number => $userId) {
                    DB::table(self::TABLE)
                        ->whereNull('user_id')
                        ->where('student_number', $number)
                        ->update(['user_id' => $userId]);
                }
            });
    }

    private function ensureIndex(): void
    {
        foreach (Schema::getIndexes(self::TABLE) as $index) {
            if (array_map('strtolower', (array) ($index['columns'] ?? [])) === ['user_id']) {
                return;
            }
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->index('user_id', self::INDEX);
        });
    }

    private function ensureForeignKey(): void
    {
        // SQLite (the test suite) cannot add a foreign key to an existing table.
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        foreach (Schema::getForeignKeys(self::TABLE) as $foreign) {
            $columns = array_map('strtolower', (array) ($foreign['columns'] ?? []));

            if ($columns === ['user_id'] && ($foreign['foreign_table'] ?? null) === self::USERS) {
                return;
            }
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->foreign('user_id', self::FOREIGN)
                ->references('user_id')
                ->on(self::USERS)
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
        });
    }

    private function dropForeignKey(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        foreach (Schema::getForeignKeys(self::TABLE) as $foreign) {
            $columns = array_map('strtolower', (array) ($foreign['columns'] ?? []));
            $name = $foreign['name'] ?? null;

            if ($columns !== ['user_id'] || $name === null || $name === '') {
                continue;
            }

            Schema::table(self::TABLE, function (Blueprint $table) use ($name): void {
                $table->dropForeign($name);
            });
        }
    }

    private function columnDefinition(?array $column): ?string
    {
        if ($column === null) {
            return null;
        }

        $type = strtolower((string) ($column['type'] ?? $column['type_name'] ?? 'int'));
        $name = strtolower((string) ($column['type_name'] ?? $type));

        $base = 'int';

        foreach (['bigint', 'mediumint', 'smallint', 'tinyint'] as $candidate) {
            if (str_contains($name, $candidate) || str_contains($type, $candidate)) {
                $base = $candidate;
                break;
            }
        }

        return (str_contains($type, 'unsigned') ? 'unsigned' : 'signed') . ' ' . $base;
    }

    private function blueprintMethod(?string $definition): string
    {
        $definition ??= 'signed int';
        [$sign, $size] = array_pad(explode(' ', $definition), 2, 'int');

        $method = match ($size) {
            'bigint' => 'BigInteger',
            'mediumint' => 'MediumInteger',
            'smallint' => 'SmallInteger',
            'tinyint' => 'TinyInteger',
            default => 'Integer',
        };

        return $sign === 'unsigned' ? 'unsigned' . $method : lcfirst($method);
    }
};
