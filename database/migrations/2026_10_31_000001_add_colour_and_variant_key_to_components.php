<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Colour + variant grouping for imported supplier components.
 *
 * colour: the product colour as stated by the datasheet (Icecat "Product
 * colour"), normalised to a short label. Nullable: many parts (RAM, PSU) do
 * not state a colour and we never invent one.
 *
 * variant_key: groups sibling products that differ only by colour (same brand
 * + product line + spec signature, colour excluded). Used by the builder UI to
 * render a colour sub-dropdown. Nullable for parts with no siblings.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('components')) {
            return;
        }
        Schema::table('components', function (Blueprint $table) {
            if (! Schema::hasColumn('components', 'colour')) {
                $table->string('colour')->nullable()->after('radiator_size');
            }
            if (! Schema::hasColumn('components', 'variant_key')) {
                $table->string('variant_key')->nullable()->after('colour');
            }
        });
        // best-effort index; ignore if it already exists
        try {
            Schema::table('components', function (Blueprint $table) {
                $table->index('variant_key', 'components_variant_key_idx');
            });
        } catch (\Throwable $e) {
            // index may already exist
        }
        try {
            Schema::table('components', function (Blueprint $table) {
                $table->index('colour', 'components_colour_idx');
            });
        } catch (\Throwable $e) {
        }
    }

    public function down(): void
    {
        Schema::table('components', function (Blueprint $table) {
            if (Schema::hasColumn('components', 'variant_key')) {
                $table->dropColumn('variant_key');
            }
            if (Schema::hasColumn('components', 'colour')) {
                $table->dropColumn('colour');
            }
        });
    }
};
