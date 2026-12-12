<?php

namespace ProtectedIps\Pelican\Models;

use Illuminate\Database\Eloquent\Model;

class GuardSetting extends Model
{
    protected $table = 'arkya_guard_settings';

    protected $primaryKey = 'name';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['name', 'value'];

    protected $hidden = ['value'];

    protected function casts(): array
    {
        return ['value' => 'encrypted'];
    }
}
