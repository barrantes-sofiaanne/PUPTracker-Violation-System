<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sanction_requests_tbl', function (Blueprint $table) {
            if (! Schema::hasColumn('sanction_requests_tbl', 'user_id')) {
                $table->unsignedInteger('user_id')->nullable()->after('request_id');
                $table->foreign('user_id', 'fk_sanction_request_user_id')
                    ->references('user_id')
                    ->on('users_tbl')
                    ->cascadeOnDelete()
                    ->cascadeOnUpdate();
            }

            $table->string('student_number', 15)->nullable()->change();
        });

        Schema::table('student_sanction_records_tbl', function (Blueprint $table) {
            if (! Schema::hasColumn('student_sanction_records_tbl', 'user_id')) {
                $table->unsignedInteger('user_id')->nullable()->after('record_id');
                $table->foreign('user_id', 'fk_student_sanction_user_id')
                    ->references('user_id')
                    ->on('users_tbl')
                    ->cascadeOnDelete()
                    ->cascadeOnUpdate();
            }

            $table->string('student_number', 50)->nullable()->change();
        });

        Schema::create('sanction_request_violations_tbl', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('request_id');
            $table->unsignedInteger('violation_id');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(
                ['request_id', 'violation_id'],
                'uq_sanction_request_violation'
            );

            $table->foreign('request_id', 'fk_srv_request')
                ->references('request_id')
                ->on('sanction_requests_tbl')
                ->cascadeOnDelete();

            $table->foreign('violation_id', 'fk_srv_violation')
                ->references('violation_id')
                ->on('violation_tbl')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sanction_request_violations_tbl');

        Schema::table('student_sanction_records_tbl', function (Blueprint $table) {
            $table->dropForeign('fk_student_sanction_user_id');
            $table->dropColumn('user_id');
            $table->string('student_number', 50)->nullable(false)->change();
        });

        Schema::table('sanction_requests_tbl', function (Blueprint $table) {
            $table->dropForeign('fk_sanction_request_user_id');
            $table->dropColumn('user_id');
            $table->string('student_number', 15)->nullable(false)->change();
        });
    }
};