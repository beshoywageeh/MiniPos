<?php

namespace App\Models;

use App\Enums\MovementType;
use Database\Factories\StockTransferFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class StockTransfer extends Model
{
    /** @use HasFactory<StockTransferFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'document_number',
        'product_id',
        'quantity',
        'source_warehouse_id',
        'destination_warehouse_id',
        'unit_cost',
        'note',
        'is_override',
        'movement_date',
        'created_by',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'is_override' => 'boolean',
        'movement_date' => 'date',
    ];

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function sourceWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'source_warehouse_id');
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function destinationWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'destination_warehouse_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return MorphMany<StockMovement, $this>
     */
    public function movements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'reference');
    }

    /**
     * @return MorphOne<StockMovement, $this>
     */
    public function sourceMovement(): MorphOne
    {
        return $this->morphOne(StockMovement::class, 'reference')
            ->where('warehouse_id', $this->source_warehouse_id)
            ->where('movement_type', MovementType::OUT->value);
    }

    /**
     * @return MorphOne<StockMovement, $this>
     */
    public function destinationMovement(): MorphOne
    {
        return $this->morphOne(StockMovement::class, 'reference')
            ->where('warehouse_id', $this->destination_warehouse_id)
            ->where('movement_type', MovementType::IN->value);
    }
}
