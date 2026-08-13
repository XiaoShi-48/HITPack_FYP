<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = ['name','email','password','role','home_address','phone'];
    
    protected $hidden = ['password','remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    //role helper methods
    public function isAdmin(): bool{
        return $this->role === 'admin';
    }

    public function isConsumer(): bool{
        return $this->role === 'consumer';
    }

    // Check if the user has a complete profile
    public function hasCompleteProfile(): bool
    {
        return !empty($this->home_address) && !empty($this->phone);
    }
}
