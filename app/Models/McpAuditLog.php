<?php

namespace App\Models;

use App\Traits\BelongsToUser;
use Illuminate\Database\Eloquent\Model;

/**
 * One row for every tool call made by a connected AI app.
 */
class McpAuditLog extends Model
{
    use BelongsToUser;

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'client_id', 'tool', 'status', 'arguments', 'before', 'after', 'message'];

    protected $casts = [
        'arguments' => 'array',
        'before' => 'array',
        'after' => 'array',
    ];
}
