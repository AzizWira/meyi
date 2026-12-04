<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $guarded = ['id'];

    protected $hidden = ['password', 'remember_token', 'google_id'];

    protected function casts(): array
    {
        return ['email_verified_at' => 'datetime', 'password' => 'hashed', 'app_notifications' => 'boolean', 'email_notifications' => 'boolean'];
    }

    public function isOwner(): bool
    {
        return in_array(strtolower($this->email), config('portal.owners'), true) && $this->email_verified_at !== null;
    }

    public function canSubmit(): bool
    {
        return $this->email_verified_at !== null && $this->verification_status === 'approved' && ! $this->isOwner();
    }
}
