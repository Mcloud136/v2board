<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NodeApiCredential extends Model
{
    protected $table = 'node_api_credentials';
    public $timestamps = false;
    protected $dateFormat = 'U';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';

    protected $guarded = ['id'];
    protected $hidden = ['token_hash'];
    protected $casts = [
        'created_at' => 'timestamp',
        'rotated_at' => 'timestamp',
        'revoked_at' => 'timestamp',
    ];

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }
}
