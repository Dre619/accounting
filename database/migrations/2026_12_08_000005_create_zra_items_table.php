<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A company's items as ZRA knows them. Each item keeps one ZRA item code
 * (itemCd) for good, so the same thing is reported under the same code on
 * every invoice, bill and credit note.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zra_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            // Set when the item is a catalogue product; free-text lines have none.
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            // Identifies a free-text line: hash of its normalised name + classification code.
            $table->string('match_key', 40)->nullable();
            $table->string('item_cd', 20);
            $table->string('item_nm', 200);
            $table->string('item_cls_cd', 20);
            $table->string('item_ty_cd', 1)->comment('1 raw material | 2 finished product | 3 service');
            $table->string('pkg_unit_cd', 5);
            $table->string('qty_unit_cd', 5);
            // When ZRA accepted the item (items/saveItem); null until registered.
            $table->timestamp('registered_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'item_cd']);
            $table->unique(['company_id', 'product_id']);
            $table->unique(['company_id', 'match_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zra_items');
    }
};
