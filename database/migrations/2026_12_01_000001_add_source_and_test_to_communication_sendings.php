<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('communication_sendings', 'is_test')) {
            Schema::table('communication_sendings', function (Blueprint $table) {
                $table->nullableMorphs('source', 'cs_source_idx');
                $table->unsignedTinyInteger('is_test')->default(0)->index();
            });
        }

        // On the rows too, so a reader of recipient rows leaves tests out without a join.
        if (!Schema::hasColumn('communication_sending_recipients', 'is_test')) {
            Schema::table('communication_sending_recipients', function (Blueprint $table) {
                $table->unsignedTinyInteger('is_test')->default(0)->index();
            });
        }
    }

    public function down(): void
    {
        Schema::table('communication_sending_recipients', function (Blueprint $table) {
            $table->dropColumn('is_test');
        });

        Schema::table('communication_sendings', function (Blueprint $table) {
            $table->dropMorphs('source', 'cs_source_idx');
            $table->dropColumn('is_test');
        });
    }
};
