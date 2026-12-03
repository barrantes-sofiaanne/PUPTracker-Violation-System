<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Identity + grouped violations for sanction requests.
 *
 * WHAT THIS DOES
 * --------------
 * • `users_tbl.user_id` becomes the identity of a sanction request and of a
 *   student sanction record; `student_number` becomes optional display data.
 *   Accounts created through the identity provider may not have a number yet.
 * • The legacy `student_number` foreign keys are dropped: they made a NULL
 *   number impossible, and they prevented editing a number without detaching
 *   the request/sanction from its student.
 * • `sanction_request_violations_tbl` links ONE consolidated Prohibited Clothing
 *   request to MANY individual violation rows. A composite primary key makes a
 *   duplicate request/violation association impossible.
 * • `assigned_by_admin_id` becomes nullable: a Security/OSS-mediated approval
 *   must not fabricate an administrator id.
 *
 * SAFETY
 * ------
 * • Idempotent: every step inspects the current schema first.
 * • Data preserving: existing numbers are never modified, they only backfill
 *   `user_id` where it resolves unambiguously.
 * • Portable: MySQL-only DDL is guarded; the schema/data guarantees are
 *   asserted by the test suite against SQLite.
 * • The rollback never re-adds NOT NULL to a column that legitimately holds
 *   NULL values.
 */
return new class extends Migration
{
    private const REQUESTS = 'sanction_requests_tbl';

    private const RECORDS = 'student_sanction_records_tbl';

    private const PIVOT = 'sanction_request_violations_tbl';

    private const VIOLATIONS = 'violation_tbl';

    private const USERS = 'users_tbl';

    public function up(): void
    {
        if (! Schema::hasTable(self::USERS)) {
            throw new RuntimeException('users_tbl must exist before this migration runs.');
        }

        if (Schema::hasTable(self::REQUESTS)) {
            $this->dropStudentNumberForeignKeys(self::REQUESTS);

            $this->ensureUserIdColumn(self::REQUESTS, 'request_id', 'fk_sanction_request_user_id');

            $this->makeNullable(self::REQUESTS, 'student_number', 50);

            $this->backfillUserId(self::REQUESTS);
        }

        if (Schema::hasTable(self::RECORDS)) {
            $this->dropStudentNumberForeignKeys(self::RECORDS);

            $this->ensureUserIdColumn(self::RECORDS, 'record_id', 'fk_student_sanction_user_id');

            $this->makeNullable(self::RECORDS, 'student_number', 50);

            // A mediated approval has no administrator to attribute.
            if (Schema::hasColumn(self::RECORDS, 'assigned_by_admin_id')) {
                Schema::table(self::RECORDS, function (Blueprint $table): void {
                    $table->integer('assigned_by_admin_id')->nullable()->change();
                });
            }

            $this->backfillUserId(self::RECORDS);
        }

        $this->createPivotTable();
    }

    public function down(): void
    {
        Schema::dropIfExists(self::PIVOT);

        foreach ([self::REQUESTS, self::RECORDS] as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            $this->dropForeignOn($tableName, 'user_id');

            if (Schema::hasColumn($tableName, 'user_id')) {
                if ($this->hasIndexOn($tableName, ['user_id'])) {
                    Schema::table($tableName, function (Blueprint $table): void {
                        $table->dropIndex(['user_id']);
                    });
                }

                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropColumn('user_id');
                });
            }

            // student_number intentionally stays nullable: rows for students
            // without a number must not be invalidated by a rollback.
        }
    }

    private function createPivotTable(): void
    {
        if (Schema::hasTable(self::PIVOT)) {
            return;
        }

        Schema::create(self::PIVOT, function (Blueprint $table): void {
            // Match the referenced primary keys exactly (signed INT in the
            // project schema) so the foreign keys cannot fail with errno 150.
            $this->addMatchingIntegerColumn($table, self::REQUESTS, 'request_id', 'request_id');
            $this->addMatchingIntegerColumn($table, self::VIOLATIONS, 'violation_id', 'violation_id');

            $table->timestamp('created_at')->useCurrent();

            // The composite key is the final duplicate guard.
            $table->primary(['request_id', 'violation_id'], 'pk_sanction_request_violations');

            $table->index('violation_id', 'idx_srv_violation_id');
        });

        $this->ensurePivotForeignKeys();
    }

    private function ensurePivotForeignKeys(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $existing = collect(Schema::getForeignKeys(self::PIVOT))
            ->map(fn (array $foreign): string => (string) ($foreign['name'] ?? ''))
            ->all();

        if (! in_array('fk_srv_request', $existing, true)) {
            Schema::table(self::PIVOT, function (Blueprint $table): void {
                $table->foreign('request_id', 'fk_srv_request')
                    ->references('request_id')
                    ->on(self::REQUESTS)
                    ->cascadeOnDelete()
                    ->cascadeOnUpdate();
            });
        }

        if (! in_array('fk_srv_violation', $existing, true)) {
            Schema::table(self::PIVOT, function (Blueprint $table): void {
                $table->foreign('violation_id', 'fk_srv_violation')
                    ->references('violation_id')
                    ->on(self::VIOLATIONS)
                    ->cascadeOnDelete()
                    ->cascadeOnUpdate();
            });
        }
    }

    private function ensureUserIdColumn(
        string $tableName,
        string $afterColumn,
        string $foreignKeyName
    ): void {
        if (! Schema::hasColumn($tableName, 'user_id')) {
            Schema::table($tableName, function (Blueprint $table) use ($afterColumn): void {
                $this->addMatchingIntegerColumn($table, self::USERS, 'user_id', 'user_id')
                    ->nullable()
                    ->after($afterColumn);
            });
        }

        // Normalise the type to match users_tbl.user_id exactly (the FK cannot
        // be created across signed/unsigned or int/bigint mismatches).
        $this->dropForeignOn($tableName, 'user_id');
        $this->forceMatchingUserIdType($tableName);

        $this->ensureIndex($tableName, 'user_id', 'idx_' . $tableName . '_user_id');
        $this->ensureUserIdForeignKey($tableName, $foreignKeyName);
    }

