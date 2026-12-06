<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The products sent to Amazon's warehouses, as their one sticker prints
 * them: Amazon's own code (FNSKU) as the barcode, our name with the size,
 * and the MRP. The nine on Amazon's label sheet and the MRP sheet of
 * December 2026 are put on file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('amazon_products', function (Blueprint $table): void {
            $table->id();
            $table->string('product_name', 120);
            $table->string('fnsku', 32)->unique();
            $table->string('seller_sku', 64)->nullable();
            $table->decimal('mrp', 10, 2);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        $now = now();

        DB::table('amazon_products')->insert(array_map(
            fn (array $p): array => ['product_name' => $p[0], 'fnsku' => $p[1], 'seller_sku' => $p[2], 'mrp' => $p[3], 'created_at' => $now, 'updated_at' => $now],
            [
                ['Rahat Rooh Medicated Oil 300ml', 'X002IKTMQL', 'Medicated_Oil_300ml', '280'],
                ['Rahat Rooh Medicated Oil 500ml', 'X002ICPR4Z', 'Medicated_Oil_500ml', '430'],
                ['Rahat Rooh Medicated Oil 500ml (Pack of 2)', 'X002LCQPHF', 'Medicated_Oil_500ml_Po2-MFN', '860'],
                ['Rahat Rooh Ayurved Ratna Green Oil 500ml', 'X002NGXJH3', 'GREEN_OIL_500ml-MFN', '350'],
                ['Rahat Rooh Sukoon Oil 200ml', 'X002M9Y28L', 'SUKOON OIL_200ml', '290'],
                ['Rahat Rooh Sukoon Oil 300ml', 'X002JJANDH', 'RR-Sukoon-300ml-P1', '410'],
                ['Rahat Rooh Sukoon Oil 500ml', 'X002LMCYWP', 'RR-Sukoon-500ml-P1', '665'],
                ['Rahat Rooh Satreetha Shampoo 500ml', 'X002ICO1FL', 'RR-Sathritha-500ml-P1', '249'],
                ['Rahat Rooh Satreetha Shampoo 1000ml', 'X002IKRQ19', 'RR-Sathritha-1000ml-P1', '449'],
            ],
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('amazon_products');
    }
};
