<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Services\ReviewerDemoData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /** Shared account for App Store and Play Store reviewers. It only ever sees demo data. */
    public const REVIEWER_EMAIL = 'apple.reviewer@pec.edu.in';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'google_id',
        'roll_no',
        'role',
        'class_id',
        'profile_photo',
        'password',
        'expo_push_token',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'google_id', // Security: Don't expose this in the API
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'branch',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function isReviewer(): bool
    {
        return strtolower((string) $this->email) === self::REVIEWER_EMAIL;
    }

    /**
     * The reviewer account and its made-up classmates.
     */
    public function scopeDemo(Builder $query): void
    {
        $query->whereIn('email', [self::REVIEWER_EMAIL, ...array_keys(ReviewerDemoData::CLASSMATES)]);
    }

    public function courseClass(): BelongsTo
    {
        return $this->belongsTo(CourseClass::class, 'class_id');
    }

    public function classRepFor(): HasMany
    {
        return $this->hasMany(CourseClass::class, 'cr_user_id');
    }

    /**
     * Get branch name dynamically from courseClass.
     */
    public function getBranchAttribute(): ?string
    {
        try {
            return $this->courseClass?->branch?->name ?? null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
