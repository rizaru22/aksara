<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Model;

class SchoolActivitySuspension extends Model
{
    protected $fillable = [
        'name', 'description', 'starts_on', 'ends_on',
        'disable_attendance', 'disable_journals', 'is_active', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'disable_attendance' => 'boolean',
            'disable_journals' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
