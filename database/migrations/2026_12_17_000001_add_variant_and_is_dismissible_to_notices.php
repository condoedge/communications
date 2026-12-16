<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How an in-app notice looks and whether its recipient may close it. The admin chooses both per
 * template; each notification row keeps the values its template had when it was written. The
 * package stores the variant and never reads its value: the host's card maps it to a style.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['notification_templates', 'notifications'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                // A host that creates its notices table with these columns already skips them here.
                if (!Schema::hasColumn($tableName, 'variant')) {
                    $table->string('variant')->nullable();
                }

                if (!Schema::hasColumn($tableName, 'is_dismissible')) {
                    $table->boolean('is_dismissible')->default(1);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['notification_templates', 'notifications'] as $tableName) {
            $columns = array_values(array_filter(['variant', 'is_dismissible'], fn ($column) => Schema::hasColumn($tableName, $column)));

            if ($columns) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn($columns));
            }
        }
    }
};
