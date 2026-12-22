<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransactionCommission extends Model
{
    protected $fillable = ['transaction_id', 'user_id', 'share_percent', 'commission_rate', 'commission_amount'];

    protected $casts = [
        'share_percent' => 'decimal:2',
        'commission_rate' => 'decimal:2',
        'commission_amount' => 'decimal:2',
    ];

    public function transaction()
    {
        return $this->belongsTo(Transaction::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
