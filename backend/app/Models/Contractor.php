<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Contractor extends Model
{
    use HasFactory;

    protected $table = 'contractors';

    protected $fillable = [
        'contractor_code',
        'company_name',
        'type',
        'assigned_sector',
        'fleet_size',
        'sla_rate',
        'contact_person',
        'contact_number',
        'email',
        'address',
        'status',
        'contract_expiry',
        'description',
    ];

    protected $casts = [
        'fleet_size' => 'integer',
    ];

    public function contracts(): HasMany
    {
        return $this->hasMany(
            Contract::class,
            'contractor_id',
            'id'
        );
    }

    public function trucks(): HasMany
    {
        return $this->hasMany(
            Truck::class,
            'contractor_id',
            'id'
        );
    }
}
