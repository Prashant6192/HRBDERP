<?php

declare(strict_types=1);

namespace App\Domain\Marketplace\Models;

use App\Domain\Audit\Concerns\RecordsAuditTrail;
use Illuminate\Database\Eloquent\Model;

/**
 * A product sent to Amazon's warehouses, as its sticker prints it.
 *
 * @property int $id
 * @property string $product_name
 * @property string $fnsku
 * @property string|null $seller_sku
 * @property string $mrp
 * @property bool $is_active
 */
class AmazonProduct extends Model
{
    use RecordsAuditTrail;

    protected $fillable = [
        'product_name', 'fnsku', 'seller_sku', 'mrp', 'is_active', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function auditLabel(): string
    {
        return "{$this->product_name} ({$this->fnsku})";
    }
}
