<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    /** Holds the made-up class used for app review. Hidden from students. */
    public const DEMO_CODE = 'DEMO';

    protected $fillable = [
        'name',
        'code',
    ];

    public function scopeVisibleTo(Builder $query, User $viewer): void
    {
        $query->where('code', $viewer->isReviewer() ? '=' : '!=', self::DEMO_CODE);
    }

    public function courseClasses(): HasMany
    {
        return $this->hasMany(CourseClass::class);
    }
}
