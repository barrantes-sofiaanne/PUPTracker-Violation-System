
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('violation_tbl')) {
            return;
        }

        Schema::table('violation_tbl', function (Blueprint $table) {
            if (!Schema::hasColumn('violation_tbl', 'resubmitted_from_violation_id')) {
                $table->unsignedBigInteger('resubmitted_from_violation_id')
                    ->nullable()
                    ->index();
            }

            if (!Schema::hasColumn('violation_tbl', 'resubmission_remarks')) {
                $table->text('resubmission_remarks')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('violation_tbl')) {
            return;
        }

        $columns = collect([
            'resubmitted_from_violation_id',
            'resubmission_remarks',
        ])->filter(fn ($column) => Schema::hasColumn('violation_tbl', $column))
          ->all();

        if ($columns) {
            Schema::table('violation_tbl', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
