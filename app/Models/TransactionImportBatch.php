<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class TransactionImportBatch extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = ['storage_path', 'validation_snapshot'];

    protected function casts(): array
    {
        return [
            'errors' => 'array',
            'validation_snapshot' => 'array',
            'transaction_ids' => 'array',
            'row_count' => 'integer',
            'row_limit' => 'integer',
            'byte_limit' => 'integer',
            'expires_at' => 'datetime',
            'committed_at' => 'datetime',
        ];
    }
}