private function forceMatchingUserIdType(string $tableName): void
{
    $usersColumn = collect(Schema::getColumns(self::USERS))
        ->firstWhere('name', 'user_id');

    $type = $this->columnDefinition($usersColumn);

    if ($type === null) {
        return;
    }

    if (DB::getDriverName() === 'mysql') {
        // MySQL accepts INT NULL or INT UNSIGNED NULL.
        // SIGNED is the default, so do not prepend the word "signed".
        $sqlType = preg_replace('/^signed\s+/i', '', $type);

        if (str_starts_with(strtolower($sqlType), 'unsigned ')) {
            $sqlType = preg_replace('/^unsigned\s+/i', '', $sqlType)
                . ' UNSIGNED';
        }

        $safeTableName = str_replace('`', '``', $tableName);

        DB::statement(
            "ALTER TABLE `{$safeTableName}` MODIFY `user_id` {$sqlType} NULL"
        );

        return;
    }

    // Portable fallback for SQLite and other supported drivers.
    Schema::table($tableName, function (Blueprint $table) use ($type): void {
        $table->{$this->blueprintMethod($type)}('user_id')
            ->nullable()
            ->change();
    });
}


    private function ensureUserIdForeignKey(string $tableName, string $foreignKeyName): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        foreach (Schema::getForeignKeys($tableName) as $foreign) {
            $columns = array_map('strtolower', (array) ($foreign['columns'] ?? []));

            if ($columns === ['user_id'] && ($foreign['foreign_table'] ?? null) === self::USERS) {
                return;
            }
        }

        Schema::table($tableName, function (Blueprint $table) use ($foreignKeyName): void {
            $table->foreign('user_id', $foreignKeyName)
                ->references('user_id')
                ->on(self::USERS)
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
        });
    }

    private function makeNullable(string $tableName, string $column, int $length): void
    {
        if (! Schema::hasColumn($tableName, $column)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($column, $length): void {
            $table->string($column, $length)->nullable()->change();
        });
    }

    /**
     * Resolve `user_id` for every historical row that has a student number.
     * Rows whose number resolves to no account are left untouched.
     */
    private function backfillUserId(string $tableName): int
    {
        if (! Schema::hasColumn($tableName, 'user_id')
            || ! Schema::hasColumn($tableName, 'student_number')) {
            return 0;
        }

        $updated = 0;

        DB::table($tableName)
            ->whereNull('user_id')
            ->whereNotNull('student_number')
            ->where('student_number', '!=', '')
            ->distinct()
            ->select('student_number')
            ->orderBy('student_number')
            ->chunk(500, function ($rows) use ($tableName, &$updated): void {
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
                    $updated += DB::table($tableName)
                        ->whereNull('user_id')
                        ->where('student_number', $number)
                        ->update(['user_id' => $userId]);
                }
            });

        return $updated;
    }

    private function dropStudentNumberForeignKeys(string $tableName): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasColumn($tableName, 'student_number')) {
            return;
        }

        foreach (Schema::getForeignKeys($tableName) as $foreign) {
            $columns = array_map('strtolower', (array) ($foreign['columns'] ?? []));
            $name = $foreign['name'] ?? null;

            if ($columns !== ['student_number'] || ($foreign['foreign_table'] ?? null) !== self::USERS) {
                continue;
            }

            if ($name === null || $name === '') {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($name): void {
                $table->dropForeign($name);
            });
        }
    }

    private function dropForeignOn(string $tableName, string $column): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        foreach (Schema::getForeignKeys($tableName) as $foreign) {
            $columns = array_map('strtolower', (array) ($foreign['columns'] ?? []));
            $name = $foreign['name'] ?? null;

            if ($columns !== [$column] || $name === null || $name === '') {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($name): void {
                $table->dropForeign($name);
            });
        }
    }

    private function ensureIndex(string $tableName, string $column, string $name): void
    {
        if ($this->hasIndexOn($tableName, [$column])) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($column, $name): void {
            $table->index($column, $name);
        });
    }

    private function hasIndexOn(string $tableName, array $columns): bool
    {
        $expected = array_map('strtolower', $columns);

        foreach (Schema::getIndexes($tableName) as $index) {
            if (array_map('strtolower', (array) ($index['columns'] ?? [])) === $expected) {
                return true;
            }
        }

        return false;
    }

    /**
     * Add a column using the exact integer type of the referenced column, so a
     * foreign key can be created without an errno 150 type mismatch.
     */
    private function addMatchingIntegerColumn(
        Blueprint $table,
        string $referencedTable,
        string $referencedColumn,
        string $name
    ) {
        $column = collect(Schema::getColumns($referencedTable))
            ->firstWhere('name', $referencedColumn);

        return $table->{$this->blueprintMethod($this->columnDefinition($column))}($name);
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
