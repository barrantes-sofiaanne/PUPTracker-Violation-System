<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Give sanction requests and student sanction records a stable account identity.
 *
 * A student created through the identity provider may have no student number
 * yet, so `student_number` becomes optional display data and `user_id` carries
 * the owner. The consolidated Prohibited Clothing sanction record is keyed to
 * its student through `users_tbl.user_id` so NULL-numbered accounts still
 * appear in both the Student and Admin modules.
 *
 * Idempotent and portable: every step inspects the current schema first, the
 * backfill never overwrites a populated user_id, and MySQL-only foreign keys
 * are skipped on other drivers.
 */
return new class extends Migration
{
    private const TABLES = ['sanction_requests_tbl', 'student_sanction_records_tbl'];

    private const USERS = 'users_tbl';

    public function up(): void
    {
        if (! Schema::hasTable(self::USERS)) {
            throw new RuntimeException('users_tbl must exist before this migration runs.');
        }

        foreach (self::TABLES as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            $this->ensureUserIdColumn($tableName);

            // A student number is display data and may legitimately be NULL.
            if (Schema::hasColumn($tableName, 'student_number')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->string('student_number', 50)->nullable()->change();
                });
            }

            $this->backfillUserId($tableName);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'user_id')) {
                continue;
            }

            $this->dropIndex($tableName);

            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn('user_id');
            });

            // student_number intentionally stays nullable so NULL-number records
            // are never invalidated by a rollback.
        }
    }

    private function ensureUserIdColumn(string $tableName): void
    {
        if (! Schema::hasColumn($tableName, 'user_id')) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $column = collect(Schema::getColumns(self::USERS))->firstWhere('name', 'user_id');
                $method = $this->blueprintMethod($this->columnDefinition($column));

                $table->{$method}('user_id')->nullable()->after($this->afterColumn($tableName));
            });
        }

        if (! $this->hasIndexOn($tableName)) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $table->index('user_id', 'idx_' . $this->shortName($tableName) . '_user_id');
            });
        }
    }

    private function afterColumn(string $tableName): string
    {
        return $tableName === 'sanction_requests_tbl' ? 'request_id' : 'record_id';
    }

    private function shortName(string $tableName): string
    {
        return $tableName === 'sanction_requests_tbl' ? 'sanction_request' : 'student_sanction_record';
    }

    private function hasIndexOn(string $tableName): bool
    {
        foreach (Schema::getIndexes($tableName) as $index) {
            if (array_map('strtolower', (array) ($index['columns'] ?? [])) === ['user_id']) {
                return true;
            }
        }

        return false;
    }

    private function dropIndex(string $tableName): void
    {
        foreach (Schema::getIndexes($tableName) as $index) {
            $name = (string) ($index['name'] ?? '');
            $columns = array_map('strtolower', (array) ($index['columns'] ?? []));

            if ($name !== '' && $columns === ['user_id']) {
                Schema::table($tableName, function (Blueprint $table) use ($name): void {
                    $table->dropIndex($name);
                });

                return;
            }
        }
    }

    private function backfillUserId(string $tableName): void
    {
        if (! Schema::hasColumn($tableName, 'student_number')) {
            return;
        }

        DB::table($tableName)
            ->whereNull('user_id')
            ->whereNotNull('student_number')
            ->where('student_number', '!=', '')
            ->distinct()
            ->select('student_number')
            ->orderBy('student_number')
            ->chunk(500, function ($rows) use ($tableName): void {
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
                    DB::table($tableName)
                        ->whereNull('user_id')
                        ->where('student_number', $number)
                        ->update(['user_id' => $userId]);
                }
            });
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
